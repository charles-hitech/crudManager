<script setup>
import SmartLink from '@/Components/SmartLink.vue';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { useRealtime } from '@/composables/useRealtime';

const props = defineProps({ jobs: Array, errorsOnly: Boolean, alertAfter: Number, canWrite: Boolean });

// Live over Reverb (company channel); every 5 seconds only as the fallback (keeps filters, search, expanded rows and scroll).
let timer = null;
let busy = false;
function reloadJobs() {
    if (document.hidden || busy) return;
    busy = true;
    router.reload({ only: ['jobs', 'cronErrors'], preserveScroll: true, preserveState: true, onFinish: () => (busy = false) });
}
const page = usePage();
const { connected } = useRealtime(
    computed(() => page.props.realtime?.channel), '.CronStatusChanged', reloadJobs,
    { enabled: computed(() => !!page.props.realtime?.enabled), debounce: 300 },
);
function onKey(e) { if (e.key === 'Escape') detail.value = null; }
onMounted(() => {
    timer = setInterval(() => { if (!connected.value) reloadJobs(); }, 5000);
    document.addEventListener('keydown', onKey);
});
onBeforeUnmount(() => { clearInterval(timer); document.removeEventListener('keydown', onKey); });

const onlyErrors = ref(props.errorsOnly);
const group = ref(null); // selected parent (null = parent list)
const search = ref('');
const detail = ref(null);
const sortKey = ref('label');
const sortDir = ref(1);

function sortBy(k) {
    if (sortKey.value === k) sortDir.value *= -1;
    else { sortKey.value = k; sortDir.value = 1; }
}
function icon(k) {
    return sortKey.value !== k ? 'bi-chevron-expand' : sortDir.value === 1 ? 'bi-chevron-up' : 'bi-chevron-down';
}
function jobStatus(j) {
    if (j.error_count > 0) return { text: `Error (${j.error_count})`, cls: 'wf-danger' };
    if (!j.last) return { text: 'Never run', cls: 'wf-muted' };
    return { text: 'Completed', cls: 'wf-success' };
}

// ---- Parents: one row per group (Erply pull, Shopify push, Custom, ...) ----
const parents = computed(() => {
    const map = new Map();
    for (const j of props.jobs) {
        if (!map.has(j.group)) map.set(j.group, []);
        map.get(j.group).push(j);
    }
    return [...map.entries()].map(([name, children]) => {
        const failing = children.filter((c) => c.error_count > 0).length;
        const pending = children.filter((c) => c.enabled && !c.last).length;
        const lastUpdated = children.map((c) => c.last).filter(Boolean).sort((a, b) => (a.at_raw < b.at_raw ? 1 : -1))[0] ?? null;
        const lastError = children.map((c) => c.last_error).filter(Boolean).sort((a, b) => (a.at_raw < b.at_raw ? 1 : -1))[0] ?? null;
        let status = { text: 'Completed', cls: 'wf-success' };
        if (failing) status = { text: `Error (${failing})`, cls: 'wf-danger' };
        else if (pending) status = { text: `Pending (${pending})`, cls: 'wf-warning' };
        return { name, children, failing, pending, status, lastUpdated, lastError };
    });
});
const parentRows = computed(() => parents.value
    .filter((p) => (!onlyErrors.value || p.failing) && (!search.value || p.name.toLowerCase().includes(search.value.toLowerCase())
        || p.children.some((c) => c.label.toLowerCase().includes(search.value.toLowerCase()))))
    .sort((a, b) => a.name.localeCompare(b.name)));

// ---- Sub functions of the selected parent ----
const current = computed(() => parents.value.find((p) => p.name === group.value) ?? null);
const childRows = computed(() => {
    if (!current.value) return [];
    const q = search.value.trim().toLowerCase();
    const k = sortKey.value;
    const val = (j) => {
        if (k === 'status') return jobStatus(j).text;
        if (k === 'last_run') return j.last?.at_raw ?? '';
        if (k === 'last_error') return j.last_error?.at_raw ?? '';
        if (k === 'schedule') return j.schedule_text;
        return j.label.toLowerCase();
    };
    return current.value.children
        .filter((j) => (!onlyErrors.value || j.error_count > 0) && (!q || j.label.toLowerCase().includes(q) || (j.command ?? '').toLowerCase().includes(q)))
        .sort((a, b) => (val(a) > val(b) ? 1 : val(a) < val(b) ? -1 : 0) * sortDir.value);
});

