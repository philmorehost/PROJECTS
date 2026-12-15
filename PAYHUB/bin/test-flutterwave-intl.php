<?php
// Flutterwave intl harness — verifies banks/balance + simulates $5 intl charge flow
// Run after verify-providers: php PAYHUB/bin/test-flutterwave-intl.php --email=intl@payhub.test --amount=5000
require_once __DIR__ . '/../includes/functions.php';
if (function_exists('ensure_provider_schema')) ensure_provider_schema();
$opts=getopt('',['email:','amount:']);
$email=$opts['email']??'intl@payhub.test';
$amount=(float)($opts['amount']??5000);
$active=getConfig('active_provider','paystack');
echo "Active provider: $active (for intl, switch to flutterwave in Admin when ready)\n";
require_once __DIR__ . '/../includes/providers/FlutterwaveProvider.php';
$f=new FlutterwaveProvider();
// 1. healthCheck
$hc=$f->healthCheck(true);
echo "[Flutterwave health] ".(!empty($hc['ok'])?"OK ✅":"FAILED ❌")." — ".($hc['message']??'')."\n";
// 2. banks
$banks=$f->getBanks(true);
echo "[Banks NG] ".(!empty($banks['status'])?"OK ✅ ".count($banks['data'])." banks":"FAILED ❌ ".($banks['message']??''))."\n";
// 3. balance
$bal=$f->getBalance(true);
echo "[Balance] ".(!empty($bal['status'])?"OK ✅ ".json_encode($bal['data']):"SKIPPED/FAILED ".($bal['message']??''))."\n";
// 4. Create intl pending tx (₦5000 ~ intl via USD card)
$db=Database::connect();
$demo=$db->query("SELECT id FROM users WHERE email='demo-flw@payhub.test' LIMIT 1")->fetch();
if(!$demo){
  $h=password_hash('Demo1234!',PASSWORD_DEFAULT);
  $db->prepare("INSERT INTO users (email,password_hash,business_name,role,is_test_mode,is_kyc_verified) VALUES (?,?,?,?,1,1)")->execute(['demo-flw@payhub.test',$h,'FLW Demo','merchant']);
  $demoId=$db->lastInsertId();
  $db->prepare("UPDATE users SET secret_key=?,public_key=? WHERE id=?")->execute(['sk_test_'.bin2hex(random_bytes(16)),'pk_test_'.bin2hex(random_bytes(16)),$demoId]);
  echo "Created demo-flw@payhub.test\n";
} else $demoId=$demo['id'];
$ref='PH_FLW_'.strtoupper(bin2hex(random_bytes(4)));
$db->prepare("INSERT INTO transactions (user_id,reference,amount,customer_email,customer_name,status,is_test,gateway_provider,metadata) VALUES (?,?,?,?,?,'pending',1,?,?)")
   ->execute([$demoId,$ref,$amount,$email,'Intl Customer','flutterwave',json_encode(['channel'=>'card','currency'=>'NGN','is_intl'=>true])]);
echo "Created pending intl tx $ref ₦$amount for $email via flutterwave (is_test=1)\n";
echo "Fee estimate (3.9%+100): ₦".number_format($f->estimateFee($amount,true,'card'),2)."\n";
echo "Checkout: ".BASE_URL."checkout.php?ref=$ref&email=".urlencode($email)."&amount=$amount\n";
echo "Verify: ".BASE_URL."api/transaction/verify.php?reference=$ref\n";
