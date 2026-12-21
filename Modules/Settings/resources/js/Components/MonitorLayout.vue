<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import { useMonitorFeed } from './useMonitorFeed.js';
import { useRealtime } from '@/composables/useRealtime';

// Shared frame for every System Monitor page: title, live status, tabs (each tab is its own page).
// Auto refresh (Settings > General): every N seconds the page emits "tick" (pages poll their light endpoints) and
// reloads only its own `monitor` prop, at most every 5 seconds. Pauses while the browser tab is hidden.
const props = defineProps({
    active: { type: String, required: true },
    standalone: { type: Boolean, default: false }, // the Security menu page: own heading, no System Monitor tabs
    subtitle: { type: String, default: '' },
    monitor: { type: Object, required: true },
    autoRefresh: { type: Boolean, default: true },
    refreshSeconds: { type: Number, default: 10 },
});
const emit = defineEmits(['tick']);
const page = usePage();
// A scan finished with new high/critical findings (or got clean): refresh the badge + banner on whichever tab is open.
useRealtime(computed(() => page.props.realtime?.monitorChannel), '.SecurityScanChanged', () => reload(), { debounce: 800 });
// Real-time CPU / memory arrive over Reverb (see useMonitorLive); this only drives the badge below.
const { connected: socketOn } = useMonitorFeed();

const tabs = [
    { key: 'summary', label: 'Summary', icon: 'bi-speedometer2', href: '/settings/system-monitor' },
    { key: 'server', label: 'Server', icon: 'bi-cpu', href: '/settings/system-monitor/server' },
    { key: 'database', label: 'Database', icon: 'bi-database', href: '/settings/system-monitor/database' },
    { key: 'cron', label: 'Cron jobs', icon: 'bi-clock-history', href: '/settings/system-monitor/cron' },
    { key: 'security', label: 'Security', icon: 'bi-shield-lock', href: '/settings/system-monitor/security' },
];
const current = computed(() => tabs.find((t) => t.key === props.active));
const every = computed(() => (props.refreshSeconds >= 60 ? props.refreshSeconds / 60 + ' min' : props.refreshSeconds + ' sec'));

let timer = null;
let lastReload = 0;
const reloading = ref(false);

function reload(extra = {}) {
    reloading.value = true;
    // Clean URL on auto reload: after "Refresh data" the URL carries ?fresh=1, which must not bust caches on every tick.
    // "Refresh data" (fresh) reloads every prop so deferred blocks are rebuilt too.
    router.get(current.value.href, extra, {
        ...(extra.fresh ? {} : { only: ['monitor'] }), preserveScroll: true, preserveState: true, replace: true,
        onFinish: () => (reloading.value = false),
    });
}
function tick() {
    if (document.hidden) return;
    emit('tick');
    if (props.active === 'database' && socketOn.value) return; // counts arrive over the socket (TablesChanged)
    if (reloading.value || Date.now() - lastReload < 5000) return;
    lastReload = Date.now();
    reload();
}
function start() {
    clearInterval(timer);
    if (props.autoRefresh) timer = setInterval(tick, props.refreshSeconds * 1000);
}
const refresh = () => reload({ fresh: 1 });
function onVisible() {
    if (!document.hidden && props.autoRefresh) tick();
}
onMounted(() => { start(); document.addEventListener('visibilitychange', onVisible); });
onBeforeUnmount(() => { clearInterval(timer); document.removeEventListener('visibilitychange', onVisible); });
watch(() => [props.autoRefresh, props.refreshSeconds], start);
</script>

