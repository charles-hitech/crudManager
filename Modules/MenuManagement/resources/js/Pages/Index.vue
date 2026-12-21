<script setup>
import PageTitle from '@/Components/PageTitle.vue';
import { computed, ref } from 'vue';
import { useForm, Head, router } from '@inertiajs/vue3';
import { pinHeaders, withMasterPin } from '@/composables/useConfirm.js';
import IconPicker from '@/Components/IconPicker.vue';

const props = defineProps({
    pageTitle: String,
    sections: Array, // [{ name, items: [{ menu_key, label, section, icon, route, requires_setting, is_active, sort_order, locked_active, is_custom }] }]
    sectionNames: Array,
});

const NEW_PARENT = '__new__';

// Custom menu items (made by a feature such as Data Studio) can be deleted; built-in ones cannot.
async function removeCustom(key) {
    const m = meta[key] ?? {};
    const lines = [`"${m.label ?? key}" will be removed from the menu for everyone.`];
    if (m.impact) {
        lines.push(`It is a Data Studio screen: the screen is deleted too. The table "${m.impact.table}" (about ${Number(m.impact.rows).toLocaleString()} rows) is NOT deleted, but nobody can use it from this screen any more.`);
    }
    lines.push('Unsaved changes on this page are lost.');
    await withMasterPin({ title: 'Delete custom menu?', message: lines.join('\n'), confirmText: 'Delete', tone: 'danger' }, (pin) => new Promise((resolve) => {
        router.delete('/menu-manager/' + encodeURIComponent(key), {
            headers: pinHeaders(pin),
            preserveState: false,
            onSuccess: () => resolve(null),
            onError: (e) => resolve(e.master_password ?? null),
            onCancel: () => resolve(null),
        });
    }));
}

// Parents (sections) get a stable local id so renaming one never loses input focus.
let nextId = 1;
const groups = ref(props.sections.map((s) => ({ id: nextId++, name: s.name })));
const groupOf = ref({}); // menu_key -> group id
const meta = {}; // menu_key -> static item info
const initialItems = () => {
    const out = {};
    const gmap = {};
    props.sections.forEach((s, i) => (gmap[s.name] = groups.value[i].id));
    for (const section of props.sections) {
        for (const item of section.items) {
            meta[item.menu_key] = item;
            groupOf.value[item.menu_key] = gmap[section.name];
            out[item.menu_key] = {
                label: item.label,
                description: item.description ?? '',
                section: section.name,
                icon: item.icon,
                route: item.route,
                is_active: !!item.is_active,
                sort_order: Number(item.sort_order) || 0,
            };
        }
    }
    return out;
};

const form = useForm({ items: initialItems() });
const defaultGroups = JSON.stringify(groups.value);
const defaultGroupOf = JSON.stringify(groupOf.value);

// The section name actually submitted is always the current name of the item's group.
form.transform((data) => {
    const items = {};
    for (const [key, it] of Object.entries(data.items)) {
        items[key] = { ...it, section: groups.value.find((g) => g.id === groupOf.value[key])?.name?.trim() ?? '' };
    }
    return { items };
});

const err = (key, field) => form.errors[`items.${key}.${field}`];

// Groups with their items, derived live so moving an item or renaming a parent updates instantly.
const view = computed(() =>
    groups.value.map((g) => ({
        ...g,
        items: Object.keys(form.items)
            .filter((k) => groupOf.value[k] === g.id)
            .sort((a, b) => form.items[a].sort_order - form.items[b].sort_order),
    })),
);

const duplicateRoutes = computed(() => {
    const counts = {};
    for (const it of Object.values(form.items)) {
        const r = '/' + String(it.route ?? '').trim().replace(/^\/+|\/+$/g, '');
        counts[r] = (counts[r] ?? 0) + 1;
    }
    return new Set(Object.keys(counts).filter((r) => counts[r] > 1));
});
const isDuplicate = (key) => duplicateRoutes.value.has('/' + String(form.items[key].route ?? '').trim().replace(/^\/+|\/+$/g, ''));

const emptyName = (g) => g.name.trim() === '';
const dupName = (g) => groups.value.some((o) => o.id !== g.id && o.name.trim().toLowerCase() === g.name.trim().toLowerCase());

