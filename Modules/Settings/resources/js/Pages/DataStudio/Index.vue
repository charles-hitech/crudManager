<script setup>
import SmartLink from '@/Components/SmartLink.vue';
import SearchSelect from '@/Components/SearchSelect.vue';
import { pinHeaders, withMasterPin } from '@/composables/useConfirm.js';
import { computed, onMounted, reactive, ref, watch } from 'vue';
import MonitorPager from '../../Components/MonitorPager.vue';
import { toast } from '../../Components/useToast.js';
import AppModal from '@/Components/AppModal.vue';
import RecordForm from '../../Components/RecordForm.vue';
import { Head, router } from '@inertiajs/vue3';
import { api, errorText, fieldErrors } from '../../Components/crudApi.js';
import ConditionBuilder from '../../Components/ConditionBuilder.vue';
import DsCheck from '../../Components/DsCheck.vue';
import { formIn, inForm } from '../../Components/crudRules.js';
import CreateTableModal from '../../Components/CreateTableModal.vue';
import ScreenSettings from '../../Components/ScreenSettings.vue';
import { useTablesLive } from '../../Components/useTablesLive.js';
import StatusEditor from '../../Components/StatusEditor.vue';
import MobileToolbar from '@/Components/MobileToolbar.vue';
import MobilePanel from '@/Components/MobilePanel.vue';

const props = defineProps({ widgets: Array, tables: Array, menuSections: Array, meta: Object, canWrite: Boolean, canSchema: Boolean, githubBranches: { type: Array, default: () => [] } });

// ---- the list of screens: search + page size + pagination (in the browser; the list is small) ----
const search = ref('');
const perPage = ref(12);
const page = ref(1);
const view = ref(localStorage.getItem('ds:view') === 'list' ? 'list' : 'grid'); // Grid (cards) or List (table); remembered
const setView = (v) => { view.value = v; localStorage.setItem('ds:view', v); };
const isFiltered = computed(() => search.value.trim() !== '' || perPage.value !== 12);
function resetList() { search.value = ''; perPage.value = 12; page.value = 1; }
const filtered = computed(() => {
    const q = search.value.trim().toLowerCase();
    return q ? props.widgets.filter((w) => [w.title, w.table_name, w.slug].some((v) => String(v).toLowerCase().includes(q))) : props.widgets;
});
const totalPages = computed(() => Math.max(1, Math.ceil(filtered.value.length / perPage.value)));
const paged = computed(() => filtered.value.slice((page.value - 1) * perPage.value, page.value * perPage.value));
const range = computed(() => (filtered.value.length ? `${(page.value - 1) * perPage.value + 1}–${Math.min(page.value * perPage.value, filtered.value.length)}` : '0'));
watch([search, perPage], () => { page.value = 1; });

// ---- editor state: null = list view, object = building / editing a widget ----
const ed = ref(null);
const tab = ref('columns');
const busy = ref(false);
const message = ref('');
const errors = ref({});

const syncCaps = [
    { key: 'erply_pull', cap: 'pull', label: 'Pull one record from Erply' },
    { key: 'shopify_push', cap: 'push', label: 'Push to Shopify, per row and for selected rows' },
];
const num = (n) => Number(n ?? 0).toLocaleString();
const tabs = computed(() => [
    { key: 'columns', label: 'Columns', count: ed.value?.config?.columns.filter((c) => c.show_in_list).length ?? 0 },
    { key: 'status', label: 'Status', count: ed.value?.config?.status ? ed.value.config.status.values.length : null },
    { key: 'conditions', label: 'Conditions', count: ed.value?.config?.conditions.length ?? 0 },
    { key: 'sync', label: 'Sync', count: null },
    { key: 'settings', label: 'Settings', count: null },
]);
// ---- is this title / URL name free? (same rules as saving; checked a moment after typing stops) ----
const avail = reactive({ title: null, slug: null }); // null = not checked, 'busy', { ok, message }
let availTimer = null;
let availSeq = 0;
function checkAvail() {
    clearTimeout(availTimer);
    const e = ed.value;
    if (!e) return;
    const title = (e.title ?? '').trim();
    const slug = (e.slug ?? '').trim();
    avail.title = title ? 'busy' : null;
    avail.slug = slug ? 'busy' : null;
    if (!title && !slug) return;
    availTimer = setTimeout(async () => {
        const seq = ++availSeq;
        const q = new URLSearchParams({ title, slug, ...(e.id ? { id: e.id } : {}) });
        const r = await api(`/settings/data-studio/check?${q}`, 'GET');
        if (seq !== availSeq) return; // a newer check is running
        avail.title = title ? (r.ok ? r.body.title ?? null : null) : null;
        avail.slug = slug ? (r.ok ? r.body.slug ?? null : null) : null;
    }, 400);
}
watch(() => [ed.value?.title, ed.value?.slug, ed.value?.id], checkAvail);
const slugify = (s) => s.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 80);

function startNew() {
    ed.value = { id: null, title: '', slug: '', table_name: '', per_page: 25, is_active: false, config: null, slugTouched: false };
    tab.value = 'columns';
    message.value = '';
    errors.value = {};
}

async function loadColumns(table, widgetId = null) {
    busy.value = true;
    message.value = '';
    const r = await api(`/settings/data-studio/columns?table=${encodeURIComponent(table)}${widgetId ? '&widget=' + widgetId : ''}`);
    busy.value = false;
    if (!r.ok) {
        message.value = errorText(r);
        toast('danger', message.value);
        return null;
    }
    return r.body;
}

// Linked tables: a column can show the name of the row it points at (users.name for user_id) instead of the id.
const refCols = reactive({}); // table -> column names, loaded when needed
async function colsOf(t) {
    if (!t || refCols[t]) return;
    const r = await api(`/settings/data-studio/columns?table=${encodeURIComponent(t)}`);
    if (r.ok) refCols[t] = r.body.config.columns.map((c) => c.name);
}
const primeRefs = () => (ed.value?.config?.columns ?? []).forEach((c) => c.ref && colsOf(c.ref.table));
async function setRefTable(c, t) {
    if (!t) { c.ref = null; return; }
    await colsOf(t);
    const names = refCols[t] ?? [];
    const label = ['name', 'title', 'label', 'username', 'email', 'code', 'sku'].find((n) => names.includes(n)) ?? names.find((n) => n !== 'id') ?? '';
    c.ref = { table: t, key: 'id', label_col: label };
}
const refTableOptions = computed(() => [{ value: '', label: 'No link' }, ...(props.tables ?? [])]);

// "No results" in the table picker -> create the table (modal), then pick it
const ct = reactive({ open: false, name: '' });
function openCreateTable(name, close) {
    close?.();
    Object.assign(ct, { open: true, name });
}
function tableCreated(name) {
    ct.open = false;
    router.reload({ only: ['tables'], onSuccess: () => pickTable(name) });
    toast('success', `Table ${name} created.`);
}
async function pickTable(table) {
    if (!ed.value) return;
    ed.value.table_name = table;
    ed.value.config = null;
    if (!table) return;
    const body = await loadColumns(table);
    if (!body) return;
    ed.value.config = body.config;
    primeRefs();
    ed.value.gate = body.sync_gate;
    ed.value.indexed = body.indexed ?? [];
    ed.value.encrypted = body.encrypted ?? [];
    ed.value.encryptable = body.encryptable ?? {};
    ed.value.protectionOn = body.protection_on !== false;
    ed.value.tableRows = body.table_rows ?? 0;
    ed.value.readOnly = body.read_only;
    if (!ed.value.title) ed.value.title = table.replace(/_/g, ' ').replace(/\b\w/g, (m) => m.toUpperCase());
    if (!ed.value.slugTouched) ed.value.slug = slugify(table);
}

async function edit(w) {
    startNew();
    const body = await loadColumns(w.table_name, w.id);
    if (!body) return;
    ed.value = { ...body.widget, table_name: w.table_name, config: body.config, gate: body.sync_gate, indexed: body.indexed ?? [], encrypted: body.encrypted ?? [], encryptable: body.encryptable ?? {}, protectionOn: body.protection_on !== false, tableRows: body.table_rows ?? 0, readOnly: body.read_only, slugTouched: true };
    primeRefs();
}

