<script setup>
import { computed, ref, watch } from 'vue';
import { pinHeaders, withMasterPin } from '@/composables/useConfirm.js';
import { toast } from './useToast.js';
import { api } from './crudApi.js';
import MonitorPager from './MonitorPager.vue';
import SqlRowModal from './SqlRowModal.vue';

// The result of a SELECT / table search: paged rows, export (CSV / SQL), and, when the rows are plain rows of one table with
// its primary key, tick + delete, Details and Edit. The server checks everything again (master password, protected tables).
const props = defineProps({
    result: { type: Object, required: true }, // { columns, rows, total, page, pages, per_page, ms, table, pk, deletable, why }
    exportSql: { type: String, required: true }, // the query whose FULL result an export downloads
    sortable: { type: Boolean, default: false },
    sortCol: { type: String, default: '' },
    sortDir: { type: String, default: 'asc' },
});
const emit = defineEmits(['page', 'per-page', 'sort', 'reload']);

const SIZES = [10, 20, 50, 100, 500];
const picked = ref(new Set());
const exporting = ref('');
const deleting = ref(false);
const rowModal = ref(null); // { id, mode: 'view' | 'edit' }
const error = ref('');

const deletable = computed(() => !!props.result.deletable);
const pickedCount = computed(() => picked.value.size);
const allPicked = computed(() => !!props.result.rows.length && picked.value.size === props.result.rows.length);
watch(() => props.result.rows, () => { picked.value = new Set(); });

const rowKey = (row) => String(row[props.result.pk]);
function toggle(row) {
    const s = new Set(picked.value);
    const k = rowKey(row);
    s.has(k) ? s.delete(k) : s.add(k);
    picked.value = s;
}
const toggleAll = () => { picked.value = allPicked.value ? new Set() : new Set(props.result.rows.map(rowKey)); };

const openRow = (row, mode = 'view') => { rowModal.value = { id: rowKey(row), mode }; };
function rowSaved({ id, values }) {
    const row = props.result.rows.find((r) => rowKey(r) === id);
    if (row) for (const [k, v] of Object.entries(values)) if (k in row) row[k] = v;
    rowModal.value = null;
}
const isNum = (v) => typeof v === 'number';
function cell(v) {
    if (v === null || v === undefined) return null;
    return typeof v === 'object' ? JSON.stringify(v) : String(v);
}

async function deleteSelected(idsArg) {
    const ids = Array.isArray(idsArg) ? idsArg : [...picked.value];
    if (!ids.length || deleting.value) return;
    const t = props.result.table;
    await withMasterPin({
        title: `Delete ${ids.length} row${ids.length === 1 ? '' : 's'}?`,
        message: `${ids.length} row${ids.length === 1 ? '' : 's'} will be deleted from "${t}" (${props.result.pk} = ${ids.slice(0, 5).join(', ')}${ids.length > 5 ? ', …' : ''}). This cannot be undone. What the rows contained is written to the Activity Log.`,
        confirmText: 'Delete',
        tone: 'danger',
    }, async (pin) => {
        deleting.value = true;
        const r = await api('/settings/system-monitor/migrate/schema/rows/delete', 'POST', { table: t, ids }, pinHeaders(pin));
        deleting.value = false;
        if (r.ok) {
            toast('success', `${r.body.deleted} row${r.body.deleted === 1 ? '' : 's'} deleted from ${t}.`);
            rowModal.value = null;
            emit('reload');
            return null;
        }
        const pinError = r.body?.errors?.master_password?.[0] ?? (r.status === 429 ? r.body?.message : null);
        if (pinError) return pinError;
        toast('danger', r.body?.message || `Delete failed (${r.status}).`);
        return null;
    });
}

