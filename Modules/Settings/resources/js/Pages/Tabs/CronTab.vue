<script setup>
import SmartLink from '@/Components/SmartLink.vue';
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { useRealtime } from '@/composables/useRealtime';
import PinField from '@/Components/PinField.vue';
import { offerSetMasterPin, pinHeaders, withMasterPin } from '@/composables/useConfirm.js';

const props = defineProps({ cron: Object, canWrite: Boolean });

// Interval per row: a preset (minutes), 'custom' (N minutes/hours) or 'expr' (raw cron expression).
function toRow(j) {
    const preset = props.cron.intervals.includes(j.minutes);
    const hours = j.minutes >= 60 && j.minutes % 60 === 0;
    return {
        enabled: j.enabled,
        label: j.label,
        group: j.group,
        url: j.type === 'url' ? j.url || '' : '',
        send_key: !!j.send_key,
        mode: j.seconds ? 's' + j.seconds : j.expr ? 'expr' : preset ? j.minutes : 'custom',
        minutes: j.minutes,
        customValue: hours ? j.minutes / 60 : j.minutes,
        customUnit: hours ? 'h' : 'm',
        expr: j.expr || '',
    };
}
const rows = reactive(Object.fromEntries(props.cron.jobs.map((j) => [j.key, toRow(j)])));

const saving = ref(false);
const reveal = ref(false);
const copied = ref('');
const newAdd = () => ({
    label: '', group: 'Custom', type: 'command', command: Object.keys(props.cron.commands)[0] ?? '', url: '', send_key: true,
    mode: 15, customValue: 15, customUnit: 'm', expr: '',
});
const add = reactive(newAdd());

// Group picker for "Add cron job": choose an existing group from the list, or switch to typing a new one.
const NEW_GROUP = '__new__';
const newGroup = ref(false);
const groupOptions = computed(() => [...new Set(['Custom', ...(props.cron.groups ?? [])])]);
function onGroupPick(e) {
    if (e.target.value === NEW_GROUP) {
        newGroup.value = true;
        add.group = '';
        nextTick(() => document.getElementById('add-group-new')?.focus());
    } else {
        add.group = e.target.value;
    }
}
function backToGroupList() {
    newGroup.value = false;
    add.group = 'Custom';
}

// Interval row state -> { minutes, expr } as the server expects.
function scheduleOf(r, fallbackMinutes = 15) {
    if (typeof r.mode === 'string' && /^s\d+$/.test(r.mode)) return { minutes: fallbackMinutes, expr: '', seconds: Number(r.mode.slice(1)) };
    if (r.mode === 'expr') return { minutes: fallbackMinutes, expr: r.expr.trim(), seconds: 0 };
    if (r.mode === 'custom') return { minutes: Math.round(Number(r.customValue) * (r.customUnit === 'h' ? 60 : 1)) || 0, expr: '', seconds: 0 };
    return { minutes: Number(r.mode), expr: '', seconds: 0 };
}
const addScheduleOk = computed(() => (add.mode === 'expr' ? add.expr.trim().split(/\s+/).length === 5 : scheduleOf(add).minutes > 0));
const canAdd = computed(() => add.label.trim() && addScheduleOk.value && (add.type === 'url' ? /^https?:\/\/\S+$/i.test(add.url.trim()) : !!add.command));

const page = usePage();
const errors = computed(() => Object.entries(page.props.errors ?? {}).filter(([k]) => k !== 'access_key').map(([, v]) => v)); // key errors show under the key field

const search = ref('');
const showGuide = ref(false);

// Groups collapse by parent; a search auto-opens every group that has a match.
const collapsed = reactive({});
const isOpen = (g) => !!search.value.trim() || !collapsed[g];
const toggleGroup = (g) => (collapsed[g] = isOpen(g) && !search.value.trim());
const setAll = (open) => props.cron.jobs.forEach((j) => (collapsed[j.group] = !open));
const allOpen = computed(() => props.cron.jobs.every((j) => !collapsed[j.group]));
const toggleAll = () => setAll(!allOpen.value);
setAll(false); // every group starts collapsed (desktop and phone); a search or "Expand all" opens them
// Server setup (crontab line + access key) starts collapsed; the "Access key not set" pill opens it.
const serverOpen = ref(false);
const onCount = (list) => list.filter((j) => rows[j.key]?.enabled).length;
// Icon of a group bar, picked from its name (pull / push / maintenance / other).
const groupIcon = (g) => { const n = String(g).toLowerCase(); return n.includes("pull") ? "bi-cloud-download" : n.includes("push") ? "bi-cloud-upload" : n.includes("maint") ? "bi-tools" : "bi-list-task"; };
// Each group has its own colour (platform + direction) so the bars are easy to tell apart.
const groupColor = (g, list = []) => { if (!list.some((j) => rows[j.key]?.enabled)) return "#64748b"; /* nothing running: neutral grey, colour only while a job is on */ const n = String(g).toLowerCase(); if (n.includes("maint")) return "#d97706"; return list.some((j) => j.custom) ? "#db2777" : "#475569"; };
const customCount = (list) => list.filter((j) => j.custom).length;
const filtered = computed(() => {
    const q = search.value.trim().toLowerCase();
    if (!q) return props.cron.jobs;
    return props.cron.jobs.filter((j) =>
        [rows[j.key]?.label, j.label, j.command, j.url, j.group].some((v) => v && String(v).toLowerCase().includes(q)),
    );
});
const shownCount = computed(() => filtered.value.length);

const groups = computed(() => {
    const g = {};
    for (const j of filtered.value) (g[j.group] ||= []).push(j);
    return g;
});

const label = (m) => (m < 60 ? `Every ${m} min` : m === 60 ? 'Every hour' : m < 1440 ? `Every ${m / 60} hours` : 'Daily');
const keyInput = ref(props.cron.accessKey || '');
const keyChanged = computed(() => keyInput.value.trim() !== (props.cron.accessKey || ''));
const keyForUrl = computed(() => props.cron.accessKey || 'YOUR_CRON_ACCESS_KEY');

function generateKey() {
    const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
    const buf = crypto.getRandomValues(new Uint32Array(40));
    keyInput.value = Array.from(buf, (n) => chars[n % chars.length]).join('');
    reveal.value = true;
}

const keySaving = ref(false);
const keyError = computed(() => page.props.errors?.access_key || '');
const keyBadge = computed(() => ({
    ui: { cls: 'ok', icon: 'bi-check-circle-fill', text: 'Saved here' },
    env: { cls: 'env', icon: 'bi-file-earmark-code', text: 'From .env' },
    unreadable: { cls: 'bad', icon: 'bi-x-octagon-fill', text: "Saved key can't be read (APP_KEY changed) — enter a new key and save" },
}[props.cron.keySource] ?? { cls: 'none', icon: 'bi-dash-circle', text: 'Not set' }));
// Saving / clearing the access key needs the master password (wrong one asks again inside the same dialog).
async function confirmSaveKey() {
    const clearing = !keyInput.value.trim();
    await withMasterPin({
        title: clearing ? 'Clear the access key?' : 'Save this access key?',
        message: clearing ? 'The key saved here is removed; the .env key (if any) is used again.' : 'URL-based crons (curl) must use the new key, the old one stops working.',
        confirmText: clearing ? 'Clear key' : 'Save key',
        tone: clearing ? 'danger' : 'primary',
        icon: 'bi-key',
    }, (pin) => new Promise((resolve) => {
        keySaving.value = true;
        router.post('/settings/cron/key', { access_key: keyInput.value.trim() }, {
            headers: pinHeaders(pin),
            preserveScroll: true,
            onSuccess: () => resolve(null),
            onError: (e) => resolve(e.master_password ?? null),
            onCancel: () => resolve(null),
            onFinish: () => (keySaving.value = false),
        });
    }));
}

const schedulerLine = computed(() => `* * * * * cd ${props.cron.basePath} && php artisan schedule:run >> /dev/null 2>&1`);
const cpanelCmd = computed(() => `cd ${props.cron.basePath} && /usr/local/bin/php artisan schedule:run >> /dev/null 2>&1`);
const vpsLine = computed(() => `* * * * * cd ${props.cron.basePath} && /usr/bin/php artisan schedule:run >> /dev/null 2>&1`);
const localCmd = computed(() => `cd ${props.cron.basePath} && php artisan schedule:work`);
const debugCmd = computed(() => `cd ${props.cron.basePath} && php artisan schedule:list && php artisan schedule:run`);
const curlLine = (j) => {
    const url = j.type === 'url' ? j.url : `${props.cron.baseUrl}${j.url}`;
    return `curl -s -H "X-ACCESS-Key: ${keyForUrl.value}" "${url}"`;
};

