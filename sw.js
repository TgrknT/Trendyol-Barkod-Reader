const CACHE_NAME = 'trendyol-barcode-cache-v1';
const ASSETS_TO_CACHE = [
  'index.php',
  'detail.php',
  'config.php',
  'assets/css/style.css',
  'assets/js/app.js',
  'manifest.json'
];

// Install Event - Önbelleğe alma
self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(CACHE_NAME).then((cache) => {
      return cache.addAll(ASSETS_TO_CACHE);
    }).then(() => self.skipWaiting())
  );
});

// Activate Event - Eski önbellekleri temizleme
self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys().then((cacheNames) => {
      return Promise.all(
        cacheNames.map((cache) => {
          if (cache !== CACHE_NAME) {
            return caches.delete(cache);
          }
        })
      );
    }).then(() => self.clients.claim())
  );
});

// Fetch Event - Ağı öncelikli kıl ve hata durumunda önbelleğe düş (Network-first fallback to Cache)
self.addEventListener('fetch', (event) => {
  event.respondWith(
    fetch(event.request).then((response) => {
      // tone.mp3 dosyası başarıyla yüklendiğinde dinamik olarak önbelleğe kaydet
      if (event.request.url.includes('tone.mp3') && response.status === 200) {
        const responseClone = response.clone();
        caches.open(CACHE_NAME).then((cache) => {
          cache.put(event.request, responseClone);
        });
      }
      return response;
    }).catch(() => {
      return caches.match(event.request);
    })
  );
});
