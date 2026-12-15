<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import AvatarInput from '@/Components/AvatarInput.vue';
import PushDevicesPanel from '@/Components/PushDevicesPanel.vue';
import { confirmDialog } from '@/composables/useConfirm.js';
import { useTheme } from '@/composables/useTheme.js';
import { ACCENTS, LAYOUTS, useAppearance } from '@/composables/useAppearance.js';

const props = defineProps({
    pageTitle: String,
    profile: Object,
    hasMasterPin: Boolean,
    canUseMasterPin: { type: Boolean, default: true }, // a super admin must allow the master password for this user
    twoFactor: Object,
    recentLogins: { type: Array, default: () => [] },
    canDelete: Boolean,
    ipWhitelist: { type: Object, default: null }, // super admins only: { ips, myIp }
});

const page = usePage();
const auth = computed(() => page.props.auth);
const flash = computed(() => page.props.flash ?? {});

// ---------------------------------------------------------------- tabs (kept in the URL hash so a redirect keeps the tab)
const TABS = [
    { key: 'profile', label: 'Profile', icon: 'bi-person' },
    { key: 'password', label: 'Password', icon: 'bi-key' },
    ...(props.canUseMasterPin ? [{ key: 'master', label: 'Master password', icon: 'bi-lock' }] : []),
    { key: 'security', label: 'Security', icon: 'bi-shield-check' },
    { key: 'notifications', label: 'Notifications', icon: 'bi-bell' },
    { key: 'appearance', label: 'Appearance', icon: 'bi-palette' },
];
const tab = ref('profile');
onMounted(() => {
    const h = window.location.hash.replace('#', '');
    if (TABS.some((t) => t.key === h)) tab.value = h;
    // The company requires two-factor and it is not set up yet: land on the Security tab.
    if (props.twoFactor.required && !props.twoFactor.enabled) tab.value = 'security';
    if (props.twoFactor.pending) loadSetup();
});
function go(key) {
    tab.value = key;
    history.replaceState(null, '', '#' + key);
}
const initials = computed(() => (props.profile.name || '?').split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0]).join('').toUpperCase());

const keep = { preserveScroll: true, preserveState: true };

// ---------------------------------------------------------------- profile
const photo = useForm({ avatar: null, remove_avatar: false });
function savePhoto() {
    photo.post('/profile/avatar', { ...keep, onSuccess: () => photo.reset(), onError: () => photo.reset('avatar', 'remove_avatar') });
}
const info = useForm({ name: props.profile.name, email: props.profile.email });
const saveInfo = () => info.post('/profile', keep);

const del = useForm({ password: '' });
const showDelete = ref(false);
async function deleteAccount() {
    const ok = await confirmDialog({ title: 'Delete your account?', message: 'This permanently deletes your account and signs you out. It cannot be undone.', confirmText: 'Delete account', tone: 'danger' });
    if (ok) del.delete('/profile', { preserveScroll: true, onError: () => del.reset('password') });
}

// ---------------------------------------------------------------- password
const pw = useForm({ current_password: '', password: '', password_confirmation: '' });
const showPw = ref(false);
const savePassword = () => pw.post('/profile/password', { ...keep, onSuccess: () => pw.reset(), onError: () => pw.reset('password', 'password_confirmation') });

// ---------------------------------------------------------------- master password
const view = useForm({ password: '' });
const showView = ref(false);
const revealedPin = ref('');
const copied = ref('');
const change = useForm({ password: '', current_pin: '', pin: '', pin_confirmation: '' });
const showCurrent = ref(false);
// The server sends the PIN back as a flash. It is read in onSuccess (once per click), not through a watcher:
// a watcher misses a second Reveal because the flash value is the same string as the first time.
// target: 'view' = the "View master password" card, 'current' = the "current master password" field below.
function reveal(form, target) {
    form.post('/profile/master/reveal', {
        ...keep,
        onSuccess: (p) => {
            const pin = p.props.flash?.revealedPin;
            if (pin) {
                if (target === 'current') {
                    change.current_pin = pin;
                    showCurrent.value = true;
                } else {
                    revealedPin.value = pin;
                }
            }
            form.reset('password');
        },
    });
}
const saveMaster = () => change.post('/profile/master', { ...keep, onSuccess: () => { change.reset(); showCurrent.value = false; revealedPin.value = ''; } });
async function copy(text, key) {
    try {
        await navigator.clipboard.writeText(text);
        copied.value = key;
        setTimeout(() => (copied.value = ''), 1500);
    } catch { /* clipboard blocked */ }
}

// ---------------------------------------------------------------- sign-in IP whitelist (super admin, own account)
const ipForm = useForm({ password: '', allowed_ips: (props.ipWhitelist?.ips ?? []).join('\n') });
const saveIps = () => ipForm.post('/profile/allowed-ips', { ...keep, onSuccess: () => ipForm.reset('password') });
function addMyIp() {
    const my = props.ipWhitelist?.myIp;
    if (!my) return;
    const list = String(ipForm.allowed_ips ?? '').split(/[\s,;]+/).filter(Boolean);
    if (!list.includes(my)) ipForm.allowed_ips = [...list, my].join('\n');
}

// ---------------------------------------------------------------- two-factor
const tfStart = useForm({ password: '' });
const tfCode = useForm({ code: '' });
const tfOff = useForm({ password: '', code: '' });
const tfNew = useForm({ password: '' });
const setup = reactive({ qr: '', key: '' });
const recovery = ref([]);
const showOff = ref(false);
const showNew = ref(false);

watch(() => flash.value.recoveryCodes, (v) => { if (v?.length) recovery.value = v; });
watch(() => props.twoFactor.pending, (p) => { if (p) loadSetup(); else { setup.qr = ''; setup.key = ''; } });

async function loadSetup() {
    try {
        const res = await fetch('/profile/two-factor/setup', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!res.ok) return;
        Object.assign(setup, await res.json());
    } catch { /* shown empty; user can cancel and retry */ }
}
const startSetup = () => tfStart.post('/profile/two-factor/enable', { ...keep, onSuccess: () => tfStart.reset() , onError: () => tfStart.reset() });
const codeBox = ref(null);

