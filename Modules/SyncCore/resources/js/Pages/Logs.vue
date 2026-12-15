<script setup>
import { useLoadMore } from '@/composables/useLoadMore.js';
import LoadMore from '@/Components/LoadMore.vue';
import PageTitle from '@/Components/PageTitle.vue';
import MobileToolbar from '@/Components/MobileToolbar.vue';
import MobilePanel from '@/Components/MobilePanel.vue';
import { reactive, ref, watch } from 'vue';
import { router, Head } from '@inertiajs/vue3';
import AppModal from '@/Components/AppModal.vue';
import ColumnToggle from '@/Components/ColumnToggle.vue';
import SyncCorePagination from '../Components/SyncCorePagination.vue';

const props = defineProps({
    pageTitle: String,
    logs: Array,
    categories: Array,
    totalLogs: Number,
    totalPages: Number,
    page: Number,
    perPage: Number,
    filterLevel: String,
    filterCategory: String,
    filterSearch: String,
    filterDateFrom: String,
    filterDateTo: String,
});

// Phones: "Load more" appends the next page instead of numbered pagination.
const lm = useLoadMore(() => props.logs, { page: () => props.page, totalPages: () => props.totalPages, total: () => props.total, key: 'id' });

const f = reactive({
    level: props.filterLevel,
    category: props.filterCategory,
    date_from: props.filterDateFrom,
    date_to: props.filterDateTo,
    search: props.filterSearch,
});
const detail = ref(null);
const copied = ref(false);
function openRow(log, e) {
    if (e.target.closest('a,button,input,label')) return;
    copied.value = false;
    detail.value = log;
}
const ctxText = () => (detail.value ? JSON.stringify(detail.value.context, null, 4) : '');
function copyContext() {
    const done = () => { copied.value = true; setTimeout(() => (copied.value = false), 2000); };
    const legacy = () => {
        const ta = document.createElement('textarea');
        ta.value = ctxText();
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.select();
        try { if (document.execCommand('copy')) done(); } finally { document.body.removeChild(ta); }
    };
    if (navigator.clipboard && window.isSecureContext) navigator.clipboard.writeText(ctxText()).then(done).catch(legacy);
    else legacy();
}

const ucfirst = (s) => (s ? s.charAt(0).toUpperCase() + s.slice(1) : '');
const badge = (l) => 'lvl lvl-' + (['error', 'warning', 'info', 'debug'].includes(l) ? l : 'debug');
const hasContext = (c) => c != null && (Array.isArray(c) ? c.length > 0 : typeof c === 'object' ? Object.keys(c).length > 0 : !!c);

function visit(extra = {}) {
    const params = { ...f, per_page: props.perPage, ...extra };
    Object.keys(params).forEach((k) => (params[k] === '' || params[k] == null) && delete params[k]);
    router.get('/logs', params, { preserveState: true, preserveScroll: true, replace: true });
}
const filter = () => visit({ page: undefined });
const hasFilters = () => !!(f.level || f.category || f.date_from || f.date_to || f.search);

// Auto-apply: dropdowns/dates immediately, search after a short typing pause.
watch(() => [f.level, f.category, f.date_from, f.date_to], filter);
let searchTimer = null;
watch(() => f.search, () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(filter, 400);
});
const reset = () => {
    clearTimeout(searchTimer);
    Object.assign(f, { level: '', category: '', date_from: '', date_to: '', search: '' });
    router.get('/logs', {}, { preserveState: true, preserveScroll: true, replace: true });
};
const setPerPage = (e) => visit({ per_page: Number(e.target.value), page: undefined });
</script>