const errorJobs = computed(() => props.jobs.filter((j) => j.error_count > 0).length);
const stats = computed(() => [
    { key: 'workflows', label: 'Workflows', value: parents.value.length, icon: 'bi-diagram-3' },
    { key: 'functions', label: 'Functions', value: props.jobs.length, icon: 'bi-braces' },
    { key: 'errors', label: 'With errors', value: errorJobs.value, icon: 'bi-exclamation-triangle', danger: errorJobs.value > 0, click: true },
    { key: 'pending', label: 'Pending first run', value: props.jobs.filter((j) => j.enabled && !j.last).length, icon: 'bi-hourglass-split' },
]);

// Collapsible parent rows: expanded groups show their sub functions inline.
const expanded = ref(new Set());
function toggle(p) {
    const s = new Set(expanded.value);
    s.has(p.name) ? s.delete(p.name) : s.add(p.name);
    expanded.value = s;
}
const allOpen = computed(() => parentRows.value.length > 0 && parentRows.value.every((p) => expanded.value.has(p.name)));
function toggleAll() {
    expanded.value = allOpen.value ? new Set() : new Set(parentRows.value.map((p) => p.name));
}
function visibleChildren(p) {
    const q = search.value.trim().toLowerCase();
    return p.children.filter((j) => (!onlyErrors.value || j.error_count > 0) && (!q || j.label.toLowerCase().includes(q) || (j.command ?? '').toLowerCase().includes(q)));
}
const filtered = computed(() => search.value.trim() !== '' || onlyErrors.value);
function resetFilters() { search.value = ''; onlyErrors.value = false; }
function open(p) { group.value = p.name; search.value = ''; }
function back() { group.value = null; search.value = ''; }
function reset(j) {
    router.post(`/workflow/${j.key}/reset`, {}, { preserveScroll: true, onSuccess: () => (detail.value = null) });
}
</script>

