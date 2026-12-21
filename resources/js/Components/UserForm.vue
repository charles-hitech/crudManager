<script setup>
// Shared create/edit user form (used in the Users modal and the My Profile page).
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue';
import { useForm, usePage } from '@inertiajs/vue3';
import SearchSelect from '@/Components/SearchSelect.vue';
import SearchMultiSelect from '@/Components/SearchMultiSelect.vue';
import AvatarInput from '@/Components/AvatarInput.vue';

const props = defineProps({
    user: { type: Object, default: null }, // null = create
    roles: { type: Array, default: () => [] }, // [{ id, name, slug }]
    canChangeRole: { type: Boolean, default: true },
    companies: { type: Array, default: () => [] }, // [{ id, name }] - super admin only
    defaultCompanyId: { type: Number, default: 0 }, // pre-ticked when creating (the company being worked in)
    // true: the form is its own card (fields in a card-body, buttons in a card-footer bar). Used by the full page, not the modal.
    card: { type: Boolean, default: false },
    // Sign-in IP whitelist box: super admins only (the server ignores it for anyone else).
    canSetIps: { type: Boolean, default: false },
    myIp: { type: String, default: null }, // the IP the super admin is on now, for the "Add my IP" button
});
const emit = defineEmits(['done', 'cancel']);

const isEdit = computed(() => !!props.user);
const roleOptions = computed(() => props.roles.map((r) => ({ value: r.slug, label: r.name })));

// Company being worked in: pre-ticked for new users (explicit prop, else the shared header company).
const rules = computed(() => usePage().props.securityRules || { master_pin: true, two_factor: true, ip: true });
const showSecurity = computed(() => props.canSetIps && (rules.value.master_pin || rules.value.two_factor || rules.value.ip));
const currentCompanyId = Number(props.defaultCompanyId || usePage().props.company?.current?.id || 0);
const companyOptions = computed(() => props.companies.map((c) => ({ value: c.id, label: c.name, badge: c.id === currentCompanyId ? 'Current' : '' })));

const form = useForm({
    id: props.user?.id ?? null,
    name: props.user?.name ?? '',
    username: props.user?.username ?? '',
    email: props.user?.email ?? '',
    password: '',
    password_confirmation: '',
    role: props.user?.role ?? props.roles.find((r) => r.slug === 'user')?.slug ?? props.roles[0]?.slug ?? '',
    is_active: props.user?.is_active ?? true,
    company_ids: props.user
        ? [...(props.user.company_ids ?? [])]
        : (props.companies.some((c) => c.id === currentCompanyId) ? [currentCompanyId] : []),
    avatar: null, // cropped File, saved as WebP on the server
    remove_avatar: false,
    // One IP or range per line. Only part of the form for super admins, so other users never send it.
    ...(props.canSetIps ? { allowed_ips: (props.user?.allowed_ips ?? []).join('\n'), can_use_master_pin: !!props.user?.can_use_master_pin, two_factor_policy: props.user?.two_factor_policy ?? 'default' } : {}),
});

// Security panel: collapsed by default; opens itself if the server rejected something inside it.
const securityOpen = ref(false);
const ipCount = computed(() => String(form.allowed_ips ?? '').split(/[\s,;]+/).filter(Boolean).length);
const twoFactorLabel = computed(() => ({ default: 'company rule', exempt: 'exempt', off: 'not allowed' }[form.two_factor_policy] || 'company rule'));
watch(() => form.errors.allowed_ips, (e) => { if (e) securityOpen.value = true; });

function addMyIp() {
    if (!props.myIp) return;
    const lines = String(form.allowed_ips ?? '').split(/[\s,;]+/).filter(Boolean);
    if (!lines.includes(props.myIp)) form.allowed_ips = [...lines, props.myIp].join('\n');
}

// Show/hide password toggles.
const showPassword = ref(false);
const showConfirm = ref(false);

// Live uniqueness check: state per field is 'idle' | 'checking' | 'ok' | 'taken'.
const check = reactive({ username: 'idle', email: 'idle' });
const timers = {};

