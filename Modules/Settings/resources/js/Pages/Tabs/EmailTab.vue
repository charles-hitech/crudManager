<script setup>
import { computed, reactive, ref } from 'vue';

// Cards start collapsed; clicking the header (not a control inside it) opens / closes the card.
const open = reactive({});
const tog = (k, e) => { if (!e.target.closest('input, label, button, a, select, textarea')) open[k] = !open[k]; };
import { router, useForm } from '@inertiajs/vue3';
import { withMasterPin, pinHeaders } from '@/composables/useConfirm.js';
import { startTimer } from '@/composables/useTimed.js';
import ResponseTime from '@/Components/ResponseTime.vue';


const props = defineProps({ email: Object, emailGlobal: Object, mailDefaults: Object, canWrite: Boolean, userEmail: String });

const e = props.email ?? {};
const d = props.mailDefaults ?? {};
const canGlobal = !!e.can_edit_global && !!props.emailGlobal;

// Which SMTP group the form edits: this company's own, or (super admin only) the global default for all companies.
const scope = ref('company');
const source = computed(() => e.source ?? 'env'); // company | global | env: what applies to this company right now
const hasPassword = computed(() => (scope.value === 'global' ? !!props.emailGlobal?.has_password : !!e.has_password));
const sourceLabel = computed(() => (source.value === 'company' ? "this company's own email setting" : source.value === 'global' ? 'the global default set by a super admin' : 'the server default (.env)'));

// Nothing saved in the chosen scope yet -> start from the server defaults (.env) so the form is never empty.
const form = useForm({
    mail_enabled: !!e.mail_enabled,
    mail_host: e.mail_host || d.mail_host || '',
    mail_port: e.mail_port || d.mail_port || '587',
    mail_encryption: e.mail_encryption || d.mail_encryption || 'tls',
    mail_username: e.mail_username || d.mail_username || '',
    mail_password: '',
    mail_from_address: e.mail_from_address || d.mail_from_address || '',
    mail_from_name: e.mail_from_name || d.mail_from_name || '',
});

function fillFrom(v) {
    form.mail_enabled = !!v?.mail_enabled;
    form.mail_host = v?.mail_host || d.mail_host || '';
    form.mail_port = v?.mail_port || d.mail_port || '587';
    form.mail_encryption = v?.mail_encryption || d.mail_encryption || 'tls';
    form.mail_username = v?.mail_username || d.mail_username || '';
    form.mail_from_address = v?.mail_from_address || d.mail_from_address || '';
    form.mail_from_name = v?.mail_from_name || d.mail_from_name || '';
    form.mail_password = '';
    form.clearErrors();
}

function setScope(s) {
    if (s === scope.value) return;
    scope.value = s;
    fillFrom(s === 'global' ? props.emailGlobal : (source.value === 'company' ? e : null));
}

function useDefaults() {
    form.mail_enabled = false;
    ['mail_host', 'mail_port', 'mail_encryption', 'mail_username', 'mail_from_address', 'mail_from_name'].forEach((k) => (form[k] = d[k] ?? ''));
    form.mail_password = '';
}

const presets = {
    gmail: { mail_host: 'smtp.gmail.com', mail_port: '587', mail_encryption: 'tls' },
    outlook: { mail_host: 'smtp.office365.com', mail_port: '587', mail_encryption: 'tls' },
    mailtrap: { mail_host: 'sandbox.smtp.mailtrap.io', mail_port: '2525', mail_encryption: 'tls' },
};
const applyPreset = (k) => Object.assign(form, presets[k]);

function submit() {
    withMasterPin({
        title: scope.value === 'global' ? 'Save global default?' : 'Save for this company?',
        message: 'Enter your master password to save the email settings.',
        confirmText: 'Save',
        tone: 'primary',
    }, (pin) => new Promise((resolve) => {
        form.transform((data) => ({ ...data, scope: scope.value })).post('/settings/email', {
            preserveScroll: true, headers: pinHeaders(pin),
            onSuccess: () => { form.mail_password = ''; resolve(null); },
            onError: (e) => resolve(e.master_password ?? null),
            onCancel: () => resolve(null),
        });
    }));
}

// In-page confirmation (replaces the browser's confirm box).
const dlg = reactive({ show: false });
function resetToGlobal() {
    dlg.show = false;
    withMasterPin({ title: 'Use global default?', message: 'Enter your master password to continue.', confirmText: 'Continue', tone: 'warning' }, (pin) => new Promise((resolve) => {
        router.post('/settings/email/reset', {}, {
            headers: pinHeaders(pin), preserveScroll: true,
            onSuccess: () => resolve(null), onError: (e) => resolve(e.master_password ?? null), onCancel: () => resolve(null),
        });
    }));
}

// Live test: sends a real message with the values currently typed (no need to save first).
const to = ref(props.userEmail ?? '');
const testing = ref(false);
const result = reactive({ ok: null, ms: null, text: '' });

