<?php
// QR POS — A7 link/{slug} → QR pay page served even when merchant site down (payhub acts as gateway)
require_once __DIR__.'/includes/functions.php';
$slug = trim($_GET['slug'] ?? '', " /");
if ($slug==='') { header("HTTP/1.1 404 Not Found"); echo "Missing store link"; exit; }
// Resolve slug → merchant via merchant_qr_links table (ensure schema below) or fallback to user slug column
try {
    if(function_exists('ensure_provider_schema')) ensure_provider_schema();
    $db=Database::connect();
    $db->exec("CREATE TABLE IF NOT EXISTS merchant_qr_links (
      id INT AUTO_INCREMENT PRIMARY KEY,
      user_id INT NOT NULL, slug VARCHAR(64) UNIQUE NOT NULL,
      title VARCHAR(120), amount DECIMAL(12,2) NULL, currency VARCHAR(6) DEFAULT 'NGN',
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $st=$db->prepare("SELECT l.*, u.username as merchant_username, u.is_test_mode FROM merchant_qr_links l JOIN users u ON u.id=l.user_id WHERE l.slug=? LIMIT 1");
    $st->execute([$slug]); $link=$st->fetch();
    if (!$link) { header("HTTP/1.1 404 Not Found"); echo "Store not found"; exit; }
    $merchantName=$link['merchant_username'];
} catch(Exception $e){ $link=null; $merchantName=''; }
include __DIR__.'/includes/header.php';
?>
<div class="min-h-screen flex flex-col items-center justify-center p-6 bg-slate-50">
<div class="max-w-md w-full bg-white rounded-3xl border border-slate-200 shadow-xl p-8 text-center">
<h1 class="text-xl font-bold text-slate-900"><?=htmlspecialchars($link['title']??($merchantName.' Store'))?></h1>
<p class="text-sm text-slate-500 mt-1">Pay <?=htmlspecialchars($merchantName)?> via PayHub — QR verified</p>
<?php if(isset($link['amount']) && $link['amount']>0): ?>
<p class="mt-4 text-2xl font-extrabold text-indigo-600"><?=htmlspecialchars($link['currency']??'NGN')?> <?=number_format((float)$link['amount'],2)?></p>
<?php endif; ?>
<form method="POST" action="api/transaction/initialize.php" id="qrPayForm" class="mt-6 space-y-4">
<input type="hidden" name="slug" value="<?=htmlspecialchars($slug)?>">
<input name="email" type="email" placeholder="Your email" required class="w-full rounded-xl border px-4 py-3 text-sm">
<input name="amount" type="number" min="1" value="<?=htmlspecialchars((string)($link['amount']??''))?>" placeholder="Amount (NGN)" class="w-full rounded-xl border px-4 py-3 text-sm" <?=isset($link['amount'])&&$link['amount']>0?'readonly':''?>>
<button type="submit" class="w-full bg-indigo-600 text-white py-3.5 rounded-xl font-bold hover:bg-indigo-700">Pay Securely</button>
<p class="text-xs text-slate-400">Powered by PayHub — DVA + BlockPayne (crypto) accepted.</p>
</form>
<div id="qrCanvas" class="mt-4 flex justify-center"></div>
</div></div>
<script>
const link="https://"+location.host+"/qr.php?slug=<?=htmlspecialchars($slug)?>";
// QR shown for merchant to print (store URL) — rendered client-side so no PHP dep
if(typeof QRCode==='undefined'){ const s=document.createElement('script'); s.src='https://cdn.jsdelivr.net/npm/qrcodejs@1/qrcode.min.js'; s.onload=()=>new QRCode(document.getElementById('qrCanvas'),{text:link,width:180,height:180}); document.body.appendChild(s);} else { new QRCode(document.getElementById('qrCanvas'),{text:link,width:180,height:180}); }
</script>
<?php include __DIR__.'/includes/footer.php'; ?>
