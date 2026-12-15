<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { useRealtime } from '@/composables/useRealtime.js';
import { push } from '@/composables/usePush.js';
import { playSound } from '@/composables/alertSound.js';
import { ago, notificationIcon as icon } from '@/composables/notificationMeta.js';

// Topbar bell: the user's own notifications (cron failed, sync failed, custom messages...) plus the cron error count.
const props = defineProps({ cronErrors: { type: Object, default: null } });
const page = usePage();

const open = ref(false);
const items = ref([]);
const unread = ref(0);
const root = ref(null);
let timer = null;

const cronCount = computed(() => props.cronErrors?.count ?? 0);
const total = computed(() => unread.value + cronCount.value);
const badge = computed(() => (total.value > 99 ? '99+' : String(total.value)));

async function load() {
    try {
        const res = await fetch('/notifications?limit=5', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        if (!res.ok) return;
        const b = await res.json();
        items.value = b.items ?? [];
        unread.value = b.unread ?? 0;
        announce();
    } catch { /* offline: keep what we have */ }
}

// Play the tone chosen in Settings > Notifications for the most serious alert that is new since the last load.
// The first load only remembers what is already there; a push that just played its own tone is not repeated.
const seen = new Set();
let primed = false;
const RANK = { critical: 3, high: 2, normal: 1 };
function announce() {
    const fresh = items.value.filter((n) => !n.read && !seen.has(n.id));
    items.value.forEach((n) => seen.add(n.id));
    if (!primed) { primed = true; return; }
    if (!fresh.length || Date.now() - push.lastReceived < 5000) return;
    const cfg = page.props.alertSounds;
    if (!cfg) return;
    const levelOf = (n) => cfg.events?.[n.event] ?? 'normal';
    const top = fresh.reduce((a, n) => (RANK[levelOf(n)] > RANK[levelOf(a)] ? n : a));
    playSound(cfg.levels?.[levelOf(top)]);
}
async function markRead(payload) {
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
    try {
        const res = await fetch('/notifications/read', { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify(payload) });
        if (res.ok) { const b = await res.json(); items.value = b.items ?? []; unread.value = b.unread ?? 0; }
    } catch { /* ignore */ }
}

function toggle() {
    open.value = !open.value;
    if (open.value) load();
}
function go(n) {
    if (!n.read) markRead({ ids: [n.id] });
    open.value = false;
    const u = n.url || '/';
    if (u.startsWith('/')) router.visit(u); else window.open(u, '_blank', 'noopener');
}
const outside = (e) => { if (open.value && root.value && !root.value.contains(e.target)) open.value = false; };
const esc = (e) => { if (e.key === 'Escape') open.value = false; };

// A notification was added for this user: refresh at once over the socket (no waiting for the poll below).
const { connected: socketOn } = useRealtime(
    computed(() => page.props.realtime?.userChannel),
    '.NotificationAdded',
    load,
    { enabled: computed(() => !!page.props.realtime?.enabled && !!page.props.realtime?.userChannel), debounce: 150 },
);

onMounted(() => {
    load();
    // Fallback poll: every 60 s while the socket is down or not set up, only a slow safety check (5 min) while it is connected.
    let last = Date.now();
    timer = setInterval(() => {
        if (document.hidden) return;
        if (socketOn.value && Date.now() - last < 300000) return;
        last = Date.now();
        load();
    }, 60000);
    document.addEventListener('mousedown', outside);
    document.addEventListener('keydown', esc);
});
onBeforeUnmount(() => {
    clearInterval(timer);
    document.removeEventListener('mousedown', outside);
    document.removeEventListener('keydown', esc);
});
// A push reached this browser: refresh the bell at once.
watch(() => push.lastReceived, load);
// The socket (re)connected: anything added while it was down is picked up now.
watch(socketOn, (on) => { if (on) load(); });
</script>

<template>
    <div ref="root" class="nb">
        <button type="button" class="theme-toggle position-relative" :title="total ? total + ' new' : 'No new notifications'" aria-label="Notifications" :aria-expanded="open" @click="toggle">
            <i :class="['bi', total ? 'bi-bell-fill' : 'bi-bell']"></i>
            <span v-if="total" class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size: .65rem">{{ badge }}</span>
        </button>

        <div v-if="open" class="nb-panel" role="dialog" aria-label="Notifications">
            <div class="nb-head">
                <strong>Notifications</strong>
                <button v-if="unread" type="button" class="btn btn-link btn-sm p-0" @click="markRead({ all: true })">Mark all read</button>
            </div>

            <button v-if="cronCount" type="button" class="nb-item nb-cron" @click="open = false; router.visit('/workflow?errors=1')">
                <i class="bi bi-exclamation-octagon text-danger"></i>
                <span class="nb-tx"><b>{{ cronCount }} cron job(s) with errors</b><small>Open the failing jobs</small></span>
                <i class="bi bi-chevron-right small text-muted"></i>
            </button>

            <div v-if="!items.length && !cronCount" class="nb-empty"><i class="bi bi-bell-slash"></i>No notifications yet.</div>
            <div class="nb-list">
                <button v-for="n in items" :key="n.id" type="button" :class="['nb-item', { unread: !n.read }]" @click="go(n)">
                    <i :class="['bi', icon(n.event)]"></i>
                    <span class="nb-tx"><b>{{ n.title }}</b><small v-if="n.body">{{ n.body }}</small><small class="nb-time">{{ ago(n.at) }}</small></span>
                    <span v-if="!n.read" class="nb-dot"></span>
                </button>
            </div>
            <button type="button" class="nb-all" @click="open = false; router.visit('/notifications/all')">View all notifications<i class="bi bi-arrow-right ms-1"></i></button>
        </div>
    </div>
</template>

<style scoped>
.nb { position: relative; display: inline-flex; }
.nb-panel { position: absolute; top: calc(100% + 8px); right: -6px; z-index: 2000; width: min(380px, 92vw); max-height: 70vh; display: flex; flex-direction: column; background: var(--bs-body-bg, #fff); color: var(--bs-body-color, #212529); border: 1px solid var(--bs-border-color, #dee2e6); border-radius: 14px; box-shadow: 0 16px 40px rgba(15, 23, 42, .22); overflow: hidden; }
.nb-head { display: flex; align-items: center; justify-content: space-between; padding: 12px 14px; border-bottom: 1px solid var(--bs-border-color, #eee); }
.nb-list { overflow: auto; }
.nb-item { display: flex; align-items: flex-start; gap: 10px; width: 100%; padding: 10px 14px; border: 0; border-bottom: 1px solid var(--bs-border-color, #f0f0f0); background: transparent; color: inherit; text-align: left; }
.nb-item:hover { background: rgba(var(--accent-rgb, 5, 150, 105), .07); }
.nb-item.unread { background: rgba(var(--accent-rgb, 5, 150, 105), .06); }
.nb-item > i:first-child { font-size: 1.15rem; margin-top: 2px; flex: none; }
.nb-tx { flex: 1; min-width: 0; display: flex; flex-direction: column; line-height: 1.3; }
.nb-tx b { font-size: .86rem; font-weight: 600; }
.nb-tx small { font-size: .78rem; color: var(--bs-secondary-color, #6c757d); overflow-wrap: anywhere; }
.nb-time { margin-top: 2px; font-size: .7rem !important; opacity: .8; }
.nb-dot { flex: none; width: 8px; height: 8px; margin-top: 7px; border-radius: 50%; background: rgb(var(--accent-rgb, 5, 150, 105)); }
.nb-all { flex: none; padding: 10px 14px; border: 0; border-top: 1px solid var(--bs-border-color, #eee); background: transparent; color: rgb(var(--accent-rgb, 5, 150, 105)); font-weight: 600; font-size: .84rem; }
.nb-all:hover { background: rgba(var(--accent-rgb, 5, 150, 105), .07); }
.nb-cron { background: rgba(220, 38, 38, .06); }
.nb-empty { padding: 28px 14px; text-align: center; font-size: .86rem; color: var(--bs-secondary-color, #6c757d); }
.nb-empty i { display: block; font-size: 1.6rem; margin-bottom: 6px; opacity: .5; }
@media (max-width: 767.98px) {
    /* Pinned to the screen, not to the bell, so it can never run off the edge of a phone */
    .nb { position: static; }
    .nb-panel { position: fixed; top: calc(var(--topbar-h, 46px) + env(safe-area-inset-top) + 4px); left: 8px; right: 8px; width: auto; max-height: calc(100dvh - var(--topbar-h, 46px) - env(safe-area-inset-top) - var(--bn-h, 58px) - env(safe-area-inset-bottom) - 24px); border-radius: 14px; }
    /* The slim header would cut a badge that sticks out above the bell: keep it inside the button's top-right corner */
    .nb .badge { top: 2px !important; left: auto !important; right: -2px; transform: none !important; padding: .2em .4em; line-height: 1; min-width: 1.35em; }
    .nb-item { padding: 12px 14px; }
    .nb-all { padding: 14px; }
}
</style>