async function sendTest() {
    testing.value = true;
    result.ok = null;
    result.ms = null;
    const lap = startTimer();
    try {
        const xsrf = decodeURIComponent((document.cookie.match(/(?:^|;\s*)_xt=([^;]+)/) || [])[1] || '');
        const r = await fetch('/settings/email/test', {
            method: 'POST',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': xsrf },
            body: JSON.stringify({
                to: to.value,
                scope: scope.value,
                mail_host: form.mail_host,
                mail_port: form.mail_port,
                mail_encryption: form.mail_encryption,
                mail_username: form.mail_username,
                mail_password: form.mail_password,
                mail_from_address: form.mail_from_address,
                mail_from_name: form.mail_from_name,
            }),
        });
        const data = await r.json();
        result.ms = lap();
        if (r.status === 422) {
            result.ok = false;
            result.text = Object.values(data.errors ?? {}).flat().join(' ') || data.message;
        } else {
            result.ok = !!data.success;
            result.text = data.message;
        }
    } catch {
        result.ms = lap();
        result.ok = false;
        result.text = 'Request failed — check the console for details.';
    } finally {
        testing.value = false;
    }
}
</script>

<template>
    <form class="settings-page" @submit.prevent="submit">
        <div class="settings-narrow">
            <div>
                <!-- Which mail configuration is live for THIS company right now (based on what is SAVED, not on unsaved edits). -->
                <div v-if="email?.active?.mail_enabled && email?.active?.mail_host" class="gs-status ok">
                    <i class="bi bi-check-circle-fill"></i>
                    <div><strong>Active: Custom SMTP</strong> <span class="text-muted">— {{ sourceLabel }}</span>
                        <div class="small">{{ email.active.mail_host }}:{{ email.active.mail_port }} ({{ String(email.active.mail_encryption).toUpperCase() }}) · from {{ email.active.mail_from_address }}</div></div>
                </div>
                <div v-else-if="email?.global_in_use" class="gs-status ok">
                    <i class="bi bi-check-circle-fill"></i>
                    <div><strong>Active: global default SMTP</strong>
                        <div class="small">No email setting of its own for this company; the super admin's is used. Save your own below to override it.</div></div>
                </div>
                <div v-else :class="['gs-status', (d.mailer || 'log') === 'log' ? 'warn' : 'info']">
                    <i :class="['bi', (d.mailer || 'log') === 'log' ? 'bi-exclamation-triangle-fill' : 'bi-info-circle-fill']"></i>
                    <div><strong>Active: Server default (.env) — {{ d.mailer || 'log' }}</strong>
                        <div class="small">
                            <template v-if="(d.mailer || 'log') === 'log'">Emails are only written to the log, not delivered. Turn on SMTP below and save to send real emails.</template>
                            <template v-else>{{ d.mail_host }}:{{ d.mail_port }} · from {{ d.mail_from_address }}</template>
                        </div></div>
                </div>

                <!-- Super admin: choose between this company's own setting and the global default. -->
                <div v-if="canGlobal && canWrite" class="gs-seg" role="group" aria-label="Email setting scope">
                    <button type="button" :class="['gs-seg-opt', { active: scope === 'company' }]" @click="setScope('company')">
                        <i class="bi bi-building"></i> This company<span v-if="email?.company_name" class="gs-seg-sub">{{ email.company_name }}</span>
                    </button>
                    <button type="button" :class="['gs-seg-opt', { active: scope === 'global' }]" @click="setScope('global')">
                        <i class="bi bi-globe"></i> Global default<span class="gs-seg-sub">all companies</span>
                    </button>
                </div>
                <div v-if="canWrite" class="gs-note">
                    <template v-if="scope === 'global'">Default used by every company that has not saved its own email setting.</template>
                    <template v-else-if="source === 'company'">You are editing this company's own email setting.</template>
                    <template v-else>No email setting of its own yet. What you save applies to this company only.</template>
                </div>

                <div :class="['gs-card', { open: open['smtp'] || form.errors.mail_host || form.errors.mail_port || form.errors.mail_from_address }]">
                    <div class="gs-head" @click="tog('smtp', $event)">
                        <span class="gs-icon"><i class="bi bi-envelope-at"></i></span>
                        <h5>SMTP server</h5>
                        <div class="form-check form-switch m-0 ms-auto">
                            <input id="mail_enabled" v-model="form.mail_enabled" class="form-check-input" type="checkbox" role="switch" :disabled="!canWrite" />
                            <label class="form-check-label small fw-semibold" for="mail_enabled">{{ form.mail_enabled ? 'On' : 'Off' }}</label>
                        </div>
                    </div>
                    <div class="small text-muted mb-2">When off, the server default is used (<strong>{{ d.mailer || 'log' }}</strong> from .env<span v-if="(d.mailer || 'log') === 'log'"> — not delivered, only logged</span>).</div>
                    <div v-if="canWrite" class="gs-chips">
                        <button type="button" class="gs-chip" title="Reset to the server's .env mail settings" @click="useDefaults"><i class="bi bi-arrow-counterclockwise me-1"></i>Default</button>
                        <button type="button" class="gs-chip" @click="applyPreset('gmail')">Gmail</button>
                        <button type="button" class="gs-chip" @click="applyPreset('outlook')">Outlook</button>
                        <button type="button" class="gs-chip" @click="applyPreset('mailtrap')">Mailtrap</button>
                    </div>

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label" for="mail_host">SMTP host</label>
                            <input id="mail_host" v-model="form.mail_host" type="text" class="form-control" placeholder="smtp.example.com" :disabled="!canWrite" />
                            <div v-if="form.errors.mail_host" class="text-danger small">{{ form.errors.mail_host }}</div>
                        </div>
                        <div class="col-md-3 col-6">
                            <label class="form-label" for="mail_port">Port</label>
                            <input id="mail_port" v-model="form.mail_port" type="number" class="form-control" :disabled="!canWrite" />
                            <div v-if="form.errors.mail_port" class="text-danger small">{{ form.errors.mail_port }}</div>
                        </div>
                        <div class="col-md-3 col-6">
                            <label class="form-label" for="mail_encryption">Encryption</label>
                            <select id="mail_encryption" v-model="form.mail_encryption" class="form-select" :disabled="!canWrite">
                                <option value="tls">TLS (587)</option>
                                <option value="ssl">SSL (465)</option>
                                <option value="none">None</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="mail_username">Username</label>
                            <input id="mail_username" v-model="form.mail_username" type="text" class="form-control" autocomplete="off" placeholder="alert@yourdomain.com" :disabled="!canWrite" />
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="mail_password">Password</label>
                            <input id="mail_password" v-model="form.mail_password" type="password" class="form-control" autocomplete="new-password" :placeholder="hasPassword ? '••••••••' : ''" :disabled="!canWrite" />
                            <small v-if="hasPassword" class="text-muted">Leave blank to keep the current password.</small>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="mail_from_address">From address</label>
                            <input id="mail_from_address" v-model="form.mail_from_address" type="email" class="form-control" placeholder="no-reply@example.com" :disabled="!canWrite" />
                            <div v-if="form.errors.mail_from_address" class="text-danger small">{{ form.errors.mail_from_address }}</div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="mail_from_name">From name</label>
                            <input id="mail_from_name" v-model="form.mail_from_name" type="text" class="form-control" placeholder="Application name" :disabled="!canWrite" />
                        </div>
                    </div>

                    <!-- Test email: uses the values above as typed -->
                    <div v-if="canWrite" class="gs-test">
                        <div class="fw-semibold small mb-1"><i class="bi bi-send me-1"></i>Send a test email <span class="text-muted fw-normal">— uses the values above, no need to save first</span></div>
                        <div class="input-group">
                            <input v-model="to" type="email" class="form-control" placeholder="Recipient email" />
                            <button type="button" class="btn btn-success" :disabled="testing || !to" @click="sendTest">
                                <template v-if="testing"><span class="spinner-border spinner-border-sm"></span> Sending...</template>
                                <template v-else><i class="bi bi-send"></i> Send test</template>
                            </button>
                        </div>
                        <ResponseTime v-if="result.ok !== null" :ms="result.ms" />
                        <div v-if="result.ok !== null" :class="['alert', 'mt-0', 'mb-0', 'py-2', 'small', result.ok ? 'alert-success' : 'alert-danger']">
                            <i :class="['bi', result.ok ? 'bi-check-circle' : 'bi-x-circle']"></i> {{ result.text }}
                        </div>
                    </div>
                </div>
            </div>

            <div class="settings-savebar save-bar">
                <template v-if="canWrite">
                    <button type="submit" class="btn btn-primary" :disabled="form.processing"><i class="bi bi-check-lg"></i> {{ scope === 'global' ? 'Save global default' : 'Save for this company' }}</button>
                    <button v-if="source === 'company' && scope === 'company'" type="button" class="btn btn-outline-secondary" @click="dlg.show = true"><i class="bi bi-arrow-counterclockwise"></i> Use global default</button>
                </template>
                <div v-else class="alert alert-info py-2 mb-0"><i class="bi bi-eye"></i> Read-only access — contact an administrator to make changes.</div>
            </div>
        </div>

        <Teleport to="body">
            <div v-if="dlg.show" class="modal d-block" tabindex="-1" style="background: rgba(0, 0, 0, 0.5)">
                <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h5 class="modal-title"><i class="bi bi-question-circle-fill text-primary me-2"></i>Use the global default?</h5>
                            <button type="button" class="btn-close" aria-label="Close" @click="dlg.show = false"></button>
                        </div>
                        <div class="modal-body">
                            <p class="mb-2">This removes this company's own email setting (including its saved password).</p>
                            <ul class="small mb-0">
                                <li>Emails will use the global default set by a super admin, or the server default if none is set.</li>
                                <li>You can enter your own again at any time.</li>
                            </ul>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" @click="dlg.show = false">Cancel</button>
                            <button type="button" class="btn btn-primary" @click="resetToGlobal">Use global default</button>
                        </div>
                    </div>
                </div>
            </div>
        </Teleport>
    </form>
</template>
