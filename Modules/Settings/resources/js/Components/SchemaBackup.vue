<script setup>
import SmartLink from '@/Components/SmartLink.vue';
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import { pinHeaders, withMasterPin } from '@/composables/useConfirm.js';
import { toast } from './useToast.js';
import { api } from './crudApi.js';

// Full database export + backup plan: back up now / download a full export, retention settings, stored backups.
defineProps({ enabled: Boolean });

const BASE = '/settings/system-monitor/migrate/schema/backup';
const backups = ref([]);
const settings = ref({ keep_count: 7, keep_days: 30, include_tenants: true, gzip: true, skip_data: '' });
const disk = ref({ writable: true, used: 0, count: 0, free: null, path: '' });
const cron = ref(null);
const cleanupSummary = computed(() => {
    const n = Number(settings.value?.keep_count) || 0;
    const d = Number(settings.value?.keep_days) || 0;
    if (!n && !d) return 'Nothing is deleted automatically: every backup is kept.';
    const rules = [];
    if (d) rules.push(`it is older than ${d} day${d === 1 ? '' : 's'}`);
    if (n) rules.push(`more than ${n} newer backup${n === 1 ? '' : 's'} exist`);
    return `A backup is deleted when ${rules.join(' or ')}. The newest backup is always kept.`;
});
const companies = ref([]);
const zlib = ref(true);
const running = ref(false);
const working = ref('');
const error = ref('');
const scope = ref('all');
const exportCompany = ref('');
const copied = ref(false);
const remote = ref({ enabled: false, host: '', password_set: false, key_set: false });
const rf = ref({ enabled: false, driver: 'sftp', host: '', port: 22, username: '', root: '/backups', ssl: false, passive: true, keep_count: 14, keep_days: 60, password: '', key: '', clear_secrets: false });
const rfLoaded = ref(false);
const remoteItems = ref(null);
const remoteMsg = ref(null);
async function copyPath() {
    try { await navigator.clipboard.writeText(disk.value.full_path || disk.value.path); copied.value = true; setTimeout(() => (copied.value = false), 1500); } catch { /* clipboard blocked */ }
}

async function load() {
    const r = await api(BASE);
    if (!r.ok) { error.value = r.status === 404 ? 'Unlock Database tools first.' : `Could not load backups (${r.status}).`; return; }
    error.value = '';
    backups.value = r.body.backups;
    settings.value = { ...r.body.settings };
    disk.value = r.body.disk;
    cron.value = r.body.cron;
    companies.value = r.body.companies ?? [];
    zlib.value = r.body.zlib;
    running.value = r.body.running;
    remote.value = r.body.remote ?? remote.value;
    if (!rfLoaded.value && r.body.remote) { rf.value = { ...rf.value, ...r.body.remote, password: '', key: '', clear_secrets: false }; rfLoaded.value = true; if (r.body.remote.enabled) loadRemote(); }
}
onMounted(load);

const size = (b) => (b >= 1073741824 ? `${(b / 1073741824).toFixed(2)} GB` : b >= 1048576 ? `${(b / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(b / 1024))} KB`);
const when = (s) => { try { return new Date(s).toLocaleString(); } catch { return s; } };
const scopes = computed(() => [
    { v: 'all', label: 'Everything', hint: settings.value.include_tenants ? 'Central + company databases' : 'Central (company DBs off in plan)' },
    { v: 'central', label: 'Central only', hint: 'Main database' },
    ...(companies.value.length ? [{ v: 'tenants', label: 'Company DBs', hint: `${companies.value.length} database(s)` }] : []),
]);

async function post(path, body, pin) {
    const res = await fetch(`${BASE}/${path}`, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { Accept: 'application/json, application/octet-stream', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '', ...(pin ? pinHeaders(pin) : {}) },
        body: JSON.stringify(body),
    });
    return res;
}
async function fail(res) {
    const b = await res.json().catch(() => ({}));
    return { ok: false, message: b.errors?.master_password?.[0] ?? b.message ?? `Failed (${res.status}).`, pin: !!b.errors?.master_password || res.status === 429 };
}
async function saveBlob(res, fallback) {
    const name = decodeURIComponent(/filename\*?=(?:UTF-8'')?"?([^";]+)"?/i.exec(res.headers.get('Content-Disposition') ?? '')?.[1] ?? fallback);
    const blob = await res.blob();
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = name;
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(a.href), 4000);
    return blob.size;
}

function guarded(key, opts, fn) {
    if (working.value) return;
    return withMasterPin(opts, async (pin) => {
        working.value = key;
        error.value = '';
        try {
            const r = await fn(pin);
            if (r?.pin) return r.message;
            if (r && !r.ok) error.value = r.message;
        } finally { working.value = ''; }
        return null;
    });
}

const backupNow = () => guarded('run', {
    title: 'Back up the database now?',
    message: 'A full backup file (with password hashes and encrypted values) is written to the server. Big databases can take a minute.',
    confirmText: 'Back up',
}, async (pin) => {
    const res = await post('run', { scope: scope.value }, pin);
    if (!res.ok) return fail(res);
    const b = await res.json();
    backups.value = b.backups ?? backups.value;
    toast('success', 'Backup created.');
    load();
    return { ok: true };
});

const downloadExport = () => guarded('export', {
    title: 'Download the full database export?',
    message: 'The whole database is streamed to your browser as an .sql file and nothing is kept on the server. The file contains secrets: keep it private. This is written to the Activity Log.',
    confirmText: 'Download',
}, async (pin) => {
    const res = await post('export', { company: exportCompany.value || null }, pin);
    if (!res.ok) return fail(res);
    const n = await saveBlob(res, 'database_full.sql');
    toast('success', `Export downloaded (${size(n)}).`);
    return { ok: true };
});

const download = (b) => guarded(`dl:${b.file}`, { title: 'Download this backup?', message: `${b.file} (${size(b.size)}). The file contains secrets; the download is written to the Activity Log.`, confirmText: 'Download' }, async (pin) => {
    const res = await post('download', { file: b.file }, pin);
    if (!res.ok) return fail(res);
    await saveBlob(res, b.file.split('/').pop());
    return { ok: true };
});

const remove = (b) => guarded(`rm:${b.file}`, { title: 'Delete this backup?', message: `${b.file} will be removed from the server for good.`, confirmText: 'Delete', tone: 'danger' }, async (pin) => {
    const res = await post('delete', { file: b.file }, pin);
    if (!res.ok) return fail(res);
    backups.value = (await res.json()).backups ?? [];
    load();
    toast('success', 'Backup deleted.');
    return { ok: true };
});

