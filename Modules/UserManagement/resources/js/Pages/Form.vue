<script setup>
// "My Profile" / direct edit page. Add/Edit from the Users list uses a modal instead.
import { Link, router, Head } from '@inertiajs/vue3';
import UserForm from '@/Components/UserForm.vue';

defineProps({
    pageTitle: String,
    editing: Object,
    roles: Array,
    canChangeRole: Boolean,
    companies: { type: Array, default: () => [] },
    canSetIps: { type: Boolean, default: false },
    myIp: { type: String, default: null },
});
</script>

<template>
    <Head title="Edit User" />

    <div class="row justify-content-center">
        <div class="col-lg-6 col-md-8">
            <div class="d-flex align-items-center gap-3 mb-4">
                <Link href="/" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left"></i></Link>
                <h2 class="mb-0"><i class="bi bi-person-gear"></i> Edit User</h2>
            </div>

            <UserForm card class="shadow-sm" :user="editing" :roles="roles" :can-change-role="canChangeRole" :companies="companies" :can-set-ips="canSetIps" :my-ip="myIp" @cancel="router.visit('/')" />
        </div>
    </div>
</template>
