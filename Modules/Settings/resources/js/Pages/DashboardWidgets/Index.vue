<script setup>
import PageTitle from '@/Components/PageTitle.vue';
import { computed, reactive, ref, watch } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import AppModal from '@/Components/AppModal.vue';

const props = defineProps({
    widgets: Array, // all widgets in saved order: { id, label, type, enabled, custom?, def? }
    groups: Object, // { count: 'Count blocks', ... }
    sources: Object, // whitelist metadata the builder form is made from
    icons: Array,
    tones: Array,
    canWrite: Boolean,
    blocks: Object, // current block headings
    blockDefaults: Object,
    blockOrder: Array, // block keys in Dashboard order
});

const toRows = (ws) => ws.map((w) => ({ id: w.id, label: w.label, type: w.type, enabled: w.enabled, custom: !!w.custom, def: w.def ?? null, icon: w.icon ?? null, tone: w.tone ?? null, default_label: w.default_label ?? w.label, default_icon: w.default_icon ?? null, styleable: !!w.styleable, sub: w.sub ?? null, default_sub: w.default_sub ?? null, colors: w.colors ?? null, default_colors: w.default_colors ?? null }));
// Local copy of the server list. Every change (confirmed on/off, drag-drop, show/hide all) is saved straight away.
const list = ref(toRows(props.widgets));
watch(() => props.widgets, (ws) => (list.value = toRows(ws))); // after add / edit / delete / save
const saving = ref(false);
const saved = ref(false);

const typeIcon = { count: 'bi-123', table: 'bi-table', chart: 'bi-bar-chart-line' };
const inGroup = (type) => list.value.filter((w) => w.type === type);
// ---- Search: filters rows by name; groups with a match open by themselves, others are hidden ----
const search = ref('');
const blocksOpen = ref(false); // the order / headings card starts collapsed
const q = computed(() => search.value.trim().toLowerCase());
const visibleInGroup = (type) => inGroup(type).filter((w) => !q.value || w.label.toLowerCase().includes(q.value));
const hasMatches = computed(() => Object.keys(props.groups).some((t) => visibleInGroup(t).length));
const enabledCount = computed(() => list.value.filter((w) => w.enabled).length);

// Saves the whole ordered list. On failure the server list is reloaded so the page never shows an unsaved state.
let savedTimer = null;
function persist(done) {
    saving.value = true;
    router.post('/settings/dashboard-widgets', { widgets: list.value.map((w) => ({ id: w.id, enabled: w.enabled })) }, {
        preserveScroll: true,
        onSuccess: () => {
            saved.value = true;
            clearTimeout(savedTimer);
            savedTimer = setTimeout(() => (saved.value = false), 2500);
        },
        onError: () => (list.value = toRows(props.widgets)),
        onFinish: () => { saving.value = false; done?.(); },
    });
}

// ---- Names, icons and colours of the built-in cards + the two block headings ----
const blockLabels = {};
const blockForm = reactive({ ...props.blockDefaults, ...(props.blocks ?? {}) });
watch(() => props.blocks, (b) => { if (b) Object.assign(blockForm, b); });
const orderForm = ref([...(props.blockOrder ?? Object.keys(props.blockDefaults))]);
watch(() => props.blockOrder, (o) => { if (o) orderForm.value = [...o]; });
function moveBlock(i, d) {
    const j = i + d;
    if (j < 0 || j >= orderForm.value.length) return;
    const o = [...orderForm.value];
    [o[i], o[j]] = [o[j], o[i]];
    orderForm.value = o;
}
const styleBox = ref(null); // { w, title, icon, tone }
const tonesLabel = { primary: 'Blue / accent', success: 'Green', warning: 'Orange', danger: 'Red' };
function openStyle(w) {
    styleBox.value = { w, title: w.label === w.default_label ? '' : w.label, sub: w.default_sub && w.sub !== w.default_sub ? (w.sub ?? '') : '', icon: w.icon, tone: w.tone || '', colors: w.default_colors ? { ...w.default_colors, ...(w.colors ?? {}) } : null };
}
function stylePayload() {
    const cards = {};
    for (const w of list.value.filter((x) => x.styleable)) {
        cards[w.id] = { title: w.label === w.default_label ? '' : w.label, sub: w.default_sub && w.sub && w.sub !== w.default_sub ? w.sub : '', icon: w.icon && w.icon !== w.default_icon ? w.icon : null, tone: w.tone || null, colors: w.default_colors ? (w.colors ?? w.default_colors) : undefined };
    }
    const blocks = {};
    for (const k of Object.keys(props.blockDefaults)) blocks[k] = (blockForm[k] ?? '').trim() === props.blockDefaults[k] ? '' : blockForm[k];
    return { cards, blocks, order: orderForm.value };
}
function postStyle(done) {
    saving.value = true;
    router.post('/settings/dashboard-widgets/style', stylePayload(), {
        preserveScroll: true,
        onSuccess: () => { saved.value = true; clearTimeout(savedTimer); savedTimer = setTimeout(() => (saved.value = false), 2500); styleBox.value = null; },
        onError: (e) => { styleErrors.value = e; list.value = toRows(props.widgets); },
        onFinish: () => { saving.value = false; done?.(); },
    });
}
const styleErrors = ref({});
function saveStyleBox() {
    const b = styleBox.value;
    b.w.label = b.title.trim() || b.w.default_label;
    if (b.w.default_sub) b.w.sub = b.sub.trim() || b.w.default_sub;
    b.w.icon = b.icon || b.w.default_icon;
    b.w.tone = b.tone || null;
    if (b.colors) b.w.colors = { ...b.colors };
    styleErrors.value = {};
    postStyle();
}
function resetStyleBox() {
    const b = styleBox.value;
    b.title = ''; b.sub = ''; b.icon = b.w.default_icon; b.tone = ''; if (b.w.default_colors) b.colors = { ...b.w.default_colors };
}

