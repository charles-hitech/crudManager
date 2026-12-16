<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ago } from '@/composables/notificationMeta.js';
import { confirmDialog } from '@/composables/useConfirm.js';
import SmartLink from '@/Components/SmartLink.vue';

// Every unauthorized sign-in (wrong password, unknown user, wrong 2FA code), locks and permanent blocks, plus the blocked and
// trusted IPs. The numbers are set in Settings > General > Login protection.
const props = defineProps({ tab: String, protection: Object, stats: Object, top: Array, filters: Object, events: Object, blocked: Array, trusted: Array, your_ip: String });

const f = reactive({ ...props.filters });
const sel = ref(null); // the attempt shown in the details window
const copied = ref(false);
async function copyUa() { try { await navigator.clipboard.writeText(sel.value.user_agent || ''); copied.value = true; setTimeout(() => (copied.value = false), 1500); } catch { /* clipboard blocked */ } }
function allFrom(ip) { sel.value = null; byIp(ip); }
const active = computed(() => !!(f.search || f.what || f.device || f.from || f.to));
let t = null;

function go(extra = {}) {
    const q = { tab: props.tab, ...f, ...extra };
    Object.keys(q).forEach((k) => { if (!q[k] || (k === 'per_page' && Number(q[k]) === 25) || (k === 'tab' && q[k] === 'attempts')) delete q[k]; });
    router.get('/settings/login-security', q, { preserveScroll: true, preserveState: true, replace: true });
}
watch(() => f.search, () => { clearTimeout(t); t = setTimeout(() => go(), 350); });
watch(() => [f.what, f.device, f.from, f.to, f.per_page], () => go());
const reset = () => Object.assign(f, { search: '', what: '', device: '', from: '', to: '' });
const showTab = (name) => router.get('/settings/login-security', name === 'attempts' ? {} : { tab: name }, { preserveScroll: true, preserveState: true, replace: true });
const byIp = (ip) => { f.search = ip; if (props.tab !== 'attempts') showTab('attempts'); };

