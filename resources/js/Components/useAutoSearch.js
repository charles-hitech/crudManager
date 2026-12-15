import { watch } from 'vue';

/**
 * Debounced "search as you type".
 *
 * @param {() => string} getText     current text of the search box
 * @param {() => string} getApplied  the search value the server last applied (page prop)
 * @param {() => void}   apply       runs the search (the page's existing submit function)
 * @param {number}       delay       ms of typing pause before searching
 * @returns {{ pending: () => boolean }} pending() is true while a typed change is waiting to fire,
 *          so a page can avoid overwriting the box with a stale server value mid-typing.
 */
export function useAutoSearch(getText, getApplied, apply, delay = 400) {
    let timer = null;

    watch(getText, () => {
        clearTimeout(timer);
        timer = setTimeout(() => {
            timer = null;
            const text = String(getText() ?? '').trim();
            const applied = String(getApplied() ?? '').trim();
            if (text !== applied) apply();
        }, delay);
    });

    return { pending: () => timer !== null };
}
