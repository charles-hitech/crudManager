<script setup>
// "Create table" from the Data Studio table picker. Same rules and endpoints as Settings > System Monitor >
// Migrations & schema > Schema change > Create new table: nothing runs SQL by itself. Steps:
//   switch migrations on (master password) -> columns -> Preview -> migration file (or GitHub link) -> Run migrations.
// When the table exists it emits `created(name)`.
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { useRealtime } from '@/composables/useRealtime';
import AppModal from '@/Components/AppModal.vue';
import PinField from '@/Components/PinField.vue';
import SearchSelect from '@/Components/SearchSelect.vue';
import { offerSetMasterPin, pinHeaders, withMasterPin } from '@/composables/useConfirm.js';

const props = defineProps({
    show: Boolean,
    name: { type: String, default: '' },
    githubBranches: { type: Array, default: () => [] },
});
const emit = defineEmits(['close', 'created']);

const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content ?? '';
const BASE = '/settings/system-monitor/migrate';
const json = async (url, opt = {}) => {
    const res = await fetch(url, { credentials: 'same-origin', ...opt, headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf(), ...(opt.headers ?? {}) } });
    return { res, body: await res.json().catch(() => ({})) };
};
const firstError = (errors) => Object.fromEntries(Object.entries(errors ?? {}).map(([k, v]) => [k, v[0]]));

const blankCol = () => ({ column: '', type: 'varchar', length: 255, precision: 12, scale: 2, values: '', unsigned: false, col_index: false, col_unique: false, nullable: true, default: '', comment: '' });
const blankState = () => ({
    loading: false, enabled: false, switchBusy: false, error: '',
    canWrite: true, types: [], tables: [],
    table: '', columns: [blankCol()], timestamps: true, soft_deletes: false,
    errors: {}, message: '', preview: null, busy: false,
    backup: false, pin: '', pinError: '', pinValid: false, branch: props.githubBranches[0] ?? '',
    result: null, gh: null, copied: false,
    // run migrations
    run: { info: null, loading: false, backup: false, destructive: false, pin: '', pinError: '', pinValid: false, busy: false, result: null, error: '' },
});
const st = ref(blankState());

const typeDef = (t) => st.value.types.find((x) => x.value === t) ?? null;
const typeOptions = computed(() => st.value.types.map((t) => ({ value: t.value, label: `${t.label}  ·  ${t.group}` })));
const filled = (r) => String(r.column).trim() || String(r.default).trim() || String(r.comment).trim();
const sentIndex = ref([]);
const payload = (extra = {}) => {
    const idx = st.value.columns.map((_, i) => i).filter((i) => filled(st.value.columns[i]));
    sentIndex.value = idx;
    return { operation: 'create_table', table: st.value.table, timestamps: st.value.timestamps, soft_deletes: st.value.soft_deletes, columns: idx.map((i) => st.value.columns[i]), ...extra };
};
const badRow = computed(() => {
    const m = /^Column (\d+):/.exec(st.value.errors.columns ?? '');
    return m ? sentIndex.value[Number(m[1]) - 1] ?? -1 : -1;
});
function rowType(row, v) {
    row.type = v;
    const d = typeDef(v);
    if (!d?.default) row.default = '';
    if (!d?.unsigned) row.unsigned = false;
    if (!d?.index) { row.col_index = false; row.col_unique = false; }
    if (d?.kind === 'datetime' && row.default !== 'CURRENT_TIMESTAMP') row.default = '';
}
const addN = ref(1);
const addRows = (n) => { n = Math.max(1, Math.min(Math.floor(Number(n)) || 1, 30)); for (let i = 0; i < n && st.value.columns.length < 30; i++) st.value.columns.push(blankCol()); };
const dropRow = (i) => { if (st.value.columns.length > 1) st.value.columns.splice(i, 1); };

