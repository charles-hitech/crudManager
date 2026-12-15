// Phones: "Load more" appends the next page's rows to the list instead of replacing them.
// Desktop (and any page that is not on page 1 of a fresh filter) keeps the normal numbered pagination.
//
//   const lm = useLoadMore(() => props.rows, { page: () => props.page, totalPages: () => props.totalPages, total: () => props.total });
//   <tr v-for="r in lm.shown.value" ...>   <LoadMore :lm="lm" />
//
// loadMore() re-requests the current URL with page+1 (so every active filter/search/sort is kept); when the new props
// arrive the rows are appended. Any other prop change (filter, search, sort, per-page, reload) starts the list again.
import { computed, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';

const phone = ref(typeof window !== 'undefined' && window.matchMedia('(max-width: 767.98px)').matches);
if (typeof window !== 'undefined') {
    const mq = window.matchMedia('(max-width: 767.98px)');
    mq.addEventListener('change', (e) => (phone.value = e.matches));
}

export function useLoadMore(rowsFn, opts = {}) {
    const { page = () => 1, totalPages = () => 1, total = () => null, key = 'id', pageParam = 'page', only = null } = opts;
    const acc = ref([...(rowsFn() ?? [])]);
    const loading = ref(false);
    let appending = false;

    const idOf = (r) => (typeof key === 'function' ? key(r) : r?.[key] ?? JSON.stringify(r));

    watch(rowsFn, (rows) => {
        const next = rows ?? [];
        if (appending) {
            const seen = new Set(acc.value.map(idOf));
            acc.value = [...acc.value, ...next.filter((r) => !seen.has(idOf(r)))];
        } else {
            acc.value = [...next];
        }
        appending = false;
        loading.value = false;
    });

    const shown = computed(() => (phone.value ? acc.value : rowsFn() ?? []));
    // How far we have loaded (the server's current page after the last append).
    const current = computed(() => Number(page()) || 1);
    const last = computed(() => Number(totalPages()) || 1);
    const hasMore = computed(() => current.value < last.value);

    function loadMore() {
        if (loading.value || !hasMore.value) return;
        loading.value = true;
        appending = true;
        const params = Object.fromEntries(new URLSearchParams(window.location.search));
        params[pageParam] = current.value + 1;
        router.get(window.location.pathname, params, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            ...(only ? { only } : {}),
            onError: () => { appending = false; loading.value = false; },
            onCancel: () => { appending = false; loading.value = false; },
        });
    }

    return { shown, loading, hasMore, loadMore, phone, count: computed(() => acc.value.length), total: computed(() => total()) };
}
