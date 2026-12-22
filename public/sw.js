/* v3 (static asset cache for a fast launch of the installed app). Service worker for push notifications (Settings > Notifications)
   and for caching the files every page needs. Lives at the site root so its scope is "/". */
const STATIC_CACHE = 'erply-static-v2';
const STATIC_MAX = 250; // oldest entries go first, so old build files do not pile up

self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (e) => e.waitUntil((async () => {
    for (const k of await caches.keys()) if (k.startsWith('erply-static-') && k !== STATIC_CACHE) await caches.delete(k);
    await self.clients.claim();
})()));

// Files that never change under the same URL, or that may be shown from the cache while a fresh copy is fetched:
//  - /build/assets/*      Vite output, the file name carries a hash (cache first)
//  - cdn.jsdelivr.net/*   Bootstrap and its icons, the URL carries the version (cache first)
//  - /assets/*, icons     our own CSS / images, refreshed in the background (stale while revalidate)
// Pages (navigations), API calls, uploads and anything with a method other than GET always go to the network untouched.
function cacheMode(req) {
    if (req.method !== 'GET' || req.mode === 'navigate') return null;
    const u = new URL(req.url);
    if (u.origin === self.location.origin) {
        if (u.pathname.startsWith('/build/assets/')) return 'first';
        if (u.pathname.startsWith('/assets/') || /^\/(apple-touch-icon\.png|favicon\.(png|ico|svg))$/.test(u.pathname)) return 'swr';
        return null;
    }
    return u.hostname === 'cdn.jsdelivr.net' ? 'first' : null;
}

async function trim(cache) {
    const keys = await cache.keys();
    for (let i = 0; i < keys.length - STATIC_MAX; i++) await cache.delete(keys[i]);
}

async function store(cache, req, res) {
    // A real answer or an opaque one (a no-cors CDN stylesheet); never an error page.
    if (res && (res.ok || res.type === 'opaque')) { await cache.put(req, res.clone()); trim(cache); }
    return res;
}

self.addEventListener('fetch', (event) => {
    const mode = cacheMode(event.request);
    if (!mode) return;
    event.respondWith((async () => {
        const cache = await caches.open(STATIC_CACHE);
        const hit = await cache.match(event.request);
        if (mode === 'first') return hit || store(cache, event.request, await fetch(event.request));
        const fresh = fetch(event.request).then((res) => store(cache, event.request, res)).catch(() => hit);
        return hit || fresh;
    })());
});

self.addEventListener('push', (event) => {
    let data = {};
    try { data = event.data ? event.data.json() : {}; } catch (e) { data = { title: 'Notification', body: event.data ? event.data.text() : '' }; }
    // Google FCM wraps our fields as { data: { title, body, url, tag }, from, fcmMessageId }.
    if (data && data.data && typeof data.data === 'object') data = data.data;
    const level = data.level || '';
    const look = {
        critical: { prefix: '\u{1F6A8} Critical \u00B7 ', vibrate: [600, 200, 600, 200, 600, 200, 600], stay: true },
        high: { prefix: '\u26A0\uFE0F High \u00B7 ', vibrate: [400, 150, 400], stay: true },
    }[level] || { prefix: '', vibrate: [150], stay: false };
    const title = look.prefix + (data.title || 'Notification');
    const tag = (data.tag || 'alert') + (level ? ':' + level : '');
    event.waitUntil((async () => {
        const wins = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
        for (const c of wins) c.postMessage({ type: 'push-received', title, sound: data.sound || '', soundUrl: data.sound_url || '', level: data.level || '', at: Date.now() });
        // A visible page plays the chosen tone itself: keep the system notification silent so the sound is not doubled.
        const pageIsOpen = wins.some((c) => c.visibilityState === 'visible');
        await self.registration.showNotification(title, {
            body: data.body || '',
            icon: '/apple-touch-icon.png',
            badge: '/favicon.png',
            tag,
            renotify: true,
            silent: pageIsOpen,
            vibrate: look.vibrate,
            requireInteraction: true,
            timestamp: Date.now(),
            data: { url: data.url || '/' },
        });
        // Normal alerts stay ~30 s (browsers would drop them after a few seconds), then close; Critical/High stay until dismissed.
        if (!look.stay) {
            await new Promise((r) => setTimeout(r, 30000));
            for (const n of await self.registration.getNotifications({ tag })) n.close();
        }
    })());
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const url = new URL((event.notification.data && event.notification.data.url) || '/', self.location.origin).href;
    event.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((list) => {
        for (const c of list) {
            if (c.url === url && 'focus' in c) return c.focus();
        }
        for (const c of list) {
            if ('navigate' in c && 'focus' in c) return c.navigate(url).then((w) => w && w.focus());
        }
        return self.clients.openWindow(url);
    }));
});
