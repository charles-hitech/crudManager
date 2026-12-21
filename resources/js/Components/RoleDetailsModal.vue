<script setup>
// Read-only "Role details": who the role is for and exactly which menus it can open (Read) or change (Write),
// grouped like the role form (section → Pull / Push blocks). Used by the Roles page.
import { computed, reactive, ref, watch } from 'vue';
import { subGroups } from '@/navGroups.js';

const props = defineProps({
    role: { type: Object, default: null },
    sections: { type: Array, default: () => [] }, // [{ name, items: [{ menu_key, label, icon }] }]
});
const emit = defineEmits(['close', 'edit']);

const search = ref('');
const access = ref('granted'); // granted | read | write | none | all
const sectionFilter = ref('');   // '' = every section
const closed = reactive({});     // section name -> true when collapsed
watch(() => props.role?.id, () => { search.value = ''; access.value = 'granted'; sectionFilter.value = ''; Object.keys(closed).forEach((k) => delete closed[k]); });

const level = (key) => (props.role?.is_super ? 'write' : props.role?.permissions?.[key] ?? 'none');
const LEVELS = {
    none: { label: 'No access', icon: 'dash-circle' },
    read: { label: 'Read', icon: 'eye' },
    write: { label: 'Read & write', icon: 'pencil-square' },
};
const ACCESS_OPTIONS = [
    { key: 'granted', label: 'Can use', icon: 'check2-circle' },
    { key: 'read', label: 'Read only', icon: 'eye' },
    { key: 'write', label: 'Read & write', icon: 'pencil-square' },
    { key: 'none', label: 'No access', icon: 'slash-circle' },
    { key: 'all', label: 'All', icon: 'list-ul' },
];

const all = computed(() => props.sections.flatMap((s) => s.items));
const total = computed(() => all.value.length);
const readCount = computed(() => all.value.filter((i) => level(i.menu_key) !== 'none').length);
const writeCount = computed(() => all.value.filter((i) => level(i.menu_key) === 'write').length);
const countFor = (key) => all.value.filter((i) => (key === 'all' ? true : key === 'granted' ? level(i.menu_key) !== 'none' : level(i.menu_key) === key)).length;
const pct = (n) => (total.value ? Math.round((n / total.value) * 100) : 0);

function matches(i) {
    const l = level(i.menu_key);
    if (access.value === 'granted' && l === 'none') return false;
    if (['read', 'write', 'none'].includes(access.value) && l !== access.value) return false;
    const q = search.value.trim().toLowerCase();
    return !q || i.label.toLowerCase().includes(q);
}

// [{ name, granted, total, shown, groups: [{ name, tone, icon, items }] }] — only sections that still have a match.
const view = computed(() => props.sections
    .filter((s) => !sectionFilter.value || s.name === sectionFilter.value)
    .map((s) => {
        const groups = (subGroups(s.name, s.items) ?? [{ name: null, tone: 'other', icon: 'folder2', items: s.items }])
            .map((g) => ({ ...g, items: g.items.filter(matches) }))
            .filter((g) => g.items.length);
        return { name: s.name, groups, granted: s.items.filter((i) => level(i.menu_key) !== 'none').length, total: s.items.length, shown: groups.reduce((n, g) => n + g.items.length, 0) };
    })
    .filter((s) => s.groups.length));
const shownTotal = computed(() => view.value.reduce((n, s) => n + s.shown, 0));
const filtered = computed(() => access.value !== 'granted' || !!search.value.trim() || !!sectionFilter.value);
function resetFilters() { search.value = ''; access.value = 'granted'; sectionFilter.value = ''; }
</script>

