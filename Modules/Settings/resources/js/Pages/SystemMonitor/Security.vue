<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import MonitorLayout from '../../Components/MonitorLayout.vue';
import MonitorPager from '../../Components/MonitorPager.vue';
import MobileToolbar from '@/Components/MobileToolbar.vue';
import MobilePanel from '@/Components/MobilePanel.vue';
import { pinHeaders, withMasterPin } from '@/composables/useConfirm.js';

const props = defineProps({
    monitor: Object,
    canManage: { type: Boolean, default: false },
    standalone: { type: Boolean, default: false },
    security: { type: Object, default: () => ({}) },
    autoRefresh: { type: Boolean, default: true },
    refreshSeconds: { type: Number, default: 10 },
});

const BASE = '/settings/system-monitor/security';
const data = ref({ ...props.security });
const last = computed(() => data.value.last);
const baseline = computed(() => data.value.baseline ?? { state: 'none' });
const scanning = ref(false);
const progress = ref(data.value.running ? Math.round((data.value.running.done / Math.max(1, data.value.running.total)) * 100) : 0);
const msg = ref('');
const err = ref('');
const busy = ref('');

const sevFilter = ref('');
const typeFilter = ref('');
const search = ref('');
const open = ref({ integrity: true, code: true, sast: true, packages: true, database: true, website: true, config: true });
const snippet = ref(null);
const showIgnored = ref(false);
const perPage = ref(10);
const pages = ref({ integrity: 1, code: 1, sast: 1, packages: 1, database: 1, website: 1, config: 1 });
const sel = ref([]); // ids of ticked findings
const isSel = (id) => sel.value.includes(id);
const toggle = (id) => { sel.value = isSel(id) ? sel.value.filter((x) => x !== id) : [...sel.value, id]; };
const help = ref(true);

const SEV = {
    critical: { cls: 'text-bg-danger', rank: 4 },
    high: { cls: 'text-bg-warning', rank: 3 },
    medium: { cls: 'text-bg-info', rank: 2 },
    low: { cls: 'text-bg-secondary', rank: 1 },
    info: { cls: 'text-bg-light border text-muted', rank: 0 },
};
const GROUPS = [
    { key: 'integrity', label: 'Critical files changed', icon: 'bi-file-earmark-diff', hint: 'Compared with the trusted baseline' },
    { key: 'code', label: 'Suspicious code', icon: 'bi-bug', hint: 'Webshell-like patterns and PHP in places it should not be' },
    { key: 'sast', label: 'Code vulnerabilities', icon: 'bi-code-slash', hint: 'SQL injection, XSS, unsafe uploads, weak crypto, hard-coded secrets, routes without login' },
    { key: 'packages', label: 'Vulnerable packages', icon: 'bi-box-seam', hint: 'Known CVEs in composer / npm packages (osv.dev)' },
    { key: 'database', label: 'Database', icon: 'bi-database-lock', hint: 'Account privileges, server settings, plain-text secrets, admins without 2FA' },
    { key: 'website', label: 'Website (live checks)', icon: 'bi-globe2', hint: 'Security headers, cookies, exposed files, CORS, https redirect' },
    { key: 'config', label: 'Configuration & exposure', icon: 'bi-gear-wide-connected', hint: 'Weak settings and files reachable from the web' },
];
const STATUS = {
    ok: { text: 'All clear', cls: 'success', icon: 'bi-shield-check' },
    warning: { text: 'Warnings', cls: 'warning', icon: 'bi-shield-exclamation' },
    danger: { text: 'Security risk', cls: 'danger', icon: 'bi-shield-exclamation' },
    compromised: { text: 'Compromise suspected', cls: 'danger', icon: 'bi-shield-x' },
};
const st = computed(() => STATUS[last.value?.status] ?? { text: 'Not scanned yet', cls: 'secondary', icon: 'bi-shield' });

