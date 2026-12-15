<script setup>
import { computed } from 'vue';
import { fmtMs, speedClass } from '@/composables/useTimed.js';

// "⏱ 842 ms" badge on its own line, placed right above the result of a test / check. Shows nothing without a time.
const props = defineProps({ ms: { type: Number, default: null }, inline: Boolean });
const known = computed(() => typeof props.ms === 'number' && Number.isFinite(props.ms));
</script>

<template>
    <span v-if="known && inline" :class="['rt-badge', 'rt-' + speedClass(ms)]" title="Time this request took (your browser to the server and back)"><i class="bi bi-stopwatch"></i> {{ fmtMs(ms) }}</span>
    <div v-else-if="known" class="rt-line">
        <span :class="['rt-badge', 'rt-' + speedClass(ms)]" title="Time this request took (your browser to the server and back)"><i class="bi bi-stopwatch"></i> {{ fmtMs(ms) }}</span>
    </div>
</template>

<style scoped>
.rt-line { margin: 10px 0 4px; }
.rt-badge { display: inline-flex; align-items: center; gap: 5px; padding: 2px 10px; border-radius: 999px; font-size: .75rem; font-weight: 600; font-variant-numeric: tabular-nums; border: 1px solid transparent; }
.rt-fast { background: rgba(22, 163, 74, .12); color: #15803d; border-color: rgba(22, 163, 74, .3); }
.rt-ok { background: rgba(245, 158, 11, .14); color: #b45309; border-color: rgba(245, 158, 11, .35); }
.rt-slow { background: rgba(220, 38, 38, .12); color: #b91c1c; border-color: rgba(220, 38, 38, .3); }
[data-bs-theme="dark"] .rt-fast { color: #4ade80; }
[data-bs-theme="dark"] .rt-ok { color: #fbbf24; }
[data-bs-theme="dark"] .rt-slow { color: #f87171; }
</style>