async function save() {
    const e = ed.value;
    busy.value = true;
    message.value = '';
    errors.value = {};
    const payload = { title: e.title, slug: e.slug, table_name: e.table_name, per_page: e.per_page, is_active: e.is_active, config: e.config };
    const r = e.id ? await api(`/settings/data-studio/${e.id}`, 'PUT', payload) : await api('/settings/data-studio', 'POST', payload);
    busy.value = false;
    if (!r.ok) {
        errors.value = fieldErrors(r.body);
        message.value = errorText(r);
        toast('danger', message.value);
        return;
    }
    ed.value = null;
    // The page is re-rendered from scratch (new menu items, fresh shared props), so the message waits in sessionStorage and shows as a toast there.
    sessionStorage.setItem('ds:flash', JSON.stringify({ type: 'success', text: 'Data screen saved.' }));
    router.visit('/settings/data-studio', { preserveState: false });
}

// What deleting a screen touches, said before asking for the master password.
function impactText(w) {
    const lines = [`"${w.title}" and its Menu Management item will be removed; anyone using the screen loses it.`];
    if (w.rows > 0) lines.push(`The table "${w.table_name}" has about ${num(w.rows)} rows. They are NOT deleted, but nobody can view or edit them from this screen any more.`);
    else lines.push(`The table "${w.table_name}" and its data are not touched.`);
    if (w.push || w.pull) lines.push(`Its ${[w.pull && 'Erply pull', w.push && 'Shopify push'].filter(Boolean).join(' and ')} buttons will go too (the sync jobs themselves are not affected).`);
    return lines.join('\n');
}

async function remove(w) {
    message.value = '';
    const done = await withMasterPin({ title: 'Delete data screen?', message: impactText(w), confirmText: 'Delete', tone: 'danger' }, async (pin) => {
        const r = await api(`/settings/data-studio/${w.id}`, 'DELETE', null, pinHeaders(pin));
        if (r.ok) return null;
        const pinError = r.body?.errors?.master_password?.[0] ?? (r.status === 422 || r.status === 429 ? r.body?.message : null);
        if (pinError) return pinError; // wrong PIN: ask again with the server's message
        message.value = errorText(r);
        toast('danger', message.value);
        return null;
    });
    if (done && !message.value) {
        sessionStorage.setItem('ds:flash', JSON.stringify({ type: 'success', text: 'Data screen deleted.' }));
        router.visit('/settings/data-studio', { preserveState: false });
    }
}

// Live row counts (socket): the table list and screen cards re-read their counts when any table changes.
const { connected: live } = useTablesLive(() => {
    if (document.hidden) return;
    router.reload({ only: ['widgets', 'tables'], preserveScroll: true, preserveState: true });
});


// A message left by the page before a full reload (saved / deleted).
onMounted(() => {
    try {
        const m = JSON.parse(sessionStorage.getItem('ds:flash') ?? 'null');
        if (m) {
            sessionStorage.removeItem('ds:flash');
            toast(m.type, m.text);
        }
    } catch { /* ignore */ }
});

// ---- preview (right of the tabs): what the Add form will look like ----
// Preview: the Add or the Edit form (a column can be in one of them only).
const previewOpen = ref(false);
const previewMode = ref('add'); // 'list' | 'add' | 'edit'
// RecordForm (the real Add / Edit form) is fed the configuration being edited.
const previewDef = computed(() => ({ columns: ed.value?.config?.columns ?? [], conditions: ed.value?.config?.conditions_enabled === false ? [] : (ed.value?.config?.conditions ?? []), pk: 'id' }));

// ---- columns: which form a field is in, and drag-and-drop order (the order is the list order and the form order) ----
function setFormIn(c, v) {
    c.form_in = v;
    c.show_in_form = v !== 'none';
}
// Two checkboxes (Add form, Edit form): both = Both, none = not in a form.
function setForm(c, which, on) {
    const add = which === 'add' ? on : inForm(c, 'add');
    const edit = which === 'edit' ? on : inForm(c, 'edit');
    setFormIn(c, add && edit ? 'both' : add ? 'add' : edit ? 'edit' : 'none');
}
// Sorting / filtering a big table on a column that has no database index is slow: hint it.
function needsIndex(c, kind) {
    if (!ed.value || ed.value.readOnly || (ed.value.tableRows ?? 0) < 2000) return false;
    const on = kind === 'sort' ? c.show_in_list && c.sortable !== false : c.filterable;
    return !!on && !(ed.value.indexed ?? []).includes(c.name);
}
function idxTip(c) {
    return `No database index on "${c.name}" and this table has about ${(ed.value.tableRows ?? 0).toLocaleString()} rows: sorting / filtering by it can be slow. Ask the developer to add an index (Settings > System Monitor > Migrations & schema).`;
}
const indexHints = computed(() => (ed.value?.config?.columns ?? []).filter((c) => needsIndex(c, 'sort') || needsIndex(c, 'filter')).map((c) => c.name));
// Encrypt: a data operation (converts the stored rows), so it runs now with the master PIN - it is not part of the screen's Save.
function isEnc(c) {
    return (ed.value?.encrypted ?? []).includes(c.name);
}
function encLock(c) {
    if (isEnc(c)) return null; // always allowed to switch back
    if (!ed.value?.id) return 'Save the screen first, then encrypt columns';
    if (ed.value.readOnly) return 'System table: view only';
    if (!ed.value.protectionOn) return 'Data Protection is switched off in Settings';
    if (ed.value.config?.status?.column === c.name) return 'The status column cannot be encrypted';
    return ed.value.encryptable?.[c.name] ?? null;
}
const encBusy = ref('');
async function toggleEncrypt(c) {
    const on = !isEnc(c);
    if (encBusy.value || (on && encLock(c))) return;
    const done = await withMasterPin({
        title: on ? 'Encrypt this column?' : 'Back to plain text?',
        message: on
            ? `"${c.label || c.name}" (${c.name}) will be stored scrambled in the database. The values already saved are converted now. People still see the real value here; the search box finds exact matches only, and the column can no longer be sorted, filtered or charted. Keep a safe copy of APP_KEY.`
            : `"${c.label || c.name}" (${c.name}) will be stored as plain text again. The saved values are converted back now.`,
        confirmText: on ? 'Encrypt' : 'Make plain',
    }, async (pin) => {
        encBusy.value = c.name;
        const r = await api('/settings/data-studio/encrypt', 'POST', { table: ed.value.table_name, column: c.name, on }, pinHeaders(pin));
        encBusy.value = '';
        if (r.ok) {
            const list = new Set(ed.value.encrypted ?? []);
            on ? list.add(c.name) : list.delete(c.name);
            ed.value.encrypted = [...list];
            if (on) { c.filterable = false; c.sortable = false; }
            toast('success', r.body?.message || (on ? 'Column encrypted.' : 'Column is plain text again.'));
            return null;
        }
        const pinError = r.body?.errors?.master_password?.[0] ?? (r.status === 429 ? r.body?.message : null);
        if (pinError) return pinError;
        toast('danger', errorText(r));
        return null;
    });
    return done;
}
const dragFrom = ref(null);
const dragOver = ref(null);
function startDrag(i, e) {
    dragFrom.value = i;
    e.dataTransfer.effectAllowed = 'move';
    e.dataTransfer.setData('text/plain', String(i));
    const tr = e.target.closest('tr');
    if (tr) e.dataTransfer.setDragImage(tr, 16, 16);
}
function endDrag() {
    dragFrom.value = null;
    dragOver.value = null;
}
function dropRow(to) {
    const from = dragFrom.value;
    endDrag();
    if (from === null || from === to) return;
    const cols = ed.value.config.columns;
    cols.splice(to, 0, cols.splice(from, 1)[0]);
}
const listCols = computed(() => ed.value?.config?.columns.filter((c) => c.show_in_list) ?? []);
const previewRow = reactive({});
const errMsg = (k) => errors.value[k] ?? '';
const anyColError = computed(() => Object.keys(errors.value).some((k) => k.startsWith('config.columns')));
</script>