<template>
    <div class="container-fluid py-3 mon-page">
        <div class="mon-top">
            <div>
                <h4 class="mb-0"><i class="bi me-2" :class="standalone ? 'bi-shield-lock' : 'bi-activity'"></i>{{ standalone ? 'Security' : 'System Monitor' }}</h4>
                <div v-if="subtitle" class="small text-muted mt-1">{{ subtitle }}</div>
            </div>
            <div class="d-flex align-items-center gap-2 gap-md-3 flex-wrap small text-muted">
                <span :title="autoRefresh ? 'Refreshes automatically (set in Settings > General)' : 'Auto refresh is off (turn it on in Settings > General)'">
                    <span v-if="socketOn"><i class="bi bi-circle-fill text-success small"></i> <strong>Live</strong> · real-time (websocket)</span>
                    <span v-else-if="autoRefresh"><i class="bi bi-circle-fill text-success small"></i> <strong>Live</strong> · every {{ every }}</span>
                    <span v-else><strong>Auto refresh off</strong></span>
                </span>
                <span>Loaded {{ monitor.generated_at }}</span>
                <button type="button" class="btn btn-sm btn-outline-secondary" @click="refresh"><i class="bi bi-arrow-repeat" :class="{ 'mon-spin': reloading }"></i> Refresh data</button>
            </div>
        </div>

        <ul v-if="!standalone" class="nav nav-tabs flex-nowrap mon-tabs mb-3">
            <li v-for="t in tabs" :key="t.key" class="nav-item">
                <Link :href="t.href" class="nav-link" :class="{ active: active === t.key }"><i class="bi me-1" :class="t.icon"></i>{{ t.label }}
                    <span v-if="t.key === 'cron' && monitor.cron_problems" class="badge text-bg-danger ms-1">{{ monitor.cron_problems }}</span>
                    <span v-if="t.key === 'security' && monitor.security_alerts" class="badge text-bg-danger ms-1">{{ monitor.security_alerts }}</span></Link>
            </li>
        </ul>

        <div v-if="monitor.security_alerts && active !== 'security'" class="alert alert-danger d-flex align-items-center justify-content-between gap-2 flex-wrap py-2" role="alert">
            <span><i class="bi bi-shield-exclamation me-2"></i><strong>Security alert:</strong> {{ monitor.security_alerts }} critical/high finding(s) in the latest file scan.</span>
            <Link href="/settings/system-monitor/security" class="btn btn-sm btn-danger">Review</Link>
        </div>

        <slot />
    </div>
</template>

<style>
/* Shared by all System Monitor pages (unscoped on purpose, every class is mon-prefixed) */
.mon-top { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 0.75rem; margin-bottom: 1rem; }
.mon-tabs { overflow-x: auto; overflow-y: hidden; }
.mon-tabs .nav-link { white-space: nowrap; }
.mon-spin { display: inline-block; animation: mon-spin 0.8s linear infinite; }
@keyframes mon-spin { to { transform: rotate(360deg); } }

