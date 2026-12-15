<script setup>
// Presentational confirm dialog. Created on demand by confirmDialog() (composables/useConfirm.js),
// which mounts it into <body> and resolves a promise from the `close` event (true = confirmed).
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import PinField from '@/Components/PinField.vue';

const props = defineProps({
    title: { type: String, default: 'Are you sure?' },
    message: { type: String, default: '' },
    confirmText: { type: String, default: 'OK' },
    cancelText: { type: String, default: 'Cancel' },
    tone: { type: String, default: 'primary' }, // primary | danger | warning
    icon: { type: String, default: '' },
    // Optional free-text field (promptDialog): shown when inputLabel is set, its text is sent with `close`.
    inputLabel: { type: String, default: '' },
    inputPlaceholder: { type: String, default: '' },
    inputMax: { type: Number, default: 200 },
    inputSuggestions: { type: Array, default: () => [] }, // quick-pick chips that fill the field
    // 'pin' swaps the textarea for the master password box (pinDialog / PinField, exactly 4 digits). `error` is the
    // server's message under it; one that says "Try again in N seconds" locks the box with a live countdown.
    inputKind: { type: String, default: 'text' },
    error: { type: String, default: '' },
    // Optional tick box under the message (confirmWithOption): its state is sent as the third value of `close`.
    checkboxLabel: { type: String, default: '' },
    checkboxHint: { type: String, default: '' },
    checkboxDefault: { type: Boolean, default: false }, // starts ticked
});
const emit = defineEmits(['close']);

const okBtn = ref(null);
const inputEl = ref(null);
const text = ref('');
const checked = ref(props.checkboxDefault);

const pinValid = ref(false); // the PIN box has checked the typed master password and it is correct
const isPin = computed(() => props.inputKind === 'pin');
const canConfirm = computed(() => !isPin.value || pinValid.value);
const confirm = () => {
    if (!canConfirm.value) return;
    emit('close', true, text.value.trim(), checked.value);
};
const iconClass = computed(() => props.icon || { danger: 'bi-trash3', warning: 'bi-exclamation-triangle', primary: 'bi-question-circle' }[props.tone] || 'bi-question-circle');
const btnClass = computed(() => ({ danger: 'btn-danger', warning: 'btn-warning', primary: 'btn-primary' })[props.tone] || 'btn-primary');

const onEsc = (e) => { if (e.key === 'Escape') emit('close', false); };
onMounted(async () => {
    document.body.classList.add('modal-open');
    document.addEventListener('keydown', onEsc);
    await nextTick();
    (inputEl.value ?? okBtn.value)?.focus();
});
onBeforeUnmount(() => {
    document.body.classList.remove('modal-open');
    document.removeEventListener('keydown', onEsc);
});
</script>

<template>
    <div class="confirm-root">
        <div class="modal fade show d-block confirm-modal" tabindex="-1" role="alertdialog" aria-modal="true" aria-labelledby="confirmTitle">
            <div :class="['modal-dialog', 'modal-dialog-centered', 'confirm-dialog', { 'confirm-dialog-wide': inputLabel && !isPin }]">
                <div class="modal-content">
                    <button type="button" class="confirm-x" aria-label="Close" title="Close (Esc)" @click="emit('close', false)"><i class="bi bi-x-lg"></i></button>
                    <div class="modal-body confirm-body">
                        <span :class="['confirm-icon', 'tone-' + tone]"><i :class="['bi', iconClass]"></i></span>
                        <div class="confirm-text">
                            <h5 id="confirmTitle" class="mb-1">{{ title }}</h5>
                            <p class="mb-0 text-muted" style="white-space: pre-line">{{ message }}</p>
                        </div>
                    </div>
                    <div v-if="checkboxLabel" class="confirm-input">
                        <label class="d-flex align-items-start gap-2" style="cursor: pointer">
                            <input v-model="checked" type="checkbox" class="form-check-input mt-1" />
                            <span>
                                <span class="fw-semibold">{{ checkboxLabel }}</span>
                                <span v-if="checkboxHint" class="d-block small text-muted">{{ checkboxHint }}</span>
                            </span>
                        </label>
                    </div>
                    <!-- Master password: the same PinField as inside the page modals (exactly 4 digits, attempts left, lock countdown) -->
                    <div v-if="isPin" class="confirm-input confirm-input-pin">
                        <PinField v-model="text" :error="error" autofocus @enter="confirm" @valid="pinValid = $event" @setup="emit('close', false)" />
                    </div>
                    <div v-else-if="inputLabel" class="confirm-input">
                        <label for="confirmInput" class="confirm-input-label"><i class="bi bi-chat-left-text"></i> {{ inputLabel }}</label>
                        <div v-if="inputSuggestions.length" class="confirm-chips">
                            <button v-for="s in inputSuggestions" :key="s" type="button" :class="['confirm-chip', { active: text === s }]" @click="text = text === s ? '' : s; inputEl?.focus()">{{ s }}</button>
                        </div>
                        <div class="confirm-input-box">
                            <textarea id="confirmInput" ref="inputEl" v-model="text" rows="2" :maxlength="inputMax" :placeholder="inputPlaceholder" @keydown.ctrl.enter.prevent="confirm"></textarea>
                            <span class="confirm-input-count">{{ text.length }} / {{ inputMax }}</span>
                        </div>
                    </div>
                    <div class="modal-footer confirm-footer">
                        <button type="button" class="btn btn-reload" @click="emit('close', false)">{{ cancelText }}</button>
                        <button ref="okBtn" type="button" :class="['btn', btnClass]" :disabled="!canConfirm" @click="confirm">{{ confirmText }}</button>
                    </div>
                </div>
            </div>
        </div>
        <div class="modal-backdrop fade show confirm-backdrop"></div>
    </div>
