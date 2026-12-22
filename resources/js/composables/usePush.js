import { reactive } from 'vue';
import { playSound } from '@/composables/alertSound.js';

// Push notifications for THIS browser / phone (Settings > Notifications decides who may use them).
// Shared state: the layout menu item and the "My devices" dialog read the same object.
const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content ?? '';

async function call(url, method = 'GET', data = null) {
    const res = await fetch(url, {
        method, credentials: 'same-origin',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf() },
        body: data === null ? undefined : JSON.stringify(data),
    });
    const body = await res.json().catch(() => ({}));
    return { ok: res.ok, status: res.status, body };
}

export const push = reactive({
    loaded: false,
    busy: false,
    allowed: false, // switched on in Settings and this user's role may use it
    provider: 'webpush', // the service Settings has switched on: 'webpush' or 'fcm'
    publicKey: null,
    fcm: null, // FCM web app config (public values), only while FCM is the active service
    devices: [],
    thisEndpoint: null, // endpoint of this browser's subscription, if any
    thisHash: null, // sha256 of that endpoint (how the server names the device)
    permission: typeof Notification === 'undefined' ? 'unsupported' : Notification.permission,
    error: '',
    message: '',
    lastReceived: 0, // when the service worker last got a push (ms), to tell "browser got it" from "nothing arrived"
});

if (typeof navigator !== 'undefined' && 'serviceWorker' in navigator) {
    navigator.serviceWorker.addEventListener('message', (e) => {
        if (e.data?.type !== 'push-received') return;
        push.lastReceived = Date.now();
        if (!document.hidden && e.data.level && navigator.vibrate) navigator.vibrate({ critical: [600, 200, 600, 200, 600], high: [400, 150, 400] }[e.data.level] || [150]);
        if (e.data.sound && !document.hidden) playSound(e.data.sound, e.data.soundUrl); // the tab is open: play the tone chosen in Settings (a hidden tab keeps the system sound)
    });
}

// ---- Google FCM (the Firebase web SDK is loaded from Google's CDN only when FCM is the active service)
const FCM_SDK = 'https://www.gstatic.com/firebasejs/10.14.1';
const FCM_TOKEN_KEY = 'push:fcm:token';
let fcmModules = null;

async function fcmMessaging() {
    fcmModules ??= await Promise.all([import(/* @vite-ignore */ `${FCM_SDK}/firebase-app.js`), import(/* @vite-ignore */ `${FCM_SDK}/firebase-messaging.js`)]);
    const [{ initializeApp, getApps }, m] = fcmModules;
    const cfg = push.fcm;
    const app = getApps().find((a) => a.name === 'push') ?? initializeApp({ apiKey: cfg.apiKey, projectId: cfg.projectId, messagingSenderId: cfg.messagingSenderId, appId: cfg.appId }, 'push');
    return { m, messaging: m.getMessaging(app) };
}

const storedFcmToken = () => { try { return localStorage.getItem(FCM_TOKEN_KEY); } catch { return null; } };
const setFcmToken = (t) => { try { t ? localStorage.setItem(FCM_TOKEN_KEY, t) : localStorage.removeItem(FCM_TOKEN_KEY); } catch { /* private mode */ } };

export function pushSupported() {
    return typeof window !== 'undefined' && window.isSecureContext && 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
}

function keyToBytes(base64) {
    const padded = (base64 + '='.repeat((4 - (base64.length % 4)) % 4)).replace(/-/g, '+').replace(/_/g, '/');
    const raw = atob(padded);
    return Uint8Array.from([...raw].map((c) => c.charCodeAt(0)));
}

async function registration() {
    return navigator.serviceWorker.register('/sw.js', { scope: '/' }).then(() => navigator.serviceWorker.ready);
}

async function currentSubscription() {
    if (!pushSupported()) return null;
    try { return await (await navigator.serviceWorker.getRegistration('/'))?.pushManager.getSubscription() ?? null; } catch { return null; }
}

