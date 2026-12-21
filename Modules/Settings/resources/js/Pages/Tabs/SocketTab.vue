<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import { pinHeaders, withMasterPin } from '@/composables/useConfirm.js';
import { startTimer } from '@/composables/useTimed.js';
import { useCompactCards } from '@/composables/useCompactCards.js';
import ResponseTime from '@/Components/ResponseTime.vue';


// Settings > Socket (super admin only). Three blocks: server status + control, the connection, and the company switches.
const props = defineProps({ socket: { type: Object, required: true } });

const canWrite = computed(() => !!props.socket.canWrite);
const available = computed(() => !!props.socket.available);
const source = computed(() => props.socket.form?.source ?? 'none');

// ---------------------------------------------------------------- connection form (saved in the database)
const f0 = props.socket.form ?? {};
const form = useForm({
    app_id: f0.app_id ?? '', app_key: f0.app_key ?? '', app_secret: '',
    host: f0.host ?? '127.0.0.1', port: f0.port ?? '8080', scheme: f0.scheme ?? 'http',
    public_host: f0.public_host ?? '', public_port: f0.public_port ?? '443', public_scheme: f0.public_scheme ?? 'https',
    auto_start: f0.auto_start ?? true,
});
const hasSecret = computed(() => !!props.socket.form?.has_secret);
const connectionReady = computed(() => !!form.app_key && (hasSecret.value || !!form.app_secret));

// What each side will really use, shown as plain addresses.
const serverUrl = computed(() => `${form.scheme}://${form.host || '127.0.0.1'}:${form.port || 8080}`);
const siteIsHttps = window.location.protocol === 'https:';
const browserUrl = computed(() => `${form.public_scheme === 'https' ? 'wss' : 'ws'}://${form.public_host || window.location.hostname}:${form.public_port || (form.public_scheme === 'https' ? 443 : 80)}`);

function saveConnection() {
    form.post('/settings/reverb', { preserveScroll: true, onSuccess: () => { form.app_secret = ''; msg.value = null; } });
}
const rand = (n) => Array.from(crypto.getRandomValues(new Uint8Array(n)), (b) => 'abcdefghijklmnopqrstuvwxyz0123456789'[b % 36]).join('');
function generate() {
    form.app_id = form.app_id || String(Math.floor(100000 + Math.random() * 900000));
    form.app_key = rand(20);
    form.app_secret = rand(32);
}

// ---------------------------------------------------------------- server status + control (start / stop / restart need the master PIN)
// The connection form starts collapsed (it is set once); it opens by itself when a save is refused.
const { compact, shown: cardShown } = useCompactCards(); // cards fold only on phones
const connOpen = ref(false);
const coOpen = ref(false); // companies list starts collapsed too
watch(() => form.hasErrors, (e) => { if (e) connOpen.value = true; });
const running = ref(null); // null = not checked yet
const busy = ref('');
const msg = ref(null); // { ok, message }
const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content ?? '';

async function call(path, pin = null) {
    const lap = startTimer();
    const res = await fetch(path, { method: 'POST', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf(), ...(pin ? pinHeaders(pin) : {}) }, credentials: 'same-origin' });
    const body = await res.json().catch(() => ({}));
    const ms = lap();
    if (body?.errors?.master_password) return { ok: false, pinError: body.errors.master_password[0] }; // wrong PIN: the dialog asks again
    return res.ok ? { ...body, ms } : { ok: false, ms, message: body?.message || `Request failed (HTTP ${res.status}).` };
}
async function check() {
    if (!available.value) { running.value = false; return; }
    running.value = null;
    try { running.value = !!(await call('/settings/reverb/status')).ok; } catch { running.value = false; }
}
async function testConnection() {
    busy.value = 'test';
    msg.value = null;
    try { const r = await call('/settings/reverb/test'); msg.value = r; running.value = !!r.ok; } finally { busy.value = ''; }
}
const LABEL = { start: 'Start', stop: 'Stop', restart: 'Restart' };
async function control(action) {
    msg.value = null;
    const asked = await withMasterPin({
        title: `${LABEL[action]} the socket server?`,
        message: action === 'start' ? 'This starts the live updates server. Enter your master password to continue.' : 'Live updates stop for every company until the server runs again. Enter your master password to continue.',
        confirmText: LABEL[action],
        tone: action === 'start' ? 'warning' : 'danger',
    }, async (pin) => {
        busy.value = action;
        try {
            const r = await call(`/settings/reverb/${action}`, pin);
            if (r.pinError) return r.pinError;
            msg.value = r;
            return null;
        } catch {
            msg.value = { ok: false, message: 'Request failed.' };
            return null;
        } finally {
            busy.value = '';
        }
    });
    if (asked !== false) check();
}
onMounted(check);

