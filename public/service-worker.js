const CACHE_NAME = 'clinic-pwa-v2';

self.addEventListener('install', (event) => {
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil(clients.claim());
});

self.addEventListener('fetch', (event) => {
    // عدم اعتراض طلبات التنقل أو الإرسال لتفادي حلقات إعادة التوجيه في الجلسات
    if (event.request.method !== 'GET' || event.request.mode === 'navigate') {
        return;
    }
});