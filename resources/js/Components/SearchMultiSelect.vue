<script setup>
// Searchable multi-select dropdown (Bootstrap styling, no extra dependencies). Selected items show as chips.
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';

const props = defineProps({
    modelValue: { type: Array, default: () => [] },
    options: { type: Array, default: () => [] }, // [{ value, label, badge? }]
    placeholder: { type: String, default: 'Select…' },
    searchPlaceholder: { type: String, default: 'Search…' },
    invalid: Boolean,
    id: { type: String, default: undefined },
});
const emit = defineEmits(['update:modelValue']);

const root = ref(null);
const searchEl = ref(null);
const open = ref(false);
const query = ref('');

const selected = computed(() => props.options.filter((o) => props.modelValue.includes(o.value)));
const filtered = computed(() => {
    const q = query.value.trim().toLowerCase();
    return q ? props.options.filter((o) => String(o.label).toLowerCase().includes(q)) : props.options;
});
const allSelected = computed(() => props.options.length > 0 && props.modelValue.length === props.options.length);

async function toggleOpen() {
    open.value = !open.value;
    if (open.value) {
        query.value = '';
        await nextTick();
        searchEl.value?.focus();
    }
}

function toggleValue(v) {
    emit('update:modelValue', props.modelValue.includes(v) ? props.modelValue.filter((x) => x !== v) : [...props.modelValue, v]);
}

function toggleAll() {
    emit('update:modelValue', allSelected.value ? [] : props.options.map((o) => o.value));
}

function onDocClick(e) {
    if (root.value && !root.value.contains(e.target)) open.value = false;
}
onMounted(() => document.addEventListener('mousedown', onDocClick));
onBeforeUnmount(() => document.removeEventListener('mousedown', onDocClick));
</script>

<template>
    <div ref="root" class="position-relative">
        <div
            :id="id"
            class="form-select d-flex flex-wrap gap-1 align-items-center text-start"
            :class="{ 'is-invalid': invalid }"
            role="combobox"
            tabindex="0"
            :aria-expanded="open"
            style="min-height: 38px; height: auto; cursor: pointer"
            @click="toggleOpen"
            @keydown.enter.prevent="toggleOpen"
            @keydown.esc.stop="open = false"
        >
            <span v-if="!selected.length" class="text-muted">{{ placeholder }}</span>
            <span v-for="o in selected" :key="o.value" class="badge text-bg-light border d-inline-flex align-items-center gap-1 fw-normal">
                {{ o.label }}
                <i class="bi bi-x" style="cursor: pointer" @click.stop="toggleValue(o.value)"></i>
            </span>
        </div>

        <div v-if="open" class="dd-panel">
            <div class="dd-search">
                <input ref="searchEl" v-model="query" type="search" class="form-control form-control-sm" :placeholder="searchPlaceholder" autocomplete="off" @keydown.esc.stop="open = false" @keydown.enter.prevent />
                <a href="#" class="small text-nowrap" @click.prevent="toggleAll">{{ allSelected ? 'Clear all' : 'Select all' }}</a>
            </div>
            <ul class="dd-list" role="listbox" aria-multiselectable="true">
                <li v-if="!filtered.length" class="dd-empty">No results</li>
                <li
                    v-for="o in filtered"
                    :key="o.value"
                    role="option"
                    :aria-selected="modelValue.includes(o.value)"
                    class="dd-opt"
                    @mousedown.prevent="toggleValue(o.value)"
                >
                    <input type="checkbox" class="form-check-input m-0" :checked="modelValue.includes(o.value)" tabindex="-1" @click.prevent />
                    <span class="flex-grow-1" :class="{ 'fw-semibold': modelValue.includes(o.value) }">{{ o.label }}</span>
                    <span v-if="o.badge" class="badge text-bg-light border">{{ o.badge }}</span>
                </li>
            </ul>
        </div>
    </div>
</template>

