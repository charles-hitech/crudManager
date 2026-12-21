<script setup>
import SmartLink from '@/Components/SmartLink.vue';
import { ref, computed, reactive } from 'vue';
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import { confirmDialog, withMasterPin, pinHeaders } from '@/composables/useConfirm.js';
import { startTimer } from '@/composables/useTimed.js';
import ResponseTime from '@/Components/ResponseTime.vue';


// Socket live for this company / for the System Monitor: the timers are not used, so their controls are locked (values stay saved as the fallback).
const rtProps = usePage().props.realtime ?? {};
const dashLive = computed(() => !!(rtProps.enabled && rtProps.channel));
const monLive = computed(() => !!rtProps.monitorChannel);

const props = defineProps({ general: Object, generalGlobal: Object, canWrite: Boolean });

// Version and Developer Alerts exist only for super admins (the server does not even send them to others).
const canGlobal = computed(() => !!props.general?.can_edit_global);
const limitErrors = computed(() => Object.keys(form.errors ?? {}).some((k) => k.startsWith('rl_')));
const limitsCustom = computed(() => (props.general?.request_limits ?? []).some((l) => String(form[l.key] ?? '').trim() !== '' && String(form[l.key]) !== String(l.default)));
const sources = computed(() => props.general?.sources ?? {});
// Companies that still run on their own database: they must go back to the shared one before multi-tenancy can be turned off.
const tenantInUse = computed(() => props.general?.tenant_in_use ?? []);
const tenancyCompanies = computed(() => props.general?.tenancy_companies ?? []);
// Which values the Application + Dashboard sections edit: this company's own, or (super admin only) the global default.
const scope = ref('company');

const form = useForm({
    app_name: props.general?.app_name ?? '',
    version_mode: props.general?.version_mode ?? 'manual',
    app_version: props.general?.app_version ?? 'v2.0',
    logo: null,
    remove_logo: false,
    developer_email: props.general?.developer_email ?? '',
    multitenancy_enabled: props.general?.multitenancy_enabled ?? false,
    tenancy_company_ids: (props.general?.tenancy_companies ?? []).filter((c) => c.tenancy_enabled).map((c) => c.id),
    dashboard_auto_refresh: props.general?.dashboard_auto_refresh ?? true,
    dashboard_refresh_seconds: String(props.general?.dashboard_refresh_seconds ?? '10'),
    system_monitor_auto_refresh: props.general?.system_monitor_auto_refresh ?? true,
    system_monitor_refresh_seconds: String(props.general?.system_monitor_refresh_seconds ?? '10'),
    migrations_auto_off_minutes: String(props.general?.migrations_auto_off_minutes ?? '10'),
    db_tools_auto_lock_minutes: String(props.general?.db_tools_auto_lock_minutes ?? '10'),
    voice_agent_enabled: props.general?.voice_agent_enabled ?? true,
    data_protection_enabled: props.general?.data_protection_enabled ?? true,
    allow_inspect: props.general?.allow_inspect ?? true,
    remember_days: String(props.general?.remember_days ?? '30'),
    require_two_factor: !!props.general?.require_two_factor,
    allow_master_pin: props.general?.allow_master_pin ?? true,
    allow_two_factor: props.general?.allow_two_factor ?? true,
    allow_ip_restriction: props.general?.allow_ip_restriction ?? true,
    // Request limits per minute and IP (super admin): blank = built-in default.
    ...Object.fromEntries((props.general?.request_limits ?? []).map((l) => [l.key, String(l.value)])),
});


// The logo currently stored for the chosen scope (the company view shows the effective one, own or inherited).
const shownLogo = computed(() => (scope.value === 'global' ? props.generalGlobal?.logo_url : props.general?.logo_url) ?? null);
function setScope(s) {
    if (s === scope.value || !props.generalGlobal) return;
    scope.value = s;
    const v = s === 'global' ? props.generalGlobal : props.general;
    form.app_name = v.app_name ?? '';
    form.dashboard_auto_refresh = !!v.dashboard_auto_refresh;
    form.dashboard_refresh_seconds = String(v.dashboard_refresh_seconds ?? '10');
    form.logo = null;
    form.remove_logo = false;
    preview.value = null;
}

// In-page confirmation for "Use global default" (replaces the browser's confirm box).
const dlg = reactive({ show: false, groups: [], title: '' });
function askReset(groups, title) { Object.assign(dlg, { show: true, groups, title }); }
function doReset() {
    dlg.show = false;
    withMasterPin({ title: 'Use global default?', message: 'Enter your master password to continue.', confirmText: 'Continue', tone: 'warning' }, (pin) => new Promise((resolve) => {
        router.post('/settings/general/reset', { groups: dlg.groups }, {
            headers: pinHeaders(pin), preserveScroll: true,
            onSuccess: () => resolve(null), onError: (e) => resolve(e.master_password ?? null), onCancel: () => resolve(null),
        });
    }));
}

// ---- Developer alert emails: chips + test ----
const EMAIL_RE = /^[^\s@,;]+@[^\s@,;]+\.[^\s@,;]+$/;
// Active Developer-role users are always alerted (shown as locked "auto" chips); `emails` holds only the extra addresses.
const autoDevs = computed(() => props.general?.developer_users ?? []);
const isAutoDev = (e) => autoDevs.value.some((u) => String(u.email).toLowerCase() === String(e).toLowerCase());
const emails = ref((props.general?.developer_email ?? '').split(/[,;\s]+/).filter((e) => e && !isAutoDev(e)));
const emailDraft = ref('');
const emailError = ref('');
const alertTest = ref({ busy: false, ok: null, ms: null, message: '' });

