<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import SearchSelect from '@/Components/SearchSelect.vue';
import { pinHeaders, promptDialog, withMasterPin } from '@/composables/useConfirm.js';
import { toast } from './useToast.js';
import { api } from './crudApi.js';

// phpMyAdmin-style table operations: rename / move, table options, copy, empty (TRUNCATE / DELETE FROM) and drop.
// Every change asks for the master password and is written to the Activity Log.
const props = defineProps({ enabled: Boolean, part: { type: String, default: 'ops' } }); // part: 'structure' (columns) or 'ops' (rename / options / copy / danger)
const emit = defineEmits(['done']);

const BASE = '/settings/system-monitor/migrate/schema';
const tables = ref([]);
const table = ref((() => { try { return sessionStorage.getItem('schema:table') ?? ''; } catch (e) { return ''; } })()); // shared by both tabs
const info = ref(null);
const error = ref('');
const busy = ref('');

const rename = reactive({ name: '' });
const opt = reactive({ comment: '', engine: '', collation: '', convert: false, auto_increment: '', row_format: '' });
const copy = reactive({ name: '', mode: 'structure_data', drop: false, auto_increment: false, constraints: true, switchTo: false });

const options = computed(() => tables.value.map((t) => ({ value: t.name, label: `${t.name}  (~${t.rows.toLocaleString()} rows)${t.protected ? '  · protected' : ''}` })));
const isProtected = computed(() => !!info.value?.protected);

// Live name check against the table list already loaded: 'empty' | 'invalid' | 'same' | 'taken' | 'free'.
function nameState(raw) {
    const n = (raw ?? '').trim().toLowerCase();
    if (!n) return 'empty';
    if (!/^[a-z0-9_]{1,64}$/.test(n)) return 'invalid';
    if (n === info.value?.table) return 'same';
    return tables.value.some((t) => t.name.toLowerCase() === n) ? 'taken' : 'free';
}
const renameState = computed(() => nameState(rename.name));
const copyState = computed(() => nameState(copy.name));
const copyBlocked = computed(() => {
    const s = copyState.value;
    if (['empty', 'invalid', 'same'].includes(s)) return true;
    if (copy.mode === 'data') return s !== 'taken'; // data only needs an existing target
    return s === 'taken' && !copy.drop; // structure copy over an existing table needs DROP TABLE
});

async function loadTables() {
    const r = await api(`${BASE}/tools/tables`);
    if (r.ok) tables.value = r.body.tables;
    else error.value = r.status === 404 ? 'Unlock migrations first.' : `Could not load tables (${r.status}).`;
}
onMounted(async () => {
    await loadTables();
    if (table.value && !tables.value.some((t) => t.name === table.value)) table.value = '';
    else if (table.value) loadInfo();
});

async function loadInfo() {
    info.value = null;
    if (!table.value) return;
    const r = await api(`${BASE}/ops/info?table=${encodeURIComponent(table.value)}`);
    if (!r.ok) { error.value = r.body?.message ?? `Could not load the table (${r.status}).`; return; }
    const i = r.body;
    info.value = i;
    if (props.part === 'structure' && !structure.value) loadStructure();
    rename.name = i.table;
    Object.assign(opt, { comment: i.comment ?? '', engine: i.engine ?? '', collation: i.collation ?? '', convert: false, auto_increment: i.auto_increment ?? '', row_format: i.row_format ?? '' });
    Object.assign(copy, { name: `${i.table}_copy`, mode: 'structure_data', drop: false, auto_increment: false, constraints: true, switchTo: false });
}
function clearTable() { table.value = ''; info.value = null; structure.value = null; edit.open = false; error.value = ''; }

