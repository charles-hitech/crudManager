<script setup>
import { computed, reactive, ref } from 'vue';
import RuleLines from './RuleLines.vue';
import IconPicker from '@/Components/IconPicker.vue';
import SearchSelect from '@/Components/SearchSelect.vue';
import DsCheck from './DsCheck.vue';

// Per-screen settings: menu (name / icon / parent / position), how the Add / Edit form opens, which actions exist,
// the "Apply conditions" switch and the columns that get a one-click toggle in the list. Edits `config` in place.
const props = defineProps({
    config: { type: Object, required: true },
    title: { type: String, default: '' },
    menuSections: { type: Array, default: () => [] },
    readOnly: Boolean,
});

// Configs saved before these settings existed get the defaults (the server fills them the same way).
props.config.menu ??= { icon: 'table', section: 'Data', position: 'last' };
props.config.form ??= { add: 'modal', edit: 'modal' };
props.config.view ??= 'modal';
props.config.bulk_delete ??= false;
props.config.toggles ??= [];
props.config.conditions_enabled ??= true;
props.config.counts ??= { show: true, items: [], custom: [] };
props.config.counts.custom ??= [];
props.config.counts.icons ??= {};
props.config.counts.size ??= 'compact';
const SIZES = [['compact', 'Compact'], ['medium', 'Medium'], ['wide', 'Wide'], ['fill', 'Fill the row']];
props.config.analytics ??= { enabled: false, label: '', date: '', group: [], sum: [], filters: [], columns: [] };
props.config.analytics.columns ??= [];
props.config.analytics.blocks ??= { count: true, chart: true, table: true };
props.config.analytics.style ??= 'bar';
props.config.analytics.rows ??= 10;
props.config.live ??= { counts: true, list: true };

// Count block cards: "Total" + every status value of the Status tab (empty selection = all of them).
const customKey = (c) => 'c_' + c.id;
const countKeys = computed(() => ['total', ...(props.config.status?.values ?? []).map((v) => String(v.value)), ...props.config.counts.custom.map(customKey)]);
const cardCount = computed(() => (props.config.counts.items.length ? props.config.counts.items.filter((k) => countKeys.value.includes(k)).length : countKeys.value.length));
const DEFAULT_ICONS = { total: 'layers', success: 'check-circle', warning: 'clock', danger: 'exclamation-triangle', info: 'info-circle', secondary: 'slash-circle' };
const iconOf = (key) => props.config.counts.icons[key] || (key === 'total' ? DEFAULT_ICONS.total : (statusColor(key) && DEFAULT_ICONS[statusColor(key)]) || (key.startsWith('c_') ? 'funnel' : 'circle'));
function setIcon(key, v) {
    if (v) props.config.counts.icons[key] = v;
    else delete props.config.counts.icons[key];
}
const statusColor = (key) => (props.config.status?.values ?? []).find((v) => String(v.value) === key)?.color;
// One row per card: Total, every status value, then the admin's own counts.
const cardRows = computed(() => [
    { key: 'total', label: 'Total' },
    ...(props.config.status?.values ?? []).map((v) => ({ key: String(v.value), label: v.label, color: v.color })),
    ...props.config.counts.custom.map((c, index) => ({ key: customKey(c), custom: c, index })),
]);
const ruleOpen = reactive({});
const COLORS = ['primary', 'success', 'warning', 'danger', 'info', 'secondary', 'dark'];
function addCustom() {
    if (props.config.counts.custom.length >= 12) return;
    const wasAll = !props.config.counts.items.length;
    const c = { id: Math.random().toString(36).slice(2, 8), label: '', color: 'primary', logic: 'AND', rules: [{ column: props.config.columns[0]?.name ?? '', op: '=', value: '' }] };
    props.config.counts.custom.push(c);
    ruleOpen[c.id] = true;
    if (!wasAll) props.config.counts.items = [...props.config.counts.items, customKey(c)];
}
function removeCustom(i) {
    const k = customKey(props.config.counts.custom[i]);
    props.config.counts.custom.splice(i, 1);
    props.config.counts.items = props.config.counts.items.filter((x) => x !== k);
    delete props.config.counts.icons[k];
}
const hasStatus = computed(() => !!props.config.status?.column);
const countOn = (k) => !props.config.counts.items.length || props.config.counts.items.includes(k);
function toggleCount(k) {
    const cur = props.config.counts.items.length ? [...props.config.counts.items] : [...countKeys.value];
    const next = cur.includes(k) ? cur.filter((x) => x !== k) : [...cur, k];
    props.config.counts.items = next.length === countKeys.value.length || next.length === 0 ? [] : next;
}

const NEW = '__new__';
const customParent = ref(!props.menuSections.includes(props.config.menu.section));
const sectionOptions = computed(() => [...props.menuSections.map((s) => ({ value: s, label: s })), { value: '__new__', label: '＋ New parent menu…' }]);
const sectionValue = computed(() => (customParent.value ? NEW : props.config.menu.section));
function pickSection(v) {
    customParent.value = v === NEW;
    if (v !== NEW) props.config.menu.section = v;
    else if (props.menuSections.includes(props.config.menu.section)) props.config.menu.section = '';
}

