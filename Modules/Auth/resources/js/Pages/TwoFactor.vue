<script>
// Guest page: no sidebar layout.
export default { layout: null };
</script>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { useAppearance } from '@/composables/useAppearance.js';

const page = usePage();
const { setAccent } = useAppearance();
const props = defineProps({ lockSeconds: { type: Number, default: 0 } });

const form = useForm({ code: '' });
const useRecovery = ref(false);
const codeBox = ref(null);

// Same lock rule as the password step (5 wrong tries = 60 s): disable the button and count down.
const lockLeft = ref(0);
let timer = null;
const stop = () => { clearInterval(timer); timer = null; };
const startLock = (s) => {
    stop();
    lockLeft.value = Math.max(0, Math.floor(Number(s) || 0));
    if (lockLeft.value <= 0) return;
    timer = setInterval(() => { lockLeft.value -= 1; if (lockLeft.value <= 0) stop(); }, 1000);
};
watch(() => page.props.flash?.loginLock, (s) => s && startLock(s));
onMounted(() => {
    document.body.classList.add('tf-page');
    setAccent('emerald');
    startLock(props.lockSeconds || page.props.flash?.loginLock || 0);
});
onBeforeUnmount(() => { stop(); document.body.classList.remove('tf-page'); });

// The "not right" message of the last try goes away as soon as the user starts typing the next code.
const dismissed = ref(false);
const error = computed(() => (lockLeft.value > 0
    ? `Too many failed attempts. Try again in ${lockLeft.value} second${lockLeft.value === 1 ? '' : 's'}.`
    : (dismissed.value ? '' : page.props.flash?.loginError)));

function submit() {
    if (lockLeft.value > 0 || form.processing) return;
    dismissed.value = false;
    form.post('/login/two-factor', {
        onFinish: () => {
            form.reset('code');
            nextTick(() => codeBox.value?.focus()); // the box was disabled while checking, so it lost focus
        },
    });
}
// Authenticator code: digits only, "123 456" spacing, checked automatically on the 6th digit.
// Recovery codes are free text and are sent with the button / Enter.
function onCode(e) {
    dismissed.value = true;
    if (useRecovery.value) {
        form.code = e.target.value;
        return;
    }
    const d = e.target.value.replace(/\D/g, '').slice(0, 6);
    form.code = d.length > 3 ? `${d.slice(0, 3)} ${d.slice(3)}` : d;
    e.target.value = form.code;
    if (d.length === 6) submit();
}
function toggleMode() {
    useRecovery.value = !useRecovery.value;
    form.reset('code');
}
function cancel() {
    router.visit('/login');
}
</script>

<template>
    <Head title="Two-factor sign in" />
    <main class="tf-main">
        <div class="tf-card">
            <div class="tf-icon"><i class="bi bi-shield-lock"></i></div>
            <h2>Two-factor authentication</h2>
            <p class="tf-sub">
                {{ useRecovery ? 'Enter one of your recovery codes. Each code works only once.' : 'Open your authenticator app and enter the six-digit code it shows.' }}
            </p>

            <div v-if="error" class="tf-alert" role="alert"><i class="bi bi-exclamation-circle-fill"></i><span>{{ error }}</span></div>

            <form @submit.prevent="submit">
                <input
                    ref="codeBox"
                    :value="form.code"
                    :class="['tf-input', { invalid: error }]"
                    type="text"
                    :inputmode="useRecovery ? 'text' : 'numeric'"
                    :maxlength="useRecovery ? 11 : 7"
                    :disabled="form.processing"
                    @input="onCode"
                    :placeholder="useRecovery ? 'xxxxx-xxxxx' : '123 456'"
                    autocomplete="one-time-code"
                    autocapitalize="none"
                    spellcheck="false"
                    autofocus
                    required
                />
                <button type="submit" class="tf-submit" :disabled="form.processing || lockLeft > 0 || !form.code">
                    <span v-if="form.processing" class="spinner-border spinner-border-sm me-2"></span>
                    {{ lockLeft > 0 ? `Try again in ${lockLeft}s` : 'Verify and sign in' }}
                </button>
            </form>

            <div class="tf-links">
                <button type="button" class="tf-link" @click="toggleMode">{{ useRecovery ? 'Use authenticator code' : 'Use a recovery code' }}</button>
                <button type="button" class="tf-link" @click="cancel">Back to sign in</button>
            </div>
        </div>
    </main>
</template>

<style>
body.tf-page { background: var(--main-bg, #f4f7fb); background-image: none; min-height: 100vh; }
.tf-main { min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 28px 18px; }
.tf-card { width: 100%; max-width: 420px; padding: 34px 32px 26px; background: var(--card-bg, #fff); border: 1px solid var(--card-border, #e1e8f5); border-radius: 14px; box-shadow: 0 2px 12px rgba(15, 23, 42, .06); }
.tf-icon { width: 48px; height: 48px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 1.4rem; color: var(--accent); background: rgba(var(--accent-rgb), .12); margin-bottom: 16px; }
.tf-card h2 { font-size: 1.45rem; font-weight: 700; letter-spacing: -.02em; color: var(--text-main, #0f172a); margin: 0 0 6px; }
.tf-sub { margin: 0 0 20px; color: var(--text-muted, #64748b); font-size: .94rem; }
.tf-alert { display: flex; align-items: center; gap: 8px; padding: 10px 12px; margin-bottom: 16px; border-radius: 8px; font-size: .9rem; background: rgba(239, 68, 68, .1); color: #dc2626; border: 1px solid rgba(239, 68, 68, .3); }
.tf-input { width: 100%; height: 52px; padding: 0 14px; margin-bottom: 16px; text-align: center; font-size: 1.4rem; letter-spacing: .25em; color: var(--text-main, #0f172a); background: var(--card-bg, #fff); border: 1px solid #c3cde3; border-radius: var(--radius-input, 12px); outline: 0; }
.tf-input:focus { border-color: var(--accent); box-shadow: 0 0 0 3px rgba(var(--accent-rgb), .18); }
.tf-input.invalid { border-color: #ef4444; }
.tf-submit { width: 100%; height: 46px; border: 0; border-radius: var(--radius-btn, 999px); font-size: 1rem; font-weight: 600; color: #fff; background: var(--accent); cursor: pointer; }
.tf-submit:hover:not(:disabled) { background: var(--accent-dark); }
.tf-submit:disabled { opacity: .6; cursor: not-allowed; }
.tf-links { display: flex; justify-content: space-between; gap: 12px; margin-top: 18px; }
.tf-link { border: 0; background: none; padding: 0; font-size: .86rem; font-weight: 600; color: var(--accent-dark); cursor: pointer; }
.tf-link:hover { text-decoration: underline; }
[data-bs-theme="dark"] body.tf-page { background: #0a1222; }
[data-bs-theme="dark"] .tf-input { background: #0b1426; border-color: #35507a; }
[data-bs-theme="dark"] .tf-link { color: var(--accent-light); }
</style>