const open = ref({});
const hasError = (g) =>
    emptyName(g) || dupName(g) || g.items.some((k) => ['label', 'icon', 'route', 'sort_order'].some((f) => err(k, f)) || isDuplicate(k) || !form.items[k].label.trim());
const isOpen = (g) => !!open.value[g.id] || hasError(g);
const toggleSection = (g) => (open.value[g.id] = !open.value[g.id]);
const allOpen = computed(() => view.value.every((g) => isOpen(g)));
function setAllOpen(v) {
    const next = {};
    for (const g of groups.value) next[g.id] = v;
    open.value = next;
}
const activeCount = (g) => g.items.filter((k) => form.items[k].is_active).length;

function addGroup(name = '') {
    const g = { id: nextId++, name };
    groups.value.push(g);
    open.value[g.id] = true;
    return g;
}
function addParent() {
    addGroup('New Parent');
}
function onParentChange(key, value) {
    if (value === NEW_PARENT) {
        const name = (window.prompt('Name of the new parent menu:') ?? '').trim();
        if (!name) return;
        const existing = groups.value.find((g) => g.name.trim().toLowerCase() === name.toLowerCase());
        moveItem(key, (existing ?? addGroup(name)).id);
        return;
    }
    moveItem(key, Number(value));
}

// --- Drag & drop: reorder items, move them between parents, reorder parents ---
// Click anywhere on a parent header or an item row and drag it. Pressing on a control (input, select, button, label…)
// never starts a drag, so typing, picking an icon and switching still work.
const drag = ref(null); // { type: 'item'|'group', key|id }
const dragOk = ref(null); // 'group' | 'item' while the pointer is down on a draggable area
const dropMark = ref(null); // { type: 'item', key, after } | { type: 'group', id, after }
const CONTROLS = 'input, select, textarea, button, a, label, .no-drag';
const down = (e, kind) => (dragOk.value = e.target.closest(CONTROLS) ? null : kind);
const up = () => (dragOk.value = null);
let savedOpen = null; // parents' open/closed state while a parent is being dragged

// Sort values are renumbered from the visual order so nav order always matches the page.
function renumber(lists) {
    let n = 10;
    for (const l of lists) for (const k of l.keys) form.items[k].sort_order = (n += 10) - 10;
}

function moveItem(key, targetGroupId, beforeKey = null, after = false) {
    const sourceId = groupOf.value[key];
    let lists = view.value.map((g) => ({ id: g.id, keys: g.items.filter((k) => k !== key) }));
    const list = lists.find((l) => l.id === targetGroupId);
    let at = list.keys.length;
    if (beforeKey && beforeKey !== key) at = list.keys.indexOf(beforeKey) + (after ? 1 : 0);
    list.keys.splice(at, 0, key);
    groupOf.value[key] = targetGroupId;

    // A parent that just lost its last child is removed automatically.
    if (sourceId !== targetGroupId && lists.find((l) => l.id === sourceId)?.keys.length === 0) {
        groups.value = groups.value.filter((g) => g.id !== sourceId);
        lists = lists.filter((l) => l.id !== sourceId);
    }
    renumber(lists);
}

function moveGroup(id, targetId, after = false) {
    const from = groups.value.findIndex((g) => g.id === id);
    if (from < 0 || id === targetId) return;
    const [moved] = groups.value.splice(from, 1);
    const to = groups.value.findIndex((g) => g.id === targetId);
    if (to < 0) {
        groups.value.splice(from, 0, moved);
        return;
    }
    groups.value.splice(to + (after ? 1 : 0), 0, moved);
    renumber(view.value.map((g) => ({ id: g.id, keys: g.items })));
}