<template>
    <div v-if="role" class="d-flex flex-column" style="min-height: 0;">
        <div class="modal-header rd-head">
            <div class="d-flex align-items-center gap-3 min-w-0">
                <span class="rd-icon"><i class="bi bi-shield-lock"></i></span>
                <div class="min-w-0">
                    <h5 class="modal-title mb-0 text-truncate">
                        {{ role.name }}
                        <span v-if="role.is_super" class="badge bg-danger ms-1 align-middle">Full access</span>
                        <span v-else-if="role.is_system" class="badge bg-secondary ms-1 align-middle">Built-in</span>
                    </h5>
                    <div class="small text-muted text-truncate">{{ role.description || 'No description' }}</div>
                </div>
            </div>
            <button type="button" class="btn-close" aria-label="Close" @click="emit('close')"></button>
        </div>

        <div class="modal-body">
            <div class="rd-stats mb-3">
                <div class="rd-stat"><span>Status</span><b :class="role.is_active ? 'text-success' : 'text-danger'"><i :class="['bi me-1', role.is_active ? 'bi-check-circle-fill' : 'bi-x-circle-fill']"></i>{{ role.is_active ? 'Active' : 'Inactive' }}</b></div>
                <div class="rd-stat"><span>Users</span><b>{{ role.users_count }}</b></div>
                <div class="rd-stat"><span>Can open</span><b>{{ readCount }} <small>/ {{ total }}</small></b><i class="rd-bar"><i class="rd-bar-fill read" :style="{ width: pct(readCount) + '%' }"></i></i></div>
                <div class="rd-stat"><span>Can change</span><b>{{ writeCount }} <small>/ {{ total }}</small></b><i class="rd-bar"><i class="rd-bar-fill write" :style="{ width: pct(writeCount) + '%' }"></i></i></div>
            </div>

            <div v-if="role.is_super" class="alert alert-info mb-0"><i class="bi bi-info-circle"></i> This role has full access to everything, so its menus are not restricted.</div>

            <template v-else>
                <!-- Filters: plain tabs for the access level, then search + section -->
                <div class="rd-tabs mb-3" role="tablist" aria-label="Access level">
                    <button v-for="o in ACCESS_OPTIONS" :key="o.key" type="button" role="tab" :aria-selected="access === o.key" :class="['rd-tab', { on: access === o.key }]" @click="access = o.key">
                        {{ o.label }} <span class="rd-n">{{ countFor(o.key) }}</span>
                    </button>
                </div>
                <div class="rd-filters mb-3">
                    <div class="rd-search">
                        <i class="bi bi-search"></i>
                        <input v-model="search" type="text" placeholder="Search menus…" autocomplete="off" />
                        <button v-if="search" type="button" class="rd-clear" title="Clear" @click="search = ''"><i class="bi bi-x-lg"></i></button>
                    </div>
                    <select v-model="sectionFilter" class="rd-select" aria-label="Section">
                        <option value="">All sections</option>
                        <option v-for="s in sections" :key="s.name" :value="s.name">{{ s.name }}</option>
                    </select>
                </div>

                <div class="rd-result small text-muted mb-2">
                    Showing <b>{{ shownTotal }}</b> of {{ total }} menus
                    <button v-if="filtered" type="button" class="btn btn-link btn-sm p-0 ms-2 align-baseline" @click="resetFilters">Reset filters</button>
                </div>

                <div v-if="!view.length" class="rd-empty">
                    <i class="bi bi-inbox"></i>
                    <div>{{ access === 'granted' && !search && !sectionFilter ? 'This role cannot open any menu yet.' : 'No menus match these filters.' }}</div>
                    <button v-if="filtered" type="button" class="btn btn-sm btn-outline-secondary mt-2" @click="resetFilters">Reset filters</button>
                </div>

                <div v-for="s in view" :key="s.name" class="rd-section">
                    <button type="button" class="rd-sec-head" @click="closed[s.name] = !closed[s.name]">
                        <i :class="['bi', closed[s.name] ? 'bi-chevron-right' : 'bi-chevron-down']"></i>
                        <span class="rd-sec-name"><i class="bi bi-folder2"></i> {{ s.name }}</span>
                        <span class="rd-sec-count" :class="{ full: s.granted === s.total, none: !s.granted }">{{ s.granted }} / {{ s.total }} allowed</span>
                    </button>
                    <div v-show="!closed[s.name]">
                        <div v-for="g in s.groups" :key="g.name ?? 'all'" class="rd-group" :class="g.name ? 'tone-' + g.tone : ''">
                            <div v-if="g.name" class="rd-group-head"><i :class="['bi', 'bi-' + g.icon]"></i> {{ g.name }} <span>{{ g.items.length }}</span></div>
                            <div class="rd-grid">
                                <div v-for="i in g.items" :key="i.menu_key" class="rd-item" :class="'lv-' + level(i.menu_key)">
                                    <i :class="['bi', 'bi-' + i.icon, 'rd-item-icon']"></i>
                                    <span class="rd-item-name" :title="i.label">{{ i.label }}</span>
                                    <span class="rd-level"><i :class="['bi', 'bi-' + LEVELS[level(i.menu_key)].icon]"></i> {{ LEVELS[level(i.menu_key)].label }}</span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </template>
        </div>

        <div class="modal-footer">
            <button type="button" class="btn btn-outline-secondary" @click="emit('close')">Close</button>
            <button v-if="role.can_edit" type="button" class="btn btn-primary" @click="emit('edit', role)"><i class="bi bi-pencil"></i> Edit role</button>
        </div>
    </div>
