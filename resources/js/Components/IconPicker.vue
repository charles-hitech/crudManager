<script setup>
// Bootstrap Icons picker: live preview, free typing, and a searchable grid loaded on demand.
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';

const props = defineProps({
    modelValue: { type: String, default: '' },
    invalid: Boolean,
});
const emit = defineEmits(['update:modelValue']);

const ICONS_URL = 'https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.json';
let cache = null; // shared across instances

const root = ref(null);
const searchEl = ref(null);
const open = ref(false);
const query = ref('');
const names = ref([]);
const loading = ref(false);

async function loadIcons() {
    if (cache) return (names.value = cache);
    loading.value = true;
    try {
        const res = await fetch(ICONS_URL);
        cache = Object.keys(await res.json()).sort();
        names.value = cache;
    } catch {
        names.value = []; // offline: free typing still works
    } finally {
        loading.value = false;
    }
}

// Icons load on demand: 96 at first, 96 more each time the grid is scrolled near its end (all ~2000 are reachable).
const STEP = 96;
const limit = ref(STEP);
const matches = computed(() => {
    const q = query.value.trim().toLowerCase();
    return q ? names.value.filter((n) => n.includes(q)) : names.value;
});
const results = computed(() => matches.value.slice(0, limit.value));
watch(query, () => { limit.value = STEP; });
function onScroll(e) {
    const el = e.target;
    if (el.scrollTop + el.clientHeight >= el.scrollHeight - 60 && limit.value < matches.value.length) limit.value += STEP;
}

async function toggle() {
    open.value = !open.value;
    if (open.value) {
        query.value = '';
        limit.value = STEP;
        await loadIcons();
        await nextTick();
        searchEl.value?.focus();
    }
}

function pick(name) {
    emit('update:modelValue', name);
    open.value = false;
}

function onDocClick(e) {
    if (root.value && !root.value.contains(e.target)) open.value = false;
}
onMounted(() => document.addEventListener('mousedown', onDocClick));
onBeforeUnmount(() => document.removeEventListener('mousedown', onDocClick));
</script>

<template>
    <div ref="root" class="position-relative" style="min-width: 190px;">
        <div class="input-group input-group-sm">
            <button type="button" class="btn btn-outline-secondary" style="width: 38px;" title="Choose icon" @click="toggle">
                <i :class="['bi', 'bi-' + (modelValue || 'question-circle')]"></i>
            </button>
            <input
                :value="modelValue"
                type="text"
                class="form-control"
                :class="{ 'is-invalid': invalid }"
                placeholder="icon-name"
                maxlength="60"
                autocapitalize="none"
                spellcheck="false"
                @input="emit('update:modelValue', $event.target.value.toLowerCase().trim())"
            />
        </div>

        <div v-if="open" class="border rounded shadow bg-body position-absolute mt-1 p-2" style="z-index: 1080; width: 340px; max-width: 92vw; right: 0;">
            <input ref="searchEl" v-model="query" type="search" class="form-control form-control-sm mb-2" placeholder="Search icons…" autocomplete="off" />
            <div v-if="loading" class="text-muted small p-2">Loading icons…</div>
            <div v-else-if="!results.length" class="text-muted small p-2">
                {{ names.length ? 'No icons found.' : 'Icon list unavailable — type the icon name manually.' }}
            </div>
            <div v-else class="d-grid gap-1" style="grid-template-columns: repeat(6, 1fr); max-height: 260px; overflow-y: auto; overflow-x: hidden;" @scroll.passive="onScroll">
                <button
                    v-for="n in results"
                    :key="n"
                    type="button"
                    class="btn btn-sm"
                    :class="n === modelValue ? 'btn-primary' : 'btn-outline-secondary border-0'"
                    :title="n"
                    @click="pick(n)"
                >
                    <i :class="['bi', 'bi-' + n]" style="font-size: 1.1rem;"></i>
                </button>
            </div>
            <div v-if="!loading && names.length" class="text-muted small mt-2">{{ results.length < matches.length ? `Showing ${results.length} of ${matches.length.toLocaleString()} icons: scroll for more or type to search.` : `${matches.length.toLocaleString()} icon${matches.length === 1 ? "" : "s"}.` }}</div>
        </div>
    </div>
</template>
