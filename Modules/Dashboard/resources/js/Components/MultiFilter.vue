<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

// A filter dropdown that takes several values: tick as many as you like. `modelValue` is the list of picked values.
const props = defineProps({
    label: { type: String, required: true },
    options: { type: Array, required: true }, // [{ value, label }]
    modelValue: { type: Array, default: () => [] },
});
const emit = defineEmits(['update:modelValue']);

const open = ref(false);
const root = ref(null);
const picked = computed(() => props.modelValue.map(String));
const names = computed(() => props.options.filter((o) => picked.value.includes(String(o.value))).map((o) => o.label));
const summary = computed(() => (names.value.length === 0 ? 'All' : names.value.length <= 2 ? names.value.join(', ') : `${names.value.length} selected`));

function toggle(v) {
    const s = String(v);
    emit('update:modelValue', picked.value.includes(s) ? picked.value.filter((x) => x !== s) : [...picked.value, s]);
}
const onDoc = (e) => { if (root.value && !root.value.contains(e.target)) open.value = false; };
onMounted(() => document.addEventListener('mousedown', onDoc));
onBeforeUnmount(() => document.removeEventListener('mousedown', onDoc));
</script>

<template>
    <div ref="root" class="mf">
        <button type="button" :class="['mf-btn', { on: picked.length }]" @click="open = !open">
            <span class="mf-l">{{ label }}</span><span class="mf-v">{{ summary }}</span><i :class="['bi', open ? 'bi-chevron-up' : 'bi-chevron-down']"></i>
        </button>
        <div v-if="open" class="mf-pop">
            <div class="mf-head"><span>{{ label }}</span><button v-if="picked.length" type="button" class="mf-clear" @click="emit('update:modelValue', [])">Clear</button></div>
            <div class="mf-list">
                <label v-for="o in options" :key="o.value" class="mf-o"><input type="checkbox" :checked="picked.includes(String(o.value))" @change="toggle(o.value)"> <span>{{ o.label }}</span></label>
                <div v-if="!options.length" class="text-muted small p-2">No values yet.</div>
            </div>
        </div>
    </div>
</template>

<style scoped>
.mf { position: relative; }
.mf-btn { display: inline-flex; align-items: center; gap: 8px; height: 34px; padding: 0 12px; border: 1px solid var(--card-border); border-radius: 10px; background: var(--card-bg); color: var(--text-main); font-size: .85rem; }
.mf-btn.on { border-color: var(--accent); background: rgba(var(--accent-rgb), .08); }
.mf-l { color: var(--text-muted); }
.mf-v { font-weight: 600; max-width: 160px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.mf-pop { position: absolute; z-index: 30; top: calc(100% + 4px); left: 0; min-width: 220px; max-width: 320px; border: 1px solid var(--card-border); border-radius: 12px; background: var(--card-bg); box-shadow: 0 8px 24px rgba(15, 23, 42, .18); }
.mf-head { display: flex; justify-content: space-between; align-items: center; padding: 8px 12px; border-bottom: 1px solid var(--card-border); font-size: .75rem; font-weight: 700; text-transform: uppercase; color: var(--text-muted); }
.mf-clear { border: 0; background: none; color: var(--accent); font-size: .78rem; font-weight: 600; text-transform: none; }
.mf-list { max-height: 240px; overflow-y: auto; padding: 4px; }
.mf-o { display: flex; align-items: center; gap: 8px; margin: 0; padding: 6px 10px; border-radius: 8px; font-size: .86rem; cursor: pointer; }
.mf-o:hover { background: rgba(100, 116, 139, .1); }
.mf-o input { accent-color: var(--accent); }
</style>