// ---- On / off: ask first, then save ----
function toggleOne(w) {
    if (!props.canWrite) return;
    const hide = w.enabled;
    ask(hide ? 'Hide widget' : 'Show widget', `"${w.label}" will be ${hide ? 'hidden from' : 'shown on'} the Dashboard for all users.`, hide ? 'Hide' : 'Show', (done) => {
        w.enabled = !hide;
        persist(done);
    });
}
function setGroup(type, enabled) {
    const items = inGroup(type).filter((w) => w.enabled !== enabled);
    if (!items.length) return;
    ask(enabled ? 'Show all' : 'Hide all', `${items.length} widget${items.length > 1 ? 's' : ''} will be ${enabled ? 'shown on' : 'hidden from'} the Dashboard for all users.`, enabled ? 'Show all' : 'Hide all', (done) => {
        items.forEach((w) => (w.enabled = enabled));
        persist(done);
    });
}

// ---- Drag and drop (native, inside one group) ----
const dragId = ref(null);
const drop = ref(null); // { id, pos: 'before' | 'after' }
const canDrag = computed(() => props.canWrite && !q.value);
function onDragStart(e, w) {
    dragId.value = w.id;
    e.dataTransfer.effectAllowed = 'move';
    e.dataTransfer.setData('text/plain', w.id);
}
function onDragOver(e, w) {
    const from = list.value.find((x) => x.id === dragId.value);
    if (!from || from.type !== w.type || from.id === w.id) { drop.value = null; return; }
    e.preventDefault();
    const r = e.currentTarget.getBoundingClientRect();
    drop.value = { id: w.id, pos: e.clientY < r.top + r.height / 2 ? 'before' : 'after' };
}
function onDrop(w) {
    const d = drop.value;
    const from = list.value.find((x) => x.id === dragId.value);
    onDragEnd();
    if (!d || !from || from.type !== w.type || from.id === w.id) return;
    const next = list.value.filter((x) => x.id !== from.id);
    const at = next.findIndex((x) => x.id === w.id);
    next.splice(d.pos === 'before' ? at : at + 1, 0, from);
    list.value = next;
    persist();
}
function onDragEnd() { dragId.value = null; drop.value = null; }
// Keyboard fallback: Alt + Arrow up/down on the grip moves the row one place inside its group
function moveBy(w, dir) {
    const same = inGroup(w.type);
    const target = same[same.indexOf(w) + dir];
    if (!target) return;
    const a = list.value.indexOf(w);
    const b = list.value.indexOf(target);
    [list.value[a], list.value[b]] = [list.value[b], list.value[a]];
    persist();
}
// ---- Collapsible groups (remembered in this browser) ----
// Collapsed by default; only groups the user opened are remembered (as open).
const COLLAPSE_KEY = 'dashboard-widgets-open';
const opened = ref({});
try {
    opened.value = JSON.parse(localStorage.getItem(COLLAPSE_KEY) || '{}') || {};
} catch {
    opened.value = {};
}
const collapsed = computed(() => Object.fromEntries(Object.keys(props.groups).map((t) => [t, !q.value && !opened.value[t]])));
function toggleGroup(type) {
    opened.value = { ...opened.value, [type]: !opened.value[type] };
    try {
        localStorage.setItem(COLLAPSE_KEY, JSON.stringify(opened.value));
    } catch {
        /* storage unavailable: still works for this visit */
    }
}

const allOpen = computed(() => Object.keys(props.groups).every((t) => opened.value[t]));
function toggleAllGroups() {
    const open = !allOpen.value;
    opened.value = Object.fromEntries(Object.keys(props.groups).map((t) => [t, open]));
    try {
        localStorage.setItem(COLLAPSE_KEY, JSON.stringify(opened.value));
    } catch {
        /* storage unavailable: still works for this visit */
    }
}

// ---- Confirm modal (replaces the browser confirm box) ----
const confirmBox = ref(null); // { title, message, button, run }
const confirming = ref(false);
function ask(title, message, button, run) {
    confirmBox.value = { title, message, button, run };
}
function doConfirm() {
    const c = confirmBox.value;
    if (!c) return;
    confirming.value = true;
    c.run(() => {
        confirming.value = false;
        confirmBox.value = null;
    });
}
function reset() {
    ask('Reset to default', 'Reset built-in widgets to default (all shown, original order)? Your custom widgets are kept.', 'Reset', (done) =>
        router.post('/settings/dashboard-widgets/reset', {}, { preserveScroll: true, onFinish: done }),
    );
}

