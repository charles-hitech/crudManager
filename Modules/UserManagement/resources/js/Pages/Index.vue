<script setup>
import PageTitle from '@/Components/PageTitle.vue';
import { confirmDialog } from '@/composables/useConfirm.js';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Link, router, Head } from '@inertiajs/vue3';
import AppModal from '@/Components/AppModal.vue';
import ColumnToggle from '@/Components/ColumnToggle.vue';
import UserForm from '@/Components/UserForm.vue';
import SearchSelect from '@/Components/SearchSelect.vue';
import DeletedPanel from '@/Components/DeletedPanel.vue';
import MobileToolbar from '@/Components/MobileToolbar.vue';
import MobilePanel from '@/Components/MobilePanel.vue';
import Pagination from '@/Components/SalesSyncPagination.vue';

const props = defineProps({ pageTitle: String, users: Array, canWrite: Boolean, roles: Array, companies: { type: Array, default: () => [] }, currentCompanyId: { type: Number, default: 0 }, deletedUsers: { type: Array, default: () => [] }, canSetIps: { type: Boolean, default: false }, myIp: { type: String, default: null } });

// Add/Edit modal: editing = null (closed) | 'new' | user object
const modal = ref({ open: false, user: null, key: 0 });
function openCreate() { modal.value = { open: true, user: null, key: modal.value.key + 1 }; }
function openEdit(u) { modal.value = { open: true, user: u, key: modal.value.key + 1 }; }
function closeModal() { modal.value.open = false; }
const rolesFor = (u) => (u && !props.roles.some((r) => r.slug === u.role) ? [...props.roles, { id: 0, name: u.role_name, slug: u.role }] : props.roles);

const search = ref('');
const roleFilter = ref('');
const statusFilter = ref('');
// Roles actually present in the list (so a filter never shows a role nobody has).
const roleFilterOptions = computed(() => {
    const seen = new Map(props.users.map((u) => [u.role, u.role_name]));
    return [{ value: '', label: 'All roles' }, ...[...seen].map(([value, label]) => ({ value, label })).sort((a, b) => a.label.localeCompare(b.label))];
});
const statusFilterOptions = [
    { value: '', label: 'All status' },
    { value: 'active', label: 'Active' },
    { value: 'inactive', label: 'Inactive' },
];
const activeFilterCount = computed(() => [search.value.trim(), roleFilter.value, statusFilter.value].filter(Boolean).length);
const hasFilters = computed(() => activeFilterCount.value > 0);
function resetFilters() {
    search.value = '';
    roleFilter.value = '';
    statusFilter.value = '';
}
const filtered = computed(() => {
    const q = search.value.trim().toLowerCase();
    return props.users.filter((u) => {
        if (roleFilter.value && u.role !== roleFilter.value) return false;
        if (statusFilter.value && (statusFilter.value === 'active') !== u.is_active) return false;
        return !q || [u.name, u.username, u.email, u.role_name].some((v) => String(v ?? '').toLowerCase().includes(q));
    });
});

// ---- sorting + pagination (all users are loaded, so this runs in the browser) ----
const sortKey = ref('name');
const sortDir = ref('asc');
const page = ref(1);
const perPage = ref(10);
const sortValue = (u, key) => ({
    name: String(u.name ?? '').toLowerCase(),
    username: String(u.username ?? '').toLowerCase(),
    email: String(u.email ?? '').toLowerCase(),
    role: String(u.role_name ?? '').toLowerCase(),
    status: u.is_active ? 1 : 0,
    last_login: u.last_login_ts ?? 0,
    created_by: String(u.created_by_name ?? '').toLowerCase(),
}[key]);
const sorted = computed(() => {
    const dir = sortDir.value === 'asc' ? 1 : -1;
    const key = sortKey.value;
    return [...filtered.value].sort((a, b) => {
        const x = sortValue(a, key);
        const y = sortValue(b, key);
        // Empty values (no email / never logged in) always sink to the bottom, whichever way it is sorted.
        const ex = x === '' || x === 0 && key === 'last_login';
        const ey = y === '' || y === 0 && key === 'last_login';
        if (ex !== ey) return ex ? 1 : -1;
        const r = typeof x === 'string' ? x.localeCompare(y, undefined, { numeric: true }) : x - y;
        return (r * dir) || String(a.name).localeCompare(String(b.name));
    });
});
function sortBy(key) {
    if (sortKey.value === key) sortDir.value = sortDir.value === 'asc' ? 'desc' : 'asc';
    else { sortKey.value = key; sortDir.value = key === 'last_login' ? 'desc' : 'asc'; }
}
const sortIcon = (key) => (sortKey.value === key ? (sortDir.value === 'asc' ? 'bi-sort-up' : 'bi-sort-down') : 'bi-arrow-down-up');
const totalRows = computed(() => sorted.value.length);
const totalPages = computed(() => Math.max(1, Math.ceil(totalRows.value / perPage.value)));
// Phones show a growing list with "Load more"; desktop shows one page at a time.
const isMobile = ref(false);
let mq = null;
const syncMobile = () => { isMobile.value = !!mq?.matches; };
onMounted(() => { mq = window.matchMedia('(max-width: 767.98px)'); syncMobile(); mq.addEventListener('change', syncMobile); });
onBeforeUnmount(() => mq?.removeEventListener('change', syncMobile));
watch([search, roleFilter, statusFilter, sortKey, sortDir, perPage], () => { page.value = 1; });
watch(totalPages, (n) => { if (page.value > n) page.value = n; });
const visible = computed(() => (isMobile.value
    ? sorted.value.slice(0, page.value * perPage.value)
    : sorted.value.slice((page.value - 1) * perPage.value, page.value * perPage.value)));
