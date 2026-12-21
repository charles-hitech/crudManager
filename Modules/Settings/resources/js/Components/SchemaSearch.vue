<script setup>
import { computed, nextTick, onMounted, reactive, ref } from 'vue';
import SearchSelect from '@/Components/SearchSelect.vue';
import SqlResultView from './SqlResultView.vue';
import { toast } from './useToast.js';
import { api, errorText } from './crudApi.js';

// Search one table like phpMyAdmin "Table search": a filter per column (operator + value), then a read-only, paged result.
// Columns left empty are ignored. Secret columns (passwords, tokens, keys) are locked and never shown.
defineProps({ enabled: Boolean });

const tables = ref([]);
const table = ref('');
const cols = ref([]);
const f = reactive({}); // column -> { op, value, value2 }
const result = ref(null);
const loading = ref(false);
const running = ref(false);
const error = ref('');
const perPage = ref(10);
const ranFilters = ref(null); // the filters of the shown result (paging / sorting / reload use these, not edits made since)
const sort = ref('');
const dir = ref('asc');
const copied = ref(false);
const open = ref(true); // the filter grid folds away after a search so the result is right under the table picker
const resultEl = ref(null);

const OPS = {
    text: ['LIKE %...%', 'LIKE', '=', '!=', 'NOT LIKE %...%', 'NOT LIKE', 'IN', 'NOT IN', 'IS NULL', 'IS NOT NULL'],
    number: ['=', '!=', '>', '>=', '<', '<=', 'BETWEEN', 'NOT BETWEEN', 'IN', 'NOT IN', 'IS NULL', 'IS NOT NULL'],
    enum: ['=', '!=', 'IN', 'NOT IN', 'IS NULL', 'IS NOT NULL'],
    bool: ['=', '!=', 'IS NULL', 'IS NOT NULL'],
    date: ['=', '!=', '>', '>=', '<', '<=', 'BETWEEN', 'NOT BETWEEN', 'IS NULL', 'IS NOT NULL'],
};
OPS.datetime = OPS.date;
const opsFor = (c) => OPS[c.kind] ?? OPS.text;
const noValue = (op) => op === 'IS NULL' || op === 'IS NOT NULL';
const two = (op) => op === 'BETWEEN' || op === 'NOT BETWEEN';
const multi = (op) => op === 'IN' || op === 'NOT IN';

async function loadTables() {
    const r = await api('/settings/system-monitor/migrate/schema/tools/tables');
    if (r.ok) tables.value = r.body.tables.filter((t) => !t.protected);
    else error.value = r.status === 404 ? 'Unlock migrations first.' : `Could not load tables (${r.status}).`;
}
onMounted(loadTables);
const options = computed(() => tables.value.map((t) => ({ value: t.name, label: `${t.name}  (~${t.rows.toLocaleString()} rows)` })));

async function pick(name) {
    table.value = name;
    result.value = null;
    error.value = '';
    sort.value = '';
    dir.value = 'asc';
    Object.keys(f).forEach((k) => delete f[k]);
    cols.value = [];
    open.value = true;
    if (!name) return;
    loading.value = true;
    const r = await api(`/settings/system-monitor/migrate/schema/search/columns?table=${encodeURIComponent(name)}`);
    loading.value = false;
    if (!r.ok) { error.value = errorText(r); return; }
    cols.value = r.body.columns;
    for (const c of cols.value) f[c.name] = { op: opsFor(c)[0], value: '', value2: '' };
}

const touched = reactive(new Set());
function setOp(c, op) { f[c.name].op = op; if (noValue(op)) touched.add(c.name); else touched.delete(c.name); }