/** Ask the server: may this user use push, and which devices does he have. */
export async function loadPush() {
    const r = await call('/push/config');
    if (r.ok) {
        push.allowed = !!r.body.allowed;
        push.provider = r.body.provider ?? 'webpush';
        push.publicKey = r.body.public_key ?? null;
        push.fcm = r.body.fcm ?? null;
        push.devices = r.body.devices ?? [];
    }
    push.permission = typeof Notification === 'undefined' ? 'unsupported' : Notification.permission;
    push.thisEndpoint = push.provider === 'fcm' ? (Notification.permission === 'granted' ? storedFcmToken() : null) : ((await currentSubscription())?.endpoint ?? null);
    push.thisHash = push.thisEndpoint ? await sha256(push.thisEndpoint) : null;
    push.loaded = true;
}

/** Is this browser one of the user's saved devices? (its subscription exists AND the server knows it) */
export function isThisDevice(d) {
    return !!push.thisHash && d.hash === push.thisHash;
}

const OFF_KEY = 'push:off'; // the user switched notifications off on purpose: never switch them back on by itself
const userOff = () => { try { return localStorage.getItem(OFF_KEY) === '1'; } catch { return false; } };
const setUserOff = (v) => { try { v ? localStorage.setItem(OFF_KEY, '1') : localStorage.removeItem(OFF_KEY); } catch { /* private mode */ } };

export async function enableHere(label = '') {
    push.error = '';
    push.message = '';
    if (!pushSupported()) { push.error = 'This browser cannot receive push notifications (it needs https, and on iPhone the app must be added to the Home Screen first).'; return false; }
    if (push.provider === 'fcm' ? !push.fcm : !push.publicKey) { push.error = 'Push notifications are not set up yet.'; return false; }
    push.busy = true;
    try {
        const permission = await Notification.requestPermission();
        push.permission = permission;
        if (permission !== 'granted') { push.error = 'Notifications are blocked for this site. Allow them in the browser settings and try again.'; return false; }
        setUserOff(false);
        const reg = await registration();
        if (push.provider === 'fcm') {
            const { m, messaging } = await fcmMessaging();
            const token = await m.getToken(messaging, { vapidKey: push.fcm.vapidKey, serviceWorkerRegistration: reg });
            if (!token) { push.error = 'Google did not give this device a token. Check the Firebase web config in Settings > Notifications > Service.'; return false; }
            const r = await call('/push/subscribe', 'POST', { token, label });
            if (!r.ok) { push.error = r.body?.message || `Could not save this device (${r.status}).`; return false; }
            setFcmToken(token);
            await loadPush();
            push.message = 'Notifications are on for this device (Google FCM).';
            return true;
        }
        let sub = await reg.pushManager.getSubscription();
        if (!sub) sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: keyToBytes(push.publicKey) });
        const json = sub.toJSON();
        const r = await call('/push/subscribe', 'POST', { endpoint: json.endpoint, keys: json.keys, label });
        if (!r.ok) { push.error = r.body?.message || `Could not save this device (${r.status}).`; return false; }
        await loadPush();
        push.message = 'Notifications are on for this device.';
        return true;
    } catch (e) {
        push.error = /atob|decoded|not correctly encoded/i.test(e?.message || '')
            ? 'The Web Push key (VAPID) saved in Settings > Notifications is not valid. Paste the real key from Firebase (Project settings > Cloud Messaging > Web Push certificates) and save again.'
            : (e?.message || 'Could not switch notifications on.');
        return false;
    } finally {
        push.busy = false;
    }
}

/** Remove this browser's device on the server and unsubscribe it locally (Web Push or FCM). */
async function dropThisDevice() {
    const token = storedFcmToken();
    if (token) {
        await call('/push/unsubscribe', 'POST', { endpoint: token });
        try { if (push.fcm) { const { m, messaging } = await fcmMessaging(); await m.deleteToken(messaging); } } catch { /* the server already forgot it */ }
        setFcmToken(null);
    }
    const sub = await currentSubscription();
    if (sub) {
        await call('/push/unsubscribe', 'POST', { endpoint: sub.endpoint });
        await sub.unsubscribe();
    }
}