const rangeText = computed(() => (totalRows.value ? `${(page.value - 1) * perPage.value + 1}–${Math.min(page.value * perPage.value, totalRows.value)} of ${totalRows.value}` : '0'));
// Details modal: opened by clicking a row. Kept as an id so it always shows fresh data after a toggle.
const detailId = ref(null);
const detail = computed(() => props.users.find((u) => u.id === detailId.value) ?? null);
function rowClick(e, u) {
    if (e.target.closest('a,button,input,label,.form-check')) return;
    detailId.value = u.id;
}
const closeDetail = () => (detailId.value = null);
function editFromDetail(u) {
    closeDetail();
    openEdit(u);
}

const toggling = ref(null);
async function toggle(u, e) {
    const activating = !u.is_active;
    const ok = await confirmDialog({
        title: activating ? 'Activate user?' : 'Deactivate user?',
        message: activating ? `${u.name} will be able to log in again.` : `${u.name} will no longer be able to log in.`,
        confirmText: activating ? 'Activate' : 'Deactivate',
        tone: activating ? 'primary' : 'danger',
    });
    if (!ok) {
        if (e?.target) e.target.checked = u.is_active; // put the switch back
        return;
    }
    toggling.value = u.id;
    router.post('/users/toggle', { id: u.id }, { preserveScroll: true, onFinish: () => (toggling.value = null) });
}
async function destroy(u) {
    const ok = await confirmDialog({ title: 'Delete user?', message: `Delete user ${u.name}? It can be restored later.`, confirmText: 'Delete', tone: 'danger' });
    if (!ok) return;
    router.post('/users/delete', { id: u.id }, { preserveScroll: true });
}
</script>

