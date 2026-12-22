<script setup>
import SmartLink from '@/Components/SmartLink.vue';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import { useRealtime } from '@/composables/useRealtime';
import { num } from '../../Components/monitorFormat.js';
import PinField from '@/Components/PinField.vue';
import SearchSelect from '@/Components/SearchSelect.vue';
import SchemaImport from '../../Components/SchemaImport.vue';
import SchemaExport from '../../Components/SchemaExport.vue';
import SchemaBackup from '../../Components/SchemaBackup.vue';
import SqlQueryTool from '../../Components/SqlQueryTool.vue';
import SchemaSearch from '../../Components/SchemaSearch.vue';
import SchemaOperations from '../../Components/SchemaOperations.vue';
import { confirmDialog, offerSetMasterPin, pinHeaders, withMasterPin } from '@/composables/useConfirm.js';

// Migrations & schema: the sensitive part of System Monitor (system super admin only). Everything done here is
// written to the Activity Logs (categories "migration" and "schema") with the user, IP and SQL.
const props = defineProps({
    env: { type: String, default: '' },
    database: { type: String, default: '' },
    canWrite: { type: Boolean, default: true },
    githubBranches: { type: Array, default: () => [] },
    canMigrate: { type: Boolean, default: true },
    migrateState: { type: Object, default: () => ({ enabled: false, until: null }) },
    history: { type: Object, default: undefined }, // deferred: undefined until loaded ({ rows, page, pages, total, per })
});

// Recent activity is paged on the server (10 / 25 / 50 per page). A new action jumps back to page 1 (newest first).
const hist = ref({ page: 1, per: 10 });
const reloadHistory = (resetPage = true) => {
    if (resetPage) hist.value.page = 1;
    router.reload({ only: ['history'], data: { hp: hist.value.page, hs: hist.value.per }, preserveScroll: true, preserveState: true });
};
const histGo = (p) => { hist.value.page = p; reloadHistory(false); };
const histPer = () => { hist.value.page = 1; reloadHistory(false); };
// Keep the locks and the pending count live while the page stays open: the socket pushes every change at once, so the poll only
// runs every 15 s without it (and once a minute as a safety net with it).
let pollN = 0;
const poll = setInterval(() => { if (connected.value && ++pollN % 4) return; loadStatus(); }, 15000);
onBeforeUnmount(() => clearInterval(poll));
const levelClass = (l) => (l === 'error' ? 'text-bg-danger' : l === 'warning' ? 'text-bg-warning' : 'text-bg-secondary');
// ---- migrations lock + Run migrations (system super admin; unlock and lock both need the master password; it locks itself after the minutes set in Settings > General) ----
const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content ?? '';
const mg = ref({ open: false, loading: false, running: false, info: null, error: '', backup: false, destructive: false, fieldError: '', result: null, showSql: false, pin: '', pinError: '', pinValid: false });
const pendingCount = ref(props.migrateState.pending ?? null);
const LOCKS = ['migrations', 'tools'];
const LOCK_INFO = {
    migrations: { label: 'Migrations', icon: 'bi-database-gear', desc: 'Schema change and Run migrations.' },
    tools: { label: 'Database tools', icon: 'bi-tools', desc: 'Import, Export, Search, SQL query, Structure and Operations.' },
};
const blankLock = (minutes = 10) => ({ enabled: false, unlocked: false, until: null, minutes });
const locks = ref({ migrations: blankLock(props.migrateState.minutes ?? 10), tools: blankLock(), ...(props.migrateState.locks ?? {}) });
const sw = ref({ error: '', busy: '' });
const nowMs = ref(Date.now());
setInterval(() => { nowMs.value = Date.now(); }, 1000);
// Open right now (the countdown is computed here from the server's expiry time, so it flips to Locked on its own at 0).
const alive = (l) => !!locks.value[l]?.until && new Date(locks.value[l].until).getTime() > nowMs.value;
const isOn = (l) => alive(l);
const migOn = computed(() => isOn('migrations'));
const toolsOn = computed(() => isOn('tools'));
const secondsLeft = (l) => (alive(l) ? Math.max(0, Math.ceil((new Date(locks.value[l].until).getTime() - nowMs.value) / 1000)) : 0);
const countdown = (l) => { const t = secondsLeft(l); return `${Math.floor(t / 60)}:${String(t % 60).padStart(2, '0')}`; };
// A lock expired (or was closed elsewhere) while a panel was open: close the panel.
watch(migOn, (on) => { if (!on) mg.value.open = false; });
function apply(l) { if (l) locks.value = { ...locks.value, ...l }; }
async function loadStatus() {
    if (!props.canMigrate || document.hidden) return;
    try {
        const res = await fetch('/settings/system-monitor/migrate/status', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!res.ok) return;
        const s = await res.json();
        apply(s.locks);
        pendingCount.value = s.pending;
    } catch { /* badge is optional */ }
}
const loadPendingCount = loadStatus;
onMounted(loadStatus);
// Live over the socket: any lock opened or closed (here or in another browser) arrives at once.
const page = usePage();
const { connected } = useRealtime(computed(() => page.props.realtime?.monitorChannel), '.DbLocksChanged', (d) => { apply(d?.locks); loadStatus(); }, { debounce: 0 });
// Unlocking and locking both need the master password (asked in a dialog; a wrong one asks again).
async function setLock(lock, on) {
    const info = LOCK_INFO[lock];
    sw.value.busy = lock;
    sw.value.error = '';
    // Returns the master-password error text (so the dialog asks again), or null when this try is finished.
    const send = async (pin) => {
        try {
            const res = await fetch('/settings/system-monitor/migrate/lock', {
                method: 'POST', credentials: 'same-origin',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf(), ...(pin ? pinHeaders(pin) : {}) },
                body: JSON.stringify({ lock, on }),
            });
            const body = await res.json().catch(() => ({}));
            if (res.status === 422 || res.status === 429) {
                if (body.errors?.master_password) return body.errors.master_password[0];
                sw.value.error = Object.values(body.errors ?? {})[0]?.[0] ?? (res.status === 429 ? 'Too many attempts, wait a minute.' : 'Check the request.');
                return null;
            }
            if (!res.ok) { sw.value.error = body.message || `Failed (${res.status}).`; return null; }
            apply(body.locks);
            loadStatus();
            reloadHistory();
            return null;
        } catch (e) {
            sw.value.error = e.message;
            return null;
        }
    };
    try {
        const m = locks.value[lock].minutes;
        if (on) await withMasterPin({ title: `Unlock ${info.label} for ${m} minutes?`, message: `${info.desc} It locks again by itself after ${m} minutes (Settings > General).`, confirmText: 'Unlock', tone: 'danger' }, send);
        else await withMasterPin({ title: `Lock ${info.label} now?`, message: `${info.label} locks until you unlock it again with the master password.`, confirmText: 'Lock', tone: 'warning' }, send);
    } finally {
        sw.value.busy = '';
    }
}
// The tile that is open decides which lock its panel needs.
const tileLock = computed(() => (tool.value === 'schema' ? 'migrations' : 'tools'));
const tileOn = computed(() => (tool.value === 'schema' ? migOn.value : toolsOn.value));
async function openMigrate() {
    Object.assign(mg.value, { open: true, loading: true, running: false, info: null, error: '', backup: false, destructive: false, fieldError: '', result: null, showSql: false, pin: '', pinError: '' });
    try {
        const res = await fetch('/settings/system-monitor/migrate/pending', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!res.ok) throw new Error(res.status === 429 ? 'Too many attempts, wait a minute.' : `Could not load pending migrations (${res.status}).`);
        mg.value.info = await res.json();
        pendingCount.value = mg.value.info.pending.length;
    } catch (e) {
        mg.value.error = e.message;
    } finally {
        mg.value.loading = false;
    }
}
const canRun = computed(() => !!mg.value.info?.pending.length && mg.value.backup
    && mg.value.pinValid
    && (!mg.value.info.destructive || mg.value.destructive) && !mg.value.running && !mg.value.result);
