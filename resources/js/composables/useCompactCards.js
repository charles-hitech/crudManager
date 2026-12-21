import { onBeforeUnmount, onMounted, ref } from 'vue';

/**
 * `compact` is true on phones (< 768px). Settings cards fold (default collapsed) only there; on a desktop screen they stay open.
 * Usage: const { compact, foldable } = useCompactCards();  foldable(open) = open || !compact
 */
export function useCompactCards() {
    const mq = typeof window !== 'undefined' && window.matchMedia ? window.matchMedia('(max-width: 767.98px)') : null;
    const compact = ref(!!mq?.matches);
    const sync = () => (compact.value = !!mq?.matches);
    onMounted(() => mq?.addEventListener?.('change', sync));
    onBeforeUnmount(() => mq?.removeEventListener?.('change', sync));

    /** is a card shown open: always on desktop, only when toggled on a phone */
    const shown = (open) => !compact.value || !!open;
    return { compact, shown };
}