// ---- the migrations lock (unlock with the master password; it locks again after the minutes set in Settings > General) ----
let poll = null;
async function loadStatus() {
    try {
        const { res, body } = await json(`${BASE}/status`);
        if (!res.ok) return;
        const was = st.value.enabled;
        st.value.enabled = !!body.enabled;
        st.value.minutes = body.minutes ?? st.value.minutes ?? 10;
        if (body.enabled && !was) await loadTypes();
    } catch { /* retried by the poll */ }
}
async function loadTypes() {
    st.value.loading = true;
    try {
        const { res, body } = await json(`${BASE}/schema/tables`);
        if (!res.ok) throw new Error(res.status === 404 ? 'Unlock migrations first.' : `Could not load (${res.status}).`);
        Object.assign(st.value, { types: body.types, canWrite: body.can_write, tables: body.tables });
    } catch (e) {
        st.value.message = e.message;
    } finally {
        st.value.loading = false;
    }
}
async function switchOn() {
    st.value.switchBusy = true;
    st.value.error = '';
    const send = async (pin) => {
        const { res, body } = await json(`${BASE}/toggle`, { method: 'POST', headers: pinHeaders(pin), body: JSON.stringify({ on: true }) });
        if (res.status === 422 || res.status === 429) {
            if (body.errors?.master_password) return body.errors.master_password[0];
            st.value.error = Object.values(body.errors ?? {})[0]?.[0] ?? 'Check the request.';
            return null;
        }
        if (!res.ok) { st.value.error = `Failed (${res.status}).`; return null; }
        return null;
    };
    try {
        await withMasterPin({ title: `Unlock migrations for ${st.value.minutes ?? 10} minutes?`, message: `This unlocks schema changes and Run migrations for ${st.value.minutes ?? 10} minutes. They lock again by themselves after that.`, confirmText: 'Unlock', tone: 'danger' }, send);
        await loadStatus();
    } finally {
        st.value.switchBusy = false;
    }
}

// Any lock opened or closed anywhere arrives over the socket at once (the poll below is the fallback).
const page = usePage();
useRealtime(computed(() => page.props.realtime?.monitorChannel), '.DbLocksChanged', () => loadStatus(), { debounce: 0, enabled: computed(() => props.show) });

watch(() => props.show, (on) => {
    clearInterval(poll);
    if (!on) return;
    st.value = blankState();
    st.value.table = (props.name || '').toLowerCase().replace(/[^a-z0-9_]+/g, '_').replace(/^_+|_+$/g, '').replace(/^(\d)/, 't_$1').slice(0, 64);
    loadStatus();
    poll = setInterval(() => { if (!document.hidden) loadStatus(); }, 15000);
});
onBeforeUnmount(() => clearInterval(poll));
// Lock expired while the modal was open: back to the "unlock" step.
watch(() => st.value.enabled, (on) => { if (!on) { st.value.preview = null; } });

// ---- preview / create file / GitHub link ----
watch(() => JSON.stringify([st.value.table, st.value.columns, st.value.timestamps, st.value.soft_deletes]), () => { st.value.preview = null; st.value.errors = {}; });
async function doPreview() {
    Object.assign(st.value, { busy: true, errors: {}, message: '', preview: null });
    try {
        const { res, body } = await json(`${BASE}/schema/preview`, { method: 'POST', body: JSON.stringify(payload()) });
        if (res.ok) st.value.preview = body;
        else if (body.errors) st.value.errors = firstError(body.errors);
        else st.value.message = res.status === 404 ? 'Migrations are locked.' : `Failed (${res.status}).`;
    } finally { st.value.busy = false; }
}
const canCreate = computed(() => !!st.value.preview && st.value.canWrite && st.value.backup && st.value.pinValid && !st.value.busy && !st.value.result);
const canExport = computed(() => !!st.value.preview && !st.value.canWrite && !!st.value.branch && st.value.pinValid && !st.value.busy && !st.value.gh);
async function send(path, extra, key) {
    Object.assign(st.value, { busy: true, errors: {}, message: '', pinError: '' });
    try {
        const { res, body } = await json(`${BASE}/${path}`, { method: 'POST', headers: pinHeaders(st.value.pin), body: JSON.stringify(payload(extra)) });
        st.value.pin = '';
        if (res.ok) { st.value[key] = body; st.value.preview = null; loadRun(); return; }
        if (body.errors?.master_password) {
            st.value.pinError = body.errors.master_password[0];
            if (/set a master password first/i.test(st.value.pinError)) offerSetMasterPin();
        } else if (body.errors) st.value.errors = firstError(body.errors);
        else st.value.message = body.message ?? `Failed (${res.status}).`;
    } finally { st.value.busy = false; }
}
const createFile = () => canCreate.value && send('schema', { backup_confirmed: st.value.backup }, 'result');
const exportGithub = () => canExport.value && send('schema/github', { branch: st.value.branch }, 'gh');
async function copy() {
    try { await navigator.clipboard.writeText(st.value.gh.content); st.value.copied = true; } catch { st.value.copied = false; }
}

