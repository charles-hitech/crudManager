<script setup>
// Built at runtime so the compiled chunk has no readable "firebase..." text (technology-detect tools read script contents).
const fbName = ['fire', 'baseConfig'].join('');
const fbPlaceholder = 'const ' + fbName + ' = { apiKey: "…", projectId: "…", … };';
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import { startTimer } from '@/composables/useTimed.js';
import { useCompactCards } from '@/composables/useCompactCards.js';
import ResponseTime from '@/Components/ResponseTime.vue';

import RecipientPicker from '../../Components/RecipientPicker.vue';
import AudiencePicker from '../../Components/AudiencePicker.vue';
import UserSearch from '../../Components/UserSearch.vue';
import { pinHeaders, withMasterPin, confirmDialog } from '@/composables/useConfirm.js';
import { previewSound, setSoundLibrary } from '@/composables/alertSound.js';
import { push, loadPush, enableHere, disableHere, pushSupported, isThisDevice, testBrowser } from '@/composables/usePush.js';

// Settings > Notifications (super admin only), split into sub-tabs: Overview, Events, Devices, Send, Service.
const props = defineProps({ push: { type: Object, required: true } });

const canWrite = computed(() => !!props.push.canWrite);
const f0 = props.push.form ?? {};
const form = useForm({
    enabled: !!f0.enabled,
    provider: f0.provider || 'webpush',
    events: Object.fromEntries((f0.events ?? []).map((e) => [e.key, !!e.on])),
    recipients: {
        default: { everyone: !!f0.recipients?.default?.everyone, roles: [...(f0.recipients?.default?.roles ?? [])], users: [...(f0.recipients?.default?.users ?? [])] },
        events: Object.fromEntries(Object.entries(f0.recipients?.events ?? {}).map(([k, v]) => [k, { everyone: !!v.everyone, roles: [...(v.roles ?? [])], users: [...(v.users ?? [])] }])),
    },
    subject: f0.subject || '',
    sounds: {
        default: f0.sounds?.default || 'chime',
        levels: { critical: 'alarm', high: 'alarm', normal: 'chime', ...(f0.sounds?.levels ?? {}) },
        events: Object.fromEntries((f0.events ?? []).map((e) => [e.key, e.level || 'normal'])),
    },
});
// Sound library (uploaded files + built-in tones) follows the server props, so add / remove shows at once.
const soundOptions = computed(() => props.push.form?.sounds?.options ?? { none: 'None (silent)' });
const library = computed(() => props.push.form?.sounds?.library ?? []);
watch(library, (lib) => {
    setSoundLibrary(Object.fromEntries(lib.filter((s) => s.url).map((s) => [s.id, s.url])));
    // a removed sound falls back on the server; mirror that in the open form
    const ok = (id) => id === 'none' || lib.some((s) => s.id === id);
    if (!ok(form.sounds.default)) form.sounds.default = props.push.form?.sounds?.default ?? 'none';
    for (const lv of Object.keys(form.sounds.levels)) if (!ok(form.sounds.levels[lv])) form.sounds.levels[lv] = props.push.form?.sounds?.levels?.[lv] ?? 'none';
}, { immediate: true });
const newSound = useForm({ name: '', file: null });
const soundFileInput = ref(null);
function addSound() {
    newSound.post('/settings/push/sounds', { forceFormData: true, preserveScroll: true, onSuccess: () => { newSound.reset(); if (soundFileInput.value) soundFileInput.value.value = ''; } });
}
async function removeSound(s) {
    if (!(await confirmDialog({ title: 'Remove this sound?', message: `"${s.name}" is deleted. Any level using it switches to the default tone.`, confirmText: 'Remove', tone: 'danger' }))) return;
    router.delete(`/settings/push/sounds/${s.id}`, { preserveScroll: true });
}
const levelLabels = f0.sounds?.level_labels ?? { critical: 'Critical', high: 'High', normal: 'Normal' };
const events = computed(() => f0.events ?? []);
const allRoles = computed(() => f0.all_roles ?? []);
const allUsers = computed(() => f0.all_users ?? []);
const roleLabel = (r) => `${r.name} · ${r.company}`;
const isCustom = (key) => !!form.recipients.events[key];
const GROUPS = [
    { key: 'jobs', title: 'Jobs', icon: 'bi-arrow-repeat', keys: ['cron_failed'] },
    { key: 'system', title: 'System & integrations', icon: 'bi-cone-striped', keys: ['system', 'backup', 'api_failed', 'queue_failed'] },
    { key: 'access', title: 'Users & roles', icon: 'bi-people', keys: ['user_changes'] },
    { key: 'security', title: 'Security', icon: 'bi-shield-lock', keys: ['login_locked', 'ip_blocked', 'login_failed', 'pin_failed', 'security_scan'] },
    { key: 'database', title: 'Database', icon: 'bi-database', keys: ['db_changes', 'db_error'] },
];
const eventGroups = computed(() => {
    const used = new Set();
    const out = GROUPS.map((g) => ({ ...g, items: events.value.filter((e) => g.keys.includes(e.key)) })).filter((g) => g.items.length);
    out.forEach((g) => g.items.forEach((e) => used.add(e.key)));
    const rest = events.value.filter((e) => !used.has(e.key));
    if (rest.length) out.push({ key: 'other', title: 'Other', icon: 'bi-bell', items: rest });
    return out;
});
// Groups start collapsed; each group has its own switch to turn all its events on or off without opening it.
const groupOpen = ref({});
const groupOnCount = (g) => g.items.filter((e) => form.events[e.key]).length;
const groupState = (g) => (groupOnCount(g) === g.items.length ? 'all' : groupOnCount(g) === 0 ? 'none' : 'some');
function setGroup(g, on) { g.items.forEach((e) => { form.events[e.key] = on; }); }
const allOpen = computed(() => eventGroups.value.every((g) => groupOpen.value[g.key]));
function toggleAllGroups() { const open = !allOpen.value; eventGroups.value.forEach((g) => { groupOpen.value[g.key] = open; }); }
const evOpen = ref({});
function recipientSummary(key) {
    const s = form.recipients.events[key];
    if (!s) return 'Default recipients';
    if (s.everyone) return 'Custom · everyone';
    const n = s.roles.length, u = s.users.length;
    return 'Custom · ' + ([n && n + ' role' + (n > 1 ? 's' : ''), u && u + ' user' + (u > 1 ? 's' : '')].filter(Boolean).join(', ') || 'nobody');
}
function setCustom(key, on) {
    if (on) form.recipients.events[key] = { everyone: form.recipients.default.everyone, roles: [...form.recipients.default.roles], users: [...form.recipients.default.users] };
    else delete form.recipients.events[key];
}
const hasKeys = ref(!!f0.public_key && !!f0.has_private_key);
// ---- Google FCM (Firebase) credentials
const providers = ref(props.push.providers ?? []);
const fcm = reactive({ has_account: !!f0.fcm?.has_account, project_id: f0.fcm?.project_id || '', client_email: f0.fcm?.client_email || '' });
const fcmForm = reactive({ service_account: '', apiKey: f0.fcm?.web?.apiKey || '', projectId: f0.fcm?.web?.projectId || '', messagingSenderId: f0.fcm?.web?.messagingSenderId || '', appId: f0.fcm?.web?.appId || '', vapidKey: f0.fcm?.web?.vapidKey || '' });
const fcmMsg = ref(null);
const fcmWebComplete = computed(() => ['apiKey', 'projectId', 'messagingSenderId', 'appId', 'vapidKey'].every((k) => String(fcmForm[k]).trim() !== ''));
const providerReady = computed(() => !!providers.value.find((p) => p.key === form.provider)?.configured);
function applyFcm(r) {
    if (r.fcm) { fcm.has_account = !!r.fcm.has_account; fcm.project_id = r.fcm.project_id || ''; fcm.client_email = r.fcm.client_email || ''; }
    if (r.providers) providers.value = r.providers;
    if (r.devices) devices.value = r.devices;
    if (r.provider) { form.provider = r.provider; form.defaults({ ...form.data(), provider: r.provider }); }
}
// Guided setup: step 1 key file, step 2 web app config, step 3 VAPID key, step 4 save.
const VAPID_RE = /^[A-Za-z0-9_-]{80,100}$/;
const fcmPaste = ref(false);
const fcmConfigText = ref('');
const fcmKey = computed(() => {
    const raw = fcmForm.service_account.trim();
    if (!raw) return { ok: false, error: '' };
    try {
        const a = JSON.parse(raw);
        if (a?.type !== 'service_account' || !a.project_id || !a.client_email || !a.private_key) return { ok: false, error: 'This JSON is not a service-account key. Download it from Firebase console > Project settings > Service accounts > Generate new private key.' };
        return { ok: true, project_id: a.project_id, client_email: a.client_email, error: '' };
    } catch {
        return { ok: false, error: VAPID_RE.test(raw) ? 'This is a Web Push (VAPID) key, not the service-account file. Use it in step 3, and choose the downloaded .json file here.' : 'This is not valid JSON. Choose the downloaded .json file instead of copying by hand.' };
    }
});
const step1Ok = computed(() => fcmKey.value.ok || (fcm.has_account && !fcmForm.service_account.trim()));
const step2Ok = computed(() => ['apiKey', 'projectId', 'messagingSenderId', 'appId'].every((k) => String(fcmForm[k]).trim() !== ''));
const step3Ok = computed(() => VAPID_RE.test(fcmForm.vapidKey.trim()));
const knownProject = computed(() => fcmKey.value.ok ? fcmKey.value.project_id : fcm.project_id);
const projectMismatch = computed(() => !!knownProject.value && !!fcmForm.projectId.trim() && fcmForm.projectId.trim() !== knownProject.value);
const canSaveFcm = computed(() => step1Ok.value && step2Ok.value && step3Ok.value && !projectMismatch.value);
watch(() => fcmKey.value.project_id, (p) => { if (p && !fcmForm.projectId.trim()) fcmForm.projectId = p; });
watch(fcmConfigText, (t) => {
    for (const k of ['apiKey', 'projectId', 'messagingSenderId', 'appId']) {
        const m = t.match(new RegExp(`["']?${k}["']?\\s*:\\s*["']([^"']+)["']`));
        if (m) fcmForm[k] = m[1].trim();
    }
});
function readJsonFile(e) {
    const file = e.target.files?.[0];
    if (!file) return;
    const reader = new FileReader();
    reader.onload = () => { fcmForm.service_account = String(reader.result || ''); };
    reader.readAsText(file);
    e.target.value = '';
}
async function saveFcm() {
    fcmMsg.value = null;
    await withMasterPin({ title: 'Save FCM settings?', message: 'The service-account key is stored encrypted and never shown again. Enter your master password to continue.', confirmText: 'Save', tone: 'warning' }, async (pin) => {
        busy.value = 'fcm';
        try {
            const web = { apiKey: fcmForm.apiKey, projectId: fcmForm.projectId, messagingSenderId: fcmForm.messagingSenderId, appId: fcmForm.appId, vapidKey: fcmForm.vapidKey };
            const r = await call('/settings/push/fcm', 'POST', pin, { service_account: fcmForm.service_account.trim() || null, web });
            if (r.pinError) return r.pinError;
            fcmMsg.value = r;
            if (r.ok) {
                applyFcm(r); fcmForm.service_account = ''; fcmConfigText.value = ''; await loadPush();
                const c = await call('/settings/push/fcm/check', 'POST'); // test right away
                fcmMsg.value = { ok: c.ok, message: c.ok ? `Saved (encrypted). ${c.message || 'Connection works.'}` : `Saved, but the connection check failed: ${c.message}` };
            }
            return null;
        } finally { busy.value = ''; }
    });
}
async function removeFcm() {
    fcmMsg.value = null;
    await withMasterPin({ title: 'Remove FCM settings?', message: 'The Firebase key is deleted and every FCM device is removed. Web Push becomes the active service. Enter your master password to continue.', confirmText: 'Remove', tone: 'danger' }, async (pin) => {
        busy.value = 'fcm';
        try {
            const r = await call('/settings/push/fcm', 'DELETE', pin);
            if (r.pinError) return r.pinError;
            fcmMsg.value = r;
            if (r.ok) { applyFcm(r); Object.assign(fcmForm, { service_account: '', apiKey: '', projectId: '', messagingSenderId: '', appId: '', vapidKey: '' }); await loadPush(); }
            return null;
        } finally { busy.value = ''; }
    });
}
async function checkFcm() {
    busy.value = 'fcmcheck';
    fcmMsg.value = null;
    try { fcmMsg.value = await call('/settings/push/fcm/check', 'POST'); } finally { busy.value = ''; }
}
const publicKey = ref(f0.public_key || '');
const devices = ref(props.push.devices ?? []);
const msg = ref(null); // { ok, message }
const busy = ref('');
const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content ?? '';
const supported = pushSupported();
// Judge the address the browser is really on (not APP_URL): https and localhost / 127.0.0.1 are all fine for push.
const secureContext = window.isSecureContext;
const origin = window.location.origin;

