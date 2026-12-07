<?php
// GET /api/analytics/summary?from=2026-11-01&to=2026-12-07 — A10 Revenue Intelligence
require_once '../../includes/functions.php';
header('Content-Type: application/json');
if (function_exists('ensure_provider_schema')) ensure_provider_schema();
$apiAuth=authenticate_merchant_api_request();
$user=$apiAuth['user']; $db=Database::connect();
$from=trim($_GET['from']??''); $to=trim($_GET['to']??'');
if($from==='') $from=date('Y-m-d', strtotime('-30 days'));
if($to==='') $to=date('Y-m-d');
try{ new DateTime($from); new DateTime($to);}catch(Throwable $e){ http_response_code(400); echo json_encode(['status'=>false,'message'=>'Invalid date format Y-m-d']); exit; }
$fromTs=$from.' 00:00:00'; $toTs=$to.' 23:59:59';
$q=$db->prepare("SELECT DATE(created_at) as d, COUNT(*) as total_count, SUM(CASE WHEN status='success' THEN 1 ELSE 0 END) as success_count, SUM(CASE WHEN status='success' THEN amount ELSE 0 END) as volume, SUM(CASE WHEN status='failed' THEN 1 ELSE 0 END) as failed_count FROM transactions WHERE user_id=? AND is_test=0 AND created_at BETWEEN ? AND ? GROUP BY DATE(created_at) ORDER BY d ASC");
$q->execute([$user['id'],$fromTs,$toTs]); $daily=$q->fetchAll(PDO::FETCH_ASSOC);
$sum=$db->prepare("SELECT COUNT(*) as cnt, SUM(CASE WHEN status='success' THEN amount ELSE 0 END) as vol, AVG(CASE WHEN status='success' THEN amount END) as avg_ticket FROM transactions WHERE user_id=? AND is_test=0 AND created_at BETWEEN ? AND ?");
$sum->execute([$user['id'],$fromTs,$toTs]); $tot=$sum->fetch();
$ch=$db->prepare("SELECT channel, COUNT(*) as c FROM transactions WHERE user_id=? AND is_test=0 AND status='success' AND created_at BETWEEN ? AND ? GROUP BY channel");
$ch->execute([$user['id'],$fromTs,$toTs]); $channels=$ch->fetchAll();
echo json_encode(['status'=>true,'data'=>['period'=>['from'=>$from,'to'=>$to],'daily'=>$daily,'totals'=>['volume'=> (float)($tot['vol']??0),'count'=>(int)($tot['cnt']??0),'avg_ticket'=> (float)($tot['avg_ticket']??0)],'channels'=>$channels,'tips'=>array_filter([
    (int)($tot['cnt']??0)>0 && (float)($tot['vol']??0)==0 ? 'No successful sales — check checkout integration' : null,
])]]);
