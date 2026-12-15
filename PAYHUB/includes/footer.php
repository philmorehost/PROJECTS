<?php
$__fSite = htmlspecialchars(getConfig('site_name','Payhub'), ENT_QUOTES,'UTF-8');
$__fRC = trim((string)getConfig('company_rc_number',''));
$__fName = trim((string)getConfig('company_registered_name',''));
$__fHot = trim((string)getConfig('company_hotline',''));
$__fAddr = trim((string)getConfig('company_physical_address',''));
$__fMail = trim((string)getConfig('company_support_email', getConfig('admin_email','support@payhub.com.ng')));
?>
    <footer class="bg-slate-900 text-white py-20">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="grid md:grid-cols-4 gap-12 mb-16">
                <div class="col-span-2">
                    <div class="flex items-center gap-2 mb-8">
                        <?php $logo=getConfig('site_logo'); if($logo): ?><img src="<?php echo BASE_URL; ?>uploads/<?php echo htmlspecialchars($logo,ENT_QUOTES,'UTF-8'); ?>" alt="<?php echo $__fSite; ?>" class="h-20 sm:h-24 max-h-[84px] sm:max-h-[96px] w-auto max-w-[300px] sm:max-w-[380px] object-contain bg-white p-2.5 rounded-2xl shadow-lg">
                        <?php else: ?><div class="w-10 h-10 bg-indigo-600 rounded-xl flex items-center justify-center shrink-0"><i data-lucide="credit-card" class="text-white w-6 h-6"></i></div><span class="text-2xl font-bold tracking-tight"><?php echo $__fSite; ?></span><?php endif; ?>
                    </div>
                    <p class="text-slate-400 max-w-md mb-6">The most reliable payment gateway for African businesses. Built for speed, security, and scalability.</p>
                    <?php if($__fName||$__fRC): ?><div class="max-w-md rounded-2xl border border-white/10 bg-white/5 p-4 text-sm"><?php if($__fName): ?><p class="font-semibold text-white"><?php echo htmlspecialchars($__fName,ENT_QUOTES,'UTF-8'); ?><?php if($__fRC) echo ' • '.htmlspecialchars($__fRC,ENT_QUOTES,'UTF-8'); ?></p><?php endif; ?><?php if($__fAddr): ?><p class="text-slate-400 mt-1.5 text-xs flex gap-2"><i data-lucide="map-pin" class="w-4 h-4 shrink-0 mt-0.5"></i><span><?php echo htmlspecialchars($__fAddr,ENT_QUOTES,'UTF-8'); ?></span></p><?php endif; ?><div class="flex flex-wrap gap-4 mt-2 text-xs"><?php if($__fHot): ?><a href="tel:<?php echo htmlspecialchars(preg_replace('/[^0-9+]/','',$__fHot),ENT_QUOTES,'UTF-8'); ?>" class="inline-flex items-center gap-1.5 text-slate-300 hover:text-white"><i data-lucide="phone" class="w-4 h-4"></i><?php echo htmlspecialchars($__fHot,ENT_QUOTES,'UTF-8'); ?></a><?php endif; ?><?php if($__fMail): ?><a href="mailto:<?php echo htmlspecialchars($__fMail,ENT_QUOTES,'UTF-8'); ?>" class="inline-flex items-center gap-1.5 text-slate-300 hover:text-white"><i data-lucide="mail" class="w-4 h-4"></i><?php echo htmlspecialchars($__fMail,ENT_QUOTES,'UTF-8'); ?></a><?php endif; ?></div></div><?php endif; ?>
                </div>
                <div>
                    <h4 class="font-bold mb-6 text-white">Product</h4>
                    <ul className="space-y-4 text-slate-400">
                        <li><a href="pricing.php" class="hover:text-white transition-colors">Pricing</a></li>
                        <li><a href="#" class="hover:text-white transition-colors">Payment Pages</a></li>
                        <li><a href="#" class="hover:text-white transition-colors">Invoices</a></li>
                    </ul>
                </div>
                <div>
                    <h4 class="font-bold mb-6 text-white">Resources</h4>
                    <ul class="space-y-4 text-slate-400">
                        <li><a href="docs.php" class="hover:text-white transition-colors">Documentation</a></li>
                        <li><a href="api-reference.php" class="hover:text-white transition-colors">API Reference</a></li>
                        <li><a href="support.php" class="hover:text-white transition-colors">Support Center</a></li>
                        <li><a href="blog.php" class="hover:text-white transition-colors">Blog</a></li>
                    </ul>
                </div>
                <div>
                    <h4 class="font-bold mb-6 text-white">Legal</h4>
                    <ul class="space-y-4 text-slate-400">
                        <li><a href="privacy.php" class="hover:text-white transition-colors">Privacy Policy</a></li>
                        <li><a href="terms.php" class="hover:text-white transition-colors">Terms of Service</a></li>
                    </ul>
                </div>
            </div>
            <div class="mt-10 rounded-2xl border border-amber-200/20 bg-amber-500/10 p-4 text-xs leading-relaxed text-amber-100"><strong class="text-white">Regulatory disclosure:</strong> PayHub is software operated by <?php echo $__fName ? htmlspecialchars($__fName,ENT_QUOTES,'UTF-8').' '.htmlspecialchars($__fRC ? '('.$__fRC.')':'',ENT_QUOTES,'UTF-8') : 'the registered operator'; ?>. Card vault, collection & settlement by <strong>Paystack (CBN-licensed PSSP, PCI DSS Level 1)</strong>. PayHub does not hold funds or store raw PAN. <a href="compliance.php" class="underline hover:text-white">Compliance</a> • <a href="about.php" class="underline hover:text-white">About</a></div>
            <div class="pt-8 mt-8 border-t border-slate-800 flex flex-col md:flex-row justify-between items-center gap-4 text-slate-500 text-sm">
                <p>© <?php echo date('Y'); ?> <?php echo $__fSite; ?>.<?php if($__fRC) echo ' '.htmlspecialchars($__fRC,ENT_QUOTES,'UTF-8'); ?> All rights reserved.</p>
                <div class="flex flex-wrap gap-6"><a href="about.php" class="hover:text-white">About</a><a href="compliance.php" class="hover:text-white">Compliance</a><a href="privacy.php" class="hover:text-white">Privacy</a><a href="terms.php" class="hover:text-white">Terms</a></div>
            </div>
        </div>
    </footer>

    <script src="https://unpkg.com/lucide@latest"></script>
    <script>
        lucide.createIcons();
    </script>
</body>
</html>
