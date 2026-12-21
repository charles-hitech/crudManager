<script setup>
import SmartLink from '@/Components/SmartLink.vue';
import { computed, onMounted, ref, watch } from 'vue';
import MonitorLayout from '../../Components/MonitorLayout.vue';
import MonitorPager from '../../Components/MonitorPager.vue';
import { bytes, num } from '../../Components/monitorFormat.js';
import { Link, router, usePage } from '@inertiajs/vue3';
import { useRealtime } from '@/composables/useRealtime';
import { pinHeaders, withMasterPin } from '@/composables/useConfirm.js';
import { useCompactCards } from '@/composables/useCompactCards.js';
import { useMonitorFeed } from '../../Components/useMonitorFeed.js';
import { useTablesLive } from '../../Components/useTablesLive.js';

const inertiaPage = usePage();
const props = defineProps({
    monitor: Object,
    autoRefresh: { type: Boolean, default: true },
    refreshSeconds: { type: Number, default: 10 },
    canMigrate: { type: Boolean, default: false },
    migrateState: { type: Object, default: () => ({ enabled: false, until: null }) },
});


// Reverb: each MonitorTick nudges a refetch of the process list (the list itself is too big for a socket message).
// The layout's timer tick only polls while no push is arriving.
const { flowing } = useMonitorFeed(() => pollProcs());
function tick() { if (!flowing()) pollProcs(); }
// Table sizes / row counts: reloaded by the socket the moment tables change (the layout timer skips this tab while connected).
// Lock changes (Migrations & schema) arrive over the socket: refresh only the badge data.
useRealtime(computed(() => inertiaPage.props.realtime?.monitorChannel), '.DbLocksChanged', () => router.reload({ only: ['migrateState'], preserveScroll: true, preserveState: true }), { debounce: 0 });
useTablesLive(() => { if (!document.hidden) router.reload({ only: ['monitor'], preserveScroll: true, preserveState: true }); });

// ---- running SQL processes (polled on every tick of this page) ----
const procs = ref(null);
const procError = ref(false);
const showSleeping = ref(true);
const procSearch = ref('');
const openProc = ref(null);
let procBusy = false;
async function pollProcs() {
    if (document.hidden || procBusy) return;
    procBusy = true;
    try {
        const res = await fetch('/settings/system-monitor/processes', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!res.ok) throw new Error(res.status);
        procs.value = await res.json();
        procError.value = false;
    } catch {
        procError.value = true;
    } finally {
        procBusy = false;
    }
}
onMounted(pollProcs);
const procRows = computed(() => {
    const q = procSearch.value.trim().toLowerCase();
    return (procs.value?.rows ?? []).filter((p) => (showSleeping.value || p.active)
        && (!q || [p.id, p.user, p.db, p.command, p.state, p.query].some((v) => String(v ?? '').toLowerCase().includes(q))));
});
const procFiltered = computed(() => procSearch.value.trim() !== '' || !showSleeping.value);
function resetProcFilters() { procSearch.value = ''; showSleeping.value = true; }
// ---- kill a process (system super admin + master PIN; the server re-checks everything and audit-logs it) ----
const killNote = ref(null); // { ok, text }
let killTimer = null;
const showKillNote = (ok, text) => { killNote.value = { ok, text }; clearTimeout(killTimer); killTimer = setTimeout(() => { killNote.value = null; }, 8000); };
const isDdl = (q) => /^\s*(alter|create|drop|truncate|rename|optimize|analyze|repair)\b/i.test(q ?? '');
async function killProc(p) {
    const query = p.active;
    const lines = [`Process ${p.id} · ${p.user} · ${p.command} · ${p.time}s`];
    lines.push(query ? 'This stops the running query. The connection stays open.' : 'This closes the sleeping connection. The application reconnects on its next request.');
    if (isDdl(p.query)) lines.push('A schema change is running: stopping it makes MySQL roll it back and the migration stays pending.');
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
    await withMasterPin({ title: query ? 'Stop this query?' : 'Close this connection?', message: lines.join('\n'), confirmText: query ? 'Stop query' : 'Close connection', tone: 'danger' }, async (pin) => {
        const res = await fetch('/settings/system-monitor/processes/kill', {
            method: 'POST', credentials: 'same-origin',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, ...pinHeaders(pin) },
            body: JSON.stringify({ pid: p.id }),
        });
        const body = await res.json().catch(() => ({}));
        if (body.errors?.master_password) return body.errors.master_password[0]; // wrong PIN: the dialog asks again
        showKillNote(res.ok, body.message ?? (res.ok ? 'Done.' : `Failed (${res.status}).`));
        pollProcs();
        return null;
    });
}
const timeClass = (s) => (s > 30 ? 'text-danger fw-semibold' : s > 5 ? 'text-warning fw-semibold' : '');

