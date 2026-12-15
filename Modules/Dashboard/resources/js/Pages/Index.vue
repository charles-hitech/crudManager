<script setup>
import PageTitle from '@/Components/PageTitle.vue';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import AppModal from '@/Components/AppModal.vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import { useRealtime } from '@/composables/useRealtime';
import SmartLink from '@/Components/SmartLink.vue';

const props = defineProps({
    erplyConnected: Boolean,
    erplyCompany: String,
    shopifyVersionAlert: { type: Object, default: null },
    shopify: { type: Object, default: () => ({ connected: false, shop: null, totals: {}, entities: [] }) },
    todayStats: Object,
    syncStates: Array,
    recentLogs: Array,
    widgets: { type: Array, default: () => [] }, // enabled widget ids, in display order (Settings -> Dashboard Widgets)
    syncRuns: { type: Array, default: () => [] },
    customWidgets: { type: Array, default: () => [] }, // UI-built widget definitions (enabled only)
    customData: { type: Object, default: () => ({}) }, // resolved data per custom widget id
    autoRefresh: { type: Boolean, default: true },
    refreshSeconds: { type: Number, default: 10 },
});

// ---- Auto refresh: configured on the Settings page (Dashboard Auto Refresh) ----
const auto = computed(() => props.autoRefresh);
const refreshing = ref(false);
const updatedAt = ref(new Date());
const clock = (d) => d.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit', second: '2-digit', hour12: true });
const every = computed(() => (props.refreshSeconds >= 60 ? props.refreshSeconds / 60 + ' min' : props.refreshSeconds + ' sec'));

function refresh(fromSocket = false) {
    // Skip while the tab is in the background or a refresh is still running.
    // Timer ticks are also skipped while the websocket is connected (it pushes the changes instead).
    if (refreshing.value || document.hidden) return;
    if (!fromSocket && connected.value) return;
    refreshing.value = true;
    router.reload({
        only: ['todayStats', 'syncStates', 'recentLogs', 'shopify', 'syncRuns', 'customData', 'erplyConnected', 'erplyCompany'],
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => (updatedAt.value = new Date()),
        onFinish: () => (refreshing.value = false),
    });
}

// ---- Live updates over Reverb (company-wise private channel); the timer below is only the fallback ----
const page = usePage();
const rtChannel = computed(() => page.props.realtime?.channel);
const rtEnabled = computed(() => !!page.props.realtime?.enabled);
const { connected } = useRealtime(rtChannel, ['.SyncActivity', '.CronStatusChanged'], () => refresh(true), { enabled: rtEnabled });

let timer = null;
const stop = () => {
    if (timer) clearInterval(timer);
    timer = null;
};
const start = () => {
    stop();
    if (auto.value) timer = setInterval(() => refresh(), props.refreshSeconds * 1000);
};
const onVisible = () => {
    // Catch up immediately when returning to the tab.
    if (!document.hidden && (auto.value || connected.value)) refresh(true);
};
watch(() => [props.autoRefresh, props.refreshSeconds], start);
onMounted(() => {
    start();
    document.addEventListener('visibilitychange', onVisible);
});
onBeforeUnmount(() => {
    stop();
    document.removeEventListener('visibilitychange', onVisible);
});

// ---- Details modals (rows are clickable) ----
const syncDetail = ref(null); // a "Last Sync Times" row
const logDetail = ref(null); // a "Recent Activity" row
const openSync = (s) => (syncDetail.value = s);
const openLog = (l) => (logDetail.value = l);
const hasContext = (c) => c !== null && c !== undefined && c !== '' && !(typeof c === 'object' && !Object.keys(c).length);
const ctxText = (c) => (typeof c === 'string' ? c : JSON.stringify(c, null, 4));
const copied = ref(false);
function copyCtx(c) {
    const text = ctxText(c);
    const done = () => {
        copied.value = true;
        setTimeout(() => (copied.value = false), 2000);
    };
    const legacy = () => {
        const ta = document.createElement('textarea');
        ta.value = text;
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.select();
        try {
            if (document.execCommand('copy')) done();
        } finally {
            document.body.removeChild(ta);
        }
    };
    if (navigator.clipboard && window.isSecureContext) navigator.clipboard.writeText(text).then(done).catch(legacy);
    else legacy();
}
// "Last run" = the newer of the entity's own last sync and the last run of the cron job that feeds it.
const lastOf = (s) => {
    const a = s.last_sync_at;
    const c = s.cron?.last?.at_raw;
    if (c && (!a || c > a)) return { at: c, via: 'cron' };
    return a ? { at: a, via: 'sync' } : null;
};
const syncHealth = (s) => {
    if (!lastOf(s)) return { text: 'Never run', cls: 'secondary' };
    if (s.totals?.failed > 0 && s.recent?.[0]?.status === 'failed') return { text: 'Last run failed', cls: 'danger' };
    return { text: 'Up to date', cls: 'success' };
};
const statusBadge = (st) => ({ success: 'success', failed: 'danger', pending: 'warning', skipped: 'secondary' })[st] ?? 'secondary';
const dirText = (d) => String(d ?? '').replaceAll('_', ' → ');

// Only the 8 most recently run entities are listed (no inner scrolling); the rest are on Sync Management.
const SHOW_ROWS = 8;
const shownStates = computed(() =>
    [...props.syncStates]
        .sort((a, b) => String(lastOf(b)?.at ?? '').localeCompare(String(lastOf(a)?.at ?? '')) || String(a.entity_type).localeCompare(String(b.entity_type)))
        .slice(0, SHOW_ROWS),
);

const levelClass = (level) => 'lvl lvl-' + (['error', 'warning', 'info', 'debug'].includes(level) ? level : 'debug');
const limit = (s, n = 80) => (s && s.length > n ? s.slice(0, n - 3) + '...' : s);
const nice = (s) => (s ? s.replaceAll('_', ' ').replace(/^./, (c) => c.toUpperCase()) : '');

const isOn = (id) => props.widgets.includes(id);
const pos = (id) => props.widgets.indexOf(id);
const byPos = (cards) => cards.filter((c) => isOn(c.id)).sort((a, b) => pos(a.id) - pos(b.id));

