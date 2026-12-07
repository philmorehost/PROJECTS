<?php
require_once '../includes/functions.php';
if(!isLoggedIn()) redirect('../login.php');
requireCompliance();
$user=getAuthUser(); $db=Database::connect();
if(function_exists('ensure_provider_schema')) ensure_provider_schema();
$from=$_GET['from']??date('Y-m-d',strtotime('-30 days')); $to=$_GET['to']??date('Y-m-d');
$stats=get_stats($user['id'], $user['is_test_mode']);
include '../includes/dashboard-head.php';
?>
<body class="bg-slate-50 text-slate-900 flex h-screen overflow-hidden" x-data>
<?php include '../includes/sidebar.php'; ?>
<main class="flex-1 flex flex-col overflow-hidden">
<?php include '../includes/topbar.php'; ?>
<div class="flex-1 overflow-y-auto p-4 sm:p-8"><div class="max-w-5xl mx-auto space-y-6">
<h1 class="text-2xl font-bold text-slate-900">Revenue Intelligence — A10</h1>
<p class="text-sm text-slate-500">Provider-aware analytics. Tips generated from settlement_queue + transactions. Live via /api/analytics/summary (use for BI). API: <code>GET /api/analytics/summary?from=<?=htmlspecialchars($from)?>&to=<?=htmlspecialchars($to)?></code></p>
<div id="analytics-app" class="bg-white p-6 rounded-3xl border border-slate-200 shadow-sm">
<p class="text-xs text-slate-500">Loading…</p>
</div>
<div class="grid md:grid-cols-3 gap-4">
<div class="bg-white p-5 rounded-3xl border border-slate-200"><h3 class="font-bold text-sm">Balances</h3><p class="text-xs text-slate-500 mt-1">Wallet: <?=formatCurrency($stats['balance']??$user['wallet_balance'])?> • Success rate: <?=htmlspecialchars($stats['success_rate']??'-')?></p></div>
<div class="bg-white p-5 rounded-3xl border border-slate-200"><h3 class="font-bold text-sm">Provider</h3><p class="text-xs text-slate-500 mt-1">Active: <?=htmlspecialchars(getConfig('active_provider','paystack'))?> • Switch in Admin → Platform Config</p></div>
<div class="bg-indigo-50 p-5 rounded-3xl border border-indigo-200"><h3 class="font-bold text-sm text-indigo-900">Tip</h3><p class="text-xs text-indigo-700 mt-1" id="analytics-tip">Fetch analytics to see DVA failure tip.</p></div>
</div>
</div></div></main></body>
<script>
async function loadAnalytics(){
  const from='<?=htmlspecialchars($from)?>'; const to='<?=htmlspecialchars($to)?>';
  try{
    const r=await fetch(`../api/analytics/summary.php?from=${from}&to=${to}`,{headers:{'Authorization':'Bearer '+ (localStorage.getItem('payhub_sk')||'')}});
    const j=await r.json().catch(()=>null);
    const el=document.getElementById('analytics-app');
    if(!j||!j.status){ el.innerHTML='<p class="text-xs text-amber-700">Analytics requires API key or live mode. Use Authorization: Bearer sk_live_xxx. Fallback: see API docs.</p>'; return; }
    const d=j.data; let html=`<div class="flex justify-between items-center mb-4"><h3 class="font-bold">Period ${d.period.from} → ${d.period.to}</h3><span class="text-xs text-slate-500">${d.daily.length} days • Total vol ${d.totals.volume} • Count ${d.totals.count}</span></div>`;
    html+=`<table class="w-full text-xs"><thead><tr class="text-slate-400 border-b"><th class="text-left py-2">Date</th><th>Total</th><th>Success</th><th>Volume</th></tr></thead><tbody>`;
    for(const row of d.daily) html+=`<tr class="border-b"><td class="py-2">${row.d}</td><td>${row.total_count}</td><td>${row.success_count}</td><td>${row.volume}</td></tr>`;
    html+=`</tbody></table>`;
    if(d.channels && d.channels.length) html+=`<div class="mt-4 text-xs">Channels: ${d.channels.map(c=>c.channel+':'+c.c).join(' • ')}</div>`;
    if(d.tips && d.tips.length) document.getElementById('analytics-tip').textContent=d.tips[0];
    el.innerHTML=html;
  }catch(e){ document.getElementById('analytics-app').innerHTML='<p class="text-xs text-rose-600">Failed: '+e.message+'</p>'; }
}
loadAnalytics();
</script>
<?php include '../includes/footer.php'; ?>