// ---- run migrations (applies the file here) and wait for the table ----
const started = computed(() => !!st.value.result || !!st.value.gh);
async function loadRun() {
    const r = st.value.run;
    r.loading = true;
    r.error = '';
    try {
        const { res, body } = await json(`${BASE}/pending`);
        if (res.ok) r.info = body; else r.error = `Could not load pending migrations (${res.status}).`;
    } finally { r.loading = false; }
}
const canRun = computed(() => {
    const r = st.value.run;
    return !!r.info?.pending?.length && r.backup && r.pinValid && (!r.info.destructive || r.destructive) && !r.busy && !r.result;
});
async function runMigrations() {
    const r = st.value.run;
    if (!canRun.value) return;
    Object.assign(r, { busy: true, error: '', pinError: '' });
    try {
        const { res, body } = await json(BASE, { method: 'POST', headers: pinHeaders(r.pin), body: JSON.stringify({ backup_confirmed: r.backup, destructive_confirmed: r.destructive }) });
        r.pin = '';
        if (res.status === 422 || res.status === 429) {
            if (body.errors?.master_password) {
                r.pinError = body.errors.master_password[0];
                if (/set a master password first/i.test(r.pinError)) offerSetMasterPin();
            } else r.error = Object.values(body.errors ?? {})[0]?.[0] ?? 'Check the form.';
            return;
        }
        r.result = res.ok || res.status === 500 || res.status === 409 ? body : { ok: false, output: `Request failed (${res.status}).` };
        await checkTable();
    } catch (e) {
        r.result = { ok: false, output: e.message };
    } finally { r.busy = false; }
}
const tableReady = ref(false);
async function checkTable() {
    const { res, body } = await json(`${BASE}/schema/tables`);
    if (res.ok && (body.tables ?? []).includes(st.value.table)) {
        tableReady.value = true;
        emit('created', st.value.table);
    } else {
        st.value.run.error = st.value.run.result?.ok === false ? '' : 'The table does not exist yet. If you used the GitHub link: commit it, deploy, then check again.';
        loadRun();
    }
}
watch(() => props.show, () => { tableReady.value = false; });
</script>