const allSyncCards = computed(() => [
    props.erplyConnected
        ? { id: 'erply_connection', label: 'ERPLY connection', value: 'Connected', small: true, name: props.erplyCompany || 'Account linked', nameIcon: 'bi-building', icon: 'bi-shop', href: '/settings', tone: 'success' }
        : { id: 'erply_connection', label: 'ERPLY connection', value: 'Not configured', small: true, sub: 'Open settings to connect', icon: 'bi-shop-window', href: '/settings', tone: 'danger' },
    { id: 'todays_syncs', label: "Today's syncs", value: props.todayStats.total, sub: 'runs today', icon: 'bi-arrow-repeat', href: '/sync-history', tone: 'primary' },
    { id: 'sync_success', label: 'Successful', value: props.todayStats.success, sub: 'completed today', icon: 'bi-check-circle', href: '/sync-history', tone: 'success' },
    { id: 'sync_failed', label: 'Failed', value: props.todayStats.failed, sub: 'need attention', icon: 'bi-x-circle', href: '/sync-history', tone: 'danger' },
]);
const syncCards = computed(() => byPos(allSyncCards.value));
// Failed / Pending cards with nothing to act on are shown muted; they turn colored only when the number is above 0.
const isZero = (c) => ['danger', 'warning'].includes(c.tone) && !c.small && Number(c.value) === 0;
const hasRuns = computed(() => props.syncRuns.some((d) => d.success + d.failed > 0));
const pushPct = (p) => (pushParts.value.total ? Math.round((p.value / pushParts.value.total) * 100) : 0);
const spIcon = { products: 'bi-box-seam', inventory: 'bi-boxes', orders: 'bi-bag-check', customers: 'bi-people', suppliers: 'bi-truck' };
const spPct = (e, k) => (e.total ? Math.round((e[k] / e.total) * 100) : 0);
const allShopifyCards = computed(() => {
    const s = props.shopify ?? {};
    const t = s.totals ?? {};
    return [
        s.connected
            ? { id: 'shopify_connection', label: 'Shopify connection', value: 'Connected', small: true, name: s.shop || 'Store linked', nameIcon: 'bi-bag-check', icon: 'bi-bag-check', href: '/settings', tone: 'success' }
            : { id: 'shopify_connection', label: 'Shopify connection', value: 'Not configured', small: true, sub: 'Open settings to connect', icon: 'bi-bag-x', href: '/settings', tone: 'danger' },
        { id: 'shopify_total', label: 'Total', value: t.total ?? 0, sub: 'all records', icon: 'bi-boxes', href: '/shopify', tone: 'primary' },
        { id: 'shopify_pending', label: 'Pending', value: t.pending ?? 0, sub: 'waiting to push', icon: 'bi-hourglass-split', href: '/shopify', tone: 'warning' },
        { id: 'shopify_synced', label: 'Synced', value: t.synced ?? 0, sub: 'pushed to Shopify', icon: 'bi-check2-circle', href: '/shopify', tone: 'success' },
        { id: 'shopify_failed', label: 'Failed', value: t.failed ?? 0, sub: 'need attention', icon: 'bi-exclamation-triangle', href: '/shopify', tone: 'danger' },
    ];
});
const shopifyCards = computed(() => byPos(allShopifyCards.value));

// ---- Charts (plain SVG, no chart library) ----
const runsMax = computed(() => Math.max(1, ...props.syncRuns.map((d) => d.success + d.failed)));
const barH = (n) => Math.round((n / runsMax.value) * 100);
const pushParts = computed(() => {
    const t = props.shopify?.totals ?? {};
    const parts = [
        { key: 'synced', label: 'Synced', value: t.synced ?? 0, color: '#10b981' },
        { key: 'pending', label: 'Pending', value: t.pending ?? 0, color: '#f59e0b' },
        { key: 'failed', label: 'Failed', value: t.failed ?? 0, color: '#ef4444' },
    ];
    const total = parts.reduce((a, p) => a + p.value, 0);
    const C = 2 * Math.PI * 40;
    let off = 0;
    return {
        total,
        items: parts.map((p) => {
            const len = total ? (p.value / total) * C : 0;
            const seg = { ...p, dash: len + ' ' + (C - len), offset: -off };
            off += len;
            return seg;
        }),
    };
});

// ---- UI-built (custom) widgets ----
const cdata = (w) => props.customData?.[w.id] ?? {};
const customCards = computed(() =>
    props.customWidgets
        .filter((w) => w.type === 'count')
        .sort((a, b) => pos(a.id) - pos(b.id))
        .map((w) => ({
            id: w.id, label: w.title, value: cdata(w).error ? '—' : (cdata(w).value ?? 0), sub: '',
            icon: 'bi-' + (w.icon || 'bar-chart'), href: w.link || null, tone: w.tone || 'primary',
        })),
);
const customBlocks = computed(() => props.customWidgets.filter((w) => w.type !== 'count').sort((a, b) => pos(a.id) - pos(b.id)));
const colOf = (w) => (w.size === 'full' ? 'col-12' : 'col-lg-6');
const PALETTE = ['#6366f1', '#10b981', '#f59e0b', '#ef4444', '#06b6d4', '#a855f7', '#84cc16', '#f97316'];
const itemsMax = (items) => Math.max(1, ...items.map((i) => i.value));
function donutOf(items) {
    const total = items.reduce((a, i) => a + i.value, 0);
    const C = 2 * Math.PI * 40;
    let off = 0;
    return {
        total,
        items: items.map((i, n) => {
            const len = total ? (i.value / total) * C : 0;
            const seg = { ...i, color: PALETTE[n % PALETTE.length], dash: len + ' ' + (C - len), offset: -off };
            off += len;
            return seg;
        }),
    };
}

// Last Sync + Recent Activity share a row: split 5/7 when both show, full width when alone.
const syncCol = computed(() => (isOn('recent_activity') ? 'col-lg-5' : 'col-12'));
const recentCol = computed(() => (isOn('last_sync_times') ? 'col-lg-7' : 'col-12'));
const chartCol = (id) => (isOn(id === 'sync_runs_chart' ? 'shopify_push_chart' : 'sync_runs_chart') ? 'col-lg-6' : 'col-12');
</script>