</template>

<style scoped>
.min-w-0 { min-width: 0; }
.rd-head { background: linear-gradient(135deg, rgba(var(--accent-rgb, 5, 150, 105), 0.12), transparent 70%); }
.rd-icon { display: inline-flex; align-items: center; justify-content: center; width: 42px; height: 42px; border-radius: 12px; font-size: 1.2rem; color: #fff; background: var(--accent, #059669); flex: none; }

.rd-stats { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 0.6rem; }
.rd-stat { display: flex; flex-direction: column; gap: 0.15rem; padding: 0.6rem 0.85rem; border: 1px solid var(--bs-border-color); border-radius: 12px; background: var(--bs-body-bg); }
.rd-stat > span { font-size: 0.68rem; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase; color: var(--bs-secondary-color); }
.rd-stat > b { font-size: 1.15rem; line-height: 1.2; }
.rd-stat > b small { font-size: 0.8rem; font-weight: 500; color: var(--bs-secondary-color); }
.rd-bar { display: block; height: 4px; border-radius: 4px; background: var(--bs-tertiary-bg); overflow: hidden; margin-top: 0.2rem; }
.rd-bar-fill { display: block; height: 100%; border-radius: 4px; }
.rd-bar-fill.read { background: #0d6efd; }
.rd-bar-fill.write { background: #198754; }

/* Pills: access level, search and section all share the same rounded look. */
.rd-tabs { display: flex; flex-wrap: wrap; gap: 0.35rem; }
.rd-tab { display: inline-flex; align-items: center; gap: 0.3rem; height: 28px; padding: 0 0.65rem; font-size: 0.78rem; font-weight: 600; border: 1px solid var(--bs-border-color); border-radius: 999px; background: var(--bs-body-bg); color: var(--bs-body-color); transition: background 0.15s, border-color 0.15s; }
.rd-tab:hover { border-color: var(--accent, #059669); }
.rd-tab.on { border-color: var(--accent, #059669); background: rgba(var(--accent-rgb, 5, 150, 105), 0.12); color: var(--accent, #059669); }
.rd-n { min-width: 1.15rem; padding: 0 0.3rem; border-radius: 999px; text-align: center; font-size: 0.68rem; line-height: 1.15rem; font-weight: 700; background: var(--bs-tertiary-bg); color: var(--bs-secondary-color); }
.rd-tab.on .rd-n { background: var(--accent, #059669); color: #fff; }

.rd-filters { display: flex; gap: 0.5rem; }
.rd-search { position: relative; flex: 1; min-width: 0; }
.rd-search > .bi-search { position: absolute; left: 0.8rem; top: 50%; transform: translateY(-50%); font-size: 0.8rem; color: var(--bs-secondary-color); }
.rd-search input { width: 100%; height: 32px; padding: 0 2rem 0 2.1rem; font-size: 0.85rem; border: 1px solid var(--bs-border-color); border-radius: 999px; background: var(--bs-body-bg); color: var(--bs-body-color); }
.rd-search input:focus, .rd-select:focus { outline: none; border-color: var(--accent, #059669); box-shadow: 0 0 0 3px rgba(var(--accent-rgb, 5, 150, 105), 0.15); }
.rd-clear { position: absolute; right: 0.35rem; top: 50%; transform: translateY(-50%); width: 20px; height: 20px; border: 0; border-radius: 50%; background: var(--bs-tertiary-bg); color: var(--bs-secondary-color); font-size: 0.6rem; }
.rd-clear:hover { background: var(--bs-secondary-bg); }
.rd-select { height: 32px; min-width: 130px; padding: 0 1.8rem 0 0.85rem; border: 1px solid var(--bs-border-color); border-radius: 999px; background: var(--bs-body-bg) url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 16 16' fill='%23888'%3E%3Cpath d='M1.65 5.65a.5.5 0 0 1 .7 0L8 11.29l5.65-5.64a.5.5 0 0 1 .7.7l-6 6a.5.5 0 0 1-.7 0l-6-6a.5.5 0 0 1 0-.7z'/%3E%3C/svg%3E") no-repeat right 0.7rem center; appearance: none; color: var(--bs-body-color); font-weight: 600; font-size: 0.8rem; cursor: pointer; }

.rd-empty { text-align: center; padding: 2rem 1rem; color: var(--bs-secondary-color); }
.rd-empty > .bi { font-size: 2rem; display: block; margin-bottom: 0.3rem; opacity: 0.6; }

.rd-section { border: 1px solid var(--bs-border-color); border-radius: 12px; overflow: hidden; margin-bottom: 0.75rem; }
.rd-sec-head { display: flex; align-items: center; gap: 0.6rem; width: 100%; padding: 0.6rem 0.9rem; border: 0; text-align: left; background: var(--bs-tertiary-bg); color: var(--bs-body-color); }
.rd-sec-head:hover { background: var(--bs-secondary-bg); }
.rd-sec-name { font-weight: 700; margin-right: auto; }
.rd-sec-count { font-size: 0.72rem; font-weight: 700; padding: 0.15rem 0.6rem; border-radius: 999px; background: rgba(13, 110, 253, 0.12); color: #0a58ca; }
.rd-sec-count.full { background: rgba(25, 135, 84, 0.15); color: #146c43; }
.rd-sec-count.none { background: var(--bs-secondary-bg); color: var(--bs-secondary-color); }

.rd-group { --tone: transparent; border-top: 1px solid var(--bs-border-color); box-shadow: inset 5px 0 0 var(--tone); }
.rd-group.tone-pull { --tone: #0d6efd; }
.rd-group.tone-push { --tone: #d97706; }
.rd-group-head { display: flex; align-items: center; gap: 0.4rem; padding: 0.5rem 0.9rem 0.1rem 1.2rem; font-size: 0.72rem; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase; color: var(--tone); }
.rd-group-head span { margin-left: 0.2rem; padding: 0 0.45rem; border-radius: 999px; background: color-mix(in srgb, var(--tone) 14%, transparent); }
.rd-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(280px, 1fr)); gap: 0.4rem 0.75rem; padding: 0.5rem 0.9rem 0.8rem 1.2rem; }

.rd-item { display: flex; align-items: center; gap: 0.55rem; padding: 0.4rem 0.65rem; border: 1px solid var(--bs-border-color); border-radius: 10px; min-width: 0; background: var(--bs-body-bg); }
.rd-item-icon { color: var(--bs-secondary-color); }
.rd-item-name { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 0.9rem; font-weight: 500; }
.rd-level { display: inline-flex; align-items: center; gap: 0.3rem; font-size: 0.72rem; font-weight: 700; padding: 0.15rem 0.55rem; border-radius: 999px; white-space: nowrap; }
.lv-none { opacity: 0.6; }
.lv-none .rd-level { background: var(--bs-tertiary-bg); color: var(--bs-secondary-color); }
.lv-read { border-color: rgba(13, 110, 253, 0.35); }
.lv-read .rd-level { background: rgba(13, 110, 253, 0.12); color: #0a58ca; }
.lv-write { border-color: rgba(25, 135, 84, 0.4); }
.lv-write .rd-level { background: rgba(25, 135, 84, 0.14); color: #146c43; }

@media (max-width: 575.98px) {
    .rd-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .rd-grid { grid-template-columns: 1fr; }
    .rd-filters { flex-direction: column; }
    .rd-select { width: 100%; }
}
</style>