// ---- Structure (phpMyAdmin "Structure" tab): columns with Change / Drop ----
const structure = ref(null);
async function loadStructure() {
    structure.value = null;
    if (!table.value) return;
    const r = await api(`${BASE}/ops/structure?table=${encodeURIComponent(table.value)}`);
    if (r.ok) structure.value = r.body;
    else error.value = r.body?.message ?? `Could not load the columns (${r.status}).`;
}
const edit = reactive({ open: false, column: '', name: '', base: 'varchar', args: '', unsigned: false, collation: '', nullable: false, kind: 'none', value: '', comment: '', auto: false, error: '' });
const NUMERIC = ['tinyint', 'smallint', 'mediumint', 'int', 'bigint', 'decimal', 'float', 'double'];
const TEXTUAL = ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext', 'enum', 'set'];
const NO_LITERAL = ['tinytext', 'text', 'mediumtext', 'longtext', 'tinyblob', 'blob', 'mediumblob', 'longblob', 'json'];
const editNameTaken = computed(() => !!structure.value?.columns.some((c) => c.name.toLowerCase() === edit.name.trim().toLowerCase() && c.name.toLowerCase() !== edit.column.toLowerCase()));
const editNameBad = computed(() => !/^[A-Za-z0-9_]{1,64}$/.test(edit.name.trim()));
const editTextual = computed(() => TEXTUAL.includes(edit.base));
const editNumeric = computed(() => NUMERIC.includes(edit.base));
const editNeedsArgs = computed(() => ['enum', 'set', 'varchar', 'varbinary'].includes(edit.base) && !edit.args.trim());
const editKinds = computed(() => [
    ['none', 'None'], ['null', 'NULL'], ['value', 'As defined'], ['current_timestamp', 'CURRENT_TIMESTAMP'],
].filter(([k]) => !(k === 'current_timestamp' && !['datetime', 'timestamp'].includes(edit.base)) && !(k === 'value' && NO_LITERAL.includes(edit.base))));
const editInvalid = computed(() => editNameBad.value || editNameTaken.value || editNeedsArgs.value || (edit.kind === 'null' && !edit.nullable));

function openChange(c) {
    const m = /^([a-z]+)(?:\((.*)\))?/i.exec(c.type) ?? [];
    Object.assign(edit, {
        open: true, column: c.name, name: c.name, base: (m[1] ?? c.data_type).toLowerCase(), args: m[2] ?? '', unsigned: c.unsigned,
        collation: c.collation ?? '', nullable: c.nullable, kind: c.default_kind === 'expression' ? 'none' : c.default_kind, value: c.default_kind === 'value' ? (c.default ?? '') : '',
        comment: c.comment ?? '', auto: /auto_increment/i.test(c.extra), error: '',
    });
}
async function saveChange() {
    if (editInvalid.value) return;
    const payload = {
        column: edit.column, col_name: edit.name.trim(), col_type: edit.base + (edit.args.trim() ? `(${edit.args.trim()})` : ''), col_unsigned: edit.unsigned,
        col_collation: editTextual.value ? edit.collation || null : null, col_null: edit.nullable, col_default_kind: edit.auto ? 'none' : edit.kind,
        col_default: edit.kind === 'value' ? edit.value : null, col_comment: edit.comment,
    };
    const renamed = edit.name.trim() !== edit.column;
    if (await perform('column_change', payload, { title: 'Change column?', message: `ALTER TABLE "${table.value}" CHANGE "${edit.column}"${renamed ? ` → "${edit.name.trim()}"` : ''}. Changing the type can alter or lose data and rebuilds the table.`, confirmText: 'Change column', tone: 'danger' })) {
        edit.open = false;
        await Promise.all([loadStructure(), loadInfo()]);
    }
}
async function dropColumn(c) {
    const typed = await promptDialog({ title: `Drop column "${c.name}"?`, message: `The column and all its values are removed from "${table.value}" for good.\n\nType the column name "${c.name}" to confirm.`, inputLabel: 'Column name', confirmText: 'Continue', tone: 'danger' });
    if (typed === null) return;
    if (typed.trim().toLowerCase() !== c.name.toLowerCase()) { error.value = 'The name you typed does not match the column.'; return; }
    if (await perform('column_drop', { column: c.name, confirm_name: typed.trim() }, { title: 'Drop column?', message: `Column "${c.name}" of "${table.value}" is dropped. The table structure before the change is saved in the Activity Log.`, confirmText: 'Drop column', tone: 'danger' })) {
        await Promise.all([loadStructure(), loadInfo()]);
    }
}
function defaultText(c) {
    return { none: 'None', null: 'NULL', current_timestamp: 'CURRENT_TIMESTAMP', expression: c.default ?? '(expression)', value: c.default }[c.default_kind];
}
function attrText(c) {
    return [c.unsigned ? 'UNSIGNED' : '', /on update/i.test(c.extra) ? 'on update CURRENT_TIMESTAMP' : ''].filter(Boolean).join(', ');
}
watch(table, (v) => { try { sessionStorage.setItem('schema:table', v ?? ''); } catch (e) { /* ignore */ } error.value = ''; edit.open = false; structure.value = null; loadInfo(); });

