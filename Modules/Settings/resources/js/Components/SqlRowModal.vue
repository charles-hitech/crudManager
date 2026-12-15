<script setup>
import { computed, onMounted, ref } from 'vue';
import { pinHeaders, withMasterPin } from '@/composables/useConfirm.js';
import { toast } from './useToast.js';
import { api } from './crudApi.js';

// One row of the SQL query result: "view" shows every column, "edit" is a form with a field per column.
// The server decides what is read-only (primary key, generated, encrypted / secret values) and checks everything again.
const props = defineProps({ table: String, id: [String, Number], mode: { type: String, default: 'view' } });
const emit = defineEmits(['close', 'saved', 'edit', 'delete']);

const loading = ref(true);
const error = ref('');
const info = ref(null);
const form = ref({});
const isNull = ref({});
const saving = ref(false);
const edit = computed(() => props.mode === 'edit');

async function load() {
    loading.value = true; error.value = '';
    const r = await api(`/settings/system-monitor/migrate/schema/rows/show?table=${encodeURIComponent(props.table)}&id=${encodeURIComponent(props.id)}`);
    loading.value = false;
    if (!r.ok) { error.value = r.body?.message || `Could not load the row (${r.status}).`; return; }
    info.value = r.body;
    const f = {}; const n = {};
    for (const c of r.body.columns) {
        const v = r.body.row[c.name];
        n[c.name] = v === null || v === undefined;
        f[c.name] = n[c.name] ? '' : (typeof v === 'object' ? JSON.stringify(v) : String(v));
    }
    form.value = f; isNull.value = n;
}
onMounted(load);

const original = (c) => info.value.row[c.name];
function changedValues() {
    const out = {};
    for (const c of info.value.columns) {
        if (c.readonly) continue;
        const o = original(c);
        const was = o === null || o === undefined ? null : String(o);
        const now = isNull.value[c.name] ? null : form.value[c.name];
        if (was !== now && !(was !== null && now !== null && c.input === 'number' && Number(was) === Number(now))) out[c.name] = now;
    }
    return out;
}
const changed = computed(() => (info.value && edit.value ? Object.keys(changedValues()) : []));
const show = (v) => (v === null || v === undefined ? null : typeof v === 'object' ? JSON.stringify(v) : String(v));
const copy = (v) => navigator.clipboard?.writeText(v ?? '').then(() => toast('success', 'Copied.'), () => toast('danger', 'Could not copy.'));

async function save() {
    const values = changedValues();
    if (!Object.keys(values).length || saving.value) return;
    await withMasterPin({
        title: 'Save changes?',
        message: `${Object.keys(values).length} column${Object.keys(values).length === 1 ? '' : 's'} of "${props.table}" (${info.value.pk} = ${props.id}) will be changed: ${Object.keys(values).join(', ')}. The old and new values are written to the Activity Log.`,
        confirmText: 'Save',
        tone: 'danger',
    }, async (pin) => {
        saving.value = true;
        const r = await api('/settings/system-monitor/migrate/schema/rows/update', 'POST', { table: props.table, id: String(props.id), values }, pinHeaders(pin));
        saving.value = false;
        if (r.ok) {
            toast('success', 'Row updated.');
            emit('saved', { id: String(props.id), values });
            return null;
        }
        const pinError = r.body?.errors?.master_password?.[0] ?? (r.status === 429 ? r.body?.message : null);
        if (pinError) return pinError;
        error.value = r.body?.message || `Save failed (${r.status}).`;
        return null;
    });
}
</script>

<template>
    <div class="srm-back" @mousedown.self="emit('close')" @keydown.esc="emit('close')" tabindex="-1">
        <div class="srm" role="dialog" aria-modal="true">
            <div class="srm-head">
                <div class="srm-title">
                    <span class="srm-ic" :class="edit ? 'e' : 'v'"><i class="bi" :class="edit ? 'bi-pencil-square' : 'bi-eye'"></i></span>
                    <div>
                        <b>{{ edit ? 'Edit row' : 'Row details' }}</b>
                        <small><code>{{ table }}</code> · {{ info?.pk || 'id' }} = {{ id }}</small>
                    </div>
                </div>
                <button type="button" class="btn-close" aria-label="Close" @click="emit('close')"></button>
            </div>

            <div class="srm-body">
                <div v-if="loading" class="text-muted p-3">Loading…</div>
                <div v-else-if="!info" class="alert alert-danger small mb-0">{{ error }}</div>
                <template v-else>
                    <div v-if="error" class="alert alert-danger small">{{ error }}</div>
                    <div v-if="!edit" class="srm-list">
                        <div v-for="c in info.columns" :key="c.name" class="srm-row">
                            <div class="srm-k">{{ c.name }}<small>{{ c.type }}</small></div>
                            <div class="srm-v">
                                <span v-if="c.hidden" class="srm-lock"><i class="bi bi-lock me-1"></i>protected</span>
                                <span v-else-if="show(info.row[c.name]) === null" class="srm-null">NULL</span>
                                <span v-else class="srm-text">{{ show(info.row[c.name]) }}</span>
                            </div>
                            <button v-if="!c.hidden && show(info.row[c.name]) !== null" type="button" class="srm-copy" title="Copy value" @click="copy(show(info.row[c.name]))"><i class="bi bi-clipboard"></i></button>
                        </div>
                    </div>
                    <div v-else class="srm-form">
                        <div v-for="c in info.columns" :key="c.name" class="srm-f" :class="{ ro: c.readonly, wide: c.input === 'textarea' }">
                            <label :for="'f-' + c.name">{{ c.name }} <small>{{ c.type }}</small>
                                <span v-if="c.readonly" class="srm-badge"><i class="bi bi-lock-fill me-1"></i>{{ c.reason }}</span>
                            </label>
                            <div v-if="c.readonly" class="srm-ro">{{ c.hidden ? '••••••••' : (show(info.row[c.name]) ?? 'NULL') }}</div>
                            <template v-else>
                                <select v-if="c.input === 'select'" :id="'f-' + c.name" v-model="form[c.name]" class="form-select form-select-sm" :disabled="isNull[c.name]">
                                    <option v-for="o in c.options" :key="o" :value="o">{{ o }}</option>
                                </select>
                                <textarea v-else-if="c.input === 'textarea'" :id="'f-' + c.name" v-model="form[c.name]" rows="4" class="form-control form-control-sm" :disabled="isNull[c.name]"></textarea>
                                <input v-else :id="'f-' + c.name" v-model="form[c.name]" :type="c.input === 'number' ? 'number' : 'text'" step="any" class="form-control form-control-sm" :disabled="isNull[c.name]" autocomplete="off" />
                                <label v-if="c.nullable" class="srm-nullbox"><input v-model="isNull[c.name]" type="checkbox" class="form-check-input" /> NULL</label>
                            </template>
                        </div>
                    </div>
                </template>
            </div>

            <div class="srm-foot">
                <template v-if="info && !edit">
                    <button type="button" class="btn btn-sm btn-outline-danger me-auto" @click="emit('delete', String(id))"><i class="bi bi-trash me-1"></i>Delete</button>
                    <button type="button" class="btn btn-sm btn-primary" @click="emit('edit', String(id))"><i class="bi bi-pencil me-1"></i>Edit</button>
                </template>
                <template v-else-if="info">
                    <span class="small text-muted me-auto">{{ changed.length ? `${changed.length} changed: ${changed.join(', ')}` : 'No changes yet' }}</span>
                    <button type="button" class="btn btn-sm btn-primary" :disabled="!changed.length || saving" @click="save"><i class="bi bi-check2 me-1"></i>{{ saving ? 'Saving…' : 'Save changes' }}</button>
                </template>
                <button type="button" class="btn btn-sm btn-outline-secondary" @click="emit('close')">Close</button>
            </div>
        </div>
    </div>