// The master password is typed inside this modal (PinField); a wrong one shows its message under the box
// (attempts left / lock countdown) and the modal stays open.
async function runMigrate() {
    if (!canRun.value) return;
    mg.value.running = true;
    mg.value.fieldError = '';
    mg.value.pinError = '';
    try {
        const res = await fetch('/settings/system-monitor/migrate', {
            method: 'POST', credentials: 'same-origin',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf(), ...pinHeaders(mg.value.pin) },
            body: JSON.stringify({ backup_confirmed: mg.value.backup, destructive_confirmed: mg.value.destructive }),
        });
        const body = await res.json().catch(() => ({}));
        if (res.status === 422 || res.status === 429) {
            mg.value.pin = '';
            if (body.errors?.master_password) {
                mg.value.pinError = body.errors.master_password[0];
                if (/set a master password first/i.test(mg.value.pinError)) offerSetMasterPin();
            } else {
                mg.value.fieldError = Object.values(body.errors ?? {})[0]?.[0] ?? 'Check the form.';
            }
            return;
        }
        mg.value.result = res.ok || res.status === 500 || res.status === 409
            ? body
            : { ok: false, output: `Request failed (${res.status}).`, ran: [] };
        mg.value.pin = '';
        loadPendingCount();
        reloadHistory();
    } catch (e) {
        mg.value.result = { ok: false, output: e.message, ran: [] };
    } finally {
        mg.value.running = false;
    }
}

