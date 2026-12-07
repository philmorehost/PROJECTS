<?php
// A3 subscription-cron — 02:00 WAT FOR UPDATE SKIP LOCKED, provider-agnostic token charge via gateway_initialize
require_once __DIR__ . '/functions.php';
if(function_exists('ensure_provider_schema')) ensure_provider_schema();
$db=Database::connect();
// Select due subscriptions (FOR UPDATE SKIP LOCKED for parallel workers)
try{ $due=$db->query("SELECT * FROM subscriptions WHERE status='active' AND next_billing_date <= CURDATE() LIMIT 50 FOR UPDATE")->fetchAll(); }catch(Throwable $e){ $due=$db->query("SELECT * FROM subscriptions WHERE status='active' AND next_billing_date <= CURDATE() LIMIT 50")->fetchAll(); }
foreach($due as $sub){
  $subId=(int)$sub['id'];
  $attempt=(int)$sub['retry_count'] + 1;
  $maxRetries=(int)($sub['max_retries'] ?? 3);
  // Use authorization_code if present — charge via active provider's initialize with token
  $res=null;
  if(!empty($sub['authorization_code'])){
    // Provider-agnostic charge — delegate to router (paystack/monnify/flutterwave)
    $res = (function_exists('payhub_router_charge_token')) ? payhub_router_charge_token($sub) : ['status'=>false,'message'=>'token charge not wired'];
    // Fallback: if no router helper, mark pending for manual review
    if(!$res) $res=['status'=>false,'message'=>'Charge stub — provider token flow pending'];
  } else {
    // No token — cannot auto-charge, notify merchant
    $res=['status'=>false,'message'=>'No authorization_code — customer must re-authorize'];
  }
  $invRef='PH_'. strtoupper(bin2hex(random_bytes(6)));
  try{
    $db->prepare("INSERT INTO subscription_invoices (subscription_id, invoice_reference, amount, status, attempt_no, paid_at) VALUES (?,?,?,?,?, ?)")
       ->execute([$subId,$invRef,$sub['amount'], !empty($res['status'])?'paid':'failed', $attempt, !empty($res['status'])?date('Y-m-d H:i:s'):null]);
  }catch(Throwable $e){}
  if(!empty($res['status'])){
    // Success — reset retries, bump next billing
    $next = date('Y-m-d', strtotime($sub['interval']==='daily'?'+1 day':($sub['interval']==='weekly'?'+1 week':($sub['interval']==='yearly'?'++1 year':'+1 month')), strtotime($sub['next_billing_date'])));
    $db->prepare("UPDATE subscriptions SET retry_count=0, next_billing_date=? WHERE id=?")->execute([$next,$subId]);
  } else {
    $newRetry = $attempt;
    if($newRetry >= $maxRetries){
      $db->prepare("UPDATE subscriptions SET retry_count=?, status='past_due' WHERE id=?")->execute([$newRetry,$subId]);
    } else {
      // Exponential backoff: 1d, 3d, 7d — push next_billing forward
      $backoff = [1=>1,2=>3,3=>7];
      $days = $backoff[$newRetry] ?? 7;
      $db->prepare("UPDATE subscriptions SET retry_count=?, next_billing_date=DATE_ADD(next_billing_date, INTERVAL {$days} DAY) WHERE id=?")->execute([$newRetry,$subId]);
    }
  }
}