const findings = computed(() => last.value?.findings ?? []);
const shown = computed(() => {
    const q = search.value.trim().toLowerCase();
    return findings.value.filter((f) => (!sevFilter.value || f.severity === sevFilter.value)
        && (!typeFilter.value || f.type === typeFilter.value)
        && (!q || f.path.toLowerCase().includes(q) || f.message.toLowerCase().includes(q) || f.rule.toLowerCase().includes(q)));
});
const grouped = computed(() => GROUPS.map((g) => {
    const all = shown.value.filter((f) => f.type === g.key);
    const totalPages = Math.max(1, Math.ceil(all.length / perPage.value));
    const page = Math.min(pages.value[g.key], totalPages);
    return { ...g, all, totalPages, page, items: all.slice((page - 1) * perPage.value, page * perPage.value) };
}).filter((g) => g.all.length));
const pageAllOn = (g) => g.items.length > 0 && g.items.every((f) => isSel(f.id));
const togglePage = (g) => {
    const ids = g.items.map((f) => f.id);
    sel.value = pageAllOn(g) ? sel.value.filter((x) => !ids.includes(x)) : [...new Set([...sel.value, ...ids])];
};
const selectAllShown = () => { sel.value = shown.value.slice(0, 500).map((f) => f.id); };
const resetPages = () => { pages.value = { integrity: 1, code: 1, config: 1 }; };
const when = (s) => { try { return new Date(s).toLocaleString(); } catch { return s; } };
const counts = computed(() => last.value?.counts ?? {});
const headline = computed(() => {
    const l = last.value;
    if (!l) return '';
    const c = l.counts;
    if (l.status === 'compromised') return `Possible compromise: ${l.integrity_changed ? l.integrity_changed + ' tracked file(s) changed since the baseline' : ''}${l.integrity_changed && c.critical ? ', ' : ''}${c.critical ? c.critical + ' critical finding(s)' : ''}. Review the list below now.`;
    const base = l.baseline?.state === 'ok' ? 'Your files match the trusted baseline.' : 'No baseline yet, so file changes cannot be detected: if the code is clean, press "Accept as baseline".';
    if (l.status === 'danger') return `${c.critical + c.high} serious finding(s) need attention now (see the list below). ${base}`;
    if (l.status === 'warning') return `No sign of a hack or changed files. ${(c.medium ?? 0) + (c.low ?? 0)} weakness(es) / recommendation(s) are listed below. ${base}`;
    return `No problems found in ${l.files} files. ${base}`;
});

async function call(path, method = 'GET', body = null, pin = null) {
    const res = await fetch(`${BASE}/${path}`, {
        method,
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json', 'Content-Type': 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '', ...(pin ? pinHeaders(pin) : {}),
        },
        body: body ? JSON.stringify(body) : undefined,
    });
    const json = await res.json().catch(() => ({}));
    return { res, json };
}

let stopped = false;
async function scan(restart = true) {
    if (scanning.value || !props.canManage) return;
    scanning.value = true;
    err.value = '';
    msg.value = '';
    progress.value = 0;
    try {
        let first = restart;
        for (let i = 0; i < 400 && !stopped; i++) {
            const { res, json } = await call('scan', 'POST', { restart: first });
            first = false;
            if (!res.ok) { err.value = json.message ?? `Scan failed (${res.status}).`; break; }
            progress.value = json.progress ?? progress.value;
            data.value = { ...data.value, ...json };
            if (json.done) { msg.value = 'Scan finished.'; break; }
        }
    } catch { err.value = 'The connection dropped. Press "Scan now" again to continue.'; } finally { scanning.value = false; }
}

function pinned(key, opts, path, body, onOk) {
    if (busy.value) return;
    return withMasterPin(opts, async (pin) => {
        busy.value = key;
        err.value = '';
        try {
            const { res, json } = await call(path, 'POST', body, pin);
            if (!res.ok && (json.errors?.master_password || res.status === 429)) return json.errors?.master_password?.[0] ?? json.message;
            if (!res.ok) { err.value = json.message ?? `Failed (${res.status}).`; return null; }
            data.value = { ...data.value, ...json };
            onOk?.();
        } catch { err.value = 'Request failed.'; } finally { busy.value = ''; }
        return null;
    });
}