</template>

<style>
.confirm-modal { z-index: 2000; }
.confirm-backdrop { z-index: 1990; }
.confirm-dialog { max-width: 440px; }
.confirm-dialog-wide { max-width: 620px; } /* dialogs with a text field get more room */
.confirm-dialog-wide .confirm-body { padding: 26px 28px 10px; gap: 16px; }
.confirm-dialog-wide .confirm-text h5 { font-size: 1.25rem; }
.confirm-dialog-wide .confirm-input { padding: 8px 28px 0 88px; }
.confirm-dialog-wide .confirm-input-box textarea { min-height: 96px; padding: 12px 14px 26px; font-size: .95rem; }
.confirm-dialog-wide .confirm-footer { padding: 14px 28px 24px; }
.confirm-body { display: flex; gap: 14px; align-items: flex-start; padding: 22px 54px 8px 22px; } /* right room so the title never runs under the close button */
.confirm-dialog-wide .confirm-body { padding-right: 56px; }
/* Close button: a real round 32px tap target inside the corner (the bare Bootstrap X was tiny and sat on the edge) */
.confirm-x { position: absolute; top: 12px; right: 12px; z-index: 3; width: 32px; height: 32px; display: inline-flex; align-items: center; justify-content: center; padding: 0; border: 0; border-radius: 50%; background: rgba(128, 128, 128, .12); color: var(--text-muted, #64748b); font-size: .85rem; line-height: 1; cursor: pointer; transition: background .15s, color .15s; }
.confirm-x:hover { background: rgba(128, 128, 128, .24); color: var(--text-main, #0f172a); }
.confirm-x:focus-visible { outline: 2px solid rgb(var(--accent-rgb, 37, 99, 235)); outline-offset: 2px; }
.confirm-icon { flex: 0 0 44px; width: 44px; height: 44px; border-radius: 12px; display: inline-flex; align-items: center; justify-content: center; font-size: 1.25rem; }
.confirm-icon.tone-primary { background: rgba(var(--accent-rgb), .12); color: var(--accent); }
.confirm-icon.tone-danger { background: rgba(239, 68, 68, .13); color: #dc2626; }
.confirm-icon.tone-warning { background: rgba(245, 158, 11, .16); color: #d97706; }
.confirm-text h5 { font-weight: 700; }
.confirm-text p { font-size: .9rem; line-height: 1.45; }
.confirm-input { padding: 6px 22px 0 80px; } /* lines up with the text next to the icon */
.confirm-input-label { display: block; margin-bottom: 8px; font-size: .75rem; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; color: var(--bs-secondary-color, #6b7280); }
.confirm-input-label i { margin-right: 4px; }
.confirm-chips { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 8px; }
.confirm-chip { border: 1px solid var(--bs-border-color, #dee2e6); background: transparent; color: inherit; border-radius: 999px; padding: 2px 10px; font-size: .78rem; line-height: 1.6; cursor: pointer; transition: background .12s, border-color .12s; }
.confirm-chip:hover { background: rgba(var(--accent-rgb), .08); border-color: var(--accent); }
.confirm-chip.active { background: rgba(var(--accent-rgb), .14); border-color: var(--accent); color: var(--accent); font-weight: 600; }
.confirm-input-box { position: relative; border: 1px solid var(--bs-border-color, #dee2e6); border-radius: var(--radius-input, 12px); background: var(--bs-tertiary-bg, #f8f9fa); transition: border-color .12s, box-shadow .12s; }
.confirm-input-box:focus-within { border-color: var(--accent); box-shadow: 0 0 0 3px rgba(var(--accent-rgb), .15); background: var(--bs-body-bg, #fff); }
.confirm-input-box textarea { display: block; width: 100%; border: 0; outline: 0; background: transparent; resize: none; padding: 10px 12px 22px; font-size: .9rem; color: inherit; border-radius: var(--radius-input, 12px); }
.confirm-input-count { position: absolute; right: 10px; bottom: 5px; font-size: .7rem; color: var(--bs-secondary-color, #9ca3af); pointer-events: none; }
@media (max-width: 480px) { .confirm-input { padding-left: 22px; } }
.confirm-footer { border-top: 0; padding: 12px 22px 20px; gap: 8px; }
</style>
