<script setup>
import SmartLink from '@/Components/SmartLink.vue';
import AppModal from '@/Components/AppModal.vue';
import SearchSelect from '@/Components/SearchSelect.vue';
import ColumnToggle from '@/Components/ColumnToggle.vue';
import { confirmDialog, pinHeaders, withMasterPin } from '@/composables/useConfirm.js';
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import { api, errorText, fieldErrors } from '../../Components/crudApi.js';
import DsCheck from '../../Components/DsCheck.vue';
import DsToggle from '../../Components/DsToggle.vue';
import RecordDetails from '../../Components/RecordDetails.vue';
import { toast } from '../../Components/useToast.js';
import RecordForm from '../../Components/RecordForm.vue';
import { blankForm, formFields } from '../../Components/crudRules.js';
import { useRecordSave } from '../../Components/useRecordSave.js';
import { useTablesLive } from '../../Components/useTablesLive.js';
import { formatCell } from '../../Components/crudFormat.js';
import MonitorPager from '../../Components/MonitorPager.vue';
import FilterPanel from '../../Components/FilterPanel.vue';
import StatusBadge from '../../Components/StatusBadge.vue';
import StatusSelect from '../../Components/StatusSelect.vue';

const props = defineProps({ def: Object });
const base = `/settings/data/${props.def.slug}`;

const rows = ref([]);
const total = ref(0);
const lastPage = ref(1);
const counts = ref({});
const customCounts = ref({}); // key ("c_<id>") => rows matching the card's own rule
const totalAll = ref(null); // every row the screen can see (the Total card)
const loading = ref(false);
const q = reactive({ search: '', status: '', count: '', sort: props.def.pk, dir: 'desc', page: 1 });
// Rows per page: the screen's default, or what this viewer typed / picked last time (remembered per screen in the browser).
const PP_KEY = 'ds:pp:' + props.def.slug;
const ppOptions = computed(() => [...new Set([10, 20, 50, 100, perPage.value])].sort((x, y) => x - y));
const clampPP = (n) => { const v = Math.round(Number(n)); return Number.isFinite(v) && v > 0 ? Math.max(5, Math.min(100, v)) : 0; }; // 0 = not a number
const perPage = ref(clampPP(localStorage.getItem(PP_KEY)) || props.def.per_page || 25);
function setPerPage(v) {
    const n = clampPP(v);
    if (!n) { perPage.value = clampPP(localStorage.getItem(PP_KEY)) || props.def.per_page || 25; return; }
    perPage.value = n;
    try { localStorage.setItem(PP_KEY, String(n)); } catch { /* storage unavailable */ }
    q.page = 1;
    load(false);
}
const selected = ref(new Set());

// ---- column filters: one control per filterable column; sent as f[name]=value or f[name][from|to]=value ----
const filters = reactive({});
const showFilters = ref(false);
// Same default as the server (CrudFilter::defaultFor) for screens saved before filters existed.
const filterDefault = (c) => ['select', 'switch'].includes(c.field_type) || (['date', 'datetime'].includes(c.field_type) && c.name === 'created_at');
const filterCols = computed(() => props.def.columns.filter((c) => c.filterable ?? filterDefault(c)));
const rangeText = (v) => [v.from, v.to].filter(Boolean).join(' – ');
const activeFilters = computed(() => filterCols.value.flatMap((c) => {
    const v = filters[c.name];
    if (v === undefined) return [];
    const text = typeof v === 'object' ? rangeText(v) : c.field_type === 'switch' ? (v === '1' ? 'Yes' : 'No') : c.field_type === 'select' ? (c.options.find((o) => o.value === v)?.label ?? v) : v;
    return [{ name: c.name, label: c.label, text }];
}));
let filterTimer = null;
function setFilter(name, value) {
    const empty = value === '' || (typeof value === 'object' && !value.from && !value.to);
    if (empty) delete filters[name];
    else filters[name] = value;
    clearTimeout(filterTimer);
    filterTimer = setTimeout(() => { q.page = 1; load(false); }, 350);
}
function clearFilters() {
    Object.keys(filters).forEach((k) => delete filters[k]);
    q.page = 1;
    load(false);
}

const listCols = computed(() => props.def.columns.filter((c) => c.show_in_list));
// Columns picker (Columns button): the screen's list columns are the default, each viewer can hide some (remembered in the browser).
const toggleCols = computed(() => [...(selectable.value ? [{ label: 'Select', locked: true }] : []), ...listCols.value.map((c) => c.label), { label: 'Actions', locked: true }]);
const status = computed(() => props.def.status);
const statusCol = computed(() => status.value?.column);
const canPush = computed(() => props.def.sync?.shopify_push?.enabled);
const canPull = computed(() => props.def.sync?.erply_pull?.enabled);
// Saved sync switches that Settings currently block (the server sends the reason); the buttons are hidden meanwhile.
const paused = computed(() => [props.def.sync?.erply_pull?.paused, props.def.sync?.shopify_push?.paused].filter(Boolean));
const hasShopifyStatus = computed(() => rows.value.some((r) => 'shopify_sync_status' in r.data));

// Every action message is a toast (type: success | danger | warning | info).
const flash = (type, text) => toast(type, text);

// Status counts only change when a record changes: paging / sorting / searching pass withCounts = false and skip that query.
// Only the newest request may fill the list: an older one (a live refresh started before you saved) must not put old values back.
let loadSeq = 0;
async function load(withCounts = true) {
    const seq = ++loadSeq;
    loading.value = true;
    const p = new URLSearchParams({ q: q.search, status: q.status, sort: q.sort, dir: q.dir, page: q.page, per_page: perPage.value, counts: withCounts ? 1 : 0, count: q.count });
    for (const [name, v] of Object.entries(filters)) {
        if (typeof v === 'object') {
            if (v.from) p.append(`f[${name}][from]`, v.from);
            if (v.to) p.append(`f[${name}][to]`, v.to);
        } else p.append(`f[${name}]`, v);
    }
    const r = await api(`${base}/list?${p}`);
    if (seq !== loadSeq) return; // a newer load is running or finished
    loading.value = false;
    if (!r.ok) return flash('danger', errorText(r));
    rows.value = r.body.rows;
    total.value = r.body.total;
    lastPage.value = r.body.last_page;
    if (r.body.status_counts) counts.value = r.body.status_counts;
    if (r.body.total_all !== undefined) totalAll.value = r.body.total_all;
    if (r.body.custom_counts) customCounts.value = r.body.custom_counts;
    selected.value = new Set([...selected.value].filter((id) => rows.value.some((x) => x.id === id)));
}
onMounted(load);
// Live counts (socket): re-read the list and the status counts when any table changes (skipped while a form is open).
// What refreshes live is a per-screen setting (Data Studio > Settings > Live updates).
async function loadCounts() {
    const r = await api(`${base}/list?counts_only=1`);
    if (!r.ok) return;
    counts.value = r.body.status_counts ?? {};
    totalAll.value = r.body.total_all ?? null;
    customCounts.value = r.body.custom_counts ?? {};
}
const liveList = computed(() => props.def.live?.list !== false);
const liveCounts = computed(() => props.def.live?.counts !== false);
const { connected: socketOn } = useTablesLive(() => {
    if (document.hidden) return;
    if (liveList.value) load(true);
    else if (liveCounts.value) loadCounts();
});
const live = computed(() => socketOn.value && (liveList.value || liveCounts.value));

