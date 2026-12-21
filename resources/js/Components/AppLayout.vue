<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch, watchEffect } from 'vue';
import { useMenuTitle } from '@/composables/useMenuTitle.js';
import { installSpinOnBusy } from '@/composables/useSpinOnBusy.js';
import { router, usePage } from '@inertiajs/vue3';
import FlashMessage from './FlashMessage.vue';
import SmartLink from './SmartLink.vue';
import VoiceAgent from './VoiceAgent.vue';
import { clearAllAgentHistory } from '@/composables/useVoiceLearning.js';
import { confirmDialog, confirmWithOption } from '@/composables/useConfirm.js';
import { useTheme } from '@/composables/useTheme.js';
import { useRealtime } from '@/composables/useRealtime.js';
import { useAppearance, LAYOUTS, ACCENTS } from '@/composables/useAppearance.js';
import { groupOf, groupSection } from '@/navGroups.js';
import PushDevicesModal from './PushDevicesModal.vue';
import NotificationBell from './NotificationBell.vue';
import LoginAlertBanner from './LoginAlertBanner.vue';
import { setSoundLibrary } from '@/composables/alertSound.js';
import { push, loadPush, unsubscribeForLogout, markSignedOut, relinkIfGranted } from '@/composables/usePush.js';

const page = usePage();
// Uploaded alert sounds: keep the player's id -> URL map in step with the shared props.
watch(() => page.props.alertSounds?.library, (lib) => setSoundLibrary(lib), { immediate: true });

// Header error bell: refresh just the cron error count when any cron job of this company starts/finishes.
useRealtime(
    computed(() => page.props.realtime?.channel), '.CronStatusChanged',
    () => { if (page.props.cronErrors && !document.hidden) router.reload({ only: ['cronErrors'], preserveScroll: true, preserveState: true }); },
    { enabled: computed(() => !!page.props.realtime?.enabled && !!page.props.cronErrors), debounce: 1000 },
);
const { theme, toggle: toggleTheme } = useTheme();
const { layout, accent, setLayout, setAccent } = useAppearance();
const customizeOpen = ref(false);
const auth = computed(() => page.props.auth);
const nav = computed(() => page.props.nav ?? { sections: [], mode: 'demo', writable: [] });
const company = computed(() => page.props.company ?? { current: null, options: [] });

// Data Protection warning (system super admins): sensitive columns still stored as plain text. Dismiss = hidden for 24 hours,
// or until the numbers grow.
const dp = computed(() => page.props.dataProtection ?? null);
const DP_KEY = 'dp-banner-dismissed';
const dpDismissedAt = ref(0);
try {
    const saved = JSON.parse(localStorage.getItem(DP_KEY) ?? 'null');
    if (saved) dpDismissedAt.value = saved;
} catch { /* ignore */ }
const dpHidden = computed(() => {
    const s = dpDismissedAt.value;
    if (!s || !dp.value) return false;
    return Date.now() - s.at < 24 * 3600 * 1000 && dp.value.high <= s.high && dp.value.medium <= s.medium;
});
function dismissDp() {
    const v = { at: Date.now(), high: dp.value?.high ?? 0, medium: dp.value?.medium ?? 0 };
    dpDismissedAt.value = v;
    try { localStorage.setItem(DP_KEY, JSON.stringify(v)); } catch { /* ignore */ }
}
// The company's accent applies to everyone working in it; only super admins can change it.
watch(() => company.value.current?.accent, (v) => { if (v) setAccent(v); }, { immediate: true });
function pickAccent(key) {
    if (!auth.value?.canAccent || key === accent.value) return;
    const prev = accent.value;
    setAccent(key);
    router.post('/company/accent', { accent: key }, { preserveScroll: true, preserveState: true, onError: () => setAccent(prev) });
}
const switching = ref(false);
const companyOpen = ref(false);
function switchCompany(id) {
    companyOpen.value = false;
    if (switching.value || id === company.value.current?.id) {
        userMenuOpen.value = false;
        return;
    }
    switching.value = true;
    // preserveState: false remounts the page so every list/count reloads for the new company.
    router.post('/company/switch', { company_id: Number(id) }, {
        preserveScroll: false,
        preserveState: false,
        onFinish: () => {
            switching.value = false;
            userMenuOpen.value = false;
        },
    });
}
const brand = computed(() => page.props.app ?? { name: "SyncCare", logo: "/assets/img/synccare-icon-64.png", version: "v2.0" });

const read = (key, fallback) => {
    try {
        const v = localStorage.getItem(key);
        return v === null ? fallback : v;
    } catch {
        return fallback;
    }
};
const write = (key, value) => {
    try {
        localStorage.setItem(key, value);
    } catch {
        /* storage unavailable */
    }
};

const collapsed = ref(read('sidebar-collapsed', 'false') === 'true');
const mobileOpen = ref(false);
const userMenuOpen = ref(false);
const showTop = ref(false);
const scrollPct = ref(0); // 0..100: how far down the page the user is
const closedSections = ref(
    Object.fromEntries(nav.value.sections.map((s) => [s.name, read('sidebar-section-' + s.name, 'expanded') === 'collapsed'])),
);

// --- Menu search (Ctrl/Cmd+K command palette) ---
const menuQuery = ref('');
const searchInput = ref(null);
const sidebarEl = ref(null);
const navEl = ref(null);
const paletteOpen = ref(false);
const openSection = ref(null);
const activeIndex = ref(0);

// Every visible menu with its breadcrumb (Section › Group) and a lower-cased haystack for matching.
const searchIndex = computed(() =>
    nav.value.sections.flatMap((s) =>
        s.items.map((i) => {
            const group = groupOf(s.name, i.key);
            return { ...i, section: s.name, group, crumb: [s.name, group].filter(Boolean).join(' › '), hay: [i.label, i.description, s.name, group].join(' ').toLowerCase() };
        }),
    ),
);

// Recently opened menus (most recent first), kept per browser.
const recentKeys = ref([]);
try { recentKeys.value = JSON.parse(read('menu-recent', '[]')); } catch { recentKeys.value = []; }
const recentItems = computed(() => recentKeys.value.map((k) => searchIndex.value.find((i) => i.key === k)).filter(Boolean));
const searching = computed(() => menuQuery.value.trim() !== '');

// Suggested: other pages of the section the user is in (or the first pages), not already in Recent.
const suggestedItems = computed(() => {
    const here = searchIndex.value.find((i) => isActive(i.route));
    const seen = new Set(recentKeys.value);
    const pool = searchIndex.value.filter((i) => !seen.has(i.key) && i.key !== here?.key && i.key !== 'dashboard');
    const sameSection = here ? pool.filter((i) => i.section === here.section) : [];
    return (sameSection.length ? sameSection : pool).slice(0, 5);
});
const isRecentKey = (key) => recentKeys.value.includes(key);
function clearRecent() {
    recentKeys.value = [];
    write('menu-recent', '[]');
    activeIndex.value = 0;
}

