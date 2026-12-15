<script setup>
// The Data Studio checkbox: rounded square, accent gradient when ticked. variant: '' | 'req' (red) | 'ro' (amber).
defineProps({ modelValue: { type: [Boolean, Number], default: false }, variant: { type: String, default: '' }, disabled: Boolean, title: { type: String, default: undefined } });
const emit = defineEmits(['update:modelValue']);
</script>

<template>
    <input type="checkbox" :class="['ds-chk', variant && 'ds-chk-' + variant]" :checked="!!modelValue" :disabled="disabled" :title="title" @change="emit('update:modelValue', $event.target.checked)">
</template>

<style scoped>
.ds-chk { appearance: none; -webkit-appearance: none; display: inline-grid; place-content: center; flex: none; box-sizing: border-box; width: 20px; height: 20px; min-width: 20px; margin: 0 4px 0 0; vertical-align: middle; cursor: pointer; border: 1.5px solid rgba(100, 116, 139, .6); border-radius: 5px; background: var(--card-bg); transition: background .12s, border-color .12s; }
.ds-chk::after { content: ''; width: 10px; height: 5px; margin-top: -2px; border-left: 2.5px solid #fff; border-bottom: 2.5px solid #fff; transform: rotate(-45deg) scale(0); transition: transform .1s; }
.ds-chk:hover:not(:disabled) { border-color: var(--accent); }
.ds-chk:checked { border-color: var(--accent); background: var(--accent); }
.ds-chk:checked::after { transform: rotate(-45deg) scale(1); }
.ds-chk-req:checked { border-color: #e11d48; background: #e11d48; }
.ds-chk-ro:checked { border-color: #d97706; background: #d97706; }
.ds-chk-enc:checked { border-color: #7c3aed; background: #7c3aed; }
.ds-chk:focus-visible { outline: 2px solid rgba(var(--accent-rgb, 37, 99, 235), .5); outline-offset: 2px; }
.ds-chk:disabled { opacity: .4; cursor: not-allowed; }
</style>