function startDrag(e, payload) {
    drag.value = payload;
    e.dataTransfer.effectAllowed = 'move';
    e.dataTransfer.setData('text/plain', 'menu');
    // Changing the layout inside dragstart can cancel the drag, so do it right after.
    setTimeout(() => {
        if (!drag.value) return;
        savedOpen = { ...open.value }; // restored after the drop so only the relevant parents stay open
        if (payload.type === 'item') setAllOpen(true); // every parent becomes a drop target
        else open.value = {}; // parents collapse so a long list is easy to reorder
    }, 0);
}
function endDrag(openId = null) {
    if (savedOpen) open.value = savedOpen;
    savedOpen = null;
    if (openId !== null) open.value[openId] = true; // the parent that received the item stays open
    drag.value = null;
    dropMark.value = null;
    dragOk.value = null;
}
function overItem(e, key) {
    if (drag.value?.type !== 'item') return;
    e.preventDefault();
    const r = e.currentTarget.getBoundingClientRect();
    dropMark.value = { type: 'item', key, after: e.clientY > r.top + r.height / 2 };
}
function dropOnItem(key, gid) {
    const isItem = drag.value?.type === 'item';
    if (isItem) moveItem(drag.value.key, gid, key, dropMark.value?.after);
    endDrag(isItem ? gid : null);
}
// Anywhere over a parent card: a dragged parent lands above/below it (by cursor half); a dragged item (not over a row) goes to its end.
function overCard(e, g) {
    if (!drag.value) return;
    if (drag.value.type === 'item' && e.target.closest('tr')) return; // the row handler decides the exact spot
    e.preventDefault();
    const r = e.currentTarget.getBoundingClientRect();
    dropMark.value = { type: 'group', id: g.id, after: drag.value.type === 'group' ? e.clientY > r.top + r.height / 2 : true };
}
function dropOnCard(g) {
    let openId = null;
    if (drag.value?.type === 'item') {
        moveItem(drag.value.key, g.id);
        openId = g.id;
    } else if (drag.value?.type === 'group') {
        moveGroup(drag.value.id, g.id, dropMark.value?.after);
    }
    endDrag(openId);
}

const invalid = computed(
    () =>
        duplicateRoutes.value.size > 0 ||
        view.value.some((g) => emptyName(g) || dupName(g)) ||
        Object.values(form.items).some((i) => !String(i.label).trim()),
);

// Unsaved-changes tracking: structure (parents, which parent each item is in) + every item field + order.
const stateOf = () => JSON.stringify({ g: groups.value, o: groupOf.value, i: form.items });
const savedState = ref(stateOf());
const dirty = computed(() => stateOf() !== savedState.value);

const submit = () => form.post('/menu-manager/save', { preserveScroll: true, onSuccess: () => (savedState.value = stateOf()) });
const reset = () => {
    groups.value = JSON.parse(defaultGroups);
    groupOf.value = JSON.parse(defaultGroupOf);
    form.defaults({ items: initialItems() }).reset();
    form.clearErrors();
    savedState.value = stateOf();
};
</script>

