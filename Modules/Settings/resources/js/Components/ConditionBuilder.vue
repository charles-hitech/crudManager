<script setup>
import { computed, nextTick, reactive, ref, watch } from 'vue';
import { api } from './crudApi.js';
import { confirmDialog } from '@/composables/useConfirm.js';
import SearchSelect from '@/Components/SearchSelect.vue';

// Rules for a data screen, written as sentences: [{ scope, target, logic, rules: [{ column, op, value }] }].
// Every rule is enforced by the server; the page only mirrors it.
const props = defineProps({
    modelValue: { type: Array, required: true },
    columns: { type: Array, required: true }, // the widget's config columns [{ name, label, field_type, options }]
    status: { type: Object, default: null }, // config.status ({ column, values }) so a status value is picked from a list
    canPush: Boolean,
    canPull: Boolean,
    table: { type: String, default: '' }, // for the "shows N of M rows" preview
    enabled: { type: Boolean, default: true }, // the screen's "Apply conditions" master switch
});
const emit = defineEmits(['enable']);

const SCOPES = [
    { key: 'list_filter', icon: 'funnel', tone: 'blue', where: 'The list', title: 'Only show rows…', hint: 'Rows that do not match are hidden from the list (and the counts, report and widgets).', example: 'Only rows where "Is POS customer" is No' },
    { key: 'row_action', icon: 'lock', tone: 'amber', where: 'Row buttons', title: 'Allow an action only when…', hint: 'Edit, Delete, Push or Pull is offered only for rows that match.', example: 'Push only when "Shopify status" is not synced' },
    { key: 'field_visible', icon: 'eye', tone: 'green', where: 'Add / edit form', title: 'Show a field only when…', hint: 'A form field appears only while the rule matches.', example: 'Show "Company name" only when "Type" is business' },
    { key: 'validation', icon: 'asterisk', tone: 'rose', where: 'Saving', title: 'Make a field required when…', hint: 'Saving fails if the field is empty while the rule matches.', example: '"Email" is required when "Status" is active' },
];
const scopeOf = (key) => SCOPES.find((s) => s.key === key);
const OPS = [
    ['=', 'is'], ['!=', 'is not'], ['>', 'is greater than'], ['<', 'is less than'], ['in', 'is one of'], ['not_in', 'is none of'],
    ['like', 'contains'], ['null', 'is empty'], ['not_null', 'has a value'],
];
const opLabel = (op) => OPS.find((o) => o[0] === op)?.[1] ?? op;
const noValue = (op) => op === 'null' || op === 'not_null';
const listOp = (op) => op === 'in' || op === 'not_in';

const byName = computed(() => Object.fromEntries(props.columns.map((c) => [c.name, c])));
const label = (name) => byName.value[name]?.label || name;
const colOpts = computed(() => props.columns.map((c) => ({ value: c.name, label: c.label === c.name ? c.name : `${c.label}  (${c.name})` })));
const formColOpts = computed(() => props.columns.filter((c) => c.show_in_form && !c.readonly).map((c) => ({ value: c.name, label: c.label })));
const actionOpts = computed(() => [
    { value: 'edit', label: 'Edit' }, { value: 'delete', label: 'Delete' },
    ...(props.canPush ? [{ value: 'push', label: 'Push to Shopify' }] : []),
    ...(props.canPull ? [{ value: 'pull', label: 'Pull from Erply' }] : []),
]);
const actionName = (t) => actionOpts.value.find((a) => a.value === t)?.label ?? t;

// What kind of value box a rule needs, from the column it looks at.
function choices(colName) {
    if (props.status?.column === colName && props.status.values?.length) return props.status.values.map((v) => ({ value: String(v.value), label: v.label || v.value }));
    const c = byName.value[colName];
    if (c?.field_type === 'select' && c.options?.length) return c.options.map((o) => ({ value: o.value, label: o.label }));
    if (c?.field_type === 'switch') return [{ value: '1', label: 'Yes' }, { value: '0', label: 'No' }];
    return null;
}
const inputType = (colName) => ({ number: 'number', date: 'date', datetime: 'date' })[byName.value[colName]?.field_type] ?? 'text';
const valueLabel = (r) => (choices(r.column)?.find((o) => o.value === String(r.value))?.label ?? r.value);