// ---- Builder (add / edit a custom widget) ----
const open = ref(false);
const editId = ref(null);
const errors = ref({});
const busy = ref(false);
const blank = () => ({ type: 'count', title: '', source: Object.keys(props.sources ?? {})[0] ?? '', filters: {}, columns: [], group_by: 'day', window: '7', limit: 8, aggregate: 'count', sum_column: '', metric: 'total', style: 'bar', icon: 'bar-chart', tone: 'primary', link: '', size: 'half' });
const form = reactive(blank());
const src = computed(() => props.sources[form.source]);
function toggleF(key, v) {
    const cur = Array.isArray(form.filters[key]) ? form.filters[key] : [];
    const next = cur.includes(v) ? cur.filter((x) => x !== v) : [...cur, v];
    if (next.length) form.filters[key] = next; else delete form.filters[key];
}
const plain = computed(() => Object.entries(props.sources).filter(([, s]) => !s.data_screen));
// Data source dropdown groups; Data Studio screens stay last
const grouped = computed(() => {
    const g = {};
    for (const [k, s] of plain.value) (g[s.group || 'Logs'] ??= []).push([k, s]);
    return Object.entries(g);
});
const screens = computed(() => Object.entries(props.sources).filter(([, s]) => s.data_screen));
const types = { count: 'Count block', table: 'Table / list', chart: 'Chart' };
// A Data Studio screen only offers the kinds of block its Analytics settings switched on
const typeList = computed(() => Object.fromEntries(Object.entries(types).filter(([k]) => !src.value?.data_screen || src.value.blocks?.[k] !== false)));
const windows = { 0: 'All time', 1: 'Today', 7: 'Last 7 days', 14: 'Last 14 days', 30: 'Last 30 days' };

function onSource() {
    form.filters = {};
    form.columns = src.value.columns.slice(0, 4).map((c) => c.key);
    form.group_by = src.value.group_by[0]?.key ?? 'day';
    form.aggregate = 'count';
    form.sum_column = src.value.sums?.[0]?.key ?? '';
    form.metric = 'total';
    if (!src.value.timed) form.window = '0';
    else if (src.value.group?.endsWith('records')) form.window = '1'; // record counts default to "today"
    form.link = src.value.link || '';
    // A Data Studio screen: start from what its Analytics report shows (blocks, style, rows, breakdowns)
    if (src.value.data_screen) {
        const ok = Object.keys(typeList.value).filter((t) => src.value.blocks?.[t === 'count' ? 'count' : t === 'chart' ? 'chart' : 'table'] !== false);
        if (!ok.includes(form.type)) form.type = ok[0] ?? 'count';
        form.style = src.value.style ?? 'bar';
        form.limit = src.value.rows ?? 8;
        form.title = form.title || src.value.label.replace(' (Data Studio)', '');
    }
}
function openNew() {
    Object.assign(form, blank());
    onSource();
    if (!src.value.timed) form.window = '0';
    editId.value = null;
    errors.value = {};
    open.value = true;
}
function openEdit(w) {
    Object.assign(form, blank(), JSON.parse(JSON.stringify(w.def)));
    form.link = form.link ?? '';
    editId.value = w.id;
    errors.value = {};
    open.value = true;
}
function submit() {
    busy.value = true;
    errors.value = {};
    const opts = {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
        onError: (e) => (errors.value = e),
        onFinish: () => (busy.value = false),
    };
    const data = { ...form, filters: { ...form.filters }, columns: [...form.columns] };
    if (editId.value) router.put('/settings/dashboard-widgets/custom/' + editId.value, data, opts);
    else router.post('/settings/dashboard-widgets/custom', data, opts);
}
// Built-in widgets are fixed in code: "Customize" opens the builder as a NEW widget pre-named after it.
function openCopy(w) {
    Object.assign(form, blank(), { type: w.type, title: (w.label + ' (copy)').slice(0, 60) });
    onSource();
    form.window = src.value.timed ? '7' : '0';
    editId.value = null;
    errors.value = {};
    open.value = true;
}
function remove(w) {
    if (!w.custom) {
        // Built-in: "delete" means hide (same confirm and auto-save as the switch)
        if (w.enabled) toggleOne(w);
        return;
    }
    ask('Delete widget', 'Delete the widget "' + w.label + '"? This cannot be undone.', 'Delete', (done) =>
        router.delete('/settings/dashboard-widgets/custom/' + w.id, { preserveScroll: true, onFinish: done }),
    );
}
const firstError = computed(() => Object.values(errors.value)[0]);
</script>

