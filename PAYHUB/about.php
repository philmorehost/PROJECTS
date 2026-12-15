<?php
require_once 'includes/functions.php';
if (!isInstalled()) { header("Location: install/index.php"); exit; }
$pageTitle = 'About Us — '. getConfig('site_name','PayHub') .' | Corporate & Contact';
include 'includes/header.php';
$site = htmlspecialchars(getConfig('site_name','PayHub'), ENT_QUOTES,'UTF-8');
$registered = (string)getConfig('company_registered_name','');
$rc = (string)getConfig('company_rc_number','');
$tin = (string)getConfig('company_tin','');
$hotline = (string)getConfig('company_hotline','');
$addr = (string)getConfig('company_physical_address','');
$support = (string)getConfig('company_support_email', getConfig('admin_email','support@payhub.com.ng'));
?>
<section class="pt-32 pb-12 bg-slate-50">
  <div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8">
    <p class="text-xs font-bold tracking-[0.2em] text-indigo-600 uppercase mb-3">Corporate Transparency</p>
    <h1 class="text-4xl lg:text-5xl font-extrabold tracking-tight text-slate-900">About <?php echo $site; ?></h1>
    <p class="text-lg text-slate-600 mt-4 max-w-3xl">PayHub is a Nigerian payment-software platform operated by <strong><?php echo $registered ? htmlspecialchars($registered,ENT_QUOTES,'UTF-8') : $site; ?> <?php if($rc) echo '('.htmlspecialchars($rc,ENT_QUOTES,'UTF-8').')'; ?></strong>. We build checkout, invoicing and virtual-account tools. Settlement is performed by Paystack (CBN-licensed PSSP, PCI DSS Level 1).</p>
  </div>
</section>
<section class="pb-16 bg-slate-50">
  <div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 grid lg:grid-cols-3 gap-6">
    <div class="lg:col-span-2 bg-white rounded-3xl border border-slate-200 p-8 shadow-sm">
      <h2 class="text-xl font-bold text-slate-900 flex items-center gap-2"><i data-lucide="building-2" class="w-5 h-5 text-indigo-600"></i> Registered Entity</h2>
      <dl class="mt-6 space-y-1 text-sm">
        <div class="flex justify-between gap-4 py-3 border-b border-slate-100"><dt class="text-slate-500">Registered name (CAC)</dt><dd class="font-bold text-slate-900 text-right"><?php echo $registered ? htmlspecialchars($registered,ENT_QUOTES,'UTF-8') : '— update in Admin → Platform Config'; ?></dd></div>
        <div class="flex justify-between gap-4 py-3 border-b border-slate-100"><dt class="text-slate-500">RC / BN Number</dt><dd class="font-mono font-bold text-slate-900 text-right"><?php echo $rc ? htmlspecialchars($rc,ENT_QUOTES,'UTF-8') : '—'; ?></dd></div>
        <?php if($tin): ?><div class="flex justify-between gap-4 py-3 border-b border-slate-100"><dt class="text-slate-500">TIN</dt><dd class="font-mono font-bold text-right"><?php echo htmlspecialchars($tin,ENT_QUOTES,'UTF-8'); ?></dd></div><?php endif; ?>
        <div class="flex justify-between gap-4 py-3 border-b border-slate-100"><dt class="text-slate-500">Trading name</dt><dd class="font-bold text-right"><?php echo $site; ?></dd></div>
        <div class="py-3"><dt class="text-slate-500 text-sm">Physical address</dt><dd class="mt-1 font-medium text-slate-900"><?php echo $addr ? nl2br(htmlspecialchars($addr,ENT_QUOTES,'UTF-8')) : '— update in Platform Config'; ?></dd></div>
        <div class="grid grid-cols-2 gap-6 py-3">
          <div><dt class="text-slate-500 text-xs uppercase tracking-wide font-bold">Hotline</dt><dd class="mt-1 font-bold"><?php echo $hotline ? '<a href="tel:'.htmlspecialchars(preg_replace('/[^0-9+]/','',$hotline),ENT_QUOTES,'UTF-8').'" class="text-indigo-600 hover:underline">'.htmlspecialchars($hotline,ENT_QUOTES,'UTF-8').'</a>' : '—'; ?></dd></div>
          <div><dt class="text-slate-500 text-xs uppercase tracking-wide font-bold">Support email</dt><dd class="mt-1 font-bold"><a href="mailto:<?php echo htmlspecialchars($support,ENT_QUOTES,'UTF-8'); ?>" class="text-indigo-600 hover:underline"><?php echo htmlspecialchars($support,ENT_QUOTES,'UTF-8'); ?></a></dd></div>
        </div>
      </dl>
      <div class="mt-6 flex flex-wrap gap-3">
        <a href="compliance.php" class="px-5 py-3 bg-slate-900 text-white rounded-xl font-bold hover:bg-slate-800">Compliance & how funds flow</a>
        <a href="support.php" class="px-5 py-3 bg-white border border-slate-200 rounded-xl font-bold hover:bg-slate-50">Contact support</a>
      </div>
    </div>
    <div class="bg-indigo-600 text-white rounded-3xl p-8">
      <h3 class="font-bold text-lg">Why we show this</h3>
      <p class="text-indigo-100 text-sm mt-3 leading-relaxed">Nigeria’s CBN requires PSPs to be licensed. PayHub is not a bank and does not hold funds. We are a Paystack-verified software layer. Displaying CAC, address and hotline proves a real, suable entity stands behind the API.</p>
      <div class="mt-6 p-4 rounded-2xl bg-white/10 border border-white/20 text-sm"><strong>Partner model:</strong> Paystack collects, CBN settlement. PayHub instructs payouts. See <a href="terms.php" class="underline">Terms</a> &amp; <a href="privacy.php" class="underline">Privacy (NDPA 2023)</a>.</div>
      <p class="text-xs text-indigo-200 mt-6">Last updated: <?php echo date('d M Y'); ?> • Edit in Admin → Platform Config → Company identity</p>
    </div>
  </div>
</section>
<section class="pb-20 bg-white border-t border-slate-100">
  <div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 py-10">
    <h2 class="text-2xl font-bold text-slate-900">Verify us</h2>
    <p class="text-slate-600 mt-2 max-w-3xl">Visit, call or email — real addresses build trust.</p>
    <div class="mt-8 grid sm:grid-cols-3 gap-6">
      <div class="p-6 rounded-2xl border border-slate-200 text-center"><div class="w-16 h-16 rounded-full bg-slate-100 mx-auto flex items-center justify-center font-bold text-slate-600">A</div><p class="font-bold mt-3">Leadership</p><p class="text-xs text-slate-500">Add founders & LinkedIn in about.php</p></div>
      <div class="p-6 rounded-2xl border border-dashed border-slate-300 text-center text-slate-400">Add team member</div>
      <div class="p-6 rounded-2xl bg-slate-50 border border-slate-200"><h4 class="font-bold text-slate-900">Contact</h4><ul class="text-sm text-slate-600 mt-3 space-y-2"><li>• <?php echo $addr ? htmlspecialchars($addr,ENT_QUOTES,'UTF-8') : 'address in footer'; ?></li><li>• <?php echo $hotline ? htmlspecialchars($hotline,ENT_QUOTES,'UTF-8') : 'hotline in footer'; ?></li><li>• <?php echo htmlspecialchars($support,ENT_QUOTES,'UTF-8'); ?></li></ul></div>
    </div>
  </div>
</section>
<?php include 'includes/footer.php'; ?>