// ---- table sizes ----
const dbs = computed(() => props.monitor.databases ?? []);
const dbIndex = ref(0);
const db = computed(() => dbs.value[dbIndex.value] ?? null);
const tableSearch = ref('');
const sortKey = ref('total');
const sortDir = ref(-1);
const minSize = ref(0);
const typeFilter = ref('');
const perPage = ref(10);
const page = ref(1);
function sortBy(k) {
    page.value = 1;
    if (sortKey.value === k) sortDir.value *= -1;
    else { sortKey.value = k; sortDir.value = k === 'name' ? 1 : -1; }
}
const tableRows = computed(() => {
    const q = tableSearch.value.trim().toLowerCase();
    const k = sortKey.value;
    return (db.value?.tables ?? [])
        .filter((t) => (!q || t.name.toLowerCase().includes(q))
            && t.total >= minSize.value
            && (!typeFilter.value || t.rows === 0))
        .sort((a, b) => (a[k] > b[k] ? 1 : a[k] < b[k] ? -1 : 0) * sortDir.value);
});
const resetPage = () => { page.value = 1; };
const dbFiltered = computed(() => !!(tableSearch.value.trim() || minSize.value || typeFilter.value));
function resetDbFilters() {
    tableSearch.value = ''; minSize.value = 0; typeFilter.value = ''; perPage.value = 10; page.value = 1;
}
const totalPages = computed(() => Math.max(1, Math.ceil(tableRows.value.length / perPage.value)));
const { compact: phone } = useCompactCards(); // phones: "Load more" instead of numbered pages
const pagedRows = computed(() => (phone.value
    ? tableRows.value.slice(0, page.value * perPage.value)
    : tableRows.value.slice((page.value - 1) * perPage.value, page.value * perPage.value)));
const hasMore = computed(() => page.value * perPage.value < tableRows.value.length);
// A reload can shrink the list: never stay on a page that no longer exists.
watch(totalPages, (t) => { if (page.value > t) page.value = t; });
</script>