<template>
    <div class="container-fluid py-3 wf-page">
        <div class="wf-top">
            <div>
                <h4 class="mb-0">
                    <i class="bi bi-diagram-3 me-2"></i>
                    <a v-if="current" href="#" class="text-decoration-none" @click.prevent="back">Workflow</a><template v-else>Workflow</template>
                    <template v-if="current"> <i class="bi bi-chevron-right small"></i> {{ current.name }}</template>
                </h4>
                <div class="small text-muted mt-1">{{ current ? 'Every function in this workflow, with its last run and result.' : 'Groups of scheduled jobs. Click a row to see its functions.' }}</div>
            </div>
            <div class="wf-toolbar">
                <input v-model="search" type="search" class="form-control form-control-sm wf-search" :placeholder="current ? 'Search sub functions…' : 'Search workflow or function…'" @keydown.esc="search = ''" />
                <div class="form-check form-switch mb-0">
                    <input id="onlyErrors" v-model="onlyErrors" class="form-check-input" type="checkbox" role="switch" />
                    <label class="form-check-label small" for="onlyErrors">Errors only</label>
                </div>
                <button v-if="filtered" type="button" class="btn btn-sm btn-outline-danger" title="Clear search and filters" @click="resetFilters"><i class="bi bi-x-circle"></i> Reset</button>
                <button v-if="current" type="button" class="btn btn-sm btn-outline-secondary" @click="back"><i class="bi bi-arrow-left"></i> Back</button>
                <SmartLink href="/settings/cron" class="btn btn-sm btn-outline-secondary"><i class="bi bi-clock-history"></i> Edit schedules</SmartLink>
            </div>
        </div>

        <!-- Summary strip -->
        <div v-if="!current" class="row g-3 mb-3">
            <div v-for="s in stats" :key="s.key" class="col-6 col-lg-3">
                <div class="wf-stat" :class="{ 'wf-stat-danger': s.danger, 'wf-stat-click': s.click }" :role="s.click ? 'button' : null" @click="s.click && (onlyErrors = !onlyErrors)">
                    <span class="wf-stat-ico"><i class="bi" :class="s.icon"></i></span>
                    <div>
                        <div class="wf-stat-val">{{ s.value }}</div>
                        <div class="wf-stat-label">{{ s.label }}</div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Parent list -->
        <div v-if="!current" class="card wf-card">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 wf-table">
                    <thead>
                        <tr>
                            <th style="width: 44px">
                                <button type="button" class="btn btn-sm btn-link p-0 text-decoration-none" :title="allOpen ? 'Collapse all' : 'Expand all'" @click="toggleAll">
                                    <i :class="['bi', allOpen ? 'bi-chevron-bar-contract' : 'bi-chevron-bar-expand']"></i>
                                </button>
                            </th>
                            <th>Name</th><th>Status</th><th>Last updated</th><th>Last error</th><th>Functions</th><th class="text-end">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <template v-for="p in parentRows" :key="p.name">
                            <tr :class="{ 'wf-open': expanded.has(p.name) }" role="button" @click="toggle(p)">
                                <td class="text-muted"><i :class="['bi', expanded.has(p.name) ? 'bi-chevron-down' : 'bi-chevron-right']"></i></td>
                                <td class="fw-semibold">{{ p.name }}</td>
                                <td><span class="wf-pill" :class="p.status.cls"><i class="wf-dot"></i>{{ p.status.text }}</span></td>
                                <td><template v-if="p.lastUpdated">{{ p.lastUpdated.at }}<small class="d-block text-muted">{{ p.lastUpdated.ago }}</small></template><span v-else class="text-muted">—</span></td>
                                <td><template v-if="p.lastError"><span class="text-danger">{{ p.lastError.at }}</span><small class="d-block text-muted">{{ p.lastError.ago }}</small></template><span v-else class="text-muted">—</span></td>
                                <td><span class="wf-chip">{{ p.children.length }}</span></td>
                                <td class="text-end"><button type="button" class="btn btn-sm btn-outline-primary" @click.stop="open(p)"><i class="bi bi-box-arrow-in-right"></i> View details</button></td>
                            </tr>
                            <tr v-if="expanded.has(p.name)">
                                <td colspan="7" class="p-0 wf-children-wrap">
                                    <table class="table table-sm table-hover align-middle mb-0 wf-children">
                                        <thead>
                                            <tr><th style="width: 44px"></th><th>Function</th><th>Status</th><th>Last run</th><th>Last error</th><th>Schedule</th><th class="text-end">Action</th></tr>
                                        </thead>
                                        <tbody>
                                            <tr v-for="j in visibleChildren(p)" :key="j.key">
                                                <td></td>
                                                <td class="fw-medium">{{ j.label }}</td>
                                                <td><span class="wf-pill" :class="jobStatus(j).cls"><i class="wf-dot"></i>{{ jobStatus(j).text }}</span></td>
                                                <td><template v-if="j.last">{{ j.last.at }} <small class="text-muted">{{ j.last.ago }}</small></template><span v-else class="text-muted">—</span></td>
                                                <td><template v-if="j.last_error"><span class="text-danger">{{ j.last_error.at }}</span> <small class="text-muted">{{ j.last_error.ago }}</small></template><span v-else class="text-muted">—</span></td>
                                                <td>{{ j.schedule_text }}<small v-if="!j.enabled" class="text-muted"> · Disabled</small></td>
                                                <td class="text-end"><button type="button" class="btn btn-sm btn-outline-secondary" @click="detail = j">Details</button></td>
                                            </tr>
                                            <tr v-if="!visibleChildren(p).length"><td colspan="7" class="text-center text-muted py-3">No matching functions.</td></tr>
                                        </tbody>
                                    </table>
                                </td>
                            </tr>
                        </template>
                        <tr v-if="!parentRows.length">
                            <td colspan="7" class="text-center text-muted py-5">
                                <i class="bi fs-3 d-block mb-1" :class="onlyErrors ? 'bi-check-circle text-success' : 'bi-search'"></i>
                                {{ onlyErrors ? 'No workflows with errors.' : 'Nothing found.' }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Sub functions of one parent -->
        <div v-else class="card wf-card">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 wf-table">
                    <thead>
                        <tr>
                            <th v-for="c in [['label', 'Name'], ['status', 'Status'], ['last_run', 'Last run'], ['last_error', 'Last error'], ['schedule', 'Schedule']]" :key="c[0]" role="button" @click="sortBy(c[0])">
                                {{ c[1] }} <i :class="['bi', icon(c[0]), 'small']"></i>
                            </th>
                            <th class="text-end">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="j in childRows" :key="j.key">
                            <td class="fw-medium">{{ j.label }}</td>
                            <td><span class="wf-pill" :class="jobStatus(j).cls"><i class="wf-dot"></i>{{ jobStatus(j).text }}</span></td>
                            <td><template v-if="j.last">{{ j.last.at }}<small class="d-block text-muted">{{ j.last.ago }}</small></template><span v-else class="text-muted">—</span></td>
                            <td><template v-if="j.last_error"><span class="text-danger">{{ j.last_error.at }}</span><small class="d-block text-muted">{{ j.last_error.ago }}</small></template><span v-else class="text-muted">—</span></td>
                            <td>{{ j.schedule_text }}<small v-if="!j.enabled" class="d-block text-muted">Disabled</small></td>
                            <td class="text-end"><button type="button" class="btn btn-sm btn-outline-primary" @click="detail = j"><i class="bi bi-eye"></i> View details</button></td>
                        </tr>
                        <tr v-if="!childRows.length">
                            <td colspan="6" class="text-center text-muted py-5"><i class="bi bi-search fs-3 d-block mb-1"></i>No matching functions.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <div v-if="detail" class="modal d-block" tabindex="-1" style="background: rgba(0,0,0,.5)" @click.self="detail = null">
            <div class="modal-dialog modal-lg modal-dialog-scrollable">
                <div class="modal-content">
                    <div class="modal-header">
                        <div>
                            <h5 class="modal-title mb-1">{{ detail.label }}</h5>
                            <small class="text-muted">{{ detail.group }}</small>
                        </div>
                        <span class="wf-pill ms-3" :class="jobStatus(detail).cls"><i class="wf-dot"></i>{{ jobStatus(detail).text }}</span>
                        <button type="button" class="btn-close ms-auto" aria-label="Close" @click="detail = null"></button>
                    </div>
                    <div class="modal-body">
                        <div class="row g-3 mb-3">
                            <div class="col-sm-4"><div class="wf-box"><div class="wf-box-label">Schedule</div><div class="fw-semibold">{{ detail.schedule_text }}</div><small v-if="!detail.enabled" class="text-muted">Disabled</small></div></div>
                            <div class="col-sm-4"><div class="wf-box"><div class="wf-box-label">Last run</div><template v-if="detail.last"><div class="fw-semibold">{{ detail.last.at }}</div><small class="text-muted">{{ detail.last.ago }} · {{ detail.last.seconds }}s · {{ detail.last.via }}</small></template><div v-else class="text-muted">Never run</div></div></div>
                            <div class="col-sm-4"><div class="wf-box" :class="{ 'wf-box-danger': detail.error_count }"><div class="wf-box-label">Error count</div><div :class="['fs-4', 'fw-bold', detail.error_count ? 'text-danger' : 'text-success']">{{ detail.error_count }}</div><small class="text-muted">Developers are emailed after {{ alertAfter }}</small></div></div>
                        </div>
                        <div class="wf-box-label mb-1">Last error</div>
                        <div v-if="detail.last_error" class="wf-error">
                            <div class="small mb-1"><i class="bi bi-exclamation-triangle me-1"></i>{{ detail.last_error.at }} ({{ detail.last_error.ago }})</div>
                            <pre class="mb-0">{{ detail.last_error.message }}</pre>
                        </div>
                        <div v-else class="alert alert-success mb-0"><i class="bi bi-check-circle me-1"></i>No errors recorded.</div>
                    </div>
                    <div class="modal-footer">
                        <button v-if="canWrite && detail.error_count" type="button" class="btn btn-outline-danger" @click="reset(detail)">Clear error count</button>
                        <button type="button" class="btn btn-secondary" @click="detail = null">Close</button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>

<style scoped>
.wf-top { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 0.75rem; margin-bottom: 1rem; }
.wf-toolbar { display: flex; align-items: center; gap: 0.75rem; flex-wrap: wrap; }
.wf-search { width: 280px; font-size: 0.9rem; font-weight: 500; color: var(--bs-body-color, #212529); }
.wf-search::placeholder { color: var(--bs-secondary-color, #6c757d); font-weight: 400; opacity: 1; }

/* Summary tiles */
.wf-stat { display: flex; align-items: center; gap: 12px; padding: 12px 14px; border: 1px solid var(--bs-border-color-translucent, #e9ecef); border-radius: 14px; background: var(--bs-body-bg, #fff); box-shadow: 0 1px 2px rgba(16, 24, 40, 0.04); height: 100%; }
.wf-stat-click { cursor: pointer; }
.wf-stat-ico { width: 34px; height: 34px; border-radius: 9px; display: inline-flex; align-items: center; justify-content: center; background: rgba(13, 148, 108, 0.12); color: #0d946c; flex: 0 0 auto; }
.wf-stat-danger .wf-stat-ico { background: rgba(220, 53, 69, 0.12); color: #dc3545; }
.wf-stat-danger .wf-stat-val { color: #dc3545; }
.wf-stat-val { font-size: 1.5rem; font-weight: 600; line-height: 1.1; }
.wf-stat-label { font-size: 0.72rem; font-weight: 600; letter-spacing: 0.05em; text-transform: uppercase; color: var(--bs-secondary-color, #6c757d); }

/* Tables */
.wf-card { border-radius: 14px; border-color: var(--bs-border-color-translucent, #e9ecef); box-shadow: 0 1px 2px rgba(16, 24, 40, 0.04); overflow: hidden; }
.wf-table thead th, .wf-children thead th { font-size: 0.7rem; font-weight: 700; letter-spacing: 0.06em; text-transform: uppercase; color: var(--bs-secondary-color, #6c757d); background: var(--bs-tertiary-bg, #f8f9fa); border-bottom: 0; white-space: nowrap; padding-top: 0.65rem; padding-bottom: 0.65rem; }
.wf-table tbody td { padding-top: 0.8rem; padding-bottom: 0.8rem; }
.wf-open > td { background: var(--bs-tertiary-bg, #f8f9fa); }
.wf-children-wrap { background: var(--bs-tertiary-bg, #f8f9fa); }
.wf-children { border-left: 3px solid #0d946c; --bs-table-bg: transparent; }
.wf-children tbody td { padding-top: 0.55rem; padding-bottom: 0.55rem; }

/* Status pills and count chip */
.wf-pill { display: inline-flex; align-items: center; gap: 6px; padding: 3px 10px; border-radius: 99px; font-size: 0.75rem; font-weight: 600; white-space: nowrap; }
.wf-dot { width: 7px; height: 7px; border-radius: 50%; background: currentColor; display: inline-block; }
.wf-success { background: rgba(13, 148, 108, 0.12); color: #0b7a59; }
.wf-danger { background: rgba(220, 53, 69, 0.12); color: #c1303f; }
.wf-warning { background: rgba(255, 193, 7, 0.2); color: #8a6500; }
.wf-muted { background: rgba(108, 117, 125, 0.12); color: #5c636a; }
.wf-chip { display: inline-block; min-width: 28px; text-align: center; padding: 1px 9px; border-radius: 99px; background: var(--bs-secondary-bg, #e9ecef); font-size: 0.8rem; font-weight: 600; }

/* Detail modal */
.wf-box { border: 1px solid var(--bs-border-color, #e9ecef); border-radius: 12px; padding: 12px 14px; height: 100%; }
.wf-box-danger { border-color: #dc3545; }
.wf-box-label { font-size: 0.68rem; font-weight: 700; letter-spacing: 0.08em; text-transform: uppercase; color: var(--bs-secondary-color, #6c757d); margin-bottom: 4px; }
.wf-error { border: 1px solid rgba(220, 53, 69, 0.3); border-left: 4px solid #dc3545; background: rgba(220, 53, 69, 0.06); border-radius: 8px; padding: 12px 14px; color: #c1303f; }
.wf-error pre { white-space: pre-wrap; font-size: 0.82rem; color: inherit; }

@media (max-width: 767.98px) {
    .wf-search { width: 100%; }
    .wf-toolbar { width: 100%; }
}
</style>
