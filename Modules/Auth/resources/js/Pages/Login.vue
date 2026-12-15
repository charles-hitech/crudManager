<script>
// Guest page: no sidebar layout.
export default { layout: null };
</script>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { useAppearance } from '@/composables/useAppearance.js';
import { useTheme } from '@/composables/useTheme.js';

const { theme, toggle: toggleTheme } = useTheme();
const { setAccent } = useAppearance();
const page = usePage();
// App name + version come from Settings → General (shared prop, also sent to guests).
const appName = computed(() => page.props.app?.name || 'SyncCare');
const version = computed(() => page.props.app?.version || '');
// After 5 wrong attempts the server blocks this IP for 60 s (App\Support\LoginThrottle). The page then disables
// Sign in and counts down: the seconds arrive as a prop (page load / refresh) or as a flash (right after the 5th try).
const props = defineProps({ lockSeconds: { type: Number, default: 0 } });
const lockLeft = ref(0);
let lockTimer = null;
const stopLockTimer = () => {
    clearInterval(lockTimer);
    lockTimer = null;
};
const startLock = (seconds) => {
    stopLockTimer();
    lockLeft.value = Math.max(0, Math.floor(Number(seconds) || 0));
    if (lockLeft.value <= 0) return;
    lockTimer = setInterval(() => {
        lockLeft.value -= 1;
        if (lockLeft.value <= 0) stopLockTimer();
    }, 1000);
};
watch(() => page.props.flash?.loginLock, (s) => s && startLock(s));
watch(() => props.lockSeconds, (s) => s && startLock(s));
onMounted(() => startLock(props.lockSeconds || page.props.flash?.loginLock || 0));
onBeforeUnmount(stopLockTimer);

// The message shown above the form: a live countdown while locked, hidden once the lock is over, else the server's error.
const lockedFlash = computed(() => !!page.props.flash?.loginLock);
const error = computed(() => {
    if (lockLeft.value > 0) return `Too many failed attempts. Try again in ${lockLeft.value} second${lockLeft.value === 1 ? '' : 's'}.`;
    return lockedFlash.value ? '' : page.props.flash?.loginError;
});
const form = useForm({ login: '', password: '', remember: false });
const showPassword = ref(false);
const capsLock = ref(false);