<template>
    <MonitorLayout active="database" subtitle="Live MySQL processes and the size of every database." :monitor="monitor" :auto-refresh="autoRefresh" :refresh-seconds="refreshSeconds" @tick="tick">
        <!-- Migrations and schema changes live on their own page (sensitive: system super admin only) -->
        <div v-if="canMigrate" class="card mon-card mb-3"><div class="card-body">
            <div class="d-flex flex-wrap gap-2 align-items-center">
                <strong><i class="bi bi-database-gear me-1"></i>Migrations &amp; schema</strong>
                <span v-if="migrateState.pending" class="badge text-bg-warning">{{ migrateState.pending }} pending</span>
                <span v-if="migrateState.locks?.migrations?.unlocked || migrateState.locks?.tools?.unlocked" class="badge text-bg-success"><i class="bi bi-unlock-fill me-1"></i>unlocked</span>
                <span class="small text-muted d-none d-md-inline">Run migrations and add columns / indexes. Opens a separate page; every step is audit-logged.</span>
                <Link href="/settings/database-manage" class="btn btn-sm btn-outline-danger ms-auto"><i class="bi bi-box-arrow-up-right me-1"></i>Open</Link>
            </div>
        </div></div>

        <!-- Running SQL processes (SHOW PROCESSLIST) -->
        <div class="card mon-card mb-3"><div class="card-body">
            <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
                <strong><i class="bi bi-activity me-1"></i>Running processes</strong>
                <template v-if="procs">
                    <span class="badge text-bg-secondary">{{ procs.total }} total</span>
                    <span class="badge text-bg-success">{{ procs.active }} active</span>
                    <span class="badge text-bg-light border">{{ procs.sleeping }} sleeping</span>
                    <span v-if="procs.limited" class="badge text-bg-warning" title="The MySQL user has no PROCESS privilege, so only its own connections are listed.">limited view</span>
                </template>
                <span v-if="procError" class="badge text-bg-warning">update failed</span>
                <span v-else-if="procs" class="small text-muted">{{ procs.time }}</span>
                <div class="d-flex flex-wrap gap-2 ms-md-auto align-items-center mon-ctl">
                    <SmartLink v-if="canMigrate" href="/logs?category=database" class="btn btn-sm btn-outline-secondary" title="Every kill is recorded here with the user, IP and the query"><i class="bi bi-journal-text me-1"></i>Kill logs</SmartLink>
                    <div class="form-check form-switch mb-0">
                        <input id="procSleep" v-model="showSleeping" class="form-check-input" type="checkbox" role="switch" />
                        <label class="form-check-label small" for="procSleep">Show sleeping</label>
                    </div>
                    <input v-model="procSearch" type="search" class="form-control form-control-sm mon-filter mon-search" placeholder="Search PID, user, query…" />
                    <button v-if="procFiltered" type="button" class="btn btn-sm btn-outline-danger mon-reset" title="Clear search and show sleeping again" @click="resetProcFilters"><i class="bi bi-x-circle"></i> Reset filters</button>
                </div>
            </div>
            <div v-if="procs?.error" class="text-danger small">{{ procs.error }}</div>
            <div v-if="killNote" class="alert py-1 small mb-2" :class="killNote.ok ? 'alert-success' : 'alert-danger'">{{ killNote.text }}</div>
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0 mon-table mon-procs">
                    <thead>
                        <tr><th>PID</th><th>User</th><th>Database</th><th>Command</th><th class="text-end">Time</th><th>State</th><th>Query</th><th v-if="canMigrate"></th></tr>
                    </thead>
                    <tbody>
                        <template v-for="p in procRows" :key="p.id">
                            <tr role="button" @click="openProc = openProc === p.id ? null : p.id">
                                <td class="mp-id"><code>{{ p.id }}</code></td>
                                <td class="mp-user">{{ p.user }}<div class="small text-muted">{{ p.host }}</div></td>
                                <td class="mp-db">{{ p.db ?? '—' }}</td>
                                <td class="mp-cmd"><span class="badge" :class="p.active ? 'text-bg-success' : 'text-bg-light border'">{{ p.command }}</span></td>
                                <td class="text-end mp-time" :class="timeClass(p.time)">{{ p.time }}s</td>
                                <td class="small mp-state">{{ p.state ?? '' }}</td>
                                <td class="small text-truncate mp-q" style="max-width: 420px">{{ p.query ?? '' }}</td>
                                <td v-if="canMigrate" class="text-end text-nowrap mp-act">
                                    <button v-if="p.killable" type="button" class="btn btn-sm btn-outline-danger py-0" :title="p.active ? 'Stop this query (master password)' : 'Close this connection (master password)'" @click.stop="killProc(p)"><i class="bi bi-x-octagon me-1"></i>{{ p.active ? 'Stop' : 'Kill' }}</button>
                                </td>
                            </tr>
                            <tr v-if="openProc === p.id && p.query"><td :colspan="canMigrate ? 8 : 7"><pre class="mb-0 small" style="white-space: pre-wrap">{{ p.query }}</pre></td></tr>
                        </template>
                        <tr v-if="!procRows.length"><td :colspan="canMigrate ? 8 : 7" class="text-center text-muted py-3">{{ !procs ? 'Loading…' : procFiltered ? 'No process matches the filters.' : 'No processes right now.' }}</td></tr>
                    </tbody>
                </table>
            </div>
        </div></div>

        <div v-if="!dbs.length" class="alert alert-secondary">Database sizes are unavailable.</div>
        <template v-else>
            <div class="d-flex flex-wrap gap-2 mb-3 align-items-center mon-dbbar">
                <button v-for="(d, i) in dbs" :key="i" type="button" class="btn btn-sm mon-dbbtn" :class="dbIndex === i ? 'btn-primary' : 'btn-outline-secondary'" @click="dbIndex = i; resetPage()">
                    {{ d.name }} <span class="small opacity-75">· {{ bytes(d.total) }}</span>
                </button>
                <div class="d-flex flex-wrap gap-2 ms-md-auto align-items-center mon-filters">
                    <select v-model.number="minSize" @change="resetPage" class="form-select form-select-sm mon-filter" title="Filter by total size">
                        <option :value="0">Any size</option>
                        <option :value="102400">&gt; 100 KB</option>
                        <option :value="1048576">&gt; 1 MB</option>
                        <option :value="10485760">&gt; 10 MB</option>
                        <option :value="104857600">&gt; 100 MB</option>
                    </select>
                    <select v-model="typeFilter" @change="resetPage" class="form-select form-select-sm mon-filter">
                        <option value="">All tables</option>
                        <option value="empty">Empty tables</option>
                    </select>
                    <select v-model.number="perPage" @change="resetPage" class="form-select form-select-sm mon-filter" title="Rows per page">
                        <option v-for="n in [10, 20, 50, 100]" :key="n" :value="n">{{ n }} / page</option>
                    </select>
                    <input v-model="tableSearch" @input="resetPage" type="search" class="form-control form-control-sm mon-filter mon-search" placeholder="Search tables…" />
                    <button v-if="dbFiltered" type="button" class="btn btn-sm btn-outline-danger mon-reset" title="Clear all filters" @click="resetDbFilters"><i class="bi bi-x-circle"></i> Reset filters</button>
                </div>
            </div>
            <div v-if="db" class="card mon-card"><div class="card-body">
                <div class="d-flex flex-wrap gap-2 gap-md-4 mb-3 small text-break">
                    <span><strong>{{ db.database }}</strong></span>
                    <span>Total {{ bytes(db.total) }}</span><span>Data {{ bytes(db.data) }}</span><span>Index {{ bytes(db.index) }}</span>
                    <span>~{{ num(db.rows) }} rows</span><span>{{ (db.tables ?? []).length }} tables</span>
                    <span v-if="db.error" class="text-danger">{{ db.error }}</span>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle mb-0 mon-table mon-tbls">
                        <thead>
                            <tr>
                                <th role="button" @click="sortBy('name')">Table</th>
                                <th role="button" class="text-end" @click="sortBy('rows')">Rows (approx.)</th>
                                <th role="button" class="text-end" @click="sortBy('data')">Data</th>
                                <th role="button" class="text-end" @click="sortBy('index')">Index</th>
                                <th role="button" class="text-end" @click="sortBy('total')">Total</th>
                                <th style="width: 18%">Share</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="t in pagedRows" :key="t.name">
                                <td class="mt-name">{{ t.name }}</td>
                                <td class="text-end mt-n">{{ num(t.rows) }}</td>
                                <td class="text-end mt-n">{{ bytes(t.data) }}</td>
                                <td class="text-end mt-n">{{ bytes(t.index) }}</td>
                                <td class="text-end fw-semibold mt-n">{{ bytes(t.total) }}</td>
                                <td class="mt-share"><div class="progress" style="height: 6px"><div class="progress-bar" :style="{ width: (db.total ? (t.total / db.total) * 100 : 0) + '%' }"></div></div></td>
                            </tr>
                            <tr v-if="!tableRows.length"><td colspan="6" class="text-center text-muted py-3">No tables.</td></tr>
                        </tbody>
                    </table>
                </div>
                <div v-if="phone" class="mon-more text-center mt-3">
                    <button v-if="hasMore" type="button" class="btn w-100" @click="page++">Load more <small class="opacity-75">({{ pagedRows.length }} of {{ tableRows.length }})</small></button>
                    <small v-else-if="tableRows.length" class="text-muted">All {{ tableRows.length }} loaded</small>
                </div>
                <MonitorPager v-else :page="page" :total-pages="totalPages" :total="tableRows.length" @go="page = $event" />
            </div></div>
        </template>
    </MonitorLayout>
