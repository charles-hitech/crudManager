<script setup>
import { computed, ref, watch } from 'vue';
import MonitorLayout from '../../Components/MonitorLayout.vue';
import MonitorPager from '../../Components/MonitorPager.vue';
import MobileToolbar from '@/Components/MobileToolbar.vue';
import MobilePanel from '@/Components/MobilePanel.vue';
import { useCompactCards } from '@/composables/useCompactCards.js';

const props = defineProps({
    monitor: Object,
    autoRefresh: { type: Boolean, default: true },
    refreshSeconds: { type: Number, default: 10 },
});

const cron = computed(() => props.monitor.cron ?? []);
const company = ref('');
const group = ref('');
const statusFilter = ref('');
const search = ref('');
const perPage = ref(10);
const page = ref(1);
// '' = server order (jobs that have run first, newest first), 'oldest' = oldest run first among jobs that ran.
const order = ref('');

const companies = computed(() => [...new Set(cron.value.map((j) => j.company))]);
const groups = computed(() => [...new Set(cron.value.map((j) => j.group).filter(Boolean))].sort());

function status(j) {
    if (j.errors > 0) return { text: `Error (${j.errors})`, cls: 'text-bg-danger' };
    if (j.overdue) return { text: 'Overdue', cls: 'text-bg-warning' };
    if (!j.enabled) return { text: 'Off', cls: 'text-bg-light border text-muted' };
    if (!j.last_at) return { text: 'Never run', cls: 'text-bg-light border text-muted' };
    if (j.skipped) return { text: 'Skipped', cls: 'text-bg-warning' };
    return { text: 'OK', cls: 'text-bg-success' };
}

const rows = computed(() => {
    const q = search.value.trim().toLowerCase();
    const list = cron.value.filter((j) => (!company.value || j.company === company.value)
        && (!group.value || j.group === group.value)
        && (!statusFilter.value || status(j).text.startsWith(statusFilter.value))
        && (!q || j.label.toLowerCase().includes(q) || j.key.toLowerCase().includes(q)));
    if (order.value === 'oldest') {
        // Jobs that ran first (oldest run first), never-run jobs stay at the bottom.
        return [...list].sort((a, b) => (a.last_ts ? 0 : 1) - (b.last_ts ? 0 : 1) || (a.last_ts ?? 0) - (b.last_ts ?? 0));
    }
    return list;
});
const totalPages = computed(() => Math.max(1, Math.ceil(rows.value.length / perPage.value)));
const { compact: phone } = useCompactCards(); // phones: "Load more" instead of numbered pages
const paged = computed(() => (phone.value
    ? rows.value.slice(0, page.value * perPage.value)
    : rows.value.slice((page.value - 1) * perPage.value, page.value * perPage.value)));
const hasMore = computed(() => page.value * perPage.value < rows.value.length);
const filtered = computed(() => !!(company.value || group.value || statusFilter.value || search.value.trim()));
function resetFilters() {
    company.value = ''; group.value = ''; statusFilter.value = ''; search.value = ''; perPage.value = 10; page.value = 1;
}
watch(totalPages, (t) => { if (page.value > t) page.value = t; });
const toggleOrder = () => { order.value = order.value === 'oldest' ? '' : 'oldest'; page.value = 1; };
</script>