// Small close delay so the dropdown survives the cursor drifting off it for a moment.
let closeTimer = null;
function leaveSection() {
    clearTimeout(closeTimer);
    closeTimer = setTimeout(() => { openSection.value = null; }, 150);
}

// Every typed word must match (label, description, section or group); label hits rank first.
const flatResults = computed(() => {
    const words = menuQuery.value.trim().toLowerCase().split(/\s+/).filter(Boolean);
    if (!words.length) return [...recentItems.value, ...suggestedItems.value];
    const rank = (i) => (words.every((w) => i.label.toLowerCase().includes(w)) ? 0 : 1);
    return searchIndex.value.filter((i) => words.every((w) => i.hay.includes(w))).sort((a, b) => rank(a) - rank(b));
});

// Split a label into [before, match, after] so the first typed word can be highlighted.
function parts(label) {
    const q = menuQuery.value.trim().toLowerCase().split(/\s+/)[0] ?? '';
    const at = q ? label.toLowerCase().indexOf(q) : -1;
    return at < 0 ? [label, '', ''] : [label.slice(0, at), label.slice(at, at + q.length), label.slice(at + q.length)];
}

function moveActive(step) {
    const n = flatResults.value.length;
    if (n) activeIndex.value = (activeIndex.value + step + n) % n;
}

async function openPalette() {
    userMenuOpen.value = false;
    openSection.value = null;
    menuQuery.value = '';
    activeIndex.value = 0;
    paletteOpen.value = true;
    await nextTick();
    searchInput.value?.focus();
}

function closePalette() {
    paletteOpen.value = false;
    menuQuery.value = '';
    activeIndex.value = 0;
}

function onSearchEnter() {
    const target = flatResults.value[activeIndex.value];
    if (target) {
        router.visit(target.route);
        closePalette();
    }
}

// Remember each menu the user lands on (last 5).
function rememberCurrent() {
    const hit = searchIndex.value.find((i) => isActive(i.route));
    if (!hit || recentKeys.value[0] === hit.key || hit.key === 'dashboard') return;
    recentKeys.value = [hit.key, ...recentKeys.value.filter((k) => k !== hit.key)].slice(0, 5);
    write('menu-recent', JSON.stringify(recentKeys.value));
}

// Mega menu (long sections): which group tab is showing on the right.
const megaTab = ref({});
function activeGroup(section) {
    const groups = groupSection(section);
    if (!groups) return null;
    const picked = megaTab.value[section.name];
    return groups.find((g) => g.name === picked) ?? groups.find((g) => g.items.some((i) => isActive(i.route))) ?? groups[0];
}
function pickTab(section, name) {
    megaTab.value = { ...megaTab.value, [section.name]: name };
}
function enterSection(section) {
    clearTimeout(closeTimer);
    openSection.value = section.name;
    // Start from the page the user is on (or the first group) each time the menu opens.
    megaTab.value = { ...megaTab.value, [section.name]: undefined };
}

// "/" or Ctrl/Cmd+K opens the palette (the "/" key is ignored while typing elsewhere).
function onGlobalKey(e) {
    const el = e.target;
    const typing = el && (el.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(el.tagName));
    if ((e.key === 'Escape' || e.key === 'Esc') && paletteOpen.value) {
        closePalette();
    } else if ((e.key === 'Escape' || e.key === 'Esc') && sheet.value) {
        sheet.value = null;
    } else if ((e.key === 'k' || e.key === 'K') && (e.ctrlKey || e.metaKey)) {
        e.preventDefault();
        openPalette();
    } else if (e.key === '/' && !typing && !e.ctrlKey && !e.metaKey && !e.altKey) {
        e.preventDefault();
        openPalette();
    }
}

// The sidebar must never be scrolled sideways (focus, trackpad swipe, overflowing rings).
const lockSideScroll = (e) => {
    if (e.target.scrollLeft !== 0) e.target.scrollLeft = 0;
};

watch(collapsed, (v) => write('sidebar-collapsed', String(v)));
watch(userMenuOpen, (v) => { if (!v) companyOpen.value = false; });
// Lock page scroll while the mobile drawer is open.
watch(mobileOpen, (v) => document.body.classList.toggle('sidebar-open', v));

function toggleSection(name) {
    closedSections.value[name] = !closedSections.value[name];
    write('sidebar-section-' + name, closedSections.value[name] ? 'collapsed' : 'expanded');
}

// A link is active when the current path equals it (or is nested below it).
function isActive(route) {
    const path = page.url.split('?')[0];
    const target = route.split('?')[0];
    const matches = (t) => (t === '/' ? path === '/' : path === t || path.startsWith(t + '/'));
    if (!matches(target)) return false;
    // Only the most specific menu item is active (e.g. /settings/email, not also /settings).
    for (const sec of nav.value.sections ?? []) {
        for (const it of sec.items) {
            const t = it.route.split('?')[0];
            if (t.length > target.length && matches(t)) return false;
        }
    }
    return true;
}

watch(() => page.url, rememberCurrent, { immediate: true });

const { title: menuTitle } = useMenuTitle();
const pageTitle = computed(() => menuTitle.value || 'Dashboard');
// Browser tab title follows the menu label too.
watchEffect(() => {
    const brand = page.props.app?.name;
    document.title = brand ? `${pageTitle.value} · ${brand}` : pageTitle.value;
});
const initial = computed(() => (auth.value?.name ?? '?').charAt(0).toUpperCase());

// Push notifications (Settings > Notifications): the menu item shows only when this user's role may use them.
const pushOpen = ref(false);
onMounted(() => { if (auth.value) loadPush().then(relinkIfGranted); });

// Ask first, so a stray click never signs the user out.
async function logout() {
    userMenuOpen.value = false;
    // Only offer "keep alerts" when this browser really is one of the user's push devices.
    const hasDevice = push.devices.some((d) => push.thisHash && d.hash === push.thisHash);
    const r = await confirmWithOption({
        title: 'Sign out?',
        message: 'You will need to sign in again to continue using the app.',
        confirmText: 'Sign out',
        cancelText: 'Stay signed in',
        tone: 'danger',
        icon: 'bi-box-arrow-right',
        ...(hasDevice ? { checkboxLabel: 'Keep alerts on this device after sign out', checkboxDefault: true, checkboxHint: 'You get a short "New alert" message without details; tapping it opens sign in. Untick on a shared computer.' } : {}),
    });
    if (r) {
        clearAllAgentHistory(); // the SyncCare Agent chat must not stay on a shared computer
        if (hasDevice && r.checked) await markSignedOut(); // keeps the subscription; alerts arrive without details
        else await unsubscribeForLogout(); // this device stops getting the signed-out user's alerts
        router.post('/logout');
    }
}

