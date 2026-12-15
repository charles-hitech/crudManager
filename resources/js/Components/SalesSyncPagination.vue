<script setup>
import { computed } from 'vue';

const props = defineProps({
    page: { type: Number, required: true },
    totalPages: { type: Number, required: true },
    totalRows: { type: Number, required: true },
    noun: { type: String, default: 'records' },
});
const emit = defineEmits(['go']);

const sp = computed(() => Math.max(1, props.page - 3));
const ep = computed(() => Math.min(props.totalPages, props.page + 3));
const mid = computed(() => {
    const out = [];
    for (let p = sp.value; p <= ep.value; p++) out.push(p);
    return out;
});
</script>

<template>
    <nav v-if="totalPages > 1" class="mt-3">
        <ul class="pagination pagination-sm justify-content-center">
            <li :class="['page-item', { disabled: page <= 1 }]">
                <a class="page-link page-nav" href="#" @click.prevent="page > 1 && emit('go', page - 1)"><i class="bi bi-chevron-left"></i> Previous</a>
            </li>
            <template v-if="sp > 1">
                <li class="page-item"><a class="page-link" href="#" @click.prevent="emit('go', 1)">1</a></li>
                <li v-if="sp > 2" class="page-item disabled"><span class="page-link">…</span></li>
            </template>
            <li v-for="p in mid" :key="p" :class="['page-item', { active: p === page }]">
                <a class="page-link" href="#" @click.prevent="emit('go', p)">{{ p }}</a>
            </li>
            <template v-if="ep < totalPages">
                <li v-if="ep < totalPages - 1" class="page-item disabled"><span class="page-link">…</span></li>
                <li class="page-item"><a class="page-link" href="#" @click.prevent="emit('go', totalPages)">{{ totalPages }}</a></li>
            </template>
            <li :class="['page-item', { disabled: page >= totalPages }]">
                <a class="page-link page-nav" href="#" @click.prevent="page < totalPages && emit('go', page + 1)">Next <i class="bi bi-chevron-right"></i></a>
            </li>
        </ul>
        <p class="text-center mb-0"><small class="text-muted">Page {{ page }} of {{ totalPages }} ({{ totalRows }} {{ noun }})</small></p>
    </nav>
</template>
