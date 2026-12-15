<script setup>
// The one master-password control used everywhere: a small masked 4 digit box that checks itself.
//
//   <PinField v-model="pin" :error="serverError" @valid="ok = $event" @enter="submit" />
//
// - Digits only, exactly 4. As soon as the 4th digit is typed it asks the server if this is the user's master
//   password (POST /users/master-pin/check) and emits `valid` (true / false). Parents keep their action button
//   disabled until `valid` is true, so a wrong PIN is told right away ("Invalid master password. 3 attempts left").
// - 5 wrong tries lock it for 60 seconds with a live countdown.
// - A user without a master password gets "You have not set a master password yet" and a button to set one.
// - `error` is an extra server message from the real action (it normally cannot be wrong after a valid check).
//   Pass a NEW string for every try so a repeated message still shows.
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';

const props = defineProps({
    modelValue: { type: String, default: '' },
    error: { type: String, default: '' },
    label: { type: String, default: 'Master password' },
    disabled: { type: Boolean, default: false },
    autofocus: { type: Boolean, default: false },
    id: { type: String, default: () => 'pin-' + Math.random().toString(36).slice(2, 8) },
});
const emit = defineEmits(['update:modelValue', 'enter', 'valid', 'setup']);

const el = ref(null);
const armed = ref(false); // readonly until focus: stops browsers offering to autofill this box
const focused = ref(false); // highlights the cell that gets the next digit
// idle | loading (asking if a PIN exists) | nopin | notallowed (a super admin has not allowed the master password for this user) | checking | valid | invalid
const status = ref('loading');
const checkError = ref('');
const lockLeft = ref(0);
let timer = null;
let seq = 0;
const locked = computed(() => lockLeft.value > 0);
const message = computed(() => checkError.value || props.error);

function stop() {
    clearInterval(timer);
    timer = null;
}
function startLock(seconds) {
    stop();
    lockLeft.value = seconds;
    if (seconds <= 0) return;
    timer = setInterval(() => {
        lockLeft.value -= 1;
        if (lockLeft.value <= 0) {
            stop();
            nextTick(() => el.value?.focus());
        }
    }, 1000);
}
// A message that carries a lock ("... Try again in 42 seconds.") starts the countdown.
watch(message, (msg) => startLock(Number(/try again in (\d+) second/i.exec(msg ?? '')?.[1] ?? 0)), { immediate: true });

const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content ?? '';

async function check(pin) {
    const mine = ++seq;
    status.value = 'checking';
    checkError.value = '';
    try {
        const res = await fetch('/users/master-pin/check', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf(), 'X-Master-Pin': pin },
        });
        if (mine !== seq) return; // the user kept typing: ignore a stale answer
        if (res.ok) {
            status.value = 'valid';
            return;
        }
        const body = await res.json().catch(() => ({}));
        const msg = body.errors?.master_password?.[0] ?? (res.status === 429 ? 'Too many attempts, wait a minute.' : 'Could not check the master password.');
        if (/not enabled for your account/i.test(JSON.stringify(body))) {
            status.value = 'notallowed';
            return;
        }
        if (/set a master password first/i.test(msg)) {
            status.value = 'nopin';
            return;
        }
        status.value = 'invalid';
        checkError.value = msg.replace(/^The master password is not right\./, 'Invalid master password.');
    } catch {
        if (mine !== seq) return;
        status.value = 'invalid';
        checkError.value = 'Could not check the master password. Try again.';
    }
}

function onInput(e) {
    const digits = e.target.value.replace(/\D/g, '').slice(0, 4);
    e.target.value = digits; // also drops a refused 5th digit or a pasted letter
    emit('update:modelValue', digits);
}
// The box was emptied (typing, or the parent clearing it after a try): back to idle. 4 digits: ask the server.
watch(() => props.modelValue, (v) => {
    if (status.value === 'nopin' || status.value === 'notallowed' || status.value === 'loading') return;
    if (v.length === 4) {
        if (!locked.value) check(v);
        return;
    }
    seq++; // cancels a check that is still running
    if (status.value !== 'idle') status.value = 'idle';
    if (checkError.value && !locked.value) checkError.value = '';
});