// ---- Stored backups: search, date filter, 10 per page, retention clean-up ----
const PER_PAGE = 10;
const q = ref('');
const from = ref('');
const to = ref('');
const kind = ref('');
const page = ref(1);
const filtered = computed(() => {
    const text = q.value.trim().toLowerCase();
    const f = from.value ? new Date(`${from.value}T00:00:00`).getTime() : null;
    const t = to.value ? new Date(`${to.value}T23:59:59`).getTime() : null;
    return backups.value.filter((b) => {
        const ts = new Date(b.created_at).getTime();
        if (f !== null && ts < f) return false;
        if (t !== null && ts > t) return false;
        if (kind.value === 'central' && b.dir !== 'central') return false;
        if (kind.value === 'tenant' && b.dir === 'central') return false;
        if (kind.value === 'scheduler' && b.trigger !== 'scheduler') return false;
        if (kind.value === 'manual' && b.trigger === 'scheduler') return false;
        if (!text) return true;
        return [b.label, b.file, b.by, b.database, when(b.created_at), b.created_at].some((v) => String(v ?? '').toLowerCase().includes(text));
    });
});
const pages = computed(() => Math.max(1, Math.ceil(filtered.value.length / PER_PAGE)));
const shown = computed(() => filtered.value.slice((Math.min(page.value, pages.value) - 1) * PER_PAGE, Math.min(page.value, pages.value) * PER_PAGE));
watch([q, from, to, kind], () => { page.value = 1; });
watch(pages, (n) => { if (page.value > n) page.value = n; });
const filtering = computed(() => !!(q.value || from.value || to.value || kind.value));
function clearFilters() { q.value = ''; from.value = ''; to.value = ''; kind.value = ''; }

// Backups the plan would delete right now (the newest of each folder always stays).
const expired = computed(() => {
    const s = settings.value;
    const byDir = {};
    for (const b of backups.value) (byDir[b.dir] ??= []).push(b);
    let n = 0;
    for (const list of Object.values(byDir)) {
        list.sort((a, b) => new Date(b.created_at) - new Date(a.created_at));
        list.forEach((b, i) => {
            if (i === 0) return;
            const tooMany = s.keep_count > 0 && i >= s.keep_count;
            const tooOld = s.keep_days > 0 && new Date(b.created_at) < new Date(Date.now() - s.keep_days * 86400000);
            if (tooMany || tooOld) n++;
        });
    }
    return n;
});
// ---- Tick backups and delete them together ----
const selected = ref([]);
const isSel = (b) => selected.value.includes(b.file);
const toggle = (b) => { selected.value = isSel(b) ? selected.value.filter((f) => f !== b.file) : [...selected.value, b.file]; };
const pageAllOn = computed(() => shown.value.length > 0 && shown.value.every(isSel));
const pageSome = computed(() => shown.value.some(isSel) && !pageAllOn.value);
function togglePage() {
    const files = shown.value.map((b) => b.file);
    selected.value = pageAllOn.value ? selected.value.filter((f) => !files.includes(f)) : [...new Set([...selected.value, ...files])];
}
const selectFiltered = () => { selected.value = filtered.value.map((b) => b.file); };
watch(backups, (list) => { const have = new Set(list.map((b) => b.file)); selected.value = selected.value.filter((f) => have.has(f)); });
const removeSelected = () => guarded('rm-many', {
    title: `Delete ${selected.value.length} backup(s)?`,
    message: `The ${selected.value.length} ticked backup file(s) will be removed from the server for good.`,
    confirmText: 'Delete selected',
    tone: 'danger',
}, async (pin) => {
    const res = await post('delete-many', { files: selected.value }, pin);
    if (!res.ok) return fail(res);
    const b = await res.json();
    backups.value = b.backups ?? backups.value;
    selected.value = [];
    load();
    toast('success', `${b.removed} backup(s) deleted.`);
    return { ok: true };
});

const pruneNow = () => guarded('prune', {
    title: 'Delete old backups now?',
    message: `Deletes backups older than ${settings.value.keep_days || '∞'} day(s)${settings.value.keep_count ? ` or beyond the last ${settings.value.keep_count}` : ''} (saved plan). The newest backup of each database always stays. About ${expired.value} file(s) match.`,
    confirmText: 'Delete old backups',
    tone: 'danger',
}, async (pin) => {
    const res = await post('prune', {}, pin);
    if (!res.ok) return fail(res);
    const b = await res.json();
    backups.value = b.backups ?? backups.value;
    load();
    toast('success', b.removed ? `${b.removed} old backup(s) deleted.` : 'No old backups to delete.');
    return { ok: true };
});

const saveSettings = () => guarded('settings', { title: 'Save the backup plan?', message: 'Retention is applied after every backup.', confirmText: 'Save' }, async (pin) => {
    const res = await post('settings', { ...settings.value }, pin);
    if (!res.ok) return fail(res);
    settings.value = { ...(await res.json()).settings };
    toast('success', 'Backup plan saved.');
    return { ok: true };
});

// ---- Other server (SFTP / FTP) ----
async function loadRemote() {
    const r = await api(`${BASE}/remote/list`);
    remoteItems.value = r.ok ? r.body.items : null;
    if (!r.ok) remoteMsg.value = { ok: false, text: r.body?.message ?? `Could not read the other server (${r.status}).` };
}
const onDefaultPort = () => { rf.value.port = rf.value.driver === 'ftp' ? 21 : 22; };
const saveRemote = () => guarded('remote-save', { title: 'Save the other-server settings?', message: 'The login is stored encrypted on this server and is never shown again.', confirmText: 'Save' }, async (pin) => {
    const res = await post('remote/settings', { ...rf.value }, pin);
    if (!res.ok) return fail(res);
    remote.value = (await res.json()).remote;
    rf.value.password = '';
    rf.value.key = '';
    rf.value.clear_secrets = false;
    remoteMsg.value = null;
    toast('success', 'Other-server settings saved.');
    if (remote.value.enabled) loadRemote(); else remoteItems.value = null;
    return { ok: true };
});
async function testRemote() {
    if (working.value) return;
    working.value = 'remote-test';
    remoteMsg.value = null;
    try {
        const res = await post('remote/test', {});
        const b = await res.json().catch(() => ({}));
        remoteMsg.value = { ok: res.ok, text: res.ok ? `${b.message} (${b.ms} ms)` : (b.message ?? `Test failed (${res.status}).`) };
        if (res.ok) loadRemote();
    } finally { working.value = ''; }
}
const pushRemote = (b) => guarded(`push:${b.file}`, { title: 'Copy to the other server?', message: `${b.file} (${size(b.size)}) is uploaded to the other server.`, confirmText: 'Copy' }, async (pin) => {
    const res = await post('remote/push', { file: b.file }, pin);
    if (!res.ok) return fail(res);
    backups.value = (await res.json()).backups ?? backups.value;
    toast('success', 'Copied to the other server.');
    loadRemote();
    return { ok: true };
});
const pullAndRestore = (it) => guarded(`pull:${it.file}`, { title: 'Fetch from the other server?', message: `${it.file} (${size(it.size)}) is downloaded to this server first; then you confirm the restore.`, confirmText: 'Fetch' }, async (pin) => {
    const res = await post('remote/pull', { file: it.file }, pin);
    if (!res.ok) return fail(res);
    backups.value = (await res.json()).backups ?? backups.value;
    await load();
    await openRestore(it.file);
    return { ok: true };
});
const deleteRemote = (it) => guarded(`rrm:${it.file}`, { title: 'Delete on the other server?', message: `${it.file} is removed from the other server (a copy on this server stays).`, confirmText: 'Delete', tone: 'danger' }, async (pin) => {
    const res = await post('remote/delete', { file: it.file }, pin);
    if (!res.ok) return fail(res);
    toast('success', 'Deleted on the other server.');
    loadRemote();
    return { ok: true };
});

