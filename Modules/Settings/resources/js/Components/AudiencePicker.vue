<script setup>
import { computed } from 'vue';
import RoleDropdown from './RoleDropdown.vue';
import UserSearch from './UserSearch.vue';

// "Send to" picker: Everyone, or chosen roles (dropdown with search), or chosen users (search box).
// v-model: { audience: 'all' | 'roles' | 'users', roles: [slug], user_ids: [id] }
const props = defineProps({
    modelValue: { type: Object, required: true },
    roles: { type: Array, default: () => [] }, // [{ slug, name, company }]
    users: { type: Array, default: () => [] }, // [{ id, name, email, role }]
    disabled: Boolean,
});
const emit = defineEmits(['update:modelValue']);

const v = computed(() => props.modelValue);
const set = (patch) => emit('update:modelValue', { ...props.modelValue, ...patch });

const MODES = [
    { key: 'all', label: 'Everyone', icon: 'bi-globe2' },
    { key: 'roles', label: 'Roles', icon: 'bi-people' },
    { key: 'users', label: 'Users', icon: 'bi-person' },
];

</script>

<template>
    <div class="ap">
        <div class="ap-seg" role="radiogroup" aria-label="Send to">
            <button v-for="m in MODES" :key="m.key" type="button" role="radio" :aria-checked="v.audience === m.key" :disabled="disabled" :class="['ap-opt', { on: v.audience === m.key }]" @click="set({ audience: m.key })">
                <i :class="['bi', m.icon]"></i>{{ m.label }}
            </button>
        </div>

        <p v-if="v.audience === 'all'" class="ap-hint"><i class="bi bi-info-circle me-1"></i>Every active user gets it in the bell; devices with push on also get a popup.</p>

        <div v-else-if="v.audience === 'roles'" class="ap-field"><RoleDropdown :model-value="v.roles" :roles="roles" :disabled="disabled" @update:model-value="set({ roles: $event })" /></div>
        <div v-else class="ap-field"><UserSearch :model-value="v.user_ids" :users="users" :disabled="disabled" @update:model-value="set({ user_ids: $event })" /></div>
    </div>
</template>

<style scoped>
.ap-seg { display: inline-flex; gap: 4px; padding: 4px; border-radius: 12px; background: rgba(128, 128, 128, .12); }
.ap-opt { display: inline-flex; align-items: center; gap: 6px; padding: 7px 14px; border: 0; border-radius: 9px; background: transparent; color: inherit; font-size: .86rem; font-weight: 600; opacity: .75; }
.ap-opt.on { opacity: 1; background: var(--card-bg, #fff); color: rgb(var(--accent-rgb, 5, 150, 105)); box-shadow: 0 1px 4px rgba(15, 23, 42, .12); }
.ap-hint { margin: 10px 2px 0; font-size: .82rem; color: var(--text-muted, #64748b); }
.ap-field { position: relative; margin-top: 10px; }
</style>