<template>

    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-4">
        <div>
            <PageTitle class="mb-0" />
            <p class="text-muted mb-0 mt-1">Manage who can access this application.</p>
        </div>
        <button v-if="canWrite" type="button" class="btn btn-primary usr-add" @click="openCreate">
            <i class="bi bi-person-plus"></i> Add User
        </button>
    </div>

    <MobileToolbar :stats-hint="filtered.length" :filters-count="activeFilterCount" />

    <MobilePanel kind="filters">
    <div class="usr-bar mb-3">
        <div class="usr-search">
            <i class="bi bi-search usr-filter-icon"></i>
            <input v-model="search" type="text" name="user-list-filter" class="form-control form-control-sm" placeholder="Search name, username, email or role…" autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false" data-lpignore="true" data-1p-ignore />
        </div>
        <div :class="['usr-filter', { 'is-active': roleFilter }]">
            <i class="bi bi-person-badge usr-filter-icon"></i>
            <SearchSelect v-model="roleFilter" small :options="roleFilterOptions" placeholder="All roles" search-placeholder="Search roles…" />
        </div>
        <div :class="['usr-filter', { 'is-active': statusFilter }]">
            <i class="bi bi-toggle2-on usr-filter-icon"></i>
            <SearchSelect v-model="statusFilter" small :options="statusFilterOptions" placeholder="All status" search-placeholder="Search status…" />
        </div>
        <Transition name="usr-fade">
            <button v-if="hasFilters" type="button" class="usr-reset" title="Clear search and filters" @click="resetFilters">
                <i class="bi bi-x-circle-fill"></i> Reset
                <span class="usr-reset-count">{{ activeFilterCount }}</span>
            </button>
        </Transition>
        <div class="usr-cols ms-md-auto d-flex align-items-center gap-2">
            <label for="users-per-page" class="text-muted small text-nowrap mb-0">Show</label>
            <select id="users-per-page" v-model.number="perPage" name="users-per-page" class="form-select form-select-sm usr-per" aria-label="Rows per page">
                <option :value="10">10</option>
                <option :value="25">25</option>
                <option :value="50">50</option>
            </select>
            <ColumnToggle id="users" :columns="['Name', 'Username', 'Email', 'Role', 'Status', 'Last Login', 'Created By', { label: 'Actions', locked: true }]" />
        </div>
    </div>
    </MobilePanel>

    <div class="card shadow-sm">
        <div class="card-body p-0 table-responsive" data-nofit>
            <table data-coltoggle="users" class="table table-hover align-middle mb-0" style="min-width:900px;">
                <thead class="table-dark">
                    <tr>
                        <th><a href="#" class="th-sort" @click.prevent="sortBy('name')">Name <i :class="['bi', sortIcon('name'), { idle: sortKey !== 'name' }]"></i></a></th>
                        <th><a href="#" class="th-sort" @click.prevent="sortBy('username')">Username <i :class="['bi', sortIcon('username'), { idle: sortKey !== 'username' }]"></i></a></th>
                        <th><a href="#" class="th-sort" @click.prevent="sortBy('email')">Email <i :class="['bi', sortIcon('email'), { idle: sortKey !== 'email' }]"></i></a></th>
                        <th><a href="#" class="th-sort" @click.prevent="sortBy('role')">Role <i :class="['bi', sortIcon('role'), { idle: sortKey !== 'role' }]"></i></a></th>
                        <th><a href="#" class="th-sort" @click.prevent="sortBy('status')">Status <i :class="['bi', sortIcon('status'), { idle: sortKey !== 'status' }]"></i></a></th>
                        <th><a href="#" class="th-sort" @click.prevent="sortBy('last_login')">Last Login <i :class="['bi', sortIcon('last_login'), { idle: sortKey !== 'last_login' }]"></i></a></th>
                        <th><a href="#" class="th-sort" @click.prevent="sortBy('created_by')">Created By <i :class="['bi', sortIcon('created_by'), { idle: sortKey !== 'created_by' }]"></i></a></th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="!filtered.length && !isMobile"><td colspan="8" class="text-center text-muted py-4">No users match your search.</td></tr>
                    <tr v-for="u in visible" :key="u.id" class="usr-click" title="Click to view details" @click="rowClick($event, u)">
                        <td>
                            <div class="d-flex align-items-center gap-2">
                                <div :class="['rounded-circle d-flex align-items-center justify-content-center fw-bold overflow-hidden', u.avatar_url ? 'bg-white' : 'bg-primary text-white']" :style="u.avatar_url ? 'width:34px;height:34px;font-size:0.85rem;flex-shrink:0;box-shadow:0 0 0 1px var(--card-border-strong, #cbd5e1);' : 'width:34px;height:34px;font-size:0.85rem;flex-shrink:0;'">
                                    <img v-if="u.avatar_url" :src="u.avatar_url" :alt="u.name" class="av-img" />
                                    <template v-else>{{ (u.name || '').charAt(0).toUpperCase() }}</template>
                                </div>
                                <div>
                                    <div class="fw-semibold">{{ u.name }}</div>
                                    <small v-if="u.is_me" class="text-muted">(you)</small>
                                </div>
                            </div>
                        </td>
                        <td class="text-muted">
                            {{ u.username ?? '—' }}
                            <span v-if="u.ip_count" class="badge text-bg-light border ms-1" :title="'Can only sign in from: ' + u.allowed_ips.join(', ')"><i class="bi bi-shield-lock"></i> {{ u.ip_count }} IP{{ u.ip_count === 1 ? '' : 's' }}</span>
                        </td>
                        <td class="text-muted">{{ u.email }}</td>
                        <td><span :class="['badge', u.role_is_super ? 'bg-danger' : 'bg-secondary']">{{ u.role_name }}</span></td>
                        <td>
                            <div class="d-flex align-items-center gap-2">
                                <div class="form-check form-switch mb-0">
                                    <input
                                        class="form-check-input"
                                        type="checkbox"
                                        role="switch"
                                        :checked="u.is_active"
                                        :disabled="!(u.can_manage && !u.is_me) || toggling === u.id"
                                        :title="u.is_me ? 'You cannot deactivate yourself' : (u.can_manage ? (u.is_active ? 'Click to deactivate' : 'Click to activate') : 'No permission')"
                                        :aria-label="'Active status for ' + u.name"
                                        style="cursor:pointer;"
                                        @change="toggle(u, $event)"
                                    />
                                </div>
                                <span :class="['small', 'fw-medium', u.is_active ? 'text-success' : 'text-danger']">{{ u.is_active ? 'Active' : 'Inactive' }}</span>
                            </div>
                        </td>
                        <td class="text-muted small">{{ u.last_login_at ?? '—' }}</td>
                        <td class="text-muted small">{{ u.created_by_name ?? '—' }}</td>
                        <td class="text-end usr-actions">
                            <button type="button" class="btn btn-sm btn-outline-secondary me-1" title="View details" aria-label="View details" @click="detailId = u.id">
                                <i class="bi bi-eye"></i>
                            </button>
                            <button v-if="u.can_edit" type="button" class="btn btn-sm btn-outline-primary" title="Edit" @click="openEdit(u)">
                                <i class="bi bi-pencil"></i>
                            </button>
                            <template v-if="u.can_manage && !u.is_me">
                                <button type="button" class="btn btn-sm btn-outline-danger ms-1" title="Delete" @click="destroy(u)">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </template>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <!-- Phones: empty state + "Load more" instead of a pager -->
        <div v-if="isMobile && !filtered.length" class="usr-empty"><i class="bi bi-people"></i> No users match your search.</div>
        <div v-if="isMobile && filtered.length" class="card-footer bg-transparent text-center">
            <small class="text-muted d-block mb-2">Showing {{ visible.length }} of {{ filtered.length }}</small>
            <button v-if="visible.length < filtered.length" type="button" class="btn btn-outline-primary btn-sm w-100" @click="page++">
                <i class="bi bi-arrow-down-circle"></i> Load more ({{ filtered.length - visible.length }} left)
            </button>
        </div>
        <div v-else-if="filtered.length" class="card-footer d-flex flex-wrap justify-content-between align-items-center gap-2 bg-transparent">
            <small class="text-muted">Showing {{ rangeText }}</small>
        </div>
    </div>
    <Pagination v-if="!isMobile" :page="page" :total-pages="totalPages" :total-rows="totalRows" noun="users" @go="(p) => (page = p)" />

    <DeletedPanel v-if="canWrite" :items="deletedUsers" url="/users/restore" noun="user" :detail="(i) => `${i.username} · ${i.email}`" />

    <AppModal :show="modal.open" dialog-class="modal-lg modal-dialog-centered modal-dialog-scrollable" @close="closeModal">
        <div class="modal-header">
            <h5 class="modal-title">
                <i :class="['bi', modal.user ? 'bi-person-gear' : 'bi-person-plus']"></i>
                {{ modal.user ? 'Edit User' : 'Add User' }}
            </h5>
            <button type="button" class="btn-close" aria-label="Close" @click="closeModal"></button>
        </div>
        <div class="modal-body">
            <UserForm
                :key="modal.key"
                :user="modal.user"
                :roles="rolesFor(modal.user)"
                :companies="companies"
                :default-company-id="currentCompanyId"
                :can-set-ips="canSetIps && !(modal.user && modal.user.is_me)"
                :my-ip="myIp"
                :can-change-role="modal.user ? modal.user.can_manage && !modal.user.is_me : true"
                @done="closeModal"
                @cancel="closeModal"
            />
        </div>
    </AppModal>

    <!-- User details -->
    <AppModal :show="!!detail" dialog-class="modal-dialog-centered modal-dialog-scrollable modal-lg" @close="closeDetail">
        <template v-if="detail">
            <div class="modal-header">
                <div class="d-flex align-items-center gap-3 min-w-0">
                    <div class="usr-avatar">
                        <img v-if="detail.avatar_url" :src="detail.avatar_url" :alt="detail.name" class="av-img" />
                        <template v-else>{{ (detail.name || '?').charAt(0).toUpperCase() }}</template>
                    </div>
                    <div class="min-w-0">
                        <h5 class="modal-title mb-1 text-truncate">{{ detail.name }} <small v-if="detail.is_me" class="text-muted fw-normal">(you)</small></h5>
                        <div class="d-flex flex-wrap gap-2 align-items-center">
                            <span :class="['badge', detail.role_is_super ? 'bg-danger' : 'bg-secondary']">{{ detail.role_name }}</span>
                            <span :class="['badge', detail.is_active ? 'bg-success' : 'bg-danger']">{{ detail.is_active ? 'Active' : 'Inactive' }}</span>
                        </div>
                    </div>
                </div>
                <button type="button" class="btn-close" aria-label="Close" @click="closeDetail"></button>
            </div>

            <div class="modal-body">
                <div class="inv-stats">
                    <div class="inv-stat"><span>Role</span><strong>{{ detail.role_name }}</strong></div>
                    <div class="inv-stat"><span>Status</span><strong>{{ detail.is_active ? 'Active' : 'Inactive' }}</strong></div>
                    <div class="inv-stat"><span>Last login</span><strong :title="detail.last_login_at || ''">{{ detail.last_login_at ?? 'Never' }}</strong></div>
                    <div class="inv-stat"><span>Created by</span><strong>{{ detail.created_by_name ?? '—' }}</strong></div>
                </div>

                <h6 class="detail-heading"><i class="bi bi-person-lines-fill"></i> Account</h6>
                <dl class="detail-grid mb-0">
                    <dt>Full name</dt><dd>{{ detail.name }}</dd>
                    <dt>Username</dt><dd>{{ detail.username ?? '—' }}</dd>
                    <dt>Email</dt><dd>{{ detail.email }}</dd>
                    <dt>Role</dt><dd>{{ detail.role_name }}</dd>
                    <dt>User ID</dt><dd>#{{ detail.id }}</dd>
                    <template v-if="detail.company_names?.length">
                        <dt>Companies</dt>
                        <dd class="d-flex flex-wrap gap-1">
                            <span v-for="n in detail.company_names" :key="n" class="badge text-bg-light border fw-normal"><i class="bi bi-building"></i> {{ n }}</span>
                        </dd>
                    </template>
                </dl>

                <h6 class="detail-heading mt-4"><i class="bi bi-clock-history"></i> Activity</h6>
                <dl class="detail-grid mb-0">
                    <dt>Last login</dt><dd>{{ detail.last_login_at ?? 'Never' }}</dd>
                    <dt>Created</dt><dd>{{ detail.created_at ?? '—' }}<span v-if="detail.created_by_name" class="text-muted"> · by {{ detail.created_by_name }}</span></dd>
                    <dt>Last updated</dt>
                    <dd>
                        <template v-if="detail.updated_at">{{ detail.updated_at }}<span v-if="detail.updated_by_name" class="text-muted"> · by {{ detail.updated_by_name }}</span></template>
                        <span v-else class="text-muted">Not updated yet</span>
                    </dd>
                </dl>

                <p v-if="!detail.can_edit && !detail.can_manage" class="text-muted small mt-3 mb-0"><i class="bi bi-lock"></i> You do not have permission to change this user.</p>
            </div>

            <div class="modal-footer usr-foot">
                <button v-if="detail.can_manage && !detail.is_me" type="button" class="btn btn-clear btn-sm me-auto" :disabled="toggling === detail.id" @click="destroy(detail)">
                    <i class="bi bi-trash3"></i> Delete
                </button>
                <button v-if="detail.can_manage && !detail.is_me" type="button" class="btn btn-reload" :disabled="toggling === detail.id" @click="toggle(detail)">
                    <i :class="['bi', detail.is_active ? 'bi-person-dash' : 'bi-person-check']"></i> {{ detail.is_active ? 'Deactivate' : 'Activate' }}
                </button>
                <button v-if="detail.can_edit" type="button" class="btn btn-primary" @click="editFromDetail(detail)"><i class="bi bi-pencil"></i> Edit</button>
                <button v-else type="button" class="btn btn-reload" @click="closeDetail">Close</button>
            </div>
        </template>
    </AppModal>
