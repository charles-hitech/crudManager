<script setup>
// Bootstrap pagination (window of +-3 pages). Emits "go" with the page number.
// alwaysShow: render disabled Previous/Next (records style) instead of hiding them.
import { computed } from 'vue';

const props = defineProps({
    page: { type: Number, required: true },
    totalPages: { type: Number, required: true },
    prevLabel: { type: String, default: '<i class="bi bi-chevron-left"></i> Previous' },
    nextLabel: { type: String, default: 'Next <i class="bi bi-chevron-right"></i>' },
    alwaysShow: { type: Boolean, default: false },
    small: { type: Boolean, default: true },
});
defineEmits(['go']);

const pages = computed(() => {
    const out = [];
    for (let p = Math.max(1, props.page - 3); p <= Math.min(props.totalPages, props.page + 3); p++) out.push(p);
    return out;
});
</script>

<template>
    <nav>
        <ul :class="['pagination', small ? 'pagination-sm' : '', small ? 'mb-0' : '', 'justify-content-center']">
            <li v-if="alwaysShow || page > 1" :class="['page-item', { disabled: page <= 1 }]">
                <a class="page-link page-nav" href="#" @click.prevent="page > 1 && $emit('go', page - 1)" v-html="prevLabel"></a>
            </li>
            <li v-for="p in pages" :key="p" :class="['page-item', { active: p === page }]">
                <a class="page-link" href="#" @click.prevent="$emit('go', p)">{{ p }}</a>
            </li>
            <li v-if="alwaysShow || page < totalPages" :class="['page-item', { disabled: page >= totalPages }]">
                <a class="page-link page-nav" href="#" @click.prevent="page < totalPages && $emit('go', page + 1)" v-html="nextLabel"></a>
            </li>
        </ul>
    </nav>
</template>
