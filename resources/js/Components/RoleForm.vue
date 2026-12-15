<script setup>
// Create/edit role form with a Read / Write checkbox matrix per menu. Rendered inside a modal.
import { computed, ref } from 'vue';
import { useForm } from '@inertiajs/vue3';

const props = defineProps({
    role: { type: Object, default: null }, // null = create
    sections: { type: Array, default: () => [] }, // [{ name, items: [{ menu_key, label, icon }] }]
    permissions: { type: Object, default: () => ({}) }, // { menu_key: 'read' | 'write' }
});
const emit = defineEmits(['done', 'cancel']);

const isEdit = computed(() => !!props.role);
const isSuper = computed(() => !!props.role?.is_super);
const lockActive = computed(() => isSuper.value || !!props.role?.is_mine);

const initial = {};
for (const s of props.sections) for (const i of s.items) initial[i.menu_key] = props.permissions?.[i.menu_key] ?? 'none';

const form = useForm({
    id: props.role?.id ?? null,
    name: props.role?.name ?? '',
    description: props.role?.description ?? '',
    is_active: props.role?.is_active ?? true,
    permissions: initial,
});

const canRead = (k) => form.permissions[k] !== 'none';
const canWrite = (k) => form.permissions[k] === 'write';

// Write implies Read; clearing Read clears Write.
function setRead(k, on) {
    form.permissions[k] = on ? (canWrite(k) ? 'write' : 'read') : 'none';
}
function setWrite(k, on) {
    form.permissions[k] = on ? 'write' : 'read';
}

const keysOf = (section) => section.items.map((i) => i.menu_key);
const allRead = (section) => keysOf(section).every(canRead);
const someRead = (section) => keysOf(section).some(canRead);
const allWrite = (section) => keysOf(section).every(canWrite);
const someWrite = (section) => keysOf(section).some(canWrite);

function setSectionRead(section, on) {
    for (const k of keysOf(section)) setRead(k, on);
}
function setSectionWrite(section, on) {
    for (const k of keysOf(section)) setWrite(k, on);
}
function setAll(level) {
    for (const k of Object.keys(form.permissions)) form.permissions[k] = level;
}

// Collapsible sections (all collapsed by default so long menu lists stay compact).
const open = ref({});
const isOpen = (section) => !!open.value[section.name];
const toggleSection = (section) => (open.value[section.name] = !isOpen(section));
const allOpen = computed(() => props.sections.every((s) => open.value[s.name]));
function setAllOpen(v) {
    const next = {};
    for (const s of props.sections) next[s.name] = v;
    open.value = next;
}
const sectionRead = (section) => keysOf(section).filter(canRead).length;
const sectionWrite = (section) => keysOf(section).filter(canWrite).length;

const readCount = computed(() => Object.values(form.permissions).filter((v) => v !== 'none').length);
const writeCount = computed(() => Object.values(form.permissions).filter((v) => v === 'write').length);

function submit() {
    form.post(isEdit.value ? '/roles/update' : '/roles/store', {
        preserveScroll: true,
        onSuccess: () => emit('done'),
    });
}
</script>