const onScroll = () => {
    showTop.value = window.scrollY > 300;
    const max = document.documentElement.scrollHeight - window.innerHeight;
    scrollPct.value = max > 0 ? Math.min(100, Math.round((window.scrollY / max) * 100)) : 0;
};
const toTop = () => window.scrollTo({ top: 0, behavior: 'smooth' });
let menuTimer = null;
const openMenu = () => {
    clearTimeout(menuTimer);
    userMenuOpen.value = true;
};
// Small delay so the pointer can travel from the button to the menu without it closing.
const closeMenuSoon = () => {
    clearTimeout(menuTimer);
    menuTimer = setTimeout(() => (userMenuOpen.value = false), 180);
};
const closeMenus = () => {
    userMenuOpen.value = false;
    openSection.value = null;
    customizeOpen.value = false;
};

// Rail (icon-only) mode is desktop-only; the mobile drawer is always full width.
const isDesktop = ref(true);
let mq = null;
const syncMq = () => (isDesktop.value = mq.matches);
const rail = computed(() => collapsed.value && isDesktop.value);

onMounted(() => {
    mq = window.matchMedia('(min-width: 992px)');
    syncMq();
    mq.addEventListener('change', syncMq);
    window.addEventListener('scroll', onScroll);
    document.addEventListener('click', closeMenus);
    document.addEventListener('keydown', onGlobalKey);
    sidebarEl.value?.addEventListener('scroll', lockSideScroll);
    navEl.value?.addEventListener('scroll', lockSideScroll);
    onScroll();
});
onBeforeUnmount(() => {
    mq?.removeEventListener('change', syncMq);
    document.body.classList.remove('sidebar-open');
    window.removeEventListener('scroll', onScroll);
    document.removeEventListener('click', closeMenus);
    document.removeEventListener('keydown', onGlobalKey);
    sidebarEl.value?.removeEventListener('scroll', lockSideScroll);
    navEl.value?.removeEventListener('scroll', lockSideScroll);
});

router.on('navigate', () => { mobileOpen.value = false; sheet.value = null; });

// ---- Phone bottom tab bar: first 3 sections + More + Profile, each opening a bottom sheet ----
const isPhone = ref(false);
let phoneMq = null;
const syncPhone = () => (isPhone.value = phoneMq.matches);
onMounted(() => {
    phoneMq = window.matchMedia('(max-width: 767.98px)');
    syncPhone();
    phoneMq.addEventListener('change', syncPhone);
});
onBeforeUnmount(() => phoneMq?.removeEventListener('change', syncPhone));

// ---- Phone tables become cards: every <td> gets its column's header text as data-label (CSS shows it) ----
let labelFrame = 0;
let labelObserver = null;
function labelTables() {
    cancelAnimationFrame(labelFrame);
    labelFrame = requestAnimationFrame(() => {
        document.querySelectorAll('.page-content table').forEach((t) => {
            const head = t.querySelector(':scope > thead > tr:last-child');
            if (!head) return;
            const labels = [...head.children].map((th) => th.textContent.replace(/\s+/g, ' ').trim());
            t.querySelectorAll(':scope > tbody > tr').forEach((tr) => {
                [...tr.children].forEach((cell, i) => {
                    if (cell.hasAttribute('colspan')) return;
                    const l = labels[i];
                    if (l) { if (cell.getAttribute('data-label') !== l) cell.setAttribute('data-label', l); }
                    else cell.removeAttribute('data-label');
                    // A labelled cell with nothing to show (blank or just a dash) is hidden in the phone card
                    const txt = cell.textContent.replace(/\s+/g, '').replace(/^[—–-]+$/, '');
                    const empty = !!l && !txt && !cell.querySelector('input, button, img, svg, select, textarea, .badge, [class*="pill"]');
                    if (empty) { if (!cell.hasAttribute('data-empty')) cell.setAttribute('data-empty', '1'); } else cell.removeAttribute('data-empty');
                });
            });
        });
    });
}
watch(isPhone, (v) => {
    labelObserver?.disconnect();
    labelObserver = null;
    if (!v) return;
    labelTables();
    labelObserver = new MutationObserver(labelTables);
    labelObserver.observe(document.body, { childList: true, subtree: true, characterData: true });
});
onBeforeUnmount(() => { labelObserver?.disconnect(); cancelAnimationFrame(labelFrame); });

