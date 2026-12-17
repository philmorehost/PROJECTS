const CACHE_NAME = 'datagifting-cache-v1';
const urlsToCache = [
    '/',
    '/index.html',
    '/policy.html',
    '/manifest.json',
    '/images/uploaded/7/logodark.png' // Updated path to match your new asset location
    // Removed external CDN URLs from pre-cache list to avoid CORS issues during installation
];

self.addEventListener('install', (event) => {
    // Perform install steps
    event.waitUntil(
        caches.open(CACHE_NAME)
            .then((cache) => {
                console.log('Opened cache');
                return cache.addAll(urlsToCache);
            })
            .then(() => {
                // Force the waiting service worker to become active
                return self.skipWaiting();
            })
    );
});

self.addEventListener('fetch', (event) => {
    event.respondWith(
        caches.match(event.request)
            .then((response) => {
                // Cache hit - return response
                if (response) {
                    return response;
                }
                // No cache hit - fetch from network
                return fetch(event.request).catch(() => {
                    // If network fails, you could return an offline page
                    // For now, just log the error
                    console.error('Fetch failed for:', event.request.url);
                });
            })
    );
});

self.addEventListener('activate', (event) => {
    const cacheWhitelist = [CACHE_NAME];
    event.waitUntil(
        caches.keys().then((cacheNames) => {
            return Promise.all(
                cacheNames.map((cacheName) => {
                    if (cacheWhitelist.indexOf(cacheName) === -1) {
                        // Delete old caches
                        return caches.delete(cacheName);
                    }
                })
            );
        })
        .then(() => {
            // Take control of all clients (tabs) immediately
            return self.clients.claim();
        })
    );
});
