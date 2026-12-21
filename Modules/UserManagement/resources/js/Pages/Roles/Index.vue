<script setup>
import PageTitle from '@/Components/PageTitle.vue';
import MobileToolbar from '@/Components/MobileToolbar.vue';
import MobilePanel from '@/Components/MobilePanel.vue';
import { confirmDialog } from '@/composables/useConfirm.js';
import { computed, ref, watch } from 'vue';
import { router, Head } from '@inertiajs/vue3';
import AppModal from '@/Components/AppModal.vue';
import RoleForm from '@/Components/RoleForm.vue';
import RoleDetailsModal from '@/Components/RoleDetailsModal.vue';
import DeletedPanel from '@/Components/DeletedPanel.vue';
import Pagination from '@/Components/SalesSyncPagination.vue';
import ColumnToggle from '@/Components/ColumnToggle.vue';

const props = defineProps({ pageTitle: String, roles: Array, canWrite: Boolean, sections: Array, companyName: String, deletedRoles: { type: Array, default: () => [] } });

const modal = ref({ open: false, role: null, key: 0 });
function openCreate() { modal.value = { open: true, role: null, key: modal.value.key + 1 }; }
function openEdit(r) { modal.value = { open: true, role: r, key: modal.value.key + 1 }; }
function closeModal() { modal.value.open = false; }

// Search + status filter + pagination (client side: a company has few roles).
const q = ref('');
const status = ref('all');
const perPage = ref(10);
const page = ref(1);
const sortKey = ref('name');
const sortDir = ref('asc');
function sortBy(key) {
    if (sortKey.value === key) sortDir.value = sortDir.value === 'asc' ? 'desc' : 'asc';
    else { sortKey.value = key; sortDir.value = 'asc'; }
}
const sortIcon = (key) => (sortKey.value === key ? (sortDir.value === 'asc' ? 'bi-sort-up' : 'bi-sort-down') : 'bi-arrow-down-up');
const sortValue = (r, key) => ({
    name: r.name.toLowerCase(),
    description: (r.description ?? '').toLowerCase(),
    users: r.users_count,
    status: r.is_active ? 1 : 0,
}[key]);
const filtered = computed(() => {
    const s = q.value.trim().toLowerCase();
    const dir = sortDir.value === 'asc' ? 1 : -1;
    const key = sortKey.value;
    return props.roles.filter((r) => (status.value === 'all' || (status.value === 'active') === !!r.is_active)
        && (!s || r.name.toLowerCase().includes(s) || (r.description ?? '').toLowerCase().includes(s)))
        .sort((a, b) => {
            const x = sortValue(a, key), y = sortValue(b, key);
            const c = typeof x === 'number' ? x - y : String(x).localeCompare(String(y), undefined, { numeric: true });
            return (c || a.name.localeCompare(b.name)) * dir;
        });
});
const totalPages = computed(() => Math.max(1, Math.ceil(filtered.value.length / perPage.value)));
const paged = computed(() => filtered.value.slice((page.value - 1) * perPage.value, page.value * perPage.value));
const rangeText = computed(() => (filtered.value.length ? `${(page.value - 1) * perPage.value + 1}–${Math.min(page.value * perPage.value, filtered.value.length)} of ${filtered.value.length}` : '0'));
watch([q, status, perPage, sortKey, sortDir], () => { page.value = 1; });
watch(totalPages, (n) => { if (page.value > n) page.value = n; });

// Read-only details (access per menu) for any role the user can see.
const details = ref({ open: false, role: null });
function openDetails(r) { details.value = { open: true, role: r }; }
function closeDetails() { details.value.open = false; }
function editFromDetails(r) { closeDetails(); openEdit(r); }

// Active / Inactive switch in the list. Turning a role off is only allowed while no user is on it.
const canToggle = (r) => props.canWrite && r.can_edit && !r.is_super && !r.is_mine;
const blocked = (r) => r.is_active && r.users_count > 0;
const toggleHint = (r) => (blocked(r) ? `${r.users_count} user(s) are on this role. Move them to another role before making it inactive.` : r.is_active ? 'Make this role inactive' : 'Make this role active');
function toggleActive(r, e) {
    if (blocked(r)) { e.target.checked = true; return; }
    router.post('/roles/toggle', { id: r.id }, { preserveScroll: true, onError: () => { e.target.checked = r.is_active; } });
}

