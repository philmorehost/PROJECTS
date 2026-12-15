<?php
// POST /api/settlement/preferences — Instant + Split settlement (A1)
require_once '../../includes/functions.php';
header('Content-Type: application/json');
if (function_exists('ensure_provider_schema')) ensure_provider_schema();
$apiAuth = authenticate_merchant_api_request();
$user = $apiAuth['user'];
$db = Database::connect();

if ($_SERVER['REQUEST_METHOD']==='GET') {
    $stmt=$db->prepare("SELECT * FROM settlement_preferences WHERE user_id=?");
    $stmt->execute([$user['id']]);
    $pref=$stmt->fetch();
    if (!$pref) $pref=['user_id'=>$user['id'],'mode'=>'t1','split_rules'=>null,'instant_fee_percent'=>'0.500'];
    echo json_encode(['status'=>true,'data'=>$pref]); exit;
}

if ($_SERVER['REQUEST_METHOD']!=='POST') { http_response_code(405); echo json_encode(['status'=>false,'message'=>'Method Not Allowed']); exit; }
$input=get_api_input();
$mode=strtolower(trim($input['mode']??'t1'));
if (!in_array($mode,['t1','instant','split'],true)) $mode='t1';
$instantFee = isset($input['instant_fee_percent']) ? round((float)$input['instant_fee_percent'],3) : null;
$splitRules = $input['split_rules'] ?? null;
if ($mode==='split' && !is_array($splitRules)) { http_response_code(400); echo json_encode(['status'=>false,'message'=>'split mode requires split_rules array [{bank_code, account_number, share_percent}]']); exit; }
if ($mode==='split') {
    $sum=0; foreach($splitRules as $r) $sum+= (float)($r['share_percent']??0);
    if (abs($sum-100) > 0.01) { http_response_code(400); echo json_encode(['status'=>false,'message'=>'split_rules share_percent must sum to 100']); exit; }
}
$feeToSave = $instantFee!==null ? max(0,min(5,$instantFee)) : (float)getConfig('instant_settlement_fee_percent','0.5');
$db->prepare("INSERT INTO settlement_preferences (user_id, mode, split_rules, instant_fee_percent) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE mode=VALUES(mode), split_rules=VALUES(split_rules), instant_fee_percent=VALUES(instant_fee_percent)")
   ->execute([$user['id'],$mode, $splitRules!==null?json_encode($splitRules):null, $feeToSave]);
echo json_encode(['status'=>true,'message'=>'Settlement preference saved','data'=>['mode'=>$mode,'instant_fee_percent'=>$feeToSave,'split_rules'=>$splitRules]]);