let timer = null;
function onSearch() {
    clearTimeout(timer);
    timer = setTimeout(() => { q.page = 1; load(false); }, 300);
}
// Count block: Total + status values, limited to the ones chosen in Settings (none chosen = all).
const ICONS = { success: 'bi-check-circle', warning: 'bi-clock', danger: 'bi-exclamation-triangle', info: 'bi-info-circle', primary: 'bi-circle', secondary: 'bi-slash-circle', dark: 'bi-circle' };
const iconFor = (key, fallback) => { const n = props.def.counts?.icons?.[key]; return n ? 'bi-' + n : fallback; };
const countCards = computed(() => {
    const cfg = props.def.counts ?? {};
    if (cfg.show === false) return [];
    const want = cfg.items ?? [];
    const on = (k) => !want.length || want.includes(k);
    const cards = [];
    if (on('total')) cards.push({ key: 'total', label: 'Total', color: 'primary', icon: iconFor('total', 'bi-layers'), n: totalAll.value ?? total.value });
    for (const v of status.value?.values ?? []) {
        if (on(String(v.value))) cards.push({ key: v.value, label: v.label, color: v.color || 'secondary', icon: iconFor(String(v.value), ICONS[v.color] ?? 'bi-circle'), n: counts.value[v.value] });
    }
    for (const c of cfg.custom ?? []) {
        const key = 'c_' + c.id;
        if (on(key)) cards.push({ key, label: c.label, color: c.color || 'primary', icon: iconFor(key, 'bi-funnel'), n: customCounts.value[key], custom: true });
    }
    return cards;
});
const clearStatus = () => { q.status = ''; q.count = ''; q.page = 1; load(false); };
const isOnCard = (c) => (c.key === 'total' ? !q.status && !q.count : c.custom ? q.count === c.key : q.status === c.key);
function pickCard(c) {
    if (c.key === 'total') return clearStatus();
    if (c.custom) { q.status = ''; q.count = q.count === c.key ? '' : c.key; q.page = 1; return load(false); }
    q.count = '';
    setStatusFilter(c.key);
}
const setStatusFilter = (v) => { q.status = q.status === v ? '' : v; q.page = 1; load(false); };
function sortBy(name) {
    q.dir = q.sort === name && q.dir === 'asc' ? 'desc' : 'asc';
    q.sort = name;
    load(false);
}

// ---- selection ----
const allSelected = computed(() => rows.value.length > 0 && rows.value.every((r) => selected.value.has(r.id)));
const toggleAll = (on) => { selected.value = new Set(on ? rows.value.map((r) => r.id) : []); };
const toggleOne = (id) => { const s = new Set(selected.value); s.has(id) ? s.delete(id) : s.add(id); selected.value = s; };
const ids = () => [...selected.value];

// ---- add / edit: a modal, or a separate page when the screen is set that way (Data Studio -> Settings) ----
const modal = reactive({ open: false, id: null, form: {} });
const rec = useRecordSave(props.def.slug);
function openAdd() {
    if (props.def.form?.add === 'page') return router.visit(`${base}/new`);
    rec.reset();
    Object.assign(modal, { open: true, id: null, form: blankForm(props.def) });
}
async function openEdit(row) {
    if (props.def.form?.edit === 'page') return router.visit(`${base}/edit/${row.id}`);
    const r = await api(`${base}/records/${row.id}`);
    if (!r.ok) return flash('danger', errorText(r));
    rec.reset();
    Object.assign(modal, { open: true, id: row.id, form: r.body.row });
}
async function submit() {
    if (!(await rec.save(modal.id, modal.form))) return;
    modal.open = false;
    flash('success', modal.id ? 'Record saved.' : 'Record added.');
    load();
}

// ---- row details (the eye button): a window, or a separate page when the screen is set that way ----
const det = reactive({ open: false, data: null });
async function openDetails(row) {
    if (props.def.view === 'page') return router.visit(`${base}/view/${row.id}`);
    const r = await api(`${base}/records/${row.id}/details`);
    if (!r.ok) return flash('danger', errorText(r));
    det.data = r.body;
    det.open = true;
}
function editFromDetails() {
    const id = det.data.id;
    det.open = false;
    openEdit({ id });
}

