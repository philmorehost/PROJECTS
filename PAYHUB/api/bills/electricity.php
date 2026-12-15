<?php
require_once '../../includes/functions.php';
require_once '../../includes/vtu-bridge.php';
cors_headers();
if(!rate_limit_check($_SERVER['REMOTE_ADDR']??'cli-bills','bills_api',30,60)) json_response(['status'=>false,'message'=>'Rate limited'],429);
$auth=authenticate_request(); if(!$auth['status']) json_response(['status'=>false,'message'=>$auth['message']],401);
$userId=(int)$auth['user_id']; if(function_exists('ensure_provider_schema')) ensure_provider_schema();
$db=Database::connect(); $body=json_decode(file_get_contents('php://input'),true)??[];
$meter=preg_replace('/\D/','',(string)($body['meter']??$body['meter_number']??'')); $amount=(float)($body['amount']??0); $disco=trim((string)($body['disco']??$body['provider']??''));
if($meter==='' || $amount<500) json_response(['status'=>false,'message'=>'meter_number + amount>=500 required'],400);
$ref=trim((string)($body['reference']??'')) ?: 'VTU_'.bin2hex(random_bytes(6));
$user=$db->query("SELECT wallet_balance,is_test_mode FROM users WHERE id={$userId} FOR UPDATE")->fetch();
if((float)$user['wallet_balance'] < $amount) json_response(['status'=>false,'message'=>'Insufficient wallet balance'],400);
try{
  $db->beginTransaction();
  log_ledger_entry($userId,$amount,'debit','vtu_electric',"Electric {$disco} {$meter} {$ref}",(bool)$user['is_test_mode']);
  $bridge=payhub_vtu_purchase('electricity',['meter_number'=>$meter,'meter'=>$meter,'amount'=>$amount,'disco'=>$disco,'reference'=>$ref],$ref);
  $result=['status'=>(bool)$bridge['status'],'provider_ref'=>$bridge['provider_ref']??$ref,'pending'=>!empty($bridge['pending'])];
  if((bool)$user['is_test_mode'] && empty($result['provider_ref'])) $result=['status'=>true,'provider_ref'=>"TEST_{$ref}"];
  $db->commit();
}catch(Throwable $e){ try{$db->rollBack();}catch(Throwable $e2){} json_response(['status'=>false,'message'=>'Transaction failed: '.$e->getMessage()],500);}
json_response(['status'=>true,'message'=>!empty($result['pending'])?'Electric queued (requery will settle)':'Electric request queued','data'=>['reference'=>$ref,'meter_number'=>$meter,'provider_ref'=>$result['provider_ref']??null,'pending'=>!empty($result['pending'])]]);