const TAB_COUNT = 3;
const SECTION_ICONS = { Dashboard: 'speedometer2', Logs: 'journal-text', Setting: 'gear', Data: 'database', Admin: 'shield-lock', Analytics: 'graph-up' };
const sectionIcon = (s) => SECTION_ICONS[s.name] ?? s.items[0]?.icon ?? 'grid';
const TAB_PREF = ['Dashboard'];
const tabSections = computed(() => {
    const all = nav.value.sections;
    if (all.length <= TAB_COUNT + 1) return all;
    const picked = TAB_PREF.map((n) => all.find((x) => x.name === n)).filter(Boolean);
    for (const x of all) if (picked.length < TAB_COUNT && !picked.includes(x)) picked.push(x);
    return all.filter((x) => picked.includes(x));
});
const moreSections = computed(() => nav.value.sections.filter((x) => !tabSections.value.includes(x)));
const sheet = ref(null); // null | 'more' | 'profile' | section name
const sheetSection = computed(() => tabSections.value.find((s) => s.name === sheet.value) ?? null);
const sectionActive = (s) => s.items.some((i) => isActive(i.route));
const moreActive = computed(() => moreSections.value.some(sectionActive));
const sheetOpen = computed(() => isPhone.value && sheet.value !== null);
function tapSection(s) {
    if (s.items.length === 1) { sheet.value = null; router.visit(s.items[0].route); return; }
    sheet.value = sheet.value === s.name ? null : s.name;
}
const toggleSheet = (name) => (sheet.value = sheet.value === name ? null : name);
watch(sheetOpen, (v) => document.body.classList.toggle('sheet-open', v));
watch(isPhone, (v) => { if (!v) sheet.value = null; });
onBeforeUnmount(() => document.body.classList.remove('sheet-open'));
// Close the sheet when a page link inside it is tapped, on Escape, or when swiped down from the header.
function onSheetClick(e) { if (e.target.closest && e.target.closest('a[href]')) sheet.value = null; }
const onSheetKey = (e) => { if (e.key === 'Escape' && sheet.value !== null) sheet.value = null; };
document.addEventListener('keydown', onSheetKey);
onBeforeUnmount(() => document.removeEventListener('keydown', onSheetKey));
let swipeY = null;
const swipeStart = (e) => { swipeY = e.touches[0].clientY; };
const swipeMove = (e) => {
    if (swipeY === null) return;
    const dy = e.touches[0].clientY - swipeY;
    const el = e.currentTarget.parentElement;
    if (dy > 0 && el) el.style.transform = `translateY(${dy}px)`;
};
const swipeEnd = (e) => {
    const el = e.currentTarget.parentElement;
    const dy = e.changedTouches[0].clientY - (swipeY ?? 0);
    swipeY = null;
    if (el) el.style.transform = '';
    if (dy > 70) sheet.value = null;
};
// ---- Phones: swipe left/right on the page = next/previous footer tab (no wrap-around) ----
const swipeTabs = computed(() => [...tabSections.value, ...(moreSections.value.length ? ['more'] : []), 'profile']);
function swipeIndex() {
    const i = swipeTabs.value.findIndex((t) => (typeof t === 'string' ? (t === 'more' ? moreActive.value : false) : sectionActive(t)));
    return i;
}
function goSwipeTab(t) {
    if (typeof t === 'string') { sheet.value = t; return; }
    tapSection(t);
}
const SWIPE_SKIP = 'input, textarea, select, [contenteditable], .modal, .bn-sheet, .table-responsive, .table-keep, pre, canvas, svg, .sidebar, [data-no-swipe]';
let swipeX0 = null;
function canScrollX(el) {
    for (let n = el; n && n !== document.body; n = n.parentElement) {
        if (n.scrollWidth > n.clientWidth + 4 && /(auto|scroll)/.test(getComputedStyle(n).overflowX)) return true;
    }
    return false;
}
function pageSwipeStart(e) {
    swipeX0 = null;
    if (e.touches.length !== 1 || sheet.value !== null || mobileOpen.value || document.body.classList.contains('modal-open')) return;
    const t = e.touches[0];
    if (t.clientX < 24 || t.clientX > window.innerWidth - 24) return; // leave the OS edge back-swipe alone
    if (e.target.closest?.(SWIPE_SKIP) || canScrollX(e.target)) return;
    swipeX0 = { x: t.clientX, y: t.clientY, at: Date.now() };
}
function pageSwipeEnd(e) {
    const s = swipeX0;
    swipeX0 = null;
    if (!s || sheet.value !== null) return;
    const t = e.changedTouches[0];
    const dx = t.clientX - s.x;
    const dy = t.clientY - s.y;
    if (Math.abs(dx) < 70 || Math.abs(dx) < Math.abs(dy) * 2 || Date.now() - s.at > 600) return;
    const i = swipeIndex();
    if (i < 0) return;
    const next = swipeTabs.value[i + (dx < 0 ? 1 : -1)];
    if (next !== undefined) goSwipeTab(next);
}
watch(isPhone, (v) => {
    document.removeEventListener('touchstart', pageSwipeStart);
    document.removeEventListener('touchend', pageSwipeEnd);
    if (!v) return;
    document.addEventListener('touchstart', pageSwipeStart, { passive: true });
    document.addEventListener('touchend', pageSwipeEnd, { passive: true });
});
onBeforeUnmount(() => { document.removeEventListener('touchstart', pageSwipeStart); document.removeEventListener('touchend', pageSwipeEnd); });
// Reload / refresh / sync icons spin while their request runs (all pages, all screen sizes)
let stopSpin = null;
onMounted(() => { stopSpin = installSpinOnBusy(); });
onBeforeUnmount(() => stopSpin?.());

// Phones: a sideways-scrolling tab bar shows its active tab (it may sit off screen after a page change).
function revealActiveTabs() {
    if (!isPhone.value) return;
    requestAnimationFrame(() => document.querySelectorAll('.page-content .nav-tabs, .page-content .nav-pills, .page-content [class$="-tabs"]').forEach((bar) => {
        if (bar.scrollWidth <= bar.clientWidth + 4) return;
        const on = bar.querySelector('.active, .on');
        if (on) bar.scrollTo({ left: on.offsetLeft - (bar.clientWidth - on.offsetWidth) / 2, behavior: 'smooth' });
    }));
}
watch(() => page.url, () => setTimeout(revealActiveTabs, 150));
onMounted(() => setTimeout(revealActiveTabs, 300));
function sheetSearch() { sheet.value = null; openPalette(); }
function sheetDrawer() { sheet.value = null; mobileOpen.value = true; }
function sheetTheme() { toggleTheme(); }
function sheetPush() { sheet.value = null; pushOpen.value = true; }
function sheetLogout() { sheet.value = null; logout(); }
function sheetSwitch(id) { sheet.value = null; switchCompany(id); }

// ---- List tables fill exactly the space left on screen, so the page itself does not scroll ----
// Each list table sits in a .table-responsive. Its max-height is set to: viewport height, minus where it
// starts, minus everything that comes after it (pagination, footer, padding). Only the table scrolls.
// Height of everything that comes after `el` in the page flow (following siblings of it and of its parents, plus the parents' bottom
// padding). Measured from the elements, not from document.scrollHeight: that is never smaller than the window, so a short page
// counted its empty space as "below the table" and the table collapsed to its minimum height.
function spaceBelow(el) {
    const num = (v) => parseFloat(v) || 0;
    const cs0 = getComputedStyle(el);
    let sum = num(cs0.marginBottom);
    for (let node = el; node && node !== document.body; node = node.parentElement) {
        for (let sib = node.nextElementSibling; sib; sib = sib.nextElementSibling) {
            const s = getComputedStyle(sib);
            if (s.display === 'none' || ['fixed', 'absolute'].includes(s.position)) continue;
            sum += sib.getBoundingClientRect().height + num(s.marginTop) + num(s.marginBottom);
        }
        const p = node.parentElement;
        if (p && p !== document.body) {
            const ps = getComputedStyle(p);
            sum += num(ps.paddingBottom) + num(ps.borderBottomWidth) + num(ps.marginBottom);
        }
    }
    return sum;
}
let fitFrame = 0;
let fitObserver = null;
function fitTables() {
    cancelAnimationFrame(fitFrame);
    fitFrame = requestAnimationFrame(() => {
        const doc = document.documentElement;
        document.querySelectorAll('.table-responsive').forEach((el) => {
            if (isPhone.value) { el.style.maxHeight = 'none'; el.style.minHeight = ''; return; } // phones show cards, the page scrolls
            if (!el.querySelector(':scope > table[data-coltoggle]')) return;
            if (el.hasAttribute('data-nofit')) { el.style.maxHeight = 'none'; el.style.minHeight = ''; return; } // page opted out: show every row
            if (!el.offsetParent) { el.style.minHeight = ''; return; } // hidden (inactive tab): measure when it is shown
            const rect = el.getBoundingClientRect();
            const below = spaceBelow(el); // pagination, footer, padding under the table
            const room = window.innerHeight - rect.top - below - 4;
            const h = Math.max(260, Math.floor(room)) + 'px';
            el.style.maxHeight = h;
            // Same value as the minimum: the table box keeps its height when a filter leaves only a few rows, so the
            // pagination below does not jump up.
            el.style.minHeight = h;
        });
    });
}
onMounted(() => {
    fitTables();
    window.addEventListener('resize', fitTables);
    fitObserver = new ResizeObserver(fitTables);
    fitObserver.observe(document.body);
});
onBeforeUnmount(() => {
    window.removeEventListener('resize', fitTables);
    fitObserver?.disconnect();
    cancelAnimationFrame(fitFrame);
});
router.on('finish', () => nextTick(fitTables));
</script>

