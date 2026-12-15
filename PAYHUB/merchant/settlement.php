<?php
require_once '../includes/functions.php';
if (!isLoggedIn()) redirect('../login.php');
requireCompliance();
$user=getAuthUser(); $is_test=(bool)$user['is_test_mode'];
$db=Database::connect();
if (function_exists('ensure_provider_schema')) ensure_provider_schema();

$success_msg=''; $error_msg='';
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['action']) && $_POST['action']==='save_settlement') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) $error_msg='Invalid token';
    else {
        $mode=trim($_POST['mode']??'t1');
        if (!in_array($mode,['t1','instant','split'],true)) $mode='t1';
        $fee = round((float)($_POST['instant_fee']??0.5),3);
        if ($fee<0 || $fee>5) $fee=0.5;
        $splitJson = null;
        if ($mode==='split') {
            $rules = [];
            $bankCodes = $_POST['split_bank_code']??[]; $accts=$_POST['split_account']??[]; $shares=$_POST['split_share']??[]; $names=$_POST['split_name']??[];
            $totalShare=0;
            for($i=0;$i<count($bankCodes);$i++){
                $bc=preg_replace('/[^0-9A-Za-z]/','',$bankCodes[$i]??''); $ac=preg_replace('/\D/','',$accts[$i]??''); $sh=(float)($shares[$i]??0);
                if($bc==='' && $ac==='') continue;
                if(!preg_match('/^[0-9A-Za-z]{2,12}$/',$bc) || !preg_match('/^\d{10}$/',$ac)) { $error_msg="Invalid bank/account at row ".($i+1); break; }
                $rules[]=['bank_code'=>$bc,'account_number'=>$ac,'account_name'=>sanitize($names[$i]??''),'share_percent'=>max(0,min(100,$sh))];
                $totalShare+=$sh;
            }
            if(!$error_msg && abs($totalShare-100)>0.01) $error_msg="Split shares must sum to 100% (currently {$totalShare}%)";
            if(!$error_msg) $splitJson=json_encode($rules);
        }
        if (!$error_msg) {
            $db->prepare("INSERT INTO settlement_preferences (user_id, mode, split_rules, instant_fee_percent) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE mode=VALUES(mode), split_rules=VALUES(split_rules), instant_fee_percent=VALUES(instant_fee_percent)")
               ->execute([$user['id'],$mode,$splitJson,$fee]);
            $success_msg="Settlement preference saved: ".($mode==='t1' ? 'T+1 10am WAT (free)' : ($mode==='instant' ? "Instant ({$fee}%)" : "Split ".count(json_decode($splitJson,true)??[])." ways"));
            log_security_event('settlement_pref_saved',"Merchant #{$user['id']} set settlement mode {$mode}", 'info', $user['id']);
        }
    }
    $user=getAuthUser(true);
}
$stmt=$db->prepare("SELECT * FROM settlement_preferences WHERE user_id=?"); $stmt->execute([$user['id']]); $pref=$stmt->fetch();
if (!$pref) $pref=['mode'=>'t1','instant_fee_percent'=>'0.500','split_rules'=>null];
$prefMode=$pref['mode']??'t1'; $prefFee=$pref['instant_fee_percent']??'0.5'; $prefSplits=json_decode($pref['split_rules']??'null',true)?:[];
// Settlement queue recent
$queue=$db->prepare("SELECT sq.*, t.reference as tx_ref, t.amount as tx_amount FROM settlement_queue sq LEFT JOIN transactions t ON t.id=sq.transaction_id WHERE sq.user_id=? ORDER BY sq.created_at DESC LIMIT 10");
$queue->execute([$user['id']]); $queueRows=$queue->fetchAll();
include '../includes/dashboard-head.php';
?>
<body class="bg-slate-50 text-slate-900 flex h-screen overflow-hidden" x-data>
<?php include '../includes/sidebar.php'; ?>
<main class="flex-1 flex flex-col overflow-hidden">
<?php include '../includes/topbar.php'; ?>
<div class="flex-1 overflow-y-auto p-4 sm:p-8">
<div class="max-w-4xl mx-auto space-y-6">
<h1 class="text-2xl font-bold text-slate-900">Settlement — T+1, Instant & Split</h1>
<p class="text-sm text-slate-500">Choose how fast your Naira lands. T+1 is free via Paystack/Monnify T+1 10am WAT. Instant settles minutes after payment (+ fee, via active provider). Split pays vendors automatically.</p>
<?php if($success_msg): ?><div class="p-4 bg-emerald-50 text-emerald-700 rounded-2xl border border-emerald-200 text-sm font-semibold"><?=htmlspecialchars($success_msg)?></div><?php endif; ?>
<?php if($error_msg): ?><div class="p-4 bg-rose-50 text-rose-700 rounded-2xl border border-rose-200 text-sm font-semibold"><?=htmlspecialchars($error_msg)?></div><?php endif; ?>