<template>

    <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-4">
        <div>
            <PageTitle />
            <p class="text-muted mb-0">Choose which blocks, tables and charts show on the Dashboard, and their order. Applies to all users.</p>
        </div>
        <div v-if="canWrite" class="d-flex gap-2">
            <button type="button" class="btn btn-reload" @click="openNew"><i class="bi bi-plus-lg"></i> Add widget</button>
            <button type="button" class="btn btn-reload" :disabled="saving" @click="reset"><i class="bi bi-arrow-counterclockwise"></i> Reset to default</button>
        </div>
    </div>

    <p v-if="!canWrite" class="text-muted small"><i class="bi bi-lock"></i> You have read-only access to this page.</p>
    <div class="dw-toolbar">
        <span class="small text-muted"><strong class="text-body">{{ enabledCount }}</strong> of {{ list.length }} widgets shown
            <span v-if="saving" class="ms-2"><span class="spinner-border spinner-border-sm"></span> Saving…</span>
            <span v-else-if="saved" class="ms-2 text-success"><i class="bi bi-check2-circle"></i> Saved automatically</span>
            <span v-else-if="canWrite" class="ms-2">· changes save automatically</span>
        </span>
        <div class="dw-tools">
            <input v-model="search" type="search" class="form-control form-control-sm dw-search" placeholder="Search widgets…" @keydown.esc="search = ''" />
            <button v-if="search" type="button" class="btn btn-sm btn-outline-danger" @click="search = ''"><i class="bi bi-x-circle"></i> Reset</button>
            <button type="button" class="btn btn-sm btn-reload" :disabled="!!q" @click="toggleAllGroups"><i :class="['bi', allOpen ? 'bi-chevron-bar-contract' : 'bi-chevron-bar-expand']"></i> {{ allOpen ? 'Collapse all' : 'Expand all' }}</button>
        </div>
    </div>
    <div v-if="canWrite" class="card dw-card mb-3">
        <div class="dw-head" role="button" tabindex="0" :aria-expanded="blocksOpen" @click="blocksOpen = !blocksOpen" @keydown.enter.prevent="blocksOpen = !blocksOpen" @keydown.space.prevent="blocksOpen = !blocksOpen">
            <span class="dw-ico"><i class="bi bi-layout-text-window"></i></span>
            <div class="dw-head-text">
                <span class="dw-title">Dashboard blocks</span>
                <span class="dw-sub">Order and headings<template v-if="!blocksOpen"> · click to expand</template></span>
            </div>
            <i :class="['bi bi-chevron-down dw-chev', { 'dw-chev-open': blocksOpen }]"></i>
        </div>
        <div v-show="blocksOpen" class="card-body py-3 dw-blocks">
            <div class="row g-2 mb-2">
                <div v-for="(k, i) in orderForm" :key="k" class="col-12 col-md-6">
                    <div class="d-flex align-items-center gap-2">
                        <span class="text-muted small" style="width: 1.2rem">{{ i + 1 }}.</span>
                        <input v-model="blockForm[k]" type="text" maxlength="40" class="form-control form-control-sm" :placeholder="blockDefaults[k]" :aria-label="blockLabels[k] ?? k" />
                        <button type="button" class="dw-btn dw-btn-edit" title="Move up" :disabled="i === 0" @click="moveBlock(i, -1)"><i class="bi bi-arrow-up"></i></button>
                        <button type="button" class="dw-btn dw-btn-edit" title="Move down" :disabled="i === orderForm.length - 1" @click="moveBlock(i, 1)"><i class="bi bi-arrow-down"></i></button>
                    </div>
                    <div class="form-text ms-4 mt-0">{{ blockLabels[k] }}</div>
                </div>
            </div>
            <button type="button" class="btn btn-sm btn-primary" :disabled="saving" @click="postStyle()">Save blocks</button>
            <div class="form-text">Shown on the Dashboard in this order. Use <i class="bi bi-pencil"></i> on a card below to rename it or change its icon and colour.</div>
        </div>
    </div>
    <div v-if="q && !hasMatches" class="dw-empty card dw-card mb-3 py-4"><i class="bi bi-search fs-3 d-block mb-1"></i>No widget matches "{{ search }}".</div>

    <div v-for="(label, type) in groups" v-show="!q || visibleInGroup(type).length" :key="type" class="card dw-card mb-3">
        <div class="dw-head" role="button" tabindex="0" :aria-expanded="!collapsed[type]" @click="toggleGroup(type)" @keydown.enter.prevent="toggleGroup(type)" @keydown.space.prevent="toggleGroup(type)">
            <span class="dw-ico"><i :class="['bi', typeIcon[type]]"></i></span>
            <div class="dw-head-text">
                <span class="dw-title">{{ label }}</span>
                <span class="dw-sub">{{ inGroup(type).filter((w) => w.enabled).length }} of {{ inGroup(type).length }} shown<template v-if="collapsed[type]"> · click to expand</template></span>
            </div>
            <i :class="['bi bi-chevron-down dw-chev', { 'dw-chev-open': !collapsed[type] }]"></i>
            <span v-if="canWrite" class="dw-head-actions" @click.stop>
                <button type="button" class="btn btn-sm btn-reload" @click="setGroup(type, true)">Show all</button>
                <button type="button" class="btn btn-sm btn-reload" @click="setGroup(type, false)">Hide all</button>
            </span>
        </div>
        <div class="dw-body" :class="{ 'dw-body-open': !collapsed[type] }">
            <div class="dw-body-inner">
                <div v-for="w in visibleInGroup(type)" :key="w.id" class="dw-row"
                    :class="{ 'dw-dragging': dragId === w.id, 'dw-drop-before': drop?.id === w.id && drop.pos === 'before', 'dw-drop-after': drop?.id === w.id && drop.pos === 'after' }"
                    :draggable="canDrag" @dragstart="onDragStart($event, w)" @dragover="onDragOver($event, w)" @drop.prevent="onDrop(w)" @dragend="onDragEnd">
                    <span v-if="canWrite" class="dw-grip" :class="{ 'dw-grip-off': !!q }" tabindex="0" :title="q ? 'Clear the search to reorder' : 'Drag to reorder (or Alt + arrow keys)'"
                        @keydown.alt.up.prevent="canDrag && moveBy(w, -1)" @keydown.alt.down.prevent="canDrag && moveBy(w, 1)"><i class="bi bi-grip-vertical"></i></span>
                    <div class="form-check form-switch m-0">
                        <input :id="'w-' + w.id" :checked="w.enabled" class="form-check-input dw-switch" type="checkbox" role="switch" :disabled="!canWrite" @click.prevent="toggleOne(w)" />
                    </div>
                    <label :for="'w-' + w.id" :class="['dw-name', { 'dw-name-off': !w.enabled }]">
                        {{ w.label }} <span v-if="w.custom" class="dw-custom">Custom</span>
                    </label>
                    <span :class="['dw-pill', w.enabled ? 'dw-pill-on' : 'dw-pill-off']"><i class="dw-dot"></i>{{ w.enabled ? 'Shown' : 'Hidden' }}</span>
                    <!-- Fixed slot on every row so the status pill and arrows line up whether or not the row has edit / delete -->
                    <span v-if="canWrite" class="dw-btns dw-btns-slot">
                        <button v-if="w.custom || w.styleable" type="button" class="dw-btn dw-btn-edit" :title="w.custom ? 'Edit widget' : 'Edit name, text, icon and colour'" @click="w.custom ? openEdit(w) : openStyle(w)"><i class="bi bi-pencil"></i></button>
                        <button type="button" class="dw-btn dw-btn-danger" :disabled="!w.custom && !w.enabled" :title="w.custom ? 'Delete widget' : w.enabled ? 'Hide this widget (bring it back with the switch or Show all)' : 'Already hidden'" @click="remove(w)"><i :class="['bi', w.custom ? 'bi-trash' : 'bi-eye-slash']"></i></button>
                    </span>
                </div>
                <div v-if="!visibleInGroup(type).length" class="dw-empty">No widgets in this group.</div>
            </div>
        </div>
    </div>

    <!-- Confirm (delete / reset) -->
    <AppModal :show="!!confirmBox" dialog-class="modal-dialog-centered" @close="confirmBox = null">
        <template v-if="confirmBox">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-exclamation-triangle text-warning me-1"></i> {{ confirmBox.title }}</h5>
                <button type="button" class="btn-close" aria-label="Close" @click="confirmBox = null"></button>
            </div>
            <div class="modal-body">{{ confirmBox.message }}</div>
            <div class="modal-footer">
                <button type="button" class="btn btn-reload" :disabled="confirming" @click="confirmBox = null">Cancel</button>
                <button type="button" class="btn btn-danger" :disabled="confirming" @click="doConfirm">{{ confirming ? 'Please wait...' : confirmBox.button }}</button>
            </div>
        </template>
    </AppModal>

    <!-- Name / icon / colour of a built-in card -->
    <AppModal :show="!!styleBox" dialog-class="modal-dialog-centered" @close="styleBox = null">
        <template v-if="styleBox">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-palette me-1"></i> Card name, text, icon and colour</h5>
                <button type="button" class="btn-close" aria-label="Close" @click="styleBox = null"></button>
            </div>
            <div class="modal-body">
                <label class="form-label">Name</label>
                <input v-model="styleBox.title" type="text" maxlength="40" class="form-control mb-1" :placeholder="styleBox.w.default_label" />
                <div v-if="styleErrors['cards.' + styleBox.w.id + '.title']" class="text-danger small">{{ styleErrors['cards.' + styleBox.w.id + '.title'] }}</div>
                <div class="form-text mb-3">Empty = the default name ({{ styleBox.w.default_label }}).</div>
                <template v-if="styleBox.w.default_sub">
                    <label class="form-label">Small text under the number</label>
                    <input v-model="styleBox.sub" type="text" maxlength="40" class="form-control mb-1" :placeholder="styleBox.w.default_sub" />
                    <div class="form-text mb-3">Empty = the default text ({{ styleBox.w.default_sub }}).</div>
                </template>
                <label class="form-label">Icon</label>
                <div class="d-flex flex-wrap gap-2 mb-3">
                    <button v-for="i in icons" :key="i" type="button" :class="['btn btn-sm', styleBox.icon === i ? 'btn-primary' : 'btn-outline-secondary']" :title="i" @click="styleBox.icon = i"><i :class="['bi', 'bi-' + i]"></i></button>
                </div>
                <template v-if="styleBox.colors">
                    <label class="form-label">Chart colours</label>
                    <div class="d-flex flex-wrap gap-3 mb-3">
                        <label v-for="(c, k) in styleBox.colors" :key="k" class="d-flex align-items-center gap-2 small text-capitalize">
                            <input v-model="styleBox.colors[k]" type="color" class="form-control form-control-color p-1" style="width: 2.6rem; height: 2.2rem;" /> {{ k === 'ok' ? 'Successful' : k === 'bad' ? 'Failed' : k }}
                        </label>
                    </div>
                </template>
                <label class="form-label">Accent colour</label>
                <select v-model="styleBox.tone" class="form-select">
                    <option value="">Default</option>
                    <option v-for="t in tones" :key="t" :value="t">{{ tonesLabel[t] ?? t }}</option>
                </select>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-link me-auto" @click="resetStyleBox">Reset to default</button>
                <button type="button" class="btn btn-reload" @click="styleBox = null">Cancel</button>
                <button type="button" class="btn btn-primary" :disabled="saving" @click="saveStyleBox">Save</button>
            </div>
        </template>
    </AppModal>

    <!-- Add / edit widget -->
    <AppModal :show="open" dialog-class="modal-lg modal-dialog-centered modal-dialog-scrollable" @close="open = false">
        <div class="modal-header">
            <h5 class="modal-title"><i class="bi bi-plus-square me-1"></i> {{ editId ? 'Edit widget' : 'Add widget' }}</h5>
            <button type="button" class="btn-close" aria-label="Close" @click="open = false"></button>
        </div>
        <div class="modal-body">
            <div v-if="firstError" class="alert alert-danger py-2">{{ firstError }}</div>
            <div class="row g-3">
                <div class="col-md-4">
                    <label class="form-label">Widget type</label>
                    <select v-model="form.type" class="form-select" :disabled="!!editId">
                        <option v-for="(l, k) in typeList" :key="k" :value="k">{{ l }}</option>
                    </select>
                </div>
                <div class="col-md-8">
                    <label class="form-label">Title</label>
                    <input v-model="form.title" type="text" maxlength="60" class="form-control" placeholder="e.g. Failed logins this week" />
                </div>
                <div class="col-md-6">
                    <label class="form-label">Data source</label>
                    <select v-model="form.source" class="form-select" @change="onSource">
                        <optgroup v-for="[name, list] in grouped" :key="name" :label="name">
                            <option v-for="[k, s] in list" :key="k" :value="k">{{ s.label }}</option>
                        </optgroup>
                        <optgroup v-if="screens.length" label="Data Studio screens">
                            <option v-for="[k, s] in screens" :key="k" :value="k">{{ s.label }}</option>
                        </optgroup>
                    </select>
                </div>
                <div v-if="src.timed" class="col-md-6">
                    <label class="form-label">Time window</label>
                    <select v-model="form.window" class="form-select">
                        <option v-for="(l, k) in windows" :key="k" :value="String(k)">{{ l }}</option>
                    </select>
                </div>

                <!-- filters -->
                <div v-for="f in src.filters" :key="f.key" :class="src.multi ? 'col-12' : 'col-md-6'">
                    <label class="form-label">Filter: {{ f.label }}<small v-if="src.multi" class="text-muted"> (tick several, none = all)</small></label>
                    <div v-if="src.multi" class="d-flex flex-wrap gap-3">
                        <div v-for="o in f.options" :key="o.value" class="form-check">
                            <input :id="'f-' + f.key + o.value" class="form-check-input" type="checkbox" :checked="(form.filters[f.key] ?? []).includes(o.value)" @change="toggleF(f.key, o.value)" />
                            <label :for="'f-' + f.key + o.value" class="form-check-label">{{ o.label }}</label>
                        </div>
                        <span v-if="!f.options.length" class="text-muted small">No values yet.</span>
                    </div>
                    <select v-else-if="f.values.length" v-model="form.filters[f.key]" class="form-select">
                        <option :value="undefined">(any)</option>
                        <option v-for="v in f.values" :key="v" :value="v">{{ v }}</option>
                    </select>
                    <input v-else v-model="form.filters[f.key]" type="text" maxlength="60" class="form-control" placeholder="(any)" />
                </div>

                <div v-if="form.aggregate === 'sum' && src.sums?.length > 1 && form.type !== 'table'" class="col-md-6">
                    <label class="form-label">Number column to add up</label>
                    <select v-model="form.sum_column" class="form-select"><option v-for="s in src.sums" :key="s.key" :value="s.key">{{ s.label }}</option></select>
                </div>

                <!-- count -->
                <template v-if="form.type === 'count'">
                    <div v-if="src.sum" class="col-md-6">
                        <label class="form-label">Value</label>
                        <select v-model="form.aggregate" class="form-select">
                            <option value="count">Number of rows</option>
                            <option value="sum">{{ src.sums?.length > 1 ? 'Total of a number column' : 'Total of "' + src.sum + '"' }}</option>
                        </select>
                    </div>
                    <div v-if="src.metrics.length" class="col-md-6">
                        <label class="form-label">Show</label>
                        <select v-model="form.metric" class="form-select">
                            <option v-for="m in src.metrics" :key="m.key" :value="m.key">{{ m.label }}</option>
                        </select>
                    </div>
                </template>

                <!-- table -->
                <template v-if="form.type === 'table'">
                    <div class="col-12">
                        <label class="form-label">Columns</label>
                        <div class="d-flex flex-wrap gap-3">
                            <div v-for="c in src.columns" :key="c.key" class="form-check">
                                <input :id="'col-' + c.key" v-model="form.columns" class="form-check-input" type="checkbox" :value="c.key" />
                                <label :for="'col-' + c.key" class="form-check-label">{{ c.label }}</label>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Rows (1-20)</label>
                        <input v-model.number="form.limit" type="number" min="1" max="20" class="form-control" />
                    </div>
                </template>

                <!-- chart -->
                <template v-if="form.type === 'chart'">
                    <div class="col-md-4">
                        <label class="form-label">Group by</label>
                        <select v-model="form.group_by" class="form-select">
                            <option v-for="g in src.group_by" :key="g.key" :value="g.key">{{ g.label }}</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Chart style</label>
                        <select v-model="form.style" class="form-select">
                            <option value="bar">Bars</option>
                            <option value="donut">Donut</option>
                        </select>
                    </div>
                    <div v-if="src.sum" class="col-md-4">
                        <label class="form-label">Value</label>
                        <select v-model="form.aggregate" class="form-select">
                            <option value="count">Number of rows</option>
                            <option value="sum">{{ src.sums?.length > 1 ? 'Total of a number column' : 'Total of "' + src.sum + '"' }}</option>
                        </select>
                    </div>
                    <div v-if="src.metrics.length" class="col-md-4">
                        <label class="form-label">Measure</label>
                        <select v-model="form.metric" class="form-select">
                            <option v-for="m in src.metrics" :key="m.key" :value="m.key">{{ m.label }}</option>
                        </select>
                    </div>
                </template>

                <!-- look -->
                <div class="col-md-4">
                    <label class="form-label">Icon</label>
                    <select v-model="form.icon" class="form-select">
                        <option v-for="i in icons" :key="i" :value="i">{{ i }}</option>
                    </select>
                </div>
                <div v-if="form.type === 'count'" class="col-md-4">
                    <label class="form-label">Color</label>
                    <select v-model="form.tone" class="form-select">
                        <option v-for="t in tones" :key="t" :value="t">{{ t }}</option>
                    </select>
                </div>
                <div v-else class="col-md-4">
                    <label class="form-label">Width</label>
                    <select v-model="form.size" class="form-select">
                        <option value="half">Half</option>
                        <option value="full">Full</option>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label">Link (optional)</label>
                    <input v-model="form.link" type="text" maxlength="120" class="form-control" placeholder="/logs" />
                </div>
            </div>
            <p class="text-muted small mt-3 mb-0">New widgets are shown on the Dashboard right away and can be hidden or reordered above. Only approved data sources and fields are available.</p>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-reload" @click="open = false">Cancel</button>
            <button type="button" class="btn btn-primary" :disabled="busy || !form.title.trim()" @click="submit">{{ busy ? 'Saving...' : editId ? 'Save widget' : 'Add widget' }}</button>
        </div>
    </AppModal>
