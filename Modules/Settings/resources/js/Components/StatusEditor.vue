<script setup>
import { computed, ref } from 'vue';
import { confirmDialog } from '@/composables/useConfirm.js';
import SearchSelect from '@/Components/SearchSelect.vue';
import { api, errorText } from './crudApi.js';
import StatusBadge from './StatusBadge.vue';

// Status tab: pick the column that holds a state, name / colour each value, and see how it will look.
// `config` is the widget config being edited (config.status is changed in place).
const props = defineProps({ config: { type: Object, required: true }, table: { type: String, required: true }, colors: { type: Array, required: true } });

const loading = ref(false);
const note = ref(null); // { type, text }

const GUESS = { pending: 'warning', new: 'info', processing: 'info', synced: 'success', success: 'success', done: 'success', active: 'success', failed: 'danger', error: 'danger', skipped: 'secondary', inactive: 'secondary' };
const guessColor = (v) => GUESS[String(v).toLowerCase()] ?? 'secondary';
const pretty = (v) => String(v).replace(/[_-]+/g, ' ').replace(/^\w/, (m) => m.toUpperCase());

const status = computed(() => props.config.status);
const colOpts = computed(() => [{ value: '', label: 'No status (skip this step)' }, ...props.config.columns.map((c) => ({ value: c.name, label: `${c.label}  (${c.name})` }))]);
const values = computed(() => status.value?.values ?? []);

function setColumn(col) {
    if (!col) {
        props.config.status = null;
        note.value = null;
        return;
    }
    props.config.status = { column: col, values: status.value?.values ?? [], default: null, bulk_change: status.value?.bulk_change ?? true };
    if (!props.config.status.values.length) loadValues();
}

// Fill the list from what is really stored in the column (existing names / colours are kept).
async function loadValues() {
    if (!status.value) return;
    loading.value = true;
    note.value = null;
    const r = await api(`/settings/data-studio/values?table=${encodeURIComponent(props.table)}&column=${encodeURIComponent(status.value.column)}`);
    loading.value = false;
    if (!r.ok) {
        note.value = { type: 'danger', text: errorText(r) };
        return;
    }
    const have = new Map(status.value.values.map((v) => [String(v.value), v]));
    const merged = r.body.values.map((v) => have.get(v) ?? { value: v, label: pretty(v), color: guessColor(v) });
    for (const v of status.value.values) if (!r.body.values.includes(String(v.value))) merged.push(v); // values you typed that are not stored yet
    status.value.values = merged.slice(0, 30);
    note.value = r.body.values.length
        ? { type: 'success', text: `Loaded ${r.body.values.length} value${r.body.values.length > 1 ? 's' : ''} from your data.` + (r.body.truncated ? ' (Only the first 30 are shown.)' : '') }
        : { type: 'info', text: 'No values stored in this column yet. Add them by hand or use a preset.' };
}

const preset = (kind) => {
    status.value.values = kind === 'sync'
        ? [['pending', 'Pending'], ['synced', 'Synced'], ['failed', 'Failed'], ['skipped', 'Skipped']].map(([value, label]) => ({ value, label, color: guessColor(value) }))
        : [['active', 'Active'], ['inactive', 'Inactive']].map(([value, label]) => ({ value, label, color: guessColor(value) }));
};
// Removing a value asks first (in the app's confirm window).
async function removeValue(i) {
    const v = values.value[i];
    const name = v.label || v.value || 'this value';
    if (!(await confirmDialog({ title: 'Remove this status value?', message: `"${name}" will no longer get a badge or a filter chip. The data in the table is not changed.`, confirmText: 'Remove', tone: 'danger' }))) return;
    values.value.splice(i, 1);
}
const add = () => status.value.values.push({ value: '', label: '', color: 'secondary' });
</script>

<template>
    <div class="st">
        <div class="st-intro">
            <i class="bi bi-info-circle"></i>
            <div>
                <strong>Status</strong> is a column that holds a state, like <em>pending, synced, failed</em>. When you pick one it becomes:
                <ul class="mb-0">
                    <li>a coloured <b>badge</b> in each row,</li>
                    <li><b>filter chips</b> with counts at the top of the screen,</li>
                    <li>a bulk <b>Change status</b> action for selected rows.</li>
                </ul>
                <span class="text-muted">Optional. Skip it if your table has no such column.</span>
            </div>
        </div>

        <h6 class="st-step"><span>1</span> Which column holds the status?</h6>
        <div class="st-col"><SearchSelect :model-value="status?.column ?? ''" :options="colOpts" @update:model-value="setColumn" /></div>

        <template v-if="status">
            <h6 class="st-step"><span>2</span> Name and colour each value</h6>
            <div class="st-tools">
                <button type="button" class="st-btn st-primary" :disabled="loading" @click="loadValues"><i class="bi bi-database-down"></i> {{ loading ? 'Loading…' : 'Load values from data' }}</button>
                <button type="button" class="st-btn" @click="preset('sync')">Preset: pending · synced · failed · skipped</button>
                <button type="button" class="st-btn" @click="preset('active')">Preset: active · inactive</button>
            </div>
            <div v-if="note" :class="['st-note', 'st-note-' + note.type]"><i :class="['bi', note.type === 'danger' ? 'bi-x-circle' : note.type === 'success' ? 'bi-check-circle' : 'bi-info-circle']"></i> {{ note.text }}</div>

            <div class="table-responsive"><table class="table table-sm align-middle st-table">
                <thead><tr><th>Value in the database</th><th>Shown as</th><th>Colour</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="(v, i) in values" :key="i">
                        <td><input autocomplete="off" v-model="v.value" class="form-control form-control-sm font-monospace" placeholder="e.g. pending"></td>
                        <td><input autocomplete="off" v-model="v.label" class="form-control form-control-sm" placeholder="e.g. Pending"></td>
                        <td><select v-model="v.color" class="form-select form-select-sm"><option v-for="c in colors" :key="c" :value="c">{{ c }}</option></select></td>
                        <td class="text-nowrap"><StatusBadge :value="v.value" :values="[v]" /> <button type="button" class="st-del" title="Remove this value" aria-label="Remove this value" @click="removeValue(i)"><i class="bi bi-trash"></i></button></td>
                    </tr>
                    <tr v-if="!values.length"><td colspan="4" class="text-muted small">No values yet. Use "Load values from data" or add one.</td></tr>
                </tbody>
            </table></div>
            <button type="button" class="st-btn" :disabled="values.length >= 30" @click="add"><i class="bi bi-plus-lg"></i> Add value</button>

            <h6 class="st-step"><span>3</span> Bulk change</h6>
            <label class="st-switch">
                <input v-model="status.bulk_change" type="checkbox"><span class="st-track"></span>
                <span>Let users change the status of several selected rows at once</span>
            </label>

            <div class="st-preview">
                <div class="st-prev-title"><i class="bi bi-eye"></i> How it will look</div>
                <div class="st-prev-row"><span class="text-muted small">Filter chips:</span>
                    <span v-for="v in values.filter((x) => x.value !== '')" :key="v.value" :class="['st-chip', 'c-' + v.color]"><i class="bi bi-circle-fill"></i> {{ v.label || v.value }} <b>12</b></span>
                </div>
                <div class="st-prev-row"><span class="text-muted small">Badge in a row:</span>
                    <StatusBadge v-for="v in values.filter((x) => x.value !== '')" :key="v.value" :value="v.value" :values="values" />
                </div>
            </div>
        </template>
    </div>
