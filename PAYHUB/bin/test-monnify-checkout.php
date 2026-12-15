<?php
// Test Monnify sandbox checkout — creates a ₦100 pending tx via active_provider=monnify, verifies DVA flow
// Run on server after verify-providers passes: php PAYHUB/bin/test-monnify-checkout.php --email=test@payhub.test --amount=100
require_once __DIR__ . '/../includes/functions.php';
if (function_exists('ensure_provider_schema')) ensure_provider_schema();

$opts = getopt('', ['email:', 'amount:']);
$email = $opts['email'] ?? 'test@payhub.test';
$amount = (float)($opts['amount'] ?? 100);
$active = getConfig('active_provider','paystack');

echo "Active provider: $active\n";
if ($active !== 'monnify') {
  echo "⚠️  Active is $active — set Admin → Active Provider = monnify first for this test, or run with any provider.\n";
}

// Switch to test mode via a demo merchant (create if not exists)
$db = Database::connect();
$demo = $db->query("SELECT id, email FROM users WHERE email='demo-monnify@payhub.test' LIMIT 1")->fetch();
if (!$demo) {
  $hash = password_hash('Demo1234!', PASSWORD_DEFAULT);
  $db->prepare("INSERT INTO users (email, password_hash, business_name, role, is_test_mode, is_kyc_verified) VALUES (?,?,?,?,1,1)")->execute(['demo-monnify@payhub.test', $hash, 'Monnify Demo', 'merchant']);
  $demoId = $db->lastInsertId();
  // create API keys for demo
  $sk = 'sk_test_'.bin2hex(random_bytes(16));
  $pk = 'pk_test_'.bin2hex(random_bytes(16));
  $db->prepare("UPDATE users SET secret_key=?, public_key=? WHERE id=?")->execute([$sk,$pk,$demoId]);
  echo "Created demo merchant demo-monnify@payhub.test sk_test_…\n";
  $demo = ['id'=>$demoId, 'email'=>'demo-monnify@payhub.test'];
} else $demoId = $demo['id'];

// Insert pending transaction as api/transaction/initialize would
$ref = 'PH_TEST_'.strtoupper(bin2hex(random_bytes(4)));
$db->prepare("INSERT INTO transactions (user_id, reference, amount, customer_email, customer_name, status, is_test, gateway_provider, metadata) VALUES (?,?,?,?,?, 'pending',1,?,?)")
   ->execute([$demoId, $ref, $amount, $email, 'Test Customer', $active, json_encode(['test_monnify'=>true,'checkout_reference'=>$ref])]);
$txId = $db->lastInsertId();
echo "Created pending tx $ref id $txId for $email ₦$amount via $active (is_test=1)\n";

// Try Monnify DVA provision (if Monnify keys set)
if ($active==='monnify') {
  require_once __DIR__ . '/../includes/providers/MonnifyProvider.php';
  $m = new MonnifyProvider();
  $va = $m->ensureVirtualAccount((int)$demoId, $email, ['full_name'=>'Test Customer','phone'=>'08012345678'], true, json_encode(['checkout_reference'=>$ref]));
  echo "Monnify DVA: " . (!empty($va['status']) ? "OK ✅ ".json_encode($va['data']) : "FAILED ❌ ".$va['message']) . "\n";
}

// Simulate webhook fulfilment path (test mode uses simulate.php normally)
echo "To simulate success (test mode): curl \"".BASE_URL."api/transaction/simulate.php?reference=$ref&token=...\"\n";
echo "Or verify: ".BASE_URL."api/transaction/verify.php?reference=$ref\n";
echo "Checkout URL: ".BASE_URL."checkout.php?ref=$ref&email=".urlencode($email)."&amount=$amount\n";