<template>
    <div class="ds container-fluid">
        <Head title="Data Studio" />
        <!-- ================= HOME ================= -->
        <template v-if="!ed">
            <header class="ds-hero">
                <span class="ds-chip"><i class="bi bi-database-gear"></i></span>
                <div>
                    <h2 class="ds-title">Data Studio</h2>
                    <p class="ds-sub">Create list, add, edit and delete pages from any table, each with its own menu item. No coding or code changes needed.</p>
                    <p class="ds-steps-hint"><b>1</b> Pick a table <span>·</span> <b>2</b> Choose its columns and options <span>·</span> <b>3</b> Save: the page and its menu item are ready.</p>
                    <p class="ds-extra">Status badges, filters, rules and Erply / Shopify sync are optional.</p>
                </div>
                <SmartLink href="/settings/data-protection" class="btn btn-outline-secondary ms-auto" title="Choose which columns are stored encrypted"><i class="bi bi-shield-lock"></i> Data Protection</SmartLink>
                <button v-if="canWrite" class="btn btn-primary" @click="startNew"><i class="bi bi-plus-lg"></i> New data screen</button>
            </header>
            <div v-if="message" class="alert alert-danger py-2">{{ message }}</div>

            <MobileToolbar v-if="widgets.length" :stats-hint="filtered.length" :filters-count="search.trim() ? 1 : 0" />

            <MobilePanel v-if="widgets.length" kind="filters">
            <div class="ds-list-bar">
                <span v-if="live" class="ds-live" title="Row counts update the moment a table changes (socket)"><i class="bi bi-circle-fill"></i> Live</span>
                <div class="ds-search"><i class="bi bi-search"></i><input v-model="search" type="search" autocomplete="off" placeholder="Search screens by name or table…"></div>
                <label class="ds-per">Show
                    <select v-model.number="perPage"><option :value="6">6</option><option :value="12">12</option><option :value="24">24</option><option :value="48">48</option></select>
                    per page
                </label>
                <button v-if="isFiltered" type="button" class="ds-reset" @click="resetList"><i class="bi bi-arrow-counterclockwise"></i> Reset</button>
                <span class="ds-count">{{ range }} of {{ filtered.length }}</span>
                <span class="ds-view" role="group" aria-label="View">
                    <button type="button" :class="{ on: view === 'grid' }" title="Grid" @click="setView('grid')"><i class="bi bi-grid"></i></button>
                    <button type="button" :class="{ on: view === 'list' }" title="List" @click="setView('list')"><i class="bi bi-list-ul"></i></button>
                </span>
            </div>
            </MobilePanel>
            <div v-if="widgets.length && !filtered.length" class="ds-nomatch"><i class="bi bi-search"></i> No screen matches "{{ search }}". <button type="button" class="btn btn-sm btn-link p-0" @click="search = ''">Clear search</button></div>

            <div v-if="view === 'grid'" class="ds-grid">
                <article v-for="w in paged" :key="w.id" class="ds-card" :class="{ off: !w.is_active }">
                    <div class="ds-card-top">
                        <span class="ds-icon"><i class="bi bi-table"></i></span>
                        <span :class="['ds-pill', w.is_active ? 'on' : 'off']">{{ w.is_active ? 'Live' : 'Off' }}</span>
                    </div>
                    <h5 class="ds-card-title">{{ w.title }}</h5>
                    <div class="ds-table"><i class="bi bi-hdd-stack"></i> <code>{{ w.table_name }}</code></div>
                    <div class="ds-facts">
                        <span><strong>{{ num(w.rows) }}</strong> rows</span>
                        <span><strong>{{ w.columns }}</strong> columns</span>
                    </div>
                    <div class="ds-tags">
                        <span v-if="w.status" class="ds-tag"><i class="bi bi-circle-fill"></i> Status</span>
                        <span v-if="w.pull" class="ds-tag"><i class="bi bi-cloud-download"></i> Erply pull</span>
                        <span v-else-if="w.pull_paused" class="ds-tag ds-tag-off" :title="w.pull_paused"><i class="bi bi-pause-circle"></i> Pull paused</span>
                        <span v-if="w.push" class="ds-tag"><i class="bi bi-cloud-upload"></i> Shopify push</span>
                        <span v-else-if="w.push_paused" class="ds-tag ds-tag-off" :title="w.push_paused"><i class="bi bi-pause-circle"></i> Push paused</span>
                    </div>
                    <div class="ds-actions">
                        <SmartLink :href="`/settings/data/${w.slug}`" class="btn btn-sm btn-primary"><i class="bi bi-box-arrow-up-right"></i> Open</SmartLink>
                        <button v-if="canWrite" class="btn btn-sm btn-outline-secondary" @click="edit(w)"><i class="bi bi-pencil"></i> Edit</button>
                        <button v-if="canWrite" class="btn btn-sm btn-outline-danger ms-auto" title="Delete" @click="remove(w)"><i class="bi bi-trash"></i></button>
                    </div>
                </article>

                <button v-if="canWrite" class="ds-card ds-new" @click="startNew">
                    <span class="ds-icon"><i class="bi bi-plus-lg"></i></span>
                    <strong>{{ widgets.length ? 'Add another table' : 'Create your first data screen' }}</strong>
                    <small>Pick a table, choose its columns, save. The page and menu item appear at once.</small>
                </button>
            </div>
            <!-- List view: one row per screen -->
            <div v-else-if="paged.length" class="ds-tablewrap">
                <table class="ds-tbl">
                    <thead><tr><th>Screen</th><th>Table</th><th class="ds-r">Rows</th><th class="ds-r">Columns</th><th>Features</th><th>Status</th><th class="ds-r">Actions</th></tr></thead>
                    <tbody>
                        <tr v-for="w in paged" :key="w.id" :class="{ off: !w.is_active }">
                            <td class="ds-t-name">{{ w.title }}</td>
                            <td><code>{{ w.table_name }}</code></td>
                            <td class="ds-r">{{ num(w.rows) }}</td>
                            <td class="ds-r">{{ w.columns }}</td>
                            <td>
                                <span v-if="w.status" class="ds-tag">Status</span>
                                <span v-if="w.pull" class="ds-tag">Erply pull</span>
                                <span v-else-if="w.pull_paused" class="ds-tag ds-tag-off" :title="w.pull_paused">Pull paused</span>
                                <span v-if="w.push" class="ds-tag">Shopify push</span>
                                <span v-else-if="w.push_paused" class="ds-tag ds-tag-off" :title="w.push_paused">Push paused</span>
                            </td>
                            <td><span :class="['ds-pill', w.is_active ? 'on' : 'off']">{{ w.is_active ? 'Live' : 'Off' }}</span></td>
                            <td class="ds-r ds-t-act">
                                <SmartLink :href="`/settings/data/${w.slug}`" class="btn btn-sm btn-primary"><i class="bi bi-box-arrow-up-right"></i> Open</SmartLink>
                                <button v-if="canWrite" class="btn btn-sm btn-outline-secondary" @click="edit(w)"><i class="bi bi-pencil"></i> Edit</button>
                                <button v-if="canWrite" class="btn btn-sm btn-outline-danger" title="Delete" @click="remove(w)"><i class="bi bi-trash"></i></button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <MonitorPager v-if="filtered.length > perPage" :page="page" :total-pages="totalPages" :total="filtered.length" @go="(p) => (page = p)" />

            <p class="ds-note"><i class="bi bi-signpost-2"></i> Every data screen also gets a menu item in <SmartLink href="/menu-manager">Menu Management</SmartLink> (section "Data"), where it can be renamed, reordered or deleted.</p>
        </template>

        <!-- ================= EDITOR ================= -->
        <template v-else>
            <header class="ds-hero ds-hero-sm">
                <button type="button" class="ds-back" title="Back to the list of screens" @click="ed = null"><i class="bi bi-arrow-left"></i><span>Back</span></button>
                <span class="ds-chip ds-chip-sm"><i class="bi bi-database-gear"></i></span>
                <div>
                    <h2 class="ds-title">{{ ed.id ? 'Edit data screen' : 'New data screen' }}</h2>
                    <p class="ds-sub">{{ ed.config ? 'Shape the columns, status, rules and sync below, then save.' : 'Start by picking the table this screen will manage.' }}</p>
                </div>
            </header>
            <div v-if="message" class="alert alert-danger py-2">{{ message }}</div>

            <section class="ds-panel">
                <h6 class="ds-panel-title"><span class="ds-step-no">1</span> Basics</h6>
                <div class="ds-fields">
                    <div class="ds-f ds-f-table">
                        <label class="ds-label">Table</label>
                        <SearchSelect :model-value="ed.table_name" :options="tables" :disabled="!!ed.id || busy" placeholder="Select a table…" :invalid="!!errMsg('table_name')" @update:model-value="pickTable">
                            <template #empty="{ query, close }">
                                <span class="d-block">No table{{ query ? ' "' + query + '"' : '' }}.</span>
                                <button v-if="canSchema" type="button" class="btn btn-sm btn-primary mt-2" @mousedown.prevent="openCreateTable(query, close)"><i class="bi bi-plus-lg me-1"></i>Create table{{ query ? ' "' + query + '"' : '' }}</button>
                                <span v-else class="d-block small text-muted mt-1">Ask a system super admin to create it.</span>
                            </template>
                        </SearchSelect>
                        <div v-if="errMsg('table_name')" class="ds-err">{{ errMsg('table_name') }}</div>
                        <div v-else-if="ed.id" class="ds-help">The table cannot be changed after saving.</div>
                    </div>
                    <div class="ds-f">
                        <label class="ds-label">Title <small>(menu name)</small></label>
                        <input autocomplete="off" v-model="ed.title" class="ds-input" :class="{ bad: errMsg('title') || avail.title?.ok === false, good: avail.title?.ok }" placeholder="e.g. Erply Brands" @input="errors.title = ''">
                        <div v-if="errMsg('title')" class="ds-err">{{ errMsg('title') }}</div>
                        <div v-else-if="avail.title === 'busy'" class="ds-help"><span class="spinner-border spinner-border-sm me-1"></span>Checking…</div>
                        <div v-else-if="avail.title?.ok" class="ds-ok"><i class="bi bi-check-circle-fill me-1"></i>Available</div>
                        <div v-else-if="avail.title?.ok === false" class="ds-err"><i class="bi bi-x-circle-fill me-1"></i>{{ avail.title.message }}</div>
                    </div>
                    <div class="ds-f">
                        <label class="ds-label">URL name</label>
                        <div class="ds-url" :class="{ bad: errMsg('slug') || avail.slug?.ok === false, good: avail.slug?.ok }"><span>/settings/data/</span><input autocomplete="off" v-model="ed.slug" placeholder="erply-brands" @input="ed.slugTouched = true; errors.slug = ''"></div>
                        <div v-if="errMsg('slug')" class="ds-err">{{ errMsg('slug') }}</div>
                        <div v-else-if="avail.slug === 'busy'" class="ds-help"><span class="spinner-border spinner-border-sm me-1"></span>Checking…</div>
                        <div v-else-if="avail.slug?.ok" class="ds-ok"><i class="bi bi-check-circle-fill me-1"></i>Available</div>
                        <div v-else-if="avail.slug?.ok === false" class="ds-err"><i class="bi bi-x-circle-fill me-1"></i>{{ avail.slug.message }}</div>
                    </div>
                    <div class="ds-f ds-f-pp">
                        <label class="ds-label">Rows per page</label>
                        <div class="ds-seg" role="radiogroup" aria-label="Rows per page">
                            <button v-for="n in [...new Set([10, 20, 25, 50, 100, Number(ed.per_page) || 25])].sort((x, y) => x - y)" :key="n" type="button" role="radio" :aria-checked="Number(ed.per_page) === n" :class="{ on: Number(ed.per_page) === n }" @click="ed.per_page = n">{{ n }}</button>
                        </div>
                    </div>
                    <div class="ds-f ds-f-sm">
                        <label class="ds-label">Screen</label>
                        <label class="ds-toggle"><input autocomplete="off" id="crud-active" v-model="ed.is_active" type="checkbox"><span class="ds-track"></span><span>{{ ed.is_active ? 'Live' : 'Off' }}</span></label>
                    </div>
                </div>
            </section>

            <div v-if="!ed.config && !busy" class="ds-empty"><i class="bi bi-arrow-up-circle"></i> Pick a table above to load its columns.</div>
            <div v-if="busy && !ed.config" class="text-muted">Loading columns…</div>

            <template v-if="ed.config">
                <h6 class="ds-panel-title mt-4"><span class="ds-step-no">2</span> Configure</h6>
                <nav class="ds-steps">
                    <button v-for="(t, i) in tabs" :key="t.key" type="button" :class="['ds-step', { active: tab === t.key }]" @click="tab = t.key">
                        <span>{{ t.label }}</span>
                        <span v-if="t.count !== null" class="ds-step-count">{{ t.count }}</span>
                        <span v-if="t.key === 'columns' && anyColError" class="badge bg-danger ms-1">!</span>
                    </button>
                    <button type="button" class="ds-prevbtn" @click="previewOpen = true"><i class="bi bi-eye"></i> Live preview</button>
                </nav>
                <div class="row g-3">
                    <div class="col-12"><div class="ds-panel ds-panel-body">
                        <!-- Columns -->
                        <div v-show="tab === 'columns'" class="table-responsive">
                            <table class="table table-sm align-middle ds-cols table-keep">
                                <thead><tr><th class="ds-grip-h" title="Drag the handle to change the order of columns (list and form)"></th><th><span class="ds-tip" tabindex="0">Column <i class="bi bi-info-circle"></i><span class="ds-tipbox"><b>Column</b>The real column name in the database table. It cannot be changed here.</span></span></th><th><span class="ds-tip" tabindex="0">Label <i class="bi bi-info-circle"></i><span class="ds-tipbox"><b>Label</b>The name people see on the screen (list heading, form field, filter). Write it in plain words, e.g. "Created at".</span></span></th><th style="min-width:130px"><span class="ds-tip" tabindex="0">Field type <i class="bi bi-info-circle"></i><span class="ds-tipbox"><b>Field type</b>The kind of input in the Add / Edit form: text, number, date, Yes/No switch, dropdown (select), long text… It also decides how the value is shown in the list.</span></span></th><th><span class="ds-tip" tabindex="0">List <i class="bi bi-info-circle"></i><span class="ds-tipbox"><b>List</b>Show this column in the list table. Off = hidden from the list (it can still be in the forms). Sort needs List on.</span></span></th><th><span class="ds-tip" tabindex="0">Form <i class="bi bi-info-circle"></i><span class="ds-tipbox"><b>Form</b>Where this field is asked for: in both the Add and Edit forms, only one of them, or neither.</span></span></th><th><span class="ds-tip" tabindex="0">Required <i class="bi bi-info-circle"></i><span class="ds-tipbox"><b>Required</b>The field cannot be saved empty in the Add / Edit form. A red tick means a value must always be given.</span></span></th><th><span class="ds-tip" tabindex="0">Search <i class="bi bi-info-circle"></i><span class="ds-tipbox"><b>Search</b>The single search box above the list looks inside this column. Type any word and rows that contain it are found. Best for names, titles, emails, notes.</span></span></th><th><span class="ds-tip" tabindex="0">Filter <i class="bi bi-info-circle"></i><span class="ds-tipbox"><b>Filter</b>Adds a control for this column inside the Filters panel (dropdown, Yes/No or from–to) so people can pick exact values. Best for status, type, dates, amounts.</span></span></th><th><span class="ds-tip" tabindex="0">Sort <i class="bi bi-info-circle"></i><span class="ds-tipbox"><b>Sort</b>On: people can click this column title in the list to sort by it (A→Z, newest first…). Off: the title is plain.</span></span></th><th><span class="ds-tip" tabindex="0">Read-only <i class="bi bi-info-circle"></i><span class="ds-tipbox"><b>Read-only</b>People can see the value but cannot change it, even in the Edit form. Good for ids, dates and system values.</span></span></th><th><span class="ds-tip" tabindex="0">Encrypt <i class="bi bi-info-circle"></i><span class="ds-tipbox"><b>Encrypt</b>Stores this column scrambled in the database (a copy of the database shows nothing readable). People still see the real value here, and the search box finds exact matches only. Cannot be sorted, filtered or charted. Needs the master password and converts the saved values now.</span></span></th><th style="min-width:210px"><span class="ds-tip end" tabindex="0">Linked table <i class="bi bi-info-circle"></i><span class="ds-tipbox"><b>Linked table</b>For a column that stores the id of a row in another table (e.g. user_id). Pick that table and the column to show, so people see the name ("Super Admin") instead of the number.</span></span></th><th><span class="ds-tip end" tabindex="0">Options (a,b,c) <i class="bi bi-info-circle"></i><span class="ds-tipbox"><b>Options</b>Only for the "select" field type: the dropdown choices, separated by commas, e.g. debug,info,warning,error.</span></span></th></tr></thead>
                                <tbody>
                                    <tr v-for="(c, i) in ed.config.columns" :key="c.name" :class="{ 'ds-over': dragOver === i && dragFrom !== null && dragFrom !== i, 'ds-dragging': dragFrom === i }" @dragover.prevent="dragOver = i" @drop.prevent="dropRow(i)">
                                        <td class="ds-grip"><span draggable="true" title="Drag to reorder" @dragstart="startDrag(i, $event)" @dragend="endDrag"><i class="bi bi-grip-vertical"></i></span></td>
                                        <td data-label="Column" class="ds-name"><code>{{ c.name }}</code><i v-if="isEnc(c)" class="bi bi-lock-fill ds-lock" title="Stored encrypted"></i></td>
                                        <td data-label="Label"><input autocomplete="off" v-model="c.label" class="form-control form-control-sm"></td>
                                        <td data-label="Field type"><select v-model="c.field_type" class="form-select form-select-sm ds-type"><option v-for="t in meta.fieldTypes" :key="t" :value="t">{{ t }}</option></select></td>
                                        <td class="ds-c" data-label="List"><DsCheck v-model="c.show_in_list" title="List" /></td>
                                        <td class="ds-c" data-label="Form"><select class="form-select form-select-sm ds-form" :value="c.form_in || (c.show_in_form ? 'both' : 'none')" title="Where this field appears" @change="setFormIn(c, $event.target.value)"><option value="both">Add + Edit</option><option value="add">Add only</option><option value="edit">Edit only</option><option value="none">No form</option></select></td>
                                        <td class="ds-c" data-label="Required"><DsCheck v-model="c.required" variant="req" title="Required" /></td>
                                        <td class="ds-c" data-label="Search"><DsCheck v-model="c.searchable" title="Search" /></td>
                                        <td class="ds-c" data-label="Filter"><DsCheck :model-value="c.filterable && !isEnc(c)" :disabled="isEnc(c)" :title="isEnc(c) ? 'Not available for encrypted columns' : 'Filter'" @update:model-value="c.filterable = $event" /><i v-if="needsIndex(c, 'filter')" class="bi bi-lightning-charge-fill ds-idx" :title="idxTip(c)"></i></td>
                                        <td class="ds-c" data-label="Sort"><DsCheck :model-value="c.show_in_list && c.sortable !== false && !isEnc(c)" :disabled="!c.show_in_list || isEnc(c)" :title="isEnc(c) ? 'Not available for encrypted columns' : c.show_in_list ? 'Sort' : 'Turn on List first'" @update:model-value="c.sortable = $event" /><i v-if="needsIndex(c, 'sort')" class="bi bi-lightning-charge-fill ds-idx" :title="idxTip(c)"></i></td>
                                        <td class="ds-c" data-label="Read-only"><DsCheck v-model="c.readonly" variant="ro" title="Read-only" /></td>
                                        <td class="ds-c" data-label="Encrypt"><DsCheck variant="enc" :model-value="isEnc(c)" :disabled="!!encLock(c) || !!encBusy" :title="encLock(c) || (isEnc(c) ? 'Encrypted - click to make plain again' : 'Encrypt this column')" @update:model-value="toggleEncrypt(c)" /></td>
                                        <td data-label="Linked table" class="ds-ref">
                                            <SearchSelect small :model-value="c.ref?.table ?? ''" :options="refTableOptions" placeholder="No link" @update:model-value="setRefTable(c, $event)" />
                                            <select v-if="c.ref" v-model="c.ref.label_col" class="form-select form-select-sm mt-1" title="Which column of the linked table is shown">
                                                <option v-for="n in (refCols[c.ref.table] ?? [c.ref.label_col])" :key="n" :value="n">shows {{ n }}</option>
                                            </select>
                                        </td>
                                        <td data-label="Options (a,b,c)" :class="{ 'ds-none': c.field_type !== 'select' }">
                                            <input autocomplete="off" v-if="c.field_type === 'select'" class="form-control form-control-sm"
                                                :value="c.options.map((o) => o.value).join(',')"
                                                @change="c.options = $event.target.value.split(',').map((v) => v.trim()).filter(Boolean).map((v) => ({ value: v, label: v }))">
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                            <div v-if="indexHints.length" class="ds-idxnote"><i class="bi bi-lightning-charge-fill"></i><span><b>Speed tip:</b> {{ indexHints.join(', ') }} {{ indexHints.length > 1 ? 'are' : 'is' }} used for sorting or filtering but {{ indexHints.length > 1 ? 'have' : 'has' }} no database index, and this table has about {{ (ed.tableRows ?? 0).toLocaleString() }} rows. It works, but gets slower as the table grows. Switch off Sort / Filter for rarely used columns, or add an index.</span></div>\n                            <p class="ds-legend"><b>List</b> show as a column · <b>Form</b> where the field appears (Add + Edit, Add only, Edit only, none) · <b>Sort</b> the list title can be clicked to sort · <b>Required</b> must be filled · <b>Search</b> the top search box looks in this column (type a word) · <b>Filter</b> a control in the Filters panel to pick exact values (dropdown, Yes/No, from-to) · <b>Read-only</b> cannot be edited</p>
                        </div>

                        <!-- Status -->
                        <div v-show="tab === 'status'">
                            <StatusEditor :config="ed.config" :table="ed.table_name" :colors="meta.colors" />
                        </div>

                        <!-- Conditions -->
                        <div v-show="tab === 'conditions'">
                            <ConditionBuilder v-model="ed.config.conditions" :columns="ed.config.columns" :status="ed.config.status" :can-push="ed.gate.push.supported" :can-pull="ed.gate.pull.supported" :table="ed.table_name" :enabled="ed.config.conditions_enabled !== false" @enable="ed.config.conditions_enabled = true" />
                        </div>

                        <!-- Settings -->
                        <div v-show="tab === 'settings'">
                            <ScreenSettings :config="ed.config" :title="ed.title" :menu-sections="menuSections" :read-only="!!ed.readOnly" />
                            <div v-if="errMsg('config.menu.icon') || errMsg('config.menu.section') || errMsg('config.form.add') || errMsg('config.toggles')" class="ds-err">{{ errMsg('config.menu.icon') || errMsg('config.menu.section') || errMsg('config.form.add') || errMsg('config.toggles') }}</div>
                        </div>

                        <!-- Sync -->
                        <div v-show="tab === 'sync'">
                            <p class="text-muted small mb-3">Sync buttons only appear on the screen while Settings allow them (the switch is on and Erply / Shopify is configured). Listing, adding, editing and deleting never depend on this.</p>
                            <div v-for="s in syncCaps" :key="s.key" class="mb-3">
                                <template v-if="ed.gate[s.cap].supported">
                                    <div class="form-check form-switch">
                                        <input autocomplete="off" :id="'crud-' + s.key" v-model="ed.config.sync[s.key].enabled" class="form-check-input" type="checkbox" :disabled="!ed.gate[s.cap].available && !ed.config.sync[s.key].enabled">
                                        <label :for="'crud-' + s.key" class="form-check-label">{{ s.label }} <span class="text-muted">({{ ed.gate[s.cap].entity }})</span></label>
                                    </div>
                                    <div v-if="!ed.gate[s.cap].available" class="ds-help ds-paused"><i class="bi bi-pause-circle"></i> {{ ed.gate[s.cap].reason }} <SmartLink href="/settings">Open Settings</SmartLink></div>
                                </template>
                                <div v-else class="text-muted small"><i class="bi bi-slash-circle"></i> {{ s.label }}: not available for this table.</div>
                            </div>
                            <div v-if="errMsg('config.sync.shopify_push') || errMsg('config.sync.erply_pull')" class="text-danger small">{{ errMsg('config.sync.shopify_push') || errMsg('config.sync.erply_pull') }}</div>
                        </div>
                    </div></div>

                </div>

                <div class="ds-savebar">
                    <span class="text-muted small"><i class="bi bi-signpost-2"></i> Saving also creates / updates its item in Menu Management.</span>
                    <button class="btn btn-primary" :disabled="busy || !canWrite" @click="save"><i class="bi bi-check-lg"></i> {{ busy ? 'Saving…' : 'Save data screen' }}</button>
                    <button class="btn btn-outline-secondary btn-sm ms-2" @click="ed = null">Cancel</button>
                </div>
            </template>
        </template>

        <!-- Live preview: how the list and the Add / Edit form will look with the current settings -->
        <AppModal :show="previewOpen" dialog-class="modal-lg modal-dialog-scrollable modal-dialog-centered" content-class="dsp" @close="previewOpen = false">
            <div class="dsp-head">
                <span class="dsp-title"><i class="bi bi-eye"></i> Live preview <small>{{ ed?.title || '' }}</small></span>
                <span class="ds-pv"><button v-for="v in [['list', 'List'], ['add', 'Add form'], ['edit', 'Edit form']]" :key="v[0]" type="button" :class="{ on: previewMode === v[0] }" @click="previewMode = v[0]">{{ v[1] }}</button></span>
                <button type="button" class="dsp-x" aria-label="Close" @click="previewOpen = false"><i class="bi bi-x-lg"></i></button>
            </div>
            <div class="dsp-body">
                <template v-if="ed?.config">
                    <div v-if="previewMode === 'list'" class="table-responsive">
                        <table class="table table-sm align-middle dsp-table">
                            <thead><tr><th v-for="c in listCols" :key="c.name">{{ c.label }}</th></tr></thead>
                            <tbody><tr v-for="n in 3" :key="n"><td v-for="c in listCols" :key="c.name"><span class="dsp-skel"></span></td></tr></tbody>
                        </table>
                        <div v-if="!listCols.length" class="text-muted small">No list columns ticked.</div>
                    </div>
                    <RecordForm v-else :def="previewDef" :form="previewRow" :mode="previewMode" />
                </template>
            </div>
        </AppModal>

        <CreateTableModal :show="ct.open" :name="ct.name" :github-branches="githubBranches" @close="ct.open = false" @created="tableCreated" />
    </div>