</template>

<style>
/* Phones: process list and table sizes become slim cards */
@media (max-width: 767.98px) {
    .mon-ctl { width: 100%; }
    .mon-ctl .mon-search { flex: 1 1 100%; width: 100%; }
    .mon-filters { width: 100%; }
    .mon-filters .mon-filter { flex: 1 1 calc(50% - 4px); min-width: 0; width: auto; }
    .mon-filters .mon-search { flex: 1 1 100%; }

    .page-content table.mon-procs:has(> thead):not(.table-keep):not(.modal *) > thead,
    .page-content table.mon-tbls:has(> thead):not(.table-keep):not(.modal *) > thead { display: none !important; }
    .page-content table.mon-procs:has(> thead):not(.table-keep):not(.modal *) > tbody > tr:not(:has(> td[colspan])) {
        display: grid !important; grid-template-columns: auto minmax(0, 1fr) auto; column-gap: 10px; row-gap: 4px; align-items: center; padding: 9px 12px;
    }
    .page-content table.mon-procs > tbody > tr > td[data-label]::before,
    .page-content table.mon-tbls > tbody > tr > td[data-label]::before { display: none !important; content: none !important; }
    .page-content table.mon-procs > tbody > tr > td { display: block !important; padding: 0 !important; border: 0 !important; text-align: left !important; font-size: .8rem; }
    .page-content table.mon-procs > tbody > tr > td.mp-id { grid-column: 1; grid-row: 1; }
    .page-content table.mon-procs > tbody > tr > td.mp-user { grid-column: 2; grid-row: 1; font-weight: 600; }
    .page-content table.mon-procs > tbody > tr > td.mp-user .small { display: inline; margin-left: 6px; font-weight: 400; }
    .page-content table.mon-procs > tbody > tr > td.mp-time { grid-column: 3; grid-row: 1; font-weight: 700; }
    .page-content table.mon-procs > tbody > tr > td.mp-cmd { grid-column: 1; grid-row: 2; }
    .page-content table.mon-procs > tbody > tr > td.mp-db { grid-column: 2 / -1; grid-row: 2; color: #64748b; font-size: .74rem; }
    .page-content table.mon-procs > tbody > tr > td.mp-state { grid-column: 1 / -1; grid-row: 3; color: #64748b; font-size: .74rem; }
    .page-content table.mon-procs > tbody > tr > td.mp-q { grid-column: 1 / -1; grid-row: 4; font-family: monospace; font-size: .72rem; max-width: none !important; white-space: nowrap !important; overflow: hidden; text-overflow: ellipsis; }
    .page-content table.mon-procs > tbody > tr > td.mp-act { grid-column: 1 / -1; grid-row: 5; text-align: right !important; }
    .page-content table.mon-procs > tbody > tr > td.mp-act .btn { height: 26px; padding: 0 12px !important; font-size: .72rem; border-radius: 8px; }
    .page-content table.mon-procs > tbody > tr > td[data-empty] { display: none !important; }

    .page-content table.mon-tbls:has(> thead):not(.table-keep):not(.modal *) > tbody > tr:not(:has(> td[colspan])) {
        display: grid !important; grid-template-columns: repeat(4, minmax(0, 1fr)); column-gap: 8px; row-gap: 6px; padding: 9px 12px;
    }
    .page-content table.mon-tbls > tbody > tr > td { display: block !important; padding: 0 !important; border: 0 !important; text-align: left !important; font-size: .78rem; }
    .page-content table.mon-tbls > tbody > tr > td.mt-name { grid-column: 1 / -1; font-size: .88rem; font-weight: 600; word-break: break-all; }
    .page-content table.mon-tbls > tbody > tr > td.mt-n::before { display: block !important; content: attr(data-label) !important; font-size: .58rem; font-weight: 600; color: #64748b; margin-bottom: 1px; max-width: none; flex: none; }
    .page-content table.mon-tbls > tbody > tr > td.mt-share { grid-column: 1 / -1; }
    .page-content table.mon-tbls > tbody > tr > td { box-shadow: none !important; background: transparent !important; }
    .page-content table.mon-tbls > tbody > tr > td.mt-n:nth-child(2)::before { content: "Rows" !important; }
    .page-content table.mon-tbls > tbody > tr > td.mt-n { font-weight: 600; font-variant-numeric: tabular-nums; }
    .page-content table.mon-tbls > tbody > tr > td.mt-n:last-of-type { color: var(--text-main, #0f172a); }
    .mon-more .btn { border-radius: 12px; height: 42px; font-size: .86rem; font-weight: 600; border: 1px solid rgba(var(--accent-rgb, 5,150,105), .45); background: rgba(var(--accent-rgb, 5,150,105), .08); color: var(--accent-dark, #047857); }
    .page-content table.mon-tbls > tbody > tr > td.mt-share .progress { height: 5px !important; }
}
</style>

<style>
/* Phones: database chips + filters as one tidy panel (search on top, filters in a 2-column grid) */
@media (max-width: 767.98px) {
    .mon-dbbar { padding: 10px; border: 1px solid rgba(100,116,139,.2); border-radius: 14px; background: var(--card-bg, #fff); gap: 8px !important; }
    .mon-dbbar .mon-dbbtn { height: 32px; padding: 0 12px; border-radius: 999px; font-size: .78rem; font-weight: 700; box-shadow: none; }
    .mon-dbbar .mon-dbbtn.btn-outline-secondary { background: rgba(100,116,139,.08); border-color: transparent; color: #334155; }
    .mon-dbbar .mon-dbbtn.btn-primary { background: rgb(var(--accent-rgb, 5,150,105)); border-color: rgb(var(--accent-rgb, 5,150,105)); color: #fff; }
    .mon-dbbar .mon-dbbtn .small { font-size: .68rem; font-weight: 500; }
    .mon-dbbar .mon-filters { display: grid !important; grid-template-columns: 1fr 1fr; gap: 8px !important; width: 100%; margin: 0 !important; padding-top: 8px; border-top: 1px solid rgba(100,116,139,.15); }
    .mon-dbbar .mon-filters .mon-filter { width: 100% !important; min-width: 0; height: 36px; border-radius: 10px; font-size: .8rem; border: 1px solid rgba(100,116,139,.25); background-color: #fff; box-shadow: none; }
    .mon-dbbar .mon-filters .mon-search { grid-column: 1 / -1; grid-row: 1; }
    .mon-dbbar .mon-filters .mon-reset { grid-column: 1 / -1; height: 32px; border-radius: 10px; }
}
</style>

<style>
@media (max-width: 767.98px) {
    .mon-dbbar { padding: 8px !important; gap: 6px !important; border-radius: 12px; }
    .mon-dbbar .mon-dbbtn { height: 28px; padding: 0 10px; font-size: .72rem; }
    .mon-dbbar .mon-filters { grid-template-columns: repeat(3, minmax(0, 1fr)) !important; gap: 6px !important; padding-top: 6px; }
    .mon-dbbar .mon-filters .mon-filter { height: 30px !important; padding: 0 22px 0 9px !important; font-size: .72rem !important; line-height: 28px; border-radius: 8px !important; background-size: 10px; background-position: right 7px center; }
    .mon-dbbar .mon-filters .mon-search { padding: 0 10px !important; line-height: normal; }
    .mon-dbbar .mon-filters .mon-reset { height: 28px; font-size: .72rem; }
}
</style>

<style>
/* Phones: many databases -> chips wrap two per row, long names are cut with "…" */
@media (max-width: 767.98px) {
    .mon-dbbar .mon-dbbtn { flex: 1 1 calc(50% - 6px); max-width: calc(50% - 3px); min-width: 0; display: inline-flex; align-items: center; justify-content: center; gap: 4px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .mon-dbbar .mon-dbbtn .small { flex: none; }
    .mon-dbbar .mon-dbbtn:only-of-type { flex: 0 1 auto; max-width: 100%; }
}
</style>