.mon-card { border-radius: 14px; border-color: var(--bs-border-color-translucent, #e9ecef); box-shadow: 0 1px 2px rgba(16, 24, 40, 0.04); }
.mon-head { display: flex; align-items: center; gap: 10px; margin-bottom: 14px; }
.mon-ico { width: 32px; height: 32px; border-radius: 9px; display: inline-flex; align-items: center; justify-content: center; background: rgba(13, 148, 108, 0.12); color: #0d946c; flex: 0 0 auto; }
.mon-title { font-size: 0.72rem; font-weight: 700; letter-spacing: 0.08em; text-transform: uppercase; color: var(--bs-secondary-color, #6c757d); }
.mon-value { font-size: 2.1rem; font-weight: 600; line-height: 1.1; margin-bottom: 10px; }
.mon-value small { font-size: 1rem; font-weight: 500; color: var(--bs-secondary-color, #6c757d); margin-left: 2px; }
.mon-bar { height: 8px; border-radius: 99px; }
.mon-meta { display: flex; justify-content: space-between; gap: 8px; flex-wrap: wrap; font-size: 0.78rem; color: var(--bs-secondary-color, #6c757d); margin-top: 8px; }
.mon-sub { font-size: 0.68rem; font-weight: 700; letter-spacing: 0.08em; text-transform: uppercase; color: var(--bs-secondary-color, #6c757d); margin: 6px 0 4px; }
.mon-row { display: flex; justify-content: space-between; align-items: baseline; gap: 12px; padding: 8px 0; border-bottom: 1px solid var(--bs-border-color, #e9ecef); font-size: 0.88rem; }
.mon-row:last-child { border-bottom: 0; }
.mon-row > span { color: var(--bs-secondary-color, #6c757d); min-width: 0; }
.mon-row > strong { text-align: right; font-weight: 600; word-break: break-word; }
.mon-tile { border: 1px solid var(--bs-border-color, #e9ecef); border-radius: 12px; padding: 10px 6px; }
.mon-tile strong { display: block; font-size: 1.5rem; line-height: 1.2; }
.mon-tile span { font-size: 0.72rem; color: var(--bs-secondary-color, #6c757d); }

/* Tables: quiet header, soft row lines */
.mon-table thead th { font-size: 0.7rem; font-weight: 700; letter-spacing: 0.06em; text-transform: uppercase; color: var(--bs-secondary-color, #6c757d); background: var(--bs-tertiary-bg, #f8f9fa); border-bottom: 0; white-space: nowrap; padding-top: 0.6rem; padding-bottom: 0.6rem; }
.mon-table tbody td { padding-top: 0.55rem; padding-bottom: 0.55rem; }
.mon-filter { width: 150px; }
.mon-search { width: 200px; }
.mon-reset { white-space: nowrap; }

@media (max-width: 767.98px) {
    .mon-filters { width: 100%; }
    .mon-filter { flex: 1 1 calc(50% - 0.5rem); width: auto; min-width: 0; }
    .mon-search { flex: 1 1 100%; }
}
@media (max-width: 575.98px) {
    .mon-page .card-body { padding: 0.85rem; }
}
</style>

<style>
/* Phones: all System Monitor tabs visible at once as small chips (no sideways scrolling) */
@media (max-width: 767.98px) {
    .mon-tabs { display: grid !important; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 6px; overflow: visible !important; border: 0 !important; }
    .mon-tabs .nav-item { margin: 0 !important; min-width: 0; }
    .mon-tabs .nav-link {
        display: flex; align-items: center; justify-content: center; gap: 4px; height: 32px; padding: 0 6px !important; margin: 0 !important;
        font-size: .74rem; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
        border: 1px solid rgba(100,116,139,.2) !important; border-radius: 10px !important; background: var(--card-bg, #fff); color: var(--text-main, #334155);
    }
    .mon-tabs .nav-link .bi { margin: 0 !important; font-size: .8rem; }
    .mon-tabs .nav-link.active { background: rgba(var(--accent-rgb, 5,150,105), .14) !important; border-color: rgba(var(--accent-rgb, 5,150,105), .55) !important; color: var(--accent-dark, #047857) !important; }
    .mon-tabs .badge { font-size: .6rem; padding: 2px 5px; }
}
</style>

<style>
/* Phones: clear active tab + tighter, tidier monitor blocks */
@media (max-width: 767.98px) {
    .mon-tabs .nav-link.active { background: var(--accent-dark, #047857) !important; border-color: var(--accent-dark, #047857) !important; color: #fff !important; }
    .mon-tabs .nav-link:not(.active) { background: rgba(100,116,139,.08); }
    .mon-card > .card-body { padding: 12px !important; }
    .mon-head { gap: 8px; margin-bottom: 8px; }
    .mon-ico { width: 28px; height: 28px; border-radius: 8px; font-size: .85rem; }
    .mon-title { font-size: .66rem; letter-spacing: .04em; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .mon-over { gap: 8px !important; }
    .mon-over .min-w-0 { min-width: 0; }
    .mon-over-val { font-size: 1.3rem !important; }
    .mon-over-sub { font-size: .68rem !important; }
    .mon-bar { height: 6px; }
    .mon-row { padding: 6px 0; font-size: .8rem; }
    .mon-meta { font-size: .72rem; }
    .mon-tile { padding: 8px 4px; font-size: .72rem; }
    .mon-sub { font-size: .62rem; }
}
</style>

<style>
@media (max-width: 767.98px) {
    .mon-tabs .nav-link.active, .mon-tabs .nav-link.active * { color: #fff !important; }
    .mon-tabs .nav-link.active { background: #0f766e !important; border-color: #0f766e !important; box-shadow: 0 2px 6px rgba(15,118,110,.35); }
    .mon-tabs .nav-link { height: 34px; font-size: .76rem; }
    .mon-tabs .nav-link:not(.active) { background: #fff; color: #334155; }
    /* Refresh data: a clear filled button */
    .mon-top .btn-outline-secondary { display: inline-flex; align-items: center; gap: 6px; height: 34px; padding: 0 16px; font-size: .8rem; font-weight: 600; border-radius: 10px; background: var(--accent-dark, #0f766e); border-color: var(--accent-dark, #0f766e); color: #fff; }
    .mon-top .btn-outline-secondary:hover, .mon-top .btn-outline-secondary:active { background: var(--accent-dark, #0f766e); filter: brightness(.92); color: #fff; }
}
</style>

<style>
@media (max-width: 767.98px) {
    .mon-tabs .nav-link.active { background: rgb(var(--accent-rgb, 5,150,105)) !important; border-color: rgb(var(--accent-rgb, 5,150,105)) !important; box-shadow: 0 2px 6px rgba(var(--accent-rgb, 5,150,105), .35); }
    .mon-top { font-size: .72rem; gap: .4rem .75rem; margin-bottom: .6rem; }
    .mon-top .btn-outline-secondary { height: 26px; padding: 0 10px; font-size: .7rem; border-radius: 8px; gap: 4px; background: rgb(var(--accent-rgb, 5,150,105)); border-color: rgb(var(--accent-rgb, 5,150,105)); }
    .mon-top .btn-outline-secondary .bi { font-size: .75rem; }
}
</style>

<style>
@media (max-width: 767.98px) { .mon-top .small { font-size: .7rem !important; } .mon-top .bi-circle-fill { font-size: .5rem !important; } }
</style>

<style>
/* Phones: Refresh = round icon-only button at the right end of the Live line */
@media (max-width: 767.98px) {
    .mon-top > div:last-child { width: 100%; flex-wrap: nowrap !important; gap: 8px !important; }
    .mon-top .btn-outline-secondary {
        margin-left: auto; flex: none; width: 30px; height: 30px; padding: 0 !important; border-radius: 50%;
        font-size: 0 !important; gap: 0; justify-content: center;
    }
    .mon-top .btn-outline-secondary .bi { font-size: .95rem !important; margin: 0 !important; }
}
</style>

<style>
@media (max-width: 767.98px) {
    .mon-top h4 .badge { display: none !important; }
    .mon-top .btn-outline-secondary, .mon-top .btn-outline-secondary:hover, .mon-top .btn-outline-secondary:active, .mon-top .btn-outline-secondary:focus {
        background: transparent !important; border: 0 !important; box-shadow: none !important; filter: none; color: var(--bs-secondary-color, #64748b) !important;
    }
    .mon-top .btn-outline-secondary .bi { font-size: 1.15rem !important; }
}
</style>

<style>
/* Desktop: clear main tabs - separate pills, dark readable text, active tab filled with the theme colour */
@media (min-width: 768px) {
    .mon-tabs { display: flex !important; flex-wrap: wrap; gap: 8px; padding: 0 !important; border: 0 !important; background: transparent !important; box-shadow: none !important; overflow: visible !important; }
    .mon-tabs .nav-item { margin: 0 !important; }
    .mon-tabs .nav-link {
        display: inline-flex; align-items: center; gap: 8px; height: 40px; padding: 0 18px !important; margin: 0 !important;
        border: 1px solid rgba(100,116,139,.28) !important; border-radius: 12px !important; background: var(--card-bg, #fff) !important;
        color: #334155 !important; font-size: .92rem; font-weight: 600; box-shadow: none !important;
    }
    .mon-tabs .nav-link .bi { margin: 0 !important; font-size: 1rem; color: #64748b; }
    .mon-tabs .nav-link:hover { border-color: rgba(var(--accent-rgb, 5,150,105), .6) !important; background: rgba(var(--accent-rgb, 5,150,105), .07) !important; }
    .mon-tabs .nav-link.active, .mon-tabs .nav-link.active:hover {
        background: rgb(var(--accent-rgb, 5,150,105)) !important; border-color: rgb(var(--accent-rgb, 5,150,105)) !important; color: #fff !important;
        box-shadow: 0 3px 10px rgba(var(--accent-rgb, 5,150,105), .3) !important;
    }
    .mon-tabs .nav-link.active .bi { color: #fff; }
}
</style>

<style>
/* Active tab: soft tint + coloured text and border (not a dark solid block) */
.mon-tabs .nav-link.active, .mon-tabs .nav-link.active:hover {
    background: rgba(var(--accent-rgb, 5,150,105), .14) !important; border-color: rgba(var(--accent-rgb, 5,150,105), .6) !important;
    color: var(--accent-dark, #047857) !important; box-shadow: none !important;
}
.mon-tabs .nav-link.active *, .mon-tabs .nav-link.active .bi { color: var(--accent-dark, #047857) !important; }
</style>

<style>
@media (max-width: 767.98px) {
    .mon-tabs { gap: 8px !important; margin-bottom: 14px !important; }
    .mon-tabs .nav-link { height: 38px !important; font-size: .82rem !important; font-weight: 600; border: 1.5px solid rgba(100,116,139,.35) !important; border-radius: 12px !important; background: #fff !important; color: #1e293b !important; gap: 6px; }
    .mon-tabs .nav-link .bi { font-size: .95rem !important; color: #64748b; }
    .mon-tabs .nav-link.active, .mon-tabs .nav-link.active:hover {
        background: rgba(var(--accent-rgb, 5,150,105), .2) !important; border-color: rgb(var(--accent-rgb, 5,150,105)) !important; font-weight: 800;
        box-shadow: inset 0 -3px 0 rgb(var(--accent-rgb, 5,150,105)) !important; color: #0f172a !important;
    }
    .mon-tabs .nav-link.active *, .mon-tabs .nav-link.active .bi { color: #0f172a !important; }
}
</style>
