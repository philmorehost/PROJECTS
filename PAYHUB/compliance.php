<?php
require_once 'includes/functions.php';
if (!isInstalled()) { header("Location: install/index.php"); exit; }
$pageTitle = 'Compliance & Funds Flow — '.getConfig('site_name','PayHub');
include 'includes/header.php';
$site = htmlspecialchars(getConfig('site_name','PayHub'), ENT_QUOTES,'UTF-8');
$rc = htmlspecialchars((string)getConfig('company_rc_number',''), ENT_QUOTES,'UTF-8');
$registered = htmlspecialchars((string)getConfig('company_registered_name','PayHub Technologies Limited'), ENT_QUOTES,'UTF-8');
$addr = htmlspecialchars((string)getConfig('company_physical_address',''), ENT_QUOTES,'UTF-8');
$hotline = htmlspecialchars((string)getConfig('company_hotline',''), ENT_QUOTES,'UTF-8');
$support = htmlspecialchars((string)getConfig('company_support_email', getConfig('admin_email','support@payhub.com.ng')), ENT_QUOTES,'UTF-8');
?>
<section class="pt-32 pb-10 bg-slate-50">
  <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">
    <p class="text-xs font-bold tracking-[0.2em] text-emerald-600 uppercase mb-3">Regulatory disclosure</p>
    <h1 class="text-4xl font-extrabold text-slate-900">How PayHub handles funds, data &amp; CBN compliance</h1>
    <p class="text-slate-600 mt-4">PayHub is payment software. <strong>Paystack (Paystack Payments Ltd.) is the CBN-licensed PSSP</strong> that holds, processes and settles funds. PayHub never takes custody and never stores raw card PAN.</p>
    <div class="mt-6 p-4 rounded-2xl bg-white border border-slate-200 text-sm"><strong><?php echo $registered; ?></strong><?php if($rc) echo " • $rc"; ?> • <?php echo $addr ?: 'Lagos, Nigeria'; ?> • <?php echo $hotline ?: 'hotline in footer'; ?> • <?php echo $support; ?></div>
  </div>
</section>
<div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 pb-16 space-y-8">
  <div class="bg-white rounded-3xl border border-slate-200 p-8">
    <h2 class="font-bold text-slate-900 text-lg flex items-center gap-2"><i data-lucide="shield-check" class="w-5 h-5 text-emerald-600"></i> PayHub vs Paystack</h2>
    <div class="mt-6 grid md:grid-cols-2 gap-6 text-sm">
      <div class="p-4 bg-slate-50 rounded-2xl"><h3 class="font-bold">PayHub does</h3><ul class="list-disc ml-5 mt-2 space-y-1 text-slate-600"><li>Checkout, invoices, virtual accounts UI</li><li>Collect KYB/KYC &amp; pass to Paystack</li><li>Instruct payouts (T+1 10am WAT)</li><li>Ledger, webhooks, disputes</li></ul></div>
      <div class="p-4 bg-emerald-50 rounded-2xl border border-emerald-100"><h3 class="font-bold">Paystack does (CBN-licensed)</h3><ul class="list-disc ml-5 mt-2 space-y-1 text-slate-700"><li>PCI DSS Level 1 vault &amp; tokenization</li><li>Hold funds, settle merchants</li><li>CBN reporting, AML</li><li>Chargebacks with banks</li></ul></div>
    </div>
  </div>
  <div class="bg-white rounded-3xl border border-slate-200 p-8"><h2 class="font-bold text-slate-900">1. Licensing</h2><p class="text-slate-600 mt-2 text-sm leading-relaxed">PayHub does not hold a CBN PSSP license and does not claim to. We operate as a technology provider to merchants onboarded onto Paystack’s licensed rail, under Paystack’s terms with written approval.</p><p class="text-xs text-slate-500 mt-3">Verify: <a href="https://paystack.com/compliance" class="text-indigo-600 underline">paystack.com/compliance</a></p></div>
  <div class="bg-white rounded-3xl border border-slate-200 p-8"><h2 class="font-bold text-slate-900">2. Settlement, fees, refunds</h2><ul class="list-disc ml-5 mt-3 text-sm text-slate-600 space-y-2"><li><strong>Settlement:</strong> Manual payouts default <strong>T+1 at 10:00 WAT</strong>. Automated follow Paystack schedule.</li><li><strong>Fees:</strong> Paystack fee + PayHub markup (see <a href="pricing.php" class="text-indigo-600">Pricing</a>).</li><li><strong>Expiry:</strong> Pending → failed after 360 min (6h sweep).</li><li><strong>Refunds/chargebacks:</strong> via Paystack; margin non-refundable.</li></ul></div>
  <div class="bg-white rounded-3xl border border-slate-200 p-8"><h2 class="font-bold text-slate-900">3. Security &amp; PCI</h2><p class="text-sm text-slate-600 mt-2">No PAN stored. Checkout calls Paystack hosted pages. Secrets AES-256-GCM encrypted, HTTPS+HSTS, HMAC webhooks.</p><div class="mt-4 p-3 bg-amber-50 border border-amber-200 rounded-xl text-xs text-amber-900">If an old page says “PCI DSS Level 1 Compliant” interpret as “via Paystack PCI DSS Level 1.” We do not claim direct certification.</div></div>
  <div class="bg-white rounded-3xl border border-slate-200 p-8"><h2 class="font-bold text-slate-900">4. NDPA 2023</h2><p class="text-sm text-slate-600 mt-2">Controller: <?php echo $registered; ?>, <?php echo $addr; ?>. DPO: <?php echo $support; ?>. Basis: contract + fraud prevention. Retention 7y. Rights: access/correct/delete. Complaint: ndpc.gov.ng.</p><p class="text-xs text-slate-500 mt-3"><a href="privacy.php" class="underline">Privacy</a> • <a href="terms.php" class="underline">Terms</a></p></div>
  <div class="bg-indigo-900 text-white rounded-3xl p-8"><h3 class="font-bold">Proof we are real</h3><ul class="mt-3 text-sm text-indigo-100 space-y-1"><li>• CAC: <?php echo $registered . ($rc ? " ($rc)" : ""); ?></li><li>• <?php echo $addr ?: 'address in footer'; ?></li><li>• <?php echo $hotline ?: 'hotline in footer'; ?></li></ul></div>
</div>
<?php include 'includes/footer.php'; ?>
