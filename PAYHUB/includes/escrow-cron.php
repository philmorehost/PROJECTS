<?php
// A5 auto_24h cron — run every 5 min via cron; releases held >24h
require_once __DIR__ . '/functions.php';
if (function_exists('ensure_provider_schema')) ensure_provider_schema();
$db = Database::connect();
$rows=$db->query("SELECT ms.*, t.user_id as merchant_id FROM marketplace_splits ms JOIN transactions t ON t.id=ms.parent_transaction_id WHERE ms.status='held' AND ms.release_condition='auto_24h' AND ms.held_at <= DATE_SUB(NOW(), INTERVAL 24 HOUR) LIMIT 50")->fetchAll();
foreach($rows as $s){
  $amount=(float)$s['amount']; $vid=(int)$s['vendor_user_id'];
  if ($vid>0) {
    $v=$db->prepare("SELECT is_test_mode FROM users WHERE id=?"); $v->execute([$vid]); $vu=$v->fetch();
    if ($vu) log_ledger_entry($vid, $amount, 'credit', 'escrow_auto_release', "Escrow auto_24h parent {$s['parent_transaction_id']}", (bool)$vu['is_test_mode']);
    $db->prepare("UPDATE marketplace_splits SET status='released', released_at=NOW() WHERE id=? AND status='held'")->execute([$s['id']]);
  } else if ($s['external_bank_code'] && $s['external_account_number']) {
    $res=gateway_payout((int)$s['merchant_id'], $amount, "Escrow auto_24h split {$s['id']}", ['bank_code'=>$s['external_bank_code'],'account_number'=>$s['external_account_number'],'account_name'=>'Escrow vendor']);
    if (!empty($res['status'])) $db->prepare("UPDATE marketplace_splits SET status='released', released_at=NOW() WHERE id=?")->execute([$s['id']]);
  }
}