// ---- one-click toggles in the list (Settings -> Quick toggles) ----
const toggles = computed(() => props.def.toggles ?? []);
const isToggle = (c) => toggles.value.includes(c.name);
const busyToggle = ref('');
// Plain words for a stored value (status label, Yes/No, select option) in the confirmation.
function shown(c, v) {
    if (c.name === statusCol.value) return status.value.values.find((x) => String(x.value) === String(v))?.label ?? v;
    if (c.field_type === 'switch') return Number(v) ? 'Yes' : 'No';
    return c.options?.find((o) => String(o.value) === String(v))?.label ?? v;
}
async function toggleCell(row, c, value = null, el = null) {
    const key = row.id + ':' + c.name;
    const before = row.data[c.name];
    if (busyToggle.value) { if (el) el.value = before; return; }
    const next = c.name === statusCol.value ? value : (Number(before) ? 0 : 1);
    if (String(next) === String(before)) return;
    const ok = await confirmDialog({
        title: 'Are you sure?',
        message: `Change "${c.label || c.name}" of record ${row.id} from "${shown(c, before)}" to "${shown(c, next)}"?`,
        confirmText: 'Yes, change it',
    });
    if (!ok) { if (el) el.value = before; return; } // the dropdown goes back to what it was

    busyToggle.value = key;
    loadSeq++; // a list refresh already on its way must not overwrite this change with the old value
    // Update the page at once; put the old value back if the server says no.
    row.data[c.name] = c.name === statusCol.value ? value : (Number(before) ? 0 : 1);
    const r = await api(`${base}/records/${row.id}/toggle`, 'POST', { column: c.name, ...(value !== null ? { value } : {}) });
    busyToggle.value = '';
    if (!r.ok) {
        row.data[c.name] = before;
        return flash('danger', errorText(r));
    }
    row.data[c.name] = r.body.value;
    flash('success', `${c.label || c.name} saved.`);
    load(c.name === statusCol.value); // read it back from the database (the status counts changed too)
}
// ---- row / bulk actions ----
async function remove(row) {
    if (!(await confirmDialog({ title: 'Delete record?', message: `Record ${row.id} will be deleted.`, confirmText: 'Delete', tone: 'danger' }))) return;
    const r = await api(`${base}/records/${row.id}`, 'DELETE');
    r.ok ? (flash('success', 'Record deleted.'), load()) : flash('danger', errorText(r));
}
const pushLabel = (row) => {
    const s = row.data.shopify_sync_status;
    return s === 'failed' ? 'Retry' : s === 'synced' ? 'Re-sync' : 'Push';
};
const showSync = (b) => `${b.synced ?? 0} synced, ${b.failed ?? 0} failed, ${b.skipped ?? 0} skipped` + (b.errors?.length ? `: ${b.errors.slice(0, 3).join(' | ')}` : '');
async function pushRow(row) {
    const r = await api(`${base}/records/${row.id}/push`, 'POST');
    flash(r.ok && r.body.success ? 'success' : 'danger', r.ok ? showSync(r.body) : errorText(r));
    load();
}
async function pullRow(row) {
    const r = await api(`${base}/records/${row.id}/pull`, 'POST');
    flash(r.ok && r.body.success ? 'success' : 'danger', r.ok ? (r.body.success ? 'Pulled from Erply.' : (r.body.errors ?? []).join(' | ')) : errorText(r));
    load();
}
async function pushSelected() {
    if (!ids().length) return;
    if (!(await confirmDialog({ title: 'Push to Shopify?', message: `${ids().length} selected record(s) will be pushed one by one.`, confirmText: 'Push' }))) return;
    const r = await api(`${base}/push`, 'POST', { ids: ids() });
    flash(r.ok && r.body.success ? 'success' : 'danger', r.ok ? showSync(r.body) : errorText(r));
    load();
}
async function retryFailed() {
    const failed = rows.value.filter((r) => r.data.shopify_sync_status === 'failed' && r.can.push).map((r) => r.id);
    if (!failed.length) return flash('info', 'No failed records on this page.');
    const r = await api(`${base}/push`, 'POST', { ids: failed });
    flash(r.ok && r.body.success ? 'success' : 'danger', r.ok ? showSync(r.body) : errorText(r));
    load();
}
const bulkValue = ref('');
async function applyStatus() {
    if (!bulkValue.value || !ids().length) return;
    const r = await api(`${base}/status`, 'POST', { ids: ids(), value: bulkValue.value });
    if (!r.ok) return flash('danger', errorText(r));
    flash('success', `Status changed on ${r.body.changed} record(s)` + (r.body.skipped ? `, ${r.body.skipped} blocked by conditions.` : '.'));
    bulkValue.value = '';
    selected.value = new Set();
    load();
}
// Delete the selected rows together (Settings -> Allow bulk delete). Asks for the master password.
async function deleteSelected() {
    const n = ids().length;
    if (!n) return;
    let result = null;
    const ok = await withMasterPin({ title: `Delete ${n} record${n > 1 ? 's' : ''}?`, message: `The ${n} selected record${n > 1 ? 's' : ''} will be deleted. Rows that a rule protects are skipped.`, confirmText: 'Delete', tone: 'danger' }, async (pin) => {
        const r = await api(`${base}/delete`, 'POST', { ids: ids() }, pinHeaders(pin));
        if (r.ok) { result = r.body; return null; }
        const pinError = r.body?.errors?.master_password?.[0] ?? (r.status === 422 || r.status === 429 ? r.body?.message : null);
        if (pinError) return pinError; // wrong PIN: ask again
        flash('danger', errorText(r));
        return null;
    });
    if (!ok || !result) return;
    flash(result.deleted ? 'success' : 'warning', `${result.deleted} record${result.deleted === 1 ? '' : 's'} deleted` + (result.skipped ? `, ${result.skipped} skipped (protected by a rule).` : '.'));
    selected.value = new Set();
    load();
}
const statusOpts = computed(() => (status.value?.values ?? []).map((v) => ({ value: v.value, label: v.label })));
const canAnyEdit = computed(() => props.def.actions.edit);
// The tick boxes only exist when something can act on a selection (bulk delete, bulk status change, Shopify push).
function rowClick(row, e) {
    if (props.def.view === 'off' || e.target.closest('button, a, input, select, label, .dsv-actions, .dsv-chk, [role=listbox], [role=option], .ss-pill, .ss-menu, .dt')) return;
    if (window.getSelection && String(window.getSelection()).length) return;
    openDetails(row);
}
const selectable = computed(() => !!props.def.bulk_delete || !!canPush.value || !!(props.def.status?.bulk_change && canAnyEdit.value));
const hasFilters = computed(() => !!(q.search || q.status || q.count || activeFilters.value.length));
function clearAll() {
    q.search = '';
    q.status = ''; q.count = '';
    Object.keys(filters).forEach((k) => delete filters[k]);
    q.page = 1;
    load(false);
}

// Esc closes the Add / Edit window, Ctrl+Enter saves it.
function onKey(e) {
    if (det.open && e.key === 'Escape') return void (det.open = false);
    if (!modal.open) return;
    if (e.key === 'Escape') modal.open = false;
    else if (e.key === 'Enter' && (e.ctrlKey || e.metaKey) && !rec.saving) submit();
}
onMounted(() => {
    window.addEventListener('keydown', onKey);
    // A message left by the separate Add / Edit page.
    try {
        const m = JSON.parse(sessionStorage.getItem('ds:flash') ?? 'null');
        if (m) { sessionStorage.removeItem('ds:flash'); flash(m.type, m.text); }
    } catch { /* ignore */ }
});
onBeforeUnmount(() => window.removeEventListener('keydown', onKey));
// The toolbar (search, filters, counts) stays at the top while the table scrolls under it: the table fills the rest of the screen.
const toolbarEl = ref(null);
const toolbarH = ref(0);
let toolbarRO = null;
onMounted(() => {
    if (toolbarEl.value && typeof ResizeObserver !== 'undefined') {
        toolbarRO = new ResizeObserver(() => { toolbarH.value = Math.round(toolbarEl.value?.getBoundingClientRect().height ?? 0); });
        toolbarRO.observe(toolbarEl.value);
    }
});
onBeforeUnmount(() => toolbarRO?.disconnect());
const wideForm = computed(() => formFields(props.def).length > 4);
</script>