const acceptBaseline = () => pinned('base', {
    title: 'Accept the current files as trusted?',
    message: `${last.value?.integrity_changed ? last.value.integrity_changed + ' file(s) differ from the old baseline.\n\n' : ''}Do this only when you know every change is yours (for example after a deploy).\n\nFuture scans will report anything that differs from this state.`,
    confirmText: 'Accept as baseline', tone: 'warning',
}, 'baseline', {}, () => { msg.value = 'Baseline saved. Files are now compared with this state.'; });

const ignore = (f) => pinned('ign' + f.id, {
    title: 'Ignore this finding?',
    message: `${f.path || f.message}\n\nIt will be hidden from the list and from alerts. Use this only for something you checked and trust. You can bring it back later from "Ignored findings".`,
    confirmText: 'Ignore',
}, 'ignore', { id: f.id }, () => { msg.value = 'Finding ignored.'; });

const ignoreSelected = () => {
    const ids = [...sel.value];
    if (!ids.length) return;
    return pinned('bulk', {
        title: `Ignore ${ids.length} finding(s)?`,
        message: `They will be hidden from the list and from alerts.\n\nUse this only for things you checked and trust. You can bring them back later from "Ignored findings".`,
        confirmText: `Ignore ${ids.length}`,
    }, 'ignore', { ids }, () => { msg.value = `${ids.length} finding(s) ignored.`; sel.value = []; });
};

const unignore = (i) => pinned('un' + i.id, { title: 'Show this finding again?', confirmText: 'Un-ignore' }, 'unignore', { id: i.id }, () => { msg.value = 'Finding will show again.'; });

async function viewSnippet(f) {
    snippet.value = { f, loading: true, lines: null };
    const { res, json } = await call(`finding?id=${encodeURIComponent(f.id)}`);
    snippet.value = { f, loading: false, lines: res.ok ? json.snippet?.lines ?? null : null, error: res.ok ? '' : (json.message ?? 'Could not load.') };
}

async function refreshStatus() {
    if (scanning.value || !props.canManage) return;
    const { res, json } = await call('status');
    if (res.ok) data.value = { ...data.value, ...json };
}
let t = null;
onMounted(() => { t = setInterval(() => { if (!document.hidden) refreshStatus(); }, 30000); });
onBeforeUnmount(() => { stopped = true; clearInterval(t); });
</script>