// ---- Collapsible blocks (remembered in this browser) ----
const OPEN_KEY = 'bk_open_v2'; // v2: every block starts collapsed
const readOpen = () => { try { return JSON.parse(localStorage.getItem(OPEN_KEY) ?? 'null') ?? null; } catch { return null; } };
const open = ref({ now: false, plan: false, remote: false, stored: false, ...(readOpen() ?? {}) });
watch(open, (v) => { try { localStorage.setItem(OPEN_KEY, JSON.stringify(v)); } catch { /* storage blocked */ } }, { deep: true });
const toggleOpen = (k) => { open.value[k] = !open.value[k]; };
const allOpen = computed(() => Object.values(open.value).every(Boolean));
const setAll = (on) => { for (const k of Object.keys(open.value)) open.value[k] = on; };

// "Restore" shortcut: open the list of stored backups (where every row has its own Restore button).
const storedEl = ref(null);
const hint = ref('');
async function openStored() {
    open.value.stored = true;
    hint.value = backups.value.length ? '' : 'No backups to restore yet. Make one with "Back up to server" first.';
    await nextTick();
    storedEl.value?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    if (!hint.value) { flash.value = true; setTimeout(() => (flash.value = false), 2200); }
}
const flash = ref(false);

// ---- Restore ----
const reloadPage = () => window.location.reload();
const rs = ref(null); // { file, info, ack, typed, state: confirm|running|done|failed, progress, result, error }
let rsTimer = null;
async function openRestore(file) {
    if (working.value) return;
    error.value = '';
    const res = await post('restore/inspect', { file });
    if (!res.ok) { error.value = (await fail(res)).message; return; }
    rs.value = { file, info: (await res.json()).info, ack: false, typed: '', state: 'confirm', progress: null, result: null, error: '' };
}
function closeRestore() {
    if (rs.value?.state === 'running') return;
    clearInterval(rsTimer);
    rs.value = null;
    load();
}
const rsPct = computed(() => { const p = rs.value?.progress; return p?.total ? Math.min(100, Math.round((p.done / p.total) * 100)) : 0; });
const rsReady = computed(() => !!rs.value && rs.value.ack && rs.value.typed.trim() === rs.value.info.target_database);
function startRestore() {
    const r = rs.value;
    if (!r || !rsReady.value) return;
    withMasterPin({ title: 'Restore this backup?', message: `"${r.info.target_database}" will be replaced with ${r.file}. The app is paused for everyone except super admins (running syncs are waited for, at most 2 minutes), then a pre-restore backup is made first.`, confirmText: 'Restore now', tone: 'danger' }, async (pin) => {
        r.state = 'running';
        r.error = '';
        r.progress = null;
        rsTimer = setInterval(async () => { const s = await api(`${BASE}/restore/status`); if (s.ok && r.state === 'running') r.progress = s.body.progress; }, 1200);
        let res = null;
        try { res = await post('restore', { file: r.file, confirm: r.typed.trim() }, pin); } catch { res = null; }
        clearInterval(rsTimer);
        if (!res) { r.state = 'failed'; r.error = 'The connection dropped while restoring. Check the Activity Log / laravel.log, then look at the pre-restore backup in the list.'; return null; }
        const body = await res.json().catch(() => ({}));
        if (!res.ok && (body.errors?.master_password || res.status === 429)) { r.state = 'confirm'; return body.errors?.master_password?.[0] ?? body.message; }
        r.result = body;
        r.state = res.ok ? 'done' : 'failed';
        r.error = res.ok ? '' : (body.message ?? `Restore failed (${res.status}).`);
        return null;
    });
}
</script>

