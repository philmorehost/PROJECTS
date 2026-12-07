<?php
// POST /api/fx/create-account — A2 USD/FX (stub, partner approval required)
require_once '../../includes/functions.php';
header('Content-Type: application/json');
if (function_exists('ensure_provider_schema')) ensure_provider_schema();
$apiAuth=authenticate_merchant_api_request(); $user=$apiAuth['user'];
$db=Database::connect();
$stmt=$db->prepare("SELECT * FROM fx_accounts WHERE user_id=?"); $stmt->execute([$user['id']]); $ex=$stmt->fetch();
if($ex) { echo json_encode(['status'=>true,'data'=>$ex,'message'=>'USD account already exists']); exit; }
echo json_encode(['status'=>false,'code'=>'PARTNER_APPROVAL_REQUIRED','message'=>'USD virtual accounts require partner approval (Grey/Cleva). Contact support to enable FX for your merchant account. In the meantime, use BlockPayne for USD via USDT.','data'=>['next_step'=>'Email support@payhub.com.ng with business docs for USD account provisioning']]);
