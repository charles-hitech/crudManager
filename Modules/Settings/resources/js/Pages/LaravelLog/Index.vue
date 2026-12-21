<script setup>
import SmartLink from '@/Components/SmartLink.vue';
import { useLoadMore } from '@/composables/useLoadMore.js';
import LoadMore from '@/Components/LoadMore.vue';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import SalesSyncPagination from '@/Components/SalesSyncPagination.vue';
import MobileToolbar from '@/Components/MobileToolbar.vue';
import MobilePanel from '@/Components/MobilePanel.vue';

const props = defineProps({
    entries: Array, total: Number, page: Number, totalPages: Number, perPage: Number, level: String, q: String, from: String, to: String, levels: Array,
    size: Number, modified: String, lastCleared: Object, canWrite: Boolean,
});

// Phones: "Load more" appends the next page instead of numbered pagination.
const lm = useLoadMore(() => props.entries, { page: () => props.page, totalPages: () => props.totalPages, total: () => props.total });

const level = ref(props.level || '');
const search = ref(props.q || '');
const from = ref(props.from || '');
const to = ref(props.to || '');
const confirming = ref(false);
const selected = ref(new Set());
const deleteIds = ref(null);
const allSelected = computed(() => props.entries.length > 0 && props.entries.every((e) => selected.value.has(e.id)));
function toggleOne(id) {
    const s = new Set(selected.value);
    s.has(id) ? s.delete(id) : s.add(id);
    selected.value = s;
}
function toggleAll() {
    selected.value = allSelected.value ? new Set() : new Set(props.entries.map((e) => e.id));
}
// keep only selections that are still on the page after a reload / page change
watch(() => props.entries, (list) => {
    const ids = new Set(list.map((e) => e.id));
    selected.value = new Set([...selected.value].filter((id) => ids.has(id)));
});
function doDelete() {
    router.post('/settings/laravel-log/delete', { ids: deleteIds.value }, {
        preserveScroll: true,
        onSuccess: () => { selected.value = new Set(); },
        onFinish: () => (deleteIds.value = null),
    });
}
const detail = ref(null);
const testing = ref(false);
const testLevel = ref('error');
const testMessage = ref('');

const upper = (l) => l.toUpperCase();
const badge = (l) => 'lvl lvl-' + l.toLowerCase();

function fmt(b) {
    return b < 1024 ? `${b} B` : b < 1048576 ? `${(b / 1024).toFixed(1)} KB` : `${(b / 1048576).toFixed(2)} MB`;
}
function params() {
    return { level: level.value || undefined, q: search.value || undefined, from: from.value || undefined, to: to.value || undefined, per_page: props.perPage };
}
function load() {
    router.get('/settings/laravel-log', params(), { preserveState: true, preserveScroll: true, replace: true });
}
function resetFilters() {
    level.value = ''; search.value = ''; from.value = ''; to.value = '';
}
function goPage(p) {
    router.get('/settings/laravel-log', { ...params(), page: p > 1 ? p : undefined }, { preserveState: true, preserveScroll: true, replace: true });
}
const setPerPage = (e) => router.get('/settings/laravel-log', { ...params(), per_page: Number(e.target.value) }, { preserveState: true, preserveScroll: true, replace: true });
const filtered = () => !!(level.value || search.value || from.value || to.value);

let t = null;
watch(search, () => { clearTimeout(t); t = setTimeout(load, 400); });
watch([level, from, to], load);

let timer = null;
onMounted(() => {
    timer = setInterval(() => {
        if (!document.hidden) router.reload({ only: ['entries', 'total', 'page', 'totalPages', 'size', 'modified', 'lastCleared'], preserveScroll: true, preserveState: true });
    }, 10000);
});
onBeforeUnmount(() => { clearInterval(timer); clearTimeout(t); });

