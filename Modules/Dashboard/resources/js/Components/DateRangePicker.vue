<script setup>
// Time-range picker: presets on the right, month calendar (two clicks pick a range) on the left,
// Start / End inputs below and an Apply button. Emits apply({ range, from, to }).
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';

const props = defineProps({
    range: { type: String, default: '24h' },
    from: { type: String, default: '' }, // 'YYYY-MM-DDTHH:mm'
    to: { type: String, default: '' },
});
const emit = defineEmits(['apply']);

const PRESETS = [
    ['30m', 'Last 30 minutes'], ['1h', 'Last 1 hour'], ['6h', 'Last 6 hours'], ['12h', 'Last 12 hours'],
    ['24h', 'Last 24 hours'], ['7d', 'Last 7 days'], ['14d', 'Last 14 days'], ['30d', 'Last 30 days'],
];
const DOW = ['Su', 'Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa'];

const open = ref(false);
const root = ref(null);
const start = ref(props.from);
const end = ref(props.to);
const pickedRange = ref(props.range);
const view = ref(new Date()); // month shown

const pad = (n) => String(n).padStart(2, '0');
const ymd = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
const dayOf = (s) => (s ? s.slice(0, 10) : '');
const timeOf = (s, fallback) => (s && s.length >= 16 ? s.slice(11, 16) : fallback);
const pretty = (s) => (s ? new Date(s).toLocaleString('en-US', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : '');

const label = computed(() => {
    const p = PRESETS.find(([k]) => k === props.range);
    return p ? p[1] : `${pretty(props.from)} – ${pretty(props.to)}`;
});

watch(() => [props.range, props.from, props.to], () => {
    pickedRange.value = props.range;
    start.value = props.from;
    end.value = props.to;
});

const monthLabel = computed(() => view.value.toLocaleString('en-US', { month: 'long', year: 'numeric' }));
const cells = computed(() => {
    const y = view.value.getFullYear();
    const m = view.value.getMonth();
    const first = new Date(y, m, 1).getDay();
    const days = new Date(y, m + 1, 0).getDate();
    const out = Array.from({ length: first }, () => null);
    for (let d = 1; d <= days; d++) out.push(new Date(y, m, d));

    return out;
});
const shiftMonth = (n) => (view.value = new Date(view.value.getFullYear(), view.value.getMonth() + n, 1));

const today = ymd(new Date());
const inRange = (d) => dayOf(start.value) && dayOf(end.value) && ymd(d) >= dayOf(start.value) && ymd(d) <= dayOf(end.value);
const isEdge = (d) => ymd(d) === dayOf(start.value) || ymd(d) === dayOf(end.value);

// Two-click range: the first click starts a new range, the second one closes it.
let picking = false;
function pickDay(d) {
    const day = ymd(d);
    pickedRange.value = 'custom';
    if (!picking) {
        start.value = `${day}T00:00`;
        end.value = `${day}T23:59`;
        picking = true;
    } else {
        const a = dayOf(start.value);
        const [lo, hi] = day < a ? [day, a] : [a, day];
        start.value = `${lo}T${timeOf(start.value, '00:00')}`;
        end.value = `${hi}T23:59`;
        picking = false;
    }
}

function pickPreset(key) {
    pickedRange.value = key;
    emit('apply', { range: key });
    open.value = false;
}

const valid = computed(() => start.value && end.value && start.value <= end.value);
function apply() {
    if (!valid.value) return;
    if (pickedRange.value !== 'custom') return pickPreset(pickedRange.value);
    emit('apply', { range: 'custom', from: start.value, to: end.value });
    open.value = false;
}

const onDoc = (e) => {
    if (open.value && root.value && !root.value.contains(e.target)) open.value = false;
};
onMounted(() => document.addEventListener('mousedown', onDoc));
onBeforeUnmount(() => document.removeEventListener('mousedown', onDoc));
</script>

<template>
    <div ref="root" class="drp">
        <button type="button" class="drp-btn" @click="open = !open">
            <i class="bi bi-calendar3 me-2"></i>{{ label }}
        </button>
        <div v-if="open" class="drp-pop">
            <div class="drp-main">
                <div class="drp-cal">
                    <div class="drp-head">
                        <strong>{{ monthLabel }}</strong>
                        <span>
                            <button type="button" class="btn btn-sm btn-outline-secondary" aria-label="Previous month" @click="shiftMonth(-1)"><i class="bi bi-chevron-left"></i></button>
                            <button type="button" class="btn btn-sm btn-outline-secondary ms-1" aria-label="Next month" @click="shiftMonth(1)"><i class="bi bi-chevron-right"></i></button>
                        </span>
                    </div>
                    <div class="drp-grid">
                        <span v-for="w in DOW" :key="w" class="drp-dow">{{ w }}</span>
                        <template v-for="(d, i) in cells" :key="i">
                            <span v-if="!d"></span>
                            <button v-else type="button" :class="['drp-day', { inrange: inRange(d), edge: isEdge(d), today: ymd(d) === today, future: ymd(d) > today }]" @click="pickDay(d)">{{ d.getDate() }}</button>
                        </template>
                    </div>
                </div>
                <ul class="drp-presets">
                    <li v-for="[k, l] in PRESETS" :key="k">
                        <button type="button" :class="{ active: pickedRange === k }" @click="pickPreset(k)">{{ l }}</button>
                    </li>
                </ul>
            </div>
            <div class="drp-times">
                <label>Start<input v-model="start" type="datetime-local" class="form-control form-control-sm" @input="pickedRange = 'custom'" /></label>
                <label>End<input v-model="end" type="datetime-local" class="form-control form-control-sm" @input="pickedRange = 'custom'" /></label>
            </div>
            <div class="drp-foot">
                <span v-if="!valid" class="text-danger small me-auto">Start must be before end.</span>
                <button type="button" class="drp-apply" :disabled="!valid" @click="apply">Apply</button>
            </div>
        </div>
    </div>
</template>

<style scoped>
/* Colours come from the app theme variables (accent colour + dark mode). */
.drp { position: relative; display: inline-block; }
.drp-btn { display: inline-flex; align-items: center; gap: 8px; height: 38px; padding: 0 14px; border-radius: var(--radius, 10px); border: 1px solid rgba(var(--accent-rgb), 0.4); background: rgba(var(--accent-rgb), 0.08); color: var(--accent-dark); font-weight: 600; }
.drp-btn:hover { background: rgba(var(--accent-rgb), 0.16); }
.drp-pop { position: absolute; right: 0; top: calc(100% + 6px); z-index: 1050; width: 480px; max-width: calc(100vw - 24px); background: var(--card-bg); color: var(--text-main); border: 1px solid var(--card-border); border-radius: 12px; box-shadow: 0 10px 30px rgba(0, 0, 0, 0.25); }
.drp-main { display: flex; border-bottom: 1px solid var(--card-border); }
.drp-cal { flex: 1; padding: 14px; min-width: 0; }
.drp-head { display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px; }
.drp-grid { display: grid; grid-template-columns: repeat(7, 1fr); gap: 2px; text-align: center; }
.drp-dow { font-size: 0.75rem; color: var(--text-muted); padding: 4px 0; }
.drp-day { border: 0; background: transparent; color: inherit; padding: 6px 0; border-radius: 0; cursor: pointer; font-size: 0.85rem; }
.drp-day:hover { background: var(--sb-hover); }
.drp-day.today { font-weight: 700; color: var(--accent-dark); }
.drp-day.future { opacity: 0.45; }
.drp-day.inrange { background: rgba(var(--accent-rgb), 0.18); }
.drp-day.edge { background: var(--accent); color: #fff; opacity: 1; }
.drp-presets { list-style: none; margin: 0; padding: 10px 6px; width: 150px; border-left: 1px solid var(--card-border); }
.drp-presets button { width: 100%; text-align: left; border: 0; background: transparent; color: inherit; padding: 6px 10px; border-radius: 6px; font-size: 0.85rem; }
.drp-presets button:hover { background: var(--sb-hover); }
.drp-presets button.active { font-weight: 700; background: rgba(var(--accent-rgb), 0.14); color: var(--accent-dark); }
.drp-times { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; padding: 12px 14px 0; }
.drp-times label { font-size: 0.75rem; color: var(--text-muted); display: flex; flex-direction: column; gap: 4px; }
.drp-times input { background: var(--card-bg); color: var(--text-main); border-color: var(--card-border); color-scheme: light; }
:global([data-bs-theme='dark']) .drp-times input { color-scheme: dark; }
.drp-apply { border: 0; border-radius: 8px; padding: 6px 18px; font-size: 0.875rem; font-weight: 600; color: #fff; background: var(--accent); box-shadow: 0 2px 6px rgba(var(--accent-rgb), 0.35); cursor: pointer; }
.drp-apply:hover:not(:disabled) { background: var(--accent-dark); }
.drp-apply:disabled { opacity: 0.5; cursor: not-allowed; }
.drp-foot { display: flex; justify-content: flex-end; align-items: center; padding: 10px 14px 12px; }
@media (max-width: 575.98px) { .drp-main { flex-direction: column; } .drp-presets { width: auto; border-left: 0; border-top: 1px solid var(--card-border); display: grid; grid-template-columns: 1fr 1fr; } }
</style>
