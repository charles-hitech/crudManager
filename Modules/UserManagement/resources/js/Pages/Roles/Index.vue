<script setup>
import PageTitle from '@/Components/PageTitle.vue';
import { confirmDialog } from '@/composables/useConfirm.js';
import { ref } from 'vue';
import { router, Head } from '@inertiajs/vue3';
import AppModal from '@/Components/AppModal.vue';
import RoleForm from '@/Components/RoleForm.vue';
import DeletedPanel from '@/Components/DeletedPanel.vue';

defineProps({ pageTitle: String, roles: Array, canWrite: Boolean, sections: Array, companyName: String, deletedRoles: { type: Array, default: () => [] } });

const modal = ref({ open: false, role: null, key: 0 });
function openCreate() { modal.value = { open: true, role: null, key: modal.value.key + 1 }; }
function openEdit(r) { modal.value = { open: true, role: r, key: modal.value.key + 1 }; }
function closeModal() { modal.value.open = false; }

async function destroy(r) {
    const ok = await confirmDialog({ title: 'Delete role?', message: `Delete role "${r.name}"? It can be restored later.`, confirmText: 'Delete', tone: 'danger' });
    if (!ok) return;
    router.post('/roles/delete', { id: r.id }, { preserveScroll: true });
}
</script>

<template>

    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-4">
        <div>
            <PageTitle class="mb-0" />
            <p class="text-muted mb-0 mt-1">Create roles and choose what each role can see and change in every menu.<span v-if="companyName"> Roles for <strong>{{ companyName }}</strong>.</span></p>
        </div>
        <button v-if="canWrite" type="button" class="btn btn-primary" @click="openCreate">
            <i class="bi bi-plus-lg"></i> Add Role
        </button>
    </div>

    <div class="card shadow-sm">
        <div class="card-body p-0 table-responsive">
            <table class="table table-hover align-middle mb-0" style="min-width:720px;">
                <thead class="table-dark">
                    <tr>
                        <th>Role</th>
                        <th>Description</th>
                        <th class="text-center">Users</th>
                        <th>Status</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="r in roles" :key="r.id">
                        <td>
                            <span class="fw-semibold">{{ r.name }}</span>
                            <span v-if="r.is_super" class="badge bg-danger ms-2">Full access</span>
                            <span v-else-if="r.is_system" class="badge bg-secondary ms-2">Built-in</span>
                        </td>
                        <td class="text-muted">{{ r.description || '—' }}</td>
                        <td class="text-center">{{ r.users_count }}</td>
                        <td>
                            <span v-if="r.is_active" class="badge bg-success-subtle text-success border border-success-subtle">Active</span>
                            <span v-else class="badge bg-danger-subtle text-danger border border-danger-subtle">Inactive</span>
                        </td>
                        <td class="text-end">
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
                </tbody>
            </table>
        </div>
    </div>

    <DeletedPanel v-if="canWrite" :items="deletedRoles" url="/roles/restore" noun="role" :detail="(i) => i.description || ''" />

    <AppModal :show="modal.open" dialog-class="modal-xl modal-dialog-centered modal-dialog-scrollable" @close="closeModal">
        <div class="modal-header">
            <h5 class="modal-title"><i class="bi bi-shield-lock"></i> {{ modal.role ? 'Edit Role' : 'Create Role' }}</h5>
            <button type="button" class="btn-close" aria-label="Close" @click="closeModal"></button>
        </div>
        <RoleForm :key="modal.key" :role="modal.role" :sections="sections" :permissions="modal.role?.permissions ?? {}" @done="closeModal" @cancel="closeModal" />
    </AppModal>
</template>