const state = computed(() => {
    if (!available.value) return 'off';
    if (running.value === null) return 'checking';
    return running.value ? 'running' : 'stopped';
});
const STATE = {
    off: { title: 'Not configured', sub: 'Generate a key below, save the connection, then start the server.' },
    checking: { title: 'Checking...', sub: 'Asking the server if the socket server answers.' },
    running: { title: 'Running', sub: 'Pages of the companies switched on below update instantly.' },
    stopped: { title: 'Stopped', sub: 'Pages use the Auto Refresh timer until the server is started.' },
};

// ---------------------------------------------------------------- company switches
const rows = reactive((props.socket.companies ?? []).map((c) => ({ ...c })));
const dirty = computed(() => rows.some((c, i) => c.enabled !== !!props.socket.companies?.[i]?.enabled));
const onCount = computed(() => rows.filter((c) => c.enabled).length);
const saving = ref(false);
function setAll(on) { rows.forEach((c) => (c.enabled = on)); }
async function saveCompanies() {
    const turnedOff = rows.filter((c, i) => !c.enabled && props.socket.companies?.[i]?.enabled).length;
    await withMasterPin({
        title: 'Save company switches?',
        message: (turnedOff ? turnedOff + ' compan' + (turnedOff === 1 ? 'y stops' : 'ies stop') + ' getting live updates. ' : '') + 'Enter your master password to save.',
        confirmText: 'Save companies',
        tone: turnedOff ? 'danger' : 'warning',
    }, (pin) => new Promise((resolve) => {
        saving.value = true;
        router.post('/settings/reverb/companies', { companies: Object.fromEntries(rows.map((c) => [c.id, c.enabled])) }, {
            preserveScroll: true,
            headers: pinHeaders(pin),
            onSuccess: () => resolve(null),
            onError: (e) => resolve(e.master_password ?? null),
            onCancel: () => resolve(null),
            onFinish: () => (saving.value = false),
        });
    }));
}
const q = ref('');
const page = ref(1);
const PER = 5;
const filtered = computed(() => { const t = q.value.trim().toLowerCase(); return t ? rows.filter((c) => c.name.toLowerCase().includes(t)) : rows; });
const pages = computed(() => Math.max(1, Math.ceil(filtered.value.length / PER)));
const shown = computed(() => filtered.value.slice((Math.min(page.value, pages.value) - 1) * PER, Math.min(page.value, pages.value) * PER));
watch(q, () => (page.value = 1));
const initial = (name) => (name || '?').trim().charAt(0).toUpperCase();
</script>

