<script setup>
// One-click Yes/No switch for the list. busy = request running (shows a spinner and ignores clicks).
import { nextTick } from 'vue';
const props = defineProps({ modelValue: { type: [Boolean, Number], default: false }, busy: Boolean, disabled: Boolean, title: { type: String, default: undefined } });
const emit = defineEmits(['update:modelValue']);
// The switch always shows the real value: if the parent asks first ("Are you sure?") and says no, it flips back.
function onChange(e) {
    const el = e.target;
    emit('update:modelValue', el.checked);
    nextTick(() => { el.checked = !!props.modelValue; });
}
</script>

<template>
    <label :class="['dt', { busy, disabled }]" :title="title">
        <input type="checkbox" :checked="!!modelValue" :disabled="disabled || busy" @change="onChange">
        <span class="dt-track"><span class="dt-knob"></span></span>
    </label>
</template>

<style scoped>
.dt { position: relative; display: inline-block; cursor: pointer; vertical-align: middle; }
.dt input { position: absolute; opacity: 0; pointer-events: none; }
.dt-track { display: block; width: 38px; height: 22px; padding: 3px; border-radius: 999px; background: rgba(100, 116, 139, .35); transition: background .15s; }
.dt-knob { display: block; width: 16px; height: 16px; border-radius: 50%; background: #fff; box-shadow: 0 1px 3px rgba(15, 23, 42, .3); transition: transform .15s; }
.dt input:checked + .dt-track { background: linear-gradient(135deg, var(--accent), var(--accent-2, var(--accent))); }
.dt input:checked + .dt-track .dt-knob { transform: translateX(16px); }
.dt input:focus-visible + .dt-track { box-shadow: 0 0 0 4px rgba(var(--accent-rgb, 37, 99, 235), .25); }
.dt.busy { cursor: progress; opacity: .6; }
.dt.disabled { cursor: not-allowed; opacity: .45; }
</style>
