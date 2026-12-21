<script setup>
import PageTitle from '@/Components/PageTitle.vue';
import DateRangePicker from '../Components/DateRangePicker.vue';
import MultiFilter from '../Components/MultiFilter.vue';
import { computed, ref } from 'vue';
import { router } from '@inertiajs/vue3';

const props = defineProps({
    filters: { type: Object, required: true }, // { module, range, from, to, label }
    modules: { type: Object, required: true }, // { activity } counts for the range
    overall: Object,
    previous: Object,
    categories: { type: Array, default: () => [] },
    trend: { type: Object, default: () => ({ hourly: true, points: [], busiest: null, average: 0 }) },
    topErrors: { type: Array, default: () => [] },
    recentFailures: { type: Array, default: () => [] },
    data: { type: Object, default: null }, // module=data: { screens, screen, filters, report }
    dataCount: { type: Number, default: 0 },
    lastActivityAt: { type: String, default: null },
    generatedAt: { type: String, default: '' },
});

const TABS = [
    { key: 'activity', label: 'Activity log', icon: 'bi-journal-text' },
    { key: 'data', label: 'Data screens', icon: 'bi-table' },
];
function go(change) {
    const next = { module: props.filters.module, range: props.filters.range, ...change };
    if (next.range === 'custom') {
        next.from = change.from ?? props.filters.from;
        next.to = change.to ?? props.filters.to;
    } else {
        delete next.from;
        delete next.to;
    }
    if (next.module === 'data' && props.data) {
        next.screen = change.screen ?? props.data.screen;
        if (change.module === 'data' || change.screen === undefined) next.f = change.f ?? props.data.filters;
    }
    router.get('/analytics', next, { preserveScroll: true, preserveState: true, replace: true });
}

// ---- Data screens tab ----
const report = computed(() => props.data?.report ?? null);
const pickScreen = (slug) => go({ module: 'data', screen: slug, f: {} });
function setFilter(col, values) {
    const f = { ...(props.data?.filters ?? {}) };
    if (values.length) f[col] = values; else delete f[col];
    go({ module: 'data', f });
}
const dTrend = computed(() => report.value?.trend?.points ?? []);
const dMax = computed(() => Math.max(1, ...dTrend.value.map((p) => p.n)));
const dEvery = computed(() => Math.max(1, Math.ceil(dTrend.value.length / 14)));
const dDelta = computed(() => {
    const r = report.value;
    if (!r || r.previous === null) return null;
    if (!r.previous && !r.total) return null;
    if (!r.previous) return { text: 'new', cls: 'text-muted' };
    const d = Math.round(((r.total - r.previous) / r.previous) * 100);
    if (d === 0) return { text: '= vs previous', cls: 'text-muted' };
    return { text: `${d > 0 ? '▲' : '▼'} ${Math.abs(d)}% vs previous`, cls: d > 0 ? 'text-success' : 'text-danger' };
});
const fmt = (n) => Number(n ?? 0).toLocaleString();
const PAL = ['#4f46e5', '#0ea5e9', '#10b981', '#f59e0b', '#ef4444', '#8b5cf6', '#14b8a6', '#ec4899', '#64748b', '#84cc16'];
function donut(g) {
    const tot = g.items.reduce((s, i) => s + i.n, 0) || 1;
    let at = 0;
    return 'conic-gradient(' + g.items.map((i, k) => { const from = at; at += (i.n / tot) * 100; return `${PAL[k % PAL.length]} ${from}% ${at}%`; }).join(', ') + ')';
}
const groupMax = (g) => Math.max(1, ...g.items.map((i) => i.n));

const query = computed(() => {
    const p = new URLSearchParams({ module: props.filters.module, range: props.filters.range });
    if (props.filters.module === 'data' && props.data) {
        if (props.data.screen) p.set('screen', props.data.screen);
        Object.entries(props.data.filters ?? {}).forEach(([k, vals]) => [].concat(vals).forEach((v) => p.append(`f[${k}][]`, v)));
    }
    if (props.filters.range === 'custom') {
        p.set('from', props.filters.from);
        p.set('to', props.filters.to);
    }
    return p.toString();
});

const pct = (n, total) => (total ? Math.round((n / total) * 100) : 0);
const okRate = (c) => pct((c?.total ?? 0) - (c?.error ?? 0), c?.total ?? 0);
const errRate = (c) => pct(c?.error ?? 0, c?.total ?? 0);
const label = (s) => String(s ?? '').replace(/_/g, ' ');

