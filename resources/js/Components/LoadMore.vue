<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';
// "Load more" button for phones (pairs with useLoadMore). Hidden on tablets and desktops, where numbered pagination stays.
const props = defineProps({ lm: { type: Object, required: true } });

// Near the end of the list the next page loads by itself (the button stays as a fallback).
const sentinel = ref(null);
let io = null;
onMounted(() => {
    if (!('IntersectionObserver' in window) || !sentinel.value) return;
    io = new IntersectionObserver((entries) => {
        if (entries[0]?.isIntersecting && props.lm.phone?.value && props.lm.hasMore.value && !props.lm.loading.value) props.lm.loadMore();
    }, { rootMargin: '400px 0px' });
    io.observe(sentinel.value);
});
onBeforeUnmount(() => io?.disconnect());
</script>

<template>
    <div class="lm-mobile text-center my-3">
        <div ref="sentinel" class="lm-sentinel" aria-hidden="true"></div>
        <button v-if="lm.hasMore.value" type="button" class="btn btn-outline-primary w-100 py-2" :disabled="lm.loading.value" @click="lm.loadMore()">
            <span v-if="lm.loading.value" class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>
            {{ lm.loading.value ? 'Loading…' : 'Load more' }}
            <small v-if="lm.total.value" class="ms-1 opacity-75">({{ lm.count.value }} of {{ lm.total.value }})</small>
        </button>
        <small v-else-if="lm.count.value" class="text-muted">All {{ lm.total.value || lm.count.value }} loaded</small>
    </div>
</template>
