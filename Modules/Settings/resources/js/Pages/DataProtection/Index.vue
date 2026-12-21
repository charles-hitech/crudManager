<script setup>
import SmartLink from '@/Components/SmartLink.vue';
import { computed, reactive, ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import { pinHeaders, withMasterPin } from '@/composables/useConfirm.js';
import { api, errorText } from '../../Components/crudApi.js';
import { toast } from '../../Components/useToast.js';
import DsToggle from '../../Components/DsToggle.vue';

// Settings > Data Protection: switch on the columns that are stored ENCRYPTED in the database. Screens
// and Data Studio keep showing the real values (decrypted when read). Existing rows are converted when you save.
const props = defineProps({ tables: Array, keySet: Boolean, maxWebRows: Number, enabled: { type: Boolean, default: true }, analysis: Object, scan: { type: Object, default: null } });

const initial = () => Object.fromEntries(props.tables.map((t) => [t.table, t.columns.filter((c) => c.encrypted).map((c) => c.column)]));
const saved = ref(initial());
const picked = reactive(JSON.parse(JSON.stringify(saved.value)));
const busy = ref(false);
const results = ref([]);
const showDetails = ref(false);

// ---- picking
const isOn = (t, c) => (picked[t] ?? []).includes(c);
function set(t, c, on) {
    const list = new Set(picked[t] ?? []);
    on ? list.add(c) : list.delete(c);
    picked[t] = [...list];
}
const setAll = (t, on) => (picked[t] = on ? props.tables.find((x) => x.table === t).columns.map((c) => c.column) : []);

const changes = computed(() => {
    const out = [];
    for (const t of props.tables) for (const c of t.columns) {
        const was = (saved.value[t.table] ?? []).includes(c.column);
        const now = isOn(t.table, c.column);
        if (was !== now) out.push({ table: t.table, column: c.column, on: now, plain: c.stats?.plain ?? 0, enc: c.stats?.encrypted ?? 0 });
    }
    return out;
});
const rowsToConvert = computed(() => changes.value.reduce((n, c) => n + (c.on ? c.plain : c.enc), 0));
const tooBig = computed(() => rowsToConvert.value > props.maxWebRows);
const changedTables = computed(() => new Set(changes.value.map((c) => c.table)));

// ---- table cards (accordion)
const open = reactive(new Set(props.tables.filter((t) => (saved.value[t.table] ?? []).length).map((t) => t.table)));
const toggleOpen = (t) => (open.has(t) ? open.delete(t) : open.add(t));
const expandAll = (on) => (on ? props.tables.forEach((t) => open.add(t.table)) : open.clear());

const state = (t) => {
    const n = (picked[t.table] ?? []).length;
    return n === 0 ? 'off' : n === t.columns.length ? 'on' : 'part';
};
const wasOn = (t, c) => (saved.value[t] ?? []).includes(c);
const swText = (t, c) => {
    const now = isOn(t, c);
    return wasOn(t, c) === now ? (now ? 'Encrypted' : 'Plain text') : now ? 'Will encrypt' : 'Will decrypt';
};
// A table with no rows at all: one note instead of the same "No rows yet" on every column.
const noRows = (t) => t.columns.every((c) => !c.stats || !c.stats.total);
const SW_ICON = { Encrypted: 'bi-lock-fill', 'Plain text': 'bi-unlock', 'Will encrypt': 'bi-lock', 'Will decrypt': 'bi-unlock' };
const STATE_TEXT = { on: 'Protected', part: 'Partly', off: 'Not protected' };

// ---- search + filter
const q = ref('');
const filter = ref('all');
const FILTERS = [['all', 'All'], ['on', 'Protected'], ['off', 'Not protected'], ['studio', 'Data Studio']];
const visible = computed(() => {
    const s = q.value.trim().toLowerCase();
    return props.tables.filter((t) => {
        if (filter.value === 'studio' && t.group !== 'studio') return false;
        if (filter.value === 'on' && state(t) === 'off') return false;
        if (filter.value === 'off' && state(t) === 'on') return false;
        return !s || t.table.toLowerCase().includes(s) || t.columns.some((c) => c.column.toLowerCase().includes(s));
    });
});
const GROUPS = [
    ['list', 'Customer and warehouse data', 'Ready-made list of personal data columns.'],
    ['studio', 'From your Data Studio screens', 'Text columns of the tables you made screens for.'],
    ['scan', 'Found by the scan', 'Columns whose name looks like personal data (email, phone, address, bank, ...).'],
];
const groups = computed(() => GROUPS.map(([id, title, hint]) => ({ id, title, hint, tables: visible.value.filter((t) => t.group === id) })).filter((g) => g.tables.length));
// While searching, matching tables are shown open.
const isOpen = (t) => open.has(t.table) || q.value.trim() !== '';

// ---- risk analysis (scan of the data tables)
const scanState = ref(props.scan);
const scanning = ref(false);
const exposed = computed(() => (scanState.value?.items ?? []).filter((i) => i.status === 'exposed'));
const safeCount = computed(() => (scanState.value?.items ?? []).filter((i) => i.status === 'protected').length);
async function rescan() {
    scanning.value = true;
    const r = await api('/settings/data-protection/rescan', 'POST');
    scanning.value = false;
    if (r.ok) {
        scanState.value = r.body.scan;
        toast('success', 'Scan finished.');
    } else toast('danger', errorText(r));
}
// "Encrypt" on a finding: tick it (and open its table); the normal Save + master password flow does the rest.
function pickFinding(i) {
    set(i.table, i.column, true);
    open.add(i.table);
    toast('info', i.table + '.' + i.column + ' is ticked. Press Save and convert at the bottom.');
}
const isPicked = (i) => isOn(i.table, i.column);
const RISK = { high: 'High risk', medium: 'Medium risk' };
const LEVEL_ICON = { ok: 'bi-check-circle-fill', warning: 'bi-exclamation-triangle-fill', fail: 'bi-x-octagon-fill' };

// ---- bits
const pct = (c, k) => (c.stats && c.stats.total ? Math.round((c.stats[k] / c.stats.total) * 100) : 0);
const hint = (c) => (c.kind === 'email' ? 'Search: exact address or @domain' : c.kind === 'phone' ? 'Search: exact number or last 4 digits' : 'Search: exact match');

// ---- preview: what is stored vs what the app shows
const previews = reactive({});
const pkey = (t, c) => t + '.' + c;
const pinError = (r) => r.body?.errors?.master_password?.[0] ?? (r.status === 422 || r.status === 429 ? r.body?.message : null);
async function fetchPreview(t, c, reveal, pin = null) {
    return api(`/settings/data-protection/preview?table=${encodeURIComponent(t)}&column=${encodeURIComponent(c)}${reveal ? '&reveal=1' : ''}`, 'GET', null, pin ? pinHeaders(pin) : {});
}
async function loadPreview(t, c) {
    const k = pkey(t, c);
    previews[k] = { ...(previews[k] ?? {}), loading: true };
    const r = await fetchPreview(t, c, false);
    previews[k] = r.ok ? { loading: false, rows: r.body.rows ?? [], revealed: false, message: r.body.message ?? '' } : { loading: false, rows: [], error: errorText(r) };
}
// Real values are shown only after the master password; every reveal is written to the activity log.
async function reveal(t, c) {
    const k = pkey(t, c);
    await withMasterPin({ title: 'Show real values?', message: `The real values of ${t}.${c} will be shown on screen and this is written to the activity log.`, confirmText: 'Show' }, async (pin) => {
        const r = await fetchPreview(t, c, true, pin);
        if (r.ok) {
            previews[k] = { loading: false, rows: r.body.rows ?? [], revealed: !!r.body.revealed, message: '' };
            return null;
        }
        return pinError(r) ?? (toast('danger', errorText(r)), null);
    });
}
const hidePreview = (t, c) => delete previews[pkey(t, c)];

// ---- save
// Switching a column on or off converts real data, so it asks for the master password (and is written to the activity log).
async function save() {
    if (!changes.value.length || busy.value) return;
    const lines = changes.value.map((c) => `${c.on ? 'Encrypt' : 'Decrypt'} ${c.table}.${c.column} (${(c.on ? c.plain : c.enc).toLocaleString()} value(s))`);
    let body = null;
    const confirmed = await withMasterPin({ title: 'Save and convert?', message: lines.join('\n') + '\n\nExisting values are converted now. Keep a safe copy of APP_KEY.', confirmText: 'Convert' }, async (pin) => {
        busy.value = true;
        results.value = [];
        const r = await api('/settings/data-protection', 'POST', { columns: picked }, pinHeaders(pin));
        busy.value = false;
        results.value = r.body?.results ?? [];
        if (r.ok) {
            body = r.body;
            return null;
        }
        const pe = pinError(r);
        if (pe) return pe; // wrong PIN: ask again
        showDetails.value = true;
        toast('danger', errorText(r));
        return null;
    });
    if (confirmed && body) {
        toast('success', body.message);
        router.reload({ preserveScroll: true });
    }
}
</script>

<template>
    <div class="dp container-fluid">
        <Head title="Data Protection" />
        <header class="dp-head">
            <span class="dp-chip"><i class="bi bi-shield-lock"></i></span>
            <div>
                <h2 class="dp-title">Data Protection</h2>
                <p class="dp-sub">Switch on the columns that must be stored <b>encrypted</b> in the database. Screens and Data Studio still show the real values.</p>
            </div>
            <SmartLink href="/settings/data-studio" class="btn btn-sm btn-outline-secondary ms-auto dp-back"><i class="bi bi-sliders"></i> Data Studio</SmartLink>
        </header>

        <div v-if="!keySet" class="alert alert-danger py-2"><i class="bi bi-exclamation-octagon"></i> APP_KEY is not set, so encryption is switched off.</div>
        <div class="dp-infos">
            <div class="dp-info warn"><i class="bi bi-key"></i><div><b>Keep a safe copy of <code>APP_KEY</code>.</b> Encrypted values can only be read with it; if it is lost or changed they cannot be recovered.</div></div>
            <div class="dp-info"><i class="bi bi-search"></i><div><b>Search finds exact matches.</b> Email: the full address or <code>@domain</code>. Phone: the full number or its last 4 digits. Not text inside a value; the column cannot be sorted or range-filtered.</div></div>
        </div>

        <!-- Encryption in use: the algorithm and health checks -->
        <section v-if="analysis" class="dp-panel">
            <header class="dp-panel-h"><i class="bi bi-cpu"></i> Encryption in use</header>
            <div class="dp-algo">
                <dl class="dp-facts">
                    <template v-for="f in analysis.facts" :key="f.label"><dt>{{ f.label }}</dt><dd>{{ f.value }}</dd></template>
                </dl>
                <ul class="dp-checks">
                    <li v-for="c in analysis.checks" :key="c.title" :class="c.level"><i :class="['bi', LEVEL_ICON[c.level]]"></i><div><b>{{ c.title }}</b><div class="dp-muted">{{ c.detail }}</div></div></li>
                </ul>
            </div>
        </section>

        <!-- Risk analysis: columns that look sensitive and are still plain text -->
        <section v-if="enabled" class="dp-panel">
            <header class="dp-panel-h">
                <i class="bi bi-radar"></i> Risk analysis
                <span v-if="scanState" class="dp-muted ms-1">{{ (scanState.items ?? []).length }} sensitive-looking column(s) found by name · {{ safeCount }} protected</span>
                <button type="button" class="dp-prev-btn ms-auto" :disabled="scanning" @click="rescan"><span v-if="scanning" class="spinner-border spinner-border-sm"></span><i v-else class="bi bi-arrow-repeat"></i> Rescan</button>
            </header>
            <div v-if="!exposed.length" class="dp-ok"><i class="bi bi-shield-check"></i> No sensitive data is stored as plain text right now.</div>
            <ul v-else class="dp-risks">
                <li v-for="i in exposed" :key="i.table + i.column">
                    <span :class="['dp-risk', i.risk]">{{ RISK[i.risk] }}</span>
                    <code>{{ i.table }}.{{ i.column }}</code>
                    <span class="dp-muted">{{ i.plain.toLocaleString() }} plain value(s)</span>
                    <button type="button" class="dp-prev-btn ms-auto" :disabled="isPicked(i)" @click="pickFinding(i)"><i :class="['bi', isPicked(i) ? 'bi-check2' : 'bi-lock']"></i> {{ isPicked(i) ? 'Ticked' : 'Encrypt' }}</button>
                </li>
            </ul>
        </section>
        <div v-else class="dp-info"><i class="bi bi-bell-slash"></i><div><b>Monitoring is off.</b> The scan and the warning banner are switched off in <SmartLink href="/settings/general">General Setting</SmartLink>. Columns you tick here are still encrypted.</div></div>

        <div class="dp-tools">
            <div class="dp-find"><i class="bi bi-search"></i><input v-model="q" type="search" autocomplete="off" placeholder="Find a table or column…"></div>
            <div class="dp-chips">
                <button v-for="f in FILTERS" :key="f[0]" type="button" :class="['dp-fchip', { on: filter === f[0] }]" @click="filter = f[0]">{{ f[1] }}</button>
            </div>
            <span class="dp-expand"><a href="#" @click.prevent="expandAll(true)">Expand all</a> · <a href="#" @click.prevent="expandAll(false)">Collapse all</a></span>
        </div>

        <div v-if="!groups.length" class="dp-empty">No table or column matches.</div>

        <section v-for="g in groups" :key="g.id" class="dp-group">
            <h3 class="dp-group-h">{{ g.title }} <span class="dp-muted">{{ g.hint }}</span></h3>

            <article v-for="t in g.tables" :key="t.table" :class="['dp-card', { open: isOpen(t), dirty: changedTables.has(t.table) }]">
                <header class="dp-card-h" role="button" :aria-expanded="isOpen(t)" @click="toggleOpen(t.table)">
                    <i :class="['bi', 'dp-chev', isOpen(t) ? 'bi-chevron-down' : 'bi-chevron-right']"></i>
                    <span :class="['dp-tico', state(t)]"><i class="bi bi-table"></i></span>
                    <div class="dp-tinfo">
                        <code class="dp-tname">{{ t.table }}</code>
                        <span class="dp-count">{{ (picked[t.table] ?? []).length }} of {{ t.columns.length }} columns encrypted<span v-if="noRows(t)"> · no data yet</span></span>
                    </div>
                    <span v-if="changedTables.has(t.table)" class="dp-pending"><i class="bi bi-pencil-fill"></i> unsaved</span>
                    <span :class="['dp-state', state(t)]"><i :class="['bi', state(t) === 'on' ? 'bi-shield-check' : state(t) === 'part' ? 'bi-shield-half' : 'bi-shield']"></i> {{ STATE_TEXT[state(t)] }}</span>
                    <span class="dp-all" @click.stop><button type="button" @click="setAll(t.table, true)">Encrypt all</button><button type="button" @click="setAll(t.table, false)">Clear</button></span>
                </header>

                <div v-if="isOpen(t)" class="dp-body">
                    <div v-if="noRows(t)" class="dp-note"><i class="bi bi-inbox"></i> This table has no rows yet. Columns you switch on are stored encrypted from the first row.</div>
                    <div :class="['dp-grid', 'dp-grid-h', { slim: noRows(t) }]"><span>Encrypt</span><span>Column</span><span v-if="!noRows(t)">Stored data</span><span v-if="!noRows(t)"></span></div>
                    <div v-for="c in t.columns" :key="c.column" :class="['dp-col', { on: isOn(t.table, c.column), changed: wasOn(t.table, c.column) !== isOn(t.table, c.column) }]">
                        <div :class="['dp-grid', { slim: noRows(t) }]">
                            <div class="dp-sw">
                                <DsToggle :model-value="isOn(t.table, c.column)" :title="'Encrypt ' + c.column" @update:model-value="set(t.table, c.column, $event)" />
                                <span :class="['dp-sw-t', isOn(t.table, c.column) ? 'on' : 'off', { pend: wasOn(t.table, c.column) !== isOn(t.table, c.column) }]"><i :class="['bi', SW_ICON[swText(t.table, c.column)]]"></i> {{ swText(t.table, c.column) }}</span>
                            </div>
                            <div class="dp-col-name">
                                <div><code>{{ c.column }}</code> <span class="dp-kind">{{ c.kind }}</span> <span v-if="c.risk" :class="['dp-risk', c.risk]">{{ RISK[c.risk] }}</span></div>
                                <div class="dp-muted">{{ hint(c) }}</div>
                            </div>
                            <div v-if="!noRows(t)" class="dp-store">
                                <template v-if="c.stats && c.stats.total">
                                    <div class="dp-bar-track" :title="`${c.stats.encrypted} encrypted, ${c.stats.plain} plain, ${c.stats.empty} empty`">
                                        <span class="seg enc" :style="{ width: pct(c, 'encrypted') + '%' }"></span>
                                        <span class="seg plain" :style="{ width: pct(c, 'plain') + '%' }"></span>
                                    </div>
                                    <div class="dp-nums">
                                        <span><i class="bi bi-lock-fill t-enc"></i> <b>{{ c.stats.encrypted.toLocaleString() }}</b> encrypted</span>
                                        <span><i class="bi bi-unlock-fill" :class="c.stats.plain ? 't-plain' : 'dp-muted'"></i> <b>{{ c.stats.plain.toLocaleString() }}</b> plain</span>
                                        <span class="dp-muted">{{ c.stats.empty.toLocaleString() }} empty</span>
                                    </div>
                                </template>
                                <div v-else-if="c.stats" class="dp-none"><i class="bi bi-inbox"></i> No rows yet<span v-if="isOn(t.table, c.column)"> · new rows will be stored encrypted</span></div>
                                <div v-else class="dp-none"><i class="bi bi-slash-circle"></i> Not in this database yet</div>
                            </div>
                            <div v-if="!noRows(t)" class="dp-act">
                                <button v-if="c.stats && c.stats.total - c.stats.empty > 0" type="button" class="dp-prev-btn" @click="previews[pkey(t.table, c.column)] ? hidePreview(t.table, c.column) : loadPreview(t.table, c.column)">
                                    <i :class="['bi', previews[pkey(t.table, c.column)] ? 'bi-eye-slash' : 'bi-eye']"></i> {{ previews[pkey(t.table, c.column)] ? 'Hide' : 'Preview' }}
                                </button>
                            </div>
                        </div>

                        <div v-if="previews[pkey(t.table, c.column)]" class="dp-prev">
                            <div v-if="previews[pkey(t.table, c.column)].loading" class="dp-muted"><span class="spinner-border spinner-border-sm"></span> Loading…</div>
                            <div v-else-if="previews[pkey(t.table, c.column)].error" class="text-danger">{{ previews[pkey(t.table, c.column)].error }}</div>
                            <div v-else-if="!previews[pkey(t.table, c.column)].rows.length" class="dp-muted">{{ previews[pkey(t.table, c.column)].message || 'No values to show.' }}</div>
                            <template v-else>
                                <table class="dp-prev-table">
                                    <thead><tr><th>Stored in the database</th><th>Shown in the app</th></tr></thead>
                                    <tbody>
                                        <tr v-for="(r, i) in previews[pkey(t.table, c.column)].rows" :key="i">
                                            <td><code :class="r.encrypted ? 'is-enc' : 'is-plain'">{{ r.stored }}</code> <span v-if="!r.encrypted" class="dp-tag">plain</span></td>
                                            <td>{{ previews[pkey(t.table, c.column)].revealed ? r.plain : r.masked }}</td>
                                        </tr>
                                    </tbody>
                                </table>
                                <button v-if="!previews[pkey(t.table, c.column)].revealed" type="button" class="dp-reveal" @click="reveal(t.table, c.column)"><i class="bi bi-unlock"></i> Show real values</button>
                                <span v-else class="dp-muted"><i class="bi bi-journal-check"></i> Showing real values (this was written to the activity log).</span>
                            </template>
                        </div>
                    </div>
                </div>
            </article>
        </section>

        <div class="dp-save">
            <div v-if="changes.length" class="dp-changes">
                <b>{{ changes.length }} change(s)</b>
                <span v-for="c in changes" :key="c.table + c.column" :class="['dp-chg', c.on ? 'on' : 'off']">{{ c.on ? 'encrypt' : 'decrypt' }} {{ c.table }}.{{ c.column }}</span>
                <span class="dp-muted">{{ rowsToConvert.toLocaleString() }} existing value(s) will be converted now.</span>
                <span v-if="tooBig" class="text-danger"> Too many for the browser: run <code>php artisan data:encrypt</code> on the server.</span>
            </div>
            <span v-else class="dp-muted">No changes yet.</span>
            <button class="btn btn-primary ms-auto" :disabled="!changes.length || busy || !keySet || tooBig" @click="save">
                <span v-if="busy" class="spinner-border spinner-border-sm"></span><i v-else class="bi bi-shield-check"></i> Save and convert
            </button>
        </div>

        <div v-if="results.length" class="dp-details">
            <a href="#" @click.prevent="showDetails = !showDetails"><i :class="['bi', showDetails ? 'bi-chevron-down' : 'bi-chevron-right']"></i> Details of the last run ({{ results.length }})</a>
            <ul v-if="showDetails">
                <li v-for="(r, i) in results" :key="i">{{ r.where }} · {{ r.table }}.{{ r.column }}: {{ r.changed }} converted<span v-if="r.failed" class="text-danger">, {{ r.failed }} failed</span></li>
            </ul>
        </div>
    </div>
</template>

<style scoped>
.dp { max-width: 1040px; padding-bottom: 96px; }
.dp-head { display: flex; align-items: center; gap: 14px; margin: 6px 0 14px; }
.dp-chip { display: grid; place-items: center; flex: none; width: 46px; height: 46px; border-radius: 14px; background: linear-gradient(135deg, var(--accent), var(--accent-2, var(--accent))); color: #fff; font-size: 1.3rem; }
.dp-title { margin: 0; font-size: 1.35rem; font-weight: 700; }
.dp-sub { margin: 2px 0 0; color: var(--text-muted); font-size: .88rem; }
.dp-back { white-space: nowrap; flex: none; }
.dp-infos { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 10px; margin-bottom: 14px; }
.dp-info { display: flex; gap: 10px; padding: 10px 14px; border: 1px solid var(--card-border); border-radius: 12px; background: var(--card-bg); font-size: .8rem; color: var(--text-muted); }
.dp-info > i { font-size: 1.1rem; color: var(--accent); }
.dp-info.warn { border-color: rgba(217, 119, 6, .35); background: rgba(217, 119, 6, .07); }
.dp-info.warn > i { color: #b45309; }
.dp-panel { margin-bottom: 14px; border: 1px solid var(--card-border); border-radius: 14px; background: var(--card-bg); overflow: hidden; }
.dp-panel-h { display: flex; align-items: center; gap: 8px; padding: 10px 16px; background: rgba(100, 116, 139, .07); font-size: .88rem; font-weight: 700; }
.dp-algo { display: grid; grid-template-columns: 1.3fr 1fr; gap: 18px; padding: 14px 16px; }
.dp-facts { display: grid; grid-template-columns: 110px 1fr; gap: 6px 12px; margin: 0; font-size: .8rem; }
.dp-facts dt { color: var(--text-muted); font-weight: 600; }
.dp-facts dd { margin: 0; }
.dp-checks { margin: 0; padding: 0; list-style: none; display: flex; flex-direction: column; gap: 8px; font-size: .8rem; }
.dp-checks li { display: flex; gap: 9px; }
.dp-checks li.ok > i { color: #16a34a; }
.dp-checks li.warning > i { color: #d97706; }
.dp-checks li.fail > i { color: #dc2626; }
.dp-ok { display: flex; align-items: center; gap: 8px; padding: 14px 16px; font-size: .85rem; color: #15803d; }
.dp-risks { margin: 0; padding: 0; list-style: none; }
.dp-risks li { display: flex; align-items: center; gap: 10px; padding: 9px 16px; border-top: 1px solid var(--card-border); font-size: .84rem; }
.dp-risks li:first-child { border-top: 0; }
.dp-risk { padding: 1px 9px; border-radius: 999px; font-size: .66rem; font-weight: 700; text-transform: uppercase; letter-spacing: .03em; }
.dp-risk.high { background: rgba(220, 38, 38, .13); color: #b91c1c; }
.dp-risk.medium { background: rgba(217, 119, 6, .16); color: #b45309; }
.dp-tools { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 14px; margin-bottom: 14px; }
.dp-find { position: relative; flex: 1 1 240px; max-width: 340px; }
.dp-find i { position: absolute; left: 12px; top: 50%; transform: translateY(-50%); font-size: .8rem; color: var(--text-muted); }
.dp-find input { width: 100%; height: 36px; padding: 0 14px 0 32px; border: 1px solid var(--card-border); border-radius: 999px; background: var(--card-bg); color: var(--text-main); font-size: .83rem; outline: 0; }
.dp-find input:focus { border-color: var(--accent); box-shadow: 0 0 0 4px rgba(var(--accent-rgb, 37, 99, 235), .14); }
.dp-chips { display: flex; flex-wrap: wrap; gap: 6px; }
.dp-fchip { height: 32px; padding: 0 14px; border: 1px solid var(--card-border); border-radius: 999px; background: var(--card-bg); color: var(--text-main); font-size: .78rem; font-weight: 600; }
.dp-fchip.on { border-color: var(--accent); color: var(--accent); background: rgba(var(--accent-rgb, 37, 99, 235), .08); }
.dp-expand { margin-left: auto; font-size: .8rem; }
.dp-empty { padding: 30px; text-align: center; color: var(--text-muted); }
.dp-group { margin-bottom: 18px; }
.dp-group-h { margin: 0 0 8px; font-size: .95rem; font-weight: 700; }
.dp-muted { color: var(--text-muted); font-size: .76rem; font-weight: 400; }
.dp-card { margin-bottom: 8px; border: 1px solid var(--card-border); border-radius: 12px; background: var(--card-bg); overflow: hidden; }
.dp-card.dirty { border-color: #f59e0b; }
.dp-card-h { display: flex; align-items: center; gap: 10px; padding: 11px 16px; cursor: pointer; user-select: none; }
.dp-card-h:hover { background: rgba(100, 116, 139, .06); }
.dp-chev { width: 14px; color: var(--text-muted); font-size: .8rem; }
.dp-tname { font-size: .88rem; font-weight: 700; color: var(--text-main); }
.dp-count { color: var(--text-muted); font-size: .78rem; }
.dp-pending { padding: 1px 8px; border-radius: 999px; background: rgba(245, 158, 11, .18); color: #b45309; font-size: .68rem; font-weight: 700; }
.dp-state { display: inline-flex; align-items: center; gap: 5px; margin-left: auto; padding: 3px 11px; border-radius: 999px; font-size: .72rem; font-weight: 700; }
.dp-state.on { background: rgba(22, 163, 74, .14); color: #15803d; }
.dp-state.part { background: rgba(217, 119, 6, .16); color: #b45309; }
.dp-state.off { background: rgba(100, 116, 139, .14); color: var(--text-muted); }
.dp-all { display: inline-flex; gap: 6px; }
.dp-all button { height: 26px; padding: 0 11px; border: 1px solid var(--card-border); border-radius: 999px; background: var(--card-bg); color: var(--text-main); font-size: .72rem; font-weight: 600; }
.dp-all button:hover { border-color: var(--accent); color: var(--accent); }
.dp-body { border-top: 1px solid var(--card-border); }
.dp-col-name code { font-size: .85rem; }
.dp-grid { display: grid; grid-template-columns: 170px minmax(180px, 1fr) minmax(240px, 1.5fr) 92px; align-items: center; gap: 16px; }
.dp-grid.slim { grid-template-columns: 170px 1fr; }
.dp-tico { display: grid; place-items: center; flex: none; width: 32px; height: 32px; border-radius: 9px; background: rgba(100, 116, 139, .14); color: var(--text-muted); }
.dp-tico.on { background: rgba(22, 163, 74, .16); color: #15803d; }
.dp-tico.part { background: rgba(245, 158, 11, .18); color: #b45309; }
.dp-tinfo { display: flex; flex-direction: column; min-width: 0; line-height: 1.3; }
.dp-note { display: flex; align-items: center; gap: 8px; padding: 9px 20px; background: rgba(100, 116, 139, .06); border-bottom: 1px solid var(--card-border); font-size: .78rem; color: var(--text-muted); }
.dp-grid-h { padding: 8px 18px 8px 20px; background: rgba(100, 116, 139, .06); border-bottom: 1px solid var(--card-border); font-size: .68rem; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; color: var(--text-muted); }
.dp-col { padding: 14px 18px 14px 17px; border-bottom: 1px solid var(--card-border); border-left: 3px solid transparent; }
.dp-col:last-child { border-bottom: 0; }
.dp-col.on { background: rgba(22, 163, 74, .045); border-left-color: #16a34a; }
.dp-col.changed { background: rgba(245, 158, 11, .08); border-left-color: #f59e0b; }
.dp-sw { display: flex; align-items: center; gap: 10px; }
.dp-sw-t { display: inline-flex; align-items: center; gap: 5px; padding: 2px 10px; border-radius: 999px; font-size: .72rem; font-weight: 700; white-space: nowrap; }
.dp-sw-t.on { background: rgba(22, 163, 74, .14); color: #15803d; }
.dp-sw-t.off { background: rgba(100, 116, 139, .13); color: var(--text-muted); }
.dp-sw-t.pend { background: rgba(245, 158, 11, .18); color: #b45309; }
.dp-col-name { min-width: 0; line-height: 1.5; }
.dp-col-name code { font-size: .9rem; font-weight: 600; }
.dp-store { min-width: 0; }
.dp-nums { display: flex; flex-wrap: wrap; gap: 4px 16px; font-size: .78rem; }
.dp-none { display: flex; align-items: center; gap: 7px; font-size: .78rem; color: var(--text-muted); }
.dp-act { text-align: right; }
.dp-kind { margin-left: 6px; padding: 0 8px; border-radius: 999px; background: rgba(100, 116, 139, .15); font-size: .66rem; text-transform: uppercase; letter-spacing: .04em; }
.dp-bar-track { display: flex; height: 7px; margin-bottom: 4px; border-radius: 999px; background: rgba(100, 116, 139, .18); overflow: hidden; }
.dp-bar-track .seg.enc { background: #16a34a; }
.dp-bar-track .seg.plain { background: #f59e0b; }
.t-enc { color: #15803d; }
.t-plain { color: #b45309; }
.dp-prev-btn { flex: none; height: 30px; padding: 0 12px; border: 1px solid var(--card-border); border-radius: 999px; background: var(--card-bg); color: var(--text-main); font-size: .76rem; font-weight: 600; }
.dp-prev-btn:hover { border-color: var(--accent); color: var(--accent); }
.dp-prev { margin: 10px 0 2px; padding: 10px 12px; border-radius: 10px; background: rgba(100, 116, 139, .07); }
.dp-prev-table { width: 100%; margin-bottom: 8px; font-size: .8rem; }
.dp-prev-table th { padding: 3px 8px; font-size: .68rem; text-transform: uppercase; letter-spacing: .04em; color: var(--text-muted); }
.dp-prev-table td { padding: 4px 8px; border-top: 1px solid var(--card-border); word-break: break-all; }
.dp-prev-table code.is-enc { color: #15803d; }
.dp-prev-table code.is-plain { color: #b45309; }
.dp-tag { margin-left: 4px; padding: 0 7px; border-radius: 999px; background: rgba(217, 119, 6, .16); color: #b45309; font-size: .66rem; }
.dp-reveal { height: 28px; padding: 0 12px; border: 1px solid rgba(217, 119, 6, .4); border-radius: 999px; background: rgba(217, 119, 6, .08); color: #b45309; font-size: .76rem; font-weight: 600; }
.dp-save { position: sticky; bottom: 12px; display: flex; align-items: center; gap: 12px; padding: 12px 16px; border: 1px solid var(--card-border); border-radius: 14px; background: var(--card-bg); box-shadow: 0 8px 24px rgba(15, 23, 42, .12); }
.dp-changes { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; font-size: .82rem; flex: 1 1 auto; min-width: 0; }
/* The button never squeezes into 3 lines ("Save / and / convert") when many changes are listed: fixed size, one line. */
.dp-save > .btn { flex: 0 0 auto; margin-left: auto; white-space: nowrap; height: 40px; padding: 0 22px; display: inline-flex; align-items: center; gap: 8px; font-weight: 600; }
.dp-chg { padding: 2px 10px; border-radius: 999px; font-size: .72rem; font-weight: 600; }
.dp-chg.on { background: rgba(22, 163, 74, .14); color: #15803d; }
.dp-chg.off { background: rgba(217, 119, 6, .16); color: #b45309; }
.dp-details { margin-top: 12px; font-size: .8rem; }
.dp-details ul { margin: 6px 0 0; color: var(--text-muted); }
@media (max-width: 720px) {
    .dp-save { flex-wrap: wrap; }
    .dp-save > .btn { width: 100%; justify-content: center; }
    .dp-algo { grid-template-columns: 1fr; }
    .dp-grid { grid-template-columns: 1fr auto; }
    .dp-grid-h { display: none; }
    .dp-col-name, .dp-store { grid-column: 1 / -1; }
    .dp-count { display: none; }
}
</style>