</template>

<style scoped>
.srm-back { position: fixed; inset: 0; z-index: 1040; background: rgba(15, 23, 42, .5); display: flex; align-items: flex-start; justify-content: center; padding: 4vh 12px; overflow: auto; }
.srm { width: 100%; max-width: 980px; background: var(--card-bg, #fff); color: var(--text-main, inherit); border-radius: 16px; box-shadow: 0 24px 60px rgba(0,0,0,.3); display: flex; flex-direction: column; max-height: 92vh; }
.srm-head { display: flex; align-items: center; justify-content: space-between; gap: 1rem; padding: .9rem 1.1rem; border-bottom: 1px solid var(--card-border); }
.srm-title { display: flex; align-items: center; gap: .75rem; }
.srm-title b { display: block; font-size: 1rem; }
.srm-title small { color: var(--text-muted); }
.srm-ic { width: 2.3rem; height: 2.3rem; display: inline-flex; align-items: center; justify-content: center; border-radius: 10px; font-size: 1.1rem; }
.srm-ic.v { background: rgba(37, 99, 235, .12); color: #2563eb; }
.srm-ic.e { background: rgba(234, 88, 12, .14); color: #ea580c; }
.srm-body { padding: 1rem 1.1rem; overflow: auto; }
.srm-foot { display: flex; align-items: center; gap: .5rem; padding: .75rem 1.1rem; border-top: 1px solid var(--card-border); }
.srm-list { display: grid; grid-template-columns: 1fr 1fr; gap: 0 1.5rem; }
.srm-row { display: grid; grid-template-columns: 11rem 1fr auto; gap: .6rem; align-items: start; padding: .5rem 0; border-bottom: 1px solid var(--card-border); }
.srm-k { font-weight: 600; font-size: .82rem; word-break: break-all; }
.srm-k small { display: block; font-weight: 400; color: var(--text-muted); font-size: .68rem; }
.srm-v { font-size: .84rem; min-width: 0; }
.srm-text { white-space: pre-wrap; word-break: break-word; }
.srm-null { color: var(--text-muted); font-style: italic; opacity: .75; }
.srm-lock { color: var(--text-muted); font-size: .78rem; }
.srm-copy { border: 0; background: transparent; color: var(--text-muted); padding: 0 .25rem; opacity: 0; }
.srm-row:hover .srm-copy { opacity: 1; }
.srm-form { display: grid; grid-template-columns: 1fr 1fr; gap: .8rem 1.1rem; }
.srm-f.wide { grid-column: 1 / -1; }
.srm-f > label:first-child { display: flex; flex-wrap: wrap; align-items: baseline; gap: .4rem; font-size: .8rem; font-weight: 600; margin-bottom: 3px; }
.srm-f small { font-weight: 400; color: var(--text-muted); font-size: .68rem; }
.srm-badge { margin-left: auto; font-weight: 600; font-size: .66rem; color: var(--text-muted); background: rgba(128,128,128,.14); padding: 1px 8px; border-radius: 999px; }
.srm-ro { padding: .3rem .6rem; border: 1px dashed var(--card-border); border-radius: 8px; font-size: .84rem; color: var(--text-muted); background: rgba(128,128,128,.06); word-break: break-word; max-height: 6rem; overflow: auto; }
.srm-nullbox { display: inline-flex; align-items: center; gap: .35rem; margin-top: 4px; font-size: .72rem; color: var(--text-muted); }
@media (max-width: 767.98px) { .srm-list, .srm-form { grid-template-columns: 1fr; } .srm-row { grid-template-columns: 8rem 1fr auto; } .srm-copy { opacity: 1; } }
</style>
