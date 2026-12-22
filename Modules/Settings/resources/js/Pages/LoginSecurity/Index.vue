<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { confirmDialog, confirmWithOption, pinHeaders, withMasterPin } from '@/composables/useConfirm.js';
import { ago } from '@/composables/notificationMeta.js';
import MobileToolbar from '@/Components/MobileToolbar.vue';
import MobilePanel from '@/Components/MobilePanel.vue';
import { useCompactCards } from '@/composables/useCompactCards.js';

// Login Security (super admin): every unauthorized sign-in with its IP, the username that was tried and the browser details,
// the locks, the permanent IP blacklist, the trusted IPs ("unblock permanently") and the block / unblock history.
const props = defineProps({
    events: Object, blocked: Array, trusted: Array, stats: Object, policy: Object, labels: Object, filters: Object,
    retainDays: Number, canWrite: Boolean, myIp: String,
});

const tab = ref(props.filters.tab);

// Phones: "Load more" adds the next server page under the rows already shown (desktop keeps numbered pages).
const { compact: phone } = useCompactCards();
const shown = ref([...props.events.data]);
const loadingMore = ref(false);
let appending = false;
watch(() => props.events, (ev) => {
    if (appending && ev.current_page > 1) shown.value = [...shown.value, ...ev.data];
    else shown.value = [...ev.data];
    appending = false;
});
function loadMore() {
    const url = props.events.next_page_url;
    if (!url || loadingMore.value) return;
    appending = true; loadingMore.value = true;
    router.get(url, {}, { preserveScroll: true, preserveState: true, replace: true, only: ['events'], onFinish: () => { loadingMore.value = false; appending = false; } });
}
const f = reactive({
    q: props.filters.q ?? '', event: props.filters.event ?? '', device: props.filters.device ?? '',
    date_from: props.filters.date_from ?? '', date_to: props.filters.date_to ?? '', per_page: props.filters.per_page ?? 25,
});
const active = computed(() => !!(f.q || f.event || f.device || f.date_from || f.date_to));
let timer = null;
function go() {
    const q = { ...f, tab: tab.value !== 'events' ? tab.value : undefined };
    Object.keys(q).forEach((k) => { if (!q[k] || (k === 'per_page' && Number(q[k]) === 25)) delete q[k]; });
    router.get('/settings/login-security', q, { preserveScroll: true, preserveState: true, replace: true });
}
watch(() => f.q, () => { clearTimeout(timer); timer = setTimeout(go, 350); });
watch(() => [f.event, f.device, f.date_from, f.date_to, f.per_page], go);
watch(tab, go);
const reset = () => Object.assign(f, { q: '', event: '', device: '', date_from: '', date_to: '' });
const filterIp = (ip) => { f.q = ip; tab.value = 'events'; };
const showAttempts = () => { reset(); f.event = 'attempts'; tab.value = 'events'; };
const showLocks = () => { reset(); f.event = 'locked'; tab.value = 'events'; };

// Protection settings (moved here from Settings > General): saving asks for the master password.
const settingsOpen = ref(false);
const pf = reactive({ lock: String(props.policy.lock_after), block: String(props.policy.block_after), unblock: String(props.policy.unblock_after ?? 0), local: !!props.policy.block_local });
const pErr = ref({});
const pLockBad = computed(() => { const v = Number(pf.lock); return !(Number.isInteger(v) && v >= 1 && v <= 20); });
const pBlockBad = computed(() => { const v = Number(pf.block); return !(Number.isInteger(v) && v >= 0 && v <= 100) || (v > 0 && v <= Number(pf.lock)); });
const pUnblockBad = computed(() => { const v = Number(pf.unblock); return !(Number.isInteger(v) && v >= 0 && v <= 720); });
const pBad = computed(() => pLockBad.value || pBlockBad.value || pUnblockBad.value);
const pSaving = ref(false);
function savePolicy() {
    if (pBad.value) return;
    pErr.value = {};
    withMasterPin({ title: 'Save login protection', message: 'Enter your master password to save these numbers.', confirmText: 'Save' }, (pin) => new Promise((resolve) => {
        pSaving.value = true;
        router.post('/settings/login-security/policy', { login_lock_after: Number(pf.lock), login_block_after: Number(pf.block), login_unblock_after_hours: Number(pf.unblock), login_block_local: pf.local }, {
            headers: pinHeaders(pin), preserveScroll: true,
            onSuccess: () => { settingsOpen.value = false; resolve(null); },
            onError: (e) => { if (e.master_password) { resolve(String(e.master_password)); return; } pErr.value = e; resolve(null); },
            onFinish: () => { pSaving.value = false; },
        });
    }));
}
// "in 3 h" / "in 20 min" for a blocked IP that will be released by itself
function until(iso) {
    if (!iso) return '';
    const m = Math.round((new Date(iso).getTime() - Date.now()) / 60000);
    if (m <= 0) return 'any moment';
    return m < 90 ? 'in ' + m + ' min' : m < 2880 ? 'in ' + Math.round(m / 60) + ' h' : 'in ' + Math.round(m / 1440) + ' days';
}

