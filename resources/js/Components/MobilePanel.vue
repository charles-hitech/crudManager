<script setup>
// A block (stats / actions / filters) that collapses on phones; always visible on desktop.
import { onBeforeUnmount, onMounted } from 'vue';
import { mobilePanels } from '@/composables/useMobilePanels.js';

const props = defineProps({ kind: { type: String, required: true } }); // 'stats' | 'actions' | 'filters'

onMounted(() => { mobilePanels.registered[props.kind]++; });
onBeforeUnmount(() => { mobilePanels.registered[props.kind]--; });
</script>

<template>
    <div :class="['mt-panel', { open: mobilePanels.open[kind] }]"><slot /></div>
</template>
