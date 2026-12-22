import Echo from 'laravel-echo';

import Pusher from 'pusher-js';

// pusher-js sets window.Pusher itself when it loads; Echo gets the class through its options, so drop the global
// (technology-detect tools look for Pusher.Runtime).
try { delete window.Pusher; } catch (e) { window.Pusher = undefined; }
// The instance lives here, not on window: technology-detect tools look for window.Echo.connector (Laravel Echo => Laravel => PHP).
let echo = null;

/** The shared Echo instance, or null while live updates are off / not connected yet. */
export function getEcho() {
    return echo;
}

/**
 * Connect Echo to Reverb using the settings the server hands over on every page load (Settings > General > Live
 * updates, stored in the database), so changing them needs no npm build. `cfg` = { key, host, port, scheme } or null.
 * Falls back to the build-time VITE_REVERB_* values; with neither, getEcho() stays null and pages keep polling.
 */
export function initEcho(cfg) {
    if (echo) return;
    const key = cfg?.key || import.meta.env.VITE_REVERB_APP_KEY;
    if (!key) return;

    const host = cfg?.host || import.meta.env.VITE_REVERB_HOST || window.location.hostname;
    const scheme = cfg?.scheme || import.meta.env.VITE_REVERB_SCHEME || (window.location.protocol === 'https:' ? 'https' : 'http');
    const port = Number(cfg?.port || import.meta.env.VITE_REVERB_PORT || (scheme === 'https' ? 443 : 80));

    echo = new Echo({
        broadcaster: 'reverb',
        Pusher, // passed in, not a window global (technology-detect tools look for window.Pusher)
        key,
        wsHost: host,
        wsPort: port,
        wssPort: port,
        forceTLS: scheme === 'https',
        enabledTransports: ['ws', 'wss'],
    });
}