</template>

<style scoped>
.st-intro { display: flex; gap: 12px; padding: 14px 16px; margin-bottom: 18px; border-radius: 10px; font-size: .88rem; color: var(--text-main); background: rgba(100, 116, 139, .08); }
.st-intro > i { font-size: 1.15rem; color: var(--text-muted); }
.st-intro ul { padding-left: 1.1rem; margin: 4px 0; }
.st-step { display: flex; align-items: center; gap: 8px; margin: 18px 0 10px; font-weight: 700; }
.st-step span { display: inline-flex; align-items: center; justify-content: center; width: 22px; height: 22px; border-radius: 50%; font-size: .72rem; color: #fff; background: var(--accent); }
.st-col { max-width: 420px; }
.st-tools { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 10px; }
.st-btn { display: inline-flex; align-items: center; gap: 6px; height: 30px; padding: 0 14px; border: 1px solid rgba(100, 116, 139, .55); border-radius: 999px; background: var(--card-bg); color: var(--text-main); font-size: .78rem; font-weight: 600; }
.st-btn:hover:not(:disabled) { border-color: var(--accent); color: var(--accent); }
.st-btn.st-primary { color: #fff; border-color: var(--accent); background: var(--accent); }
.st-btn.st-primary:hover:not(:disabled) { color: #fff; filter: brightness(1.08); }
.st-btn:disabled { opacity: .6; }
.st-del { display: inline-flex; align-items: center; justify-content: center; width: 28px; height: 28px; margin-left: 6px; font-size: .78rem; border: 1px solid rgba(100, 116, 139, .45); border-radius: 50%; background: var(--card-bg); color: var(--text-muted); }
.st-del:hover { color: #dc2626; border-color: #dc2626; }
.st-note { display: flex; align-items: center; gap: 8px; margin-bottom: 10px; font-size: .86rem; color: var(--text-main); }
.st-note-success i { color: #16a34a; }
.st-note-danger i { color: #dc2626; }
.st-note-info i { color: var(--text-muted); }
.st-switch { display: inline-flex; align-items: center; gap: 10px; margin-bottom: 16px; cursor: pointer; font-size: .9rem; color: var(--text-main); }
.st-switch input { display: none; }
.st-track { position: relative; flex: none; width: 40px; height: 22px; border-radius: 999px; background: rgba(100, 116, 139, .5); transition: background .15s; }
.st-track::after { content: ''; position: absolute; top: 3px; left: 3px; width: 16px; height: 16px; border-radius: 50%; background: #fff; transition: transform .15s; }
.st-switch input:checked + .st-track { background: var(--accent); }
.st-switch input:checked + .st-track::after { transform: translateX(18px); }
.st-table { max-width: 720px; }
.st-preview { padding: 14px 16px; border: 1px solid var(--card-border); border-radius: 10px; }
.st-prev-title { margin-bottom: 8px; font-size: .75rem; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; color: var(--text-muted); }
.st-prev-row { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-bottom: 6px; }
.st-chip { --c: 100, 116, 139; display: inline-flex; align-items: center; gap: 6px; padding: 3px 11px; border: 1px solid rgba(var(--c), .28); border-radius: 999px; background: rgba(var(--c), .10); color: rgb(var(--c)); font-size: .76rem; font-weight: 600; }
.st-chip i { font-size: .45rem; }
.st-chip b { padding: 0 6px; border-radius: 999px; background: rgba(var(--c), .18); }
.c-success { --c: 16, 185, 129; } .c-warning { --c: 217, 119, 6; } .c-danger { --c: 239, 68, 68; }
.c-info { --c: 14, 165, 233; } .c-primary { --c: var(--accent-rgb, 37, 99, 235); } .c-secondary { --c: 100, 116, 139; } .c-dark { --c: 51, 65, 85; }
@media (max-width: 560px) { .st-tools .st-btn { flex: 1 1 100%; justify-content: center; } }
</style>
