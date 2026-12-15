<script setup>
import { computed, ref } from 'vue';

// One filter control per filterable column of a data screen. The control follows the column type:
// select -> dropdown, switch -> Any / Yes / No, text -> contains, number & date -> from / to.
// `filters` is read only here; every change is sent up as set(name, value) ('' / empty range = clear).
const props = defineProps({
    columns: { type: Array, required: true }, // filterable config columns
    filters: { type: Object, required: true }, // { name: 'value' | { from, to } }
});
const emit = defineEmits(['set', 'clear', 'close']);

const SHOWN = 6; // controls visible before "+ N more filters"
const expanded = ref(false);

const isRange = (c) => c.field_type === 'number' || c.field_type === 'date' || c.field_type === 'datetime';
const isDate = (c) => c.field_type === 'date' || c.field_type === 'datetime';
// Single controls first, wide range controls after them (they take two grid cells).
const ordered = computed(() => [...props.columns.filter((c) => !isRange(c)), ...props.columns.filter(isRange)]);
const visible = computed(() => (expanded.value ? ordered.value : ordered.value.slice(0, SHOWN)));
const hidden = computed(() => ordered.value.length - visible.value.length);
const active = computed(() => Object.keys(props.filters).length);

const range = (name) => props.filters[name] ?? { from: '', to: '' };
const setRange = (name, side, v) => emit('set', name, { ...range(name), [side]: v });
</script>

<template>
    <section class="fp">
        <header class="fp-head">
            <span class="fp-title"><i class="bi bi-funnel"></i> Filters <b v-if="active" class="fp-count">{{ active }}</b></span>
            <span class="fp-actions">
                <button v-if="active" type="button" class="fp-clear" @click="emit('clear')"><i class="bi bi-arrow-counterclockwise"></i> Clear all</button>
                <button type="button" class="fp-close" title="Hide filters" @click="emit('close')"><i class="bi bi-x-lg"></i> Close</button>
            </span>
        </header>

        <div class="fp-grid">
            <div v-for="c in visible" :key="c.name" :class="['fp-f', { 'fp-wide': isRange(c) }]">
                <label class="fp-label">{{ c.label }}</label>

                <select v-if="c.field_type === 'select'" class="fp-input" :value="filters[c.name] ?? ''" @change="emit('set', c.name, $event.target.value)">
                    <option value="">Any</option>
                    <option v-for="o in c.options" :key="o.value" :value="o.value">{{ o.label }}</option>
                </select>

                <select v-else-if="c.field_type === 'switch'" class="fp-input" :value="filters[c.name] ?? ''" @change="emit('set', c.name, $event.target.value)">
                    <option value="">Any</option><option value="1">Yes</option><option value="0">No</option>
                </select>

                <div v-else-if="isRange(c)" class="fp-range">
                    <input autocomplete="off" :type="isDate(c) ? 'date' : 'number'" step="any" class="fp-input" :value="range(c.name).from" aria-label="from" @input="setRange(c.name, 'from', $event.target.value)">
                    <i class="bi bi-arrow-right"></i>
                    <input autocomplete="off" :type="isDate(c) ? 'date' : 'number'" step="any" class="fp-input" :value="range(c.name).to" aria-label="to" @input="setRange(c.name, 'to', $event.target.value)">
                </div>

                <input autocomplete="off" v-else type="search" class="fp-input" placeholder="contains…" :value="filters[c.name] ?? ''" @input="emit('set', c.name, $event.target.value)">
            </div>
        </div>

        <button v-if="ordered.length > SHOWN" type="button" class="fp-more" @click="expanded = !expanded">
            <i :class="['bi', expanded ? 'bi-chevron-up' : 'bi-chevron-down']"></i>
            {{ expanded ? 'Show fewer filters' : `+ ${hidden} more filter${hidden > 1 ? 's' : ''}` }}
        </button>
    </section>
</template>

<style scoped>
.fp { padding: 12px 16px 14px; margin-bottom: 12px; border: 1px solid var(--card-border); border-radius: var(--radius, 12px); background: var(--card-bg); box-shadow: var(--shadow-sm); }
.fp-head { display: flex; align-items: center; justify-content: space-between; gap: 10px; margin-bottom: 12px; padding-bottom: 10px; border-bottom: 1px solid var(--card-border); }
.fp-actions { display: inline-flex; align-items: center; gap: 8px; }
.fp-clear, .fp-close { display: inline-flex; align-items: center; gap: 6px; height: 30px; padding: 0 14px; border: 1px solid var(--card-border); border-radius: 999px; background: var(--card-bg); color: var(--text-main); font-size: .78rem; font-weight: 600; }
.fp-clear:hover, .fp-close:hover { border-color: var(--accent); color: var(--accent); }
.fp-close { color: var(--text-main); }
.fp-title { display: inline-flex; align-items: center; gap: 8px; font-weight: 700; font-size: .85rem; }
.fp-title i { color: var(--accent); }
.fp-count { padding: 0 8px; border-radius: 999px; font-size: .72rem; color: #fff; background: var(--accent); }
.fp-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(230px, 1fr)); gap: 12px 16px; }
.fp-f { min-width: 0; }
.fp-wide { grid-column: span 2; }
.fp-label { display: block; margin-bottom: 4px; font-size: .68rem; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.fp-input { width: 100%; min-width: 0; height: 36px; padding: 0 10px; border: 1px solid var(--card-border); border-radius: 10px; background: var(--card-bg); color: var(--text-main); font-size: .82rem; outline: 0; }
.fp-input:focus { border-color: var(--accent); box-shadow: 0 0 0 4px rgba(var(--accent-rgb, 37, 99, 235), .14); }
.fp-range { display: flex; align-items: center; gap: 8px; min-width: 0; }
.fp-range .fp-input { flex: 1 1 0; }
.fp-range i { flex: none; color: var(--text-muted); font-size: .8rem; }
.fp-more { margin-top: 10px; padding: 0; border: 0; background: none; color: var(--accent); font-size: .8rem; font-weight: 600; }
@media (max-width: 560px) {
    .fp-grid { grid-template-columns: minmax(0, 1fr); }
    .fp-wide { grid-column: span 1; }
}
</style>
