<script setup>
import { computed, onMounted, ref } from 'vue';
import SearchSelect from '@/Components/SearchSelect.vue';
import { pinHeaders, withMasterPin } from '@/composables/useConfirm.js';
import { toast } from './useToast.js';
import { api } from './crudApi.js';

// Export one table: structure (.sql), data (CSV) or structure + data (.sql INSERTs). Data needs the master password.
defineProps({ enabled: Boolean });

const tables = ref([]);
const maxRows = ref(200000);
const table = ref('');
const working = ref('');
const error = ref('');

async function load() {
    const r = await api('/settings/system-monitor/migrate/schema/tools/tables');
    if (r.ok) { tables.value = r.body.tables; maxRows.value = r.body.max_rows ?? maxRows.value; } else error.value = r.status === 404 ? 'Unlock migrations first.' : `Could not load tables (${r.status}).`;
}
onMounted(load);

const options = computed(() => tables.value.map((t) => ({ value: t.name, label: `${t.name}  (~${t.rows.toLocaleString()} rows)${t.protected ? '  · protected' : ''}` })));
const current = computed(() => tables.value.find((t) => t.name === table.value) ?? null);
const dataBlocked = computed(() => !!current.value?.protected);

const KIND_LABEL = { structure: 'Structure', csv: 'Data (CSV)', sql: 'Structure + data' };

async function request(kind, pin = null) {
    const res = await fetch('/settings/system-monitor/migrate/schema/export', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '', ...(pin ? pinHeaders(pin) : {}) },
        body: JSON.stringify({ table: table.value, kind }),
    });
    if (!res.ok) {
        const body = await res.json().catch(() => ({}));
        return { ok: false, status: res.status, message: body.errors?.master_password?.[0] ?? body.message ?? `Export failed (${res.status}).`, pin: !!body.errors?.master_password || res.status === 429 };
    }
    const cd = res.headers.get('Content-Disposition') ?? '';
    const name = /filename\*?=(?:UTF-8'')?"?([^";]+)"?/i.exec(cd)?.[1] ?? `${table.value}.${kind === 'csv' ? 'csv' : 'sql'}`;
    const blob = await res.blob();
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = decodeURIComponent(name);
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(a.href), 4000);
    return { ok: true, size: blob.size };
}

async function exportAs(kind) {
    if (!table.value || working.value) return;
    error.value = '';
    if (kind === 'structure') {
        working.value = kind;
        const r = await request(kind);
        working.value = '';
        r.ok ? toast('success', 'Structure downloaded.') : (error.value = r.message);
        return;
    }
    const rows = current.value?.rows ?? 0;
    await withMasterPin({
        title: `Export ${KIND_LABEL[kind]}?`,
        message: `Table "${table.value}" (~${rows.toLocaleString()} rows, at most ${maxRows.value.toLocaleString()}) will be downloaded. Columns that look like secrets are left empty; this export is written to the Activity Log.`,
        confirmText: 'Export',
    }, async (pin) => {
        working.value = kind;
        const r = await request(kind, pin);
        working.value = '';
        if (r.ok) { toast('success', `${KIND_LABEL[kind]} downloaded (${Math.max(1, Math.round(r.size / 1024)).toLocaleString()} KB).`); return null; }
        if (r.pin) return r.message; // wrong master password: ask again
        error.value = r.message;
        return null;
    });
}
</script>

<template>
    <div class="tp">
        <p class="tp-intro">Download the structure, the data (CSV) or both as an .sql file.</p>

        <div class="op-pick">
            <div class="op-pick-sel">
                <label class="form-label small mb-1">Table</label>
                <div class="d-flex gap-2 align-items-center">
                    <div class="flex-grow-1 min-w-0"><SearchSelect v-model="table" :options="options" placeholder="Choose a table…" /></div>
                    <button v-if="table" type="button" class="btn btn-sm btn-outline-secondary flex-none text-nowrap" title="Unselect this table" @click="table = ''"><i class="bi bi-x-lg me-1"></i>Clear</button>
                </div>
            </div>
            <div v-if="current" class="op-chips">
                <span class="op-chip"><i class="bi bi-list-ol"></i>~{{ current.rows.toLocaleString() }} rows</span>
                <span v-if="current.columns?.length" class="op-chip"><i class="bi bi-layout-three-columns"></i>{{ current.columns.length }} columns</span>
                <span v-if="dataBlocked" class="op-chip warn"><i class="bi bi-shield-lock"></i>protected</span>
            </div>
        </div>

        <div v-if="!current" class="op-empty"><i class="bi bi-box-arrow-up"></i>Choose a table to export.</div>
        <div v-else>
            <div class="op-btns">
                <button type="button" class="btn btn-outline-primary" :disabled="!!working" @click="exportAs('structure')"><i class="bi bi-diagram-3 me-1"></i>{{ working === 'structure' ? 'Preparing…' : 'Structure (.sql)' }}</button>
                <button type="button" class="btn btn-outline-primary" :disabled="!!working || dataBlocked" @click="exportAs('csv')"><i class="bi bi-filetype-csv me-1"></i>{{ working === 'csv' ? 'Preparing…' : 'Data (CSV)' }}</button>
                <button type="button" class="btn btn-outline-primary" :disabled="!!working || dataBlocked" @click="exportAs('sql')"><i class="bi bi-database-down me-1"></i>{{ working === 'sql' ? 'Preparing…' : 'Structure + data (.sql)' }}</button>
            </div>
            <div v-if="dataBlocked" class="small text-muted mt-2"><i class="bi bi-shield-lock me-1"></i>The data of this table is protected (logins, secrets or access rules); only its structure can be exported.</div>
            <div v-else class="small text-muted mt-2">Data downloads need your master password. Secret-looking columns are left empty, encrypted values are hidden in the CSV. Max {{ maxRows.toLocaleString() }} rows.</div>
            <div v-if="error" class="alert alert-danger small mt-2 mb-0">{{ error }}</div>
        </div>
        <div v-if="!current && error" class="alert alert-danger small mt-2 mb-0">{{ error }}</div>
    </div>
</template>

<style scoped>
.tp-intro { margin: 0 0 14px; font-size: .84rem; color: var(--text-muted); }
.op-pick { display: flex; flex-wrap: wrap; gap: 12px 18px; align-items: flex-end; margin-bottom: 14px; }
.op-pick-sel { flex: 0 1 460px; min-width: 260px; }
@media (max-width: 767.98px) { .op-pick-sel { flex: 1 1 100%; min-width: 0; } }
.op-chips { display: flex; flex-wrap: wrap; gap: 6px; padding-bottom: 4px; }
.op-chip { display: inline-flex; align-items: center; gap: 5px; font-size: .74rem; padding: 3px 10px; border-radius: 999px; background: var(--bs-tertiary-bg, #f1f5f9); color: var(--text-muted); }
.op-chip.warn { background: #fef3c7; color: #92400e; }
.op-empty { text-align: center; padding: 38px 10px; color: var(--text-muted); font-size: .88rem; border: 1px dashed var(--bs-border-color, #dee2e6); border-radius: 10px; }
.op-empty i { display: block; font-size: 1.8rem; margin-bottom: 6px; opacity: .5; }
.op-btns { display: flex; flex-wrap: wrap; gap: 8px; }
</style>
