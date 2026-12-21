<script setup>
import PageTitle from '@/Components/PageTitle.vue';
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { router, Head } from '@inertiajs/vue3';
import AppModal from '@/Components/AppModal.vue';
import PinField from '@/Components/PinField.vue';
import { pinHeaders, usePinRequest, withMasterPin } from '@/composables/useConfirm.js';
import { ACCENTS } from '@/composables/useAppearance.js';
import DeletedPanel from '@/Components/DeletedPanel.vue';
import Pagination from '@/Components/SalesSyncPagination.vue';
import MobileToolbar from '@/Components/MobileToolbar.vue';
import MobilePanel from '@/Components/MobilePanel.vue';
import ColumnToggle from '@/Components/ColumnToggle.vue';
import { subGroups } from '@/navGroups.js';

const props = defineProps({
    pageTitle: String, companies: Array, menus: Array, users: Array, deletedCompanies: { type: Array, default: () => [] },
    systemDown: { type: Object, default: () => ({ down: false, message: null, since: null, until: null }) },
    canDown: { type: Boolean, default: false },
    // Master switch from Settings > General: off hides everything about per-company databases.
    multitenancy: { type: Boolean, default: false },
});

// ---- list filters ----
const q = ref('');
const status = ref('all');
const filtered = computed(() => {
    const s = q.value.trim().toLowerCase();
    return props.companies.filter((c) => (!s || c.name.toLowerCase().includes(s)) && (status.value === 'all' || (status.value === 'active') === c.is_active));
});

// Reset shows only while a filter is set (search text or a status other than "all").
const filtersActive = computed(() => q.value.trim() !== '' || status.value !== 'all');
function resetFilters() {
    q.value = '';
    status.value = 'all';
}

// ---- sorting + pagination (all companies are loaded, so this runs in the browser) ----
const sortKey = ref('name');
const sortDir = ref('asc');
const page = ref(1);
const perPage = ref(10);

const DB_ORDER = { none: 0, created: 1, ready: 2 };
const sortValue = (c, key) => ({
    name: c.name.toLowerCase(),
    menus: c.menu_keys.length,
    users: c.user_ids.length,
    status: c.is_active ? 1 : 0,
    maintenance: c.is_down ? 1 : 0,
    database: DB_ORDER[c.db_status] ?? 0,
}[key]);

const sorted = computed(() => {
    const dir = sortDir.value === 'asc' ? 1 : -1;
    const key = sortKey.value;
    return [...filtered.value].sort((a, b) => {
        const x = sortValue(a, key);
        const y = sortValue(b, key);
        const r = typeof x === 'string' ? x.localeCompare(y, undefined, { numeric: true }) : x - y;
        return (r || a.name.localeCompare(b.name)) * dir;
    });
});
const totalRows = computed(() => sorted.value.length);
const totalPages = computed(() => Math.max(1, Math.ceil(totalRows.value / perPage.value)));
// Phones show a growing list ("Load more"); desktop shows one page at a time.
const isMobile = ref(false);
let mobileMq = null;
const syncMobile = () => { isMobile.value = !!mobileMq?.matches; };
onMounted(() => { mobileMq = window.matchMedia('(max-width: 767.98px)'); syncMobile(); mobileMq.addEventListener('change', syncMobile); });
onBeforeUnmount(() => mobileMq?.removeEventListener('change', syncMobile));
const paged = computed(() => (isMobile.value
    ? sorted.value.slice(0, page.value * perPage.value)
    : sorted.value.slice((page.value - 1) * perPage.value, page.value * perPage.value)));
const shownCount = computed(() => paged.value.length);
const rangeText = computed(() => (totalRows.value ? `${(page.value - 1) * perPage.value + 1}–${Math.min(page.value * perPage.value, totalRows.value)} of ${totalRows.value}` : '0'));

function sortBy(key) {
    if (sortKey.value === key) sortDir.value = sortDir.value === 'asc' ? 'desc' : 'asc';
    else { sortKey.value = key; sortDir.value = 'asc'; }
}
const sortIcon = (key) => (sortKey.value === key ? (sortDir.value === 'asc' ? 'bi-sort-up' : 'bi-sort-down') : 'bi-arrow-down-up');

// Back to page 1 when the list changes shape; keep the page valid when companies are added or deleted.
watch([q, status, sortKey, sortDir, perPage], () => { page.value = 1; });
watch(totalPages, (n) => { if (page.value > n) page.value = n; });

// ---- modal ----
const modalOpen = ref(false);
const saving = ref(false);
const menuSearch = ref('');
const userSearch = ref('');
const form = reactive({ id: null, name: '', accent: 'emerald', is_active: true, voice_agent: true, socket: true, db_name: '', db_ready: false, tenancy_enabled: false, menu_keys: [], user_ids: [] });
const accentColor = (key) => ACCENTS.find((a) => a.key === key)?.color ?? '#059669';

const menuSections = computed(() => {
    const s = menuSearch.value.trim().toLowerCase();
    const out = {};
    for (const m of props.menus) {
        if (s && !m.label.toLowerCase().includes(s) && !m.section.toLowerCase().includes(s)) continue;
        (out[m.section] ??= []).push(m);
    }
    return Object.entries(out);
});
// Count only menus this screen lists (a company may also hold hidden super-admin-only ones).
const offeredCount = computed(() => { const all = new Set(props.menus.map((m) => m.menu_key)); return form.menu_keys.filter((k) => all.has(k)).length; });
const visibleMenus = computed(() => menuSections.value.flatMap(([, items]) => items));
const allVisibleChecked = computed(() => visibleMenus.value.length > 0 && visibleMenus.value.every((m) => form.menu_keys.includes(m.menu_key)));
const filteredUsers = computed(() => {
    const s = userSearch.value.trim().toLowerCase();
    return props.users.filter((u) => !s || u.name.toLowerCase().includes(s) || (u.username ?? '').toLowerCase().includes(s) || u.role.toLowerCase().includes(s));
});

function open(c) {
    Object.assign(form, c
        ? { id: c.id, name: c.name, accent: c.accent || 'emerald', is_active: c.is_active, voice_agent: c.voice_agent !== false, socket: c.socket !== false, db_name: c.db_name || '', db_ready: !!c.db_ready, tenancy_enabled: !!c.tenancy_enabled, menu_keys: [...c.menu_keys], user_ids: [...c.user_ids] }
        : { id: null, name: '', accent: 'emerald', is_active: true, voice_agent: true, socket: true, db_name: '', db_ready: false, tenancy_enabled: false, menu_keys: [], user_ids: [] });
    menuSearch.value = '';
    userSearch.value = '';
    saveErrors.value = [];
    Object.keys(openMap).forEach((k) => delete openMap[k]);
    // A saved database name is never overwritten; otherwise it follows the company name until it is edited by hand.
    dbTouched.value = !!c?.db_name;
    if (!dbTouched.value) form.db_name = suggestDbName(form.name);
    modalOpen.value = true;
}

// Database name suggestion: tenant_ + company name (lower case, letters/digits/underscores, max 64 chars).
const dbTouched = ref(false);
const suggestDbName = (name) => {
    const s = String(name ?? '').toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '');
    return s ? ('tenant_' + s).slice(0, 64).replace(/_+$/, '') : '';
};
watch(() => form.name, (name) => {
    if (!dbTouched.value && !form.db_ready) form.db_name = suggestDbName(name);
});
function onDbNameInput() {
    // Typing marks it as hand-edited; clearing the box hands control back to the suggestion.
    dbTouched.value = form.db_name.trim() !== '';
    if (!dbTouched.value) form.db_name = suggestDbName(form.name);
}

// Company details: a read-only summary modal (view button in the list).
const detailsModalOpen = ref(false);
const detailsId = ref(null);
const detailsTab = ref('overview'); // 'overview' | 'menus' | 'users'
const detailsCo = computed(() => (detailsId.value ? props.companies.find((c) => c.id === detailsId.value) ?? null : null));
function openDetails(c) {
    detailsId.value = c.id;
    detailsTab.value = 'overview';
    detailsUserSearch.value = '';
    detailsUserPage.value = 1;
    detailsModalOpen.value = true;
}
const detailsMenus = computed(() => {
    const keys = new Set(detailsCo.value?.menu_keys ?? []);
    const out = {};
    for (const m of props.menus) if (keys.has(m.menu_key)) (out[m.section] ??= []).push(m);
    return Object.entries(out);
});
const detailsUsers = computed(() => {
    const ids = new Set(detailsCo.value?.user_ids ?? []);
    return props.users.filter((u) => ids.has(u.id));
});
// Users tab: search + pagination (10 per page) so a company with many users stays tidy.
const DETAILS_USERS_PER_PAGE = 10;
const detailsUserSearch = ref('');
const detailsUserPage = ref(1);
const filteredDetailsUsers = computed(() => {
    const s = detailsUserSearch.value.trim().toLowerCase();
    return detailsUsers.value.filter((u) => !s || u.name.toLowerCase().includes(s) || (u.username ?? '').toLowerCase().includes(s) || String(u.role).toLowerCase().includes(s));
});
const detailsUserPages = computed(() => Math.max(1, Math.ceil(filteredDetailsUsers.value.length / DETAILS_USERS_PER_PAGE)));
const pagedDetailsUsers = computed(() => filteredDetailsUsers.value.slice((detailsUserPage.value - 1) * DETAILS_USERS_PER_PAGE, detailsUserPage.value * DETAILS_USERS_PER_PAGE));
watch(detailsUserSearch, () => { detailsUserPage.value = 1; });
watch(detailsUserPages, (n) => { if (detailsUserPage.value > n) detailsUserPage.value = n; });

