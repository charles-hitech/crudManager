<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

// Choose roles from a dropdown (search + grouped by company, because Admin / User exist once per company). v-model = [slug].
const props = defineProps({
    modelValue: { type: Array, default: () => [] },
    roles: { type: Array, default: () => [] }, // [{ slug, name, company }]
    disabled: Boolean,
});
const emit = defineEmits(['update:modelValue']);

const open = ref(false);
const q = ref('');
const box = ref(null);
const label = (r) => `${r.name} · ${r.company}`;
const groups = computed(() => {
    const s = q.value.trim().toLowerCase();
    const map = new Map();
    for (const r of props.roles) {
        if (s && !label(r).toLowerCase().includes(s)) continue;
        if (!map.has(r.company)) map.set(r.company, []);
        map.get(r.company).push(r);
    }
    return [...map.entries()].map(([company, items]) => ({ company, items }));
});
const chosen = computed(() => props.roles.filter((r) => props.modelValue.includes(r.slug)));
function toggle(slug) {
    emit('update:modelValue', props.modelValue.includes(slug) ? props.modelValue.filter((s) => s !== slug) : [...props.modelValue, slug]);
}
const outside = (e) => { if (open.value && box.value && !box.value.contains(e.target)) open.value = false; };
onMounted(() => document.addEventListener('mousedown', outside));
onBeforeUnmount(() => document.removeEventListener('mousedown', outside));
</script>

<template>
    <div ref="box" class="rd">
        <button type="button" class="rd-select" :disabled="disabled" :aria-expanded="open" @click="open = !open">
            <i class="bi bi-people me-2 text-muted"></i>
            <span :class="{ 'text-muted': !chosen.length }">{{ chosen.length ? chosen.length + ' role' + (chosen.length > 1 ? 's' : '') + ' selected' : 'Choose roles…' }}</span>
            <i :class="['bi ms-auto', open ? 'bi-chevron-up' : 'bi-chevron-down']"></i>
        </button>
        <div v-if="open" class="rd-panel">
            <input v-model="q" type="search" class="form-control form-control-sm mb-2" placeholder="Search roles or companies" autofocus />
            <div class="rd-scroll">
                <div v-if="!groups.length" class="small text-muted p-2">No role matches.</div>
                <div v-for="g in groups" :key="g.company" class="mb-1">
                    <div class="rd-group">{{ g.company }}</div>
                    <label v-for="r in g.items" :key="r.slug" class="rd-check"><input type="checkbox" :checked="modelValue.includes(r.slug)" @change="toggle(r.slug)" /><span>{{ r.name }}</span></label>
                </div>
            </div>
        </div>
        <div v-if="chosen.length" class="rd-chips">
            <span v-for="r in chosen" :key="r.slug" class="rd-chip">{{ label(r) }}<button v-if="!disabled" type="button" :aria-label="'Remove ' + r.name" @click="toggle(r.slug)">&times;</button></span>
        </div>
    </div>
</template>

<style scoped>
.rd { position: relative; }
.rd-select { display: flex; align-items: center; width: 100%; padding: 7px 12px; border: 1px solid var(--card-border, rgba(128, 128, 128, .3)); border-radius: 999px; background: var(--card-bg, #fff); color: inherit; font-size: .86rem; text-align: left; }
.rd-panel { position: absolute; z-index: 30; left: 0; right: 0; top: 42px; padding: 8px; border: 1px solid var(--card-border, rgba(128, 128, 128, .3)); border-radius: 12px; background: var(--card-bg, #fff); box-shadow: 0 12px 30px rgba(15, 23, 42, .18); }
.rd-scroll { max-height: 240px; overflow: auto; }
.rd-group { font-size: .7rem; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; color: var(--text-muted, #64748b); padding: 4px 6px; }
.rd-check { display: flex; align-items: center; gap: 8px; padding: 5px 8px; border-radius: 8px; font-size: .86rem; cursor: pointer; }
.rd-check:hover { background: rgba(var(--accent-rgb, 5, 150, 105), .08); }
.rd-chips { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 8px; }
.rd-chip { display: inline-flex; align-items: center; gap: 6px; padding: 3px 6px 3px 12px; border-radius: 999px; background: rgba(var(--accent-rgb, 5, 150, 105), .14); border: 1px solid rgb(var(--accent-rgb, 5, 150, 105)); font-size: .8rem; font-weight: 600; }
.rd-chip button { border: 0; background: transparent; color: inherit; font-size: 1rem; line-height: 1; padding: 0 5px; opacity: .7; }
.rd-chip button:hover { opacity: 1; }
</style>