</template>

<style>
.usr-click { cursor: pointer; }
/* Sortable column headers. */
.th-sort { color: inherit; text-decoration: none; white-space: nowrap; }
.th-sort:hover { text-decoration: underline; }
.th-sort .bi.idle { opacity: .35; font-size: .75em; }
.usr-avatar { flex: 0 0 56px; width: 56px; height: 56px; border-radius: 50%; overflow: hidden; display: flex; align-items: center; justify-content: center; font-size: 1.4rem; font-weight: 700; color: #fff; background: linear-gradient(135deg, var(--accent), var(--accent-2)); }
.min-w-0 { min-width: 0; }
/* Filter pills: same pill look/height as the search box; accent-tinted while a filter is applied. */
.usr-bar { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
.usr-per { width: 72px; border-radius: 999px; border: 1px solid #c3cde3; box-shadow: none; }
.usr-search { position: relative; flex: 0 1 300px; min-width: 200px; }
.usr-search .form-control { border-radius: 999px; padding: .25rem .9rem .25rem 2.2rem; font-size: .875rem; border: 1px solid #c3cde3; box-shadow: none; }
.usr-search .form-control:focus { border-color: var(--accent); }
.usr-filter { position: relative; width: 150px; flex: 0 0 150px; }
.usr-filter-icon { position: absolute; left: 14px; top: 50%; transform: translateY(-50%); z-index: 1; color: #94a3b8; font-size: .9rem; pointer-events: none; }
.usr-filter .form-select { border-radius: 999px; padding: .25rem 2rem .25rem 2.2rem; font-size: .875rem; min-height: 0; font-weight: 500; border: 1px solid #c3cde3; background-color: var(--card-bg); color: var(--text-main); box-shadow: none; transition: border-color .15s, background-color .15s; }
.usr-filter .form-select:hover { border-color: #8fa3cc; }
.usr-filter .form-select:focus { border-color: var(--accent); }
.usr-filter.is-active .form-select { border-color: var(--accent); background-color: rgba(var(--accent-rgb), .08); color: var(--accent); font-weight: 600; }
.usr-filter.is-active .usr-filter-icon { color: var(--accent); }
.usr-reset { display: inline-flex; align-items: center; gap: 6px; border: 0; border-radius: 999px; padding: .32rem .8rem .32rem .65rem; font-size: .8125rem; font-weight: 600; color: var(--accent); background: rgba(var(--accent-rgb), .1); transition: background-color .15s; }
.usr-reset:hover { background: rgba(var(--accent-rgb), .2); }
.usr-reset-count { min-width: 18px; height: 18px; padding: 0 5px; border-radius: 999px; background: var(--accent); color: #fff; font-size: .7rem; line-height: 18px; text-align: center; }
.usr-fade-enter-active, .usr-fade-leave-active { transition: opacity .15s, transform .15s; }
.usr-fade-enter-from, .usr-fade-leave-to { opacity: 0; transform: scale(.94); }
@media (max-width: 768px) {
    .usr-search { flex: 1 1 100%; }
    .usr-filter { flex: 1 1 calc(50% - 5px); width: auto; }
    .usr-cols { margin-left: auto; }
}
.usr-empty { padding: 1.5rem 1rem; text-align: center; color: var(--bs-secondary-color, #6c757d); font-size: .9rem; }
.usr-empty .bi { display: block; font-size: 1.6rem; margin-bottom: .35rem; opacity: .6; }
@media (max-width: 767.98px) {
    /* Modals (details / add / edit): buttons share the row and fill the width; Delete takes its own row. */
    .usr-foot { flex-wrap: wrap; gap: 8px; }
    .usr-foot .btn { flex: 1 1 0; white-space: nowrap; margin: 0 !important; }
    .usr-foot .me-auto { flex: 1 1 100%; }
    /* Add User: compact pill, same family as the other mobile header buttons. */
    .usr-add { height: 26px; min-height: 0; padding: 0 .7rem; font-size: .72rem; font-weight: 600; border-radius: 999px; display: inline-flex; align-items: center; gap: .3rem; white-space: nowrap; }
    /* Cards: "Username" contains "name", which the global card CSS treats as the title, so it lost its label. Show it as a normal labelled field. */
    .page-content table[data-coltoggle="users"] > tbody > tr > td[data-label="Username"] { grid-column: auto !important; font-size: inherit !important; font-weight: 500 !important; letter-spacing: 0 !important; }
    .page-content table[data-coltoggle="users"] > tbody > tr > td[data-label="Username"]::before { display: block !important; }
    /* Row actions: small icon buttons on the right of the card. */
    .usr-actions { flex-direction: row !important; justify-content: flex-end; gap: .4rem; }
    .usr-actions .btn { width: 28px; height: 24px; font-size: .75rem; margin: 0 !important; padding: 0; display: inline-flex; align-items: center; justify-content: center; border-radius: 7px; }
    .usr-actions .btn .bi { font-size: .75rem; }
    .usr-actions { gap: .3rem; }
    .usr-click td:first-child [style*="width:34px"] { width: 28px !important; height: 28px !important; font-size: .75rem !important; }
    .usr-click .form-switch .form-check-input { transform: scale(.85); }
}
</style>