// Columns that can be a one-click toggle: Yes/No columns and the status column, never read-only ones.
const statusCol = computed(() => props.config.status?.column ?? null);
const eligible = computed(() => props.config.columns.filter((c) => !c.readonly && (c.field_type === 'switch' || c.name === statusCol.value)));
const isOn = (name) => props.config.toggles.includes(name);
function setToggle(name, on) {
    const list = props.config.toggles.filter((n) => n !== name);
    props.config.toggles = on ? [...list, name] : list;
}

// Collapsible cards: a short summary stays visible when closed. Menu and Count block start open; the choice is kept for the session.
const SS_KEY = 'ds:ss-open';
const open = reactive({ menu: true, form: false, view: false, counts: true, live: false, analytics: false, actions: false, toggles: false, ...JSON.parse(sessionStorage.getItem(SS_KEY) ?? '{}') });
function tog(k) {
    open[k] = !open[k];
    sessionStorage.setItem(SS_KEY, JSON.stringify({ ...open }));
}

// Analytics report: which columns of this screen the report tracks (only fitting column types are offered).
const an = computed(() => props.config.analytics);
const anOf = (types, withStatus = false) => props.config.columns.filter((c) => types.includes(c.field_type) || (withStatus && c.name === statusCol.value));
const anDateCols = computed(() => anOf(['date', 'datetime']));
const anGroupCols = computed(() => anOf(['select', 'switch', 'text'], true));
const anSumCols = computed(() => anOf(['number']));
const anFilterCols = computed(() => anOf(['select', 'switch'], true));
const colLabel = (n) => props.config.columns.find((c) => c.name === n)?.label ?? n;
const anHas = (key, name) => an.value[key].includes(name);
function anToggle(key, name, max) {
    const list = an.value[key];
    if (list.includes(name)) an.value[key] = list.filter((n) => n !== name);
    else if (list.length < max) an.value[key] = [...list, name];
}
const anSummary = computed(() => (an.value.enabled ? `on · ${an.value.group.length} breakdown${an.value.group.length === 1 ? '' : 's'}, ${an.value.sum.length} sum${an.value.sum.length === 1 ? '' : 's'}` : 'off'));

const MODES = [['modal', 'Modal', 'window-stack'], ['page', 'Separate page', 'file-earmark-text']];
const VIEW_MODES = [...MODES, ['off', 'Off', 'eye-slash']];
</script>

