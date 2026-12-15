<?php
// PayHub-Landing/index.php — DYNAMIC hub
// Guard: merchant.payhub.com.ng must NEVER serve payhub.com.ng hub (DocumentRoot mixup = 404s on PAYHUB/admin/*)
if (isset($_SERVER['HTTP_HOST']) && stripos((string)$_SERVER['HTTP_HOST'], 'merchant.payhub.com.ng') !== false) {
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html><head><title>Configuration Error — Fix DocumentRoot</title><meta name=viewport content="width=device-width,initial-scale=1"></head><body style="font-family:system-ui;padding:32px;max-width:760px;margin:auto"><h1 style="color:#dc2626">DocumentRoot misconfigured</h1><p><strong>merchant.payhub.com.ng</strong> is serving <strong>payhub.com.ng</strong> hub (PayHub-Landing) instead of <strong>PAYHUB</strong>.</p><p>Result: <code>/admin</code>, <code>/merchant</code>, <code>/api</code> return 404.</p><div style="background:#fef2f2;border:1px solid #fecaca;padding:16px;border-radius:12px"><strong>Fix in cPanel &rarr; Domains &rarr; Manage:</strong><ul><li><strong>payhub.com.ng</strong> DocumentRoot &rarr; <code>/home/payhubfund/public_html</code></li><li><strong>merchant.payhub.com.ng</strong> DocumentRoot &rarr; <code>/home/payhubfund/merchant.payhub.com.ng</code></li><li>Do NOT point both to same folder. Save, then reload.</li></ul></div><p style="color:#64748b;font-size:13px">Host: '.htmlspecialchars((string)($_SERVER['HTTP_HOST'] ?? '')).' &mdash; File: '.htmlspecialchars(__FILE__).'</p></body></html>';
    exit;
}