// "▲ 12%" against the previous window of the same length. For errors, up is bad.
function delta(key, badWhenUp = false) {
    const cur = props.overall[key];
    const prev = props.previous[key];
    if (!prev && !cur) return null;
    if (!prev) return { text: 'new', cls: 'text-muted' };
    const d = Math.round(((cur - prev) / prev) * 100);
    if (d === 0) return { text: '= vs previous', cls: 'text-muted' };
    const up = d > 0;
    return { text: `${up ? '▲' : '▼'} ${Math.abs(d)}% vs previous`, cls: up === badWhenUp ? 'text-danger' : 'text-success' };
}

const tiles = computed(() => [
    { l: 'Total entries', v: props.overall.total, d: delta('total'), c: '' },
    { l: 'Info', v: props.overall.info, d: delta('info'), c: 'text-success' },
    { l: 'Warnings', v: props.overall.warning, d: delta('warning', true), c: props.overall.warning ? 'text-warning' : '' },
    { l: 'Errors', v: props.overall.error, d: delta('error', true), c: props.overall.error ? 'text-danger' : '' },
    { l: 'Error rate', v: errRate(props.overall) + '%', d: props.previous.total ? { text: `was ${errRate(props.previous)}%`, cls: 'text-muted' } : null, c: props.overall.total ? (errRate(props.overall) <= 10 ? 'text-success' : 'text-warning') : '' },
]);

const statusBar = computed(() => [
    { k: 'info', l: 'Info', n: props.overall.info, cls: 'bg-success' },
    { k: 'warning', l: 'Warnings', n: props.overall.warning, cls: 'bg-warning' },
    { k: 'error', l: 'Errors', n: props.overall.error, cls: 'bg-danger' },
]);
const points = computed(() => props.trend.points ?? []);
const maxBar = computed(() => Math.max(1, ...points.value.map((d) => d.info + d.warning + d.error)));
const narrow = typeof window !== "undefined" && window.innerWidth < 576; // phones: fewer hour labels so they do not overlap
const every = computed(() => Math.max(1, Math.ceil(points.value.length / (narrow ? 5 : 14))));

const openCategory = ref(null);
const failuresOf = (category) => props.recentFailures.filter((f) => f.category === category);
const toggleCategory = (c) => (openCategory.value = openCategory.value === c ? null : c);
</script>