async function run(page = 1, again = false) {
    if (!table.value || running.value) return;
    running.value = true;
    error.value = '';
    const filters = again && ranFilters.value ? ranFilters.value : cols.value.filter((c) => c.searchable).map((c) => ({ column: c.name, op: f[c.name].op, value: f[c.name].value, value2: f[c.name].value2 }))
        .filter((x) => noValue(x.op) ? touched.has(x.column) : String(x.value ?? '').trim() !== '');
    const r = await api('/settings/system-monitor/migrate/schema/search/run', 'POST', { table: table.value, filters, page, per_page: perPage.value, sort: sort.value || null, dir: dir.value });
    running.value = false;
    if (!r.ok) { error.value = errorText(r); return; }
    result.value = r.body;
    ranFilters.value = filters;
    open.value = false;
    await nextTick();
    resultEl.value?.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
}
const used = computed(() => result.value?.used ?? []);
function isActive(c) {
    const x = f[c.name];
    if (!c.searchable || !x) return false;
    return noValue(x.op) ? touched.has(c.name) : String(x.value ?? '').trim() !== '';
}
const activeCount = computed(() => cols.value.filter(isActive).length);
function reset() {
    for (const c of cols.value) { f[c.name].op = opsFor(c)[0]; f[c.name].value = ''; f[c.name].value2 = ''; }
    touched.clear();
    result.value = null;
    error.value = '';
    open.value = true;
}
function sortBy(c) {
    if (sort.value === c) dir.value = dir.value === 'asc' ? 'desc' : 'asc'; else { sort.value = c; dir.value = 'asc'; }
    run(1, true);
}
async function copySql() {
    try { await navigator.clipboard.writeText(result.value.sql); copied.value = true; setTimeout(() => (copied.value = false), 1500); } catch { toast('danger', 'Could not copy.'); }
}
const inputType = (c) => (c.kind === 'date' ? 'date' : c.kind === 'datetime' ? 'datetime-local' : c.kind === 'number' ? 'number' : 'text');
</script>

