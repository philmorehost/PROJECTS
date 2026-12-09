<?php
// php-version/index.php — public landing for merchant.payhub.com.ng
// Guard: if accessed via payhub.com.ng (main hub host), redirect to hub to avoid swapped DocumentRoots.
if (isset($_SERVER['HTTP_HOST']) && stripos((string)$_SERVER['HTTP_HOST'], 'payhub.com.ng') !== false && stripos((string)$_SERVER['HTTP_HOST'], 'merchant.payhub') === false && stripos((string)$_SERVER['HTTP_HOST'], 'blockpayne') === false) {
    $__hubUri = 'https://payhub.com.ng' . (string)($_SERVER['REQUEST_URI'] ?? '/');
    if (!headers_sent()) { header('Location: ' . $__hubUri, true, 302); exit; }
}

// Must NEVER expose DB errors: if DB/config unavailable, serve static fallback.
$__payhub_landing_fallback = false;
try {
    @require_once 'includes/functions.php';
    if (function_exists('isInstalled') && !@isInstalled()) {
        header("Location: install/index.php");
        exit;
    }
} catch (Throwable $e) {
    $__payhub_landing_fallback = true;
    error_log('[PayHub] landing fallback (DB unavailable): '. $e->getMessage());
}
// If functions failed to load, provide minimal stubs so page still renders
if (!function_exists('getConfig')) {
    function getConfig($k,$d=''){ return $d; }
    $__payhub_landing_fallback = true;
}

