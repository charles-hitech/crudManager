<script setup>
import { computed } from 'vue';

// Badge for a status value. `values` is the widget's status list [{ value, label, color }].
const props = defineProps({ value: { type: [String, Number], default: null }, values: { type: Array, default: () => [] } });
const hit = computed(() => props.values.find((v) => String(v.value) === String(props.value)));
</script>

<template>
    <span v-if="value === null || value === ''" class="text-muted">-</span>
    <span v-else :class="['badge', 'bg-' + (hit?.color ?? 'secondary')]">{{ hit?.label ?? value }}</span>
</template>