<template>
    <div class="ss">
        <p class="text-muted small mb-3">Pick a table, fill in the columns you want to filter on (empty ones are ignored) and press <b>Go</b>. Read only; passwords, tokens and keys are never searched or shown.</p>

        <div class="ss-pick">
            <div class="ss-pick-sel">
                <label class="ss-lbl">Table</label>
                <div class="d-flex gap-2 align-items-center">
                    <div class="flex-grow-1 min-w-0"><SearchSelect :model-value="table" :options="options" placeholder="Choose a table…" :disabled="!enabled" @update:model-value="pick" /></div>
                    <button v-if="table" type="button" class="btn btn-sm btn-outline-secondary flex-none text-nowrap" title="Unselect this table" @click="pick('')"><i class="bi bi-x-lg me-1"></i>Clear</button>
                </div>
            </div>
            <div v-if="loading" class="text-muted small pb-2"><span class="spinner-border spinner-border-sm me-1"></span>Loading columns…</div>
            <div v-else-if="cols.length" class="ss-meta">
                <span><i class="bi bi-layout-three-columns"></i>{{ cols.length }} columns</span>
                <span><i class="bi bi-funnel"></i>{{ activeCount }} filter{{ activeCount === 1 ? '' : 's' }} set</span>
            </div>
        </div>

        <div v-if="error" class="alert alert-danger py-2 small">{{ error }}</div>

        <div v-if="cols.length && !open" class="ss-sum">
            <i class="bi bi-funnel"></i>
            <span class="ss-chips">
                <span v-for="u in used" :key="u.column" class="ss-chip"><b>{{ u.column }}</b> {{ u.op }}</span>
                <span v-if="!used.length" class="text-muted">No filters: all rows</span>
            </span>
            <button type="button" class="btn btn-sm btn-outline-secondary ms-auto" @click="open = true"><i class="bi bi-sliders me-1"></i>Edit filters</button>
        </div>

        <template v-if="cols.length && open">
            <div class="ss-grid-wrap">
                <table class="ss-grid table-keep">
                    <thead><tr><th>Column</th><th>Type</th><th>Operator</th><th>Value</th></tr></thead>
                    <tbody>
                        <tr v-for="c in cols" :key="c.name" :class="{ locked: !c.searchable, active: isActive(c) }">
                            <td class="ss-name">{{ c.name }}</td>
                            <td><code class="ss-type">{{ c.type }}</code></td>
                            <template v-if="c.searchable">
                                <td class="ss-op" data-label="Operator">
                                    <select class="form-select form-select-sm" :value="f[c.name].op" @change="setOp(c, $event.target.value)">
                                        <option v-for="o in opsFor(c)" :key="o" :value="o">{{ o }}</option>
                                    </select>
                                </td>
                                <td class="ss-valtd" data-label="Value">
                                    <div v-if="noValue(f[c.name].op)" class="text-muted small">no value needed</div>
                                    <div v-else class="d-flex gap-2 flex-wrap">
                                        <select v-if="(c.kind === 'enum' || c.kind === 'bool') && !multi(f[c.name].op)" v-model="f[c.name].value" class="form-select form-select-sm ss-val">
                                            <option value=""></option>
                                            <template v-if="c.kind === 'enum'"><option v-for="o in c.options" :key="o.value" :value="o.value">{{ o.label }}</option></template>
                                            <template v-else><option value="1">Yes (1)</option><option value="0">No (0)</option></template>
                                        </select>
                                        <input v-else v-model="f[c.name].value" :type="multi(f[c.name].op) ? 'text' : inputType(c)" class="form-control form-control-sm ss-val" :placeholder="multi(f[c.name].op) ? 'comma separated: a, b, c' : ''" autocomplete="off" @keydown.enter="run(1)" />
                                        <input v-if="two(f[c.name].op)" v-model="f[c.name].value2" :type="inputType(c)" class="form-control form-control-sm ss-val" placeholder="and" autocomplete="off" @keydown.enter="run(1)" />
                                    </div>
                                </td>
                            </template>
                            <td v-else colspan="2" class="text-muted small"><i class="bi bi-lock me-1"></i>{{ c.kind === 'secret' ? 'Protected column, cannot be searched' : 'Not searchable' }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="ss-actions">
                <button type="button" class="btn btn-primary btn-sm px-3" :disabled="running || !enabled" @click="run(1)"><i class="bi bi-search me-1"></i>{{ running ? 'Searching…' : 'Go' }}</button>
                <button type="button" class="btn btn-outline-secondary btn-sm" :disabled="running || !activeCount" @click="reset"><i class="bi bi-eraser me-1"></i>Clear filters</button>
                <span class="text-muted small ms-1">{{ activeCount ? `${activeCount} filter${activeCount === 1 ? '' : 's'} will be applied` : 'No filters: Go shows all rows' }}</span>
            </div>
        </template>

        <div v-if="result" ref="resultEl" :class="open ? 'mt-4' : 'mt-3'">
            <div class="ss-sql"><code>{{ result.sql }}</code><button type="button" class="btn btn-sm btn-outline-secondary" @click="copySql"><i :class="['bi', copied ? 'bi-check2' : 'bi-clipboard']"></i></button></div>
            <SqlResultView :result="result" :export-sql="result.export_sql" sortable :sort-col="sort" :sort-dir="dir" @page="(p) => run(p, true)" @per-page="(n) => { perPage = n; run(1, true); }" @sort="sortBy" @reload="run(result.page, true)" />
        </div>
    </div>
</template>

<style scoped>
.ss-pick { display: flex; flex-wrap: wrap; gap: 10px 18px; align-items: flex-end; margin-bottom: 14px; }
.ss-pick-sel { flex: 0 1 460px; min-width: 260px; }
.ss-lbl { display: block; font-size: .72rem; font-weight: 600; text-transform: uppercase; letter-spacing: .03em; color: var(--text-muted); margin-bottom: 4px; }
.ss-meta { display: flex; flex-wrap: wrap; gap: 6px; padding-bottom: 4px; }
.ss-meta span { display: inline-flex; align-items: center; gap: 5px; font-size: .74rem; padding: 3px 10px; border-radius: 999px; background: var(--bs-tertiary-bg, #f1f5f9); color: var(--text-muted); }
.ss-name { font-weight: 600; white-space: nowrap; }
.ss-type { font-size: .74rem; color: var(--text-muted); background: transparent; padding: 0; }
.ss-grid tbody tr.active td { background: color-mix(in srgb, #db2777 7%, var(--card-bg)); }
.ss-grid tbody tr.active td:first-child { box-shadow: inset 3px 0 0 #db2777; }
.ss-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-top: 12px; padding: 10px 12px; border: 1px solid var(--card-border); border-radius: 12px; background: var(--sb-hover, #eff4fc); }
.ss-sum { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; padding: 8px 12px; border: 1px solid var(--card-border); border-radius: 12px; background: var(--sb-hover, #eff4fc); }
.ss-chips { display: flex; flex-wrap: wrap; gap: 6px; font-size: .8rem; }
.ss-chip { padding: 2px 10px; border-radius: 999px; background: var(--card-bg); border: 1px solid var(--card-border); }
.ss-grid-wrap { border: 1px solid var(--card-border); border-radius: 12px; overflow: auto; max-height: 62vh; }
.ss-grid { width: 100%; border-collapse: separate; border-spacing: 0; font-size: .85rem; }
.ss-grid th { position: sticky; top: 0; z-index: 2; padding: 8px 12px; text-align: left; font-size: .68rem; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: var(--text-muted); background: var(--sb-hover, #eff4fc); border-bottom: 1px solid var(--card-border); }
.ss-grid td { padding: 6px 12px; border-bottom: 1px solid var(--card-border); vertical-align: middle; }
.ss-grid tbody tr:last-child td { border-bottom: 0; }
.ss-grid tbody tr:nth-child(even) td { background: color-mix(in srgb, var(--sb-hover, #eff4fc) 40%, var(--card-bg)); }
.ss-grid td:nth-child(3) { width: 190px; }
.ss-grid tr.locked td { opacity: .6; }
.ss-val { min-width: 180px; max-width: 320px; flex: 1 1 180px; }
.ss-sql { display: flex; align-items: center; gap: 8px; padding: 6px 10px; margin-bottom: 10px; border-radius: 10px; background: rgba(128, 128, 128, .1); font-size: .78rem; }
.ss-sql code { flex: 1 1 auto; min-width: 0; overflow-x: auto; white-space: nowrap; color: inherit; }
@media (max-width: 767.98px) {
    .ss-pick-sel { flex: 1 1 100%; min-width: 0; }
    /* Filter grid becomes one small card per column: name + type on top, operator and value full width below. */
    .ss-grid-wrap { max-height: none; overflow: visible; border: 0; border-radius: 0; }
    .ss-grid, .ss-grid tbody { display: block; width: 100%; }
    .ss-grid thead { display: none; }
    .ss-grid tbody tr { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 6px 10px; align-items: center; margin-bottom: 8px; padding: 10px 12px; border: 1px solid var(--card-border); border-radius: 12px; background: var(--card-bg); }
    .ss-grid tbody tr.active { border-color: #db2777; }
    .ss-grid td, .ss-grid tbody tr:nth-child(even) td { display: block; padding: 0; border: 0; background: transparent !important; box-shadow: none !important; min-width: 0; }
    .ss-grid td.ss-name { overflow-wrap: anywhere; white-space: normal; }
    .ss-grid td:nth-child(3), .ss-grid td:nth-child(4) { width: auto; grid-column: 1 / -1; }
    .ss-grid td.ss-op::before, .ss-grid td.ss-valtd::before { content: attr(data-label); display: block; margin-bottom: 2px; font-size: .62rem; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; color: var(--text-muted); }
    .ss-grid td[colspan] { grid-column: 1 / -1; }
    .ss-val { min-width: 0; max-width: none; flex: 1 1 100%; width: 100%; }
    .ss-actions .btn { flex: 1 1 auto; }
    .ss-actions > span { flex: 1 1 100%; margin: 0 !important; }
}
</style>