async function copy(text, id) {
    try {
        await navigator.clipboard.writeText(text);
        copied.value = id;
        setTimeout(() => (copied.value = ''), 1500);
    } catch {
        window.prompt('Copy:', text);
    }
}

// What the server receives for each job.
function rowPayload(r) {
    const { minutes, expr, seconds } = scheduleOf(r, r.minutes);
    return { enabled: r.enabled, label: r.label, group: r.group, minutes, seconds, expr, url: r.url, send_key: r.send_key };
}
function payload() {
    return Object.fromEntries(Object.entries(rows).map(([key, r]) => [key, rowPayload(r)]));
}

// Unsaved-change tracking: the saved state of each row, compared with what is on screen.
const saved = reactive({});
const snapshot = (key) => (saved[key] = JSON.stringify(rowPayload(rows[key])));
Object.keys(rows).forEach(snapshot);
const dirty = computed(() => Object.keys(rows).some((k) => saved[k] !== JSON.stringify(rowPayload(rows[k]))));

// Jobs added / removed on the server (Add job, Delete) appear in or leave the list without a page reload.
watch(
    () => props.cron.jobs.map((j) => j.key).join(','),
    () => {
        const keys = new Set(props.cron.jobs.map((j) => j.key));
        for (const j of props.cron.jobs) if (!rows[j.key]) { rows[j.key] = toRow(j); snapshot(j.key); }
        for (const k of Object.keys(rows)) if (!keys.has(k)) { delete rows[k]; delete saved[k]; }
        selected.value = selected.value.filter((k) => keys.has(k));
    },
);

function discard() {
    for (const j of props.cron.jobs) rows[j.key] = toRow(j);
    Object.keys(rows).forEach(snapshot);
}

function save() {
    saving.value = true;
    router.post('/settings/cron', { jobs: payload() }, {
        preserveScroll: true,
        onSuccess: () => Object.keys(rows).forEach(snapshot),
        onFinish: () => (saving.value = false),
    });
}

const showAdd = ref(false);
const nameInput = ref(null);

function openAdd() {
    showAdd.value = true;
    nextTick(() => nameInput.value?.focus());
}
const closeAdd = () => (showAdd.value = false);

// Refresh only the cron data (keeps unsaved edits and scroll) so "Last run" stays current.
const refreshing = ref(false);
function refresh() {
    refreshing.value = true;
    router.reload({ only: ['cron', 'cronErrors'], preserveScroll: true, preserveState: true, onFinish: () => (refreshing.value = false) });
}
const REFRESH_MS = 5000; // fallback auto refresh every 5 seconds (only while the websocket is not connected)
let timer = null;
// Never reload while a save is in flight: a new Inertia visit cancels the running POST, so its onSuccess
// (which marks the row as saved) never fires and the "unsaved changes" bar stays up although the server saved it.
const safeRefresh = () => !document.hidden && !showAdd.value && !saving.value && !bulkBusy.value && !togglingKey.value && !refreshing.value && refresh();
const rtPage = usePage();
const { connected } = useRealtime(
    computed(() => rtPage.props.realtime?.channel), '.CronStatusChanged', safeRefresh,
    { enabled: computed(() => !!rtPage.props.realtime?.enabled), debounce: 300 },
);
onMounted(() => {
    timer = setInterval(() => { if (!connected.value) safeRefresh(); }, REFRESH_MS);
});
onBeforeUnmount(() => {
    clearInterval(timer);
});

function addJob() {
    if (!canAdd.value) return;
    const { minutes, expr, seconds } = scheduleOf(add);
    router.post('/settings/cron/jobs', { ...add, minutes, expr, seconds }, {
        preserveScroll: true,
        onSuccess: () => {
            Object.assign(add, newAdd());
            newGroup.value = false;
            showAdd.value = false;
        },
    });
}

// Row click opens the job details; clicks on the row's own controls (switch, selects, inputs, buttons) do not.
const detailKey = ref(null);
// Enabled jobs whose last run was skipped on purpose (no cron-enabled mode, company down, pull switched off)
const skippedJobs = computed(() => props.cron.jobs.filter((j) => rows[j.key]?.enabled && j.last?.skipped && j.last.note));
const detail = computed(() => props.cron.jobs.find((j) => j.key === detailKey.value) ?? null);
function onRow(e, j) {
    if (e.target.closest('input, select, textarea, button, a, label')) return;
    detailKey.value = j.key;
}
const fullUrl = (j) => (j.url ? (j.type === 'url' ? j.url : props.cron.baseUrl + j.url) : '');
const entityName = (t) => t.replaceAll('_', ' ').replace(/^./, (c) => c.toUpperCase());

// On/off switch: ONE modal with the question and the master password box; on confirm the job is saved right away.
const togglingKey = ref(null);
const askToggle = (j) => confirmToggle(j, !rows[j.key].enabled);
async function confirmToggle(job, enable) {
    const key = job.key;
    // A wrong master password asks again (attempts left / lock countdown) inside the same modal.
    await withMasterPin({
        title: `Turn ${enable ? 'on' : 'off'} this cron job?`,
        message: `"${job.label}" will ${enable ? 'start running on its schedule' : 'stop running'}. The change is saved immediately.`,
        confirmText: `Turn ${enable ? 'on' : 'off'}`,
        tone: enable ? 'primary' : 'danger',
        icon: enable ? 'bi-play-circle' : 'bi-pause-circle',
    }, (pin) => new Promise((resolve) => {
        togglingKey.value = key;
        rows[key].enabled = enable;
        snapshot(key); // mark as saved up-front so the "unsaved changes" bar never flashes or sticks for an explicit save
        const revert = () => { rows[key].enabled = !enable; snapshot(key); };
        router.post('/settings/cron', { jobs: { [key]: rowPayload(rows[key]) } }, {
            headers: pinHeaders(pin),
            preserveScroll: true,
            onSuccess: () => resolve(null),
            onError: (e) => { revert(); resolve(e.master_password ?? null); },
            onCancel: () => { revert(); resolve(null); },
            onFinish: () => (togglingKey.value = null),
        });
    }));
}

// ---- Bulk select: tick jobs, then turn them on/off or set their schedule in one request ----
const selected = ref([]);
const bulkBusy = ref(false);
const isSel = (k) => selected.value.includes(k);
const toggleSel = (k) => (selected.value = isSel(k) ? selected.value.filter((x) => x !== k) : [...selected.value, k]);
const groupAll = (list) => list.length > 0 && list.every((j) => isSel(j.key));
const groupSome = (list) => !groupAll(list) && list.some((j) => isSel(j.key));
function toggleGroupSel(list) {
    const keys = list.map((j) => j.key);
    selected.value = groupAll(list) ? selected.value.filter((k) => !keys.includes(k)) : [...new Set([...selected.value, ...keys])];
}
const clearSel = () => (selected.value = []);

// Post only the given jobs; restore their previous values if the server refuses.
// `pin` (master password) goes along as a header when the change switches jobs on/off; resolves null when finished,
// or the master-password error text so the caller can ask again.
function bulkSave(keys, apply, pin = null) {
    return new Promise((resolve) => {
        const prev = keys.map((k) => [k, { ...rows[k] }]);
        keys.forEach((k) => apply(rows[k]));
        keys.forEach(snapshot); // mark as saved up-front (see confirmToggle)
        const revert = () => prev.forEach(([k, v]) => { Object.assign(rows[k], v); snapshot(k); });
        bulkBusy.value = true;
        router.post('/settings/cron', { jobs: Object.fromEntries(keys.map((k) => [k, rowPayload(rows[k])])) }, {
            headers: pin ? pinHeaders(pin) : {},
            preserveScroll: true,
            onSuccess: () => { clearSel(); resolve(null); },
            onError: (e) => { revert(); resolve(e.master_password ?? null); },
            onCancel: () => { revert(); resolve(null); },
            onFinish: () => (bulkBusy.value = false),
        });
    });
}
// Bulk on/off: one modal with the question and the master password box.
async function confirmBulkToggle(enable) {
    const keys = [...selected.value];
    const many = `${keys.length} cron job${keys.length === 1 ? '' : 's'}`;
    await withMasterPin({
        title: `Turn ${enable ? 'on' : 'off'} ${many}?`,
        message: `They will ${enable ? 'start running on their schedule' : 'stop running'}. The change is saved immediately.`,
        confirmText: `Turn ${enable ? 'on' : 'off'}`,
        tone: enable ? 'primary' : 'danger',
        icon: enable ? 'bi-play-circle' : 'bi-pause-circle',
    }, (pin) => bulkSave(keys, (r) => (r.enabled = enable), pin));
}

