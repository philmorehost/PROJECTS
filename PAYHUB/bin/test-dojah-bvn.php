<?php
// Dojah BVN harness — tests payhub_kyc_verify() with Dojah sandbox BVN (auto-approved when name >80%)
// Run: php PAYHUB/bin/test-dojah-bvn.php --bvn=22233344455 --email=owner@business.ng
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/kyc-engine.php';
if (function_exists('ensure_provider_schema')) ensure_provider_schema();
$opts=getopt('',['bvn:','email:','nin:','cac:']);
$bvn=$opts['bvn']??'';
$email=$opts['email']??'owner@business.ng';
$nin=$opts['nin']??'';
$cac=$opts['cac']??'';
// Use a demo user matching business_name to test Levenshtein
$db=Database::connect();
$demo=$db->query("SELECT id,business_name FROM users WHERE email='demo-kyb@payhub.test' LIMIT 1")->fetch();
if(!$demo){
  $h=password_hash('Demo1234!',PASSWORD_DEFAULT);
  $db->prepare("INSERT INTO users (email,password_hash,business_name,role,is_test_mode,is_kyc_verified) VALUES (?,?,?,?,1,0)")->execute(['demo-kyb@payhub.test',$h,'Demo Business Ltd','merchant']);
  $demoId=$db->lastInsertId();
  echo "Created demo-kyb@payhub.test (business_name='Demo Business Ltd')\n";
} else $demoId=$demo['id'];
echo "Testing KYB for user #$demoId (".$demo['business_name']??'Demo Business Ltd'.") BVN=$bvn NIN=$nin CAC=$cac\n";
echo "Dojah key: ". (trim((string)getConfig('provider_dojah_api_key',''))!=='' ? "present ✅" : "MISSING — paste test_sk_… in admin") . "\n";
$res=payhub_kyc_verify((int)$demoId, preg_replace('/\D/','',$bvn), $nin, $cac, '');
echo "Result: ".$res['status']." match=".($res['name_match']??0)."% thr=".($res['threshold']??75)."% ".json_encode($res,JSON_PRETTY_PRINT)."\n";
$sub=$db->query("SELECT status,provider FROM kyc_submissions WHERE user_id=$demoId ORDER BY id DESC LIMIT 1")->fetch();
if($sub) echo "DB: kyc_submissions status={$sub['status']} provider={$sub['provider']}\n";
$usr=$db->query("SELECT is_kyc_verified FROM users WHERE id=$demoId")->fetch();
echo "User is_kyc_verified: ".$usr['is_kyc_verified']." (1=Verified)\n";
