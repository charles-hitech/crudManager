<script setup>
// Searchable single-select dropdown (Bootstrap styling, no extra dependencies).
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';

const props = defineProps({
    modelValue: { type: [String, Number], default: '' },
    options: { type: Array, default: () => [] }, // [{ value, label }]
    placeholder: { type: String, default: 'Select…' },
    searchPlaceholder: { type: String, default: 'Search…' },
    disabled: Boolean,
    invalid: Boolean,
    small: Boolean,
    id: { type: String, default: undefined },
});
const emit = defineEmits(['update:modelValue', 'search']); // 'search' = the typed text, for lists that load their options from the server

const root = ref(null);
const searchEl = ref(null);
const open = ref(false);
const query = ref('');
const active = ref(0);

const selected = computed(() => props.options.find((o) => o.value === props.modelValue));
const filtered = computed(() => {
    const q = query.value.trim().toLowerCase();
    return q ? props.options.filter((o) => String(o.label).toLowerCase().includes(q)) : props.options;
});

async function toggle() {
    if (props.disabled) return;
    open.value = !open.value;
    if (open.value) {
        query.value = '';
        active.value = Math.max(0, filtered.value.findIndex((o) => o.value === props.modelValue));
        await nextTick();
        searchEl.value?.focus();
    }
}

function choose(option) {
    emit('update:modelValue', option.value);
    open.value = false;
}

function onKey(e) {
    if (e.key === 'ArrowDown') {
        e.preventDefault();
        active.value = Math.min(active.value + 1, filtered.value.length - 1);
    } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        active.value = Math.max(active.value - 1, 0);
    } else if (e.key === 'Enter') {
        e.preventDefault();
        if (filtered.value[active.value]) choose(filtered.value[active.value]);
    } else if (e.key === 'Escape') {
        e.stopPropagation();
        open.value = false;
    }
}

function onDocClick(e) {
    if (root.value && !root.value.contains(e.target)) open.value = false;
}
onMounted(() => document.addEventListener('mousedown', onDocClick));
onBeforeUnmount(() => document.removeEventListener('mousedown', onDocClick));
</script>

<template>
    <div ref="root" class="position-relative">
        <button
            :id="id"
            type="button"
            class="form-select text-start"
            :class="{ 'is-invalid': invalid, 'form-select-sm': small }"
            :disabled="disabled"
            aria-haspopup="listbox"
            :aria-expanded="open"
            @click="toggle"
        >
            <span v-if="selected">{{ selected.label }}</span>
            <span v-else class="text-muted">{{ placeholder }}</span>
        </button>

        <div v-if="open" class="dd-panel">
            <div class="dd-search">
                <input ref="searchEl" v-model="query" type="search" class="form-control form-control-sm" :placeholder="searchPlaceholder" autocomplete="off" @keydown="onKey" @input="active = 0; emit('search', query)" />
            </div>
            <ul class="dd-list" role="listbox">
                <li v-if="!filtered.length" class="dd-empty"><slot name="empty" :query="query.trim()" :close="() => (open = false)">No results</slot></li>
                <li
                    v-for="(o, i) in filtered"
                    :key="o.value"
                    role="option"
                    :aria-selected="o.value === modelValue"
                    class="dd-opt"
                    :class="{ 'is-active': i === active, 'is-selected': o.value === modelValue }"
                    @mousedown.prevent="choose(o)"
                    @mousemove="active = i"
                >
                    <span>{{ o.label }}</span>
                    <i v-if="o.value === modelValue" class="bi bi-check-lg dd-check"></i>
                </li>
            </ul>
        </div>
    </div>
</template>