const sched = reactive({ show: false, mode: 15, customValue: 15, customUnit: 'm', expr: '', enable: false, pin: '', pinError: '', pinValid: false });
const schedOk = computed(() => (sched.mode === 'expr' ? sched.expr.trim().split(/\s+/).length === 5 : scheduleOf(sched).minutes > 0));
// Only turning jobs ON needs the master password (typed inside this modal); a plain schedule change does not.
const schedTurnsOn = computed(() => sched.enable && selected.value.some((k) => !rows[k]?.enabled));
const schedReady = computed(() => schedOk.value && (!schedTurnsOn.value || sched.pinValid) && !bulkBusy.value);
function openSched() { Object.assign(sched, { show: true, mode: 15, customValue: 15, customUnit: 'm', expr: '', enable: false, pin: '', pinError: '' }); }
async function applySched() {
    if (!schedReady.value) return;
    const keys = [...selected.value];
    const apply = (r) => {
        r.mode = sched.mode; r.customValue = sched.customValue; r.customUnit = sched.customUnit; r.expr = sched.expr;
        if (sched.enable) r.enabled = true;
    };
    if (!schedTurnsOn.value) {
        sched.show = false;
        await bulkSave(keys, apply);
        return;
    }
    sched.pinError = '';
    const err = await bulkSave(keys, apply, sched.pin); // resolves the master-password error text, or null when done
    sched.pin = '';
    if (err) {
        sched.pinError = err; // a wrong PIN keeps the modal open and shows attempts left / the countdown
        if (/set a master password first/i.test(err)) offerSetMasterPin();
        return;
    }
    sched.show = false;
}

// Delete: ONE modal with the question and the master password box.
const deleting = ref(false);
const removeJob = (j) => confirmDelete(j);

async function confirmDelete(job) {
    await withMasterPin({
        title: 'Delete cron job?',
        message: `"${job.label}" will be removed and will stop running. This cannot be undone.`,
        confirmText: 'Delete',
        tone: 'danger',
    }, (pin) => new Promise((resolve) => {
        deleting.value = true;
        router.delete(`/settings/cron/jobs/${job.key}`, {
            headers: pinHeaders(pin),
            preserveScroll: true,
            onSuccess: () => resolve(null),
            onError: (e) => resolve(e.master_password ?? null),
            onCancel: () => resolve(null),
            onFinish: () => (deleting.value = false),
        });
    }));
}
</script>