<template>
    <MonitorLayout active="security" :standalone="standalone" subtitle="Looks for changed critical files, suspicious (webshell-like) code and weak configuration. Runs from Cron Jobs and on demand." :monitor="monitor" :auto-refresh="false" :refresh-seconds="refreshSeconds">
        <div v-if="!canManage" class="alert alert-secondary">Only a system super admin can see and run the security scan.</div>
        <template v-else>
            <!-- Status + actions -->
            <div class="card mon-card mb-3" :class="'border-' + st.cls">
                <div class="card-body">
                    <div class="d-flex flex-wrap align-items-center gap-3">
                        <div class="fs-1 lh-1" :class="'text-' + st.cls"><i class="bi" :class="st.icon"></i></div>
                        <div class="me-auto">
                            <div class="fs-5 fw-semibold" :class="'text-' + st.cls">{{ st.text }}</div>
                            <div v-if="last" class="small text-muted">Last scan {{ when(last.scanned_at) }} · {{ last.files }} files in {{ last.seconds }}s</div>
                            <div v-else class="small text-muted">Press "Scan now" to run the first scan.</div>
                        </div>
                        <div class="d-flex gap-2 flex-wrap">
                            <button class="btn btn-primary" :disabled="scanning" @click="scan(true)"><i class="bi bi-search me-1"></i>{{ scanning ? 'Scanning…' : 'Scan now' }}</button>
                            <button class="btn btn-outline-secondary" :disabled="scanning || !data.can_accept || !!busy" @click="acceptBaseline" :title="data.can_accept ? 'Trust the files as they are now (master password)' : 'Run Scan now first, then accept the result as trusted'"><i class="bi bi-patch-check me-1"></i>Accept as baseline</button>
                        </div>
                    </div>
                    <div v-if="!scanning && !msg" class="small text-muted mt-2">1) <strong>Scan now</strong> to check files · 2) if the result is clean, <strong>Accept as baseline</strong> so future changes are detected.</div>
                    <div v-if="scanning" class="progress mt-3" style="height: 6px"><div class="progress-bar progress-bar-striped progress-bar-animated" :style="{ width: Math.max(5, progress) + '%' }"></div></div>
                    <div v-if="last && !scanning" class="alert mt-3 mb-0 py-2" :class="'alert-' + (st.cls === 'secondary' ? 'light' : st.cls)"><strong>{{ headline }}</strong></div>
                    <div v-if="msg" class="small text-success mt-2"><i class="bi bi-check-circle me-1"></i>{{ msg }}</div>
                    <div v-if="err" class="small text-danger mt-2"><i class="bi bi-x-circle me-1"></i>{{ err }}</div>
                </div>
            </div>

            <MobileToolbar :stats-hint="findings.length" :actions-count="sel.length" :filters-count="[sevFilter, typeFilter, search.trim()].filter(Boolean).length" />

            <MobilePanel kind="stats">
            <div class="row g-2 mb-3" v-if="last">
                <div v-for="s in ['critical', 'high', 'medium', 'low', 'info']" :key="s" class="col-6 col-md">
                    <button type="button" class="mon-tile w-100 text-center bg-transparent" :class="{ 'border-primary': sevFilter === s }" @click="sevFilter = sevFilter === s ? '' : s">
                        <strong>{{ counts[s] ?? 0 }}</strong><span class="text-capitalize">{{ s }}</span>
                    </button>
                </div>
            </div>
            </MobilePanel>

            <div class="card mon-card mb-3">
                <div class="card-body small">
                    <div class="mon-head mb-2" role="button" @click="help = !help">
                        <span class="mon-ico"><i class="bi bi-info-circle"></i></span>
                        <div class="me-auto mon-title">How this works</div>
                        <i class="bi" :class="help ? 'bi-chevron-up' : 'bi-chevron-down'"></i>
                    </div>
                    <div v-show="help" class="row g-3 mb-3">
                        <div class="col-md-6"><div class="fw-semibold"><i class="bi bi-search me-1"></i>Scan now</div>
                            <div class="text-muted">Checks the whole project right now: (1) important files (code, routes, config, composer files, public/index.php) against the trusted baseline, (2) webshell-like or hidden PHP code, PHP files in storage/public, (3) weak settings (debug on, http, open permissions, exposed .env/.sql files). It only reads files; it never changes or deletes anything. It also runs by itself from Cron Jobs every 6 hours.</div></div>
                        <div class="col-md-6"><div class="fw-semibold"><i class="bi bi-patch-check me-1"></i>Accept as baseline</div>
                            <div class="text-muted">Tells the system "the files are exactly as they should be right now". It saves a signed fingerprint of every tracked file. After that, any file that is changed, added or deleted shows up as a <strong>high</strong> alert (a possible hack). Press it only when you are sure the code is clean (first time, and after each deploy/update). Needs your master password and is written to the activity log.</div></div>
                    </div>
                    <div v-show="help" class="alert alert-light border small mb-3"><strong>After a git pull / deploy:</strong> changed files are reported as "High" because the server cannot tell your update from an attacker's edit. Check the list is only what you deployed, then press <em>Accept as baseline</em> (or run <code>php artisan security:baseline</code> at the end of your deploy script). Anything that changes <em>without</em> a deploy is the real alert. Build files in <code>public/build</code> are not tracked one by one (their names change on every build).</div>
                    <div class="mon-row"><span>Baseline</span>
                        <strong v-if="baseline.state === 'ok'">{{ baseline.files }} files trusted · accepted {{ when(baseline.created_at) }} by {{ baseline.created_by ?? '-' }}</strong>
                        <strong v-else-if="baseline.state === 'tampered'" class="text-danger">Baseline file was edited outside this tool</strong>
                        <strong v-else class="text-warning">None yet: review the findings, then press "Accept as baseline"</strong>
                    </div>
                    <div class="text-muted pt-1">Accept a new baseline after every deploy or update; until then changed files are reported as high findings.</div>
                </div>
            </div>

            <MobilePanel kind="filters">
            <!-- Filters -->
            <div class="d-flex flex-wrap gap-2 mb-3 align-items-center mon-filters">
                <span class="text-muted small me-auto">{{ shown.length }} of {{ findings.length }} findings<span v-if="last?.truncated"> (list capped)</span></span>
                <select v-model="sevFilter" @change="resetPages" class="form-select form-select-sm mon-filter"><option value="">All severities</option><option v-for="s in Object.keys(SEV)" :key="s" :value="s">{{ s }}</option></select>
                <select v-model="typeFilter" @change="resetPages" class="form-select form-select-sm mon-filter"><option value="">All types</option><option v-for="g in GROUPS" :key="g.key" :value="g.key">{{ g.label }}</option></select>
                <select v-model.number="perPage" @change="resetPages" class="form-select form-select-sm mon-filter" style="width: 110px"><option :value="10">10 / page</option><option :value="25">25 / page</option><option :value="50">50 / page</option><option :value="100">100 / page</option></select>
                <input v-model="search" @input="resetPages" type="search" class="form-control form-control-sm mon-search" placeholder="Search path / message" />
            </div>
            </MobilePanel>

            <MobilePanel kind="actions">
            <div v-if="sel.length" class="alert alert-primary d-flex align-items-center flex-wrap gap-2 py-2">
                <span><strong>{{ sel.length }}</strong> selected</span>
                <button class="btn btn-sm btn-primary" :disabled="!!busy" @click="ignoreSelected"><i class="bi bi-eye-slash me-1"></i>Ignore selected</button>
                <button v-if="sel.length < shown.length" class="btn btn-sm btn-outline-primary" @click="selectAllShown">Select all {{ Math.min(shown.length, 500) }} matching</button>
                <button class="btn btn-sm btn-link ms-auto" @click="sel = []">Clear</button>
            </div>
            <div v-else-if="shown.length > 1" class="small mb-2"><button class="btn btn-sm btn-link p-0" @click="selectAllShown">Select all {{ Math.min(shown.length, 500) }} matching findings</button></div>
            </MobilePanel>

            <div v-if="last && !findings.length" class="card mon-card"><div class="card-body text-center text-muted py-4"><i class="bi bi-shield-check fs-2 text-success d-block mb-1"></i>Nothing to report.</div></div>

            <div v-for="g in grouped" :key="g.key" class="card mon-card mb-3">
                <div class="card-body pb-2">
                    <div class="mon-head" role="button" @click="open[g.key] = !open[g.key]">
                        <span class="mon-ico"><i class="bi" :class="g.icon"></i></span>
                        <div class="me-auto"><div class="mon-title">{{ g.label }} · {{ g.all.length }}</div><div class="small text-muted">{{ g.hint }}</div></div>
                        <i class="bi" :class="open[g.key] ? 'bi-chevron-up' : 'bi-chevron-down'"></i>
                    </div>
                    <div v-show="open[g.key]" class="table-responsive">
                        <table class="table table-sm align-middle mon-table mb-0">
                            <thead><tr><th style="width: 32px"><input type="checkbox" class="form-check-input" :checked="pageAllOn(g)" title="Select this page" @change="togglePage(g)" /></th><th>Severity</th><th>Where</th><th>What</th><th class="text-end">Actions</th></tr></thead>
                            <tbody>
                                <tr v-for="f in g.items" :key="f.id" :class="{ 'table-active': isSel(f.id) }">
                                    <td><input type="checkbox" class="form-check-input" :checked="isSel(f.id)" @change="toggle(f.id)" /></td>
                                    <td><span class="badge text-capitalize" :class="SEV[f.severity]?.cls">{{ f.severity }}</span></td>
                                    <td class="text-break"><code>{{ f.path || '-' }}</code><span v-if="f.line" class="text-muted">:{{ f.line }}</span></td>
                                    <td class="text-break">{{ f.message }}<div v-if="f.detail" class="small text-muted">{{ f.detail }}</div></td>
                                    <td class="text-end text-nowrap">
                                        <button v-if="['integrity', 'code', 'sast'].includes(f.type) && f.rule !== 'file_deleted'" class="btn btn-sm btn-outline-secondary me-1" @click="viewSnippet(f)">View</button>
                                        <button class="btn btn-sm btn-outline-secondary" :disabled="!!busy" title="Hide this finding: you checked it and it is expected (master password)" @click="ignore(f)">Ignore</button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                        <MonitorPager v-if="g.totalPages > 1" :page="g.page" :total-pages="g.totalPages" :total="g.all.length" @go="pages[g.key] = $event" />
                    </div>
                </div>
            </div>

            <div v-if="data.ignored?.length" class="card mon-card mb-3">
                <div class="card-body">
                    <div class="mon-head" role="button" @click="showIgnored = !showIgnored">
                        <span class="mon-ico"><i class="bi bi-eye-slash"></i></span>
                        <div class="me-auto mon-title">Ignored findings · {{ data.ignored.length }}</div>
                        <i class="bi" :class="showIgnored ? 'bi-chevron-up' : 'bi-chevron-down'"></i>
                    </div>
                    <div v-show="showIgnored">
                        <div class="small text-muted mb-2">These findings were marked "known / accepted" by an admin, so they are hidden from the list and do not raise alerts. Un-ignore brings them back.</div>
                        <div v-for="i in data.ignored" :key="i.id" class="mon-row">
                            <span class="text-break"><span class="badge text-capitalize me-1" :class="SEV[i.severity]?.cls">{{ i.severity }}</span><code v-if="i.path">{{ i.path }}</code><span v-else>{{ i.message || i.rule }}</span><span class="small text-muted"> · {{ i.rule }}<template v-if="i.by"> · ignored by {{ i.by }}</template></span></span>
                            <button class="btn btn-sm btn-outline-secondary" :disabled="!!busy" @click="unignore(i)">Un-ignore</button>
                        </div>
                    </div>
                </div>
            </div>
        </template>

        <!-- Snippet modal -->
        <div v-if="snippet" class="modal d-block" style="background: rgba(0,0,0,.45)" @click.self="snippet = null">
            <div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content">
                <div class="modal-header"><h6 class="modal-title text-break">{{ snippet.f.path }}<span v-if="snippet.f.line">:{{ snippet.f.line }}</span></h6><button type="button" class="btn-close" @click="snippet = null"></button></div>
                <div class="modal-body">
                    <div v-if="snippet.loading" class="text-muted">Loading…</div>
                    <div v-else-if="!snippet.lines" class="text-muted">{{ snippet.error || 'No preview available for this finding.' }}</div>
                    <pre v-else class="small mb-0" style="white-space: pre-wrap; word-break: break-all"><span v-for="l in snippet.lines" :key="l.n" :class="l.hit ? 'bg-warning-subtle d-block' : 'd-block'">{{ String(l.n).padStart(4) }}  {{ l.text }}</span></pre>
                    <div class="small text-muted mt-2">Shown as plain text, secrets masked. Never executed.</div>
                </div>
            </div></div>
        </div>
    </MonitorLayout>
</template>