const KIND = {
    failed: { label: 'Failed', cls: 'warn' }, locked: { label: 'Locked', cls: 'bad' }, blocked: { label: 'Blocked', cls: 'dark' },
    unblocked: { label: 'Unblocked', cls: 'ok' }, trusted: { label: 'Trusted', cls: 'ok' },
};
const STEP = { password: 'Wrong password / unknown user', '2fa': 'Wrong two-factor code', ip: 'Right password, IP not allowed' };
const countText = (e) => e.kind === 'locked' ? `${e.lock_seconds ?? 60}s lock` : e.kind === 'failed' ? (e.attempt_no ? `Attempt ${e.attempt_no}` : '-') : e.kind === 'blocked' ? (e.attempt_no ? `after ${e.attempt_no}` : 'manual') : '-';
const fmt = (iso) => (iso ? new Date(iso).toLocaleString(undefined, { year: 'numeric', month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit', second: '2-digit' }) : '-');
const deviceIcon = (d) => (d === 'mobile' ? 'bi-phone' : 'bi-pc-display');

function post(url, data, ok) {
    router.post(url, data, { preserveScroll: true, onSuccess: ok });
}
async function unblock(b) {
    if (!(await confirmDialog({ title: `Unblock ${b.ip}?`, message: 'This IP can open the site and sign in again. Its counted attempts start from zero.', confirmText: 'Unblock', tone: 'warning' }))) return;
    post('/settings/login-security/unblock', { ip: b.ip });
}
async function untrust(r) {
    if (!(await confirmDialog({ title: `Stop trusting ${r.ip}?`, message: 'It can be locked and blocked again after too many wrong attempts.', confirmText: 'Remove', tone: 'warning' }))) return;
    post('/settings/login-security/untrust', { ip: r.ip });
}
const trust = (ip) => post('/settings/login-security/trust', { ip, note: '' });
const manual = reactive({ ip: '', note: '' });
const isBlocked = (ip) => props.blocked.some((b) => b.ip === ip);
const isTrusted = (ip) => props.trusted.some((b) => b.ip === ip);
async function manualBlock() {
    if (!manual.ip.trim()) return;
    if (!(await confirmDialog({ title: `Block ${manual.ip}?`, message: 'Every page returns 403 for this IP until you unblock it.', confirmText: 'Block', tone: 'danger' }))) return;
    post('/settings/login-security/block', { ip: manual.ip.trim(), reason: manual.note }, () => { manual.ip = ''; manual.note = ''; });
}
function manualTrust() {
    if (!manual.ip.trim()) return;
    post('/settings/login-security/trust', { ip: manual.ip.trim(), note: manual.note }, () => { manual.ip = ''; manual.note = ''; });
}
</script>

<template>
    <Head title="Login Security" />
    <div class="container-fluid py-3 ls-page">
        <div class="ls-card ls-top">
            <span class="ls-badge bad"><i class="bi bi-shield-exclamation"></i></span>
            <div class="flex-grow-1">
                <h4 class="m-0">Login Security</h4>
                <div class="small text-muted">Every unauthorized sign-in, who tried it and from which browser, and the IPs that are blocked or trusted.</div>
            </div>
            <div class="ls-pills">
                <span class="ls-pill"><i class="bi bi-lock"></i>Lock + critical alert after <b>{{ protection.lock_after }}</b></span>
                <span class="ls-pill"><i class="bi bi-slash-circle"></i>{{ protection.block_after ? `Permanent block after ${protection.block_after}` : 'Permanent block off' }}</span>
                <SmartLink href="/settings/general" class="ls-pill link"><i class="bi bi-sliders"></i>Change numbers</SmartLink>
            </div>
        </div>

        <div class="ls-stats">
            <div class="ls-card ls-stat"><span class="ls-badge bad"><i class="bi bi-slash-circle"></i></span><div><b>{{ stats.blocked }}</b><small>Blocked IPs</small></div></div>
            <div class="ls-card ls-stat"><span class="ls-badge warn"><i class="bi bi-exclamation-triangle"></i></span><div><b>{{ stats.attempts }}</b><small>Unauthorized attempts, 24 h</small></div></div>
            <div class="ls-card ls-stat"><span class="ls-badge bad"><i class="bi bi-lock"></i></span><div><b>{{ stats.locks }}</b><small>Locks, 24 h</small></div></div>
            <div class="ls-card ls-stat"><span class="ls-badge ok"><i class="bi bi-patch-check"></i></span><div><b>{{ stats.trusted }}</b><small>Trusted IPs</small></div></div>
        </div>

        <div v-if="top.length" class="ls-hot small text-muted">
            <i class="bi bi-fire me-1"></i>Most active IPs, 24 h
            <button v-for="r in top" :key="r.ip" type="button" class="ls-chip" @click="byIp(r.ip)"><code>{{ r.ip }}</code><span>{{ r.n }}</span></button>
        </div>

        <div class="ls-tabs">
            <button type="button" :class="{ on: tab === 'attempts' }" @click="showTab('attempts')"><i class="bi bi-list-ul"></i>Attempts &amp; history <span>{{ events.total }}</span></button>
            <button type="button" :class="{ on: tab === 'blocked' }" @click="showTab('blocked')"><i class="bi bi-slash-circle"></i>Blocked IPs <span>{{ blocked.length }}</span></button>
            <button type="button" :class="{ on: tab === 'trusted' }" @click="showTab('trusted')"><i class="bi bi-patch-check"></i>Trusted IPs <span>{{ trusted.length }}</span></button>
        </div>

        <!-- Attempts & history -->
        <template v-if="tab === 'attempts'">
            <div class="ls-card ls-bar">
                <div class="ls-f ls-grow"><label>Search</label><div class="ls-search"><i class="bi bi-search"></i><input v-model="f.search" type="search" class="form-control form-control-sm" placeholder="IP, username, browser, admin" /></div></div>
                <div class="ls-f"><label>What happened</label>
                    <select v-model="f.what" class="form-select form-select-sm"><option value="">Any</option><option v-for="(k, key) in KIND" :key="key" :value="key">{{ k.label }}</option></select>
                </div>
                <div class="ls-f"><label>Device</label>
                    <select v-model="f.device" class="form-select form-select-sm"><option value="">Any</option><option value="desktop">Desktop</option><option value="mobile">Mobile</option></select>
                </div>
                <div class="ls-f"><label>From</label><input v-model="f.from" type="date" class="form-control form-control-sm" :max="f.to || undefined" /></div>
                <div class="ls-f"><label>To</label><input v-model="f.to" type="date" class="form-control form-control-sm" :min="f.from || undefined" /></div>
                <div class="ls-f"><label>Show</label>
                    <select v-model="f.per_page" class="form-select form-select-sm"><option :value="10">10</option><option :value="25">25</option><option :value="50">50</option><option :value="100">100</option></select>
                </div>
                <button v-if="active" type="button" class="btn btn-sm btn-outline-secondary" @click="reset"><i class="bi bi-arrow-counterclockwise me-1"></i>Reset</button>
            </div>

            <div class="ls-card ls-table">
                <div class="ls-row ls-head"><span>When</span><span>What</span><span>IP</span><span>Username tried</span><span>Browser</span><span>Count</span><span></span></div>
                <div v-if="!events.data.length" class="ls-empty"><i class="bi bi-shield-check"></i>No attempts match.</div>
                <template v-for="e in events.data" :key="e.id">
                    <div class="ls-row ls-click" @click="sel = e">
                        <span><b>{{ ago(e.at) }}</b><small>{{ fmt(e.at) }}</small></span>
                        <span><i :class="['ls-tag', KIND[e.kind]?.cls]">{{ KIND[e.kind]?.label ?? e.kind }}</i><small>by {{ e.by }}</small></span>
                        <span><a href="#" class="ls-ip" @click.stop.prevent="byIp(e.ip)">{{ e.ip }}</a></span>
                        <span>{{ e.typed || '-' }}</span>
                        <span><i :class="['bi me-1', deviceIcon(e.device)]"></i>{{ e.browser }}<small>{{ e.os }} · {{ e.device }}</small></span>
                        <span>{{ countText(e) }}</span>
                        <span class="text-end"><i class="bi bi-chevron-right text-muted small"></i></span>
                    </div>
                </template>
            </div>
            <div class="small text-muted mt-2">Showing {{ events.from ?? 0 }}-{{ events.to ?? 0 }} of {{ events.total }}</div>
            <nav v-if="events.last_page > 1" class="d-flex gap-1 justify-content-center mt-2 flex-wrap" aria-label="Pages">
                <template v-for="l in events.links" :key="l.label">
                    <Link v-if="l.url" :href="l.url" preserve-scroll :class="['btn btn-sm', l.active ? 'btn-primary' : 'btn-outline-secondary']" v-html="l.label" />
                    <span v-else class="btn btn-sm btn-outline-secondary disabled" v-html="l.label"></span>
                </template>
            </nav>
        </template>

        <!-- Blocked / trusted IPs -->
        <template v-else>
            <div class="ls-card ls-bar">
                <div class="ls-f"><label>IP address</label><input v-model="manual.ip" class="form-control form-control-sm" placeholder="203.0.113.7" /></div>
                <div class="ls-f ls-grow"><label>Note</label><input v-model="manual.note" class="form-control form-control-sm" maxlength="200" placeholder="Why (optional)" /></div>
                <button type="button" class="btn btn-sm btn-outline-danger" :disabled="!manual.ip.trim()" @click="manualBlock"><i class="bi bi-slash-circle me-1"></i>Block</button>
                <button type="button" class="btn btn-sm btn-outline-success" :disabled="!manual.ip.trim()" @click="manualTrust"><i class="bi bi-patch-check me-1"></i>Trust</button>
            </div>
            <div v-if="tab === 'blocked'" class="ls-card ls-table mt-3">
                <div v-if="!blocked.length" class="ls-empty"><i class="bi bi-shield-check"></i>No blocked IPs.</div>
                <div v-for="b in blocked" :key="b.id" class="ls-line">
                    <span class="ls-badge bad"><i class="bi bi-slash-circle"></i></span>
                    <div class="flex-grow-1"><a href="#" class="ls-ip" @click.prevent="byIp(b.ip)">{{ b.ip }}</a><small class="d-block text-muted">{{ b.reason || 'Blocked' }} · {{ b.attempts ? b.attempts + ' attempts · ' : '' }}by {{ b.by }} · {{ ago(b.at) }} ({{ fmt(b.at) }})</small></div>
                    <button type="button" class="btn btn-sm btn-outline-success" @click="unblock(b)"><i class="bi bi-unlock me-1"></i>Unblock</button>
                </div>
            </div>
            <div v-else class="ls-card ls-table mt-3">
                <div v-if="!trusted.length" class="ls-empty"><i class="bi bi-patch-check"></i>No trusted IPs. A trusted IP is never locked or blocked.</div>
                <div v-for="r in trusted" :key="r.id" class="ls-line">
                    <span class="ls-badge ok"><i class="bi bi-patch-check"></i></span>
                    <div class="flex-grow-1"><span class="ls-ip">{{ r.ip }}</span><small class="d-block text-muted">{{ r.note || 'Trusted' }} · by {{ r.by }} · {{ ago(r.at) }}</small></div>
                    <button type="button" class="btn btn-sm btn-outline-secondary" @click="untrust(r)"><i class="bi bi-x-lg me-1"></i>Remove</button>
                </div>
            </div>
        </template>

        <!-- Attempt details -->
        <div v-if="sel" class="ls-modal-bg" @click.self="sel = null" @keydown.esc="sel = null">
            <div class="ls-modal" role="dialog" aria-modal="true">
                <div class="ls-mh">
                    <div>
                        <div class="d-flex align-items-center gap-2"><i :class="['ls-tag', KIND[sel.kind]?.cls]">{{ KIND[sel.kind]?.label ?? sel.kind }}</i><span class="ls-ip fs-5 fw-bold text-body">{{ sel.ip }}</span></div>
                        <div class="small text-muted mt-1">{{ fmt(sel.at) }} · {{ ago(sel.at) }}</div>
                    </div>
                    <button type="button" class="btn-close" aria-label="Close" @click="sel = null"></button>
                </div>
                <div class="ls-mb">
                    <h6><i class="bi bi-person me-2"></i>Who tried</h6>
                    <div class="ls-grid">
                        <div><label>Admin / source</label>{{ sel.by }}</div>
                        <div><label>Username typed</label>{{ sel.typed || 'not stored' }}</div>
                        <div><label>Real account?</label>{{ sel.user_id ? 'Yes, a real user' : 'No, unknown user' }}</div>
                        <div><label>Consecutive wrong attempts</label>{{ sel.attempt_no ?? '-' }}</div>
                        <div><label>Lock</label>{{ sel.lock_seconds ? sel.lock_seconds + ' seconds' : '-' }}</div>
                        <div><label>Step</label>{{ STEP[sel.step] ?? '-' }}</div>
                    </div>
                    <hr />
                    <h6><i :class="['bi me-2', deviceIcon(sel.device)]"></i>Browser and device</h6>
                    <div class="ls-grid">
                        <div><label>Browser</label>{{ sel.browser || '-' }}</div>
                        <div><label>System</label>{{ sel.os || '-' }}</div>
                        <div><label>Device</label>{{ sel.device ? sel.device[0].toUpperCase() + sel.device.slice(1) : '-' }}</div>
                        <div><label>Language</label>{{ sel.language || '-' }}</div>
                        <div><label>Page requested</label>{{ sel.path || '-' }}</div>
                    </div>
                    <div class="ls-uah"><label>Full browser string</label>
                        <button v-if="sel.user_agent" type="button" class="btn btn-link btn-sm p-0 ms-2 text-decoration-none" @click="copyUa"><i :class="['bi me-1', copied ? 'bi-check2' : 'bi-clipboard']"></i>{{ copied ? 'Copied' : 'Copy' }}</button>
                    </div>
                    <pre class="ls-ua">{{ sel.user_agent || '-' }}</pre>
                    <div class="d-flex gap-2 flex-wrap mt-2">
                        <button v-if="!isBlocked(sel.ip) && sel.ip !== your_ip" type="button" class="btn btn-sm btn-outline-danger" @click="manual.ip = sel.ip; sel = null; manualBlock()"><i class="bi bi-slash-circle me-1"></i>Block this IP</button>
                        <button v-if="isBlocked(sel.ip)" type="button" class="btn btn-sm btn-outline-success" @click="unblock({ ip: sel.ip })"><i class="bi bi-unlock me-1"></i>Unblock</button>
                        <button v-if="!isTrusted(sel.ip)" type="button" class="btn btn-sm btn-outline-secondary" @click="trust(sel.ip)"><i class="bi bi-patch-check me-1"></i>Trust this IP</button>
                    </div>
                </div>
                <div class="ls-mf">
                    <button type="button" class="btn btn-sm btn-light" @click="allFrom(sel.ip)"><i class="bi bi-funnel me-1"></i>All activity from this IP</button>
                    <button type="button" class="btn btn-sm btn-secondary" @click="sel = null">Close</button>
                </div>
            </div>
        </div>
    </div>
</template>

<style scoped>
.ls-page { max-width: 1280px; }
.ls-card { border: 1px solid var(--bs-border-color, #dee2e6); border-radius: 14px; background: var(--bs-body-bg, #fff); }
.ls-top { display: flex; align-items: center; gap: 14px; padding: 16px 18px; flex-wrap: wrap; margin-bottom: 14px; }
.ls-pills { display: flex; gap: 8px; flex-wrap: wrap; }
.ls-pill { display: inline-flex; align-items: center; gap: 6px; padding: 5px 12px; border-radius: 999px; font-size: .74rem; background: rgba(128, 128, 128, .12); color: var(--bs-secondary-color, #64748b); text-decoration: none; }
.ls-pill.link { font-weight: 600; border: 1px solid var(--bs-border-color, #dee2e6); }
.ls-badge { flex: none; width: 44px; height: 44px; border-radius: 12px; display: inline-flex; align-items: center; justify-content: center; font-size: 1.25rem; }
.ls-badge.bad { background: rgba(220, 38, 38, .13); color: #dc2626; }
.ls-badge.warn { background: rgba(245, 158, 11, .18); color: #b45309; }
.ls-badge.ok { background: rgba(22, 163, 74, .14); color: #15803d; }
.ls-stats { display: grid; grid-template-columns: repeat(4, 1fr); gap: 14px; margin-bottom: 12px; }
.ls-stat { display: flex; align-items: center; gap: 12px; padding: 14px 16px; }
.ls-stat b { display: block; font-size: 1.6rem; line-height: 1.1; }
.ls-stat small { color: var(--bs-secondary-color, #6c757d); }
.ls-hot { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; margin-bottom: 12px; }
.ls-chip { display: inline-flex; align-items: center; gap: 6px; border: 1px solid var(--bs-border-color, #dee2e6); background: var(--bs-body-bg, #fff); border-radius: 999px; padding: 2px 4px 2px 10px; }
.ls-chip span { background: #dc2626; color: #fff; border-radius: 999px; padding: 0 7px; font-size: .72rem; font-weight: 700; }
.ls-tabs { display: inline-flex; gap: 4px; padding: 4px; margin-bottom: 12px; border: 1px solid var(--bs-border-color, #dee2e6); border-radius: 12px; background: var(--bs-body-bg, #fff); flex-wrap: wrap; }
.ls-tabs button { border: 0; background: transparent; color: var(--bs-secondary-color, #64748b); padding: 7px 14px; border-radius: 9px; font-size: .86rem; font-weight: 600; display: inline-flex; align-items: center; gap: 7px; }
.ls-tabs button.on { background: rgba(128, 128, 128, .14); color: var(--bs-body-color, #111); }
.ls-tabs button span { background: rgba(128, 128, 128, .2); border-radius: 999px; padding: 0 8px; font-size: .72rem; }
.ls-bar { display: flex; flex-wrap: wrap; gap: 10px; align-items: flex-end; padding: 12px; margin-bottom: 12px; }
.ls-f { display: flex; flex-direction: column; gap: 3px; min-width: 120px; }
.ls-f label { font-size: .66rem; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; color: var(--bs-secondary-color, #6c757d); }
.ls-grow { flex: 1 1 220px; }
.ls-search { position: relative; }
.ls-search i { position: absolute; left: 10px; top: 50%; transform: translateY(-50%); opacity: .5; }
.ls-search input { padding-left: 30px; }
.ls-table { overflow: hidden; }
.ls-row { display: grid; grid-template-columns: 1.3fr .9fr 1.3fr 1.2fr 1.3fr .9fr 30px; gap: 10px; align-items: center; padding: 12px 16px; border-bottom: 1px solid var(--bs-border-color, #eee); }
.ls-row:last-child { border-bottom: 0; }
.ls-row small { display: block; color: var(--bs-secondary-color, #6c757d); font-size: .74rem; }
.ls-head { font-size: .68rem; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; color: var(--bs-secondary-color, #6c757d); background: rgba(128, 128, 128, .06); }
.ls-click { cursor: pointer; }
.ls-click:hover { background: rgba(128, 128, 128, .06); }
.ls-tag { display: inline-block; font-style: normal; font-size: .72rem; font-weight: 700; padding: 2px 10px; border-radius: 999px; color: #fff; background: #64748b; }
.ls-tag.bad { background: #dc2626; } .ls-tag.warn { background: #d97706; } .ls-tag.ok { background: #16a34a; } .ls-tag.dark { background: #1f2937; }
.ls-ip { font-family: ui-monospace, Consolas, monospace; font-size: .84rem; color: #0d6efd; text-decoration: none; }
.ls-detail { padding: 10px 18px 14px; font-size: .84rem; background: rgba(128, 128, 128, .05); border-bottom: 1px solid var(--bs-border-color, #eee); display: flex; flex-direction: column; gap: 4px; }
.ls-detail b { display: inline-block; min-width: 110px; }
.ls-detail code { word-break: break-all; }
.ls-line { display: flex; align-items: center; gap: 12px; padding: 12px 16px; border-bottom: 1px solid var(--bs-border-color, #eee); }
.ls-line:last-child { border-bottom: 0; }
.ls-empty { padding: 36px 14px; text-align: center; color: var(--bs-secondary-color, #6c757d); }
.ls-empty i { display: block; font-size: 1.8rem; opacity: .5; margin-bottom: 6px; }
.ls-modal-bg { position: fixed; inset: 0; z-index: 1080; background: rgba(15, 23, 42, .5); display: flex; align-items: center; justify-content: center; padding: 16px; }
.ls-modal { width: min(760px, 100%); max-height: 92vh; display: flex; flex-direction: column; background: var(--bs-body-bg, #fff); border-radius: 16px; box-shadow: 0 24px 60px rgba(0, 0, 0, .3); overflow: hidden; }
.ls-mh { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; padding: 18px 22px; border-bottom: 1px solid var(--bs-border-color, #e5e7eb); }
.ls-mb { padding: 18px 22px; overflow-y: auto; }
.ls-mb h6 { font-weight: 700; margin-bottom: 12px; }
.ls-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 14px 20px; }
.ls-grid label, .ls-uah label { display: block; font-size: .66rem; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; color: var(--bs-secondary-color, #6c757d); margin-bottom: 2px; }
.ls-uah { margin-top: 14px; display: flex; align-items: center; }
.ls-uah label { margin: 0; }
.ls-ua { margin: 6px 0 0; padding: 12px 14px; border-radius: 10px; background: rgba(128, 128, 128, .1); font-size: .82rem; white-space: pre-wrap; word-break: break-all; }
.ls-mf { display: flex; justify-content: space-between; padding: 12px 22px; border-top: 1px solid var(--bs-border-color, #e5e7eb); }
@media (max-width: 640px) { .ls-grid { grid-template-columns: 1fr 1fr; } }
@media (max-width: 900px) { .ls-stats { grid-template-columns: repeat(2, 1fr); } .ls-head { display: none; } .ls-row { grid-template-columns: 1fr 1fr; } }
</style>
