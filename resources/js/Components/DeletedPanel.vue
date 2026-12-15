<script setup>
import { ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { confirmDialog } from '@/composables/useConfirm.js';

// Collapsible "Show deleted" list with a Restore button per soft-deleted row.
const props = defineProps({
    items: { type: Array, default: () => [] },
    url: { type: String, required: true }, // POST {id}
    noun: { type: String, default: 'item' },
    // Extra text under the name (e.g. username / email).
    detail: { type: Function, default: () => '' },
});

const open = ref(false);
const busy = ref(null);

async function restore(item) {
    const ok = await confirmDialog({ title: `Restore ${props.noun}?`, message: `Restore "${item.name}"?`, confirmText: 'Restore', tone: 'primary' });
    if (!ok) return;
    busy.value = item.id;
    router.post(props.url, { id: item.id }, { preserveScroll: true, onFinish: () => (busy.value = null) });
}
</script>

<template>
    <div v-if="items.length" class="mt-3">
        <button type="button" class="btn btn-sm btn-outline-secondary" @click="open = !open">
            <i class="bi" :class="open ? 'bi-eye-slash' : 'bi-trash3'"></i>
            {{ open ? 'Hide deleted' : 'Show deleted' }} ({{ items.length }})
        </button>
        <div v-if="open" class="card shadow-sm mt-2">
            <ul class="list-group list-group-flush">
                <li v-for="i in items" :key="i.id" class="list-group-item d-flex align-items-center justify-content-between gap-2">
                    <div>
                        <span class="fw-semibold text-decoration-line-through">{{ i.name }}</span>
                        <span v-if="detail(i)" class="text-muted small ms-2">{{ detail(i) }}</span>
                        <div class="text-muted small">Deleted {{ i.deleted_at }}<span v-if="i.deleted_by_name"> by {{ i.deleted_by_name }}</span></div>
                    </div>
                    <button type="button" class="btn btn-sm btn-outline-success" :disabled="busy === i.id" @click="restore(i)">
                        <i class="bi bi-arrow-counterclockwise"></i> Restore
                    </button>
                </li>
            </ul>
        </div>
    </div>
</template>
