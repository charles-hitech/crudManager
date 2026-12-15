<script setup>
// Show/hide columns of a list table. The choice is remembered per table in localStorage.
//
// Usage:
//   <table data-coltoggle="orders"> ... </table>
//   <ColumnToggle id="orders" :columns="['ERPLY ID', 'Order #', ...]" />
//
// `columns` lists every <th> in DOM order (1st entry = 1st column). Use
// { label, locked: true } for a column that must always stay visible (e.g. a checkbox column).
// Hiding is done with a generated stylesheet keyed on the table's data-coltoggle attribute, so it
// survives re-renders, pagination and sorting. Cells with a colspan (empty-state rows) are never hidden.
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';

const props = defineProps({
    id: { type: String, required: true },
    columns: { type: Array, required: true },
});

const KEY = 'erply-cols-' + props.id;
const cols = computed(() => props.columns.map((c, i) => (typeof c === 'string' ? { label: c } : c)).map((c, i) => ({ ...c, index: i + 1 })));
const toggleable = computed(() => cols.value.filter((c) => !c.locked && c.label));

const hidden = ref([]);
try {
    const saved = JSON.parse(localStorage.getItem(KEY) ?? '[]');
    if (Array.isArray(saved)) hidden.value = saved.filter((n) => Number.isInteger(n));
} catch {
    /* storage unavailable */
}

const open = ref(false);
const visibleCount = computed(() => toggleable.value.filter((c) => !hidden.value.includes(c.index)).length);
const isShown = (c) => !hidden.value.includes(c.index);

function toggle(c) {
    // Never allow hiding the last toggleable column.
    if (isShown(c) && visibleCount.value <= 1) return;
    hidden.value = isShown(c) ? [...hidden.value, c.index] : hidden.value.filter((n) => n !== c.index);
}
const showAll = () => (hidden.value = []);

let styleEl = null;
function render() {
    if (!styleEl) {
        styleEl = document.createElement('style');
        styleEl.setAttribute('data-coltoggle-style', props.id);
        document.head.appendChild(styleEl);
    }
    const base = `table[data-coltoggle="${props.id}"]`;
    const rules = hidden.value.map(
        (n) => `${base} tr > :is(th, td):nth-child(${n}):not([colspan]), ${base} colgroup > col:nth-child(${n}) { display: none !important; }`,
    );
    // Freed-up space goes to the remaining columns: the table keeps spanning its container, so a
    // fixed layout shares the extra width between them (columns stay drag-resizable).
    if (rules.length) rules.push(`${base} { width: 100% !important; }`);
    styleEl.textContent = rules.join('\n');
}
watch(hidden, (v) => {
    render();
    try {
        localStorage.setItem(KEY, JSON.stringify(v));
    } catch {
        /* storage unavailable */
    }
});

const close = () => (open.value = false);
onMounted(() => {
    render();
    document.addEventListener('click', close);
});
onBeforeUnmount(() => {
    document.removeEventListener('click', close);
    styleEl?.remove();
    styleEl = null;
});
</script>

<template>
    <div class="col-toggle position-relative d-inline-block" @click.stop>
        <button type="button" class="btn btn-reload btn-sm" :aria-expanded="open" title="Show or hide columns" @click="open = !open">
            <i class="bi bi-layout-three-columns"></i> Columns
            <span v-if="hidden.length" class="badge rounded-pill bg-secondary ms-1">{{ visibleCount }}/{{ toggleable.length }}</span>
        </button>
        <div v-if="open" class="col-toggle-panel">
            <div class="d-flex justify-content-between align-items-center mb-1">
                <strong class="small text-uppercase text-muted">Columns</strong>
                <button type="button" class="btn btn-link btn-sm p-0" :disabled="!hidden.length" @click="showAll">Show all</button>
            </div>
            <label v-for="c in toggleable" :key="c.index" class="col-toggle-item">
                <input type="checkbox" class="form-check-input m-0" :checked="isShown(c)" :disabled="isShown(c) && visibleCount <= 1" @change="toggle(c)" />
                <span>{{ c.label }}</span>
            </label>
        </div>
    </div>
</template>

<style scoped>
.col-toggle-panel {
    position: absolute;
    right: 0;
    top: calc(100% + 6px);
    z-index: 1060;
    min-width: 200px;
    max-width: calc(100vw - 32px);
    max-height: 60vh;
    overflow-y: auto;
    padding: 0.6rem 0.7rem;
    background: var(--card-bg, #fff);
    border: 1px solid var(--card-border-strong, #cbd5e1);
    border-radius: 12px;
    box-shadow: 0 12px 32px rgba(15, 23, 42, 0.16);
}
.col-toggle-item {
    display: flex;
    align-items: center;
    gap: 0.6rem;
    padding: 0.3rem 0.2rem;
    font-size: 0.86rem;
    cursor: pointer;
    border-radius: 6px;
}
.col-toggle-item:hover {
    background: var(--main-bg, rgba(127, 127, 127, 0.1));
}
@media (max-width: 575.98px) {
    .col-toggle-panel {
        right: auto;
        left: 0;
    }
}
</style>