function syncEmails() { form.developer_email = emails.value.join(', '); }
function addEmails(raw) {
    emailError.value = '';
    for (const e of raw.split(/[,;\s]+/).map((s) => s.trim()).filter(Boolean)) {
        if (!EMAIL_RE.test(e)) { emailError.value = `"${e}" is not a valid email address.`; return false; }
        if (!isAutoDev(e) && !emails.value.some((x) => x.toLowerCase() === e.toLowerCase())) emails.value.push(e);
    }
    emailDraft.value = '';
    syncEmails();
    return true;
}
function onEmailKey(e) {
    if (['Enter', ',', ';', ' '].includes(e.key) && emailDraft.value.trim()) { e.preventDefault(); addEmails(emailDraft.value); }
    else if (e.key === 'Backspace' && !emailDraft.value && emails.value.length) { emails.value.pop(); syncEmails(); }
}
function removeEmail(i) { emails.value.splice(i, 1); syncEmails(); }
function onEmailPaste(e) { e.preventDefault(); addEmails((e.clipboardData || window.clipboardData).getData('text')); }

async function testAlert() {
    if (emailDraft.value.trim() && !addEmails(emailDraft.value)) return;
    alertTest.value = { busy: true, ok: null, ms: null, message: '' };
    const lap = startTimer();
    try {
        const xsrf = decodeURIComponent((document.cookie.match(/(?:^|;\s*)_xt=([^;]+)/) || [])[1] || '');
        const r = await fetch('/settings/alert/test', {
            method: 'POST',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': xsrf },
            body: JSON.stringify({ emails: emails.value.join(', ') }),
        });
        const j = await r.json().catch(() => ({}));
        alertTest.value = { busy: false, ok: !!j.success, ms: lap(), message: j.message || (r.ok ? 'Sent.' : `Request failed (${r.status}).`) };
    } catch (err) {
        alertTest.value = { busy: false, ok: false, ms: lap(), message: 'Network error: ' + err.message };
    }
}

// Cards start collapsed; clicking the header (not a control inside it) opens / closes the card.
const open = reactive({}); // every card starts collapsed
const tog = (k, e) => { if (!e.target.closest('input, label, button, a, select, textarea')) open[k] = !open[k]; };
const logoInput = ref(null);
const tenDetails = ref(false);
const preview = ref(null);
const logoSrc = computed(() => {
    // Removing a company's own logo falls back to the global one (or the built-in one in global scope / no global logo).
    if (form.remove_logo) return scope.value === 'company' ? (props.general?.global_logo_url ?? '/assets/img/synccare-icon-64.png') : '/assets/img/synccare-icon-64.png';
    return preview.value || shownLogo.value || '/assets/img/synccare-icon-64.png';
});

function pick(e) {
    const f = e.target.files?.[0];
    if (!f) return;
    form.logo = f;
    form.remove_logo = false;
    preview.value = URL.createObjectURL(f);
}
function removeLogo() {
    form.logo = null;
    preview.value = null;
    form.remove_logo = true;
}
// Multi-tenancy switch. ON asks which companies it applies to (applies on Save); OFF asks for a plain confirmation.
const tenDlg = reactive({ show: false, ids: [], fromSwitch: null });
const lockedIds = computed(() => tenancyCompanies.value.filter((c) => c.db_ready).map((c) => c.id));
function openTenancyDialog(el = null) {
    tenDlg.ids = [...new Set([...form.tenancy_company_ids, ...lockedIds.value])];
    tenDlg.fromSwitch = el;
    tenDlg.show = true;
}
function toggleAllTenancy(on) { tenDlg.ids = on ? tenancyCompanies.value.map((c) => c.id) : [...lockedIds.value]; }
function confirmTenancyDialog() {
    if (!tenDlg.ids.length) return; // turning it on for no company makes no sense
    form.tenancy_company_ids = [...tenDlg.ids];
    form.multitenancy_enabled = true;
    tenDlg.fromSwitch = null;
    tenDlg.show = false;
}
function cancelTenancyDialog() {
    if (tenDlg.fromSwitch) tenDlg.fromSwitch.checked = false; // was turning it on: put the switch back
    tenDlg.fromSwitch = null;
    tenDlg.show = false;
}
async function toggleTenancy(e) {
    const el = e.target;
    if (el.checked) return openTenancyDialog(el);
    const ok = await confirmDialog({ title: 'Turn multi-tenancy off?', message: 'Every company will use the shared database again and the database options will be hidden on the Companies page. Own databases are left as they are. Click Save to apply.', confirmText: 'Turn off', tone: 'warning' });
    if (ok) form.multitenancy_enabled = false;
    else el.checked = true; // cancelled: put the switch back
}
const LIMIT_ICONS = { rl_login: 'bi-shield-lock', rl_sensitive: 'bi-exclamation-triangle', rl_monitor: 'bi-activity', rl_general: 'bi-lightning' };
const limitChanged = (l) => String(form[l.key] ?? '').trim() !== '' && String(form[l.key]) !== String(l.default);
const limitBad = (l) => { const v = String(form[l.key] ?? '').trim(); return v !== '' && !(Number.isInteger(Number(v)) && Number(v) >= 1 && Number(v) <= 1000); };
function resetAllLimits() { (props.general?.request_limits ?? []).forEach((l) => { form[l.key] = String(l.default); }); }
function submit() {
    // Saving settings needs the master password (checked again on the server).
    withMasterPin({
        title: scope.value === 'global' ? 'Save global default?' : 'Save for this company?',
        message: 'Enter your master password to save these settings.',
        confirmText: 'Save',
        tone: 'primary',
    }, (pin) => new Promise((resolve) => {
        form.transform((data) => ({ ...data, scope: scope.value })).post('/settings/general', {
            forceFormData: true, preserveScroll: true, headers: pinHeaders(pin),
            onSuccess: () => { form.logo = null; preview.value = null; form.remove_logo = false; resolve(null); },
            onError: (e) => resolve(e.master_password ?? null),
            onCancel: () => resolve(null),
        });
    }));
}
</script>

