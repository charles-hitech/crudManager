<script setup>
import { computed } from 'vue';
import SearchSelect from '@/Components/SearchSelect.vue';

// One rule set as editable lines: { logic: 'AND' | 'OR', rules: [{ column, op, value }] }. Edits `modelValue` in place.
// Used for the custom count cards (the Conditions tab has its own, richer editor).
const props = defineProps({
    modelValue: { type: Object, required: true },
    columns: { type: Array, required: true }, // config.columns [{ name, label, field_type, options }]
    status: { type: Object, default: null }, // config.status, so a status value is picked from a list
});

const OPS = [
    ['=', 'is'], ['!=', 'is not'], ['>', 'is greater than'], ['<', 'is less than'], ['in', 'is one of'], ['not_in', 'is none of'],
    ['like', 'contains'], ['null', 'is empty'], ['not_null', 'has a value'],
];
const noValue = (op) => op === 'null' || op === 'not_null';
const listOp = (op) => op === 'in' || op === 'not_in';
const byName = computed(() => Object.fromEntries(props.columns.map((c) => [c.name, c])));
const colOpts = computed(() => props.columns.map((c) => ({ value: c.name, label: c.label === c.name ? c.name : `${c.label}  (${c.name})` })));

function choices(colName) {
    if (props.status?.column === colName && props.status.values?.length) return props.status.values.map((v) => ({ value: String(v.value), label: v.label || v.value }));
    const c = byName.value[colName];
    if (c?.field_type === 'select' && c.options?.length) return c.options.map((o) => ({ value: o.value, label: o.label }));
    if (c?.field_type === 'switch') return [{ value: '1', label: 'Yes' }, { value: '0', label: 'No' }];
    return null;
}
const inputType = (colName) => ({ number: 'number', date: 'date', datetime: 'date' })[byName.value[colName]?.field_type] ?? 'text';
const bad = (r) => !noValue(r.op) && String(r.value ?? '').trim() === '';
const blankRule = () => ({ column: props.columns[0]?.name ?? '', op: '=', value: '' });
function setColumn(r, col) { r.column = col; r.value = ''; }
function setOp(r, op) { r.op = op; if (noValue(op)) r.value = ''; }
</script>

<template>
    <div class="rl">
        <div v-for="(r, j) in modelValue.rules" :key="j" class="rl-line">
            <span class="rl-word">{{ j === 0 ? 'when' : (modelValue.logic === 'OR' ? 'or' : 'and') }}</span>
            <div class="rl-col"><SearchSelect small :model-value="r.column" :options="colOpts" @update:model-value="setColumn(r, $event)" /></div>
            <div class="rl-op"><select class="form-select form-select-sm" :value="r.op" @change="setOp(r, $event.target.value)"><option v-for="o in OPS" :key="o[0]" :value="o[0]">{{ o[1] }}</option></select></div>
            <div v-if="!noValue(r.op)" class="rl-val">
                <select v-if="choices(r.column) && !listOp(r.op) && r.op !== 'like'" v-model="r.value" class="form-select form-select-sm" :class="{ 'is-invalid': bad(r) }">
                    <option value="">Pick a value…</option>
                    <option v-for="o in choices(r.column)" :key="o.value" :value="o.value">{{ o.label }}</option>
                </select>
                <input v-else v-model="r.value" autocomplete="off" :type="listOp(r.op) || r.op === 'like' ? 'text' : inputType(r.column)" class="form-control form-control-sm" :class="{ 'is-invalid': bad(r) }" :placeholder="listOp(r.op) ? 'a, b, c' : 'value'">
            </div>
            <button type="button" class="rl-x" :disabled="modelValue.rules.length < 2" title="Remove this line" aria-label="Remove this line" @click="modelValue.rules.splice(j, 1)"><i class="bi bi-x"></i></button>
        </div>
        <div class="rl-foot">
            <button type="button" class="rl-link" :disabled="modelValue.rules.length >= 10" @click="modelValue.rules.push(blankRule())"><i class="bi bi-plus-lg"></i> Add another line</button>
            <label v-if="modelValue.rules.length > 1" class="rl-logic">
                Match
                <select v-model="modelValue.logic" class="form-select form-select-sm"><option value="AND">all of these lines</option><option value="OR">any one of these lines</option></select>
            </label>
        </div>
    </div>
</template>

<style scoped>
.rl-line, .rl-foot { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
.rl-line { margin-bottom: 8px; }
.rl-word { min-width: 38px; font-size: .72rem; font-weight: 700; color: var(--text-muted); text-transform: uppercase; }
.rl-col { flex: 1 1 190px; min-width: 160px; }
.rl-op { flex: 0 0 150px; }
.rl-val { flex: 1 1 150px; min-width: 120px; }
.rl-foot { justify-content: space-between; }
.rl-logic { display: inline-flex; align-items: center; gap: 6px; margin: 0; font-size: .8rem; color: var(--text-muted); }
.rl-link { display: inline-flex; align-items: center; gap: 6px; padding: 0; border: 0; background: none; color: var(--accent); font-size: .84rem; font-weight: 600; }
.rl-link:disabled { opacity: .5; }
.rl-x { display: inline-flex; align-items: center; justify-content: center; width: 28px; height: 28px; border: 0; border-radius: 50%; background: rgba(100, 116, 139, .14); color: var(--text-muted); }
.rl-x:hover:not(:disabled) { color: #dc2626; border-color: #dc2626; }
.rl-x:disabled { opacity: .4; }
@media (max-width: 640px) { .rl-col, .rl-op, .rl-val { flex: 1 1 100%; min-width: 0; } }
</style>