const detail = ref(null);
const ADMIN = ['manual_blocked', 'unblocked', 'trusted_added', 'trusted_removed'];
const byAdmin = (e) => ADMIN.includes(e.event);
const onEsc = (ev) => { if (ev.key === 'Escape') detail.value = null; };
onMounted(() => window.addEventListener('keydown', onEsc));
onBeforeUnmount(() => window.removeEventListener('keydown', onEsc));
const copied = ref(false);
async function copy(text) { try { await navigator.clipboard.writeText(text); copied.value = true; setTimeout(() => { copied.value = false; }, 1500); } catch { /* ignore */ } }
const isBlocked = (ip) => props.blocked.some((b) => b.ip === ip);
const isTrusted = (ip) => props.trusted.some((t) => t.entry === ip);
const TONE = { warning: 'text-bg-warning', danger: 'text-bg-danger', success: 'text-bg-success' };
const badge = (e) => TONE[props.labels[e]?.tone] ?? 'text-bg-secondary';
const label = (e) => props.labels[e]?.label ?? e;
const DEVICE_ICON = { desktop: 'bi-pc-display', mobile: 'bi-phone', tablet: 'bi-tablet', bot: 'bi-robot', unknown: 'bi-question-circle' };
const fmt = (iso) => (iso ? new Date(iso).toLocaleString(undefined, { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', second: '2-digit' }) : '');
const fmtDb = (s) => (s ? new Date(s.replace(' ', 'T')).toLocaleString(undefined, { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '-');
const attempt = (e) => ['wrong_password', 'unknown_user', 'wrong_2fa', 'ip_not_allowed'].includes(e.event);

// IP / range checks for the add boxes (the server checks again).
const V4 = /^(25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)(\.(25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)){3}$/;
const V6 = /^[0-9a-f:]+$/i;
const isIp = (s) => V4.test(s) || (s.includes(':') && V6.test(s) && s.split(':').length >= 3 && s.split(':').length <= 8);
const isRange = (s) => { const [ip, p] = s.split('/'); return s.includes('/') ? isIp(ip) && /^\d{1,3}$/.test(p) && Number(p) <= (ip.includes(':') ? 128 : 32) : isIp(s); };

const blockIp = ref('');
const blockOk = computed(() => isIp(blockIp.value.trim()));
const blockHint = computed(() => (blockIp.value.trim() && !blockOk.value ? 'Enter a full IP address, like 203.0.113.7' : ''));
const trustIp = ref('');
const trustNote = ref('');
const trustOk = computed(() => isRange(trustIp.value.trim()));
const trustHint = computed(() => (trustIp.value.trim() && !trustOk.value ? 'Enter an IP like 203.0.113.7 or a range like 203.0.113.0/24' : ''));

async function block(ip) {
    if (!(await confirmDialog({ title: 'Block IP permanently', message: `${ip} will get "Access denied" on every page until you unblock it.`, confirmText: 'Block', tone: 'danger' }))) return;
    router.post('/settings/blocked-ips', { ip }, { preserveScroll: true, onSuccess: () => { blockIp.value = ''; } });
}
// Unblocking and trusting an IP ask for the master password (4 digit PIN from My Profile); a wrong one asks again.
const withPin = (options, send) => withMasterPin(options, (pin) => new Promise((resolve) => send({
    headers: pinHeaders(pin), preserveScroll: true,
    onSuccess: () => resolve(null), onError: (e) => resolve(e.master_password ?? null), onCancel: () => resolve(null),
})));
async function unblock(ip) {
    const r = await confirmWithOption({
        title: 'Unblock IP', message: `Allow ${ip} to reach the app again? Its wrong-attempt count starts from zero.`, confirmText: 'Continue',
        checkboxLabel: 'Unblock permanently (trust this IP)', checkboxHint: 'A trusted IP is never counted, locked or blocked again, even after many wrong attempts.',
    });
    if (!r) return;
    await withPin({ title: 'Master password', message: `Enter your master password to unblock ${ip}.`, confirmText: 'Unblock' },
        (opts) => router.delete('/settings/blocked-ips', { data: { ip, trust: r.checked ? 1 : 0 }, ...opts }));
}
async function addTrusted() {
    if (!trustOk.value) return;
    const entry = trustIp.value.trim();
    const note = trustNote.value.trim() || null;
    await withPin({ title: 'Master password', message: `Enter your master password to trust ${entry}.`, confirmText: 'Trust' },
        (opts) => router.post('/settings/trusted-ips', { entry, note }, { ...opts, onSuccess: () => { trustIp.value = ''; trustNote.value = ''; opts.onSuccess(); } }));
}
async function untrust(entry) {
    if (!(await confirmDialog({ title: 'Remove trusted IP', message: `${entry} will be locked and blocked like any other IP when it makes too many wrong attempts.`, confirmText: 'Remove', tone: 'danger' }))) return;
    router.delete('/settings/trusted-ips', { data: { entry }, preserveScroll: true });
}
const trustCurrent = () => { trustIp.value = props.myIp; };
// Blocked / trusted lists are small: paged in the browser, 10 a page.
const PAGE = 10;
const bPage = ref(1);
const tPage = ref(1);
const bPages = computed(() => Math.max(1, Math.ceil(props.blocked.length / PAGE)));
const tPages = computed(() => Math.max(1, Math.ceil(props.trusted.length / PAGE)));
watch(bPages, (n) => { if (bPage.value > n) bPage.value = n; });
watch(tPages, (n) => { if (tPage.value > n) tPage.value = n; });
const pagedBlocked = computed(() => props.blocked.slice((bPage.value - 1) * PAGE, bPage.value * PAGE));
const pagedTrusted = computed(() => props.trusted.slice((tPage.value - 1) * PAGE, tPage.value * PAGE));
</script>

<template>
    <Head title="Login Security" />
    <div class="container-fluid py-3 ls-page">
        <!-- Header -->
        <div class="ls-hero mb-3">
            <div class="ls-hero-icon"><i class="bi bi-shield-exclamation"></i></div>
            <div class="flex-grow-1">
                <h4 class="m-0">Login Security</h4>
                <div class="text-muted small">Every unauthorized sign-in, who tried it and from which browser, and the IPs that are blocked or trusted.</div>
            </div>
            <div class="ls-rules">
                <span v-if="policy.unblock_after" class="ls-rule"><i class="bi bi-unlock"></i> Auto-unblock after <b>{{ policy.unblock_after }} h</b></span>
                <span class="ls-rule"><i class="bi bi-lock"></i> Lock + critical alert after <b>{{ policy.lock_after }}</b></span>
                <span class="ls-rule"><i class="bi bi-slash-circle"></i> {{ policy.block_after ? 'Permanent block after ' + policy.block_after : 'Permanent block is off' }}</span>
                <button type="button" class="btn btn-sm btn-outline-secondary" :aria-expanded="settingsOpen" @click="settingsOpen = !settingsOpen"><i class="bi bi-sliders me-1"></i>Protection settings</button>
            </div>
        </div>

        <!-- Protection settings (open with the button in the header) -->
        <div v-if="settingsOpen" class="ls-set mb-3">
            <div class="ls-set-title"><i class="bi bi-sliders me-1"></i> Protection settings <span class="text-muted fw-normal">· all companies</span></div>
            <div class="ls-set-grid">
                <div class="ls-set-f">
                    <label for="pf_lock">Lock + critical alert after</label>
                    <div class="input-group input-group-sm"><input id="pf_lock" v-model="pf.lock" type="number" min="1" max="20" :class="['form-control', { 'is-invalid': pLockBad || pErr.login_lock_after }]" :disabled="!canWrite" /><span class="input-group-text">attempts</span></div>
                    <div v-if="pLockBad || pErr.login_lock_after" class="text-danger small">{{ pErr.login_lock_after || 'Use 1 to 20.' }}</div>
                    <div v-else class="form-text">IP is locked for 60 seconds.</div>
                </div>
                <div class="ls-set-f">
                    <label for="pf_block">Block IP permanently after</label>
                    <div class="input-group input-group-sm"><input id="pf_block" v-model="pf.block" type="number" min="0" max="100" :class="['form-control', { 'is-invalid': pBlockBad || pErr.login_block_after }]" :disabled="!canWrite" /><span class="input-group-text">attempts</span></div>
                    <div v-if="pBlockBad || pErr.login_block_after" class="text-danger small">{{ pErr.login_block_after || 'Use 0 (never) or a number above the lock number.' }}</div>
                    <div v-else class="form-text">0 = never block.</div>
                </div>
                <div class="ls-set-f">
                    <label for="pf_unblock">Unblock automatically after</label>
                    <div class="input-group input-group-sm"><input id="pf_unblock" v-model="pf.unblock" type="number" min="0" max="720" :class="['form-control', { 'is-invalid': pUnblockBad || pErr.login_unblock_after_hours }]" :disabled="!canWrite" /><span class="input-group-text">hours</span></div>
                    <div v-if="pUnblockBad || pErr.login_unblock_after_hours" class="text-danger small">{{ pErr.login_unblock_after_hours || 'Use 0 to 720.' }}</div>
                    <div v-else class="form-text">0 = only an admin unblocks.</div>
                </div>
                <div class="ls-set-f ls-set-sw">
                    <div class="form-check form-switch m-0"><input id="pf_local" v-model="pf.local" class="form-check-input" type="checkbox" role="switch" :disabled="!canWrite" /><label class="form-check-label" for="pf_local">Also block local / private IPs</label></div>
                    <div class="form-text">For testing only. Normally 127.0.0.1 and LAN IPs are never blocked.</div>
                </div>
            </div>
            <div class="ls-set-actions">
                <button type="button" class="btn btn-sm btn-outline-secondary" @click="settingsOpen = false">Close</button>
                <button v-if="canWrite" type="button" class="btn btn-sm btn-primary" :disabled="pBad || pSaving" @click="savePolicy"><i class="bi bi-check-lg me-1"></i>Save</button>
            </div>
        </div>

        <!-- Phones: Stats / Filters chips show or hide these blocks (always visible on desktop) -->
        <MobileToolbar :stats-hint="stats.attempts_24h" :filters-count="[f.q, f.event, f.device, f.date_from, f.date_to].filter(Boolean).length" />
        <MobilePanel kind="stats">
        <!-- Summary (click a card to open it) -->
        <div class="ls-stats mb-3">
            <button type="button" class="ls-stat" @click="tab = 'blocked'"><span class="ls-ico bg-danger-subtle text-danger"><i class="bi bi-slash-circle"></i></span><span><span class="ls-n">{{ stats.blocked }}</span><span class="ls-l">Blocked IPs</span></span></button>
            <button type="button" class="ls-stat" @click="showAttempts"><span class="ls-ico bg-warning-subtle text-warning-emphasis"><i class="bi bi-exclamation-triangle"></i></span><span><span class="ls-n">{{ stats.attempts_24h }}</span><span class="ls-l">Unauthorized attempts, 24 h</span></span></button>
            <button type="button" class="ls-stat" @click="showLocks"><span class="ls-ico bg-danger-subtle text-danger"><i class="bi bi-lock"></i></span><span><span class="ls-n">{{ stats.locks_24h }}</span><span class="ls-l">Locks, 24 h</span></span></button>
            <button type="button" class="ls-stat" @click="tab = 'trusted'"><span class="ls-ico bg-success-subtle text-success"><i class="bi bi-patch-check"></i></span><span><span class="ls-n">{{ trusted.length }}</span><span class="ls-l">Trusted IPs</span></span></button>
        </div>
        <div v-if="stats.top_ips.length" class="ls-top mb-3">
            <span class="text-muted small"><i class="bi bi-fire me-1"></i>Most active IPs, 24 h</span>
            <button v-for="t in stats.top_ips" :key="t.ip" type="button" class="ls-chip" :title="'Show only ' + t.ip" @click="filterIp(t.ip)"><span class="font-monospace">{{ t.ip }}</span><b>{{ t.n }}</b></button>
        </div>
        </MobilePanel>

        <!-- Tabs -->
        <div class="ls-tabs mb-3" role="tablist">
            <button type="button" role="tab" :class="['ls-tab', { on: tab === 'events' }]" @click="tab = 'events'"><i class="bi bi-list-ul"></i> Attempts<span class="ls-lg">&nbsp;&amp; history</span> <span class="ls-count">{{ events.total }}</span></button>
            <button type="button" role="tab" :class="['ls-tab', { on: tab === 'blocked' }]" @click="tab = 'blocked'"><i class="bi bi-slash-circle"></i> Blocked IPs <span :class="['ls-count', { red: blocked.length }]">{{ blocked.length }}</span></button>
            <button type="button" role="tab" :class="['ls-tab', { on: tab === 'trusted' }]" @click="tab = 'trusted'"><i class="bi bi-patch-check"></i> Trusted IPs <span class="ls-count">{{ trusted.length }}</span></button>
        </div>

        <!-- Attempts & history -->
        <div v-show="tab === 'events'">
            <MobilePanel kind="filters">
            <div class="ls-bar mb-3">
                <div class="ls-f ls-grow"><label>Search</label><div class="ls-search"><i class="bi bi-search"></i><input v-model="f.q" type="search" class="form-control form-control-sm" placeholder="IP, username, browser, admin" /></div></div>
                <div class="ls-f"><label>What happened</label>
                    <select v-model="f.event" class="form-select form-select-sm">
                        <option value="">Everything</option>
                        <option value="attempts">All wrong attempts</option>
                        <option v-for="(l, k) in labels" :key="k" :value="k">{{ l.label }}</option>
                    </select>
                </div>
                <div class="ls-f"><label>Device</label>
                    <select v-model="f.device" class="form-select form-select-sm"><option value="">Any</option><option value="desktop">Desktop</option><option value="mobile">Mobile</option><option value="tablet">Tablet</option><option value="bot">Script / bot</option></select>
                </div>
                <div class="ls-f"><label>From</label><input v-model="f.date_from" type="date" class="form-control form-control-sm" :max="f.date_to || undefined" /></div>
                <div class="ls-f"><label>To</label><input v-model="f.date_to" type="date" class="form-control form-control-sm" :min="f.date_from || undefined" /></div>
                <div class="ls-f ls-narrow"><label>Show</label><select v-model="f.per_page" class="form-select form-select-sm"><option :value="10">10</option><option :value="25">25</option><option :value="50">50</option><option :value="100">100</option></select></div>
                <button v-if="active" type="button" class="btn btn-sm btn-outline-secondary" @click="reset"><i class="bi bi-arrow-counterclockwise me-1"></i>Reset</button>
            </div>
            </MobilePanel>

            <div v-if="!events.data.length" class="ls-empty"><i class="bi bi-shield-check"></i><div class="fw-semibold">{{ active ? 'Nothing matches these filters' : 'All quiet' }}</div><div class="text-muted small">{{ active ? 'Try another filter.' : 'No unauthorized sign-in has been recorded yet.' }}</div></div>
            <div v-else class="ls-card">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0 ls-table ls-ev">
                        <thead><tr><th>When</th><th>What</th><th>IP</th><th>Username tried</th><th>Browser</th><th>Count</th><th></th></tr></thead>
                        <tbody>
                            <template v-for="e in shown" :key="e.id">
                                <tr class="ls-row" tabindex="0" title="Click for details" @click="detail = e" @keydown.enter="detail = e">
                                    <td class="text-nowrap ev-when"><div class="fw-semibold">{{ ago(e.at) }}</div><div class="small text-muted">{{ fmt(e.at) }}</div></td>
                                    <td class="ev-what"><span :class="['badge', badge(e.event)]">{{ label(e.event) }}</span><div v-if="e.actor" class="small text-muted mt-1">by {{ e.actor }}</div></td>
                                    <td class="text-nowrap ev-ip">
                                        <a href="#" class="font-monospace text-decoration-none" title="Show only this IP" @click.prevent.stop="filterIp(e.ip)">{{ e.ip }}</a>
                                        <div class="mt-1">
                                            <span v-if="isBlocked(e.ip)" class="badge text-bg-danger me-1">blocked</span>
                                            <span v-if="isTrusted(e.ip)" class="badge text-bg-success">trusted</span>
                                        </div>
                                    </td>
                                    <td class="ev-user">
                                        <template v-if="e.username"><span class="fw-semibold">{{ e.username }}</span><span v-if="e.user_id" class="badge text-bg-info ms-1" title="This is a real account">real account</span></template>
                                        <span v-else class="text-muted">-</span>
                                    </td>
                                    <td class="ev-browser">
                                        <template v-if="e.browser && !byAdmin(e)"><i :class="['bi me-1', DEVICE_ICON[e.device] || DEVICE_ICON.unknown]"></i>{{ e.browser }}<div class="small text-muted">{{ e.os }} &middot; {{ e.device }}</div></template>
                                        <span v-else class="text-muted">-</span>
                                    </td>
                                    <td class="text-nowrap ev-count">
                                        <span v-if="attempt(e) && e.strikes" class="ls-strikes"><b>{{ e.strikes }}</b><span v-if="policy.block_after"> / {{ policy.block_after }}</span></span>
                                        <span v-else-if="e.event === 'locked'">{{ e.lock_seconds }}s lock</span>
                                        <span v-else class="text-muted">-</span>
                                    </td>
                                    <td class="text-end text-nowrap ev-act" @click.stop>
                                        <template v-if="canWrite && e.ip !== myIp && !isTrusted(e.ip)">
                                            <button v-if="isBlocked(e.ip)" type="button" class="btn btn-sm btn-outline-success" @click="unblock(e.ip)"><i class="bi bi-unlock"></i> Unblock</button>
                                            <button v-else type="button" class="btn btn-sm btn-outline-danger" @click="block(e.ip)"><i class="bi bi-slash-circle"></i> Block</button>
                                        </template>
                                        <i class="bi bi-chevron-right ms-2 text-muted"></i>
                                    </td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="ls-pager"><span class="text-muted small">{{ phone ? 'Showing ' + shown.length : 'Showing ' + (events.from ?? 0) + '-' + (events.to ?? 0) }} of {{ events.total }}</span></div>
            <div v-if="phone" class="ls-more text-center mt-2">
                <button v-if="events.next_page_url" type="button" class="btn w-100" :disabled="loadingMore" @click="loadMore">
                    <span v-if="loadingMore" class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>{{ loadingMore ? 'Loading…' : 'Load more' }}
                    <small class="opacity-75 ms-1">({{ shown.length }} of {{ events.total }})</small>
                </button>
                <small v-else-if="shown.length" class="text-muted">All {{ events.total }} loaded</small>
            </div>
            <nav v-if="!phone && events.last_page > 1" class="d-flex gap-1 justify-content-center mt-3 flex-wrap" aria-label="Pages">
                <template v-for="l in events.links" :key="l.label">
                    <Link v-if="l.url" :href="l.url" preserve-scroll :class="['btn btn-sm', l.active ? 'btn-primary' : 'btn-outline-secondary']" v-html="l.label" />
                    <span v-else class="btn btn-sm btn-outline-secondary disabled" v-html="l.label"></span>
                </template>
            </nav>
            <p class="text-muted small mt-3 mb-0"><i class="bi bi-info-circle me-1"></i>History is kept for {{ retainDays }} days. Passwords are never stored; a typed username that looks like a password is hidden.</p>
        </div>

        <!-- Blocked IPs -->
        <div v-show="tab === 'blocked'">
            <div v-if="canWrite" class="ls-add mb-3">
                <div class="ls-add-title"><i class="bi bi-slash-circle text-danger"></i> Block an IP by hand</div>
                <div class="ls-add-row">
                    <input v-model="blockIp" type="text" :class="['form-control form-control-sm', { 'is-invalid': blockHint }]" placeholder="e.g. 203.0.113.7" @keydown.enter.prevent="blockOk && block(blockIp.trim())" />
                    <button type="button" class="btn btn-sm btn-danger text-nowrap" :disabled="!blockOk" @click="block(blockIp.trim())"><i class="bi bi-slash-circle me-1"></i>Block permanently</button>
                </div>
                <div v-if="blockHint" class="text-danger small mt-1">{{ blockHint }}</div>
            </div>
            <div v-if="!blocked.length" class="ls-empty"><i class="bi bi-shield-check"></i><div class="fw-semibold">No IP is blocked</div><div class="text-muted small">IPs are blocked automatically after {{ policy.block_after || 'many' }} consecutive unauthorized attempts.</div></div>
            <div v-else class="ls-card">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0 ls-table ls-bl">
                        <thead><tr><th>IP</th><th>Wrong attempts</th><th>Why / by</th><th>Blocked</th><th>Last seen</th><th>Blocked requests</th><th>Last browser</th><th></th></tr></thead>
                        <tbody>
                            <tr v-for="b in pagedBlocked" :key="b.ip">
                                <td class="bl-ip"><a href="#" class="font-monospace text-decoration-none" title="Show its history" @click.prevent="filterIp(b.ip)">{{ b.ip }}</a></td>
                                <td>{{ b.strikes }}</td>
                                <td>{{ b.reason || '-' }}<div class="small text-muted">by {{ b.blocked_by || 'system' }}</div></td>
                                <td class="text-nowrap">{{ fmtDb(b.blocked_at) }}<div v-if="b.expires_at" class="small text-muted"><i class="bi bi-unlock me-1"></i>unblocks {{ until(b.expires_at) }}</div></td>
                                <td class="text-nowrap">{{ fmtDb(b.last_seen_at) }}</td>
                                <td>{{ b.hits }}</td>
                                <td>{{ b.last_browser || '-' }}</td>
                                <td class="text-end text-nowrap bl-act"><button v-if="canWrite" type="button" class="btn btn-sm btn-outline-success" @click="unblock(b.ip)"><i class="bi bi-unlock me-1"></i>Unblock</button></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
            <div v-if="blocked.length > PAGE" class="ls-pager"><span class="text-muted small">{{ bPage * PAGE - PAGE + 1 }}-{{ Math.min(bPage * PAGE, blocked.length) }} of {{ blocked.length }}</span><div class="btn-group btn-group-sm"><button type="button" class="btn btn-outline-secondary" :disabled="bPage <= 1" @click="bPage--"><i class="bi bi-chevron-left"></i></button><button type="button" class="btn btn-outline-secondary" :disabled="bPage >= bPages" @click="bPage++"><i class="bi bi-chevron-right"></i></button></div></div>
            <p class="text-muted small mt-3 mb-0"><i class="bi bi-terminal me-1"></i>Locked out yourself? Run <code>php artisan login:unblock &lt;ip&gt;</code> on the server.</p>
        </div>

        <!-- Trusted IPs: unblocked permanently -->
        <div v-show="tab === 'trusted'">
            <div class="ls-note mb-3"><i class="bi bi-patch-check"></i><div>A trusted IP (or range) is <b>never counted, locked or blocked</b> by the sign-in protection, however many wrong attempts it makes. Use it for your office or a known server. Its attempts are still written to the history.</div></div>
            <div v-if="canWrite" class="ls-add mb-3">
                <div class="ls-add-title"><i class="bi bi-patch-check text-success"></i> Trust an IP or range</div>
                <div class="ls-add-row">
                    <input v-model="trustIp" type="text" :class="['form-control form-control-sm', { 'is-invalid': trustHint }]" placeholder="203.0.113.7 or 203.0.113.0/24" @keydown.enter.prevent="addTrusted" />
                    <input v-model="trustNote" type="text" class="form-control form-control-sm" maxlength="160" placeholder="Note (optional), e.g. Head office" @keydown.enter.prevent="addTrusted" />
                    <button type="button" class="btn btn-sm btn-outline-secondary text-nowrap" title="Use the IP you are on now" @click="trustCurrent"><i class="bi bi-person-check me-1"></i>My IP</button>
                    <button type="button" class="btn btn-sm btn-success text-nowrap" :disabled="!trustOk" @click="addTrusted"><i class="bi bi-plus-lg me-1"></i>Trust</button>
                </div>
                <div v-if="trustHint" class="text-danger small mt-1">{{ trustHint }}</div>
            </div>
            <div v-if="!trusted.length" class="ls-empty"><i class="bi bi-patch-check"></i><div class="fw-semibold">No trusted IP</div><div class="text-muted small">Unblock a blocked IP with "Unblock permanently" or add one above.</div></div>
            <div v-else class="ls-card">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0 ls-table ls-tr">
                        <thead><tr><th>IP / range</th><th>Note</th><th>Added by</th><th>Added</th><th></th></tr></thead>
                        <tbody>
                            <tr v-for="t in pagedTrusted" :key="t.entry">
                                <td class="bl-ip"><a href="#" class="font-monospace text-decoration-none" title="Show its history" @click.prevent="filterIp(t.entry)">{{ t.entry }}</a><span v-if="t.entry === myIp" class="badge text-bg-primary ms-2">you</span></td>
                                <td>{{ t.note || '-' }}</td>
                                <td>{{ t.added_by || '-' }}</td>
                                <td class="text-nowrap">{{ fmtDb(t.added_at) }}</td>
                                <td class="text-end bl-act"><button v-if="canWrite" type="button" class="btn btn-sm btn-outline-danger" @click="untrust(t.entry)"><i class="bi bi-x-lg me-1"></i>Remove</button></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
            <div v-if="trusted.length > PAGE" class="ls-pager"><span class="text-muted small">{{ tPage * PAGE - PAGE + 1 }}-{{ Math.min(tPage * PAGE, trusted.length) }} of {{ trusted.length }}</span><div class="btn-group btn-group-sm"><button type="button" class="btn btn-outline-secondary" :disabled="tPage <= 1" @click="tPage--"><i class="bi bi-chevron-left"></i></button><button type="button" class="btn btn-outline-secondary" :disabled="tPage >= tPages" @click="tPage++"><i class="bi bi-chevron-right"></i></button></div></div>
        </div>

        <!-- Details of one row -->
        <Teleport to="body">
            <div v-if="detail" class="modal d-block ls-modal" tabindex="-1" role="dialog" aria-modal="true" @mousedown.self="detail = null">
                <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
                    <div class="modal-content">
                        <div class="modal-header">
                            <div>
                                <h5 class="modal-title d-flex align-items-center gap-2 flex-wrap"><span :class="['badge', badge(detail.event)]">{{ label(detail.event) }}</span><span class="font-monospace">{{ detail.ip }}</span>
                                    <span v-if="isBlocked(detail.ip)" class="badge text-bg-danger">blocked</span><span v-if="isTrusted(detail.ip)" class="badge text-bg-success">trusted</span></h5>
                                <div class="small text-muted mt-1">{{ fmt(detail.at) }} &middot; {{ ago(detail.at) }}</div>
                            </div>
                            <button type="button" class="btn-close" aria-label="Close" @click="detail = null"></button>
                        </div>
                        <div class="modal-body">
                            <div class="ls-sec">
                                <h6><i class="bi bi-person"></i> {{ byAdmin(detail) ? 'Done by' : 'Who tried' }}</h6>
                                <dl class="ls-dl">
                                    <div v-if="byAdmin(detail) || detail.actor"><dt>Admin / source</dt><dd>{{ detail.actor || '-' }}</dd></div>
                                    <template v-if="!byAdmin(detail)">
                                        <div><dt>Username typed</dt><dd>{{ detail.username || 'not stored' }}</dd></div>
                                        <div><dt>Real account?</dt><dd>{{ detail.user_id ? 'Yes, this user exists (id ' + detail.user_id + ')' : 'No, unknown user' }}</dd></div>
                                    </template>
                                    <div v-if="detail.strikes != null"><dt>Consecutive wrong attempts</dt><dd>{{ detail.strikes }}<span v-if="attempt(detail) && policy.block_after"> of {{ policy.block_after }} (block limit)</span></dd></div>
                                    <div v-if="detail.lock_seconds"><dt>Lock</dt><dd>{{ detail.lock_seconds }} seconds</dd></div>
                                    <div v-if="detail.note" class="ls-wide"><dt>Note</dt><dd>{{ detail.note }}</dd></div>
                                </dl>
                            </div>
                            <div class="ls-sec">
                                <h6><i :class="['bi', DEVICE_ICON[detail.device] || DEVICE_ICON.unknown]"></i> {{ byAdmin(detail) ? "Admin's browser" : 'Browser and device' }}</h6>
                                <dl class="ls-dl">
                                    <div><dt>Browser</dt><dd>{{ detail.browser || '-' }}</dd></div>
                                    <div><dt>System</dt><dd>{{ detail.os || '-' }}</dd></div>
                                    <div><dt>Device</dt><dd class="text-capitalize">{{ detail.device || '-' }}</dd></div>
                                    <div><dt>Language</dt><dd>{{ detail.language || '-' }}</dd></div>
                                    <div><dt>Page requested</dt><dd class="font-monospace">{{ detail.path || '-' }}</dd></div>
                                    <div class="ls-wide">
                                        <dt>Full browser string <button v-if="detail.user_agent" type="button" class="btn btn-link btn-sm p-0 ms-2 align-baseline" @click="copy(detail.user_agent)"><i :class="['bi me-1', copied ? 'bi-check2' : 'bi-clipboard']"></i>{{ copied ? 'Copied' : 'Copy' }}</button></dt>
                                        <dd class="font-monospace ls-ua">{{ detail.user_agent || '-' }}</dd>
                                    </div>
                                </dl>
                            </div>
                        </div>
                        <div class="modal-footer justify-content-between">
                            <button type="button" class="btn btn-sm btn-outline-secondary" @click="filterIp(detail.ip); detail = null"><i class="bi bi-funnel me-1"></i>All activity from this IP</button>
                            <div class="d-flex gap-2">
                                <template v-if="canWrite && detail.ip !== myIp && !isTrusted(detail.ip)">
                                    <button v-if="isBlocked(detail.ip)" type="button" class="btn btn-sm btn-outline-success" @click="unblock(detail.ip); detail = null"><i class="bi bi-unlock me-1"></i>Unblock</button>
                                    <button v-else type="button" class="btn btn-sm btn-outline-danger" @click="block(detail.ip); detail = null"><i class="bi bi-slash-circle me-1"></i>Block</button>
                                </template>
                                <button type="button" class="btn btn-sm btn-secondary" @click="detail = null">Close</button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </Teleport>
    </div>
</template>

<style scoped>
.ls-page { max-width: 1280px; }
.ls-hero { display: flex; align-items: center; gap: 14px; flex-wrap: wrap; padding: 16px 18px; border: 1px solid var(--bs-border-color, #dee2e6); border-radius: 14px; background: var(--bs-body-bg, #fff); }
.ls-hero-icon { width: 46px; height: 46px; border-radius: 12px; display: grid; place-items: center; font-size: 1.4rem; background: var(--bs-danger-bg-subtle, #f8d7da); color: var(--bs-danger, #dc3545); }
.ls-rules { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
.ls-rule { font-size: .78rem; padding: 4px 10px; border-radius: 999px; background: var(--bs-tertiary-bg, #f1f3f5); color: var(--bs-secondary-color, #6c757d); }
.ls-rule i { margin-right: 4px; }
.ls-stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 12px; }
.ls-stat { display: flex; align-items: center; gap: 12px; padding: 14px 16px; text-align: left; border: 1px solid var(--bs-border-color, #dee2e6); border-radius: 14px; background: var(--bs-body-bg, #fff); color: inherit; transition: box-shadow .15s, transform .15s; }
.ls-stat:hover { box-shadow: 0 4px 14px rgba(0, 0, 0, .07); transform: translateY(-1px); }
.ls-ico { width: 40px; height: 40px; border-radius: 10px; display: grid; place-items: center; font-size: 1.15rem; flex: none; }
.ls-n { display: block; font-size: 1.5rem; font-weight: 700; line-height: 1.1; }
.ls-l { display: block; font-size: .74rem; color: var(--bs-secondary-color, #6c757d); }
.ls-top { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
.ls-chip { display: inline-flex; align-items: center; gap: 6px; padding: 2px 4px 2px 10px; font-size: .78rem; border: 1px solid var(--bs-border-color, #dee2e6); border-radius: 999px; background: var(--bs-body-bg, #fff); color: inherit; }
.ls-chip b { background: var(--bs-danger, #dc3545); color: #fff; border-radius: 999px; padding: 0 8px; font-size: .72rem; }
.ls-tabs { display: inline-flex; flex-wrap: wrap; gap: 4px; padding: 4px; border: 1px solid var(--bs-border-color, #dee2e6); border-radius: 12px; background: var(--bs-tertiary-bg, #f1f3f5); }
.ls-tab { display: inline-flex; align-items: center; gap: 7px; padding: 7px 14px; border: 0; border-radius: 9px; background: transparent; font-size: .86rem; font-weight: 600; color: var(--bs-secondary-color, #6c757d); }
.ls-tab.on { background: var(--bs-body-bg, #fff); color: var(--bs-body-color, #212529); box-shadow: 0 1px 4px rgba(0, 0, 0, .1); }
.ls-count { font-size: .7rem; padding: 1px 8px; border-radius: 999px; background: var(--bs-border-color, #dee2e6); color: var(--bs-body-color, #212529); }
.ls-count.red { background: var(--bs-danger, #dc3545); color: #fff; }
.ls-bar { display: flex; flex-wrap: wrap; gap: 10px; align-items: flex-end; padding: 12px; border: 1px solid var(--bs-border-color, #dee2e6); border-radius: 12px; background: var(--bs-body-bg, #fff); }
.ls-f { display: flex; flex-direction: column; gap: 3px; min-width: 130px; }
.ls-f label { font-size: .68rem; font-weight: 600; text-transform: uppercase; letter-spacing: .03em; color: var(--bs-secondary-color, #6c757d); }
.ls-grow { flex: 1 1 240px; }
.ls-narrow { min-width: 80px; }
.ls-search { position: relative; }
.ls-search i { position: absolute; left: 10px; top: 50%; transform: translateY(-50%); color: var(--bs-secondary-color, #6c757d); font-size: .8rem; }
.ls-search input { padding-left: 30px; }
.ls-card { border: 1px solid var(--bs-border-color, #dee2e6); border-radius: 14px; background: var(--bs-body-bg, #fff); overflow: hidden; }
.ls-table th { font-size: .7rem; text-transform: uppercase; letter-spacing: .03em; color: var(--bs-secondary-color, #6c757d); white-space: nowrap; background: var(--bs-tertiary-bg, #f8f9fa); }
.ls-row { cursor: pointer; }
.ls-strikes b { font-size: 1rem; }
.ls-row:focus-visible { outline: 2px solid var(--bs-primary, #0d6efd); outline-offset: -2px; }
.ls-sec + .ls-sec { margin-top: 18px; padding-top: 16px; border-top: 1px solid var(--bs-border-color, #dee2e6); }
.ls-sec h6 { font-size: .8rem; font-weight: 700; margin-bottom: 10px; }
.ls-sec h6 i { margin-right: 6px; }
.ls-ua { background: var(--bs-tertiary-bg, #f1f3f5); border-radius: 8px; padding: 8px 10px; font-size: .78rem; }
.ls-modal { background: rgba(0, 0, 0, .5); }
.ls-dl { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 8px 20px; margin: 0; }
.ls-dl .ls-wide { grid-column: 1 / -1; }
.ls-dl dt { font-size: .68rem; text-transform: uppercase; letter-spacing: .03em; color: var(--bs-secondary-color, #6c757d); }
.ls-dl dd { margin: 0; word-break: break-all; font-size: .85rem; }
.ls-add { padding: 14px 16px; border: 1px solid var(--bs-border-color, #dee2e6); border-radius: 14px; background: var(--bs-body-bg, #fff); }
.ls-add-title { font-size: .8rem; font-weight: 700; margin-bottom: 8px; }
.ls-add-row { display: flex; flex-wrap: wrap; gap: 8px; }
.ls-add-row input { flex: 1 1 200px; }
.ls-note { display: flex; gap: 12px; align-items: flex-start; padding: 12px 14px; border-radius: 12px; background: var(--bs-success-bg-subtle, #d1e7dd); color: var(--bs-success-text-emphasis, #0a3622); font-size: .86rem; }
.ls-note i { font-size: 1.2rem; }
.ls-pager { display: flex; justify-content: space-between; align-items: center; margin-top: 10px; }
.ls-empty { text-align: center; padding: 44px 16px; border: 1px dashed var(--bs-border-color, #dee2e6); border-radius: 14px; background: var(--bs-body-bg, #fff); }
.ls-empty i { font-size: 2.4rem; color: var(--bs-success, #198754); display: block; margin-bottom: 8px; }

/* Phones: slim hero, 2x2 stats, and the lists as calm cards */
@media (max-width: 767.98px) {
    .ls-hero { padding: 12px 14px; gap: 10px; }
    .ls-hero-icon { width: 38px; height: 38px; font-size: 1.15rem; }
    .ls-hero h4 { font-size: 1.05rem; }
    .ls-hero .small { font-size: .74rem; }
    .ls-rules { gap: 6px; }
    .ls-rules .btn { height: 28px; font-size: .72rem; padding: 0 10px; border-radius: 8px; }
    .ls-stats { grid-template-columns: 1fr 1fr; gap: 8px; }
    .ls-stat { padding: 10px 12px; gap: 10px; border-radius: 12px; }
    .ls-ico { width: 32px; height: 32px; font-size: .95rem; border-radius: 9px; }
    .ls-n { font-size: 1.15rem; }
    .ls-l { font-size: .66rem; line-height: 1.2; }
    .ls-tabs { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); width: 100%; }
    .ls-tab { padding: 7px 6px; font-size: .74rem; justify-content: center; gap: 4px; min-width: 0; }
    .ls-tab > i { display: none; }
    .ls-bar { padding: 10px; gap: 8px; }
    .ls-f { min-width: calc(50% - 4px); flex: 1 1 calc(50% - 4px); }
    .ls-grow { flex: 1 1 100%; }
    .ls-card { border: 0; background: transparent; overflow: visible; }

    .page-content table.ls-ev:has(> thead):not(.table-keep):not(.modal *) > tbody > tr, .page-content table.ls-bl:has(> thead):not(.table-keep):not(.modal *) > tbody > tr, .page-content table.ls-tr:has(> thead):not(.table-keep):not(.modal *) > tbody > tr { display: grid !important; grid-template-columns: minmax(0, 1fr) auto; column-gap: 10px; row-gap: 5px; align-items: center; padding: 10px 12px; }
    .page-content table.ls-ev:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td, .page-content table.ls-bl:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td, .page-content table.ls-tr:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td { display: block !important; padding: 0 !important; border: 0 !important; text-align: left !important; font-size: .8rem; font-weight: 500; background: transparent !important; box-shadow: none !important; }
    .page-content table.ls-ev:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td::before, .page-content table.ls-bl:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td::before, .page-content table.ls-tr:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td::before { display: none !important; content: none !important; }
    .page-content table.ls-ev:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td.ev-when { grid-column: 1; grid-row: 1; }
    .page-content table.ls-ev:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td.ev-what { grid-column: 2; grid-row: 1; justify-self: end; }
    .page-content table.ls-ev:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td.ev-ip { grid-column: 1; grid-row: 2; }
    .page-content table.ls-ev:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td.ev-count { grid-column: 2; grid-row: 2; justify-self: end; }
    .page-content table.ls-ev:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td.ev-user { grid-column: 1 / -1; grid-row: 3; }
    .page-content table.ls-ev:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td.ev-browser { grid-column: 1 / -1; grid-row: 4; color: #64748b; font-size: .74rem; }
    .page-content table.ls-ev:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td.ev-act { grid-column: 1 / -1; grid-row: 5; text-align: right !important; padding-top: 6px !important; border-top: 1px solid rgba(100,116,139,.14) !important; }
    .page-content table.ls-ev:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td.ev-act .btn { height: 26px; padding: 0 10px; font-size: .72rem; border-radius: 8px; }
    .page-content table.ls-ev:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td[data-empty] { display: none !important; }

    .page-content table.ls-bl:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td.bl-ip, .page-content table.ls-tr:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td.bl-ip { grid-column: 1 / -1; font-size: .92rem; font-weight: 700; }
    .page-content table.ls-bl:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td:not(.bl-ip):not(.bl-act), .page-content table.ls-tr:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td:not(.bl-ip):not(.bl-act) { grid-column: 1 / -1; color: #475569; font-size: .76rem; }
    .page-content table.ls-bl:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td[data-label]:not(.bl-ip):not(.bl-act)::before, .page-content table.ls-tr:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td[data-label]:not(.bl-ip):not(.bl-act)::before { display: inline !important; content: attr(data-label) ": " !important; color: #64748b; font-weight: 600; }
    .page-content table.ls-bl:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td.bl-act, .page-content table.ls-tr:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td.bl-act { grid-column: 1 / -1; text-align: right !important; padding-top: 6px !important; border-top: 1px solid rgba(100,116,139,.14) !important; }
    .page-content table.ls-bl:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td.bl-act .btn, .page-content table.ls-tr:has(> thead):not(.table-keep):not(.modal *) > tbody > tr > td.bl-act .btn { height: 26px; padding: 0 10px; font-size: .72rem; border-radius: 8px; }

    /* server pages: Previous / current / Next only */
    .ls-more .btn { border-radius: 12px; height: 42px; font-size: .86rem; font-weight: 600; border: 1px solid rgba(var(--accent-rgb, 5,150,105), .45); background: rgba(var(--accent-rgb, 5,150,105), .08); color: var(--accent-dark, #047857); }
    nav[aria-label="Pages"] { flex-wrap: nowrap !important; justify-content: space-between !important; }
    nav[aria-label="Pages"] > :not(:first-child):not(:last-child):not(.btn-primary) { display: none; }
    nav[aria-label="Pages"] .btn { height: 34px; padding: 0 14px; border-radius: 10px; font-size: .8rem; }
}

/* Phones: everything above the search is one slim strip (title, 4 counters in a row, one-line IP chips) */
@media (max-width: 767.98px) {
    .ls-hero { display: grid; grid-template-columns: auto minmax(0, 1fr); align-items: center; gap: 6px 10px; padding: 10px 12px; margin-bottom: 8px !important; }
    .ls-hero > .flex-grow-1 .small { display: none; }
    .ls-hero-icon { width: 32px; height: 32px; font-size: 1rem; border-radius: 9px; }
    .ls-hero h4 { font-size: 1rem; }
    .ls-rules { grid-column: 1 / -1; flex-wrap: nowrap; overflow-x: auto; gap: 6px; scrollbar-width: none; }
    .ls-rules::-webkit-scrollbar { display: none; }
    .ls-rule { white-space: nowrap; flex: none; font-size: .7rem; padding: 3px 9px; }
    .ls-rules .btn { flex: none; white-space: nowrap; }
    .ls-stats { grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 6px; margin-bottom: 8px !important; }
    .ls-stat { flex-direction: column; align-items: center; justify-content: center; gap: 2px; padding: 8px 2px; text-align: center; }
    .ls-stat > span:not(.ls-ico) { text-align: center; }
    .ls-ico { display: none; }
    .ls-n { font-size: 1.15rem; }
    .ls-l { font-size: .6rem; line-height: 1.15; }
    .ls-top { flex-wrap: nowrap; overflow-x: auto; scrollbar-width: none; margin-bottom: 8px !important; }
    .ls-top::-webkit-scrollbar { display: none; }
    .ls-chip { flex: none; white-space: nowrap; font-size: .72rem; }
    .ls-top > :first-child { flex: none; white-space: nowrap; font-size: .7rem; }
    .ls-tabs { margin-bottom: 8px !important; }
}

/* Desktop: same look as the Dashboard count blocks (icon tile, label on the left, big number on the right) */
@media (min-width: 768px) {
    .ls-stat { padding: 12px 16px; gap: 12px; border-radius: 14px; box-shadow: 0 1px 3px rgba(15, 23, 42, .05); }
    .ls-stat > span:not(.ls-ico) { flex: 1 1 auto; min-width: 0; display: flex; flex-direction: row-reverse; align-items: center; justify-content: space-between; gap: 10px; }
    .ls-stat .ls-l { font-size: .84rem; font-weight: 600; color: var(--bs-body-color, #212529); line-height: 1.25; }
    .ls-stat .ls-n { font-size: 1.6rem; font-weight: 700; color: #047857; line-height: 1; }
    .ls-ico { width: 38px; height: 38px; border-radius: 11px; }
}

/* Tabs: separate pills; the open one is tinted with a coloured border and bar so it is easy to see */
.ls-tabs { gap: 8px; padding: 0; border: 0; background: transparent; }
.ls-tab { height: 40px; padding: 0 16px; border: 1.5px solid rgba(100, 116, 139, .3); border-radius: 12px; background: var(--bs-body-bg, #fff); color: #334155; font-weight: 600; }
.ls-tab:hover { border-color: rgba(var(--accent-rgb, 5, 150, 105), .6); background: rgba(var(--accent-rgb, 5, 150, 105), .06); }
.ls-tab.on { background: rgba(var(--accent-rgb, 5, 150, 105), .16); border-color: rgb(var(--accent-rgb, 5, 150, 105)); color: #0f172a; font-weight: 800; box-shadow: inset 0 -3px 0 rgb(var(--accent-rgb, 5, 150, 105)); }
.ls-tab.on .ls-count { background: rgb(var(--accent-rgb, 5, 150, 105)); color: #fff; }
@media (max-width: 767.98px) { .ls-tab { height: 36px; padding: 0 6px; border-radius: 10px; } }

/* Tabs v2: quiet grey tabs; the open one is white, lifted, with a coloured frame and a thick bar underneath */
.ls-tab { border: 1.5px solid transparent; background: rgba(100, 116, 139, .12); color: #64748b; font-weight: 600; box-shadow: none; }
.ls-tab:hover { background: rgba(100, 116, 139, .2); border-color: transparent; color: #1e293b; }
.ls-tab.on { background: #fff; border-color: rgb(var(--accent-rgb, 5, 150, 105)); color: #0f172a; font-weight: 800; box-shadow: 0 4px 12px rgba(15, 23, 42, .12), inset 0 -4px 0 rgb(var(--accent-rgb, 5, 150, 105)); }
.ls-tab.on .ls-count { background: rgb(var(--accent-rgb, 5, 150, 105)); color: #fff; }

/* Tabs v3: same look as the System Monitor tabs (white bordered chips; the open one tinted, framed, with a bar) */
.ls-tabs { display: flex; flex-wrap: wrap; gap: 8px; }
.ls-tab { height: 40px; padding: 0 16px; border: 1px solid rgba(100, 116, 139, .28); border-radius: 12px; background: var(--card-bg, #fff); color: #334155; font-weight: 600; box-shadow: none; white-space: nowrap; }
.ls-tab:hover { background: rgba(var(--accent-rgb, 5, 150, 105), .07); border-color: rgba(var(--accent-rgb, 5, 150, 105), .6); color: #334155; }
.ls-tab.on, .ls-tab.on:hover { background: rgba(var(--accent-rgb, 5, 150, 105), .14); border-color: rgb(var(--accent-rgb, 5, 150, 105)); color: var(--accent-dark, #047857); font-weight: 700; box-shadow: none; }
.ls-tab.on .ls-count { background: rgb(var(--accent-rgb, 5, 150, 105)); color: #fff; }
@media (max-width: 767.98px) {
    .ls-tabs { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 6px; }
    .ls-tab { height: 36px; padding: 0 6px; font-size: .76rem; border-radius: 10px; justify-content: center; gap: 4px; min-width: 0; }
    .ls-tab .ls-lg { display: none; }
    .ls-tab .ls-count { font-size: .64rem; padding: 0 6px; }
    .ls-tab.on, .ls-tab.on:hover { border-width: 1.5px; font-weight: 800; box-shadow: inset 0 -3px 0 rgb(var(--accent-rgb, 5, 150, 105)); background: rgba(var(--accent-rgb, 5, 150, 105), .2); color: #0f172a; }
}

.ls-set { padding: 14px 16px; border: 1px solid var(--bs-border-color, #dee2e6); border-radius: 14px; background: var(--bs-body-bg, #fff); }
.ls-set-title { font-size: .86rem; font-weight: 700; margin-bottom: 10px; }
.ls-set-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 12px 18px; }
.ls-set-f label { font-size: .78rem; font-weight: 600; margin-bottom: 3px; display: block; }
.ls-set-sw { align-self: end; }
.ls-set-sw label { font-size: .82rem; }
.ls-set-actions { display: flex; justify-content: flex-end; gap: 8px; margin-top: 12px; }
@media (max-width: 767.98px) { .ls-set { padding: 12px; } .ls-set-grid { grid-template-columns: 1fr 1fr; gap: 10px; } .ls-set-sw { grid-column: 1 / -1; } .ls-set-actions .btn { flex: 1 1 0; } }

/* Tabs v4: the open tab gets a check mark, a coloured frame and tint; the others stay plain */
.ls-tab.on::before { font-family: bootstrap-icons; content: "\F26A"; font-size: .85rem; color: var(--accent-dark, #047857); }
.ls-tab.on { background: #fff; border: 2px solid rgb(var(--accent-rgb, 5, 150, 105)); box-shadow: 0 2px 8px rgba(var(--accent-rgb, 5, 150, 105), .25); color: #0f172a; }
/* Add boxes (block / trust an IP): fields stacked on phones, buttons one equal row */
@media (max-width: 767.98px) {
    .ls-add-row { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
    .ls-add-row input { grid-column: 1 / -1; flex: none; height: 38px; border-radius: 10px; }
    .ls-add-row .btn { height: 38px; border-radius: 10px; font-size: .82rem; font-weight: 600; display: inline-flex; align-items: center; justify-content: center; }
    .ls-add-row .btn:only-of-type, .ls-add-row .btn:last-child:nth-child(2) { grid-column: 1 / -1; }
}

/* Phones: the three tabs are equal, never wider than their cell; the open one differs by frame + tint only (no extra icon) */
@media (max-width: 767.98px) {
    .ls-tabs { grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 6px; }
    .ls-tab, .ls-tab.on, .ls-tab.on:hover { box-sizing: border-box; width: 100%; height: 36px; padding: 0 4px; gap: 4px; font-size: .74rem; border-width: 1.5px; border-style: solid; overflow: hidden; }
    .ls-tab.on::before { content: none; display: none; }
    .ls-tab.on, .ls-tab.on:hover { background: rgba(var(--accent-rgb, 5, 150, 105), .16); border-color: rgb(var(--accent-rgb, 5, 150, 105)); box-shadow: none; font-weight: 800; }
    .ls-tab:not(.on) { border-color: transparent; }
    .ls-tab .ls-count { flex: none; font-size: .62rem; padding: 0 5px; line-height: 1.5; }
}
</style>