<template>
    <div class="dsv container-fluid" :style="{ '--dsv-top': toolbarH + 'px', '--dsv-max': 'max(260px, calc(100vh - ' + (toolbarH + 28) + 'px))' }">
        <Head :title="def.title" />

        <header class="dsv-head">
            <span v-if="live" class="ds-live" title="Row counts update the moment a table changes (socket)"><i class="bi bi-circle-fill"></i> Live</span>
            <span class="dsv-chip"><i class="bi bi-table"></i></span>
            <div>
                <h2 class="dsv-title">{{ def.title }}</h2>
                <div v-if="def.read_only" class="dsv-sub"><span class="dsv-ro"><i class="bi bi-lock"></i> View only (system table)</span></div>
            </div>
            <SmartLink href="/settings/data-studio" class="btn btn-sm btn-outline-secondary ms-auto"><i class="bi bi-sliders"></i> Data Studio</SmartLink>
        </header>

        <div v-for="p in paused" :key="p" class="dsv-paused"><i class="bi bi-pause-circle"></i> {{ p }} The sync buttons are hidden until then.</div>

        <!-- toolbar: search, filters, actions; status chips on their own row -->
        <section ref="toolbarEl" class="dsv-top">
            <!-- 1. count blocks: equal cards across the full width (click one to filter the list) -->
            <div v-if="countCards.length" :class="['dsv-cards', 'sz-' + (def.counts?.size || 'compact')]">
                <button v-for="c in countCards" :key="c.key" type="button" :class="['dsv-stat', 'c-' + c.color, { on: isOnCard(c) }]" @click="pickCard(c)">
                    <span class="dsv-stat-ico"><i :class="'bi ' + c.icon"></i></span>
                    <span class="dsv-stat-txt"><small>{{ c.label }}</small><b>{{ (c.n ?? 0).toLocaleString() }}</b></span>
                </button>
            </div>
            <!-- 2. actions -->
            <div v-if="def.actions.create || (canPush && hasShopifyStatus)" class="dsv-row dsv-actions-row">
                <span class="dsv-spacer"></span>
                <button v-if="def.actions.create" type="button" class="dsv-btn primary" @click="openAdd"><i class="bi bi-plus-lg"></i> Add record</button>
                <button v-if="canPush && hasShopifyStatus" type="button" class="dsv-btn warn" @click="retryFailed"><i class="bi bi-arrow-repeat"></i> Retry failed</button>
            </div>
            <!-- 3. search + filters on the left; count, rows per page and columns on the right -->
            <div class="dsv-row dsv-controls">
                <div class="dsv-search"><i class="bi bi-search"></i><input autocomplete="off" v-model="q.search" type="search" placeholder="Search…" @input="onSearch"></div>
                <button v-if="filterCols.length" type="button" :class="['dsv-btn', { on: showFilters || activeFilters.length }]" @click="showFilters = !showFilters">
                    <i class="bi bi-funnel"></i> {{ showFilters ? 'Hide filters' : 'Filters' }} <span v-if="activeFilters.length" class="dsv-badge">{{ activeFilters.length }}</span>
                    <i :class="['bi', 'dsv-chev', showFilters ? 'bi-chevron-up' : 'bi-chevron-down']"></i>
                </button>
                <span class="dsv-spacer"></span>
                <span class="dsv-showing">Showing {{ rows.length.toLocaleString() }} of {{ total.toLocaleString() }} records</span>
                <label class="dsv-pp" title="Rows per page">
                    <select :value="perPage" @change="setPerPage($event.target.value)">
                        <option v-for="n in ppOptions" :key="n" :value="n">{{ n }} per page</option>
                    </select>
                </label>
                <ColumnToggle :id="'ds-' + def.slug" :columns="toggleCols" />
            </div>
        </section>

        <FilterPanel v-if="showFilters && filterCols.length" :columns="filterCols" :filters="filters" @set="setFilter" @clear="clearFilters" @close="showFilters = false" />
        <div v-if="activeFilters.length" class="dsv-chips">
            <span v-for="f in activeFilters" :key="f.name" class="dsv-fchip">{{ f.label }}: <b>{{ f.text }}</b> <button type="button" title="Remove this filter" @click="setFilter(f.name, '')"><i class="bi bi-x"></i></button></span>
        </div>

        <!-- bulk bar -->
        <div v-if="selected.size" class="dsv-bulk">
            <strong>{{ selected.size }} selected</strong>
            <template v-if="status?.bulk_change && canAnyEdit">
                <div style="min-width:190px"><SearchSelect small v-model="bulkValue" :options="statusOpts" placeholder="Change status to…" /></div>
                <button class="btn btn-sm btn-outline-primary" :disabled="!bulkValue" @click="applyStatus">Apply</button>
            </template>
            <button v-if="canPush" class="btn btn-sm btn-outline-success" @click="pushSelected"><i class="bi bi-cloud-upload"></i> Push to Shopify</button>
            <button v-if="def.bulk_delete" class="btn btn-sm btn-danger" @click="deleteSelected"><i class="bi bi-trash"></i> Delete selected</button>
            <button class="btn btn-sm btn-link ms-auto" @click="toggleAll(false)">Clear selection</button>
        </div>

        <!-- table -->
        <div v-if="rows.length || (loading && !rows.length)" class="dsv-card">
            <table class="dsv-table" :data-coltoggle="'ds-' + def.slug">
                <thead>
                    <tr>
                        <th v-if="selectable" class="dsv-chk"><DsCheck :model-value="allSelected" title="Select all on this page" @update:model-value="toggleAll" /></th>
                        <th v-for="c in listCols" :key="c.name" :class="{ 'dsv-num': c.field_type === 'number' && !c.ref, 'dsv-nosort': c.sortable === false }" :role="c.sortable === false ? null : 'button'" @click="c.sortable !== false && sortBy(c.name)">
                            <span>{{ c.label }}</span> <i v-if="q.sort === c.name && c.sortable !== false" :class="['bi', q.dir === 'asc' ? 'bi-caret-up-fill' : 'bi-caret-down-fill']"></i>
                        </th>
                        <th class="dsv-actions-h">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <template v-if="loading && !rows.length">
                        <tr v-for="n in 6" :key="'sk' + n" class="dsv-skel"><td :colspan="listCols.length + (selectable ? 2 : 1)"><span></span></td></tr>
                    </template>
                    <tr v-for="row in rows" :key="row.id" :class="{ sel: selected.has(row.id), clk: def.view !== 'off' }" @click="rowClick(row, $event)">
                        <td v-if="selectable" class="dsv-chk"><DsCheck :model-value="selected.has(row.id)" @update:model-value="toggleOne(row.id)" /></td>
                        <td v-for="c in listCols" :key="c.name" :data-label="c.label" :class="{ 'dsv-num': c.field_type === 'number' && !c.ref }">
                            <StatusSelect v-if="c.name === statusCol && isToggle(c) && row.can.edit" :model-value="row.data[c.name]" :options="status.values" :disabled="!!busyToggle" @change="toggleCell(row, c, $event)" />
                            <StatusBadge v-else-if="c.name === statusCol" :value="row.data[c.name]" :values="status.values" />
                            <DsToggle v-else-if="isToggle(c) && c.field_type === 'switch'" :model-value="!!Number(row.data[c.name])" :busy="busyToggle === row.id + ':' + c.name" :disabled="!row.can.edit" :title="row.can.edit ? 'Click to switch' : 'Not editable'" @update:model-value="toggleCell(row, c)" />
                            <template v-else>
                                <template v-for="f in [formatCell(c, row.data[c.name], row.data[c.name + '__label'])]" :key="c.name">
                                    <span v-if="f.kind === 'bool'" :class="['dsv-yn', f.yes ? 'yes' : 'no']">{{ f.text }}</span>
                                    <span v-else-if="f.kind === 'empty'" class="dsv-null">{{ f.text }}</span>
                                    <span v-else class="dsv-cell" :title="f.title">{{ f.text }}</span>
                                </template>
                            </template>
                        </td>
                        <td class="dsv-actions">
                            <button v-if="def.view !== 'off'" class="dsv-ab" title="View details" @click="openDetails(row)"><i class="bi bi-eye"></i></button>
                            <button v-if="canPull && row.can.pull" class="dsv-ab info" title="Pull this record from Erply" @click="pullRow(row)"><i class="bi bi-cloud-download"></i></button>
                            <button v-if="canPush && row.can.push" class="dsv-ab ok dsv-ab-text" title="Push this record to Shopify" @click="pushRow(row)"><i class="bi bi-cloud-upload"></i> {{ pushLabel(row) }}</button>
                            <button v-if="def.actions.edit && row.can.edit" class="dsv-ab" title="Edit" @click="openEdit(row)"><i class="bi bi-pencil"></i></button>
                            <button v-if="def.actions.delete && row.can.delete" class="dsv-ab bad" title="Delete" @click="remove(row)"><i class="bi bi-trash"></i></button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- empty states -->
        <div v-else class="dsv-empty">
            <span class="dsv-empty-icon"><i :class="['bi', hasFilters ? 'bi-funnel' : 'bi-inbox']"></i></span>
            <strong>{{ hasFilters ? 'No records match' : 'No records yet' }}</strong>
            <small>{{ hasFilters ? 'Nothing fits the current search, status or filters.' : 'This table is empty.' }}</small>
            <button v-if="hasFilters" type="button" class="dsv-btn" @click="clearAll"><i class="bi bi-x-circle"></i> Clear search and filters</button>
            <button v-else-if="def.actions.create" type="button" class="dsv-btn primary" @click="openAdd"><i class="bi bi-plus-lg"></i> Add the first record</button>
        </div>

        <MonitorPager :page="q.page" :total-pages="lastPage" :total="total" @go="(p) => { q.page = p; load(false); }" />

        <!-- Row details -->
        <AppModal :show="det.open" dialog-class="modal-xl modal-dialog-scrollable modal-dialog-centered" content-class="dsm" @close="det.open = false">
            <div class="dsm-head">
                <span class="dsm-chip"><i class="bi bi-eye"></i></span>
                <div>
                    <h5 class="dsm-title">Record details<span class="dsm-id">#{{ det.data?.id }}</span></h5>
                    <div class="dsm-sub">{{ def.title }}</div>
                </div>
                <button type="button" class="dsm-x" aria-label="Close" @click="det.open = false"><i class="bi bi-x-lg"></i></button>
            </div>
            <div class="dsm-body">
                <RecordDetails v-if="det.data" :fields="det.data.fields" :status="status" />
            </div>
            <div class="dsm-foot">
                <span class="dsm-hint"><kbd>Esc</kbd> close</span>
                <button class="dsv-btn" @click="det.open = false">Close</button>
                <button v-if="def.actions.edit && det.data?.can?.edit" class="dsv-btn primary" @click="editFromDetails"><i class="bi bi-pencil"></i> Edit</button>
            </div>
        </AppModal>

        <!-- Add / Edit -->
        <AppModal :show="modal.open" :dialog-class="'modal-dialog-scrollable modal-dialog-centered ' + (wideForm ? 'modal-lg' : '')" content-class="dsm" @close="modal.open = false">
            <div class="dsm-head">
                <span class="dsm-chip"><i :class="['bi', modal.id ? 'bi-pencil-square' : 'bi-plus-lg']"></i></span>
                <div>
                    <h5 class="dsm-title">{{ modal.id ? 'Edit record' : 'Add record' }}<span v-if="modal.id" class="dsm-id">#{{ modal.id }}</span></h5>
                    <div class="dsm-sub">{{ def.title }}</div>
                </div>
                <button type="button" class="dsm-x" aria-label="Close" @click="modal.open = false"><i class="bi bi-x-lg"></i></button>
            </div>
            <div class="dsm-body">
                <RecordForm :def="def" :form="modal.form" :errors="rec.errors" :message="rec.message" :mode="modal.id ? 'edit' : 'add'" />
            </div>
            <div class="dsm-foot">
                <span class="dsm-hint"><kbd>Esc</kbd> close · <kbd>Ctrl</kbd>+<kbd>Enter</kbd> save</span>
                <button class="dsv-btn" @click="modal.open = false">Cancel</button>
                <button class="dsv-btn primary" :disabled="rec.saving" @click="submit"><i class="bi bi-check-lg"></i> {{ rec.saving ? 'Saving…' : 'Save' }}</button>
            </div>
        </AppModal>
    </div>