const rulePhrase = (r) => `"${label(r.column)}" ${opLabel(r.op)}${noValue(r.op) ? '' : ` "${valueLabel(r) || '…'}"`}`;
const joined = (c) => c.rules.map(rulePhrase).join(c.logic === 'OR' ? ' or ' : ' and ');
function sentence(c) {
    const when = joined(c);
    return {
        list_filter: `Only rows where ${when} are shown in the list.`,
        row_action: `${actionName(c.target)} is offered only for rows where ${when}.`,
        field_visible: `"${label(c.target)}" is shown in the form only when ${when}.`,
        validation: `"${label(c.target)}" must be filled in when ${when}.`,
    }[c.scope];
}
const bad = (r) => !noValue(r.op) && String(r.value ?? '').trim() === '';

// ---- editing ----
const firstCol = () => props.columns[0]?.name ?? '';
const blankRule = () => ({ column: firstCol(), op: '=', value: '' });
function defaultTarget(scope) {
    if (scope === 'row_action') return 'edit';
    if (scope === 'list_filter') return '';
    return formColOpts.value[0]?.value ?? firstCol();
}
// Rules start open; a finished one folds into its sentence. New / incomplete ones are always open.
const openSet = reactive(new WeakSet());
const isOpen = (c) => openSet.has(c) || c.rules.some(bad);
const toggleOpen = (c) => { if (openSet.has(c)) openSet.delete(c); else openSet.add(c); };
async function reveal(index) {
    await nextTick();
    const el = document.querySelector(`[data-cbid="${index}"]`);
    el?.scrollIntoView({ block: 'center', behavior: 'smooth' });
    el?.querySelector('input, select, button.cb-sel')?.focus?.({ preventScroll: true });
}
function push(c) {
    props.modelValue.push(c);
    openSet.add(props.modelValue[props.modelValue.length - 1]);
    reveal(props.modelValue.length - 1);
}
const add = (scope) => push({ scope, target: defaultTarget(scope), logic: 'AND', rules: [blankRule()] });
async function remove(i) {
    const c = props.modelValue[i];
    if (!(await confirmDialog({ title: 'Remove this rule?', message: sentence(c), confirmText: 'Remove', tone: 'danger' }))) return;
    props.modelValue.splice(i, 1);
}
function setColumn(r, col) {
    r.column = col;
    r.value = '';
}
function setOp(r, op) {
    r.op = op;
    if (noValue(op)) r.value = '';
}

// ---- suggestions: one-click rules built from THIS screen's own columns ----
const erplyId = computed(() => props.columns.find((c) => /^erply_.*_id$/.test(c.name))?.name);
const statusCol = computed(() => (props.status?.column && byName.value[props.status.column] ? props.status.column : null));
const SUGGESTIONS = computed(() => {
    const out = [];
    const mk = (id, title, c) => out.push({ id, title, c });
    if (props.canPush && byName.value.shopify_sync_status) mk('push-unsynced', 'Push only when not yet synced', { scope: 'row_action', target: 'push', logic: 'AND', rules: [{ column: 'shopify_sync_status', op: '!=', value: 'synced' }] });
    if (props.canPull && erplyId.value) mk('pull-has-id', 'Pull only when the row has an Erply id', { scope: 'row_action', target: 'pull', logic: 'AND', rules: [{ column: erplyId.value, op: 'not_null', value: '' }] });
    if (byName.value.shopify_sync_status) mk('delete-unsynced', 'Do not delete rows already synced to Shopify', { scope: 'row_action', target: 'delete', logic: 'AND', rules: [{ column: 'shopify_sync_status', op: '!=', value: 'synced' }] });
    if (statusCol.value) {
        for (const v of (props.status.values ?? []).slice(0, 4)) mk('hide-' + v.value, `Hide “${v.label || v.value}” rows`, { scope: 'list_filter', target: '', logic: 'AND', rules: [{ column: statusCol.value, op: '!=', value: String(v.value) }] });
    }
    for (const c of props.columns.filter((x) => x.field_type === 'switch' && x.name !== statusCol.value).slice(0, 2)) {
        mk('yes-' + c.name, `Only rows where “${c.label || c.name}” is Yes`, { scope: 'list_filter', target: '', logic: 'AND', rules: [{ column: c.name, op: '=', value: '1' }] });
    }
    return out.slice(0, 8);
});
const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);
const used = (t) => props.modelValue.some((c) => same({ scope: c.scope, target: c.target, logic: c.logic, rules: c.rules }, t.c));
const addSuggestion = (t) => push(JSON.parse(JSON.stringify(t.c)));

