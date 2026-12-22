<script setup>
import { computed, nextTick, onMounted } from 'vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import GeneralTab from './Tabs/GeneralTab.vue';
import EmailTab from './Tabs/EmailTab.vue';
import CronTab from './Tabs/CronTab.vue';
import SocketTab from './Tabs/SocketTab.vue';
import NotificationsTab from './Tabs/NotificationsTab.vue';
import AiAssistantCard from '../Components/AiAssistantCard.vue';

// On a phone the tab row scrolls sideways: bring the open tab into view.
onMounted(() => nextTick(() => document.querySelector('.settings-tabs .nav-link.active')?.scrollIntoView({ inline: 'center', block: 'nearest' })));

const props = defineProps({
    tab: { type: String, default: 'general' },
    pageTitle: String,
    // Cron tab
    canWrite: Boolean,
    // General / Email tabs
    general: Object,
    ai: { type: Object, default: null },
    generalGlobal: { type: Object, default: null },
    email: Object,
    emailGlobal: { type: Object, default: null },
    mailDefaults: Object,
    canWriteGeneral: Boolean,
    canWriteEmail: Boolean,
    cron: Object,
    // Socket tab (super admin)
    socket: Object,
    // Notifications tab (super admin, push)
    push: Object,
    userEmail: String,
});

const page = usePage();

// Tabs come from the menu items, so their label / icon / order / access are managed in Menu Manager.
const TABS = [
    { id: 'general', key: 'settings-general', href: '/settings/general', label: 'General Setting', icon: 'sliders' },
    { id: 'cron', key: 'settings-cron', href: '/settings/cron', label: 'Cron Jobs', icon: 'clock-history' },
    { id: 'socket', key: 'settings-socket', href: '/settings/socket', label: 'Socket', icon: 'broadcast' },
    { id: 'push', key: 'settings-push', href: '/settings/push', label: 'Notifications', icon: 'bell' },
    { id: 'ai', key: 'settings-ai', href: '/settings/ai', label: 'AI Assistant', icon: 'stars' },
];

const tabs = computed(() => {
    const items = {};
    for (const sec of page.props.nav?.sections ?? []) for (const it of sec.items) items[it.key] = it;
    return TABS.map((t) => ({ ...t, label: items[t.key]?.label || t.label, icon: items[t.key]?.icon || t.icon, visible: !!items[t.key] || t.id === props.tab }))
        .filter((t) => t.visible);
});
</script>

<template>

    <div class="settings-hero mb-3">
        <div class="settings-hero-icon"><i class="bi bi-gear"></i></div>
        <div>
            <h2 class="mb-1">Settings</h2>
            <p class="text-muted mb-0">Application branding, email delivery, cron jobs, notifications and the AI assistant.</p>
        </div>
    </div>

    <ul class="nav nav-tabs settings-tabs mb-4">
        <li v-for="t in tabs" :key="t.id" class="nav-item">
            <Link :href="t.href" :class="['nav-link', { active: tab === t.id }]"><i :class="['bi', 'bi-' + t.icon, 'me-1']"></i> {{ t.label }}</Link>
        </li>
    </ul>

    <!-- General: application settings on the left, email on the right. -->
    <div v-if="tab === 'general'" class="row g-4">
        <div class="col-xl-6"><GeneralTab :general="general" :general-global="generalGlobal" :can-write="canWriteGeneral" /></div>
        <div class="col-xl-6"><EmailTab :email="email" :email-global="emailGlobal" :mail-defaults="mailDefaults" :can-write="canWriteGeneral" :user-email="userEmail" /></div>
    </div>
    <CronTab v-else-if="tab === 'cron' && cron" :cron="cron" :can-write="canWrite" />
    <SocketTab v-else-if="tab === 'socket' && socket" :socket="socket" />
    <NotificationsTab v-else-if="tab === 'push' && push" :push="push" />
    <div v-else-if="tab === 'ai' && ai" class="row"><div class="col-xl-8"><AiAssistantCard :ai="ai" :can-write="ai.canWrite" :company-name="ai.company_name || ''" /></div></div>
