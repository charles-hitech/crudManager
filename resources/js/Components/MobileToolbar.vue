<script setup>
// Phones: chip bar that shows/hides the page's Stats / Actions / Filters blocks (wrapped in <MobilePanel>).
// Desktop: the bar is hidden by CSS and the panels render exactly as before.
import { onBeforeMount } from 'vue';
import { mobilePanels, resetMobilePanels } from '@/composables/useMobilePanels.js';

defineProps({
    statsHint: { type: [String, Number], default: '' },
    actionsCount: { type: Number, default: 0 },
    filtersCount: { type: Number, default: 0 },
});

onBeforeMount(resetMobilePanels);
const toggle = (k) => { mobilePanels.open[k] = !mobilePanels.open[k]; };
</script>

<template>
    <div class="mt-bar">
        <button v-if="mobilePanels.registered.stats" type="button" :class="['mt-chip', { on: mobilePanels.open.stats }]" @click="toggle('stats')">
            <i class="bi bi-bar-chart"></i> Stats<span v-if="statsHint !== ''" class="mt-badge">{{ statsHint }}</span><i class="bi bi-chevron-down mt-caret"></i>
        </button>
        <button v-if="mobilePanels.registered.actions" type="button" :class="['mt-chip', { on: mobilePanels.open.actions }]" @click="toggle('actions')">
            <i class="bi bi-lightning-charge"></i> Actions<span v-if="actionsCount" class="mt-badge">{{ actionsCount }}</span><i class="bi bi-chevron-down mt-caret"></i>
        </button>
        <button v-if="mobilePanels.registered.filters" type="button" :class="['mt-chip', { on: mobilePanels.open.filters }]" @click="toggle('filters')">
            <i class="bi bi-funnel"></i> Filters<span v-if="filtersCount" class="mt-badge">{{ filtersCount }}</span><i class="bi bi-chevron-down mt-caret"></i>
        </button>
    </div>
</template>
