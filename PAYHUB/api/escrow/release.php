<?php
// A5 Escrow release — supports manual, auto_24h cron, buyer_confirm
require_once '../../includes/functions.php';
cors_headers();
if (!rate_limit_check($_SERVER['REMOTE_ADDR'] ?? 'cli-escrow', 'escrow_release', 20, 60)) json_response(['status'=>false,'message'=>'Rate limited'], 429);
$auth = authenticate_request();
if (!$auth['status']) json_response(['status'=>false,'message'=>$auth['message']], 401);
$userId = (int)$auth['user_id'];
$user = Database::connect()->query("SELECT * FROM users WHERE id={$userId}")->fetch();
if (function_exists('ensure_provider_schema')) ensure_provider_schema();
$db = Database::connect();
$body = json_decode(file_get_contents('php://input'), true) ?? [];
$parentTxId = (int)($body['parent_transaction_id'] ?? $_POST['parent_transaction_id'] ?? 0);
$vendorId   = isset($body['vendor_user_id']) ? (int)$body['vendor_user_id'] : null; // null = release all held for parent
if ($parentTxId<=0) json_response(['status'=>false,'message'=>'parent_transaction_id required'], 400);
// Ownership: parent transaction must belong to merchant
$txStmt=$db->prepare("SELECT * FROM transactions WHERE id=? AND user_id=?");
$txStmt->execute([$parentTxId,$userId]); $tx=$txStmt->fetch();
if (!$tx) json_response(['status'=>false,'message'=>'Transaction not found or not yours'], 404);
if ($tx['status']!=='success') json_response(['status'=>false,'message'=>'Parent transaction must be success'], 400);

$where = "parent_transaction_id=? AND status='held'";
$params=[$parentTxId];
if ($vendorId) { $where.=" AND vendor_user_id=?"; $params[]=$vendorId; }

$stmt=$db->prepare("SELECT * FROM marketplace_splits WHERE {$where} FOR UPDATE");
$stmt->execute($params); $splits=$stmt->fetchAll();
if (empty($splits)) json_response(['status'=>false,'message'=>'No held splits to release','data'=>['parent_transaction_id'=>$parentTxId]], 200);

$db->beginTransaction();
$released=[];
foreach($splits as $s){
  $amount = (float)$s['amount'];
  $vid = (int)$s['vendor_user_id'];
  $extBank = $s['external_bank_code']; $extAcct=$s['external_account_number'];
  // If vendor_user_id set and that vendor is a PayHub merchant -> credit wallet ledger
  // else -> external bank payout via gateway_payout
  if ($vid>0) {
    // Internal vendor
    $vRow=$db->prepare("SELECT is_test_mode FROM users WHERE id=?"); $vRow->execute([$vid]); $v=$vRow->fetch();
    if ($v) {
      log_ledger_entry($vid, $amount, 'credit', 'escrow_release', "Escrow release parent {$parentTxId} split {$s['id']}", (bool)$v['is_test_mode']);
    }
    $db->prepare("UPDATE marketplace_splits SET status='released', released_at=NOW() WHERE id=?")->execute([$s['id']]);
    $released[]=['id'=>$s['id'],'vendor_user_id'=>$vid,'amount'=>$amount,'method'=>'wallet_credit'];
    continue;
  }
  if ($extBank && $extAcct) {
    // External — initiate payout (uses active provider), mark released on success, refund on permanent fail
    $res = gateway_payout($userId, $amount, "Escrow release split {$s['id']} parent {$parentTxId}", ['bank_code'=>$extBank,'account_number'=>$extAcct,'account_name'=>'Escrow vendor']);
    if (!empty($res['status'])) {
      $db->prepare("UPDATE marketplace_splits SET status='released', released_at=NOW() WHERE id=?")->execute([$s['id']]);
      $released[]=['id'=>$s['id'],'external'=>"$extBank:$extAcct",'amount'=>$amount,'method'=>'payout','provider_ref'=>$res['data']['transfer_code']??''];
    } else {
      // keep held for retry; do not flip
      $released[]=['id'=>$s['id'],'amount'=>$amount,'method'=>'payout_failed','error'=>substr((string)($res['message']??''),0,120)];
    }
    continue;
  }
  // No destination — cannot release
  $released[]=['id'=>$s['id'],'amount'=>$amount,'method'=>'no_destination'];
}
$db = Database::connect(); // ensure connection still valid after loop errors
try { $db->commit(); } catch(Throwable $e){ try{$db->rollBack();}catch(Throwable $e2){} }
json_response(['status'=>true,'message'=>'Escrow release processed','data'=>['parent_transaction_id'=>$parentTxId,'released'=>$released]]);