<template>
    <div :class="['sk', { 'sk-wide': !compact }]">
        <!-- 1. Status + control -->
        <section class="sk-hero" :class="'is-' + state">
            <div class="sk-hero-main">
                <span class="sk-dot" :class="'is-' + state"><i class="bi bi-broadcast"></i></span>
                <div class="min-w-0">
                    <div class="sk-titlerow">
                        <h3 class="sk-title">{{ STATE[state].title }}</h3>
                        <span class="sk-eyebrow">Socket server</span>
                    </div>
                    <div class="sk-sub">{{ STATE[state].sub }}</div>
                    <div class="sk-chips">
                        <span class="gs-pill muted" title="Where the connection settings come from">{{ source === 'database' ? 'Settings: database' : source === 'env' ? 'Settings: .env file' : 'Settings: not saved' }}</span>
                        <span class="gs-pill muted"><i class="bi bi-building me-1"></i>{{ onCount }} of {{ rows.length }} companies on</span>
                    </div>
                </div>
            </div>
            <div class="sk-hero-actions">
                <div class="sk-btns">
                    <button type="button" class="btn btn-success" :disabled="!canWrite || !!busy || running === true || !available" @click="control('start')"><i class="bi bi-play-fill me-1"></i>{{ busy === 'start' ? 'Starting...' : 'Start' }}</button>
                    <button type="button" class="btn btn-outline-danger" :disabled="!canWrite || !!busy || running !== true" @click="control('stop')"><i class="bi bi-stop-fill me-1"></i>{{ busy === 'stop' ? 'Stopping...' : 'Stop' }}</button>
                    <button type="button" class="btn btn-outline-secondary" :disabled="!canWrite || !!busy || !available" @click="control('restart')"><i class="bi bi-arrow-repeat me-1"></i>{{ busy === 'restart' ? 'Restarting...' : 'Restart' }}</button>
                </div>
                <div class="sk-hint"><i class="bi bi-shield-lock me-1"></i>Needs master password &middot; <button type="button" class="btn btn-link btn-sm p-0 align-baseline" :disabled="!!busy" @click="check">Refresh status</button></div>
            </div>
            <div v-if="msg && msg.ms != null" class="sk-time"><ResponseTime :ms="msg.ms" /></div>
            <div v-if="msg" :class="['sk-msg', msg.ok ? 'ok' : 'bad']"><i :class="['bi me-1', msg.ok ? 'bi-check-circle' : 'bi-exclamation-triangle']"></i>{{ msg.message }}</div>
        </section>

        <div class="row g-4">
            <!-- 2. Connection -->
            <div class="col-xl-7">
                <section class="sk-card h-100" :class="{ 'is-collapsed': !cardShown(connOpen) }">
                    <button type="button" class="sk-card-head sk-card-toggle" :aria-expanded="cardShown(connOpen)" @click="compact && (connOpen = !connOpen)">
                        <span class="gs-icon"><i class="bi bi-plug"></i></span>
                        <div class="sk-card-headtext">
                            <h5>Connection</h5>
                            <div class="sk-card-sub">One socket server for all companies. The secret is stored encrypted and never shown again.</div>
                        </div>
                        <span v-if="!cardShown(connOpen)" class="sk-card-summary">{{ serverUrl }}</span>
                        <i :class="['bi sk-chev', cardShown(connOpen) ? 'bi-chevron-up' : 'bi-chevron-down']"></i>
                    </button>
                    <div v-show="cardShown(connOpen)" class="sk-card-body">

                    <div class="sk-group">
                        <div class="sk-group-title"><span class="sk-step">1</span>Key</div>
                        <div class="row g-3">
                            <div class="col-sm-3"><label class="form-label">App ID</label><input v-model="form.app_id" class="form-control" :class="{ 'is-invalid': form.errors.app_id }" :disabled="!canWrite" /></div>
                            <div class="col-sm-4">
                                <label class="form-label">App key <span class="text-muted fw-normal">(public)</span></label>
                                <input v-model="form.app_key" class="form-control" :class="{ 'is-invalid': form.errors.app_key }" autocomplete="off" :disabled="!canWrite" />
                                <div v-if="form.errors.app_key" class="invalid-feedback">{{ form.errors.app_key }}</div>
                            </div>
                            <div class="col-sm-5">
                                <label class="form-label">App secret</label>
                                <input v-model="form.app_secret" type="password" class="form-control" autocomplete="new-password" :placeholder="hasSecret ? 'Saved - leave blank to keep' : ''" :disabled="!canWrite" />
                            </div>
                        </div>
                        <button type="button" class="btn btn-sm btn-outline-secondary mt-2" :disabled="!canWrite" @click="generate"><i class="bi bi-magic me-1"></i>Generate key and secret</button>
                    </div>

                    <div class="sk-group">
                        <div class="sk-group-title"><span class="sk-step">2</span>Server address <span class="sk-group-note">where Laravel and the socket server reach each other (usually 127.0.0.1, plain http)</span></div>
                        <div class="row g-3">
                            <div class="col-sm-6"><label class="form-label">Host</label><input v-model="form.host" class="form-control" placeholder="127.0.0.1" :class="{ 'is-invalid': form.errors.host }" :disabled="!canWrite" /></div>
                            <div class="col-6 col-sm-3"><label class="form-label">Port</label><input v-model="form.port" type="number" class="form-control" placeholder="8080" :disabled="!canWrite" /></div>
                            <div class="col-6 col-sm-3"><label class="form-label">Scheme</label><select v-model="form.scheme" class="form-select" :disabled="!canWrite"><option value="http">http</option><option value="https">https</option></select></div>
                        </div>
                        <div class="sk-url"><i class="bi bi-hdd-network me-1"></i>Laravel connects to <code>{{ serverUrl }}</code></div>
                    </div>

                    <div class="sk-group">
                        <div class="sk-group-title"><span class="sk-step">3</span>Browser address <span class="sk-group-note">what visitors connect to (empty host = this site's own domain)</span></div>
                        <div class="row g-3">
                            <div class="col-sm-6"><label class="form-label">Domain</label><input v-model="form.public_host" class="form-control" placeholder="your-domain.com" :class="{ 'is-invalid': form.errors.public_host }" :disabled="!canWrite" /></div>
                            <div class="col-6 col-sm-3"><label class="form-label">Port</label><input v-model="form.public_port" type="number" class="form-control" placeholder="443" :disabled="!canWrite" /></div>
                            <div class="col-6 col-sm-3"><label class="form-label">Scheme</label><select v-model="form.public_scheme" class="form-select" :disabled="!canWrite"><option value="https">https (wss)</option><option value="http">http (ws)</option></select></div>
                        </div>
                        <div class="sk-url"><i class="bi bi-globe2 me-1"></i>Browsers connect to <code>{{ browserUrl }}</code></div>
                        <div v-if="form.public_scheme === 'http' && siteIsHttps" class="sk-warn"><i class="bi bi-exclamation-triangle me-1"></i>This site uses https, so browsers block a plain ws:// connection. Use https (wss).</div>
                    </div>

                    <div class="sk-group">
                        <div class="form-check form-switch">
                            <input id="sk-auto-start" v-model="form.auto_start" type="checkbox" class="form-check-input" :disabled="!canWrite" />
                            <label class="form-check-label" for="sk-auto-start">Start the socket server automatically if it stops</label>
                        </div>
                        <div class="sk-hint">Checked once a minute by the server cron (schedule:run); it only acts when the server does not answer, and needs permission to start processes. On a Linux server a supervisor / systemd unit for <code>php artisan reverb:start</code> is still the most reliable.</div>
                    </div>

                    <footer class="sk-actions">
                        <button type="button" class="btn btn-primary" :disabled="!canWrite || form.processing || !form.isDirty" @click="saveConnection"><i class="bi bi-save me-1"></i>Save connection</button>
                        <button type="button" class="btn btn-outline-secondary" :disabled="!!busy || !available" @click="testConnection"><i class="bi bi-plug me-1"></i>{{ busy === 'test' ? 'Testing...' : 'Test connection' }}</button>
                        <span v-if="!connectionReady" class="sk-hint ms-auto">Add an app key and secret to switch live updates on.</span>
                        <span v-else-if="form.isDirty" class="sk-hint ms-auto">Unsaved changes</span>
                    </footer>
                </div>
                </section>
            </div>

            <!-- 3. Companies -->
            <div class="col-xl-5">
                <section class="sk-card h-100" :class="{ 'is-collapsed': !cardShown(coOpen) }">
                    <button type="button" class="sk-card-head sk-card-toggle" :aria-expanded="cardShown(coOpen)" @click="compact && (coOpen = !coOpen)">
                        <span class="gs-icon"><i class="bi bi-buildings"></i></span>
                        <div class="sk-card-headtext">
                            <h5>Companies</h5>
                            <div class="sk-card-sub">Switch live updates on or off for each company. Every company has its own private channel.</div>
                        </div>
                        <span v-if="!cardShown(coOpen)" class="sk-card-summary">{{ onCount }} of {{ rows.length }} on</span>
                        <i :class="['bi sk-chev', cardShown(coOpen) ? 'bi-chevron-up' : 'bi-chevron-down']"></i>
                    </button>
                    <div v-show="cardShown(coOpen)" class="sk-card-body">

                    <input v-if="rows.length > PER" v-model="q" type="search" class="form-control form-control-sm mb-2" placeholder="Search company..." />
                    <div v-if="rows.length > 1" class="sk-bulk">
                        <span class="sk-count"><b>{{ onCount }}</b> of {{ rows.length }} on</span>
                        <span class="sk-seg" role="group" aria-label="Switch all companies">
                            <button type="button" :class="{ active: onCount === rows.length }" :disabled="!canWrite || !available" @click="setAll(true)"><i class="bi bi-lightning-charge-fill"></i> All on</button>
                            <button type="button" :class="{ active: onCount === 0 }" :disabled="!canWrite || !available" @click="setAll(false)"><i class="bi bi-power"></i> All off</button>
                        </span>
                    </div>

                    <ul class="sk-companies">
                        <li v-for="c in shown" :key="c.id" :class="{ off: !(available && c.enabled) }">
                            <span class="sk-avatar">{{ initial(c.name) }}</span>
                            <div class="sk-co-text">
                                <div class="sk-co-name">{{ c.name }} <span v-if="!c.is_active" class="gs-pill muted">Inactive</span></div>
                                <div class="sk-co-mode"><i :class="['bi me-1', available && c.enabled ? 'bi-lightning-charge-fill text-success' : 'bi-arrow-repeat']"></i>{{ available && c.enabled ? 'Instant updates' : 'Auto Refresh timer' }}</div>
                            </div>
                            <div class="form-check form-switch m-0">
                                <input :id="'sk-c-' + c.id" v-model="c.enabled" class="form-check-input" type="checkbox" role="switch" :disabled="!canWrite || !available" :aria-label="'Socket for ' + c.name" />
                            </div>
                        </li>
                        <li v-if="!filtered.length" class="text-muted small">{{ rows.length ? 'No company matches.' : 'No companies yet.' }}</li>
                    </ul>
                    <div v-if="pages > 1" class="sk-pager">
                        <button type="button" class="btn btn-sm btn-outline-secondary" :disabled="page <= 1" @click="page--"><i class="bi bi-chevron-left"></i></button>
                        <span>Page {{ Math.min(page, pages) }} of {{ pages }}</span>
                        <button type="button" class="btn btn-sm btn-outline-secondary" :disabled="page >= pages" @click="page++"><i class="bi bi-chevron-right"></i></button>
                    </div>

                    <footer class="sk-actions">
                        <button type="button" class="btn btn-primary" :disabled="!canWrite || !available || !dirty || saving" @click="saveCompanies"><i class="bi bi-save me-1"></i>Save companies</button>
                        <span class="sk-hint ms-auto">{{ available ? 'Applies on the next page load of that company.' : 'Set up the connection first.' }}</span>
                    </footer>
                </div>
                </section>
            </div>
        </div>

        <!-- 4. How it works -->
        <section class="sk-how">
            <div><i class="bi bi-lightning-charge"></i><strong>Instant</strong><span>Dashboard counts, workflow and cron status refresh the moment something changes.</span></div>
            <div><i class="bi bi-lock"></i><strong>Private per company</strong><span>A company only hears its own activity. System Monitor is for super admins.</span></div>
            <div><i class="bi bi-arrow-repeat"></i><strong>Safe fallback</strong><span>Off for a company, or server down? Pages use the <Link href="/settings/general">Auto Refresh</Link> timer.</span></div>
        </section>
    </div>
</template>

<style scoped>
.sk { display: flex; flex-direction: column; gap: 1.5rem; }
.sk .form-label { font-size: .78rem; font-weight: 600; margin-bottom: 4px; opacity: .8; }
.min-w-0 { min-width: 0; }

/* status hero */
.sk-hero { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .75rem 1.25rem; padding: .9rem 1.2rem; border-radius: 16px; border: 1px solid var(--card-border, rgba(128, 128, 128, .25)); background: var(--card-bg, #fff); box-shadow: 0 1px 3px rgba(15, 23, 42, .06); }
.sk-hero-main { display: flex; align-items: center; gap: 1rem; min-width: 0; }
.sk-dot { width: 44px; height: 44px; border-radius: 12px; display: inline-flex; align-items: center; justify-content: center; font-size: 1.3rem; flex-shrink: 0; background: rgba(128, 128, 128, .15); color: #64748b; }
.sk-dot.is-running { background: rgba(22, 163, 74, .14); color: #15803d; animation: sk-pulse 2s ease-out infinite; }
.sk-dot.is-stopped { background: rgba(220, 38, 38, .12); color: #dc2626; }
@keyframes sk-pulse { 0% { box-shadow: 0 0 0 0 rgba(22, 163, 74, .45); } 70% { box-shadow: 0 0 0 14px rgba(22, 163, 74, 0); } 100% { box-shadow: 0 0 0 0 rgba(22, 163, 74, 0); } }
.sk-eyebrow { font-size: .72rem; text-transform: uppercase; letter-spacing: .06em; font-weight: 700; opacity: .6; }
.sk-title { margin: 0; font-weight: 800; font-size: 1.2rem; }
.sk-titlerow { display: flex; align-items: baseline; gap: .6rem; }
.sk-sub { font-size: .84rem; opacity: .75; }
.sk-chips { display: flex; flex-wrap: wrap; gap: .4rem; margin-top: .4rem; }
.sk-hero-actions { display: flex; flex-direction: column; align-items: flex-end; gap: .3rem; }
.sk-btns { display: flex; flex-wrap: wrap; gap: .6rem; justify-content: flex-end; }
.sk-btns .btn { min-width: 96px; }
.sk-pager { display: flex; align-items: center; justify-content: center; gap: .75rem; font-size: .8rem; margin: -.4rem 0 1rem; }
.sk-hint { font-size: .78rem; opacity: .7; }
.sk-time { flex: 1 1 100%; margin-bottom: -8px; }
.sk-msg { flex: 1 1 100%; padding: .6rem .8rem; border-radius: 10px; font-size: .86rem; }
.sk-msg.ok { background: rgba(22, 163, 74, .1); color: #15803d; }
.sk-msg.bad { background: rgba(220, 38, 38, .09); color: #b91c1c; }

/* cards */
.sk-card { background: var(--card-bg, #fff); border: 1px solid var(--card-border, rgba(128, 128, 128, .25)); border-radius: 16px; box-shadow: 0 1px 3px rgba(15, 23, 42, .06); padding: 1.3rem 1.4rem; display: flex; flex-direction: column; }
.sk-card-head { display: flex; align-items: flex-start; gap: .75rem; margin-bottom: 1.1rem; }
.sk-card-head h5 { margin: 0; font-weight: 700; font-size: 1.05rem; }
.sk-card-sub { font-size: .8rem; opacity: .7; }
.sk-group { padding: 1rem 0; border-top: 1px solid rgba(128, 128, 128, .18); }
.sk-group:first-of-type { border-top: 0; padding-top: 0; }
.sk-group-title { font-weight: 700; font-size: .9rem; margin-bottom: .7rem; display: flex; align-items: center; flex-wrap: wrap; gap: .5rem; }
.sk-group-note { font-weight: 400; font-size: .76rem; opacity: .65; }
.sk-step { width: 22px; height: 22px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; font-size: .72rem; font-weight: 700; background: rgba(var(--accent-rgb, 5, 150, 105), .15); color: rgb(var(--accent-rgb, 5, 150, 105)); }
.sk-url { margin-top: .7rem; font-size: .8rem; padding: .4rem .65rem; border-radius: 8px; background: rgba(128, 128, 128, .1); display: inline-block; }
.sk-url code { color: inherit; font-weight: 600; }
.sk-warn { margin-top: .6rem; font-size: .8rem; color: #b45309; }
.sk-actions { margin-top: auto; padding-top: 1rem; display: flex; flex-wrap: wrap; align-items: center; gap: .6rem; border-top: 1px solid rgba(128, 128, 128, .18); }

/* companies */
.sk-bulk { display: flex; justify-content: space-between; align-items: center; margin-bottom: .75rem; }
.sk-count { font-size: .82rem; color: var(--text-muted); }
.sk-count b { color: var(--text-main); font-size: .95rem; }
.sk-seg { display: inline-flex; padding: 3px; gap: 2px; border-radius: 999px; background: rgba(128, 128, 128, .12); }
.sk-seg button { border: 0; background: transparent; padding: .28rem .8rem; border-radius: 999px; font-size: .78rem; font-weight: 600; color: var(--text-muted); }
.sk-seg button:hover:not(:disabled) { color: var(--text-main); background: rgba(128, 128, 128, .14); }
.sk-seg button.active { background: var(--card-bg); color: var(--text-main); box-shadow: 0 1px 3px rgba(15, 23, 42, .18); }
.sk-seg button:disabled { opacity: .5; }
.sk-companies { list-style: none; margin: 0 0 1rem; padding: 0; display: flex; flex-direction: column; gap: .5rem; min-height: 0; }
.sk-companies li { display: flex; align-items: center; gap: .75rem; padding: .65rem .8rem; border: 1px solid rgba(128, 128, 128, .22); border-radius: 12px; }
.sk-companies li:not(.off) { border-color: rgba(128, 128, 128, .22); }
.sk-avatar { width: 36px; height: 36px; border-radius: 10px; display: inline-flex; align-items: center; justify-content: center; font-weight: 700; background: rgba(var(--accent-rgb, 5, 150, 105), .14); color: rgb(var(--accent-rgb, 5, 150, 105)); flex-shrink: 0; }
.sk-co-text { flex: 1 1 auto; min-width: 0; }
.sk-co-name { font-weight: 600; overflow: hidden; text-overflow: ellipsis; }
.sk-co-mode { font-size: .76rem; opacity: .75; }

/* Desktop: the cards are always open, so no chevron / summary chip and a normal cursor */
.sk-wide .sk-chev, .sk-wide .sk-card-summary { display: none; }
.sk-wide .sk-card-toggle { cursor: default; }
.sk-card.is-collapsed { padding-top: .9rem; padding-bottom: .9rem; }
.sk-card.is-collapsed .sk-card-head { margin-bottom: 0; }
.sk-card-toggle { width: 100%; text-align: left; background: transparent; border: 0; padding: 0; color: inherit; align-items: center; }
.sk-card-toggle:hover .sk-chev { opacity: 1; }
.sk-card-headtext { flex: 1 1 auto; min-width: 0; }
.sk-card-summary { font-family: var(--bs-font-monospace, monospace); font-size: .74rem; padding: 2px 9px; border-radius: 999px; background: rgba(128, 128, 128, .12); white-space: nowrap; max-width: 40%; overflow: hidden; text-overflow: ellipsis; }
.sk-chev { opacity: .6; font-size: .95rem; flex: 0 0 auto; }
.sk-card-body { display: flex; flex-direction: column; flex: 1 1 auto; }
@media (max-width: 767.98px) {
    .sk { gap: 1rem; }
    .sk-hero { padding: .8rem .9rem; gap: .6rem; border-radius: 14px; }
    .sk-hero-main { gap: .7rem; width: 100%; }
    .sk-dot { width: 38px; height: 38px; font-size: 1.1rem; border-radius: 10px; }
    .sk-title { font-size: 1.05rem; }
    .sk-sub { font-size: .78rem; }
    .sk-hero-actions { width: 100%; align-items: stretch; }
    .sk-btns { display: grid; grid-template-columns: repeat(3, 1fr); gap: .4rem; }
    .sk-btns { gap: .35rem; }
    .sk-btns .btn { min-width: 0; height: 32px; padding: 0 .3rem; font-size: .78rem; display: inline-flex; align-items: center; justify-content: center; white-space: nowrap; }
    .sk-btns .btn .bi { margin-right: 3px !important; font-size: .9rem; }
    .sk-hint { text-align: center; font-size: .72rem; }
    .sk-card { padding: .9rem .9rem; border-radius: 14px; }
    .sk-card-head { margin-bottom: .8rem; }
    .sk-card-sub { display: none; }

    .sk-group { padding: .8rem 0; }
    .sk-group-note { flex-basis: 100%; }
    .sk-actions { flex-direction: column; align-items: stretch; }
    .sk-actions .btn { width: 100%; }
    .sk-actions .sk-hint { margin-left: 0 !important; text-align: center; }
    .sk-bulk { flex-wrap: wrap; gap: .5rem; }
    .sk-how > div { padding: .75rem .85rem; }
}
/* how it works */
.sk-how { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 1rem; }
@media (max-width: 767.98px) { .sk-how { display: none; } } /* hidden on phones (must come after the base rule) */
.sk-how > div { display: grid; grid-template-columns: auto 1fr; column-gap: .75rem; row-gap: 2px; padding: 1rem 1.1rem; border-radius: 14px; background: rgba(128, 128, 128, .07); font-size: .84rem; }
.sk-how i { grid-row: span 2; font-size: 1.3rem; color: rgb(var(--accent-rgb, 5, 150, 105)); align-self: center; }
.sk-how strong { font-size: .9rem; }
.sk-how span { opacity: .75; }
</style>