<template>
    <div class="ss">
        <!-- Menu -->
        <section :class="['ss-group', 'ss-wide', { open: open.menu }]">
            <header class="ss-head" @click="tog('menu')">
                <span class="ss-ico"><i class="bi bi-signpost-2"></i></span>
                <div><h6 class="ss-title">Menu</h6><p class="ss-help">How this screen appears in the sidebar. The menu name is the screen title. It is also listed in Menu Management, where it can be changed later.</p></div>
            <span class="ss-sum">{{ config.menu.section || '—' }} · {{ config.menu.position }}</span><i class="ss-chev bi"></i></header>
            <div class="ss-row">
                <div class="ss-f"><label class="ss-label">Icon</label><IconPicker v-model="config.menu.icon" /></div>
                <div class="ss-f">
                    <label class="ss-label">Parent menu</label>
                    <SearchSelect :model-value="sectionValue" :options="sectionOptions" placeholder="Select a parent menu…" search-placeholder="Search parent menus…" @update:model-value="pickSection" />
                    <input v-if="customParent" v-model="config.menu.section" autocomplete="off" class="ss-input mt-2" maxlength="60" placeholder="Name of the new parent menu">
                </div>
                <div class="ss-f ss-f-sm">
                    <label class="ss-label">Position in the parent</label>
                    <div class="ss-radios">
                        <label><input v-model="config.menu.position" type="radio" name="menu-position" value="first"> First</label>
                        <label><input v-model="config.menu.position" type="radio" name="menu-position" value="last"> Last</label>
                    </div>
                </div>
            </div>
            <div class="ss-menu-prev"><span class="ss-menu-chip"><i :class="'bi bi-' + (config.menu.icon || 'table')"></i></span> <b>{{ title || 'Screen title' }}</b> <span>shows under</span> <b>{{ config.menu.section || '…' }}</b> <span>({{ config.menu.position === 'first' ? 'first' : 'last' }} item)</span></div>
        </section>

        <!-- Form -->
        <section :class="['ss-group', { open: open.form }]">
            <header class="ss-head" @click="tog('form')">
                <span class="ss-ico"><i class="bi bi-ui-checks-grid"></i></span>
                <div><h6 class="ss-title">Add / Edit form</h6><p class="ss-help">Where the form opens. A separate page suits tables with many fields; a modal keeps you on the list.</p></div>
            <span class="ss-sum">Add: {{ config.form.add }} · Edit: {{ config.form.edit }}</span><i class="ss-chev bi"></i></header>
            <div class="ss-row">
                <div v-for="k in ['add', 'edit']" :key="k" class="ss-f">
                    <label class="ss-label">{{ k === 'add' ? 'Add' : 'Edit' }} form opens in</label>
                    <div class="ss-radios">
                        <label v-for="m in MODES" :key="m[0]"><input v-model="config.form[k]" type="radio" :name="'form-' + k" :value="m[0]"> {{ m[1] }}</label>
                    </div>
                </div>
            </div>
        </section>

        <!-- Row details -->
        <section :class="['ss-group', { open: open.view }]">
            <header class="ss-head" @click="tog('view')">
                <span class="ss-ico"><i class="bi bi-eye"></i></span>
                <div><h6 class="ss-title">Row details</h6><p class="ss-help">The eye button on each row shows every column of that record (including the ones not in the list). Choose where it opens, or switch it off.</p></div>
            <span class="ss-sum">{{ config.view === 'off' ? 'off' : config.view }}</span><i class="ss-chev bi"></i></header>
            <div class="ss-row">
                <div class="ss-f">
                    <label class="ss-label">Details open in</label>
                    <div class="ss-radios">
                        <label v-for="m in VIEW_MODES" :key="m[0]"><input v-model="config.view" type="radio" name="row-details" :value="m[0]"> {{ m[1] }}</label>
                    </div>
                </div>
            </div>
        </section>

        <!-- Count block + live updates -->
        <section :class="['ss-group', 'ss-wide', { open: open.counts }]">
            <header class="ss-head" @click="tog('counts')">
                <span class="ss-ico"><i class="bi bi-bar-chart"></i></span>
                <div><h6 class="ss-title">Count block</h6><p class="ss-help">The cards above the list. Click a card on the screen to filter the list by it.</p></div>
            <span class="ss-sum">{{ config.counts.show ? cardCount + ' card' + (cardCount === 1 ? '' : 's') : 'hidden' }}</span><i class="ss-chev bi"></i></header>
            <label :class="['ss-master', { on: config.counts.show }]">
                <span class="ss-sw"><input v-model="config.counts.show" type="checkbox"><span class="ss-track"></span></span>
                <span><b>Show count block</b><small>Cards with the Total, the status counts and your own counts on top of the list</small></span>
            </label>

            <div v-if="config.counts.show" class="ss-size">
                <span class="ss-label">Card width</span>
                <div class="ss-cnt">
                    <label v-for="s in SIZES" :key="s[0]" :class="['ss-cnt-i', { on: config.counts.size === s[0] }]"><input v-model="config.counts.size" type="radio" :value="s[0]"> {{ s[1] }}</label>
                </div>
                <small class="ss-help">How wide each card is on the list. "Fill the row" stretches them equally across the screen.</small>
            </div>

            <div v-if="config.counts.show" class="ss-cl">
                <div class="ss-cl-h"><span>Cards</span><small>Tick the cards to show (none ticked = all). Pick an icon for each.</small></div>
                <div v-for="r in cardRows" :key="r.key" :class="['ss-cr', { off: !countOn(r.key) }]">
                    <div class="ss-cr-main">
                        <input type="checkbox" class="ss-cr-chk" :checked="countOn(r.key)" :title="countOn(r.key) ? 'Shown' : 'Hidden'" @change="toggleCount(r.key)">
                        <div class="ss-cr-icon" title="Icon (search any Bootstrap icon)"><IconPicker :model-value="iconOf(r.key)" @update:model-value="setIcon(r.key, $event)" /></div>
                        <template v-if="r.custom">
                            <input v-model="r.custom.label" class="ss-input ss-cr-name" maxlength="40" placeholder="Name, e.g. Created today" autocomplete="off">
                            <span class="ss-cc-colors">
                                <button v-for="col in COLORS" :key="col" type="button" :class="['ss-cc-c', 'c-' + col, { on: r.custom.color === col }]" :title="col" @click="r.custom.color = col"></button>
                            </span>
                            <button type="button" :class="['ss-cr-btn', { on: ruleOpen[r.custom.id] }]" title="Edit the rule" @click="ruleOpen[r.custom.id] = !ruleOpen[r.custom.id]"><i class="bi bi-sliders2"></i> Rule</button>
                            <button type="button" class="ss-cc-del" title="Remove this count" aria-label="Remove this count" @click="removeCustom(r.index)"><i class="bi bi-trash"></i></button>
                        </template>
                        <template v-else>
                            <span class="ss-cr-name ss-cr-fixed"><i v-if="r.color" :class="'ss-dot c-' + r.color"></i>{{ r.label }}</span>
                            <span class="ss-cr-tag">{{ r.key === 'total' ? 'all rows' : 'status' }}</span>
                        </template>
                    </div>
                    <div v-if="r.custom && ruleOpen[r.custom.id]" class="ss-cr-rule">
                        <RuleLines :model-value="r.custom" :columns="config.columns" :status="config.status" />
                    </div>
                </div>
                <p v-if="!hasStatus && !config.counts.custom.length" class="ss-help">No status column yet: only Total is shown. Pick one in the Status tab, or add your own count.</p>
                <button type="button" class="btn btn-sm btn-outline-secondary mt-1" :disabled="config.counts.custom.length >= 12 || !config.columns.length" @click="addCustom"><i class="bi bi-plus-lg me-1"></i>Add count</button>
            </div>
        </section>

        <section :class="['ss-group', { open: open.live }]">
            <header class="ss-head" @click="tog('live')">
                <span class="ss-ico"><i class="bi bi-broadcast"></i></span>
                <div><h6 class="ss-title">Live updates (socket)</h6><p class="ss-help">Refresh this screen the moment the table changes. If the socket is off or down, the screen refreshes on actions and reload.</p></div>
            <span class="ss-sum">counts {{ config.live.counts ? 'on' : 'off' }} · list {{ config.live.list ? 'on' : 'off' }}</span><i class="ss-chev bi"></i></header>
            <div class="ss-opts">
                <label :class="['ss-opt', { on: config.live.counts }]">
                    <span class="ss-sw"><input v-model="config.live.counts" type="checkbox"><span class="ss-track"></span></span>
                    <span><b>Counts update live</b><small>The count cards change on their own</small></span>
                </label>
                <label :class="['ss-opt', { on: config.live.list }]">
                    <span class="ss-sw"><input v-model="config.live.list" type="checkbox"><span class="ss-track"></span></span>
                    <span><b>List updates live</b><small>The rows reload on their own (also refreshes the counts)</small></span>
                </label>
            </div>
        </section>

        <!-- Analytics report -->
        <section :class="['ss-group', 'ss-wide', { open: open.analytics }]">
            <header class="ss-head" @click="tog('analytics')">
                <span class="ss-ico"><i class="bi bi-graph-up"></i></span>
                <div><h6 class="ss-title">Analytics report</h6><p class="ss-help">Add this screen to the Analytics page (Data screens tab) and choose which columns it tracks. People see it only if they can open this screen.</p></div>
                <span class="ss-sum">{{ anSummary }}</span><i class="ss-chev bi"></i>
            </header>
            <label :class="['ss-master', { on: an.enabled }]">
                <span class="ss-sw"><input v-model="an.enabled" type="checkbox"><span class="ss-track"></span></span>
                <span><b>Show this screen in Analytics</b><small>A report with the total, a trend over time, breakdowns and sums, filtered by the columns you pick below</small></span>
            </label>
            <div v-if="!an.enabled" class="ss-how">
                <b><i class="bi bi-info-circle me-1"></i>How it works</b>
                <ol>
                    <li>Switch this on, then pick the columns below.</li>
                    <li>Open <b>Analytics &rsaquo; Data screens</b>: this screen appears there as a report.</li>
                    <li>The report counts this screen's rows for the chosen date range and shows a trend, breakdowns, sums and filter dropdowns from your picks. Only people who can open this screen see it.</li>
                </ol>
            </div>

            <div v-else class="ss-an">
                <div class="ss-an-main">
                    <div class="ss-step">
                        <span class="ss-step-n">1</span>
                        <div class="ss-step-b">
                            <h6>Report name and date</h6>
                            <p>The date column sets the time range and draws the trend chart. Without it the report is a plain total.</p>
                            <div class="ss-an-two">
                                <div><label class="ss-label">Report name</label><input v-model="an.label" class="ss-input" maxlength="60" :placeholder="title || 'Same as the screen title'" autocomplete="off"></div>
                                <div>
                                    <label class="ss-label">Date column</label>
                                    <select v-model="an.date" class="ss-input">
                                        <option value="">None (no time range, no trend)</option>
                                        <option v-for="c in anDateCols" :key="c.name" :value="c.name">{{ c.label }} ({{ c.name }})</option>
                                    </select>
                                </div>
                            </div>
                            <p v-if="!anDateCols.length" class="ss-note">No date column here. Set a column's Field type to date or datetime in the Columns tab to get a trend.</p>
                        </div>
                    </div>

                    <div :class="['ss-step', { off: !an.blocks.count }]">
                        <span class="ss-step-n">2</span>
                        <div class="ss-step-b">
                            <h6>Count blocks <label class="ss-inl"><input v-model="an.blocks.count" type="checkbox"> Show</label></h6>
                            <p>Number cards at the top: total rows (with the change since the period before) and one card per column you add up.</p>
                            <label class="ss-label">Add up these number columns <small>(up to 3)</small></label>
                            <div class="ss-cnt">
                                <label v-for="c in anSumCols" :key="c.name" :class="['ss-cnt-i', { on: anHas('sum', c.name) }]"><input type="checkbox" :checked="anHas('sum', c.name)" @change="anToggle('sum', c.name, 3)"> {{ c.label }}</label>
                                <span v-if="!anSumCols.length" class="ss-note">No number column in this screen: only the total card is shown.</span>
                            </div>
                        </div>
                    </div>

                    <div :class="['ss-step', { off: !an.blocks.chart }]">
                        <span class="ss-step-n">3</span>
                        <div class="ss-step-b">
                            <h6>Chart blocks <label class="ss-inl"><input v-model="an.blocks.chart" type="checkbox"> Show</label></h6>
                            <p>A trend chart (needs the date column) and one chart per column you break down, e.g. rows per Level.</p>
                            <label class="ss-label">Break down by <small>(up to 3)</small></label>
                            <div class="ss-cnt">
                                <label v-for="c in anGroupCols" :key="c.name" :class="['ss-cnt-i', { on: anHas('group', c.name) }]"><input type="checkbox" :checked="anHas('group', c.name)" @change="anToggle('group', c.name, 3)"> {{ c.label }}</label>
                                <span v-if="!anGroupCols.length" class="ss-note">No suitable column (select, Yes/No, text or the status column).</span>
                            </div>
                            <label class="ss-label mt-2">Breakdown style</label>
                            <div class="ss-cnt">
                                <label :class="['ss-cnt-i', { on: an.style === 'bar' }]"><input v-model="an.style" type="radio" value="bar"> Bars</label>
                                <label :class="['ss-cnt-i', { on: an.style === 'donut' }]"><input v-model="an.style" type="radio" value="donut"> Donut</label>
                            </div>
                        </div>
                    </div>

                    <div :class="['ss-step', { off: !an.blocks.table }]">
                        <span class="ss-step-n">4</span>
                        <div class="ss-step-b">
                            <h6>Table block <label class="ss-inl"><input v-model="an.blocks.table" type="checkbox"> Show</label></h6>
                            <p>The newest rows of the period, only these columns, in the order you tick them (up to 6).</p>
                            <div class="ss-cnt">
                                <label v-for="c in config.columns" :key="c.name" :class="['ss-cnt-i', { on: anHas('columns', c.name) }]"><input type="checkbox" :checked="anHas('columns', c.name)" @change="anToggle('columns', c.name, 6)"> {{ c.label }}<b v-if="anHas('columns', c.name)" class="ss-ord">{{ an.columns.indexOf(c.name) + 1 }}</b></label>
                            </div>
                            <label class="ss-label mt-2">Rows to show</label>
                            <select v-model.number="an.rows" class="ss-input" style="max-width: 120px"><option v-for="n in [5, 10, 15, 20]" :key="n" :value="n">{{ n }}</option></select>
                        </div>
                    </div>

                    <div class="ss-step">
                        <span class="ss-step-n">5</span>
                        <div class="ss-step-b">
                            <h6>Filters <small>pick up to 4</small></h6>
                            <p>Each one becomes a dropdown on the report (tick several values, e.g. Level = info and warning) and applies to every block. They also feed Settings &rsaquo; Dashboard Widgets.</p>
                            <div class="ss-cnt">
                                <label v-for="c in anFilterCols" :key="c.name" :class="['ss-cnt-i', { on: anHas('filters', c.name) }]"><input type="checkbox" :checked="anHas('filters', c.name)" @change="anToggle('filters', c.name, 4)"> {{ c.label }}</label>
                                <span v-if="!anFilterCols.length" class="ss-note">No select or Yes/No column to filter by.</span>
                            </div>
                        </div>
                    </div>
                </div>

                <aside class="ss-prev">
                    <div class="ss-prev-t"><i class="bi bi-eye me-1"></i>Your report will show</div>
                    <ul>
                        <li v-if="an.blocks.count"><i class="bi bi-hash"></i><span><b>Count block</b> Total rows{{ an.date ? ' in the chosen period, compared with the period before' : '' }}</span></li>
                        <li v-for="n in (an.blocks.count ? an.sum : [])" :key="'s' + n"><i class="bi bi-plus-slash-minus"></i><span><b>Sum of {{ colLabel(n) }}</b></span></li>
                        <li v-if="an.date && an.blocks.chart"><i class="bi bi-bar-chart-line"></i><span><b>Chart</b> trend of rows by {{ colLabel(an.date) }}</span></li>
                        <li v-for="n in (an.blocks.chart ? an.group : [])" :key="'g' + n"><i class="bi bi-pie-chart"></i><span><b>Chart</b> ({{ an.style }}) top values of {{ colLabel(n) }}</span></li>
                        <li v-for="n in an.filters" :key="'f' + n"><i class="bi bi-funnel"></i><span><b>Filter</b> by {{ colLabel(n) }} (several values)</span></li>
                        <li v-if="an.columns.length && an.blocks.table"><i class="bi bi-table"></i><span><b>Table block</b> ({{ an.rows }} newest rows): {{ an.columns.map(colLabel).join(', ') }}</span></li>
                    </ul>
                    <p v-if="!an.date && !an.sum.length && !an.group.length" class="ss-note">Pick a date, a breakdown or a sum to make the report useful.</p>
                </aside>
            </div>
        </section>

        <!-- Actions -->
        <section :class="['ss-group', { open: open.actions }]">
            <header class="ss-head" @click="tog('actions')">
                <span class="ss-ico"><i class="bi bi-lightning-charge"></i></span>
                <div><h6 class="ss-title">Actions and rules</h6><p class="ss-help">What people can do on this screen.</p></div>
            <span class="ss-sum">{{ [config.actions.create && 'add', config.actions.edit && 'edit', config.actions.delete && 'delete'].filter(Boolean).join(', ') || 'view only' }}</span><i class="ss-chev bi"></i></header>
            <div v-if="readOnly" class="ss-ro"><i class="bi bi-lock"></i> System table: view only. Add, edit, delete, status change and sync are switched off.</div>
            <div class="ss-opts">
                <label :class="['ss-opt', { on: config.actions.create, off: readOnly }]"><DsCheck v-model="config.actions.create" :disabled="readOnly" /><span><b>Allow add</b><small>Show the "Add record" button</small></span></label>
                <label :class="['ss-opt', { on: config.actions.edit, off: readOnly }]"><DsCheck v-model="config.actions.edit" :disabled="readOnly" /><span><b>Allow edit</b><small>Edit button on each row</small></span></label>
                <label :class="['ss-opt', { on: config.actions.delete, off: readOnly }]"><DsCheck v-model="config.actions.delete" :disabled="readOnly" /><span><b>Allow delete</b><small>Delete button on each row</small></span></label>
            <label :class="['ss-opt', { on: config.bulk_delete && config.actions.delete, off: readOnly || !config.actions.delete }]">
                <DsCheck v-model="config.bulk_delete" :disabled="readOnly || !config.actions.delete" />
                <span><b>Allow bulk delete</b><small>Tick several rows and delete them together. Asks for the master password. Needs "Allow delete".</small></span>
            </label>
            <label :class="['ss-opt', { on: config.conditions_enabled }]">
                <span class="ss-sw"><input v-model="config.conditions_enabled" type="checkbox"><span class="ss-track"></span></span>
                <span><b>Apply conditions</b><small>{{ config.conditions.length }} rule{{ config.conditions.length === 1 ? '' : 's' }} saved. Switch off to ignore every rule for now; the rules are kept.</small></span>
            </label>
            </div>
        </section>

        <!-- Quick toggles -->
        <section :class="['ss-group', { open: open.toggles }]">
            <header class="ss-head" @click="tog('toggles')">
                <span class="ss-ico"><i class="bi bi-toggle-on"></i></span>
                <div><h6 class="ss-title">Quick toggles in the list</h6><p class="ss-help">A ticked column can be changed with one click straight in the list: a switch for Yes/No columns, a dropdown for the status column. Needs "Allow edit".</p></div>
            <span class="ss-sum">{{ config.toggles.length }} column{{ config.toggles.length === 1 ? '' : 's' }}</span><i class="ss-chev bi"></i></header>
            <div v-if="readOnly" class="ss-ro"><i class="bi bi-lock"></i> Not available on a view-only table.</div>
            <div v-else-if="!eligible.length" class="ss-none">Nothing to toggle yet. A column shows here when its <b>Field type is switch</b> (a 0 / 1 Yes-No column, set in the Columns tab and not read-only), or when it is the <b>status column</b> (Status tab).</div>
            <div v-else class="ss-opts">
                <label v-for="c in eligible" :key="c.name" :class="['ss-opt', { on: isOn(c.name) }]">
                    <DsCheck :model-value="isOn(c.name)" @update:model-value="setToggle(c.name, $event)" />
                    <span><b>{{ c.label }}</b><small>{{ c.name === statusCol ? 'Status dropdown' : 'Yes / No switch' }}</small></span>
                </label>
            </div>
        </section>
    </div>
