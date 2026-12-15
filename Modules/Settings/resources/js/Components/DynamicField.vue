<script setup>
import { computed, onMounted, ref } from 'vue';
import SearchSelect from '@/Components/SearchSelect.vue';
import { api } from './crudApi.js';

// One form input made from a widget column: { name, label, field_type, required, readonly, options }.
const props = defineProps({ slug: { type: String, default: '' }, col: { type: Object, required: true }, modelValue: { default: null }, error: { type: String, default: '' } });
const emit = defineEmits(['update:modelValue']);

const id = computed(() => 'crud-f-' + props.col.name);
const set = (v) => emit('update:modelValue', v);
const wide = computed(() => props.col.field_type === 'textarea' || props.col.field_type === 'json'); // takes the whole row in a 2-column form
const isDateTime = computed(() => props.col.field_type === 'datetime');
// <input autocomplete="off" type="datetime-local"> wants "YYYY-MM-DDTHH:mm", the database gives "YYYY-MM-DD HH:mm:ss".
const dtValue = computed(() => (props.modelValue ? String(props.modelValue).replace(' ', 'T').slice(0, 16) : ''));
const onDt = (e) => set(e.target.value ? e.target.value.replace('T', ' ') + ':00' : null);
const dateValue = computed(() => (props.modelValue ? String(props.modelValue).slice(0, 10) : ''));
// A column linked to another table: the options come from the server (searchable, first 50), the saved value stays selected.
const linked = computed(() => !!props.col.ref && !!props.slug);
const remote = ref([]);
let timer = null;
async function loadRemote(q = '') {
    const cur = props.modelValue ?? '';
    const r = await api(`/settings/data/${props.slug}/lookup/${props.col.name}?q=${encodeURIComponent(q)}&id=${encodeURIComponent(cur)}`);
    if (r.ok) remote.value = r.body.options ?? [];
}
const onSearch = (q) => { clearTimeout(timer); timer = setTimeout(() => loadRemote(q), 250); };
onMounted(() => { if (linked.value) loadRemote(); });
const linkedOptions = computed(() => [{ value: '', label: '-' }, ...remote.value]);
const selectOptions = computed(() => [{ value: '', label: '-' }, ...props.col.options.map((o) => ({ value: o.value, label: o.label }))]);
</script>

<template>
    <div :class="['df', { 'df-wide': wide }]">
        <label :for="id" class="df-label">{{ col.label }}<span v-if="col.required" class="df-star" title="Required">*</span></label>

        <label v-if="col.field_type === 'switch'" class="df-toggle">
            <input autocomplete="off" :id="id" type="checkbox" :checked="!!Number(modelValue)" @change="set($event.target.checked ? 1 : 0)">
            <span class="df-track"></span><span>{{ Number(modelValue) ? 'Yes' : 'No' }}</span>
        </label>
        <textarea autocomplete="off" v-else-if="col.field_type === 'textarea'" :id="id" class="df-input df-area" rows="3" :class="{ bad: error }" :value="modelValue ?? ''" @input="set($event.target.value)"></textarea>
        <textarea autocomplete="off" v-else-if="col.field_type === 'json'" :id="id" class="df-input df-area font-monospace" rows="4" spellcheck="false" :class="{ bad: error }" :value="modelValue ?? ''" @input="set($event.target.value)"></textarea>
        <SearchSelect v-else-if="linked" :id="id" :invalid="!!error" :model-value="modelValue === null || modelValue === undefined ? '' : String(modelValue)" :options="linkedOptions" search-placeholder="Type to search…" @search="onSearch" @update:model-value="set($event === '' ? null : $event)" />
        <SearchSelect v-else-if="col.field_type === 'select'" :id="id" :invalid="!!error" :model-value="modelValue ?? ''" :options="selectOptions" @update:model-value="set($event === '' ? null : $event)" />
        <input autocomplete="off" v-else-if="isDateTime" :id="id" type="datetime-local" class="df-input" :class="{ bad: error }" :value="dtValue" @input="onDt">
        <input autocomplete="off" v-else-if="col.field_type === 'date'" :id="id" type="date" class="df-input" :class="{ bad: error }" :value="dateValue" @input="set($event.target.value || null)">
        <input autocomplete="off" v-else-if="col.field_type === 'number'" :id="id" type="number" step="any" class="df-input" :class="{ bad: error }" :value="modelValue ?? ''" @input="set($event.target.value === '' ? null : $event.target.value)">
        <input autocomplete="off" v-else :id="id" type="text" class="df-input" :class="{ bad: error }" :value="modelValue ?? ''" @input="set($event.target.value)">

        <div v-if="error" class="df-err"><i class="bi bi-exclamation-circle"></i> {{ error }}</div>
    </div>
</template>

<style scoped>
.df { min-width: 0; margin-bottom: 16px; }
.df-wide { grid-column: 1 / -1; }
.df-label { display: flex; align-items: center; gap: 4px; margin-bottom: 6px; font-size: .86rem; font-weight: 600; color: var(--text-main); }
.df-star { font-size: 1.05rem; font-weight: 800; line-height: 1; color: #dc2626; }
.df-input { width: 100%; min-width: 0; height: 42px; padding: 0 12px; border: 1px solid rgba(100, 116, 139, .55); border-radius: 8px; background: var(--card-bg); color: var(--text-main); font-size: .92rem; outline: 0; transition: border-color .15s, box-shadow .15s; }
.df-area { height: auto; padding: 10px 12px; resize: vertical; line-height: 1.45; }
.df-input:hover { border-color: rgba(100, 116, 139, .85); }
.df-input:focus { border-color: var(--accent); box-shadow: 0 0 0 3px rgba(var(--accent-rgb, 37, 99, 235), .18); }
.df-input.bad { border-color: #dc2626; }
.df-err { display: flex; align-items: center; gap: 5px; margin-top: 5px; font-size: .82rem; font-weight: 500; color: #dc2626; }
.df-toggle { display: inline-flex; align-items: center; gap: 10px; height: 42px; cursor: pointer; font-size: .92rem; font-weight: 500; color: var(--text-main); }
.df-toggle input { display: none; }
.df-track { position: relative; width: 44px; height: 24px; border-radius: 999px; background: rgba(100, 116, 139, .5); transition: background .15s; }
.df-track::after { content: ''; position: absolute; top: 3px; left: 3px; width: 18px; height: 18px; border-radius: 50%; background: #fff; transition: transform .15s; }
.df-toggle input:checked + .df-track { background: var(--accent); }
.df-toggle input:checked + .df-track::after { transform: translateX(20px); }
</style>
