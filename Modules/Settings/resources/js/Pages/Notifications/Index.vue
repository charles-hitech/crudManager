<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ago, notificationIcon } from '@/composables/notificationMeta.js';
import { confirmDialog } from '@/composables/useConfirm.js';
import MobileToolbar from '@/Components/MobileToolbar.vue';
import MobilePanel from '@/Components/MobilePanel.vue';

// All of the signed-in user's notifications: filters (search, category, status, dates), pages of 10 by default,
// grouped by day. Clicking one opens the page it is about.
const props = defineProps({ items: Object, unread: Number, groups: Array, filters: Object });

const f = reactive({
    search: props.filters.search ?? '', type: props.filters.type ?? '', status: props.filters.status ?? 'all',
    date_from: props.filters.date_from ?? '', date_to: props.filters.date_to ?? '', per_page: props.filters.per_page ?? 10,
});
const menu = ref(false);
const menuRoot = ref(null);
const outside = (e) => { if (menu.value && menuRoot.value && !menuRoot.value.contains(e.target)) menu.value = false; };
onMounted(() => document.addEventListener('mousedown', outside));
onBeforeUnmount(() => document.removeEventListener('mousedown', outside));
const active = computed(() => !!(f.search || f.type || f.status !== 'all' || f.date_from || f.date_to));
let t = null;

function go() {
    const q = { ...f };
    Object.keys(q).forEach((k) => { if (!q[k] || (k === 'status' && q[k] === 'all') || (k === 'per_page' && Number(q[k]) === 10)) delete q[k]; });
    router.get('/notifications/all', q, { preserveScroll: true, preserveState: true, replace: true });
}
watch(() => f.search, () => { clearTimeout(t); t = setTimeout(go, 350); });
watch(() => [f.type, f.status, f.date_from, f.date_to, f.per_page], go);
function clear() {
    Object.assign(f, { search: '', type: '', status: 'all', date_from: '', date_to: '' });
}

const groupLabel = computed(() => Object.fromEntries(props.groups.map((g) => [g.key, g.label])));
const labelOf = (e) => groupLabel.value[({ cron_failed: 'jobs', sync_result: 'jobs', shopify_version: 'jobs', system: 'system', backup: 'system', api_failed: 'system', queue_failed: 'system', login_locked: 'security', login_blocked: 'security', login_failed: 'security', pin_failed: 'security', security_scan: 'security', db_changes: 'database', db_error: 'database', user_changes: 'access' })[e] ?? 'other'];

// Day headings: Today / Yesterday / date.
const days = computed(() => {
    const out = [];
    const today = new Date().toDateString();
    const yest = new Date(Date.now() - 86400000).toDateString();
    for (const n of props.items.data) {
        const d = new Date(n.at);
        const key = d.toDateString();
        const title = key === today ? 'Today' : key === yest ? 'Yesterday' : d.toLocaleDateString(undefined, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' });
        let g = out[out.length - 1];
        if (!g || g.key !== key) out.push((g = { key, title, rows: [] }));
        g.rows.push(n);
    }
    return out;
});
const time = (iso) => new Date(iso).toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' });

const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content ?? '';
async function markRead(payload) {
    await fetch('/notifications/read', { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf() }, body: JSON.stringify(payload) });
}
async function markAll() {
    await markRead({ all: true });
    router.reload({ preserveScroll: true });
}
async function clearData(body, title, message, confirmText) {
    if (!(await confirmDialog({ title, message, confirmText, tone: 'danger' }))) return;
    const res = await fetch('/notifications/clear', { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf() }, body: JSON.stringify(body) });
    if (res.ok) router.reload({ preserveScroll: true });
}
const removeOne = (n) => clearData({ ids: [n.id] }, 'Delete this notification?', n.title, 'Delete');
const clearRead = () => clearData({ scope: 'read' }, 'Clear read notifications?', 'Every notification you have already read will be deleted.', 'Clear read');
const clearAll = () => clearData({ scope: 'all' }, 'Clear all notifications?', 'Every notification in your list will be deleted. This cannot be undone.', 'Clear all');
function open(n) {
    if (!n.read) markRead({ ids: [n.id] });
    const u = n.url || '/';
    if (u.startsWith('/')) router.visit(u); else window.open(u, '_blank', 'noopener');
}
</script>

