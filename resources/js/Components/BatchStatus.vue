<script setup>
import { computed } from 'vue';
// Read-only "how far has this sync come" line (from App\Support\BatchProgress): { text, tone, title }.
const props = defineProps({ progress: { type: Object, default: null } });
const icon = computed(() => ({ ok: 'bi-check-circle', warn: 'bi-hourglass-split', bad: 'bi-exclamation-circle' })[props.progress?.tone] ?? 'bi-clock-history');
</script>

<template>
    <div v-if="progress" class="batch-progress" :class="'tone-' + progress.tone" :title="progress.title || null"><i :class="['bi', icon]"></i> {{ progress.text }}</div>
</template>