export async function disableHere() {
    push.error = '';
    push.busy = true;
    try {
        await dropThisDevice();
        setUserOff(true);
        await loadPush();
        push.message = 'Notifications are off for this device.';
    } catch (e) {
        push.error = e?.message || 'Could not switch notifications off.';
    } finally {
        push.busy = false;
    }
}

/** Best effort, used when signing out: this device must not keep receiving the signed-out user's alerts. */
export async function unsubscribeForLogout() {
    try {
        await dropThisDevice();
    } catch { /* never block the sign out */ }
}

/**
 * Best effort, used when signing out with "Keep alerts on this device": the subscription stays, the server only marks the
 * device as signed out (it then gets generic alerts without details). Falls back to nothing: never blocks the sign out.
 */
export async function markSignedOut() {
    try {
        const endpoint = storedFcmToken() || (await currentSubscription())?.endpoint;
        if (endpoint) await call('/push/signed-out', 'POST', { endpoint });
    } catch { /* never block the sign out */ }
}

let relinked = false;

/**
 * After signing in again: when this browser already allowed notifications, put it back on the user's device list
 * (a device removed at sign out, or one still marked "signed out", would otherwise never get alerts again). No prompt:
 * the permission is already granted. Runs once per page load and never after the user switched notifications off here.
 */
export async function relinkIfGranted() {
    if (relinked || !push.loaded || !push.allowed || !pushSupported() || Notification.permission !== 'granted' || userOff()) return;
    const mine = push.thisHash ? push.devices.find((d) => d.hash === push.thisHash) : null;
    if (mine && !mine.signed_out) return;
    relinked = true;
    try { await enableHere(); } catch { /* best effort */ }
    push.message = '';
}

export async function removeDevice(id) {
    await call('/push/unsubscribe', 'POST', { id });
    await loadPush();
}

export async function renameDevice(id, label) {
    const r = await call(`/push/devices/${id}`, 'PATCH', { label });
    if (r.ok) await loadPush();
    return r.ok;
}

export async function sendTest() {
    push.error = '';
    const r = await call('/push/test', 'POST');
    push.message = r.body?.message ?? '';
    if (!r.ok || !r.body?.ok) push.error = r.body?.message || 'Could not send the test.';
}

async function sha256(text) {
    const buf = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(text));
    return [...new Uint8Array(buf)].map((b) => b.toString(16).padStart(2, '0')).join('');
}

/**
 * Test THIS browser without the server: asks permission, registers the service worker and shows a notification through it.
 * Proves the browser side (permission, https / localhost, service worker) works, whatever is saved in Settings.
 * @returns {Promise<{ok: boolean, message: string}>}
 */
export async function testBrowser() {
    if (!pushSupported()) {
        return { ok: false, message: 'This browser cannot show push notifications here. It needs https (localhost is fine); on iPhone add the app to the Home Screen first.' };
    }
    try {
        const permission = await Notification.requestPermission();
        push.permission = permission;
        if (permission !== 'granted') return { ok: false, message: 'Notifications are blocked for this site. Click the lock icon next to the address, allow Notifications, then try again.' };
        const reg = await registration();
        await reg.showNotification('Test notification', { body: 'This browser can show notifications.', icon: '/apple-touch-icon.png', badge: '/favicon.png', tag: 'browser-test', data: { url: '/settings/push' } });
        return { ok: true, message: 'Notification shown. If you do not see it, check that Windows / macOS Focus (Do not disturb) is off and the browser is allowed in system notification settings.' };
    } catch (e) {
        return { ok: false, message: e?.message || 'Could not show a notification.' };
    }
}
