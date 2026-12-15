<?php
// Customer portal — accessed via /merchant/subscription-portal/:token (token = subscription.provider_ref or invoice_reference)
require_once '../includes/functions.php';
if(!isLoggedIn()) redirect('../login.php');
requireCompliance();
$user=getAuthUser(); $db=Database::connect();
if(function_exists('ensure_provider_schema')) ensure_provider_schema();
$token=sanitize($_GET['token'] ?? '');
$row=null;
if($token!==''){
  $st=$db->prepare("SELECT s.*, u.business_name FROM subscriptions s JOIN users u ON u.id=s.user_id WHERE s.provider_ref=? LIMIT 1");
  $st->execute([$token]); $row=$st->fetch();
  if(!$row){ $st=$db->prepare("SELECT s.*, u.business_name FROM subscription_invoices i JOIN subscriptions s ON s.id=i.subscription_id JOIN users u ON u.id=s.user_id WHERE i.invoice_reference=? LIMIT 1"); $st->execute([$token]); $row=$st->fetch(); }
}
include '../includes/dashboard-head.php';
?>
<body class="bg-slate-50 text-slate-900 flex h-screen overflow-hidden" x-data>
<?php include '../includes/sidebar.php'; ?>
<main class="flex-1 flex flex-col overflow-hidden">
<?php include '../includes/topbar.php'; ?>
<div class="flex-1 overflow-y-auto p-4 sm:p-8"><div class="max-w-3xl mx-auto">
<h1 class="text-2xl font-bold">Subscription Portal</h1>
<?php if($row): ?>
<div class="mt-6 bg-white p-6 rounded-3xl border border-slate-200">
<h3 class="font-bold"><?=htmlspecialchars($row['plan_name'])?> — <?=htmlspecialchars($row['amount'])?> <?=htmlspecialchars($row['currency'])?>/<?=htmlspecialchars($row['interval'])?></h3>
<p class="text-sm text-slate-500"><?=htmlspecialchars($row['customer_email'])?> • <?=htmlspecialchars($row['status'])?> • next <?=htmlspecialchars($row['next_billing_date'])?></p>
<?php
$invs=$db->prepare("SELECT * FROM subscription_invoices WHERE subscription_id=? ORDER BY created_at DESC LIMIT 10");
$invs->execute([$row['id']]); $rows=$invs->fetchAll();
?>
<table class="w-full text-xs mt-4"><thead><tr class="text-slate-400 border-b"><th class="text-left py-2">Invoice</th><th>Amount</th><th>Status</th><th>Date</th></tr></thead><tbody>
<?php foreach($rows as $r):?><tr class="border-b"><td class="py-2 font-mono"><?=htmlspecialchars($r['invoice_reference'])?></td><td><?=htmlspecialchars($r['amount'])?></td><td><?=htmlspecialchars($r['status'])?></td><td><?=htmlspecialchars($r['created_at'])?></td></tr><?php endforeach;?>
</tbody></table>
</div>
<?php else: ?>
<p class="text-sm text-slate-500 mt-2">Enter a subscription token or invoice reference to view — or manage from Subscriptions.</p>
<form method="GET" class="mt-4 flex gap-2"><input name="token" placeholder="Provider ref / invoice ref" class="flex-1 rounded-xl border px-4 py-3 text-sm"><button class="bg-indigo-600 text-white px-5 py-3 rounded-xl font-bold text-sm">View</button></form>
<?php endif;?>
</div></div></main></body>
<?php include '../includes/footer.php'; ?>