function addTest() {
    router.post('/settings/laravel-log/test', { level: testLevel.value, message: testMessage.value }, {
        preserveScroll: true,
        onSuccess: () => { testing.value = false; testMessage.value = ''; },
    });
}
function clearLog() {
    router.post('/settings/laravel-log/clear', {}, { preserveScroll: true, onSuccess: () => (confirming.value = false) });
}
function copy(e) {
    navigator.clipboard?.writeText(`[${e.at}] ${e.env}.${e.level}: ${e.message}\n${e.trace}`);
}
</script>

<template>
    <div class="container-fluid py-3">
        <div class="d-flex align-items-start justify-content-between flex-wrap gap-2 mb-3">
            <div>
                <h4 class="mb-1"><i class="bi bi-bug me-2"></i>Laravel Log</h4>
                <small class="text-muted d-block">
                    {{ fmt(size) }}<template v-if="modified"> · updated {{ modified }}</template>
                    · Last cleared:
                    <template v-if="lastCleared">{{ lastCleared.at }} ({{ lastCleared.ago }}, {{ lastCleared.via }})</template><template v-else>never</template>
                </small>
            </div>
            <div class="d-flex align-items-center gap-2 flex-wrap">
                <SmartLink href="/settings/cron" class="btn btn-sm btn-outline-secondary"><i class="bi bi-clock-history"></i> Auto-clear schedule</SmartLink>
                <button v-if="canWrite" type="button" class="btn btn-sm btn-outline-primary" @click="testing = true"><i class="bi bi-plus-circle"></i> Add test log</button>
                <button v-if="canWrite" type="button" class="btn btn-sm btn-outline-danger" @click="confirming = true"><i class="bi bi-trash"></i> Clear log</button>
            </div>
        </div>

        <MobileToolbar :actions-count="selected.size" :filters-count="[level, from, to, search].filter(Boolean).length" />

        <MobilePanel kind="filters">
        <!-- Filters -->
        <div class="card mb-3">
            <div class="card-body">
                <form class="row g-3 align-items-end" @submit.prevent="load">
                    <div class="col-md-2">
                        <label class="form-label">Level</label>
                        <select v-model="level" class="form-select form-select-sm">
                            <option value="">All Levels</option>
                            <option v-for="l in levels" :key="l" :value="upper(l)">{{ upper(l) }}</option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Date From</label>
                        <input v-model="from" type="date" class="form-control form-control-sm" :max="to || undefined" />
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Date To</label>
                        <input v-model="to" type="date" class="form-control form-control-sm" :min="from || undefined" />
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Search Log</label>
                        <input v-model="search" type="text" class="form-control form-control-sm" placeholder="Search log messages..." />
                    </div>
                    <div class="col-md-1">
                        <label class="form-label" for="ll-per-page">Show</label>
                        <select id="ll-per-page" class="form-select form-select-sm" :value="perPage" @change="setPerPage">
                            <option v-for="n in [20, 50, 100, 200, 500]" :key="n" :value="n">{{ n }}</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Refresh <small class="text-muted">(auto every 10 sec)</small></label>
                        <div class="d-flex align-items-center gap-2" style="min-height: 31px">
                            <button type="button" class="btn btn-sm btn-outline-secondary" @click="load"><i class="bi bi-arrow-clockwise"></i> Refresh</button>
                            <button v-if="filtered()" type="button" class="btn btn-sm btn-clear" @click="resetFilters"><i class="bi bi-x-lg"></i> Reset Filters</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
        </MobilePanel>

        <MobilePanel kind="actions">
        <div v-if="canWrite && selected.size" class="alert alert-primary d-flex align-items-center justify-content-between py-2 mb-3">
            <span><strong>{{ selected.size }}</strong> selected</span>
            <span class="d-flex gap-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" @click="selected = new Set()">Unselect</button>
                <button type="button" class="btn btn-sm btn-danger" @click="deleteIds = [...selected]"><i class="bi bi-trash"></i> Delete selected</button>
            </span>
        </div>
        </MobilePanel>

        <div class="card">
            <div class="card-body p-0">
                <div v-if="!entries.length" class="text-center p-5 text-muted">
                    <i class="bi bi-journal display-4"></i>
                    <p class="mt-2 mb-0">No log entries found.</p>
                </div>
                <div v-else class="table-responsive">
                    <table class="table table-sm table-hover mb-0 ll-table" style="min-width: 760px">
                        <thead class="table-light"><tr><th v-if="canWrite" style="width: 40px"><input type="checkbox" class="form-check-input" :checked="allSelected" title="Select all on this page" @change="toggleAll" /></th><th style="width: 170px">Date &amp; Time</th><th style="width: 120px">Level</th><th>Message</th><th class="text-end" style="width: 150px">Action</th></tr></thead>
                        <tbody>
                            <tr v-for="(e, i) in lm.shown.value" :key="i" class="ll-row" role="button" @click="detail = e">
                                <td v-if="canWrite" class="ll-sel" @click.stop><input type="checkbox" class="form-check-input" :checked="selected.has(e.id)" @change="toggleOne(e.id)" /></td>
                                <td class="text-nowrap ll-at">{{ e.at }}</td>
                                <td class="ll-lvl"><span :class="badge(e.level)">{{ e.level }}</span></td>
                                <td class="ll-msg" style="word-break: break-word">{{ e.message }}</td>
                                <td class="text-end text-nowrap ll-act"><button type="button" class="btn btn-sm btn-outline-primary" @click.stop="detail = e"><i class="bi bi-eye"></i> Details</button> <button v-if="canWrite" type="button" class="btn btn-sm btn-outline-danger" title="Delete" @click.stop="deleteIds = [e.id]"><i class="bi bi-trash"></i></button></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <LoadMore :lm="lm" />
        <SalesSyncPagination class="lm-desktop" :page="page" :total-pages="totalPages" :total-rows="total" noun="entries" @go="goPage" />
        <small class="text-muted d-block text-center mt-2">Newest first, from the last 512 KB of the log.</small>

        <!-- Details modal -->
        <div v-if="detail" class="modal d-block" tabindex="-1" style="background: rgba(0,0,0,.5)">
            <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
                <div class="modal-content">
                    <div class="modal-header">
                        <div>
                            <h5 class="modal-title mb-1"><span :class="[badge(detail.level), 'me-2']">{{ detail.level }}</span>Log details</h5>
                            <small class="text-muted">{{ detail.at }} · {{ detail.env }}</small>
                        </div>
                        <button type="button" class="btn-close" @click="detail = null"></button>
                    </div>
                    <div class="modal-body">
                        <div class="text-uppercase small text-muted mb-1">Message</div>
                        <p class="mb-3" style="word-break: break-word; white-space: pre-wrap">{{ detail.message }}</p>
                        <template v-if="detail.trace">
                            <div class="text-uppercase small text-muted mb-1">Stack trace</div>
                            <pre class="small bg-body-tertiary rounded p-3 mb-0" style="white-space: pre-wrap; word-break: break-word">{{ detail.trace }}</pre>
                        </template>
                        <p v-else class="text-muted small mb-0">No stack trace for this entry.</p>
                    </div>
                    <div class="modal-footer">
                        <button v-if="canWrite" type="button" class="btn btn-outline-danger me-auto" @click="deleteIds = [detail.id]; detail = null"><i class="bi bi-trash"></i> Delete</button>
                        <button type="button" class="btn btn-outline-secondary" @click="copy(detail)"><i class="bi bi-clipboard"></i> Copy</button>
                        <button type="button" class="btn btn-primary" @click="detail = null">Close</button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Add test log modal -->
        <div v-if="testing" class="modal d-block" tabindex="-1" style="background: rgba(0,0,0,.5)">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="bi bi-plus-circle me-2"></i>Add test log</h5>
                        <button type="button" class="btn-close" @click="testing = false"></button>
                    </div>
                    <div class="modal-body">
                        <label class="form-label">Level</label>
                        <select v-model="testLevel" class="form-select mb-3">
                            <option value="all">All levels (one entry for each)</option>
                            <option v-for="l in levels" :key="l" :value="l">{{ upper(l) }}</option>
                        </select>
                        <label class="form-label">Message <small class="text-muted">(optional)</small></label>
                        <input v-model="testMessage" type="text" class="form-control" maxlength="500" placeholder="Test log entry from Settings -> Laravel Log" @keyup.enter="addTest" />
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" @click="testing = false">Cancel</button>
                        <button type="button" class="btn btn-primary" @click="addTest"><i class="bi bi-plus-circle"></i> Add</button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Delete entries confirmation modal -->
        <div v-if="deleteIds" class="modal d-block" tabindex="-1" style="background: rgba(0,0,0,.5)">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="bi bi-exclamation-triangle text-danger me-2"></i>Delete {{ deleteIds.length === 1 ? 'log entry' : `${deleteIds.length} log entries` }}?</h5>
                        <button type="button" class="btn-close" @click="deleteIds = null"></button>
                    </div>
                    <div class="modal-body">
                        <p class="mb-0">{{ deleteIds.length === 1 ? 'This entry' : 'These entries' }} will be removed from the Laravel log file. This cannot be undone.</p>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" @click="deleteIds = null">Cancel</button>
                        <button type="button" class="btn btn-danger" @click="doDelete"><i class="bi bi-trash"></i> Delete</button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Clear confirmation modal -->
        <div v-if="confirming" class="modal d-block" tabindex="-1" style="background: rgba(0,0,0,.5)">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="bi bi-exclamation-triangle text-danger me-2"></i>Clear Laravel log?</h5>
                        <button type="button" class="btn-close" @click="confirming = false"></button>
                    </div>
                    <div class="modal-body">
                        <p class="mb-1">This empties the Laravel log file ({{ fmt(size) }}). It cannot be undone.</p>
                        <small class="text-muted">Last cleared: <template v-if="lastCleared">{{ lastCleared.at }} ({{ lastCleared.ago }})</template><template v-else>never</template></small>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" @click="confirming = false">Cancel</button>
                        <button type="button" class="btn btn-danger" @click="clearLog"><i class="bi bi-trash"></i> Clear log</button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>