function runCheck(field) {
    clearTimeout(timers[field]);
    const value = String(form[field] ?? '').trim();
    const original = String(props.user?.[field] ?? '').trim().toLowerCase();

    if (!value || (isEdit.value && value.toLowerCase() === original)) {
        check[field] = 'idle';
        return;
    }
    if (field === 'email' && !/^\S+@\S+\.\S+$/.test(value)) {
        check[field] = 'idle';
        return;
    }

    check[field] = 'checking';
    timers[field] = setTimeout(async () => {
        try {
            const qs = new URLSearchParams({ field, value, ignore_id: props.user?.id ?? '' });
            const res = await fetch('/users/check-unique?' + qs, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
            if (!res.ok) throw new Error('check failed');
            const data = await res.json();
            // Ignore stale answers if the user kept typing.
            if (String(form[field]).trim() !== value) return;
            check[field] = data.available ? 'ok' : (data.deleted ? 'deleted' : 'taken');
            if (data.available) form.clearErrors(field);
        } catch {
            check[field] = 'idle'; // server-side validation is still the source of truth
        }
    }, 350);
}

onBeforeUnmount(() => Object.values(timers).forEach(clearTimeout));

const passwordRequired = computed(() => !isEdit.value || form.password !== '' || form.password_confirmation !== '');
const mismatch = computed(() => form.password_confirmation !== '' && form.password !== form.password_confirmation);
const blocked = computed(() => ['taken', 'deleted'].includes(check.username) || ['taken', 'deleted'].includes(check.email) || check.username === 'checking' || check.email === 'checking' || mismatch.value);

function submit() {
    if (blocked.value) return;
    form.post(isEdit.value ? '/users/update' : '/users/store', {
        preserveScroll: true,
        onSuccess: () => { form.reset('avatar', 'remove_avatar'); emit('done'); },
        onFinish: () => form.reset('password', 'password_confirmation'),
    });
}
</script>

<template>
    <form :class="['uf', { card }]" @submit.prevent="submit" novalidate>
        <div :class="card ? 'card-body' : 'uf-fields'">
            <p class="uf-note"><span class="uf-req">*</span> marks required fields</p>
            <!-- Compact two-column layout so the whole form fits on one screen -->
            <div class="row g-3">
                <!-- Photo + full name -->
                <div class="col-md-6">
                    <AvatarInput v-model="form.avatar" v-model:remove="form.remove_avatar" :current-url="user?.avatar_url ?? null" :name="form.name" :size="64" :error="form.errors.avatar" />
                </div>
                <div class="col-md-6">
                    <label for="uf-name" class="form-label fw-semibold">Full name <span class="uf-req" title="Required">*</span></label>
                    <input id="uf-name" v-model="form.name" type="text" class="form-control" :class="{ 'is-invalid': form.errors.name }" required maxlength="150" placeholder="Jane Smith" />
                    <div v-if="form.errors.name" class="invalid-feedback d-block">{{ form.errors.name }}</div>
                </div>

                <!-- Username + email -->
                <div class="col-md-6">
                    <label for="uf-username" class="form-label fw-semibold">Username <span class="uf-req" title="Required">*</span></label>
                    <input
                        id="uf-username"
                        v-model="form.username"
                        type="text"
                        class="form-control"
                        :class="{ 'is-invalid': check.username === 'taken' || check.username === 'deleted' || form.errors.username, 'is-valid': check.username === 'ok' }"
                        required
                        maxlength="50"
                        placeholder="jane.smith"
                        autocomplete="off"
                        autocapitalize="none"
                        @input="runCheck('username')"
                    />
                    <div v-if="check.username === 'checking'" class="text-muted small">Checking availability…</div>
                    <div v-else-if="check.username === 'taken'" class="text-danger small">This username is already taken.</div>
                    <div v-else-if="check.username === 'deleted'" class="text-danger small">A deleted user has this username. Restore that user instead.</div>
                    <div v-else-if="check.username === 'ok'" class="text-success small">Username is available.</div>
                    <div v-else-if="form.errors.username" class="text-danger small">{{ form.errors.username }}</div>
                    <small v-else class="text-muted">Letters, numbers, . - _ (used to sign in)</small>
                </div>
                <div class="col-md-6">
                    <label for="uf-email" class="form-label fw-semibold">Email address <small class="text-muted fw-normal">(optional)</small></label>
                    <input
                        id="uf-email"
                        v-model="form.email"
                        type="email"
                        class="form-control"
                        :class="{ 'is-invalid': check.email === 'taken' || check.email === 'deleted' || form.errors.email, 'is-valid': check.email === 'ok' }"
                        required
                        placeholder="jane@example.com"
                        autocomplete="off"
                        @input="runCheck('email')"
                    />
                    <div v-if="check.email === 'checking'" class="text-muted small">Checking availability…</div>
                    <div v-else-if="check.email === 'taken'" class="text-danger small">This email is already in use.</div>
                    <div v-else-if="check.email === 'deleted'" class="text-danger small">A deleted user has this email. Restore that user instead.</div>
                    <div v-else-if="check.email === 'ok'" class="text-success small">Email is available.</div>
                    <div v-else-if="form.errors.email" class="text-danger small">{{ form.errors.email }}</div>
                </div>

                <!-- Passwords -->
                <div class="col-md-6">
                    <label for="uf-password" class="form-label fw-semibold">
                        Password <span v-if="!isEdit" class="uf-req" title="Required">*</span>
                        <small v-if="isEdit" class="text-muted fw-normal">(blank = keep)</small>
                    </label>
                    <div class="input-group">
                        <input
                            id="uf-password"
                            v-model="form.password"
                            :type="showPassword ? 'text' : 'password'"
                            class="form-control"
                            :class="{ 'is-invalid': form.errors.password }"
                            :required="passwordRequired"
                            minlength="8"
                            :placeholder="isEdit ? 'Leave blank to keep' : 'Minimum 8 characters'"
                            autocomplete="new-password"
                        />
                        <button type="button" class="btn btn-outline-secondary" tabindex="-1" :title="showPassword ? 'Hide password' : 'Show password'" :aria-label="showPassword ? 'Hide password' : 'Show password'" @click="showPassword = !showPassword">
                            <i :class="['bi', showPassword ? 'bi-eye-slash' : 'bi-eye']"></i>
                        </button>
                    </div>
                    <div v-if="form.errors.password" class="invalid-feedback d-block">{{ form.errors.password }}</div>
                </div>
                <div class="col-md-6">
                    <label for="uf-password2" class="form-label fw-semibold">Confirm password <span v-if="passwordRequired" class="uf-req" title="Required">*</span></label>
                    <div class="input-group">
                        <input
                            id="uf-password2"
                            v-model="form.password_confirmation"
                            :type="showConfirm ? 'text' : 'password'"
                            class="form-control"
                            :class="{ 'is-invalid': mismatch, 'is-valid': form.password_confirmation !== '' && !mismatch }"
                            :required="passwordRequired"
                            placeholder="Re-enter password"
                            autocomplete="new-password"
                        />
                        <button type="button" class="btn btn-outline-secondary" tabindex="-1" :title="showConfirm ? 'Hide password' : 'Show password'" :aria-label="showConfirm ? 'Hide password' : 'Show password'" @click="showConfirm = !showConfirm">
                            <i :class="['bi', showConfirm ? 'bi-eye-slash' : 'bi-eye']"></i>
                        </button>
                    </div>
                    <div v-if="mismatch" class="text-danger small d-block">Passwords do not match.</div>
                </div>

                <!-- Role + active -->
                <div class="col-md-6">
                    <label for="uf-role" class="form-label fw-semibold">Role <span class="uf-req" title="Required">*</span></label>
                    <SearchSelect
                        id="uf-role"
                        v-model="form.role"
                        :options="roleOptions"
                        :disabled="!canChangeRole"
                        :invalid="!!form.errors.role"
                        placeholder="Select a role"
                        search-placeholder="Search roles…"
                    />
                    <small v-if="!canChangeRole" class="text-muted">You cannot change your own role.</small>
                    <div v-if="form.errors.role" class="text-danger small">{{ form.errors.role }}</div>
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-semibold d-block" for="uf-active">Account</label>
                    <div class="uf-active">
                        <div class="form-check form-switch m-0">
                            <input id="uf-active" v-model="form.is_active" class="form-check-input" type="checkbox" role="switch" :disabled="!canChangeRole" />
                            <label class="form-check-label" for="uf-active">{{ form.is_active ? 'Active' : 'Inactive' }}</label>
                        </div>
                        <small class="text-muted">Inactive users cannot log in.</small>
                    </div>
                </div>

                <div v-if="companies.length && form.role === 'developer'" class="col-12">
                    <label class="form-label fw-semibold">Assigned companies</label>
                    <SearchMultiSelect
                        v-model="form.company_ids"
                        :options="companyOptions"
                        :invalid="!!form.errors.company_ids"
                        placeholder="Select companies"
                        search-placeholder="Search companies…"
                    />
                    <small class="text-muted">The developer can switch only between the companies ticked here.</small>
                    <div v-if="form.errors.company_ids" class="text-danger small">{{ form.errors.company_ids }}</div>
                </div>

                <!-- Super admin only: one Security box; each item shows only when the company rule (Settings > General) allows it -->
                <div v-if="showSecurity" class="col-12">
                  <div class="uf-security">
                    <button type="button" class="uf-sec-head" :aria-expanded="securityOpen" aria-controls="uf-sec-body" @click="securityOpen = !securityOpen">
                        <span class="uf-sec-title"><i class="bi bi-shield-lock"></i> Security</span>
                        <span class="uf-sec-sum">
                            <span v-if="rules.master_pin" :class="['uf-chip', { on: form.can_use_master_pin }]">Master password {{ form.can_use_master_pin ? 'on' : 'off' }}</span>
                            <span v-if="rules.two_factor" :class="['uf-chip', { on: form.two_factor_policy !== 'default' }]">2FA: {{ twoFactorLabel }}</span>
                            <span v-if="rules.ip" :class="['uf-chip', { on: ipCount > 0 }]">{{ ipCount ? ipCount + ' IP' + (ipCount > 1 ? 's' : '') : 'Any IP' }}</span>
                        </span>
                        <i :class="['bi', 'uf-sec-caret', securityOpen ? 'bi-chevron-up' : 'bi-chevron-down']"></i>
                    </button>
                    <div v-show="securityOpen" id="uf-sec-body" class="uf-sec-body">
                    <div class="row g-3">
                <div v-if="rules.master_pin" :class="rules.two_factor ? 'col-md-6' : 'col-12'">
                    <div class="form-check form-switch">
                        <input id="uf-pin" v-model="form.can_use_master_pin" class="form-check-input" type="checkbox" role="switch" :disabled="form.role === 'superadmin'" />
                        <label class="form-check-label fw-semibold" for="uf-pin">Allow master password</label>
                    </div>
                    <small class="text-muted">The user can then set a 4 digit master password in My Profile (asked for risky actions). Turning it off clears their current one. Super admins always have it.</small>
                </div>

                <div v-if="rules.two_factor" :class="rules.master_pin ? 'col-md-6' : 'col-12'">
                    <label for="uf-2fa" class="form-label fw-semibold mb-1">Two-factor</label>
                    <select id="uf-2fa" v-model="form.two_factor_policy" class="form-select">
                        <option value="default">Follow the company rule</option>
                        <option value="exempt">Exempt (never forced, may still turn it on)</option>
                        <option value="off">Not allowed (two-factor is off for this user)</option>
                    </select>
                    <small class="text-muted">"Not allowed" also clears the user's current two-factor setup. Not changeable on your own account.</small>
                </div>

                <div v-if="rules.ip" class="col-12">
                    <div class="d-flex align-items-center justify-content-between gap-2 mb-1">
                        <label for="uf-ips" class="form-label fw-semibold mb-0">Allowed sign-in IPs <small class="text-muted fw-normal">(optional)</small></label>
                        <button v-if="myIp" type="button" class="btn btn-sm btn-outline-secondary" @click="addMyIp"><i class="bi bi-plus-lg"></i> Add my IP</button>
                    </div>
                    <textarea
                        id="uf-ips"
                        v-model="form.allowed_ips"
                        rows="2"
                        class="form-control font-monospace uf-ips"
                        :class="{ 'is-invalid': form.errors.allowed_ips }"
                        placeholder="203.0.113.5, 203.0.113.0/24, 2001:db8::1"
                        spellcheck="false"
                        autocomplete="off"
                    ></textarea>
                    <div v-if="form.errors.allowed_ips" class="invalid-feedback d-block">{{ form.errors.allowed_ips }}</div>
                    <small v-else class="text-muted">One per line or comma separated. Empty = can sign in from anywhere. Your IP: {{ myIp || '—' }}</small>
                </div>
                    </div>
                    </div>
                  </div>
                </div>
            </div>
        </div>

        <!-- Always visible: in a modal it sticks to the bottom while the form scrolls -->
        <div :class="card ? 'card-footer d-flex flex-wrap justify-content-end align-items-center gap-2' : 'uf-actions'">
            <button type="button" class="btn btn-outline-secondary" @click="emit('cancel')">Cancel</button>
            <button type="submit" class="btn btn-primary" :disabled="form.processing || blocked">
                <span v-if="form.processing" class="spinner-border spinner-border-sm me-1"></span>
                <i v-else class="bi bi-check-lg"></i>
                {{ isEdit ? 'Save changes' : 'Create user' }}
            </button>
        </div>
    </form>
</template>

<style>
.uf-security { border: 1px solid #cfd9e6; border-radius: 12px; min-width: 0; overflow: hidden; background: #f8fafc; margin-bottom: 4px; }
.uf-sec-head { display: flex; align-items: center; gap: 12px; width: 100%; padding: 12px 14px; background: transparent; border: 0; text-align: left; cursor: pointer; color: inherit; }
.uf-sec-head:hover { background: rgba(16, 163, 127, .06); }
.uf-sec-title { display: inline-flex; align-items: center; gap: 8px; font-size: .95rem; font-weight: 700; white-space: nowrap; }
.uf-sec-title .bi { display: inline-flex; align-items: center; justify-content: center; width: 28px; height: 28px; border-radius: 8px; background: rgba(16, 163, 127, .14); color: #0b8a6a; font-size: .95rem; }
.uf-sec-sum { display: flex; flex-wrap: wrap; gap: 6px; flex: 1; min-width: 0; }
.uf-chip { font-size: .7rem; padding: 2px 8px; border-radius: 999px; background: #fff; border: 1px solid #dbe3ee; color: #64748b; white-space: nowrap; }
.uf-chip.on { background: rgba(16, 163, 127, .12); border-color: rgba(16, 163, 127, .35); color: #0b8a6a; }
.uf-sec-caret { color: #64748b; }
.uf-sec-body { padding: 14px 16px 16px; border-top: 1px solid #dbe3ee; background: #fff; }
/* Breathing room between the last field/panel and the sticky button bar. */
.uf .uf-fields { padding-bottom: 22px; }
.uf .uf-req { color: #dc3545; font-weight: 700; }
.uf .uf-note { margin: 0 0 12px; font-size: .78rem; color: #64748b; text-align: right; }
/* Compact rhythm: tighter labels so the form is short. */
.uf .form-label { margin-bottom: 4px; }
.uf .form-text, .uf small { font-size: .74rem; }
.uf .uf-ips { min-height: 0; resize: vertical; }
/* Active switch sits level with the neighbouring input (same 40px height). */
.uf .uf-active { display: flex; flex-direction: column; justify-content: center; min-height: 40px; }
.uf .uf-active .form-check-label { font-weight: 600; }
.uf .uf-active small { line-height: 1.2; }

/* Modal: the buttons stay at the bottom edge while the fields scroll under them. The negative margins cancel the
   modal-body padding (24px / 22px on desktop, 1rem on phones) so the bar runs edge to edge. */
.uf-actions {
    position: sticky; bottom: 0; z-index: 2;
    display: flex; flex-wrap: wrap; align-items: center; justify-content: flex-end; gap: 8px;
    margin: 16px -1rem -1rem; padding: 12px 1rem;
    background: var(--card-bg); border-top: 1px solid var(--card-border);
}
@media (min-width: 768px) {
    .uf-actions { margin: 18px -24px -22px; padding: 12px 24px; }
}
@media (max-width: 767.98px) {
    /* Phones: tighter fields, Cancel / Save share the bottom bar equally, security box uses the full width. */
    .uf .row { --bs-gutter-y: .75rem; }
    .uf .form-control, .uf .form-select { font-size: .92rem; }
    .uf-actions { flex-wrap: nowrap; }
    .uf-actions .btn, .uf.card .card-footer .btn { flex: 1 1 0; white-space: nowrap; }
    .uf-sec-sum { display: none; }
    .uf-sec-head { flex-wrap: nowrap; }
    .uf-sec-title { flex: 1; }
    .uf-sec-body { padding: 10px 12px 12px; }
    .uf-security .d-flex.justify-content-between { flex-wrap: wrap; }
    .uf .uf-active { min-height: 0; }
}
</style>