const valid = computed(() => status.value === 'valid' && props.modelValue.length === 4);
watch(valid, (v) => emit('valid', v), { immediate: true });

function onEnter() {
    if (valid.value) emit('enter');
}
// "Set master password": a dialog that lives on top of the page must close itself before we leave (`setup`).
function goSetup() {
    emit('setup');
    router.visit('/profile#master');
}

onMounted(async () => {
    try {
        const res = await fetch('/users/master-pin/status', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const body = await res.json().catch(() => ({}));
        status.value = res.ok && body.allowed === false ? 'notallowed' : (res.ok && body.has_pin === false ? 'nopin' : 'idle');
    } catch {
        status.value = 'idle'; // the real action still checks the PIN
    }
    if (status.value === 'idle' && props.autofocus) nextTick(() => el.value?.focus());
    if (status.value === 'idle' && props.modelValue.length === 4) check(props.modelValue);
});
onBeforeUnmount(() => {
    stop();
    seq++;
});
defineExpose({ focus: () => el.value?.focus() });
</script>

<template>
    <div class="pin-field">
        <label :for="id" class="pin-field-label"><i class="bi bi-shield-lock"></i> {{ label }}</label>

        <!-- No master password yet: tell the user and send them to set one -->
        <div v-if="status === 'notallowed'" class="pin-field-nopin">
            <i class="bi bi-lock-fill"></i>
            <span>The master password is not enabled for your account. Ask a super admin to allow it.</span>
        </div>

        <div v-else-if="status === 'nopin'" class="pin-field-nopin">
            <i class="bi bi-exclamation-triangle-fill"></i>
            <span>You have not set a master password yet.</span>
            <button type="button" class="btn btn-sm btn-primary" @click="goSetup">Set master password</button>
        </div>

        <template v-else>
            <!-- Four cells show how many digits are typed and which one is next. One invisible input on top does the
                 typing, pasting and deleting, so it behaves like a normal field. -->
            <div :class="['pin-cells', { 'is-valid': status === 'valid', 'is-invalid': status === 'invalid' || locked, 'is-off': disabled || locked || status === 'loading' }]" @click="el?.focus()">
                <span v-for="i in 4" :key="i" :class="['pin-cell', { filled: modelValue.length >= i, active: focused && modelValue.length === i - 1 }]">
                    <span v-if="modelValue.length >= i" class="pin-dot"></span>
                </span>
                <input
                    :id="id"
                    ref="el"
                    :value="modelValue"
                    type="password"
                    inputmode="numeric"
                    maxlength="4"
                    :name="id"
                    autocomplete="new-password"
                    data-lpignore="true"
                    data-1p-ignore
                    data-form-type="other"
                    aria-label="Master password, 4 digits"
                    :readonly="!armed"
                    :disabled="disabled || locked || status === 'loading'"
                    aria-describedby="pin-field-msg"
                    @focus="armed = true; focused = true"
                    @blur="focused = false"
                    @input="onInput"
                    @keydown.enter.prevent="onEnter"
                />
            </div>
            <p id="pin-field-msg" class="pin-field-note" role="status" aria-live="polite">
                <span v-if="locked" class="text-danger"><i class="bi bi-lock-fill"></i> Too many wrong master passwords. Try again in {{ lockLeft }}s.</span>
                <span v-else-if="status === 'checking'" class="text-muted"><span class="spinner-border spinner-border-sm"></span> Checking…</span>
                <span v-else-if="status === 'valid'" class="text-success"><i class="bi bi-check-circle-fill"></i> Master password is correct</span>
                <span v-else-if="message" class="text-danger"><i class="bi bi-x-circle-fill"></i> {{ message }}</span>
                <span v-else-if="focused" class="text-muted">Type your 4 digit master password</span>
                <span v-else class="text-muted"><i class="bi bi-cursor-text"></i> Click the boxes and type your 4 digit master password</span>
            </p>
        </template>
    </div>
</template>
