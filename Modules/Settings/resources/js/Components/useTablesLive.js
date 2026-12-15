import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { useRealtime } from '@/composables/useRealtime';

// Row counts (Data Studio, System Monitor > Database) refresh the moment tables change: Reverb event "TablesChanged"
// on the super admin channel "system-monitor". Returns `connected`; when it is false (socket off / down) nothing
// changes and the page keeps its old behaviour (page load, or the Auto Refresh timer).
export function useTablesLive(onChange) {
    const page = usePage();
    return useRealtime(computed(() => page.props.realtime?.monitorChannel), '.TablesChanged', () => onChange(), { debounce: 800 });
}
