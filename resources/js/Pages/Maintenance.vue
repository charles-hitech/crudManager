<script>
// Standalone page (no sidebar): shown to a company's users while that company is down.
export default { layout: null };
</script>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';

const props = defineProps({
    message: String,
    since: { type: String, default: null }, // ISO time the company went down
    until: { type: String, default: null }, // ISO auto up time; null = it will be brought up by hand
});

const page = usePage();
const company = computed(() => page.props.company ?? {});
const brand = computed(() => page.props.app ?? { name: 'SyncCare', logo: '/assets/img/synccare-icon-64.png' });
// Other companies this user may switch to that are still running.
const others = computed(() => (company.value.options ?? []).filter((c) => !c.down && c.id !== company.value.current?.id));
const busy = ref(false);

// ---- live countdown ----
const now = ref(Date.now());
const untilMs = computed(() => (props.until ? new Date(props.until).getTime() : null));
const sinceMs = computed(() => (props.since ? new Date(props.since).getTime() : null));
const remaining = computed(() => (untilMs.value === null ? null : Math.max(0, untilMs.value - now.value)));
const finished = computed(() => remaining.value === 0);

const parts = computed(() => {
    const total = Math.floor((remaining.value ?? 0) / 1000);
    return [
        { label: 'Days', value: Math.floor(total / 86400) },
        { label: 'Hours', value: Math.floor((total % 86400) / 3600) },
        { label: 'Minutes', value: Math.floor((total % 3600) / 60) },
        { label: 'Seconds', value: total % 60 },
    ];
});
// Hide empty leading units (no "0 days" when it is only an hour away).
const shownParts = computed(() => {
    const i = parts.value.findIndex((p) => p.value > 0);
    return parts.value.slice(i < 0 ? 3 : Math.min(i, 2));
});

// Share of the planned downtime that has already passed (needs both ends).
const progress = computed(() => {
    if (untilMs.value === null || sinceMs.value === null || untilMs.value <= sinceMs.value) return null;
    return Math.min(100, Math.max(0, ((now.value - sinceMs.value) / (untilMs.value - sinceMs.value)) * 100));
});

