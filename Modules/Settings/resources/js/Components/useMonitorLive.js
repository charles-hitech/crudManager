import { computed, onMounted, ref } from 'vue';
import { useMonitorFeed } from './useMonitorFeed';

// CPU / memory polling shared by the Summary and Server pages (light JSON endpoint).
// The page renders first; the first reading is fetched right after mount because it can take a second or two.
export function useMonitorLive() {
    const liveData = ref({});
    const liveLoaded = ref(false);
    const liveError = ref(false);
    const history = ref([]);
    let busy = false;

    function apply(data) {
        liveData.value = data;
        liveError.value = false;
        liveLoaded.value = true;
        const p = data.cpu?.percent;
        if (p != null) history.value = [...history.value.slice(-29), p];
    }
    // Reverb pushes a reading every few seconds; fetch() polling below only runs while no push is arriving.
    const { flowing } = useMonitorFeed((d) => d?.live && apply(d.live));
    // Second reading shortly after the first so the graph appears quickly (the host reading is cached ~5s).
    onMounted(async () => { await poll(); setTimeout(poll, 5500); });

    async function poll() {
        if (document.hidden || busy || flowing()) return;
        busy = true;
        try {
            const res = await fetch('/settings/system-monitor/live', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            if (!res.ok) throw new Error(res.status);
            apply(await res.json());
        } catch {
            liveError.value = true;
        } finally {
            busy = false;
        }
    }

    const spark = computed(() => {
        const h = history.value;
        if (h.length < 2) return '';
        return h.map((v, i) => `${(i / (h.length - 1)) * 100},${30 - (Math.min(v, 100) / 100) * 30}`).join(' ');
    });
    const sparkArea = computed(() => (spark.value ? `0,30 ${spark.value} 100,30` : ''));
    const sparkLastTop = computed(() => {
        const h = history.value;
        return h.length ? (1 - Math.min(h[h.length - 1], 100) / 100) * 100 : 100;
    });
    // Busier CPU = faster pulse (0.5s to 1.6s).
    const beatSpeed = computed(() => `${(1.6 - Math.min(liveData.value?.cpu?.percent ?? 0, 100) / 100 * 1.1).toFixed(2)}s`);

    return { history, liveData, liveLoaded, liveError, poll, spark, sparkArea, sparkLastTop, beatSpeed };
}
