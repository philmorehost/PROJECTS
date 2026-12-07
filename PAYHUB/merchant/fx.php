<?php
require_once '../includes/functions.php';
if(!isLoggedIn()) redirect('../login.php');
requireCompliance();
$user=getAuthUser(); $db=Database::connect();
if(function_exists('ensure_provider_schema')) ensure_provider_schema();
include '../includes/dashboard-head.php';
?>
<body class="bg-slate-50 text-slate-900 flex h-screen overflow-hidden" x-data>
<?php include '../includes/sidebar.php'; ?>
<main class="flex-1 flex flex-col overflow-hidden">
<?php include '../includes/topbar.php'; ?>
<div class="flex-1 overflow-y-auto p-4 sm:p-8"><div class="max-w-4xl mx-auto space-y-6">
<h1 class="text-2xl font-bold text-slate-900">FX & USD — A2</h1>
<p class="text-sm text-slate-500">USD virtual accounts via Grey/Cleva (partner approval). Until approved, use BlockPayne for USD via USDT (non-custodial 0.5%).</p>
<div class="bg-white p-6 rounded-3xl border border-slate-200 shadow-sm">
<h3 class="font-bold text-sm">Your FX Accounts</h3>
<?php $stmt=$db->prepare("SELECT * FROM fx_accounts WHERE user_id=?"); $stmt->execute([$user['id']]); $fx=$stmt->fetch(); ?>
<?php if($fx): ?>
<p class="text-sm mt-2">USD <?=htmlspecialchars($fx['usd_account_number'])?> — <?=htmlspecialchars($fx['usd_bank_name'])?> • Markup <?=htmlspecialchars($fx['fx_markup_percent'])?>%</p>
<p class="text-xs text-slate-500 mt-1">Balance: <?=formatCurrency($fx['usd_balance'])?> (FX partner)</p>
<?php else: ?>
<p class="text-sm mt-2">No USD account yet.</p>
<button onclick="createFx()" class="mt-3 bg-indigo-600 text-white px-5 py-2.5 rounded-xl font-bold text-sm">Request USD Account</button>
<p class="text-xs text-slate-500 mt-2">We will email you when Grey/Cleva is enabled. BlockPayne crypto is live now.</p>
<?php endif; ?>
<div id="fx-msg" class="mt-4 text-xs"></div>
</div>
<div class="bg-amber-50 p-5 rounded-3xl border border-amber-200">
<h3 class="font-bold text-sm text-amber-900">FX Swap (when approved)</h3>
<p class="text-xs text-amber-800 mt-1">USD → NGN at mid-rate + your 1% markup. Call POST /api/fx/swap {from:USD, to:NGN, amount:1000} — you will see exact rate before confirm.</p>
<a href="https://blockpayne.payhub.com.ng" target="_blank" class="mt-3 inline-flex bg-amber-600 text-white px-4 py-2 rounded-xl text-xs font-bold">Use BlockPayne for USDT meanwhile →</a>
</div>
</div></div></main></body>
<script>
async function createFx(){
  const m=document.getElementById('fx-msg');
  m.textContent='Requesting...';
  try{
    const r=await fetch('../api/fx/create-account.php',{method:'POST', headers:{'Authorization':'Bearer '+(localStorage.getItem('payhub_sk')||'')}});
    const j=await r.json();
    m.textContent=j.message || (j.status?'Created':'Failed');
    m.className='mt-4 text-xs '+(j.status?'text-emerald-700':'text-amber-700');
  }catch(e){ m.textContent='Error: '+e.message; }
}
</script>
<?php include '../includes/footer.php'; ?>
