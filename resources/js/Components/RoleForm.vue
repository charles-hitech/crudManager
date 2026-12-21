<script setup>
// Create/edit role form with a Read / Write checkbox matrix per menu. Rendered inside a modal.
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import { subGroups } from '@/navGroups.js';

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

// Live name check (unique within this company); the server still enforces it on save.
const nameTaken = ref('');
const nameChecking = ref(false);
let nameTimer = null;
let nameSeq = 0;
watch(() => form.name, (v) => {
    clearTimeout(nameTimer);
    nameTaken.value = '';
    const name = String(v ?? '').trim();
    if (!name || (isEdit.value && name === props.role?.name)) { nameChecking.value = false; return; }
    nameChecking.value = true;
    const seq = ++nameSeq;
    nameTimer = setTimeout(async () => {
        try {
            const q = new URLSearchParams({ name, ...(isEdit.value ? { id: props.role.id } : {}) });
            const res = await fetch('/roles/check-name?' + q, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
            const data = res.ok ? await res.json() : null;
            if (seq === nameSeq) nameTaken.value = data?.taken ? data.message ?? 'This name is already used.' : '';
        } catch { /* offline: the server check on save still applies */ }
        if (seq === nameSeq) nameChecking.value = false;
    }, 350);
});
onBeforeUnmount(() => clearTimeout(nameTimer));

const canRead = (k) => form.permissions[k] !== 'none';
const canWrite = (k) => form.permissions[k] === 'write';

// Write implies Read; clearing Read clears Write.
function setRead(k, on) {
    form.permissions[k] = on ? (canWrite(k) ? 'write' : 'read') : 'none';
}
function setWrite(k, on) {
    form.permissions[k] = on ? 'write' : 'read';
}

// Pull / Push blocks inside long sections (same split as the top bar); other sections stay one plain list.
const groupsOf = (section) => subGroups(section.name, section.items) ?? [{ name: null, items: section.items }];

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
                    <input id="rf-name" v-model="form.name" type="text" class="form-control" :class="{ 'is-invalid': form.errors.name || nameTaken }" required maxlength="100" placeholder="e.g. Accountant" />
                    <div v-if="nameTaken" class="invalid-feedback d-block">{{ nameTaken }}</div>
                    <div v-else-if="form.errors.name" class="invalid-feedback d-block">{{ form.errors.name }}</div>
                    <div v-else-if="nameChecking" class="form-text">Checking name…</div>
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
                <div class="d-flex flex-wrap align-items-center gap-2 mb-2 rf-tools">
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
                    <div class="card-header d-flex align-items-center gap-3 py-2 rf-sec-head" style="cursor: pointer; user-select: none;" @click="toggleSection(section)">
                        <i :class="['bi', isOpen(section) ? 'bi-chevron-down' : 'bi-chevron-right']"></i>
                        <span class="fw-semibold rf-sec-name"><i class="bi bi-folder2"></i> {{ section.name }}</span>
                        <span v-if="!subGroups(section.name, section.items)" class="badge bg-light text-secondary border me-auto rf-sec-badge">{{ sectionRead(section) }}/{{ section.items.length }} read · {{ sectionWrite(section) }} write</span>
                        <span v-else class="me-auto rf-sec-badge rf-chips">
                            <span v-for="g in groupsOf(section)" :key="g.name" :class="['rf-chip', 'tone-' + g.tone]" :title="g.items.filter((i) => canWrite(i.menu_key)).length + ' can write'">
                                <i :class="['bi', 'bi-' + g.icon]"></i> {{ g.name }} <b>{{ g.items.filter((i) => canRead(i.menu_key)).length }}/{{ g.items.length }}</b>
                            </span>
                        </span>
                        <div class="form-check mb-0 rf-sec-check" @click.stop>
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
                        <div class="form-check mb-0 rf-sec-check" @click.stop>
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
                    <table v-show="isOpen(section)" class="table table-hover align-middle mb-0 rf-items">
                        <tbody>
                            <template v-for="g in groupsOf(section)" :key="g.name ?? 'all'">
                            <tr v-if="g.name" :class="['rf-sub', 'tone-' + g.tone]">
                                <td colspan="2"><i :class="['bi', 'bi-' + g.icon]"></i> {{ g.name }} <span class="rf-sub-count">{{ g.items.filter((i) => canRead(i.menu_key)).length }}/{{ g.items.length }}</span></td>
                                <td>
                                    <div class="form-check mb-0">
                                        <input :id="'gr-' + section.name + g.name" class="form-check-input" type="checkbox" :checked="g.items.every((i) => canRead(i.menu_key))" :indeterminate.prop="g.items.some((i) => canRead(i.menu_key)) && !g.items.every((i) => canRead(i.menu_key))" @change="g.items.forEach((i) => setRead(i.menu_key, $event.target.checked))" />
                                        <label class="form-check-label small" :for="'gr-' + section.name + g.name">Read all</label>
                                    </div>
                                </td>
                                <td>
                                    <div class="form-check mb-0">
                                        <input :id="'gw-' + section.name + g.name" class="form-check-input" type="checkbox" :checked="g.items.every((i) => canWrite(i.menu_key))" :indeterminate.prop="g.items.some((i) => canWrite(i.menu_key)) && !g.items.every((i) => canWrite(i.menu_key))" @change="g.items.forEach((i) => setWrite(i.menu_key, $event.target.checked))" />
                                        <label class="form-check-label small" :for="'gw-' + section.name + g.name">Write all</label>
                                    </div>
                                </td>
                            </tr>
                            <tr v-for="item in g.items" :key="item.menu_key" :class="g.name ? 'rf-in tone-' + g.tone : ''">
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
                            </template>
                        </tbody>
                    </table>
                </div>
            </template>
        </div>

        <div class="modal-footer">
            <button type="button" class="btn btn-outline-secondary" @click="emit('cancel')">Cancel</button>
            <button type="submit" class="btn btn-primary" :disabled="form.processing || !!nameTaken">
                <span v-if="form.processing" class="spinner-border spinner-border-sm me-1"></span>
                <i v-else class="bi bi-check-lg"></i>
                {{ isEdit ? 'Save Changes' : 'Create Role' }}
            </button>
        </div>
    </form>
</template>

<style scoped>
.rf-sub { --tone: var(--bs-secondary-color); }
.rf-sub.tone-pull { --tone: #0d6efd; }
.rf-sub.tone-push { --tone: #d97706; }
.rf-sub > td { background: color-mix(in srgb, var(--tone) 9%, var(--bs-body-bg)) !important; padding: 0.5rem 0.5rem; font-size: 0.74rem; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase; color: var(--tone); border-top: 1px solid color-mix(in srgb, var(--tone) 25%, transparent); border-bottom: 1px solid color-mix(in srgb, var(--tone) 25%, transparent); }
.rf-sub > td:first-child { box-shadow: inset 5px 0 0 var(--tone); padding-left: 1rem; }
.rf-sub .form-check-label { font-size: 0.72rem; font-weight: 700; color: var(--tone); cursor: pointer; }
.rf-sub .form-check-input:checked, .rf-sub .form-check-input:indeterminate { background-color: var(--tone); border-color: var(--tone); }
.rf-in { --tone: var(--bs-secondary-color); }
.rf-in.tone-pull { --tone: #0d6efd; }
.rf-in.tone-push { --tone: #d97706; }
.rf-in > td { padding-top: 0.4rem; padding-bottom: 0.4rem; }
.rf-in > td:first-child { box-shadow: inset 5px 0 0 color-mix(in srgb, var(--tone) 30%, transparent); padding-left: 1rem; }
.rf-chips { display: inline-flex; flex-wrap: wrap; gap: 0.35rem; }
.rf-chip { --tone: var(--bs-secondary-color); display: inline-flex; align-items: center; gap: 0.3rem; padding: 0.1rem 0.55rem; border-radius: 999px; font-size: 0.72rem; font-weight: 600; color: var(--tone); border: 1px solid color-mix(in srgb, var(--tone) 40%, transparent); background: color-mix(in srgb, var(--tone) 8%, transparent); white-space: nowrap; }
.rf-chip.tone-pull { --tone: #0d6efd; }
.rf-chip.tone-push { --tone: #d97706; }
.rf-sub-count { margin-left: 0.4rem; font-weight: 600; color: var(--bs-secondary-color); }
@media (max-width: 767.98px) {
    /* Section header as a grid (d-flex is !important, so display must be too):
       row 1: [chevron] Name   row 2: count badge   row 3: [ ] Read all  [ ] Write all */
    .rf-sec-head {
        display: grid !important; grid-template-columns: 1.1rem minmax(0, 1fr) minmax(0, 1fr);
        align-items: center; gap: 0.45rem 0.6rem !important; padding: 0.7rem 0.85rem !important;
    }
    .rf-sec-head > i { grid-column: 1; grid-row: 1; }
    .rf-sec-name { grid-column: 2 / -1; grid-row: 1; min-width: 0; font-size: 1rem; word-break: normal; overflow-wrap: normal; }
    .rf-sec-badge { grid-column: 2 / -1; grid-row: 2; justify-self: start; margin: 0 !important; font-weight: 500; white-space: nowrap; }
    .rf-sec-check { grid-row: 3; margin: 0 !important; padding: 0.35rem 0.5rem 0.35rem 1.9rem; border-radius: 8px; background: rgba(127, 127, 127, 0.08); min-height: 0; }
    .rf-sec-badge + .rf-sec-check { grid-column: 2; }
    .rf-sec-check + .rf-sec-check { grid-column: 3; }
    .rf-sec-check label { white-space: nowrap; font-weight: 600; }
    .rf-sec-check input { margin-top: 0.15em; }
    /* Toolbar buttons: even 2-column grid instead of ragged wrapping. */
    .rf-tools { display: grid !important; grid-template-columns: 1fr 1fr; gap: 0.5rem !important; }
    .rf-tools > h6 { grid-column: 1 / -1; }
    .rf-tools > .btn { width: 100%; }
    /* Item rows: name wraps, Read / Write stay as compact columns. */
    .rf-items td { padding: 0.55rem 0.5rem; }
    .rf-items td:first-child { width: 32px !important; padding-left: 0.75rem; }
    .rf-items td:nth-child(2) { white-space: normal; overflow-wrap: anywhere; font-size: 0.9rem; }
    .rf-items td:nth-child(n+3) { width: 1% !important; white-space: nowrap; }
}
</style>