const initials = (name) => String(name ?? '?').trim().split(/\s+/).slice(0, 2).map((w) => w[0]?.toUpperCase() ?? '').join('') || '?';
const sectionTotal = (section) => props.menus.filter((m) => m.section === section).length;
const dateText = (iso) => (iso ? new Date(iso).toLocaleString(undefined, { day: 'numeric', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit' }) : '—');
function editFromDetails() {
    const c = detailsCo.value;
    detailsModalOpen.value = false;
    if (c) open(c);
}

// Danger zone (maintenance) is its own modal, opened from the red triangle button in the list.
const dangerModalOpen = ref(false);
const dangerId = ref(null);
const dangerCo = computed(() => (dangerId.value ? props.companies.find((c) => c.id === dangerId.value) ?? null : null));
function openDanger(c) {
    dangerId.value = c.id;
    dangerModalOpen.value = true;
}

function toggleSection(items, on) {
    const keys = items.map((m) => m.menu_key);
    form.menu_keys = on ? [...new Set([...form.menu_keys, ...keys])] : form.menu_keys.filter((k) => !keys.includes(k));
}
const sectionAll = (items) => items.every((m) => form.menu_keys.includes(m.menu_key));
const sectionCount = (items) => items.filter((m) => form.menu_keys.includes(m.menu_key)).length;
const sectionSome = (items) => { const n = sectionCount(items); return n > 0 && n < items.length; };

// Menu groups are collapsed by default; a filter opens every matching group so results are visible.
const openMap = reactive({});
const isOpen = (section) => !!menuSearch.value.trim() || !!openMap[section];
const toggleOpen = (section) => { openMap[section] = !openMap[section]; };
const setAllOpen = (on) => menuSections.value.forEach(([section]) => { openMap[section] = on; });

function toggleUsers(on) {
    const ids = filteredUsers.value.map((u) => u.id);
    form.user_ids = on ? [...new Set([...form.user_ids, ...ids])] : form.user_ids.filter((id) => !ids.includes(id));
}
const allUsersChecked = computed(() => filteredUsers.value.length > 0 && filteredUsers.value.every((u) => form.user_ids.includes(u.id)));

// Validation errors used to be dropped silently (the modal just stayed open); show them above the Save button.
const saveErrors = ref([]);
function save() {
    saving.value = true;
    saveErrors.value = [];
    router.post(form.id ? '/companies/update' : '/companies/store', { ...form }, {
        preserveScroll: true,
        onSuccess: () => (modalOpen.value = false),
        onError: (e) => { saveErrors.value = Object.values(e).map(String); },
        onFinish: () => (saving.value = false),
    });
}

const dbBusy = ref(false);
const dbBadge = (s) => ({ ready: { cls: 'text-bg-success', text: 'Ready (in use)' }, created: { cls: 'text-bg-info', text: 'Created, not in use' } }[s] ?? { cls: 'text-bg-secondary', text: 'Not created' });
async function dbAction(action) {
    const c = editing.value;
    if (!c) return;
    const asks = {
        create: ['Create database?', `Create database "${c.db_name}" and its tables? Existing data is not moved.`, 'Create'],
        migrate: ['Run migrations?', `Apply pending tenant schema changes to "${c.db_name}". Tables that are already up to date are left as they are.`, 'Run migrations'],
        move: ['Copy data into its own database?', `Copies ${c.name}'s data from the shared database into "${c.db_name}" and checks the counts. The shared copy is kept. The company must be down for maintenance first (red Danger zone button in the list), and ${c.db_moved ? 'the earlier copy in its own database is replaced.' : 'nothing is changed if the check fails.'}`, 'Copy data'],
        activate: ['Start using its own database?', `${c.name} will read and write "${c.db_name}" from now on. This is refused while data is still in the shared database.`, 'Start using'],
        deactivate: ['Go back to the shared database?', `${c.name} will use the shared database again. Its own database is left as it is. Anything written to its own database since it started using it will NOT show in the app. To keep that data, use "Move data back" instead.`, 'Go back'],
        moveback: ['Move data back to the shared database?', `Copies ${c.name}'s current data from "${c.db_name}" back into the shared database and checks the counts. ${c.name}'s older rows in the shared database are replaced by this copy. Its own database is left as it is, and nothing is changed if the check fails. The company must be down for maintenance first (red Danger zone button in the list). Take a backup first.`, 'Move data back'],
    };
    const post = (headers = {}) => new Promise((resolve) => {
        dbBusy.value = true;
        router.post('/companies/database', { id: c.id, action }, {
            headers,
            preserveScroll: true,
            onSuccess: () => resolve(null),
            onError: (e) => resolve(e.master_password ?? null),
            onCancel: () => resolve(null),
            onFinish: () => (dbBusy.value = false),
        });
    });
    // "Test connection" only reads; every other database action needs the master password. ONE modal: the action's
    // explanation and the PIN box together (no separate "Are you sure" step first).
    if (action === 'test') await post();
    else {
        const ask = asks[action];
        await withMasterPin({
            title: ask?.[0] ?? 'Database action',
            message: ask?.[1] ?? 'Enter your master password to continue.',
            confirmText: ask?.[2] ?? 'Continue',
            tone: ['create', 'migrate'].includes(action) ? 'primary' : 'warning',
        }, (pin) => post(pinHeaders(pin)));
    }
}

const togglingId = ref(null);
async function toggle(c, e) {
    const el = e.target;
    const enable = el.checked;
    // Enabling / disabling a company needs the master password; the switch snaps back if it is cancelled or refused.
    // One modal: the consequence and the PIN box together.
    const done = await withMasterPin({
        title: enable ? 'Enable company?' : 'Disable company?',
        message: enable
            ? `Enable "${c.name}"? Its users can sign in again.`
            : `Disable "${c.name}"? Its users (${c.user_ids.length}) will not be able to sign in until it is enabled again.`,
        confirmText: enable ? 'Enable' : 'Disable',
        tone: enable ? 'primary' : 'danger',
    }, (pin) => new Promise((resolve) => {
        togglingId.value = c.id;
        router.post('/companies/toggle', { id: c.id }, {
            headers: pinHeaders(pin),
            preserveScroll: true,
            onSuccess: () => resolve(null),
            onError: (e) => resolve(e.master_password ?? null),
            onCancel: () => resolve(null),
            onFinish: () => (togglingId.value = null),
        });
    }));
    if (!done) el.checked = !enable;
}

// ---- maintenance (down / up) : super admin only ----
// target = a company, or 'all' for every company at once.
// mode: 'down' = take it down now, 'manage' = it is already down (change time/message or bring it up).
// Every submit needs the super admin's master password (asked in a dialog when they press the button).
const downModal = reactive({ open: false, mode: 'down', target: null, message: '', autoUp: true, until: '', error: '' });
const pinReq = usePinRequest(); // the master password box inside the maintenance modal (PinField)
const pinOk = ref(false); // PinField has checked the typed master password and it is correct
const downReady = computed(() => pinOk.value && !pinReq.state.busy);
const isAll = computed(() => downModal.target === 'all');
const downTitle = computed(() => (isAll.value ? 'all companies' : `"${downModal.target?.name}"`));

// Quick choices for "auto up after".
const PRESETS = [
    { label: '15 min', min: 15 }, { label: '30 min', min: 30 }, { label: '1 hour', min: 60 },
    { label: '2 hours', min: 120 }, { label: '4 hours', min: 240 }, { label: 'Tomorrow 9 AM', tomorrow: true },
];
const pad = (n) => String(n).padStart(2, '0');
// <input type="datetime-local"> wants "YYYY-MM-DDTHH:mm" in the browser's own timezone.
const toLocalInput = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
const untilDate = computed(() => (downModal.until ? new Date(downModal.until) : null));
const untilInvalid = computed(() => downModal.autoUp && (!untilDate.value || untilDate.value.getTime() <= Date.now()));

function setPreset(p) {
    const d = new Date();
    if (p.tomorrow) {
        d.setDate(d.getDate() + 1);
        d.setHours(9, 0, 0, 0);
    } else {
        d.setMinutes(d.getMinutes() + p.min, 0, 0);
    }
    downModal.autoUp = true;
    downModal.until = toLocalInput(d);
}

// Push the current auto up time further (from now when there is none or it has passed).
function extend(minutes) {
    const base = untilDate.value && untilDate.value.getTime() > Date.now() ? untilDate.value : new Date();
    downModal.autoUp = true;
    downModal.until = toLocalInput(new Date(base.getTime() + minutes * 60000));
}

function openDown(target) {
    pinReq.reset();
    Object.assign(downModal, { open: true, mode: 'down', target, message: '', autoUp: true, until: '', error: '' });
    setPreset(PRESETS[2]); // 1 hour is a sensible default; "Manual up only" is one click away
}

function openManage(target) {
    pinReq.reset();
    const info = target === 'all' ? props.systemDown : target;
    const until = info.until ?? info.down_until ?? null;
    Object.assign(downModal, {
        open: true, mode: 'manage', target, error: '',
        message: info.message ?? info.down_message ?? '',
        autoUp: !!until,
        until: until ? toLocalInput(new Date(until)) : '',
    });
}

// kind: 'down' (take down), 'update' (change time/message while down) or 'up' (bring up now).
function submitDown(kind) {
    downModal.error = '';
    const all = isAll.value;
    const url = {
        down: all ? '/companies/system-down' : '/companies/toggle-down',
        up: all ? '/companies/system-down' : '/companies/toggle-down',
        update: all ? '/companies/system-update-down' : '/companies/update-down',
    }[kind];
    const data = all ? {} : { id: downModal.target.id };
    if (kind !== 'up') {
        data.message = downModal.message.trim() || null;
        data.until = downModal.autoUp && untilDate.value ? untilDate.value.toISOString() : null;
    }
    if (kind !== 'update') data.down = kind === 'down';

    // The master password box sits inside this modal; a wrong PIN shows under it (attempts left / countdown),
    // other errors show in the modal.
    pinReq.send(url, data, {
        onSuccess: () => { downModal.open = false; },
        onError: (e) => { downModal.error = e.until || e.message || e.id || 'Could not save. Please try again.'; },
    });
}

// ---- auto up countdown shown in the list ----
const nowMs = ref(Date.now());
let clock = null;
let reloadedAt = 0;
onMounted(() => {
    clock = setInterval(() => {
        nowMs.value = Date.now();
        // An auto up time has passed: refresh the list so the company shows as Running again.
        const ended = [props.systemDown, ...props.companies].some((x) => (x.down ?? x.is_down) && (x.until ?? x.down_until) && new Date(x.until ?? x.down_until).getTime() <= nowMs.value);
        if (ended && nowMs.value - reloadedAt > 5000) {
            reloadedAt = nowMs.value;
            router.reload({ only: ['companies', 'systemDown'], preserveScroll: true });
        }
    }, 1000);
});
onBeforeUnmount(() => clearInterval(clock));

// The company being edited, read live from the list so its down state / countdown stay current.
const editing = computed(() => (form.id ? props.companies.find((c) => c.id === form.id) ?? null : null));

// Close the Danger zone modal first, then open the maintenance modal (never two modals at once).
function fromDanger(openFn) {
    const c = dangerCo.value;
    dangerModalOpen.value = false;
    if (c) openFn(c);
}

// Maintenance history events.
const EVENTS = {
    down: { label: 'Down', badge: 'text-bg-danger', icon: 'bi-cone-striped' },
    time_changed: { label: 'Time changed', badge: 'text-bg-warning', icon: 'bi-clock-history' },
    message_changed: { label: 'Message changed', badge: 'text-bg-info', icon: 'bi-chat-left-text' },
    up_manual: { label: 'Brought up', badge: 'text-bg-success', icon: 'bi-play-circle' },
    up_auto: { label: 'Auto up', badge: 'text-bg-success', icon: 'bi-arrow-repeat' },
};
const dur = (s) => spanText(0, (s ?? 0) * 1000);
const upTime = (iso) => (iso ? clockText(iso) : 'manual up (no time)');
function eventDetail(l) {
    switch (l.event) {
        case 'down':
            return (l.new_until ? `Auto up at ${clockText(l.new_until)}` : 'Manual up only') + (l.new_message ? `. "${l.new_message}"` : '');
        case 'time_changed':
            return `Auto up: ${upTime(l.old_until)} → ${upTime(l.new_until)}`;
        case 'message_changed':
            return `"${l.old_message || '-'}" → "${l.new_message || '-'}"`;
        case 'up_manual':
            return l.duration_seconds != null ? `Was down for ${dur(l.duration_seconds)}` : 'Brought up by hand';
        case 'up_auto':
            return l.duration_seconds != null ? `Planned time reached, was down for ${dur(l.duration_seconds)}` : 'Planned time reached';
        default:
            return '';
    }
}

// "1h 05m" between two times (ISO strings or ms).
function spanText(from, to) {
    const s = Math.max(0, Math.floor((new Date(to).getTime() - new Date(from).getTime()) / 1000));
    const d = Math.floor(s / 86400);
    const h = Math.floor((s % 86400) / 3600);
    const m = Math.floor((s % 3600) / 60);
    if (d) return `${d}d ${h}h`;
    if (h) return `${h}h ${String(m).padStart(2, '0')}m`;
    return m ? `${m}m` : `${s}s`;
}

function leftText(iso) {
    const s = Math.max(0, Math.floor((new Date(iso).getTime() - nowMs.value) / 1000));
    const d = Math.floor(s / 86400);
    const h = Math.floor((s % 86400) / 3600);
    const m = Math.floor((s % 3600) / 60);
    if (d) return `${d}d ${h}h`;
    if (h) return `${h}h ${m}m`;
    return m ? `${m}m ${s % 60}s` : `${s}s`;
}
const clockText = (iso) => new Date(iso).toLocaleString(undefined, { weekday: 'short', day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' });

async function destroy(c) {
    await withMasterPin({ title: 'Delete company?', message: `Delete "${c.name}"? It can be restored later.`, confirmText: 'Delete', tone: 'danger' }, (pin) => new Promise((resolve) => {
        router.post('/companies/delete', { id: c.id }, {
            headers: pinHeaders(pin),
            preserveScroll: true,
            onSuccess: () => resolve(null),
            onError: (e) => resolve(e.master_password ?? null),
            onCancel: () => resolve(null),
        });
    }));
}
</script>

<template>

    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-4">
        <div>
            <PageTitle class="mb-0" />
            <p class="text-muted mb-0 mt-1">Give each company its own menus and users. Roles then decide what users see inside those menus.</p>
        </div>
        <div class="d-flex flex-wrap gap-2 co-head-actions">
            <template v-if="canDown">
                <button v-if="systemDown.down" type="button" class="btn btn-success" @click="openManage('all')"><i class="bi bi-sliders"></i> Manage maintenance</button>
                <button v-else type="button" class="btn btn-outline-danger" @click="openDown('all')"><i class="bi bi-cone-striped"></i> Down all companies</button>
            </template>
            <button type="button" class="btn btn-primary" @click="open(null)"><i class="bi bi-plus-lg"></i> Add Company</button>
        </div>
    </div>

    <div v-if="systemDown.down" class="alert alert-warning d-flex align-items-center gap-2">
        <i class="bi bi-cone-striped"></i>
        <div class="flex-grow-1">
            <strong>All companies are down for maintenance.</strong> No cron/sync runs and nothing is written.
            <span v-if="systemDown.until"><i class="bi bi-clock"></i> Auto up in <strong>{{ leftText(systemDown.until) }}</strong> ({{ clockText(systemDown.until) }}).</span>
            <span v-else>Manual up only (no auto up time).</span>
            <span v-if="systemDown.message" class="d-block small text-body-secondary">Message: {{ systemDown.message }}</span>
        </div>
        <button v-if="canDown" type="button" class="btn btn-sm btn-outline-dark" @click="openManage('all')"><i class="bi bi-sliders"></i> Manage</button>
    </div>

    <MobileToolbar :filters-count="[q.trim(), status !== 'all' ? status : ''].filter(Boolean).length" />

    <MobilePanel kind="filters">
    <!-- Search + status together on the left; the column picker (desktop table only) on the right -->
    <div class="co-filters d-flex flex-wrap align-items-center gap-2 mb-3">
        <!-- autocomplete off + a non-credential name: browsers must not autofill a saved username here -->
        <input v-model="q" type="text" name="company-list-filter" class="form-control form-control-sm co-filter-search" placeholder="Search company…" autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false" data-lpignore="true" data-1p-ignore />
        <select v-model="status" class="form-select form-select-sm co-filter-status">
            <option value="all">All statuses</option>
            <option value="active">Active</option>
            <option value="inactive">Inactive</option>
        </select>
        <button v-if="filtersActive" type="button" class="btn btn-sm btn-secondary fw-semibold text-nowrap" title="Clear the search and status filter" @click="resetFilters"><i class="bi bi-arrow-counterclockwise"></i> Reset</button>
        <div v-if="!isMobile" class="ms-auto">
            <ColumnToggle id="companies" :columns="['Company', 'Menus', 'Users', 'Status', 'Maintenance', { label: 'Actions', locked: true }]" />
        </div>
    </div>
    </MobilePanel>

    <!-- Phones: one clean card per company. Tap the card for details; icons for the other actions. -->
    <div v-if="isMobile" class="co-cards">
        <div v-for="c in paged" :key="c.id" class="co-card" @click="openDetails(c)">
            <div class="co-card-top">
                <span class="co-dot" :style="{ background: accentColor(c.accent) }"></span>
                <div class="co-card-name">
                    <strong class="text-break">{{ c.name }}</strong>
                    <div v-if="multitenancy && c.tenancy_enabled" class="small text-muted"><i class="bi bi-database"></i> {{ c.db_name || '—' }} <span :class="['badge ms-1', dbBadge(c.db_status).cls]">{{ dbBadge(c.db_status).text }}</span></div>
                </div>
                <div class="form-check form-switch co-card-switch mb-0" @click.stop>
                    <input :id="'mact-' + c.id" class="form-check-input" type="checkbox" role="switch" :checked="c.is_active" :disabled="togglingId === c.id" @change="toggle(c, $event)" />
                </div>
            </div>
            <div class="co-card-chips">
                <span class="co-chip"><i class="bi bi-list-ul"></i> {{ c.menu_keys.length }} menus</span>
                <span class="co-chip"><i class="bi bi-people"></i> {{ c.user_ids.length }} users</span>
                <span :class="['co-chip', c.is_active ? 'co-chip-ok' : 'co-chip-off']">{{ c.is_active ? 'Active' : 'Disabled' }}</span>
                <span v-if="c.is_down" class="co-chip co-chip-down"><i class="bi bi-cone-striped"></i> Down<template v-if="c.down_until"> · {{ leftText(c.down_until) }}</template></span>
                <span v-else-if="systemDown.down" class="co-chip co-chip-down"><i class="bi bi-cone-striped"></i> Down (all)</span>
                <span v-else class="co-chip co-chip-ok"><i class="bi bi-check-circle"></i> Running</span>
            </div>
            <div class="co-card-actions" @click.stop>
                <button class="btn btn-sm btn-outline-secondary" title="View details" @click="openDetails(c)"><i class="bi bi-eye"></i></button>
                <button class="btn btn-sm btn-outline-primary" title="Edit" @click="open(c)"><i class="bi bi-pencil"></i></button>
                <button v-if="canDown" class="btn btn-sm" :class="c.is_down ? 'btn-warning' : 'btn-outline-danger'" title="Danger zone" @click="openDanger(c)"><i class="bi bi-exclamation-triangle-fill"></i></button>
                <button v-if="!c.user_ids.length" class="btn btn-sm btn-outline-danger" title="Delete" @click="destroy(c)"><i class="bi bi-trash"></i></button>
            </div>
        </div>
        <p v-if="!totalRows" class="text-center text-muted py-4 mb-0">No companies found.</p>
    </div>

    <div class="card shadow-sm">
        <div v-if="!isMobile" class="card-body p-0 table-responsive">
            <table class="table table-hover align-middle mb-0" data-coltoggle="companies">
                <thead class="table-dark">
                    <tr>
                        <th><a href="#" class="th-sort" @click.prevent="sortBy('name')">Company <i :class="['bi', sortIcon('name'), { idle: sortKey !== 'name' }]"></i></a>
                            <a href="#" class="th-sort ms-2 fw-normal small" title="Sort by database status" @click.prevent="sortBy('database')"><i class="bi bi-database"></i> <i :class="['bi', sortIcon('database'), { idle: sortKey !== 'database' }]"></i></a></th>
                        <th class="text-center"><a href="#" class="th-sort" @click.prevent="sortBy('menus')">Menus <i :class="['bi', sortIcon('menus'), { idle: sortKey !== 'menus' }]"></i></a></th>
                        <th class="text-center"><a href="#" class="th-sort" @click.prevent="sortBy('users')">Users <i :class="['bi', sortIcon('users'), { idle: sortKey !== 'users' }]"></i></a></th>
                        <th><a href="#" class="th-sort" @click.prevent="sortBy('status')">Status <i :class="['bi', sortIcon('status'), { idle: sortKey !== 'status' }]"></i></a></th>
                        <th><a href="#" class="th-sort" @click.prevent="sortBy('maintenance')">Maintenance <i :class="['bi', sortIcon('maintenance'), { idle: sortKey !== 'maintenance' }]"></i></a></th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="c in paged" :key="c.id">
                        <td class="fw-semibold text-break"><span class="d-inline-block rounded-circle me-2 align-middle" :style="{ width: '10px', height: '10px', background: accentColor(c.accent) }" :title="'Theme: ' + c.accent"></span>{{ c.name }}
                            <div v-if="multitenancy && c.tenancy_enabled" class="small fw-normal text-muted" :title="c.db_ready ? 'Own database is active' : 'Own database not created yet (using the shared database)'">
                                <i class="bi bi-database"></i> {{ c.db_name || '—' }}
                                <span :class="['badge ms-1', dbBadge(c.db_status).cls]">{{ dbBadge(c.db_status).text }}</span>
                            </div>
                        </td>
                        <td class="text-center">{{ c.menu_keys.length }}</td>
                        <td class="text-center">{{ c.user_ids.length }}</td>
                        <td>
                            <div class="form-check form-switch d-inline-flex align-items-center gap-2 mb-0" :title="c.is_active ? 'Click to disable (its users cannot sign in)' : 'Click to enable'">
                                <input :id="'act-' + c.id" class="form-check-input" type="checkbox" role="switch" :checked="c.is_active" :disabled="togglingId === c.id" @change="toggle(c, $event)" />
                                <label :for="'act-' + c.id" :class="['form-check-label small fw-semibold', c.is_active ? 'text-success' : 'text-danger']">{{ c.is_active ? 'Active' : 'Disabled' }}</label>
                            </div>
                        </td>
                        <td>
                            <template v-if="c.is_down">
                                <span class="badge text-bg-warning co-state co-state-down" :title="c.down_message || 'Under maintenance'"><i class="bi bi-cone-striped"></i> Down</span>
                                <span v-if="c.down_until" class="small ms-2" :title="'Auto up ' + clockText(c.down_until)"><i class="bi bi-clock"></i> up in <strong>{{ leftText(c.down_until) }}</strong></span>
                                <span v-else class="small text-muted ms-2">manual up</span>
                            </template>
                            <span v-else-if="systemDown.down" class="badge text-bg-warning co-state co-state-down" title="Everything is down (Down all)"><i class="bi bi-cone-striped"></i> Down (all)</span>
                            <template v-else>
                                <span class="badge text-bg-success co-state co-state-ok"><i class="bi bi-check-circle"></i> Running</span>
                            </template>
                        </td>
                        <td class="text-end co-actions">
                            <button class="btn btn-sm btn-outline-secondary me-1" title="View details" @click="openDetails(c)"><i class="bi bi-eye"></i></button>
                            <button class="btn btn-sm btn-outline-primary me-1" title="Edit" @click="open(c)"><i class="bi bi-pencil"></i></button>
                            <button v-if="canDown" class="btn btn-sm me-1" :class="c.is_down ? 'btn-warning' : 'btn-outline-danger'" :title="c.is_down ? 'Danger zone: company is down, manage or bring up' : 'Danger zone: take this company down for maintenance'" @click="openDanger(c)"><i class="bi bi-exclamation-triangle-fill"></i></button>
                            <button v-if="!c.user_ids.length" class="btn btn-sm btn-outline-danger" title="Delete" @click="destroy(c)"><i class="bi bi-trash"></i></button>
                        </td>
                    </tr>
                    <tr v-if="!totalRows"><td colspan="6" class="text-center text-muted py-4">No companies found.</td></tr>
                </tbody>
            </table>
        </div>
        <!-- Phones: no pager, just "Load more" that appends the next batch. -->
        <div v-if="totalRows && isMobile" class="card-footer bg-transparent text-center">
            <small class="text-muted d-block mb-2">Showing {{ shownCount }} of {{ totalRows }}</small>
            <button v-if="shownCount < totalRows" type="button" class="btn btn-outline-primary btn-sm w-100" @click="page++">
                <i class="bi bi-arrow-down-circle"></i> Load more ({{ totalRows - shownCount }} left)
            </button>
        </div>
        <div v-else-if="totalRows" class="card-footer d-flex flex-wrap justify-content-between align-items-center gap-2 bg-transparent">
            <small class="text-muted">Showing {{ rangeText }}</small>
            <div class="d-flex align-items-center gap-1">
                <select v-model.number="perPage" name="company-per-page" class="form-select form-select-sm" style="width:80px;">
                    <option :value="10">10</option>
                    <option :value="25">25</option>
                    <option :value="50">50</option>
                </select>
                <small class="text-muted text-nowrap">per page</small>
            </div>
        </div>
    </div>
    <Pagination v-if="!isMobile" :page="page" :total-pages="totalPages" :total-rows="totalRows" noun="companies" @go="(p) => (page = p)" />

    <DeletedPanel :items="deletedCompanies" url="/companies/restore" noun="company" />

    <AppModal :show="downModal.open" dialog-class="modal-dialog-centered" @close="downModal.open = false">
        <div class="modal-header">
            <h5 class="modal-title">
                <i :class="['bi', downModal.mode === 'down' ? 'bi-cone-striped' : 'bi-sliders']"></i>
                {{ downModal.mode === 'down' ? `Take ${downTitle} down?` : `Maintenance: ${downTitle}` }}
            </h5>
            <button type="button" class="btn-close" aria-label="Close" @click="downModal.open = false"></button>
        </div>
        <div class="modal-body">
            <ul v-if="downModal.mode === 'down'" class="small mb-3">
                <li>Cron jobs and sync stop (scheduler, commands and cron URLs).</li>
                <li>Database writes are blocked.</li>
                <li>Users see a "Site under maintenance" page. Super admins can still sign in to bring it back up.</li>
            </ul>

            <!-- Auto up: a time, or manual only -->
            <div class="mb-3">
                <label class="form-label fw-semibold">Auto up</label>
                <div class="btn-group w-100 mb-2" role="group">
                    <input id="au-on" v-model="downModal.autoUp" :value="true" class="btn-check" type="radio" name="autoup" />
                    <label class="btn btn-outline-primary" for="au-on"><i class="bi bi-clock"></i> Up at a set time</label>
                    <input id="au-off" v-model="downModal.autoUp" :value="false" class="btn-check" type="radio" name="autoup" />
                    <label class="btn btn-outline-primary" for="au-off"><i class="bi bi-hand-index"></i> Manual up only</label>
                </div>

                <template v-if="downModal.autoUp">
                    <div class="d-flex flex-wrap gap-1 mb-2">
                        <button v-for="p in PRESETS" :key="p.label" type="button" class="btn btn-sm btn-outline-secondary" @click="setPreset(p)">{{ p.label }}</button>
                    </div>
                    <input v-model="downModal.until" type="datetime-local" class="form-control" :class="{ 'is-invalid': untilInvalid }" />
                    <div v-if="untilInvalid" class="invalid-feedback d-block">Pick a time in the future.</div>
                    <div v-else-if="untilDate" class="form-text"><i class="bi bi-clock"></i> It comes back up by itself on <strong>{{ clockText(untilDate) }}</strong>.</div>

                    <div v-if="downModal.mode === 'manage'" class="d-flex flex-wrap align-items-center gap-1 mt-2">
                        <span class="small text-muted me-1">Extend:</span>
                        <button type="button" class="btn btn-sm btn-outline-secondary" @click="extend(15)">+15 min</button>
                        <button type="button" class="btn btn-sm btn-outline-secondary" @click="extend(30)">+30 min</button>
                        <button type="button" class="btn btn-sm btn-outline-secondary" @click="extend(60)">+1 hour</button>
                    </div>
                </template>
                <div v-else class="form-text">It stays down until you bring it up here. Users see "We'll be back as soon as possible".</div>
            </div>

            <div class="mb-3">
                <label class="form-label fw-semibold">Message shown to users <span class="text-muted fw-normal">(optional)</span></label>
                <textarea v-model="downModal.message" class="form-control" rows="2" maxlength="500" placeholder="e.g. We are upgrading the system."></textarea>
            </div>

            <div>
                <PinField v-model="pinReq.state.pin" :error="pinReq.state.error" @enter="downReady && !untilInvalid && submitDown(downModal.mode === 'down' ? 'down' : 'update')" @valid="pinOk = $event" />
                <div v-if="downModal.error" class="text-danger small mt-1">{{ downModal.error }}</div>
            </div>
        </div>
        <div class="modal-footer justify-content-between">
            <button type="button" class="btn btn-outline-secondary" @click="downModal.open = false">Cancel</button>
            <div class="d-flex gap-2">
                <template v-if="downModal.mode === 'manage'">
                    <button type="button" class="btn btn-success" :disabled="!downReady" @click="submitDown('up')"><i class="bi bi-play-circle"></i> Bring up now</button>
                    <button type="button" class="btn btn-primary" :disabled="!downReady || untilInvalid" @click="submitDown('update')">{{ pinReq.state.busy ? 'Saving…' : 'Save changes' }}</button>
                </template>
                <button v-else type="button" class="btn btn-danger" :disabled="!downReady || untilInvalid" @click="submitDown('down')">{{ pinReq.state.busy ? 'Working…' : 'Take down' }}</button>
            </div>
        </div>
    </AppModal>

    <AppModal :show="modalOpen" dialog-class="modal-xl modal-dialog-centered modal-dialog-scrollable" @close="modalOpen = false">
        <div class="modal-header">
            <h5 class="modal-title"><i class="bi bi-buildings"></i> {{ form.id ? 'Edit Company' : 'Add Company' }}</h5>
            <button type="button" class="btn-close" aria-label="Close" @click="modalOpen = false"></button>
        </div>
        <div class="modal-body">
          <div>
            <div class="row g-3 mb-4">
                <div class="col-md-8">
                    <label class="form-label">Name</label>
                    <input v-model="form.name" class="form-control" maxlength="150" />
                </div>
                <div class="col-md-4 d-flex align-items-end">
                    <div class="form-check form-switch"><input id="co-active" v-model="form.is_active" class="form-check-input" type="checkbox" /><label for="co-active" class="form-check-label">Active</label></div>
                </div>
                <div class="col-12">
                    <div class="form-check form-switch"><input id="co-socket" v-model="form.socket" class="form-check-input" type="checkbox" role="switch" /><label for="co-socket" class="form-check-label"><i class="bi bi-broadcast me-1"></i>Socket (instant updates) <span class="text-muted fw-normal">- dashboard, workflow and cron status update live; when off this company uses the Auto Refresh timer</span></label></div>
                </div>
                <div class="col-12">
                    <div class="form-check form-switch"><input id="co-voice" v-model="form.voice_agent" class="form-check-input" type="checkbox" role="switch" /><label for="co-voice" class="form-check-label"><i class="bi bi-mic me-1"></i>SyncCare Agent <span class="text-muted fw-normal">- the footer voice and text assistant for this company's users</span></label></div>
                </div>
                <div v-if="multitenancy && canDown" class="col-12">
                    <div class="form-check form-switch mb-2">
                        <input id="co-tenancy" v-model="form.tenancy_enabled" class="form-check-input" type="checkbox" role="switch" :disabled="form.db_ready" />
                        <label for="co-tenancy" class="form-check-label">Own database for this company <span class="text-muted fw-normal">- off: it keeps using the shared database.<template v-if="form.db_ready"> Locked while it uses its own database.</template></span></label>
                    </div>
                </div>
                <div v-if="multitenancy && form.tenancy_enabled" class="col-12">
                    <label class="form-label">Database name <span class="text-muted fw-normal">- this company's own database. Filled in from the company name as <code>tenant_&lt;name&gt;</code>; you can change it. Locked once the database is ready.</span></label>
                    <input v-model="form.db_name" class="form-control" maxlength="64" :disabled="form.db_ready" placeholder="tenant_company_name" autocomplete="off" @input="onDbNameInput" />
                    <div class="small mt-1">
                        <span :class="['badge', dbBadge(editing?.db_status).cls]">{{ dbBadge(editing?.db_status).text }}</span>
                        <span class="text-muted ms-2">Until it is ready the company keeps using the shared database.</span>
                    </div>
                    <div v-if="canDown && editing" class="d-flex flex-wrap gap-2 mt-2">
                        <button v-if="editing.db_status === 'none'" type="button" class="btn btn-sm btn-outline-primary" :disabled="dbBusy || !editing.db_name" @click="dbAction('create')"><i class="bi bi-database-add"></i> Create database</button>
                        <button type="button" class="btn btn-sm btn-outline-secondary" :disabled="dbBusy || !editing.db_name" @click="dbAction('test')"><i class="bi bi-plug"></i> Test connection</button>
                        <button v-if="editing.db_status !== 'none'" type="button" class="btn btn-sm btn-outline-secondary" :disabled="dbBusy" @click="dbAction('migrate')"><i class="bi bi-arrow-repeat"></i> Run migrations</button>
                        <button v-if="editing.db_status === 'created'" type="button" class="btn btn-sm btn-outline-dark" :disabled="dbBusy" @click="dbAction('move')"><i class="bi bi-box-arrow-right"></i> {{ editing.db_moved ? 'Copy data again' : 'Move data' }}</button>
                        <button v-if="editing.db_status === 'created'" type="button" class="btn btn-sm btn-success" :disabled="dbBusy" @click="dbAction('activate')"><i class="bi bi-play-fill"></i> Start using it</button>
                        <button v-if="editing.db_status === 'ready'" type="button" class="btn btn-sm btn-outline-dark" :disabled="dbBusy" @click="dbAction('moveback')"><i class="bi bi-box-arrow-in-left"></i> Move data back</button>
                        <button v-if="editing.db_status === 'ready'" type="button" class="btn btn-sm btn-outline-warning" :disabled="dbBusy" @click="dbAction('deactivate')"><i class="bi bi-stop-fill"></i> Back to shared database</button>
                    </div>
                    <div v-if="editing && form.db_name !== (editing.db_name || '') && !editing.db_ready" class="small text-warning mt-1">Save the new name before using these buttons.</div>
                </div>
                <div class="col-12">
                    <label class="form-label">Theme accent color<span class="text-muted fw-normal">- applied across the app for everyone in this company</span></label>
                    <div class="customize-swatches mb-0">
                        <button v-for="a in ACCENTS" :key="a.key" type="button" :title="a.label" :aria-label="a.label" :class="['accent-swatch', { active: form.accent === a.key }]" :style="{ background: a.color, color: a.color }" @click="form.accent = a.key"></button>
                    </div>
                </div>
            </div>

            <div class="row g-4">
                <div class="col-lg-7">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                        <div class="d-flex align-items-center gap-3">
                            <h6 class="mb-0">Menus <span class="badge bg-secondary">{{ offeredCount }}<span class="opacity-75"> / {{ menus.length }}</span></span></h6>
                            <div class="form-check mb-0">
                                <input id="menu-all" class="form-check-input" type="checkbox" :checked="allVisibleChecked" :disabled="!visibleMenus.length" @change="toggleSection(visibleMenus, $event.target.checked)" />
                                <label for="menu-all" class="form-check-label fw-semibold">Select all</label>
                            </div>
                        </div>
                        <div class="d-flex align-items-center gap-2">
                            <button type="button" class="btn btn-sm btn-link text-decoration-none px-1" @click="setAllOpen(true)"><i class="bi bi-arrows-expand"></i> Expand</button>
                            <button type="button" class="btn btn-sm btn-link text-decoration-none px-1" @click="setAllOpen(false)"><i class="bi bi-arrows-collapse"></i> Collapse</button>
                            <div class="input-group input-group-sm w-auto">
                                <input v-model="menuSearch" type="text" name="menu-filter" class="form-control" placeholder="Filter menus…" autocomplete="off" data-lpignore="true" data-1p-ignore />
                                <button v-if="menuSearch" type="button" class="btn btn-outline-danger" title="Clear search" @click="menuSearch = ''"><i class="bi bi-x-circle me-1"></i>Clear</button>
                            </div>
                        </div>
                    </div>
                    <div class="menu-groups">
                        <div v-for="[section, items] in menuSections" :key="section" class="menu-group" :class="{ open: isOpen(section) }">
                            <div class="menu-group-head" @click="toggleOpen(section)">
                                <i class="bi chev" :class="isOpen(section) ? 'bi-chevron-down' : 'bi-chevron-right'"></i>
                                <input :id="'s-' + section" class="form-check-input m-0" type="checkbox" :checked="sectionAll(items)" :indeterminate="sectionSome(items)" @click.stop @change="toggleSection(items, $event.target.checked)" />
                                <label :for="'s-' + section" class="menu-group-title" @click.stop>{{ section }}</label>
                                <span class="badge rounded-pill ms-auto" :class="sectionAll(items) ? 'text-bg-success' : sectionCount(items) ? 'text-bg-primary' : 'text-bg-light border'">{{ sectionCount(items) }} / {{ items.length }}</span>
                            </div>
                            <div v-if="subGroups(section, items)" v-show="isOpen(section)" class="menu-subs">
                                <div v-for="g in subGroups(section, items)" :key="g.name" class="menu-sub" :class="'tone-' + g.tone">
                                    <div class="menu-sub-head">
                                        <input :id="'sg-' + section + g.name" class="form-check-input m-0" type="checkbox" :checked="sectionAll(g.items)" :indeterminate="sectionSome(g.items)" @change="toggleSection(g.items, $event.target.checked)" />
                                        <label :for="'sg-' + section + g.name" class="menu-sub-title"><i :class="['bi', 'bi-' + g.icon]"></i> {{ g.name }}</label>
                                        <span class="menu-sub-hint d-none d-md-inline">{{ g.hint }}</span>
                                        <span class="menu-sub-count">{{ sectionCount(g.items) }} / {{ g.items.length }}</span>
                                    </div>
                                    <div class="menu-sub-body">
                                        <div v-for="m in g.items" :key="m.menu_key" class="form-check">
                                            <input :id="'m-' + m.menu_key" v-model="form.menu_keys" :value="m.menu_key" class="form-check-input" type="checkbox" />
                                            <label :for="'m-' + m.menu_key" class="form-check-label">{{ m.label }}</label>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div v-else v-show="isOpen(section)" class="menu-group-body">
                                <div v-for="m in items" :key="m.menu_key" class="form-check">
                                    <input :id="'m-' + m.menu_key" v-model="form.menu_keys" :value="m.menu_key" class="form-check-input" type="checkbox" />
                                    <label :for="'m-' + m.menu_key" class="form-check-label">{{ m.label }}</label>
                                </div>
                            </div>
                        </div>
                        <div v-if="!menuSections.length" class="text-muted small p-2">No menus match.</div>
                    </div>
                </div>
                <div class="col-lg-5">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                        <div class="d-flex align-items-center gap-3">
                            <h6 class="mb-0">Users &amp; developers <span class="badge bg-secondary">{{ form.user_ids.length }}</span></h6>
                            <div v-if="filteredUsers.length" class="form-check mb-0">
                                <input id="user-all" class="form-check-input" type="checkbox" :checked="allUsersChecked" @change="toggleUsers($event.target.checked)" />
                                <label for="user-all" class="form-check-label fw-semibold">Select all</label>
                            </div>
                        </div>
                        <div class="input-group input-group-sm w-auto">
                            <input v-model="userSearch" type="text" name="user-filter" class="form-control" placeholder="Filter users…" autocomplete="off" data-lpignore="true" data-1p-ignore />
                            <button v-if="userSearch" type="button" class="btn btn-outline-danger" title="Clear search" @click="userSearch = ''"><i class="bi bi-x-circle me-1"></i>Clear</button>
                        </div>
                    </div>
                    <div class="menu-groups user-list">
                        <div v-for="u in filteredUsers" :key="u.id" class="form-check user-row">
                            <input :id="'u-' + u.id" v-model="form.user_ids" :value="u.id" class="form-check-input" type="checkbox" />
                            <label :for="'u-' + u.id" class="form-check-label">{{ u.name }} <span class="badge bg-secondary">{{ u.role }}</span></label>
                        </div>
                        <div v-if="!filteredUsers.length" class="text-muted small p-2">No users match.</div>
                    </div>
                </div>
            </div>

          </div>
        </div>
        <div class="modal-footer">
            <div v-if="saveErrors.length" class="alert alert-danger py-2 small w-100 mb-1" role="alert">
                <strong>Could not save:</strong>
                <div v-for="(m, i) in saveErrors" :key="i">{{ m }}</div>
            </div>
            <button type="button" class="btn btn-outline-secondary" @click="modalOpen = false">Cancel</button>
            <button type="button" class="btn btn-primary" :disabled="saving || !form.name.trim()" @click="save">{{ saving ? 'Saving…' : 'Save' }}</button>
        </div>
    </AppModal>

    <!-- Company details: read-only summary (tabs: overview / menus / users) -->
    <AppModal :show="detailsModalOpen" dialog-class="modal-lg modal-dialog-centered modal-dialog-scrollable" @close="detailsModalOpen = false">
        <template v-if="detailsCo">
            <div class="co-hero" :style="{ '--co': accentColor(detailsCo.accent) }">
                <span class="co-glow" aria-hidden="true"></span>
                <button type="button" class="btn-close btn-close-white co-hero-close" aria-label="Close" @click="detailsModalOpen = false"></button>
                <div class="co-avatar">{{ initials(detailsCo.name) }}</div>
                <div class="co-hero-text">
                    <h4 class="mb-1 text-break">{{ detailsCo.name }}</h4>
                    <div class="co-hero-sub">{{ detailsCo.slug }} <span class="mx-1">·</span> Created {{ dateText(detailsCo.created_at) }}</div>
                </div>
                <div class="co-hero-chips">
                    <span class="co-chip"><i :class="['bi', detailsCo.is_active ? 'bi-check-circle-fill' : 'bi-x-circle-fill']"></i> {{ detailsCo.is_active ? 'Active' : 'Disabled' }}</span>
                    <span v-if="detailsCo.is_down || systemDown.down" class="co-chip co-chip-warn"><i class="bi bi-cone-striped"></i> {{ detailsCo.is_down ? 'Down' : 'Down (all)' }}</span>
                    <span v-else class="co-chip"><i class="bi bi-activity"></i> Running</span>
                </div>
            </div>

            <nav class="co-tabs" :style="{ '--co': accentColor(detailsCo.accent) }">
                <button type="button" :class="{ on: detailsTab === 'overview' }" @click="detailsTab = 'overview'"><i class="bi bi-speedometer2"></i> Overview</button>
                <button type="button" :class="{ on: detailsTab === 'menus' }" @click="detailsTab = 'menus'"><i class="bi bi-grid-3x3-gap"></i> Menus <span class="co-count">{{ detailsCo.menu_keys.length }}</span></button>
                <button type="button" :class="{ on: detailsTab === 'users' }" @click="detailsTab = 'users'"><i class="bi bi-people"></i> Users <span class="co-count">{{ detailsUsers.length }}</span></button>
            </nav>

            <div class="modal-body co-body" :style="{ '--co': accentColor(detailsCo.accent) }">
                <!-- Overview -->
                <div v-show="detailsTab === 'overview'">
                    <div v-if="detailsCo.is_down || systemDown.down" class="co-alert">
                        <i class="bi bi-cone-striped"></i>
                        <div>
                            <strong>Under maintenance.</strong> {{ detailsCo.down_message || systemDown.message || 'Cron, sync and database writes are stopped.' }}
                            <span v-if="detailsCo.is_down && detailsCo.down_until"> Auto up in <strong>{{ leftText(detailsCo.down_until) }}</strong> ({{ clockText(detailsCo.down_until) }}).</span>
                            <span v-else-if="detailsCo.is_down"> Manual up only.</span>
                        </div>
                    </div>

                    <div class="co-strip">
                        <div class="co-strip-item">
                            <span class="co-strip-icon"><i class="bi bi-grid-3x3-gap"></i></span>
                            <div class="min-w-0">
                                <div class="co-strip-label">Menus</div>
                                <div class="co-strip-value">{{ detailsCo.menu_keys.length }}<small> / {{ menus.length }}</small></div>
                                <div class="co-bar"><span :style="{ width: (menus.length ? (detailsCo.menu_keys.length / menus.length) * 100 : 0) + '%' }"></span></div>
                            </div>
                        </div>
                        <div class="co-strip-item">
                            <span class="co-strip-icon"><i class="bi bi-people"></i></span>
                            <div class="min-w-0">
                                <div class="co-strip-label">Users</div>
                                <div class="co-strip-value">{{ detailsCo.user_ids.length }}</div>
                                <div class="co-strip-note">{{ detailsCo.user_ids.length ? 'assigned' : 'none assigned yet' }}</div>
                            </div>
                        </div>
                        <div v-if="multitenancy && detailsCo.tenancy_enabled" class="co-strip-item">
                            <span class="co-strip-icon"><i class="bi bi-database"></i></span>
                            <div class="min-w-0">
                                <div class="co-strip-label">Database</div>
                                <div class="mt-1"><span :class="['badge', dbBadge(detailsCo.db_status).cls]">{{ dbBadge(detailsCo.db_status).text }}</span></div>
                                <div class="co-strip-note text-truncate" :title="detailsCo.db_name">{{ detailsCo.db_name || 'no name set' }}</div>
                            </div>
                        </div>
                    </div>

                    <div v-if="multitenancy && detailsCo.tenancy_enabled" class="co-heading">Database setup</div>
                    <ol v-if="multitenancy && detailsCo.tenancy_enabled" class="co-timeline">
                        <li :class="{ done: detailsCo.db_created_at, link: detailsCo.db_created_at && detailsCo.db_data_moved_at }">
                            <span class="co-dot"><i v-if="detailsCo.db_created_at" class="bi bi-check-lg"></i><template v-else>1</template></span>
                            <div class="co-tl-title">Created</div>
                            <div class="co-tl-note">{{ detailsCo.db_created_at ? dateText(detailsCo.db_created_at) : 'Not yet' }}</div>
                        </li>
                        <li :class="{ done: detailsCo.db_data_moved_at, link: detailsCo.db_data_moved_at && detailsCo.db_ready }">
                            <span class="co-dot"><i v-if="detailsCo.db_data_moved_at" class="bi bi-check-lg"></i><template v-else>2</template></span>
                            <div class="co-tl-title">Data moved</div>
                            <div class="co-tl-note">{{ detailsCo.db_data_moved_at ? dateText(detailsCo.db_data_moved_at) : 'Not yet' }}</div>
                        </li>
                        <li :class="{ done: detailsCo.db_ready }">
                            <span class="co-dot"><i v-if="detailsCo.db_ready" class="bi bi-check-lg"></i><template v-else>3</template></span>
                            <div class="co-tl-title">In use</div>
                            <div class="co-tl-note">{{ detailsCo.db_ready ? 'Own database' : 'Shared database' }}</div>
                        </li>
                    </ol>
                </div>

                <!-- Menus -->
                <div v-show="detailsTab === 'menus'">
                    <div v-if="!detailsMenus.length" class="text-muted small">No menus assigned.</div>
                    <div class="co-grid">
                        <div v-for="[section, items] in detailsMenus" :key="section" class="co-group">
                            <div class="co-group-head">
                                <span>{{ section }}</span>
                                <span class="co-pill" :class="{ full: items.length === sectionTotal(section) }">{{ items.length }} / {{ sectionTotal(section) }}</span>
                            </div>
                            <div class="co-chips">
                                <span v-for="m in items" :key="m.menu_key" class="co-menu-chip">{{ m.label }}</span>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Users -->
                <div v-show="detailsTab === 'users'">
                    <div v-if="!detailsUsers.length" class="text-muted small">No users assigned.</div>
                    <input v-else-if="detailsUsers.length > DETAILS_USERS_PER_PAGE" v-model="detailsUserSearch" type="text" name="details-user-filter" class="form-control form-control-sm mb-2" placeholder="Search users by name, username or role…" autocomplete="off" data-lpignore="true" data-1p-ignore />
                    <div v-if="detailsUsers.length && !filteredDetailsUsers.length" class="text-muted small">No users match.</div>
                    <div v-for="u in pagedDetailsUsers" :key="u.id" class="co-user">
                        <span class="co-user-avatar">{{ initials(u.name) }}</span>
                        <div class="min-w-0">
                            <div class="fw-semibold text-truncate">{{ u.name }}</div>
                            <small v-if="u.username" class="text-muted">@{{ u.username }}</small>
                        </div>
                        <span class="co-role ms-auto">{{ u.role }}</span>
                    </div>
                    <Pagination :page="detailsUserPage" :total-pages="detailsUserPages" :total-rows="filteredDetailsUsers.length" noun="users" @go="(p) => (detailsUserPage = p)" />
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" @click="detailsModalOpen = false">Close</button>
                <button type="button" class="btn btn-primary" @click="editFromDetails"><i class="bi bi-pencil"></i> Edit</button>
            </div>
        </template>
    </AppModal>

    <!-- Danger zone: its own modal (maintenance for one company). System super admin only. -->
    <AppModal :show="dangerModalOpen" dialog-class="modal-lg modal-dialog-centered modal-dialog-scrollable" @close="dangerModalOpen = false">
        <div class="modal-header">
            <h5 class="modal-title text-danger"><i class="bi bi-exclamation-triangle-fill"></i> Danger zone<span v-if="dangerCo" class="text-body fw-normal"> - {{ dangerCo.name }}</span></h5>
            <button type="button" class="btn-close" aria-label="Close" @click="dangerModalOpen = false"></button>
        </div>
        <div class="modal-body">
            <div v-if="dangerCo" class="danger-zone">
                <h6 class="text-danger mb-3"><i class="bi bi-exclamation-triangle-fill"></i> Danger zone</h6>
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                    <div>
                        <div class="fw-semibold">
                            {{ dangerCo.is_down ? 'This company is down for maintenance' : systemDown.down ? 'All companies are down' : 'Maintenance mode' }}
                        </div>
                        <div class="small text-muted">
                            <template v-if="dangerCo.is_down">
                                <template v-if="dangerCo.down_until">Auto up in <strong>{{ leftText(dangerCo.down_until) }}</strong> ({{ clockText(dangerCo.down_until) }}).</template>
                                <template v-else>Manual up only (no auto up time).</template>
                            </template>
                            <template v-else>Stops cron/sync and database writes for this company, and shows its users a maintenance page.</template>
                        </div>
                    </div>
                    <button v-if="dangerCo.is_down" type="button" class="btn btn-outline-danger" @click="fromDanger(openManage)"><i class="bi bi-sliders"></i> Manage / bring up</button>
                    <button v-else type="button" class="btn btn-danger" @click="fromDanger(openDown)"><i class="bi bi-cone-striped"></i> Take down…</button>
                </div>

                <!-- History: one row per action (down, time changed, message changed, up) of this company and of "Down all" -->
                <div class="mt-3">
                    <div class="small fw-semibold text-muted text-uppercase mb-1">Maintenance history</div>
                    <div v-if="!dangerCo.down_logs.length" class="small text-muted">No maintenance yet.</div>
                    <div v-else class="table-responsive history-box">
                        <table class="table table-sm align-middle mb-0 small">
                            <thead><tr><th>When</th><th>Event</th><th>Details</th><th>By</th></tr></thead>
                            <tbody>
                                <tr v-for="l in dangerCo.down_logs" :key="l.id">
                                    <td class="text-nowrap">{{ clockText(l.at) }}</td>
                                    <td class="text-nowrap">
                                        <span class="badge" :class="EVENTS[l.event]?.badge ?? 'text-bg-secondary'"><i :class="['bi', EVENTS[l.event]?.icon]"></i> {{ EVENTS[l.event]?.label ?? l.event }}</span>
                                        <span v-if="l.scope === 'all'" class="badge text-bg-secondary ms-1" title="Down all companies">all</span>
                                    </td>
                                    <td class="text-break">{{ eventDetail(l) }}</td>
                                    <td class="text-nowrap">{{ l.by_name || (l.event === 'up_auto' ? 'system' : '-') }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-outline-secondary" @click="dangerModalOpen = false">Close</button>
        </div>
    </AppModal>
</template>

<style scoped>
.co-filter-search { width: 240px; max-width: 100%; }
.co-filter-status { width: 150px; max-width: 100%; }
/* Phone company cards */
.co-cards { display: flex; flex-direction: column; gap: 0.65rem; }
.co-card { background: var(--card-bg, #fff); border: 1px solid var(--card-border-strong, #e2e8f0); border-radius: 14px; padding: 0.75rem 0.85rem; box-shadow: 0 1px 3px rgba(15, 23, 42, 0.06); cursor: pointer; }
.co-card-top { display: flex; align-items: center; gap: 0.6rem; }
.co-dot { width: 10px; height: 10px; border-radius: 50%; flex: 0 0 auto; }
.co-card-name { flex: 1 1 auto; min-width: 0; font-size: 0.95rem; }
.co-card-switch { flex: 0 0 auto; font-size: 1.05rem; }
.co-card-chips { display: flex; flex-wrap: wrap; gap: 0.35rem; margin-top: 0.6rem; }
.co-chip { display: inline-flex; align-items: center; gap: 0.3rem; padding: 0.2rem 0.6rem; border-radius: 999px; font-size: 0.74rem; font-weight: 600; background: rgba(100, 116, 139, 0.12); color: #475569; }
.co-chip-ok { background: rgba(25, 135, 84, 0.12); color: #146c43; }
.co-chip-off { background: rgba(220, 53, 69, 0.12); color: #b02a37; }
.co-chip-down { background: rgba(255, 193, 7, 0.22); color: #7a5600; }
.co-card-actions { display: flex; justify-content: flex-end; gap: 0.4rem; margin-top: 0.65rem; padding-top: 0.6rem; border-top: 1px solid rgba(100, 116, 139, 0.18); }
.co-card-actions .btn { width: 36px; height: 32px; padding: 0; display: inline-flex; align-items: center; justify-content: center; border-radius: 8px; }
@media (max-width: 767.98px) {
    .co-filter-search, .co-filter-status { width: 100%; }
    /* Header buttons: two equal, full-width buttons side by side (Add Company first, it is the main action). */
    .co-head-actions { width: 100%; display: grid !important; grid-template-columns: 1fr 1fr; gap: 0.5rem !important; }
    .co-head-actions { width: auto !important; display: flex !important; flex-wrap: nowrap; justify-content: space-between; gap: 0.4rem !important; width: 100% !important; }
    .co-head-actions > .btn { width: auto !important; flex: 0 0 auto; height: 28px !important; min-height: 0 !important; padding: 0 0.65rem !important; font-size: 0.72rem !important; font-weight: 600; line-height: 1; white-space: nowrap; display: inline-flex; align-items: center; justify-content: center; gap: 0.25rem; border-radius: 999px !important; }
    .co-head-actions > .btn .bi { font-size: 0.8rem; }
    .co-head-actions > .btn-primary { order: -1; }
    /* Maintenance state: soft, readable pill (dark text on a light tint) instead of a heavy solid badge. */
    .co-state { display: inline-flex !important; align-items: center; gap: 0.35rem; padding: 0.3rem 0.7rem !important; border-radius: 999px !important; font-size: 0.78rem !important; font-weight: 600 !important; letter-spacing: 0; }
    .co-state-ok { background: rgba(25, 135, 84, 0.12) !important; color: #146c43 !important; border: 1px solid rgba(25, 135, 84, 0.35); }
    .co-state-down { background: rgba(255, 193, 7, 0.2) !important; color: #7a5600 !important; border: 1px solid rgba(255, 193, 7, 0.6); }
    .co-state-ok .bi { color: #198754; }
    /* Row actions: small square icon buttons, grouped to the right. */
    .co-actions { display: flex !important; flex-direction: row !important; justify-content: flex-end; gap: 0.4rem; width: 100%; }
    .co-actions .btn { flex: 0 0 auto; width: 34px; height: 30px; margin: 0 !important; padding: 0; font-size: 0.85rem; display: inline-flex; align-items: center; justify-content: center; border-radius: 8px; }
}

/* Red-bordered box like GitHub's "Danger zone". */
.danger-zone {
    padding: 1rem 1.1rem;
    border: 1px solid var(--bs-danger);
    border-radius: 8px;
}
/* Company details modal: slim hero in the company accent, tabs, one stat strip, timeline, tidy groups. */
.co-hero {
    --co: #059669;
    position: relative;
    overflow: hidden;
    display: flex;
    flex-wrap: wrap;
    gap: 0.9rem 1rem;
    align-items: center;
    padding: 1.1rem 3rem 1.1rem 1.4rem;
    color: #fff;
    background: linear-gradient(120deg, color-mix(in srgb, var(--co) 85%, #fff 0%), color-mix(in srgb, var(--co) 55%, #000));
    border-top-left-radius: inherit;
    border-top-right-radius: inherit;
}
/* soft light spot in the corner: gives the header some depth without being loud */
.co-glow {
    position: absolute;
    top: -70px;
    right: -50px;
    width: 220px;
    height: 220px;
    border-radius: 50%;
    background: radial-gradient(circle, rgba(255, 255, 255, 0.28), rgba(255, 255, 255, 0) 70%);
    pointer-events: none;
}
.co-hero > *:not(.co-glow) {
    position: relative;
}
.co-hero-close {
    position: absolute !important;
    top: 0.85rem;
    right: 0.9rem;
}
.co-avatar {
    flex: none;
    width: 48px;
    height: 48px;
    border-radius: 14px;
    display: grid;
    place-items: center;
    font-size: 1.1rem;
    font-weight: 700;
    background: rgba(255, 255, 255, 0.22);
    box-shadow: inset 0 0 0 1px rgba(255, 255, 255, 0.4), 0 4px 12px rgba(0, 0, 0, 0.18);
}
.co-hero-text {
    flex: 1 1 200px;
    min-width: 0;
}
.co-hero-text h4 {
    font-size: 1.2rem;
    font-weight: 700;
}
.co-hero-sub {
    font-size: 0.8rem;
    opacity: 0.85;
}
.co-hero-chips {
    display: flex;
    gap: 0.4rem;
}
.co-chip {
    display: inline-flex;
    align-items: center;
    gap: 0.3rem;
    padding: 0.2rem 0.65rem;
    border-radius: 999px;
    font-size: 0.75rem;
    font-weight: 600;
    background: rgba(255, 255, 255, 0.18);
    box-shadow: inset 0 0 0 1px rgba(255, 255, 255, 0.35);
    backdrop-filter: blur(4px);
}
.co-chip-warn {
    background: #ffc107;
    box-shadow: none;
    color: #3d2f00;
}

.co-tabs {
    --co: #059669;
    display: flex;
    gap: 0.25rem;
    padding: 0 1rem;
    border-bottom: 1px solid var(--bs-border-color);
    background: var(--bs-body-bg);
}
.co-tabs button {
    display: inline-flex;
    align-items: center;
    gap: 0.4rem;
    padding: 0.7rem 0.9rem;
    font-size: 0.88rem;
    font-weight: 600;
    color: var(--bs-secondary-color);
    background: none;
    border: 0;
    border-bottom: 2px solid transparent;
    margin-bottom: -1px;
    cursor: pointer;
}
.co-tabs button:hover {
    color: var(--bs-body-color);
}
.co-tabs button.on {
    color: var(--co);
    border-bottom-color: var(--co);
}
.co-count {
    padding: 0 0.45rem;
    border-radius: 999px;
    font-size: 0.72rem;
    background: var(--bs-secondary-bg);
    color: var(--bs-secondary-color);
}
.co-tabs button.on .co-count {
    background: color-mix(in srgb, var(--co) 14%, transparent);
    color: var(--co);
}

.co-body {
    --co: #059669;
    min-height: 330px;
}
.co-alert {
    display: flex;
    gap: 0.6rem;
    align-items: flex-start;
    margin-bottom: 1rem;
    padding: 0.6rem 0.8rem;
    font-size: 0.85rem;
    border-radius: 10px;
    background: #fff8e1;
    border: 1px solid #ffe08a;
    color: #5c4400;
}
.co-strip {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    margin-bottom: 1.5rem;
    border: 1px solid var(--bs-border-color);
    border-radius: 12px;
    box-shadow: 0 1px 2px rgba(0, 0, 0, 0.04);
}
.co-strip-item {
    display: flex;
    gap: 0.75rem;
    align-items: flex-start;
    padding: 0.9rem 1rem;
}
.co-strip-item + .co-strip-item {
    border-left: 1px solid var(--bs-border-color);
}
.co-strip-icon {
    flex: none;
    width: 34px;
    height: 34px;
    border-radius: 10px;
    display: grid;
    place-items: center;
    background: color-mix(in srgb, var(--co) 12%, transparent);
    color: var(--co);
}
.co-strip-label {
    font-size: 0.7rem;
    font-weight: 700;
    letter-spacing: 0.06em;
    text-transform: uppercase;
    color: var(--bs-secondary-color);
}
.co-strip-value {
    font-size: 1.5rem;
    font-weight: 700;
    line-height: 1.15;
}
.co-strip-value small {
    font-size: 0.85rem;
    font-weight: 500;
    color: var(--bs-secondary-color);
}
.co-strip-note {
    font-size: 0.78rem;
    color: var(--bs-secondary-color);
}
.co-bar {
    height: 4px;
    margin-top: 0.35rem;
    border-radius: 4px;
    background: var(--bs-secondary-bg);
    overflow: hidden;
}
.co-bar span {
    display: block;
    height: 100%;
    border-radius: 4px;
    background: var(--co);
}
.co-heading {
    margin-bottom: 0.9rem;
    font-size: 0.72rem;
    font-weight: 700;
    letter-spacing: 0.07em;
    text-transform: uppercase;
    color: var(--bs-secondary-color);
}
.co-timeline {
    display: flex;
    margin: 0;
    padding: 0;
    list-style: none;
}
.co-timeline li {
    position: relative;
    flex: 1;
    text-align: center;
    padding: 0 0.4rem;
}
.co-timeline li:not(:last-child)::after {
    content: '';
    position: absolute;
    top: 14px;
    left: calc(50% + 20px);
    right: calc(-50% + 20px);
    height: 2px;
    border-radius: 2px;
    background: var(--bs-border-color);
}
.co-timeline li.link::after {
    background: var(--bs-success);
}
.co-dot {
    display: inline-grid;
    place-items: center;
    width: 30px;
    height: 30px;
    border-radius: 50%;
    font-size: 0.8rem;
    font-weight: 700;
    background: var(--bs-secondary-bg);
    color: var(--bs-secondary-color);
    box-shadow: 0 0 0 4px var(--bs-body-bg);
}
.co-timeline li.done .co-dot {
    background: var(--bs-success);
    color: #fff;
}
.co-tl-title {
    margin-top: 0.4rem;
    font-size: 0.85rem;
    font-weight: 600;
}
.co-tl-note {
    font-size: 0.75rem;
    color: var(--bs-secondary-color);
}

.co-grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 0.75rem;
}
.co-group {
    padding: 0.8rem 0.9rem;
    border: 1px solid var(--bs-border-color);
    border-radius: 12px;
}
.co-group-head {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 0.55rem;
    font-size: 0.74rem;
    font-weight: 700;
    letter-spacing: 0.06em;
    text-transform: uppercase;
}
.co-pill {
    padding: 0.05rem 0.5rem;
    border-radius: 999px;
    font-size: 0.72rem;
    letter-spacing: 0;
    background: var(--bs-secondary-bg);
    color: var(--bs-secondary-color);
}
.co-pill.full {
    background: color-mix(in srgb, var(--co) 14%, transparent);
    color: var(--co);
}
.co-chips {
    display: flex;
    flex-wrap: wrap;
    gap: 0.3rem;
}
.co-menu-chip {
    padding: 0.15rem 0.55rem;
    border-radius: 6px;
    font-size: 0.78rem;
    background: color-mix(in srgb, var(--co) 7%, transparent);
    border: 1px solid color-mix(in srgb, var(--co) 18%, transparent);
}
.co-user {
    display: flex;
    align-items: center;
    gap: 0.75rem;
    padding: 0.65rem 0.2rem;
}
.co-user + .co-user {
    border-top: 1px solid var(--bs-border-color);
}
.co-user-avatar {
    flex: none;
    width: 38px;
    height: 38px;
    border-radius: 50%;
    display: grid;
    place-items: center;
    font-size: 0.82rem;
    font-weight: 700;
    background: color-mix(in srgb, var(--co) 14%, transparent);
    color: var(--co);
}
.co-role {
    padding: 0.15rem 0.6rem;
    border-radius: 999px;
    font-size: 0.75rem;
    font-weight: 600;
    background: var(--bs-secondary-bg);
    color: var(--bs-secondary-color);
}
.min-w-0 {
    min-width: 0;
}
@media (max-width: 575.98px) {
    .co-strip {
        grid-template-columns: 1fr;
    }
    .co-strip-item + .co-strip-item {
        border-left: 0;
        border-top: 1px solid var(--bs-border-color);
    }
    .co-grid {
        grid-template-columns: 1fr;
    }
}
/* Sortable column headers. */
.th-sort {
    color: inherit;
    text-decoration: none;
    white-space: nowrap;
}
.th-sort:hover {
    text-decoration: underline;
}
.th-sort .bi.idle {
    opacity: 0.35;
    font-size: 0.75em;
}
/* Collapsible menu groups: one bordered card per parent menu, with its own checkbox and count. */
.menu-groups {
    border: 1px solid var(--bs-border-color);
    border-radius: 8px;
    overflow: hidden;
}
.menu-group + .menu-group {
    border-top: 1px solid var(--bs-border-color);
}
.menu-group-head {
    display: flex;
    align-items: center;
    gap: 0.6rem;
    padding: 0.55rem 0.8rem;
    cursor: pointer;
    background: var(--bs-tertiary-bg);
    user-select: none;
}
.menu-group-head:hover {
    background: var(--bs-secondary-bg);
}
.menu-group-head .chev {
    width: 1rem;
    color: var(--bs-secondary-color);
}
.menu-group-title {
    margin: 0;
    font-weight: 600;
    font-size: 0.8rem;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    cursor: pointer;
}
.menu-group-body {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(190px, 1fr));
    gap: 0.35rem 1rem;
    padding: 0.7rem 0.9rem 0.8rem 2.6rem;
    border-top: 1px dashed var(--bs-border-color);
}
.menu-group-body .form-check {
    margin: 0;
}
/* Pull / Push sub-blocks inside a section. */
.menu-subs {
    border-top: 1px dashed var(--bs-border-color);
}
.menu-sub {
    --tone: var(--bs-secondary-color);
    border-left: 4px solid var(--tone);
}
.menu-sub + .menu-sub {
    border-top: 1px dashed var(--bs-border-color);
}
.menu-sub.tone-pull { --tone: #0d6efd; }
.menu-sub.tone-push { --tone: #d97706; }
.menu-sub-head {
    display: flex;
    align-items: center;
    gap: 0.6rem;
    padding: 0.45rem 0.8rem 0.45rem 1.4rem;
    background: color-mix(in srgb, var(--tone) 8%, transparent);
}
.menu-sub-title {
    margin: 0;
    font-weight: 700;
    font-size: 0.78rem;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    color: var(--tone);
    cursor: pointer;
}
.menu-sub-hint {
    font-size: 0.75rem;
    color: var(--bs-secondary-color);
}
.menu-sub-count {
    margin-left: auto;
    font-size: 0.72rem;
    font-weight: 600;
    color: var(--bs-secondary-color);
}
.menu-sub-body {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(190px, 1fr));
    gap: 0.35rem 1rem;
    padding: 0.65rem 0.9rem 0.75rem 2.6rem;
}
.menu-sub-body .form-check {
    margin: 0;
}
@media (max-width: 575.98px) {
    .menu-sub-body { grid-template-columns: 1fr; padding-left: 1.6rem; }
}
.user-list {
    max-height: 420px;
    overflow-y: auto;
}
.user-row {
    margin: 0;
    padding: 0.5rem 0.8rem 0.5rem 2.3rem;
}
.user-row + .user-row {
    border-top: 1px solid var(--bs-border-color);
}
.history-box {
    max-height: 190px;
    overflow-y: auto;
    border: 1px solid var(--bs-border-color);
    border-radius: 6px;
}
</style>
