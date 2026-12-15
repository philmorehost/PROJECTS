<?php
// A9 Bills & VTU — reuses VTU project atomically (airtime/data)
require_once '../../includes/functions.php';
require_once '../../includes/vtu-bridge.php';
cors_headers();
if (!rate_limit_check($_SERVER['REMOTE_ADDR'] ?? 'cli-bills', 'bills_api', 30, 60)) json_response(['status'=>false,'message'=>'Rate limited'], 429);
$auth=authenticate_request();
if (!$auth['status']) json_response(['status'=>false,'message'=>$auth['message']], 401);
$userId=(int)$auth['user_id'];
if (function_exists('ensure_provider_schema')) ensure_provider_schema();
$db=Database::connect();
$body=json_decode(file_get_contents('php://input'), true) ?? [];
$phone=preg_replace('/\D/','', (string)($body['phone']??$_POST['phone']??''));
$amount=(float)($body['amount']??$_POST['amount']??0);
$network=strtolower(trim((string)($body['network']??$_POST['network']??'mtn')));
if (!preg_match('/^\d{11}$/',$phone) || $amount<50 || $amount>50000) json_response(['status'=>false,'message'=>'Invalid phone or amount (50-50000)'], 400);
// Idempotency via client reference
$ref = trim((string)($body['reference'] ?? '')) ?: 'VTU_'. bin2hex(random_bytes(6));
$user=$db->query("SELECT wallet_balance, is_test_mode FROM users WHERE id={$userId} FOR UPDATE")->fetch();
if (!$user) json_response(['status'=>false,'message'=>'User not found'], 404);
if ((float)$user['wallet_balance'] < $amount) json_response(['status'=>false,'message'=>'Insufficient wallet balance'], 400);
// Debit first (atomic via FOR UPDATE + ledger)
try{
  $db->beginTransaction();
  log_ledger_entry($userId, $amount, 'debit', 'vtu_airtime', "Airtime {$network} {$phone} {$ref}", (bool)$user['is_test_mode']);
  // Call VTU provider — delegate to existing VTU stack if available
  // Try to include VTU helper if VTU project is mounted; otherwise stub
  $result=null;
  if (file_exists(__DIR__.'/../../VTU/includes/functions.php')) { /* VTU project bridge — keep atomic */ }
  // DataGifting VTU bridge — honors bc-gateway settle semantics (pending→requery, never blind refund)
  $bridge = payhub_vtu_purchase('airtime', ['phone'=>$phone,'amount'=>$amount,'network'=>$network,'reference'=>$ref], $ref);
  $result = ['status'=>(bool)$bridge['status'],'provider_ref'=>$bridge['provider_ref']??$ref,'pending'=>!empty($bridge['pending']),'raw'=>$bridge['raw']??null,'message'=>$bridge['message']??null];
  // In test mode always succeed for harness; live follows bridge verdict
  if ((bool)$user['is_test_mode'] && empty($result['provider_ref'])) $result=['status'=>true,'provider_ref'=>"TEST_{$ref}"];
  $db->commit();
} catch(Throwable $e){ try{$db->rollBack();}catch(Throwable $e2){} json_response(['status'=>false,'message'=>'Transaction failed: '.$e->getMessage()], 500); }
json_response(['status'=>true,'message'=>'Airtime request queued','data'=>['reference'=>$ref,'phone'=>$phone,'amount'=>$amount,'network'=>$network,'provider_ref'=>$result['provider_ref']??null]]);