</template>

<style scoped>
.ds-hero { display: flex; align-items: center; gap: 16px; padding: 18px 20px; margin-bottom: 18px; border-radius: 12px; border: 1px solid var(--card-border); background: var(--card-bg); }
.ds-chip, .ds-icon { display: inline-flex; align-items: center; justify-content: center; flex: none; color: #fff; background: var(--accent); }
.ds-chip { width: 48px; height: 48px; border-radius: 10px; font-size: 1.4rem; }
.ds-icon { width: 36px; height: 36px; border-radius: 8px; font-size: 1.05rem; }
.ds-title { margin: 0; font-size: 1.35rem; font-weight: 700; }
.ds-sub { margin: 2px 0 0; color: var(--text-main); opacity: .8; max-width: 680px; }
.ds-steps-hint { margin: 6px 0 0; font-size: .84rem; color: var(--text-muted); }
.ds-steps-hint b { display: inline-flex; align-items: center; justify-content: center; width: 18px; height: 18px; margin-right: 2px; border-radius: 50%; font-size: .7rem; color: var(--text-main); background: rgba(100, 116, 139, .2); }
.ds-steps-hint span { margin: 0 6px; opacity: .6; }
.ds-extra { margin: 2px 0 0; font-size: .8rem; color: var(--text-muted); opacity: .85; }

.ds-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(270px, 1fr)); gap: 16px; }
.ds-card { position: relative; display: flex; flex-direction: column; gap: 8px; padding: 18px 18px 14px; border: 1px solid var(--card-border); border-radius: 12px; background: var(--card-bg); }