<template>
    <Head title="Notifications" />
    <div class="container-fluid py-3 np-page">
        <div class="d-flex align-items-center gap-3 mb-3 flex-wrap">
            <h4 class="m-0"><i class="bi bi-bell me-2"></i>Notifications</h4>
            <span v-if="unread" class="badge text-bg-danger">{{ unread }} unread</span>
            <div class="ms-auto d-flex gap-2 flex-wrap">
                <button v-if="unread" type="button" class="btn btn-sm btn-outline-secondary" @click="markAll"><i class="bi bi-check2-all me-1"></i>Mark all read</button>
                <div v-if="!active" ref="menuRoot" class="np-menu">
                    <button type="button" class="btn btn-sm btn-outline-danger" :aria-expanded="menu" :disabled="!items.total" @click="menu = !menu"><i class="bi bi-trash3 me-1"></i>Clear<i class="bi bi-chevron-down ms-1 small"></i></button>
                    <ul v-if="menu" class="np-dd" @click="menu = false">
                        <li><button type="button" class="np-ddi" @click="clearRead"><i class="bi bi-envelope-open me-2"></i>Clear read ones</button></li>
                        <li><hr class="m-1" /></li>
                        <li><button type="button" class="np-ddi text-danger" @click="clearAll"><i class="bi bi-trash3 me-2"></i>Clear all</button></li>
                    </ul>
                </div>
            </div>
        </div>

        <MobileToolbar :filters-count="[f.search, f.type, f.status !== 'all' ? f.status : '', f.date_from, f.date_to].filter(Boolean).length" />

        <MobilePanel kind="filters">
        <!-- Filters -->
        <div class="np-bar">
            <div class="np-f np-grow"><label>Search</label><div class="np-search"><i class="bi bi-search"></i><input v-model="f.search" type="search" class="form-control form-control-sm" placeholder="Title or text" /></div></div>
            <div class="np-f"><label>Category</label>
                <select v-model="f.type" class="form-select form-select-sm">
                    <option value="">All categories</option>
                    <option v-for="g in groups" :key="g.key" :value="g.key">{{ g.label }} ({{ g.count }})</option>
                </select>
            </div>
            <div class="np-f"><label>Status</label>
                <select v-model="f.status" class="form-select form-select-sm"><option value="all">All</option><option value="unread">Unread only</option></select>
            </div>
            <div class="np-f"><label>From</label><input v-model="f.date_from" type="date" class="form-control form-control-sm" :max="f.date_to || undefined" /></div>
            <div class="np-f"><label>To</label><input v-model="f.date_to" type="date" class="form-control form-control-sm" :min="f.date_from || undefined" /></div>
            <div class="np-f"><label>Show</label>
                <select v-model="f.per_page" class="form-select form-select-sm"><option :value="10">10</option><option :value="25">25</option><option :value="50">50</option><option :value="100">100</option></select>
            </div>
            <button v-if="active" type="button" class="btn btn-sm btn-outline-secondary np-clear" @click="clear"><i class="bi bi-arrow-counterclockwise me-1"></i>Reset filters</button>
        </div>
        </MobilePanel>

        <div class="small text-muted my-2">{{ items.total }} notification{{ items.total === 1 ? '' : 's' }}<template v-if="active"> match the filters</template></div>

        <!-- List grouped by day -->
        <div v-if="!items.data.length" class="np-empty"><i class="bi bi-bell-slash"></i>No notifications match.</div>
        <div v-for="d in days" :key="d.key" class="np-day">
            <div class="np-dayhead">{{ d.title }}</div>
            <div class="np-list">
                <button v-for="n in d.rows" :key="n.id" type="button" :class="['np-item', { unread: !n.read }]" @click="open(n)">
                    <span class="np-ico"><i :class="['bi', notificationIcon(n.event)]"></i></span>
                    <span class="np-tx">
                        <span class="np-title"><b>{{ n.title }}</b><span class="np-tag">{{ labelOf(n.event) }}</span><span v-if="!n.read" class="np-new">New</span></span>
                        <small v-if="n.body">{{ n.body }}</small>
                    </span>
                    <span class="np-time" :title="new Date(n.at).toLocaleString()">{{ time(n.at) }}<small>{{ ago(n.at) }}</small></span>
                    <i class="bi bi-chevron-right small text-muted"></i>
                    <span v-if="!active" class="np-del" role="button" tabindex="0" title="Delete" aria-label="Delete notification" @click.stop="removeOne(n)" @keydown.enter.stop="removeOne(n)"><i class="bi bi-x-lg"></i></span>
                </button>
            </div>
        </div>

        <nav v-if="items.last_page > 1" class="d-flex gap-1 justify-content-center mt-3 flex-wrap" aria-label="Pages">
            <template v-for="l in items.links" :key="l.label">
                <Link v-if="l.url" :href="l.url" preserve-scroll :class="['btn btn-sm', l.active ? 'btn-primary' : 'btn-outline-secondary']" v-html="l.label" />
                <span v-else class="btn btn-sm btn-outline-secondary disabled" v-html="l.label"></span>
            </template>
        </nav>
    </div>