onMounted(loadPush);

function save() {
    form.post('/settings/push', { preserveScroll: true, onSuccess: () => { msg.value = null; } });
}

// ---- custom notification
const custom = ref({ title: '', body: '', url: '', audience: 'all', roles: [], user_ids: [] });
const customMsg = ref(null);
// Preview: how many users the message reaches, and how many of them have a device (the rest only see it in the bell).
const preview = computed(() => {
    const c = custom.value;
    const ids = c.audience === 'all' ? allUsers.value.map((u) => u.id)
        : c.audience === 'roles' ? allUsers.value.filter((u) => c.roles.includes(u.role)).map((u) => u.id)
            : [...c.user_ids];
    const withDevice = new Set(devices.value.filter((d) => d.provider === form.provider).map((d) => d.user_id));
    return { users: ids.length, devices: ids.filter((i) => withDevice.has(i)).length };
});
const customReady = computed(() => custom.value.title.trim() && custom.value.body.trim() && (custom.value.audience === 'all' || (custom.value.audience === 'roles' ? custom.value.roles.length : custom.value.user_ids.length)));
const formCard = ref(null);
function openCompose(prefill) {
    co.form = true; // the form card starts collapsed; "Use again" opens it
    custom.value = prefill;
    customMsg.value = null;
    setTimeout(() => formCard.value?.scrollIntoView({ behavior: 'smooth', block: 'start' }), 60);
}
function resetCompose() {
    custom.value = { title: '', body: '', url: '', audience: 'all', roles: [], user_ids: [] };
    customMsg.value = null;
}
async function sendCustom() {
    busy.value = 'custom';
    customMsg.value = null;
    try {
        const r = await call('/settings/push/send', 'POST', null, { ...custom.value, url: custom.value.url.trim() || null });
        customMsg.value = r;
        if (r.devices) devices.value = r.devices;
        if (r.ok) { custom.value.title = ''; custom.value.body = ''; custom.value.url = ''; }
        await loadHistory(1);
    } finally { busy.value = ''; }
}