<template>
    <div class="cron-page">
        <div class="cron-header">
            <div>
                <h5 class="mb-1"><i class="bi bi-clock-history me-2"></i>Cron Jobs</h5>
                <p class="text-muted small mb-0">Turn each sync on/off and choose how often it runs. The server needs only <b>one</b> cron line; everything else is controlled here.</p>
            </div>
            <button class="btn btn-outline-secondary btn-sm" type="button" @click="showGuide = true"><i class="bi bi-book me-1"></i> Setup guide</button>
        </div>

        <div v-if="skippedJobs.length" class="alert alert-warning py-2 small d-flex gap-2 align-items-start">
            <i class="bi bi-exclamation-triangle-fill mt-1"></i>
            <div>
                <strong>{{ skippedJobs.length }} enabled job{{ skippedJobs.length > 1 ? 's' : '' }} ran but did nothing.</strong>
                Reason: {{ skippedJobs[0].last.note }}.
                <SmartLink v-if="/Mode Management/.test(skippedJobs[0].last.note)" href="/mode" class="ms-1">Open Mode Management</SmartLink>
            </div>
        </div>

        <div v-if="errors.length" class="alert alert-danger py-2 small">
            <div v-for="(e, i) in errors" :key="i">{{ e }}</div>
        </div>
        <div v-if="!cron.hasKey || cron.keySource === 'unreadable'" class="cron-status">
            <button type="button" class="cron-pill warn" title="URL-based cron (curl) returns 401 until a readable key is set. Scheduler cron is not affected." @click="serverOpen = true">
                <i class="bi bi-exclamation-triangle-fill"></i> {{ cron.keySource === 'unreadable' ? 'Saved access key is unreadable' : 'Access key not set' }} <span>— URL cron returns 401</span>
            </button>
        </div>

        <div class="cron-section">
            <button type="button" class="cron-section-head" :aria-expanded="serverOpen" @click="serverOpen = !serverOpen">
                <span><i class="bi bi-hdd-network me-2"></i><b>Server setup</b> <span class="text-muted small ms-1">crontab line &amp; access key</span></span>
                <i :class="['bi', serverOpen ? 'bi-chevron-up' : 'bi-chevron-down']"></i>
            </button>
            <div v-show="serverOpen" class="cron-section-body cron-setup">
                <div class="cron-field">
                    <div class="cron-cap"><i class="bi bi-terminal"></i><b>Server crontab line</b><span>Add this once on the server</span></div>
                    <div class="input-group input-group-sm cron-ig">
                        <input class="form-control font-monospace" :value="schedulerLine" readonly />
                        <button class="btn btn-outline-secondary" type="button" title="Copy" @click="copy(schedulerLine, 'sched')">
                            <i :class="['bi', copied === 'sched' ? 'bi-check2' : 'bi-clipboard']"></i><span class="cron-copy-txt">Copy line</span>
                        </button>
                    </div>
                </div>

                <div class="cron-field">
                    <div class="cron-cap">
                        <i class="bi bi-key"></i><b>Access key</b><span>Only for URL-based cron (curl)</span>
                        <span :class="['cron-keybadge', keyBadge.cls]"><i :class="['bi', keyBadge.icon]"></i> {{ keyBadge.text }}</span>
                    </div>
                    <template v-if="cron.accessKey !== null">
                        <div class="input-group input-group-sm cron-ig cron-ig-key">
                            <input :class="['form-control font-monospace', { 'is-invalid': keyError }]" :type="reveal ? 'text' : 'password'" v-model="keyInput"
                                   placeholder="Type a key (16+ characters) or press Generate" :disabled="!canWrite" autocomplete="off" />
                            <button class="btn btn-outline-secondary" type="button" @click="reveal = !reveal" :title="reveal ? 'Hide' : 'Show'">
                                <i :class="['bi', reveal ? 'bi-eye-slash' : 'bi-eye']"></i>
                            </button>
                            <button class="btn btn-outline-secondary" type="button" @click="copy(keyInput, 'key')" :disabled="!keyInput" title="Copy">
                                <i :class="['bi', copied === 'key' ? 'bi-check2' : 'bi-clipboard']"></i>
                            </button>
                            <template v-if="canWrite">
                                <button class="btn btn-outline-secondary" type="button" @click="generateKey"><i class="bi bi-magic me-1"></i>Generate</button>
                                <button class="btn btn-primary" type="button" :disabled="!keyChanged || keySaving" @click="confirmSaveKey">
                                    <span v-if="keySaving" class="spinner-border spinner-border-sm me-1"></span>Save key
                                </button>
                            </template>
                        </div>
                        <div v-if="keyError" class="text-danger small mt-1">{{ keyError }}</div>
                        <div v-else class="small text-muted mt-1">Letters, numbers, <code>-</code> <code>_</code>. Overrides <code>.env</code>; save empty to go back to <code>.env</code>.</div>
                    </template>
                    <div v-else class="text-muted small">Visible to users with write access only.</div>
                </div>
            </div>
        </div>

        <div class="cron-section">
            <div class="cron-toolbar">
                <div class="cron-toolbar-title"><i class="bi bi-list-task me-2"></i><b>Jobs</b> <span class="text-muted small ms-1">{{ shownCount }} of {{ cron.jobs.length }}</span></div>
                <div class="position-relative cron-search-wrap">
                    <i class="bi bi-search cron-search-icon"></i>
                    <input class="form-control form-control-sm cron-search" type="text" v-model="search" placeholder="Search cron jobs…" autocomplete="off" />
                    <button v-if="search" type="button" class="btn-close cron-search-clear" aria-label="Clear search" @click="search = ''"></button>
                </div>
                <button class="btn btn-outline-secondary btn-sm" type="button" :disabled="refreshing" title="Reload last-run times" @click="refresh">
                    <i :class="['bi bi-arrow-clockwise', { 'cron-spin': refreshing }]"></i>
                </button>
                <button class="btn btn-outline-secondary btn-sm" type="button" @click="toggleAll">
                    <i :class="['bi me-1', allOpen ? 'bi-arrows-collapse' : 'bi-arrows-expand']"></i>{{ allOpen ? 'Collapse all' : 'Expand all' }}
                </button>
                <button v-if="canWrite" class="btn btn-primary btn-sm" type="button" @click="openAdd"><i class="bi bi-plus-lg me-1"></i> Add cron job</button>
            </div>
            <div class="cron-section-body pt-2">
            <div v-if="!shownCount" class="text-muted small py-3">No cron jobs match "{{ search }}".</div>
            <div v-for="(list, group) in groups" :key="group" class="mb-2">
                <button type="button" class="cron-group-head" :style="{ '--gc': groupColor(group, list) }" :aria-expanded="isOpen(group)" @click="toggleGroup(group)">
                    <span class="cron-group-ico"><i :class="['bi', groupIcon(group)]"></i></span>
                    <span class="cron-group-name">{{ group }}</span>
                    <span class="cron-group-chips">
                        <span class="cron-gchip">{{ list.length }} jobs</span>
                        <span v-if="customCount(list)" class="cron-gchip cus">{{ customCount(list) }} custom</span>
                        <span v-if="onCount(list)" class="cron-gchip on">{{ onCount(list) }} on</span>
                        <span v-if="list.length - onCount(list)" class="cron-gchip off">{{ list.length - onCount(list) }} off</span>
                    </span>
                    <i :class="['bi cron-group-chev', isOpen(group) ? 'bi-chevron-up' : 'bi-chevron-down']"></i>
                </button>
                <div v-show="isOpen(group)" class="table-responsive">
                    <table class="table table-sm align-middle mb-0 cron-table">
                        <thead>
                            <tr><th v-if="canWrite" style="width:36px"><input class="form-check-input" type="checkbox" title="Select all in this group" :checked="groupAll(list)" :indeterminate="groupSome(list)" @change="toggleGroupSel(list)" /></th><th style="width:64px">On</th><th>Job</th><th style="width:400px">Schedule</th><th style="width:260px">Last run</th><th style="width:80px" class="text-end">Actions</th></tr>
                        </thead>
                        <tbody>
                            <tr v-for="j in list" :key="j.key" :class="['cron-row', { 'cron-off': !rows[j.key]?.enabled, 'cron-sel': isSel(j.key) }]" title="Click for details" @click="onRow($event, j)">
                                <td v-if="canWrite" class="cj-sel"><input class="form-check-input" type="checkbox" :checked="isSel(j.key)" @change="toggleSel(j.key)" /></td>
                                <td class="cj-on">
                                    <div class="form-check form-switch mb-0">
                                        <input class="form-check-input" type="checkbox" :checked="rows[j.key].enabled" :disabled="!canWrite || togglingKey === j.key" @click.prevent="askToggle(j)" />
                                    </div>
                                </td>
                                <td class="cj-job">
                                                    <template v-if="j.custom">
                                        <input class="form-control form-control-sm mb-1" v-model="rows[j.key].label" :disabled="!canWrite" maxlength="80" placeholder="Job name (unique)" />
                                        <div class="input-group input-group-sm mb-1">
                                            <span class="input-group-text">Group</span>
                                            <input class="form-control" list="cron-groups" v-model="rows[j.key].group" :disabled="!canWrite" maxlength="40" placeholder="Group" />
                                        </div>
                                    </template>
                                    <b v-else class="cron-job-name">{{ j.label }}</b>
                                    <template v-if="j.custom && j.type === 'url'">
                                        <input class="form-control form-control-sm font-monospace" v-model="rows[j.key].url" :disabled="!canWrite" placeholder="https://example.com/v1/..." />
                                        <div class="form-check small mt-1">
                                            <input :id="'sk-' + j.key" class="form-check-input" type="checkbox" v-model="rows[j.key].send_key" :disabled="!canWrite" />
                                            <label class="form-check-label text-muted" :for="'sk-' + j.key">Send cron access key header</label>
                                        </div>
                                    </template>
                                    <div v-else class="text-muted small font-monospace">{{ j.command }}</div>
                                </td>
                                <td class="cj-sched">
                                    <div class="d-flex gap-2 flex-wrap">
                                        <select class="form-select form-select-sm" style="width:150px" v-model="rows[j.key].mode" :disabled="!canWrite">
                                            <option v-for="s in cron.secondsOptions" :key="'s' + s" :value="'s' + s">Every {{ s }} sec</option>
                                            <option v-for="m in cron.intervals" :key="m" :value="m">{{ label(m) }}</option>
                                            <option value="custom">Custom interval…</option>
                                            <option value="expr">Cron expression…</option>
                                        </select>
                                        <template v-if="rows[j.key].mode === 'custom'">
                                            <input type="number" min="1" class="form-control form-control-sm" style="width:80px" v-model="rows[j.key].customValue" :disabled="!canWrite" />
                                            <select class="form-select form-select-sm" style="width:90px" v-model="rows[j.key].customUnit" :disabled="!canWrite">
                                                <option value="m">min</option>
                                                <option value="h">hours</option>
                                            </select>
                                        </template>
                                        <input v-else-if="rows[j.key].mode === 'expr'" class="form-control form-control-sm font-monospace" style="width:170px"
                                               placeholder="*/20 8-18 * * 1-5" v-model="rows[j.key].expr" :disabled="!canWrite" />
                                    </div>
                                </td>
                                <td class="small cj-last">
                                    <span v-if="j.last" :class="['cron-chip', j.last.skipped ? 'skip' : j.last.ok ? 'ok' : 'fail']" :title="`${j.last.skipped ? 'Skipped, nothing was pulled' : j.last.ok ? 'Succeeded' : 'Failed (see laravel.log)'} · ${j.last.at} · ${j.last.seconds}s · ${j.last.via === 'url' ? 'URL cron' : 'scheduler'}`">
                                        <span class="cron-dot"></span>{{ j.last.skipped ? "Skipped" : j.last.ago }}
                                    </span>
                                    <div v-if="j.last?.note" :class="['cron-note', { skip: j.last.skipped }]" :title="j.last.note">{{ j.last.skipped ? j.last.ago + " · " : "" }}{{ j.last.note }}</div>
                                    <span v-else-if="!j.last" class="text-muted">Never run</span>
                                    <div v-if="j.last?.data_note && j.last.data_note !== j.last.note" class="cron-note" :title="'Last run that pulled or changed records: ' + j.last.data_ago">Last with data: {{ j.last.data_note }} · {{ j.last.data_at }}</div>
                                </td>
                                <td class="text-nowrap text-end cj-act">
                                    <button v-if="j.url" class="btn btn-outline-secondary btn-sm" type="button" :title="'Copy curl: ' + curlLine(j)" @click="copy(curlLine(j), j.key)">
                                        <i :class="['bi', copied === j.key ? 'bi-check2' : 'bi-link-45deg']"></i>
                                    </button>
                                    <button v-if="j.custom && canWrite" class="btn btn-outline-danger btn-sm ms-1" type="button" title="Remove" @click="removeJob(j)">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="small text-muted">
                Custom interval: 1–59 minutes, or whole hours up to 24. Cron expression: 5 fields (minute hour day month weekday), e.g. <code>0 2 * * *</code> = daily 02:00.
                The link button copies a ready <code>curl</code> line for hosts that can only call URLs — don't use a URL cron and the scheduler for the same job.
                A job only runs for modes whose cron switch is on in Mode Management.
            </div>
            </div>
        </div>

        <div v-if="canWrite && selected.length" class="cron-savebar cron-bulkbar">
            <span><i class="bi bi-check2-square me-2"></i><b>{{ selected.length }}</b> selected</span>
            <span class="d-flex flex-wrap gap-2">
                <button class="btn btn-success btn-sm" type="button" :disabled="bulkBusy" @click="confirmBulkToggle(true)"><i class="bi bi-play-circle me-1"></i>Turn on</button>
                <button class="btn btn-outline-danger btn-sm" type="button" :disabled="bulkBusy" @click="confirmBulkToggle(false)"><i class="bi bi-pause-circle me-1"></i>Turn off</button>
                <button class="btn btn-outline-primary btn-sm" type="button" :disabled="bulkBusy" @click="openSched"><i class="bi bi-clock me-1"></i>Set schedule…</button>
                <button class="btn btn-outline-secondary btn-sm" type="button" :disabled="bulkBusy" @click="clearSel">Clear</button>
            </span>
        </div>

        <div v-if="canWrite && dirty" class="cron-savebar">
            <span><i class="bi bi-pencil-square me-2"></i>You have unsaved changes</span>
            <span class="d-flex gap-2">
                <button class="btn btn-outline-secondary btn-sm" type="button" :disabled="saving" @click="discard">Discard</button>
                <button class="btn btn-success btn-sm" type="button" :disabled="saving" @click="save">
                    <span v-if="saving" class="spinner-border spinner-border-sm me-1"></span><i v-else class="bi bi-check2 me-1"></i> Save cron schedule
                </button>
            </span>
        </div>
    </div>

    <!-- Job details popup (opened by clicking a row) -->
    <div v-if="detail" class="cron-modal-backdrop">
        <div class="card cron-modal cron-detail" role="dialog" aria-modal="true">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start mb-3">
                    <div>
                        <h5 class="mb-1">{{ detail.label }}</h5>
                        <span class="badge text-bg-light border me-1">{{ detail.group }}</span>
                        <span :class="['badge', rows[detail.key]?.enabled ? 'text-bg-success' : 'text-bg-secondary']">{{ rows[detail.key]?.enabled ? 'On' : 'Off' }}</span>
                    </div>
                    <button type="button" class="btn-close" aria-label="Close" @click="detailKey = null"></button>
                </div>

                <div class="cron-stats mb-3">
                    <div>
                        <span>Last run</span>
                        <strong v-if="detail.last">{{ detail.last.at }}</strong>
                        <strong v-else class="text-muted">Never run</strong>
                        <small v-if="detail.last" class="text-muted">{{ detail.last.ago }}</small>
                    </div>
                    <div>
                        <span>Result</span>
                        <strong v-if="detail.last" :class="detail.last.skipped ? 'text-warning' : detail.last.ok ? 'text-success' : 'text-danger'">{{ detail.last.skipped ? 'Skipped' : detail.last.ok ? 'Succeeded' : 'Failed' }}</strong>
                        <strong v-else class="text-muted">—</strong>
                        <small v-if="detail.last" class="text-muted">{{ detail.last.seconds }}s · {{ detail.last.via === 'url' ? 'URL cron' : 'scheduler' }}</small>
                        <small v-if="detail.last?.note" :class="detail.last.skipped ? 'text-warning' : 'text-muted'">{{ detail.last.skipped ? 'Skipped: ' : '' }}{{ detail.last.note }}</small>
                    </div>
                    <div>
                        <span>Schedule</span>
                        <strong>{{ detail.schedule_text }}</strong>
                        <small class="text-muted">saved schedule</small>
                    </div>
                    <div>
                        <span>Next run</span>
                        <strong v-if="detail.next">{{ detail.next }}</strong>
                        <strong v-else class="text-muted">{{ detail.enabled ? (detail.seconds ? 'Every ' + detail.seconds + ' sec' : '—') : 'Job is off' }}</strong>
                    </div>
                </div>

                <dl class="cron-dl">
                    <template v-if="detail.command"><dt>Command</dt><dd class="font-monospace">php artisan {{ detail.command }}</dd></template>
                    <template v-if="fullUrl(detail)"><dt>URL</dt><dd class="font-monospace text-break">{{ fullUrl(detail) }}</dd></template>
                    <template v-if="detail.entities?.length">
                        <dt>Dashboard</dt>
                        <dd>Feeds "Last Sync Times" for: {{ detail.entities.map(entityName).join(', ') }}</dd>
                    </template>
                    <dt>Edited schedule</dt>
                    <dd class="text-muted">Changes made in the list apply after <b>Save cron schedule</b>.</dd>
                </dl>

                <div class="d-flex justify-content-end gap-2">
                    <SmartLink v-if="detail.entities?.length" href="/" class="btn btn-outline-secondary btn-sm me-auto">Open Dashboard</SmartLink>
                    <button v-if="detail.url" class="btn btn-outline-secondary btn-sm" type="button" @click="copy(curlLine(detail), 'd-' + detail.key)">
                        <i :class="['bi', copied === 'd-' + detail.key ? 'bi-check2' : 'bi-clipboard']"></i> Copy curl
                    </button>
                    <button class="btn btn-outline-secondary btn-sm" type="button" @click="detailKey = null">Close</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Bulk set schedule -->
    <div v-if="sched.show" class="cron-modal-backdrop" @click.self="sched.show = false">
        <div class="card cron-modal" role="dialog" aria-modal="true">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h5 class="mb-0"><i class="bi bi-clock me-1"></i> Set schedule for {{ selected.length }} job{{ selected.length === 1 ? '' : 's' }}</h5>
                    <button type="button" class="btn-close" aria-label="Close" @click="sched.show = false"></button>
                </div>
                <label class="form-label small fw-semibold mb-1">Schedule</label>
                <div class="d-flex gap-2 flex-wrap mb-1">
                    <select class="form-select form-select-sm" style="width:170px" v-model="sched.mode">
                        <option v-for="s in cron.secondsOptions" :key="'s' + s" :value="'s' + s">Every {{ s }} sec</option>
                        <option v-for="m in cron.intervals" :key="m" :value="m">{{ label(m) }}</option>
                        <option value="custom">Custom interval…</option>
                        <option value="expr">Cron expression…</option>
                    </select>
                    <template v-if="sched.mode === 'custom'">
                        <input type="number" min="1" class="form-control form-control-sm" style="width:90px" v-model="sched.customValue" />
                        <select class="form-select form-select-sm" style="width:100px" v-model="sched.customUnit">
                            <option value="m">min</option>
                            <option value="h">hours</option>
                        </select>
                    </template>
                    <input v-else-if="sched.mode === 'expr'" class="form-control form-control-sm font-monospace" style="width:200px" placeholder="*/20 8-18 * * 1-5" v-model="sched.expr" />
                </div>
                <div class="small text-muted mb-3">Custom: 1–59 minutes or whole hours up to 24. Expression: minute hour day month weekday.</div>
                <div class="form-check small mb-3">
                    <input id="sched-en" class="form-check-input" type="checkbox" v-model="sched.enable" />
                    <label class="form-check-label" for="sched-en">Also turn these jobs on</label>
                </div>
                <PinField v-if="schedTurnsOn" v-model="sched.pin" class="mb-3" :error="sched.pinError" @enter="applySched" @valid="sched.pinValid = $event" />
                <div class="d-flex justify-content-end gap-2">
                    <button type="button" class="btn btn-outline-secondary btn-sm" @click="sched.show = false">Cancel</button>
                    <button type="button" class="btn btn-primary btn-sm" :disabled="!schedReady" @click="applySched">Apply &amp; save</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Setup guide popup (live values from this server) -->
    <div v-if="showGuide" class="cron-modal-backdrop">
        <div class="card cron-modal cron-guide" role="dialog" aria-modal="true">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h5 class="mb-0"><i class="bi bi-book me-1"></i> Cron setup guide</h5>
                    <button type="button" class="btn-close" aria-label="Close" @click="showGuide = false"></button>
                </div>

                <p class="small mb-2"><b>Overview.</b> The server needs only one cron line. Which sync runs, how often, and whether it is on or off is controlled from this tab. All jobs are off by default.</p>

                <p class="small fw-semibold mb-1">1. Deploy to the server (once)</p>
                <ol class="small">
                    <li><code>git pull</code>, <code>composer install --no-dev --optimize-autoloader</code>, <code>npm ci &amp;&amp; npm run build</code></li>
                    <li>In <code>.env</code>: <code>APP_URL</code> (use https), <code>APP_KEY</code> (never change it), <code>CRON_ACCESS_KEY</code> (optional, it can also be set on this tab)</li>
                    <li><code>php artisan migrate --force</code></li>
                    <li><code>php artisan optimize:clear</code>, then <code>php artisan config:cache</code></li>
                </ol>

                <p class="small fw-semibold mb-1">2. Add one cron line on the server</p>
                <p class="small text-muted mb-2">
                    The path below is this app's folder. Replace <code>php</code> with its full path if cron cannot find it
                    (run <code>which php</code> on the server). PHP 8.2 or newer is required.
                </p>

                <div class="small fw-semibold mb-1">Example A: cPanel (shared hosting)</div>
                <ol class="small mb-1">
                    <li>cPanel → <b>Cron Jobs</b> → Common Settings → <b>Once Per Minute (* * * * *)</b>.</li>
                    <li>Paste this in the <b>Command</b> box (without the five stars):</li>
                </ol>
                <div class="input-group input-group-sm mb-1">
                    <input class="form-control font-monospace" :value="cpanelCmd" readonly />
                    <button class="btn btn-outline-secondary" type="button" @click="copy(cpanelCmd, 'guide-cpanel')"><i :class="['bi', copied === 'guide-cpanel' ? 'bi-check2' : 'bi-clipboard']"></i></button>
                </div>
                <p class="small text-muted mb-3">
                    With MultiPHP the PHP path is often <code>/opt/cpanel/ea-php82/root/usr/bin/php</code> instead of <code>/usr/local/bin/php</code>.
                </p>

                <div class="small fw-semibold mb-1">Example B: VPS / dedicated server (Ubuntu)</div>
                <ol class="small mb-1">
                    <li>Open the web user's crontab: <code>sudo -u www-data crontab -e</code></li>
                    <li>Add this line, save, then check it with <code>sudo -u www-data crontab -l</code>:</li>
                </ol>
                <div class="input-group input-group-sm mb-1">
                    <input class="form-control font-monospace" :value="vpsLine" readonly />
                    <button class="btn btn-outline-secondary" type="button" @click="copy(vpsLine, 'guide-vps')"><i :class="['bi', copied === 'guide-vps' ? 'bi-check2' : 'bi-clipboard']"></i></button>
                </div>
                <p class="small text-muted mb-3">
                    Running it as <code>www-data</code> keeps file permissions in <code>storage/</code> correct.
                </p>

                <div class="small fw-semibold mb-1">Example C: on your own computer (Windows / Laragon)</div>
                <div class="input-group input-group-sm mb-1">
                    <input class="form-control font-monospace" :value="localCmd" readonly />
                    <button class="btn btn-outline-secondary" type="button" @click="copy(localCmd, 'guide-local')"><i :class="['bi', copied === 'guide-local' ? 'bi-check2' : 'bi-clipboard']"></i></button>
                </div>
                <p class="small text-muted mb-3">
                    No crontab needed. The easiest way is one command: <code>composer local</code> starts the scheduler, queue, Reverb and Vite together
                    (Laragon already serves the site). Run just the command above if you only want the cron. Keep the terminal open.
                </p>

                <div class="small fw-semibold mb-1">Example D: test it by hand, and log the output while debugging</div>
                <div class="input-group input-group-sm mb-1">
                    <input class="form-control font-monospace" :value="debugCmd" readonly />
                    <button class="btn btn-outline-secondary" type="button" @click="copy(debugCmd, 'guide-debug')"><i :class="['bi', copied === 'guide-debug' ? 'bi-check2' : 'bi-clipboard']"></i></button>
                </div>
                <p class="small text-muted mb-3">
                    Run it once in a terminal to see what is due now. To log cron output, replace <code>/dev/null</code> in the cron line with
                    <code>storage/logs/cron.log</code>, and switch back once it works.
                </p>

                <p class="small fw-semibold mb-1">3. Configure in the UI</p>
                <ol class="small">
                    <li>Mode Management: turn on the cron switch for the Live mode.</li>
                    <li>This tab: switch jobs on, set their schedule, then click <b>Save cron schedule</b>.</li>
                    <li>Add your own jobs with <b>Add cron job</b>. Pick a group, a unique name, a sync command or a full URL, and a schedule.</li>
                </ol>

                <p class="small fw-semibold mb-1">4. Which command / URL each job hits</p>
                <p class="small text-muted mb-1">The scheduler runs the command and does not call the URL. A URL is called only when you use URL-based cron (curl) or add a "Full URL" custom job.</p>
                <div class="table-responsive mb-3">
                    <table class="table table-sm small align-middle mb-0">
                        <thead><tr><th>Job</th><th>Command</th><th>URL</th></tr></thead>
                        <tbody>
                            <tr v-for="j in cron.jobs" :key="j.key">
                                <td>{{ j.label }}</td>
                                <td class="font-monospace">{{ j.command || '—' }}</td>
                                <td class="font-monospace text-break">{{ j.url ? (j.type === 'url' ? j.url : cron.baseUrl + j.url) : '—' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <p class="small fw-semibold mb-1">5. Troubleshooting</p>
                <ul class="small mb-3">
                    <li>Run <code>php artisan schedule:list</code> and <code>php artisan schedule:run</code>; check <code>storage/logs/laravel.log</code>.</li>
                    <li>Nothing runs: is the job on, is the mode's cron switch on, did you save, and is the full <code>php</code> path correct in the cron line?</li>
                    <li>URL cron returns 401: the access key does not match the one saved on this tab (or in <code>.env</code>).</li>
                    <li>Settings do not save: run <code>php artisan migrate --force</code>.</li>
                </ul>

                <div class="d-flex justify-content-end"><button type="button" class="btn btn-outline-secondary btn-sm" @click="showGuide = false">Close</button></div>
            </div>
        </div>
    </div>

    <!-- Add cron job popup -->
    <div v-if="showAdd" class="cron-modal-backdrop">
        <div class="card cron-modal" role="dialog" aria-modal="true">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h5 class="mb-0"><i class="bi bi-plus-circle me-1"></i> Add cron job</h5>
                    <button type="button" class="btn-close" aria-label="Close" @click="closeAdd"></button>
                </div>

                <div v-if="errors.length" class="alert alert-danger py-2 small">
                    <div v-for="(e, i) in errors" :key="i">{{ e }}</div>
                </div>

                <label class="form-label small fw-semibold mb-1">Job name <span class="text-muted fw-normal">(must be unique)</span></label>
                <input ref="nameInput" class="form-control form-control-sm mb-3" v-model="add.label" placeholder="e.g. Night stock refresh" maxlength="80" @keydown.enter="addJob" />

                <label class="form-label small fw-semibold mb-1">Group <span class="text-muted fw-normal">(pick an existing group or add a new one)</span></label>
                <div v-if="!newGroup" class="mb-3">
                    <select class="form-select form-select-sm" :value="add.group" @change="onGroupPick">
                        <option v-for="g in groupOptions" :key="g" :value="g">{{ g }}</option>
                        <option :value="NEW_GROUP">+ New group…</option>
                    </select>
                </div>
                <div v-else class="input-group input-group-sm mb-3">
                    <input id="add-group-new" class="form-control" v-model="add.group" maxlength="40" placeholder="New group name, e.g. Marketplace" />
                    <button type="button" class="btn btn-outline-secondary" @click="backToGroupList"><i class="bi bi-list-ul"></i> Pick existing</button>
                </div>
                <datalist id="cron-groups">
                    <option v-for="g in cron.groups" :key="g" :value="g" />
                </datalist>

                <label class="form-label small fw-semibold mb-1">Runs</label>
                <select class="form-select form-select-sm mb-3" v-model="add.type">
                    <option value="command">A sync command</option>
                    <option value="url">A full URL</option>
                </select>

                <template v-if="add.type === 'command'">
                    <label class="form-label small fw-semibold mb-1">Command</label>
                    <select class="form-select form-select-sm mb-3" v-model="add.command">
                        <option v-for="(name, cmd) in cron.commands" :key="cmd" :value="cmd">{{ name }} — {{ cmd }}</option>
                    </select>
                </template>
                <template v-else>
                    <label class="form-label small fw-semibold mb-1">URL</label>
                    <input class="form-control form-control-sm font-monospace mb-2" v-model="add.url" placeholder="https://your-domain.com/path/to/job" @keydown.enter="addJob" />
                    <div class="form-check small mb-3">
                        <input id="add-sk" class="form-check-input" type="checkbox" v-model="add.send_key" />
                        <label class="form-check-label" for="add-sk">Send the cron access key (<code>X-ACCESS-Key</code> header)</label>
                    </div>
                </template>

                <label class="form-label small fw-semibold mb-1">Schedule</label>
                <div class="d-flex gap-2 flex-wrap mb-1">
                    <select class="form-select form-select-sm" style="width:170px" v-model="add.mode">
                        <option v-for="s in cron.secondsOptions" :key="'s' + s" :value="'s' + s">Every {{ s }} sec</option>
                        <option v-for="m in cron.intervals" :key="m" :value="m">{{ label(m) }}</option>
                        <option value="custom">Custom interval…</option>
                        <option value="expr">Cron expression…</option>
                    </select>
                    <template v-if="add.mode === 'custom'">
                        <input type="number" min="1" class="form-control form-control-sm" style="width:90px" v-model="add.customValue" />
                        <select class="form-select form-select-sm" style="width:100px" v-model="add.customUnit">
                            <option value="m">min</option>
                            <option value="h">hours</option>
                        </select>
                    </template>
                    <input v-else-if="add.mode === 'expr'" class="form-control form-control-sm font-monospace" style="width:200px" placeholder="*/20 8-18 * * 1-5" v-model="add.expr" />
                </div>
                <div class="small text-muted mb-3">
                    Custom: 1–59 minutes or whole hours up to 24. Expression: minute hour day month weekday.
                </div>

                <div class="small text-muted mb-2">
                    <i class="bi bi-toggle-off"></i> New jobs start <strong>switched off</strong>. Turn one on from the list; that asks for your master password.
                </div>
                <div class="small text-muted mb-3">
                    A URL job is called (GET) by the scheduler — only add URLs you trust.
                </div>

                <div class="d-flex justify-content-end gap-2">
                    <button type="button" class="btn btn-outline-secondary btn-sm" @click="closeAdd">Cancel</button>
                    <button type="button" class="btn btn-primary btn-sm" :disabled="!canAdd" @click="addJob">Add job</button>
                </div>
            </div>
        </div>
    </div>
</template>

<style scoped>
.cron-modal-backdrop { position: fixed; inset: 0; z-index: 1055; background: rgba(0, 0, 0, .55); display: flex; align-items: flex-start; justify-content: center; padding: 8vh 16px 16px; overflow-y: auto; }
.cron-modal { width: 100%; max-width: 560px; border-radius: 14px; }
.cron-page { display: flex; flex-direction: column; gap: 14px; padding-bottom: 70px; }
.cron-header { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; flex-wrap: wrap; }
.cron-status { display: flex; flex-wrap: wrap; gap: 8px; }
.cron-pill { display: inline-flex; align-items: center; gap: 6px; padding: 5px 12px; border-radius: 999px; font-size: .78rem; border: 1px solid transparent; }
.cron-pill span { opacity: .8; }
.cron-pill.warn { background: #fef3c7; color: #92400e; border-color: #fde68a; cursor: pointer; }
.cron-pill.info { background: #e0f2fe; color: #075985; border-color: #bae6fd; }
.cron-section { background: var(--card-bg, #fff); border: 1px solid var(--card-border, rgba(128,128,128,.25)); border-radius: 14px; box-shadow: 0 1px 3px rgba(15, 23, 42, .06); overflow: hidden; }
.cron-section-head { display: flex; justify-content: space-between; align-items: center; width: 100%; padding: 12px 16px; background: transparent; border: 0; color: inherit; text-align: left; }
.cron-section-head:hover { background: rgba(128, 128, 128, .06); }
.cron-section-body { padding: 4px 16px 16px; }
.cron-toolbar { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; padding: 12px 16px; border-bottom: 1px solid var(--card-border, rgba(128,128,128,.25)); }
.cron-toolbar-title { margin-right: auto; }
.cron-search-wrap { width: 280px; max-width: 100%; }
.cron-search-icon { position: absolute; left: 12px; top: 50%; transform: translateY(-50%); font-size: .8rem; opacity: .55; pointer-events: none; }
.cron-job-name { font-weight: 600; }
.cron-off .cron-job-name, .cron-off td:nth-child(3) { opacity: .6; }
.cron-setup { display: flex; flex-direction: column; gap: 14px; padding: 12px 16px 16px; }
.cron-field { border: 1px solid var(--card-border, rgba(128, 128, 128, .25)); border-radius: 12px; padding: 12px 14px; background: rgba(128, 128, 128, .04); }
.cron-cap { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; font-size: .85rem; margin-bottom: 8px; }
.cron-cap > i { font-size: 1rem; opacity: .7; }
.cron-cap > b { font-weight: 700; }
.cron-cap > span:not(.cron-keybadge) { font-size: .76rem; font-weight: 400; opacity: .65; }
.cron-keybadge { margin-left: auto; display: inline-flex; align-items: center; gap: 5px; padding: 2px 10px; border-radius: 999px; font-size: .72rem; font-weight: 600; }
.cron-keybadge.ok { background: rgba(22, 163, 74, .12); color: #15803d; }
.cron-keybadge.env { background: #e0f2fe; color: #075985; }
.cron-keybadge.none { background: rgba(128, 128, 128, .15); color: inherit; }
.cron-keybadge.bad { background: rgba(220, 38, 38, .12); color: #b91c1c; }
.cron-sel > td { background: rgba(var(--accent-rgb, 5,150,105), .08); }
.cron-bulkbar { bottom: 70px; }
.cron-table .cron-row:hover > td { background: rgba(128, 128, 128, .07); }
.cron-table .cron-row:hover > td:first-child { border-top-left-radius: 10px; border-bottom-left-radius: 10px; }
.cron-table .cron-row:hover > td:last-child { border-top-right-radius: 10px; border-bottom-right-radius: 10px; }
.cron-chip { display: inline-flex; white-space: nowrap; align-items: center; padding: 3px 10px; border-radius: 999px; font-size: .78rem; font-weight: 500; }
.cron-chip.ok { background: rgba(22, 163, 74, .12); color: #15803d; }
.cron-chip.fail { background: rgba(220, 38, 38, .12); color: #b91c1c; }
.cron-chip.skip { background: rgba(245, 158, 11, .18); color: #b45309; }
.cron-note { margin-top: 2px; font-size: .72rem; color: var(--bs-secondary-color, #6c757d); max-width: 230px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.cron-note.skip { color: #b45309; }
.cron-savebar { position: sticky; bottom: 12px; z-index: 20; display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; padding: 10px 16px; border-radius: 14px; background: var(--card-bg, #fff); border: 1px solid rgba(var(--accent-rgb, 5,150,105), .5); box-shadow: 0 6px 24px rgba(15, 23, 42, .18); font-size: .88rem; }
.cron-dot { display: inline-block; width: 8px; height: 8px; border-radius: 50%; margin-right: 6px; background: currentColor; }
.cron-spin { display: inline-block; animation: cron-rot 1s linear infinite; }
@keyframes cron-rot { to { transform: rotate(360deg); } }
.cron-row { cursor: pointer; }
.cron-detail { max-width: 640px; }
.cron-stats { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
.cron-stats > div { border: 1px solid rgba(128, 128, 128, .25); border-radius: 10px; padding: 10px 12px; display: flex; flex-direction: column; }
.cron-stats span { font-size: .72rem; text-transform: uppercase; letter-spacing: .04em; opacity: .65; }
.cron-dl { display: grid; grid-template-columns: 110px 1fr; gap: 6px 12px; font-size: .85rem; margin-bottom: 1rem; }
.cron-dl dt { opacity: .65; font-weight: 600; }
.cron-dl dd { margin: 0; }
.cron-confirm { max-width: 440px; margin-top: 12vh; }
.cron-confirm-icon { width: 42px; height: 42px; border-radius: 12px; background: rgba(220, 53, 69, .12); color: #dc3545; display: flex; align-items: center; justify-content: center; font-size: 1.2rem; flex-shrink: 0; }
.cron-confirm-icon.on { background: rgba(22, 163, 74, .12); color: #16a34a; }
.cron-guide { max-width: 860px; }
.cron-guide .card-body { max-height: 80vh; overflow-y: auto; }
.cron-table { --bs-table-bg: transparent; --bs-table-hover-bg: transparent; border-collapse: separate; border-spacing: 0; }
.cron-table thead th { padding: 8px 12px; font-size: .68rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--bs-secondary-color, #64748b); background: transparent; border-bottom: 1px solid rgba(128, 128, 128, .2); }
.cron-table tbody td { padding: 7px 12px; border-bottom: 1px solid rgba(128, 128, 128, .12); background: transparent; vertical-align: middle; }
.cron-table tbody tr:last-child td { border-bottom: 0; }
.cron-table .cron-job-name { display: block; font-size: .93rem; line-height: 1.25; }
.cron-table .font-monospace.small { font-size: .74rem; opacity: .75; margin-top: 2px; }
.cron-table .form-select-sm { border-radius: 8px; }
.cron-table .form-switch .form-check-input { width: 2.2em; height: 1.2em; cursor: pointer; }
.cron-off .cron-job-name, .cron-off td:nth-child(3) { opacity: .55; }
.cron-group-head { display: flex; align-items: center; gap: 10px; width: 100%; padding: 5px 12px; margin-bottom: 4px; background: color-mix(in srgb, var(--gc, #64748b) 9%, transparent); border: 0; border-radius: 10px; color: inherit; text-align: left; transition: background .15s, border-color .15s; }
.cron-group-head:hover { background: color-mix(in srgb, var(--gc, #64748b) 16%, transparent); }
.cron-group-ico { display: inline-flex; align-items: center; justify-content: center; width: 24px; height: 24px; border-radius: 7px; background: var(--gc, #64748b); color: #fff; font-size: .8rem; flex: 0 0 auto; }
.cron-group-name { font-weight: 800; font-size: .84rem; letter-spacing: .02em; text-transform: uppercase; }
.cron-group-chips { display: inline-flex; flex-wrap: wrap; gap: 6px; margin-left: auto; }
.cron-gchip { padding: 1px 9px; border-radius: 999px; font-size: .7rem; font-weight: 700; background: color-mix(in srgb, var(--gc, #64748b) 16%, transparent); color: var(--text-main, inherit); }
.cron-gchip.on { background: var(--gc, #16a34a); color: #fff; }
.cron-gchip.cus { background: rgba(219, 39, 119, .14); color: #be185d; }
.cron-gchip.off { background: rgba(100, 116, 139, .14); color: var(--bs-secondary-color, #64748b); }
.cron-group-chev { font-size: .9rem; opacity: .6; flex: 0 0 auto; }
.cron-table tbody td { padding-top: 6px; padding-bottom: 6px; }
.cron-off .cron-job-name, .cron-off td:nth-child(3) { opacity: .75; }
@media (max-width: 767.98px) {
    /* phones: group bar = icon + name on the left, one short count chip + chevron on the right */
    .cron-group-head { padding: 8px 10px; gap: 8px; margin-bottom: 6px; }
    .cron-group-ico { width: 28px; height: 28px; font-size: .9rem; }
    .cron-group-name { font-size: .82rem; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .cron-group-chips { flex-wrap: nowrap; flex: 0 0 auto; gap: 4px; }
    .cron-gchip.off, .cron-gchip.cus { display: none; }
    .cron-gchip { font-size: .68rem; padding: 1px 8px; white-space: nowrap; }
}
.cron-copy-txt { display: none; }
@media (max-width: 767.98px) {
    /* phones: the crontab line and the access key get a full-width field, buttons sit in their own row */
    .cron-setup { padding: 10px 12px 14px; gap: 10px; }
    .cron-field { padding: 10px 12px; }
    .cron-cap { gap: 4px 8px; }
    .cron-cap > span:not(.cron-keybadge) { flex-basis: 100%; }
    .cron-keybadge { margin-left: 0; }
    .cron-ig { flex-wrap: wrap; gap: 6px; }
    .cron-ig > .form-control { flex: 1 1 100%; width: 100%; border-radius: 8px !important; font-size: .78rem; }
    .cron-ig > .btn { flex: 1 1 auto; border-radius: 8px !important; height: 36px; margin-left: 0 !important; }
    .cron-ig-key > .btn:not(.btn-primary):not(:has(.bi-magic)) { flex: 0 0 48px; }
    .cron-ig:not(.cron-ig-key) > .btn { flex: 1 1 100%; width: 100%; white-space: nowrap; display: inline-flex; align-items: center; justify-content: center; background: rgba(var(--accent-rgb, 5, 150, 105), .1); border-color: rgba(var(--accent-rgb, 5, 150, 105), .45); color: rgb(var(--accent-rgb, 5, 150, 105)); font-weight: 700; }
    .cron-ig .cron-copy-txt { display: inline; margin-left: 6px; }
    .cron-ig-key > .btn-primary { flex: 1 1 40%; }
    .cron-ig-key > .btn:has(.bi-magic) { flex: 1 1 40%; }
}
.cron-search { border-radius: 999px; padding-left: 32px; padding-right: 32px; }
.cron-search-clear { position: absolute; right: 10px; top: 50%; transform: translateY(-50%); font-size: .6rem; }

/* ---- Phones: each job = slim 3-line card (name + switch / schedule / last run + actions), no cell labels ---- */
@media (max-width: 767.98px) {
    .page-content table.cron-table:has(> thead):not(.table-keep):not(.modal *) > tbody > tr.cron-row { display: grid !important; grid-template-columns: auto 1fr auto; align-items: center; gap: 8px 10px; padding: 10px 12px !important; margin: 0 0 10px !important; border: 1px solid var(--card-border, rgba(128,128,128,.25)) !important; border-radius: 12px !important; box-shadow: 0 1px 2px rgba(15, 23, 42, .05) !important; background: var(--card-bg, #fff); }
    .page-content table.cron-table:has(> thead):not(.table-keep):not(.modal *) > tbody > tr.cron-row > td { display: block !important; padding: 0 !important; border: 0 !important; text-align: left !important; min-width: 0 !important; background: transparent !important; }
    .page-content table.cron-table:has(> thead):not(.table-keep):not(.modal *) > tbody > tr.cron-row > td::before { display: none !important; }
    .page-content table.cron-table:has(> thead):not(.table-keep):not(.modal *) > tbody > tr.cron-row > td.cj-sel { grid-area: 1 / 1; }
    .page-content table.cron-table:has(> thead):not(.table-keep):not(.modal *) > tbody > tr.cron-row > td.cj-job { grid-area: 1 / 2; overflow-wrap: anywhere; }
    .page-content table.cron-table:has(> thead):not(.table-keep):not(.modal *) > tbody > tr.cron-row > td.cj-on { grid-area: 1 / 3; }
    .page-content table.cron-table:has(> thead):not(.table-keep):not(.modal *) > tbody > tr.cron-row > td.cj-sched { grid-area: 2 / 1 / 2 / 3; }
    .page-content table.cron-table:has(> thead):not(.table-keep):not(.modal *) > tbody > tr.cron-row > td.cj-sched .form-select, .page-content table.cron-table:has(> thead):not(.table-keep):not(.modal *) > tbody > tr.cron-row > td.cj-sched .form-control { width: 100% !important; flex: 1 1 100%; }
    .page-content table.cron-table:has(> thead):not(.table-keep):not(.modal *) > tbody > tr.cron-row > td.cj-sched .d-flex { gap: 6px !important; }
    .page-content table.cron-table:has(> thead):not(.table-keep):not(.modal *) > tbody > tr.cron-row > td.cj-last { grid-area: 3 / 1 / 3 / 4; padding-top: 2px !important; border-top: 1px dashed var(--card-border, rgba(128,128,128,.2)) !important; }
    .page-content table.cron-table:has(> thead):not(.table-keep):not(.modal *) > tbody > tr.cron-row > td.cj-act { grid-area: 2 / 3; text-align: right !important; white-space: nowrap; }
    .page-content table.cron-table:has(> thead):not(.table-keep):not(.modal *) > tbody > tr.cron-row > td.cj-act:empty { display: none !important; }
    .cron-off .cron-job-name, .cron-off td.cj-job { opacity: .85; }
    .cron-table .cj-sched .form-select-sm { height: 36px; font-size: .9rem; }
    .cron-table .cj-act .btn { width: 36px; height: 36px; padding: 0; display: inline-flex; align-items: center; justify-content: center; border-radius: 50%; }
    .cron-table .cron-job-name { font-size: .95rem; }
    .cron-note { max-width: 100%; }
    .cron-search-wrap { width: 100%; flex: 1 1 100%; }
    .cron-toolbar { gap: 6px; padding: 10px 12px; }
}
</style>