// ---- how many rows does this rule keep? (read-only count from the server, only for "Only show rows") ----
const counts = reactive({}); // key -> { matched, total } | 'busy' | 'err'
const keyOf = (c) => JSON.stringify([props.table, c.logic, c.rules]);
const matchOf = (c) => counts[keyOf(c)];
let timer = null;
function refreshCounts() {
    clearTimeout(timer);
    timer = setTimeout(() => {
        for (const c of props.modelValue) {
            if (c.scope !== 'list_filter' || !props.table || c.rules.some(bad)) continue;
            const k = keyOf(c);
            if (counts[k]) continue;
            counts[k] = 'busy';
            api('/settings/data-studio/conditions/preview', 'POST', { table: props.table, logic: c.logic, rules: c.rules }).then((r) => {
                counts[k] = r.ok ? r.body : 'err';
            });
        }
    }, 450);
}
watch(() => JSON.stringify(props.modelValue.map((c) => [c.scope, c.logic, c.rules])), refreshCounts, { immediate: true });

const grouped = computed(() => SCOPES.map((s) => ({ ...s, items: props.modelValue.map((c, i) => ({ c, i })).filter((x) => x.c.scope === s.key) })).filter((g) => g.items.length));
</script>

<template>
    <div class="cb">
        <!-- master switch off: rules are saved but not applied -->
        <div v-if="!enabled" class="cb-off">
            <i class="bi bi-exclamation-triangle-fill"></i>
            <span><b>Conditions are switched off for this screen.</b> The rules below are saved but not applied.</span>
            <button type="button" class="cb-btn" @click="emit('enable')">Switch on</button>
        </div>

        <details class="cb-how">
            <summary><i class="bi bi-lightbulb"></i> How conditions work <small>(30 seconds)</small></summary>
            <ol>
                <li><b>Pick what you want</b> below, e.g. "Only show rows…".</li>
                <li><b>Fill the sentence</b>: choose a column, "is / is not…", and a value. You see the result in plain words.</li>
                <li><b>Save the screen.</b> The server enforces it everywhere (list, buttons, form, report), so it cannot be skipped by editing the page. Nothing here changes the data itself.</li>
            </ol>
        </details>

        <!-- 1. what do you want to do? -->
        <div class="cb-h">What do you want to do?</div>
        <div class="cb-add">
            <button v-for="s in SCOPES" :key="s.key" type="button" :class="['cb-card', 't-' + s.tone]" :disabled="modelValue.length >= 30 || !columns.length" @click="add(s.key)">
                <span class="cb-card-icon"><i :class="'bi bi-' + s.icon"></i></span>
                <span class="cb-card-body">
                    <strong>{{ s.title }}</strong>
                    <small>{{ s.hint }}</small>
                    <em>{{ s.example }}</em>
                </span>
                <span class="cb-where">{{ s.where }}</span>
            </button>
        </div>

        <!-- 2. one-click suggestions from this screen's columns -->
        <div v-if="SUGGESTIONS.length" class="cb-quick">
            <span class="cb-quick-title"><i class="bi bi-lightning-charge"></i> Quick add</span>
            <button v-for="t in SUGGESTIONS" :key="t.id" type="button" class="cb-btn" :disabled="used(t)" :title="used(t) ? 'Already added' : ''" @click="addSuggestion(t)">
                <i :class="['bi', used(t) ? 'bi-check-lg' : 'bi-plus-lg']"></i> {{ t.title }}
            </button>
        </div>

        <!-- 3. the rules, grouped by what they affect -->
        <div class="cb-h">Your rules <span class="cb-count">{{ modelValue.length }}</span></div>
        <div v-if="!modelValue.length" class="cb-empty">No rules yet. Everyone sees every row and every action. Pick one above to start.</div>

        <template v-for="g in grouped" :key="g.key">
            <div class="cb-group"><i :class="'bi bi-' + g.icon"></i> {{ g.where }} <small>{{ g.items.length }}</small></div>
            <div v-for="x in g.items" :key="x.i" :data-cbid="x.i" :class="['cb-rule', 't-' + g.tone, { open: isOpen(x.c) }]">
                <!-- folded: just the sentence -->
                <div v-if="!isOpen(x.c)" class="cb-fold">
                    <span class="cb-sentence-main">{{ sentence(x.c) }}</span>
                    <span v-if="g.key === 'list_filter' && matchOf(x.c) && matchOf(x.c) !== 'busy' && matchOf(x.c) !== 'err'" class="cb-match"><i class="bi bi-eye"></i> {{ matchOf(x.c).matched.toLocaleString() }} of {{ matchOf(x.c).total.toLocaleString() }} rows</span>
                    <button type="button" class="cb-link" @click="toggleOpen(x.c)"><i class="bi bi-pencil"></i> Edit</button>
                    <button type="button" class="cb-del" title="Remove this rule" aria-label="Remove this rule" @click="remove(x.i)"><i class="bi bi-trash"></i></button>
                </div>

                <!-- open: sentence builder -->
                <template v-else>
                    <div class="cb-rule-head">
                        <span class="cb-badge"><i :class="'bi bi-' + g.icon"></i> {{ g.title }}</span>
                        <template v-if="x.c.scope === 'row_action'">
                            <span class="cb-word">action</span><div class="cb-w"><SearchSelect small v-model="x.c.target" :options="actionOpts" /></div>
                        </template>
                        <template v-else-if="x.c.scope !== 'list_filter'">
                            <span class="cb-word">field</span><div class="cb-w"><SearchSelect small v-model="x.c.target" :options="formColOpts" /></div>
                        </template>
                        <button type="button" class="cb-del ms-auto" title="Remove this rule" aria-label="Remove this rule" @click="remove(x.i)"><i class="bi bi-trash"></i></button>
                    </div>

                    <div v-for="(r, j) in x.c.rules" :key="j" class="cb-line">
                        <span class="cb-word">{{ j === 0 ? 'when' : (x.c.logic === 'OR' ? 'or' : 'and') }}</span>
                        <div class="cb-col"><SearchSelect small :model-value="r.column" :options="colOpts" @update:model-value="setColumn(r, $event)" /></div>
                        <div class="cb-op"><select class="form-select form-select-sm" :value="r.op" @change="setOp(r, $event.target.value)"><option v-for="o in OPS" :key="o[0]" :value="o[0]">{{ o[1] }}</option></select></div>
                        <div v-if="!noValue(r.op)" class="cb-val">
                            <select v-if="choices(r.column) && !listOp(r.op) && r.op !== 'like'" v-model="r.value" class="form-select form-select-sm" :class="{ 'is-invalid': bad(r) }">
                                <option value="">Pick a value…</option>
                                <option v-for="o in choices(r.column)" :key="o.value" :value="o.value">{{ o.label }}</option>
                            </select>
                            <input autocomplete="off" v-else v-model="r.value" :type="listOp(r.op) || r.op === 'like' ? 'text' : inputType(r.column)" class="form-control form-control-sm" :class="{ 'is-invalid': bad(r) }" :placeholder="listOp(r.op) ? 'a, b, c' : 'value'">
                            <small v-if="bad(r)" class="cb-bad">Pick or type a value</small>
                        </div>
                        <button type="button" class="cb-x" :disabled="x.c.rules.length < 2" title="Remove this line" aria-label="Remove this line" @click="x.c.rules.splice(j, 1)"><i class="bi bi-x"></i></button>
                    </div>

                    <div class="cb-foot">
                        <button type="button" class="cb-link" :disabled="x.c.rules.length >= 10" @click="x.c.rules.push(blankRule())"><i class="bi bi-plus-lg"></i> Add another line</button>
                        <label v-if="x.c.rules.length > 1" class="cb-logic">
                            Match
                            <select v-model="x.c.logic" class="form-select form-select-sm"><option value="AND">all of these lines</option><option value="OR">any one of these lines</option></select>
                        </label>
                    </div>

                    <div class="cb-sentence"><i class="bi bi-chat-left-text"></i> <span>{{ sentence(x.c) }}</span></div>
                    <div v-if="g.key === 'list_filter'" class="cb-matchbar">
                        <template v-if="x.c.rules.some(bad)"><i class="bi bi-three-dots"></i> Finish the sentence to see how many rows it keeps.</template>
                        <template v-else-if="!matchOf(x.c) || matchOf(x.c) === 'busy'"><span class="spinner-border spinner-border-sm"></span> Counting rows…</template>
                        <template v-else-if="matchOf(x.c) === 'err'"><i class="bi bi-exclamation-circle"></i> Could not count the rows.</template>
                        <template v-else><i class="bi bi-eye"></i> This keeps <b>{{ matchOf(x.c).matched.toLocaleString() }}</b> of {{ matchOf(x.c).total.toLocaleString() }} rows <small>({{ (matchOf(x.c).total - matchOf(x.c).matched).toLocaleString() }} hidden)</small></template>
                    </div>
                    <div class="cb-donebar"><button type="button" class="cb-btn" :disabled="x.c.rules.some(bad)" @click="toggleOpen(x.c)"><i class="bi bi-check-lg"></i> Done</button></div>
                </template>
            </div>
        </template>
    </div>
