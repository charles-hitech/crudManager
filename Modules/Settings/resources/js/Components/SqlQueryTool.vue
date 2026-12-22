<script setup>
import { computed, nextTick, onMounted, ref } from 'vue';
import { api } from './crudApi.js';
import SqlResultView from './SqlResultView.vue';

// SELECT tool: one read-only query (5 seconds), shown page by page (10 / 20 / 50 / 100 / 500 rows). When the result is plain rows of
// one table (with its primary key in it) the rows can be viewed, edited and deleted, and the result exported (SqlResultView).
defineProps({ enabled: Boolean });
const emit = defineEmits(['ran']);

const sql = ref('SELECT * FROM activity_log ORDER BY id DESC LIMIT 20');
const running = ref(false);
const error = ref('');
const result = ref(null);
const ranSql = ref('');
const perPage = ref(10);
const tables = ref([]);
const tableFilter = ref('');
const ta = ref(null);
const ac = ref({ open: false, items: [], idx: 0, start: 0 });

async function loadTables() {
    const r = await api('/settings/system-monitor/migrate/schema/tools/tables');
    if (r.ok) tables.value = r.body.tables.filter((t) => !t.protected);
}
onMounted(loadTables);

const shownTables = computed(() => { const q = tableFilter.value.trim().toLowerCase(); return q ? tables.value.filter((t) => t.name.includes(q)) : tables.value; });
const KEYWORDS = ['SELECT', 'FROM', 'WHERE', 'AND', 'OR', 'NOT', 'IN', 'LIKE', 'IS NULL', 'IS NOT NULL', 'BETWEEN', 'ORDER BY', 'GROUP BY', 'HAVING', 'LIMIT', 'OFFSET', 'JOIN', 'LEFT JOIN', 'INNER JOIN', 'ON', 'AS', 'DISTINCT', 'COUNT(*)', 'DESC', 'ASC'];
const NOT_ALIAS = new Set(['where', 'join', 'left', 'right', 'inner', 'outer', 'on', 'order', 'group', 'limit', 'having', 'union', 'as', 'cross', 'natural']);

// Tables named in FROM / JOIN, with their aliases: { alias or name (lower) : table name }.
function mentioned(text) {
    const known = new Map(tables.value.map((t) => [t.name.toLowerCase(), t]));
    const out = new Map();
    for (const m of text.matchAll(/\b(?:from|join)\s+`?(\w+)`?(?:\s+(?:as\s+)?`?(\w+)`?)?/gi)) {
        const name = m[1].toLowerCase();
        if (!known.has(name)) continue;
        out.set(name, name);
        if (m[2] && !NOT_ALIAS.has(m[2].toLowerCase())) out.set(m[2].toLowerCase(), name);
    }
    return out;
}

function suggest(force = false) {
    const el = ta.value;
    if (!el) return;
    const caret = el.selectionStart;
    const text = sql.value;
    const head = text.slice(0, caret);
    const w = /[\w.`]*$/.exec(head)[0];
    let start = caret - w.length;
    let items = [];
    const dot = w.lastIndexOf('.');
    if (dot >= 0) {
        const t = mentioned(text).get(w.slice(0, dot).replace(/`/g, '').toLowerCase());
        const part = w.slice(dot + 1).replace(/`/g, '').toLowerCase();
        start = caret - (w.length - dot - 1);
        if (t) items = (tables.value.find((x) => x.name === t)?.columns || []).filter((c) => c.toLowerCase().startsWith(part)).map((c) => ({ v: c, k: 'column' }));
    } else if (/\b(from|join|into|update|table)\s+`?\w*$/i.test(head)) {
        const q = w.replace(/`/g, '').toLowerCase();
        start = caret - w.length;
        items = tables.value.filter((t) => t.name.startsWith(q)).map((t) => ({ v: t.name, k: 'table', m: `${t.rows.toLocaleString()} rows` }));
    } else if (w.length >= 1 || force === true) {
        const q = w.toLowerCase();
        const cols = new Set();
        for (const name of new Set(mentioned(text).values())) (tables.value.find((x) => x.name === name)?.columns || []).forEach((c) => cols.add(c));
        items = [...cols].filter((c) => c.toLowerCase().startsWith(q)).map((c) => ({ v: c, k: 'column' }));
        items = items.concat(KEYWORDS.filter((k) => k.toLowerCase().startsWith(q) && k.toLowerCase() !== q).map((k) => ({ v: k, k: 'keyword' })));
    }
    items = items.filter((i) => i.v.toLowerCase() !== w.slice(w.lastIndexOf('.') + 1).replace(/`/g, '').toLowerCase()).slice(0, 8);
    ac.value = { open: items.length > 0, items, idx: 0, start };
}
function accept(i) {
    const it = ac.value.items[i ?? ac.value.idx];
    if (!it) return;
    const el = ta.value;
    const caret = el.selectionStart;
    const ins = it.v;
    sql.value = sql.value.slice(0, ac.value.start) + ins + sql.value.slice(caret);
    ac.value.open = false;
    nextTick(() => { const p = ac.value.start + ins.length; el.focus(); el.setSelectionRange(p, p); });
}
function onKey(e) {
    if (e.key === ' ' && e.ctrlKey) { e.preventDefault(); suggest(true); return; }
    if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); ac.value.open = false; run(); return; }
    if (!ac.value.open) return;
    const n = ac.value.items.length;
    if (e.key === 'ArrowDown') { e.preventDefault(); ac.value.idx = (ac.value.idx + 1) % n; }
    else if (e.key === 'ArrowUp') { e.preventDefault(); ac.value.idx = (ac.value.idx - 1 + n) % n; }
    else if (e.key === 'Enter' || e.key === 'Tab') { e.preventDefault(); accept(); }
    else if (e.key === 'Escape') { e.preventDefault(); ac.value.open = false; }
}
function useTable(name) { sql.value = `SELECT * FROM \`${name}\` LIMIT 50`; ac.value.open = false; }