<template>
    <aside ref="sidebarEl" :class="['sidebar', { collapsed: rail, open: mobileOpen }]" id="sidebar">
        <div class="sidebar-brand">
            <div class="sidebar-brand-icon logo"><img :src="brand.logo" :alt="brand.name" /></div>
            <div class="sidebar-brand-text">
                <span class="sidebar-brand-name">{{ brand.name }}</span>
                <span class="sidebar-brand-sub">Integration Suite</span>
            </div>
            <button class="sidebar-collapse-btn d-none d-lg-block" aria-label="Toggle sidebar" title="Collapse sidebar" @click.stop="collapsed = true">
                <i class="bi bi-chevron-left"></i>
            </button>
            <button class="sidebar-close d-lg-none" aria-label="Close menu" @click="mobileOpen = false">
                <i class="bi bi-x-lg"></i>
            </button>
        </div>

        <div class="sidebar-mode">
            <span :class="['mode-chip', nav.mode === 'live' ? 'live' : 'demo']" :title="nav.mode === 'live' ? 'Live mode' : 'Demo mode'">
                <span class="dot"></span><span class="mode-text">{{ nav.mode === 'live' ? 'LIVE MODE' : 'DEMO MODE' }}</span>
            </span>
        </div>

        <nav ref="navEl" class="sidebar-nav">
            <div v-for="section in nav.sections" :key="section.name" :class="['sidebar-section', { collapsed: closedSections[section.name] }]">
                <div class="sidebar-section-header" @click="toggleSection(section.name)">
                    <span class="sidebar-section-label">{{ section.name }}</span>
                    <button class="sidebar-section-toggle" aria-label="Toggle section"><i class="bi bi-chevron-down"></i></button>
                </div>
                <div class="sidebar-section-content">
                    <SmartLink v-for="item in section.items" :key="item.key" :href="item.route" :class="['sidebar-link', { active: isActive(item.route) }]" :data-tooltip="item.label" :title="item.description || null">
                        <i :class="'bi bi-' + item.icon"></i>
                        <span>{{ item.label }}</span>
                    </SmartLink>
                </div>
            </div>
        </nav>

        <div v-if="auth" class="sidebar-user">
            <div class="sidebar-user-info">
                <div class="sidebar-avatar"><img v-if="auth.avatar" :src="auth.avatar" alt="" class="av-img" /><template v-else>{{ initial }}</template></div>
                <div class="sidebar-user-meta">
                    <div class="sidebar-user-name">{{ auth.name }}</div>
                    <div class="sidebar-user-role">{{ auth.roleLabel }}</div>
                </div>
            </div>
            <div class="sidebar-user-actions">
                <SmartLink href="/profile" class="sidebar-icon-btn" title="My Profile"><i class="bi bi-person-gear"></i></SmartLink>
                <button type="button" class="sidebar-icon-btn sidebar-logout-btn" title="Sign Out" @click="logout"><i class="bi bi-box-arrow-right"></i></button>
            </div>
        </div>
    </aside>

    <div :class="['sidebar-overlay', { show: mobileOpen }]" @click="mobileOpen = false"></div>

    <div :class="['main-wrapper', { 'sidebar-collapsed': collapsed }]">
        <header class="topbar">
            <div class="topbar-left">
                <button class="topbar-toggle d-lg-none" aria-label="Open menu" @click="mobileOpen = true"><i class="bi bi-list"></i></button>
                <button :class="['topbar-expand-btn', 'd-none', { show: collapsed }]" aria-label="Expand sidebar" title="Expand sidebar" @click="collapsed = false">
                    <i class="bi bi-chevron-right"></i>
                </button>
                <div class="topbar-breadcrumb topbar-title-wrap"><span class="topbar-title">{{ pageTitle }}</span></div>
                <SmartLink href="/" class="topbar-brand">
                    <span class="topbar-brand-icon logo"><img :src="brand.logo" :alt="brand.name" /></span>
                    <span class="topbar-brand-text d-none d-xl-flex"><span class="topbar-brand-name">{{ brand.name }}</span><span class="topbar-brand-sub">Integration Suite</span></span>
                </SmartLink>
                <!-- Which company and which mode you are working in: one clear badge. -->
                <div class="ctx-badge d-inline-flex">
                    <span v-if="company.current" class="ctx-company" :title="company.current.name"><i class="bi bi-building"></i><span class="ctx-company-name">{{ company.current.name }}</span></span>
                    <span v-if="company.current" class="ctx-sep d-none d-xxl-block"></span>
                    <span :class="['ctx-mode', nav.mode === 'live' ? 'live' : 'demo']" :title="nav.mode === 'live' ? 'Live mode: changes affect your real stores' : 'Demo mode: safe test data'"><span class="dot"></span>{{ nav.mode === 'live' ? 'Live' : 'Demo' }}</span>
                </div>
            </div>
            <nav class="topbar-nav d-none d-lg-flex" @click.stop>
                <div v-for="section in nav.sections" :key="section.name" :class="['topbar-nav-group', { open: openSection === section.name, current: section.items.some((i) => isActive(i.route)) }]" @mouseenter="enterSection(section)" @mouseleave="leaveSection" @keydown.esc="openSection = null">
                    <SmartLink v-if="section.items.length === 1" :href="section.items[0].route" class="topbar-nav-btn topbar-nav-direct" @click="openSection = null">
                        {{ section.items[0].label }}
                    </SmartLink>
                    <button v-else type="button" class="topbar-nav-btn" :aria-expanded="openSection === section.name" @click="enterSection(section)">
                        {{ section.name }} <i class="bi bi-chevron-down"></i>
                    </button>
                    <!-- Long section: every group and its pages at once, as compact shortcuts -->
                    <div v-if="section.items.length > 1 && groupSection(section)" v-show="openSection === section.name" class="topbar-nav-menu topbar-mega" :style="{ '--cols': groupSection(section).length }">
                        <div v-for="g in groupSection(section)" :key="g.name" class="topbar-mega-col">
                            <div class="topbar-mega-head" :title="g.hint">
                                <i :class="'bi bi-' + g.icon"></i>
                                <span class="topbar-mega-head-name">{{ g.name }}</span>
                                <small>{{ g.items.length }}</small>
                            </div>
                            <SmartLink v-for="item in g.items" :key="item.key" :href="item.route" :title="item.description || item.label" :class="['topbar-mega-link', { active: isActive(item.route) }]" @click="openSection = null">
                                <i :class="'bi bi-' + item.icon"></i>
                                <span class="topbar-mega-link-label">{{ item.label }}</span>
                                <i v-if="isActive(item.route)" class="bi bi-check-circle-fill topbar-nav-check" title="Current page"></i>
                            </SmartLink>
                        </div>
                    </div>
                    <div v-else-if="section.items.length > 1" v-show="openSection === section.name" class="topbar-nav-menu">
                        <div class="topbar-nav-menu-head">{{ section.name }}</div>
                        <SmartLink v-for="item in section.items" :key="item.key" :href="item.route" :class="['topbar-nav-item', { active: isActive(item.route) }]" @click="openSection = null">
                            <span class="topbar-nav-icon"><i :class="'bi bi-' + item.icon"></i></span>
                            <span class="topbar-nav-text">
                                <span class="topbar-nav-label">{{ item.label }}</span>
                                <span v-if="item.description" class="topbar-nav-desc">{{ item.description }}</span>
                            </span>
                        </SmartLink>
                    </div>
                </div>
            </nav>
            <!-- Header search = a trigger for the Ctrl/Cmd+K palette -->
            <div class="topbar-search" @click.stop>
                <div class="topbar-search-box">
                    <i class="bi bi-search"></i>
                    <input type="text" readonly class="topbar-search-input" placeholder="Search pages…" aria-label="Search menu (Ctrl+K)" @focus="openPalette" @click="openPalette" />
                    <span class="topbar-search-kbd" aria-hidden="true">Ctrl K</span>
                </div>
            </div>
            <Teleport to="body">
                <div v-if="paletteOpen" class="palette-backdrop" @mousedown.self="closePalette">
                    <div class="palette" role="dialog" aria-label="Search menu">
                        <div class="palette-input">
                            <i class="bi bi-search"></i>
                            <input
                                ref="searchInput"
                                v-model="menuQuery"
                                type="text"
                                placeholder="Search pages, e.g. stock, push, invoice…"
                                autocomplete="off"
                                spellcheck="false"
                                @input="activeIndex = 0"
                                @keydown.down.prevent="moveActive(1)"
                                @keydown.up.prevent="moveActive(-1)"
                                @keydown.enter.prevent="onSearchEnter"
                            />
                            <kbd>Esc</kbd>
                        </div>
                        <div class="palette-list">
                            <div v-if="searching && !flatResults.length" class="topbar-search-empty"><i class="bi bi-emoji-neutral me-1"></i>No matching menu</div>
                            <template v-for="(item, idx) in flatResults" :key="item.key">
                            <div v-if="!searching && idx === 0" class="topbar-search-label">
                                <span>{{ isRecentKey(item.key) ? 'Recent' : 'Suggested' }}</span>
                                <button v-if="isRecentKey(item.key)" type="button" class="palette-clear" @click.stop.prevent="clearRecent"><i class="bi bi-x-circle"></i> Clear</button>
                            </div>
                            <div v-else-if="!searching && !isRecentKey(item.key) && isRecentKey(flatResults[idx - 1].key)" class="topbar-search-label">Suggested</div>
                            <SmartLink
                                :href="item.route"
                                :class="['palette-item', { active: idx === activeIndex }]"
                                @mouseenter="activeIndex = idx"
                                @click="closePalette"
                            >
                                <span class="palette-icon"><i :class="'bi bi-' + item.icon"></i></span>
                                <span class="palette-text">
                                    <span class="palette-label">{{ parts(item.label)[0] }}<mark>{{ parts(item.label)[1] }}</mark>{{ parts(item.label)[2] }}</span>
                                    <small class="palette-crumb">{{ item.crumb }}</small>
                                </span>
                                <i v-if="idx === activeIndex" class="bi bi-arrow-return-left palette-enter"></i>
                            </SmartLink>
                            </template>
                        </div>
                        <div class="palette-foot"><span><kbd>↑</kbd><kbd>↓</kbd> move</span><span><kbd>Enter</kbd> open</span><span><kbd>Esc</kbd> close</span></div>
                    </div>
                </div>
            </Teleport>
            <div class="topbar-right">
                <div :class="['dropdown', 'topbar-customize', { show: customizeOpen }]" @click.stop>
                    <button type="button" class="theme-toggle" title="Customize layout &amp; theme" aria-label="Customize layout and theme" @click="customizeOpen = !customizeOpen">
                        <i class="bi bi-palette"></i>
                    </button>
                    <div :class="['dropdown-menu', 'topbar-dropdown', 'customize-panel', { show: customizeOpen }]">
                        <p class="customize-label">Layout</p>
                        <div class="customize-layouts">
                            <button v-for="l in LAYOUTS" :key="l.key" type="button" :class="['layout-card', { active: layout === l.key }]" @click="setLayout(l.key)">
                                <span class="layout-thumb" :data-k="l.key"></span>{{ l.label }}
                            </button>
                        </div>
                        <p v-if="auth?.canAccent" class="customize-label">Accent color <span class="text-muted text-lowercase fw-normal">· {{ company.current?.name }}</span></p>
                        <div v-if="auth?.canAccent" class="customize-swatches">
                            <button v-for="a in ACCENTS" :key="a.key" type="button" :title="a.label" :aria-label="a.label" :class="['accent-swatch', { active: accent === a.key }]" :style="{ background: a.color, color: a.color }" @click="pickAccent(a.key)"></button>
                        </div>
                        <p class="customize-label">Mode</p>
                        <div class="customize-mode">
                            <button type="button" :class="['layout-card', { active: theme === 'light' }]" @click="theme === 'dark' && toggleTheme()"><i class="bi bi-sun"></i> Light</button>
                            <button type="button" :class="['layout-card', { active: theme === 'dark' }]" @click="theme === 'light' && toggleTheme()"><i class="bi bi-moon-stars"></i> Dark</button>
                        </div>
                    </div>
                </div>
                <NotificationBell v-if="auth" :cron-errors="page.props.cronErrors" />
                <button type="button" class="theme-toggle topbar-dark-toggle" :title="theme === 'dark' ? 'Switch to light mode' : 'Switch to dark mode'" :aria-label="theme === 'dark' ? 'Switch to light mode' : 'Switch to dark mode'" @click="toggleTheme">
                    <i :class="theme === 'dark' ? 'bi bi-sun' : 'bi bi-moon-stars'"></i>
                </button>
                <div v-if="auth" :class="['dropdown', 'topbar-profile', { show: userMenuOpen }]" @mouseenter="openMenu" @mouseleave="closeMenuSoon">
                    <button class="topbar-user-btn" type="button" @click.stop="userMenuOpen = !userMenuOpen">
                        <div class="topbar-avatar"><img v-if="auth.avatar" :src="auth.avatar" alt="" class="av-img" /><template v-else>{{ initial }}</template></div>
                        <i class="bi bi-chevron-down topbar-chevron"></i>
                    </button>
                    <ul :class="['dropdown-menu', 'dropdown-menu-end', 'topbar-dropdown', 'profile-menu', { show: userMenuOpen }]" @click.stop>
                        <li class="profile-head">
                            <span class="profile-avatar"><img v-if="auth.avatar" :src="auth.avatar" alt="" class="av-img" /><template v-else>{{ initial }}</template></span>
                            <span class="profile-id">
                                <span class="profile-name">{{ auth.name }}</span>
                                <span class="profile-email">{{ auth.email }}</span>
                            </span>
                        </li>
                        <template v-if="company.canSwitch && company.options.length > 1">
                            <li class="profile-sep"></li>
                            <li class="company-switch-label">Switch company</li>
                            <li class="company-switch">
                                <button type="button" :class="['company-switch-btn', { open: companyOpen }]" :disabled="switching" @click="companyOpen = !companyOpen">
                                    <span class="company-switch-ico"><i class="bi bi-building"></i></span>
                                    <span class="company-switch-name" :title="company.current?.name">{{ company.current?.name }}</span>
                                    <i :class="['bi', 'company-switch-chev', companyOpen ? 'bi-chevron-up' : 'bi-chevron-down']"></i>
                                </button>
                                <ul v-if="companyOpen" class="company-switch-list">
                                    <li v-for="c in company.options" :key="c.id">
                                        <button type="button" :class="['company-switch-opt', { active: c.id === company.current?.id }]" @click="switchCompany(c.id)">
                                            <span class="company-switch-name" :title="c.name">{{ c.name }}</span>
                                            <i v-if="c.id === company.current?.id" class="bi bi-check2"></i>
                                        </button>
                                    </li>
                                </ul>
                            </li>
                        </template>
                        <li class="profile-sep"></li>
                        <li>
                            <SmartLink class="dropdown-item profile-item" href="/profile" @click="userMenuOpen = false"><i class="bi bi-person-gear"></i> My Profile</SmartLink>
                        </li>
                        <li v-if="push.allowed">
                            <button type="button" class="dropdown-item profile-item" @click="pushOpen = true; userMenuOpen = false"><i class="bi bi-bell"></i> Notifications</button>
                        </li>
                        <!-- Phones only: search and dark mode live here instead of the header -->
                        <li class="mobile-only">
                            <button type="button" class="dropdown-item profile-item" @click="openPalette"><i class="bi bi-search"></i> Search menu</button>
                        </li>
                        <li class="mobile-only">
                            <button type="button" class="dropdown-item profile-item" @click="toggleTheme(); userMenuOpen = false">
                                <i :class="theme === 'dark' ? 'bi bi-sun' : 'bi bi-moon-stars'"></i> {{ theme === 'dark' ? 'Light mode' : 'Dark mode' }}
                            </button>
                        </li>
                        <li>
                            <button type="button" class="dropdown-item profile-item danger" @click="logout"><i class="bi bi-box-arrow-right"></i> Sign out</button>
                        </li>
                    </ul>
                </div>
            </div>
        </header>

        <LoginAlertBanner v-if="auth" />
        <FlashMessage />
        <PushDevicesModal v-if="pushOpen" @close="pushOpen = false" />

        <!-- Only super admins reach the app while a company is down; remind them it is in maintenance. -->
        <div v-if="company.down" class="alert alert-warning rounded-0 border-0 border-bottom mb-0 d-flex flex-wrap align-items-center justify-content-between gap-2 py-2" role="alert">
            <span><i class="bi bi-cone-striped"></i> <strong>{{ company.current?.name }}</strong> is {{ company.down.system ? 'down with all companies' : 'down' }} for maintenance: {{ company.down.message }}
                <template v-if="company.down.until"><i class="bi bi-clock"></i> Auto up {{ new Date(company.down.until).toLocaleString(undefined, { weekday: 'short', day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' }) }}.</template>
                <template v-else>Manual up only.</template>
                Its users see the maintenance page and no sync or writes run.</span>
            <SmartLink v-if="auth?.canMaintenance" href="/companies" class="btn btn-sm btn-outline-dark">Manage</SmartLink>
        </div>

        <!-- Sensitive data stored as plain text: red when something high-risk is exposed, amber for medium only. -->
        <div v-if="dp && !dpHidden" :class="['alert', dp.high ? 'alert-danger' : 'alert-warning', 'rounded-0', 'border-0', 'border-bottom', 'mb-0', 'd-flex', 'flex-wrap', 'align-items-center', 'justify-content-between', 'gap-2', 'py-2']" role="alert">
            <span><i class="bi bi-shield-exclamation"></i>
                <strong>{{ dp.high ? dp.high + ' high-risk' : dp.medium + ' sensitive' }} column{{ (dp.high || dp.medium) === 1 ? '' : 's' }}</strong> hold<template v-if="(dp.high || dp.medium) === 1">s</template> personal data that is stored as plain text<template v-if="dp.high && dp.medium"> (and {{ dp.medium }} more of medium risk)</template>:
                {{ dp.items.join(', ') }}<template v-if="dp.high + dp.medium > dp.items.length"> …</template></span>
            <span class="d-flex gap-2">
                <SmartLink :href="dp.href" class="btn btn-sm btn-outline-dark">Review</SmartLink>
                <button type="button" class="btn btn-sm btn-outline-secondary" title="Hide this for 24 hours" @click="dismissDp">Dismiss</button>
            </span>
        </div>

        <main class="page-content">
            <slot />
        </main>

        <footer class="page-footer">
            <span>{{ brand.name }} &copy; {{ new Date().getFullYear() }} RetailCare Australia</span>
            <span class="footer-version">{{ brand.version }}</span>
        </footer>
    </div>

    <VoiceAgent v-if="nav.voice" />

    <!-- Phones: bottom tab bar (3 sections, More, Profile). Each opens a bottom sheet. -->
    <nav v-if="isPhone && auth" class="bottom-nav" aria-label="Main">
        <template v-for="s in tabSections" :key="s.name">
            <SmartLink v-if="s.items.length === 1" :href="s.items[0].route" :class="['bn-btn', { active: sectionActive(s) }]" @click="sheet = null">
                <i :class="'bi bi-' + sectionIcon(s)"></i><span>{{ s.items[0].label.length > 11 ? s.name : s.items[0].label }}</span>
            </SmartLink>
            <button v-else type="button" :class="['bn-btn', { active: sectionActive(s) || sheet === s.name }]" :aria-expanded="sheet === s.name" @click.stop="tapSection(s)">
                <i :class="'bi bi-' + sectionIcon(s)"></i><span>{{ s.name }}</span>
            </button>
        </template>
        <button v-if="moreSections.length" type="button" :class="['bn-btn', { active: moreActive || sheet === 'more' }]" :aria-expanded="sheet === 'more'" @click.stop="toggleSheet('more')">
            <i class="bi bi-three-dots"></i><span>More</span>
        </button>
        <button type="button" :class="['bn-btn', { active: sheet === 'profile' }]" :aria-expanded="sheet === 'profile'" @click.stop="toggleSheet('profile')">
            <span class="bn-avatar"><img v-if="auth.avatar" :src="auth.avatar" alt="" /><template v-else>{{ initial }}</template></span><span>Profile</span>
        </button>
    </nav>

    <Teleport to="body">
        <div v-if="sheetOpen" class="bn-backdrop" @click="sheet = null"></div>
        <div v-if="sheetOpen" class="bn-sheet" role="dialog" aria-modal="true" @click.stop="onSheetClick">
            <!-- Sticky header: drag/swipe down or tap the X to close -->
            <div class="bn-head" @touchstart.passive="swipeStart" @touchmove.passive="swipeMove" @touchend="swipeEnd">
                <div class="bn-grab"></div>
                <div class="bn-head-row">
                    <span class="bn-head-title">
                        <i :class="'bi bi-' + (sheetSection ? sectionIcon(sheetSection) : sheet === 'more' ? 'grid' : 'person-circle')"></i>
                        {{ sheetSection ? sheetSection.name : sheet === 'more' ? 'More' : 'Profile' }}
                    </span>
                    <button type="button" class="bn-close" aria-label="Close menu" @click="sheet = null"><i class="bi bi-x-lg"></i></button>
                </div>
            </div>

            <!-- A single section with many pages, grouped like the desktop mega menu -->
            <template v-if="sheetSection">
                <template v-if="groupSection(sheetSection)">
                    <div v-for="g in groupSection(sheetSection)" :key="g.name" class="bn-group">
                        <div class="bn-group-head"><i :class="'bi bi-' + g.icon"></i> {{ g.name }}</div>
                        <div class="bn-grid">
                            <SmartLink v-for="item in g.items" :key="item.key" :href="item.route" :class="['bn-link', { active: isActive(item.route) }]"><i :class="'bi bi-' + item.icon"></i><span>{{ item.label }}</span></SmartLink>
                        </div>
                    </div>
                </template>
                <div v-else class="bn-grid">
                    <SmartLink v-for="item in sheetSection.items" :key="item.key" :href="item.route" :class="['bn-link', { active: isActive(item.route) }]"><i :class="'bi bi-' + item.icon"></i><span>{{ item.label }}</span></SmartLink>
                </div>
            </template>

            <!-- More: the remaining sections + shortcuts -->
            <template v-else-if="sheet === 'more'">
                <div class="bn-shortcuts">
                    <button type="button" class="bn-chip" @click="sheetSearch"><i class="bi bi-search"></i> Search pages</button>
                    <button type="button" class="bn-chip" @click="sheetDrawer"><i class="bi bi-layout-sidebar"></i> Full menu</button>
                </div>
                <div v-for="s in moreSections" :key="s.name" class="bn-group">
                    <div class="bn-group-head"><i :class="'bi bi-' + sectionIcon(s)"></i> {{ s.name }}</div>
                    <div class="bn-grid">
                        <SmartLink v-for="item in s.items" :key="item.key" :href="item.route" :class="['bn-link', { active: isActive(item.route) }]"><i :class="'bi bi-' + item.icon"></i><span>{{ item.label }}</span></SmartLink>
                    </div>
                </div>
            </template>

            <!-- Profile: account, security, appearance, company, sign out -->
            <template v-else-if="sheet === 'profile'">
                <div class="bn-user">
                    <span class="bn-avatar lg"><img v-if="auth.avatar" :src="auth.avatar" alt="" /><template v-else>{{ initial }}</template></span>
                    <span class="bn-user-id"><b>{{ auth.name }}</b><small>{{ auth.email }}</small><small v-if="auth.roleLabel" class="bn-role">{{ auth.roleLabel }}</small></span>
                    <button type="button" :class="['bn-switch', { on: theme === 'dark' }]" role="switch" :aria-checked="theme === 'dark'" :aria-label="theme === 'dark' ? 'Switch to light mode' : 'Switch to dark mode'" @click="sheetTheme"><i class="bi bi-sun"></i><i class="bi bi-moon-stars"></i><span class="bn-knob"></span></button>
                </div>
                <div class="bn-list">
                    <SmartLink href="/profile" class="bn-row"><i class="bi bi-person-gear"></i><span>My Profile</span><i class="bi bi-chevron-right"></i></SmartLink>
                    <SmartLink href="/profile#security" class="bn-row"><i class="bi bi-shield-check"></i><span>Security</span><i class="bi bi-chevron-right"></i></SmartLink>
                    <button v-if="push.allowed" type="button" class="bn-row" @click="sheetPush"><i class="bi bi-bell"></i><span>Notifications</span><i class="bi bi-chevron-right"></i></button>
                    <button type="button" class="bn-row" @click="sheetSearch"><i class="bi bi-search"></i><span>Search pages</span></button>
                </div>
                <template v-if="company.canSwitch && company.options.length > 1">
                    <div class="bn-group-head mt-3"><i class="bi bi-building"></i> Switch company</div>
                    <div class="bn-list">
                        <button v-for="c in company.options" :key="c.id" type="button" :class="['bn-row', { active: c.id === company.current?.id }]" :disabled="switching" @click="sheetSwitch(c.id)">
                            <i class="bi bi-building"></i><span>{{ c.name }}</span><i v-if="c.id === company.current?.id" class="bi bi-check2"></i>
                        </button>
                    </div>
                </template>
                <div class="bn-list mt-3"><button type="button" class="bn-row danger" @click="sheetLogout"><i class="bi bi-box-arrow-right"></i><span>Sign out</span></button></div>
                <div class="bn-about">{{ brand.name }} &copy; {{ new Date().getFullYear() }} RetailCare Australia<span>{{ brand.version }}</span></div>
            </template>
        </div>
    </Teleport>

    <button :class="['scroll-to-top', { show: showTop }]" type="button" aria-label="Back to top" title="Back to top" @click="toTop">
        <svg class="stt-ring" viewBox="0 0 44 44" aria-hidden="true">
            <circle class="stt-track" cx="22" cy="22" r="19" />
            <circle class="stt-bar" cx="22" cy="22" r="19" pathLength="100" :stroke-dasharray="scrollPct + ' 100'" />
        </svg>
        <i class="bi bi-chevron-up"></i>
    </button>
</template>