<template>

    <div class="row mb-4">
        <div class="col-12 d-flex justify-content-between align-items-center">
            <div>
                <PageTitle />
                <p class="text-muted mb-0">Complete audit trail of all system actions. {{ totalLogs.toLocaleString('en-US') }} entries found.</p>
            </div>
            <div>
                <a v-if="hasFilters()" href="/logs" class="btn btn-sm btn-clear" @click.prevent="reset"><i class="bi bi-x-lg"></i> Reset Filters</a>
            </div>
        </div>
    </div>

    <MobileToolbar :stats-hint="totalLogs ?? 0" :filters-count="[f.level, f.category, f.date_from, f.date_to, f.search].filter(Boolean).length" />

    <MobilePanel kind="filters">
    <div class="card mb-4">
        <div class="card-body">
            <form class="row g-3 align-items-end" @submit.prevent="filter">
                <div class="col-md-2">
                    <label class="form-label">Level</label>
                    <select class="form-select form-select-sm" v-model="f.level">
                        <option value="">All Levels</option>
                        <option v-for="l in ['debug', 'info', 'warning', 'error']" :key="l" :value="l">{{ ucfirst(l) }}</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label">Category</label>
                    <select class="form-select form-select-sm" v-model="f.category">
                        <option value="">All Categories</option>
                        <option v-for="c in categories" :key="c" :value="c">{{ c }}</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label">Date From</label>
                    <input type="date" class="form-control form-control-sm" v-model="f.date_from" :max="f.date_to || undefined" />
                </div>
                <div class="col-md-2">
                    <label class="form-label">Date To</label>
                    <input type="date" class="form-control form-control-sm" v-model="f.date_to" :min="f.date_from || undefined" />
                </div>
                <div class="col-md-2">
                    <label class="form-label">Search Log</label>
                    <input type="text" class="form-control form-control-sm" v-model="f.search" placeholder="Search log messages..." />
                </div>
                <div class="col-md-2 d-flex align-items-end">
                    <div class="d-flex gap-1 align-items-center flex-nowrap w-100">
                        <label class="text-muted small mb-0 text-nowrap" for="logs-per-page">Show</label>
                        <select id="logs-per-page" class="form-select form-select-sm" style="width: 88px;" :value="perPage" @change="setPerPage">
                            <option v-for="n in [20, 50, 100, 200, 500]" :key="n" :value="n">{{ n }}</option>
                        </select>
                        <ColumnToggle id="activity-logs" :columns="['Date & Time', 'Level', 'Category', 'Reference', 'Message', 'IP']" />
                    </div>
                </div>
            </form>
        </div>
    </div>
    </MobilePanel>

    <div class="card">
        <div class="card-body p-0">
            <div v-if="!logs.length" class="text-center p-5 text-muted">
                <i class="bi bi-journal display-4"></i>
                <p class="mt-2">No log entries found.</p>
            </div>
            <div v-else class="table-responsive">
            <table data-coltoggle="activity-logs" class="table table-sm table-hover mb-0" style="min-width:760px;">
                <thead class="table-light">
                    <tr>
                        <th style="width: 13%;">Date &amp; Time</th>
                        <th style="width: 7%;">Level</th>
                        <th style="width: 8%;">Category</th>
                        <th style="width: 14%;">Reference</th>
                        <th>Message</th>
                        <th style="width: 8%;">IP</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="log in lm.shown.value" :key="log.id" title="Click to view details" @click="openRow(log, $event)">
                        <td><small>{{ log.created_at }}</small></td>
                        <td><span :class="badge(log.level)">{{ log.level }}</span></td>
                        <td><small class="text-muted">{{ log.category }}</small></td>
                        <td>
                            <span v-for="ref in log.doc_refs" :key="ref" class="badge bg-light text-dark border me-1" style="font-size:0.7rem;font-family:monospace;">{{ ref }}</span>
                        </td>
                        <td>
                            <small>{{ log.message }}</small>
                            <i v-if="hasContext(log.context)" class="bi bi-braces text-muted ms-1" title="Has extra context — click the row to view"></i>
                        </td>
                        <td><small class="text-muted">{{ log.ip_address ?? '' }}</small></td>
                    </tr>
                </tbody>
            </table>
            </div>
        </div>

        <div v-if="totalPages > 1" class="card-footer">
            <LoadMore :lm="lm" />
            <SyncCorePagination class="lm-desktop" :page="page" :total-pages="totalPages" @go="(p) => visit({ page: p })" />
        </div>
    </div>

    <AppModal :show="!!detail" dialog-class="modal-lg modal-dialog-centered modal-dialog-scrollable" @close="detail = null">
        <template v-if="detail">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title mb-1"><i class="bi bi-journal-text"></i> Log entry #{{ detail.id }}</h5>
                    <div class="d-flex flex-wrap gap-2 align-items-center">
                        <span :class="badge(detail.level)">{{ detail.level }}</span>
                        <span class="text-muted small">{{ detail.category }}</span>
                    </div>
                </div>
                <button type="button" class="btn-close" aria-label="Close" @click="detail = null"></button>
            </div>

            <div class="modal-body">
                <div class="inv-stats">
                    <div class="inv-stat"><span>Date &amp; time</span><strong>{{ detail.created_at }}</strong></div>
                    <div class="inv-stat"><span>Level</span><strong class="text-capitalize">{{ detail.level }}</strong></div>
                    <div class="inv-stat"><span>User</span><strong>{{ detail.user || 'System' }}</strong></div>
                    <div class="inv-stat"><span>IP</span><strong>{{ detail.ip_address || '—' }}</strong></div>
                </div>

                <h6 class="detail-heading"><i class="bi bi-chat-left-text"></i> Message</h6>
                <p class="mb-0" style="white-space: pre-wrap; word-break: break-word;">{{ detail.message }}</p>

                <template v-if="detail.doc_refs && detail.doc_refs.length">
                    <h6 class="detail-heading"><i class="bi bi-link-45deg"></i> References</h6>
                    <div class="d-flex flex-wrap gap-1">
                        <span v-for="ref in detail.doc_refs" :key="ref" class="badge bg-light text-dark border" style="font-family: monospace;">{{ ref }}</span>
                    </div>
                </template>

                <template v-if="hasContext(detail.context)">
                    <h6 class="detail-heading"><i class="bi bi-braces"></i> Context</h6>
                    <div class="inv-raw-wrap">
                        <button type="button" class="inv-raw-copy" @click="copyContext">
                            <i :class="['bi', copied ? 'bi-check2' : 'bi-clipboard']"></i> {{ copied ? 'Copied!' : 'Copy' }}
                        </button>
                        <pre class="inv-raw mb-0">{{ ctxText() }}</pre>
                    </div>
                </template>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-reload" @click="detail = null">Close</button>
            </div>
        </template>
    </AppModal>
</template>