.ds-card.off { opacity: .72; }
.ds-card-top { display: flex; align-items: center; justify-content: space-between; }
.ds-card-title { margin: 4px 0 0; font-weight: 700; }
.ds-table { color: var(--text-muted); font-size: .8rem; }
.ds-table code { color: inherit; background: rgba(100, 116, 139, .12); padding: 1px 7px; border-radius: 6px; }
.ds-facts { display: flex; gap: 14px; font-size: .8rem; color: var(--text-muted); }
.ds-facts strong { color: var(--text-main); }
.ds-tags { display: flex; flex-wrap: wrap; gap: 6px; min-height: 22px; }
.ds-tag { font-size: .72rem; font-weight: 600; padding: 2px 9px; border-radius: 999px; color: var(--text-main); background: rgba(100, 116, 139, .14); }
.ds-tag i { font-size: .6rem; margin-right: 3px; }
.ds-ro { display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px; border-radius: 999px; color: #b45309; background: rgba(217, 119, 6, .10); }
.ds-tag-off { color: var(--text-muted); background: rgba(100, 116, 139, .14); }
.ds-paused { color: #b45309; font-size: .78rem; margin-top: 4px; }
.ds-actions { display: flex; gap: 6px; margin-top: auto; padding-top: 10px; border-top: 1px dashed var(--card-border); }
.ds-pill { font-size: .66rem; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; padding: 3px 9px; border-radius: 999px; }
.ds-pill.on { color: #047857; background: rgba(16, 185, 129, .14); }
.ds-pill.off { color: var(--text-muted); background: rgba(100, 116, 139, .16); }
.ds-new { align-items: center; justify-content: center; text-align: center; min-height: 210px; cursor: pointer; border: 1px dashed rgba(100, 116, 139, .6); background: transparent; color: var(--text-main); }

.ds-new small { color: var(--text-muted); }
.ds-live { display: inline-flex; align-items: center; gap: 5px; padding: 3px 10px; border-radius: 999px; font-size: .75rem; font-weight: 600; background: rgba(22, 163, 74, .12); color: #15803d; }
.ds-live i { font-size: .5rem; }
.ds-list-bar { display: flex; flex-wrap: wrap; align-items: center; gap: 12px 16px; margin-bottom: 14px; }
.ds-search { position: relative; flex: 1 1 260px; max-width: 380px; }
.ds-search i { position: absolute; left: 13px; top: 50%; transform: translateY(-50%); color: var(--text-muted); font-size: .8rem; }
.ds-search input { width: 100%; height: 38px; padding: 0 14px 0 34px; border: 1px solid var(--card-border); border-radius: 999px; background: var(--card-bg); color: var(--text-main); font-size: .86rem; outline: 0; }
.ds-search input:focus { border-color: var(--accent); }
.ds-per { display: inline-flex; align-items: center; gap: 8px; margin: 0; font-size: .84rem; color: var(--text-muted); }
.ds-per select { height: 34px; padding: 0 10px; border: 1px solid var(--card-border); border-radius: 8px; background: var(--card-bg); color: var(--text-main); font-size: .84rem; }
.ds-count { margin-left: auto; font-size: .82rem; color: var(--text-muted); }
.ds-reset { display: inline-flex; align-items: center; gap: 6px; height: 34px; padding: 0 14px; border: 1px solid var(--card-border); border-radius: 999px; background: var(--card-bg); color: var(--text-main); font-size: .82rem; font-weight: 600; }
.ds-reset:hover { color: var(--accent); }
.ds-view { display: inline-flex; border: 1px solid var(--card-border); border-radius: 8px; overflow: hidden; }
.ds-view button { width: 38px; height: 34px; border: 0; background: var(--card-bg); color: var(--text-muted); }
.ds-view button.on { color: #fff; background: var(--accent); }
.ds-tablewrap { overflow-x: auto; border: 1px solid var(--card-border); border-radius: 12px; background: var(--card-bg); }
.ds-tbl { width: 100%; border-collapse: collapse; font-size: .88rem; }
.ds-tbl th { padding: 11px 16px; text-align: left; white-space: nowrap; font-size: .72rem; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: var(--text-muted); background: rgba(100, 116, 139, .08); }
.ds-tbl td { padding: 13px 16px; vertical-align: middle; border: 0; white-space: nowrap; }
.ds-tbl tbody tr:hover td { background: rgba(100, 116, 139, .05); }
.ds-tbl tr.off td { opacity: .7; }
.ds-tbl .ds-r { text-align: right; }
.ds-tbl code { color: inherit; background: rgba(100, 116, 139, .12); padding: 1px 7px; border-radius: 6px; }
.ds-t-name { font-weight: 700; }
.ds-t-act { display: table-cell; }
.ds-t-act .btn + .btn { margin-left: 6px; }
.ds-nomatch { padding: 18px; margin-bottom: 14px; text-align: center; color: var(--text-muted); border: 1px dashed rgba(100, 116, 139, .5); border-radius: 12px; }
.ds-note { margin: 16px 2px 0; color: var(--text-muted); font-size: .8rem; }

/* tabs: one bar, the open tab is filled */
.ds-steps { display: flex; align-items: center; gap: 4px; padding: 4px; margin-bottom: 18px; border: 1px solid var(--card-border); border-radius: 10px; background: var(--card-bg); }
.ds-step { display: inline-flex; align-items: center; gap: 8px; padding: 8px 18px; border: 0; border-radius: 8px; background: transparent; color: var(--text-main); font-weight: 600; font-size: .92rem; }
.ds-step:hover:not(.active) { background: rgba(100, 116, 139, .12); }
.ds-step.active { color: var(--accent); background: rgba(var(--accent-rgb, 37, 99, 235), .12); }
.ds-step-count { padding: 1px 8px; border-radius: 999px; font-size: .72rem; color: var(--text-main); background: rgba(100, 116, 139, .18); }
.ds-step.active .ds-step-count { color: var(--accent); background: rgba(var(--accent-rgb, 37, 99, 235), .18); }
.ds-prev-head { display: flex; align-items: center; gap: 8px; color: #fff; font-size: .8rem; background: linear-gradient(135deg, var(--accent), var(--accent-2, var(--accent))); border-radius: calc(var(--radius, 12px) - 1px) calc(var(--radius, 12px) - 1px) 0 0; }
.ds-savebar { position: sticky; bottom: 0; z-index: 5; display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-top: 18px; padding: 12px 16px; border: 1px solid rgba(var(--accent-rgb, 37, 99, 235), .4); border-radius: var(--radius, 12px); background: var(--card-bg); box-shadow: 0 -6px 24px rgba(15, 23, 42, .12); }
.ds-hero-sm { padding: 14px 18px; gap: 14px; }
.ds-back { display: inline-flex; align-items: center; gap: 8px; flex: none; height: 38px; padding: 0 16px 0 6px; border: 1px solid var(--card-border); border-radius: 999px; background: var(--card-bg); color: var(--text-main); font-size: .84rem; font-weight: 600; box-shadow: var(--shadow-sm); transition: border-color .15s, color .15s, background .15s, box-shadow .15s; }
.ds-back > i { display: inline-flex; align-items: center; justify-content: center; width: 26px; height: 26px; border-radius: 50%; background: rgba(var(--accent-rgb, 37, 99, 235), .10); color: var(--accent); font-size: .9rem; transition: transform .15s, background .15s, color .15s; }
.ds-back:hover { border-color: var(--accent); color: var(--accent); box-shadow: 0 0 0 4px rgba(var(--accent-rgb, 37, 99, 235), .10); }
.ds-back:hover > i { transform: translateX(-2px); background: var(--accent); color: #fff; }
.ds-back:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
.ds-chip-sm { width: 40px; height: 40px; border-radius: 10px; font-size: 1.15rem; }
.ds-panel { padding: 16px 18px; margin-bottom: 16px; border: 1px solid var(--card-border); border-radius: var(--radius, 12px); background: var(--card-bg); box-shadow: var(--shadow-sm); }
.ds-panel-body { padding: 14px 16px; margin-bottom: 0; }
.ds-panel-title { display: flex; align-items: center; gap: 8px; margin: 0 0 12px; font-weight: 700; }
.ds-panel-title .ds-step-no { display: inline-flex; flex: none; align-items: center; justify-content: center; width: 24px; height: 24px; border-radius: 50%; font-size: .78rem; line-height: 1; }
.ds-panel-title .ds-step-no { color: #fff; background: var(--accent); }
.ds-fields { display: flex; flex-wrap: wrap; gap: 14px 16px; align-items: flex-start; }
.ds-f { flex: 1 1 200px; min-width: 180px; }
.ds-f-table { flex: 1.3 1 260px; }
.ds-f-sm { flex: 0 0 120px; min-width: 110px; }
.ds-f-pp { flex: 0 0 auto; min-width: 0; }
.ds-seg { display: inline-flex; height: 38px; padding: 3px; gap: 2px; border-radius: 10px; background: rgba(100, 116, 139, .12); }
.ds-seg button { min-width: 42px; padding: 0 10px; border: 0; border-radius: 8px; background: transparent; color: var(--text-muted); font-size: .85rem; font-weight: 600; }
.ds-seg button:hover:not(.on) { color: var(--text-main); background: rgba(100, 116, 139, .14); }
.ds-seg button.on { background: var(--card-bg); color: var(--text-main); box-shadow: 0 1px 3px rgba(15, 23, 42, .2); }
.ds-label { display: block; margin-bottom: 5px; font-size: .72rem; font-weight: 700; letter-spacing: .03em; text-transform: uppercase; color: var(--text-muted); }
.ds-label small { text-transform: none; font-weight: 500; letter-spacing: 0; }
.ds-input, .ds-url { width: 100%; height: 38px; border: 1px solid var(--card-border); border-radius: 10px; background: var(--card-bg); color: var(--text-main); font-size: .85rem; }
.ds-input { padding: 0 12px; outline: 0; }
.ds-input:focus, .ds-url:focus-within { border-color: var(--accent); box-shadow: 0 0 0 4px rgba(var(--accent-rgb, 37, 99, 235), .14); }
.ds-input.bad, .ds-url.bad { border-color: #ef4444; }
.ds-url { display: flex; align-items: center; overflow: hidden; }
.ds-url span { align-self: stretch; display: flex; align-items: center; padding: 0 10px; font-size: .78rem; color: var(--text-muted); background: rgba(var(--accent-rgb, 37, 99, 235), .07); border-right: 1px solid var(--card-border); white-space: nowrap; }
.ds-url input { flex: 1; min-width: 0; height: 100%; padding: 0 10px; border: 0; outline: 0; background: transparent; color: inherit; }
.ds-ok { margin-top: 4px; font-size: .75rem; color: #16a34a; }
.ds-input.good, .ds-url.good { border-color: #16a34a; }
.ds-err { margin-top: 4px; font-size: .75rem; color: #ef4444; }
.ds-help { margin-top: 4px; font-size: .72rem; color: var(--text-muted); }
.ds-toggle { display: inline-flex; align-items: center; gap: 8px; height: 38px; cursor: pointer; font-weight: 600; font-size: .85rem; }
.ds-toggle input { display: none; }
.ds-track { position: relative; width: 38px; height: 22px; border-radius: 999px; background: rgba(100, 116, 139, .35); transition: background .15s; }
.ds-track::after { content: ''; position: absolute; top: 3px; left: 3px; width: 16px; height: 16px; border-radius: 50%; background: #fff; transition: transform .15s; }
.ds-toggle input:checked + .ds-track { background: var(--accent); }
.ds-toggle input:checked + .ds-track::after { transform: translateX(16px); }
.ds-empty { padding: 28px; text-align: center; color: var(--text-muted); border: 2px dashed rgba(var(--accent-rgb, 37, 99, 235), .3); border-radius: var(--radius, 12px); }
.ds-empty i { display: block; margin-bottom: 6px; font-size: 1.6rem; color: var(--accent); }
.ds-tip { position: relative; display: inline-flex; align-items: center; gap: 4px; cursor: help; }
.ds-tip > i { font-size: .72rem; opacity: .6; }
.ds-tip:hover > i, .ds-tip:focus > i { opacity: 1; color: var(--accent); }
.ds-tipbox { display: none; position: absolute; z-index: 30; top: calc(100% + 8px); left: 50%; width: 250px; transform: translateX(-50%); padding: 10px 12px; border-radius: 10px; background: #0f172a; color: #e2e8f0; font-size: .76rem; font-weight: 500; line-height: 1.45; letter-spacing: 0; text-transform: none; text-align: left; white-space: normal; box-shadow: 0 10px 28px rgba(15, 23, 42, .3); pointer-events: none; }
.ds-tipbox b { display: block; margin-bottom: 2px; color: #fff; font-size: .8rem; }
.ds-tipbox::before { content: ''; position: absolute; top: -5px; left: 50%; width: 10px; height: 10px; margin-left: -5px; transform: rotate(45deg); background: #0f172a; }
.ds-tip.end .ds-tipbox { left: auto; right: -10px; transform: none; }
.ds-tip.end .ds-tipbox::before { left: auto; right: 24px; margin-left: 0; }
.ds-tip:hover .ds-tipbox, .ds-tip:focus .ds-tipbox { display: block; }
.ds-type { min-width: 120px; }
.ds-lock { margin-left: 6px; color: #7c3aed; font-size: .8rem; }
.ds-idx { margin-left: 4px; color: #d97706; font-size: .8rem; cursor: help; vertical-align: middle; }
.ds-idxnote { display: flex; gap: 10px; align-items: flex-start; margin: 10px 0 4px; padding: 10px 14px; border: 1px solid rgba(217, 119, 6, .35); border-radius: 10px; background: rgba(245, 158, 11, .09); color: var(--text-main); font-size: .8rem; line-height: 1.45; }
.ds-idxnote > i { color: #d97706; margin-top: 2px; }
.ds-form { min-width: 132px; padding-top: 2px; padding-bottom: 2px; font-size: .78rem; border-radius: 999px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; line-height: 1.6; }
.ds-cols td.ds-ref :deep(.form-select) { display: block; width: 100%; height: 34px; padding-top: 0; padding-bottom: 0; padding-right: 30px; line-height: 32px; border-radius: 999px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; font-size: .8rem; }
.ds-cols td.ds-ref :deep(.form-select > span) { display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.ds-cols td.ds-ref :deep(.form-select:focus) { box-shadow: 0 0 0 3px rgba(var(--accent-rgb, 37, 99, 235), .14); }
.ds-cols td.ds-ref :deep(.dd-panel) { min-width: 290px; max-width: 360px; }
.ds-cols td.ds-ref :deep(.dd-opt) { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.ds-legend { margin: 8px 0 4px; font-size: .78rem; color: var(--text-muted); }
.ds-legend b { color: var(--text-main); }
.ds-cols th:nth-child(n+5):nth-child(-n+12), .ds-cols td:nth-child(n+5):nth-child(-n+12) { text-align: center; }
.ds-grip-h, .ds-grip { width: 26px; padding-right: 0 !important; }
.ds-grip span { display: inline-flex; padding: 4px 2px; cursor: grab; color: var(--text-muted); font-size: 1.1rem; }
.ds-grip span:hover { color: var(--accent); }
.ds-grip span:active { cursor: grabbing; }
.ds-over td { box-shadow: inset 0 2px 0 var(--accent); }
.ds-dragging { opacity: .45; }
.ds-pv { display: inline-flex; border: 1px solid var(--card-border); border-radius: 8px; overflow: hidden; }
.ds-pv button { height: 30px; padding: 0 14px; border: 0; background: var(--card-bg); color: var(--text-main); font-size: .76rem; }
.ds-pv button.on { color: #fff; background: var(--accent); }
.ds-prevbtn { display: inline-flex; align-items: center; gap: 6px; margin-left: auto; height: 34px; padding: 0 16px; border: 1px solid var(--card-border); border-radius: 999px; background: var(--card-bg); color: var(--text-main); font-size: .82rem; font-weight: 600; }
.ds-prevbtn:hover { border-color: var(--accent); color: var(--accent); }
:deep(.dsp) { border: 0; border-radius: 16px; overflow: hidden; box-shadow: 0 24px 60px rgba(15, 23, 42, .3); }
.dsp-head { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; padding: 14px 20px; border-bottom: 1px solid var(--card-border); }
.dsp-title { display: inline-flex; align-items: center; gap: 8px; font-weight: 700; }
.dsp-title i { color: var(--accent); }
.dsp-title small { font-weight: 500; color: var(--text-muted); }
.dsp-x { margin-left: auto; display: inline-flex; padding: 8px; border: 0; border-radius: 50%; background: transparent; color: var(--text-muted); }
.dsp-x:hover { background: rgba(100, 116, 139, .14); }
.dsp-body { padding: 18px 20px; overflow-y: auto; }
.dsp-table th { font-size: .68rem; text-transform: uppercase; letter-spacing: .05em; color: var(--text-muted); white-space: nowrap; }
.dsp-skel { display: block; min-width: 50px; height: 12px; border-radius: 6px; background: rgba(100, 116, 139, .18); }
.ds-cols { min-width: 960px; }
.ds-cols th, .ds-cols td { padding-left: 8px; padding-right: 8px; }
.ds-cols td:nth-child(3) .form-control { min-width: 150px; }
.ds-fc { display: inline-flex; border: 1px solid var(--card-border); border-radius: 8px; overflow: hidden; }
.ds-fc button { height: 28px; padding: 0 12px; border: 0; border-right: 1px solid var(--card-border); background: var(--card-bg); color: var(--text-muted); font-size: .78rem; }
.ds-fc button:last-child { border-right: 0; }
.ds-fc button:hover:not(.on) { background: rgba(100, 116, 139, .1); }
.ds-fc button.on { color: #fff; background: var(--accent); font-weight: 600; }
.ds-formsel { height: 30px; padding: 0 8px; border: 1px solid var(--card-border); border-radius: 8px; background: var(--card-bg); color: var(--text-main); font-size: .8rem; }
.ds-formsel.f-none { color: var(--text-muted); }
.ds-formsel.f-add, .ds-formsel.f-edit, .ds-formsel.f-both { border-color: var(--accent); color: var(--accent); font-weight: 600; }
/* ---- phones and small tablets ---- */
@media (max-width: 1100px) {
    .ds-hero { flex-wrap: wrap; }
    .ds-hero .btn { margin-left: 0 !important; width: 100%; }
    .ds-hero .ds-back { width: auto; }
    .ds-savebar { flex-wrap: wrap; justify-content: flex-end; }
    .ds-savebar > span { flex: 1 1 100%; }
    .ds-steps { overflow-x: auto; flex-wrap: nowrap; padding-bottom: 4px; }
    .ds-step { flex: none; }
    /* the Columns table becomes one card per column */
    .ds-cols { min-width: 0; }
    .ds-cols thead { display: none; }
    .ds-cols, .ds-cols tbody, .ds-cols tr, .ds-cols td { display: block; width: 100%; }
    .ds-cols tr { position: relative; padding: 12px 12px 8px 42px; margin-bottom: 12px; border: 1px solid var(--card-border); border-radius: 12px; background: var(--card-bg); }
    .ds-cols tr.ds-over { box-shadow: inset 0 3px 0 var(--accent); }
    .ds-cols td { padding: 4px 0 !important; border: 0 !important; text-align: left !important; background: transparent !important; box-shadow: none !important; }
    .ds-cols td[data-label]::before { content: attr(data-label); display: block; margin-bottom: 3px; font-size: .68rem; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: var(--text-muted); }
    .ds-cols td.ds-grip { position: absolute; left: 8px; top: 10px; width: 26px; }
    .ds-cols td.ds-name { font-size: 1rem; }
    .ds-cols td.ds-c { display: inline-flex; align-items: center; gap: 8px; width: auto; margin: 4px 16px 4px 0; }
    .ds-cols td.ds-c::before { display: inline !important; margin: 0 !important; }
    .ds-cols td.ds-none { display: none; }
    .ds-cols td:nth-child(3) .form-control, .ds-cols .ds-type { width: 100%; min-width: 0; }
}
.ds :deep(.btn) { border-radius: 999px; }
.ds :deep(.btn-sm) { padding-left: 14px; padding-right: 14px; }
</style>