// POST one action behind the master password. Resolves true when it worked.
async function perform(action, payload, { title, message, confirmText, tone }) {
    error.value = '';
    let ok = false;
    await withMasterPin({ title, message, confirmText, tone }, async (pin) => {
        busy.value = action;
        const r = await api(`${BASE}/ops/${action}`, 'POST', { table: table.value, ...payload }, pinHeaders(pin));
        busy.value = '';
        if (r.ok) { ok = true; toast('success', r.body.message ?? 'Done.'); result.value = r.body; return null; }
        const pinErr = r.body?.errors?.master_password?.[0];
        if (pinErr) return pinErr;
        if (r.status === 429) return r.body?.message ?? 'Too many attempts.';
        error.value = r.body?.message ?? `Failed (${r.status}).`;
        return null;
    });
    if (ok) emit('done');
    return ok;
}
const result = ref(null);

async function refreshAfter(select) {
    await loadTables();
    if (select && select !== table.value) table.value = select; // the watcher reloads the info
    else await loadInfo();
}

async function doRename() {
    const to = rename.name.trim();
    if (!to || to === table.value) return;
    if (await perform('rename', { new_name: to }, { title: 'Rename table?', message: `"${table.value}" becomes "${to}". Code that still uses the old name will break.`, confirmText: 'Rename', tone: 'danger' })) await refreshAfter(result.value?.target ?? to.toLowerCase());
}

async function doOptions() {
    const payload = {
        comment: opt.comment, engine: opt.engine || null, collation: opt.collation || null, convert_columns: opt.convert,
        auto_increment: opt.auto_increment === '' ? null : Number(opt.auto_increment), row_format: opt.row_format || null,
    };
    if (await perform('options', payload, { title: 'Change table options?', message: `ALTER TABLE "${table.value}". Changing the engine, collation or ROW_FORMAT rebuilds the table, which can take a while on big tables.`, confirmText: 'Apply' })) await refreshAfter();
}

async function doCopy() {
    const to = copy.name.trim();
    if (!to) return;
    const what = { structure: 'structure only', structure_data: 'structure and data', data: 'data only' }[copy.mode];
    const payload = { new_name: to, mode: copy.mode, drop_target: copy.drop, with_auto_increment: copy.auto_increment, with_constraints: copy.constraints };
    const danger = copy.drop || copy.mode === 'data';
    if (await perform('copy', payload, { title: 'Copy table?', message: `"${table.value}" is copied to "${to}" (${what}).${copy.drop ? ' An existing table with that name is dropped first.' : ''}`, confirmText: 'Copy', tone: danger ? 'danger' : undefined })) {
        await refreshAfter(copy.switchTo ? result.value?.target ?? to.toLowerCase() : null);
    }
}

const DESTRUCTIVE = {
    truncate: { title: 'Empty the table (TRUNCATE)?', msg: 'All rows are removed at once and AUTO_INCREMENT restarts. This cannot be undone.', confirm: 'Truncate' },
    delete: { title: 'Empty the table (DELETE FROM)?', msg: 'All rows are deleted one by one; AUTO_INCREMENT is kept. This cannot be undone.', confirm: 'Delete rows' },
    drop: { title: 'Delete the table (DROP)?', msg: 'The table and all its data are removed for good. The structure is saved in the Activity Log.', confirm: 'Drop table' },
};
async function doDestructive(action) {
    const d = DESTRUCTIVE[action];
    const typed = await promptDialog({ title: d.title, message: `${d.msg}\n\nType the table name "${table.value}" to confirm.`, inputLabel: 'Table name', confirmText: 'Continue', tone: 'danger' });
    if (typed === null) return;
    if (typed.trim().toLowerCase() !== table.value.toLowerCase()) { error.value = 'The name you typed does not match the table.'; return; }
    if (await perform(action, { confirm_name: typed.trim() }, { title: d.title, message: `Table "${table.value}". ${d.msg}`, confirmText: d.confirm, tone: 'danger' })) {
        if (action === 'drop') { table.value = ''; info.value = null; await loadTables(); } else await refreshAfter();
    }
}
</script>