<template>
    <form class="d-flex flex-column" style="min-height: 0;" @submit.prevent="submit">
        <div class="modal-body">
            <div class="row g-3 mb-3">
                <div class="col-md-5">
                    <label for="rf-name" class="form-label fw-semibold">Role name</label>
                    <input id="rf-name" v-model="form.name" type="text" class="form-control" :class="{ 'is-invalid': form.errors.name }" required maxlength="100" placeholder="e.g. Accountant" />
                    <div v-if="form.errors.name" class="invalid-feedback d-block">{{ form.errors.name }}</div>
                </div>
                <div class="col-md-7">
                    <label for="rf-desc" class="form-label fw-semibold">Description</label>
                    <input id="rf-desc" v-model="form.description" type="text" class="form-control" maxlength="255" placeholder="What is this role for?" />
                </div>
                <div class="col-12">
                    <div class="form-check form-switch">
                        <input id="rf-active" v-model="form.is_active" class="form-check-input" type="checkbox" :disabled="lockActive" />
                        <label class="form-check-label fw-semibold" for="rf-active">Active role</label>
                    </div>
                    <small class="text-muted">Users on an inactive role cannot sign in.</small>
                </div>
            </div>

            <div v-if="isSuper" class="alert alert-info mb-0">
                <i class="bi bi-info-circle"></i> This role has full access to everything, so its permissions cannot be restricted.
            </div>

            <template v-else>
                <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                    <h6 class="mb-0 me-auto">
                        Menu permissions
                        <span class="text-muted fw-normal small ms-2">{{ readCount }} can read · {{ writeCount }} can write</span>
                    </h6>
                    <button type="button" class="btn btn-sm btn-outline-secondary" @click="setAllOpen(!allOpen)">
                        <i :class="['bi', allOpen ? 'bi-arrows-collapse' : 'bi-arrows-expand']"></i> {{ allOpen ? 'Collapse all' : 'Expand all' }}
                    </button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" @click="setAll('none')">Clear all</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" @click="setAll('read')">All read</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" @click="setAll('write')">All read &amp; write</button>
                </div>
                <p class="text-muted small mb-3">
                    <strong>Read</strong> shows the menu and lets the user view it. <strong>Write</strong> also allows actions (create, edit, sync, delete) and includes Read.
                </p>

                <div v-for="section in sections" :key="section.name" class="card mb-3">
                    <div class="card-header d-flex align-items-center gap-3 py-2" style="cursor: pointer; user-select: none;" @click="toggleSection(section)">
                        <i :class="['bi', isOpen(section) ? 'bi-chevron-down' : 'bi-chevron-right']"></i>
                        <span class="fw-semibold"><i class="bi bi-folder2"></i> {{ section.name }}</span>
                        <span class="badge bg-light text-secondary border me-auto">{{ sectionRead(section) }}/{{ section.items.length }} read · {{ sectionWrite(section) }} write</span>
                        <div class="form-check mb-0" @click.stop>
                            <input
                                :id="'sec-r-' + section.name"
                                class="form-check-input"
                                type="checkbox"
                                :checked="allRead(section)"
                                :indeterminate.prop="someRead(section) && !allRead(section)"
                                @change="setSectionRead(section, $event.target.checked)"
                            />
                            <label class="form-check-label small" :for="'sec-r-' + section.name">Read all</label>
                        </div>
                        <div class="form-check mb-0" @click.stop>
                            <input
                                :id="'sec-w-' + section.name"
                                class="form-check-input"
                                type="checkbox"
                                :checked="allWrite(section)"
                                :indeterminate.prop="someWrite(section) && !allWrite(section)"
                                @change="setSectionWrite(section, $event.target.checked)"
                            />
                            <label class="form-check-label small" :for="'sec-w-' + section.name">Write all</label>
                        </div>
                    </div>
                    <table v-show="isOpen(section)" class="table table-hover align-middle mb-0">
                        <tbody>
                            <tr v-for="item in section.items" :key="item.menu_key">
                                <td style="width: 40px;" class="text-center text-muted"><i :class="['bi', 'bi-' + item.icon]"></i></td>
                                <td class="fw-medium">{{ item.label }}</td>
                                <td style="width: 110px;">
                                    <div class="form-check mb-0">
                                        <input :id="'r-' + item.menu_key" class="form-check-input" type="checkbox" :checked="canRead(item.menu_key)" @change="setRead(item.menu_key, $event.target.checked)" />
                                        <label class="form-check-label" :for="'r-' + item.menu_key">Read</label>
                                    </div>
                                </td>
                                <td style="width: 110px;">
                                    <div class="form-check mb-0">
                                        <input :id="'w-' + item.menu_key" class="form-check-input" type="checkbox" :checked="canWrite(item.menu_key)" @change="setWrite(item.menu_key, $event.target.checked)" />
                                        <label class="form-check-label" :for="'w-' + item.menu_key">Write</label>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </template>
        </div>

        <div class="modal-footer">
            <button type="button" class="btn btn-outline-secondary" @click="emit('cancel')">Cancel</button>
            <button type="submit" class="btn btn-primary" :disabled="form.processing">
                <span v-if="form.processing" class="spinner-border spinner-border-sm me-1"></span>
                <i v-else class="bi bi-check-lg"></i>
                {{ isEdit ? 'Save Changes' : 'Create Role' }}
            </button>
        </div>
    </form>
</template>