// ---- sent custom notifications (list, filters, pages, details)
const hist = reactive({ items: [], page: 1, last_page: 1, total: 0, loading: false, loaded: false, search: '', audience: '', date_from: '', date_to: '', per_page: 10 });
const detail = ref(null); // the sent notification shown in the details modal
let histTimer = null;
async function loadHistory(page = hist.page) {
    hist.loading = true;
    try {
        const q = new URLSearchParams({ page: String(page), per_page: String(hist.per_page) });
        for (const k of ['search', 'audience', 'date_from', 'date_to']) if (hist[k]) q.set(k, hist[k]);
        const res = await fetch('/settings/push/broadcasts?' + q, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        if (!res.ok) return;
        const b = await res.json();
        Object.assign(hist, { items: b.items ?? [], page: b.page, last_page: b.last_page, total: b.total, loaded: true });
    } finally { hist.loading = false; }
}
watch(() => [hist.audience, hist.date_from, hist.date_to, hist.per_page], () => loadHistory(1));
watch(() => hist.search, () => { clearTimeout(histTimer); histTimer = setTimeout(() => loadHistory(1), 350); });
const histFiltered = computed(() => !!(hist.search || hist.audience || hist.date_from || hist.date_to));
function histReset() { Object.assign(hist, { search: '', audience: '', date_from: '', date_to: '' }); }
function useAgain(b) {
    detail.value = null;
    openCompose({ title: b.title, body: b.body, url: b.url || '', audience: b.audience, roles: [...(b.roles ?? [])], user_ids: [...(b.user_ids ?? [])] });
}
const resultPill = (b) => (b.devices === 0 ? { cls: 'muted', text: 'Bell only' } : b.queued ? { cls: 'info', text: 'Queued' } : b.failed ? { cls: 'warn', text: `${b.delivered} ok · ${b.failed} failed` } : { cls: 'ok', text: `${b.delivered} delivered` });
const histWhen = (iso) => new Date(iso).toLocaleString(undefined, { day: 'numeric', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit' });
async function call(url, method = 'POST', pin = null, payload = null) {
    const lap = startTimer();
    const res = await fetch(url, { method, credentials: 'same-origin', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf(), ...(payload ? { 'Content-Type': 'application/json' } : {}), ...(pin ? pinHeaders(pin) : {}) }, body: payload ? JSON.stringify(payload) : undefined });
    const body = await res.json().catch(() => ({}));
    const ms = lap();
    if (body?.errors?.master_password) return { ok: false, pinError: body.errors.master_password[0] };
    return res.ok ? { ...body, ms } : { ok: false, ms, message: body?.message || `Request failed (HTTP ${res.status}).` };
}

async function generateKeys() {
    msg.value = null;
    await withMasterPin({
        title: hasKeys.value ? 'Generate new keys?' : 'Generate keys?',
        message: hasKeys.value ? 'Every registered device stops receiving notifications and has to switch them on again. Enter your master password to continue.' : 'This creates the keys that sign your notifications (free, nothing to register with Google). Enter your master password to continue.',
        confirmText: 'Generate',
        tone: hasKeys.value ? 'danger' : 'warning',
    }, async (pin) => {
        busy.value = 'keys';
        try {
            const r = await call('/settings/push/generate', 'POST', pin);
            if (r.pinError) return r.pinError;
            msg.value = r;
            if (r.ok) { hasKeys.value = true; publicKey.value = r.public_key; devices.value = r.devices ?? []; await loadPush(); }
            return null;
        } finally { busy.value = ''; }
    });
}

// Add a phone by pasting its FCM device token (Google FCM only).
const addOpen = ref(false);
const addForm = reactive({ users: [], label: '', token: '' });
const addMsg = ref(null);
const canAddDevice = computed(() => form.provider === 'fcm');
watch(() => addForm.users, (v) => { if (v.length > 1) addForm.users = [v[v.length - 1]]; });
async function addDevice() {
    addMsg.value = null;
    if (!addForm.users.length || addForm.token.trim().length < 20) { addMsg.value = { ok: false, message: 'Choose a user and paste the device token.' }; return; }
    await withMasterPin({ title: 'Add this device?', message: 'Google checks the token first. Enter your master password to continue.', confirmText: 'Add device', tone: 'warning' }, async (pin) => {
        busy.value = 'adddev';
        try {
            const r = await call('/settings/push/devices', 'POST', pin, { user_id: addForm.users[0], token: addForm.token.trim(), label: addForm.label.trim() || null });
            if (r.pinError) return r.pinError;
            addMsg.value = r;
            if (r.ok) { devices.value = r.devices ?? devices.value; Object.assign(addForm, { users: [], label: '', token: '' }); await loadPush(); }
            return null;
        } finally { busy.value = ''; }
    });
}
async function removeDevice(d) {
    if (!(await confirmDialog({ title: 'Remove this device?', message: `${d.user} will stop getting notifications on "${d.label}".`, confirmText: 'Remove', tone: 'danger' }))) return;
    const r = await call(`/settings/push/devices/${d.id}`, 'DELETE');
    if (r.ok) devices.value = r.devices ?? devices.value.filter((x) => x.id !== d.id);
    else msg.value = r;
}
// Test now (no queue): every device of mine, or one device from the list (e.g. a phone).
async function adminTest(device = null, level = null) {
    busy.value = device ? 'test-' + device.id : 'test';
    msg.value = null;
    arrival.value = null;
    try {
        const r = await call('/settings/push/test', 'POST', null, { ...(device ? { device_id: device.id } : {}), ...(level ? { level } : {}) });
        msg.value = r;
        if (r.devices) devices.value = r.devices;
        await loadPush();
        if (!r.ok) return;
        // Did THIS browser actually get it? Only a test that includes this browser can tell.
        const here = push.devices.find(isThisDevice);
        if (device && (!here || here.id !== device.id)) { arrival.value = 'other'; return; }
        if (!here) { arrival.value = 'nothere'; return; }
        arrival.value = 'waiting';
        const t0 = Date.now() - 1000;
        for (let i = 0; i < 12 && push.lastReceived < t0; i++) await new Promise((res) => setTimeout(res, 500));
        arrival.value = push.lastReceived >= t0 ? 'ok' : 'missing';
    } catch (e) {
        arrival.value = 'error';
        console.error('push arrival check failed', e);
    } finally { busy.value = ''; }
}
const arrival = ref(null); // null | waiting | ok | missing | other | nothere | error
const when = (v) => (v ? new Date(v).toLocaleString(undefined, { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' }) : 'never');
const ready = computed(() => providerReady.value && form.enabled);
const dirty = computed(() => form.isDirty);
const browserMsg = ref(null);
async function checkBrowser() {
    busy.value = 'browser';
    browserMsg.value = null;
    try { browserMsg.value = await testBrowser(); } finally { busy.value = ''; }
}

// ---- sub-tabs
const SUBS = [
    { key: 'overview', label: 'Overview', icon: 'bi-speedometer2' },
    { key: 'events', label: 'Events', icon: 'bi-lightning-charge' },
    { key: 'devices', label: 'Devices', icon: 'bi-phone' },
    { key: 'send', label: 'Custom notification', icon: 'bi-megaphone' },
    { key: 'service', label: 'Service', icon: 'bi-cloud-arrow-up' },
];
const stored = typeof sessionStorage !== 'undefined' ? sessionStorage.getItem('notif:tab') : null;
const sub = ref(SUBS.some((t) => t.key === stored) ? stored : 'overview');
watch(sub, (v) => { try { sessionStorage.setItem('notif:tab', v); } catch { /* private mode */ } if (v === 'send' && !hist.loaded) loadHistory(1); });
onMounted(() => { if (sub.value === 'send') loadHistory(1); document.addEventListener('keydown', onEsc); });
onBeforeUnmount(() => document.removeEventListener('keydown', onEsc));
function onEsc(e) {
    if (e.key !== 'Escape') return;
    detail.value = null;
}
const showSave = computed(() => canWrite.value && ['overview', 'events', 'service'].includes(sub.value));
const eventsOn = computed(() => events.value.filter((e) => form.events[e.key]).length);
const thisEnabled = computed(() => push.devices.some(isThisDevice));
// Overview checklist: what still stands between "off" and "alerts reach people".
// Overview / Events / Devices cards start collapsed; clicking a card header (not a control inside it) opens or closes it.
const co = reactive({});
const { compact, shown } = useCompactCards();
const tog = (k, e) => { if (compact.value && !e.target.closest('input, label, button, a, select, textarea')) co[k] = !co[k]; };
const steps = computed(() => [
    { key: 'keys', ok: providerReady.value, title: form.provider === 'fcm' ? 'Google FCM credentials' : 'Keys', text: providerReady.value ? (form.provider === 'fcm' ? `Connected to the Firebase project "${fcm.project_id}".` : 'The signing keys are ready.') : (form.provider === 'fcm' ? 'Paste the Firebase key and web app config.' : 'Create the signing keys (free).'), action: { label: 'Service', go: 'service' } },
    { key: 'on', ok: form.enabled && providerReady.value, title: 'Push switched on', text: form.enabled ? 'Notifications are pushed to devices.' : 'Turn on "Send push notifications" above, then save.', action: null },
    { key: 'https', ok: secureContext && !!f0.https, warn: secureContext && !f0.https, title: 'Secure connection', text: !secureContext ? `Browsers allow push on https or localhost only (now ).` : f0.https ? 'Site is on https: phones can subscribe.' : `Phones need https: set APP_URL to the https address in .env (now ).`, action: null },
    { key: 'device', ok: thisEnabled.value, title: 'This browser', text: thisEnabled.value ? 'This browser is registered and will get alerts.' : 'Register this browser to get alerts and test.', action: { label: 'Devices', go: 'devices' } },
]);
const permissionText = computed(() => ({ granted: 'Allowed', denied: 'Blocked', default: 'Not asked yet', unsupported: 'Not supported' }[push.permission] ?? push.permission));
</script>

<template>
    <div :class="['np-wrap', { wide: sub === 'send', 'np-fixed': !compact }]">
        <!-- Sub-tabs -->
        <ul class="np-tabs st-sub" role="tablist">
            <li v-for="t in SUBS" :key="t.key">
                <button type="button" role="tab" :aria-selected="sub === t.key" :class="['np-tab', { on: sub === t.key }]" @click="sub = t.key">
                    <i :class="['bi', t.icon]"></i><span>{{ t.label }}</span>
                    <span v-if="t.key === 'events'" class="np-badge">{{ eventsOn }}/{{ events.length }}</span>
                    <span v-else-if="t.key === 'devices'" class="np-badge">{{ devices.length }}</span>
                    <span v-else-if="t.key === 'service'" :class="['np-dot', hasKeys ? 'ok' : 'warn']" :title="hasKeys ? 'Keys ready' : 'Keys needed'"></span>
                    <span v-else-if="t.key === 'overview' && dirty" class="np-dot warn" title="Unsaved changes"></span>
                </button>
            </li>
        </ul>

        <!-- ============ Overview ============ -->
        <section v-show="sub === 'overview'" class="np-panel">
            <div :class="['gs-card', { open: shown(co.push) }]">
                <div class="gs-head" @click="tog('push', $event)">
                    <span class="gs-icon"><i class="bi bi-bell"></i></span>
                    <h5>Push notifications</h5>
                    <span :class="['gs-pill', ready ? 'ok' : 'muted']">{{ ready ? 'On' : 'Off' }}</span>
                </div>
                <p class="gs-note">Alerts to signed-in users' browsers and phones, even when the app is closed. Free Web Push, no Google account needed.</p>
                <div class="gs-row">
                    <div>
                        <label class="fw-semibold" for="push_enabled">Send push notifications</label>
                        <div class="small text-muted">Off = nothing is pushed (devices stay saved). The bell inbox still fills.</div>
                    </div>
                    <div class="form-check form-switch m-0"><input id="push_enabled" v-model="form.enabled" class="form-check-input" type="checkbox" role="switch" :disabled="!canWrite || !providerReady" /></div>
                </div>
                <div v-if="form.errors.enabled" class="text-danger small mt-1">{{ form.errors.enabled }}</div>
            </div>

            <div :class="['gs-card', { open: shown(co.check) }]">
                <div class="gs-head" @click="tog('check', $event)"><span class="gs-icon"><i class="bi bi-list-check"></i></span><h5>Setup checklist</h5><span class="gs-pill muted">{{ steps.filter((x) => x.ok).length }}/{{ steps.length }}</span></div>
                <div v-for="(st, i) in steps" :key="st.key" class="np-step">
                    <span :class="['np-num', st.ok ? 'ok' : st.warn ? 'warn' : '']"><i v-if="st.ok" class="bi bi-check-lg"></i><i v-else-if="st.warn" class="bi bi-exclamation-lg"></i><template v-else>{{ i + 1 }}</template></span>
                    <div class="flex-grow-1 np-step-body"><div class="fw-semibold np-step-title">{{ st.title }}</div><div class="small text-muted np-step-text">{{ st.text }}</div></div>
                    <button v-if="st.action && !st.ok" type="button" class="btn btn-sm btn-outline-primary np-step-go" @click="sub = st.action.go">{{ st.action.label }}<i class="bi bi-arrow-right ms-1"></i></button>
                </div>
            </div>

            <div :class="['gs-card', { open: shown(co.test) }]">
                <div class="gs-head" @click="tog('test', $event)"><span class="gs-icon"><i class="bi bi-send-check"></i></span><h5>Test</h5></div>
                <div v-if="!providerReady" class="small text-muted">Set up the service first (Service tab), then you can send a test.</div>
                <template v-else>
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <button type="button" class="btn btn-sm btn-outline-primary" :disabled="busy === 'test' || !push.devices.length" @click="adminTest()"><i class="bi bi-send me-1"></i>{{ busy === 'test' ? 'Sending…' : 'Send test notification' }}</button>
                        <span class="small text-muted">{{ push.devices.length ? 'Goes to your devices of the active service right now.' : 'Enable a device first (Devices tab), then test.' }}</span>
                    </div>
                    <div class="d-flex flex-wrap align-items-center gap-2 mt-2">
                        <span class="small text-muted">Test a level:</span>
                        <button v-for="lv in ['critical', 'high', 'normal']" :key="lv" type="button" class="btn btn-sm btn-outline-secondary" :disabled="busy === 'test' || !push.devices.length" @click="adminTest(null, lv)">{{ levelLabels[lv] || lv }}</button>
                    </div>
                    <ResponseTime v-if="msg && msg.ms != null" :ms="msg.ms" />
                    <div v-if="msg" :class="['small mt-0', msg.ok ? 'text-success' : 'text-danger']"><i :class="['bi me-1', msg.ok ? 'bi-check-circle' : 'bi-x-circle']"></i>{{ msg.message }}</div>
                    <div v-if="arrival === 'waiting'" class="small mt-1 text-muted"><span class="spinner-border spinner-border-sm me-1"></span>Waiting for this browser to receive it…</div>
                    <div v-else-if="arrival === 'other'" class="small mt-1 text-muted"><i class="bi bi-info-circle me-1"></i>That test went to another device, so this browser was not checked.</div>
                    <div v-else-if="arrival === 'nothere'" class="small mt-1 text-warning"><i class="bi bi-exclamation-circle me-1"></i>This browser is not one of the registered devices (use "Enable on this device"), so receipt cannot be checked.</div>
                    <div v-else-if="arrival === 'error'" class="small mt-1 text-danger"><i class="bi bi-x-circle me-1"></i>The receipt check failed (see the browser console, F12).</div>
                    <div v-else-if="arrival === 'ok'" class="small mt-1 text-success"><i class="bi bi-check-circle me-1"></i>This browser received it. If no popup appeared, Windows / macOS is hiding it: turn off Focus assist / Do not disturb, and allow your browser under system Settings &rsaquo; Notifications.</div>
                    <div v-else-if="arrival === 'missing'" class="small mt-1 text-danger"><i class="bi bi-x-circle me-1"></i>The push service accepted it but this browser did not receive it within 6 seconds. Open <code>chrome://serviceworker-internals</code> and check that /sw.js is running, then try "Turn off here" and "Enable on this device" again.</div>
                </template>
                <div class="small text-muted mt-3">Real notifications are queued: keep <code>php artisan queue:work</code> running. The test buttons send immediately.</div>
            </div>
        </section>

        <!-- ============ Events ============ -->
        <section v-show="sub === 'events'" class="np-panel">
            <div :class="['gs-card', { open: shown(co.what) }]">
                <div class="gs-head" @click="tog('what', $event)"><span class="gs-icon"><i class="bi bi-lightning-charge"></i></span><h5>What to send</h5><span class="gs-pill muted">{{ eventsOn }}/{{ events.length }} on</span><button type="button" class="np-expall ms-auto" :title="allOpen ? 'Collapse every group' : 'Expand every group'" @click="toggleAllGroups"><i :class="['bi', allOpen ? 'bi-arrows-collapse' : 'bi-arrows-expand']"></i><span>{{ allOpen ? 'Collapse' : 'Expand' }}</span></button></div>
                <p class="gs-note">Switch an event on or off. Open an event to give it its own recipients instead of the default.</p>
                <div v-for="g in eventGroups" :key="g.key" class="np-group">
                    <div :class="['np-ghead', { open: groupOpen[g.key] }]">
                        <button type="button" class="np-gtoggle" :aria-expanded="!!groupOpen[g.key]" @click="groupOpen[g.key] = !groupOpen[g.key]">
                            <span class="np-gic"><i :class="['bi', g.icon]"></i></span>
                            <span class="np-gtx"><span class="fw-semibold">{{ g.title }}</span><small>{{ groupOnCount(g) }} of {{ g.items.length }} on</small></span>
                        </button>
                        <div class="form-check form-switch m-0" :title="groupState(g) === 'all' ? 'Turn this group off' : 'Turn this group on'">
                            <input class="form-check-input" type="checkbox" role="switch" :checked="groupState(g) === 'all'" :indeterminate.prop="groupState(g) === 'some'" :disabled="!canWrite" :aria-label="'All ' + g.title + ' events'" @change="setGroup(g, $event.target.checked)" />
                        </div>
                        <button type="button" class="np-gcaret-btn" :aria-label="groupOpen[g.key] ? 'Collapse ' + g.title : 'Expand ' + g.title" @click="groupOpen[g.key] = !groupOpen[g.key]"><i :class="['bi', groupOpen[g.key] ? 'bi-chevron-up' : 'bi-chevron-down']"></i></button>
                    </div>
                    <div v-show="groupOpen[g.key]">
                        <div v-for="e in g.items" :key="e.key" :class="['np-ev', { off: !form.events[e.key], open: evOpen[e.key] }]">
                            <div class="np-evtop">
                                <button type="button" class="np-evname" @click="evOpen[e.key] = !evOpen[e.key]">
                                    <i :class="['bi me-2', evOpen[e.key] ? 'bi-caret-down-fill' : 'bi-caret-right-fill']"></i>{{ e.label }}
                                </button>
                                <span :class="['np-pill', isCustom(e.key) ? 'custom' : '']" :title="isCustom(e.key) ? 'Own recipients' : 'Uses the default recipients'">{{ recipientSummary(e.key) }}</span>
                                <div class="form-check form-switch m-0"><input :id="'ev-' + e.key" v-model="form.events[e.key]" class="form-check-input" type="checkbox" role="switch" :disabled="!canWrite" :aria-label="e.label" /></div>
                            </div>
                            <div v-show="evOpen[e.key]" class="np-evbody">
                                <div class="np-help">{{ e.help }}</div>
                                <div class="np-rowline mb-2">
                                    <span class="np-rl">Recipients</span>
                                    <span class="np-seg2" role="radiogroup">
                                        <label :class="{ on: !isCustom(e.key) }"><input type="radio" :checked="!isCustom(e.key)" :disabled="!canWrite" @change="setCustom(e.key, false)" />Default</label>
                                        <label :class="{ on: isCustom(e.key) }"><input type="radio" :checked="isCustom(e.key)" :disabled="!canWrite" @change="setCustom(e.key, true)" />Custom</label>
                                    </span>
                                </div>
                                <RecipientPicker v-if="isCustom(e.key)" v-model="form.recipients.events[e.key]" :roles="allRoles" :users="allUsers" :disabled="!canWrite" />
                                <div class="np-rowline mt-2">
                                    <span class="np-rl">Level</span>
                                    <select v-model="form.sounds.events[e.key]" class="form-select form-select-sm d-inline-block w-auto" :disabled="!canWrite" :aria-label="e.label + ' level'">
                                        <option v-for="(label, lv) in levelLabels" :key="lv" :value="lv">{{ label }}</option>
                                    </select>
                                    <button type="button" class="btn btn-sm btn-outline-secondary ms-2" title="Play this level's sound" @click="previewSound(form.sounds.levels[form.sounds.events[e.key]])"><i class="bi bi-play-fill"></i></button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div :class="['gs-card', { open: shown(co.sounds) }]">
                <div class="gs-head" @click="tog('sounds', $event)"><span class="gs-icon"><i class="bi bi-volume-up"></i></span><h5>Alert sounds</h5></div>
                <p class="gs-note">Tone played in the app when an alert arrives; each event has a level. Closed browser or locked phone use their own sound (Critical / High alerts are marked 🚨 / ⚠️ and stay on screen).</p>
                <div class="np-sounds">
                    <div class="np-srow">
                        <span class="np-slabel">Default</span>
                        <select v-model="form.sounds.default" class="form-select form-select-sm" :disabled="!canWrite" aria-label="Default sound"><option v-for="(label, k) in soundOptions" :key="k" :value="k">{{ label }}</option></select>
                        <button type="button" class="btn btn-sm btn-outline-secondary" title="Play" @click="previewSound(form.sounds.default)"><i class="bi bi-play-fill"></i></button>
                    </div>
                    <div v-for="(label, lv) in levelLabels" :key="lv" class="np-srow">
                        <span class="np-slabel"><span :class="['np-lvdot', lv]"></span>{{ label }}</span>
                        <select v-model="form.sounds.levels[lv]" class="form-select form-select-sm" :disabled="!canWrite" :aria-label="label + ' sound'"><option v-for="(sl, k) in soundOptions" :key="k" :value="k">{{ sl }}</option></select>
                        <button type="button" class="btn btn-sm btn-outline-secondary" title="Play" @click="previewSound(form.sounds.levels[lv])"><i class="bi bi-play-fill"></i></button>
                    </div>
                </div>

                <h6 class="mt-3 mb-2">Sound library</h6>
                <div class="np-sounds">
                    <div v-for="s in library" :key="s.id" class="np-srow">
                        <span class="np-slabel"><i :class="['bi me-1', s.url ? 'bi-file-earmark-music' : 'bi-soundwave']"></i>{{ s.name }}</span>
                        <span class="small text-muted flex-grow-1">{{ s.url ? 'Uploaded' : 'Built-in' }}</span>
                        <button type="button" class="btn btn-sm btn-outline-secondary" title="Play" @click="previewSound(s.id)"><i class="bi bi-play-fill"></i></button>
                        <button v-if="canWrite" type="button" class="btn btn-sm btn-outline-danger" title="Remove" @click="removeSound(s)"><i class="bi bi-trash"></i></button>
                    </div>
                    <div v-if="!library.length" class="small text-muted">No sounds. Add one below (alerts stay silent until then).</div>
                    <form v-if="canWrite" class="np-srow flex-wrap" @submit.prevent="addSound">
                        <input v-model="newSound.name" type="text" maxlength="40" class="form-control form-control-sm" style="max-width: 150px" placeholder="Name" aria-label="Sound name" required>
                        <input ref="soundFileInput" type="file" accept=".mp3,.wav,.ogg,.m4a,audio/*" class="form-control form-control-sm" style="max-width: 220px" aria-label="Sound file" required @change="newSound.file = $event.target.files[0] || null">
                        <button type="submit" class="btn btn-sm btn-primary" :disabled="newSound.processing || !newSound.file || !newSound.name.trim()"><i class="bi bi-upload me-1"></i>Add sound</button>
                        <div class="w-100 small text-muted">mp3, wav, ogg or m4a, up to 300 KB. Keep it short: playback stops after 5 seconds.</div>
                        <div v-if="newSound.errors.name || newSound.errors.file" class="w-100 small text-danger">{{ newSound.errors.name || newSound.errors.file }}</div>
                    </form>
                </div>
            </div>

            <div :class="['gs-card', { open: shown(co.who) }]">
                <div class="gs-head" @click="tog('who', $event)"><span class="gs-icon"><i class="bi bi-people"></i></span><h5>Who gets them</h5></div>
                <p class="gs-note">Default recipients for every event. Company events reach only users who can use that company.</p>
                <RecipientPicker v-model="form.recipients.default" :roles="allRoles" :users="allUsers" :disabled="!canWrite" />
            </div>
        </section>

        <!-- ============ Devices ============ -->
        <section v-show="sub === 'devices'" class="np-panel">
            <div :class="['gs-card', { open: shown(co.thisdev) }]">
                <div class="gs-head" @click="tog('thisdev', $event)"><span class="gs-icon"><i class="bi bi-phone"></i></span><h5>This device</h5><span :class="['gs-pill', thisEnabled ? 'ok' : 'muted']">{{ thisEnabled ? 'Registered' : 'Not registered' }}</span></div>
                <div class="np-check">
                    <div class="small mb-2">
                        <span class="me-3"><i :class="['bi me-1', supported ? 'bi-check-circle text-success' : 'bi-x-circle text-danger']"></i>{{ supported ? 'Browser supports push' : 'Browser cannot push here (needs https)' }}</span>
                        <span><i :class="['bi me-1', push.permission === 'granted' ? 'bi-check-circle text-success' : push.permission === 'denied' ? 'bi-x-circle text-danger' : 'bi-dash-circle text-muted']"></i>Permission: {{ permissionText }}</span>
                    </div>
                    <button type="button" class="btn btn-sm btn-outline-primary" :disabled="busy === 'browser'" @click="checkBrowser"><i class="bi bi-browser-chrome me-1"></i>{{ busy === 'browser' ? 'Checking…' : 'Test this browser' }}</button>
                    <div v-if="browserMsg" :class="['small mt-2', browserMsg.ok ? 'text-success' : 'text-danger']">{{ browserMsg.message }}</div>
                </div>

                <div v-if="!push.allowed" class="small text-muted mt-3">To receive real alerts on this device: generate the keys, switch <strong>Send push notifications</strong> on, include your own role under <em>Who gets them</em>, then press <strong>Save settings</strong>.</div>
                <template v-else>
                    <div v-if="!supported" class="gs-status warn mt-3"><i class="bi bi-exclamation-triangle"></i><div>This browser cannot receive push notifications (needs https; on iPhone add to Home Screen).</div></div>
                    <div class="d-flex flex-wrap gap-2 mt-3">
                        <button v-if="!thisEnabled" type="button" class="btn btn-sm btn-primary" :disabled="push.busy || !supported" @click="enableHere()"><i class="bi bi-bell me-1"></i>Enable on this device</button>
                        <button v-else type="button" class="btn btn-sm btn-outline-secondary" :disabled="push.busy" @click="disableHere"><i class="bi bi-bell-slash me-1"></i>Turn off here</button>
                    </div>
                    <div v-if="push.error" class="text-danger small mt-2">{{ push.error }}</div>
                    <div v-else-if="push.message" class="text-success small mt-2">{{ push.message }}</div>
                </template>
            </div>

            <div :class="['gs-card', { open: shown(co.alldev) }]">
                <div class="gs-head" @click="tog('alldev', $event)"><span class="gs-icon"><i class="bi bi-phone-vibrate"></i></span><h5>All devices</h5><span class="gs-pill muted">{{ devices.length }}</span><button v-if="canWrite" type="button" class="btn btn-sm btn-outline-primary ms-auto" @click="addOpen = !addOpen"><i class="bi bi-plus-lg me-1"></i>Add phone manually</button></div>
                <div v-if="addOpen" class="np-add">
                    <div v-if="!canAddDevice" class="small text-warning"><i class="bi bi-exclamation-triangle me-1"></i>Manual add works with Google FCM only. Select it in the Service tab first.</div>
                    <template v-else>
                        <label class="form-label small fw-semibold mb-1">User</label>
                        <UserSearch v-model="addForm.users" :users="allUsers" />
                        <label class="form-label small fw-semibold mb-1 mt-2">Device name <span class="text-muted fw-normal">(optional)</span></label>
                        <input v-model="addForm.label" type="text" maxlength="80" class="form-control form-control-sm" placeholder="e.g. Ram's Pixel 8" />
                        <label class="form-label small fw-semibold mb-1 mt-2">Device token (FCM registration token)</label>
                        <textarea v-model="addForm.token" rows="3" class="form-control form-control-sm font-monospace" placeholder="Paste the long token from the phone or app"></textarea>
                        <div class="small text-muted mt-1">It must come from the same Firebase project as the saved key. It is checked with Google before saving.</div>
                        <div class="d-flex align-items-center gap-2 mt-2">
                            <button type="button" class="btn btn-sm btn-primary" :disabled="busy === 'adddev'" @click="addDevice"><i class="bi bi-plus-circle me-1"></i>Add device</button>
                            <button type="button" class="btn btn-sm btn-light" @click="addOpen = false">Close</button>
                        </div>
                        <div v-if="addMsg" :class="['small mt-2', addMsg.ok ? 'text-success' : 'text-danger']"><i :class="['bi me-1', addMsg.ok ? 'bi-check-circle' : 'bi-x-circle']"></i>{{ addMsg.message }}</div>
                    </template>
                </div>
                <div v-if="!devices.length" class="small text-muted">No device has notifications switched on yet.</div>
                <div v-else class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead><tr><th>User</th><th>Device</th><th>Service</th><th>Last sent</th><th></th></tr></thead>
                        <tbody>
                            <tr v-for="d in devices" :key="d.id">
                                <td class="text-nowrap">{{ d.user }}<div class="small text-muted">{{ d.role }}</div></td>
                                <td>{{ d.label }}<div v-if="d.failed" class="small text-warning">{{ d.failed }} failed</div></td>
                                <td><span :class="['gs-pill', d.provider === 'fcm' ? 'info' : 'muted']">{{ d.provider === 'fcm' ? 'Google FCM' : 'Web Push' }}</span><div v-if="d.provider !== form.provider" class="small text-muted">not active</div></td>
                                <td class="small text-muted text-nowrap">{{ when(d.last_used_at) }}</td>
                                <td class="text-end text-nowrap">
                                    <button v-if="canWrite" type="button" class="btn btn-sm btn-link py-0" title="Send a test to this device" :disabled="busy === 'test-' + d.id" @click="adminTest(d)"><i :class="['bi', busy === 'test-' + d.id ? 'bi-hourglass-split' : 'bi-send']"></i></button>
                                    <button v-if="canWrite" type="button" class="btn btn-sm btn-link text-danger py-0" title="Remove" @click="removeDevice(d)"><i class="bi bi-trash3"></i></button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <ResponseTime v-if="msg && msg.ms != null && sub === 'devices'" :ms="msg.ms" />
                <div v-if="msg && sub === 'devices'" :class="['small mt-0', msg.ok ? 'text-success' : 'text-danger']"><i :class="['bi me-1', msg.ok ? 'bi-check-circle' : 'bi-x-circle']"></i>{{ msg.message }}</div>
                <div v-if="arrival === 'waiting' && sub === 'devices'" class="small mt-1 text-muted"><span class="spinner-border spinner-border-sm me-1"></span>Waiting for this browser to receive it…</div>

                <details class="np-how mt-3">
                    <summary><i class="bi bi-phone-vibrate me-1"></i>How to add a phone</summary>
                    <ol class="small ps-3 mt-2 mb-2">
                        <li>Open this site on the phone over <strong>https</strong> and sign in.</li>
                        <li>Profile menu (top right) &rsaquo; <strong>Notifications</strong> &rsaquo; <strong>Enable on this device</strong>, and allow notifications. With Google FCM the phone gets its own device token and is saved here as an FCM device.</li>
                        <li>Its device appears in the list above. Press the <i class="bi bi-send"></i> button on that row to test it.</li>
                        <li>Or press <strong>Add phone manually</strong> above and paste the phone's FCM device token (Google FCM only).</li>
                    </ol>
                    <div class="small text-muted mb-1">Devices belong to the service that was active when they were enabled. If you switch the service, phones have to press Enable again.</div>
                    <div class="small text-muted">Android Chrome works in the browser. iPhone (iOS 16.4+): Share &rsaquo; <em>Add to Home Screen</em> first, then open it from the Home Screen icon.</div>
                </details>
            </div>
        </section>

        <!-- ============ Send ============ -->
        <section v-show="sub === 'send'" class="np-panel">
            <div class="np-split">
            <div class="np-left">
            <!-- Sent notifications -->
            <div :class="['gs-card', { open: shown(co.sent) }]">
                <div class="gs-head" @click="tog('sent', $event)">
                    <span class="gs-icon"><i class="bi bi-megaphone"></i></span><h5>Sent notifications</h5><span class="gs-pill muted">{{ hist.total }}</span>
                </div>
                <p class="gs-note mb-2">Custom notifications you sent. Open a row for its details, or press <strong>Use again</strong> there to fill the form on the right.</p>
                <div class="np-hbar">
                    <div class="np-hf np-hgrow"><label class="np-lbl">Search</label><input v-model="hist.search" type="search" class="form-control form-control-sm" placeholder="Title or message" /></div>
                    <div class="np-hf"><label class="np-lbl">Sent to</label>
                        <select v-model="hist.audience" class="form-select form-select-sm"><option value="">Anyone</option><option value="all">Everyone</option><option value="roles">Roles</option><option value="users">Users</option></select>
                    </div>
                    <div class="np-hf"><label class="np-lbl">From</label><input v-model="hist.date_from" type="date" class="form-control form-control-sm" :max="hist.date_to || undefined" /></div>
                    <div class="np-hf"><label class="np-lbl">To</label><input v-model="hist.date_to" type="date" class="form-control form-control-sm" :min="hist.date_from || undefined" /></div>
                    <div class="np-hf"><label class="np-lbl">Show</label>
                        <select v-model="hist.per_page" class="form-select form-select-sm"><option :value="10">10</option><option :value="25">25</option><option :value="50">50</option></select>
                    </div>
                    <button v-if="histFiltered" type="button" class="btn btn-sm btn-outline-secondary" @click="histReset"><i class="bi bi-arrow-counterclockwise me-1"></i>Reset filters</button>
                </div>

                <div v-if="hist.loading && !hist.items.length" class="small text-muted py-3"><span class="spinner-border spinner-border-sm me-1"></span>Loading…</div>
                <div v-else-if="!hist.items.length" class="np-hempty"><i class="bi bi-send"></i>{{ histFiltered ? 'No sent notification matches.' : 'Nothing sent yet. Custom notifications you send will be listed here.' }}</div>
                <div v-else class="np-hlist">
                    <button v-for="b in hist.items" :key="b.id" type="button" class="np-hrow np-hmain" @click="detail = b">
                        <span class="np-hic"><i class="bi bi-megaphone"></i></span>
                        <span class="np-htx"><b>{{ b.title }}</b><small>{{ b.audience_label }} · {{ b.by }}</small></span>
                        <span :class="['gs-pill', resultPill(b).cls]">{{ resultPill(b).text }}</span>
                        <span class="np-hwhen">{{ histWhen(b.at) }}</span>
                        <i class="bi bi-chevron-right np-hcaret"></i>
                    </button>
                </div>

                <nav v-if="hist.last_page > 1" class="np-pager" aria-label="Pages">
                    <button type="button" class="btn btn-sm btn-outline-secondary" :disabled="hist.page <= 1 || hist.loading" @click="loadHistory(hist.page - 1)"><i class="bi bi-chevron-left"></i> Previous</button>
                    <span class="small text-muted">Page {{ hist.page }} of {{ hist.last_page }}</span>
                    <button type="button" class="btn btn-sm btn-outline-secondary" :disabled="hist.page >= hist.last_page || hist.loading" @click="loadHistory(hist.page + 1)">Next <i class="bi bi-chevron-right"></i></button>
                </nav>
            </div>

            </div>
            <div class="np-right">
                <div ref="formCard" :class="['gs-card', { open: shown(co.form) }]">
                    <div class="gs-head" @click="tog('form', $event)"><span class="gs-icon"><i class="bi bi-send"></i></span><h5>Send a custom notification</h5></div>
                    <p class="gs-note">It shows in the bell of everyone you choose; devices with push on also get a popup.</p>
                    <div class="np-sec">1 · Message</div>
                    <label class="np-lbl" for="cn-title">Title</label>
                    <input id="cn-title" v-model="custom.title" class="form-control form-control-sm mb-2" maxlength="80" placeholder="e.g. Maintenance tonight" :disabled="!canWrite" />
                    <label class="np-lbl" for="cn-body">Message</label>
                    <textarea id="cn-body" v-model="custom.body" class="form-control form-control-sm mb-1" rows="3" maxlength="300" placeholder="What should people see?" :disabled="!canWrite"></textarea>
                    <div class="small text-muted text-end mb-2">{{ custom.body.length }}/300</div>
                    <label class="np-lbl" for="cn-url">Opens when tapped (optional)</label>
                    <input id="cn-url" v-model="custom.url" class="form-control form-control-sm" maxlength="300" placeholder="/workflow  or  https://…" :disabled="!canWrite" />

                    <div class="np-sec mt-3">2 · Send to</div>
                    <AudiencePicker v-model="custom" :roles="allRoles" :users="allUsers" :disabled="!canWrite" />
                    <div class="np-preview"><i class="bi bi-people me-1"></i><strong>{{ preview.users }}</strong> user{{ preview.users === 1 ? '' : 's' }} · <strong>{{ preview.devices }}</strong> with a device ({{ form.provider === 'fcm' ? 'Google FCM' : 'Web Push' }}); the others only see it in the bell.</div>
                    <div v-if="customMsg" :class="['small mt-2', customMsg.ok ? 'text-success' : 'text-danger']"><i :class="['bi me-1', customMsg.ok ? 'bi-check-circle' : 'bi-x-circle']"></i>{{ customMsg.message }}</div>
                    <div class="d-flex flex-wrap align-items-center justify-content-end gap-2 mt-3">
                        <span v-if="!form.enabled" class="small text-warning me-auto"><i class="bi bi-exclamation-circle me-1"></i>"Send push notifications" is off: it only reaches the bell.</span>
                        <button type="button" class="btn btn-outline-secondary" :disabled="busy === 'custom'" @click="resetCompose">Clear</button>
                        <button type="button" class="btn btn-primary" :disabled="!canWrite || !customReady || busy === 'custom'" @click="sendCustom"><i class="bi bi-send me-1"></i>{{ busy === 'custom' ? 'Sending…' : 'Send now' }}</button>
                    </div>
                </div>
            </div>
            </div>
            <!-- Details of a sent notification (modal) -->
            <Teleport to="body">
                <div v-if="detail" class="np-mback" @mousedown.self="detail = null">
                    <div class="np-modal" role="dialog" aria-modal="true" aria-label="Sent notification details">
                        <div class="np-mhead">
                            <span class="gs-icon"><i class="bi bi-megaphone"></i></span>
                            <div class="flex-grow-1 min-w-0"><h6 class="mb-0 fw-bold text-break">{{ detail.title }}</h6><div class="small text-muted">{{ histWhen(detail.at) }} · {{ detail.by }}</div></div>
                            <span :class="['gs-pill', resultPill(detail).cls]">{{ resultPill(detail).text }}</span>
                            <button type="button" class="btn-close" aria-label="Close" @click="detail = null"></button>
                        </div>
                        <div class="np-mbody">
                            <div class="np-hmsg">{{ detail.body }}</div>
                            <dl class="np-hdl">
                                <div><dt>Sent to</dt><dd>{{ detail.audience_label }}<template v-if="detail.audience !== 'all' && detail.audience_names.length > 4"> <span class="text-muted">(all: {{ detail.audience_names.join(', ') }})</span></template></dd></div>
                                <div><dt>Users reached</dt><dd>{{ detail.recipients }}</dd></div>
                                <div><dt>Devices</dt><dd>{{ detail.devices }}<template v-if="detail.devices"> · {{ detail.queued ? 'queued' : detail.delivered + ' delivered, ' + detail.failed + ' failed' }}</template><template v-if="detail.provider"> · {{ detail.provider === 'fcm' ? 'Google FCM' : 'Web Push' }}</template></dd></div>
                                <div><dt>Opens</dt><dd>{{ detail.url || '/' }}</dd></div>
                                <div><dt>Sent by</dt><dd>{{ detail.by }}</dd></div>
                                <div><dt>Sent at</dt><dd>{{ histWhen(detail.at) }}</dd></div>
                            </dl>
                            <pre v-if="detail.error" class="np-herr mb-0">{{ detail.error }}</pre>
                        </div>
                        <div class="np-mfoot">
                            <button type="button" class="btn btn-outline-secondary" @click="detail = null">Close</button>
                            <button v-if="canWrite" type="button" class="btn btn-primary" @click="useAgain(detail)"><i class="bi bi-arrow-repeat me-1"></i>Use again</button>
                        </div>
                    </div>
                </div>
            </Teleport>
        </section>
        <!-- ============ Service ============ -->
        <section v-show="sub === 'service'" class="np-panel">
            <div class="gs-card open">
                <div class="gs-head" style="cursor: default"><span class="gs-icon"><i class="bi bi-cloud-arrow-up"></i></span><h5>Service</h5></div>
                <div v-for="p in providers" :key="p.key" :class="['np-prov', { on: form.provider === p.key }]">
                    <input :id="'prov-' + p.key" v-model="form.provider" type="radio" :value="p.key" :disabled="!canWrite" class="form-check-input" />
                    <label :for="'prov-' + p.key" class="flex-grow-1">
                        <span class="fw-semibold">{{ p.label }}</span>
                        <span :class="['gs-pill ms-2', p.configured ? 'ok' : 'muted']">{{ p.configured ? 'Keys ready' : 'Keys needed' }}</span>
                        <span class="d-block small text-muted">{{ p.description }}</span>
                    </label>
                </div>
                <div v-for="p in push.planned" :key="p.key" class="np-prov soon">
                    <input type="radio" class="form-check-input" disabled />
                    <div class="flex-grow-1"><span class="fw-semibold">{{ p.label }}</span><span class="gs-pill info ms-2">Coming soon</span><span class="d-block small text-muted">{{ p.description }}</span></div>
                </div>
            </div>

            <div v-show="form.provider === 'webpush'" class="gs-card open">
                <div class="gs-head" style="cursor: default"><span class="gs-icon"><i class="bi bi-key"></i></span><h5>Keys (VAPID)</h5><span :class="['gs-pill', hasKeys ? 'ok' : 'muted']">{{ hasKeys ? 'Ready' : 'Not created' }}</span></div>
                <p class="gs-note">Your own key pair signs every notification. It is created here, stored encrypted and never leaves the server.</p>
                <div v-if="hasKeys" class="small mb-2"><span class="text-muted">Public key:</span> <code class="np-key">{{ publicKey }}</code></div>
                <label class="np-lbl">Contact (https address or mailto:)</label>
                <input v-model="form.subject" class="form-control form-control-sm mb-2" :disabled="!canWrite" placeholder="mailto:admin@example.com" />
                <div v-if="form.errors.subject" class="text-danger small mb-2">{{ form.errors.subject }}</div>
                <button v-if="canWrite" type="button" :class="['btn btn-sm', hasKeys ? 'btn-outline-danger' : 'btn-primary']" :disabled="busy === 'keys'" @click="generateKeys"><i class="bi bi-key me-1"></i>{{ hasKeys ? 'Generate new keys' : 'Generate keys' }}</button>
                <div v-if="hasKeys" class="small text-muted mt-2">New keys stop every registered device: they have to switch notifications on again.</div>
                <ResponseTime v-if="msg && msg.ms != null && sub === 'service'" :ms="msg.ms" />
                <div v-if="msg && sub === 'service'" :class="['small mt-0', msg.ok ? 'text-success' : 'text-danger']"><i :class="['bi me-1', msg.ok ? 'bi-check-circle' : 'bi-x-circle']"></i>{{ msg.message }}</div>
            </div>
        </section>

        <!-- Google FCM setup (used when "Google FCM" is the selected service) -->
        <section v-show="sub === 'service'" class="np-panel">
            <details class="gs-card open np-fcm" :open="form.provider === 'fcm' || fcm.has_account">
                <summary class="gs-head"><span class="gs-icon"><i class="bi bi-google"></i></span><h5>Google FCM setup</h5><span :class="['gs-pill', providers.find((p) => p.key === 'fcm')?.configured ? 'ok' : 'muted']">{{ providers.find((p) => p.key === 'fcm')?.configured ? 'Connected' : 'Not set up' }}</span></summary>
                <div class="small text-muted mb-3">Do the 3 steps in order, then press Save. Every key is stored encrypted.</div>

                <!-- Step 1 -->
                <div class="np-step mb-3">
                    <div class="fw-semibold"><span :class="['np-num', step1Ok && 'done']">{{ step1Ok ? '✓' : '1' }}</span> Service-account key file</div>
                    <div class="small text-muted ms-4 mb-2"><em>Firebase console &rsaquo; Project settings &rsaquo; Service accounts &rsaquo; Generate new private key</em>. A <code>.json</code> file downloads. Choose it here.</div>
                    <div class="ms-4">
                        <div v-if="fcm.has_account && !fcmForm.service_account.trim()" class="small mb-2"><i class="bi bi-check-circle text-success me-1"></i>Saved: <strong>{{ fcm.project_id }}</strong> <span class="text-muted">· {{ fcm.client_email }}</span>. Choose a file only to replace it.</div>
                        <div v-else-if="fcmKey.ok" class="small mb-2"><i class="bi bi-check-circle text-success me-1"></i>Key read: <strong>{{ fcmKey.project_id }}</strong> <span class="text-muted">· {{ fcmKey.client_email }}</span></div>
                        <input type="file" accept="application/json,.json" class="form-control form-control-sm" :disabled="!canWrite" @change="readJsonFile" />
                        <a href="#" class="small" @click.prevent="fcmPaste = !fcmPaste">{{ fcmPaste ? 'Hide paste box' : 'Paste the JSON instead' }}</a>
                        <textarea v-if="fcmPaste" v-model="fcmForm.service_account" class="form-control form-control-sm font-monospace mt-1" rows="4" :disabled="!canWrite" placeholder='{ "type": "service_account", … }'></textarea>
                        <div v-if="fcmKey.error" class="small text-danger mt-1"><i class="bi bi-x-circle me-1"></i>{{ fcmKey.error }}</div>
                    </div>
                </div>

                <!-- Step 2 -->
                <div :class="['np-step mb-3', !step1Ok && 'np-locked']">
                    <div class="fw-semibold"><span :class="['np-num', step2Ok && 'done']">{{ step2Ok ? '✓' : '2' }}</span> Web app config</div>
                    <div class="small text-muted ms-4 mb-2"><em>Project settings &rsaquo; General &rsaquo; Your apps &rsaquo; Add app &rsaquo; Web (&lt;/&gt;)</em>. Copy the <code>{{ fbName }}</code> block and paste it here: the fields fill themselves.</div>
                    <div class="ms-4">
                        <textarea v-model="fcmConfigText" class="form-control form-control-sm font-monospace mb-2" rows="3" :disabled="!canWrite || !step1Ok" :placeholder="fbPlaceholder"></textarea>
                        <div class="row g-2">
                            <div class="col-md-6"><label class="np-lbl">API key</label><input v-model="fcmForm.apiKey" class="form-control form-control-sm" :disabled="!canWrite || !step1Ok" autocomplete="off" /></div>
                            <div class="col-md-6"><label class="np-lbl">Project ID</label><input v-model="fcmForm.projectId" class="form-control form-control-sm" :disabled="!canWrite || !step1Ok" autocomplete="off" /></div>
                            <div class="col-md-6"><label class="np-lbl">Messaging sender ID</label><input v-model="fcmForm.messagingSenderId" class="form-control form-control-sm" :disabled="!canWrite || !step1Ok" autocomplete="off" /></div>
                            <div class="col-md-6"><label class="np-lbl">App ID</label><input v-model="fcmForm.appId" class="form-control form-control-sm" :disabled="!canWrite || !step1Ok" autocomplete="off" /></div>
                        </div>
                        <div v-if="projectMismatch" class="small text-danger mt-1"><i class="bi bi-x-circle me-1"></i>Project ID is not "{{ knownProject }}", the project of the key in step 1. Use the web app of the same project.</div>
                    </div>
                </div>

                <!-- Step 3 -->
                <div :class="['np-step mb-3', !step2Ok && 'np-locked']">
                    <div class="fw-semibold"><span :class="['np-num', step3Ok && 'done']">{{ step3Ok ? '✓' : '3' }}</span> Web Push key (VAPID)</div>
                    <div class="small text-muted ms-4 mb-2"><em>Project settings &rsaquo; Cloud Messaging &rsaquo; Web Push certificates &rsaquo; Generate key pair</em>. Copy the long key (starts with B).</div>
                    <div class="ms-4">
                        <input v-model="fcmForm.vapidKey" class="form-control form-control-sm font-monospace" :disabled="!canWrite || !step2Ok" autocomplete="off" placeholder="BAMS…" />
                        <div v-if="fcmForm.vapidKey.trim() && !step3Ok" class="small text-danger mt-1"><i class="bi bi-x-circle me-1"></i>This does not look like a VAPID key (about 87 letters, digits, - and _).</div>
                    </div>
                </div>

                <div v-if="canWrite" class="d-flex flex-wrap gap-2 mt-2">
                    <button type="button" class="btn btn-sm btn-primary" :disabled="busy === 'fcm' || !canSaveFcm" @click="saveFcm"><i class="bi bi-check2 me-1"></i>Save and check connection</button>
                    <button type="button" class="btn btn-sm btn-outline-primary" :disabled="busy === 'fcmcheck' || !fcm.has_account" @click="checkFcm"><i class="bi bi-plug me-1"></i>{{ busy === 'fcmcheck' ? 'Checking…' : 'Check connection' }}</button>
                    <button v-if="fcm.has_account" type="button" class="btn btn-sm btn-outline-danger ms-auto" :disabled="busy === 'fcm'" @click="removeFcm"><i class="bi bi-trash3 me-1"></i>Remove</button>
                </div>
                <div v-if="fcmMsg" :class="['small mt-2', fcmMsg.ok ? 'text-success' : 'text-danger']"><i :class="['bi me-1', fcmMsg.ok ? 'bi-check-circle' : 'bi-x-circle']"></i>{{ fcmMsg.message }}</div>
                <div class="small text-muted mt-2">To use it, select <strong>Google FCM</strong> above and press <strong>Save settings</strong>. Phones then press <em>Enable on this device</em> again.</div>
            </details>
        </section>

        <!-- Save bar (Overview / Events / Service share one form) -->
        <div v-if="showSave" class="np-savebar">
            <button type="button" class="btn btn-primary" :disabled="form.processing" @click="save"><i class="bi bi-check2 me-1"></i>{{ form.processing ? 'Saving…' : 'Save settings' }}</button>
            <span v-if="dirty" class="small text-warning"><i class="bi bi-exclamation-circle me-1"></i>Unsaved changes: press Save settings.</span>
            <span v-else-if="ready" class="small text-success"><i class="bi bi-check-circle me-1"></i>Notifications are active.</span>
        </div>
    </div>
</template>

<style scoped>
.np-wrap { max-width: 900px; }
.np-wrap.wide { max-width: none; width: 100%; }
.np-split { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 20px; align-items: start; }
.np-split .gs-card { margin-bottom: 0; }
@media (max-width: 1100px) { .np-split { grid-template-columns: 1fr; } }
.np-tabs { display: inline-flex; flex-wrap: wrap; gap: 2px; list-style: none; padding: 3px; margin: 0 0 14px; border-radius: 10px; background: rgba(128, 128, 128, .1); }
/* Compact segmented control: clearly a lower level than the big Settings tabs above it. */
.np-tab { display: inline-flex; align-items: center; gap: 7px; height: 32px; padding: 0 12px; border: 0; border-radius: 8px; background: transparent; color: var(--text-muted, #64748b); font-size: .83rem; font-weight: 600; transition: background .15s, color .15s, box-shadow .15s; }
.np-tab > i { font-size: .95rem; }
.np-tab:hover:not(.on) { color: inherit; background: rgba(128, 128, 128, .12); }
.np-tab.on { background: var(--card-bg, #fff); color: rgb(var(--accent-rgb, 5, 150, 105)); box-shadow: 0 1px 4px rgba(0, 0, 0, .14); }
.np-num { display: inline-flex; align-items: center; justify-content: center; width: 1.4rem; height: 1.4rem; border-radius: 50%; background: #e2e8f0; color: #475569; font-size: .75rem; margin-right: .4rem; }
.np-num.done { background: #16a34a; color: #fff; }
.np-locked { opacity: .55; }
/* The FCM steps stack (title, hint, fields). .np-step is a side-by-side row for the Overview checklist, which squeezed these into narrow columns on a phone. */
.np-fcm .np-step { display: block; padding: 10px 0 0; margin-bottom: 14px !important; border-top: 1px solid var(--card-border, rgba(128, 128, 128, .18)); min-width: 0; }
.np-fcm .np-step > * { min-width: 0; overflow-wrap: anywhere; }
.np-fcm .np-step .form-control, .np-fcm .np-step textarea { max-width: 100%; }
@media (max-width: 575.98px) {
    .np-fcm .np-step .ms-4 { margin-left: 0 !important; }
    .np-fcm .np-step .col-md-6 { width: 100%; }
    .np-fcm .btn { flex: 1 1 100%; }
    .np-fcm .btn.ms-auto { margin-left: 0 !important; }
}
.np-fcm > summary { list-style: none; cursor: pointer; }
.np-fcm > summary::-webkit-details-marker { display: none; }
.np-badge { font-size: .7rem; padding: 1px 8px; border-radius: 999px; background: rgba(128, 128, 128, .15); color: var(--text-muted, #64748b); }
.np-tab.on .np-badge { background: rgba(var(--accent-rgb, 5, 150, 105), .18); color: inherit; }
.np-dot { width: 8px; height: 8px; border-radius: 50%; display: inline-block; }
.np-dot.ok { background: #16a34a; }
.np-dot.warn { background: #f59e0b; }
.np-step { display: flex; align-items: center; gap: 12px; padding: 10px 0; border-top: 1px solid var(--card-border, rgba(128, 128, 128, .18)); }
.np-num { flex: none; width: 30px; height: 30px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; font-weight: 700; font-size: .85rem; background: rgba(128, 128, 128, .15); color: var(--text-muted, #64748b); }
.np-num.ok { background: rgba(22, 163, 74, .16); color: #16a34a; }
.np-num.warn { background: rgba(245, 158, 11, .18); color: #d97706; }
.np-step { align-items: flex-start; }
.np-step-body { min-width: 0; }
.np-step-title { font-size: .92rem; line-height: 1.25; }
.np-step-text { font-size: .78rem; line-height: 1.3; margin-top: 1px; }
.np-step-go { flex: 0 0 auto; align-self: center; white-space: nowrap; border-radius: 999px; padding: 2px 12px; font-size: .78rem; font-weight: 600; }
@media (max-width: 767.98px) {
    .np-step { gap: 10px; padding: 8px 0; }
    .np-step .np-num { width: 26px; height: 26px; font-size: .78rem; margin-top: 1px; }
    .np-step-title { font-size: .88rem; }
    .np-step-text { font-size: .74rem; }
    .np-step-go { padding: 1px 10px; font-size: .74rem; }
}
.np-add { border: 1px solid var(--bs-border-color, #e3e6ef); background: #f8f9fd; border-radius: 12px; padding: 14px; margin-bottom: 14px; }
.np-how summary { cursor: pointer; font-size: .86rem; font-weight: 600; }
.np-savebar { position: sticky; bottom: 0; z-index: 5; display: flex; align-items: center; gap: 14px; flex-wrap: wrap; margin-top: 4px; padding: 12px 14px; border: 1px solid var(--card-border, rgba(128, 128, 128, .25)); border-radius: 14px; background: var(--card-bg, #fff); box-shadow: 0 -6px 18px rgba(15, 23, 42, .08); }
.np-lbl { display: block; font-size: .72rem; font-weight: 600; text-transform: uppercase; letter-spacing: .03em; color: var(--text-muted, #64748b); margin-bottom: 4px; }
.np-aud { display: flex; gap: 6px; flex-wrap: wrap; }
.np-aud label { display: inline-flex; align-items: center; gap: 6px; padding: 6px 14px; border: 1px solid var(--card-border, rgba(128, 128, 128, .3)); border-radius: 999px; font-size: .84rem; cursor: pointer; user-select: none; }
.np-aud label.on { border-color: rgb(var(--accent-rgb, 5, 150, 105)); background: rgba(var(--accent-rgb, 5, 150, 105), .12); font-weight: 600; }
.np-aud input { display: none; }
.np-check { padding: 12px; border: 1px dashed var(--card-border, rgba(128, 128, 128, .35)); border-radius: 12px; }
.np-prov { display: flex; align-items: flex-start; gap: 10px; padding: 10px 12px; border: 1px solid var(--card-border, rgba(128, 128, 128, .25)); border-radius: 12px; margin-bottom: 8px; }
.np-prov.on { border-color: rgb(var(--accent-rgb, 5, 150, 105)); background: rgba(var(--accent-rgb, 5, 150, 105), .06); }
.np-prov.soon { opacity: .65; }
.np-prov .form-check-input { margin-top: .3rem; flex: none; }
.np-key { word-break: break-all; font-size: .72rem; }
.np-role { cursor: pointer; user-select: none; }
.np-role.on { background: rgba(var(--accent-rgb, 5, 150, 105), .14); border-color: rgb(var(--accent-rgb, 5, 150, 105)); font-weight: 600; }
.np-group { border: 1px solid var(--card-border, rgba(128, 128, 128, .22)); border-radius: 14px; margin-bottom: 10px; overflow: hidden; background: var(--card-bg, #fff); }
.np-ghead { display: flex; align-items: center; gap: 12px; padding: 10px 14px; }
.np-ghead.open { background: rgba(var(--accent-rgb, 5, 150, 105), .05); border-bottom: 1px solid var(--card-border, rgba(128, 128, 128, .18)); }
.np-sounds { display: flex; flex-direction: column; gap: 8px; max-width: 420px; }
.np-srow { display: flex; align-items: center; gap: 8px; }
.np-srow .form-select { flex: 1; min-width: 0; }
.np-slabel { flex: none; width: 84px; font-weight: 600; font-size: .86rem; display: inline-flex; align-items: center; gap: 6px; }
.np-lvdot { width: 9px; height: 9px; border-radius: 50%; background: #6c757d; }
.np-lvdot.critical { background: #dc2626; }
.np-lvdot.high { background: #f59e0b; }
.np-lvdot.normal { background: #0ea5e9; }
.np-gtoggle { flex: 1; min-width: 0; display: flex; align-items: center; gap: 12px; background: none; border: 0; padding: 0; color: inherit; text-align: left; }
.np-gic { flex: none; width: 36px; height: 36px; display: inline-flex; align-items: center; justify-content: center; border-radius: 10px; background: rgba(var(--accent-rgb, 5, 150, 105), .12); color: rgb(var(--accent-rgb, 5, 150, 105)); font-size: 1.05rem; }
.np-gtx { display: flex; flex-direction: column; line-height: 1.25; }
.np-gtx small { color: var(--text-muted, #64748b); font-size: .76rem; }
.np-gcaret { opacity: .55; }
.np-group > div:last-child:not(.np-ghead) { padding: 10px 12px 4px; }.np-count { font-size: .72rem; color: var(--text-muted, #64748b); background: rgba(128, 128, 128, .12); border-radius: 999px; padding: 1px 8px; }
.np-ev { border: 1px solid var(--card-border, rgba(128, 128, 128, .2)); border-radius: 10px; padding: 8px 12px; margin: 0 0 6px; }
.np-ev.open { background: rgba(var(--accent-rgb, 5, 150, 105), .04); }
.np-ev.off .np-evname { opacity: .55; }
/* Desktop: cards are always open, so no fold arrow and no pointer cursor on their header */
.np-fixed .gs-head { cursor: default; }
.np-fixed .gs-head::after { display: none; }
.np-expall { display: inline-flex; align-items: center; gap: 6px; height: 28px; padding: 0 12px; border-radius: 999px; border: 1px solid rgba(var(--accent-rgb, 5, 150, 105), .45); background: rgba(var(--accent-rgb, 5, 150, 105), .1); color: rgb(var(--accent-rgb, 5, 150, 105)); font-size: .78rem; font-weight: 700; white-space: nowrap; }
.np-expall:hover { background: rgba(var(--accent-rgb, 5, 150, 105), .18); }
.np-gcaret-btn { flex: 0 0 auto; width: 30px; height: 30px; display: inline-flex; align-items: center; justify-content: center; border: 1px solid var(--card-border, rgba(128, 128, 128, .3)); border-radius: 50%; background: var(--card-bg, #fff); color: var(--text-muted, #64748b); font-size: .8rem; }
.np-gcaret-btn:hover { color: rgb(var(--accent-rgb, 5, 150, 105)); border-color: rgba(var(--accent-rgb, 5, 150, 105), .5); }
.np-ghead.open .np-gcaret-btn { background: rgba(var(--accent-rgb, 5, 150, 105), .14); color: rgb(var(--accent-rgb, 5, 150, 105)); border-color: rgba(var(--accent-rgb, 5, 150, 105), .5); }
.np-evname i { display: inline-flex; width: 18px; height: 18px; align-items: center; justify-content: center; border-radius: 6px; background: rgba(128, 128, 128, .14); opacity: 1; font-size: .62rem; }
.np-ev.open .np-evname i { background: rgba(var(--accent-rgb, 5, 150, 105), .18); color: rgb(var(--accent-rgb, 5, 150, 105)); }
.np-help { font-size: .8rem; color: var(--text-muted, #64748b); margin-bottom: 10px; line-height: 1.35; }
.np-rowline { display: flex; align-items: center; gap: 10px; flex-wrap: nowrap; }
.np-rl { flex: 0 0 74px; font-size: .7rem; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; color: var(--text-muted, #64748b); }
.np-seg2 { display: inline-flex; padding: 3px; gap: 2px; border-radius: 999px; background: rgba(128, 128, 128, .14); }
.np-seg2 label { margin: 0; padding: 3px 14px; border-radius: 999px; font-size: .78rem; font-weight: 600; color: var(--text-muted, #64748b); cursor: pointer; }
.np-seg2 label.on { background: rgb(var(--accent-rgb, 5, 150, 105)); color: #fff; box-shadow: 0 1px 4px rgba(var(--accent-rgb, 5, 150, 105), .35); }
.np-seg2 input { position: absolute; opacity: 0; width: 0; height: 0; pointer-events: none; }
.np-level-sel { min-width: 0; }
@media (max-width: 767.98px) {
    .np-ev { padding: 8px 10px; }
    .np-evtop { display: grid; grid-template-columns: minmax(0, 1fr) auto; grid-template-areas: "name sw" "pill pill"; gap: 4px 10px; align-items: center; }
    .np-evtop .np-evname { grid-area: name; font-size: .9rem; line-height: 1.25; display: flex; align-items: center; }
    .np-evtop .np-pill { grid-area: pill; justify-self: start; margin-left: 28px; font-size: .68rem; padding: 1px 9px; }
    .np-evtop .form-switch { grid-area: sw; }
    .np-evbody { margin-top: 6px; padding-top: 8px; }
    .np-rowline { gap: 8px; }
    .np-rl { flex-basis: 66px; }
    .np-rowline .form-select { width: auto; min-width: 110px; }
    .np-seg2 label { padding: 3px 12px; }
}
@media (max-width: 575.98px) { .np-expall span { display: none; } .np-expall { width: 30px; padding: 0; justify-content: center; height: 30px; } }
.np-evtop { display: flex; align-items: center; gap: 10px; }
.np-evname { flex: 1; min-width: 0; background: none; border: 0; padding: 0; text-align: left; font-weight: 600; color: inherit; }
.np-evname i { font-size: .7rem; opacity: .6; }
.np-pill { font-size: .72rem; padding: 2px 9px; border-radius: 999px; background: rgba(128, 128, 128, .12); color: var(--text-muted, #64748b); white-space: nowrap; }
.np-pill.custom { background: rgba(var(--accent-rgb, 5, 150, 105), .14); color: rgb(var(--accent-rgb, 5, 150, 105)); font-weight: 600; }
.np-evbody { margin-top: 8px; padding-top: 8px; border-top: 1px dashed var(--card-border, rgba(128, 128, 128, .25)); }
.gs-pill.warn { background: rgba(245, 158, 11, .16); color: #b45309; }
.np-sec { font-size: .74rem; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; color: var(--text-muted, #64748b); margin: 4px 0 8px; }
.np-preview { margin-top: 12px; padding: 8px 12px; border-radius: 10px; background: rgba(var(--accent-rgb, 5, 150, 105), .07); font-size: .82rem; }
.np-hbar { display: flex; flex-wrap: wrap; gap: 8px; align-items: flex-end; margin-bottom: 12px; }
.np-hf { display: flex; flex-direction: column; min-width: 110px; }
@media (max-width: 767.98px) {
    /* Custom notification (phones): 2-column filters, slim history rows, full-width form actions */
    .np-hbar { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; align-items: end; }
    .np-hbar .np-hgrow { grid-column: 1 / -1; }
    .np-hbar .btn { grid-column: 1 / -1; }
    .np-hf { min-width: 0; }
    .np-hf .form-control, .np-hf .form-select { min-width: 0; width: 100%; }
    .np-hrow.np-hmain { display: grid; grid-template-columns: auto minmax(0, 1fr) auto; grid-template-areas: "ic tx pill" "ic when when"; gap: 2px 10px; align-items: center; padding: 9px 4px; }
    .np-hrow .np-hic { grid-area: ic; }
    .np-hrow .np-htx { grid-area: tx; min-width: 0; }
    .np-hrow .gs-pill { grid-area: pill; }
    .np-hrow .np-hwhen { grid-area: when; font-size: .72rem; color: var(--text-muted, #64748b); }
    .np-hrow .np-hcaret { display: none; }
    .np-right .gs-card .btn-primary, .np-right .gs-card .btn-outline-secondary { flex: 1 1 0; }
    .np-right .gs-card .text-warning.me-auto { flex: 1 1 100%; margin-right: 0 !important; }
    .np-preview { font-size: .8rem; }
}
.np-hgrow { flex: 1 1 180px; }
.np-hempty { padding: 28px 12px; text-align: center; font-size: .86rem; color: var(--text-muted, #64748b); border: 1px dashed var(--card-border, rgba(128, 128, 128, .3)); border-radius: 12px; }
.np-hempty i { display: block; font-size: 1.6rem; margin-bottom: 6px; opacity: .5; }
.np-hlist { border: 1px solid var(--card-border, rgba(128, 128, 128, .22)); border-radius: 12px; overflow: hidden; }
.np-hrow { border-bottom: 1px solid var(--card-border, rgba(128, 128, 128, .18)); }
.np-hrow:last-child { border-bottom: 0; }
.np-hrow.open { background: rgba(var(--accent-rgb, 5, 150, 105), .04); }
.np-hmain { cursor: pointer; display: flex; align-items: center; gap: 10px; width: 100%; padding: 10px 12px; border: 0; background: transparent; color: inherit; text-align: left; }
.np-hmain:hover { background: rgba(var(--accent-rgb, 5, 150, 105), .06); }
.np-hcaret { font-size: .75rem; opacity: .5; flex: none; }
.np-hic { flex: none; width: 34px; height: 34px; display: inline-flex; align-items: center; justify-content: center; border-radius: 10px; background: rgba(var(--accent-rgb, 5, 150, 105), .12); color: rgb(var(--accent-rgb, 5, 150, 105)); }
.np-htx { flex: 1; min-width: 0; display: flex; flex-direction: column; line-height: 1.3; }
.np-htx b { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.np-htx small { color: var(--text-muted, #64748b); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.np-hwhen { flex: none; font-size: .76rem; color: var(--text-muted, #64748b); white-space: nowrap; }
.np-hmsg { padding: 10px 12px; border-radius: 10px; background: rgba(128, 128, 128, .09); white-space: pre-wrap; overflow-wrap: anywhere; margin-bottom: 10px; font-size: .88rem; }
.np-hdl { display: grid; gap: 4px; margin: 0 0 10px; font-size: .84rem; }
.np-hdl > div { display: flex; gap: 10px; }
.np-hdl dt { flex: none; width: 110px; font-weight: 600; color: var(--text-muted, #64748b); }
.np-hdl dd { margin: 0; overflow-wrap: anywhere; }
.np-herr { margin: 0 0 10px; padding: 8px 10px; border-radius: 8px; background: rgba(220, 38, 38, .08); color: #b91c1c; font-size: .76rem; white-space: pre-wrap; }
.np-pager { display: flex; align-items: center; justify-content: center; gap: 12px; margin-top: 12px; }
@media (max-width: 640px) { .np-hwhen { display: none; } }
.np-banner { display: flex; align-items: center; margin-bottom: 12px; padding: 9px 12px; border-radius: 10px; font-size: .86rem; }
.np-banner.ok { background: rgba(22, 163, 74, .1); color: #15803d; }
.np-banner.bad { background: rgba(220, 38, 38, .08); color: #b91c1c; }
.np-mback { position: fixed; inset: 0; z-index: 2100; display: grid; place-items: center; padding: 16px; background: rgba(15, 23, 42, .5); }
.np-modal { width: min(640px, 100%); max-height: 92vh; display: flex; flex-direction: column; border-radius: 16px; background: var(--bs-body-bg, #fff); color: var(--bs-body-color); box-shadow: 0 24px 60px rgba(0, 0, 0, .35); }
.np-mhead { display: flex; align-items: flex-start; gap: 12px; padding: 18px 20px 12px; border-bottom: 1px solid var(--bs-border-color, #eee); }
.np-mbody { padding: 16px 20px; overflow: auto; }
.np-mfoot { display: flex; align-items: center; justify-content: flex-end; gap: 8px; flex-wrap: wrap; padding: 12px 20px; border-top: 1px solid var(--bs-border-color, #eee); }
</style>