</template>

<style>
.settings-hero { display: flex; align-items: center; gap: 14px; }
.settings-hero-icon { width: 46px; height: 46px; border-radius: 14px; background: rgba(37,99,235,.12); color: #2563eb; display: flex; align-items: center; justify-content: center; font-size: 1.4rem; flex-shrink: 0; }
.settings-tabs.nav-tabs { display: flex; flex-wrap: wrap; gap: 8px; padding: 0; border: 0 !important; background: none; }
.settings-tabs .nav-item { margin: 0; }
/* Every tab is the same size and shape; only the colours change when it is active. */
.settings-tabs .nav-link { display: inline-flex; align-items: center; gap: 9px; height: 46px; padding: 0 16px 0 7px; border: 1px solid rgba(128, 128, 128, .22) !important; border-radius: 12px; background: var(--card-bg, #fff) !important; font-size: .9rem; font-weight: 600; color: inherit; opacity: .8; transition: border-color .15s, opacity .15s; }
.settings-tabs .nav-link i { margin: 0 !important; width: 30px; height: 30px; display: inline-flex; align-items: center; justify-content: center; border-radius: 8px; background: rgba(128, 128, 128, .14); font-size: 1rem; transition: background .15s, color .15s; }
.settings-tabs .nav-link:hover:not(.active) { opacity: 1; background: rgba(var(--accent-rgb, 5, 150, 105), .06) !important; }
/* Main tab open = soft accent tint with a solid accent icon tile (the sub-tabs below are solid pills, so the two levels never look alike) */
.settings-tabs .nav-link.active { opacity: 1; border-color: transparent !important; background: rgba(var(--accent-rgb, 5, 150, 105), .14) !important; color: rgb(var(--accent-rgb, 5, 150, 105)) !important; box-shadow: none; }
.settings-tabs .nav-link.active i { background: rgb(var(--accent-rgb, 5, 150, 105)); color: #fff !important; }
.settings-tabs .nav-link { white-space: nowrap; }
/* Phones: one swipeable row (no wrapping into 3 lines), the open tab larger and clearer, a fade on the right edge as the "more" cue */
@media (max-width: 767.98px) {
    .settings-tabs.nav-tabs { flex-wrap: nowrap; overflow-x: auto; overflow-y: hidden; gap: 6px; margin: 0 -12px 14px !important; padding: 4px 12px 8px; scroll-snap-type: x proximity; scrollbar-width: none; -webkit-overflow-scrolling: touch; -webkit-mask-image: linear-gradient(90deg, #000 calc(100% - 28px), transparent); mask-image: linear-gradient(90deg, #000 calc(100% - 28px), transparent); }
    .settings-tabs.nav-tabs::-webkit-scrollbar { display: none; }
    .settings-tabs .nav-item { flex: none; scroll-snap-align: center; }
    .settings-tabs .nav-link { height: 42px; padding: 0 13px 0 6px; font-size: .86rem; gap: 7px; }
    .settings-tabs .nav-link i { width: 28px; height: 28px; }
}
/* Sizes follow the screen width (height, side padding and font all scale between a phone and a wide monitor) */
.settings-tabs .nav-link { height: clamp(40px, 3.2vw + 14px, 48px); padding-right: clamp(12px, 1.2vw + 4px, 18px); font-size: clamp(.82rem, .25vw + .76rem, .92rem); }
/* Sub-tabs (AI Assistant, Notifications): the same look as the main tabs above, only a little smaller */
/* Level two: a light underlined tab strip, clearly different from the solid main tabs */
.np-tabs.st-sub { display: inline-flex; flex-wrap: wrap; gap: 2px; max-width: 100%; padding: 3px; margin: 0 0 14px; border-radius: 999px; background: rgba(128, 128, 128, .14); list-style: none; border: 0; }
.np-tabs.st-sub .np-tab { height: clamp(28px, 1.4vw + 14px, 32px); padding: 0 clamp(10px, .8vw + 4px, 14px); gap: 6px; border: 0; border-radius: 999px; background: transparent; color: var(--text-muted, #64748b); font-size: clamp(.76rem, .2vw + .72rem, .83rem); font-weight: 600; opacity: 1; box-shadow: none; white-space: nowrap; }
.np-tabs.st-sub .np-tab > i { width: auto; height: auto; background: none; border-radius: 0; font-size: .9rem; }
.np-tabs.st-sub .np-tab:hover:not(.on) { color: var(--text-main, #0f172a); background: rgba(128, 128, 128, .16); }
/* Open sub-tab = solid pill in the theme's own accent colour (the same colour as the open main tab, so it follows the branding); the shape differs: pill in a grey track vs rounded box with an icon tile */
.np-tabs.st-sub .np-tab.on { background: rgb(var(--accent-rgb, 5, 150, 105)); color: #fff; font-weight: 700; box-shadow: 0 3px 9px rgba(var(--accent-rgb, 5, 150, 105), .35); }
.np-tabs.st-sub .np-tab.on > i { background: none; color: #fff; }
.np-tabs.st-sub .np-tab.on .np-badge { background: rgba(255, 255, 255, .28); color: #fff; }
@media (max-width: 767.98px) {
    /* Nothing is hidden off-screen: the tabs wrap onto a second row and share the width (a row of 5 would be cut off) */
    /* (public/assets/css/theme.css forces a scrolling row for every .np-tabs, hence the !important) */
    /* Separate white chips with a border (no grey-on-grey track), each as wide as its full label, wrapping onto rows */
    .np-tabs.st-sub { display: flex !important; flex-wrap: wrap !important; overflow: visible !important; width: 100%; max-width: 100%; border-radius: 0; background: none; padding: 0; margin-bottom: 10px; gap: 4px !important; }
    .np-tabs.st-sub > li { flex: 0 0 auto; max-width: 100%; }
    .np-tabs.st-sub .np-tab { width: auto; justify-content: center; height: 26px !important; font-size: .7rem !important; font-weight: 600; padding: 0 9px !important; gap: 4px !important; border-radius: 999px; background: var(--card-bg, #fff); color: var(--text-main, #334155); border: 1px solid rgba(128, 128, 128, .32); box-shadow: none; }
    .np-tabs.st-sub .np-tab.on { background: rgb(var(--accent-rgb, 5, 150, 105)); border-color: rgb(var(--accent-rgb, 5, 150, 105)); color: #fff; font-weight: 700; box-shadow: 0 2px 8px rgba(var(--accent-rgb, 5, 150, 105), .32); }
    .np-tabs.st-sub .np-tab > i { flex: none; font-size: .75rem !important; }
    .np-tabs.st-sub .np-badge { font-size: .58rem; padding: 0 5px; line-height: 1.5; }
}
/* Phones: main tabs = small, evenly sized chips in a 2-column grid (nothing hidden off-screen) */
@media (max-width: 767.98px) {
    .settings-tabs.nav-tabs { display: grid !important; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 6px !important; overflow: visible !important; margin: 0 0 12px !important; padding: 0 !important; -webkit-mask-image: none !important; mask-image: none !important; }
    .settings-tabs .nav-item { flex: none; min-width: 0; }
    .settings-tabs .nav-link { width: 100%; height: 34px !important; padding: 0 8px 0 5px !important; gap: 6px !important; font-size: .78rem !important; border-radius: 10px; overflow: hidden; text-overflow: ellipsis; }
    .settings-tabs .nav-link i { width: 24px !important; height: 24px !important; font-size: .85rem !important; border-radius: 7px; flex: 0 0 auto; }
}
.settings-narrow { max-width: 860px; }
.settings-narrow .card { border-radius: 14px; }
/* General / Email setting: shared card look */
.gs-seg { display: flex; gap: 4px; padding: 4px; border-radius: 12px; background: rgba(128, 128, 128, .12); margin-bottom: 8px; }
.gs-seg-sm { display: inline-flex; margin: 0; }
.gs-seg-opt { flex: 1 1 0; display: flex; align-items: center; justify-content: center; gap: 6px; flex-wrap: wrap; padding: 8px 12px; border: 0; border-radius: 9px; background: transparent; color: inherit; font-size: .88rem; font-weight: 600; opacity: .75; }
.gs-seg-opt:hover:not(:disabled):not(.active) { opacity: 1; background: rgba(var(--accent-rgb, 5, 150, 105), .14); color: var(--text-main, #0f172a); }
.gs-seg-opt.active { opacity: 1; background: rgb(var(--accent-rgb, 5, 150, 105)); color: #fff; box-shadow: 0 1px 4px rgba(15, 23, 42, .2); }
/* Compact variant (Version): one line, fixed height, readable text in every state */
.gs-seg-sm { padding: 3px; border-radius: 10px; }
.gs-seg-sm .gs-seg-opt { flex: 0 0 auto; flex-wrap: nowrap; white-space: nowrap; height: 34px; padding: 0 16px; font-size: .85rem; opacity: 1; color: var(--text-main, #334155); }
.gs-seg-sm .gs-seg-opt:hover:not(:disabled):not(.active) { background: rgba(var(--accent-rgb, 5, 150, 105), .14); color: var(--text-main, #0f172a); }
.gs-seg-sm .gs-seg-opt.active { color: #fff; }
.gs-seg-opt:disabled { cursor: not-allowed; opacity: .6; }
/* Cards fold by clicking their header (General + Email) */
.gs-head { cursor: pointer; user-select: none; }
.gs-head h5 { margin-right: auto; }
.gs-head .gs-pill { margin-left: 0; }
.gs-head::after { font-family: bootstrap-icons; content: "\F286"; margin-left: 4px; opacity: .55; font-size: .95rem; }
/* Collapsed by default; the "open" class (toggled by clicking the header) expands a card. */
.gs-card:not(.open) .gs-head { margin-bottom: 0; }
.gs-card:not(.open) .gs-head::after { content: "\F282"; }
.gs-card:not(.open) > :not(.gs-head) { display: none !important; }
.gs-seg-sub { font-weight: 400; font-size: .74rem; opacity: .85; }
/* Phones: the This company / Global default switch is one slim row (it was a tall two-line block) */
@media (max-width: 767.98px) {
    .gs-seg:not(.gs-seg-sm) { gap: 3px; padding: 3px; border-radius: 10px; margin-bottom: 6px; }
    .gs-seg:not(.gs-seg-sm) .gs-seg-opt { flex-wrap: nowrap; min-width: 0; height: 36px; padding: 0 8px; gap: 5px; font-size: .8rem; white-space: nowrap; }
    .gs-seg:not(.gs-seg-sm) .gs-seg-opt > i { flex: none; }
    .gs-seg:not(.gs-seg-sm) .gs-seg-sub { min-width: 0; max-width: 42%; overflow: hidden; text-overflow: ellipsis; font-size: .66rem; }
}
@media (max-width: 400px) { .gs-seg:not(.gs-seg-sm) .gs-seg-sub { display: none; } }
.gs-note { font-size: .8rem; color: #64748b; margin: 0 2px 14px; }
.gs-card { background: var(--card-bg, #fff); border: 1px solid var(--card-border, rgba(128, 128, 128, .25)); border-radius: 14px; box-shadow: 0 1px 3px rgba(15, 23, 42, .06); padding: 18px; margin-bottom: 14px; }
.gs-head { display: flex; align-items: center; gap: 10px; margin-bottom: 14px; flex-wrap: wrap; }
.gs-head h5 { margin: 0; font-size: 1rem; font-weight: 700; }
.gs-head .gs-pill { margin-left: auto; }
.gs-icon { width: 32px; height: 32px; border-radius: 10px; display: inline-flex; align-items: center; justify-content: center; background: rgba(var(--accent-rgb, 5, 150, 105), .12); color: rgb(var(--accent-rgb, 5, 150, 105)); }
.gs-pill { display: inline-flex; align-items: center; padding: 2px 10px; border-radius: 999px; font-size: .72rem; font-weight: 600; white-space: nowrap; }
.gs-pill.ok { background: rgba(22, 163, 74, .12); color: #15803d; }
.gs-pill.muted { background: rgba(128, 128, 128, .15); color: #64748b; }
.gs-pill.info { background: #e0f2fe; color: #075985; }
.gs-row { display: flex; justify-content: space-between; align-items: center; gap: 16px; padding: 4px 0; }
.rl-info { display: flex; flex-direction: column; gap: 4px; padding: 10px 12px; margin-bottom: 10px; border-radius: 10px; background: rgba(13, 110, 253, .07); border: 1px solid rgba(13, 110, 253, .18); font-size: .82rem; }
.rl-info .bi { color: #0d6efd; margin-right: 6px; }
.rl-row { display: flex; align-items: center; gap: 12px; padding: 10px 0; border-top: 1px solid rgba(128, 128, 128, .18); }
.rl-ico { flex: 0 0 34px; height: 34px; border-radius: 10px; background: rgba(128, 128, 128, .12); display: flex; align-items: center; justify-content: center; }
.rl-text { flex: 1 1 auto; min-width: 0; }
.rl-input { flex: 0 0 190px; }
@media (max-width: 575.98px) { .rl-row { flex-wrap: wrap; } .rl-input { flex-basis: 100%; } }
.gs-row-border { border-top: 1px solid var(--card-border, rgba(128, 128, 128, .25)); margin-top: 12px; padding-top: 14px; }
.gs-logo { width: 72px; height: 72px; border: 1px solid var(--card-border, rgba(128, 128, 128, .3)); border-radius: 12px; display: flex; align-items: center; justify-content: center; padding: 6px; background: rgba(128, 128, 128, .06); flex-shrink: 0; }
.gs-logo img { max-width: 100%; max-height: 100%; }
.gs-status { display: flex; align-items: flex-start; gap: 10px; padding: 10px 14px; border-radius: 12px; font-size: .86rem; margin-bottom: 12px; border: 1px solid transparent; }
.gs-status > i { margin-top: 2px; }
.gs-status.ok { background: rgba(22, 163, 74, .1); border-color: rgba(22, 163, 74, .25); color: #166534; }
.gs-status.info { background: #e0f2fe; border-color: #bae6fd; color: #075985; }
.gs-status.warn { background: #fef3c7; border-color: #fde68a; color: #92400e; }
.gs-test { margin-top: 18px; padding-top: 16px; border-top: 1px solid var(--card-border, rgba(128, 128, 128, .25)); }
.gs-chips { display: flex; flex-wrap: wrap; gap: 6px; margin: 4px 0 10px; }
.gs-chip { border: 1px solid var(--card-border, rgba(128, 128, 128, .3)); border-radius: 999px; padding: 3px 12px; font-size: .78rem; background: transparent; color: inherit; }
.gs-chip:hover { background: rgba(var(--accent-rgb, 5, 150, 105), .1); border-color: rgba(var(--accent-rgb, 5, 150, 105), .5); }
.settings-savebar { display: flex; justify-content: flex-end; margin-top: 20px; margin-bottom: 24px; }
.settings-savebar .btn { padding-top: 8px; padding-bottom: 8px; font-weight: 600; }
/* Phones: the Save / Use global default buttons are small and sit side by side in a slim bar */
@media (max-width: 767.98px) {
    .settings-savebar.save-bar { flex-wrap: nowrap; justify-content: stretch; gap: 6px; margin-top: 12px; margin-bottom: 14px; padding: 6px 8px; border-radius: 12px; }
    .settings-savebar .btn { flex: 1 1 0 !important; min-width: 0; height: 34px; padding: 0 8px !important; font-size: .76rem !important; border-radius: 10px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; display: inline-flex; align-items: center; justify-content: center; gap: 5px; box-shadow: none; }
    .settings-savebar .btn > i { font-size: .85rem; flex: none; }
}
</style>
