<?php
require_once '../includes/functions.php';
if(!isLoggedIn()) redirect('../login.php');
requireCompliance();
$user=getAuthUser(); $db=Database::connect();
if(function_exists('ensure_provider_schema')) ensure_provider_schema();
try{ $db->exec("CREATE TABLE IF NOT EXISTS merchant_qr_links (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL, slug VARCHAR(64) UNIQUE NOT NULL,
  title VARCHAR(120), amount DECIMAL(12,2) NULL, currency VARCHAR(6) DEFAULT 'NGN',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); }catch(Exception $e){}
$msg=''; $msgType='info';
if($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['slug'])){
  if(!verify_csrf_token($_POST['csrf_token']??'')) { $msg='Invalid token'; $msgType='error'; }
  else {
    $slug=preg_replace('/[^a-z0-9\-]/','', strtolower(trim($_POST['slug'])));
    if(strlen($slug)<3 || strlen($slug)>32) { $msg='Slug 3-32 chars [a-z0-9-].'; $msgType='error'; }
    else{
      $title=sanitize($_POST['title']??($user['username'].' Store')); $amt=$_POST['amount']!==''? (float)$_POST['amount']:null;
      try{ $db->prepare("INSERT INTO merchant_qr_links (user_id, slug, title, amount) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE title=VALUES(title), amount=VALUES(amount)")->execute([$user['id'],$slug,$title,$amt]); $msg="Link ready: /link/{$slug}  •  /qr.php?slug={$slug}"; $msgType='success'; log_security_event('qr_link_created',"Merchant #{$user['id']} created qr link {$slug}",'info',$user['id']); }
      catch(Exception $e){ $msg='Error: '.htmlspecialchars($e->getMessage()); $msgType='error'; }
    }
  }
}
$links=$db->query("SELECT * FROM merchant_qr_links WHERE user_id=". (int)$user['id'] ." ORDER BY created_at DESC")->fetchAll();
include '../includes/dashboard-head.php';
?>
<body class="bg-slate-50 text-slate-900 flex h-screen overflow-hidden" x-data>
<?php include '../includes/sidebar.php'; ?>
<main class="flex-1 flex flex-col overflow-hidden">
<?php include '../includes/topbar.php'; ?>
<div class="flex-1 overflow-y-auto p-4 sm:p-8"><div class="max-w-4xl mx-auto space-y-6">
<h1 class="text-2xl font-bold text-slate-900">QR POS — A7</h1>
<p class="text-sm text-slate-500">Create <code>/link/your-store</code> — print the QR, customer scans & pays even if your site is down. PWA caches the pay page. Offline queue syncs when back online.</p>
<?php if($msg):?><div class="p-4 rounded-2xl border text-sm font-semibold <?= $msgType==='success'?'bg-emerald-50 text-emerald-700 border-emerald-200':($msgType==='error'?'bg-rose-50 text-rose-700 border-rose-200':'bg-indigo-50 text-indigo-700 border-indigo-200')?>"><?=htmlspecialchars($msg)?></div><?php endif;?>
<form method="POST" class="bg-white p-6 rounded-3xl border border-slate-200 shadow-sm space-y-4">
<input type="hidden" name="csrf_token" value="<?=htmlspecialchars(csrf_token())?>">
<label class="block text-xs font-bold text-slate-700">Store slug (e.g. jollof-king) <input name="slug" placeholder="my-store" class="mt-1 w-full rounded-xl border px-4 py-2.5 text-sm" required></label>
<label class="block text-xs font-bold text-slate-700">Title <input name="title" value="<?=htmlspecialchars($user['username'])?> Store" class="mt-1 w-full rounded-xl border px-4 py-2.5 text-sm"></label>
<label class="block text-xs font-bold text-slate-700">Amount (leave empty = customer enters) <input name="amount" type="number" min="1" placeholder="5000" class="mt-1 w-full rounded-xl border px-4 py-2.5 text-sm"></label>
<button type="submit" class="w-full bg-indigo-600 text-white py-3 rounded-xl font-bold hover:bg-indigo-700">Create / Update Link</button>
</form>
<div class="bg-white p-6 rounded-3xl border border-slate-200 shadow-sm">
<h3 class="font-bold text-sm mb-3">Your QR Links</h3>
<?php if(empty($links)):?><p class="text-xs text-slate-500">No links yet. Create one above — it is instantly live at payhub.com.ng/link/slug .</p><?php else:?><div class="space-y-2">
<?php foreach($links as $l):?><div class="flex items-center justify-between gap-3 p-3 bg-slate-50 rounded-xl"><div><p class="font-bold text-sm">/link/<?=htmlspecialchars($l['slug'])?></p><p class="text-xs text-slate-500"><?=htmlspecialchars($l['title'])?> <?= $l['amount']? '• ₦'.number_format($l['amount'],2):'' ?></p></div><a href="../qr.php?slug=<?=htmlspecialchars($l['slug'])?>" target="_blank" class="text-xs font-bold text-indigo-600">Open QR →</a></div><?php endforeach;?>
</div><?php endif;?>
</div></div></div></main></body>
<?php include '../includes/footer.php'; ?>
