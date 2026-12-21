<script setup>
import { computed } from 'vue';

// Previous · 1 2 … N · Next, with "Page x of y (n total records)" below: same look as the other list pages.
const props = defineProps({
    page: { type: Number, required: true },
    totalPages: { type: Number, required: true },
    total: { type: Number, default: 0 },
});
const emit = defineEmits(['go']);

const startPage = computed(() => Math.max(1, props.page - 2));
const endPage = computed(() => Math.min(props.totalPages, props.page + 2));
const pages = computed(() => {
    const out = [];
    for (let p = startPage.value; p <= endPage.value; p++) out.push(p);
    return out;
});
const go = (p) => {
    if (p < 1 || p > props.totalPages || p === props.page) return;
    emit('go', p);
};
</script>

<template>
    <div class="mt-3">
        <ul class="pagination pagination-sm justify-content-center flex-wrap mb-2">
            <li :class="['page-item', { disabled: page <= 1 }]"><a class="page-link page-nav" href="#" @click.prevent="go(page - 1)"><i class="bi bi-chevron-left"></i> Previous</a></li>
            <template v-if="startPage > 1">
                <li class="page-item"><a class="page-link" href="#" @click.prevent="go(1)">1</a></li>
                <li v-if="startPage > 2" class="page-item disabled"><span class="page-link">…</span></li>
            </template>
            <li v-for="p in pages" :key="p" :class="['page-item', { active: p === page }]"><a class="page-link" href="#" @click.prevent="go(p)">{{ p }}</a></li>
            <template v-if="endPage < totalPages">
                <li v-if="endPage < totalPages - 1" class="page-item disabled"><span class="page-link">…</span></li>
                <li class="page-item"><a class="page-link" href="#" @click.prevent="go(totalPages)">{{ totalPages }}</a></li>
            </template>
            <li :class="['page-item', { disabled: page >= totalPages }]"><a class="page-link page-nav" href="#" @click.prevent="go(page + 1)">Next <i class="bi bi-chevron-right"></i></a></li>
        </ul>
        <div class="text-center"><small class="text-muted">Page {{ page }} of {{ totalPages }} ({{ total }} total records)</small></div>
    </div>
</template>

<style>
/* Phones: one clean row  [‹ Previous]  2 / 6  [Next ›]  (page numbers are dropped, the count sits below) */
@media (max-width: 767.98px) {
    .mon-page .pagination, .page-content .pagination.pagination-sm { flex-wrap: nowrap !important; align-items: center; justify-content: space-between !important; gap: 8px; }
    .pagination-sm .page-item:not(.active):not(:has(.page-nav)) { display: none; }
    .pagination-sm .page-item .page-link { border-radius: 10px !important; border: 1px solid rgba(100,116,139,.25); height: 34px; display: inline-flex; align-items: center; justify-content: center; gap: 4px; padding: 0 14px; font-size: .8rem; font-weight: 600; background: var(--card-bg, #fff); }
    .pagination-sm .page-item.active .page-link { min-width: 44px; padding: 0 10px; background: rgb(var(--accent-rgb, 5,150,105)); border-color: rgb(var(--accent-rgb, 5,150,105)); color: #fff; }
    .pagination-sm .page-item.disabled .page-link { opacity: .45; background: rgba(100,116,139,.08); }
}
</style>
