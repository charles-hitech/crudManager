<script setup>
import { computed } from 'vue';
import RoleDropdown from './RoleDropdown.vue';
import UserSearch from './UserSearch.vue';

// Who receives something: everyone, OR chosen roles, OR particular users (the three add up).
// v-model = { everyone: bool, roles: [slug], users: [id] }
const props = defineProps({
    modelValue: { type: Object, required: true },
    roles: { type: Array, default: () => [] }, // [{ slug, name, company }]
    users: { type: Array, default: () => [] }, // [{ id, name, email, role }]
    disabled: Boolean,
});
const emit = defineEmits(['update:modelValue']);

const set = computed(() => ({ everyone: !!props.modelValue.everyone, roles: props.modelValue.roles ?? [], users: props.modelValue.users ?? [] }));
const update = (patch) => emit('update:modelValue', { ...set.value, ...patch });
const summary = computed(() => {
    if (set.value.everyone) return 'Every active user';
    const r = set.value.roles.length, u = set.value.users.length;
    return r || u ? [r && `${r} role${r > 1 ? 's' : ''}`, u && `${u} user${u > 1 ? 's' : ''}`].filter(Boolean).join(' + ') : 'Nobody chosen yet';
});
</script>

<template>
    <div class="rp">
        <label :class="['rp-every', { on: set.everyone }]">
            <span class="form-check form-switch m-0"><input type="checkbox" class="form-check-input" role="switch" :checked="set.everyone" :disabled="disabled" @change="update({ everyone: $event.target.checked })" /></span>
            <span class="rp-et"><b>Everyone</b><small>Every active user, whatever the role</small></span>
        </label>

        <div :class="['rp-body', { off: set.everyone }]">
            <div class="rp-row">
                <div class="rp-lbl"><i class="bi bi-people me-1"></i>Roles</div>
                <RoleDropdown :model-value="set.roles" :roles="roles" :disabled="disabled || set.everyone" @update:model-value="update({ roles: $event })" />
            </div>
            <div class="rp-row">
                <div class="rp-lbl"><i class="bi bi-person me-1"></i>Particular users</div>
                <UserSearch :model-value="set.users" :users="users" :disabled="disabled || set.everyone" @update:model-value="update({ users: $event })" />
            </div>
        </div>
        <div class="rp-sum"><i class="bi bi-check2-circle me-1"></i>{{ summary }}</div>
    </div>
</template>

<style scoped>
.rp-every { display: flex; align-items: center; gap: 12px; padding: 10px 14px; margin: 0 0 12px; border: 1px solid var(--card-border, rgba(128, 128, 128, .25)); border-radius: 12px; cursor: pointer; }
.rp-every.on { border-color: rgb(var(--accent-rgb, 5, 150, 105)); background: rgba(var(--accent-rgb, 5, 150, 105), .07); }
.rp-et { display: flex; flex-direction: column; line-height: 1.25; }
.rp-et small { color: var(--text-muted, #64748b); font-size: .78rem; }
.rp-body { display: grid; gap: 12px; }
.rp-body.off { opacity: .45; }
.rp-lbl { font-size: .72rem; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; color: var(--text-muted, #64748b); margin-bottom: 5px; }
.rp-sum { margin-top: 12px; font-size: .8rem; color: var(--text-muted, #64748b); }
</style>
