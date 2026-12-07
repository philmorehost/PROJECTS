<?php
require_once '../../includes/functions.php';
cors_headers();
if (!rate_limit_check($_SERVER['REMOTE_ADDR'] ?? 'cli-sub2', 'sub_create', 20, 60)) json_response(['status'=>false,'message'=>'Rate limited'], 429);
$auth=authenticate_request();
if (!$auth['status']) json_response(['status'=>false,'message'=>$auth['message']], 401);
$userId=(int)$auth['user_id'];
if (function_exists('ensure_provider_schema')) ensure_provider_schema();
$db=Database::connect();
$body=json_decode(file_get_contents('php://input'), true) ?? [];
$email=sanitize($body['customer_email'] ?? $body['email'] ?? '');
$planName=sanitize($body['plan_name'] ?? $body['name'] ?? '');
$amount=round((float)($body['amount'] ?? 0),2);
$interval=sanitize($body['interval'] ?? 'monthly');
$currency=strtoupper(sanitize($body['currency'] ?? 'NGN'));
$authCode=sanitize($body['authorization_code'] ?? $body['authorization'] ?? '');
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $amount<=0 || $planName==='') json_response(['status'=>false,'message'=>'customer_email, plan_name, amount required'],400);
if (!in_array($interval, ['daily','weekly','monthly','yearly','quarterly','annually'], true)) $interval='monthly';
if ($interval==='quarterly') $interval='monthly';
if (!in_array($currency, ['NGN','USD'], true)) $currency='NGN';
$nextDate = date('Y-m-d', strtotime($interval==='daily'?'+1 day':($interval==='weekly'?'+1 week':($interval==='yearly'||$interval==='annually'?'+1 year':'+1 month'))));
try{
  $db->prepare("INSERT INTO subscriptions (user_id, customer_email, plan_name, amount, currency, `interval`, status, next_billing_date, authorization_code, provider_ref) VALUES (?,?,?,?,?, ?, 'active', ?, ?, ?)")
     ->execute([$userId,$email,$planName,$amount,$currency,$interval,$nextDate,$authCode, 'PH_'.bin2hex(random_bytes(4))]);
  $subId=$db->lastInsertId();
  $invRef='PH_'. strtoupper(bin2hex(random_bytes(6)));
  $db->prepare("INSERT INTO subscription_invoices (subscription_id, invoice_reference, amount, status, attempt_no) VALUES (?,?,?,?,1)")->execute([$subId,$invRef,$amount,'pending']);
  log_security_event('subscription_created',"Merchant #{$userId} created subscription {$subId} for {$email}",'info',$userId);
  json_response(['status'=>true,'message'=>'Subscription created','data'=>['id'=>$subId,'plan_name'=>$planName,'amount'=>$amount,'interval'=>$interval,'currency'=>$currency,'next_billing_date'=>$nextDate,'customer_email'=>$email,'invoice_reference'=>$invRef,'status'=>'active']]);
}catch(Throwable $e){ json_response(['status'=>false,'message'=>'Failed: '.$e->getMessage()],500); }