// After 5 wrong codes the box is locked for 60 s (same rule as sign-in). The server sends the seconds left as
// twoFactor.lockSeconds; they are read right after each failed try (a watcher would miss a second lock of the same length).
const codeLockLeft = ref(0);
let codeLockTimer = null;
function startCodeLock(seconds) {
    clearInterval(codeLockTimer);
    codeLockLeft.value = Math.max(0, Math.floor(Number(seconds) || 0));
    if (codeLockLeft.value <= 0) return;
    codeLockTimer = setInterval(() => {
        codeLockLeft.value -= 1;
        if (codeLockLeft.value <= 0) {
            clearInterval(codeLockTimer);
            tfCode.clearErrors();
            nextTick(() => codeBox.value?.focus());
        }
    }, 1000);
}
onMounted(() => startCodeLock(props.twoFactor.lockSeconds));
onBeforeUnmount(() => clearInterval(codeLockTimer));

const confirmSetup = () => tfCode.post('/profile/two-factor/confirm', {
    ...keep,
    onSuccess: () => tfCode.reset(),
    onError: () => { startCodeLock(page.props.twoFactor?.lockSeconds); tfCode.reset(); },
    // The box is disabled while the code is checked, so give it the focus back for the next try.
    onFinish: () => nextTick(() => codeBox.value?.focus()),
});
// Authenticator code box: digits only, "123 456" spacing, checked automatically as soon as the 6th digit is typed.
const codeDigits = computed(() => tfCode.code.replace(/\D/g, '').length);
function onCode(e) {
    const d = e.target.value.replace(/\D/g, '').slice(0, 6);
    tfCode.code = d.length > 3 ? `${d.slice(0, 3)} ${d.slice(3)}` : d;
    e.target.value = tfCode.code; // keeps the box in step even when the value did not change (e.g. a 7th digit was refused)
    if (tfCode.errors.code) tfCode.clearErrors(); // typing again clears the old "not right" message
    if (d.length === 6 && !tfCode.processing && codeLockLeft.value === 0) confirmSetup();
}
// Recent sign-ins: sign out every other device (asks the login password).
const showOthers = ref(false);
const othersForm = useForm({ password: '' });
const signOutOthers = () => othersForm.post('/profile/sign-out-others', { ...keep, onSuccess: () => { othersForm.reset(); showOthers.value = false; }, onError: () => othersForm.reset() });
const cancelSetup = () => router.post('/profile/two-factor/cancel', {}, keep);
const turnOff = () => tfOff.post('/profile/two-factor/disable', { ...keep, onSuccess: () => { tfOff.reset(); showOff.value = false; recovery.value = []; }, onError: () => tfOff.reset('code') });
const newCodes = () => tfNew.post('/profile/two-factor/recovery', { ...keep, onSuccess: () => { tfNew.reset(); showNew.value = false; }, onError: () => tfNew.reset() });
function downloadCodes() {
    const blob = new Blob([recovery.value.join('\n') + '\n'], { type: 'text/plain' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = 'recovery-codes.txt';
    a.click();
    URL.revokeObjectURL(a.href);
}

// ---------------------------------------------------------------- appearance
const { theme, toggle: toggleTheme } = useTheme();
const { layout, accent, setLayout, setAccent } = useAppearance();
function pickAccent(key) {
    if (!auth.value?.canAccent || key === accent.value) return;
    const prev = accent.value;
    setAccent(key);
    router.post('/company/accent', { accent: key }, { ...keep, onError: () => setAccent(prev) });
}
</script>

<template>
    <Head title="My Profile" />

    <div class="pf mx-auto">
        <div class="pf-head">
            <img v-if="profile.avatar_url" class="pf-avatar" :src="profile.avatar_url" alt="" />
            <span v-else class="pf-avatar pf-initials">{{ initials }}</span>
            <div>
                <h2 class="pf-name">{{ profile.name }}</h2>
                <div class="pf-email">{{ profile.email }}</div>
            </div>
        </div>

        <div class="pf-body">
            <nav class="pf-nav" aria-label="Profile sections">
                <button v-for="t in TABS" :key="t.key" type="button" :class="['pf-tab', { active: tab === t.key }]" @click="go(t.key)">
                    <i :class="['bi', t.icon]"></i><span>{{ t.label }}</span>
                </button>
            </nav>

            <div class="pf-content">
                <!-- ============ Profile ============ -->
                <template v-if="tab === 'profile'">
                    <section class="pf-card">
                        <h3>Profile photo</h3>
                        <p class="pf-sub">Shown next to your name across the app. Crop it after choosing an image.</p>
                        <AvatarInput v-model="photo.avatar" v-model:remove="photo.remove_avatar" :current-url="profile.avatar_url" :name="profile.name" :size="96" :error="photo.errors.avatar" @change="savePhoto" />
                    </section>

                    <form class="pf-card" @submit.prevent="saveInfo">
                        <h3>Profile information</h3>
                        <p class="pf-sub">Your name and the email address you sign in with.</p>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label" for="pf-name">Name</label>
                                <input id="pf-name" v-model="info.name" type="text" :class="['form-control', { 'is-invalid': info.errors.name }]" autocomplete="name" required />
                                <div class="invalid-feedback">{{ info.errors.name }}</div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="pf-email">Email address</label>
                                <input id="pf-email" v-model="info.email" type="email" :class="['form-control', { 'is-invalid': info.errors.email }]" autocomplete="email" required />
                                <div class="invalid-feedback">{{ info.errors.email }}</div>
                            </div>
                        </div>
                        <div class="pf-facts">
                            <div class="pf-fact">
                                <span class="pf-fact-icon"><i class="bi bi-at"></i></span>
                                <div class="pf-fact-text">
                                    <span class="pf-fact-label">Username</span>
                                    <strong class="pf-fact-value">{{ profile.username || '—' }}</strong>
                                </div>
                            </div>
                            <div class="pf-fact">
                                <span class="pf-fact-icon"><i class="bi bi-person-badge"></i></span>
                                <div class="pf-fact-text">
                                    <span class="pf-fact-label">Role</span>
                                    <strong class="pf-fact-value"><span class="pf-role">{{ profile.role_name }}</span></strong>
                                </div>
                            </div>
                            <div class="pf-fact">
                                <span class="pf-fact-icon"><i class="bi bi-clock-history"></i></span>
                                <div class="pf-fact-text">
                                    <span class="pf-fact-label">Last sign-in</span>
                                    <strong class="pf-fact-value">{{ profile.last_login_at ?? '—' }}</strong>
                                </div>
                            </div>
                        </div>
                        <div class="pf-foot"><button type="submit" class="btn btn-primary" :disabled="info.processing || !info.isDirty">Save</button></div>
                    </form>

                    <section v-if="canDelete" class="pf-card pf-danger">
                        <h3>Delete account</h3>
                        <p class="pf-sub">Permanently delete your account and everything that belongs to it. This cannot be undone.</p>
                        <div v-if="!showDelete" class="pf-foot"><button type="button" class="btn btn-danger" @click="showDelete = true">Delete account</button></div>
                        <form v-else class="pf-inline" @submit.prevent="deleteAccount">
                            <input v-model="del.password" type="password" :class="['form-control', { 'is-invalid': del.errors.password }]" placeholder="Your login password" autocomplete="current-password" required />
                            <button type="submit" class="btn btn-danger" :disabled="del.processing || !del.password">Delete account</button>
                            <button type="button" class="btn btn-outline-secondary" @click="showDelete = false; del.reset()">Cancel</button>
                            <div v-if="del.errors.password" class="text-danger small w-100">{{ del.errors.password }}</div>
                        </form>
                    </section>
                </template>

                <!-- ============ Password ============ -->
                <form v-else-if="tab === 'password'" class="pf-card" @submit.prevent="savePassword">
                    <h3>Change password</h3>
                    <p class="pf-sub">Use at least 8 characters. You stay signed in on this device.</p>
                    <div class="mb-3">
                        <label class="form-label" for="pw-cur">Current password</label>
                        <input id="pw-cur" v-model="pw.current_password" :type="showPw ? 'text' : 'password'" :class="['form-control', { 'is-invalid': pw.errors.current_password }]" autocomplete="current-password" />
                        <div class="invalid-feedback">{{ pw.errors.current_password }}</div>
                    </div>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label" for="pw-new">New password</label>
                            <input id="pw-new" v-model="pw.password" :type="showPw ? 'text' : 'password'" :class="['form-control', { 'is-invalid': pw.errors.password }]" autocomplete="new-password" />
                            <div class="invalid-feedback">{{ pw.errors.password }}</div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="pw-conf">Confirm new password</label>
                            <input id="pw-conf" v-model="pw.password_confirmation" :type="showPw ? 'text' : 'password'" class="form-control" autocomplete="new-password" />
                        </div>
                    </div>
                    <div class="form-check mt-3">
                        <input id="pw-show" v-model="showPw" type="checkbox" class="form-check-input" />
                        <label class="form-check-label small" for="pw-show">Show passwords</label>
                    </div>
                    <div class="pf-foot"><button type="submit" class="btn btn-primary" :disabled="pw.processing">Update password</button></div>
                </form>

                <!-- ============ Master password ============ -->
                <template v-else-if="tab === 'master'">
                    <form v-if="hasMasterPin" class="pf-card" @submit.prevent="reveal(view, 'view')">
                        <h3>View master password</h3>
                        <p class="pf-sub">Enter your login password to see your current PIN, then copy it.</p>
                        <label class="form-label" for="mv-pw">Your login password</label>
                        <div class="pf-inline">
                            <input id="mv-pw" v-model="view.password" :type="showView ? 'text' : 'password'" :class="['form-control', { 'is-invalid': view.errors.password }]" autocomplete="current-password" />
                            <button type="button" class="btn btn-outline-secondary" @click="showView = !showView"><i :class="['bi', showView ? 'bi-eye-slash' : 'bi-eye']"></i> {{ showView ? 'Hide' : 'Show' }}</button>
                            <button type="submit" class="btn btn-primary" :disabled="view.processing || !view.password">Reveal</button>
                        </div>
                        <div v-if="view.errors.password" class="text-danger small mt-1">{{ view.errors.password }}</div>
                        <div v-if="revealedPin" class="pf-pin">
                            <code>{{ revealedPin }}</code>
                            <button type="button" class="btn btn-sm btn-outline-secondary" @click="copy(revealedPin, 'pin')">{{ copied === 'pin' ? 'Copied' : 'Copy' }}</button>
                            <button type="button" class="btn btn-sm btn-outline-secondary" @click="revealedPin = ''"><i class="bi bi-eye-slash"></i> Hide</button>
                        </div>
                    </form>

                    <form class="pf-card" @submit.prevent="saveMaster">
                        <h3>{{ hasMasterPin ? 'Change master password' : 'Set master password' }}</h3>
                        <p class="pf-sub">A 4 digit PIN. It is asked when you turn cron jobs, modes, migrations or companies on or off, delete them, or manage company databases.</p>
                        <div class="mb-3">
                            <label class="form-label" for="mc-pw">Your login password</label>
                            <input id="mc-pw" v-model="change.password" type="password" :class="['form-control', { 'is-invalid': change.errors.password }]" autocomplete="current-password" />
                            <div class="invalid-feedback">{{ change.errors.password }}</div>
                        </div>
                        <div v-if="hasMasterPin" class="mb-3">
                            <label class="form-label" for="mc-cur">Current master password</label>
                            <div class="pf-inline">
                                <input id="mc-cur" v-model="change.current_pin" :type="showCurrent ? 'text' : 'password'" inputmode="numeric" maxlength="4" placeholder="4 digits" :class="['form-control', { 'is-invalid': change.errors.current_pin }]" autocomplete="off" />
                                <button type="button" class="btn btn-outline-secondary" :disabled="!change.password || change.processing" @click="showCurrent ? (showCurrent = false) : reveal(change, 'current')"><i :class="['bi', showCurrent ? 'bi-eye-slash' : 'bi-eye']"></i> {{ showCurrent ? 'Hide' : 'Show' }}</button>
                            </div>
                            <div v-if="change.errors.current_pin" class="text-danger small mt-1">{{ change.errors.current_pin }}</div>
                            <div class="form-text">Enter your login password above, then press Show to see your current PIN.</div>
                        </div>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label" for="mc-new">New master password</label>
                                <input id="mc-new" v-model="change.pin" type="password" inputmode="numeric" maxlength="4" placeholder="4 digits" :class="['form-control', { 'is-invalid': change.errors.pin }]" autocomplete="off" />
                                <div class="invalid-feedback">{{ change.errors.pin }}</div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="mc-conf">Confirm master password</label>
                                <input id="mc-conf" v-model="change.pin_confirmation" type="password" inputmode="numeric" maxlength="4" placeholder="4 digits" class="form-control" autocomplete="off" />
                            </div>
                        </div>
                        <div class="pf-foot"><button type="submit" class="btn btn-primary" :disabled="change.processing">{{ hasMasterPin ? 'Change master PIN' : 'Save master PIN' }}</button></div>
                    </form>
                </template>

                <!-- ============ Security (2FA) ============ -->
                <template v-else-if="tab === 'security'">
                <section v-if="twoFactor.available" class="pf-card">
                    <div class="d-flex align-items-center gap-2 mb-1">
                        <h3 class="mb-0">Two-factor authentication</h3>
                        <span :class="['badge', twoFactor.enabled ? 'text-bg-success' : twoFactor.pending ? 'text-bg-warning' : 'text-bg-secondary']">{{ twoFactor.enabled ? 'On' : twoFactor.pending ? 'Setting up' : 'Off' }}</span>
                    </div>
                    <p class="pf-sub">Protect your account with a code from an authenticator app (Google Authenticator, Microsoft Authenticator, 1Password, Authy…).</p>

                    <div v-if="twoFactor.required" :class="['alert', 'py-2', 'small', twoFactor.enabled ? 'alert-info' : 'alert-warning']" role="alert">
                        <i class="bi bi-shield-lock"></i>
                        <template v-if="twoFactor.enabled"> Your company requires two-factor, so it cannot be turned off.</template>
                        <template v-else> Your company requires two-factor. Set it up now to keep using the app.</template>
                    </div>

                    <!-- recovery codes, shown once -->
                    <div v-if="recovery.length" class="pf-codes">
                        <strong>Your recovery codes</strong>
                        <p class="small mb-2">Each code works once if you lose your phone. Save them somewhere safe. They are not shown again.</p>
                        <div class="pf-code-grid"><code v-for="c in recovery" :key="c">{{ c }}</code></div>
                        <div class="d-flex gap-2 mt-2">
                            <button type="button" class="btn btn-sm btn-outline-secondary" @click="copy(recovery.join('\n'), 'codes')">{{ copied === 'codes' ? 'Copied' : 'Copy' }}</button>
                            <button type="button" class="btn btn-sm btn-outline-secondary" @click="downloadCodes">Download</button>
                            <button type="button" class="btn btn-sm btn-outline-secondary" @click="recovery = []"><i class="bi bi-check2"></i> I saved them</button>
                        </div>
                    </div>

                    <!-- off: start -->
                    <form v-if="!twoFactor.enabled && !twoFactor.pending" class="pf-inline mt-3" @submit.prevent="startSetup">
                        <input v-model="tfStart.password" type="password" :class="['form-control', { 'is-invalid': tfStart.errors.password }]" placeholder="Your login password" autocomplete="current-password" required />
                        <button type="submit" class="btn btn-primary" :disabled="tfStart.processing || !tfStart.password">Turn on</button>
                        <div v-if="tfStart.errors.password" class="text-danger small w-100">{{ tfStart.errors.password }}</div>
                    </form>

                    <!-- setting up: QR + code -->
                    <div v-else-if="twoFactor.pending" class="pf-setup">
                        <div class="pf-step"><span>1</span><div><strong>Scan the QR code</strong><div class="pf-sub mb-2">Open your authenticator app, choose “Add account”, then scan this code.</div></div></div>
                        <div class="pf-qr-row">
                            <img v-if="setup.qr" :src="setup.qr" class="pf-qr" alt="QR code for your authenticator app" />
                            <div v-else class="pf-qr pf-qr-empty">Loading…</div>
                            <div class="pf-key">
                                <strong>Can’t scan? Enter this key instead</strong>
                                <code class="d-block my-2">{{ setup.key }}</code>
                                <button type="button" class="btn btn-sm btn-outline-secondary" :disabled="!setup.key" @click="copy(setup.key, 'key')">{{ copied === 'key' ? 'Copied' : 'Copy key' }}</button>
                            </div>
                        </div>
                        <div class="pf-step mt-3"><span>2</span><div><strong>Enter the six-digit code</strong><div class="pf-sub mb-2">Type the code your app shows now. It changes every 30 seconds.</div></div></div>
                        <form class="pf-inline" @submit.prevent="confirmSetup">
                            <input ref="codeBox" :value="tfCode.code" type="text" inputmode="numeric" maxlength="7" placeholder="123 456" :disabled="tfCode.processing || codeLockLeft > 0" :class="['form-control pf-code-input', { 'is-invalid': tfCode.errors.code || codeLockLeft > 0 }]" autocomplete="one-time-code" aria-describedby="tf-code-hint" @input="onCode" />
                            <button type="submit" class="btn btn-primary" :disabled="tfCode.processing || codeLockLeft > 0 || codeDigits !== 6">{{ codeLockLeft > 0 ? `Try again in ${codeLockLeft}s` : 'Confirm and turn on' }}</button>
                            <button type="button" class="btn btn-outline-secondary" @click="cancelSetup">Cancel</button>
                            <div id="tf-code-hint" class="small w-100" aria-live="polite">
                                <span v-if="codeLockLeft > 0" class="text-danger"><i class="bi bi-lock-fill"></i> Too many wrong codes. Try again in {{ codeLockLeft }} second{{ codeLockLeft === 1 ? '' : 's' }}.</span>
                                <span v-else-if="tfCode.processing" class="text-muted"><span class="spinner-border spinner-border-sm me-1"></span>Checking the code…</span>
                                <span v-else-if="tfCode.errors.code" class="text-danger"><i class="bi bi-x-circle-fill"></i> {{ tfCode.errors.code }}</span>
                                <span v-else-if="codeDigits > 0" class="text-muted">{{ codeDigits }} of 6 digits. It is checked automatically.</span>
                            </div>
                        </form>
                    </div>

                    <!-- on -->
                    <div v-else class="mt-3">
                        <p class="small text-muted mb-3"><i class="bi bi-key"></i> {{ twoFactor.recoveryLeft }} recovery code{{ twoFactor.recoveryLeft === 1 ? '' : 's' }} left.</p>

                        <div class="d-flex flex-wrap gap-2">
                            <button v-if="!showNew" type="button" class="btn btn-outline-secondary" @click="showNew = true; showOff = false">New recovery codes</button>
                            <button v-if="!showOff" type="button" class="btn btn-outline-danger" :disabled="twoFactor.required" :title="twoFactor.required ? 'Required by your company' : ''" @click="showOff = true; showNew = false">Turn off</button>
                        </div>

                        <form v-if="showNew" class="pf-inline mt-3" @submit.prevent="newCodes">
                            <input v-model="tfNew.password" type="password" :class="['form-control', { 'is-invalid': tfNew.errors.password }]" placeholder="Your login password" autocomplete="current-password" required />
                            <button type="submit" class="btn btn-primary" :disabled="tfNew.processing || !tfNew.password">Create new codes</button>
                            <button type="button" class="btn btn-outline-secondary" @click="showNew = false">Cancel</button>
                            <div v-if="tfNew.errors.password" class="text-danger small w-100">{{ tfNew.errors.password }}</div>
                        </form>

                        <form v-if="showOff" class="mt-3" @submit.prevent="turnOff">
                            <div class="pf-inline">
                                <input v-model="tfOff.password" type="password" :class="['form-control', { 'is-invalid': tfOff.errors.password }]" placeholder="Your login password" autocomplete="current-password" required />
                                <input v-model="tfOff.code" type="text" maxlength="16" :class="['form-control', { 'is-invalid': tfOff.errors.code }]" placeholder="Authenticator or recovery code" autocomplete="one-time-code" required />
                            </div>
                            <div v-if="tfOff.errors.password || tfOff.errors.code" class="text-danger small mt-1">{{ tfOff.errors.password || tfOff.errors.code }}</div>
                            <div class="d-flex gap-2 mt-2">
                                <button type="submit" class="btn btn-danger" :disabled="tfOff.processing || !tfOff.password || !tfOff.code">Turn off two-factor</button>
                                <button type="button" class="btn btn-outline-secondary" @click="showOff = false; tfOff.reset()">Cancel</button>
                            </div>
                        </form>
                    </div>
                </section>
                <section v-else class="pf-card">
                    <h3 class="mb-1">Two-factor authentication</h3>
                    <p class="pf-sub mb-0">Two-factor is not available for your account. Ask an administrator if you need it.</p>
                </section>

                <section class="pf-card">
                    <h3 class="mb-1">Recent sign-ins</h3>
                    <p class="pf-sub">Where your account was signed in lately. Not you? Change your password and sign out the other devices.</p>
                    <ul class="list-unstyled mb-3">
                        <li v-for="l in recentLogins" :key="l.id" class="d-flex flex-wrap align-items-center gap-2 py-1 border-bottom small">
                            <i :class="['bi', l.new ? 'bi-exclamation-triangle text-warning' : 'bi-laptop']"></i>
                            <strong>{{ l.label }}</strong>
                            <span class="text-muted">{{ l.ip }}</span>
                            <span class="text-muted ms-auto">{{ l.at }}</span>
                            <span v-if="l.this_device" class="badge text-bg-success">This device</span>
                            <span v-if="l.status === 'pending'" class="badge text-bg-warning">New</span>
                            <span v-else-if="l.status === 'denied'" class="badge text-bg-danger">Reported</span>
                        </li>
                        <li v-if="!recentLogins.length" class="text-muted small">Nothing recorded yet.</li>
                    </ul>
                    <button v-if="!showOthers" type="button" class="btn btn-outline-danger" @click="showOthers = true">Sign out all other devices</button>
                    <form v-else class="pf-inline" @submit.prevent="signOutOthers">
                        <input v-model="othersForm.password" type="password" :class="['form-control', { 'is-invalid': othersForm.errors.password }]" placeholder="Your login password" autocomplete="current-password" required />
                        <button type="submit" class="btn btn-danger" :disabled="othersForm.processing || !othersForm.password">Sign out others</button>
                        <button type="button" class="btn btn-outline-secondary" @click="showOthers = false; othersForm.reset()">Cancel</button>
                        <div v-if="othersForm.errors.password" class="text-danger small w-100">{{ othersForm.errors.password }}</div>
                    </form>
                </section>

                <!-- Super admin: where the own account may sign in from (the server refuses a list without the current IP) -->
                <form v-if="ipWhitelist" class="pf-card" @submit.prevent="saveIps">
                    <h3>Sign-in IP whitelist</h3>
                    <p class="pf-sub">Only these IPs can sign in to your account, and you are signed out if your IP leaves the list. Empty = from anywhere. Your current IP is <code>{{ ipWhitelist.myIp }}</code>.</p>
                    <label class="form-label" for="ip-list">Allowed IPs and ranges</label>
                    <textarea id="ip-list" v-model="ipForm.allowed_ips" rows="3" class="form-control font-monospace" :class="{ 'is-invalid': ipForm.errors.allowed_ips }" placeholder="203.0.113.5&#10;203.0.113.0/24&#10;2001:db8::1" spellcheck="false" autocomplete="off"></textarea>
                    <div v-if="ipForm.errors.allowed_ips" class="invalid-feedback d-block">{{ ipForm.errors.allowed_ips }}</div>
                    <div class="form-text">One per line (or separated by commas). If a server ever locks you out: <code>php artisan users:clear-ip-whitelist your-username</code>.</div>
                    <div class="pf-inline mt-3">
                        <input v-model="ipForm.password" type="password" class="form-control" :class="{ 'is-invalid': ipForm.errors.password }" placeholder="Your login password" autocomplete="current-password" />
                        <button type="button" class="btn btn-outline-secondary" @click="addMyIp"><i class="bi bi-plus-lg"></i> Add my IP</button>
                        <div v-if="ipForm.errors.password" class="text-danger small w-100">{{ ipForm.errors.password }}</div>
                    </div>
                    <div class="pf-foot"><button type="submit" class="btn btn-primary" :disabled="ipForm.processing || !ipForm.password">Save whitelist</button></div>
                </form>
                </template>

                <!-- ============ Notifications (push on this browser / phone) ============ -->
                <section v-else-if="tab === 'notifications'" class="pf-card">
                    <h3>Notifications</h3>
                    <p class="pf-sub">Get alerts on this browser or phone, even when the app is closed. Turn it on once on every device you use.</p>
                    <PushDevicesPanel />
                </section>

                <!-- ============ Appearance ============ -->
                <section v-else class="pf-card ap">
                    <h3>Appearance</h3>
                    <p class="pf-sub">Choose how the app looks. Layout and mode are saved in this browser.</p>

                    <!-- Layout: where the menu sits -->
                    <div class="ap-block">
                        <div class="ap-title">Layout <span>Where the menu sits</span></div>
                        <div class="ap-grid ap-grid-3">
                            <button v-for="l in LAYOUTS" :key="l.key" type="button" :class="['ap-card', { active: layout === l.key }]" :aria-pressed="layout === l.key" @click="setLayout(l.key)">
                                <span class="ap-mock" :data-layout="l.key">
                                    <i class="ap-menu"></i>
                                    <i class="ap-page">
                                        <b class="ap-bar"></b><b class="ap-line w70"></b><b class="ap-line"></b><b class="ap-line w50"></b>
                                    </i>
                                </span>
                                <span class="ap-name"><i class="bi bi-check-circle-fill ap-check"></i>{{ l.label }}</span>
                            </button>
                        </div>
                    </div>

                    <!-- Accent: whole company -->
                    <div v-if="auth?.canAccent" class="ap-block">
                        <div class="ap-title">Accent color <span>Applies to everyone in this company</span></div>
                        <div class="ap-swatches">
                            <button v-for="a in ACCENTS" :key="a.key" type="button" :class="['ap-swatch', { active: accent === a.key }]" :aria-label="a.label" :aria-pressed="accent === a.key" @click="pickAccent(a.key)">
                                <span class="ap-dot" :style="{ background: a.color }"><i class="bi bi-check-lg"></i></span>
                                <span class="ap-swatch-name">{{ a.label }}</span>
                            </button>
                        </div>
                    </div>

                    <!-- Mode -->
                    <div class="ap-block">
                        <div class="ap-title">Mode <span>Light or dark screens</span></div>
                        <div class="ap-grid ap-grid-2">
                            <button type="button" :class="['ap-card', { active: theme === 'light' }]" :aria-pressed="theme === 'light'" @click="theme === 'dark' && toggleTheme()">
                                <span class="ap-mock ap-mode ap-light" data-layout="left"><i class="ap-menu"></i><i class="ap-page"><b class="ap-bar"></b><b class="ap-line w70"></b><b class="ap-line"></b></i></span>
                                <span class="ap-name"><i class="bi bi-check-circle-fill ap-check"></i><i class="bi bi-sun"></i> Light</span>
                            </button>
                            <button type="button" :class="['ap-card', { active: theme === 'dark' }]" :aria-pressed="theme === 'dark'" @click="theme === 'light' && toggleTheme()">
                                <span class="ap-mock ap-mode ap-dark" data-layout="left"><i class="ap-menu"></i><i class="ap-page"><b class="ap-bar"></b><b class="ap-line w70"></b><b class="ap-line"></b></i></span>
                                <span class="ap-name"><i class="bi bi-check-circle-fill ap-check"></i><i class="bi bi-moon-stars"></i> Dark</span>
                            </button>
                        </div>
                    </div>
                </section>
            </div>
        </div>
    </div>
</template>

<style>
.pf { max-width: 1080px; }
.pf-head { display: flex; align-items: center; gap: 16px; margin-bottom: 22px; }
.pf-avatar { width: 56px; height: 56px; border-radius: 50%; object-fit: cover; flex-shrink: 0; }
.pf-initials { display: flex; align-items: center; justify-content: center; background: linear-gradient(135deg, var(--accent), var(--accent-2, var(--accent-dark))); color: #fff; font-weight: 700; font-size: 1.2rem; }
.pf-name { font-size: 1.5rem; font-weight: 700; margin: 0; line-height: 1.2; }
.pf-email { color: var(--text-muted, #64748b); font-size: .9rem; }

.pf-body { display: grid; grid-template-columns: 220px minmax(0, 1fr); gap: 28px; align-items: start; }
@media (max-width: 767.98px) { .pf-body { grid-template-columns: 1fr; gap: 16px; } }
.pf-nav { display: flex; flex-direction: column; gap: 4px; }
/* Phones: every section is visible at once as a grid of equal buttons (a sideways scroll hid Security and Appearance) */
@media (max-width: 767.98px) {
    .pf-nav { display: grid; grid-template-columns: repeat(auto-fit, minmax(108px, 1fr)); gap: 5px; overflow: visible; padding: 0; }
    .pf-nav .pf-tab { justify-content: center; gap: 6px; min-width: 0; padding: 0 6px !important; font-size: .74rem !important; white-space: nowrap; border: 1px solid rgba(128, 128, 128, .3); border-radius: 12px; background: var(--card-bg, #fff); color: var(--text-main, #334155); height: 34px !important; border-radius: 10px; }
    .pf-nav .pf-tab > span { overflow: hidden; text-overflow: ellipsis; min-width: 0; }
    /* Same look as the Settings tabs: an icon tile, and the open tab = soft accent tint, accent text, solid icon tile */
    .pf-nav .pf-tab { justify-content: flex-start; padding-left: 4px !important; gap: 5px; }
    .pf-nav .pf-tab > i { flex: none; width: 24px; height: 24px; display: inline-flex; align-items: center; justify-content: center; border-radius: 7px; background: rgba(128, 128, 128, .14); font-size: .8rem; }
    .pf-nav .pf-tab.active { background: rgba(var(--accent-rgb), .14); border-color: transparent; color: rgb(var(--accent-rgb)); box-shadow: none; }
    .pf-nav .pf-tab.active > i { background: rgb(var(--accent-rgb)); color: #fff; }
    .pf-head { gap: 12px; margin-bottom: 14px; }
}
.pf-tab { display: flex; align-items: center; gap: 10px; border: 0; background: transparent; padding: 9px 14px; border-radius: 999px; font-size: .92rem; font-weight: 600; color: var(--text-muted, #64748b); text-align: left; cursor: pointer; }
.pf-tab:hover { background: rgba(var(--accent-rgb), .07); color: var(--text-main, #0f172a); }
.pf-tab.active { background: rgba(var(--accent-rgb), .12); color: var(--text-main, #0f172a); }

.pf-content { display: flex; flex-direction: column; gap: 18px; min-width: 0; }
.pf-card { background: var(--card-bg, #fff); border: 1px solid var(--card-border, #e1e8f5); border-radius: 14px; padding: 22px 24px; }
.pf-card h3 { font-size: 1.02rem; font-weight: 700; margin: 0 0 4px; }
.pf-sub { color: var(--text-muted, #64748b); font-size: .88rem; margin: 0 0 16px; }
/* Read-only account facts: three tiles with an icon, a small label and the value. */
.pf-facts { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; margin-top: 20px; }
@media (max-width: 767.98px) { .pf-facts { grid-template-columns: 1fr; } }
.pf-fact { display: flex; align-items: center; gap: 12px; min-width: 0; padding: 12px 14px; border: 1px solid var(--card-border, #e1e8f5); border-radius: 12px; background: rgba(127, 127, 127, .05); }
.pf-fact-icon { flex: 0 0 38px; width: 38px; height: 38px; border-radius: 10px; display: flex; align-items: center; justify-content: center; font-size: 1.1rem; color: var(--accent); background: rgba(var(--accent-rgb), .12); }
.pf-fact-text { display: flex; flex-direction: column; gap: 2px; min-width: 0; }
.pf-fact-label { font-size: .72rem; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: var(--text-muted, #64748b); }
.pf-fact-value { font-size: .95rem; font-weight: 600; line-height: 1.3; color: var(--text-main, #0f172a); overflow-wrap: anywhere; }
.pf-role { display: inline-block; padding: 1px 10px; border-radius: 999px; font-size: .82rem; color: var(--accent-dark, var(--accent)); background: rgba(var(--accent-rgb), .13); }
[data-bs-theme="dark"] .pf-role { color: var(--accent-light, var(--accent)); }
.pf-foot { margin: 18px -24px -22px; padding: 14px 24px; border-top: 1px solid var(--card-border, #e1e8f5); background: rgba(127, 127, 127, .05); border-radius: 0 0 14px 14px; }
.pf-danger { border-color: rgba(239, 68, 68, .35); }
.pf-danger h3 { color: #dc2626; }
.pf-inline { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
.pf-inline .form-control { flex: 1 1 220px; min-width: 0; }
.pf-label { margin: 18px 0 8px; font-size: .78rem; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; color: var(--text-muted, #64748b); }
.pf-opts { display: flex; gap: 10px; flex-wrap: wrap; }

.pf-pin { display: flex; align-items: center; gap: 10px; margin-top: 14px; padding: 10px 14px; border-radius: 10px; background: rgba(var(--accent-rgb), .08); }
.pf-pin code { font-size: 1.4rem; letter-spacing: .3em; color: var(--text-main, #0f172a); }

.pf-step { display: flex; gap: 12px; align-items: flex-start; }
.pf-step > span { flex: 0 0 28px; height: 28px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: .82rem; font-weight: 700; color: #fff; background: #3b4a63; }
.pf-qr-row { display: flex; flex-wrap: wrap; gap: 18px; margin: 4px 0 4px 40px; }
.pf-qr { width: 196px; height: 196px; padding: 2px; background: #fff; border: 1px solid var(--card-border, #e1e8f5); border-radius: 8px; }
.pf-qr-empty { display: flex; align-items: center; justify-content: center; color: var(--text-muted, #64748b); font-size: .85rem; }
.pf-key { flex: 1 1 260px; max-width: 380px; padding: 16px; border: 1px solid var(--card-border, #e1e8f5); border-radius: 10px; background: rgba(127, 127, 127, .05); align-self: flex-start; }
.pf-key code { word-break: break-all; font-size: .9rem; padding: 8px 10px; border-radius: 6px; background: var(--card-bg, #fff); border: 1px solid var(--card-border, #e1e8f5); }
.pf-setup .pf-inline { margin-left: 40px; }
.pf-code-input { max-width: 190px; text-align: center; font-size: 1.2rem; letter-spacing: .2em; }
@media (max-width: 575.98px) { .pf-qr-row, .pf-setup .pf-inline { margin-left: 0; } }

/* ---------- Appearance ---------- */
.ap-block { padding: 12px 0; border-top: 1px solid var(--card-border, #e1e8f5); }
.ap-block:first-of-type { border-top: 0; padding-top: 4px; }
.ap-block:last-child { padding-bottom: 0; }
.ap-title { margin-bottom: 10px; font-size: .9rem; font-weight: 700; color: var(--text-main, #0f172a); }
.ap-title span { margin-left: 8px; font-size: .82rem; font-weight: 400; color: var(--text-muted, #64748b); }

/*
 * Sizes live here: change these four numbers to make every block bigger or smaller.
 *   --ap-card-w    width of a Layout / Mode card
 *   --ap-mock-h    height of the little app picture inside it
 *   --ap-swatch-w  width of an accent color block
 *   --ap-swatch-h  height of an accent color block
 */
.ap { --ap-card-w: 112px; --ap-mock-h: 46px; --ap-swatch-w: 52px; --ap-swatch-h: 42px; --ap-dot: 18px; }
.ap-grid { display: grid; gap: 8px; grid-template-columns: repeat(auto-fill, var(--ap-card-w)); }
@media (max-width: 575.98px) { .ap-grid { grid-template-columns: repeat(auto-fill, minmax(var(--ap-card-w), 1fr)); } }

.ap-card { display: flex; flex-direction: column; gap: 4px; padding: 4px; text-align: left; cursor: pointer; color: var(--text-main, #0f172a); background: var(--card-bg, #fff); border: 2px solid var(--card-border, #e1e8f5); border-radius: 10px; transition: border-color .15s, box-shadow .15s, transform .15s; }
.ap-card:hover { border-color: rgba(var(--accent-rgb), .55); transform: translateY(-1px); }
.ap-card:focus-visible { outline: 0; box-shadow: 0 0 0 3px rgba(var(--accent-rgb), .3); }
.ap-card.active { border-color: var(--accent); box-shadow: 0 0 0 3px rgba(var(--accent-rgb), .15); }
/* Fixed row height so the name sits at the same level on every card, with or without the check icon. */
.ap-name { display: flex; align-items: center; gap: 4px; height: 16px; padding: 0 2px; font-size: .7rem; font-weight: 600; line-height: 1; }
.ap-check { display: none; margin-left: auto; order: 3; color: var(--accent); font-size: .8rem; }
.ap-card.active .ap-check { display: inline-block; }

/* Little picture of the app: .ap-menu is the menu, .ap-page the content. */
.ap-mock { --m-bg: #eef2f9; --m-menu: #c9d3e6; --m-page: #fff; --m-line: #dfe5f1; display: flex; height: var(--ap-mock-h); overflow: hidden; border-radius: 5px; background: var(--m-bg); border: 1px solid rgba(127, 127, 127, .22); }
.ap-menu { flex: 0 0 26%; background: var(--m-menu); position: relative; }
.ap-menu::before, .ap-menu::after { content: ''; position: absolute; left: 22%; right: 22%; height: 2px; border-radius: 2px; background: rgba(255, 255, 255, .75); }
.ap-menu::before { top: 7px; box-shadow: 0 6px 0 rgba(255, 255, 255, .55), 0 12px 0 rgba(255, 255, 255, .55); }
.ap-page { flex: 1; display: flex; flex-direction: column; gap: 3px; margin: 4px; padding: 4px; border-radius: 3px; background: var(--m-page); }
.ap-bar { display: block; height: 4px; width: 38%; border-radius: 2px; background: var(--accent); }
.ap-line { display: block; height: 3px; width: 100%; border-radius: 2px; background: var(--m-line); }
.ap-line.w70 { width: 70%; }
.ap-line.w50 { width: 50%; }
.ap-mock[data-layout="right"] { flex-direction: row-reverse; }
.ap-mock[data-layout="top"] { flex-direction: column; }
.ap-mock[data-layout="top"] .ap-menu { flex: 0 0 8px; }
.ap-mock[data-layout="top"] .ap-menu::before { top: 3px; left: 8%; right: auto; width: 64%; height: 2px; box-shadow: none; }
.ap-mock[data-layout="top"] .ap-menu::after { display: none; }
.ap-mock[data-layout="top"] .ap-page { margin: 4px 6px; }
.ap-mode.ap-dark { --m-bg: #0b1220; --m-menu: #1c2740; --m-page: #131c2f; --m-line: #26324d; }
.ap-mode .ap-menu::before, .ap-mode .ap-menu::after { background: rgba(255, 255, 255, .6); }
.ap-mode.ap-light .ap-menu::before, .ap-mode.ap-light .ap-menu::after { background: rgba(255, 255, 255, .85); }

.ap-swatches { display: grid; grid-template-columns: repeat(auto-fill, var(--ap-swatch-w)); gap: 6px; }
.ap-swatch { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 3px; height: var(--ap-swatch-h); padding: 2px; cursor: pointer; background: var(--card-bg, #fff); color: var(--text-muted, #64748b); border: 2px solid var(--card-border, #e1e8f5); border-radius: 7px; font-size: .58rem; font-weight: 600; line-height: 1; transition: background .15s, border-color .15s, box-shadow .15s, transform .15s; }
.ap-swatch:hover { border-color: rgba(var(--accent-rgb), .55); transform: translateY(-1px); }
.ap-swatch:focus-visible { outline: 0; box-shadow: 0 0 0 3px rgba(var(--accent-rgb), .3); }
.ap-swatch.active { border-color: var(--accent); background: rgba(var(--accent-rgb), .08); box-shadow: 0 0 0 3px rgba(var(--accent-rgb), .15); color: var(--text-main, #0f172a); }
.ap-dot { width: var(--ap-dot); height: var(--ap-dot); border-radius: 50%; display: flex; align-items: center; justify-content: center; color: #fff; box-shadow: inset 0 0 0 1px rgba(0, 0, 0, .12); }
.ap-dot i { display: none; font-size: .7rem; }
.ap-swatch.active .ap-dot i { display: block; }
@media (max-width: 575.98px) { .ap-swatches { grid-template-columns: repeat(auto-fill, minmax(var(--ap-swatch-w), 1fr)); } }

.pf-codes { margin-top: 12px; padding: 14px 16px; border-radius: 10px; border: 1px solid rgba(245, 158, 11, .45); background: rgba(245, 158, 11, .08); }
.pf-code-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 6px; }
.pf-code-grid code { padding: 6px 10px; border-radius: 6px; background: var(--card-bg, #fff); border: 1px solid var(--card-border, #e1e8f5); text-align: center; letter-spacing: .05em; }
</style>
