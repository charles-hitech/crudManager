import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';

// Finds the menu item for a URL: the longest matching route wins
// (e.g. /settings/email beats /settings).
export function findCurrentItem(nav, url) {
    const path = (url ?? '').split('?')[0];
    const matches = (t) => (t === '/' ? path === '/' : path === t || path.startsWith(t + '/'));
    let best = null;
    let bestLen = -1;
    for (const sec of nav?.sections ?? []) {
        for (const it of sec.items ?? []) {
            const t = (it.route ?? '').split('?')[0];
            if (t && matches(t) && t.length > bestLen) {
                best = it;
                bestLen = t.length;
            }
        }
    }
    return best;
}

// The page title/icon follow the label set in Menu Manager.
// Pages that are not menu items fall back to the controller's pageTitle.
export function useMenuTitle() {
    const page = usePage();
    const current = computed(() => findCurrentItem(page.props.nav, page.url));
    const title = computed(() => current.value?.label ?? page.props.pageTitle ?? '');
    const icon = computed(() => current.value?.icon ?? null);
    return { title, icon, current };
}
