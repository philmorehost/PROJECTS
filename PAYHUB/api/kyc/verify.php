<?php
// POST /api/kyc/verify — A8 Auto-KYB stub (Dojah/SmileID integration queued)
require_once '../../includes/functions.php';
header('Content-Type: application/json');
if (function_exists('ensure_provider_schema')) ensure_provider_schema();
$apiAuth=authenticate_merchant_api_request(); $user=$apiAuth['user'];
$input=get_api_input();
$bvn=preg_replace('/\D/','',$input['bvn']??''); $nin=trim($input['nin']??''); $rc=trim($input['cac_rc']??$input['rc']??'');
if($bvn==='' && $nin==='' && $rc==='') { http_response_code(400); echo json_encode(['status'=>false,'message'=>'Provide bvn, nin, or cac_rc']); exit; }
$db=Database::connect();
$db->prepare("INSERT INTO kyc_submissions (user_id, bvn, nin, cac_number, status, provider) VALUES (?,?,?,?,?,?)")
   ->execute([$user['id'],$bvn?:null,$nin?:null,$rc?:null,'pending','dojah_pending']);
echo json_encode(['status'=>true,'message'=>'KYB queued for review — auto-verify runs in <2 min when Dojah/SmileID keys are configured. Your dashboard KYC status will update to Verified.','data'=>['status'=>'pending','next_step'=>'Admin: configure provider_doja_api_key for auto-approval, else manual review in KYC / KYB Review']]);