// ---- schema change: writes a migration file (never runs SQL); "Run migrations" above applies it ----
const blankForm = () => ({ operation: 'add_column', timestamps: true, soft_deletes: false, table: '', column: '', type: 'varchar', length: 255, precision: 12, scale: 2, values: '', unsigned: false, col_index: false, col_unique: false, nullable: true, default: '', comment: '', columns: [], unique: false, index: '', confirm: false, confirm_name: '', to: '' });
const sc = ref({ open: false, loading: false, busy: false, tables: [], canWrite: true, types: [], info: null, form: blankForm(), errors: {}, message: '', preview: null, result: null, backup: false, pin: '', pinError: '', pinValid: false, branch: props.githubBranches[0] ?? '', gh: null, copied: false });
// Create new table: one row per column (same fields and rules as "Add column", checked again on the server).
const blankCol = () => ({ column: '', type: 'varchar', length: 255, precision: 12, scale: 2, values: '', unsigned: false, col_index: false, col_unique: false, nullable: true, default: '', comment: '' });
const scIsCreate = computed(() => sc.value.form.operation === 'create_table');
// Create table and Add column share one grid (a row per column); the grid rows live in form.columns.
const scIsGrid = computed(() => ['create_table', 'add_column'].includes(sc.value.form.operation));
const rowsFor = (op) => (['create_table', 'add_column'].includes(op) ? [blankCol()] : []);
const typeDefOf = (type) => sc.value.types.find((t) => t.value === type) ?? null;
function scOpChange() {
    const f = sc.value.form;
    sc.value.preview = null; sc.value.gh = null; sc.value.errors = {};
    f.columns = rowsFor(f.operation);
    if (f.operation === 'create_table') { sc.value.info = null; f.table = ''; }
}
const scAddRows = (n = 1) => { const c = sc.value.form.columns; for (let i = 0; i < n && c.length < 30; i++) c.push(blankCol()); };
// Untouched rows are not sent; sentIndex keeps their grid position so a server error "Column N" can mark the right row.
const rowIsBlank = (r) => !String(r.column).trim() && !String(r.default).trim() && !String(r.comment).trim();
const sentIndex = ref([]);
function scPayload(extra = {}) {
    const f = sc.value.form;
    if (!scIsGrid.value) return { ...f, ...extra };
    const idx = f.columns.map((r, i) => i).filter((i) => !rowIsBlank(f.columns[i]));
    sentIndex.value = idx;
    return { ...f, columns: idx.map((i) => f.columns[i]), ...extra };
}
const scBadRow = computed(() => {
    const m = /^Column (\d+):/.exec(sc.value.errors.columns ?? '');
    return m ? sentIndex.value[Number(m[1]) - 1] ?? -1 : -1;
});
// A row with something typed in it asks first; an empty row goes at once.
async function scDropRow(i) {
    const row = sc.value.form.columns[i];
    if (!rowIsBlank(row)) {
        const ok = await confirmDialog({ title: 'Remove this column?', message: `Row ${i + 1}${String(row.column).trim() ? ' (' + String(row.column).trim() + ')' : ''} has values. Remove it from the form?`, confirmText: 'Remove', tone: 'danger' });
        if (!ok) return;
    }
    sc.value.form.columns.splice(i, 1);
}
function scRowType(row, v) {
    row.type = v;
    const d = typeDefOf(v);
    if (!d?.default) row.default = '';
    if (!d?.unsigned) row.unsigned = false;
    if (!d?.index) { row.col_index = false; row.col_unique = false; }
    if (d?.kind === 'datetime' && row.default !== 'CURRENT_TIMESTAMP') row.default = '';
}
const scJson = async (url, opt = {}) => {
    const res = await fetch(url, { credentials: 'same-origin', ...opt, headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf(), ...(opt.headers ?? {}) } });
    return { res, body: await res.json().catch(() => ({})) };
};
async function openSchema() {
    Object.assign(sc.value, { open: true, loading: true, info: null, form: blankForm(), errors: {}, message: '', preview: null, result: null, backup: false, pin: '', pinError: '', gh: null, copied: false });
    try {
        const { res, body } = await scJson('/settings/system-monitor/migrate/schema/tables');
        if (!res.ok) throw new Error(res.status === 404 ? 'Unlock migrations first.' : `Could not load tables (${res.status}).`);
        Object.assign(sc.value, { tables: body.tables, tableRows: body.table_rows ?? {}, canWrite: body.can_write, types: body.types });
        sc.value.form.columns = rowsFor(sc.value.form.operation);
    } catch (e) {
        sc.value.message = e.message;
    } finally {
        sc.value.loading = false;
    }
}
async function scPickTable() {
    const f = sc.value.form;
    sc.value.info = null; sc.value.preview = null; sc.value.result = null; sc.value.gh = null; sc.value.errors = {};
    Object.assign(f, { column: '', columns: rowsFor(f.operation), index: '', to: '', confirm: false, confirm_name: '' });
    if (!f.table) return;
    const { res, body } = await scJson('/settings/system-monitor/migrate/schema/table?table=' + encodeURIComponent(f.table));
    if (res.ok) sc.value.info = body; else sc.value.message = body.message ?? `Failed (${res.status}).`;
}
// "Import structure" hands over a parsed CREATE TABLE: open the dialog on Create table and fill it, then the usual preview / file / GitHub flow runs.
async function useStructure(form) {
    if (sc.value.loading) return;
    tool.value = 'schema';
    await openSchema();
    const f = sc.value.form;
    Object.assign(f, { operation: 'create_table', table: form.table, timestamps: !!form.timestamps, soft_deletes: !!form.soft_deletes });
    f.columns = form.columns.map((c) => ({ ...blankCol(), ...c }));
    sc.value.preview = null; sc.value.errors = {};
    document.getElementById('sc-card')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
}
// Searchable pickers (SearchSelect): table name with its approximate size, and the MySQL type list like phpMyAdmin.
const scTableOptions = computed(() => sc.value.tables.map((t) => ({ value: t, label: sc.value.tableRows?.[t] != null ? `${t}  (~${num(sc.value.tableRows[t])} rows)` : t })));
const scTypeOptions = computed(() => sc.value.types.map((t) => ({ value: t.value, label: `${t.label}  ·  ${t.group}` })));
const scTypeDef = computed(() => sc.value.types.find((t) => t.value === sc.value.form.type) ?? null);
function scPickType(v) {
    const f = sc.value.form;
    f.type = v;
    const d = sc.value.types.find((t) => t.value === v);
    if (!d?.default) f.default = '';
    if (!d?.unsigned) f.unsigned = false;
    if (!d?.index) { f.col_index = false; f.col_unique = false; }
    if (d?.kind === 'datetime' && f.default !== 'CURRENT_TIMESTAMP') f.default = '';
}
function scSetTable(v) { sc.value.form.table = v; scPickTable(); }
const scColumns = computed(() => Object.entries(sc.value.info?.columns ?? {}).map(([name, c]) => ({ name, ...c })));
const scIndexable = computed(() => scColumns.value.filter((c) => !/text|blob|json/i.test(c.type)));
const scDropIsUnique = computed(() => !!scIndexes.value.find((i) => i.name === sc.value.form.index)?.unique);
const scIndexes = computed(() => Object.entries(sc.value.info?.indexes ?? {}).filter(([, i]) => !i.primary).map(([name, i]) => ({ name, ...i })));
// Existing indexes of the chosen table (PRIMARY included) and which index names cover each column.
const scAllIndexes = computed(() => Object.entries(sc.value.info?.indexes ?? {}).map(([name, i]) => ({ name, ...i })));
const scIndexedBy = computed(() => {
    const m = {};
    for (const i of scAllIndexes.value) i.columns.forEach((c, pos) => { (m[c] ??= []).push(pos === 0 ? i.name : `${i.name} (#${pos + 1})`); });
    return m;
});
// A stale "already exists" message must not stay after the selection changed.
// New-table rows: any edit makes the old preview stale.
watch(() => (scIsGrid.value ? JSON.stringify([sc.value.form.table, sc.value.form.columns, sc.value.form.timestamps, sc.value.form.soft_deletes]) : null), () => { sc.value.preview = null; sc.value.gh = null; });
watch(() => [sc.value.form.columns.slice(), sc.value.form.unique, sc.value.form.index, sc.value.form.operation], () => { sc.value.errors = {}; sc.value.preview = null; sc.value.gh = null; });
function scBody() { return JSON.stringify(scPayload()); }
async function scPreview() {
    Object.assign(sc.value, { busy: true, errors: {}, message: '', preview: null, result: null, gh: null, copied: false });
    try {
        const { res, body } = await scJson('/settings/system-monitor/migrate/schema/preview', { method: 'POST', body: scBody() });
        if (res.ok) sc.value.preview = body;
        else if (body.errors) sc.value.errors = Object.fromEntries(Object.entries(body.errors).map(([k, v]) => [k, v[0]]));
        else sc.value.message = `Failed (${res.status}).`;
    } finally { sc.value.busy = false; }
}
const scCanCreate = computed(() => !!sc.value.preview && sc.value.canWrite && sc.value.backup && sc.value.pinValid && !sc.value.busy && !sc.value.result);
async function scCreate() {
    if (!scCanCreate.value) return;
    Object.assign(sc.value, { busy: true, errors: {}, message: '', pinError: '' });
    try {
        const { res, body } = await scJson('/settings/system-monitor/migrate/schema', { method: 'POST', headers: pinHeaders(sc.value.pin), body: JSON.stringify(scPayload({ backup_confirmed: sc.value.backup })) });
        sc.value.pin = '';
        if (res.ok) { sc.value.result = body; sc.value.preview = null; loadStatus(); reloadHistory(); return; }
        if (body.errors?.master_password) {
            sc.value.pinError = body.errors.master_password[0];
            if (/set a master password first/i.test(sc.value.pinError)) offerSetMasterPin();
        } else if (body.errors) sc.value.errors = Object.fromEntries(Object.entries(body.errors).map(([k, v]) => [k, v[0]]));
        else sc.value.message = body.message ?? `Failed (${res.status}).`;
    } finally { sc.value.busy = false; }
}
// Server mode (no file can be written here): get GitHub "new file" links with the migration pre-filled.
const scCanExport = computed(() => !!sc.value.preview && !sc.value.canWrite && !!sc.value.branch && sc.value.pinValid && !sc.value.busy && !sc.value.gh);
async function scExport() {
    if (!scCanExport.value) return;
    Object.assign(sc.value, { busy: true, errors: {}, message: '', pinError: '' });
    try {
        const { res, body } = await scJson('/settings/system-monitor/migrate/schema/github', { method: 'POST', headers: pinHeaders(sc.value.pin), body: JSON.stringify(scPayload({ branch: sc.value.branch })) });
        sc.value.pin = '';
        if (res.ok) { sc.value.gh = body; sc.value.preview = null; reloadHistory(); return; }
        if (body.errors?.master_password) {
            sc.value.pinError = body.errors.master_password[0];
            if (/set a master password first/i.test(sc.value.pinError)) offerSetMasterPin();
        } else if (body.errors) sc.value.errors = Object.fromEntries(Object.entries(body.errors).map(([k, v]) => [k, v[0]]));
        else sc.value.message = body.message ?? `Failed (${res.status}).`;
    } finally { sc.value.busy = false; }
}
async function scCopy() {
    try { await navigator.clipboard.writeText(sc.value.gh.content); sc.value.copied = true; } catch { sc.value.copied = false; }
}

