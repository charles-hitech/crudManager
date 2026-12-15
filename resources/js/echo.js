import Echo from 'laravel-echo';

import Pusher from 'pusher-js';
window.Pusher = Pusher;
window.Echo = null;

/**
 * Connect Echo to Reverb using the settings the server hands over on every page load (Settings > General > Live
 * updates, stored in the database), so changing them needs no npm build. `cfg` = { key, host, port, scheme } or null.
 * Falls back to the build-time VITE_REVERB_* values; with neither, window.Echo stays null and pages keep polling.
 */
export function initEcho(cfg) {
    if (window.Echo) return;
    const key = cfg?.key || import.meta.env.VITE_REVERB_APP_KEY;
    if (!key) return;

    const host = cfg?.host || import.meta.env.VITE_REVERB_HOST || window.location.hostname;
    const scheme = cfg?.scheme || import.meta.env.VITE_REVERB_SCHEME || (window.location.protocol === 'https:' ? 'https' : 'http');
    const port = Number(cfg?.port || import.meta.env.VITE_REVERB_PORT || (scheme === 'https' ? 443 : 80));

    window.Echo = new Echo({
        broadcaster: 'reverb',
        key,
        wsHost: host,
        wsPort: port,
        wssPort: port,
        forceTLS: scheme === 'https',
        enabledTransports: ['ws', 'wss'],
    });
}
