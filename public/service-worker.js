// Built files never change under the same name, so each is downloaded once and then read from the device.
// Pages and data always come from the server; without a connection a page that says so opens instead.
const FILES = 'built-files-v1';
const OFFLINE = 'offline-v1';
const OFFLINE_PAGE = '/offline.html';
const MOST_FILES = 400; // about two releases

self.addEventListener('install', (event) => {
    event.waitUntil(caches.open(OFFLINE).then((cache) => cache.add(new Request(OFFLINE_PAGE, { cache: 'reload' }))).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (event) => {
    event.waitUntil((async () => {
        for (const name of await caches.keys()) if (![FILES, OFFLINE].includes(name)) await caches.delete(name);
        await self.clients.claim();
    })());
});

async function builtFile(request, event) {
    const cache = await caches.open(FILES);
    const saved = await cache.match(request.url);
    if (saved) return saved;
    const response = await fetch(request);
    if (response.status === 200 && response.type === 'basic') {
        const copy = response.clone();
        event.waitUntil((async () => {
            await cache.put(request.url, copy);
            const files = await cache.keys();
            await Promise.all(files.slice(0, Math.max(0, files.length - MOST_FILES)).map((file) => cache.delete(file)));
        })().catch(() => {}));
    }
    return response;
}

self.addEventListener('fetch', (event) => {
    const { request } = event;
    const url = new URL(request.url);
    if (request.method !== 'GET' || url.origin !== self.location.origin) return;
    if (url.pathname.startsWith('/build/assets/')) event.respondWith(builtFile(request, event));
    else if (request.mode === 'navigate') event.respondWith(fetch(request).catch(async () => (await caches.match(OFFLINE_PAGE)) || Response.error()));
});