</template>
<style scoped>
.cb-off { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; padding: 11px 14px; margin-bottom: 14px; border-radius: 10px; font-size: .86rem; color: #b45309; background: rgba(217, 119, 6, .10); border: 1px solid rgba(217, 119, 6, .3); }
.cb-off span { flex: 1 1 240px; }
.cb-how { margin-bottom: 16px; padding: 10px 14px; border-radius: 10px; font-size: .86rem; background: rgba(100, 116, 139, .08); }
.cb-how summary { cursor: pointer; font-weight: 600; color: var(--text-main); }
.cb-how summary small { font-weight: 400; color: var(--text-muted); }
.cb-how ol { margin: 10px 0 2px; padding-left: 20px; color: var(--text-main); }
.cb-how li { margin-bottom: 4px; }
.cb-h { margin: 6px 0 10px; font-weight: 700; color: var(--text-main); }
.cb-count { margin-left: 6px; padding: 1px 8px; border-radius: 999px; font-size: .74rem; background: rgba(100, 116, 139, .16); }
.cb-add { display: grid; grid-template-columns: repeat(auto-fill, minmax(280px, 1fr)); gap: 12px; margin-bottom: 14px; }
.cb-card { position: relative; display: flex; align-items: flex-start; gap: 12px; padding: 14px 16px; text-align: left; border: 1px solid var(--card-border); border-radius: 12px; background: var(--card-bg); color: var(--text-main); transition: border-color .15s, transform .1s; }
.cb-card:hover:not(:disabled) { border-color: var(--tone, var(--accent)); transform: translateY(-1px); }
.cb-card:disabled { opacity: .55; }
.cb-card-icon { flex: none; display: inline-flex; align-items: center; justify-content: center; width: 38px; height: 38px; border-radius: 10px; font-size: 1.05rem; color: var(--tone); background: color-mix(in srgb, var(--tone) 14%, transparent); }
.cb-card-body { display: flex; flex-direction: column; gap: 3px; min-width: 0; }
.cb-card strong { font-size: .93rem; }
.cb-card small { font-size: .8rem; color: var(--text-muted); }
.cb-card em { font-size: .78rem; font-style: normal; color: var(--text-main); opacity: .8; }
.cb-where { position: absolute; top: 10px; right: 12px; padding: 1px 8px; border-radius: 999px; font-size: .64rem; font-weight: 700; letter-spacing: .03em; text-transform: uppercase; color: var(--tone); background: color-mix(in srgb, var(--tone) 12%, transparent); }
.cb-card-body strong { padding-right: 84px; }
.t-blue { --tone: #2563eb; } .t-amber { --tone: #d97706; } .t-green { --tone: #16a34a; } .t-rose { --tone: #e11d48; }
.cb-quick { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-bottom: 18px; }
.cb-quick-title { font-size: .78rem; font-weight: 700; color: var(--text-muted); }
.cb-btn { display: inline-flex; align-items: center; gap: 6px; height: 30px; padding: 0 14px; border: 1px solid var(--card-border); border-radius: 999px; background: var(--card-bg); color: var(--text-main); font-size: .78rem; font-weight: 600; }
.cb-btn:hover:not(:disabled) { border-color: var(--accent); color: var(--accent); }
.cb-btn:disabled { opacity: .55; }
.cb-empty { padding: 14px; margin-bottom: 16px; text-align: center; color: var(--text-muted); border: 1px dashed var(--card-border); border-radius: 10px; }
.cb-group { display: flex; align-items: center; gap: 8px; margin: 14px 0 8px; font-size: .74rem; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: var(--text-muted); }
.cb-group small { padding: 0 7px; border-radius: 999px; background: rgba(100, 116, 139, .16); }
.cb-rule { margin-bottom: 10px; border: 1px solid var(--card-border); border-left: 3px solid var(--tone); border-radius: 10px; background: var(--card-bg); }
.cb-fold { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; padding: 11px 14px; }
.cb-sentence-main { flex: 1 1 280px; font-size: .88rem; color: var(--text-main); }
.cb-match { padding: 2px 10px; border-radius: 999px; font-size: .74rem; font-weight: 600; color: var(--tone); background: color-mix(in srgb, var(--tone) 12%, transparent); white-space: nowrap; }
.cb-rule.open { padding: 14px 16px; }
.cb-rule-head, .cb-line, .cb-foot { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
.cb-rule-head { margin-bottom: 12px; padding-bottom: 12px; border-bottom: 1px solid var(--card-border); }
.cb-line { margin-bottom: 8px; align-items: flex-start; }
.cb-badge { display: inline-flex; align-items: center; gap: 7px; padding: 4px 12px; border-radius: 999px; font-size: .82rem; font-weight: 700; color: var(--tone); background: color-mix(in srgb, var(--tone) 12%, transparent); }
.cb-word { min-width: 38px; padding-top: 5px; font-size: .76rem; font-weight: 700; color: var(--text-muted); text-transform: uppercase; }
.cb-rule-head .cb-word { padding-top: 0; }
.cb-w { min-width: 190px; }
.cb-col { flex: 1 1 200px; min-width: 170px; }
.cb-op { flex: 0 0 150px; }
.cb-val { flex: 1 1 160px; min-width: 130px; }
.cb-bad { display: block; margin-top: 2px; font-size: .72rem; color: #dc2626; }
.cb-foot { margin-top: 6px; justify-content: space-between; }
.cb-logic { display: inline-flex; align-items: center; gap: 6px; font-size: .8rem; color: var(--text-muted); }
.cb-link { display: inline-flex; align-items: center; gap: 6px; padding: 0; border: 0; background: none; color: var(--accent); font-size: .84rem; font-weight: 600; }
.cb-link:disabled { opacity: .5; }
.cb-del, .cb-x { display: inline-flex; align-items: center; justify-content: center; width: 30px; height: 30px; border: 1px solid var(--card-border); border-radius: 50%; background: var(--card-bg); color: var(--text-muted); font-size: .8rem; }
.cb-del:hover:not(:disabled), .cb-x:hover:not(:disabled) { color: #dc2626; border-color: #dc2626; }
.cb-x:disabled { opacity: .4; }
.cb-sentence { display: flex; gap: 8px; margin-top: 12px; padding: 9px 12px; border-radius: 8px; font-size: .86rem; color: var(--text-main); background: rgba(100, 116, 139, .08); }
.cb-sentence i { color: var(--text-muted); }
.cb-matchbar { margin-top: 8px; padding: 8px 12px; border-radius: 8px; font-size: .82rem; color: var(--tone); background: color-mix(in srgb, var(--tone) 9%, transparent); }
.cb-matchbar small { color: var(--text-muted); }
.cb-donebar { display: flex; justify-content: flex-end; margin-top: 10px; }
@media (max-width: 640px) {
    .cb-w, .cb-col, .cb-op, .cb-val { flex: 1 1 100%; min-width: 0; }
    .cb-rule-head .cb-badge { flex: 1 1 100%; }
    .cb-add { grid-template-columns: minmax(0, 1fr); }
}
</style>