$pageTitle = 'Payhub - Modern Payments for Ambitious Businesses';
include 'includes/header.php';
?>

    <?php $__rc=htmlspecialchars((string)getConfig('company_rc_number',''),ENT_QUOTES,'UTF-8'); $__cname=htmlspecialchars((string)getConfig('company_registered_name',''),ENT_QUOTES,'UTF-8'); $__hot=htmlspecialchars((string)getConfig('company_hotline',''),ENT_QUOTES,'UTF-8'); $__addr=htmlspecialchars((string)getConfig('company_physical_address',''),ENT_QUOTES,'UTF-8'); ?>
    <div class="bg-amber-50 border-y border-amber-200 py-2.5"><div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 flex flex-wrap items-center justify-center gap-2 text-xs font-medium text-amber-900"><span class="inline-flex items-center gap-1.5"><i data-lucide="badge-check" class="w-4 h-4"></i> Payments & settlement by <strong>Paystack (CBN-licensed PSSP, PCI DSS Level 1)</strong></span><?php if($__cname||$__rc): ?><span class="hidden sm:inline text-amber-300">•</span><span><?php echo $__cname; ?><?php if($__rc) echo ' • '.$__rc; ?></span><?php endif; ?><a href="compliance.php" class="underline">How funds flow</a></div></div>
    <!-- Hero Section -->
    <section class="pt-12 pb-20 lg:pt-16 lg:pb-28 overflow-hidden">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="grid lg:grid-cols-2 gap-12 items-center">
                <div class="max-w-2xl">
                    <h1 class="text-5xl lg:text-7xl font-bold tracking-tight text-slate-900 leading-[1.1] mb-6">
                        Modern payments for <span class="text-indigo-600">ambitious</span> businesses.
                    </h1>
                    <p class="text-xl text-slate-600 mb-6 leading-relaxed">
                        PayHub helps African businesses get paid anywhere. Launch checkout pages, invoices & virtual accounts in minutes. <strong>We build the software — Paystack (CBN-licensed) securely processes & settles your funds.</strong>
                    </p>
                    <?php if($__cname||$__addr||$__hot): ?><div class="mb-8 rounded-2xl border border-slate-200 bg-white p-4 text-sm text-slate-600"><p class="font-bold text-slate-900 flex items-center gap-2"><i data-lucide="building-2" class="w-4 h-4"></i> <?php echo $__cname ?: 'PayHub'; ?> <?php if($__rc) echo '<span class="font-normal text-slate-500">• '.$__rc.'</span>'; ?></p><?php if($__addr) echo '<p class="mt-1.5 text-xs">'.$__addr.'</p>'; ?><?php if($__hot) echo '<p class="mt-1"><a href="tel:'.preg_replace('/[^0-9+]/','',$__hot).'" class="font-bold text-indigo-600">'. $__hot.'</a></p>'; ?></div><?php endif; ?>
                    <div class="flex flex-col sm:flex-row gap-4">
                        <a href="register.php" class="bg-indigo-600 text-white px-8 py-4 rounded-full text-lg font-semibold hover:bg-indigo-700 transition-all shadow-xl shadow-indigo-200 flex items-center justify-center gap-2">
                            Get Started Now <i data-lucide="arrow-right" class="w-5 h-5"></i>
                        </a>
                        <a href="about.php" class="bg-slate-50 text-slate-900 px-8 py-4 rounded-full text-lg font-semibold hover:bg-slate-100 transition-all flex items-center justify-center gap-2">
                            See corporate details
                        </a>
                    </div>
                    
                </div>
                <div class="relative">
                    <div class="absolute -inset-4 bg-indigo-100 rounded-[2rem] blur-3xl opacity-30 animate-pulse"></div>
                    <img 
                        src="assets/payhub-payment-methods.jpg"
                        alt="Payment Methods"
                        class="relative rounded-2xl shadow-2xl border border-slate-200"
                        onerror="this.src='https://picsum.photos/seed/payhub/800/600'"
                    >
                </div>
            </div>
        </div>
    </section>

    <!-- Payment Methods Section -->
    <section class="py-12 bg-white border-y border-slate-100">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="flex flex-wrap justify-center items-center gap-12 grayscale opacity-50 hover:grayscale-0 hover:opacity-100 transition-all duration-500">
                <div class="flex items-center gap-2">
                    <i data-lucide="credit-card" class="w-8 h-8 text-slate-900"></i>
                    <span class="font-bold text-slate-900">MasterCard</span>
                </div>
                <div class="flex items-center gap-2">
                    <i data-lucide="credit-card" class="w-8 h-8 text-slate-900"></i>
                    <span class="font-bold text-slate-900">VISA</span>
                </div>
                <div class="flex items-center gap-2">
                    <i data-lucide="credit-card" class="w-8 h-8 text-slate-900"></i>
                    <span class="font-bold text-slate-900">Verve</span>
                </div>
                <div class="flex items-center gap-2">
                    <i data-lucide="building-2" class="w-8 h-8 text-slate-900"></i>
                    <span class="font-bold text-slate-900">Bank Transfer</span>
                </div>
            </div>
        </div>
    </section>

    <!-- Features Section -->
    <section id="features" class="py-24 bg-slate-50">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 mb-20">
            <div class="bg-indigo-600 rounded-[3rem] p-12 lg:p-20 text-white flex flex-col lg:flex-row items-center gap-12 overflow-hidden relative shadow-2xl shadow-indigo-200">
                <div class="relative z-10 lg:w-1/2">
                    <h2 class="text-4xl font-bold mb-6">Accepted Payment Methods</h2>
                    <p class="text-indigo-100 text-lg mb-8">We support a wide range of payment methods to ensure your customers can pay you with ease, no matter where they are.</p>
                    <ul class="space-y-4">
                        <li class="flex items-center gap-3"><i data-lucide="check-circle-2" class="text-indigo-300 w-5 h-5"></i> Local & International Cards</li>
                        <li class="flex items-center gap-3"><i data-lucide="check-circle-2" class="text-indigo-300 w-5 h-5"></i> Direct Bank Transfers</li>
                        <li class="flex items-center gap-3"><i data-lucide="check-circle-2" class="text-indigo-300 w-5 h-5"></i> USSD & QR Codes</li>
                    </ul>
                </div>
                <div class="lg:w-1/2 relative">
                    <img src="assets/payment-methods.jpg" alt="Supported Methods" class="rounded-2xl shadow-lg rotate-3 hover:rotate-0 transition-transform duration-500" onerror="this.src='https://picsum.photos/seed/methods/600/400'">
                </div>
                <div class="absolute top-0 right-0 w-64 h-64 bg-white/10 rounded-full -mr-32 -mt-32 blur-3xl"></div>
            </div>
        </div>

        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="text-center max-w-3xl mx-auto mb-20">
                <h2 class="text-sm font-bold text-indigo-600 uppercase tracking-widest mb-4">Why Payhub?</h2>
                <p class="text-4xl font-bold text-slate-900 mb-6">Everything you need to grow your business</p>
                <p class="text-lg text-slate-600">From startups to global corporations, Payhub provides the tools to scale your financial operations.</p>
            </div>

            <div class="grid md:grid-cols-3 gap-8">
                <div class="bg-white p-10 rounded-3xl border border-slate-100 hover:shadow-xl transition-all group">
                    <div class="mb-6 p-4 bg-indigo-50 rounded-2xl w-fit group-hover:scale-110 transition-transform">
                        <i data-lucide="zap" class="w-8 h-8 text-indigo-600"></i>
                    </div>
                    <h3 class="text-xl font-bold text-slate-900 mb-4">Fast Integration</h3>
                    <p class="text-slate-600 leading-relaxed">Get up and running in minutes with our well-documented APIs and SDKs.</p>
                </div>
                <div class="bg-white p-10 rounded-3xl border border-slate-100 hover:shadow-xl transition-all group">
                    <div class="mb-6 p-4 bg-indigo-50 rounded-2xl w-fit group-hover:scale-110 transition-transform">
                        <i data-lucide="shield" class="w-8 h-8 text-indigo-600"></i>
                    </div>
                    <h3 class="text-xl font-bold text-slate-900 mb-4">Secure Payments</h3>
                    <p class="text-slate-600 leading-relaxed">Card data vaulted &amp; settled via <strong>Paystack — PCI DSS Level 1</strong>. PayHub never stores raw PAN.</p>
                </div>
                <div class="bg-white p-10 rounded-3xl border border-slate-100 hover:shadow-xl transition-all group">
                    <div class="mb-6 p-4 bg-indigo-50 rounded-2xl w-fit group-hover:scale-110 transition-transform">
                        <i data-lucide="bar-chart-3" class="w-8 h-8 text-indigo-600"></i>
                    </div>
                    <h3 class="text-xl font-bold text-slate-900 mb-4">Deep Insights</h3>
                    <p class="text-slate-600 leading-relaxed">Understand your customers with real-time analytics and custom reports.</p>
                </div>
            </div>
        </div>
    </section>

    <?php include 'includes/footer.php'; ?>