onMounted(() => { if (migOn.value && tool.value === 'schema') openSchema(); });
const TOOLS = [
    { key: 'schema', icon: 'bi-table', color: '#2563eb', title: 'Schema change', sub: 'Create / alter table' },
    { key: 'import', icon: 'bi-box-arrow-in-down', color: '#059669', title: 'Import structure', sub: 'From CREATE TABLE SQL' },
    { key: 'export', icon: 'bi-box-arrow-up', color: '#ea580c', title: 'Export table', sub: 'Structure / CSV / SQL' },
    { key: 'backup', icon: 'bi-hdd-stack', color: '#0891b2', title: 'Backup', sub: 'Full DB export + plan' },
    { key: 'search', icon: 'bi-search', color: '#db2777', title: 'Search', sub: 'Filter rows by column' },
    { key: 'query', icon: 'bi-terminal', color: '#7c3aed', title: 'SQL query', sub: 'SELECT + delete rows' },
    { key: 'structure', icon: 'bi-layout-text-sidebar-reverse', color: '#0d9488', title: 'Structure', sub: 'Columns / change / drop' },
    { key: 'ops', icon: 'bi-gear', color: '#0891b2', title: 'Operations', sub: 'Rename / copy / empty / drop' },
];
const tool = ref((() => { try { const v = sessionStorage.getItem('schema:tool'); return TOOLS.some((t) => t.key === v) ? v : 'schema'; } catch (e) { return 'schema'; } })());
const showActivity = ref(false);
watch(tool, (v) => { try { sessionStorage.setItem('schema:tool', v); } catch (e) { /* ignore */ } });
watch([tool, migOn], ([t, on]) => { if (t === 'schema' && on) { if (!sc.value.open) openSchema(); } else sc.value.open = false; });
</script>