</template>

<style scoped>
.ss { display: grid; grid-template-columns: minmax(0, 1fr); gap: 14px; align-items: stretch; }
.ss-group.open { display: flex; flex-direction: column; }
.ss-group:not(.open) { align-self: start; }
.ss-group.open .ss-opts { align-content: start; }
@media (min-width: 1200px) { .ss { grid-template-columns: repeat(2, minmax(0, 1fr)); } .ss-wide { grid-column: 1 / -1; } }
.ss-head { cursor: pointer; user-select: none; }
.ss-head > div { flex: 1 1 auto; min-width: 0; }
.ss-sum { flex: none; align-self: center; max-width: 40%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; padding: 2px 10px; border-radius: 999px; font-size: .74rem; color: var(--text-muted); background: rgba(100, 116, 139, .1); }
.ss-chev { flex: none; align-self: center; color: var(--text-muted); }
.ss-chev::before { content: "\F282"; }
.ss-group.open .ss-chev::before { content: "\F286"; }
.ss-group:not(.open) > :not(.ss-head) { display: none !important; }
.ss-group:not(.open) .ss-head { margin-bottom: 0; padding-bottom: 0; border-bottom: 0; }
.ss-group.open .ss-sum { display: none; }
.ss-master { display: flex; align-items: center; gap: 12px; margin: 0 0 16px; padding: 14px 16px; border: 0; border-radius: 12px; background: rgba(100, 116, 139, .07); cursor: pointer; }
.ss-master.on { background: rgba(var(--accent-rgb, 37, 99, 235), .09); }
.ss-master b { display: block; font-size: .9rem; color: var(--text-main); }
.ss-master small { display: block; font-size: .8rem; color: var(--text-muted); }
.ss-cl-h { display: flex; flex-wrap: wrap; align-items: baseline; gap: 4px 10px; margin-bottom: 8px; font-size: .78rem; font-weight: 700; color: var(--text-main); }
.ss-cl-h small { font-weight: 400; color: var(--text-muted); }
.ss-cr { margin-bottom: 6px; border: 0; border-radius: 12px; background: rgba(100, 116, 139, .06); }
.ss-cr:hover { background: rgba(100, 116, 139, .1); }
.ss-cr.off { opacity: .6; }
.ss-cr-main { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 12px; padding: 8px 12px; }
.ss-cr-chk { width: 18px; height: 18px; margin: 0; accent-color: var(--accent); cursor: pointer; }
.ss-cr-icon { flex: 0 0 190px; width: 190px; }
.ss-cr-name { flex: 1 1 180px; min-width: 140px; height: 36px; display: flex; align-items: center; gap: 8px; }
.ss-cr-fixed { font-weight: 600; font-size: .92rem; color: var(--text-main); }
.ss-cr-tag { padding: 2px 10px; border-radius: 999px; font-size: .72rem; color: var(--text-muted); background: rgba(100, 116, 139, .1); }
.ss-how { padding: 14px 16px; border-radius: 12px; background: rgba(var(--accent-rgb, 37, 99, 235), .07); font-size: .88rem; color: var(--text-main); }
.ss-how ol { margin: 6px 0 0; padding-left: 20px; color: var(--text-muted); }
.ss-how li { margin-bottom: 2px; }
.ss-an { display: grid; grid-template-columns: minmax(0, 1fr); gap: 18px; }
@media (min-width: 1100px) { .ss-an { grid-template-columns: minmax(0, 1fr) 300px; } }
.ss-step { display: flex; gap: 14px; padding: 14px 0; border-bottom: 1px solid rgba(100, 116, 139, .15); }
.ss-step:first-child { padding-top: 0; }
.ss-step:last-child { border-bottom: 0; }
.ss-step-n { flex: none; width: 26px; height: 26px; display: inline-flex; align-items: center; justify-content: center; border-radius: 50%; font-size: .8rem; font-weight: 700; color: #fff; background: var(--accent); }
.ss-step-b { flex: 1 1 auto; min-width: 0; }
.ss-step-b h6 { margin: 0; font-size: .95rem; font-weight: 700; color: var(--text-main); }
.ss-step-b h6 small { margin-left: 6px; font-size: .74rem; font-weight: 400; color: var(--text-muted); }
.ss-step-b p { margin: 2px 0 10px; font-size: .83rem; color: var(--text-muted); }
.ss-an-two { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 12px 16px; }
.ss-step.off .ss-step-b > :not(h6) { opacity: .45; }
.ss-inl { margin-left: 10px; font-size: .78rem; font-weight: 500; color: var(--text-muted); cursor: pointer; }
.ss-inl input { accent-color: var(--accent); margin-right: 3px; }
.ss-size { margin-bottom: 12px; }
.ss-ord { margin-left: 2px; padding: 0 6px; border-radius: 999px; font-size: .7rem; color: #fff; background: var(--accent); }
.ss-note { font-size: .82rem; color: var(--text-muted); }
.ss-prev { align-self: start; padding: 16px; border-radius: 14px; background: rgba(100, 116, 139, .07); }
.ss-prev-t { margin-bottom: 10px; font-size: .78rem; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; color: var(--text-muted); }
.ss-prev ul { margin: 0; padding: 0; list-style: none; }
.ss-prev li { display: flex; align-items: flex-start; gap: 10px; padding: 7px 0; font-size: .86rem; color: var(--text-main); }
.ss-prev li i { flex: none; width: 26px; height: 26px; display: inline-flex; align-items: center; justify-content: center; border-radius: 8px; font-size: .9rem; color: var(--accent); background: rgba(var(--accent-rgb, 37, 99, 235), .12); }
.ss-prev li b { font-weight: 600; }
.ss-cr-btn { display: inline-flex; align-items: center; gap: 6px; height: 30px; padding: 0 12px; border: 0; border-radius: 999px; background: rgba(100, 116, 139, .14); color: var(--text-main); font-size: .8rem; font-weight: 600; }
.ss-cr-btn.on, .ss-cr-btn:hover { background: rgba(var(--accent-rgb, 37, 99, 235), .16); color: var(--accent); }
.ss-cr-rule { margin: 0 12px; padding: 12px 2px 6px; border-top: 1px solid rgba(100, 116, 139, .15); }
.ss-cc-colors { display: inline-flex; gap: 6px; }
.ss-cc-c { width: 18px; height: 18px; padding: 0; border: 2px solid transparent; border-radius: 50%; background: rgb(var(--c, 100, 116, 139)); }
.ss-cc-c.on { border-color: var(--text-main); }
.ss-cc-del { display: inline-flex; align-items: center; justify-content: center; width: 30px; height: 30px; border: 0; border-radius: 50%; background: rgba(100, 116, 139, .14); color: var(--text-muted); }
.ss-cc-del:hover { color: #dc2626; background: rgba(220, 38, 38, .12); }
.ss-group { padding: 18px 20px 20px; margin-bottom: 0; border: 0; border-radius: 14px; background: var(--card-bg); box-shadow: 0 1px 3px rgba(15, 23, 42, .08), 0 0 0 1px rgba(100, 116, 139, .08); }
.ss-head { display: flex; align-items: flex-start; gap: 12px; margin-bottom: 16px; padding-bottom: 12px; border-bottom: 1px solid var(--card-border); }
.ss-ico { display: inline-flex; flex: none; align-items: center; justify-content: center; width: 32px; height: 32px; border-radius: 8px; font-size: 1rem; color: var(--text-main); background: rgba(100, 116, 139, .12); }
.ss-title { margin: 0; font-size: 1rem; font-weight: 700; color: var(--text-main); }
.ss-help { margin: 2px 0 0; font-size: .84rem; line-height: 1.4; color: var(--text-muted); }
.ss-row { display: flex; flex-wrap: wrap; gap: 16px 22px; align-items: flex-start; }
.ss-f { flex: 1 1 240px; min-width: 220px; }
.ss-f-sm { flex: 0 1 auto; }
.ss-label { display: block; margin-bottom: 6px; font-size: .75rem; font-weight: 600; color: var(--text-main); }
.ss-input { width: 100%; height: 40px; padding: 0 12px; border: 0; border-radius: 10px; background: rgba(100, 116, 139, .1); color: var(--text-main); font-size: .9rem; outline: 0; }
.ss-input:focus { background: var(--card-bg); box-shadow: 0 0 0 2px var(--accent); }
.ss-radios { display: flex; flex-wrap: wrap; gap: 8px 24px; min-height: 40px; align-items: center; }
.ss-radios label { display: inline-flex; align-items: center; gap: 8px; margin: 0; font-size: .92rem; color: var(--text-main); cursor: pointer; }
.ss-radios input { width: 18px; height: 18px; margin: 0; accent-color: var(--accent); cursor: pointer; }
.ss-menu-prev { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-top: 16px; padding: 10px 14px; border-radius: 8px; font-size: .9rem; color: var(--text-main); background: rgba(100, 116, 139, .08); }
.ss-menu-prev span:not(.ss-menu-chip) { color: var(--text-muted); }
.ss-menu-chip { display: inline-flex; align-items: center; justify-content: center; width: 28px; height: 28px; border-radius: 7px; color: #fff; background: var(--accent); }

.ss-opts { display: grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: 14px; margin-bottom: 4px; }
.ss-opt { display: flex; align-items: flex-start; gap: 12px; margin: 0; padding: 14px 16px; border: 0; border-radius: 12px; background: rgba(100, 116, 139, .07); cursor: pointer; transition: background .15s; }
.ss-opt:hover { background: rgba(100, 116, 139, .12); }
.ss-opt.on { background: rgba(var(--accent-rgb, 37, 99, 235), .09); }
.ss-opt.off { opacity: .55; cursor: not-allowed; }
.ss-opt > :first-child { margin-top: 1px; }
.ss-opt b { display: block; font-size: .9rem; font-weight: 600; color: var(--text-main); }
.ss-opt small { display: block; margin-top: 1px; font-size: .8rem; color: var(--text-muted); }
.ss-sw { flex: none; }
.ss-cnt { display: flex; flex-wrap: wrap; gap: 8px; }
.ss-cnt-i { display: inline-flex; align-items: center; gap: 6px; margin: 0; padding: 5px 12px; border: 1px solid rgba(100, 116, 139, .4); border-radius: 999px; background: var(--card-bg); font-size: .85rem; cursor: pointer; }
.ss-cnt-i.on { border-color: var(--accent); background: rgba(var(--accent-rgb, 37, 99, 235), .08); }
.ss-dot { width: 8px; height: 8px; border-radius: 50%; background: rgb(var(--c, 100, 116, 139)); }
.c-success { --c: 16, 185, 129; } .c-warning { --c: 217, 119, 6; } .c-danger { --c: 239, 68, 68; }
.c-info { --c: 14, 165, 233; } .c-primary { --c: var(--accent-rgb, 37, 99, 235); } .c-secondary { --c: 100, 116, 139; } .c-dark { --c: 51, 65, 85; }
.ss-sw input { display: none; }
.ss-track { position: relative; display: block; flex: none; width: 40px; height: 22px; border-radius: 999px; background: rgba(100, 116, 139, .45); transition: background .15s; }
.ss-track::after { content: ''; position: absolute; top: 3px; left: 3px; width: 16px; height: 16px; border-radius: 50%; background: #fff; transition: transform .15s; }
.ss-sw input:checked + .ss-track { background: var(--accent); }
.ss-sw input:checked + .ss-track::after { transform: translateX(18px); }
.ss-ro { display: inline-flex; align-items: center; gap: 6px; margin-bottom: 12px; padding: 6px 12px; border-radius: 8px; font-size: .85rem; color: #92400e; background: rgba(217, 119, 6, .12); }
.ss-none { padding: 12px; font-size: .88rem; color: var(--text-muted); border: 1px dashed var(--card-border); border-radius: 8px; }
@media (max-width: 560px) {
    .ss-group { padding: 14px; }
    .ss-f { flex-basis: 100%; min-width: 0; }
    .ss-opts { grid-template-columns: minmax(0, 1fr); }
    .ss-seg { max-width: 100%; }
    .ss-seg button { padding: 0 12px; }
}
</style>