<template>
    <AppModal :show="show" dialog-class="ct-dialog modal-dialog-centered modal-dialog-scrollable" @close="emit('close')">
        <div class="modal-header">
            <h5 class="modal-title"><i class="bi bi-table me-1"></i> Create table</h5>
            <button type="button" class="btn-close" aria-label="Close" @click="emit('close')"></button>
        </div>
        <div class="modal-body ct-body">
            <!-- step 0: migrations must be on -->
            <div v-if="!st.enabled" class="text-center py-4">
                <i class="bi bi-shield-lock fs-1 text-muted"></i>
                <p class="mt-2 mb-1 fw-semibold">Schema changes are locked</p>
                <p class="text-muted small">Unlock them for {{ st.minutes ?? 10 }} minutes with your master password. A migration file is made; nothing changes in the database until you run it.</p>
                <div v-if="st.error" class="text-danger small mb-2">{{ st.error }}</div>
                <button type="button" class="btn btn-primary" :disabled="st.switchBusy" @click="switchOn"><span v-if="st.switchBusy" class="spinner-border spinner-border-sm me-1"></span><i class="bi bi-unlock me-1"></i>Unlock migrations</button>
            </div>

            <div v-else-if="st.loading" class="text-muted py-4 text-center">Loading…</div>

            <template v-else>
                <div v-if="st.message" class="alert alert-danger small">{{ st.message }}</div>

                <!-- steps 1-2: name, columns, preview -->
                <template v-if="!started">
                    <div v-if="!st.canWrite" class="alert alert-info small">This server cannot save files into git. Preview the change, then get a GitHub link: commit the file there, deploy it, then run it from here.</div>
                    <div class="row g-2 mb-2">
                        <div class="col-md-6">
                            <label class="form-label small mb-1">New table name</label>
                            <input v-model="st.table" class="form-control form-control-sm" placeholder="e.g. ui_demo_items" maxlength="64" autocomplete="off" />
                            <div v-if="st.errors.table" class="text-danger small">{{ st.errors.table }}</div>
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-2">
                            <thead class="table-light">
                                <tr class="small">
                                    <th>#</th><th style="min-width: 160px">Name</th><th style="min-width: 200px">Type</th><th style="min-width: 150px">Length / Values</th>
                                    <th style="min-width: 120px">Default</th><th class="text-center">Unsigned</th><th class="text-center">Null</th><th class="text-center">Index</th><th class="text-center">Unique</th>
                                    <th style="min-width: 140px">Comment</th><th></th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr class="text-muted small"><td></td><td><code>id</code></td><td>BIGINT</td><td>auto-increment, primary key</td><td colspan="7">added automatically</td></tr>
                                <tr v-for="(row, i) in st.columns" :key="i" :class="{ 'table-danger': badRow === i }">
                                    <td class="small text-muted">{{ i + 1 }}</td>
                                    <td><input v-model="row.column" class="form-control form-control-sm" placeholder="e.g. name" maxlength="40" autocomplete="off" /></td>
                                    <td><SearchSelect small :model-value="row.type" :options="typeOptions" placeholder="Type…" search-placeholder="Search types…" @update:model-value="(v) => rowType(row, v)" /></td>
                                    <td>
                                        <input v-if="typeDef(row.type)?.param === 'length'" v-model.number="row.length" type="number" min="1" max="255" class="form-control form-control-sm" placeholder="Length" />
                                        <div v-else-if="typeDef(row.type)?.param === 'decimal'" class="d-flex gap-1">
                                            <input v-model.number="row.precision" type="number" min="1" max="38" class="form-control form-control-sm" placeholder="Precision" />
                                            <input v-model.number="row.scale" type="number" min="0" max="30" class="form-control form-control-sm" placeholder="Scale" />
                                        </div>
                                        <input v-else-if="typeDef(row.type)?.param === 'values'" v-model="row.values" class="form-control form-control-sm" placeholder="open, closed" />
                                        <input v-else class="form-control form-control-sm" disabled placeholder="-" />
                                    </td>
                                    <td>
                                        <select v-if="typeDef(row.type)?.kind === 'datetime'" v-model="row.default" class="form-select form-select-sm"><option value="">None</option><option value="CURRENT_TIMESTAMP">CURRENT_TIMESTAMP</option></select>
                                        <select v-else-if="typeDef(row.type)?.kind === 'enum'" v-model="row.default" class="form-select form-select-sm"><option value="">None</option><option v-for="v in row.values.split(',').map((x) => x.trim()).filter(Boolean)" :key="v" :value="v">{{ v }}</option></select>
                                        <input v-else v-model="row.default" class="form-control form-control-sm" :disabled="!typeDef(row.type)?.default" :placeholder="typeDef(row.type)?.default ? 'None' : '-'" />
                                    </td>
                                    <td class="text-center"><input v-model="row.unsigned" class="form-check-input" type="checkbox" :disabled="!typeDef(row.type)?.unsigned" /></td>
                                    <td class="text-center"><input v-model="row.nullable" class="form-check-input" type="checkbox" /></td>
                                    <td class="text-center"><input v-model="row.col_index" class="form-check-input" type="checkbox" :disabled="!typeDef(row.type)?.index" /></td>
                                    <td class="text-center"><input v-model="row.col_unique" class="form-check-input" type="checkbox" :disabled="!typeDef(row.type)?.index" /></td>
                                    <td><input v-model="row.comment" class="form-control form-control-sm" maxlength="255" /></td>
                                    <td><button type="button" class="btn btn-sm btn-outline-danger" title="Remove" :disabled="st.columns.length <= 1" @click="dropRow(i)"><i class="bi bi-trash"></i></button></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <div v-if="st.errors.columns" class="text-danger small mb-2">{{ st.errors.columns }}</div>
                    <div class="d-flex flex-wrap align-items-center gap-3 mb-2">
                        <div class="ct-add">
                            <button type="button" class="btn btn-sm btn-outline-primary" :disabled="st.columns.length >= 30" @click="addRows(addN)"><i class="bi bi-plus-lg me-1"></i>Add</button>
                            <input v-model.number="addN" type="number" min="1" :max="30 - st.columns.length" class="form-control form-control-sm" aria-label="How many columns to add" @keydown.enter.prevent="addRows(addN)" @blur="addN = Math.max(1, Math.min(Number(addN) || 1, 30 - st.columns.length || 1))" />
                            <span class="small text-muted">{{ addN === 1 ? 'column' : 'columns' }}</span>
                        </div>
                        <div class="form-check mb-0 ms-md-3"><input id="ctTs" v-model="st.timestamps" class="form-check-input" type="checkbox" /><label class="form-check-label small" for="ctTs">Timestamps (created_at, updated_at)</label></div>
                        <div class="form-check mb-0"><input id="ctSd" v-model="st.soft_deletes" class="form-check-input" type="checkbox" /><label class="form-check-label small" for="ctSd">Soft deletes (deleted_at)</label></div>
                        <span class="small text-muted">Empty rows are ignored. Central database only.</span>
                    </div>
                    <button type="button" class="btn btn-sm btn-primary" :disabled="st.busy" @click="doPreview"><span v-if="st.busy && !st.preview" class="spinner-border spinner-border-sm me-1"></span>Preview</button>

                    <div v-if="st.preview" class="mt-3">
                        <div class="fw-semibold">{{ st.preview.summary }}</div>
                        <pre class="small border rounded p-2 mt-2 mb-2" style="white-space: pre-wrap">{{ st.preview.sql.join(';\n') }}</pre>
                        <div v-for="w in st.preview.warnings" :key="w" class="alert alert-warning small py-1 mb-1">{{ w }}</div>
                        <template v-if="st.canWrite">
                            <div class="form-check my-2"><input id="ctBackup" v-model="st.backup" class="form-check-input" type="checkbox" /><label class="form-check-label small" for="ctBackup">I have taken a database backup.</label></div>
                            <PinField v-model="st.pin" :error="st.pinError" @enter="createFile" @valid="st.pinValid = $event" />
                            <button type="button" class="btn btn-sm btn-danger mt-2" :disabled="!canCreate" @click="createFile"><span v-if="st.busy" class="spinner-border spinner-border-sm me-1"></span>Create migration file</button>
                        </template>
                        <template v-else>
                            <div class="row g-2 align-items-end my-1">
                                <div class="col-auto">
                                    <label class="form-label small mb-1" for="ctBranch">Commit to branch</label>
                                    <select id="ctBranch" v-model="st.branch" class="form-select form-select-sm"><option v-for="b in githubBranches" :key="b" :value="b">{{ b }}</option></select>
                                </div>
                            </div>
                            <PinField v-model="st.pin" :error="st.pinError" @enter="exportGithub" @valid="st.pinValid = $event" />
                            <button type="button" class="btn btn-sm btn-primary mt-2" :disabled="!canExport" @click="exportGithub"><span v-if="st.busy" class="spinner-border spinner-border-sm me-1"></span><i class="bi bi-github me-1"></i>Get GitHub links</button>
                        </template>
                    </div>
                </template>

                <!-- step 3: file made -> run migrations -> table appears -->
                <template v-else>
                    <div v-if="st.result" class="alert alert-success small">
                        <strong>Migration file created.</strong> {{ st.result.summary }}
                        <ul class="mb-1"><li v-for="f in st.result.files" :key="f"><code>{{ f }}</code></li></ul>
                        Commit and push it so other servers get the same change.
                    </div>
                    <div v-if="st.gh" class="alert alert-success small">
                        <strong>Migration ready.</strong> {{ st.gh.summary }}
                        <div v-for="l in st.gh.links" :key="l.path" class="my-2">
                            <a v-if="!l.too_long" :href="l.url" target="_blank" rel="noopener" class="btn btn-sm btn-dark"><i class="bi bi-github me-1"></i>Open in GitHub</a>
                            <span v-else class="text-warning-emphasis">File too long for a link: use the copy box below.</span>
                            <code class="ms-2">{{ l.path }}</code>
                        </div>
                        <button type="button" class="btn btn-sm btn-outline-secondary mb-2" @click="copy"><i class="bi bi-clipboard me-1"></i>{{ st.copied ? 'Copied' : 'Copy file content' }}</button>
                        <textarea class="form-control form-control-sm font-monospace" rows="6" readonly :value="st.gh.content"></textarea>
                        <ol class="mt-2 mb-0 ps-3"><li>Open the link and "Commit changes" on <code>{{ st.gh.branch }}</code>.</li><li>Deploy, then come back here and run it below.</li></ol>
                    </div>

                    <h6 class="mt-3">Run it now</h6>
                    <div v-if="st.run.loading" class="text-muted small">Checking pending migrations…</div>
                    <template v-else>
                        <p v-if="!st.run.info?.pending?.length && !st.run.result" class="text-muted small">Nothing is pending yet{{ st.gh ? ': commit and deploy the file first' : '' }}.</p>
                        <ul v-else-if="st.run.info?.pending?.length" class="small">
                            <li v-for="p in st.run.info.pending" :key="p.name ?? p"><code>{{ p.name ?? p }}</code></li>
                        </ul>
                        <div v-if="st.run.info?.pending?.length && !st.run.result">
                            <div class="form-check mb-1"><input id="ctRunBackup" v-model="st.run.backup" class="form-check-input" type="checkbox" /><label class="form-check-label small" for="ctRunBackup">I have taken a database backup.</label></div>
                            <div v-if="st.run.info.destructive" class="form-check mb-1"><input id="ctRunDestr" v-model="st.run.destructive" class="form-check-input" type="checkbox" /><label class="form-check-label small text-danger" for="ctRunDestr">I understand some pending migrations are destructive.</label></div>
                            <PinField v-model="st.run.pin" :error="st.run.pinError" @enter="runMigrations" @valid="st.run.pinValid = $event" />
                            <button type="button" class="btn btn-sm btn-danger mt-2" :disabled="!canRun" @click="runMigrations"><span v-if="st.run.busy" class="spinner-border spinner-border-sm me-1"></span>Run migrations</button>
                        </div>
                        <div v-if="st.run.error" class="text-danger small mt-2">{{ st.run.error }}</div>
                        <pre v-if="st.run.result" :class="['small border rounded p-2 mt-2 mb-2', st.run.result.ok === false ? 'text-danger' : '']" style="white-space: pre-wrap">{{ st.run.result.output ?? (st.run.result.ok ? 'Done.' : 'Failed.') }}</pre>
                        <div class="d-flex gap-2 mt-2">
                            <button type="button" class="btn btn-sm btn-outline-primary" @click="checkTable"><i class="bi bi-arrow-repeat me-1"></i>Check if the table exists</button>
                        </div>
                    </template>
                </template>
            </template>
        </div>
    </AppModal>
</template>

<style>
/* wide on desktop, full screen on tablets and phones (not scoped: the modal is teleported to body) */
.ct-dialog { max-width: min(1500px, 96vw); width: 96vw; }
.ct-dialog .modal-content { min-height: min(720px, 90vh); }
.ct-body { padding: 1.25rem 1.5rem; }
.ct-add { display: inline-flex; align-items: center; gap: .4rem; }
.ct-add input { width: 4.5rem; }
.ct-body .table td, .ct-body .table th { padding-top: .55rem; padding-bottom: .55rem; }
@media (max-width: 991.98px) {
    .ct-dialog { max-width: 100vw; width: 100vw; height: 100%; margin: 0; }
    .ct-dialog .modal-content { min-height: 100%; border-radius: 0; border: 0; }
    .ct-body { padding: 1rem; }
}
</style>