const fmt = (ms) => new Date(ms).toLocaleString(undefined, { weekday: 'short', day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' });
const sinceText = computed(() => (sinceMs.value ? fmt(sinceMs.value) : null));
const untilText = computed(() => (untilMs.value ? fmt(untilMs.value) : null));

// ---- live updates: every 3 seconds the page asks the server again, so a changed auto up time or message
// shows up by itself, and once the company is up the visitor lands on the normal page ----
const POLL_MS = 3000;
let tick = null;
let poll = null;
let loading = false;

// Only the maintenance props are requested while this page is still shown (a light partial reload);
// when the company is up the server answers with the real page instead, and Inertia swaps to it.
function reload() {
    if (loading) return; // never stack requests if the server is slow
    loading = true;
    router.reload({
        only: ['message', 'since', 'until'],
        preserveScroll: true,
        onFinish: () => (loading = false),
    });
}
// A background tab does not need to poll; check right away when it comes back to the front.
const onVisible = () => {
    if (!document.hidden) reload();
};

onMounted(() => {
    tick = setInterval(() => (now.value = Date.now()), 1000); // the countdown
    poll = setInterval(() => {
        if (!document.hidden) reload();
    }, POLL_MS);
    document.addEventListener('visibilitychange', onVisible);
});
onBeforeUnmount(() => {
    clearInterval(tick);
    clearInterval(poll);
    document.removeEventListener('visibilitychange', onVisible);
});

function switchTo(id) {
    busy.value = true;
    router.post('/company/switch', { company_id: Number(id) }, { preserveState: false, onFinish: () => (busy.value = false) });
}
const logout = () => router.post('/logout');
</script>

<template>
    <Head title="Under maintenance" />

    <div class="maint-bg min-vh-100 d-flex align-items-center justify-content-center p-3">
        <div class="maint-card text-center">
            <div class="maint-bar"></div>
            <div class="maint-body">
                <!-- Header: logo, then icon + title side by side -->
                <img :src="brand.logo" :alt="brand.name" height="32" class="mb-2" />
                <div class="d-flex align-items-center justify-content-center gap-3 mb-1">
                    <div class="maint-icon"><i class="bi bi-tools"></i></div>
                    <h1 class="maint-title mb-0">Under maintenance</h1>
                </div>
                <p v-if="company.current" class="maint-company mb-2"><i class="bi bi-buildings"></i> {{ company.current.name }}</p>
                <div class="maint-message mb-3 text-break">{{ message }}</div>

                <!-- Auto up time with a live countdown -->
                <div v-if="untilMs !== null" class="maint-panel mb-3">
                    <template v-if="!finished">
                        <div class="maint-label mb-2">Expected back in</div>
                        <div class="d-flex justify-content-center gap-2 mb-2">
                            <div v-for="p in shownParts" :key="p.label" class="maint-unit">
                                <div class="maint-num">{{ String(p.value).padStart(2, '0') }}</div>
                                <div class="maint-unit-label">{{ p.label }}</div>
                            </div>
                        </div>
                        <div v-if="progress !== null" class="maint-track mb-2" role="progressbar" :aria-valuenow="Math.round(progress)" aria-valuemin="0" aria-valuemax="100">
                            <div class="maint-fill" :style="{ width: progress + '%' }"></div>
                        </div>
                        <div class="maint-when"><i class="bi bi-clock"></i> Back around <strong>{{ untilText }}</strong><span v-if="sinceText"> &nbsp;·&nbsp; Started {{ sinceText }}</span></div>
                    </template>
                    <template v-else>
                        <div class="spinner-border spinner-border-sm me-2" aria-hidden="true"></div>
                        <span class="fw-semibold">Almost there. Bringing things back online…</span>
                    </template>
                </div>
                <div v-else class="maint-panel mb-3">
                    <div class="fw-semibold"><i class="bi bi-hourglass-split"></i> We will be back as soon as possible</div>
                    <div class="maint-when mt-1">No time has been set.<span v-if="sinceText"> Started {{ sinceText }}.</span></div>
                </div>

                <!-- What it means for the visitor: one short line -->
                <p class="maint-note mb-3"><i class="bi bi-shield-check"></i> Your data is safe. This page opens the site by itself when it is ready.</p>

                <div class="d-flex flex-wrap justify-content-center gap-2">
                    <button type="button" class="btn btn-dark px-4" @click="reload"><i class="bi bi-arrow-clockwise"></i> Check again</button>
                    <button type="button" class="btn btn-outline-dark" @click="logout"><i class="bi bi-box-arrow-right"></i> Sign out</button>
                </div>

                <div v-if="company.canSwitch && others.length" class="mt-3 pt-2 maint-divider">
                    <p class="maint-when mb-2">Work in another company</p>
                    <div class="d-flex flex-wrap justify-content-center gap-2">
                        <button v-for="c in others" :key="c.id" type="button" class="btn btn-sm btn-outline-dark" :disabled="busy" @click="switchTo(c.id)">{{ c.name }}</button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>

<style scoped>
/* Flat, high-contrast look, compact enough to fit one screen without scrolling. */
.maint-bg {
    background: var(--bs-tertiary-bg);
    -webkit-font-smoothing: antialiased;
    -moz-osx-font-smoothing: grayscale;
}
.maint-card {
    max-width: 640px;
    width: 100%;
    background: var(--bs-body-bg);
    color: var(--bs-body-color);
    border: 1px solid var(--bs-border-color);
    border-radius: 12px;
    box-shadow: 0 2px 8px rgb(0 0 0 / 0.08);
    overflow: hidden;
}
.maint-bar {
    height: 5px;
    background: var(--bs-warning);
}
.maint-body {
    padding: 1.25rem 1.5rem;
}
.maint-icon {
    width: 48px;
    height: 48px;
    flex: none;
    border-radius: 50%;
    display: grid;
    place-items: center;
    font-size: 1.4rem;
    color: #212529;
    background: var(--bs-warning);
}
.maint-title {
    font-size: 1.75rem;
    font-weight: 800;
    line-height: 1.15;
    color: var(--bs-emphasis-color);
}
.maint-company {
    font-size: 0.95rem;
    font-weight: 700;
}
/* The message is the main sentence: dark, in its own highlighted box. */
.maint-message {
    padding: 0.6rem 0.9rem;
    border-left: 5px solid var(--bs-warning);
    border-radius: 6px;
    background: var(--bs-tertiary-bg);
    font-size: 1.05rem;
    font-weight: 600;
    line-height: 1.4;
    text-align: left;
    color: var(--bs-emphasis-color);
}
.maint-panel {
    padding: 0.9rem 1rem;
    border-radius: 10px;
    background: var(--bs-body-bg);
    border: 2px solid var(--bs-emphasis-color);
}
.maint-label {
    font-size: 0.8rem;
    font-weight: 800;
    letter-spacing: 0.08em;
    text-transform: uppercase;
    color: var(--bs-emphasis-color);
}
.maint-unit {
    min-width: 84px;
    padding: 0.45rem 0.4rem;
    border-radius: 8px;
    /* Inverted in dark mode automatically: strongest text colour as background. */
    background: var(--bs-emphasis-color);
    color: var(--bs-body-bg);
}
.maint-num {
    font-size: 2rem;
    font-weight: 800;
    line-height: 1.05;
    font-variant-numeric: tabular-nums;
}
.maint-unit-label {
    font-size: 0.7rem;
    font-weight: 700;
    letter-spacing: 0.06em;
    text-transform: uppercase;
}
.maint-track {
    height: 8px;
    border-radius: 4px;
    background: var(--bs-border-color);
    overflow: hidden;
}
.maint-fill {
    height: 100%;
    background: var(--bs-emphasis-color);
    transition: width 1s linear;
}
.maint-when {
    font-size: 0.9rem;
    color: var(--bs-body-color);
}
.maint-note {
    font-size: 0.9rem;
    color: var(--bs-body-color);
}
.maint-divider {
    border-top: 1px solid var(--bs-border-color);
}
/* Very short screens (landscape phones): squeeze a little more. */
@media (max-height: 640px) {
    .maint-body { padding: 0.9rem 1.1rem; }
    .maint-num { font-size: 1.6rem; }
    .maint-unit { min-width: 70px; }
}
</style>