</template>

<style scoped>
.np-page { max-width: 980px; }
.np-bar { display: flex; flex-wrap: wrap; gap: 10px; align-items: flex-end; padding: 12px; border: 1px solid var(--bs-border-color, #dee2e6); border-radius: 12px; background: var(--bs-body-bg, #fff); }
.np-f { display: flex; flex-direction: column; gap: 3px; min-width: 120px; }
.np-f label { font-size: .68rem; font-weight: 600; text-transform: uppercase; letter-spacing: .03em; color: var(--bs-secondary-color, #6c757d); }
.np-grow { flex: 1 1 200px; }
.np-search { position: relative; }
.np-search i { position: absolute; left: 10px; top: 50%; transform: translateY(-50%); opacity: .5; }
.np-search input { padding-left: 30px; }
.np-clear { margin-bottom: 1px; }
.np-day { margin-bottom: 14px; }
.np-dayhead { font-size: .75rem; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; color: var(--bs-secondary-color, #6c757d); margin: 0 4px 6px; }
.np-list { border: 1px solid var(--bs-border-color, #dee2e6); border-radius: 12px; overflow: hidden; background: var(--bs-body-bg, #fff); }
.np-item { display: flex; align-items: center; gap: 12px; width: 100%; padding: 12px 14px; border: 0; border-bottom: 1px solid var(--bs-border-color, #eee); border-left: 3px solid transparent; background: transparent; color: inherit; text-align: left; }
.np-item:last-child { border-bottom: 0; }
.np-item:hover { background: rgba(var(--accent-rgb, 5, 150, 105), .07); }
.np-item.unread { border-left-color: rgb(var(--accent-rgb, 5, 150, 105)); background: rgba(var(--accent-rgb, 5, 150, 105), .05); }
.np-ico { flex: none; width: 38px; height: 38px; border-radius: 10px; display: inline-flex; align-items: center; justify-content: center; background: rgba(128, 128, 128, .1); font-size: 1.1rem; }
.np-tx { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 2px; line-height: 1.35; }
.np-title { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
.np-tag { font-size: .68rem; padding: 1px 8px; border-radius: 999px; background: rgba(128, 128, 128, .13); color: var(--bs-secondary-color, #6c757d); }
.np-new { font-size: .66rem; font-weight: 700; padding: 1px 7px; border-radius: 999px; background: rgb(var(--accent-rgb, 5, 150, 105)); color: #fff; }
.np-tx small { color: var(--bs-secondary-color, #6c757d); overflow-wrap: anywhere; }
.np-time { flex: none; display: flex; flex-direction: column; align-items: flex-end; font-size: .82rem; font-weight: 600; white-space: nowrap; }
.np-time small { font-weight: 400; font-size: .7rem; color: var(--bs-secondary-color, #6c757d); }
.np-empty { padding: 40px 14px; text-align: center; color: var(--bs-secondary-color, #6c757d); border: 1px dashed var(--bs-border-color, #ddd); border-radius: 12px; }
.np-empty i { display: block; font-size: 1.8rem; margin-bottom: 6px; opacity: .5; }
.np-menu { position: relative; }
.np-dd { position: absolute; right: 0; top: calc(100% + 6px); z-index: 50; min-width: 200px; list-style: none; margin: 0; padding: 6px; background: var(--bs-body-bg, #fff); border: 1px solid var(--bs-border-color, #dee2e6); border-radius: 10px; box-shadow: 0 12px 30px rgba(15, 23, 42, .18); }
.np-ddi { display: block; width: 100%; text-align: left; border: 0; background: transparent; color: inherit; padding: 8px 10px; border-radius: 7px; font-size: .86rem; }
.np-ddi:hover { background: rgba(128, 128, 128, .12); }
.np-del { flex: none; width: 28px; height: 28px; display: inline-flex; align-items: center; justify-content: center; border-radius: 8px; opacity: .45; font-size: .8rem; }
.np-item:hover .np-del, .np-del:focus { opacity: 1; }
.np-del:hover { background: rgba(220, 38, 38, .12); color: #dc2626; }
@media (max-width: 640px) { .np-time small { display: none; } }
</style>