async function destroy(r) {
    const ok = await confirmDialog({ title: 'Delete role?', message: `Delete role "${r.name}"? It can be restored later.`, confirmText: 'Delete', tone: 'danger' });
    if (!ok) return;
    router.post('/roles/delete', { id: r.id }, { preserveScroll: true });
}
</script>

<template>

    <div class="roles-head d-flex align-items-center justify-content-between flex-wrap gap-2 mb-4">
        <div>
            <PageTitle class="mb-0" />
            <p class="text-muted mb-0 mt-1">Create roles and choose what each role can see and change in every menu.<span v-if="companyName"> Roles for <strong>{{ companyName }}</strong>.</span></p>
        </div>
        <button v-if="canWrite" type="button" class="btn btn-primary roles-add d-inline-flex align-items-center justify-content-center gap-1 text-nowrap" @click="openCreate">
            <i class="bi bi-plus-lg"></i> <span>Add Role</span>
        </button>
    </div>

    <MobileToolbar :filters-count="[q.trim(), status !== 'all' ? status : ''].filter(Boolean).length" />

    <MobilePanel kind="filters">
    <div class="roles-toolbar mb-3">
        <div class="roles-search">
            <input v-model="q" type="text" name="role-search" class="form-control form-control-sm" placeholder="Search roles…" autocomplete="off" data-lpignore="true" data-1p-ignore />
            <button v-if="q" type="button" class="roles-clear" title="Clear search" @click="q = ''"><i class="bi bi-x-lg"></i></button>
        </div>
        <select v-model="status" name="role-status" class="form-select form-select-sm roles-pill" aria-label="Status">
            <option value="all">All statuses</option>
            <option value="active">Active</option>
            <option value="inactive">Inactive</option>
        </select>
        <span class="roles-range text-muted small">{{ rangeText }}</span>
        <label class="roles-show"><span>Show</span>
            <select v-model.number="perPage" name="role-per-page" class="form-select form-select-sm roles-pill roles-per" aria-label="Rows per page">
                <option v-for="n in [10, 25, 50]" :key="n" :value="n">{{ n }}</option>
            </select>
        </label>
        <ColumnToggle id="roles" :columns="[{ label: 'Role', locked: true }, 'Description', 'Users', 'Status', { label: 'Actions', locked: true }]" />
    </div>
    </MobilePanel>

    <div class="card shadow-sm">
        <div class="card-body p-0 table-responsive" data-nofit>
            <table class="table table-hover align-middle mb-0 roles-table" data-coltoggle="roles">
                <thead class="table-dark">
                    <tr>
                        <th><a href="#" class="th-sort" @click.prevent="sortBy('name')">Role <i :class="['bi', sortIcon('name'), { idle: sortKey !== 'name' }]"></i></a></th>
                        <th><a href="#" class="th-sort" @click.prevent="sortBy('description')">Description <i :class="['bi', sortIcon('description'), { idle: sortKey !== 'description' }]"></i></a></th>
                        <th class="text-center"><a href="#" class="th-sort" @click.prevent="sortBy('users')">Users <i :class="['bi', sortIcon('users'), { idle: sortKey !== 'users' }]"></i></a></th>
                        <th><a href="#" class="th-sort" @click.prevent="sortBy('status')">Status <i :class="['bi', sortIcon('status'), { idle: sortKey !== 'status' }]"></i></a></th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="r in paged" :key="r.id">
                        <td>
                            <a href="#" class="fw-semibold text-reset text-decoration-none role-link" title="View access details" @click.prevent="openDetails(r)">{{ r.name }}</a>
                            <span v-if="r.is_super" class="badge bg-danger ms-2">Full access</span>
                            <span v-else-if="r.is_system" class="badge bg-secondary ms-2">Built-in</span>
                        </td>
                        <td class="text-muted">{{ r.description || '—' }}</td>
                        <td class="text-center">{{ r.users_count }}<span class="roles-users-label">&nbsp;user{{ r.users_count === 1 ? '' : 's' }}</span></td>
                        <td>
                            <div v-if="canToggle(r)" class="form-check form-switch m-0 d-inline-flex align-items-center gap-2" :title="toggleHint(r)">
                                <input :id="'role-on-' + r.id" class="form-check-input" type="checkbox" role="switch" :checked="r.is_active" :disabled="blocked(r)" @change="toggleActive(r, $event)" />
                                <label :for="'role-on-' + r.id" :class="['small fw-semibold', r.is_active ? 'text-success' : 'text-danger']">{{ r.is_active ? 'Active' : 'Inactive' }}</label>
                            </div>
                            <template v-else>
                                <span v-if="r.is_active" class="badge bg-success-subtle text-success border border-success-subtle">Active</span>
                                <span v-else class="badge bg-danger-subtle text-danger border border-danger-subtle">Inactive</span>
                            </template>
                        </td>
                        <td class="text-end">
                            <button type="button" class="btn btn-sm btn-outline-secondary me-1" title="View details" @click="openDetails(r)"><i class="bi bi-eye"></i></button>
                            <template v-if="canWrite && r.can_edit">
                                <button type="button" class="btn btn-sm btn-outline-primary" title="Edit" @click="openEdit(r)">
                                    <i class="bi bi-pencil"></i>
                                </button>
                                <button v-if="!r.is_system && !r.is_mine" type="button" class="btn btn-sm btn-outline-danger ms-1" title="Delete" @click="destroy(r)">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </template>
                        </td>
                    </tr>
                    <tr v-if="!paged.length">
                        <td colspan="5" class="text-center text-muted py-4">
                            <i class="bi bi-inbox fs-4 d-block mb-1"></i>No roles match{{ q || status !== 'all' ? ' these filters' : '' }}.
                            <button v-if="q || status !== 'all'" type="button" class="btn btn-link btn-sm" @click="q = ''; status = 'all'">Reset filters</button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
    <Pagination :page="page" :total-pages="totalPages" :total-rows="filtered.length" noun="roles" @go="(p) => (page = p)" />

    <DeletedPanel v-if="canWrite" :items="deletedRoles" url="/roles/restore" noun="role" :detail="(i) => i.description || ''" />

    <AppModal :show="details.open" dialog-class="modal-lg modal-dialog-centered modal-dialog-scrollable" @close="closeDetails">
        <RoleDetailsModal :role="details.role" :sections="sections" @close="closeDetails" @edit="editFromDetails" />
    </AppModal>

    <AppModal :show="modal.open" dialog-class="modal-xl modal-dialog-centered modal-dialog-scrollable" @close="closeModal">
        <div class="modal-header">
            <h5 class="modal-title"><i class="bi bi-shield-lock"></i> {{ modal.role ? 'Edit Role' : 'Create Role' }}</h5>
            <button type="button" class="btn-close" aria-label="Close" @click="closeModal"></button>
        </div>
        <RoleForm :key="modal.key" :role="modal.role" :sections="sections" :permissions="modal.role?.permissions ?? {}" @done="closeModal" @cancel="closeModal" />
    </AppModal>