const KIND_LABEL = { csv: 'CSV', sql: 'SQL' };
async function exportAs(kind) {
    if (!props.result.rows.length || exporting.value) return;
    error.value = '';
    await withMasterPin({
        title: `Export result as ${KIND_LABEL[kind]}?`,
        message: 'The full result of this query (not only the rows shown here) will be downloaded. Columns that look like secrets and encrypted values are left empty. This export is written to the Activity Log.',
        confirmText: 'Export',
    }, async (pin) => {
        exporting.value = kind;
        const res = await fetch('/settings/system-monitor/migrate/schema/query/export', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '', ...pinHeaders(pin) },
            body: JSON.stringify({ sql: props.exportSql, kind }),
        });
        exporting.value = '';
        if (!res.ok) {
            const body = await res.json().catch(() => ({}));
            const pinError = body.errors?.master_password?.[0] ?? (res.status === 429 ? body.message : null);
            if (pinError) return pinError;
            error.value = body.message || body.errors?.sql?.[0] || `Export failed (${res.status}).`;
            return null;
        }
        const name = /filename\*?=(?:UTF-8'')?"?([^";]+)"?/i.exec(res.headers.get('Content-Disposition') ?? '')?.[1] ?? `query_result.${kind}`;
        const blob = await res.blob();
        const a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = decodeURIComponent(name);
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(() => URL.revokeObjectURL(a.href), 4000);
        toast('success', `${KIND_LABEL[kind]} downloaded (${Math.max(1, Math.round(blob.size / 1024)).toLocaleString()} KB).`);
        return null;
    });
}
</script>

<template>
    <div>
        <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
            <span class="small"><strong>{{ result.total.toLocaleString() }}</strong> row{{ result.total === 1 ? '' : 's' }} · {{ result.ms }} ms</span>
            <span v-if="!deletable && result.why" class="small text-muted"><i class="bi bi-info-circle me-1"></i>{{ result.why }}</span>
            <label class="small text-muted d-flex align-items-center gap-2 ms-auto mb-0">Rows per page
                <select class="form-select form-select-sm" style="width: 84px" :value="result.per_page" @change="emit('per-page', Number($event.target.value))"><option v-for="n in SIZES" :key="n" :value="n">{{ n }}</option></select>
            </label>
            <div class="btn-group btn-group-sm" role="group" aria-label="Export the result">
                <span class="btn btn-outline-secondary disabled border-end-0"><i class="bi bi-download me-1"></i>Export</span>
                <button type="button" class="btn btn-outline-primary" :disabled="!result.rows.length || !!exporting" @click="exportAs('csv')"><i class="bi bi-filetype-csv me-1"></i>CSV</button>
                <button type="button" class="btn btn-outline-primary" :disabled="!result.rows.length || !!exporting" @click="exportAs('sql')"><i class="bi bi-filetype-sql me-1"></i>SQL</button>
            </div>
        </div>
        <div v-if="error" class="alert alert-danger small py-2">{{ error }}</div>
        <div v-if="deletable" class="sq-bar" :class="{ on: pickedCount }">
            <span><i class="bi bi-check2-square me-1"></i><template v-if="pickedCount">{{ pickedCount }} selected from <b>{{ result.table }}</b></template><template v-else>Tick rows to delete from <b>{{ result.table }}</b></template></span>
            <button type="button" class="btn btn-sm btn-danger ms-auto" :disabled="!pickedCount || deleting" @click="deleteSelected()"><i class="bi bi-trash me-1"></i>Delete selected ({{ pickedCount }})</button>
        </div>
        <div class="sq-wrap">
            <table class="sq-table table-keep">
                <thead>
                    <tr>
                        <th v-if="deletable" class="sq-chk"><input type="checkbox" class="form-check-input" :checked="allPicked" title="Select all" @change="toggleAll"></th>
                        <th v-if="deletable" class="sq-act-h">Actions</th>
                        <th v-for="c in result.columns" :key="c" :class="{ srt: sortable }" @click="sortable && emit('sort', c)">{{ c }} <i v-if="sortable && sortCol === c" :class="['bi', sortDir === 'asc' ? 'bi-caret-up-fill' : 'bi-caret-down-fill']"></i></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="!result.rows.length"><td :colspan="result.columns.length + (deletable ? 2 : 0)" class="text-center text-muted py-4">No rows.</td></tr>
                    <tr v-for="(row, i) in result.rows" :key="i" :class="{ sel: deletable && picked.has(rowKey(row)), clk: deletable }" @click="deletable && openRow(row)">
                        <td v-if="deletable" class="sq-chk" @click.stop><input type="checkbox" class="form-check-input" :checked="picked.has(rowKey(row))" @change="toggle(row)"></td>
                        <td v-if="deletable" class="sq-act" @click.stop>
                            <button type="button" class="sq-ab" title="Details" @click="openRow(row)"><i class="bi bi-eye"></i><span>Details</span></button>
                            <button type="button" class="sq-ab edit" title="Edit this row" @click="openRow(row, 'edit')"><i class="bi bi-pencil"></i><span>Edit</span></button>
                            <button type="button" class="sq-ab del" title="Delete this row" @click="deleteSelected([rowKey(row)])"><i class="bi bi-trash"></i><span>Delete</span></button>
                        </td>
                        <td v-for="c in result.columns" :key="c" :class="{ num: isNum(row[c]) }" :title="cell(row[c]) ?? 'NULL'"><span v-if="row[c] === null" class="sq-null">NULL</span><span v-else class="sq-cell">{{ cell(row[c]) }}</span></td>
                    </tr>
                </tbody>
            </table>
        </div>
        <MonitorPager v-if="result.pages > 1" :page="result.page" :total-pages="result.pages" :total="result.total" @go="emit('page', $event)" />
        <SqlRowModal v-if="rowModal" :key="rowModal.id + rowModal.mode" :table="result.table" :id="rowModal.id" :mode="rowModal.mode"
            @close="rowModal = null" @saved="rowSaved" @edit="rowModal = { id: $event, mode: 'edit' }" @delete="deleteSelected([$event])" />
    </div>