// The login page takes on the accent of the company the typed user belongs to.
let accentTimer = null;
let accentSeq = 0;
watch(() => form.login, (value) => {
    clearTimeout(accentTimer);
    const login = value.trim();
    if (!login) {
        setAccent('emerald');
        return;
    }
    accentTimer = setTimeout(async () => {
        const seq = ++accentSeq;
        try {
            const res = await fetch('/login/accent?login=' + encodeURIComponent(login), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            const data = await res.json();
            if (seq === accentSeq && data?.accent) setAccent(data.accent);
        } catch {
            /* keep the current accent */
        }
    }, 350);
});
onBeforeUnmount(() => clearTimeout(accentTimer));

// Remembered username/email only (never the password) so returning users just type their password.
const EMAIL_KEY = 'erply-remember-email';
const store = {
    get: () => { try { return localStorage.getItem(EMAIL_KEY); } catch { return null; } },
    set: (v) => { try { localStorage.setItem(EMAIL_KEY, v); } catch { /* storage unavailable */ } },
    clear: () => { try { localStorage.removeItem(EMAIL_KEY); } catch { /* storage unavailable */ } },
};

// Page-scoped body styling: must not leak into other pages after the SPA navigates away.
onMounted(() => {
    document.body.classList.add('login-page');
    setAccent('emerald'); // login always uses the default accent (company accents apply after sign-in)
    const saved = store.get();
    if (saved) {
        form.login = saved;
        form.remember = true;
        // Email is prefilled, so jump straight to the password field.
        document.getElementById('password')?.focus();
    }
});
onBeforeUnmount(() => {
    document.body.classList.remove('login-page');
});

// Password is never kept by this app. With "Remember me" the browser's own password manager
// (Credential Management API) saves it, and the server keeps you signed in with its remember cookie.
const saveCredential = async (id, password) => {
    try {
        if (window.PasswordCredential && navigator.credentials?.store) {
            await navigator.credentials.store(new window.PasswordCredential({ id, password, name: id }));
        }
    } catch { /* unsupported or declined */ }
};
const submit = () => {
    if (lockLeft.value > 0) return; // locked: Enter in a field must not submit either
    const id = form.login.trim();
    const pw = form.password;
    form.post('/login', {
        onSuccess: () => {
            if (form.remember) {
                store.set(id);
                saveCredential(id, pw);
            } else {
                store.clear();
            }
        },
        onFinish: () => form.reset('password'),
    });
};
const onPwKey = (e) => (capsLock.value = !!e.getModifierState?.('CapsLock'));

const points = [
    'Manage companies, users and access in one place',
    'Scheduled maintenance jobs, backups and security scans',
    'Every action is logged, so you can see exactly what changed',
];
</script>

<template>
    <Head title="Login · SyncCare" />
    <div class="lg-shell">
        <!-- Left: what SyncCare does -->
        <aside class="lg-side d-none d-lg-flex">
            <div class="lg-side-body">
                <h1>Welcome to SyncCare.</h1>
                <p>Manage your companies, users, schedules and system health in one place.</p>

                <ul class="lg-points">
                    <li v-for="p in points" :key="p"><i class="bi bi-check2"></i>{{ p }}</li>
                </ul>
            </div>

            <div class="lg-foot">&copy; {{ new Date().getFullYear() }} SyncCare · RetailCare Australia</div>
        </aside>

        <!-- Right: sign in -->
        <main class="lg-main">
            <div class="lg-tools" @click.stop>
                <button type="button" class="lg-tool" :title="theme === 'dark' ? 'Switch to light mode' : 'Switch to dark mode'" :aria-label="theme === 'dark' ? 'Switch to light mode' : 'Switch to dark mode'" @click="toggleTheme">
                    <i :class="theme === 'dark' ? 'bi bi-sun' : 'bi bi-moon-stars'"></i>
                </button>
            </div>

            <div class="lg-card">
                <img class="lg-form-logo" src="/assets/img/synccare-logo.png" alt="SyncCare" />
                <!-- Small screens do not show the left panel, so the product line comes here -->
                <h2>Sign in</h2>
                <p class="lg-sub">Welcome back. Please enter your credentials.</p>

                <div v-if="error" class="lg-alert" role="alert">
                    <i class="bi bi-exclamation-circle-fill"></i>
                    <span>{{ error }}</span>
                </div>

                <form autocomplete="on" @submit.prevent="submit">
                    <div class="lg-field">
                        <label for="login">Username or email</label>
                        <input id="login" v-model="form.login" name="username" type="text" :class="{ invalid: error }" placeholder="Enter your username or email" autocomplete="username" autocapitalize="none" spellcheck="false" required autofocus />
                    </div>

                    <div class="lg-field">
                        <label for="password">Password</label>
                        <div class="lg-pw">
                            <input id="password" v-model="form.password" name="password" :type="showPassword ? 'text' : 'password'" :class="{ invalid: error }" placeholder="Enter your password" autocomplete="current-password" required @keydown="onPwKey" @keyup="onPwKey" @blur="capsLock = false" />
                            <button type="button" class="lg-show" :aria-label="showPassword ? 'Hide password' : 'Show password'" @click="showPassword = !showPassword">{{ showPassword ? 'Hide' : 'Show' }}</button>
                        </div>
                        <small v-if="capsLock" class="lg-caps"><i class="bi bi-exclamation-triangle-fill"></i> Caps Lock is on</small>
                    </div>

                    <label class="lg-remember">
                        <input id="remember" v-model="form.remember" type="checkbox" />
                        <span>Keep me signed in on this device</span>
                    </label>

                    <button type="submit" class="lg-submit" :disabled="form.processing || lockLeft > 0">
                        <span v-if="form.processing" class="spinner-border spinner-border-sm me-2"></span>
                        <i v-else-if="lockLeft > 0" class="bi bi-lock-fill me-2"></i>
                        {{ lockLeft > 0 ? `Try again in ${lockLeft}s` : form.processing ? 'Signing in…' : 'Sign in' }}
                    </button>
                </form>

                <p class="lg-help">Forgot your password? Ask your administrator to reset it.</p>
            </div>
            <p v-if="version" class="lg-version">{{ appName }} {{ version }}</p>
            <p class="lg-foot-m d-lg-none">&copy; {{ new Date().getFullYear() }} SyncCare · RetailCare Australia</p>
        </main>
    </div>
</template>

<style>
body.login-page { background: var(--main-bg, #f4f7fb); background-image: none; min-height: 100vh; }

.lg-shell { min-height: 100vh; display: grid; grid-template-columns: 1fr; }
@media (min-width: 992px) { .lg-shell { grid-template-columns: minmax(440px, 46%) 1fr; } }

/* ---------- Left ---------- */
.lg-side { flex-direction: column; justify-content: space-between; padding: 36px 56px; color: #fff; background: var(--accent-dark); }
.lg-side-body { max-width: 560px; margin: auto 0; padding: 32px 0; }
.lg-side-body > h1, .lg-side-body > p, .lg-points { max-width: 520px; }
.lg-side h1 { font-size: 2.2rem; font-weight: 700; line-height: 1.2; letter-spacing: -.02em; margin: 0 0 14px; }
.lg-side p { font-size: 1.02rem; line-height: 1.6; color: rgba(255, 255, 255, .85); margin: 0 0 30px; }

.lg-flow { display: flex; align-items: center; gap: 10px; margin-bottom: 30px; }
/* Three equal logo cards: white tiles keep each brand's own colours readable on the dark panel. */
.lg-flow { gap: 14px; margin-bottom: 34px; }
.lg-box { flex: 1 1 0; min-width: 0; max-width: 156px; display: flex; flex-direction: column; align-items: center; gap: 2px; text-align: center; }
.lg-box-main { flex-grow: 1.35; max-width: 212px; }
.lg-tile { display: flex; align-items: center; justify-content: center; width: 100%; height: 84px; margin-bottom: 9px; border-radius: 14px; background: #fff; padding: 12px 16px; box-shadow: 0 8px 20px rgba(0, 0, 0, .24); }
.lg-tile img { display: block; max-width: 100%; max-height: 100%; object-fit: contain; }
/* Wide wordmarks (ERPLY, SyncCare) fill the tile width; the Shopify bag is square. */
.lg-brand-wide { width: 100%; height: auto; max-height: 40px; }
.lg-box:not(.lg-box-main) .lg-brand-wide { width: 78%; }
.lg-box-main .lg-brand-wide { width: 74%; }
.lg-brand-square { width: auto; height: 58px; }
.lg-name { font-size: .95rem; font-weight: 700; line-height: 1.25; }
.lg-role { font-size: .72rem; font-weight: 500; line-height: 1.25; color: rgba(255, 255, 255, .7); }
/* Arrows sit level with the middle of the tiles (not of tile + caption). */
.lg-arrow { flex: 0 0 auto; font-size: 1.35rem; opacity: .9; margin-bottom: 44px; }

.lg-points { list-style: none; padding: 0; margin: 0; display: grid; gap: 10px; }
.lg-points li { display: flex; align-items: flex-start; gap: 10px; font-size: .95rem; color: rgba(255, 255, 255, .92); }
.lg-points i { flex: 0 0 auto; margin-top: 2px; font-size: 1.1rem; color: #fff; }
.lg-foot { font-size: .8rem; color: rgba(255, 255, 255, .65); }

/* ---------- Right ---------- */
.lg-main { position: relative; display: flex; flex-direction: column; align-items: center; justify-content: center; padding: 28px 18px; }

/* Dark / light switch, top corner of the sign-in side. Its choice is saved and used by the whole app. */
.lg-tools { position: absolute; top: 16px; right: 16px; display: flex; gap: 8px; z-index: 5; }
/* A plain icon button: no box or border, only a soft round highlight on hover / focus. */
.lg-tool { width: 38px; height: 38px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 1.15rem; cursor: pointer; background: transparent; color: var(--text-muted, #64748b); border: 0; box-shadow: none; transition: background .15s, color .15s; }
.lg-tool:hover, .lg-tool:focus-visible, .lg-tool[aria-expanded="true"] { color: var(--accent); background: rgba(var(--accent-rgb, 5, 150, 105), .12); outline: 0; }
.lg-card { width: 100%; max-width: 420px; padding: 36px 34px 28px; background: var(--card-bg, #fff); border: 1px solid var(--card-border, #e1e8f5); border-radius: 14px; box-shadow: 0 2px 12px rgba(15, 23, 42, .06); }
@media (max-width: 575.98px) { .lg-card { padding: 26px 20px 22px; } }
.lg-form-logo { display: block; height: 42px; width: auto; margin: 0 0 22px; }
.lg-card h2 { font-size: 1.6rem; font-weight: 700; letter-spacing: -.02em; color: var(--text-main, #0f172a); margin: 0 0 4px; }
.lg-sub { margin: 0 0 24px; color: var(--text-muted, #64748b); font-size: .95rem; }
@media (max-width: 991.98px) {
    .lg-form-logo { margin-left: auto; margin-right: auto; }
    .lg-card h2, .lg-sub { text-align: center; }
    /* Small screens: the big "Sign in" heading is hidden to save room (it stays for screen readers); the welcome line stays. */
    .lg-card h2 { position: absolute; width: 1px; height: 1px; margin: -1px; padding: 0; overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; border: 0; }
    .lg-sub { margin-bottom: 20px; font-size: .92rem; }
    .lg-mini { margin-bottom: 14px; }
}

.lg-mini { margin: -4px 0 20px; text-align: center; }
/* No boxes: the logos sit straight on the card. In dark mode they get a white pill so the dark logo stays readable. */
.lg-mini-row { display: flex; align-items: center; justify-content: center; gap: 14px; }
.lg-mini-row > i { font-size: .95rem; color: var(--text-muted, #94a3b8); opacity: .8; }
.lg-mini-tile { display: flex; align-items: center; justify-content: center; height: 30px; }
.lg-mini-tile img { display: block; height: 100%; width: auto; max-width: 84px; object-fit: contain; }
.lg-mini-tile:nth-child(3) { height: 34px; }
[data-bs-theme="dark"] .lg-mini-tile { padding: 3px 10px; border-radius: 999px; background: #fff; }
.lg-mini-text { display: flex; align-items: center; gap: 12px; margin-top: 16px; font-size: .92rem; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; white-space: nowrap; color: var(--text-main, #0f172a); }
.lg-mini-text::before, .lg-mini-text::after { content: ''; flex: 1 1 0; height: 2px; border-radius: 2px; background: rgba(var(--accent-rgb, 5, 150, 105), .35); }

.lg-alert { display: flex; align-items: center; gap: 8px; padding: 10px 12px; margin-bottom: 16px; border-radius: 8px; font-size: .9rem; background: rgba(239, 68, 68, .1); color: #dc2626; border: 1px solid rgba(239, 68, 68, .3); }

.lg-field { margin-bottom: 18px; }
.lg-field label { display: block; margin-bottom: 6px; font-size: .88rem; font-weight: 600; color: var(--text-main, #0f172a); }
.lg-field input, .lg-pw input {
    width: 100%; height: 46px; padding: 0 14px; font-size: 1rem; color: var(--text-main, #0f172a);
    background: var(--card-bg, #fff); border: 1px solid #c3cde3; border-radius: var(--radius-input, 12px); outline: 0; transition: border-color .15s, box-shadow .15s;
}
.lg-field input::placeholder { color: #8a93a8; }
.lg-field input:hover { border-color: #9fb0d0; }
.lg-field input:focus { border-color: var(--accent); box-shadow: 0 0 0 3px rgba(var(--accent-rgb), .18); }
.lg-field input.invalid { border-color: #ef4444; }
.lg-field input:-webkit-autofill, .lg-field input:-webkit-autofill:hover, .lg-field input:-webkit-autofill:focus {
    -webkit-text-fill-color: var(--text-main, #0f172a); -webkit-box-shadow: 0 0 0 1000px var(--card-bg, #fff) inset; box-shadow: 0 0 0 1000px var(--card-bg, #fff) inset; caret-color: var(--text-main, #0f172a);
}
.lg-pw { position: relative; }
.lg-pw input { padding-right: 64px; }
.lg-show { position: absolute; right: 6px; top: 50%; transform: translateY(-50%); height: 34px; padding: 0 10px; border: 0; background: none; border-radius: 6px; font-size: .82rem; font-weight: 600; color: var(--accent-dark); cursor: pointer; }
.lg-show:hover { background: rgba(var(--accent-rgb), .08); }
.lg-caps { display: flex; align-items: center; gap: 5px; margin-top: 6px; font-size: .78rem; color: #d97706; }

.lg-remember { display: flex; align-items: center; gap: 9px; margin: 2px 0 20px; font-size: .9rem; color: var(--text-main, #0f172a); cursor: pointer; user-select: none; }
.lg-remember input { width: 17px; height: 17px; margin: 0; accent-color: var(--accent); cursor: pointer; }

.lg-submit { width: 100%; height: 46px; border: 0; border-radius: var(--radius-btn, 999px); font-size: 1rem; font-weight: 600; color: #fff; background: var(--accent); cursor: pointer; transition: background .15s; }
.lg-submit:hover:not(:disabled) { background: var(--accent-dark); }
.lg-submit:disabled { opacity: .7; cursor: not-allowed; }
.lg-help { margin: 18px 0 0; text-align: center; font-size: .84rem; color: var(--text-muted, #64748b); }
.lg-foot-m { margin: 16px 0 0; text-align: center; font-size: .78rem; color: var(--text-muted, #64748b); }
.lg-version { margin: 14px 0 0; text-align: center; font-size: .78rem; letter-spacing: .02em; color: var(--text-muted, #64748b); }

/* ---------- Dark ---------- */
[data-bs-theme="dark"] body.login-page { background: #0a1222; }
[data-bs-theme="dark"] .lg-side { background: color-mix(in srgb, var(--accent-dark) 45%, #000); }
[data-bs-theme="dark"] .lg-form-logo { background: #fff; padding: 6px 12px; border-radius: 8px; box-sizing: content-box; }
[data-bs-theme="dark"] .lg-field input { background: #0b1426; border-color: #35507a; }
[data-bs-theme="dark"] .lg-field input::placeholder { color: #8aa0c4; }
[data-bs-theme="dark"] .lg-field input:-webkit-autofill { -webkit-box-shadow: 0 0 0 1000px #0b1426 inset; box-shadow: 0 0 0 1000px #0b1426 inset; }
[data-bs-theme="dark"] .lg-show { color: var(--accent-light); }
[data-bs-theme="dark"] .lg-alert { color: #f87171; }
</style>