<template>
    <div class="container-fluid py-3">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
            <div>
                <h4 class="mb-0"><i class="bi bi-shield-lock me-2"></i>Migrations &amp; schema</h4>
                <div class="small text-muted mt-1">Changes the live database structure. Every step is recorded in the Activity Logs with your name, IP and the SQL.</div>
            </div>
            <div class="d-flex align-items-center gap-2">
                <span class="badge rounded-pill px-3 py-2 fw-semibold" :class="migOn || toolsOn ? 'text-bg-success' : 'text-bg-secondary'" :title="migOn || toolsOn ? 'Something is unlocked; it locks again automatically' : 'Everything is locked: unlock Migrations or Database tools with the master password'">
                    <i class="bi me-1" :class="migOn || toolsOn ? 'bi-unlock-fill' : 'bi-lock-fill'"></i>{{ migOn && toolsOn ? 'Both unlocked' : migOn ? 'Migrations unlocked' : toolsOn ? 'Tools unlocked' : 'Locked' }}
                </span>
                <Link href="/settings/system-monitor/database" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-left"></i> Back to Database</Link>
            </div>
        </div>

        <div class="alert mb-3" :class="env === 'production' ? 'alert-danger' : 'alert-warning'">
            Database <strong>{{ database }}</strong> &middot; environment <strong>{{ env }}</strong>
            <span v-if="!canWrite"> &middot; this server cannot save files into git: get the migration through "Open in GitHub", deploy it, then run it here.</span>
        </div>
        <div class="card mb-3"><div class="card-body">
            <div class="lk-list">
                <div v-for="l in LOCKS" :key="l" class="lk-row">
                    <span class="lk-ic" :class="{ on: isOn(l) }"><i class="bi" :class="isOn(l) ? 'bi-unlock-fill' : 'bi-lock-fill'"></i></span>
                    <div class="lk-body">
                        <div class="fw-bold"><i class="bi me-1 text-muted" :class="LOCK_INFO[l].icon"></i>{{ LOCK_INFO[l].label }}
                            <span class="lk-state" :class="{ on: isOn(l) }">{{ isOn(l) ? 'Unlocked' : 'Locked' }}</span>
                            <span v-if="isOn(l)" class="lk-time" :class="{ low: secondsLeft(l) <= 60 }" :title="`Locks again by itself (set to ${locks[l].minutes} min in Settings > General)`"><i class="bi bi-hourglass-split me-1"></i>{{ countdown(l) }}</span>
                            <span v-if="l === 'migrations' && migOn && pendingCount !== null" class="badge ms-1" :class="pendingCount ? 'text-bg-warning' : 'text-bg-success'">{{ pendingCount }} pending</span>
                        </div>
                        <div class="small text-muted">{{ LOCK_INFO[l].desc }}<template v-if="!isOn(l)"> Unlock gives {{ locks[l].minutes }} min.</template></div>
                    </div>
                    <button v-if="l === 'migrations' && migOn" type="button" class="btn btn-sm btn-outline-danger" @click="openMigrate"><i class="bi bi-play-circle me-1"></i>Run migrations</button>
                    <button type="button" class="btn btn-sm" :class="isOn(l) ? 'btn-outline-secondary' : 'btn-primary'" :disabled="!!sw.busy" @click="setLock(l, !isOn(l))"><i class="bi me-1" :class="isOn(l) ? 'bi-lock' : 'bi-unlock'"></i>{{ isOn(l) ? 'Lock' : 'Unlock' }}</button>
                </div>
            </div>
            <div v-if="sw.error" class="text-danger small mt-2">{{ sw.error }}</div>
        </div></div>

        <!-- Schema change (system super admin): writes a migration file, never runs SQL. Needs migrations unlocked. -->
        <!-- Database tools: one card, four action tiles, only the chosen tool's panel is shown. -->
        <div class="card mb-3"><div class="card-body">
            <h6 class="fw-bold mb-3"><i class="bi bi-tools me-1"></i>Database tools</h6>
            <div class="pt-bar" role="tablist">
                <button v-for="t in TOOLS" :key="t.key" type="button" role="tab" class="pt" :class="{ on: tool === t.key }" :style="{ '--tc': t.color }" :title="t.sub" :aria-selected="tool === t.key" @click="tool = t.key">
                    <span class="pt-ic"><i class="bi" :class="t.icon"></i></span>
                    <span class="pt-tx"><b>{{ t.title }}</b><small>{{ t.sub }}</small></span>
                </button>
                <button type="button" class="pt-act" :class="{ on: showActivity }" :title="showActivity ? 'Hide activity' : 'Show activity'" :aria-label="showActivity ? 'Hide activity' : 'Show activity'" :aria-pressed="showActivity" @click="showActivity = !showActivity"><i class="bi" :class="showActivity ? 'bi-eye-slash' : 'bi-eye'"></i></button>
            </div>
            <div v-if="!tileOn" class="tl-lock mt-3">
                <span><i class="bi bi-lock me-1"></i>Locked: unlock {{ LOCK_INFO[tileLock].label }} to use {{ tool === 'schema' ? 'Schema change' : 'these tools' }}.</span>
                <button type="button" class="btn btn-sm btn-outline-primary" :disabled="!!sw.busy" @click="setLock(tileLock, true)"><i class="bi bi-unlock me-1"></i>Unlock {{ LOCK_INFO[tileLock].label }}</button>
            </div>
            <template v-else>
                <div v-if="tool === 'schema'" class="tl-intro">Create a table, add a column or index, or drop an index. {{ canWrite ? 'Creates a migration file: commit and push it.' : 'Gives you the migration file to commit through GitHub.' }}</div>
                <div v-if="tool === 'import'" class="mt-3"><SchemaImport :enabled="toolsOn" @use="useStructure" /></div>
                <div v-if="tool === 'export'" class="mt-3"><SchemaExport :enabled="toolsOn" /></div>
                <div v-if="tool === 'backup'" class="mt-3"><SchemaBackup :enabled="toolsOn" /></div>
                <div v-if="tool === 'search'" class="mt-3"><SchemaSearch :enabled="toolsOn" /></div>
                <div v-if="tool === 'query'" class="mt-3"><SqlQueryTool :enabled="toolsOn" /></div>
                <div v-if="tool === 'structure'" class="mt-3"><SchemaOperations part="structure" :enabled="toolsOn" @done="reloadHistory()" /></div>
                <div v-if="tool === 'ops'" class="mt-3"><SchemaOperations part="ops" :enabled="toolsOn" @done="reloadHistory()" /></div>
            </template>
        </div></div>

        <!-- Schema change (system super admin): writes a migration file, never runs SQL. -->
        <div v-if="tool === 'schema' && migOn" id="sc-card" class="card mb-3"><div class="card-body">
            <div v-if="sc.open">
                <div v-if="sc.loading" class="text-muted">Loading…</div>
                <template v-else>
                    <div v-if="!sc.canWrite" class="alert alert-info small">This server cannot save files into git. Preview the change, then get a GitHub link: commit the file there, deploy it, then run it from "Run migrations".</div>
                    <div v-if="sc.message" class="alert alert-danger small">{{ sc.message }}</div>
                    <div class="row g-2">
                        <div v-if="scIsCreate" class="col-md-6">
                            <label class="form-label small mb-1">New table name</label>
                            <input v-model="sc.form.table" class="form-control form-control-sm" placeholder="e.g. ui_demo_items" maxlength="64" autocomplete="off" />
                            <div v-if="sc.errors.table" class="text-danger small">{{ sc.errors.table }}</div>
                        </div>
                        <div v-else class="col-md-6">
                            <label class="form-label small mb-1">Table</label>
                            <SearchSelect small :model-value="sc.form.table" :options="scTableOptions" placeholder="Choose a table…" search-placeholder="Search tables…" :invalid="!!sc.errors.table" @update:model-value="scSetTable" />
                            <div v-if="sc.errors.table" class="text-danger small">{{ sc.errors.table }}</div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small mb-1">What to do</label>
                            <select v-model="sc.form.operation" class="form-select form-select-sm" @change="scOpChange">
                                <option value="create_table">Create new table</option>
                                <option value="add_column">Add column</option>
                                <option value="add_index">Add index</option>
                                <option value="drop_index">Drop index</option>
                            </select>
                        </div>
                    </div>

                    <!-- Create table / Add column: a phpMyAdmin-like grid, one line per column; for a new table id is automatic -->
                    <div v-if="scIsGrid && (scIsCreate || sc.info)" class="mt-2">
                        <!-- table-responsive-xl: scrolls sideways only below 1200px; above it the type dropdown is not clipped -->
                        <div class="table-responsive-xl">
                            <table class="table table-sm align-middle mb-2 sc-grid">
                                <thead class="table-light">
                                    <tr class="small">
                                        <th>#</th><th style="min-width: 150px">Name</th><th style="min-width: 190px">Type</th><th style="min-width: 150px">Length / Values</th>
                                        <th style="min-width: 130px">Default</th><th class="text-center">UNSIGNED</th><th class="text-center">Null</th><th class="text-center">INDEX</th><th class="text-center">UNIQUE</th>
                                        <th style="min-width: 160px">Comment</th><th></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-if="scIsCreate" class="text-muted small">
                                        <td></td><td><code>id</code></td><td>BIGINT</td><td>auto-increment, primary key</td><td colspan="7">added automatically</td>
                                    </tr>
                                    <tr v-for="(row, i) in sc.form.columns" :key="i" :class="{ 'table-danger': scBadRow === i }">
                                        <td class="small text-muted">{{ i + 1 }}</td>
                                        <td><input v-model="row.column" class="form-control form-control-sm" placeholder="e.g. name" maxlength="40" autocomplete="off" /></td>
                                        <td><SearchSelect small :model-value="row.type" :options="scTypeOptions" placeholder="Type…" search-placeholder="Search types…" @update:model-value="(v) => scRowType(row, v)" /></td>
                                        <td>
                                            <input v-if="typeDefOf(row.type)?.param === 'length'" v-model.number="row.length" type="number" min="1" max="255" class="form-control form-control-sm" placeholder="Length" />
                                            <div v-else-if="typeDefOf(row.type)?.param === 'decimal'" class="d-flex gap-1">
                                                <input v-model.number="row.precision" type="number" min="1" max="38" class="form-control form-control-sm" placeholder="Precision" title="Precision" />
                                                <input v-model.number="row.scale" type="number" min="0" max="30" class="form-control form-control-sm" placeholder="Scale" title="Scale" />
                                            </div>
                                            <input v-else-if="typeDefOf(row.type)?.param === 'values'" v-model="row.values" class="form-control form-control-sm" placeholder="open, closed" />
                                            <input v-else class="form-control form-control-sm" disabled placeholder="-" />
                                        </td>
                                        <td>
                                            <select v-if="typeDefOf(row.type)?.kind === 'datetime'" v-model="row.default" class="form-select form-select-sm"><option value="">None</option><option value="CURRENT_TIMESTAMP">CURRENT_TIMESTAMP</option></select>
                                            <select v-else-if="typeDefOf(row.type)?.kind === 'enum'" v-model="row.default" class="form-select form-select-sm"><option value="">None</option><option v-for="v in row.values.split(',').map((x) => x.trim()).filter(Boolean)" :key="v" :value="v">{{ v }}</option></select>
                                            <input v-else v-model="row.default" class="form-control form-control-sm" :disabled="!typeDefOf(row.type)?.default" :placeholder="typeDefOf(row.type)?.default ? 'None' : '-'" />
                                        </td>
                                        <td class="text-center"><input v-model="row.unsigned" class="form-check-input" type="checkbox" :disabled="!typeDefOf(row.type)?.unsigned" /></td>
                                        <td class="text-center"><input v-model="row.nullable" class="form-check-input" type="checkbox" /></td>
                                        <td class="text-center"><input v-model="row.col_index" class="form-check-input" type="checkbox" :disabled="!typeDefOf(row.type)?.index" /></td>
                                        <td class="text-center"><input v-model="row.col_unique" class="form-check-input" type="checkbox" :disabled="!typeDefOf(row.type)?.index" /></td>
                                        <td><input v-model="row.comment" class="form-control form-control-sm" maxlength="255" /></td>
                                        <td><button type="button" class="btn btn-sm btn-outline-danger" title="Remove" :disabled="sc.form.columns.length <= 1" @click="scDropRow(i)"><i class="bi bi-trash"></i></button></td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                        <div v-if="sc.errors.columns" class="text-danger small mb-2">{{ sc.errors.columns }}</div>
                        <div class="d-flex flex-wrap align-items-center gap-3 mb-2">
                            <button type="button" class="btn btn-sm btn-outline-primary" :disabled="sc.form.columns.length >= 30" @click="scAddRows(1)"><i class="bi bi-plus-lg me-1"></i>Add column</button>
                            <button type="button" class="btn btn-sm btn-outline-secondary" :disabled="sc.form.columns.length >= 30" @click="scAddRows(4)">Add 4 columns</button>
                            <div v-if="scIsCreate" class="form-check mb-0 ms-md-3"><input id="scTs" v-model="sc.form.timestamps" class="form-check-input" type="checkbox" /><label class="form-check-label small" for="scTs">Timestamps (created_at, updated_at)</label></div>
                            <div v-if="scIsCreate" class="form-check mb-0"><input id="scSd" v-model="sc.form.soft_deletes" class="form-check-input" type="checkbox" /><label class="form-check-label small" for="scSd">Soft deletes (deleted_at)</label></div>
                            <span class="small text-muted">Empty rows are ignored.{{ scIsCreate ? ' Central database only.' : '' }}</span>
                        </div>
                        <button type="button" class="btn btn-sm btn-primary" :disabled="sc.busy" @click="scPreview">Preview</button>
                    </div>
                    <div v-if="sc.info" class="row g-2 mt-1">
                        <template v-if="sc.form.operation === 'add_index'">
                            <div class="col-12">
                                <label class="form-label small mb-1">Existing indexes on {{ sc.form.table }}</label>
                                <div class="table-responsive mb-2">
                                    <table class="table table-sm align-middle mb-0 small">
                                        <thead><tr><th>Index</th><th>Columns (in order)</th><th>Type</th></tr></thead>
                                        <tbody>
                                            <tr v-for="i in scAllIndexes" :key="i.name">
                                                <td><code>{{ i.name }}</code></td>
                                                <td><span v-for="(c, n) in i.columns" :key="c" class="badge text-bg-light border me-1">{{ n + 1 }}. {{ c }}</span></td>
                                                <td><span v-if="i.primary" class="badge text-bg-dark">primary</span><span v-else-if="i.unique" class="badge text-bg-info">unique</span><span v-else class="badge text-bg-secondary">index</span></td>
                                            </tr>
                                            <tr v-if="!scAllIndexes.length"><td colspan="3" class="text-muted">No index on this table yet.</td></tr>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                            <div class="col-12"><label class="form-label small mb-1">Columns for the new index (1 to 4, in order of selection)</label>
                                <div class="d-flex flex-wrap gap-3">
                                    <div v-for="c in scIndexable" :key="c.name" class="form-check">
                                        <input :id="'scc' + c.name" v-model="sc.form.columns" :value="c.name" class="form-check-input" type="checkbox" />
                                        <label class="form-check-label small" :for="'scc' + c.name">{{ c.name }} <span class="text-muted">{{ c.type }}</span>
                                            <span v-if="scIndexedBy[c.name]" class="badge text-bg-success ms-1" :title="'Already in: ' + scIndexedBy[c.name].join(', ')">indexed</span></label>
                                    </div>
                                </div>
                                <div v-if="sc.errors.columns" class="text-danger small">{{ sc.errors.columns }}</div></div>
                            <div class="col-12"><div class="form-check"><input id="scUniq" v-model="sc.form.unique" class="form-check-input" type="checkbox" /><label class="form-check-label small" for="scUniq">Unique (fails if duplicates exist)</label></div></div>
                        </template>

                        <template v-else-if="sc.form.operation === 'drop_index'">
                            <div class="col-md-6"><label class="form-label small mb-1">Index</label>
                                <select v-model="sc.form.index" class="form-select form-select-sm">
                                    <option value="">Choose…</option>
                                    <option v-for="i in scIndexes" :key="i.name" :value="i.name">{{ i.name }} ({{ i.columns.join(', ') }}){{ i.unique ? ' unique' : '' }}</option>
                                </select>
                                <div v-if="sc.errors.index" class="text-danger small">{{ sc.errors.index }}</div></div>
                            <div class="col-12"><div class="form-check"><input id="scDrop" v-model="sc.form.confirm" class="form-check-input" type="checkbox" /><label class="form-check-label small text-danger" for="scDrop">I know queries that use this index can become slow.</label></div>
                                <div v-if="sc.errors.confirm" class="text-danger small">{{ sc.errors.confirm }}</div></div>
                            <!-- A UNIQUE index is a data rule: its name must be typed to drop it -->
                            <div v-if="scDropIsUnique" class="col-md-6">
                                <div class="alert alert-danger small py-2 mb-2">This is a <strong>UNIQUE</strong> index. Dropping it removes the uniqueness rule: duplicate values can be inserted afterwards.</div>
                                <label class="form-label small mb-1">Type the index name to confirm</label>
                                <input v-model="sc.form.confirm_name" class="form-control form-control-sm" :placeholder="sc.form.index" autocomplete="off" />
                                <div v-if="sc.errors.confirm_name" class="text-danger small">{{ sc.errors.confirm_name }}</div>
                            </div>
                        </template>

                        <div v-if="!scIsGrid" class="col-12"><button type="button" class="btn btn-sm btn-primary" :disabled="sc.busy" @click="scPreview">Preview</button></div>
                    </div>

                    <div v-if="sc.preview" class="mt-3">
                        <div class="fw-semibold">{{ sc.preview.summary }}</div>
                        <pre class="small border rounded p-2 mt-2 mb-2" style="white-space: pre-wrap">{{ sc.preview.sql.join(';\n') }}</pre>
                        <div v-for="w in sc.preview.warnings" :key="w" class="alert alert-warning small py-1 mb-1">{{ w }}</div>
                        <template v-if="sc.canWrite">
                            <div class="form-check my-2"><input id="scBackup" v-model="sc.backup" class="form-check-input" type="checkbox" /><label class="form-check-label small" for="scBackup">I have taken a database backup.</label></div>
                            <PinField v-model="sc.pin" :error="sc.pinError" @enter="scCreate" @valid="sc.pinValid = $event" />
                            <button type="button" class="btn btn-sm btn-danger mt-2" :disabled="!scCanCreate" @click="scCreate"><span v-if="sc.busy" class="spinner-border spinner-border-sm me-1"></span>Create migration file</button>
                            <div v-if="sc.errors.backup_confirmed" class="text-danger small mt-1">{{ sc.errors.backup_confirmed }}</div>
                        </template>
                        <template v-else>
                            <div class="row g-2 align-items-end my-1">
                                <div class="col-auto">
                                    <label class="form-label small mb-1" for="scBranch">Commit to branch</label>
                                    <select id="scBranch" v-model="sc.branch" class="form-select form-select-sm"><option v-for="b in githubBranches" :key="b" :value="b">{{ b }}</option></select>
                                </div>
                            </div>
                            <PinField v-model="sc.pin" :error="sc.pinError" @enter="scExport" @valid="sc.pinValid = $event" />
                            <button type="button" class="btn btn-sm btn-primary mt-2" :disabled="!scCanExport" @click="scExport"><span v-if="sc.busy" class="spinner-border spinner-border-sm me-1"></span><i class="bi bi-github me-1"></i>Get GitHub links</button>
                        </template>
                    </div>

                    <!-- Server mode result: real links (no popup blocker) + a copy box. Nothing was written to disk. -->
                    <div v-if="sc.gh" class="alert alert-success small mt-3 mb-0">
                        <strong>Migration ready.</strong> {{ sc.gh.summary }}
                        <div v-for="l in sc.gh.links" :key="l.path" class="my-2">
                            <a v-if="!l.too_long" :href="l.url" target="_blank" rel="noopener" class="btn btn-sm btn-dark"><i class="bi bi-github me-1"></i>Open in GitHub</a>
                            <span v-else class="text-warning-emphasis">File too long for a link: use the copy box below.</span>
                            <code class="ms-2">{{ l.path }}</code>
                        </div>
                        <div class="mb-2">
                            <button type="button" class="btn btn-sm btn-outline-secondary" @click="scCopy"><i class="bi bi-clipboard me-1"></i>{{ sc.copied ? 'Copied' : 'Copy file content' }}</button>
                            <span class="text-muted ms-2">Or in GitHub: Add file &rarr; Create new file, name it as above, paste.</span>
                        </div>
                        <textarea class="form-control form-control-sm font-monospace" rows="8" readonly :value="sc.gh.content"></textarea>
                        <ol class="mt-2 mb-0 ps-3">
                            <li>Open the link, then "Commit changes" on <code>{{ sc.gh.branch }}</code> (or a new branch + pull request). Tenant tables have two files: commit both.</li>
                            <li>Deploy, then use "Run migrations" above.</li>
                        </ol>
                    </div>

                    <div v-if="sc.result" class="alert alert-success small mt-3 mb-0">
                        <strong>Migration file created.</strong> {{ sc.result.summary }}
                        <ul class="mb-1"><li v-for="f in sc.result.files" :key="f"><code>{{ f }}</code></li></ul>
                        Commit and push it so other servers get the same change. It is now pending: use "Run migrations" above to apply it here.
                    </div>
                </template>
            </div>
        </div></div>

        <div v-if="mg.open" class="modal d-block" tabindex="-1" style="background: rgba(0, 0, 0, 0.5)" @keydown.esc="!mg.running && (mg.open = false)">
            <div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-exclamation-triangle-fill text-danger me-2"></i>Run migrations</h5>
                    <button type="button" class="btn-close" :disabled="mg.running" @click="mg.open = false"></button>
                </div>
                <div class="modal-body">
                    <div v-if="mg.loading" class="text-muted">Loading pending migrations…</div>
                    <div v-else-if="mg.error" class="alert alert-danger mb-0">{{ mg.error }}</div>
                    <template v-else-if="mg.info">
                        <div class="alert mb-3" :class="mg.info.env === 'production' ? 'alert-danger' : 'alert-warning'">
                            Database <strong class="fs-5">{{ mg.info.database }}</strong> &middot; environment <strong class="fs-5">{{ mg.info.env }}</strong>
                        </div>

                        <template v-if="mg.result">
                            <div class="alert" :class="mg.result.ok ? 'alert-success' : 'alert-danger'">{{ mg.result.ok ? 'Finished.' : 'Failed. Fix the migration and run again; files that ran stay applied.' }}</div>
                            <div v-if="mg.result.ran?.length" class="small mb-2"><strong>Ran:</strong><ul class="mb-1"><li v-for="f in mg.result.ran" :key="f"><code>{{ f }}</code></li></ul></div>
                            <pre class="small border rounded p-2 mb-0" style="white-space: pre-wrap; max-height: 260px; overflow: auto">{{ mg.result.output }}</pre>
                        </template>

                        <div v-else-if="!mg.info.pending.length" class="alert alert-success mb-0">Nothing to migrate. Everything is up to date.</div>

                        <template v-else>
                            <div class="fw-semibold mb-1">{{ mg.info.pending.length }} pending migration file(s) will run, in this order:</div>
                            <ul class="small mb-3">
                                <li v-for="p in mg.info.pending" :key="p.name">
                                    <code :class="p.destructive ? 'text-danger fw-semibold' : ''">{{ p.name }}</code>
                                    <span v-if="p.destructive" class="badge text-bg-danger ms-1">destructive</span>
                                </li>
                            </ul>
                            <button type="button" class="btn btn-sm btn-link p-0 mb-2" @click="mg.showSql = !mg.showSql">{{ mg.showSql ? 'Hide' : 'Show' }} SQL preview (dry run)</button>
                            <pre v-if="mg.showSql" class="small border rounded p-2" style="white-space: pre-wrap; max-height: 220px; overflow: auto">{{ mg.info.sql }}</pre>

                            <div class="alert alert-danger small">
                                This changes the live database structure and <strong>cannot be rolled back automatically</strong>. Adding an index or column to a big table can lock it and slow the app while it runs.
                            </div>
                            <div class="form-check mb-2">
                                <input id="mgBackup" v-model="mg.backup" class="form-check-input" type="checkbox" />
                                <label class="form-check-label" for="mgBackup">I have taken a database backup.</label>
                            </div>
                            <div v-if="mg.info.destructive" class="form-check mb-2">
                                <input id="mgDestructive" v-model="mg.destructive" class="form-check-input" type="checkbox" />
                                <label class="form-check-label text-danger" for="mgDestructive">I reviewed the destructive changes (drop / rename / change) above.</label>
                            </div>
                            <div class="border-top pt-3 mt-3">
                                <PinField v-model="mg.pin" :error="mg.pinError" @enter="runMigrate" @valid="mg.pinValid = $event" />
                                <div v-if="mg.fieldError" class="text-danger small mt-1">{{ mg.fieldError }}</div>
                            </div>
                        </template>
                    </template>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" :disabled="mg.running" @click="mg.open = false">{{ mg.result ? 'Close' : 'Cancel' }}</button>
                    <button v-if="mg.info?.pending.length && !mg.result" type="button" class="btn btn-danger" :disabled="!canRun" @click="runMigrate">
                        <span v-if="mg.running" class="spinner-border spinner-border-sm me-1"></span>{{ mg.running ? 'Running…' : 'Run migrations' }}
                    </button>
                </div>
            </div></div>
        </div>

        <!-- Recent activity: the latest schema / migration entries of the Activity Logs -->
        <div v-if="showActivity" class="card mb-3"><div class="card-body">
            <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
                <strong><i class="bi bi-journal-text me-1"></i>Recent activity</strong>
                <span class="small text-muted">Newest first{{ history ? ' · ' + history.total + ' entries' : '' }}</span>
                <div class="ms-md-auto d-flex gap-2">
                    <SmartLink href="/logs?category=migration" class="btn btn-sm btn-outline-secondary">Migration logs</SmartLink>
                    <SmartLink href="/logs?category=schema" class="btn btn-sm btn-outline-secondary">Schema logs</SmartLink>
                </div>
            </div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0 small">
                    <thead><tr><th :title="'Times use the application timezone' + (history?.tz ? ': ' + history.tz : '')">Time<small v-if="history?.tz" class="d-block fw-normal text-muted">{{ history.tz }}</small></th><th>Level</th><th>Category</th><th>User</th><th>What happened</th></tr></thead>
                    <tbody>
                        <tr v-for="h in history?.rows ?? []" :key="h.id">
                            <td class="text-nowrap">{{ h.created_at }}</td>
                            <td><span class="badge" :class="levelClass(h.level)">{{ h.level }}</span></td>
                            <td>{{ h.category }}</td>
                            <td>{{ h.user ?? '—' }}</td>
                            <td style="white-space: pre-wrap">{{ h.message }}</td>
                        </tr>
                        <tr v-if="history === undefined"><td colspan="5" class="text-center text-muted py-3">Loading…</td></tr>
                        <tr v-else-if="!history.rows.length"><td colspan="5" class="text-center text-muted py-3">Nothing recorded yet.</td></tr>
                    </tbody>
                </table>
            </div>
            <div v-if="history" class="d-flex flex-wrap align-items-center gap-2 mt-2 small">
                <span class="text-muted">Page {{ history.page }} of {{ history.pages }}</span>
                <select v-model.number="hist.per" class="form-select form-select-sm w-auto ms-md-3" aria-label="Rows per page" @change="histPer">
                    <option :value="10">10 per page</option><option :value="25">25 per page</option><option :value="50">50 per page</option>
                </select>
                <div class="ms-md-auto btn-group btn-group-sm">
                    <button type="button" class="btn btn-outline-secondary" :disabled="history.page <= 1" @click="histGo(1)">&laquo; First</button>
                    <button type="button" class="btn btn-outline-secondary" :disabled="history.page <= 1" @click="histGo(history.page - 1)">&lsaquo; Previous</button>
                    <button type="button" class="btn btn-outline-secondary" :disabled="history.page >= history.pages" @click="histGo(history.page + 1)">Next &rsaquo;</button>
                    <button type="button" class="btn btn-outline-secondary" :disabled="history.page >= history.pages" @click="histGo(history.pages)">Last &raquo;</button>
                </div>
            </div>
        </div></div>
    </div>
