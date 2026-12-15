<?php
// Full stack smoke — runs verify + Monnify + Flutterwave + Dojah in one go
require_once __DIR__ . '/../includes/functions.php';
if (function_exists('ensure_provider_schema')) ensure_provider_schema();
echo "PayHub FULL SMOKE — ".date('c')." active=".getConfig('active_provider','paystack')."\n";
echo str_repeat("=",60)."\n";
passthru("php PAYHUB/bin/verify-providers.php");
echo str_repeat("-",60)."\n";
echo "Monnify ₦100 DVA ping:\n";
passthru("php PAYHUB/bin/test-monnify-checkout.php --amount=100 2>&1 | head -20");
echo str_repeat("-",60)."\n";
echo "Flutterwave intl ping:\n";
passthru("php PAYHUB/bin/test-flutterwave-intl.php --amount=5000 2>&1 | head -20");
echo str_repeat("-",60)."\n";
echo "Dojah KYB (threshold=".getConfig('kyc_match_threshold','75')."%):\n";
passthru("php PAYHUB/bin/test-dojah-bvn.php --bvn=22200000000 2>&1 | head -20");
echo str_repeat("=",60)."\n";
echo "Smoke done — check above for OK/FAILED per provider.\n";
echo "To go live: paste live keys in Admin → Platform Config (replace test_*), flip active_provider, re-run.\n";