<template>
    <form class="settings-page" novalidate @submit.prevent="submit">
        <div class="settings-narrow">
            <div>
                <!-- Super admin: choose between this company's own settings and the global default. -->
                <div v-if="canGlobal && canWrite && generalGlobal" class="gs-seg" role="group" aria-label="Setting scope">
                    <button type="button" :class="['gs-seg-opt', { active: scope === 'company' }]" @click="setScope('company')">
                        <i class="bi bi-building"></i> This company<span v-if="general?.company_name" class="gs-seg-sub">{{ general.company_name }}</span>
                    </button>
                    <button type="button" :class="['gs-seg-opt', { active: scope === 'global' }]" @click="setScope('global')">
                        <i class="bi bi-globe"></i> Global default<span class="gs-seg-sub">all companies</span>
                    </button>
                </div>
                <div v-if="canWrite" class="gs-note">
                    <template v-if="scope === 'global'">Default for every company that has not set its own.</template>
                    <template v-else>Applies to this company only. Anything left unset uses the global default.</template>
                </div>

                <!-- Application -->
                <div :class="['gs-card', { open: open['app'] || form.errors.app_name || form.errors.logo }]">
                    <div class="gs-head" @click="tog('app', $event)">
                        <span class="gs-icon"><i class="bi bi-window"></i></span>
                        <h5>Application</h5>
                        <span v-if="scope === 'company'" :class="['gs-pill', sources.branding === 'company' ? 'ok' : 'muted']">{{ sources.branding === 'company' ? "This company's own" : sources.branding === 'global' ? 'Global default' : 'Built-in default' }}</span>
                    </div>
                    <div class="row g-3 align-items-start">
                        <div class="col-md-7">
                            <label class="form-label" for="app_name">Application name</label>
                            <input id="app_name" v-model="form.app_name" type="text" class="form-control" :placeholder="scope === 'company' ? (general?.global_name || 'SyncCare') : 'SyncCare'" maxlength="80" :disabled="!canWrite" />
                            <small class="text-muted">Shown in the sidebar, title bar and email sender name.</small>
                            <div v-if="form.errors.app_name" class="text-danger small">{{ form.errors.app_name }}</div>
                        </div>
                        <div class="col-md-5">
                            <label class="form-label">Logo</label>
                            <div class="d-flex align-items-center gap-3">
                                <div class="gs-logo"><img :src="logoSrc" alt="Logo" /></div>
                                <div v-if="canWrite" class="d-flex flex-column align-items-start gap-1">
                                    <input ref="logoInput" type="file" class="d-none" accept="image/png,image/jpeg,image/webp" @change="pick" />
                                    <button type="button" class="btn btn-sm btn-outline-primary" @click="logoInput?.click()"><i class="bi bi-upload me-1"></i>Change logo</button>
                                    <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none" @click="removeLogo">{{ scope === 'company' ? 'Use global logo' : 'Use default logo' }}</button>
                                </div>
                            </div>
                            <small class="text-muted d-block mt-1">PNG, JPG or WebP, up to 2 MB.</small>
                            <div v-if="form.errors.logo" class="text-danger small mt-1">{{ form.errors.logo }}</div>
                        </div>
                    </div>
                    <div v-if="canWrite && scope === 'company' && sources.branding === 'company'" class="mt-3">
                        <button type="button" class="btn btn-link btn-sm p-0 text-danger text-decoration-none" @click="askReset(['branding'], 'Use the global name and logo?')"><i class="bi bi-x-circle me-1"></i>Use global name &amp; logo</button>
                    </div>
                </div>

                <!-- Version (global) -->
                <div v-if="canGlobal" :class="['gs-card', { open: open['version'] || form.errors.app_version }]">
                    <div class="gs-head" @click="tog('version', $event)">
                        <span class="gs-icon"><i class="bi bi-tag"></i></span>
                        <h5>Version</h5>
                        <span class="gs-pill muted">Global, all companies</span>
                    </div>
                    <div class="d-flex flex-wrap align-items-end gap-3">
                        <div class="gs-seg gs-seg-sm" role="group" aria-label="Version mode">
                            <button type="button" :class="['gs-seg-opt', { active: form.version_mode === 'manual' }]" :disabled="!canWrite" @click="form.version_mode = 'manual'">Manual</button>
                            <button type="button" :class="['gs-seg-opt', { active: form.version_mode === 'auto' }]" :disabled="!canWrite" @click="form.version_mode = 'auto'">Automatic (git)</button>
                        </div>
                        <div style="width: 180px;">
                            <label class="form-label small mb-1" for="app_version">{{ form.version_mode === 'auto' ? 'Base version' : 'Version' }}</label>
                            <input id="app_version" v-model="form.app_version" type="text" class="form-control" placeholder="v2.0" maxlength="40" :disabled="!canWrite" />
                        </div>
                    </div>
                    <div v-if="form.errors.app_version" class="text-danger small mt-1">{{ form.errors.app_version }}</div>
                    <small class="text-muted d-block mt-2">
                        Shown in the footer.
                        <template v-if="form.version_mode === 'auto'">Automatic = base + git commit count (e.g. <strong>{{ (form.app_version || 'v2.0').replace(/\.$/, '') }}.57</strong>); current <strong>{{ general?.resolved_version }}</strong>.</template>
                    </small>
                </div>

                <!-- Multi-tenancy (global) -->
                <div v-if="canGlobal && general?.tenancy_visible" :class="['gs-card', { open: open['tenancy'] }]">
                    <div class="gs-head" @click="tog('tenancy', $event)">
                        <span class="gs-icon"><i class="bi bi-database-gear"></i></span>
                        <h5>Multi-tenancy</h5>
                        <span class="gs-pill muted">Global, all companies</span>
                    </div>
                    <div class="gs-row">
                        <div>
                            <label class="fw-semibold" for="multitenancy_enabled">Give each company its own database</label>
                            <div class="small text-muted">
                                <template v-if="form.multitenancy_enabled">Applies to <strong>{{ form.tenancy_company_ids.length }}</strong> of {{ tenancyCompanies.length }} companies. <a href="#" class="text-decoration-none" @click.prevent="canWrite && openTenancyDialog()">Change</a></template>
                                <template v-else>Off: all companies share one database.</template>
                                <a href="#" class="text-decoration-none ms-1" @click.prevent="tenDetails = !tenDetails">{{ tenDetails ? 'Hide details' : 'Details' }}</a>
                            </div>
                        </div>
                        <div class="form-check form-switch m-0">
                            <input id="multitenancy_enabled" :checked="form.multitenancy_enabled" class="form-check-input" type="checkbox" role="switch" @change="toggleTenancy" :disabled="!canWrite || (form.multitenancy_enabled && tenantInUse.length > 0)" />
                        </div>
                    </div>
                    <small v-if="tenDetails" class="text-muted d-block mt-2">Off: every company shares one database (separated by company id) and the database options are hidden on the Companies page. On: you choose the companies it applies to; for those you can create, fill and switch to their own database on the Companies page. Click Save to apply.</small>
                    <div v-if="form.multitenancy_enabled && tenantInUse.length" class="alert alert-warning py-2 mt-2 mb-0 small">
                        <i class="bi bi-exclamation-triangle me-1"></i>Cannot be turned off while these companies use their own database: <strong>{{ tenantInUse.join(', ') }}</strong>. Open Companies &gt; Edit and click <em>Back to shared database</em> for each first.
                    </div>
                </div>

                <!-- Developer alerts (global) -->
                <div v-if="canGlobal" :class="['gs-card', { open: open['alerts'] || emailError || form.errors.developer_email }]">
                    <div class="gs-head" @click="tog('alerts', $event)">
                        <span class="gs-icon"><i class="bi bi-bell"></i></span>
                        <h5>Developer Alerts</h5>
                        <span class="gs-pill muted">Global, all companies</span>
                    </div>
                    <p class="text-muted small mb-2">Emailed when a cron job fails <strong>more than 3 times in a row</strong>. Needs Email Setting enabled and saved.</p>
                    <label class="form-label" for="developer_email_input">Recipients</label>
                    <div :class="['form-control', 'd-flex', 'flex-wrap', 'gap-2', 'align-items-center', { 'is-invalid': emailError || form.errors.developer_email }]" style="min-height: 44px; height: auto" @click="$refs.emailInput?.focus()">
                        <!-- Developer users: added automatically, cannot be removed here (change them under Users). -->
                        <span v-for="u in autoDevs" :key="'dev-' + u.email" class="email-chip" :title="'Developer user ' + u.name + ' — added automatically'">
                            <i class="bi bi-person-badge text-success"></i>
                            <span>{{ u.email }}</span>
                            <span class="badge bg-success-subtle text-success-emphasis fw-normal">auto</span>
                        </span>
                        <span v-for="(e, i) in emails" :key="e" class="email-chip">
                            <i class="bi bi-envelope text-muted"></i>
                            <span>{{ e }}</span>
                            <button v-if="canWrite" type="button" class="email-chip-x" :aria-label="'Remove ' + e" @click.stop="removeEmail(i)"><i class="bi bi-x-lg"></i></button>
                        </span>
                        <input v-if="canWrite" id="developer_email_input" ref="emailInput" v-model="emailDraft" type="text" class="border-0 flex-grow-1 bg-transparent" style="outline: none; min-width: 180px" :placeholder="emails.length || autoDevs.length ? 'Add another…' : 'dev@example.com'" @keydown="onEmailKey" @blur="emailDraft.trim() && addEmails(emailDraft)" @paste="onEmailPaste" />
                    </div>
                    <small class="text-muted d-block mt-1"><strong>auto</strong> = active users with the Developer role. Type an address and press Enter to add more.</small>
                    <div v-if="!autoDevs.length" class="small text-muted mt-1"><i class="bi bi-people me-1"></i>No active developer user with an email yet (add one under Users with role Developer).</div>
                    <div v-if="emailError" class="text-danger small mt-1">{{ emailError }}</div>
                    <div v-if="form.errors.developer_email" class="text-danger small mt-1">{{ form.errors.developer_email }}</div>
                    <div v-if="canWrite" class="mt-3">
                        <button type="button" class="btn btn-outline-primary btn-sm" :disabled="alertTest.busy || (!emails.length && !autoDevs.length)" @click="testAlert">
                            <span v-if="alertTest.busy" class="spinner-border spinner-border-sm me-1"></span><i v-else class="bi bi-send me-1"></i>Send test alert
                        </button>
                    </div>
                    <ResponseTime v-if="alertTest.ok !== null" :ms="alertTest.ms" />
                    <div v-if="alertTest.ok !== null" :class="['alert', 'py-2', 'mt-0', 'mb-0', alertTest.ok ? 'alert-success' : 'alert-danger']"><i :class="['bi', 'me-1', alertTest.ok ? 'bi-check-circle' : 'bi-exclamation-triangle']"></i>{{ alertTest.message }}</div>
                </div>

                <!-- Voice agent on/off (global, super admin) -->
                <div v-if="canGlobal" :class="['gs-card', { open: open['voice'] }]">
                    <div class="gs-head" @click="tog('voice', $event)">
                        <span class="gs-icon"><i class="bi bi-mic"></i></span>
                        <h5>SyncCare Agent</h5>
                        <span :class="['gs-pill', form.voice_agent_enabled ? 'ok' : 'muted']">{{ form.voice_agent_enabled ? 'Enabled' : 'Disabled' }}</span>
                        <span class="gs-pill muted">This company{{ general?.company_name ? ': ' + general.company_name : '' }}</span>
                    </div>
                    <div class="gs-row">
                        <div>
                            <label class="fw-semibold" for="voice_agent_enabled">Show SyncCare Agent</label>
                            <div class="small text-muted">Voice and text assistant in the footer: summaries, analytics, cron and push status. While on, it also watches system and security health and sends an alert when something needs attention.</div>
                        </div>
                        <div class="form-check form-switch m-0">
                            <input id="voice_agent_enabled" v-model="form.voice_agent_enabled" class="form-check-input" type="checkbox" role="switch" :disabled="!canWrite" />
                        </div>
                    </div>
                    <small class="text-muted d-block mt-2">Click Save to apply. Saved for this company (use Companies &rarr; Edit for another).</small>
                </div>

                <!-- Data Protection monitoring on/off (global, super admin) -->
                <div v-if="canGlobal" :class="['gs-card', { open: open['dprot'] }]">
                    <div class="gs-head" @click="tog('dprot', $event)">
                        <span class="gs-icon"><i class="bi bi-shield-lock"></i></span>
                        <h5>Data Protection</h5>
                        <span :class="['gs-pill', form.data_protection_enabled ? 'ok' : 'muted']">{{ form.data_protection_enabled ? 'Monitoring on' : 'Monitoring off' }}</span>
                        <span class="gs-pill muted">All companies</span>
                    </div>
                    <div class="gs-row">
                        <div>
                            <label class="fw-semibold" for="data_protection_enabled">Warn me about unencrypted sensitive data</label>
                            <div class="small text-muted">Warns super admins when sensitive columns (email, phone, bank, card…) are stored as plain text. Turn off to stop the scan and the banner. See the <SmartLink href="/settings/data-protection">Data Protection page</SmartLink>.</div>
                        </div>
                        <div class="form-check form-switch m-0">
                            <input id="data_protection_enabled" v-model="form.data_protection_enabled" class="form-check-input" type="checkbox" role="switch" :disabled="!canWrite" />
                        </div>
                    </div>
                    <small class="text-muted d-block mt-2">Click Save to apply. Applies to the whole server.</small>
                </div>

                <!-- Browser inspect / DevTools on/off (global, super admin) -->
                <div v-if="canGlobal" :class="['gs-card', { open: open['inspect'] }]">
                    <div class="gs-head" @click="tog('inspect', $event)">
                        <span class="gs-icon"><i class="bi bi-bug"></i></span>
                        <h5>Inspect &amp; DevTools</h5>
                        <span :class="['gs-pill', form.allow_inspect ? 'muted' : 'ok']">{{ form.allow_inspect ? 'Inspect allowed' : 'Inspect blocked' }}</span>
                        <span class="gs-pill muted">All companies</span>
                    </div>
                    <div class="gs-row">
                        <div>
                            <label class="fw-semibold" for="allow_inspect">Allow inspect, view source and DevTools</label>
                            <div class="small text-muted">Off: right-click, F12, Ctrl+U and the browser DevTools are blocked for everyone (super admin too), and technology-detect extensions find less about the app. This only deters casual users: the page is still sent to the browser, so a technical user can get around it. Keep it on while you debug.</div>
                        </div>
                        <div class="form-check form-switch m-0">
                            <input id="allow_inspect" v-model="form.allow_inspect" class="form-check-input" type="checkbox" role="switch" :disabled="!canWrite" />
                        </div>
                    </div>
                    <small class="text-muted d-block mt-2">Click Save to apply. Applies to the whole server, including the login page.</small>
                </div>

                <!-- "Keep me signed in on this device": how many days (global, super admin) -->
                <div v-if="canGlobal" :class="['gs-card', { open: open['remember'] }]">
                    <div class="gs-head" @click="tog('remember', $event)">
                        <span class="gs-icon"><i class="bi bi-person-check"></i></span>
                        <h5>Stay signed in</h5>
                        <span class="gs-pill muted">{{ form.remember_days || 30 }} days</span>
                        <span class="gs-pill muted">All companies</span>
                    </div>
                    <div class="gs-row">
                        <div>
                            <label class="fw-semibold" for="remember_days">Days "Keep me signed in on this device" lasts</label>
                            <div class="small text-muted">1 to 365 days (default 30). Shown on the login page. Only affects new sign-ins; devices already remembered keep their old expiry.</div>
                        </div>
                        <input id="remember_days" v-model="form.remember_days" class="form-control" style="max-width:110px" type="number" min="1" max="365" :disabled="!canWrite" />
                    </div>
                    <small class="text-muted d-block mt-2">Click Save to apply. Applies to the whole server, including the login page.</small>
                </div>

                <!-- User security rules (per company): which security options the user form offers -->
                <div v-if="canGlobal && scope === 'company'" :class="['gs-card', { open: open['2fa'] }]">
                    <div class="gs-head" @click="tog('2fa', $event)">
                        <span class="gs-icon"><i class="bi bi-shield-check"></i></span>
                        <h5>User security rules</h5>
                        <span class="gs-pill muted">{{ [form.allow_master_pin, form.allow_two_factor, form.allow_ip_restriction].filter(Boolean).length }} of 3 allowed</span>
                    </div>
                    <div class="gs-row">
                        <div>
                            <label class="fw-semibold" for="allow_master_pin">Allow master password</label>
                            <div class="small text-muted">Users can set a 4 digit master password for risky actions. Off: hidden; saved ones keep working.</div>
                        </div>
                        <div class="form-check form-switch m-0">
                            <input id="allow_master_pin" v-model="form.allow_master_pin" class="form-check-input" type="checkbox" role="switch" :disabled="!canWrite" />
                        </div>
                    </div>
                    <div class="gs-row">
                        <div>
                            <label class="fw-semibold" for="allow_two_factor">Allow two-factor</label>
                            <div class="small text-muted">Users can protect sign-in with an authenticator app. Off: hidden; saved ones keep working.</div>
                        </div>
                        <div class="form-check form-switch m-0">
                            <input id="allow_two_factor" v-model="form.allow_two_factor" class="form-check-input" type="checkbox" role="switch" :disabled="!canWrite" />
                        </div>
                    </div>
                    <div class="gs-row ps-4">
                        <div>
                            <label class="fw-semibold" for="require_two_factor">Require two-factor for all users</label>
                            <div class="small text-muted">Users without two-factor can only open their Profile until it is set up. Exempt a user in Users &gt; edit.</div>
                        </div>
                        <div class="form-check form-switch m-0">
                            <input id="require_two_factor" v-model="form.require_two_factor" class="form-check-input" type="checkbox" role="switch" :disabled="!canWrite || !form.allow_two_factor" />
                        </div>
                    </div>
                    <div class="gs-row">
                        <div>
                            <label class="fw-semibold" for="allow_ip_restriction">Allow sign-in IP restriction</label>
                            <div class="small text-muted">Limit the IPs a user may sign in from. Off: hidden; saved lists still apply.</div>
                        </div>
                        <div class="form-check form-switch m-0">
                            <input id="allow_ip_restriction" v-model="form.allow_ip_restriction" class="form-check-input" type="checkbox" role="switch" :disabled="!canWrite" />
                        </div>
                    </div>
                    <small class="text-muted d-block mt-2">Click Save to apply. Per-company; shown in the user form Security box.</small>
                </div>

                <!-- Auto refresh: dashboard + system monitor -->
                <div :class="['gs-card', { open: open['refresh'] }]">
                    <div class="gs-head" @click="tog('refresh', $event)">
                        <span class="gs-icon"><i class="bi bi-arrow-repeat"></i></span>
                        <h5>Auto Refresh</h5>
                        <span class="gs-pill muted" title="While a company's socket is connected its pages update instantly and this timer pauses. It applies again when the company's socket is off or the connection drops.">Fallback when the socket is off</span>
                        <span v-if="scope === 'company'" :class="['gs-pill', sources.dashboard === 'company' ? 'ok' : 'muted']">{{ sources.dashboard === 'company' ? "This company's own" : sources.dashboard === 'global' ? 'Global default' : 'Built-in default' }}</span>
                    </div>

                    <div class="small text-muted mb-2"><i class="bi bi-info-circle me-1"></i>Timers are a <strong>fallback</strong>: used only when the socket is off for a company (<Link v-if="canGlobal" href="/settings/socket">Settings &rsaquo; Socket</Link><span v-else>Settings &rsaquo; Socket</span>) or drops.</div>
                    <div class="gs-row">
                        <div>
                            <label class="fw-semibold" for="dashboard_auto_refresh">Dashboard</label>
                            <div class="small text-muted">Counts, sync times and activity refresh on their own.</div>
                            <div v-if="dashLive" class="small text-success"><i class="bi bi-broadcast me-1"></i>Live over the socket, timer not used.</div>
                        </div>
                        <div class="d-flex align-items-center gap-2">
                            <select id="dashboard_refresh_seconds" v-model="form.dashboard_refresh_seconds" class="form-select form-select-sm" style="width: 100px" :disabled="!canWrite || dashLive || !form.dashboard_auto_refresh" aria-label="Dashboard refresh interval">
                                <option v-for="n in [5, 10, 15, 30, 60, 120, 300]" :key="n" :value="String(n)">{{ n >= 60 ? n / 60 + ' min' : n + ' sec' }}</option>
                            </select>
                            <div class="form-check form-switch m-0">
                                <input id="dashboard_auto_refresh" v-model="form.dashboard_auto_refresh" class="form-check-input" type="checkbox" role="switch" :disabled="!canWrite || dashLive" />
                            </div>
                        </div>
                    </div>
                    <div v-if="canWrite && scope === 'company' && sources.dashboard === 'company'" class="mt-1">
                        <button type="button" class="btn btn-link btn-sm p-0 text-danger text-decoration-none" @click="askReset(['dashboard'], 'Use the global dashboard refresh?')"><i class="bi bi-x-circle me-1"></i>Use global default</button>
                    </div>

                    <div v-if="canGlobal" class="gs-row gs-row-border">
                        <div>
                            <label class="fw-semibold" for="system_monitor_auto_refresh">System Monitor <span class="gs-pill muted ms-1">Global, super admin</span></label>
                            <div class="small text-muted">CPU, memory, disk, cron and database sizes refresh on their own.</div>
                            <div v-if="monLive" class="small text-success"><i class="bi bi-broadcast me-1"></i>Live over the socket, timer not used.</div>
                        </div>
                        <div class="d-flex align-items-center gap-2">
                            <select id="system_monitor_refresh_seconds" v-model="form.system_monitor_refresh_seconds" class="form-select form-select-sm" style="width: 100px" :disabled="!canWrite || monLive || !form.system_monitor_auto_refresh" aria-label="System monitor refresh interval">
                                <option v-for="n in [1, 2, 3, 4, 5, 10, 15, 30, 60, 120, 300]" :key="n" :value="String(n)">{{ n >= 60 ? n / 60 + ' min' : n + ' sec' }}</option>
                            </select>
                            <div class="form-check form-switch m-0">
                                <input id="system_monitor_auto_refresh" v-model="form.system_monitor_auto_refresh" class="form-check-input" type="checkbox" role="switch" :disabled="!canWrite || monLive" />
                            </div>
                        </div>
                    </div>
                    <div v-if="canGlobal" class="gs-row gs-row-border">
                        <div>
                            <label class="fw-semibold" for="migrations_auto_off_minutes">Migrations auto-lock <span class="gs-pill muted ms-1">Global, super admin</span></label>
                            <div class="small text-muted">Migrations lock again by themselves after this many minutes.</div>
                        </div>
                        <div class="d-flex align-items-center gap-2">
                            <input id="migrations_auto_off_minutes" v-model="form.migrations_auto_off_minutes" type="number" min="1" max="120" class="form-control form-control-sm" style="width: 90px" :disabled="!canWrite" aria-label="Migrations auto-lock minutes" />
                            <span class="small text-muted">min</span>
                        </div>
                    </div>
                    <div v-if="canGlobal" class="gs-row gs-row-border">
                        <div>
                            <label class="fw-semibold" for="db_tools_auto_lock_minutes">Database tools auto-lock <span class="gs-pill muted ms-1">Global, super admin</span></label>
                            <div class="small text-muted">Database tools lock again by themselves after this many minutes.</div>
                        </div>
                        <div class="d-flex align-items-center gap-2">
                            <input id="db_tools_auto_lock_minutes" v-model="form.db_tools_auto_lock_minutes" type="number" min="1" max="120" class="form-control form-control-sm" style="width: 90px" :disabled="!canWrite" aria-label="Database tools auto-lock minutes" />
                            <span class="small text-muted">min</span>
                        </div>
                    </div>
                    <small class="text-muted d-block mt-2">Refresh pauses while the tab is in the background.</small>
                </div>

                <!-- Request limits per IP (global, super admin) -->
                <div v-if="canGlobal && general?.request_limits?.length" :class="['gs-card', { open: open['limits'] || limitErrors }]">
                    <div class="gs-head" @click="tog('limits', $event)">
                        <span class="gs-icon"><i class="bi bi-speedometer2"></i></span>
                        <h5>Request limits</h5>
                        <span :class="['gs-pill', limitsCustom ? 'ok' : 'muted']">{{ limitsCustom ? 'Custom' : 'Defaults' }}</span>
                        <span class="gs-pill muted">Global, all companies</span>
                    </div>
                    <div class="rl-info">
                        <div><i class="bi bi-globe2"></i> Per visitor IP, per minute. Same for all companies.</div>
                        <div><i class="bi bi-people"></i> Users behind one IP share the count.</div>
                        <div><i class="bi bi-window"></i> Applies to the app's pages.</div>
                    </div>
                    <div v-for="l in general.request_limits" :key="l.key" class="rl-row">
                        <span class="rl-ico"><i :class="['bi', LIMIT_ICONS[l.key] || 'bi-speedometer2']"></i></span>
                        <div class="rl-text">
                            <div class="fw-semibold">{{ l.label }} <span :class="['gs-pill', limitChanged(l) ? 'ok' : 'muted']">{{ limitChanged(l) ? 'Custom' : 'Default' }}</span></div>
                            <div class="small text-muted">{{ l.help }}</div>
                            <div v-if="limitBad(l) || form.errors[l.key]" class="text-danger small">{{ form.errors[l.key] || 'Use a number from 1 to 1000.' }}</div>
                        </div>
                        <div class="rl-input">
                            <div class="input-group input-group-sm">
                                <input :id="l.key" v-model="form[l.key]" type="number" min="1" max="1000" :class="['form-control', { 'is-invalid': limitBad(l) || form.errors[l.key] }]" :placeholder="String(l.default)" :disabled="!canWrite" :aria-label="l.label + ' per minute'" />
                                <span class="input-group-text">/ min</span>
                                <button v-if="canWrite && limitChanged(l)" type="button" class="btn btn-outline-secondary" :title="'Back to default (' + l.default + ')'" @click="form[l.key] = String(l.default)"><i class="bi bi-arrow-counterclockwise"></i></button>
                            </div>
                        </div>
                    </div>
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mt-2">
                        <small class="text-muted">Too low can lock people out. Applies in seconds.</small>
                        <button v-if="canWrite && limitsCustom" type="button" class="btn btn-link btn-sm p-0 text-decoration-none" @click="resetAllLimits"><i class="bi bi-arrow-counterclockwise me-1"></i>Reset all to defaults</button>
                    </div>
                </div>
            </div>

            <div class="settings-savebar save-bar">
                <button v-if="canWrite" type="submit" class="btn btn-primary" :disabled="form.processing"><i class="bi bi-check-lg"></i> {{ scope === 'global' ? 'Save global default' : 'Save for this company' }}</button>
                <div v-else class="alert alert-info py-2 mb-0"><i class="bi bi-eye"></i> Read-only access — contact an administrator to make changes.</div>
            </div>
        </div>

        <Teleport to="body">
            <div v-if="tenDlg.show" class="modal d-block" tabindex="-1" style="background: rgba(0, 0, 0, 0.5)">
                <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h5 class="modal-title"><i class="bi bi-database-gear text-primary me-2"></i>Multi-tenancy: choose companies</h5>
                            <button type="button" class="btn-close" aria-label="Close" @click="cancelTenancyDialog"></button>
                        </div>
                        <div class="modal-body">
                            <p class="small text-muted mb-2">Only the ticked companies can get their own database. The others keep using the shared database. Nothing is created or moved yet: that is done per company on the Companies page. Click Save afterwards to apply.</p>
                            <div class="form-check mb-2 border-bottom pb-2">
                                <input id="ten-all" class="form-check-input" type="checkbox" :checked="tenDlg.ids.length === tenancyCompanies.length && tenancyCompanies.length > 0" @change="toggleAllTenancy($event.target.checked)" />
                                <label for="ten-all" class="form-check-label fw-semibold">Select all ({{ tenDlg.ids.length }} / {{ tenancyCompanies.length }})</label>
                            </div>
                            <div v-for="c in tenancyCompanies" :key="c.id" class="form-check">
                                <input :id="'ten-' + c.id" v-model="tenDlg.ids" :value="c.id" class="form-check-input" type="checkbox" :disabled="c.db_ready" />
                                <label :for="'ten-' + c.id" class="form-check-label">{{ c.name }} <span v-if="c.db_ready" class="badge text-bg-success fw-normal">uses its own database</span></label>
                            </div>
                            <div v-if="!tenancyCompanies.length" class="text-muted small">No companies yet.</div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" @click="cancelTenancyDialog">Cancel</button>
                            <button type="button" class="btn btn-primary" :disabled="!tenDlg.ids.length" @click="confirmTenancyDialog">{{ tenDlg.ids.length ? `Turn on for ${tenDlg.ids.length} ${tenDlg.ids.length === 1 ? 'company' : 'companies'}` : 'Select at least one company' }}</button>
                        </div>
                    </div>
                </div>
            </div>
            <div v-if="dlg.show" class="modal d-block" tabindex="-1" style="background: rgba(0, 0, 0, 0.5)">
                <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h5 class="modal-title"><i class="bi bi-question-circle-fill text-primary me-2"></i>{{ dlg.title }}</h5>
                            <button type="button" class="btn-close" aria-label="Close" @click="dlg.show = false"></button>
                        </div>
                        <div class="modal-body">
                            <p class="mb-2">This removes what this company set for itself.</p>
                            <ul class="small mb-0">
                                <li>It will use the global default set by a super admin (or the built-in default if none).</li>
                                <li v-if="dlg.groups.includes('branding')">Its own uploaded logo file is deleted.</li>
                                <li>You can set your own again at any time.</li>
                            </ul>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" @click="dlg.show = false">Cancel</button>
                            <button type="button" class="btn btn-primary" @click="doReset">Use global default</button>
                        </div>
                    </div>
                </div>
            </div>
        </Teleport>
    </form>
</template>

<style scoped>
.email-chip { display: inline-flex; align-items: center; gap: 6px; padding: 3px 6px 3px 10px; font-size: .85rem; color: inherit; background: rgba(128, 128, 128, .1); border: 1px solid rgba(128, 128, 128, .28); border-radius: 8px; }
.email-chip-x { display: inline-flex; align-items: center; justify-content: center; width: 20px; height: 20px; padding: 0; font-size: .6rem; color: #6b7280; background: transparent; border: 0; border-radius: 50%; }
.email-chip-x:hover { color: #dc3545; background: rgba(220, 53, 69, .12); }
</style>