</template>

<style scoped>
.dw-toolbar { display: flex; align-items: center; justify-content: space-between; gap: 0.75rem; flex-wrap: wrap; margin-bottom: 0.75rem; }
.dw-tools { display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap; }
.dw-search { width: 260px; font-size: 0.9rem; font-weight: 500; }
.dw-search::placeholder { font-weight: 400; opacity: 1; color: var(--bs-secondary-color, #6c757d); }
.dw-card { border-radius: 14px; border-color: var(--bs-border-color-translucent, #e9ecef); box-shadow: 0 1px 2px rgba(16, 24, 40, 0.04); overflow: hidden; }

/* Header: the whole row toggles the group */
.dw-head { display: flex; align-items: center; gap: 12px; padding: 12px 16px; cursor: pointer; user-select: none; }
.dw-head:hover { background: var(--bs-tertiary-bg, #f8f9fa); }
.dw-head:focus-visible { outline: 2px solid var(--accent, #0d946c); outline-offset: -2px; }
.dw-ico { width: 34px; height: 34px; border-radius: 9px; display: inline-flex; align-items: center; justify-content: center; background: color-mix(in srgb, var(--accent, #0d946c) 14%, transparent); color: var(--accent, #0d946c); flex: 0 0 auto; }
.dw-head-text { display: flex; flex-direction: column; line-height: 1.25; min-width: 0; }
.dw-title { font-weight: 600; }
.dw-sub { font-size: 0.78rem; color: var(--bs-secondary-color, #6c757d); }
.dw-chev { color: var(--bs-secondary-color, #6c757d); transform: rotate(-90deg); transition: transform 0.2s ease; margin-right: auto; }
.dw-chev-open { transform: rotate(0deg); }
.dw-head-actions { display: flex; gap: 8px; }

/* Smooth open / close */
.dw-body { display: grid; grid-template-rows: 0fr; transition: grid-template-rows 0.25s ease; }
.dw-body-open { grid-template-rows: 1fr; }
.dw-body-inner { overflow: hidden; min-height: 0; }
.dw-body-open .dw-body-inner { border-top: 1px solid var(--bs-border-color, #e9ecef); }

/* Rows */
.dw-row { display: flex; align-items: center; gap: 14px; padding: 10px 16px; border-bottom: 1px solid var(--bs-border-color-translucent, #eef0f2); }
.dw-row:last-child { border-bottom: 0; }
.dw-row[draggable='true'] { cursor: grab; }
.dw-dragging { opacity: 0.45; }
.dw-drop-before { box-shadow: inset 0 3px 0 var(--accent, #0d946c); }
.dw-drop-after { box-shadow: inset 0 -3px 0 var(--accent, #0d946c); }
.dw-grip { color: var(--bs-secondary-color, #6c757d); font-size: 1.1rem; cursor: grab; display: inline-flex; align-items: center; margin-right: -4px; border-radius: 6px; }
.dw-grip:hover { color: var(--bs-body-color, #212529); }
.dw-grip-off { opacity: 0.35; cursor: not-allowed; }
.dw-row:hover { background: var(--bs-tertiary-bg, #f8f9fa); }
/* Switch ON color comes from the app theme (--accent, public/assets/css/theme.css); OFF is a clear neutral grey */
.dw-switch:not(:checked) { background-color: var(--bs-secondary-bg, #e9ecef); border-color: var(--bs-border-color, #ced4da); }
.dw-name { flex: 1 1 auto; margin: 0; font-weight: 500; min-width: 0; }
.dw-name-off { color: var(--bs-secondary-color, #6c757d); font-weight: 400; }
.dw-custom { margin-left: 6px; padding: 1px 8px; border-radius: 99px; font-size: 0.7rem; font-weight: 600; background: rgba(13, 110, 253, 0.12); color: #0b5ed7; }
.dw-pill { display: inline-flex; align-items: center; gap: 6px; padding: 3px 10px; border-radius: 99px; font-size: 0.75rem; font-weight: 600; white-space: nowrap; }
.dw-dot { width: 7px; height: 7px; border-radius: 50%; background: currentColor; display: inline-block; }
.dw-pill-on { background: color-mix(in srgb, var(--accent, #0d946c) 14%, transparent); color: var(--accent, #0b7a59); }
.dw-pill-off { background: rgba(108, 117, 125, 0.12); color: #5c636a; }
.dw-btns { display: inline-flex; gap: 4px; }
.dw-btn { width: 30px; height: 30px; display: inline-flex; align-items: center; justify-content: center; border: 1px solid var(--bs-border-color, #dee2e6); border-radius: 8px; background: var(--bs-body-bg, #fff); color: var(--bs-body-color, #212529); font-size: 0.85rem; }
.dw-btn:hover:not(:disabled) { background: var(--bs-tertiary-bg, #f1f3f5); }
.dw-btn:disabled { opacity: 0.35; cursor: not-allowed; }
.dw-btns-slot { width: 70px; justify-content: flex-end; }
.dw-pill { min-width: 78px; justify-content: center; }
.dw-btn-edit { color: #0b5ed7; }
.dw-btn-danger { color: #dc3545; }
.dw-btn-danger:hover:not(:disabled) { background: rgba(220, 53, 69, 0.1); border-color: rgba(220, 53, 69, 0.4); }
.dw-empty { padding: 16px; text-align: center; color: var(--bs-secondary-color, #6c757d); font-size: 0.9rem; }

@media (prefers-reduced-motion: reduce) { .dw-body, .dw-chev { transition: none; } }
@media (max-width: 575.98px) {
    .dw-toolbar { gap: 8px; }
    .dw-toolbar > .small { width: 100%; font-size: .72rem; }
    .dw-tools { width: 100%; flex-wrap: nowrap; }
    .dw-search { flex: 1 1 auto; width: auto; min-width: 0; height: 34px; border-radius: 10px; }
    .dw-tools .btn { flex: none; height: 34px; white-space: nowrap; font-size: .76rem; padding: 0 10px; border-radius: 10px; }
    .dw-card { border-radius: 12px; }
    .dw-head { padding: 10px 12px; gap: 10px; }
    .dw-ico { width: 30px; height: 30px; font-size: .95rem; }
    .dw-title { font-size: .92rem; }
    .dw-sub { font-size: .7rem; }
    .dw-head-actions .btn { height: 28px; font-size: .72rem; padding: 0 12px; border-radius: 8px; }
    .dw-row { padding: 8px 12px; gap: 8px; }
    .dw-pill { min-width: 0; padding: 2px 8px; font-size: .68rem; }
    .dw-btn { width: 28px; height: 28px; }
    .dw-blocks .col-12 { margin-bottom: 2px; }
    .dw-head { flex-wrap: wrap; }
    .dw-chev { margin-right: 0; margin-left: auto; }
    .dw-head-actions { width: 100%; }
    .dw-row { flex-wrap: wrap; gap: 10px; }
    .dw-name { flex-basis: calc(100% - 60px); }
    .dw-btns-slot { width: auto; }
}
</style>
