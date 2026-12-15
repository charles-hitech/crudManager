import { computed, ref } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { useRealtime } from '@/composables/useRealtime';

// Live System Monitor feed (Reverb channel "system-monitor", super admins only).
// `flowing()` is true only while ticks really arrive (the emitter command may take up to a minute to start),
// so callers keep their polling until then and stop it once the socket delivers.
const STALE_MS = 15000;

export function useMonitorFeed(onTick) {
    const page = usePage();
    const lastAt = ref(0);
    const { connected } = useRealtime(
        computed(() => page.props.realtime?.monitorChannel),
        '.MonitorTick',
        (data) => { lastAt.value = Date.now(); onTick?.(data); },
        { debounce: 0 },
    );
    const flowing = () => connected.value && Date.now() - lastAt.value < STALE_MS;

    return { connected, flowing };
}