</template>

<style scoped>
.sq-bar { display: flex; align-items: center; gap: 10px; margin-bottom: 8px; padding: 8px 12px; border: 1px dashed var(--card-border); border-radius: 10px; font-size: .84rem; color: var(--text-muted); }
.sq-bar.on { border: 1px solid rgba(220, 38, 38, .35); background: rgba(239, 68, 68, .06); color: var(--text-main); }
.sq-wrap { max-height: 60vh; overflow: auto; border: 1px solid var(--card-border); border-radius: 12px; }
.sq-table { width: 100%; border-collapse: separate; border-spacing: 0; font-size: .8rem; }
.sq-table th { position: sticky; top: 0; z-index: 2; padding: 8px 12px; white-space: nowrap; text-align: left; font-size: .68rem; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: var(--text-muted); background: var(--sb-hover, #eff4fc); border-bottom: 1px solid var(--card-border); }
.sq-table td { padding: 6px 12px; white-space: nowrap; border-bottom: 1px solid var(--card-border); max-width: 320px; }
.sq-table tbody tr:nth-child(even) td { background: color-mix(in srgb, var(--sb-hover, #eff4fc) 40%, var(--card-bg)); }
.sq-table tbody tr:hover td { background: rgba(var(--accent-rgb, 37, 99, 235), .07); }
.sq-table tbody tr.sel td { background: rgba(239, 68, 68, .1); }
.sq-table tbody tr:last-child td { border-bottom: 0; }
.sq-table tbody tr.clk { cursor: pointer; }
.sq-table td.num { text-align: right; font-variant-numeric: tabular-nums; }
.sq-act-h { width: 1%; }
.sq-act { white-space: nowrap; width: 1%; }
.sq-ab { display: inline-flex; align-items: center; gap: 4px; padding: 1px 7px; margin-right: 2px; border: 0; border-radius: 6px; background: transparent; color: var(--text-muted); font-size: .76rem; }
.sq-ab i { font-size: .9rem; }
.sq-ab:hover { background: rgba(var(--accent-rgb, 37, 99, 235), .12); color: var(--accent, #2563eb); }
.sq-ab.edit i { color: #ea580c; }
.sq-ab.del:hover { background: rgba(239, 68, 68, .14); color: #dc2626; }
.sq-ab.del i { color: #dc2626; }
@media (max-width: 767.98px) { .sq-ab span { display: none; } }
.sq-cell { display: block; overflow: hidden; text-overflow: ellipsis; }
.sq-null { color: var(--text-muted); font-style: italic; opacity: .7; }
.sq-chk { width: 40px; text-align: center !important; padding-left: 10px !important; padding-right: 4px !important; }
.sq-table th.srt { cursor: pointer; user-select: none; }
</style>