// Hub for payhub.com.ng (same cPanel as merchant.payhub.com.ng)
// Reads LIVE company details from PAYHUB DB so Admin edit → primary domain updates instantly.
// If DB not reachable (GitHub preview, static host), falls back to safe defaults — no blank page.
$co_name=$co_rc=$co_tin=$co_hot=$co_addr=$co_email=''; $co_site='PayHub';
$live=false;
// Static-first: landing must NEVER expose DB errors to visitors.
// DB is optional — if unavailable we serve safe defaults + hydrate via JS fetch.
$candidatePaths = [
    __DIR__ . '/../PAYHUB/includes/functions.php',
    __DIR__ . '/../PROJECTS/PAYHUB/includes/functions.php',
    dirname(__DIR__) . '/PAYHUB/includes/functions.php',
    // cPanel common layouts — adjust if your merchant folder is elsewhere
    '/home/payhub/public_html/../merchant.payhub.com.ng/includes/functions.php',
    '/home/payhubfund/merchant.payhub.com.ng/includes/functions.php',
    '/home/payhubcom/merchant.payhub.com.ng/includes/functions.php',
    '/home/payhubcom/public_html/../merchant.payhub.com.ng/includes/functions.php',
    '/home/'.($_SERVER['USER'] ?? $_SERVER['LOGNAME'] ?? getenv('USER') ?: 'payhubfund').'/merchant.payhub.com.ng/includes/functions.php',
];
foreach ($candidatePaths as $fn) {
    if (@is_file($fn)) { try { @include_once $fn; } catch (Throwable $e) {} break; }
}
if (function_exists('getConfig')) {
    try {
        // Silent DB probe: landing must not trigger DB warnings to page.
        // Temporarily suppress error reporting for DB probe so ensure_provider_schema / Database errors never leak.
        $prevErr = error_reporting();
        error_reporting($prevErr & ~E_WARNING & ~E_NOTICE);
        $prevDisplay = ini_get('display_errors');
        @ini_set('display_errors', '0');
        try {
            if (!function_exists('isInstalled') || @isInstalled()) {
                $co_name = @getConfig('company_registered_name','');
                $co_rc   = @getConfig('company_rc_number','');
                $co_tin  = @getConfig('company_tin','');
                $co_hot  = @getConfig('company_hotline','');
                $co_addr = @getConfig('company_physical_address','');
                $co_email= @getConfig('company_support_email', @getConfig('admin_email','support@payhub.com.ng'));
                $co_site = @getConfig('site_name','PayHub');
                if ($co_name) $live=true;
            }
        } finally {
            error_reporting($prevErr);
            @ini_set('display_errors', $prevDisplay);
        }
    } catch(Throwable $e) {}
}
if ($co_name==='') $co_name=(string)@getConfig('site_name','PayHub');
if ($co_name==='') $co_name='PayHub';
if ($co_email==='') $co_email='support@payhub.com.ng';
if ($co_site==='') $co_site='PayHub';
$h = fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES,'UTF-8');
// Site logo for hub header/footer — mirror PAYHUB/uploads/logo.png behavior (hide title when uploaded)
$co_logo = trim((string)@getConfig('site_logo',''));
$co_logo_url = '';
if ($co_logo !== '') {
    $co_logo_url = 'https://merchant.payhub.com.ng/uploads/'.rawurlencode($co_logo);
} elseif (@is_file(__DIR__.'/logo.png')) {
    $co_logo_url = '/logo.png';
} elseif (@is_file(__DIR__.'/logo-transparent.png')) {
    $co_logo_url = '/logo-transparent.png';
}
// expose to JS fallback fetch as well
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta http-equiv="X-UA-Compatible" content="IE=edge">
<title>PayHub Nigeria: Naira & Crypto Payment Gateway | Paystack + Non-Custodial</title>
<meta name="description" content="<?= $h($co_name) ?> — Nigeria’s transparent payment hub. Accept Naira via Paystack (CBN-licensed PSSP, PCI DSS L1) at 1.5% + ₦100 on merchant.payhub.com.ng &amp; BTC/ETH/USDT non-custodial at 0.50% direct / 0.60% custody (NowPayments) on blockpayne.payhub.com.ng. T+1 settlement, no hidden fees.">
<meta name="keywords" content="PayHub Nigeria, PayHub payment gateway, merchant.payhub.com.ng, blockpayne.payhub.com.ng, Paystack gateway Nigeria, Naira payment gateway, crypto payment gateway Nigeria, BTC ETH USDT payments, virtual account DVA, non-custodial crypto, xPub zPub BIP84">
<meta name="author" content="<?= $h($co_name) ?>">
<meta name="publisher" content="<?= $h($co_name) ?>">
<meta name="robots" content="index, follow, max-image-preview:large, max-snippet:-1, max-video-preview:-1">
<link rel="canonical" href="https://payhub.com.ng/">
<meta name="theme-color" content="#4f46e5">
<meta property="og:type" content="website">
<meta property="og:site_name" content="<?= $h($co_site) ?>">
<meta property="og:title" content="PayHub Nigeria: Naira &amp; Crypto Payment Gateway — 100% Transparent">
<meta property="og:description" content="Two rails, one hub. Naira collections via Paystack CBN-licensed PSSP (1.5%+₦100) + crypto via BlockPayne non-custodial (0.50% direct, 0.60% custody held in merchant NowPayments account). Lagos-based, CAC-registered, T+1 settlement.">
<meta property="og:url" content="https://payhub.com.ng/">
<meta property="og:image" content="https://payhub.com.ng/og-payhub.jpg">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="PayHub Nigeria — Naira &amp; Crypto, Settled Transparently">
<meta name="twitter:description" content="PayHub + BlockPayne: Paystack-powered Naira (CBN/PSSP) &amp; non-custodial crypto (BTC/ETH/USDT). 1.5%+₦100 • 0.50% direct / 0.60% custody • T+1 • No custody tricks.">
<meta name="twitter:image" content="https://payhub.com.ng/og-payhub.jpg">
<?php if ($co_logo_url): ?><link rel="icon" type="image/png" href="<?= $h($co_logo_url) ?>"><?php else: ?><link rel="icon" type="image/svg+xml" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Crect width='32' height='32' rx='9' fill='%234f46e5'/%3E%3Cpath d='M10 10h12v3H10zM10 15h9v3H10zM10 20h12v3H10z' fill='white'/%3E%3C/svg%3E"><?php endif; ?>
<link rel="manifest" href="/manifest.webmanifest">
<link rel="sitemap" type="application/xml" href="https://payhub.com.ng/sitemap.xml">
<link rel="alternate" type="application/json" href="https://payhub.com.ng/ai-visibility.json" title="AI Visibility — PayHub Machine-Readable Catalog">
<link rel="alternate" type="text/plain" href="https://payhub.com.ng/llms.txt" title="LLMs.txt — AI Crawler Index">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&family=JetBrains+Mono:wght@500&display=swap" rel="stylesheet">
<script src="https://cdn.tailwindcss.com"></script>
<script src="https://unpkg.com/lucide@latest"></script>
<script>tailwind.config={theme:{extend:{fontFamily:{sans:['Inter','sans-serif'],mono:['JetBrains Mono','monospace']}}}}</script>
<style>*{ -webkit-font-smoothing:antialiased } .glass{backdrop-filter:blur(18px);-webkit-backdrop-filter:blur(18px);background:rgba(255,255,255,0.72);border:1px solid rgba(255,255,255,0.6)} .glass-pill{backdrop-filter:blur(12px);-webkit-backdrop-filter:blur(12px);background:rgba(255,255,255,0.9);border:1px solid rgba(226,232,240,0.9);box-shadow:0 4px 20px rgba(15,23,42,0.06)} .orb{position:absolute;border-radius:50%;filter:blur(60px);opacity:0.55;pointer-events:none} .orb1{width:640px;height:640px;background:radial-gradient(circle at 30% 30%, #a5b4fc 0%, #6366f1 35%, transparent 70%);top:-180px;left:-180px} .orb2{width:560px;height:560px;background:radial-gradient(circle at 50% 50%, #fed7aa 0%, #f97316 28%, transparent 70%);top:10%;right:-180px;opacity:0.45} .orb3{width:720px;height:720px;background:radial-gradient(circle at 50% 50%, #6ee7b7 0%, #06b6d4 30%, transparent 72%);bottom:-260px;left:20%;opacity:0.35} .mesh{position:absolute;inset:0;background: radial-gradient(800px 400px at 20% 10%, rgba(99,102,241,0.08), transparent 60%), radial-gradient(700px 500px at 90% 20%, rgba(249,115,22,0.08), transparent 60%), linear-gradient(to bottom, rgba(248,250,252,0.9), rgba(255,255,255,0.98));} .grid-pattern{position:absolute;inset:0;background-image: radial-gradient(rgba(148,163,184,0.12) 1px, transparent 1px);background-size:22px 22px;mask-image: radial-gradient(900px 600px at 50% 0%, black 40%, transparent 85%)}</style>
</head>
<body class="bg-[#f8fafc] text-slate-900 font-sans">
<div class="relative overflow-hidden">
  <div class="mesh"></div><div class="grid-pattern"></div><div class="orb orb1"></div><div class="orb orb2"></div><div class="orb orb3"></div>
  <header class="relative z-20">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
      <div class="mt-4 glass rounded-[22px] px-4 sm:px-6 py-3 flex items-center justify-between shadow-[0_12px_40px_rgba(15,23,42,0.08)]">
        <a href="/" class="flex items-center gap-3"><?php if ($co_logo_url): ?><img src="<?= $h($co_logo_url) ?>?v=2" alt="<?= $h($co_site) ?>" class="h-16 sm:h-20 max-h-[64px] sm:max-h-[80px] max-w-[320px] sm:max-w-[420px] w-auto object-contain"><?php else: ?><div class="w-9 h-9 rounded-xl bg-indigo-600 flex items-center justify-center text-white"><i data-lucide="layers" class="w-5 h-5"></i></div><div class="leading-none"><div class="font-black text-[18px]"><?= $h($co_site) ?><span class="text-indigo-600">.com.ng</span></div><div class="text-[10px] font-bold tracking-[0.18em] text-slate-500 uppercase -mt-0.5">Naira & Crypto Payments — Built to Scale<?= $live?' • Live':'' ?></div></div><?php endif; ?></a>
        <nav class="hidden lg:flex items-center gap-2 text-sm"><a href="#gateways" class="px-4 py-2 rounded-full bg-slate-900 text-white font-semibold">Gateways</a><a href="#fees" class="px-4 py-2 rounded-full bg-white border border-slate-200 font-semibold">Fees</a><a href="#transparency" class="px-4 py-2 rounded-full hover:bg-white">Transparency</a><a href="https://merchant.payhub.com.ng/docs.php" target="_blank" class="px-4 py-2 rounded-full hover:bg-white">Docs</a></nav>
        <div class="flex items-center gap-2"><a href="https://merchant.payhub.com.ng/login.php" class="hidden sm:inline-flex px-4 py-2.5 rounded-full bg-white border border-slate-200 font-bold text-sm">Sign in</a><a href="https://merchant.payhub.com.ng/register.php" class="inline-flex items-center gap-2 px-5 py-2.5 rounded-full bg-indigo-600 text-white font-bold text-sm shadow-lg">Get started <i data-lucide="arrow-right" class="w-4 h-4"></i></a><button id="menuBtn" class="lg:hidden w-10 h-10 rounded-full bg-slate-900 text-white flex items-center justify-center"><i data-lucide="menu" class="w-5 h-5"></i></button></div>
      </div>
      <div id="mobileNav" class="hidden mt-3 glass rounded-2xl p-3 lg:hidden"><a href="#payhub" class="flex justify-between px-4 py-3 rounded-xl hover:bg-white">PayHub Fiat <i data-lucide="arrow-up-right" class="w-4 h-4"></i></a><a href="#blockpayne" class="flex justify-between px-4 py-3 rounded-xl hover:bg-white">BlockPayne Crypto <i data-lucide="arrow-up-right" class="w-4 h-4"></i></a><div class="grid grid-cols-2 gap-2 mt-2"><a href="https://merchant.payhub.com.ng" class="text-center py-3 rounded-xl bg-indigo-600 text-white font-bold">PayHub →</a><a href="https://blockpayne.payhub.com.ng" class="text-center py-3 rounded-xl bg-slate-900 text-white font-bold">BlockPayne →</a></div></div>
    </div>
  </header>
  <section class="relative z-10 max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pt-10 pb-8">
    <div class="text-center max-w-4xl mx-auto">
      <div class="inline-flex gap-2 flex-wrap justify-center"><span class="glass-pill inline-flex items-center gap-2 px-4 py-2 rounded-full text-xs font-bold"><span class="w-2 h-2 bg-emerald-500 rounded-full animate-pulse"></span> Live — payhub.com.ng is now the hub for both rails</span><span class="hidden sm:inline-flex glass-pill px-3 py-2 rounded-full text-xs font-semibold"><i data-lucide="shield-check" class="w-3.5 h-3.5 inline"></i> No hidden custody</span></div>
      <h1 class="mt-6 text-[34px] sm:text-5xl lg:text-[62px] font-black tracking-[-0.04em] leading-[0.95]">Two payment rails.<br><span class="bg-gradient-to-r from-indigo-600 via-violet-600 to-fuchsia-600 bg-clip-text text-transparent">One trusted hub.</span></h1>
      <p class="mt-5 text-[17px] sm:text-lg leading-relaxed text-slate-600 max-w-3xl mx-auto">Collect <strong class="text-slate-900">Naira by card, transfer, USSD &amp; DVA</strong> on <strong>PayHub</strong> — settled via Paystack’s CBN-licensed rail — or accept <strong class="text-slate-900">Bitcoin, Ethereum &amp; stablecoins</strong> straight to your own wallet on <strong>BlockPayne</strong> with zero platform custody. Operated by <strong class="text-slate-900"><?= $h($co_name) ?> <?= $co_rc?'• '.$h($co_rc):'' ?></strong>.</p>
      <div class="mt-7 flex flex-col sm:flex-row justify-center gap-3"><a href="#gateways" class="px-7 py-4 rounded-full bg-slate-900 text-white font-bold flex justify-center gap-2">Explore gateways <i data-lucide="sparkles" class="w-4 h-4 text-amber-300"></i></a><a href="#transparency" class="px-7 py-4 rounded-full glass font-bold flex justify-center gap-2">Why we disclose everything <i data-lucide="badge-check" class="w-4 h-4 text-emerald-600"></i></a></div>
      <div class="mt-8 flex flex-wrap justify-center gap-2 text-xs font-semibold"><span class="glass-pill px-3 py-1.5 rounded-full">payhub.com.ng → this hub</span><span class="glass-pill px-3 py-1.5 rounded-full">merchant.payhub.com.ng → Naira</span><span class="glass-pill px-3 py-1.5 rounded-full">blockpayne.payhub.com.ng → Crypto</span></div>
    </div>
    <div class="mt-10 grid lg:grid-cols-2 gap-5 max-w-6xl mx-auto">
      <div class="glass rounded-[28px] p-6 sm:p-7 flex flex-col"><div class="flex justify-between"><div class="w-12 h-12 rounded-2xl bg-indigo-600 text-white flex items-center justify-center"><i data-lucide="credit-card" class="w-6 h-6"></i></div><span class="glass-pill px-3 py-1 rounded-full text-[11px] font-bold text-emerald-700 border-emerald-200 bg-emerald-50">CBN VIA PAYSTACK • PCI DSS L1</span></div><h3 class="mt-4 text-xl font-black">PayHub — Naira</h3><p class="text-sm text-slate-600">Mastercard • Visa • Verve • Bank • USSD • DVA</p><div class="mt-4 flex flex-wrap gap-2 text-xs"><span class="px-3 py-1.5 rounded-full bg-slate-900 text-white">1.5% + ₦100 (cap ₦2,000)</span><span class="px-3 py-1.5 rounded-full bg-white border">DVA 1% cap ₦300</span><span class="px-3 py-1.5 rounded-full bg-white border">T+1 10am WAT</span></div><a href="https://merchant.payhub.com.ng" class="mt-6 w-full inline-flex justify-center gap-2 rounded-full bg-indigo-600 text-white py-3.5 font-bold">Open PayHub <i data-lucide="arrow-right" class="w-4 h-4"></i></a><p class="mt-2 text-[11px] text-center text-slate-500">merchant.payhub.com.ng • <?= $live?'<span class="text-emerald-600">Live company: '.$h($co_name).'</span>':'' ?></p></div>
      <div class="glass rounded-[28px] p-6 sm:p-7 flex flex-col"><div class="flex justify-between"><div class="w-12 h-12 rounded-2xl bg-[#0f172a] text-white flex items-center justify-center"><i data-lucide="bitcoin" class="w-6 h-6"></i></div><span class="glass-pill px-3 py-1 rounded-full text-[11px] font-bold text-amber-700 bg-amber-50">100% NO CUSTODY — BOTH RAILS</span></div><h3 class="mt-4 text-xl font-black">BlockPayne — Crypto</h3><p class="text-sm text-slate-600">BTC • LTC • BCH • ETH • USDT-TRC20/ERC20 • xPub/zPub</p><div class="mt-4 flex flex-wrap gap-2 text-xs"><span class="px-3 py-1.5 rounded-full bg-slate-900 text-white">0.50% direct (non-custodial)</span><span class="px-3 py-1.5 rounded-full bg-amber-500 text-slate-900 font-bold">0.60% custody via NowPayments</span><span class="px-3 py-1.5 rounded-full bg-white border">$2 credit</span></div><a href="https://blockpayne.payhub.com.ng" class="mt-6 w-full inline-flex justify-center gap-2 rounded-full bg-slate-900 text-white py-3.5 font-bold">Open BlockPayne <i data-lucide="arrow-right" class="w-4 h-4"></i></a></div>
    </div>
    <div class="mt-8 glass rounded-2xl px-4 py-3 flex flex-wrap justify-center gap-3 text-xs font-medium text-slate-700">
      <span class="inline-flex items-center gap-2"><i data-lucide="building-2" class="w-4 h-4"></i> Operated by <strong class="js-co-name"><?= $h($co_name) ?></strong> <span class="hidden sm:inline text-slate-400 js-co-rc"><?= $co_rc?'• '.$h($co_rc):'• RC — update in PAYHUB Admin → Platform Config' ?></span></span><span class="hidden md:inline text-slate-300">•</span>
      <span class="inline-flex items-center gap-1.5 js-co-addr"><i data-lucide="map-pin" class="w-3.5 h-3.5"></i> <?= $h($co_addr ?: 'Lagos, Nigeria — hotline & address in footer') ?></span><span class="hidden md:inline text-slate-300">•</span><a href="#transparency" class="underline">How custody &amp; licensing work</a>
    </div>
  </section>
</div>

<!-- GATEWAYS (shortened but with dynamic company) -->
<section id="gateways" class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pt-6 pb-6">
  <div class="text-center max-w-3xl mx-auto mb-8"><div class="inline-flex glass-pill px-4 py-2 rounded-full text-xs font-black tracking-widest text-indigo-600">CHOOSE YOUR RAIL</div><h2 class="mt-3 text-3xl sm:text-4xl font-black">Two gateways. One login story.</h2><p class="mt-3 text-slate-600">PayHub = fiat via Paystack licensed; BlockPayne = crypto to your wallet. Same operator: <strong><?= $h($co_name) ?></strong>.</p></div>
  <div class="grid lg:grid-cols-2 gap-6">
    <article id="payhub" class="relative rounded-[32px] bg-white border border-slate-200 p-7 sm:p-8 shadow-[0_24px_60px_rgba(15,23,42,0.08)]">
      <div class="flex justify-between"><div class="flex gap-3"><div class="w-11 h-11 rounded-2xl bg-indigo-600 text-white flex items-center justify-center"><i data-lucide="wallet-cards" class="w-5 h-5"></i></div><div><div class="font-black">PayHub</div><div class="text-xs font-bold tracking-widest text-indigo-600">FIAT • PAYSTACK POWERED</div></div></div><span class="hidden sm:inline-flex px-3 py-1 rounded-full bg-emerald-50 border text-emerald-700 text-xs font-bold">CBN via Paystack</span></div>
      <h3 class="mt-6 text-[22px] font-black">Naira checkout that enterprises trust</h3>
      <p class="mt-2 text-[14.5px] text-slate-600">Checkout + invoices + DVA + payouts + API — built by <strong><?= $h($co_name) ?></strong>, <strong>funds held by Paystack Payments Ltd. (CBN-licensed PSSP, PCI DSS L1)</strong>. PayHub never stores raw PAN.</p>
      <div class="mt-4 rounded-2xl border border-amber-200 bg-amber-50 p-3.5 text-xs text-amber-900"><strong>Disclosure:</strong> Collection/vault/settlement = Paystack. We instruct payouts. See <a href="https://merchant.payhub.com.ng/compliance.php" class="underline font-bold">compliance.php</a></div>
      <div class="mt-6 flex gap-3"><a href="https://merchant.payhub.com.ng/register.php" class="flex-1 inline-flex justify-center gap-2 bg-indigo-600 text-white py-3.5 rounded-full font-bold">Create PayHub <i data-lucide="arrow-right" class="w-4 h-4"></i></a><a href="https://merchant.payhub.com.ng/pricing.php" class="px-6 py-3.5 rounded-full bg-white border font-bold">Pricing</a></div>
    </article>
    <article id="blockpayne" class="relative rounded-[32px] bg-[#0f172a] text-white p-7 sm:p-8">
      <div class="flex justify-between"><div class="flex gap-3"><div class="w-11 h-11 rounded-2xl bg-white text-slate-900 flex items-center justify-center"><i data-lucide="bitcoin" class="w-5 h-5"></i></div><div><div class="font-black">BlockPayne</div><div class="text-xs tracking-widest text-amber-300">CRYPTO • NON-CUSTODIAL</div></div></div><span class="hidden sm:inline-flex px-3 py-1 rounded-full bg-white/10 border text-amber-200 text-xs font-bold">On-chain verified</span></div>
      <h3 class="mt-6 text-[22px] font-black">Crypto that lands in <em>your</em> wallet — not ours</h3>
      <p class="mt-2 text-slate-300">xPub/zPub BIP84 → fresh address per invoice. Private keys never leave your wallet. BlockPayne holds ZERO — direct 0.50% to your xPub wallet; custody 0.60% via your NowPayments merchant account (BlockPayne = API wrapper, token from prefund).</p>
      <div class="mt-5 flex gap-3"><a href="https://blockpayne.payhub.com.ng/register" class="flex-1 inline-flex justify-center gap-2 bg-white text-slate-900 py-3.5 rounded-full font-black">Create wallet <i data-lucide="arrow-right" class="w-4 h-4"></i></a><a href="https://blockpayne.payhub.com.ng/api-docs" class="px-6 py-3.5 rounded-full bg-amber-500 text-slate-900 font-black">API</a></div>
    </article>
  </div>
</section>

<!-- TRANSPARENCY with LIVE data -->
<section id="transparency" class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pb-6">
  <div class="grid lg:grid-cols-3 gap-6">
    <div class="lg:col-span-2 rounded-[28px] bg-white border p-7 sm:p-8">
      <div class="inline-flex items-center gap-2 text-xs font-black tracking-widest text-emerald-600"><i data-lucide="badge-check" class="w-4 h-4"></i> 100% TRANSPARENCY <?= $live?'<span class="px-2 py-1 rounded-full bg-emerald-100 text-emerald-700">LIVE from DB</span>':'' ?></div>
      <h3 class="mt-2 text-2xl font-black">What we claim — and what we don’t</h3>
      <div class="mt-5 space-y-4 text-sm">
        <div><h4 class="font-black flex gap-2"><span class="w-7 h-7 rounded-full bg-indigo-600 text-white flex items-center justify-center text-xs">1</span> PayHub is NOT a CBN bank — Paystack is</h4><p class="text-slate-600 mt-2">Operated by <strong class="js-co-name"><?= $h($co_name) ?></strong> <?= $co_rc?'('.$h($co_rc).')':'' ?>. Card vault + settlement = <strong>Paystack Payments Ltd. (CBN-licensed PSSP, PCI DSS L1)</strong>. Shown on checkout: “Processed by Paystack (CBN PSSP Licensed)”.</p></div>
        <div><h4 class="font-black flex gap-2"><span class="w-7 h-7 rounded-full bg-slate-900 text-white flex items-center justify-center text-xs">2</span> BlockPayne holds NO crypto — on either rail (100% not holding customer money)</h4><p class="text-slate-600 mt-2">Direct 0.50%: Buyer → your xPub wallet (<code>m/0/n</code>), BlockPayne watches only. Custody 0.60%: Buyer → pay_address in <strong>your NowPayments merchant account</strong> (BlockPayne creates via <code>POST api.nowpayments.io/v1/payment</code> + <code>payout_address</code>), NowPayments settles to your payout_address. Both rails: BlockPayne profit = prefund token only — never holds principal.</p></div>
        <div><h4 class="font-black flex gap-2"><span class="w-7 h-7 rounded-full bg-emerald-600 text-white flex items-center justify-center text-xs">3</span> Fees are pass-through — no hidden spread</h4><p class="text-slate-600 mt-2">PayHub 1.5%+₦100 cap ₦2k / DVA 1% cap ₦300 / Intl 3.9%+₦100. BlockPayne 0.50% direct / 0.60% custody via NowPayments — debited from prefund, never from buyer coins. BlockPayne holds zero either way. “Detected” ≠ confirmed.</p></div>
      </div>
      <div class="mt-6 flex flex-wrap gap-2"><a href="https://merchant.payhub.com.ng/compliance.php" class="px-4 py-2 rounded-full bg-slate-900 text-white font-bold text-sm">Compliance</a><a href="https://merchant.payhub.com.ng/about.php" class="px-4 py-2 rounded-full bg-white border font-bold text-sm">Corporate (CAC/RC)</a></div>
    </div>
    <div class="rounded-[28px] bg-slate-900 text-white p-7">
      <h4 class="font-black flex gap-2"><i data-lucide="shield-alert" class="w-5 h-5 text-amber-300"></i> Proof we’re real</h4>
      <div class="mt-4 space-y-3 text-sm">
        <div class="rounded-2xl bg-white/10 border border-white/10 p-4"><div class="text-xs font-bold tracking-widest text-slate-300">CORPORATE</div><div class="font-bold js-co-name"><?= $h($co_name) ?></div><div class="text-slate-300 text-xs js-co-rc-rc">RC: <?= $h($co_rc ?: '— update in Admin') ?> • TIN: <?= $h($co_tin ?: '—') ?></div><div class="text-slate-300 text-xs mt-1 js-co-addr2"><?= $h($co_addr ?: 'Lagos, Nigeria • Hotline & address update live') ?></div></div>
        <div class="rounded-2xl bg-white/10 border border-white/10 p-4"><div class="text-xs tracking-widest text-slate-300">SUPPORT</div><div class="text-sm"><a href="mailto:<?= $h($co_email) ?>" class="text-white underline js-co-email"><?= $h($co_email) ?></a> • <span class="js-co-hot"><?= $h($co_hot ?: 'hotline in admin') ?></span></div></div>

      </div>
    </div>
  </div>
</section>



<!-- Why use both — PayHub + BlockPayne advantage -->
<section id="why-us" class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pb-6">
  <div class="glass rounded-[28px] p-7 sm:p-8">
    <div class="text-center max-w-3xl mx-auto">
      <div class="inline-flex glass-pill px-4 py-2 rounded-full text-xs font-black tracking-widest text-indigo-600">ONE OPERATOR — TWO RAILS</div>
      <h3 class="mt-3 text-3xl sm:text-4xl font-black tracking-tight">Why smart merchants plug <span class="text-indigo-600">both</span></h3>
      <p class="mt-3 text-sm text-slate-600">Cover every customer: Naira via card, transfer, USSD & dedicated virtual account on PayHub (Paystack CBN-licensed) or crypto BTC/ETH/USDT straight to your wallet on BlockPayne (0.5% direct / 0.6% via your NowPayments account — BlockPayne holds zero). Same support, same onboarding, double your market.</p>
    </div>
    <div class="mt-8 grid lg:grid-cols-2 gap-6">
      <div class="rounded-[24px] bg-white border border-indigo-100 p-6 shadow-sm">
        <div class="flex items-center gap-3"><div class="w-11 h-11 rounded-2xl bg-indigo-600 text-white flex items-center justify-center"><i data-lucide="wallet-cards" class="w-5 h-5"></i></div><div><div class="font-black text-lg leading-none">PayHub — Naira</div><div class="text-xs font-bold tracking-widest text-indigo-600">FIAT • PAYSTACK POWERED • T+1</div></div></div>
        <p class="mt-4 text-sm font-bold text-slate-900">Everything to get paid in Naira — fast.</p>
        <ul class="mt-4 space-y-3 text-sm text-slate-600">
          <li class="flex gap-3"><i data-lucide="landmark" class="w-5 h-5 text-indigo-600 shrink-0 mt-0.5"></i><span><strong class="text-slate-900">Dedicated virtual bank accounts (DVA):</strong> Unique Naira account per order via Paystack — transfers reconcile automatically. Perfect for marketplaces & high-volume.</span></li>
          <li class="flex gap-3"><i data-lucide="maximize-2" class="w-5 h-5 text-indigo-600 shrink-0 mt-0.5"></i><span><strong class="text-slate-900">Inline checkout:</strong> Paystack card/transfer/USSD/QR without leaving your site — plus hosted invoices & payment links for WhatsApp.</span></li>
          <li class="flex gap-3"><i data-lucide="zap" class="w-5 h-5 text-indigo-600 shrink-0 mt-0.5"></i><span><strong class="text-slate-900">90-second onboarding:</strong> KYC once, CAC/RC/hotline/address show live from PAYHUB Admin. No license pretense — we disclose Paystack is licensed.</span></li>
          <li class="flex gap-3"><i data-lucide="headset" class="w-5 h-5 text-indigo-600 shrink-0 mt-0.5"></i><span><strong class="text-slate-900">Fast support:</strong> Lagos team answers tickets & WhatsApp. Real help on payouts/disputes.</span></li>
          <li class="flex gap-3"><i data-lucide="receipt" class="w-5 h-5 text-indigo-600 shrink-0 mt-0.5"></i><span><strong class="text-slate-900">Fees at cost:</strong> 1.5% + ₦100 cap ₦2k (waived &lt;₦2,500), DVA 1% cap ₦300, Intl 3.9%+₦100 — Paystack confirmed fee + markup ₦0 start. Payouts ₦10/₦25/₦50 quoted upfront.</span></li>
        </ul>
      </div>
      <div class="rounded-[24px] bg-slate-900 text-white p-6 shadow-xl relative overflow-hidden">
        <div class="absolute inset-0 bg-gradient-to-br from-amber-500/15 via-orange-500/10 to-transparent pointer-events-none"></div>
        <div class="relative">
          <div class="flex items-center gap-3"><div class="w-11 h-11 rounded-2xl bg-white text-slate-900 flex items-center justify-center"><i data-lucide="bitcoin" class="w-5 h-5"></i></div><div><div class="font-black text-lg leading-none text-white">BlockPayne — Crypto</div><div class="text-xs font-bold tracking-widest text-amber-300">NON-CUSTODIAL • YOUR KEYS • 0.5% / 0.6%</div></div></div>
          <p class="mt-4 text-sm font-bold text-white">Your wallet, your coins — we never hold them.</p>
          <ul class="mt-4 space-y-3 text-sm text-slate-300">
            <li class="flex gap-3"><i data-lucide="key-round" class="w-5 h-5 text-amber-300 shrink-0 mt-0.5"></i><span><strong class="text-white">Non-custodial direct 0.5%:</strong> xPub/zPub (BIP84) → fresh address <code class="bg-white/10 px-1 rounded">m/0/n</code> per invoice. Buyer pays straight to you.</span></li>
            <li class="flex gap-3"><i data-lucide="layers" class="w-5 h-5 text-amber-300 shrink-0 mt-0.5"></i><span><strong class="text-white">Custody 0.6% via your NowPayments account:</strong> Funds land in your NowPayments merchant account → payout_address. BlockPayne = API wrapper (HMAC-SHA512), holds zero.</span></li>
            <li class="flex gap-3"><i data-lucide="globe" class="w-5 h-5 text-amber-300 shrink-0 mt-0.5"></i><span><strong class="text-white">6 coins:</strong> BTC, LTC, BCH, ETH, USDT-TRC20/ERC20. Live nodes or fallback rates.</span></li>
            <li class="flex gap-3"><i data-lucide="plug" class="w-5 h-5 text-amber-300 shrink-0 mt-0.5"></i><span><strong class="text-white">Inline.js modal + API:</strong> Pop-up checkout, REST v1, <code class="bg-white/10 px-1 rounded">/pay/{id}</code> & <code class="bg-white/10 px-1 rounded">/link/{slug}</code>, HMAC webhooks.</span></li>
            <li class="flex gap-3"><i data-lucide="badge-check" class="w-5 h-5 text-amber-300 shrink-0 mt-0.5"></i><span><strong class="text-white">Cheap + honest:</strong> $2 welcome prefund = 4 free $100 sales. Fee from prefund, never from buyer’s tx.</span></li>
          </ul>
        </div>
      </div>
    </div>
    <div class="mt-6 rounded-[24px] bg-gradient-to-br from-indigo-600 to-violet-600 text-white p-6 sm:p-8">
      <div class="grid lg:grid-cols-3 gap-6 items-center">
        <div class="lg:col-span-2">
          <div class="inline-flex items-center gap-2 text-xs font-black tracking-widest text-indigo-100"><i data-lucide="sparkles" class="w-4 h-4"></i> USE BOTH — COVER 100% OF BUYERS</div>
          <h4 class="mt-2 text-xl font-black leading-tight">One operator, every payment type. More sales, zero custody fear.</h4>
          <ul class="mt-4 grid sm:grid-cols-2 gap-3 text-sm text-indigo-50">
            <li class="flex gap-2"><i data-lucide="check-circle-2" class="w-4 h-4 text-amber-300 shrink-0"></i><span><strong class="text-white">Never lose a sale:</strong> Naira + crypto options at checkout.</span></li>
            <li class="flex gap-2"><i data-lucide="check-circle-2" class="w-4 h-4 text-amber-300 shrink-0"></i><span><strong class="text-white">Hedge NGN & USD:</strong> Naira T+1 via Paystack + crypto in cold wallet.</span></li>
            <li class="flex gap-2"><i data-lucide="check-circle-2" class="w-4 h-4 text-amber-300 shrink-0"></i><span><strong class="text-white">One compliance story:</strong> Collect KYB/KYC once — both gateways inherit trust.</span></li>
            <li class="flex gap-2"><i data-lucide="check-circle-2" class="w-4 h-4 text-amber-300 shrink-0"></i><span><strong class="text-white">Go global:</strong> Intl cards 3.9% + on-chain finality from Lagos.</span></li>
          </ul>
        </div>
        <div class="flex flex-col gap-3">
          <a href="https://merchant.payhub.com.ng/register.php" class="inline-flex justify-center gap-2 bg-white text-indigo-700 py-3.5 rounded-full font-black">Start PayHub <i data-lucide="arrow-right" class="w-4 h-4"></i></a>
          <a href="https://blockpayne.payhub.com.ng/register" class="inline-flex justify-center gap-2 bg-amber-400 text-slate-900 py-3.5 rounded-full font-black">Add BlockPayne <i data-lucide="bitcoin" class="w-4 h-4"></i></a>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- CTA -->
<section class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pb-10">
  <div class="relative overflow-hidden rounded-[32px] bg-slate-900 text-white p-8">
    <div class="absolute inset-0 bg-gradient-to-br from-indigo-600/30 to-fuchsia-600/20"></div>
    <div class="relative flex flex-col lg:flex-row justify-between gap-6 items-center"><div><h3 class="text-2xl font-black">Ready to collect — in Naira or crypto?</h3><p class="text-slate-300 mt-2 text-sm">Same operator: <span class="js-co-name"><?= $h($co_name) ?></span> — one hub, two rails.</p></div><div class="flex gap-3"><a href="https://merchant.payhub.com.ng/register.php" class="px-7 py-4 rounded-full bg-white text-slate-900 font-black">Start PayHub</a><a href="https://blockpayne.payhub.com.ng/register" class="px-7 py-4 rounded-full bg-amber-500 text-slate-900 font-black">Start BlockPayne</a></div></div>
  </div>
</section>

<footer class="border-t bg-white">
  <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-10 grid lg:grid-cols-3 gap-8">
    <div><div class="flex gap-2 items-center"><?php if ($co_logo_url): ?><img src="<?= $h($co_logo_url) ?>?v=2" alt="<?= $h($co_site) ?>" class="h-14 sm:h-16 max-h-[56px] sm:max-h-[72px] max-w-[260px] sm:max-w-[360px] w-auto object-contain"><?php else: ?><div class="w-9 h-9 rounded-xl bg-indigo-600 flex items-center justify-center text-white"><i data-lucide="layers" class="w-5 h-5"></i></div><span class="font-black"><?= $h($co_site) ?></span><span class="text-slate-500">.com.ng</span><?php endif; ?></div><p class="text-sm text-slate-600 mt-3">Operated by <span class="js-co-name"><?= $h($co_name) ?></span>.</p><div class="mt-3 text-xs text-slate-500 js-co-addr2"><?= $h($co_addr) ?></div><div class="mt-1 text-xs"><a href="mailto:<?= $h($co_email) ?>" class="underline js-co-email"><?= $h($co_email) ?></a> • <span class="js-co-hot"><?= $h($co_hot) ?></span></div></div>
    <div><div class="font-bold text-sm">Gateways</div><ul class="mt-3 space-y-1 text-sm text-slate-600"><li><a href="https://merchant.payhub.com.ng" class="hover:text-indigo-600">merchant.payhub.com.ng</a></li><li><a href="https://blockpayne.payhub.com.ng" class="hover:text-indigo-600">blockpayne.payhub.com.ng</a></li></ul></div>
    <div><div class="font-bold text-sm">Legal</div><ul class="mt-3 space-y-1 text-sm text-slate-600"><li><a href="https://merchant.payhub.com.ng/privacy.php">Privacy</a> • <a href="https://merchant.payhub.com.ng/terms.php">Terms</a></li><li><a href="https://blockpayne.payhub.com.ng/privacy">Crypto Privacy</a></li></ul></div>

  </div>
  <div class="max-w-7xl mx-auto px-4 pb-6 pt-6 border-t flex justify-between text-xs text-slate-500"><span>© <span id="y"></span> <span class="js-co-name"><?= $h($co_name) ?></span>. Payments by Paystack (CBN PSSP) • Crypto non-custodial.</span><span><a href="/sitemap.xml">Sitemap</a> • <a href="/ai-visibility.json">AI JSON</a></span></div>
</footer>

<script>document.getElementById('y').textContent=new Date().getFullYear();lucide.createIcons();document.getElementById('menuBtn')?.addEventListener('click',()=>document.getElementById('mobileNav').classList.toggle('hidden'));
 // JS live fallback: if PHP live=false, fetch company via merchant API
 (async()=>{
   const live = <?= $live?'true':'false' ?>;
   if(live) return;
   try{
     const r=await fetch('https://merchant.payhub.com.ng/api/company.php',{cache:'no-store'});
     if(!r.ok) return;
     const j=await r.json();
     const set=(sel,v)=>{ if(!v) return; document.querySelectorAll(sel).forEach(el=>el.textContent=v); };
     if(j.company_registered_name) set('.js-co-name', j.company_registered_name);
     if(j.company_rc_number) set('.js-co-rc', '• '+j.company_rc_number);
     if(j.company_rc_number) set('.js-co-rc-rc', 'RC: '+j.company_rc_number);
     if(j.company_physical_address) { set('.js-co-addr', j.company_physical_address); set('.js-co-addr2', j.company_physical_address); }
     if(j.company_support_email) document.querySelectorAll('.js-co-email').forEach(a=>{a.textContent=j.company_support_email; a.href='mailto:'+j.company_support_email});
     if(j.company_hotline) set('.js-co-hot', j.company_hotline);
   }catch(e){}
 })();
</script>
</body>
</html>