</template>

<style scoped>
.ds-live { display: inline-flex; align-items: center; gap: 5px; padding: 3px 10px; border-radius: 999px; font-size: .75rem; font-weight: 600; background: rgba(22, 163, 74, .12); color: #15803d; order: 9; }
.ds-live i { font-size: .5rem; }
.dsv-head { display: flex; align-items: center; gap: 14px; margin-bottom: 16px; }
.dsv-chip { display: inline-flex; align-items: center; justify-content: center; width: 46px; height: 46px; border-radius: 14px; font-size: 1.3rem; color: #fff; background: linear-gradient(135deg, var(--accent), var(--accent-2, var(--accent))); box-shadow: 0 6px 16px rgba(var(--accent-rgb, 37, 99, 235), .3); }
.dsv-title { margin: 0; font-size: 1.3rem; font-weight: 700; }
.dsv-ro { margin-left: 10px; padding: 2px 9px; border-radius: 999px; font-weight: 600; color: #b45309; background: rgba(217, 119, 6, .12); }
.dsv-sub { color: var(--text-muted); font-size: .8rem; }
.dsv-count { color: var(--accent); font-weight: 700; }
.dsv-paused { margin-bottom: 10px; padding: 8px 12px; border-radius: 10px; font-size: .8rem; color: #b45309; background: rgba(217, 119, 6, .10); border: 1px solid rgba(217, 119, 6, .25); }

/* toolbar */
.dsv-top { position: sticky; top: 0; z-index: 8; display: flex; flex-direction: column; gap: 10px; padding: 2px 0 10px; margin-bottom: 4px; background: var(--main-bg, var(--bs-body-bg)); }
.dsv-showing { font-size: .78rem; color: var(--text-muted); white-space: nowrap; }
.dsv-row { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
.dsv-spacer { flex: 1 1 auto; }
.dsv-search { position: relative; flex: 1 1 240px; max-width: 360px; }
.dsv-search i { position: absolute; left: 12px; top: 50%; transform: translateY(-50%); color: var(--text-muted); font-size: .8rem; }
.dsv-search input { width: 100%; height: 36px; padding: 0 14px 0 32px; border: 1px solid var(--card-border); border-radius: 999px; background: var(--card-bg); color: var(--text-main); font-size: .83rem; outline: 0; }
.dsv-search input:focus { border-color: var(--accent); box-shadow: 0 0 0 4px rgba(var(--accent-rgb, 37, 99, 235), .14); }
.dsv-btn { display: inline-flex; align-items: center; gap: 6px; height: 36px; padding: 0 18px; border: 1px solid var(--card-border); border-radius: 999px; background: var(--card-bg); color: var(--text-main); font-size: .82rem; font-weight: 600; transition: background .15s, border-color .15s, transform .1s; }
.dsv-btn:hover:not(:disabled) { border-color: var(--accent); color: var(--accent); }
.dsv-btn:active:not(:disabled) { transform: translateY(1px); }
.dsv-btn.on { color: var(--accent); border-color: var(--accent); background: rgba(var(--accent-rgb, 37, 99, 235), .08); }
.dsv-btn.primary { color: #fff; border-color: transparent; background: linear-gradient(135deg, var(--accent), var(--accent-2, var(--accent))); box-shadow: 0 4px 12px rgba(var(--accent-rgb, 37, 99, 235), .3); }
.dsv-btn.primary:hover:not(:disabled) { color: #fff; filter: brightness(1.06); }
.dsv-btn.warn { color: #b45309; border-color: rgba(217, 119, 6, .4); background: rgba(217, 119, 6, .08); }
.dsv-btn:disabled { opacity: .6; }
.dsv-chev { font-size: .7rem; }
.dsv-badge { padding: 0 7px; border-radius: 999px; font-size: .7rem; color: #fff; background: var(--accent); }
.dsv-cards { display: grid; grid-template-columns: repeat(auto-fill, minmax(170px, 230px)); gap: 12px; }
.dsv-cards.sz-medium { grid-template-columns: repeat(auto-fill, minmax(220px, 300px)); }
.dsv-cards.sz-wide { grid-template-columns: repeat(auto-fill, minmax(300px, 440px)); }
.dsv-cards.sz-fill { grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); }
.dsv-stat { --c: 100, 116, 139; display: flex; align-items: center; gap: 12px; padding: 9px 14px; border: 1px solid var(--card-border); border-radius: 14px; background: var(--card-bg); box-shadow: var(--shadow-sm); color: inherit; text-align: left; cursor: pointer; transition: border-color .15s, background .15s; }
.dsv-stat:hover { border-color: rgba(var(--c), .6); }
.dsv-stat.on { border-color: rgb(var(--c)); background: rgba(var(--c), .08); }
.dsv-stat-ico { flex: none; width: 38px; height: 38px; display: inline-flex; align-items: center; justify-content: center; border-radius: 10px; font-size: 1.1rem; background: rgba(var(--c), .14); color: rgb(var(--c)); }
.dsv-stat-txt { display: flex; flex-direction: column; min-width: 0; line-height: 1.15; }
.dsv-stat-txt small { font-size: .68rem; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: var(--text-muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.dsv-stat-txt b { font-size: 1.3rem; font-weight: 800; color: rgb(var(--c)); font-variant-numeric: tabular-nums; }
.dsv-statusrow { padding-top: 10px; border-top: 1px dashed var(--card-border); flex-wrap: nowrap; }
.dsv-cap { flex: none; font-size: .68rem; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; color: var(--text-muted); }
.dsv-pills { display: flex; gap: 8px; overflow-x: auto; padding-bottom: 2px; }

.dsv-pill { --c: 100, 116, 139; flex: none; display: inline-flex; align-items: center; gap: 6px; padding: 4px 12px; border: 1px solid rgba(var(--c), .28); border-radius: 999px; background: rgba(var(--c), .10); color: rgb(var(--c)); font-size: .76rem; font-weight: 600; }
.dsv-pill i { font-size: .45rem; }
.dsv-pill b { padding: 0 6px; border-radius: 999px; background: rgba(var(--c), .18); }
.dsv-pill.on { background: rgb(var(--c)); color: #fff; }
.dsv-pill.on b { background: rgba(255, 255, 255, .25); }
.c-success { --c: 16, 185, 129; } .c-warning { --c: 217, 119, 6; } .c-danger { --c: 239, 68, 68; }
.c-info { --c: 14, 165, 233; } .c-primary { --c: var(--accent-rgb, 37, 99, 235); } .c-secondary { --c: 100, 116, 139; } .c-dark { --c: 51, 65, 85; }

.dsv-chips { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-bottom: 12px; }
.dsv-fchip { display: inline-flex; align-items: center; gap: 6px; padding: 3px 4px 3px 11px; border-radius: 999px; font-size: .76rem; color: var(--accent); background: rgba(var(--accent-rgb, 37, 99, 235), .10); border: 1px solid rgba(var(--accent-rgb, 37, 99, 235), .25); }
.dsv-fchip b { color: var(--text-main); }
.dsv-fchip button { display: inline-flex; padding: 0 4px; border: 0; border-radius: 50%; background: transparent; color: inherit; }

.dsv-bulk { position: sticky; top: calc(var(--dsv-top, 0px) + 8px); z-index: 6; display: flex; flex-wrap: wrap; align-items: center; gap: 10px; margin-bottom: 12px; padding: 10px 14px; border-radius: var(--radius, 12px); color: #fff; background: var(--accent); }
.dsv-bulk .btn-outline-primary, .dsv-bulk .btn-outline-success { color: #fff; border-color: rgba(255, 255, 255, .6); }
.dsv-bulk .btn-link { color: #fff; }

/* table */
.dsv-card { position: relative; max-height: var(--dsv-max, 72vh); overflow: auto; border: 1px solid var(--card-border); border-radius: var(--radius, 12px); background: var(--card-bg); box-shadow: var(--shadow-sm); }
.dsv-table { width: 100%; border-collapse: separate; border-spacing: 0; font-size: .83rem; }
.dsv-table th { position: sticky; top: 0; z-index: 3; padding: 10px 12px; white-space: nowrap; text-align: left; font-size: .68rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--text-muted); background: var(--sb-hover, #eff4fc); user-select: none; }
.dsv-table th { padding: 9px 14px; border-bottom: 1px solid var(--card-border); }
.dsv-table td { padding: 5px 14px; white-space: nowrap; border: 0; border-bottom: 1px solid var(--card-border); vertical-align: middle; line-height: 1.35; background: var(--card-bg); }
.dsv-table tbody tr:nth-child(even) td { background: color-mix(in srgb, var(--sb-hover, #eff4fc) 45%, var(--card-bg)); }
.dsv-table tbody tr.clk { cursor: pointer; }
.dsv-table th.dsv-nosort { cursor: default; }
.dsv-table tbody tr:last-child td { border-bottom: 0; }
.dsv-table tbody tr:hover td { background: rgba(var(--accent-rgb, 37, 99, 235), .07); }
.dsv-table tbody tr.sel td { background: rgba(var(--accent-rgb, 37, 99, 235), .12); }
.dsv-table th.dsv-chk, .dsv-table td.dsv-chk { width: 52px; min-width: 52px; padding: 5px 4px 5px 14px !important; overflow: visible; }
.dsv-table th.dsv-chk .ds-chk, .dsv-table td.dsv-chk .ds-chk { display: inline-grid; margin: 0; }
.dsv-pp { position: relative; display: inline-flex; margin: 0; }
.dsv-pp select { appearance: none; -webkit-appearance: none; height: 36px; padding: 0 34px 0 16px; border: 1px solid var(--card-border); border-radius: 999px; background: var(--card-bg) url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 16 16' fill='%2364748b'%3E%3Cpath d='M1.6 5.3a.8.8 0 0 1 1.1 0L8 10.6l5.3-5.3a.8.8 0 1 1 1.1 1.1l-5.9 5.9a.8.8 0 0 1-1.1 0L1.6 6.4a.8.8 0 0 1 0-1.1z'/%3E%3C/svg%3E") no-repeat right 14px center; color: var(--text-main); font-size: .82rem; font-weight: 600; outline: 0; cursor: pointer; transition: border-color .15s; }
.dsv-pp select:hover, .dsv-pp select:focus { border-color: var(--accent); }
.dsv-pp select:focus { box-shadow: 0 0 0 4px rgba(var(--accent-rgb, 37, 99, 235), .14); }
/* the shared Columns button gets the same pill look as the other toolbar buttons */
.dsv-row :deep(.col-toggle > .btn-reload) { display: inline-flex; align-items: center; gap: 6px; height: 36px; padding: 0 18px; border: 1px solid var(--card-border); border-radius: 999px; background: var(--card-bg); color: var(--text-main); font-size: .82rem; font-weight: 600; box-shadow: none; }
.dsv-row :deep(.col-toggle > .btn-reload:hover), .dsv-row :deep(.col-toggle > .btn-reload[aria-expanded="true"]) { border-color: var(--accent); color: var(--accent); }
.dsv-chk { width: 40px; padding-right: 0 !important; }
.dsv-num { text-align: right !important; font-variant-numeric: tabular-nums; }
.dsv-cell { display: block; max-width: 260px; overflow: hidden; text-overflow: ellipsis; }
.dsv-null { color: var(--text-muted); opacity: .7; }
.dsv-yn { padding: 2px 9px; border-radius: 999px; font-size: .72rem; font-weight: 700; }
.dsv-yn.yes { color: #047857; background: rgba(16, 185, 129, .14); }
.dsv-yn.no { color: var(--text-muted); background: rgba(100, 116, 139, .14); }
.dsv-actions-h, .dsv-actions { position: sticky; right: 0; text-align: right !important; background: var(--card-bg); }
.dsv-actions-h { z-index: 4; background: var(--sb-hover, #eff4fc); }
.dsv-table tbody tr:nth-child(even) .dsv-actions { background: color-mix(in srgb, var(--sb-hover, #eff4fc) 45%, var(--card-bg)); }
.dsv-table tbody tr:hover .dsv-actions { background: color-mix(in srgb, var(--accent) 7%, var(--card-bg)); }
.dsv-table tbody tr.sel .dsv-actions { background: color-mix(in srgb, var(--accent) 12%, var(--card-bg)); }
.dsv-actions { box-shadow: -8px 0 10px -8px rgba(15, 23, 42, .12); }
.dsv-actions { display: table-cell; white-space: nowrap; width: 1%; padding-left: 10px !important; padding-right: 14px !important; }
.dsv-ab { display: inline-flex; align-items: center; justify-content: center; gap: 5px; min-width: 24px; height: 24px; margin-left: 2px; padding: 0 7px; border: 1px solid var(--card-border); border-radius: 999px; background: var(--card-bg); color: var(--text-muted); font-size: .7rem; line-height: 1; font-weight: 600; transition: all .15s; }
.dsv-ab:hover { color: var(--accent); border-color: var(--accent); background: rgba(var(--accent-rgb, 37, 99, 235), .08); }
.dsv-ab.ok { color: #047857; border-color: rgba(16, 185, 129, .35); background: rgba(16, 185, 129, .08); }
.dsv-ab.info { color: #0369a1; border-color: rgba(14, 165, 233, .35); background: rgba(14, 165, 233, .08); }
.dsv-ab.bad { color: #dc2626; border-color: rgba(239, 68, 68, .3); background: rgba(239, 68, 68, .06); }
.dsv-ab.bad:hover { background: rgba(239, 68, 68, .14); border-color: #ef4444; color: #dc2626; }
.dsv-skel td { padding: 12px; }
.dsv-skel span { display: block; height: 14px; border-radius: 6px; background: linear-gradient(90deg, rgba(100, 116, 139, .12), rgba(100, 116, 139, .22), rgba(100, 116, 139, .12)); background-size: 200% 100%; animation: dsv-shimmer 1.2s linear infinite; }
@keyframes dsv-shimmer { to { background-position: -200% 0; } }

.dsv-empty { display: flex; flex-direction: column; align-items: center; gap: 6px; padding: 44px 16px; text-align: center; border: 2px dashed rgba(var(--accent-rgb, 37, 99, 235), .3); border-radius: var(--radius, 12px); color: var(--text-muted); }
.dsv-empty strong { color: var(--text-main); font-size: 1rem; }
.dsv-empty .dsv-btn { margin-top: 8px; }
.dsv-empty-icon { display: inline-flex; align-items: center; justify-content: center; width: 54px; height: 54px; border-radius: 16px; font-size: 1.5rem; color: var(--accent); background: rgba(var(--accent-rgb, 37, 99, 235), .10); }

/* add / edit window (teleported, so :deep) */
:deep(.dsm) { border: 0; border-radius: 16px; overflow: hidden; box-shadow: 0 24px 60px rgba(15, 23, 42, .3); }
.dsm-head { display: flex; align-items: center; gap: 12px; padding: 16px 22px; border-bottom: 1px solid var(--card-border); }
.dsm-chip { display: inline-flex; align-items: center; justify-content: center; width: 40px; height: 40px; border-radius: 10px; color: #fff; font-size: 1.1rem; background: var(--accent); }
.dsm-title { margin: 0; font-size: 1.1rem; font-weight: 700; color: var(--text-main); }
.dsm-id { margin-left: 8px; font-size: .8rem; font-weight: 600; color: var(--text-muted); }
.dsm-sub { font-size: .84rem; color: var(--text-muted); }
.dsm-x { margin-left: auto; display: inline-flex; padding: 8px; border: 0; border-radius: 10px; background: transparent; color: var(--text-muted); }
.dsm-x:hover { background: rgba(100, 116, 139, .14); color: var(--text-main); }
.dsm-body { padding: 20px 22px 6px; overflow-y: auto; }
.dsm-foot { display: flex; align-items: center; justify-content: flex-end; gap: 10px; padding: 12px 22px; border-top: 1px solid var(--card-border); background: var(--card-bg); }
.dsm-hint { margin-right: auto; font-size: .72rem; color: var(--text-muted); }
.dsm-hint kbd { padding: 1px 6px; border-radius: 5px; font-size: .68rem; color: var(--text-main); background: var(--card-bg); border: 1px solid var(--card-border); box-shadow: none; }
@media (max-width: 640px) {
    .dsv-hint, .dsm-hint { display: none; }
    .dsv-statusrow { flex-wrap: wrap; }
}
.dsv-bulk :deep(.btn) { border-radius: 999px; padding-left: 16px; padding-right: 16px; }
.dsm-x { border-radius: 50%; }
/* ---- phones: header, toolbar and one card per record ---- */
@media (max-width: 640px) {
    .dsv-head { flex-wrap: wrap; }
    .dsv-head .btn { margin-left: 0 !important; }
    .dsv-spacer { display: none; }
    .dsv-top { position: static; }
    .dsv-cards { grid-template-columns: repeat(2, 1fr); gap: 10px; }
    .dsv-showing { display: none; }
    .dsv-search { flex: 1 1 100%; max-width: none; }
    .dsv-row > .dsv-btn { flex: 1 1 auto; justify-content: center; }
    .dsv-statusrow { flex-wrap: wrap; }
    .dsv-bulk { top: 0; }
    .dsv-card { max-height: none; overflow: visible; padding-top: 0; border: 0; background: transparent; box-shadow: none; }
    .dsv-card::before { display: none; }
    .dsv-table, .dsv-table tbody, .dsv-table tr, .dsv-table td { display: block; width: 100%; }
    .dsv-table thead { display: none; }
    .dsv-table tbody tr { margin-bottom: 10px; padding: 8px 14px 10px; border: 1px solid var(--card-border); border-radius: 12px; background: var(--card-bg); box-shadow: var(--shadow-sm); }
    .dsv-table td { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 6px 0; border: 0; white-space: normal; text-align: right !important; background: transparent !important; }
    .dsv-table td[data-label]::before { content: attr(data-label); flex: none; max-width: 42%; font-size: .68rem; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; text-align: left; color: var(--text-muted); }
    .dsv-table td.dsv-chk { width: 100%; justify-content: flex-start; padding-bottom: 8px; border-bottom: 1px dashed var(--card-border); }
    .dsv-cell { max-width: 100%; text-align: right; overflow-wrap: anywhere; white-space: normal; }
    .dsv-table td.dsv-actions { position: static; justify-content: flex-end; flex-wrap: wrap; margin-top: 4px; padding-top: 10px; border-top: 1px dashed var(--card-border); box-shadow: none; }
    .dsv-ab { margin-left: 0; }
    .dsv-skel td { display: block; }
}
.dsv :deep(.btn) { border-radius: 999px; }
</style>
