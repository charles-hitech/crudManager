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
.rp-body { display: grid; gap: 10px; }
.rp-row { padding: 10px 12px; border: 1px solid var(--card-border, rgba(128, 128, 128, .22)); border-radius: 12px; background: rgba(128, 128, 128, .04); }
.rp-body.off { opacity: .45; }
.rp-lbl { font-size: .72rem; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; color: var(--text-main, #0f172a); margin-bottom: 6px; display: flex; align-items: center; gap: 6px; }
.rp-lbl i { color: rgb(var(--accent-rgb, 5, 150, 105)); }
.rp-sum { display: inline-flex; align-items: center; margin-top: 10px; padding: 3px 12px; border-radius: 999px; background: rgba(var(--accent-rgb, 5, 150, 105), .12); color: rgb(var(--accent-rgb, 5, 150, 105)); font-size: .78rem; font-weight: 700; }
@media (max-width: 767.98px) {
    .rp-every { padding: 8px 12px; gap: 10px; margin-bottom: 10px; }
    .rp-et small { font-size: .72rem; }
    .rp-row { padding: 8px 10px; }
    .rp-body { gap: 8px; }
}
</style>
