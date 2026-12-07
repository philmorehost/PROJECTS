<?php
// POST /api/payout/bulk — Bulk payouts A9 (queue batch)
require_once '../../includes/functions.php';
header('Content-Type: application/json');
if (function_exists('ensure_provider_schema')) ensure_provider_schema();
$apiAuth = authenticate_merchant_api_request(['require_payout_api'=>true]);
$user=$apiAuth['user']; $is_test=$apiAuth['is_test'];
if ($is_test || (int)($user['is_test_mode']??1)===1) { http_response_code(403); echo json_encode(['status'=>false,'code'=>'LIVE_MODE_REQUIRED','message'=>'Bulk payouts require live mode']); exit; }
$input=get_api_input();
$payouts = $input['payouts'] ?? $input['batch'] ?? [];
if (!is_array($payouts) || count($payouts)==0) { http_response_code(400); echo json_encode(['status'=>false,'message'=>'payouts array required (max 500)']); exit; }
if (count($payouts)>500) { http_response_code(400); echo json_encode(['status'=>false,'message'=>'Max 500 payouts per batch']); exit; }
$db=Database::connect();
$batchId='PHBATCH_'.bin2hex(random_bytes(6));
$total=0; foreach($payouts as $p) $total+= (float)($p['amount']??0);
if ($total<=0) { http_response_code(400); echo json_encode(['status'=>false,'message'=>'Total amount must be >0']); exit; }
try{
    $db->beginTransaction();
    $lock=$db->prepare("SELECT wallet_balance, settlement_bank, settlement_bank_code, settlement_account_number, settlement_account_name, business_name FROM users WHERE id=? FOR UPDATE");
    $lock->execute([$user['id']]); $u=$lock->fetch();
    $available=(float)($u['wallet_balance']??0);
    // Calculate fees per payout
    $deductions=0; foreach($payouts as $p) { $amt=(float)($p['amount']??0); $fees=calculate_payout_fees($amt); $deductions+= $amt + (float)$fees['total']; }
    if ($deductions > $available) { $db->rollBack(); http_response_code(400); echo json_encode(['status'=>false,'message'=>'Insufficient wallet balance. Need '.number_format($deductions,2).' have '.number_format($available,2)]); exit; }
    $provider = (string)getConfig('active_provider','paystack');
    foreach($payouts as $p){
        $amt=round((float)($p['amount']??0),2); if($amt<=0) continue;
        $bankCode=preg_replace('/[^0-9A-Za-z]/','',$p['bank_code']??$p['bankCode']??''); $acct=preg_replace('/\D/','',$p['account_number']??$p['accountNumber']??''); $name=sanitize($p['account_name']??$p['name']??$u['business_name']??'Recipient');
        if(!preg_match('/^[0-9A-Za-z]{2,12}$/',$bankCode) || !preg_match('/^\d{10}$/',$acct)) { $db->rollBack(); http_response_code(400); echo json_encode(['status'=>false,'message'=>"Invalid bank/account for payout amount {$amt}"]); exit; }
        $fees=calculate_payout_fees($amt); $fee=(float)$fees['total']; $gross=$amt+$fee;
        $ref='PHO_'.bin2hex(random_bytes(5)); $net=$amt;
        $db->prepare("INSERT INTO payouts (user_id, amount, fee_amount, net_amount, bank_name, bank_code, account_number, status, status_details, gateway_reference, gateway_provider, batch_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)")
           ->execute([$user['id'],$gross,$fee,$net,$p['bank_name']??$bankCode,$bankCode,$acct,'queued',"Bulk batch {$batchId} — queued for provider {$provider}",$ref,$provider,$batchId]);
        log_ledger_entry($user['id'], $gross, 'debit', 'bulk_payout_queued', "Bulk payout queued {$ref} batch {$batchId} gross {$gross} net {$net} fee {$fee}", false);
    }
    $db->commit();
    echo json_encode(['status'=>true,'message'=>'Bulk batch queued','data'=>['batch_id'=>$batchId,'count'=>count($payouts),'total_deducted'=>$deductions]]);
}catch(Throwable $e){ if($db->inTransaction())$db->rollBack(); error_log('[PayHub bulk] '.$e->getMessage()); http_response_code(500); echo json_encode(['status'=>false,'message'=>'Bulk queue failed']); }