</template>

<style scoped>
.pt-bar { display: flex; flex-wrap: wrap; align-items: center; gap: 2px 22px; border-bottom: 1px solid var(--card-border, rgba(128,128,128,.3)); }
/* Plain text tabs: a small icon, the name, and a thin line under the open one. No boxes, no coloured chips. */
.pt { --tc: #2563eb; display: inline-flex; align-items: center; gap: .45rem; flex: 0 0 auto; padding: .55rem .15rem; margin-bottom: -1px; border: 0; border-bottom: 2px solid transparent; background: none; color: var(--text-muted, #64748b); font-size: .9rem; font-weight: 600; transition: color .15s, border-color .15s; }
.pt-ic { display: inline-flex; font-size: 1rem; color: inherit; }
.pt-tx { display: inline; }
.pt-tx b { font-weight: inherit; color: inherit; }
.pt-tx small { display: none; }
.pt:hover { color: var(--text-main, #0f172a); }
.pt.on { color: var(--accent, #0d6efd); border-bottom-color: var(--accent, #0d6efd); }
.pt-act { margin-left: auto; align-self: center; flex: 0 0 auto; width: 2.1rem; height: 2.1rem; display: inline-flex; align-items: center; justify-content: center; padding: 0; font-size: 1rem; border: 1px solid var(--card-border, rgba(128,128,128,.4)); border-radius: 999px; background: transparent; color: var(--text-muted, #6c757d); font-size: .78rem; font-weight: 600; white-space: nowrap; margin-bottom: 6px; }
.pt-act:hover, .pt-act.on { color: var(--accent, #0d6efd); border-color: var(--accent, #0d6efd); }
.lk-list { display: flex; flex-direction: column; gap: 10px; }
.lk-row { display: flex; flex-wrap: wrap; align-items: center; gap: 14px; padding: 10px 12px; border: 1px solid var(--card-border); border-radius: 12px; }
.lk-body { flex: 1 1 260px; min-width: 0; }
.lk-time { margin-left: .35rem; padding: 2px 10px; border-radius: 999px; font-size: .74rem; font-weight: 600; font-variant-numeric: tabular-nums; background: rgba(var(--accent-rgb, 37, 99, 235), .12); }
.lk-time.low { background: rgba(245, 158, 11, .2); color: #b45309; }
.lk-ic { width: 42px; height: 42px; border-radius: 12px; display: inline-flex; align-items: center; justify-content: center; font-size: 1.2rem; background: rgba(128, 128, 128, .15); color: #64748b; }
.lk-ic.on { background: rgba(22, 163, 74, .14); color: #15803d; }
.lk-state { margin-left: .35rem; padding: 2px 10px; border-radius: 999px; font-size: .74rem; font-weight: 600; background: rgba(128, 128, 128, .15); }
.lk-state.on { background: rgba(22, 163, 74, .14); color: #15803d; }
.tl-lock { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; justify-content: space-between; padding: .6rem .8rem; border-radius: 10px; background: rgba(255,193,7,.12); font-size: .85rem; }
.tl-intro { margin-top: 1rem; font-size: .82rem; color: var(--text-muted, #6c757d); }
@media (max-width: 767.98px) {
    /* Tool tabs: one swipeable row (no ragged wrapping); the activity eye button stays pinned on the right. */
    .pt-bar { flex-wrap: nowrap; gap: 0 16px; overflow-x: auto; overflow-y: hidden; scrollbar-width: none; -webkit-overflow-scrolling: touch; }
    .pt-bar::-webkit-scrollbar { display: none; }
    .pt { white-space: nowrap; padding: .6rem .1rem; font-size: .86rem; }
    .pt-act { position: sticky; right: 0; margin-left: auto; background: var(--card-bg); box-shadow: -8px 0 8px -4px var(--card-bg); }
}
</style>