<template>
    <PageTitle />

    <!-- Tabs: each shows its own totals for the selected time range -->
    <div class="card mb-3">
        <div class="card-body py-2 d-flex flex-wrap align-items-center justify-content-between gap-2">
            <div class="module-tabs" role="tablist" aria-label="Report">
                <button v-for="t in TABS" :key="t.key" type="button" role="tab" :aria-selected="filters.module === t.key" :class="['module-tab', { active: filters.module === t.key }]" @click="go({ module: t.key })">
                    <i :class="['bi', t.icon]"></i>
                    <span class="module-tab-name">{{ t.label }}</span>
                    <span class="module-tab-meta">{{ t.key === 'data' ? dataCount + ' screen' + (dataCount === 1 ? '' : 's') : modules[t.key].total + ' entries · ' + modules[t.key].error + ' errors' }}</span>
                </button>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <a :href="'/analytics/export?' + query" class="an-btn" title="Download this view as CSV"><i class="bi bi-download"></i>CSV</a>
                <DateRangePicker :range="filters.range" :from="filters.from" :to="filters.to" @apply="go($event)" />
            </div>
        </div>
        <div class="an-info">
            <span class="an-info-main"><i class="bi bi-funnel"></i>Showing <strong>{{ TABS.find((t) => t.key === filters.module).label }}</strong><span class="an-dot">·</span>{{ filters.label }}</span>
            <span class="an-info-side"><span v-if="lastActivityAt"><i class="bi bi-arrow-repeat"></i>last entry {{ lastActivityAt }}</span><span v-if="generatedAt"><i class="bi bi-clock"></i>updated {{ generatedAt }}</span></span>
        </div>
    </div>

    <template v-if="filters.module !== 'data'">
    <div class="row g-2 g-md-3 mb-3 an-tiles">
        <div v-for="t in tiles" :key="t.l" class="col-6 col-md-4 col-xl">
            <div class="card h-100"><div class="card-body py-3">
                <div class="text-muted small">{{ t.l }}</div>
                <div :class="['fs-3 fw-semibold lh-sm', t.c]">{{ t.v }}</div>
                <div v-if="t.d" :class="['small', t.d.cls]">{{ t.d.text }}</div>
            </div></div>
        </div>
    </div>

    <!-- Status split -->
    <div class="card mb-3">
        <div class="card-body py-3">
            <div class="d-flex justify-content-between small text-muted mb-1"><span>Level breakdown</span><span>{{ overall.total }} entries</span></div>
            <div class="progress" style="height: 14px">
                <div v-for="s in statusBar" :key="s.k" :class="['progress-bar', s.cls]" :style="{ width: pct(s.n, overall.total) + '%' }" :title="`${s.l}: ${s.n}`"></div>
            </div>
            <div class="d-flex flex-wrap gap-3 small mt-2">
                <span v-for="s in statusBar" :key="s.k"><span :class="['badge', s.cls]">&nbsp;</span> {{ s.l }} {{ s.n }} ({{ pct(s.n, overall.total) }}%)</span>
            </div>
        </div>
    </div>

    <div class="row g-3 mb-3">
        <div class="col-lg-7">
            <div class="card h-100">
                <div class="card-header py-2 d-flex flex-wrap justify-content-between gap-1 an-trend-head"><span>Entries {{ trend.hourly ? 'per hour' : 'per day' }}</span>
                    <span class="small text-muted">avg {{ trend.average }} / {{ trend.hourly ? 'hour' : 'day' }}<span v-if="trend.busiest"> · busiest {{ trend.busiest.title }} ({{ trend.busiest.total }})</span></span></div>
                <div class="card-body">
                    <div class="d-flex align-items-end gap-1" style="height: 160px">
                        <div v-for="(d, i) in points" :key="i" class="flex-fill d-flex flex-column justify-content-end" style="height: 100%; min-width: 2px" :title="`${d.title}: ${d.info} info, ${d.warning} warnings, ${d.error} errors`">
                            <div class="bg-danger" :style="{ height: (d.error / maxBar) * 140 + 'px' }"></div>
                            <div class="bg-warning" :style="{ height: (d.warning / maxBar) * 140 + 'px' }"></div>
                            <div class="bg-success" :style="{ height: (d.info / maxBar) * 140 + 'px' }"></div>
                        </div>
                    </div>
                    <div class="d-flex gap-1 mt-1">
                        <div v-for="(d, i) in points" :key="i" class="flex-fill text-center text-muted" style="font-size: 0.65rem; min-width: 2px; overflow: visible; white-space: nowrap">{{ i % every === 0 ? d.label : '' }}</div>
                    </div>
                    <div class="small mt-2"><span class="text-success">■</span> Info &nbsp; <span class="text-warning">■</span> Warnings &nbsp; <span class="text-danger">■</span> Errors</div>
                </div>
            </div>
        </div>
        <div class="col-lg-5">
            <div class="card h-100">
                <div class="card-header py-2">Top categories</div>
                <div class="card-body p-0 table-responsive">
                    <table class="table table-sm mb-0 align-middle table-keep">
                        <thead><tr><th>Category</th><th class="text-end">Total</th><th class="text-end">Errors</th><th class="text-end">Error rate</th></tr></thead>
                        <tbody>
                            <tr v-if="!categories.length"><td colspan="4" class="text-center text-muted py-3">No activity in this period.</td></tr>
                            <tr v-for="c in categories.slice(0, 8)" :key="c.category">
                                <td class="text-capitalize">{{ label(c.category) || '—' }}</td><td class="text-end">{{ c.total }}</td>
                                <td class="text-end" :class="{ 'text-danger': c.error }">{{ c.error }}</td><td class="text-end">{{ errRate(c) }}%</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
    <div class="card mb-3">
        <div class="card-header py-2">By category <small class="text-muted">· click a row to see its latest errors</small></div>
        <div class="card-body p-0 table-responsive">
            <table class="table table-sm mb-0 align-middle an-ent">
                <thead><tr><th>Category</th><th class="text-end">Total</th><th class="text-end">Info</th><th class="text-end">Warnings</th><th class="text-end">Errors</th><th class="text-end">Error rate</th><th style="width: 160px">Healthy</th><th>Last entry</th></tr></thead>
                <tbody>
                    <tr v-if="!categories.length"><td colspan="8" class="text-center text-muted py-3">No activity in this period.</td></tr>
                    <template v-for="e in categories" :key="e.category">
                        <tr :class="['an-row', { 'table-active': openCategory === e.category }]" style="cursor: pointer" @click="toggleCategory(e.category)">
                            <td class="text-capitalize"><i :class="['bi me-1', openCategory === e.category ? 'bi-chevron-down' : 'bi-chevron-right']"></i>{{ label(e.category) || '—' }}</td>
                            <td class="text-end">{{ e.total }}</td>
                            <td class="text-end text-success">{{ e.info }}</td>
                            <td class="text-end">{{ e.warning }}</td>
                            <td class="text-end" :class="{ 'text-danger': e.error }">{{ e.error }}</td>
                            <td class="text-end">{{ errRate(e) }}%</td>
                            <td><div class="d-flex align-items-center gap-2"><div class="progress flex-fill" style="height: 6px"><div class="progress-bar bg-success" :style="{ width: okRate(e) + '%' }"></div></div><small>{{ okRate(e) }}%</small></div></td>
                            <td class="text-muted small">{{ e.last_at }}</td>
                        </tr>
                        <tr v-if="openCategory === e.category">
                            <td colspan="8" class="bg-body-tertiary small">
                                <div v-if="!failuresOf(e.category).length" class="text-muted">No recent errors in this category.</div>
                                <div v-for="f in failuresOf(e.category)" :key="f.id" class="py-1"><span class="text-muted">{{ f.at }}</span> · <span class="text-danger">{{ f.message || 'no message' }}</span></div>
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
    </div>
    <div class="row g-3">
        <div class="col-lg-5">
            <div class="card h-100">
                <div class="card-header py-2">Top errors</div>
                <div class="card-body p-0">
                    <p v-if="!topErrors.length" class="text-muted p-3 mb-0">No errors in this period.</p>
                    <ul v-else class="list-group list-group-flush">
                        <li v-for="(e, i) in topErrors" :key="i" class="list-group-item">
                            <div class="d-flex justify-content-between"><strong class="text-capitalize">{{ label(e.category) || '—' }}</strong><span class="badge bg-danger">{{ e.count }}</span></div>
                            <div class="small text-muted text-break">{{ e.message }}</div>
                        </li>
                    </ul>
                </div>
            </div>
        </div>
        <div class="col-lg-7">
            <div class="card h-100">
                <div class="card-header py-2">Recent failures</div>
                <div class="card-body p-0 table-responsive">
                    <p v-if="!recentFailures.length" class="text-muted p-3 mb-0">No errors in this period.</p>
                    <table v-else class="table table-sm mb-0 align-middle an-fail">
                        <thead><tr><th>Time</th><th>Category</th><th>Error</th></tr></thead>
                        <tbody>
                            <tr v-for="f in recentFailures" :key="f.id">
                                <td class="text-muted small text-nowrap">{{ f.at }}</td>
                                <td class="text-capitalize">{{ label(f.category) || '—' }}</td>
                                <td class="small text-break">{{ f.message || '—' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
    </template>

    <!-- Data screens: a report built from the columns each Data Studio screen chose to track -->
    <template v-else>
        <div v-if="!data?.screens?.length" class="card"><div class="card-body text-center text-muted py-5">
            <i class="bi bi-table fs-2 d-block mb-2"></i>
            No Data Studio screen is added to Analytics yet.
            <div class="small mt-1">In Data Studio, open a screen, go to Settings and switch on <strong>Analytics report</strong>.</div>
        </div></div>

        <template v-else>
            <div class="card mb-3"><div class="card-body py-2 d-flex flex-wrap align-items-center gap-3">
                <div class="module-tabs sm">
                    <button v-for="s in data.screens" :key="s.slug" type="button" :class="['module-tab', { active: data.screen === s.slug }]" @click="pickScreen(s.slug)">
                        <i class="bi bi-table"></i><span class="module-tab-name">{{ s.label }}</span>
                    </button>
                </div>
                <MultiFilter v-for="f in (report?.filters ?? [])" :key="f.column" :label="f.label" :options="f.values" :model-value="data.filters[f.column] ?? []" @update:model-value="setFilter(f.column, $event)" />
                <button v-if="Object.keys(data.filters ?? {}).length" type="button" class="an-clear" @click="go({ module: 'data', f: {} })"><i class="bi bi-x-lg"></i>Clear filters</button>
            </div></div>

            <template v-if="report">
                <div v-if="report.blocks.count" class="row g-3 mb-3">
                    <div class="col-6 col-md-4 col-xl-3"><div class="card h-100"><div class="card-body py-3">
                        <div class="text-muted small">{{ report.has_date ? 'Rows in this period' : 'Total rows' }}</div>
                        <div class="fs-3 fw-semibold lh-sm">{{ fmt(report.total) }}</div>
                        <div v-if="dDelta" :class="['small', dDelta.cls]">{{ dDelta.text }}</div>
                    </div></div></div>
                    <div v-for="s in report.sums" :key="s.column" class="col-6 col-md-4 col-xl-3"><div class="card h-100"><div class="card-body py-3">
                        <div class="text-muted small">Sum of {{ s.label }}</div>
                        <div class="fs-3 fw-semibold lh-sm">{{ fmt(s.value) }}</div>
                    </div></div></div>
                </div>

                <div v-if="report.blocks.chart && report.trend" class="card mb-3">
                    <div class="card-header py-2">{{ report.title }} · rows {{ report.trend.hourly ? 'per hour' : 'per day' }}</div>
                    <div class="card-body">
                        <div class="d-flex align-items-end gap-1" style="height: 160px">
                            <div v-for="(d, i) in dTrend" :key="i" class="flex-fill d-flex flex-column justify-content-end" style="height: 100%; min-width: 2px" :title="`${d.title}: ${d.n}`">
                                <div class="bg-primary" :style="{ height: (d.n / dMax) * 140 + 'px' }"></div>
                            </div>
                        </div>
                        <div class="d-flex gap-1 mt-1">
                            <div v-for="(d, i) in dTrend" :key="i" class="flex-fill text-center text-muted" style="font-size: 0.65rem; min-width: 2px; overflow: visible; white-space: nowrap">{{ i % dEvery === 0 ? d.label : '' }}</div>
                        </div>
                    </div>
                </div>
                <div v-else-if="!report.groups.length && !report.sums.length && !report.table.columns.length" class="alert alert-info">This screen has no date column, breakdown or sum chosen in its Analytics settings yet.</div>

                <div v-if="report.table?.columns?.length" class="card mb-3">
                    <div class="card-header py-2 d-flex justify-content-between"><span><i class="bi bi-table me-1"></i>Latest rows</span><small class="text-muted">newest {{ report.table.rows.length }} in this period</small></div>
                    <div class="card-body p-0 table-responsive">
                        <p v-if="!report.table.rows.length" class="text-muted p-3 mb-0">No rows in this period.</p>
                        <table v-else class="table table-sm mb-0 align-middle">
                            <thead><tr><th v-for="c in report.table.columns" :key="c.name">{{ c.label }}</th></tr></thead>
                            <tbody><tr v-for="(r, i) in report.table.rows" :key="i"><td v-for="c in report.table.columns" :key="c.name" class="small" :class="{ 'text-muted': r[c.name] === null || r[c.name] === '' }">{{ r[c.name] === null || r[c.name] === '' ? '—' : r[c.name] }}</td></tr></tbody>
                        </table>
                    </div>
                </div>

                <div class="row g-3">
                    <div v-for="g in report.groups" :key="g.column" class="col-lg-6">
                        <div class="card h-100">
                            <div class="card-header py-2">By {{ g.label }}</div>
                            <div class="card-body">
                                <p v-if="!g.items.length" class="text-muted mb-0">No rows in this period.</p>
                                <div v-if="report.style === 'donut' && g.items.length" class="d-flex align-items-center gap-3 flex-wrap">
                                    <div class="rounded-circle flex-none" :style="{ width: '110px', height: '110px', background: donut(g), WebkitMask: 'radial-gradient(circle 32px, transparent 98%, #000 100%)', mask: 'radial-gradient(circle 32px, transparent 98%, #000 100%)' }"></div>
                                    <div class="flex-grow-1" style="min-width: 140px">
                                        <div v-for="(i, k) in g.items" :key="String(i.value)" class="d-flex justify-content-between small mb-1"><span class="text-break"><span class="d-inline-block rounded-circle me-1" :style="{ width: '9px', height: '9px', background: PAL[k % PAL.length] }"></span>{{ i.label }}</span><strong>{{ fmt(i.n) }}</strong></div>
                                    </div>
                                </div>
                                <template v-else><div v-for="i in g.items" :key="String(i.value)" class="mb-2">
                                    <div class="d-flex justify-content-between small"><span class="text-break">{{ i.label }}</span><strong>{{ fmt(i.n) }}</strong></div>
                                    <div class="progress" style="height: 6px"><div class="progress-bar" :style="{ width: (i.n / groupMax(g)) * 100 + '%' }"></div></div>
                                </div></template>
                            </div>
                        </div>
                    </div>
                </div>
            </template>
        </template>
    </template>
</template>

<style scoped>
/* Level 1: module tabs (segmented control). Level 2 (.sm): smaller, flat, clearly subordinate. */
.module-tabs { display: inline-flex; gap: 4px; flex-wrap: wrap; padding: 4px; border-radius: 12px; background: var(--sb-hover); border: 1px solid var(--card-border); }
.module-tab { display: inline-flex; align-items: center; gap: 8px; height: 36px; border: 0; background: transparent; color: var(--text-main); padding: 0 14px; border-radius: 9px; font-weight: 600; font-size: .9rem; cursor: pointer; transition: background .15s, color .15s; }
.module-tab:hover { background: rgba(var(--accent-rgb), 0.1); }
.module-tab.active { background: linear-gradient(135deg, var(--accent), var(--accent-2)); color: #fff; box-shadow: 0 2px 8px rgba(var(--accent-rgb), 0.35); }
.module-tab-meta { font-weight: 500; font-size: 0.72rem; color: var(--text-muted); background: rgba(128, 128, 128, 0.14); padding: 1px 8px; border-radius: 999px; }
.module-tab.active .module-tab-meta { color: #fff; background: rgba(255, 255, 255, 0.22); }
.module-tabs.sm { padding: 3px; gap: 2px; border-radius: 10px; }
.module-tabs.sm .module-tab { height: 30px; padding: 0 11px; font-size: .82rem; border-radius: 8px; }
.module-tabs.sm .module-tab.active { background: var(--card-bg); color: rgb(var(--accent-rgb)); box-shadow: 0 1px 4px rgba(0, 0, 0, 0.16); }
@media (max-width: 575.98px) { .module-tab-meta { display: none; } }
/* Level 1 tabs: separate bordered tabs, dark readable text; the active one is filled with the accent colour */
.module-tabs:not(.sm) { display: flex; gap: 8px; flex-wrap: wrap; padding: 0; border: 0; background: transparent; border-radius: 0; }
.module-tabs:not(.sm) .module-tab { display: grid; grid-template-columns: auto 1fr; column-gap: 8px; align-items: center; height: auto; padding: 4px 14px 4px 8px; border: 1.5px solid var(--card-border); border-radius: 10px; background: var(--card-bg); color: var(--text-main); box-shadow: 0 1px 2px rgba(16, 24, 40, .05); font-size: .88rem; font-weight: 700; text-align: left; }
.module-tabs:not(.sm) .module-tab > .bi { grid-row: 1 / 3; display: inline-flex; align-items: center; justify-content: center; width: 28px; height: 28px; border-radius: 8px; font-size: .95rem; background: rgba(var(--accent-rgb), .1); color: rgb(var(--accent-rgb)); }
.module-tabs:not(.sm) .module-tab-name { grid-column: 2; line-height: 1.1; }
.module-tabs:not(.sm) .module-tab-meta { grid-column: 2; padding: 0; background: none; border-radius: 0; font-size: .68rem; line-height: 1.1; font-weight: 600; color: var(--text-muted); }
.module-tabs:not(.sm) .module-tab:hover { border-color: rgba(var(--accent-rgb), .55); background: rgba(var(--accent-rgb), .05); }
.module-tabs:not(.sm) .module-tab.active { background: linear-gradient(135deg, var(--accent), var(--accent-2)); border-color: transparent; color: #fff; box-shadow: 0 4px 12px rgba(var(--accent-rgb), .35); }
.module-tabs:not(.sm) .module-tab.active > .bi { background: rgba(255, 255, 255, .22); color: #fff; }
.module-tabs:not(.sm) .module-tab.active .module-tab-meta { color: rgba(255, 255, 255, .9); background: none; }
@media (max-width: 575.98px) {
    /* phones: all four tabs visible at once, 2 x 2, small */
    .module-tabs:not(.sm) { display: grid; grid-template-columns: 1fr 1fr; gap: 6px; width: 100%; }
    .module-tabs:not(.sm) .module-tab { min-width: 0; width: 100%; padding: 4px 8px 4px 6px; column-gap: 7px; border-radius: 9px; }
    .module-tabs:not(.sm) .module-tab > .bi { width: 24px; height: 24px; font-size: .82rem; border-radius: 7px; }
    .module-tabs:not(.sm) .module-tab-name { font-size: .8rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .module-tabs:not(.sm) .module-tab-meta { display: block; font-size: .62rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
}
/* Desktop tabs: small but high-contrast (dark name, readable count, visible border, stronger icon) */
@media (min-width: 576px) {
    .module-tabs:not(.sm) .module-tab { border-color: rgba(100, 116, 139, .38); color: var(--text-main); }
    .module-tabs:not(.sm) .module-tab-name { font-size: .92rem; font-weight: 800; color: var(--text-main); }
    .module-tabs:not(.sm) .module-tab-meta { font-size: .7rem; font-weight: 600; color: var(--text-main); opacity: .72; }
    .module-tabs:not(.sm) .module-tab > .bi { background: rgba(var(--accent-rgb), .16); }
    .module-tabs:not(.sm) .module-tab:hover { border-color: rgb(var(--accent-rgb)); }
    .module-tabs:not(.sm) .module-tab.active { border-color: transparent; }
    .module-tabs:not(.sm) .module-tab.active .module-tab-name { color: #fff; }
    .module-tabs:not(.sm) .module-tab.active .module-tab-meta { color: #fff; opacity: .95; }
}
/* Tabs without borders: soft grey fill instead, active tab keeps the accent fill */
.module-tabs:not(.sm) .module-tab { border: 0 !important; box-shadow: none; background: rgba(100, 116, 139, .11); }
.module-tabs:not(.sm) .module-tab:hover { background: rgba(var(--accent-rgb), .14); }
.module-tabs:not(.sm) .module-tab.active { background: linear-gradient(135deg, var(--accent), var(--accent-2)); box-shadow: 0 3px 10px rgba(var(--accent-rgb), .3); }

/* ---- Phones: compact analytics (3 small stat tiles per row, tidy chart header, entity / failure rows as small cards) ---- */
@media (max-width: 767.98px) {
    .an-tiles .card-body { padding: 8px 10px !important; }
    .an-tiles .text-muted.small { font-size: .66rem; }
    .an-tiles .fs-3 { font-size: 1.15rem !important; }
    .an-tiles .small { font-size: .62rem; }
    .an-trend-head { font-size: .9rem; }
    .an-trend-head .small { font-size: .7rem; flex-basis: 100%; }
    .page-content table.table-keep th, .page-content table.table-keep td { padding: .45rem .6rem; font-size: .84rem; }

    .page-content table.an-ent:has(> thead):not(.table-keep):not(.modal *) > tbody > tr.an-row { display: grid !important; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 6px 8px; padding: 10px 12px; margin: 0; border: 0 !important; border-bottom: 1px solid var(--card-border, #e3eaf5) !important; border-radius: 0; box-shadow: none; background: transparent; }
    .page-content table.an-ent:has(> thead):not(.table-keep):not(.modal *) > tbody > tr.an-row > td { display: flex !important; flex-direction: column; align-items: flex-start !important; justify-content: flex-start !important; gap: 1px; padding: 0 !important; border: 0 !important; text-align: left !important; min-width: 0; font-size: .86rem; }
    .page-content table.an-ent:has(> thead):not(.table-keep):not(.modal *) > tbody > tr.an-row > td[data-label]::before { flex: none; max-width: none; font-size: .56rem; letter-spacing: .05em; }
    .page-content table.an-ent:has(> thead):not(.table-keep):not(.modal *) > tbody > tr.an-row > td:nth-child(1) { grid-column: 1 / 4; font-size: .98rem; font-weight: 700; }
    .page-content table.an-ent:has(> thead):not(.table-keep):not(.modal *) > tbody > tr.an-row > td:nth-child(1)::before { display: none !important; }
    .page-content table.an-ent:has(> thead):not(.table-keep):not(.modal *) > tbody > tr.an-row > td:nth-child(8) { grid-column: 4 / 6; grid-row: 1; align-items: flex-end !important; text-align: right !important; }
    .page-content table.an-ent:has(> thead):not(.table-keep):not(.modal *) > tbody > tr.an-row > td:nth-child(8)::before { display: none !important; }
    .page-content table.an-ent:has(> thead):not(.table-keep):not(.modal *) > tbody > tr.an-row > td:nth-child(7) { grid-column: 1 / -1; grid-row: 3; }
    .page-content table.an-ent:has(> thead):not(.table-keep):not(.modal *) > tbody > tr.an-row > td:nth-child(7)::before { display: none !important; }
    .page-content table.an-ent:has(> thead):not(.table-keep):not(.modal *) > tbody > tr.an-row > td:nth-child(7) > div { width: 100%; }

    /* By entity: name keeps its chevron on one line, date stays on one line, counts read as a labelled row */
    .page-content table.an-ent:has(> thead):not(.table-keep):not(.modal *) > tbody > tr.an-row > td:nth-child(1) { flex-direction: row !important; align-items: center !important; gap: 6px; }
    .page-content table.an-ent:has(> thead):not(.table-keep):not(.modal *) > tbody > tr.an-row > td:nth-child(8) { white-space: nowrap; font-size: .72rem !important; color: var(--text-muted); }
    .page-content table.an-ent:has(> thead):not(.table-keep):not(.modal *) > tbody > tr.an-row > td:nth-child(n+2):nth-child(-n+6) { font-size: 1.05rem; font-weight: 700; padding-top: 6px !important; border-top: 1px dashed var(--card-border, #e3eaf5) !important; }
    .page-content table.an-ent:has(> thead):not(.table-keep):not(.modal *) > tbody > tr.an-row > td:nth-child(n+2):nth-child(-n+6)::before { font-weight: 700; }
    .page-content table.an-fail:has(> thead):not(.table-keep):not(.modal *) > tbody > tr { display: grid !important; grid-template-columns: 1fr auto; gap: 4px 10px; padding: 9px 12px; margin: 0; border: 0 !important; border-bottom: 1px solid var(--card-border, #e3eaf5) !important; border-radius: 0; box-shadow: none; background: transparent; }
    .page-content table.an-fail:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td { display: block !important; padding: 0 !important; border: 0 !important; text-align: left !important; min-width: 0; }
    .page-content table.an-fail:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td::before { display: none !important; }
    .page-content table.an-fail:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td:nth-child(2) { grid-area: 1 / 1; font-weight: 700; }
    .page-content table.an-fail:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td:nth-child(1) { grid-area: 1 / 2; text-align: right !important; font-size: .68rem; }
    .page-content table.an-fail:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td:nth-child(3) { grid-area: 2 / 1 / 2 / 3; line-height: 1.3; }
}

/* Toolbar buttons share the date picker's 38px height. */
.an-btn { display: inline-flex; align-items: center; gap: 7px; height: 38px; padding: 0 14px; border-radius: var(--radius, 10px); border: 1px solid var(--card-border); background: var(--card-bg); color: var(--text-main); font-weight: 600; font-size: .9rem; text-decoration: none; transition: border-color .15s, background .15s; }
.an-btn:hover { border-color: rgba(var(--accent-rgb), 0.5); background: rgba(var(--accent-rgb), 0.06); color: var(--text-main); }
.an-clear { display: inline-flex; align-items: center; gap: 6px; height: 32px; padding: 0 11px; border-radius: 8px; border: 1px dashed var(--card-border); background: transparent; color: var(--text-muted); font-size: .82rem; font-weight: 600; }
.an-clear:hover { color: #dc3545; border-color: #dc3545; }

/* Info line under the toolbar */
.an-info { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 4px 16px; padding: 8px 16px; border-top: 1px solid var(--card-border); font-size: .8rem; color: var(--text-muted); }
.an-info i { margin-right: 5px; opacity: .8; }
.an-info-main strong { color: var(--text-main); }
.an-dot { margin: 0 6px; }
.an-info-side { display: inline-flex; flex-wrap: wrap; gap: 4px 16px; }
</style>