<template>

    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-4">
        <div>
            <PageTitle class="mb-0" />
            <p class="text-muted mb-0 mt-1">
                Rename parent menus, move items between them, and change each item's label, icon, route and visibility.
                <strong>Click and drag any parent or row</strong> to reorder it, or drop an item on another parent to move it. Who can access an item is set per role on the Roles page.
            </p>
        </div>
        <div class="d-flex gap-2">
            <button type="button" class="btn btn-outline-secondary" @click="addParent"><i class="bi bi-folder-plus"></i> Add parent</button>
            <button type="button" class="btn btn-outline-secondary" @click="setAllOpen(!allOpen)">
                <i :class="['bi', allOpen ? 'bi-arrows-collapse' : 'bi-arrows-expand']"></i> {{ allOpen ? 'Collapse all' : 'Expand all' }}
            </button>
        </div>
    </div>

    <form @submit.prevent="submit">
        <div
            v-for="g in view"
            :key="g.id"
            class="card shadow-sm mb-3 mm-card"
            :class="{ 'opacity-50': drag?.type === 'group' && drag.id === g.id, 'mm-over': drag?.type === 'item' && dropMark?.type === 'group' && dropMark.id === g.id }"
            :style="drag?.type === 'group' && dropMark?.type === 'group' && dropMark.id === g.id && drag.id !== g.id ? (dropMark.after ? 'box-shadow: 0 6px 0 var(--bs-primary, #0d6efd);' : 'box-shadow: 0 -6px 0 var(--bs-primary, #0d6efd);') : ''"
            :draggable="dragOk === 'group'"
            @dragstart.self="startDrag($event, { type: 'group', id: g.id })"
            @dragend="endDrag()"
            @dragover="overCard($event, g)"
            @drop.prevent="dropOnCard(g)"
        >
            <div
                class="card-header d-flex align-items-center gap-2 mm-head"
                role="button"
                title="Click to open or close · drag to reorder this parent"
                :aria-expanded="isOpen(g)"
                @click="toggleSection(g)"
                @mousedown="down($event, 'group')"
                @mouseup="up"
            >
                <i class="bi bi-grip-vertical text-muted fs-5"></i>
                <i :class="['bi', isOpen(g) ? 'bi-chevron-down' : 'bi-chevron-right']"></i>
                <i class="bi bi-folder2"></i>
                <label class="parent-name" :class="{ invalid: emptyName(g) || dupName(g) }" title="Click to rename this parent menu" @click.stop>
                    <input
                        v-model="groups.find((x) => x.id === g.id).name"
                        type="text"
                        maxlength="100"
                        placeholder="Parent name"
                        :size="Math.max(8, g.name.length + 1)"
                        aria-label="Parent menu name"
                    />
                    <i class="bi bi-pencil-fill"></i>
                </label>
                <span class="badge bg-light text-secondary border">{{ g.items.length }} item{{ g.items.length === 1 ? '' : 's' }} · {{ activeCount(g) }} active</span>
                <span v-if="g.items.length === 1" class="badge bg-info-subtle text-info-emphasis border" title="A parent with one item shows as a direct link in the top menu">direct link</span>
                <span v-if="emptyName(g)" class="text-danger small">Name required</span>
                <span v-else-if="dupName(g)" class="text-danger small">Name already used</span>
                <span v-else-if="hasError(g)" class="badge bg-danger-subtle text-danger border border-danger-subtle">Needs attention</span>
            </div>
            <div v-show="isOpen(g)" class="card-body p-0">
                <div v-if="!g.items.length" class="mm-empty">No items. Drag an item here or use its "Parent" dropdown.</div>
                <table v-else class="table table-hover align-middle mb-0 table-keep mm-table">
                    <thead class="table-light">
                        <tr>
                            <th style="width: 36px;"></th>
                            <th style="width: 280px;">Label &amp; description</th>
                            <th style="width: 190px;">Parent</th>
                            <th style="width: 230px;">Icon</th>
                            <th style="width: 240px;">Route</th>
                            <th class="text-center" style="width: 80px;">Active</th>
                            <th style="width: 56px;"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="key in g.items"
                            :key="key"
                            class="mm-row"
                            :class="{ 'opacity-50': drag?.type === 'item' && drag.key === key }"
                            :style="
                                dropMark?.type === 'item' && dropMark.key === key && drag?.key !== key
                                    ? (dropMark.after ? 'box-shadow: inset 0 -3px 0 var(--bs-primary, #0d6efd);' : 'box-shadow: inset 0 3px 0 var(--bs-primary, #0d6efd);')
                                    : ''
                            "
                            :draggable="dragOk === 'item'"
                            @mousedown="down($event, 'item')"
                            @mouseup="up"
                            @dragstart.stop="startDrag($event, { type: 'item', key })"
                            @dragend="endDrag()"
                            @dragover="overItem($event, key)"
                            @drop.prevent.stop="dropOnItem(key, g.id)"
                        >
                            <td class="text-center text-muted mm-c-grip" title="Drag this row to reorder or move it to another parent">
                                <i class="bi bi-grip-vertical fs-5"></i>
                            </td>
                            <td class="mm-c-label" data-label="Label & description">
                                <input
                                    v-model="form.items[key].label"
                                    type="text"
                                    class="form-control form-control-sm"
                                    :class="{ 'is-invalid': err(key, 'label') || !form.items[key].label.trim() }"
                                    maxlength="100"
                                />
                                <div v-if="err(key, 'label')" class="text-danger small">{{ err(key, 'label') }}</div>
                                <input
                                    v-model="form.items[key].description"
                                    type="text"
                                    class="form-control form-control-sm mt-1 text-muted"
                                    :class="{ 'is-invalid': err(key, 'description') }"
                                    maxlength="200"
                                    placeholder="Short description (shown in the menu)"
                                />
                                <span v-if="meta[key].is_custom" class="badge bg-primary-subtle text-primary-emphasis border mt-1" title="Created from a feature (e.g. Data Studio). Can be deleted here."><i class="bi bi-stars"></i> Custom</span>
                                <small v-if="meta[key].requires_setting" class="text-muted d-block mt-1"><i class="bi bi-toggles"></i> Requires: <code>{{ meta[key].requires_setting }}</code></small>
                            </td>
                            <td class="mm-c-parent" data-label="Parent">
                                <select class="form-select form-select-sm" :value="groupOf[key]" @change="(e) => { onParentChange(key, e.target.value); e.target.value = groupOf[key]; }">
                                    <option v-for="opt in groups" :key="opt.id" :value="opt.id">{{ opt.name || '(unnamed)' }}</option>
                                    <option :value="NEW_PARENT">＋ New parent…</option>
                                </select>
                                <div v-if="err(key, 'section')" class="text-danger small">{{ err(key, 'section') }}</div>
                            </td>
                            <td class="mm-c-icon" data-label="Icon">
                                <IconPicker v-model="form.items[key].icon" :invalid="!!err(key, 'icon')" />
                                <div v-if="err(key, 'icon')" class="text-danger small">{{ err(key, 'icon') }}</div>
                            </td>
                            <td class="mm-c-route" data-label="Route">
                                <input
                                    v-model="form.items[key].route"
                                    type="text"
                                    class="form-control form-control-sm font-monospace"
                                    :class="{ 'is-invalid': err(key, 'route') || isDuplicate(key) }"
                                    maxlength="200"
                                    spellcheck="false"
                                />
                                <div v-if="err(key, 'route')" class="text-danger small">{{ err(key, 'route') }}</div>
                                <div v-else-if="isDuplicate(key)" class="text-danger small">This route is already used by another item.</div>
                            </td>
                            <td class="text-center mm-c-active" data-label="Active">
                                <div class="form-check form-switch d-flex justify-content-center mb-0">
                                    <input
                                        v-model="form.items[key].is_active"
                                        class="form-check-input"
                                        type="checkbox"
                                        role="switch"
                                        :disabled="meta[key].locked_active"
                                        :title="meta[key].locked_active ? 'This menu must stay active' : ''"
                                    />
                                </div>
                            </td>
                            <td class="text-center mm-c-del">
                                <button v-if="meta[key].is_custom" type="button" class="btn btn-sm btn-outline-danger" title="Delete this custom menu" @click="removeCustom(key)"><i class="bi bi-trash"></i></button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <div v-if="dirty" class="mm-savebar">
            <span><i class="bi bi-pencil-square me-2"></i>You have unsaved changes</span>
            <span class="d-flex gap-2">
                <button type="button" class="btn btn-outline-secondary" :disabled="form.processing" @click="reset"><i class="bi bi-arrow-counterclockwise"></i> Reset</button>
                <button type="submit" class="btn btn-success" :disabled="form.processing || invalid"><i class="bi bi-check-lg"></i> Save changes</button>
            </span>
        </div>
        <div v-else class="mm-hint"><i class="bi bi-info-circle me-1"></i>No unsaved changes. Edit, drag or rename something and Save / Reset will appear here.</div>
    </form>