<template>
    <div class="op">
        <p class="op-intro">{{ part === 'structure' ? 'View, change or drop the columns of a table.' : 'Rename, change options, copy, empty or drop a table.' }} Every change needs your master password and is written to the Activity Log.</p>

        <div class="op-pick">
            <div class="op-pick-sel">
                <label class="form-label small mb-1">Table</label>
                <div class="d-flex gap-2 align-items-center">
                    <div class="flex-grow-1 min-w-0"><SearchSelect v-model="table" :options="options" placeholder="Choose a table…" /></div>
                    <button v-if="table" type="button" class="btn btn-sm btn-outline-secondary flex-none text-nowrap" title="Unselect this table" @click="clearTable"><i class="bi bi-x-lg me-1"></i>Clear</button>
                </div>
            </div>
            <div v-if="info" class="op-chips">
                <span class="op-chip"><i class="bi bi-database"></i>{{ info.database }}</span>
                <span class="op-chip"><i class="bi bi-cpu"></i>{{ info.engine }}</span>
                <span class="op-chip"><i class="bi bi-translate"></i>{{ info.collation }}</span>
                <span class="op-chip"><i class="bi bi-list-ol"></i>~{{ info.rows.toLocaleString() }} rows</span>
                <span v-if="isProtected" class="op-chip warn"><i class="bi bi-shield-lock"></i>protected</span>
            </div>
        </div>

        <div v-if="error" class="alert alert-danger small py-2"><i class="bi bi-exclamation-triangle me-1"></i>{{ error }}</div>
        <div v-if="isProtected" class="alert alert-warning small py-2"><i class="bi bi-shield-lock me-1"></i>"{{ info.table }}" is protected (logins, settings, secrets or access rules). It can only be copied as structure.</div>
        <div v-if="!info && !error" class="op-empty"><i class="bi bi-table"></i>Choose a table to {{ part === 'structure' ? 'see its columns' : 'see what you can do with it' }}.</div>

        <!-- Structure: columns with Change / Drop -->
        <div v-if="info && part === 'structure'" class="op-card op-struct">
            <div class="op-head"><span class="op-ic" style="--c:#0891b2"><i class="bi bi-layout-text-sidebar-reverse"></i></span><div><h6>Structure</h6><p>Columns of "{{ info.table }}". Change or drop a column; each change asks for your master password.</p></div></div>
            <div v-if="!structure" class="op-hint">Loading columns…</div>
            <div v-else class="table-responsive">
                <table class="table table-sm table-hover align-middle op-tbl mb-0 table-keep">
                    <thead><tr><th>#</th><th>Name</th><th>Type</th><th>Collation</th><th>Attributes</th><th>Null</th><th>Default</th><th>Comments</th><th>Extra</th><th class="text-end">Action</th></tr></thead>
                    <tbody>
                        <tr v-for="c in structure.columns" :key="c.name">
                            <td class="text-muted">{{ c.position }}</td>
                            <td class="fw-semibold text-nowrap">
                                {{ c.name }}
                                <i v-if="c.primary" class="bi bi-key-fill text-warning ms-1" title="Primary key"></i>
                                <i v-else-if="c.unique" class="bi bi-key text-primary ms-1" title="Unique"></i>
                                <i v-else-if="c.index" class="bi bi-key text-secondary ms-1" title="Indexed"></i>
                                <i v-if="c.fk" class="bi bi-link-45deg text-info ms-1" title="Foreign key"></i>
                            </td>
                            <td class="text-nowrap"><code>{{ c.type.replace(/\s*unsigned/i, '') }}</code></td>
                            <td class="text-muted small">{{ c.collation }}</td>
                            <td class="small">{{ attrText(c) }}</td>
                            <td>{{ c.nullable ? 'Yes' : 'No' }}</td>
                            <td class="small" :class="{ 'text-muted fst-italic': ['none', 'null'].includes(c.default_kind) }">{{ defaultText(c) }}</td>
                            <td class="small text-muted">{{ c.comment }}</td>
                            <td class="small text-muted">{{ c.extra }}</td>
                            <td class="text-end text-nowrap">
                                <button type="button" class="btn btn-sm btn-link py-0" :disabled="isProtected || !!busy || c.generated" :title="isProtected ? 'Protected table' : c.generated ? 'Generated column' : 'Change this column'" @click="openChange(c)"><i class="bi bi-pencil me-1"></i>Change</button>
                                <button type="button" class="btn btn-sm btn-link text-danger py-0" :disabled="isProtected || !!busy || c.primary || c.fk || structure.columns.length < 2" :title="isProtected ? 'Protected table' : c.primary ? 'Part of the primary key' : c.fk ? 'Used by a foreign key' : 'Drop this column'" @click="dropColumn(c)"><i class="bi bi-x-circle me-1"></i>Drop</button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Change column -->
        <div v-if="edit.open" class="op-modal" @mousedown.self="edit.open = false">
            <div class="op-dialog" role="dialog" aria-modal="true">
                <div class="op-head"><span class="op-ic" style="--c:#2563eb"><i class="bi bi-pencil-square"></i></span><div><h6>Change column "{{ edit.column }}"</h6><p>Table "{{ info?.table }}". Needs your master password.</p></div><button type="button" class="btn-close ms-auto" aria-label="Close" @click="edit.open = false"></button></div>
                <div class="op-form">
                    <div class="op-span2">
                        <label class="op-lbl">Name</label>
                        <input v-model="edit.name" class="form-control form-control-sm" :class="{ 'is-invalid': editNameBad || editNameTaken }" maxlength="64" />
                        <div v-if="editNameBad" class="op-st bad mt-1">Use only letters, numbers and underscores.</div>
                        <div v-else-if="editNameTaken" class="op-st bad mt-1">Already taken: another column has this name.</div>
                    </div>
                    <div><label class="op-lbl">Type</label>
                        <select v-model="edit.base" class="form-select form-select-sm"><option v-for="t in structure?.types ?? []" :key="t" :value="t">{{ t }}</option></select></div>
                    <div><label class="op-lbl">Length / values</label>
                        <input v-model="edit.args" class="form-control form-control-sm" :class="{ 'is-invalid': editNeedsArgs }" :placeholder="['enum', 'set'].includes(edit.base) ? `'a','b','c'` : 'e.g. 255 or 10,2'" /></div>
                    <div v-if="editTextual"><label class="op-lbl">Collation</label>
                        <select v-model="edit.collation" class="form-select form-select-sm"><option value="">(table default)</option><option v-for="c in structure?.collations ?? []" :key="c" :value="c">{{ c }}</option></select></div>
                    <div v-if="!edit.auto"><label class="op-lbl">Default</label>
                        <select v-model="edit.kind" class="form-select form-select-sm"><option v-for="[k, l] in editKinds" :key="k" :value="k">{{ l }}</option></select></div>
                    <div v-if="!edit.auto && edit.kind === 'value'"><label class="op-lbl">Default value</label><input v-model="edit.value" class="form-control form-control-sm" maxlength="255" /></div>
                    <div class="op-span2"><label class="op-lbl">Comment</label><input v-model="edit.comment" class="form-control form-control-sm" maxlength="1024" /></div>
                    <label class="op-chk"><input v-model="edit.nullable" type="checkbox" class="form-check-input" :disabled="edit.auto" /><span>Null (allow empty)</span></label>
                    <label v-if="editNumeric" class="op-chk"><input v-model="edit.unsigned" type="checkbox" class="form-check-input" /><span>Unsigned</span></label>
                    <div v-if="edit.auto" class="op-hint op-span2"><i class="bi bi-info-circle me-1"></i>This column is AUTO_INCREMENT; it stays that way and cannot have a default.</div>
                </div>
                <div v-if="edit.kind === 'null' && !edit.nullable" class="op-st bad mt-2">DEFAULT NULL needs "Null" ticked.</div>
                <div class="op-foot d-flex justify-content-end gap-2">
                    <button type="button" class="btn btn-sm btn-outline-secondary" @click="edit.open = false">Cancel</button>
                    <button type="button" class="btn btn-sm btn-primary" :disabled="editInvalid || !!busy" @click="saveChange"><i class="bi bi-check2 me-1"></i>{{ busy === 'column_change' ? 'Saving…' : 'Save' }}</button>
                </div>
            </div>
        </div>

        <div v-if="info && part === 'ops'" class="op-grid mt-3">
            <!-- Rename / move -->
            <fieldset class="op-card" :disabled="isProtected || !!busy">
                <div class="op-head"><span class="op-ic" style="--c:#2563eb"><i class="bi bi-arrow-left-right"></i></span><div><h6>Rename / move</h6><p>Give the table a new name (RENAME TABLE).</p></div></div>
                <label class="op-lbl">New name</label>
                <div class="op-path">
                    <span class="op-db" :title="'Database ' + info.database"><i class="bi bi-database me-1"></i>{{ info.database }}</span><span class="op-dot">.</span>
                    <input v-model="rename.name" class="form-control form-control-sm" :class="{ 'is-invalid': ['invalid', 'taken'].includes(renameState), 'is-valid': renameState === 'free' }" maxlength="64" placeholder="new table name" @keyup.enter="renameState === 'free' && doRename()" />
                </div>
                <div v-if="renameState === 'free'" class="op-st ok"><i class="bi bi-check-circle me-1"></i>Name is available.</div>
                <div v-else-if="renameState === 'taken'" class="op-st bad"><i class="bi bi-x-circle me-1"></i>Already taken: a table with this name exists.</div>
                <div v-else-if="renameState === 'invalid'" class="op-st bad"><i class="bi bi-x-circle me-1"></i>Use only letters, numbers and underscores.</div>
                <div v-else-if="renameState === 'same'" class="op-st"><i class="bi bi-info-circle me-1"></i>This is the current name.</div>
                <div class="op-foot"><button type="button" class="btn btn-sm btn-primary" :disabled="renameState !== 'free'" @click="doRename"><i class="bi bi-check2 me-1"></i>{{ busy === 'rename' ? 'Renaming…' : 'Rename' }}</button></div>
            </fieldset>

            <!-- Table options -->
            <fieldset class="op-card" :disabled="isProtected || !!busy">
                <div class="op-head"><span class="op-ic" style="--c:#7c3aed"><i class="bi bi-sliders"></i></span><div><h6>Table options</h6><p>Comment, engine, collation, AUTO_INCREMENT, ROW_FORMAT.</p></div></div>
                <div class="op-form">
                    <div class="op-span2"><label class="op-lbl">Table comment</label><input v-model="opt.comment" class="form-control form-control-sm" maxlength="2048" placeholder="optional" /></div>
                    <div><label class="op-lbl">Storage engine</label><select v-model="opt.engine" class="form-select form-select-sm"><option v-for="e in info.engines" :key="e" :value="e">{{ e }}</option></select></div>
                    <div><label class="op-lbl">ROW_FORMAT</label><select v-model="opt.row_format" class="form-select form-select-sm"><option v-for="f in info.row_formats" :key="f" :value="f">{{ f }}</option></select></div>
                    <div><label class="op-lbl">Collation</label><select v-model="opt.collation" class="form-select form-select-sm"><option v-for="c in info.collations" :key="c" :value="c">{{ c }}</option></select></div>
                    <div><label class="op-lbl">AUTO_INCREMENT</label><input v-model="opt.auto_increment" type="number" min="1" class="form-control form-control-sm" /></div>
                    <label class="op-chk op-span2"><input v-model="opt.convert" type="checkbox" class="form-check-input" /><span>Change all column collations too</span></label>
                </div>
                <div class="op-foot"><button type="button" class="btn btn-sm btn-primary" @click="doOptions"><i class="bi bi-check2 me-1"></i>{{ busy === 'options' ? 'Applying…' : 'Apply options' }}</button></div>
            </fieldset>

            <!-- Copy -->
            <fieldset class="op-card" :disabled="!!busy">
                <div class="op-head"><span class="op-ic" style="--c:#059669"><i class="bi bi-copy"></i></span><div><h6>Copy table</h6><p>Make a new table from this one.</p></div></div>
                <label class="op-lbl">Copy to</label>
                <div class="op-path">
                    <span class="op-db" :title="'Database ' + info.database"><i class="bi bi-database me-1"></i>{{ info.database }}</span><span class="op-dot">.</span>
                    <input v-model="copy.name" class="form-control form-control-sm" :class="{ 'is-invalid': copyState === 'invalid' || copyState === 'same' || (copyState === 'taken' && copyBlocked), 'is-valid': !copyBlocked && copyState !== 'empty' }" maxlength="64" />
                </div>
                <div v-if="copyState === 'invalid'" class="op-st bad"><i class="bi bi-x-circle me-1"></i>Use only letters, numbers and underscores.</div>
                <div v-else-if="copyState === 'same'" class="op-st bad"><i class="bi bi-x-circle me-1"></i>The copy needs a different name.</div>
                <div v-else-if="copy.mode === 'data'" :class="['op-st', copyState === 'taken' ? 'ok' : 'bad']"><i :class="['bi me-1', copyState === 'taken' ? 'bi-check-circle' : 'bi-x-circle']"></i>{{ copyState === 'taken' ? 'Existing table found: data will be added to it.' : 'Data only needs an existing table with this name.' }}</div>
                <div v-else-if="copyState === 'taken'" :class="['op-st', copy.drop ? 'warn' : 'bad']"><i class="bi bi-exclamation-circle me-1"></i>{{ copy.drop ? 'Already exists: it will be dropped and replaced.' : 'Already taken. Tick "Replace the target" to overwrite it.' }}</div>
                <div v-else-if="copyState === 'free'" class="op-st ok"><i class="bi bi-check-circle me-1"></i>Name is available.</div>
                <div class="op-seg">
                    <label :class="{ on: copy.mode === 'structure' }"><input v-model="copy.mode" type="radio" value="structure" /><i class="bi bi-diagram-3"></i>Structure only</label>
                    <label :class="{ on: copy.mode === 'structure_data', off: isProtected }"><input v-model="copy.mode" type="radio" value="structure_data" :disabled="isProtected" /><i class="bi bi-database-down"></i>Structure + data</label>
                    <label :class="{ on: copy.mode === 'data', off: isProtected }"><input v-model="copy.mode" type="radio" value="data" :disabled="isProtected" /><i class="bi bi-table"></i>Data only</label>
                </div>
                <div v-if="copy.mode === 'data'" class="op-hint">Data only copies into an existing table that has the same columns.</div>
                <div class="op-checks">
                    <label class="op-chk"><input v-model="copy.drop" type="checkbox" class="form-check-input" :disabled="copy.mode === 'data'" /><span>Replace the target if it exists (DROP TABLE)</span></label>
                    <label class="op-chk"><input v-model="copy.auto_increment" type="checkbox" class="form-check-input" /><span>Keep the AUTO_INCREMENT value</span></label>
                    <label class="op-chk"><input v-model="copy.constraints" type="checkbox" class="form-check-input" :disabled="copy.mode === 'data'" /><span>Copy foreign-key constraints</span></label>
                    <label class="op-chk"><input v-model="copy.switchTo" type="checkbox" class="form-check-input" /><span>Switch to the copied table afterwards</span></label>
                </div>
                <div class="op-foot"><button type="button" class="btn btn-sm btn-primary" :disabled="copyBlocked" @click="doCopy"><i class="bi bi-check2 me-1"></i>{{ busy === 'copy' ? 'Copying…' : 'Copy table' }}</button></div>
            </fieldset>

            <!-- Danger zone -->
            <fieldset class="op-card op-danger" :disabled="isProtected || !!busy">
                <div class="op-head"><span class="op-ic" style="--c:#dc2626"><i class="bi bi-exclamation-octagon"></i></span><div><h6>Danger zone</h6><p>Cannot be undone. Needs the table name and your master password.</p></div></div>
                <div class="op-act">
                    <i class="bi bi-eraser"></i><div><b>Empty (TRUNCATE)</b><span>Remove all rows fast; AUTO_INCREMENT restarts.</span></div>
                    <button type="button" class="btn btn-sm btn-outline-danger" @click="doDestructive('truncate')">Truncate</button>
                </div>
                <div class="op-act">
                    <i class="bi bi-trash3"></i><div><b>Empty (DELETE FROM)</b><span>Delete all rows one by one; AUTO_INCREMENT is kept.</span></div>
                    <button type="button" class="btn btn-sm btn-outline-danger" @click="doDestructive('delete')">Delete rows</button>
                </div>
                <div class="op-act">
                    <i class="bi bi-x-octagon"></i><div><b>Drop the table (DROP)</b><span>Remove the table and its data for good.</span></div>
                    <button type="button" class="btn btn-sm btn-danger" @click="doDestructive('drop')">Drop table</button>
                </div>
                <div v-if="isProtected" class="op-hint"><i class="bi bi-shield-lock me-1"></i>Blocked: this table is protected.</div>
            </fieldset>
        </div>
    </div>
