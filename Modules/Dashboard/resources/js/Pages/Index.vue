<script setup>
import PageTitle from '@/Components/PageTitle.vue';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import AppModal from '@/Components/AppModal.vue';
import { router } from '@inertiajs/vue3';
import SmartLink from '@/Components/SmartLink.vue';

const props = defineProps({
    stats: { type: Object, default: () => ({ users: 0, companies: 0, activityToday: 0, errorsToday: 0 }) },
    recentLogs: { type: Array, default: () => [] },
    widgets: { type: Array, default: () => [] }, // enabled widget ids, in display order (Settings -> Dashboard Widgets)
    activityRuns: { type: Array, default: () => [] },
    widgetStyle: { type: Object, default: () => ({ cards: {}, blocks: { overview: 'Overview' }, order: ['overview'] }) }, // names / icons / colours edited in Settings > Dashboard Widgets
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

function refresh() {
    // Skip while the tab is in the background or a refresh is still running.
    if (refreshing.value || document.hidden) return;
    refreshing.value = true;
    router.reload({
        only: ['stats', 'recentLogs', 'activityRuns', 'customData'],
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => (updatedAt.value = new Date()),
        onFinish: () => (refreshing.value = false),
    });
}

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
    if (!document.hidden && auto.value) refresh();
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

// ---- Details modal (rows are clickable) ----
const logDetail = ref(null); // a "Recent Activity" row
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

const levelClass = (level) => 'lvl lvl-' + (['error', 'warning', 'info', 'debug'].includes(level) ? level : 'debug');
const limit = (s, n = 80) => (s && s.length > n ? s.slice(0, n - 3) + '...' : s);

const isOn = (id) => props.widgets.includes(id);
const pos = (id) => props.widgets.indexOf(id);
const byPos = (cards) => cards.filter((c) => isOn(c.id)).sort((a, b) => pos(a.id) - pos(b.id));

// Names / icons / colours edited in Settings > Dashboard Widgets
const styled = (c) => {
    const o = props.widgetStyle?.cards?.[c.id];
    return o ? { ...c, label: o.title || c.label, sub: c.sub ? (o.sub || c.sub) : c.sub, icon: o.icon ? 'bi-' + o.icon : c.icon, ovTone: o.tone || null } : c;
};
const allCards = computed(() => [
    { id: 'users_total', label: 'Users', value: props.stats.users, icon: 'bi-people', href: '/users', tone: 'primary' },
    { id: 'companies_total', label: 'Companies', value: props.stats.companies, icon: 'bi-building', href: '/companies', tone: 'primary' },
    { id: 'activity_today', label: 'Activity today', value: props.stats.activityToday, sub: 'log entries today', icon: 'bi-lightning', href: '/logs', tone: 'success' },
    { id: 'errors_today', label: 'Errors today', value: props.stats.errorsToday, sub: 'need attention', icon: 'bi-exclamation-triangle', href: '/logs', tone: 'danger' },
]);
// Error cards with nothing to act on are shown muted; they turn colored only when the number is above 0.
const isZero = (c) => ['danger', 'warning'].includes(c.tone) && !c.small && Number(c.value) === 0;
const hasRuns = computed(() => props.activityRuns.some((d) => d.ok + d.bad > 0));
// Per-widget edits from Settings > Dashboard Widgets: name, icon, accent colour and chart colours.
const ov = (id) => props.widgetStyle?.cards?.[id] ?? {};
const wTitle = (id, d) => ov(id).title || d;
const wIcon = (id, d) => (ov(id).icon ? 'bi-' + ov(id).icon : d);
const wTone = (id) => (ov(id).tone ? 'wt-' + ov(id).tone : '');
const wColor = (id, k, d) => ov(id).colors?.[k] || d;
const runColors = computed(() => ({ ok: wColor('activity_chart', 'ok', '#10b981'), bad: wColor('activity_chart', 'bad', '#ef4444') }));
// Big numbers: thousands separators, and a smaller font once the number gets long so a tile never breaks.
const num = (v) => (typeof v === 'number' ? v.toLocaleString() : v);
const numSize = (v) => { const n = String(num(v) ?? '').length; return n >= 10 ? 'kpi-value-xl' : n >= 7 ? 'kpi-value-lg' : ''; };
// Block layout: headline cards, then compact tiles. Order inside a block = Settings > Dashboard Widgets.
const bySettings = (cards) => [...cards].sort((a, b) => pos(a.id) - pos(b.id));
const band = (cards) => ({ hero: null, heads: [], stats: bySettings(cards).map(styled) });
const blocks = computed(() => {
    const all = { overview: band(byPos(allCards.value)) };
    const order = props.widgetStyle?.order ?? Object.keys(all); // block order = Settings > Dashboard Widgets
    return order.filter((k) => all[k]).map((k) => ({ key: k, band: all[k] })).filter((b) => b.band.stats.length);
});
// One colour for every stat card; only an error card with a count above 0 stays red
const statTone = (c) => c.ovTone || (c.id.startsWith('errors_') ? c.tone : 'primary');

// ---- Charts (plain SVG, no chart library) ----
const runsMax = computed(() => Math.max(1, ...props.activityRuns.map((d) => d.ok + d.bad)));
const barH = (n) => Math.round((n / runsMax.value) * 100);

// Columns per section follow the number of cards, so every row is filled edge to edge (last row stretches)
const fit = (n) => ({ "--cols": n <= 5 ? n : n === 6 ? 3 : 4 });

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

// Charts / tables share a row: Recent Activity next to the chart when both show, full width when alone.
const chartCol = computed(() => (isOn('recent_activity') ? 'col-lg-5' : 'col-12'));
const recentCol = computed(() => (isOn('activity_chart') ? 'col-lg-7' : 'col-12'));
</script>

<template>

    <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-4">
        <div>
            <PageTitle />
            <p class="text-muted mb-0">Overview of your workspace.</p>
        </div>
        <div class="dash-status" :title="auto ? 'Refreshes automatically (set in Settings)' : 'Auto refresh is off (turn it on in Settings)'">
            <span :class="['dash-dot', { on: auto, busy: refreshing }]"></span>
            <span v-if="auto"><strong>Live</strong> · refreshes every {{ every }}</span>
            <span v-else><strong>Auto refresh off</strong></span>
            <span class="dash-sep">|</span>
            <span class="dash-time">Updated {{ clock(updatedAt) }}</span>
        </div>
    </div>

    <p v-if="!widgets.length" class="text-muted text-center py-5">
        All dashboard widgets are hidden. <SmartLink href="/settings/dashboard-widgets">Choose widgets in Settings</SmartLink>.
    </p>

    <template v-for="blk in blocks" :key="blk.key">
        <h6 class="dash-section">{{ widgetStyle.blocks[blk.key] }}</h6>
        <div class="dash-band mb-4">
            <div v-if="blk.band.hero || blk.band.heads.length" class="dash-band-head">
                <SmartLink v-if="blk.band.hero" :href="blk.band.hero.href" :class="['kpi', 'kpi-hero', 'kpi-' + blk.band.hero.tone]">
                    <span :class="['kpi-icon', { 'kpi-icon-logo': blk.band.hero.img }]"><img v-if="blk.band.hero.img" :class="['kpi-logo', { 'kpi-logo-square': blk.band.hero.square }]" :src="blk.band.hero.img" alt="" /><i v-else :class="['bi', blk.band.hero.icon]"></i></span>
                    <span class="kpi-text">
                        <span class="kpi-label">{{ blk.band.hero.label }}</span>
                        <span :class="['kpi-value', { 'kpi-value-sm': blk.band.hero.small }]"><i v-if="blk.band.hero.small" class="kpi-dot"></i>{{ blk.band.hero.value }}</span>
                        <span v-if="blk.band.hero.name" class="kpi-name">{{ blk.band.hero.name }}</span>
                        <span v-else-if="blk.band.hero.sub" class="kpi-sub">{{ blk.band.hero.sub }}</span>
                    </span>
                </SmartLink>
                <SmartLink v-for="h in blk.band.heads" :key="h.id" :href="h.href" :class="['kpi', 'kpi-head', 'kpi-' + statTone(h), { 'kpi-zero': isZero(h) }]">
                    <span :class="['kpi-icon', { 'kpi-icon-logo': h.img }]"><img v-if="h.img" :class="['kpi-logo', { 'kpi-logo-square': h.square }]" :src="h.img" alt="" /><i v-else :class="['bi', h.icon]"></i></span>
                    <span class="kpi-text">
                        <span class="kpi-label">{{ h.label }}</span>
                        <span :class="['kpi-value', numSize(h.value)]">{{ num(h.value) }}</span>
                        <span v-if="h.sub" class="kpi-sub">{{ h.sub }}</span>
                    </span>
                </SmartLink>
            </div>
            <div v-if="blk.band.stats.length" class="dash-band-stats">
                <component :is="c.href ? SmartLink : 'div'" v-for="c in blk.band.stats" :key="c.id" v-bind="c.href ? { href: c.href } : {}" :class="['kpi', 'kpi-' + statTone(c), { 'kpi-zero': isZero(c) }]">
                    <span class="kpi-icon"><i :class="['bi', c.icon]"></i></span>
                    <span class="kpi-text">
                        <span class="kpi-label">{{ c.lastText && !widgetStyle?.cards?.[c.id]?.title ? tileName(c.label) : c.label }}</span>
                        <span :class="['kpi-value', numSize(c.value)]">{{ num(c.value) }}</span>
                        <span v-if="c.sub && !c.lastText" class="kpi-sub">{{ c.sub }}</span>
                        <span v-if="c.lastText" class="kpi-sub kpi-last">{{ c.lastText }}</span>
                    </span>
                </component>
            </div>
        </div>
    </template>
    <h6 v-if="customCards.length" class="dash-section">Custom</h6>
    <div v-if="customCards.length" class="dash-kpis dash-fit mb-4" :style="fit(customCards.length)">
        <component :is="c.href ? SmartLink : 'div'" v-for="c in customCards" :key="c.id" v-bind="c.href ? { href: c.href } : {}" :class="['kpi', 'kpi-primary']">
            <span class="kpi-icon"><i :class="['bi', c.icon]"></i></span>
            <span class="kpi-text">
                <span class="kpi-label">{{ c.label }}</span>
                <span :class="['kpi-value', numSize(c.value)]">{{ num(c.value) }}</span>
            </span>
        </component>
    </div>

    <div class="row g-3 mb-4">
        <div v-if="isOn('recent_activity')" :class="[recentCol, wTone('recent_activity')]" :style="{ order: pos('recent_activity') }">
            <div class="card h-100">
                <div class="card-header dash-card-head d-flex justify-content-between align-items-center py-2">
                    <span class="fw-semibold"><i :class="['bi', wIcon('recent_activity', 'bi-journal-text')]"></i> {{ wTitle('recent_activity', 'Recent Activity') }}</span>
                    <SmartLink href="/logs" class="dash-viewall">View all <i class="bi bi-arrow-right"></i></SmartLink>
                </div>
                <div class="card-body p-0 table-responsive dash-scroll">
                    <p v-if="!recentLogs.length" class="text-muted text-center py-4 mb-0">No activity logged yet.</p>
                    <table v-else class="table table-sm table-hover align-middle mb-0 dash-table dash-log">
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


        <div v-if="isOn('activity_chart')" :class="[chartCol, wTone('activity_chart')]" :style="{ order: pos('activity_chart') }">
            <div class="card h-100">
                <div class="card-header dash-card-head d-flex justify-content-between align-items-center py-2">
                    <span class="fw-semibold"><i :class="['bi', wIcon('activity_chart', 'bi-bar-chart')]"></i> {{ wTitle('activity_chart', 'Activity - last 7 days') }}</span>
                    <SmartLink href="/logs" class="dash-viewall">View all <i class="bi bi-arrow-right"></i></SmartLink>
                </div>
                <div class="card-body">
                    <p v-if="!hasRuns" class="dc-empty"><i class="bi bi-bar-chart"></i>No activity in the last 7 days</p>
                    <div v-else class="dc-bars">
                        <div v-for="d in activityRuns" :key="d.date" class="dc-col" :title="d.date + ': ' + d.ok + ' entries, ' + d.bad + ' errors'">
                            <small class="dc-val">{{ d.ok + d.bad || '' }}</small>
                            <div class="dc-stack">
                                <span class="dc-seg bad" :style="{ height: barH(d.bad) + '%', background: runColors.bad }"></span>
                                <span class="dc-seg ok" :style="{ height: barH(d.ok) + '%', background: runColors.ok }"></span>
                            </div>
                            <small>{{ d.date }}</small>
                        </div>
                    </div>
                    <div v-if="hasRuns" class="dc-legend"><span><i class="dc-dot" :style="{ background: runColors.ok }"></i> Entries</span><span><i class="dc-dot" :style="{ background: runColors.bad }"></i> Errors</span></div>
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

/* Cards fill each row: columns = card count (max 4, 5 when exactly 5); a short last row stretches */
.dash-kpis.dash-fit { display: flex; flex-wrap: wrap; }
.dash-fit > .kpi { flex: 1 1 calc((100% - (var(--cols) - 1) * 16px) / var(--cols) - 0.5px); min-width: 0; }
@media (max-width: 991.98px) { .dash-fit > .kpi { flex-basis: calc(50% - 8px); } }
@media (max-width: 479.98px) { .dash-fit > .kpi { flex-basis: 100%; } }
/* Top bands: one slim horizontal status line (connection ... headline), then compact neutral tiles (name left, number right) */
.dash-band { display: flex; flex-direction: column; gap: 10px; }
.dash-band-head { display: flex; align-items: center; gap: 12px; padding: 8px 16px; border-radius: 14px; background: var(--card-bg, #fff); border: 1px solid var(--card-border, #e1e8f5); }
.dash-band-head > .kpi { flex: 0 1 auto; min-height: 0; height: auto; padding: 0; border: 0; background: none; box-shadow: none; gap: 12px; transform: none; }
.dash-band-head > .kpi:hover { transform: none; box-shadow: none; }
.dash-band-head > .kpi-hero { flex: 1 1 auto; min-width: 0; }
.dash-band-head > .kpi-head { padding-left: 18px; border-left: 1px solid var(--card-border, #e1e8f5); border-radius: 0; }
.dash-band-head > .kpi-hero + .kpi-head { margin-left: auto; }
.dash-band-head .kpi-icon { flex: 0 0 36px; width: 36px; height: 36px; border-radius: 10px; font-size: 1rem; }
.dash-band-head .kpi-text { flex: 0 1 auto; flex-direction: row; align-items: baseline; justify-content: flex-start; text-align: left; flex-wrap: wrap; gap: 2px 14px; }
.dash-band-head > .kpi-hero .kpi-text { flex: 1 1 auto; }
.dash-band-head .kpi-label, .dash-band-head .kpi-value { max-width: none; overflow: visible; }
.dash-band-head .kpi-label { font-size: .7rem; }
.dash-band-head .kpi-value, .dash-band-head .kpi-value-sm { font-size: 1.1rem; margin: 0; }
.dash-band-head .kpi-name, .dash-band-head .kpi-sub { font-size: .78rem; font-weight: 500; color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 260px; }
.dash-band-head .kpi-hero .kpi-name { color: var(--text-main); font-weight: 600; }
.dash-band-stats { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 235px), 1fr)); gap: 10px; } /* same tile width however many cards are shown; hidden cards just leave the row shorter */
.dash-band-stats > .kpi {
    display: grid; grid-template-columns: auto minmax(0, 1fr) auto; grid-template-areas: "icon label value" "icon sub value" "icon last value";
    align-items: center; column-gap: 10px; row-gap: 0; min-height: 52px; height: 100%; padding: 7px 12px; border-radius: 11px;
    background: var(--card-bg, #fff); border: 1px solid var(--card-border, #e1e8f5); box-shadow: none;
}
.dash-band-stats > .kpi:hover { transform: none; box-shadow: 0 3px 10px rgba(16, 24, 40, .08); border-color: var(--k); }
.dash-band-stats > .kpi .kpi-icon { grid-area: icon; width: 28px; height: 28px; flex: none; border-radius: 8px; font-size: .9rem; }
.dash-band-stats > .kpi .kpi-text { display: contents; }
.dash-band-stats > .kpi .kpi-label { grid-area: label; font-size: .74rem; font-weight: 700; letter-spacing: .01em; text-transform: none; color: var(--text-main); white-space: normal; line-height: 1.15; }
.dash-band-stats > .kpi .kpi-value { grid-area: value; font-size: 1.3rem; margin: 0; text-align: right; }
.dash-band-stats > .kpi .kpi-sub { grid-area: sub; font-size: .66rem; line-height: 1.2; min-height: 0; }
.dash-band-stats > .kpi .kpi-last { grid-area: last; font-size: .64rem; }
@media (max-width: 767.98px) { .dash-band-head { flex-wrap: wrap; } .dash-band-head > .kpi-head { margin-left: 0; padding-left: 0; border-left: 0; } }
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
.kpi-last { font-size: .7rem; opacity: .85; }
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

/* ---- Clearer blocks: roomier header band and tiles, bigger readable text, tone accent bar ---- */
.dash-section { margin: 0 0 .7rem; font-size: .8rem; font-weight: 800; letter-spacing: .09em; color: var(--text-main); }
.dash-band { gap: 12px; }
.dash-band-head { gap: 16px; padding: 14px 22px; border-radius: 16px; box-shadow: 0 1px 3px rgba(16, 24, 40, .07); }
.dash-band-head .kpi-icon { flex-basis: 42px; width: 42px; height: 42px; border-radius: 12px; font-size: 1.15rem; }
.dash-band-head .kpi-label { font-size: .74rem; font-weight: 800; letter-spacing: .06em; }
.dash-band-head .kpi-value, .dash-band-head .kpi-value-sm { font-size: 1.5rem; font-weight: 800; }
.dash-band-head .kpi-name, .dash-band-head .kpi-sub { font-size: .84rem; }
.dash-band-head > .kpi-head { padding-left: 24px; }
.dash-band-stats { grid-template-columns: repeat(auto-fill, minmax(min(100%, 260px), 1fr)); gap: 12px; }
.dash-band-stats > .kpi { position: relative; min-height: 72px; padding: 12px 16px 12px 20px; border-radius: 14px; column-gap: 14px; overflow: hidden; box-shadow: 0 1px 2px rgba(16, 24, 40, .05); }
.dash-band-stats > .kpi .kpi-icon { width: 38px; height: 38px; border-radius: 11px; font-size: 1.1rem; }
.dash-band-stats > .kpi .kpi-label { font-size: .86rem; font-weight: 700; line-height: 1.25; }
.dash-band-stats > .kpi .kpi-value { font-size: 1.7rem; font-weight: 800; }
.dash-band-stats > .kpi .kpi-sub { font-size: .74rem; }
.dash-band-stats > .kpi .kpi-last { font-size: .72rem; opacity: 1; color: var(--text-muted); }
.dash-band.mb-4 { margin-bottom: 1.75rem !important; }
/* Compact + mobile: smaller tiles, no coloured edge, 2 tiles per row on phones, header line wraps */
.dash-band-stats { grid-template-columns: repeat(auto-fill, minmax(min(100%, 200px), 1fr)); gap: 8px; }
.dash-band-stats > .kpi { min-height: 46px; padding: 6px 10px; column-gap: 8px; border-left-width: 1px; }
.dash-band-stats > .kpi .kpi-icon { width: 26px; height: 26px; font-size: .85rem; }
.dash-band-stats > .kpi .kpi-label { font-size: .7rem; }
.dash-band-stats > .kpi .kpi-value { font-size: 1.15rem; }
.dash-band-head { padding: 6px 12px; gap: 8px; flex-wrap: wrap; }
.dash-band-head .kpi-icon { flex-basis: 32px; width: 32px; height: 32px; font-size: .9rem; }
@media (max-width: 767.98px) {
    .dash-band-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 6px; }
    .dash-band-stats > .kpi { padding: 6px 8px; column-gap: 6px; }
    .dash-band-stats > .kpi .kpi-icon { display: none; }
    .dash-band-stats > .kpi { grid-template-columns: minmax(0, 1fr) auto; grid-template-areas: "label value" "sub value" "last value"; }
    .dash-band-stats > .kpi .kpi-value { font-size: 1.05rem; }
    .dash-band-head > .kpi { flex: 1 1 100%; }
    .dash-band-head > .kpi-head { flex: 1 1 calc(50% - 8px); padding-left: 0; border-left: 0; margin-left: 0; }
    .dash-band-head .kpi-name, .dash-band-head .kpi-sub { max-width: 100%; }
}
@media (max-width: 479.98px) { .dash-band-stats > .kpi .kpi-label { font-size: .66rem; } }
/* Last pull / push stays visible on phones too: smaller text that may wrap inside the tile instead of being hidden. */
@media (max-width: 479.98px) { .dash-band-stats > .kpi .kpi-last { display: block !important; font-size: .6rem !important; white-space: normal !important; line-height: 1.15; overflow-wrap: anywhere; } }
/* Lighter headings, and the last pull / push date always fully visible */
.dash-section { font-weight: 600; letter-spacing: .06em; font-size: .7rem; }
.dash-band-head .kpi-label { font-weight: 600; letter-spacing: .04em; font-size: .68rem; }
.dash-band-head .kpi-value, .dash-band-head .kpi-value-sm { font-weight: 600; font-size: 1.02rem; }
.dash-band-head .kpi-hero .kpi-value-sm { font-size: 1rem; }
.dash-band-head .kpi-name, .dash-band-head .kpi-sub { font-weight: 400; font-size: .76rem; }
.dash-band-head .kpi-hero .kpi-name { font-weight: 500; }
.dash-band-stats > .kpi .kpi-label { font-weight: 600; }
.dash-band-stats > .kpi .kpi-value { font-weight: 700; }
.dash-band-stats > .kpi .kpi-last { white-space: nowrap; overflow: visible; text-overflow: clip; max-width: none; font-size: .64rem; }
.dash-band-stats { grid-template-columns: repeat(auto-fill, minmax(min(100%, 215px), 1fr)); }

/* ---- Long numbers and phones ---- */
.kpi-value { white-space: nowrap; font-variant-numeric: tabular-nums; }
.dash-band-stats > .kpi .kpi-value { min-width: 0; }
.dash-band-stats > .kpi .kpi-label { min-width: 0; overflow-wrap: anywhere; }
.dash-band-stats > .kpi .kpi-value.kpi-value-lg { font-size: 1.35rem; }
.dash-band-stats > .kpi .kpi-value.kpi-value-xl { font-size: 1.05rem; }
.dash-band-head .kpi-value.kpi-value-lg { font-size: 1.25rem; }
.dash-band-head .kpi-value.kpi-value-xl { font-size: 1.05rem; }
.dash-band-head .kpi-sub { white-space: normal; }
@media (max-width: 767.98px) {
    .dash-band-head { gap: 10px 14px; padding: 12px 14px; }
    .dash-band-head > .kpi-hero { flex: 1 1 100%; }
    .dash-band-head > .kpi-head { flex: 1 1 calc(50% - 14px); padding-left: 0; border-left: 0; min-width: 0; }
    .dash-band-head .kpi-text { flex-wrap: wrap; }
    .dash-band-head .kpi-name, .dash-band-head .kpi-sub { max-width: 100%; }
}
@media (max-width: 575.98px) {
    .dash-band-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; }
    .dash-band-stats > .kpi { padding: 10px 10px 10px 14px; column-gap: 8px; min-height: 64px; }
    .dash-band-stats > .kpi .kpi-icon { width: 30px; height: 30px; font-size: .95rem; }
    .dash-band-stats > .kpi .kpi-label { font-size: .76rem; }
    .dash-band-stats > .kpi .kpi-value { font-size: 1.3rem; }
    .dash-band-stats > .kpi .kpi-value.kpi-value-lg { font-size: 1.1rem; }
    .dash-band-stats > .kpi .kpi-value.kpi-value-xl { font-size: .92rem; }
    .dash-band-stats > .kpi .kpi-last { font-size: .66rem; }
}
@media (max-width: 379.98px) { .dash-band-stats { grid-template-columns: minmax(0, 1fr); } }
/* Connection row: light grey-blue header band (tiles stay white) */
.dash-band-head { background: linear-gradient(rgba(100, 116, 139, .19), rgba(100, 116, 139, .19)), var(--card-bg, #fff); border: 0; box-shadow: none; }
.dash-band-head .kpi-label { font-weight: 700; }
.dash-band-head .kpi-value, .dash-band-head .kpi-value-sm { font-weight: 700; }
.dash-band-head .kpi-name { font-weight: 600; color: var(--text-main); }
.dash-band-head .kpi-sub { font-weight: 500; }
.dash-band-head > .kpi-head { border-left-color: rgba(100, 116, 139, .38); }
/* ---- Phones: compact connection row, stacked rows ---- */
@media (max-width: 767.98px) {
    .dash-band-head { padding: 9px 12px; gap: 6px 14px; border-radius: 12px; }
    .dash-band-head > .kpi-hero { flex: 1 1 100%; gap: 10px; }
    .dash-band-head > .kpi-hero .kpi-icon, .dash-band-head > .kpi-head .kpi-icon { flex-basis: 30px; width: 30px; height: 30px; font-size: .9rem; border-radius: 9px; }
    .dash-band-head > .kpi-hero .kpi-text { gap: 0 10px; }
    .dash-band-head > .kpi-hero .kpi-value-sm, .dash-band-head > .kpi-hero .kpi-value { font-size: .95rem; }
    .dash-band-head > .kpi-head { flex: 0 1 auto; gap: 8px; padding: 0; margin: 0; border: 0; }
    .dash-band-head > .kpi-head .kpi-icon { display: none; }
    .dash-band-head > .kpi-head .kpi-text { flex-wrap: nowrap; gap: 0 6px; align-items: baseline; }
    .dash-band-head > .kpi-head .kpi-sub { display: none; }
    .dash-band-head > .kpi-head .kpi-label { font-size: .64rem; }
    .dash-band-head > .kpi-head .kpi-value { font-size: 1.05rem; }

    .sp-row { grid-template-columns: repeat(3, 1fr); gap: 8px; padding: 10px 14px; }
    .sp-c { display: flex; flex-direction: column; align-items: center; gap: 3px; }
    .sp-c::before { content: attr(data-label); font-size: .62rem; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: var(--text-muted); }
    .sp-c .sp-pill { width: 100%; max-width: 90px; }
    .sp-last { display: flex; align-items: center; gap: 4px; font-size: .74rem; }
}
/* Phones: connection row = 2 slim lines (status + name, then the counts) */
@media (max-width: 767.98px) {
    .dash-band-head { padding: 8px 12px; gap: 4px 12px; align-items: center; }
    .dash-band-head > .kpi-hero { flex: 1 1 100%; min-height: 0; gap: 10px; align-items: center; }
    .dash-band-head > .kpi-hero .kpi-label { display: none; }
    .dash-band-head > .kpi-hero .kpi-icon { flex-basis: 28px; width: 28px; height: 28px; font-size: .85rem; }
    .dash-band-head > .kpi-hero .kpi-text { flex-wrap: wrap; gap: 0 10px; align-items: center; }
    .dash-band-head > .kpi-hero .kpi-name, .dash-band-head > .kpi-hero .kpi-sub { font-size: .74rem; max-width: 100%; }
    .dash-band-head > .kpi-head { flex: 0 0 auto; margin: 0; }
    .dash-band-head > .kpi-hero + .kpi-head { margin-left: 0; }
    .dash-band-head > .kpi-head .kpi-label { font-size: .6rem; }
    .dash-band-head > .kpi-head .kpi-value { font-size: .95rem; }
}
/* Phones: push-status rows = slim 3-line block (name + last push, thin progress, three small count chips) */
@media (max-width: 767.98px) {
    .sp-row { grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 5px 8px; padding: 9px 14px; }
    .sp-type { grid-column: 1 / 3; font-size: .9rem; gap: 8px; }
    .sp-type .bi, .sp-type i { font-size: .85rem; }
    .sp-last { grid-column: 3; grid-row: 1; justify-self: end; font-size: .68rem; text-align: right; }
    .sp-last .dash-never { height: auto; padding: 0; border: 0; background: none; font-size: .68rem; font-weight: 500; color: var(--text-muted); }
    .sp-prog { grid-column: 1 / -1; grid-row: 2; flex-direction: row; align-items: center; gap: 8px; }
    .sp-prog .sp-bar { flex: 1 1 auto; height: 5px; }
    .sp-prog small { flex: 0 0 auto; font-size: .66rem; white-space: nowrap; }
    .sp-c { grid-row: 3; flex-direction: row; justify-content: center; gap: 6px; padding: 3px 6px; border-radius: 8px; background: rgba(100, 116, 139, .07); }
    .sp-c::before { font-size: .58rem; }
    .sp-c .sp-pill { width: auto; min-width: 0; max-width: none; height: 20px; padding: 0 8px; font-size: .74rem; }
}
/* Phones: each row = a small card. Prefix beats the global "tables as cards" rule. */
@media (max-width: 767.98px) {
    .page-content table.dash-stack:has(> thead):not(.table-keep):not(.modal *) > tbody > tr { display: grid !important; grid-template-columns: 1fr 1fr; gap: 6px 12px; padding: 10px 14px; margin: 0; border: 0 !important; border-bottom: 1px solid var(--card-border, #e3eaf5) !important; border-radius: 0; box-shadow: none; background: transparent; }
    .page-content table.dash-stack:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td { display: flex !important; flex-direction: column; align-items: flex-start !important; justify-content: flex-start !important; gap: 1px; padding: 0 !important; border: 0 !important; text-align: left !important; min-width: 0; }
    .page-content table.dash-stack:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td[data-label]::before { flex: none; max-width: none; font-size: .58rem; letter-spacing: .06em; }
    .page-content table.dash-stack:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td:nth-child(1) { grid-area: 1 / 1; font-size: .98rem; font-weight: 700; }
    .page-content table.dash-stack:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td:nth-child(5) { grid-area: 1 / 2; align-items: flex-end !important; text-align: right !important; font-weight: 700; font-size: .98rem; }
    .page-content table.dash-stack:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td:nth-child(2) { grid-area: 2 / 1; }
    .page-content table.dash-stack:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td:nth-child(1)::before { display: none !important; }
    .page-content table.dash-stack:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td:nth-child(3) { grid-area: 2 / 2; }
    .page-content table.dash-stack:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td:nth-child(4) { grid-area: 3 / 1 / 3 / 3; }
}
/* Phones: force the connection row slim (beats the earlier padding/min-height rules) */
@media (max-width: 767.98px) {
    .dash-band { gap: 8px; }
    .dash-band-head { padding: 6px 10px !important; gap: 2px 12px !important; min-height: 0 !important; border-radius: 12px; }
    .dash-band-head > .kpi { min-height: 0 !important; height: auto !important; padding: 0 !important; margin: 0 !important; line-height: 1.15; }
    .dash-band-head > .kpi-hero { gap: 8px !important; }
    .dash-band-head > .kpi-hero .kpi-icon { flex-basis: 26px !important; width: 26px !important; height: 26px !important; font-size: .8rem !important; }
    .dash-band-head > .kpi-hero .kpi-value { font-size: .92rem !important; }
    .dash-band-head > .kpi-head { gap: 6px !important; }
    .dash-band-head > .kpi-head .kpi-label { font-size: .58rem !important; }
    .dash-band-head > .kpi-head .kpi-value { font-size: .88rem !important; }
    .dash-band.mb-4 { margin-bottom: 1rem !important; }
}
/* Phones: Recent Activity row = level + category + time on one line, message under it */
@media (max-width: 767.98px) {
    .page-content table.dash-log:has(> thead):not(.table-keep):not(.modal *) > tbody > tr { display: grid !important; grid-template-columns: auto 1fr auto; align-items: center; gap: 4px 10px; padding: 9px 14px; margin: 0; border: 0 !important; border-bottom: 1px solid var(--card-border, #e3eaf5) !important; border-radius: 0; box-shadow: none; background: transparent; }
    .page-content table.dash-log:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td { display: block !important; padding: 0 !important; border: 0 !important; text-align: left !important; min-width: 0; }
    .page-content table.dash-log:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td::before { display: none !important; }
    .page-content table.dash-log:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td:nth-child(2) { grid-area: 1 / 1; }
    .page-content table.dash-log:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td:nth-child(3) { grid-area: 1 / 2; }
    .page-content table.dash-log:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td:nth-child(1) { grid-area: 1 / 3; text-align: right !important; }
    .page-content table.dash-log:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td:nth-child(1) small { font-size: .68rem; }
    .page-content table.dash-log:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td:nth-child(4) { grid-area: 2 / 1 / 2 / 4; overflow-wrap: anywhere; line-height: 1.3; }
    .page-content table.dash-log:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td:nth-child(4) small { font-size: .8rem; color: var(--text-main); }
}
/* ---- Accent colour of table / chart cards (Settings > Dashboard Widgets > pencil) ---- */
.wt-primary .dash-card-head .fw-semibold > .bi { color: var(--accent); background: rgba(var(--accent-rgb), .14); }
.wt-success .dash-card-head .fw-semibold > .bi { color: #059669; background: rgba(16, 185, 129, .14); }
.wt-warning .dash-card-head .fw-semibold > .bi { color: #d97706; background: rgba(245, 158, 11, .16); }
.wt-danger .dash-card-head .fw-semibold > .bi { color: #dc2626; background: rgba(239, 68, 68, .13); }
.dash-click { cursor: pointer; }

/* Section headings: plain, dark and readable */
h6.dash-section { margin: 0 0 .7rem; font-size: .85rem; font-weight: 600; letter-spacing: .06em; line-height: 1.3; color: var(--text-main, #101828); }
h6.dash-section::after { background: var(--card-border, #e1e8f5); }
</style>