<template>
    <div class="tp">
        <p class="tp-intro">Back up the whole database (structure + every row) as an .sql file, keep scheduled copies and clean old ones automatically.</p>
        <div v-if="error" class="alert alert-danger small mb-3">{{ error }}</div>
        <div v-if="hint" class="alert alert-warning small py-2 mb-3">{{ hint }}</div>

        <div class="bk-allbar">
            <span class="bk-restore-hint"><i class="bi bi-info-circle me-1"></i>To restore: open <b>Stored backups</b> and press <b>Restore</b> on a backup.</span>
            <button type="button" class="btn btn-sm btn-success bk-restore-go" @click="openStored"><i class="bi bi-arrow-counterclockwise me-1"></i>Restore a backup</button></div>
        <div class="bk-allbar"><button type="button" class="btn btn-sm btn-link p-0" @click="setAll(!allOpen)"><i class="bi me-1" :class="allOpen ? 'bi-chevron-bar-contract' : 'bi-chevron-bar-expand'"></i>{{ allOpen ? 'Collapse all' : 'Expand all' }}</button></div>

        <!-- Backup now -->
        <div class="bk-card" :class="{ shut: !open.now }">
            <div class="bk-h" role="button" tabindex="0" :aria-expanded="open.now" @click="toggleOpen('now')" @keydown.enter.prevent="toggleOpen('now')" @keydown.space.prevent="toggleOpen('now')"><i class="bi bi-cloud-arrow-up"></i>Backup now
                <span v-if="!open.now" class="bk-sub">{{ scopes.find((s) => s.v === scope)?.label }}</span><i class="bi bi-chevron-down bk-chev ms-auto"></i></div>
            <div class="bk-chips">
                <button v-for="s in scopes" :key="s.v" type="button" class="bk-chip" :class="{ on: scope === s.v }" @click="scope = s.v"><b>{{ s.label }}</b><span>{{ s.hint }}</span></button>
            </div>
            <div class="op-btns mt-3">
                <button type="button" class="btn btn-primary" :disabled="!!working || running || !disk.writable" @click="backupNow"><i class="bi bi-hdd-stack me-1"></i>{{ working === 'run' || running ? 'Backing up…' : 'Back up to server' }}</button>
                <div class="bk-dl" title="Streams one database to your browser as an .sql file; nothing is kept on the server">
                    <span class="bk-dl-ic"><i class="bi bi-file-earmark-arrow-down"></i></span>
                    <div class="bk-dl-txt"><b>Download export</b><span>.sql file, not stored on server</span></div>
                    <select v-if="companies.length" v-model="exportCompany" class="form-select form-select-sm bk-sel" aria-label="Database to export">
                        <option value="">Central database</option>
                        <option v-for="c in companies" :key="c.id" :value="c.id">{{ c.name }} ({{ c.db }})</option>
                    </select>
                    <button type="button" class="btn btn-sm btn-primary bk-dl-btn" :disabled="!!working" @click="downloadExport"><i class="bi bi-download me-1"></i>{{ working === 'export' ? 'Preparing…' : 'Download' }}</button>
                </div>
            </div>
            <div v-if="!disk.writable" class="small text-danger mt-2"><i class="bi bi-exclamation-triangle me-1"></i>The backup folder is not writable ({{ disk.path }}). Use "Download full export" or fix the folder permissions.</div>
        </div>

        <!-- Backup plan -->
        <div class="bk-card" :class="{ shut: !open.plan }">
            <div class="bk-h" role="button" tabindex="0" :aria-expanded="open.plan" @click="toggleOpen('plan')" @keydown.enter.prevent="toggleOpen('plan')" @keydown.space.prevent="toggleOpen('plan')"><i class="bi bi-calendar-check"></i>Backup plan
                <span v-if="!open.plan" class="bk-sub">{{ cron ? (cron.enabled ? 'Scheduled' : 'Schedule off') : '' }} · keep latest {{ settings.keep_count || '∞' }} · delete after {{ settings.keep_days ? settings.keep_days + ' days' : 'never' }}</span><i class="bi bi-chevron-down bk-chev ms-auto"></i></div>
            <div class="bk-plan">
                <div>
                    <div class="small fw-semibold">Schedule</div>
                    <div v-if="cron" class="small text-muted">
                        <span class="bk-pill" :class="cron.enabled ? 'ok' : 'off'">{{ cron.enabled ? 'Enabled' : 'Off' }}</span>
                        {{ cron.schedule }}<span v-if="cron.last"> · last run {{ cron.last.at ? when(cron.last.at) : '—' }} ({{ cron.last.ok ? 'ok' : 'failed' }})</span>
                    </div>
                    <div v-else class="small text-muted">Cron job not found.</div>
                    <SmartLink href="/settings/cron" class="small">Change it in Settings → Cron Jobs ("Database backup")</SmartLink>
                </div>
                <div>
                    <div class="bk-group">
                        <div class="bk-gt"><i class="bi bi-trash3"></i>Automatic cleanup <span class="text-muted fw-normal">· deletes old backups after every backup</span></div>
                        <div class="bk-fields">
                            <label>Keep only the latest<input v-model.number="settings.keep_count" type="number" min="0" max="365" class="form-control form-control-sm"><small>backups (0 = keep all)</small></label>
                            <label>Delete older than<input v-model.number="settings.keep_days" type="number" min="0" max="3650" class="form-control form-control-sm"><small>days (0 = never)</small></label>
                        </div>
                        <div class="bk-sum"><i class="bi bi-info-circle me-1"></i>{{ cleanupSummary }}</div>
                    </div>
                    <div class="bk-group">
                        <div class="bk-gt"><i class="bi bi-sliders"></i>Backup options</div>
                        <div class="bk-fields">
                            <label class="chk"><input v-model="settings.include_tenants" type="checkbox"> Include company databases</label>
                            <label class="chk"><input v-model="settings.gzip" type="checkbox" :disabled="!zlib"> Compress (.gz)<small v-if="!zlib"> (zlib missing)</small></label>
                            <label class="wide">Rows left out (structure kept)<input v-model="settings.skip_data" type="text" class="form-control form-control-sm" placeholder="sessions, cache, cache_locks"></label>
                        </div>
                    </div>
                </div>
            </div>
            <div class="mt-2"><button type="button" class="btn btn-sm btn-outline-primary" :disabled="!!working" @click="saveSettings"><i class="bi bi-check2 me-1"></i>Save plan</button>
                <span class="small text-muted ms-2">Saved rules apply from the next backup.</span></div>
        </div>

        <!-- Other server (SFTP / FTP) -->
        <div class="bk-card" :class="{ shut: !open.remote }">
            <div class="bk-h" role="button" tabindex="0" :aria-expanded="open.remote" @click="toggleOpen('remote')" @keydown.enter.prevent="toggleOpen('remote')" @keydown.space.prevent="toggleOpen('remote')"><i class="bi bi-cloud-arrow-up"></i>Other server (external copy)
                <span class="bk-pill ms-1" :class="remote.enabled ? 'ext' : 'off'">{{ remote.enabled ? 'On' : 'Off' }}</span>
                <span class="bk-sub">{{ open.remote ? 'Every backup is also uploaded to another server, so it survives this one.' : (remote.enabled ? `${(rf.driver || '').toUpperCase()} · keep ${rf.keep_count || '∞'}` : 'Not set up') }}</span><i class="bi bi-chevron-down bk-chev ms-auto"></i>
            </div>
            <div class="os-switch">
                <label class="os-toggle"><input v-model="rf.enabled" type="checkbox" class="form-check-input"><span><b>Copy every backup to the other server</b><small>Runs after each backup, scheduled or manual. If the server is down the backup still succeeds and the copy is retried.</small></span></label>
            </div>

            <div class="os-sec">
                <div class="os-t"><i class="bi bi-hdd-network"></i>Connection</div>
                <div class="os-proto">
                    <button type="button" :class="{ on: rf.driver === 'sftp' }" @click="rf.driver = 'sftp'; onDefaultPort()"><b>SFTP</b><span>SSH, recommended</span></button>
                    <button type="button" :class="{ on: rf.driver === 'ftp' }" @click="rf.driver = 'ftp'; onDefaultPort()"><b>FTP</b><span>cPanel / shared hosting</span></button>
                </div>
                <div class="os-grid">
                    <label class="os-host">Host<input v-model="rf.host" type="text" class="form-control" placeholder="backup.example.com" autocomplete="off"></label>
                    <label class="os-port">Port<input v-model.number="rf.port" type="number" min="1" max="65535" class="form-control"></label>
                    <label>Username<input v-model="rf.username" type="text" class="form-control" autocomplete="off"></label>
                    <label>Password<input v-model="rf.password" type="password" class="form-control" autocomplete="new-password" :placeholder="remote.password_set ? '•••••• saved (leave empty to keep)' : ''"></label>
                    <label v-if="rf.driver === 'sftp'" class="os-full">Private key <em>(optional, instead of a password)</em><textarea v-model="rf.key" rows="3" class="form-control" spellcheck="false" :placeholder="remote.key_set ? '•••••• key saved (paste a new one to replace)' : '-----BEGIN OPENSSH PRIVATE KEY-----'"></textarea></label>
                    <div v-else class="os-full os-checks">
                        <label><input v-model="rf.ssl" type="checkbox" class="form-check-input"> Use SSL (FTPS)</label>
                        <label><input v-model="rf.passive" type="checkbox" class="form-check-input"> Passive mode</label>
                    </div>
                </div>
            </div>

            <div class="os-sec">
                <div class="os-t"><i class="bi bi-folder2"></i>Folder &amp; retention</div>
                <div class="os-grid">
                    <label class="os-full">Folder on the other server<input v-model="rf.root" type="text" class="form-control" placeholder="/backups"></label>
                    <label>Keep only the latest<input v-model.number="rf.keep_count" type="number" min="0" max="365" class="form-control"><small>backups there (0 = keep all)</small></label>
                    <label>Delete older than<input v-model.number="rf.keep_days" type="number" min="0" max="3650" class="form-control"><small>days (0 = never)</small></label>
                </div>
            </div>

            <div class="os-bar">
                <div class="os-bar-l">
                    <label v-if="remote.password_set || remote.key_set" class="os-clear"><input v-model="rf.clear_secrets" type="checkbox" class="form-check-input"> Remove the saved login</label>
                    <span v-if="remoteMsg" class="os-msg" :class="remoteMsg.ok ? 'ok' : 'bad'"><i class="bi me-1" :class="remoteMsg.ok ? 'bi-check-circle-fill' : 'bi-x-circle-fill'"></i>{{ remoteMsg.text }}</span>
                    <span v-else class="small text-muted"><i class="bi bi-lock me-1"></i>The login is stored encrypted and never shown again. Save first, then test.</span>
                </div>
                <div class="os-bar-r">
                    <button type="button" class="btn btn-outline-secondary" :disabled="!!working || !remote.host" title="Tries the saved login (save your changes first)" @click="testRemote"><i class="bi bi-plug me-1"></i>{{ working === 'remote-test' ? 'Testing…' : 'Test connection' }}</button>
                    <button type="button" class="btn btn-primary os-save" :disabled="!!working" @click="saveRemote"><i class="bi bi-check2-circle me-1"></i>{{ working === 'remote-save' ? 'Saving…' : 'Save settings' }}</button>
                </div>
            </div>

            <div v-if="remote.enabled" class="mt-3">
                <div class="small fw-semibold mb-2">On the other server <button type="button" class="btn btn-sm btn-link p-0 ms-2" @click="loadRemote"><i class="bi bi-arrow-clockwise me-1"></i>Refresh</button></div>
                <div v-if="remoteItems === null" class="small text-muted">Not loaded (see the message above).</div>
                <div v-else-if="!remoteItems.length" class="small text-muted">Nothing there yet.</div>
                <div v-else class="bk-list">
                    <div v-for="it in remoteItems" :key="it.file" class="bk-row">
                        <div class="bk-ico x"><i class="bi bi-cloud"></i></div>
                        <div class="bk-main">
                            <div class="bk-file">{{ it.file }}</div>
                            <div class="bk-meta"><span><i class="bi bi-clock"></i>{{ when(it.created_at) }}</span><span><i class="bi bi-hdd"></i>{{ size(it.size) }}</span><span v-if="it.local"><i class="bi bi-check2"></i>also on this server</span></div>
                        </div>
                        <div class="bk-act">
                            <button type="button" class="btn btn-sm btn-success" :disabled="!!working" @click="it.local ? openRestore(it.file) : pullAndRestore(it)"><i class="bi bi-arrow-counterclockwise me-1"></i>{{ it.local ? 'Restore' : 'Fetch & restore' }}</button>
                            <button type="button" class="btn btn-sm btn-outline-danger" :disabled="!!working" title="Delete on the other server" @click="deleteRemote(it)"><i class="bi bi-trash"></i></button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Stored backups -->
        <div ref="storedEl" class="bk-card" :class="{ shut: !open.stored, flash }">
            <div class="bk-h" role="button" tabindex="0" :aria-expanded="open.stored" @click="toggleOpen('stored')" @keydown.enter.prevent="toggleOpen('stored')" @keydown.space.prevent="toggleOpen('stored')"><i class="bi bi-archive"></i>Stored backups
                <span class="bk-sub">{{ disk.count }} file(s) · {{ size(disk.used) }}<template v-if="disk.free !== null"> · {{ size(disk.free) }} free</template></span>
                <button v-if="open.stored" type="button" class="btn btn-sm btn-link ms-auto p-0" @click.stop="load"><i class="bi bi-arrow-clockwise me-1"></i>Refresh</button>
                <i class="bi bi-chevron-down bk-chev" :class="{ 'ms-auto': !open.stored, 'ms-3': open.stored }"></i>
            </div>
            <div class="bk-loc" title="Where the backup files are kept on the server">
                <i class="bi bi-folder2-open"></i>
                <span class="bk-loc-label">Saved on server</span>
                <code>{{ disk.full_path || disk.path }}</code>
                <button type="button" class="bk-copy" title="Copy path" @click="copyPath"><i class="bi" :class="copied ? 'bi-check2' : 'bi-clipboard'"></i></button>
            </div>
            <div v-if="backups.length" class="bk-filter">
                <div class="bk-f-search"><i class="bi bi-search"></i><input v-model="q" type="search" class="form-control form-control-sm" placeholder="Search name, file, date, user…" /></div>
                <label>From<input v-model="from" type="date" class="form-control form-control-sm" :max="to || undefined" /></label>
                <label>To<input v-model="to" type="date" class="form-control form-control-sm" :min="from || undefined" /></label>
                <label>Show<select v-model="kind" class="form-select form-select-sm"><option value="">All</option><option value="central">Central database</option><option value="tenant">Company databases</option><option value="scheduler">Scheduled</option><option value="manual">Manual</option></select></label>
                <button v-if="filtering" type="button" class="btn btn-sm btn-outline-secondary" @click="clearFilters"><i class="bi bi-x-lg me-1"></i>Clear</button>
                <button type="button" class="btn btn-sm btn-outline-danger ms-auto" :disabled="!!working" :title="`Delete backups older than ${settings.keep_days || '∞'} day(s) (saved plan)`" @click="pruneNow"><i class="bi bi-trash3 me-1"></i>Delete old<span v-if="expired" class="bk-badge">{{ expired }}</span></button>
            </div>
            <div v-if="backups.length && settings.keep_days" class="bk-note"><i class="bi bi-clock-history me-1"></i>Backups older than <b>{{ settings.keep_days }} day(s)</b> are deleted automatically after each scheduled backup.</div>
            <div v-if="!backups.length" class="op-empty"><i class="bi bi-archive"></i>No backups yet.</div>
            <div v-else-if="!filtered.length" class="op-empty"><i class="bi bi-search"></i>No backup matches your search.</div>
            <div v-else class="bk-selbar" :class="{ on: selected.length }">
                <label class="bk-selall"><input type="checkbox" class="form-check-input" :checked="pageAllOn" :indeterminate.prop="pageSome" @change="togglePage" /> Select this page</label>
                <template v-if="selected.length">
                    <span class="bk-selcount">{{ selected.length }} selected</span>
                    <button v-if="selected.length < filtered.length" type="button" class="btn btn-sm btn-link p-0" @click="selectFiltered">Select all {{ filtered.length }}</button>
                    <button type="button" class="btn btn-sm btn-link p-0 text-muted" @click="selected = []">Clear selection</button>
                    <button type="button" class="btn btn-sm btn-danger ms-auto" :disabled="!!working" @click="removeSelected"><i class="bi bi-trash3 me-1"></i>{{ working === 'rm-many' ? 'Deleting…' : `Delete selected (${selected.length})` }}</button>
                </template>
                <span v-else class="small text-muted">Tick backups to delete several at once.</span>
            </div>
            <div v-if="filtered.length" class="bk-list">
                <div v-for="b in shown" :key="b.file" class="bk-row" :class="{ sel: isSel(b) }">
                    <input type="checkbox" class="form-check-input bk-chk" :checked="isSel(b)" :aria-label="'Select ' + b.file" @change="toggle(b)" />
                    <div class="bk-ico" :class="b.dir === 'central' ? 'c' : 't'"><i class="bi" :class="b.dir === 'central' ? 'bi-database' : 'bi-building'"></i></div>
                    <div class="bk-main">
                        <div class="bk-title">{{ b.label }}<span class="bk-pill" :class="b.trigger === 'scheduler' ? 'ok' : 'off'">{{ b.trigger === 'scheduler' ? 'scheduled' : b.trigger === 'pre-restore' ? 'pre-restore' : 'manual' }}</span><span v-if="b.remote?.ok" class="bk-pill ext" title="A copy is on the other server"><i class="bi bi-cloud-check me-1"></i>external</span><span v-else-if="b.remote" class="bk-pill warn" :title="b.remote.error || 'Not copied yet'"><i class="bi bi-cloud-slash me-1"></i>not copied</span><span v-if="b.by" class="bk-by">by {{ b.by }}</span></div>
                        <div class="bk-file">{{ b.dir }}/{{ b.file.split('/').pop() }}</div>
                        <div class="bk-meta">
                            <span><i class="bi bi-clock"></i>{{ when(b.created_at) }}</span>
                            <span><i class="bi bi-hdd"></i>{{ size(b.size) }}</span>
                            <span v-if="b.rows != null"><i class="bi bi-list-ol"></i>{{ b.rows.toLocaleString() }} rows</span>
                            <span v-if="b.tables != null"><i class="bi bi-table"></i>{{ b.tables }} tables</span>
                            <span v-if="b.sha256" :title="'SHA-256 ' + b.sha256"><i class="bi bi-patch-check"></i>{{ b.sha256.slice(0, 10) }}</span>
                        </div>
                    </div>
                    <div class="bk-act">
                        <button type="button" class="btn btn-sm btn-success" :disabled="!!working || running" title="Restore this backup into its database" @click="openRestore(b.file)"><i class="bi bi-arrow-counterclockwise me-1"></i>Restore</button>
                        <button v-if="remote.enabled && !b.remote?.ok" type="button" class="btn btn-sm btn-outline-secondary" :disabled="!!working" title="Copy to the other server" @click="pushRemote(b)"><i class="bi bi-cloud-upload"></i></button>
                        <button type="button" class="btn btn-sm btn-outline-primary" :disabled="!!working" @click="download(b)"><i class="bi bi-download me-1"></i>Download</button>
                        <button type="button" class="btn btn-sm btn-outline-danger" :disabled="!!working" title="Delete" @click="remove(b)"><i class="bi bi-trash"></i></button>
                    </div>
                </div>
            </div>
            <div v-if="filtered.length > PER_PAGE" class="bk-pager">
                <span class="small text-muted">{{ (page - 1) * PER_PAGE + 1 }}–{{ Math.min(page * PER_PAGE, filtered.length) }} of {{ filtered.length }}<template v-if="filtering"> (filtered from {{ backups.length }})</template></span>
                <div class="btn-group btn-group-sm">
                    <button type="button" class="btn btn-outline-secondary" :disabled="page <= 1" @click="page = 1"><i class="bi bi-chevron-double-left"></i></button>
                    <button type="button" class="btn btn-outline-secondary" :disabled="page <= 1" @click="page--"><i class="bi bi-chevron-left"></i></button>
                    <span class="btn btn-outline-secondary disabled">Page {{ page }} / {{ pages }}</span>
                    <button type="button" class="btn btn-outline-secondary" :disabled="page >= pages" @click="page++"><i class="bi bi-chevron-right"></i></button>
                    <button type="button" class="btn btn-outline-secondary" :disabled="page >= pages" @click="page = pages"><i class="bi bi-chevron-double-right"></i></button>
                </div>
            </div>
            <div class="small text-muted mt-3"><i class="bi bi-shield-lock me-1"></i>Not web-accessible. Files contain password hashes and encrypted values; encrypted values need the same APP_KEY. Restore works from here; you can also use phpMyAdmin → Import or <code>mysql -u USER -p DB &lt; file.sql</code>. Downloads and restores need your master password and are logged.</div>
        </div>

        <!-- Restore dialog -->
        <div v-if="rs" class="rs-back" @click.self="closeRestore">
            <div class="rs-box" role="dialog" aria-modal="true" aria-label="Restore backup">
                <div class="rs-head"><i class="bi bi-arrow-counterclockwise"></i><b>Restore backup</b>
                    <button v-if="rs.state !== 'running'" type="button" class="btn-close ms-auto" aria-label="Close" @click="closeRestore"></button></div>

                <template v-if="rs.state === 'confirm'">
                    <div class="rs-grid">
                        <div><span>Backup file</span><b class="text-break">{{ rs.info.dir }}/{{ rs.file.split('/').pop() }}</b></div>
                        <div><span>Created</span><b>{{ rs.info.created_at ? when(rs.info.created_at) : '—' }}</b></div>
                        <div><span>Size / contents</span><b>{{ size(rs.info.size) }}<template v-if="rs.info.tables != null"> · {{ rs.info.tables }} tables</template><template v-if="rs.info.rows != null"> · {{ rs.info.rows.toLocaleString() }} rows</template></b></div>
                        <div><span>Replaces database</span><b>{{ rs.info.target_database }}</b></div>
                    </div>
                    <div v-if="!rs.info.same_database" class="alert alert-warning small py-2 mt-2 mb-0"><i class="bi bi-exclamation-triangle me-1"></i>This backup was made from database <b>{{ rs.info.backup_database }}</b>, but it will be restored into <b>{{ rs.info.target_database }}</b>.</div>
                    <div v-if="!rs.info.checksum_verified" class="alert alert-secondary small py-2 mt-2 mb-0">No checksum is stored for this file, so it could not be verified.</div>
                    <ul class="rs-list">
                        <li>Every table in this backup replaces the current one: <b>data added after the backup is lost</b>.</li>
                        <li>A <b>pre-restore backup</b> of the current data is made first and stays in the list, so you can go back.</li>
                        <li>Not touched: {{ rs.info.skipped_tables.join(', ') }}. Rows of tables left out of the backup are kept.</li>
                        <li>Afterwards Migrations and Database tools lock again.</li>
                    </ul>
                    <label class="rs-ack"><input v-model="rs.ack" type="checkbox" class="form-check-input"> I understand that the current data will be replaced.</label>
                    <label class="rs-type">Type the database name <code>{{ rs.info.target_database }}</code> to confirm<input v-model="rs.typed" type="text" class="form-control form-control-sm" autocomplete="off" spellcheck="false" :placeholder="rs.info.target_database"></label>
                    <div class="rs-foot"><button type="button" class="btn btn-outline-secondary" @click="closeRestore">Cancel</button><button type="button" class="btn btn-danger" :disabled="!rsReady" @click="startRestore"><i class="bi bi-arrow-counterclockwise me-1"></i>Restore…</button></div>
                </template>

                <template v-else-if="rs.state === 'running'">
                    <div class="rs-run"><div class="spinner-border spinner-border-sm me-2"></div>{{ rs.progress?.state === 'draining' ? `Waiting for a running sync to finish (${(rs.progress.running || []).join(', ')})…` : (rs.progress?.state === 'backup' || !rs.progress ? 'Making the pre-restore backup…' : 'Restoring…') }}</div>
                    <div class="progress mt-2" style="height: 10px"><div class="progress-bar" :class="{ 'progress-bar-striped progress-bar-animated': !rsPct }" :style="{ width: (rsPct || 100) + '%' }"></div></div>
                    <div class="small text-muted mt-1">{{ rs.progress?.total ? `${rs.progress.done.toLocaleString()} / ${rs.progress.total.toLocaleString()} statements` : 'Checking the file…' }}. Keep this window open.</div>
                </template>

                <template v-else-if="rs.state === 'done'">
                    <div class="alert alert-success mb-2"><i class="bi bi-check-circle me-1"></i>Database restored ({{ rs.result.statements?.toLocaleString() }} statements, {{ rs.result.seconds }}s).</div>
                    <div class="small text-muted">The previous data was saved as <code>{{ rs.result.pre_restore }}</code>. Migrations and Database tools are locked again; reload the page to continue.</div>
                    <div class="rs-foot"><button type="button" class="btn btn-outline-secondary" @click="closeRestore">Close</button><button type="button" class="btn btn-primary" @click="reloadPage"><i class="bi bi-arrow-clockwise me-1"></i>Reload page</button></div>
                </template>

                <template v-else>
                    <div class="alert alert-danger mb-2"><i class="bi bi-x-octagon me-1"></i>{{ rs.error }}</div>
                    <div v-if="rs.result?.pre_restore" class="small text-muted">Pre-restore backup: <code>{{ rs.result.pre_restore }}</code> (restore it from the list to go back).</div>
                    <div class="rs-foot"><button type="button" class="btn btn-outline-secondary" @click="closeRestore">Close</button></div>
                </template>
            </div>
        </div>
    </div>
