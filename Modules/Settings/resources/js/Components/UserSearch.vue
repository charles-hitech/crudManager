<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

// Search users by name, email or role and pick them one by one. v-model = [userId].
const props = defineProps({
    modelValue: { type: Array, default: () => [] },
    users: { type: Array, default: () => [] }, // [{ id, name, email, role }]
    disabled: Boolean,
});
const emit = defineEmits(['update:modelValue']);

const q = ref('');
const open = ref(false);
const box = ref(null);
const byId = computed(() => new Map(props.users.map((u) => [u.id, u])));
const chosen = computed(() => props.modelValue.map((id) => byId.value.get(id) ?? { id, name: 'User #' + id, email: '', role: '' }));
const found = computed(() => {
    const s = q.value.trim().toLowerCase();
    return props.users.filter((u) => !props.modelValue.includes(u.id) && (!s || `${u.name} ${u.email} ${u.role}`.toLowerCase().includes(s))).slice(0, 8);
});
function add(u) { emit('update:modelValue', [...props.modelValue, u.id]); q.value = ''; }
function remove(id) { emit('update:modelValue', props.modelValue.filter((x) => x !== id)); }
const outside = (e) => { if (open.value && box.value && !box.value.contains(e.target)) open.value = false; };
onMounted(() => document.addEventListener('mousedown', outside));
onBeforeUnmount(() => document.removeEventListener('mousedown', outside));
</script>

<template>
    <div ref="box" class="us">
        <div class="us-search"><i class="bi bi-search"></i><input v-model="q" type="search" class="form-control form-control-sm" :disabled="disabled" placeholder="Search a user by name, email or role" @focus="open = true" @input="open = true" /></div>
        <div v-if="open && (q || found.length)" class="us-list">
            <div v-if="!found.length" class="small text-muted p-2">No user found.</div>
            <button v-for="u in found" :key="u.id" type="button" class="us-user" @click="add(u)">
                <span class="fw-semibold">{{ u.name }}</span><small class="text-muted">{{ u.email }} · {{ u.role }}</small>
            </button>
        </div>
        <div v-if="chosen.length" class="us-chips">
            <span v-for="u in chosen" :key="u.id" class="us-chip">{{ u.name }}<button v-if="!disabled" type="button" :aria-label="'Remove ' + u.name" @click="remove(u.id)">&times;</button></span>
        </div>
    </div>
</template>

<style scoped>
.us { position: relative; }
.us-search { position: relative; }
.us-search i { position: absolute; left: 12px; top: 50%; transform: translateY(-50%); opacity: .5; }
.us-search input { padding-left: 32px; }
.us-list { position: absolute; z-index: 30; left: 0; right: 0; top: 42px; padding: 4px; border: 1px solid var(--card-border, rgba(128, 128, 128, .3)); border-radius: 12px; background: var(--card-bg, #fff); box-shadow: 0 12px 30px rgba(15, 23, 42, .18); }
.us-user { display: flex; flex-direction: column; width: 100%; padding: 7px 10px; border: 0; border-radius: 8px; background: transparent; color: inherit; text-align: left; line-height: 1.25; }
.us-user:hover { background: rgba(var(--accent-rgb, 5, 150, 105), .08); }
.us-chips { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 8px; }
.us-chip { display: inline-flex; align-items: center; gap: 6px; padding: 3px 6px 3px 12px; border-radius: 999px; background: rgba(var(--accent-rgb, 5, 150, 105), .14); border: 1px solid rgb(var(--accent-rgb, 5, 150, 105)); font-size: .8rem; font-weight: 600; }
.us-chip button { border: 0; background: transparent; color: inherit; font-size: 1rem; line-height: 1; padding: 0 5px; opacity: .7; }
.us-chip button:hover { opacity: 1; }
</style>