</template>

<style scoped>
/* Drag & drop look: whole header / row is grabbable, controls keep their own cursor. */
.mm-card { position: relative; border-radius: 12px; overflow: hidden; }
/* Accent stripe: a flat bar clipped by the card's rounded corners (a border-left would taper at the corners). */
.mm-card::before { content: ''; position: absolute; left: 0; top: 0; bottom: 0; width: 5px; background: rgb(var(--accent-rgb, 5, 150, 105)); z-index: 1; }
.mm-head { cursor: grab; user-select: none; background: transparent; padding: 0.9rem 1rem 0.9rem 1.4rem; }
.mm-hint { margin: 4px 2px 28px; font-size: 0.82rem; color: var(--bs-secondary-color, #6c757d); }
.mm-head:active { cursor: grabbing; }
.mm-head .badge { white-space: nowrap; }
/* Mobile: let the header wrap so the item/active badges are never clipped; name takes the free width. */
@media (max-width: 767.98px) {
    .mm-head { flex-wrap: wrap; row-gap: 0.4rem; padding: 0.75rem 0.75rem 0.75rem 1.1rem; }
    /* Name gets most of the first line (full text visible); badges drop to the line below. */
    .mm-head .parent-name { flex: 1 1 60%; min-width: 0; }
    .mm-head .parent-name input { width: 100%; min-width: 0; max-width: 100%; font-size: 1rem; text-overflow: ellipsis; }
    .mm-head > .badge:first-of-type, .mm-head > .small:first-of-type { margin-left: 2.4rem; }

    /* Item rows: stacked card instead of a wide table (own layout, global card CSS is opted out via .table-keep). */
    .mm-table, .mm-table > thead + tbody, .mm-table > tbody { display: block; width: 100%; }
    .mm-table > thead { display: none; }
    .mm-table > tbody > tr.mm-row {
        position: relative; display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 10px 12px;
        padding: 12px 12px 12px 14px; border-bottom: 1px solid rgba(127, 127, 127, 0.2);
    }
    .mm-table > tbody > tr.mm-row > td { display: block; min-width: 0; width: auto; padding: 0; border: 0; background: transparent; box-shadow: none; text-align: left; }
    .mm-table td[data-label]::before { content: attr(data-label); display: block; margin-bottom: 3px; font-size: 0.65rem; font-weight: 700; letter-spacing: 0.04em; text-transform: uppercase; color: var(--bs-secondary-color, #6c757d); }
    .mm-table .mm-c-grip { position: absolute; top: 8px; right: 8px; z-index: 1; }
    .mm-table .mm-c-label, .mm-table .mm-c-parent, .mm-table .mm-c-route, .mm-table .mm-c-del { grid-column: 1 / -1; }
    .mm-table .mm-c-label { padding-right: 28px; }
    .mm-table .mm-c-active { display: flex; flex-direction: column; align-items: flex-start; }
    .mm-table .mm-c-del:empty, .mm-table .mm-c-del:not(:has(button)) { display: none; }
    .mm-table .form-control, .mm-table .form-select { width: 100%; max-width: 100%; }
}
.mm-row { cursor: grab; }
.mm-row:active { cursor: grabbing; }
.mm-row:hover > td { background: rgba(127, 127, 127, 0.06); }
.mm-row input, .mm-row select, .mm-row button, .mm-row label { cursor: auto; }
.mm-row input[type='checkbox'], .mm-row select, .mm-row button { cursor: pointer; }
.mm-card.mm-over { outline: 2px dashed var(--bs-primary, #0d6efd); outline-offset: 2px; }
.mm-empty { padding: 1.25rem; margin: 0.75rem; border: 2px dashed rgba(127, 127, 127, 0.35); border-radius: 10px; text-align: center; color: var(--bs-secondary-color, #6c757d); font-size: 0.85rem; }
/* Parent name reads as a heading; it only looks like a field on hover/focus. */
.parent-name {
    display: inline-flex;
    align-items: center;
    gap: 0.5rem;
    padding: 0.2rem 0.6rem;
    border: 1px solid transparent;
    border-radius: 0.5rem;
    cursor: text;
    transition: background 0.15s, border-color 0.15s;
}
.parent-name input {
    border: 0;
    outline: 0;
    background: transparent;
    padding: 0;
    min-width: 6ch;
    max-width: 40ch;
    font-size: 1.1rem;
    font-weight: 700;
    letter-spacing: 0.01em;
    color: inherit;
}
.parent-name i {
    font-size: 0.75rem;
    opacity: 0.35;
    transition: opacity 0.15s;
}
.parent-name:hover {
    background: rgba(127, 127, 127, 0.1);
    border-color: rgba(127, 127, 127, 0.3);
}
.parent-name:hover i {
    opacity: 0.8;
}
.parent-name:focus-within {
    background: var(--bs-body-bg, #fff);
    border-color: var(--bs-primary, #0d6efd);
    box-shadow: 0 0 0 0.2rem rgba(13, 110, 253, 0.15);
}
.parent-name:focus-within i {
    opacity: 0;
}
.parent-name.invalid {
    border-color: var(--bs-danger, #dc3545);
    background: rgba(220, 53, 69, 0.08);
}
</style>

<!-- Not scoped on purpose: the save bar must always be styled and stay at the bottom while scrolling. -->
<style>
.mm-savebar { position: sticky; bottom: 0; z-index: 1030; display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; padding: 12px 18px; margin: 8px 0 0; border-radius: 14px 14px 0 0; background: var(--card-bg, #fff); border: 1px solid rgba(var(--accent-rgb, 5, 150, 105), 0.55); border-bottom: 0; box-shadow: 0 -6px 24px rgba(15, 23, 42, 0.16); font-size: 0.95rem; font-weight: 600; }
.mm-savebar .btn { padding-top: 8px; padding-bottom: 8px; font-weight: 600; }
</style>