</template>

<style scoped>
/* Toolbar: small pill controls, one row on desktop, wrapped on mobile. */
.roles-toolbar { display: flex; flex-wrap: wrap; align-items: center; gap: 0.5rem; }
.roles-search { position: relative; flex: 0 1 260px; min-width: 0; }
.roles-search .form-control, .roles-pill { height: 30px; font-size: 0.82rem; border-radius: 999px; }
.roles-search .form-control { padding: 0 1.9rem 0 0.9rem; }
.roles-pill { width: auto; padding: 0 1.9rem 0 0.85rem; }
.roles-clear { position: absolute; right: 0.3rem; top: 50%; transform: translateY(-50%); width: 20px; height: 20px; border: 0; border-radius: 50%; font-size: 0.6rem; background: var(--bs-tertiary-bg); color: var(--bs-secondary-color); }
.roles-clear:hover { background: var(--bs-secondary-bg); }
.roles-toolbar :deep(.col-toggle .btn) { height: 30px; padding: 0 0.8rem; border-radius: 999px; font-size: 0.82rem; }
.roles-range { margin-left: auto; }
.roles-show { display: inline-flex; align-items: center; gap: 0.4rem; margin: 0; font-size: 0.82rem; color: var(--bs-secondary-color); }
.roles-per { width: 74px; }
.roles-table { min-width: 460px; }
@media (max-width: 767.98px) {
    .roles-search { flex: 1 1 100%; }
    .roles-pill:not(.roles-per) { flex: 1 1 0; }
    .roles-range { order: 9; flex: 1 1 100%; margin-left: 0; }
}
.th-sort { color: inherit; text-decoration: none; white-space: nowrap; cursor: pointer; }
.th-sort:hover { color: var(--accent, #059669); }
.th-sort .bi { font-size: 0.8em; margin-left: 0.15rem; }
.th-sort .bi.idle { opacity: 0.35; }
.role-link:hover { color: var(--accent, #059669) !important; text-decoration: underline !important; }
/* Phone cards, three clear lines: name + users / description / status + actions. No captions: the content explains itself. */
@media (max-width: 767.98px) {
    .roles-table > tbody > tr:not(:has(> td[colspan])) { grid-template-columns: minmax(0, 1fr) auto !important; row-gap: 6px !important; padding: 11px 13px !important; }
    .roles-table > tbody > tr > td::before { display: none !important; }
    .roles-table > tbody > tr > td:nth-child(1) { grid-column: 1 !important; grid-row: 1; font-size: 1rem !important; font-weight: 700 !important; flex-direction: row !important; flex-wrap: wrap; align-items: center; gap: 4px 6px !important; }
    .roles-table > tbody > tr > td:nth-child(3) { grid-column: 2 !important; grid-row: 1; align-self: start; align-items: flex-end !important; padding: 2px 9px !important; border-radius: 999px; background: var(--bs-tertiary-bg) !important; font-size: 0.78rem !important; font-weight: 600 !important; color: var(--bs-secondary-color); flex-direction: row !important; gap: 0 !important; }
    .roles-table > tbody > tr > td:nth-child(3) .roles-users-label { display: inline; }
    .roles-table > tbody > tr > td:nth-child(2) { grid-column: 1 / -1 !important; grid-row: 2; font-size: 0.84rem !important; font-weight: 400 !important; color: var(--bs-secondary-color); display: -webkit-box !important; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
    .roles-table > tbody > tr > td:nth-child(4) { grid-column: 1 !important; grid-row: 3; align-self: center; padding-top: 8px !important; border-top: 1px solid var(--bs-border-color) !important; }
    .roles-table > tbody > tr > td:nth-child(5) { grid-column: 2 !important; grid-row: 3; align-self: center; flex-direction: row !important; flex-wrap: nowrap !important; justify-content: flex-end; align-items: center; gap: 5px !important; padding-top: 8px !important; border-top: 1px solid var(--bs-border-color) !important; }
    .roles-table > tbody > tr > td:nth-child(5) .btn { width: 30px; height: 28px; min-width: 0; padding: 0; margin: 0 !important; display: inline-flex; align-items: center; justify-content: center; border-radius: 8px; }
    .roles-table > tbody > tr > td:nth-child(5) .btn .bi { font-size: 0.82rem; }
}
.roles-users-label { display: none; }
@media (max-width: 767.98px) {
    /* Title row: small "Add Role" pinned to the right of the title; the description wraps full width underneath. */
    .roles-head { display: grid !important; grid-template-columns: minmax(0, 1fr) auto; align-items: center; column-gap: 0.5rem; row-gap: 0.25rem; }
    .roles-head > div { display: contents; }
    .roles-head > div > :first-child { grid-column: 1; grid-row: 1; min-width: 0; }
    .roles-head > div > p { grid-column: 1 / -1; grid-row: 2; }
    .roles-head > .roles-add { grid-column: 2; grid-row: 1; width: auto !important; flex: 0 0 auto; height: 28px !important; min-height: 0 !important; padding: 0 0.75rem !important; font-size: 0.74rem !important; font-weight: 600; line-height: 1; border-radius: 999px !important; gap: 0.3rem; }
    .roles-head > .roles-add .bi { font-size: 0.8rem; }
}
</style>
