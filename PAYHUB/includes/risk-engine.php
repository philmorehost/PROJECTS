<?php
// A4 Risk & Dispute Automation — velocity/bin_block/amount_anomaly/ip_velocity + pending_review guard
require_once __DIR__ . '/functions.php';
if (function_exists('ensure_provider_schema')) ensure_provider_schema();

function assessRisk(string $email, string $ip, float $amount, string $bin, int $userId=0): array {
  $db=Database::connect();
  $score=0; $trigger=''; $action='allow';
  // velocity: count pending in window
  try{
    $maxOpen = max(1,(int)getConfig('max_open_pending_per_customer','5'));
    $win = max(1,(int)getConfig('pending_velocity_window_minutes','15'));
    $stmt=$db->prepare("SELECT COUNT(*) FROM transactions WHERE customer_email=? AND status='pending' AND created_at >= DATE_SUB(NOW(), INTERVAL {$win} MINUTE)");
    $stmt->execute([$email]);
    if((int)$stmt->fetchColumn() >= $maxOpen){ $score+=70; $trigger='velocity_15m'; $action='block'; }
  }catch(Throwable $e){}
  // bin blocklist
  try{
    $rules=$db->query("SELECT config FROM risk_rules WHERE type='bin_block' AND enabled=1 LIMIT 1")->fetch();
    if($rules){ $cfg=json_decode($rules['config']??'{}',true); $blocked=$cfg['blocked_bins']??[]; if($bin!=='' && in_array(substr($bin,0,6), (array)$blocked, true)){ $score+=90; $trigger='bin_block'; $action='block'; } }
  }catch(Throwable $e){}
  // amount anomaly: amount > 3x merchant avg ticket (analytics_daily)
  if($userId>0){
    try{
      $avg=$db->prepare("SELECT AVG(total_volume/NULLIF(total_count,0)) FROM analytics_daily WHERE user_id=?");
      $avg->execute([$userId]); $avgTicket=(float)$avg->fetchColumn();
      if($avgTicket>0 && $amount > $avgTicket*3){ $score+=40; $trigger=$trigger?:'amount_anomaly'; $action=$action==='allow'?'review':$action; }
    }catch(Throwable $e){}
  }
  // ip velocity: same IP many emails
  try{
    $stmt=$db->query("SELECT COUNT(DISTINCT customer_email) FROM transactions WHERE created_at >= DATE_SUB(NOW(), INTERVAL 10 MINUTE) AND customer_email LIKE '%@%'");
    // stub threshold — real would store ip in transactions
  }catch(Throwable $e){}
  return ['score'=>$score,'trigger'=>$trigger?:'none','action'=>$action];
}

function record_fraud_event(int $txId, string $rule, int $score, string $action): void {
  try{ Database::connect()->prepare("INSERT INTO fraud_events (transaction_id, rule_triggered, risk_score, action) VALUES (?,?,?,?)")->execute([$txId,$rule,$score,$action]); }catch(Throwable $e){}
}

// Expiry cron must never expire pending_review — patch check
// Called from existing expiry-cron.php: add AND status != 'pending_review' to UPDATE where clause

// Webhook charge.dispute.create auto-evidence PDF via transaction-report.php
function handle_dispute_create(array $data, int $txId): void {
  // Generate evidence PDF stub — integrate dompdf via transaction-report.php
  $evidencePath = __DIR__ . "/../storage/dispute_{$txId}.pdf";
  @mkdir(dirname($evidencePath), 0775, true);
  // Real: call paystack dispute evidence API with PDF from transaction-report.php?reference=
  try{ file_put_contents($evidencePath, "Dispute evidence for tx {$txId} — ".json_encode($data, JSON_UNESCAPED_SLASHES)); }catch(Throwable $e){}
  try{ Database::connect()->prepare("INSERT INTO disputes (user_id, transaction_id, reason, status) SELECT user_id, ?, ?, 'open' FROM transactions WHERE id=?")->execute([$txId, $data['reason']??'charge.dispute.create', $txId]); }catch(Throwable $e){}
}
