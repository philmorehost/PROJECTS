<?php
// POST /api/kyc/verify — A8 Auto-KYB (Dojah/SmileID + Levenshtein >80% → auto_approved)
require_once '../../includes/functions.php';
require_once '../../includes/kyc-engine.php';
header('Content-Type: application/json');
if (function_exists('ensure_provider_schema')) ensure_provider_schema();
$apiAuth=authenticate_merchant_api_request(); $user=$apiAuth['user'];
$input=get_api_input();
$bvn=preg_replace('/\D/','',$input ['bvn']??''); $nin=trim($input['nin']??''); $rc=trim($input['cac_rc']??$input['rc']??'');
$selfie=trim($input['selfie_path']??'');
if($bvn==='' && $nin==='' && $rc==='') { http_response_code(400); echo json_encode(['status'=>false,'message'=>'Provide bvn, nin, or cac_rc']); exit; }
$res = payhub_kyc_verify((int)$user['id'],$bvn,$nin,$rc,$selfie);
echo json_encode(['status'=>true,'message'=> $res['status']==='auto_approved' ? 'KYB auto-approved — you are Verified.' : ($res['status']==='manual_review' ? 'KYB needs manual review — our team will verify within 24h.' : 'KYB queued for review'),'data'=>$res]);