<template>

    <div v-if="shopifyVersionAlert" :class="['alert d-flex align-items-start gap-2 py-2 mb-3', shopifyVersionAlert.status === 'retired' ? 'alert-danger' : 'alert-warning']" role="alert">
        <i :class="['bi mt-1', shopifyVersionAlert.status === 'retired' ? 'bi-x-octagon-fill' : 'bi-exclamation-triangle-fill']"></i>
        <div>
            <template v-if="shopifyVersionAlert.status === 'retired'">
                Shopify API <strong>{{ shopifyVersionAlert.current }}</strong> is no longer supported (retired {{ shopifyVersionAlert.retires_on }}).
            </template>
            <template v-else-if="shopifyVersionAlert.status === 'ending_soon'">
                Shopify API <strong>{{ shopifyVersionAlert.current }}</strong> will be retired on {{ shopifyVersionAlert.retires_on }}.
            </template>
            <template v-else>
                A newer Shopify API version (<strong>{{ shopifyVersionAlert.latest }}</strong>) is available; you are on {{ shopifyVersionAlert.current }}.
            </template>
            <SmartLink href="/settings" class="ms-1">Review in Settings → Shopify</SmartLink>
        </div>
    </div>

    <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-4">
        <div>
            <PageTitle />
            <p class="text-muted mb-0">Overview of your system.</p>
        </div>
        <div class="dash-status" :title="auto ? 'Refreshes automatically (set in Settings)' : 'Auto refresh is off (turn it on in Settings)'">
            <span :class="['dash-dot', { on: auto || connected, busy: refreshing }]"></span>
            <span v-if="connected"><strong>Live</strong> · real-time updates</span>
            <span v-else-if="auto"><strong>Live</strong> · refreshes every {{ every }}</span>
            <span v-else><strong>Auto refresh off</strong></span>
            <span class="dash-sep">|</span>
            <span class="dash-time">Updated {{ clock(updatedAt) }}</span>
        </div>
    </div>

    <p v-if="!widgets.length" class="text-muted text-center py-5">
        All dashboard widgets are hidden. <SmartLink href="/settings/dashboard-widgets">Choose widgets in Settings</SmartLink>.
    </p>

    <h6 v-if="syncCards.length" class="dash-section">Sync overview</h6>
    <div v-if="syncCards.length" class="dash-kpis mb-4">
        <SmartLink v-for="c in syncCards" :key="c.label" :href="c.href" :class="['kpi', 'kpi-' + c.tone, { 'kpi-zero': isZero(c) }]">
            <span class="kpi-icon"><i :class="['bi', c.icon]"></i></span>
            <span class="kpi-text">
                <span class="kpi-label">{{ c.label }}</span>
                <span :class="['kpi-value', { 'kpi-value-sm': c.small }]"><i v-if="c.small" class="kpi-dot"></i>{{ c.value }}</span>
                <span v-if="c.name" class="kpi-name">{{ c.name }}</span>
                <span v-else-if="c.sub" class="kpi-sub">{{ c.sub }}</span>
            </span>
        </SmartLink>
    </div>

    <h6 v-if="shopifyCards.length" class="dash-section">Shopify sync</h6>
    <div v-if="shopifyCards.length" class="dash-kpis dash-kpis-5 mb-4">
        <SmartLink v-for="c in shopifyCards" :key="c.label" :href="c.href" :class="['kpi', 'kpi-' + c.tone, { 'kpi-zero': isZero(c) }]">
            <span class="kpi-icon"><i :class="['bi', c.icon]"></i></span>
            <span class="kpi-text">
                <span class="kpi-label">{{ c.label }}</span>
                <span :class="['kpi-value', { 'kpi-value-sm': c.small }]"><i v-if="c.small" class="kpi-dot"></i>{{ c.value }}</span>
                <span v-if="c.name" class="kpi-name">{{ c.name }}</span>
                <span v-else-if="c.sub" class="kpi-sub">{{ c.sub }}</span>
            </span>
        </SmartLink>
    </div>

    <h6 v-if="customCards.length" class="dash-section">Custom</h6>
    <div v-if="customCards.length" class="dash-kpis mb-4">
        <component :is="c.href ? SmartLink : 'div'" v-for="c in customCards" :key="c.id" v-bind="c.href ? { href: c.href } : {}" :class="['kpi', 'kpi-' + c.tone]">
            <span class="kpi-icon"><i :class="['bi', c.icon]"></i></span>
            <span class="kpi-text">
                <span class="kpi-label">{{ c.label }}</span>
                <span class="kpi-value">{{ c.value }}</span>
            </span>
        </component>
    </div>

    <div class="row g-3 mb-4">
    <div v-if="isOn('shopify_push_status') && shopify.connected" class="col-12" :style="{ order: pos('shopify_push_status') }">
    <div class="card">
        <div class="card-header dash-card-head d-flex justify-content-between align-items-center py-2">
            <span class="fw-semibold"><i class="bi bi-bag"></i> Shopify Push Status</span>
            <SmartLink href="/shopify" class="dash-viewall">View all <i class="bi bi-arrow-right"></i></SmartLink>
        </div>
        <div class="sp-head">
            <span>Type</span><span>Progress</span><span class="sp-c">Pending</span><span class="sp-c">Synced</span><span class="sp-c">Failed</span><span>Last push</span>
        </div>
        <SmartLink v-for="e in shopify.entities" :key="e.entity" :href="'/shopify/' + e.entity" class="sp-row">
            <span class="sp-type"><i :class="['bi', spIcon[e.entity] || 'bi-box']"></i>{{ e.label }}</span>
            <span class="sp-prog">
                <span class="sp-bar"><span class="sp-fill ok" :style="{ width: spPct(e, 'synced') + '%' }"></span><span class="sp-fill warn" :style="{ width: spPct(e, 'pending') + '%' }"></span><span class="sp-fill bad" :style="{ width: spPct(e, 'failed') + '%' }"></span></span>
                <small>{{ spPct(e, 'synced') }}% synced · {{ e.total.toLocaleString() }} records</small>
            </span>
            <span class="sp-c"><span :class="['sp-pill warn', { zero: !e.pending }]">{{ e.pending.toLocaleString() }}</span></span>
            <span class="sp-c"><span :class="['sp-pill ok', { zero: !e.synced }]">{{ e.synced.toLocaleString() }}</span></span>
            <span class="sp-c"><span :class="['sp-pill bad', { zero: !e.failed }]">{{ e.failed.toLocaleString() }}</span></span>
            <span class="sp-last"><template v-if="e.last_synced_at"><i class="bi bi-clock-history"></i> {{ e.last_synced_at }}</template><span v-else class="dash-never">Never</span></span>
        </SmartLink>
    </div>
    </div>

        <div v-if="isOn('last_sync_times')" :class="syncCol" :style="{ order: pos('last_sync_times') }">
            <div class="card h-100">
                <div class="card-header dash-card-head d-flex justify-content-between align-items-center py-2">
                    <span class="fw-semibold"><i class="bi bi-clock-history"></i> Last Sync Times</span>
                    <SmartLink href="/sync-history" class="dash-viewall">View all <i class="bi bi-arrow-right"></i></SmartLink>
                </div>
                <div class="card-body p-0 table-responsive dash-scroll">
                    <p v-if="!syncStates.length" class="text-muted text-center py-4 mb-0">No sync data yet.</p>
                    <table v-else class="table table-sm table-hover align-middle mb-0 dash-table">
                        <thead class="dash-thead"><tr><th>Type</th><th>Direction</th><th>Last Run</th><th class="text-end">Records</th></tr></thead>
                        <tbody>
                            <tr v-for="state in shownStates" :key="state.entity_type + state.direction" class="dash-click" title="Click to view details" @click="openSync(state)">
                                <td class="fw-medium">{{ nice(state.entity_type) }}</td>
                                <td><small class="text-muted">{{ state.direction.replaceAll('_', ' → ') }}</small></td>
                                <td>
                                    <template v-if="lastOf(state)">
                                        <small>{{ lastOf(state).at }}</small>
                                        <i v-if="lastOf(state).via === 'cron'" class="bi bi-alarm ms-1 text-muted" title="Last run by the cron job"></i>
                                    </template>
                                    <span v-else class="dash-never">Never</span>
                                </td>
                                <td class="text-end">{{ state.records_synced ?? 0 }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div v-if="isOn('recent_activity')" :class="recentCol" :style="{ order: pos('recent_activity') }">
            <div class="card h-100">
                <div class="card-header dash-card-head d-flex justify-content-between align-items-center py-2">
                    <span class="fw-semibold"><i class="bi bi-journal-text"></i> Recent Activity</span>
                    <SmartLink href="/logs" class="dash-viewall">View all <i class="bi bi-arrow-right"></i></SmartLink>
                </div>
                <div class="card-body p-0 table-responsive dash-scroll">
                    <p v-if="!recentLogs.length" class="text-muted text-center py-4 mb-0">No activity logged yet.</p>
                    <table v-else class="table table-sm table-hover align-middle mb-0 dash-table">
                        <thead class="dash-thead"><tr><th>Time</th><th>Level</th><th>Category</th><th>Message</th></tr></thead>
                        <tbody>
                            <tr v-for="log in recentLogs" :key="log.id" class="dash-click" title="Click to view details" @click="openLog(log)">
                                <td class="text-nowrap"><small class="text-muted">{{ log.created_at }}</small></td>
                                <td><span :class="levelClass(log.level)">{{ log.level }}</span></td>
                                <td><small class="text-muted">{{ log.category }}</small></td>
                                <td><small>{{ limit(log.message) }}</small></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div v-if="isOn('sync_runs_chart')" :class="chartCol('sync_runs_chart')" :style="{ order: pos('sync_runs_chart') }">
            <div class="card h-100">
                <div class="card-header dash-card-head d-flex justify-content-between align-items-center py-2">
                    <span class="fw-semibold"><i class="bi bi-bar-chart"></i> Sync runs - last 7 days</span>
                    <SmartLink href="/sync-history" class="dash-viewall">View all <i class="bi bi-arrow-right"></i></SmartLink>
                </div>
                <div class="card-body">
                    <p v-if="!hasRuns" class="dc-empty"><i class="bi bi-bar-chart"></i>No sync runs in the last 7 days</p>
                    <div v-else class="dc-bars">
                        <div v-for="d in syncRuns" :key="d.date" class="dc-col" :title="d.date + ': ' + d.success + ' successful, ' + d.failed + ' failed'">
                            <small class="dc-val">{{ d.success + d.failed || '' }}</small>
                            <div class="dc-stack">
                                <span class="dc-seg bad" :style="{ height: barH(d.failed) + '%' }"></span>
                                <span class="dc-seg ok" :style="{ height: barH(d.success) + '%' }"></span>
                            </div>
                            <small>{{ d.date }}</small>
                        </div>
                    </div>
                    <div v-if="hasRuns" class="dc-legend"><span><i class="dc-dot ok"></i> Successful</span><span><i class="dc-dot bad"></i> Failed</span></div>
                </div>
            </div>
        </div>

        <div v-if="isOn('shopify_push_chart')" :class="chartCol('shopify_push_chart')" :style="{ order: pos('shopify_push_chart') }">
            <div class="card h-100">
                <div class="card-header dash-card-head d-flex justify-content-between align-items-center py-2">
                    <span class="fw-semibold"><i class="bi bi-pie-chart"></i> Shopify push status</span>
                    <SmartLink href="/shopify" class="dash-viewall">View all <i class="bi bi-arrow-right"></i></SmartLink>
                </div>
                <div class="card-body d-flex align-items-center justify-content-center gap-4 flex-wrap">
                    <svg viewBox="0 0 100 100" class="dc-donut" role="img" aria-label="Shopify push status">
                        <circle cx="50" cy="50" r="40" fill="none" stroke="rgba(100,116,139,.18)" stroke-width="14" />
                        <circle v-for="p in pushParts.items" :key="p.key" cx="50" cy="50" r="40" fill="none" :stroke="p.color" stroke-width="14" :stroke-dasharray="p.dash" :stroke-dashoffset="p.offset" transform="rotate(-90 50 50)" />
                        <text x="50" y="49" text-anchor="middle" class="dc-total">{{ pushParts.total.toLocaleString() }}</text>
                        <text x="50" y="62" text-anchor="middle" class="dc-sub">records</text>
                    </svg>
                    <div class="dc-legend dc-legend-col">
                        <span v-for="p in pushParts.items" :key="p.key"><i class="dc-dot" :style="{ background: p.color }"></i> {{ p.label }} <strong>{{ p.value.toLocaleString() }}</strong> <em class="dc-pct">{{ pushPct(p) }}%</em></span>
                    </div>
                </div>
            </div>
        </div>

        <div v-for="w in customBlocks" :key="w.id" :class="colOf(w)" :style="{ order: pos(w.id) }">
            <div class="card h-100">
                <div class="card-header dash-card-head d-flex justify-content-between align-items-center py-2">
                    <span class="fw-semibold"><i :class="['bi', 'bi-' + (w.icon || 'bar-chart')]"></i> {{ w.title }}</span>
                    <SmartLink v-if="w.link" :href="w.link" class="dash-viewall">View all <i class="bi bi-arrow-right"></i></SmartLink>
                </div>
                <p v-if="cdata(w).error" class="text-muted text-center py-4 mb-0">Widget unavailable.</p>

                <div v-else-if="w.type === 'table'" class="card-body p-0 table-responsive dash-scroll">
                    <p v-if="!cdata(w).rows?.length" class="text-muted text-center py-4 mb-0">No data.</p>
                    <table v-else class="table table-sm table-hover align-middle mb-0 dash-table">
                        <thead class="dash-thead"><tr><th v-for="c in cdata(w).columns" :key="c.key">{{ c.label }}</th></tr></thead>
                        <tbody>
                            <tr v-for="(r, i) in cdata(w).rows" :key="i"><td v-for="c in cdata(w).columns" :key="c.key"><small>{{ r[c.key] ?? '—' }}</small></td></tr>
                        </tbody>
                    </table>
                </div>

                <div v-else-if="w.type === 'chart'" class="card-body">
                    <p v-if="!cdata(w).items?.length" class="text-muted text-center py-4 mb-0">No data.</p>
                    <div v-else-if="w.style === 'donut'" class="d-flex align-items-center justify-content-center gap-4 flex-wrap">
                        <svg viewBox="0 0 100 100" class="dc-donut" role="img" :aria-label="w.title">
                            <circle cx="50" cy="50" r="40" fill="none" stroke="rgba(100,116,139,.18)" stroke-width="14" />
                            <circle v-for="(p, n) in donutOf(cdata(w).items).items" :key="n" cx="50" cy="50" r="40" fill="none" :stroke="p.color" stroke-width="14" :stroke-dasharray="p.dash" :stroke-dashoffset="p.offset" transform="rotate(-90 50 50)" />
                            <text x="50" y="54" text-anchor="middle" class="dc-total">{{ donutOf(cdata(w).items).total.toLocaleString() }}</text>
                        </svg>
                        <div class="dc-legend dc-legend-col">
                            <span v-for="(p, n) in donutOf(cdata(w).items).items" :key="n"><i class="dc-dot" :style="{ background: p.color }"></i> {{ p.label }} <strong>{{ p.value.toLocaleString() }}</strong></span>
                        </div>
                    </div>
                    <div v-else class="dc-bars">
                        <div v-for="(i, n) in cdata(w).items" :key="n" class="dc-col" :title="i.label + ': ' + i.value">
                            <small class="fw-semibold">{{ i.value }}</small>
                            <div class="dc-stack"><span class="dc-seg" :style="{ height: Math.round((i.value / itemsMax(cdata(w).items)) * 100) + '%', background: PALETTE[0] }"></span></div>
                            <small>{{ i.label }}</small>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Last Sync Times: details -->
    <AppModal :show="!!syncDetail" dialog-class="modal-lg modal-dialog-centered modal-dialog-scrollable" @close="syncDetail = null">
        <template v-if="syncDetail">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title mb-1"><i class="bi bi-arrow-repeat me-1"></i> {{ nice(syncDetail.entity_type) }}</h5>
                    <div class="d-flex flex-wrap gap-2 align-items-center">
                        <span :class="['badge', 'bg-' + syncHealth(syncDetail).cls]">{{ syncHealth(syncDetail).text }}</span>
                        <small class="text-muted">{{ dirText(syncDetail.direction) }}</small>
                    </div>
                </div>
                <button type="button" class="btn-close" aria-label="Close" @click="syncDetail = null"></button>
            </div>
            <div class="modal-body">
                <div class="inv-stats">
                    <div class="inv-stat"><span>Last run</span><strong>{{ lastOf(syncDetail)?.at || 'Never' }}</strong></div>
                    <div class="inv-stat"><span>Records synced</span><strong>{{ Number(syncDetail.records_synced) || 0 }}</strong></div>
                    <div class="inv-stat"><span>Successful runs</span><strong>{{ syncDetail.totals?.success ?? 0 }}</strong></div>
                    <div class="inv-stat"><span>Failed runs</span><strong>{{ syncDetail.totals?.failed ?? 0 }}</strong></div>
                </div>
                <dl class="detail-grid mt-3 mb-0">
                    <dt>Last ID</dt><dd>{{ syncDetail.last_successful_id ?? '—' }}</dd>
                    <template v-if="syncDetail.updated_at"><dt>State updated</dt><dd>{{ syncDetail.updated_at }}</dd></template>
                    <dt>Log entries</dt><dd>{{ syncDetail.totals?.total ?? 0 }}</dd>
                </dl>

                <!-- The cron job that keeps this entity up to date (Settings → Cron Jobs) -->
                <h6 class="detail-heading"><i class="bi bi-alarm"></i> Cron job</h6>
                <dl v-if="syncDetail.cron" class="detail-grid mb-0">
                    <dt>Job</dt>
                    <dd>
                        {{ syncDetail.cron.label }}
                        <span :class="['badge ms-1', syncDetail.cron.enabled ? 'bg-success' : 'bg-secondary']">{{ syncDetail.cron.enabled ? 'On' : 'Off' }}</span>
                    </dd>
                    <dt>Schedule</dt><dd>{{ syncDetail.cron.schedule }}</dd>
                    <dt>Last cron run</dt>
                    <dd v-if="syncDetail.cron.last">
                        {{ syncDetail.cron.last.at }}
                        <small class="text-muted">({{ syncDetail.cron.last.ago }})</small>
                        <span :class="['badge ms-1', syncDetail.cron.last.skipped ? 'bg-warning text-dark' : syncDetail.cron.last.ok ? 'bg-success' : 'bg-danger']">{{ syncDetail.cron.last.skipped ? 'Skipped' : syncDetail.cron.last.ok ? 'Succeeded' : 'Failed' }}</span>
                    </dd>
                    <dd v-else class="text-muted">Never run by cron</dd>
                </dl>
                <p v-else class="text-muted small mb-0">No cron job is linked to this entity.</p>
                <SmartLink v-if="syncDetail.cron" href="/settings/cron" class="small d-inline-block mt-1">Open Cron Jobs <i class="bi bi-arrow-right"></i></SmartLink>

                <h6 class="detail-heading"><i class="bi bi-clock-history"></i> Recent runs <span class="text-muted fw-normal">({{ syncDetail.recent?.length ?? 0 }})</span></h6>
                <div v-if="syncDetail.recent?.length" class="table-responsive">
                    <table class="table table-sm align-middle mb-0 inv-lines">
                        <thead><tr><th>Time</th><th>ERPLY ID</th><th>Status</th><th class="text-end">Retries</th></tr></thead>
                        <tbody>
                            <template v-for="l in syncDetail.recent" :key="l.id">
                                <tr>
                                    <td class="text-nowrap"><small>{{ l.synced_at }}</small></td>
                                    <td>{{ l.erply_entity_id ?? '—' }}</td>
                                    <td><span :class="['badge', 'bg-' + statusBadge(l.status)]">{{ l.status }}</span></td>
                                    <td class="text-end">{{ l.retry_count }}</td>
                                </tr>
                                <tr v-if="l.error_message"><td colspan="4" class="pt-0"><small class="text-danger"><i class="bi bi-exclamation-triangle-fill"></i> {{ l.error_message }}</small></td></tr>
                            </template>
                        </tbody>
                    </table>
                </div>
                <div v-else class="text-muted small">No activity recorded for this entity yet.</div>
            </div>
            <div class="modal-footer">
                <SmartLink href="/sync-history" class="btn btn-reload btn-sm me-auto">Open Sync History</SmartLink>
                <button type="button" class="btn btn-reload" @click="syncDetail = null">Close</button>
            </div>
        </template>
    </AppModal>

    <!-- Recent Activity: details -->
    <AppModal :show="!!logDetail" dialog-class="modal-lg modal-dialog-centered modal-dialog-scrollable" @close="logDetail = null">
        <template v-if="logDetail">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title mb-1"><i class="bi bi-journal-text me-1"></i> Log entry #{{ logDetail.id }}</h5>
                    <div class="d-flex flex-wrap gap-2 align-items-center">
                        <span :class="levelClass(logDetail.level)">{{ logDetail.level }}</span>
                        <span class="text-muted small">{{ logDetail.category }}</span>
                    </div>
                </div>
                <button type="button" class="btn-close" aria-label="Close" @click="logDetail = null"></button>
            </div>
            <div class="modal-body">
                <div class="inv-stats">
                    <div class="inv-stat"><span>Date &amp; time</span><strong>{{ logDetail.created_at }}</strong></div>
                    <div class="inv-stat"><span>Level</span><strong class="text-capitalize">{{ logDetail.level }}</strong></div>
                    <div class="inv-stat"><span>User</span><strong>{{ logDetail.user_id || 'System' }}</strong></div>
                    <div class="inv-stat"><span>IP</span><strong>{{ logDetail.ip_address || '—' }}</strong></div>
                </div>

                <h6 class="detail-heading"><i class="bi bi-chat-left-text"></i> Message</h6>
                <p class="mb-0" style="white-space: pre-wrap; word-break: break-word;">{{ logDetail.message }}</p>

                <template v-if="hasContext(logDetail.context)">
                    <h6 class="detail-heading"><i class="bi bi-braces"></i> Context</h6>
                    <div class="inv-raw-wrap">
                        <button type="button" class="inv-raw-copy" @click="copyCtx(logDetail.context)">
                            <i :class="['bi', copied ? 'bi-check2' : 'bi-clipboard']"></i> {{ copied ? 'Copied!' : 'Copy' }}
                        </button>
                        <pre class="inv-raw mb-0">{{ ctxText(logDetail.context) }}</pre>
                    </div>
                </template>
            </div>
            <div class="modal-footer">
                <SmartLink href="/logs" class="btn btn-reload btn-sm me-auto">Open Audit Log</SmartLink>
                <button type="button" class="btn btn-reload" @click="logDetail = null">Close</button>
            </div>
        </template>
    </AppModal>
</template>

<style>
.dash-section { margin: 0 0 .65rem; font-size: .74rem; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: var(--text-muted); }

/* KPI cards: soft icon tile + label / big number / hint */
.dash-kpis { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; }
@media (max-width: 991.98px) { .dash-kpis { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 479.98px) { .dash-kpis { gap: 10px; } .kpi { padding: 12px !important; } .kpi-icon { width: 38px !important; height: 38px !important; font-size: 1.1rem !important; } }
.kpi {
    --k: var(--accent); --k-soft: rgba(var(--accent-rgb), .12);
    display: flex; align-items: center; gap: 14px; padding: 16px 18px; min-width: 0;
    background: var(--card-bg, #fff); border: 1px solid var(--card-border, #e1e8f5); border-radius: 14px;
    box-shadow: 0 1px 2px rgba(16, 24, 40, .05); color: var(--text-main); text-decoration: none;
    transition: transform .12s, box-shadow .15s, border-color .15s;
}
.kpi:hover { transform: translateY(-2px); box-shadow: 0 8px 20px rgba(16, 24, 40, .10); border-color: var(--k); color: var(--text-main); }
.kpi-success { --k: #059669; --k-soft: rgba(16, 185, 129, .14); }
.kpi-warning { --k: #d97706; --k-soft: rgba(245, 158, 11, .16); }
.kpi-danger { --k: #dc2626; --k-soft: rgba(239, 68, 68, .13); }
.kpi-primary { --k: var(--accent); --k-soft: rgba(var(--accent-rgb), .12); }
.kpi-icon { flex: 0 0 48px; width: 48px; height: 48px; border-radius: 14px; display: flex; align-items: center; justify-content: center; font-size: 1.35rem; background: var(--k-soft); color: var(--k); }
.kpi-text { display: flex; flex-direction: column; min-width: 0; line-height: 1.2; }
.kpi-label { font-size: .74rem; font-weight: 600; letter-spacing: .04em; text-transform: uppercase; color: var(--text-muted); }
.kpi-value { font-size: 1.75rem; font-weight: 800; letter-spacing: -.02em; color: var(--k); margin: 2px 0; font-variant-numeric: tabular-nums; }
.kpi-value-sm { font-size: 1.2rem; letter-spacing: 0; margin: 4px 0; }
.kpi-sub { font-size: .76rem; color: var(--text-muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }

.dash-status { display: inline-flex; align-items: center; flex-wrap: wrap; gap: 8px; font-size: .84rem; color: var(--text-muted); padding-top: 6px; }
.dash-status strong { color: var(--text-main); font-weight: 600; }
.dash-dot { width: 9px; height: 9px; border-radius: 50%; background: #94a3b8; flex-shrink: 0; }
.dash-dot.on { background: #10b981; animation: dash-pulse 1.8s infinite; }
.dash-dot.busy { background: var(--accent); }
@keyframes dash-pulse { 0% { box-shadow: 0 0 0 0 rgba(16, 185, 129, .5); } 70% { box-shadow: 0 0 0 6px rgba(16, 185, 129, 0); } 100% { box-shadow: 0 0 0 0 rgba(16, 185, 129, 0); } }
.dash-sep { opacity: .4; }
.dash-time { font-variant-numeric: tabular-nums; }
.dash-spin { display: inline-block; animation: dash-rot .7s linear infinite; }
@keyframes dash-rot { to { transform: rotate(360deg); } }

/* KPI size: medium, with breathing room */
.dash-kpis { gap: 18px; }
.kpi { gap: 14px; padding: 15px 18px; border-radius: 14px; min-height: 84px; }
.kpi-icon { flex: 0 0 44px; width: 44px; height: 44px; border-radius: 12px; font-size: 1.2rem; }
.kpi-text { gap: 3px; }
.kpi-label { font-size: .7rem; letter-spacing: .05em; }
.kpi-value { font-size: 1.55rem; margin: 0; line-height: 1.15; }
.kpi-value-sm { font-size: 1.15rem; margin: 2px 0; }
.kpi-sub { font-size: .74rem; }
.dash-section { margin-bottom: .75rem; font-size: .72rem; }
.dash-kpis.mb-4 { margin-bottom: 1.75rem !important; }
@media (max-width: 991.98px) { .dash-kpis { gap: 14px; } }
@media (max-width: 479.98px) { .dash-kpis { gap: 10px; } .kpi { padding: 11px 12px !important; min-height: 70px; } .kpi-icon { width: 38px !important; height: 38px !important; flex-basis: 38px !important; font-size: 1.05rem !important; } .kpi-value { font-size: 1.3rem; } }

/* Keep long values (e.g. "Connected") inside the card on narrow screens */
.kpi-text { flex: 1 1 0; min-width: 0; }
.kpi-label, .kpi-value, .kpi-sub { max-width: 100%; overflow: hidden; text-overflow: ellipsis; }
.kpi-value-sm { white-space: nowrap; }
@media (max-width: 575.98px) {
    .kpi { gap: 10px; }
    .kpi-value-sm { font-size: .95rem; }
    .kpi-label { font-size: .64rem; letter-spacing: .03em; }
}

.dash-viewall { display: inline-flex; align-items: center; gap: 6px; padding: 4px 12px; border-radius: 999px; font-size: .78rem; font-weight: 600; text-decoration: none; color: var(--accent-dark); background: rgba(var(--accent-rgb), .1); transition: background .15s, color .15s; }
.dash-viewall .bi { font-size: .8rem; transition: transform .15s; }
.dash-viewall:hover { background: var(--accent); color: #fff; }
.dash-viewall:hover .bi { transform: translateX(3px); }
[data-bs-theme="dark"] .dash-viewall { color: var(--accent-light); }
.dash-kpis-5 { grid-template-columns: repeat(5, minmax(0, 1fr)); }
@media (max-width: 1199.98px) { .dash-kpis-5 { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
@media (max-width: 767.98px) { .dash-kpis-5 { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
.sp-head, .sp-row { display: grid; grid-template-columns: 1.2fr 2fr .7fr .7fr .7fr 1.4fr; align-items: center; gap: 12px; padding: 11px 18px; }
.sp-head { font-size: .68rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--text-muted); background: rgba(100, 116, 139, .08); border-bottom: 1px solid var(--card-border, #e1e8f5); }
.sp-row { color: var(--text-main); text-decoration: none; border-bottom: 1px solid var(--card-border, #e1e8f5); transition: background .12s; }
.sp-row:last-child { border-bottom: 0; }
.sp-row:hover { background: rgba(var(--accent-rgb), .06); color: var(--text-main); }
.sp-c { text-align: center; }
.sp-type { display: flex; align-items: center; gap: 10px; font-weight: 600; }
.sp-type .bi { width: 32px; height: 32px; border-radius: 10px; display: grid; place-items: center; color: var(--accent); background: rgba(var(--accent-rgb), .12); }
.sp-prog { display: flex; flex-direction: column; gap: 4px; min-width: 0; }
.sp-prog small { font-size: .72rem; color: var(--text-muted); }
.sp-bar { display: flex; height: 8px; border-radius: 999px; overflow: hidden; background: rgba(100, 116, 139, .15); }
.sp-fill.ok { background: #10b981; } .sp-fill.warn { background: #f59e0b; } .sp-fill.bad { background: #ef4444; }
.sp-pill { display: inline-block; min-width: 46px; padding: 3px 10px; border-radius: 999px; font-size: .82rem; font-weight: 700; font-variant-numeric: tabular-nums; }
.sp-pill.ok { color: #047857; background: rgba(16, 185, 129, .15); } .sp-pill.warn { color: #b45309; background: rgba(245, 158, 11, .18); } .sp-pill.bad { color: #b91c1c; background: rgba(239, 68, 68, .15); }
.sp-pill.zero { color: var(--text-muted); background: rgba(100, 116, 139, .1); font-weight: 500; }
.sp-last { font-size: .8rem; color: var(--text-muted); }
@media (max-width: 767.98px) {
    .sp-head { display: none; }
    .sp-row { grid-template-columns: 1fr 1fr 1fr; row-gap: 8px; }
    .sp-type, .sp-prog, .sp-last { grid-column: 1 / -1; }
}
.dash-click { cursor: pointer; }

/* Chart widgets */
.dc-bars { display: flex; align-items: flex-end; gap: 10px; height: 170px; }
.dc-col { flex: 1; min-width: 0; height: 100%; display: flex; flex-direction: column; align-items: center; gap: 6px; }
.dc-col small { font-size: .68rem; color: var(--text-muted); white-space: nowrap; }
.dc-stack { flex: 1; width: 100%; max-width: 38px; display: flex; flex-direction: column; justify-content: flex-end; background: rgba(100, 116, 139, .08); border-radius: 6px; overflow: hidden; }
.dc-seg { display: block; width: 100%; transition: height .3s; }
.dc-seg.ok, .dc-dot.ok { background: #10b981; } .dc-seg.bad, .dc-dot.bad { background: #ef4444; }
.dc-legend { display: flex; gap: 16px; justify-content: center; margin-top: 12px; font-size: .78rem; color: var(--text-muted); }
.dc-legend-col { flex-direction: column; gap: 8px; margin-top: 0; justify-content: flex-start; }
.dc-legend strong { color: var(--text-main); margin-left: 4px; }
.dc-dot { display: inline-block; width: 10px; height: 10px; border-radius: 50%; margin-right: 4px; }
.dc-donut { width: 170px; height: 170px; }
.dc-total { font-size: 14px; font-weight: 800; fill: var(--text-main); }
.dc-sub { font-size: 5.5px; fill: var(--text-muted); }
.dash-scroll { max-height: none; overflow-y: visible; }

/* ---- Clearer blocks and tables (matches Workflow / System Monitor) ---- */
.dash-section { display: flex; align-items: center; gap: 12px; }
.dash-section::after { content: ''; flex: 1; height: 1px; background: var(--card-border, #e1e8f5); }

/* KPI cards: tone accent bar, bigger number, muted when nothing to act on */
.dash-kpis, .dash-kpis-5 { gap: 16px; }
.kpi { min-height: 88px; padding: 16px 18px; align-items: center; }
.kpi-icon { flex: 0 0 46px; width: 46px; height: 46px; }
.kpi-text { gap: 2px; justify-content: center; }
.kpi-label { font-size: .7rem; font-weight: 700; line-height: 1.2; }
/* Number cards and "Connected" cards share one value row height so icons and labels line up across the row */
.kpi-value { font-size: 1.7rem; font-weight: 700; line-height: 2rem; height: 2rem; margin: 0; display: flex; align-items: center; gap: 8px; }
.kpi-value-sm { font-size: 1.15rem; }
.kpi-sub { line-height: 1.2; min-height: 1em; }
.kpi .kpi-text .kpi-name { display: inline-block; align-self: flex-start; max-width: 100%; margin-top: 2px; padding: 0; background: none; color: var(--text-main, inherit); font-size: .85rem; font-weight: 600; line-height: 1.2; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.kpi-dot { width: 9px; height: 9px; border-radius: 50%; background: currentColor; display: inline-block; flex: 0 0 auto; }
.kpi-zero { --k: #94a3b8; --k-soft: rgba(148, 163, 184, .16); }
.kpi-zero .kpi-value { color: var(--text-muted); }

/* Card headers: icon tile + title, divider below */
.dash-card-head { padding: 12px 16px !important; border-bottom: 1px solid var(--card-border, #e1e8f5); }
.dash-card-head .fw-semibold { display: inline-flex; align-items: center; gap: 10px; }
.dash-card-head .fw-semibold > .bi { width: 30px; height: 30px; border-radius: 9px; display: inline-grid; place-items: center; font-size: .95rem; color: var(--accent); background: rgba(var(--accent-rgb), .12); }
.card:has(> .dash-card-head) { border-radius: 14px; border-color: var(--card-border, #e1e8f5); box-shadow: 0 1px 2px rgba(16, 24, 40, .05); overflow: hidden; }

/* Tables: quiet header, roomier rows, muted secondary text */
.dash-table thead th, .dash-thead th { font-size: .68rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--text-muted); background: rgba(100, 116, 139, .08); border-bottom: 0; white-space: nowrap; padding: .65rem .9rem; }
.dash-table tbody td { padding: .65rem .9rem; border-color: var(--card-border, #eef1f6); }
.dash-table tbody tr:hover > td { background: rgba(var(--accent-rgb), .06); }
.dash-table td small { font-size: .84rem; }
.dash-table td.text-end { font-variant-numeric: tabular-nums; }
/* Pills: one height / radius / weight everywhere, with a tinted border for contrast */
.dash-never, .sp-pill { display: inline-flex; align-items: center; justify-content: center; height: 24px; padding: 0 12px; border-radius: 999px; font-size: .78rem; font-weight: 600; border: 1px solid transparent; }
.dash-never { color: var(--text-muted); background: rgba(100, 116, 139, .12); border-color: rgba(100, 116, 139, .25); }
.sp-pill { min-width: 48px; }
.sp-pill.ok { color: #047857; background: rgba(16, 185, 129, .16); border-color: rgba(16, 185, 129, .35); }
.sp-pill.warn { color: #b45309; background: rgba(245, 158, 11, .18); border-color: rgba(245, 158, 11, .4); }
.sp-pill.bad { color: #b91c1c; background: rgba(239, 68, 68, .15); border-color: rgba(239, 68, 68, .35); }
.sp-pill.zero { color: var(--text-muted); background: rgba(100, 116, 139, .1); border-color: rgba(100, 116, 139, .22); font-weight: 500; }
[data-bs-theme="dark"] .sp-pill.ok { color: #6ee7b7; } [data-bs-theme="dark"] .sp-pill.warn { color: #fcd34d; } [data-bs-theme="dark"] .sp-pill.bad { color: #fca5a5; }
.dash-viewall { height: 26px; }

/* Charts: baseline gridlines, value labels, friendly empty state */
.dc-bars { background: linear-gradient(to bottom, transparent calc(25% - 1px), rgba(100, 116, 139, .12) 25%, transparent calc(25% + 1px), transparent calc(50% - 1px), rgba(100, 116, 139, .12) 50%, transparent calc(50% + 1px), transparent calc(75% - 1px), rgba(100, 116, 139, .12) 75%, transparent calc(75% + 1px)); }
.dc-val { font-size: .72rem; font-weight: 700; color: var(--text-main); min-height: 1em; }
.dc-empty { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 6px; min-height: 170px; margin: 0; color: var(--text-muted); font-size: .9rem; border-bottom: 1px solid rgba(100, 116, 139, .25); }
.dc-empty .bi { font-size: 1.6rem; opacity: .6; }
.dc-pct { font-style: normal; font-size: .72rem; color: var(--text-muted); margin-left: 2px; }

/* KPI cards: soft round corners (last in this block, so it wins over the size rules above). A little extra side padding
   keeps the icon tile and the text clear of the round corners. */
.kpi { border-radius: var(--radius-card-pill, 16px); padding: 14px 22px 14px 18px; min-height: 88px; gap: 14px; }
.kpi-icon { flex: 0 0 46px; width: 46px; height: 46px; border-radius: 13px; font-size: 1.3rem; }
.kpi-value { font-size: 1.7rem; line-height: 2rem; height: 2rem; }
.kpi-label { font-size: .72rem; }
@media (max-width: 991.98px) {
    .kpi { min-height: 80px; padding: 12px 18px 12px 14px; }
    .kpi-icon { flex-basis: 42px; width: 42px; height: 42px; font-size: 1.2rem; }
    .kpi-value { font-size: 1.5rem; line-height: 1.8rem; height: 1.8rem; }
}
@media (max-width: 479.98px) {
    .kpi { padding: 11px 14px 11px 12px !important; min-height: 70px; gap: 12px; }
    .kpi-value { font-size: 1.3rem; line-height: 1.6rem; height: 1.6rem; }
}
</style>
