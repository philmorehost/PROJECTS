// PayHub PWA — A7 QR POS + offline queue
const CACHE = 'payhub-v1';
const SHELL = ['/merchant/dashboard.php','/api/transaction/verify.php'];
self.addEventListener('install', e => { e.waitUntil(caches.open(CACHE).then(c=>c.addAll(SHELL).catch(()=>{}))); self.skipWaiting(); });
self.addEventListener('activate', e => { e.waitUntil(self.clients.claim()); });
self.addEventListener('fetch', e => {
  const url = new URL(e.request.url);
  if (url.pathname.startsWith('/merchant/') || url.pathname.startsWith('/api/')) {
    e.respondWith(fetch(e.request).catch(()=>caches.match(e.request)));
  }
});
// Push — FCM placeholder (configure VAPID in PAYHUB/admin/config.php as fcm_vapid_key)
self.addEventListener('push', e => {
  const data = e.data ? e.data.json() : {title:'PayHub', body:'Payment received'};
  e.waitUntil(self.registration.showNotification(data.title||'PayHub', {body: data.body, icon:'/assets/logo-icon.png'}));
});