<template>
    <MonitorLayout active="cron" subtitle="Jobs that have run are listed first, newest run on top. Edit schedules in Settings → Cron Jobs." :monitor="monitor" :auto-refresh="autoRefresh" :refresh-seconds="refreshSeconds">
        <MobileToolbar :filters-count="[company, group, statusFilter, search.trim()].filter(Boolean).length" />

        <MobilePanel kind="filters">
        <div class="d-flex flex-wrap gap-2 mb-3 align-items-center mon-filters">
            <span class="text-muted small me-auto">{{ rows.length }} of {{ cron.length }} jobs</span>
            <select v-model="company" @change="page = 1" class="form-select form-select-sm mon-filter">
                <option value="">All companies</option>
                <option v-for="c in companies" :key="c" :value="c">{{ c }}</option>
            </select>
            <select v-model="group" @change="page = 1" class="form-select form-select-sm mon-filter">
                <option value="">All groups</option>
                <option v-for="g in groups" :key="g" :value="g">{{ g }}</option>
            </select>
            <select v-model="statusFilter" @change="page = 1" class="form-select form-select-sm mon-filter">
                <option value="">All status</option>
                <option v-for="s in ['Error', 'Overdue', 'OK', 'Off', 'Never run']" :key="s" :value="s">{{ s }}</option>
            </select>
            <select v-model.number="perPage" @change="page = 1" class="form-select form-select-sm mon-filter" title="Rows per page">
                <option v-for="n in [10, 20, 50, 100]" :key="n" :value="n">{{ n }} / page</option>
            </select>
            <input v-model="search" @input="page = 1" type="search" class="form-control form-control-sm mon-filter mon-search" placeholder="Search functions…" />
            <button v-if="filtered" type="button" class="btn btn-sm btn-outline-danger mon-reset" title="Clear all filters" @click="resetFilters"><i class="bi bi-x-circle"></i> Reset filters</button>
        </div>
        </MobilePanel>
        <div class="card mon-card"><div class="card-body">
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0 mon-table mon-cron">
                    <thead>
                        <tr>
                            <th>Company</th><th>Group</th><th>Function</th><th>Schedule</th><th>Status</th>
                            <th role="button" title="Click to switch between newest and oldest run first" @click="toggleOrder">
                                Last run <i class="bi" :class="order === 'oldest' ? 'bi-sort-up' : 'bi-sort-down'"></i>
                            </th>
                            <th class="text-end">Duration</th><th>Via</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="j in paged" :key="j.company + j.key" :class="{ 'text-muted': !j.last_at }">
                            <td class="cj-co">{{ j.company }}</td><td class="cj-grp">{{ j.group }}</td><td class="fw-medium cj-fn">{{ j.label }}</td><td class="cj-sch">{{ j.schedule }}</td>
                            <td class="cj-st"><span class="badge rounded-pill fw-medium" :class="status(j).cls">{{ status(j).text }}</span></td>
                            <td class="cj-last">{{ j.last_at ?? '—' }} <span v-if="j.ago" class="text-muted small">({{ j.ago }})</span><div v-if="j.note" :class="['small', j.skipped ? 'text-warning' : 'text-muted']">{{ j.skipped ? 'Skipped: ' : '' }}{{ j.note }}</div></td>
                            <td class="text-end cj-dur">{{ j.seconds != null ? j.seconds + ' s' : '—' }}</td>
                            <td class="cj-via">{{ j.via ?? '—' }}</td>
                        </tr>
                        <tr v-if="!rows.length"><td colspan="8" class="text-center text-muted py-3">Nothing to show.</td></tr>
                    </tbody>
                </table>
            </div>
            <div v-if="phone" class="mon-more text-center mt-3">
                <button v-if="hasMore" type="button" class="btn w-100" @click="page++">Load more <small class="opacity-75">({{ paged.length }} of {{ rows.length }})</small></button>
                <small v-else-if="rows.length" class="text-muted">All {{ rows.length }} loaded</small>
            </div>
            <MonitorPager v-else :page="page" :total-pages="totalPages" :total="rows.length" @go="page = $event" />
        </div></div>
    </MonitorLayout>
</template>

<style>
/* Phones: each job = title + status, company/group line, then schedule, last run, duration, via */
@media (max-width: 767.98px) {
    .page-content table.mon-cron:has(> thead):not(.table-keep):not(.modal *) > tbody > tr:not(:has(> td[colspan])) { display: grid !important; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); column-gap: 12px; row-gap: 6px; padding: 10px 12px; align-items: start; }
    .page-content table.mon-cron:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td { display: block !important; padding: 0 !important; border: 0 !important; text-align: left !important; font-size: .82rem; font-weight: 500; box-shadow: none !important; background: transparent !important; }
    .page-content table.mon-cron:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td.cj-fn { grid-column: 1; grid-row: 1; font-size: .92rem; font-weight: 700; }
    .page-content table.mon-cron:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td.cj-fn::before, .page-content table.mon-cron:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td.cj-co::before, .page-content table.mon-cron:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td.cj-grp::before, .page-content table.mon-cron:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td.cj-st::before { display: none !important; content: none !important; }
    .page-content table.mon-cron:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td.cj-st { grid-column: 2; grid-row: 1; justify-self: end; }
    .page-content table.mon-cron:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td.cj-co { grid-column: 1; grid-row: 2; font-size: .74rem; color: #64748b; }
    .page-content table.mon-cron:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td.cj-grp { grid-column: 2; grid-row: 2; font-size: .74rem; color: #64748b; justify-self: end; text-align: right !important; }
    .page-content table.mon-cron:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td.cj-sch { grid-column: 1; grid-row: 3; }
    .page-content table.mon-cron:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td.cj-last { grid-column: 2; grid-row: 3; }
    .page-content table.mon-cron:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td.cj-dur { grid-column: 1; grid-row: 4; }
    .page-content table.mon-cron:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td.cj-via { grid-column: 2; grid-row: 4; }
    .page-content table.mon-cron:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td[data-label]:not(.cj-fn):not(.cj-co):not(.cj-grp):not(.cj-st)::before { display: block !important; content: attr(data-label) !important; font-size: .6rem; font-weight: 600; color: #64748b; margin-bottom: 1px; max-width: none; flex: none; text-transform: none; letter-spacing: 0; }
    .page-content table.mon-cron:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td[data-empty] { display: none !important; }
    .mon-more .btn { border-radius: 12px; height: 42px; font-size: .86rem; font-weight: 600; border: 1px solid rgba(var(--accent-rgb, 5,150,105), .45); background: rgba(var(--accent-rgb, 5,150,105), .08); color: var(--accent-dark, #047857); }
}
</style>