</template>

<style scoped>
.tp-intro { margin: 0 0 14px; font-size: .84rem; color: var(--text-muted); }
.bk-card { border: 1px solid var(--bs-border-color, #e2e8f0); border-radius: 12px; padding: 14px 16px; margin-bottom: 14px; }
.bk-h { display: flex; align-items: center; gap: 8px; font-weight: 600; font-size: .9rem; margin-bottom: 10px; }
.bk-h i { color: var(--bs-primary, #2563eb); }
.bk-h { cursor: pointer; user-select: none; margin-bottom: 10px; }
.bk-h:focus-visible { outline: 2px solid var(--bs-primary, #2563eb); outline-offset: 3px; border-radius: 6px; }
.bk-chev { color: var(--text-muted) !important; transition: transform .2s; }
.bk-card.shut .bk-chev { transform: rotate(-90deg); }
.bk-card.shut > :not(.bk-h) { display: none !important; }
.bk-card.shut .bk-h { margin-bottom: 0; }
.bk-allbar { display: flex; justify-content: flex-end; align-items: center; gap: 12px; margin: -4px 0 8px; font-size: .78rem; }
.bk-restore-hint { color: var(--text-muted); margin-right: auto; }
.bk-card.flash { animation: bk-flash 2.2s ease-out; }
@keyframes bk-flash { 0%, 40% { box-shadow: 0 0 0 3px rgba(22, 163, 74, .45); } 100% { box-shadow: 0 0 0 0 rgba(22, 163, 74, 0); } }
.bk-sub { font-weight: 400; font-size: .76rem; color: var(--text-muted); }
.bk-chips { display: flex; flex-wrap: wrap; gap: 8px; }
.bk-chip { display: flex; flex-direction: column; text-align: left; border: 1px solid var(--bs-border-color, #dee2e6); background: transparent; border-radius: 10px; padding: 7px 14px; font-size: .84rem; color: inherit; }
.bk-chip span { font-size: .72rem; color: var(--text-muted); }
.bk-chip.on { border-color: var(--bs-primary, #2563eb); background: rgba(37, 99, 235, .07); }
.op-btns { display: flex; flex-wrap: wrap; gap: 10px 14px; align-items: center; }
.bk-sel { max-width: 230px; }
.bk-plan { display: grid; grid-template-columns: minmax(200px, 1fr) 2fr; gap: 14px 24px; }
@media (max-width: 800px) { .bk-plan { grid-template-columns: 1fr; } }
.bk-group { border: 1px solid var(--border-color, #e3e6ea); border-radius: 8px; padding: 10px 12px; margin-bottom: 10px; }
.bk-gt { font-size: .8rem; font-weight: 600; margin-bottom: 8px; }
.bk-gt i { margin-right: 6px; }
.bk-sum { font-size: .75rem; color: var(--text-muted); margin-top: 8px; }
.bk-fields { display: flex; flex-wrap: wrap; gap: 10px 16px; align-items: flex-start; }
.bk-fields label { display: flex; flex-direction: column; gap: 2px; font-size: .78rem; width: 140px; }
.bk-fields label small { color: var(--text-muted); font-size: .7rem; }
.bk-fields label.chk { flex-direction: row; align-items: center; gap: 6px; width: auto; padding-top: 18px; }
.bk-fields label.wide { width: 100%; max-width: 440px; }
.bk-pill { display: inline-block; font-size: .7rem; padding: 1px 8px; border-radius: 999px; margin-right: 4px; }
.bk-pill.ok { background: #dcfce7; color: #166534; }
.bk-pill.off { background: var(--bs-tertiary-bg, #f1f5f9); color: var(--text-muted); }
.bk-loc { display: flex; align-items: center; flex-wrap: wrap; gap: 6px 8px; font-size: .78rem; padding: 8px 12px; border-radius: 9px; background: var(--bs-tertiary-bg, #f1f5f9); margin-bottom: 12px; }
.bk-loc i { color: #0891b2; }
.bk-loc-label { color: var(--text-muted); }
.bk-loc code { color: inherit; background: none; padding: 0; word-break: break-all; }
.bk-copy { border: 0; background: transparent; color: var(--text-muted); padding: 0 4px; }
.bk-dl { display: flex; align-items: center; gap: 10px; padding: 6px 8px 6px 10px; border: 1px solid var(--bs-border-color, #dee2e6); border-radius: 12px; background: var(--bs-tertiary-bg, #f8fafc); flex-wrap: wrap; }
.bk-dl-ic { flex: none; width: 32px; height: 32px; border-radius: 9px; display: grid; place-items: center; background: #e0f2fe; color: #0369a1; font-size: 1.05rem; }
.bk-dl-txt { display: flex; flex-direction: column; line-height: 1.2; }
.bk-dl-txt b { font-size: .82rem; }
.bk-dl-txt span { font-size: .7rem; color: var(--text-muted); }
.bk-dl-btn { white-space: nowrap; }
.bk-selbar { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 14px; padding: 7px 12px; margin-bottom: 8px; border: 1px solid var(--bs-border-color, #e2e8f0); border-radius: 10px; background: var(--bs-tertiary-bg, #f8fafc); font-size: .8rem; }
.bk-selbar.on { border-color: #fca5a5; background: #fef2f2; }
.bk-selall { display: flex; align-items: center; gap: 8px; margin: 0; cursor: pointer; font-weight: 600; }
.bk-selcount { font-weight: 600; color: #b91c1c; }
.bk-chk { flex: none; margin: 0; }
.bk-row.sel { border-color: #fca5a5; background: #fef2f2; }
.bk-filter { display: flex; flex-wrap: wrap; gap: 8px 10px; align-items: flex-end; margin-bottom: 10px; }
.bk-filter label { display: flex; flex-direction: column; font-size: .7rem; color: var(--text-muted); gap: 2px; }
.bk-f-search { position: relative; flex: 1 1 220px; max-width: 320px; }
.bk-f-search i { position: absolute; left: 9px; top: 50%; transform: translateY(-50%); font-size: .8rem; color: var(--text-muted); pointer-events: none; }
.bk-f-search input { padding-left: 28px; }
.bk-badge { margin-left: 6px; background: #dc2626; color: #fff; border-radius: 999px; font-size: .68rem; padding: 0 6px; }
.bk-note { font-size: .76rem; color: var(--text-muted); margin-bottom: 10px; }
.bk-pager { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 8px; margin-top: 12px; }
.bk-list { display: flex; flex-direction: column; gap: 8px; }
.bk-row { display: flex; align-items: center; gap: 12px; padding: 10px 12px; border: 1px solid var(--bs-border-color, #e2e8f0); border-radius: 10px; }
.bk-row:hover { background: var(--bs-tertiary-bg, #f8fafc); }
.bk-ico { flex: none; width: 38px; height: 38px; border-radius: 10px; display: grid; place-items: center; font-size: 1.05rem; }
.bk-ico.c { background: #e0f2fe; color: #0369a1; }
.bk-ico.t { background: #ede9fe; color: #6d28d9; }
.bk-main { flex: 1 1 auto; min-width: 0; }
.bk-title { font-weight: 600; font-size: .88rem; display: flex; align-items: center; flex-wrap: wrap; gap: 6px; }
.bk-by { font-weight: 400; font-size: .74rem; color: var(--text-muted); }
.bk-file { font-size: .74rem; color: var(--text-muted); font-family: ui-monospace, monospace; word-break: break-all; }
.bk-meta { display: flex; flex-wrap: wrap; gap: 4px 14px; font-size: .75rem; color: var(--text-muted); margin-top: 3px; }
.bk-meta i { margin-right: 4px; opacity: .7; }
.bk-act { flex: none; display: flex; gap: 6px; }
@media (max-width: 700px) { .bk-row { flex-wrap: wrap; } .bk-act { width: 100%; justify-content: flex-end; } }
.os-switch { margin-bottom: 14px; }
.os-toggle { display: flex; align-items: flex-start; gap: 10px; padding: 10px 14px; border: 1px solid var(--bs-border-color, #dee2e6); border-radius: 10px; background: var(--bs-tertiary-bg, #f8fafc); cursor: pointer; margin: 0; }
.os-toggle input { margin-top: 3px; flex: none; }
.os-toggle b { display: block; font-size: .86rem; }
.os-toggle small { display: block; font-size: .74rem; color: var(--text-muted); }
.os-sec { border-top: 1px solid var(--bs-border-color, #e2e8f0); padding: 14px 0 4px; }
.os-t { display: flex; align-items: center; gap: 7px; font-size: .78rem; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; color: var(--text-muted); margin-bottom: 10px; }
.os-t i { color: var(--bs-primary, #2563eb); }
.os-proto { display: inline-flex; gap: 8px; margin-bottom: 12px; }
.os-proto button { display: flex; flex-direction: column; text-align: left; border: 1px solid var(--bs-border-color, #dee2e6); background: transparent; color: inherit; border-radius: 10px; padding: 6px 16px; font-size: .84rem; }
.os-proto button span { font-size: .7rem; color: var(--text-muted); }
.os-proto button.on { border-color: var(--bs-primary, #2563eb); background: rgba(37, 99, 235, .07); }
.os-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px 14px; margin-bottom: 10px; }
.os-grid label { display: flex; flex-direction: column; gap: 4px; font-size: .78rem; font-weight: 600; margin: 0; min-width: 0; }
.os-grid label em { font-weight: 400; color: var(--text-muted); font-style: normal; }
.os-grid label small { font-weight: 400; font-size: .7rem; color: var(--text-muted); }
.os-grid .form-control { font-weight: 400; width: 100%; }
.os-grid textarea { font-family: ui-monospace, monospace; font-size: .72rem; resize: vertical; }
.os-host { grid-column: span 3; }
.os-port { grid-column: span 1; }
.os-full { grid-column: 1 / -1; }
.os-checks { display: flex; flex-wrap: wrap; gap: 8px 22px; }
.os-checks label { flex-direction: row; align-items: center; gap: 8px; font-weight: 500; }
@media (max-width: 900px) { .os-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } .os-host { grid-column: 1 / -1; } .os-port { grid-column: span 1; } }
@media (max-width: 520px) { .os-grid { grid-template-columns: 1fr; } .os-port { grid-column: auto; } }
.os-bar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px 16px; margin-top: 6px; padding: 12px 14px; border-radius: 10px; background: var(--bs-tertiary-bg, #f1f5f9); }
.os-bar-l { display: flex; flex-direction: column; gap: 4px; min-width: 0; flex: 1 1 260px; font-size: .78rem; }
.os-bar-r { display: flex; gap: 8px; flex: none; }
.os-clear { display: flex; align-items: center; gap: 8px; margin: 0; font-size: .78rem; }
.os-msg { font-size: .8rem; font-weight: 600; }
.os-msg.ok { color: #15803d; }
.os-msg.bad { color: #b91c1c; }
.os-save { min-width: 150px; font-weight: 600; }
.bk-pill.ext { background: #dbeafe; color: #1d4ed8; }
.bk-pill.warn { background: #fef3c7; color: #92400e; }
.bk-ico.x { background: #dbeafe; color: #1d4ed8; }
.bk-fields textarea { font-family: ui-monospace, monospace; font-size: .72rem; }
.rs-back { position: fixed; inset: 0; z-index: 1080; background: rgba(15, 23, 42, .5); display: grid; place-items: center; padding: 16px; }
.rs-box { background: var(--bs-body-bg, #fff); border-radius: 14px; width: min(560px, 100%); max-height: 92vh; overflow: auto; padding: 18px 20px; box-shadow: 0 20px 50px rgba(0, 0, 0, .3); }
.rs-head { display: flex; align-items: center; gap: 8px; font-size: 1rem; margin-bottom: 12px; }
.rs-head i { color: #16a34a; font-size: 1.2rem; }
.rs-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 10px 16px; font-size: .82rem; }
.rs-grid span { display: block; font-size: .7rem; color: var(--text-muted); text-transform: uppercase; letter-spacing: .03em; }
.rs-list { font-size: .8rem; color: var(--text-muted); margin: 12px 0 10px; padding-left: 18px; }
.rs-ack { display: flex; align-items: center; gap: 8px; font-size: .82rem; margin-bottom: 8px; }
.rs-type { display: flex; flex-direction: column; gap: 4px; font-size: .8rem; }
.rs-foot { display: flex; justify-content: flex-end; gap: 8px; margin-top: 14px; }
.rs-run { display: flex; align-items: center; font-weight: 600; font-size: .9rem; }
@media (max-width: 560px) { .rs-grid { grid-template-columns: 1fr; } }
.op-empty { text-align: center; padding: 30px 10px; color: var(--text-muted); font-size: .88rem; border: 1px dashed var(--bs-border-color, #dee2e6); border-radius: 10px; }
.op-empty i { display: block; font-size: 1.8rem; margin-bottom: 6px; opacity: .5; }
</style>
