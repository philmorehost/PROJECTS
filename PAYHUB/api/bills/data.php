<?php
// POST /api/bills/data — Data via DataGifting VTU bridge (same settle semantics)
require_once '../../includes/functions.php';
require_once '../../includes/vtu-bridge.php';
cors_headers();
if(!rate_limit_check($_SERVER['REMOTE_ADDR']??'cli-bills','bills_api',30,60)) json_response(['status'=>false,'message'=>'Rate limited'],429);
$auth=authenticate_request(); if(!$auth['status']) json_response(['status'=>false,'message'=>$auth['message']],401);
$userId=(int)$auth['user_id']; if(function_exists('ensure_provider_schema')) ensure_provider_schema();
$db=Database::connect(); $body=json_decode(file_get_contents('php://input'),true)??[];
$phone=preg_replace('/\D/','',(string)($body['phone']??'')); $planId=trim((string)($body['plan_id']??$body['plan']??'')); $amount=(float)($body['amount']??0);
if(!preg_match('/^\d{11}$/',$phone) || ($planId==='' && $amount<100)) json_response(['status'=>false,'message'=>'phone 11 digits + plan_id or amount required'],400);
$ref=trim((string)($body['reference']??'')) ?: 'VTU_'.bin2hex(random_bytes(6));
$user=$db->query("SELECT wallet_balance,is_test_mode FROM users WHERE id={$userId} FOR UPDATE")->fetch();
$charge=$amount>0?$amount:500; // when plan_id supplied, amount resolved by VTU; default 500 guard
if((float)$user['wallet_balance'] < $charge) json_response(['status'=>false,'message'=>'Insufficient wallet balance'],400);
try{
  $db->beginTransaction();
  log_ledger_entry($userId,$charge,'debit','vtu_data',"Data {$planId} {$phone} {$ref}",(bool)$user['is_test_mode']);
  $bridge=payhub_vtu_purchase('data',['phone'=>$phone,'plan_id'=>$planId,'amount'=>$charge,'reference'=>$ref],$ref);
  $result=['status'=>(bool)$bridge['status'],'provider_ref'=>$bridge['provider_ref']??$ref,'pending'=>!empty($bridge['pending'])];
  if((bool)$user['is_test_mode'] && empty($result['provider_ref'])) $result=['status'=>true,'provider_ref'=>"TEST_{$ref}"];
  $db->commit();
}catch(Throwable $e){ try{$db->rollBack();}catch(Throwable $e2){} json_response(['status'=>false,'message'=>'Transaction failed: '.$e->getMessage()],500);}
json_response(['status'=>true,'message'=>!empty($result['pending'])?'Data queued (requery will settle)':'Data request queued','data'=>['reference'=>$ref,'phone'=>$phone,'plan_id'=>$planId,'provider_ref'=>$result['provider_ref']??null,'pending'=>!empty($result['pending'])]]);