</template>

<style scoped>
.op-intro { margin: 0 0 14px; font-size: .84rem; color: var(--text-muted); }
@media (max-width: 767.98px) {
    .op-pick-sel { flex: 1 1 100%; min-width: 0; }
    .op-card { padding: 12px; }
    .op-path { flex-wrap: wrap; }
    .op-db { max-width: 100%; }
    .op-foot .btn { flex: 1 1 auto; }
    .op-dialog { padding: 14px; border-radius: 12px; }
}
.op-pick { display: flex; flex-wrap: wrap; gap: 12px 18px; align-items: flex-end; margin-bottom: 14px; }
.op-pick-sel { flex: 0 1 460px; min-width: 260px; }
.op-chips { display: flex; flex-wrap: wrap; gap: 6px; padding-bottom: 4px; }
.op-chip { display: inline-flex; align-items: center; gap: 5px; font-size: .74rem; padding: 3px 10px; border-radius: 999px; background: var(--bs-tertiary-bg, #f1f5f9); color: var(--text-muted); }
.op-chip.warn { background: #fef3c7; color: #92400e; }
.op-empty { text-align: center; padding: 38px 10px; color: var(--text-muted); font-size: .88rem; border: 1px dashed var(--bs-border-color, #dee2e6); border-radius: 10px; }
.op-empty i { display: block; font-size: 1.8rem; margin-bottom: 6px; opacity: .5; }
.op-grid { display: grid; gap: 14px; grid-template-columns: repeat(auto-fit, minmax(min(100%, 430px), 1fr)); align-items: stretch; }
.op-card { display: flex; flex-direction: column; border: 1px solid var(--bs-border-color, #dee2e6); border-radius: 12px; padding: 16px; margin: 0; min-width: 0; background: var(--bs-body-bg, #fff); }
.op-card:disabled { opacity: .6; }
.op-head { display: flex; gap: 12px; align-items: center; margin-bottom: 14px; }
.op-head h6 { margin: 0; font-size: .95rem; font-weight: 700; }
.op-head p { margin: 2px 0 0; font-size: .76rem; color: var(--text-muted); }
.op-ic { flex: none; width: 38px; height: 38px; border-radius: 10px; display: grid; place-items: center; font-size: 1.1rem; color: var(--c); background: color-mix(in srgb, var(--c) 12%, transparent); }
.op-lbl { display: block; font-size: .72rem; font-weight: 600; text-transform: uppercase; letter-spacing: .03em; color: var(--text-muted); margin-bottom: 4px; }
.op-path { display: flex; align-items: center; gap: 6px; margin-bottom: 10px; }
.op-path .form-control { flex: 1; min-width: 0; }
.op-db { flex: none; max-width: 45%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: .8rem; padding: 5px 10px; border-radius: 8px; background: var(--bs-tertiary-bg, #eef2f7); color: var(--text-muted); }
.op-dot { color: var(--text-muted); font-weight: 700; }
.op-form { display: grid; grid-template-columns: 1fr 1fr; gap: 10px 12px; }
.op-span2 { grid-column: 1 / -1; }
.op-chk { display: flex; align-items: center; gap: 8px; font-size: .82rem; margin: 0; cursor: pointer; }
.op-chk .form-check-input { margin: 0; flex: none; }
.op-checks { display: grid; gap: 7px; margin-top: 12px; }
.op-seg { display: grid; grid-template-columns: repeat(3, 1fr); gap: 6px; margin: 4px 0 8px; }
.op-seg label { display: flex; flex-direction: column; align-items: center; gap: 3px; text-align: center; font-size: .76rem; padding: 9px 4px; border: 1px solid var(--bs-border-color, #dee2e6); border-radius: 10px; cursor: pointer; }
.op-seg label i { font-size: 1.1rem; }
.op-seg label.on { border-color: #059669; background: #ecfdf5; color: #047857; font-weight: 600; }
.op-seg label.off { opacity: .45; cursor: not-allowed; }
.op-seg input { display: none; }
.op-st { font-size: .76rem; margin: -4px 0 8px; color: var(--text-muted); }
.op-st.ok { color: #059669; }
.op-st.bad { color: #dc2626; }
.op-st.warn { color: #b45309; }
.op-struct { margin-bottom: 14px; }
.op-tbl th { font-size: .72rem; text-transform: uppercase; letter-spacing: .03em; color: var(--text-muted); white-space: nowrap; }
.op-tbl td { font-size: .84rem; }
.op-modal { position: fixed; inset: 0; z-index: 2000; background: rgba(15, 23, 42, .45); display: grid; place-items: center; padding: 16px; }
.op-dialog { width: min(620px, 100%); max-height: 92vh; overflow: auto; background: var(--bs-body-bg, #fff); border-radius: 14px; padding: 20px; box-shadow: 0 20px 50px rgba(0, 0, 0, .3); }
.op-hint { font-size: .75rem; color: var(--text-muted); margin-top: 6px; }
.op-foot { margin-top: auto; padding-top: 14px; text-align: right; }
.op-danger { border-color: #fecaca; }
.op-act { display: flex; align-items: center; gap: 12px; padding: 10px 0; border-top: 1px solid var(--bs-border-color, #eee); }
.op-act > i { flex: none; font-size: 1.15rem; color: #dc2626; width: 24px; text-align: center; }
.op-act > div { flex: 1; min-width: 0; }
.op-act b { display: block; font-size: .85rem; }
.op-act span { display: block; font-size: .74rem; color: var(--text-muted); }
.op-act .btn { flex: none; }
</style>
