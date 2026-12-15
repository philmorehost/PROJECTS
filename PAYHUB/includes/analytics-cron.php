<?php
// A10 Analytics daily materialized — run 03:00 WAT via cron
require_once __DIR__ . '/functions.php';
if (function_exists('ensure_provider_schema')) ensure_provider_schema();
function payhub_build_analytics_daily(?string $date=null): void {
    $db=Database::connect(); $tz=new DateTimeZone('Africa/Lagos');
    $d=$date?: (new DateTime('now',$tz))->format('Y-m-d');
    $from=$d.' 00:00:00'; $to=$d.' 23:59:59';
    $db->prepare("INSERT INTO analytics_daily (`date`, user_id, total_volume, total_count, success_count, failed_count, channel_card, channel_dva, avg_ticket, unique_customers)
        SELECT DATE(created_at) as d, user_id, COALESCE(SUM(CASE WHEN status='success' THEN amount ELSE 0 END),0) as vol, COUNT(*) as cnt,
               SUM(CASE WHEN status='success' THEN 1 ELSE 0 END) as sc, SUM(CASE WHEN status='failed' THEN 1 ELSE 0 END) as fc,
               SUM(CASE WHEN status='success' AND channel LIKE '%card%' THEN 1 ELSE 0 END) as cc,
               SUM(CASE WHEN channel LIKE '%virtual%' OR channel LIKE '%dedicated%' THEN 1 ELSE 0 END) as dva,
               AVG(CASE WHEN status='success' THEN amount END) as avg_t, COUNT(DISTINCT customer_email) as uniq
        FROM transactions WHERE is_test=0 AND created_at BETWEEN ? AND ? GROUP BY DATE(created_at), user_id
        ON DUPLICATE KEY UPDATE total_volume=VALUES(total_volume), total_count=VALUES(total_count), success_count=VALUES(success_count), failed_count=VALUES(failed_count), channel_card=VALUES(channel_card), channel_dva=VALUES(channel_dva), avg_ticket=VALUES(avg_ticket), unique_customers=VALUES(unique_customers)")
        ->execute([$from,$to]);
}