async function run(page = 1, sqlText = null) {
    const text = sqlText ?? sql.value;
    if (running.value || !text.trim()) return;
    running.value = true; error.value = '';
    const r = await api('/settings/system-monitor/migrate/schema/query', 'POST', { sql: text, page, per_page: perPage.value });
    running.value = false;
    if (!r.ok) {
        result.value = null;
        error.value = r.status === 404 ? 'Unlock migrations first.' : (r.body?.message || r.body?.errors?.sql?.[0] || `Failed (${r.status}).`);
        return;
    }
    result.value = r.body;
    ranSql.value = text;
    emit('ran');
}
// Paging / reloading re-runs the query that produced the shown result (not whatever is typed in the box now).
const goPage = (p) => run(p, ranSql.value);
function setPerPage(n) { perPage.value = n; run(1, ranSql.value); }

</script>

<template>
    <div class="tp">
        <p class="tp-intro">Run one SELECT (read only, 5 seconds, shown page by page). When the result is rows of a single table you can view, edit and delete rows, and export the result.</p>

        <div>
            <div class="sq-ac-wrap">
                <textarea ref="ta" v-model="sql" class="form-control sq-code" rows="4" spellcheck="false" placeholder="Start typing: SELECT * FROM … (table and column suggestions appear as you type; Ctrl + Space shows them)" @input="suggest()" @click="suggest()" @keydown="onKey" @blur="ac.open = false"></textarea>
                <ul v-if="ac.open" class="sq-ac">
                    <li class="sq-ac-h">Suggestions · ↑ ↓ choose · Tab / Enter insert · Esc close</li>
                    <li v-for="(it, i) in ac.items" :key="it.k + it.v" :class="{ on: i === ac.idx }" @mousedown.prevent="accept(i)" @mousemove="ac.idx = i">
                        <i class="bi" :class="it.k === 'table' ? 'bi-table' : it.k === 'column' ? 'bi-layout-three-columns' : 'bi-braces'"></i><span class="sq-ac-v">{{ it.v }}</span><em :class="'k-' + it.k">{{ it.m || it.k }}</em>
                    </li>
                </ul>
            </div>
            <div class="d-flex flex-wrap gap-2 align-items-center mt-2">
                <button type="button" class="btn btn-sm btn-primary" :disabled="running || !sql.trim()" @click="run()"><i class="bi bi-play-fill me-1"></i>{{ running ? 'Running…' : 'Run query' }}</button>
                <span class="small text-muted">Ctrl + Enter runs it · one SELECT only · logins, settings and secret tables are blocked</span>
            </div>
            <div v-if="error" class="alert alert-danger small mt-2 mb-0">{{ error }}</div>

            <SqlResultView v-if="result" class="mt-3" :result="result" :export-sql="ranSql" @page="goPage" @per-page="setPerPage" @reload="run(result.page, ranSql)" />
        </div>
    </div>
</template>

<style scoped>
.tp-intro { margin: 0 0 14px; font-size: .84rem; color: var(--text-muted); }
.sq-code { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: .85rem; line-height: 1.5; border-radius: 12px; }
.sq-ac-wrap { position: relative; }
.sq-ac { position: absolute; left: 8px; top: calc(100% - 6px); z-index: 20; min-width: min(340px, 92%); max-width: 95%; margin: 0; padding: 4px; list-style: none; border: 1px solid var(--card-border); border-radius: 10px; background: var(--card-bg, #fff); box-shadow: 0 10px 28px rgba(0,0,0,.18); }
.sq-ac li { display: flex; align-items: center; gap: .6rem; padding: .35rem .6rem; border-radius: 7px; cursor: pointer; font-family: ui-monospace, Menlo, Consolas, monospace; font-size: .8rem; }
.sq-ac-h { cursor: default !important; font-family: system-ui, sans-serif !important; font-size: .68rem !important; color: var(--text-muted); padding: .2rem .6rem .35rem !important; border-bottom: 1px solid var(--card-border); margin-bottom: 3px; }
.sq-ac li > i { color: var(--text-muted); }
.sq-ac-v { flex: 1; }
.sq-ac li.on { background: rgba(var(--accent-rgb, 13,110,253), .14); }
.sq-ac em { font-style: normal; font-size: .66rem; font-family: system-ui, sans-serif; text-transform: uppercase; letter-spacing: .04em; color: var(--text-muted); }
.sq-ac em.k-table { color: #2563eb; } .sq-ac em.k-column { color: #059669; } .sq-ac em.k-keyword { color: #7c3aed; }
.sq-chips { display: flex; flex-wrap: wrap; gap: 6px; }
.sq-chip { padding: 2px 10px; border: 1px solid var(--card-border); border-radius: 999px; background: var(--card-bg); color: var(--text-muted); font-size: .76rem; font-family: ui-monospace, Menlo, Consolas, monospace; }
.sq-chip:hover { color: var(--accent); border-color: var(--accent); }
.sq-more { font-family: inherit; font-weight: 600; }
</style>
