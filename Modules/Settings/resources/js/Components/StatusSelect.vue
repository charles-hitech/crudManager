<script setup>
// The status column of a list row as a coloured pill that opens a small menu (dot + name, tick on the current one).
// Emits `change` with the picked value; the parent asks "Are you sure?" and saves. Nothing changes here by itself.
import { computed, nextTick, onBeforeUnmount, ref } from 'vue';

const props = defineProps({
    modelValue: { type: [String, Number], default: '' },
    options: { type: Array, required: true }, // [{ value, label, color }]
    disabled: Boolean,
    title: { type: String, default: 'Change status' },
});
const emit = defineEmits(['change']);

const RGB = { primary: '37,99,235', secondary: '100,116,139', success: '16,185,129', danger: '239,68,68', warning: '217,119,6', info: '14,165,233', dark: '51,65,85' };
const rgb = (c) => RGB[c] ?? RGB.secondary;
const current = computed(() => props.options.find((o) => String(o.value) === String(props.modelValue)));
const open = ref(false);
const btn = ref(null);
const pos = ref({ top: 0, left: 0, minWidth: 0 });

async function toggle() {
    if (props.disabled) return;
    if (open.value) return close();
    const r = btn.value.getBoundingClientRect();
    const below = window.innerHeight - r.bottom > 220;
    pos.value = { left: Math.min(r.left, window.innerWidth - 200), minWidth: Math.max(r.width, 160), ...(below ? { top: r.bottom + 6 } : { bottom: window.innerHeight - r.top + 6 }) };
    open.value = true;
    await nextTick();
    document.addEventListener('mousedown', onDoc, true);
    document.addEventListener('keydown', onKey, true);
    window.addEventListener('scroll', close, true);
    window.addEventListener('resize', close);
}
function close() {
    open.value = false;
    document.removeEventListener('mousedown', onDoc, true);
    document.removeEventListener('keydown', onKey, true);
    window.removeEventListener('scroll', close, true);
    window.removeEventListener('resize', close);
}
const onDoc = (e) => { if (!e.target.closest?.('.ss-menu') && !btn.value?.contains(e.target)) close(); };
const onKey = (e) => { if (e.key === 'Escape') { e.stopPropagation(); close(); } };
function pick(o) {
    close();
    if (String(o.value) !== String(props.modelValue)) emit('change', String(o.value));
}
onBeforeUnmount(close);
</script>

<template>
    <button ref="btn" type="button" class="ss-pill" :style="{ '--c': rgb(current?.color) }" :disabled="disabled" :title="title" aria-haspopup="listbox" :aria-expanded="open" @click="toggle">
        <span class="ss-dot"></span>
        <span class="ss-name">{{ current?.label || current?.value || modelValue || '—' }}</span>
        <i :class="['bi', open ? 'bi-chevron-up' : 'bi-chevron-down']"></i>
    </button>
    <Teleport to="body">
        <ul v-if="open" class="ss-menu" role="listbox" :style="{ top: pos.top != null ? pos.top + 'px' : 'auto', bottom: pos.bottom != null ? pos.bottom + 'px' : 'auto', left: pos.left + 'px', minWidth: pos.minWidth + 'px' }">
            <li class="ss-head">Change status to</li>
            <li v-for="o in options" :key="o.value" role="option" :aria-selected="String(o.value) === String(modelValue)" :class="['ss-opt', { on: String(o.value) === String(modelValue) }]" :style="{ '--c': rgb(o.color) }" @mousedown.prevent="pick(o)">
                <span class="ss-dot"></span><span class="ss-name">{{ o.label || o.value }}</span>
                <i v-if="String(o.value) === String(modelValue)" class="bi bi-check-lg ss-tick"></i>
            </li>
        </ul>
    </Teleport>
</template>

<style>
.ss-pill { --c: 100, 116, 139; display: inline-flex; align-items: center; gap: 7px; height: 30px; padding: 0 10px 0 11px; border: 1px solid rgba(var(--c), .35); border-radius: 999px; background: rgba(var(--c), .12); color: rgb(var(--c)); font-size: .78rem; font-weight: 700; cursor: pointer; transition: box-shadow .15s, border-color .15s; }
.ss-pill:hover:not(:disabled) { border-color: rgb(var(--c)); }
.ss-pill:focus-visible, .ss-pill[aria-expanded="true"] { outline: 0; border-color: rgb(var(--c)); box-shadow: 0 0 0 4px rgba(var(--c), .18); }
.ss-pill:disabled { opacity: .6; cursor: default; }
.ss-pill .bi { font-size: .66rem; opacity: .8; }
.ss-dot { flex: none; width: 8px; height: 8px; border-radius: 50%; background: rgb(var(--c)); }
.ss-name { white-space: nowrap; }
.ss-menu { position: fixed; z-index: 2000; margin: 0; padding: 6px; list-style: none; border: 1px solid var(--card-border); border-radius: 12px; background: var(--card-bg); box-shadow: 0 14px 34px rgba(15, 23, 42, .22); }
.ss-head { padding: 4px 10px 6px; font-size: .66rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--text-muted); }
.ss-opt { --c: 100, 116, 139; display: flex; align-items: center; gap: 9px; padding: 8px 10px; border-radius: 8px; font-size: .84rem; font-weight: 600; color: var(--text-main); cursor: pointer; }
.ss-opt:hover { background: rgba(var(--c), .10); }
.ss-opt.on { background: rgba(var(--c), .14); color: rgb(var(--c)); }
.ss-tick { margin-left: auto; font-size: .9rem; }
</style>