<form method="POST" class="bg-white p-6 rounded-3xl border border-slate-200 shadow-sm space-y-6">
<input type="hidden" name="csrf_token" value="<?=htmlspecialchars(csrf_token())?>">
<input type="hidden" name="action" value="save_settlement">
<div class="grid md:grid-cols-3 gap-4">
<label class="flex flex-col p-4 rounded-2xl border-2 cursor-pointer <?= $prefMode==='t1'?'border-indigo-500 bg-indigo-50':'border-slate-200 bg-white'?>"><input type="radio" name="mode" value="t1" <?= $prefMode==='t1'?'checked':''?> class="sr-only"><span class="font-bold text-sm">T+1 10:00 WAT</span><span class="text-xs text-slate-500 mt-1">Free — batches via payout-cron at 10am via <?=htmlspecialchars(getConfig('active_provider','paystack'))?>. Best for daily net.</span><span class="mt-2 text-xs font-bold text-indigo-600">No fee</span></label>
<label class="flex flex-col p-4 rounded-2xl border-2 cursor-pointer <?= $prefMode==='instant'?'border-indigo-500 bg-indigo-50':'border-slate-200 bg-white'?>"><input type="radio" name="mode" value="instant" <?= $prefMode==='instant'?'checked':''?> class="sr-only"><span class="font-bold text-sm">Instant (minutes)</span><span class="text-xs text-slate-500 mt-1">Minutes after success, via active provider. Pays fee.</span><span class="mt-2 text-xs font-bold text-amber-700">Fee: <input type="number" step="0.001" min="0" max="5" name="instant_fee" value="<?=htmlspecialchars($prefFee)?>" class="w-16 border rounded-lg px-2 py-1 text-xs">% per tx</span></label>
<label class="flex flex-col p-4 rounded-2xl border-2 cursor-pointer <?= $prefMode==='split'?'border-indigo-500 bg-indigo-50':'border-slate-200 bg-white'?>"><input type="radio" name="mode" value="split" <?= $prefMode==='split'?'checked':''?> class="sr-only"><span class="font-bold text-sm">Split (marketplace)</span><span class="text-xs text-slate-500 mt-1">Auto-split to vendors — 80/20 etc. Set below.</span><span class="mt-2 text-xs font-bold text-emerald-600">Escrow A5 — auto release</span></label>
</div>

<div id="split-editor" class="<?= $prefMode==='split'?'':'hidden'?> border-t pt-6">
<h3 class="font-bold text-sm mb-3">Vendors / Split destinations (A5 Escrow)</h3>
<div id="split-rows" class="space-y-3">
<?php foreach(($prefSplits?:[['bank_code'=>'','account_number'=>''  ,'share_percent'=>'']]) as $i=>$r): ?>
<div class="flex gap-2 items-center">
<input name="split_bank_code[]" placeholder="Bank code (e.g. 057)" value="<?=htmlspecialchars($r['bank_code']??'')?>" class="w-28 rounded-xl border px-3 py-2 text-sm">
<input name="split_account[]" placeholder="10-digit account" value="<?=htmlspecialchars($r['account_number']??'')?>" class="flex-1 rounded-xl border px-3 py-2 text-sm">
<input name="split_share[]" type="number" step="0.1" placeholder="%" value="<?=htmlspecialchars($r['share_percent']??'')?>" class="w-20 rounded-xl border px-3 py-2 text-sm">
<input name="split_name[]" placeholder="Label (Vendor 1)" value="<?=htmlspecialchars($r['account_name']??'')?>" class="w-32 rounded-xl border px-3 py-2 text-sm hidden sm:block">
</div>
<?php endforeach; ?>
</div>
<button type="button" onclick="addRow()" class="mt-3 text-xs font-bold text-indigo-600">+ Add vendor</button>
<p class="text-xs text-slate-500 mt-2">On next successful payment, each vendor gets share% automatically via settlement_queue (escrow held). Refund splits proportionally.</p>
</div>

<button type="submit" class="w-full bg-indigo-600 text-white py-3 rounded-xl font-bold hover:bg-indigo-700">Save Settlement Mode</button>
</form>

<div class="bg-white p-6 rounded-3xl border border-slate-200 shadow-sm">
<h3 class="font-bold text-sm mb-3">Recent settlement queue (last 10)</h3>
<?php if(empty($queueRows)): ?><p class="text-xs text-slate-500">No instant/split settlements yet — set mode above, next payment will queue.</p><?php else: ?>
<div class="overflow-x-auto"><table class="w-full text-xs"><thead><tr class="text-slate-400 border-b"><th class="text-left py-2">Tx</th><th>Mode</th><th>Net</th><th>Status</th><th>Provider Ref</th><th>Date</th></tr></thead><tbody>
<?php foreach($queueRows as $q): ?><tr class="border-b"><td class="py-2 font-mono"><?=htmlspecialchars($q['tx_ref']??$q['transaction_id'])?></td><td><?=htmlspecialchars($q['mode'])?></td><td><?=formatCurrency($q['net_amount'])?></td><td><span class="px-2 py-0.5 rounded-full text-[10px] font-bold <?= $q['status']=='success'?'bg-emerald-100 text-emerald-700':($q['status']=='failed'?'bg-rose-100 text-rose-700':'bg-amber-100 text-amber-700')?>"><?=htmlspecialchars($q['status'])?></span></td><td class="font-mono max-w-[120px] truncate"><?=htmlspecialchars($q['provider_ref']??'-')?></td><td><?=htmlspecialchars($q['created_at'])?></td></tr><?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
</div>
</div></div></main></body>
<script>
function addRow(){const c=document.getElementById('split-rows'); const r=document.createElement('div'); r.className='flex gap-2 items-center'; r.innerHTML=`<input name="split_bank_code[]" placeholder="Bank code" class="w-28 rounded-xl border px-3 py-2 text-sm"><input name="split_account[]" placeholder="10-digit account" class="flex-1 rounded-xl border px-3 py-2 text-sm"><input name="split_share[]" type="number" step="0.1" placeholder="%" class="w-20 rounded-xl border px-3 py-2 text-sm"><input name="split_name[]" placeholder="Label" class="w-32 rounded-xl border px-3 py-2 text-sm hidden sm:block">`; c.appendChild(r);}
document.querySelectorAll('input[name="mode"]').forEach(r=>r.addEventListener('change',()=>{document.getElementById('split-editor').classList.toggle('hidden', r.value!=='split')}))
</script>
<?php include '../includes/footer.php'; ?>