<style scoped>
@media (max-width: 767.98px) {
    .ll-table { min-width: 0 !important; }
    .page-content table.ll-table:has(> thead):not(.table-keep):not(.modal *) > thead { display: none !important; }
    .page-content table.ll-table:has(> thead):not(.table-keep):not(.modal *) > tbody > tr.ll-row {
        display: grid !important; grid-template-columns: auto 1fr auto; column-gap: 8px; row-gap: 4px;
        align-items: center; padding: 9px 10px !important; margin-bottom: 8px; border: 1px solid rgba(100,116,139,.22) !important; border-radius: 12px;
    }
    .page-content table.ll-table:has(> thead):not(.table-keep):not(.modal *) > tbody > tr.ll-row > td {
        display: block !important; padding: 0 !important; border: 0 !important; width: auto !important; text-align: left !important;
    }
    .page-content table.ll-table > tbody > tr.ll-row > td::before { display: none !important; content: none !important; }
    .ll-row .ll-sel { grid-column: 1; grid-row: 1; }
    .ll-row .ll-at { grid-column: 2; grid-row: 1; font-size: .72rem; color: #64748b; }
    .ll-row .ll-lvl { grid-column: 3; grid-row: 1; justify-self: end; }
    .page-content table.ll-table:has(> thead):not(.table-keep):not(.modal *) > tbody > tr.ll-row > td.ll-msg { grid-column: 1 / -1; grid-row: 2; font-size: .8rem; line-height: 1.35;
        display: -webkit-box !important; -webkit-line-clamp: 2; line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden !important; max-height: 2.8em; overflow-wrap: anywhere; word-break: break-word; }
    .page-content table.ll-table:has(> thead):not(.table-keep):not(.modal *) > tbody > tr.ll-row > td.ll-act { grid-column: 1 / -1; grid-row: 3; text-align: right !important; justify-self: end; }
    .ll-row .ll-act .btn { padding: 2px 9px; font-size: .72rem; }
    .ll-row:not(:has(.ll-sel)) .ll-at { grid-column: 1 / 3; }
}
</style>
