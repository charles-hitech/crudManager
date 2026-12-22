<script setup>
// SyncCare Agent: footer voice / text assistant (English). Shown by AppLayout when a super admin has it switched
// on for the company (Companies > Edit, or Settings > General). It opens menus by name or description, learns the
// user's own phrasing, remembers the chat in this browser and reports on the project: overview, daily sync
// summary, analytics and a company-wise report.
import { computed, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { buildIndex, findMenu, normalize, parseAnalyticsPhrase, suggest } from '@/composables/useVoiceMenuNav.js';
import { hasVoiceFor, analyticsReport, companiesReport, conditionsReport, cronReport, dailyReport, detectIntent, guideReport, attacksReport, databaseReport, monitorReport, protectionReport, securityReport, isOpenVerb, menuReport, overviewReport, phraseParams, pickVoice, speechChunks, voicePrivacy } from '@/composables/useVoiceIntents.js';
import { createLearner } from '@/composables/useVoiceLearning.js';
import { isInertiaRoute } from '@/inertiaRoutes.js';

const page = usePage();
const sections = computed(() => page.props.nav?.sections ?? []);
const index = computed(() => buildIndex(sections.value));
const menuKeys = computed(() => index.value.map((m) => m.key));
const hasMenu = (key) => menuKeys.value.includes(key);
const analyticsMenu = computed(() => index.value.find((m) => m.key === 'analytics') ?? null);

// Language: the user's own choice (this browser, per user + company) beats the company default set in Settings > AI Assistant.
// Only offered while the AI assistant is on, because the built-in reports and menu names are English only.
const aiLangs = computed(() => page.props.nav?.aiLangs ?? {});
const userLang = ref('');
const langCode = computed(() => {
    if (!page.props.nav?.ai) return 'en';
    const pick = aiLangs.value[userLang.value] ? userLang.value : page.props.nav?.aiLang;

    return aiLangs.value[pick] ? pick : 'en';
});
const LANG_NAME = computed(() => aiLangs.value[langCode.value]?.name ?? 'English');
const langTag = computed(() => aiLangs.value[langCode.value]?.tag ?? 'en-US');
const nonEnglish = computed(() => langCode.value !== 'en');
const langOpen = ref(false);
const moreOpen = ref(false);
// A voice exists for this language tag; unknown (voice list not loaded yet) counts as yes, so nothing is wrongly crossed out.
const hasVoice = (tag) => !canSpeak ? false : !voices.value.length || hasVoiceFor(voices.value, tag);
/** Steps to add a voice, for the platform in use. */
function installGuide() {
    const ua = typeof navigator !== 'undefined' ? navigator.userAgent : '';
    if (/iPhone|iPad|iPod/i.test(ua)) return 'iPhone/iPad: Settings > Accessibility > Spoken Content > Voices, pick the language and download a voice.';
    if (/Android/i.test(ua)) return 'Android: Settings > System > Languages > Text-to-speech output > Google engine > Install voice data, then pick the language.';
    if (/Mac/i.test(ua)) return 'Mac: System Settings > Accessibility > Spoken Content > System voice > Manage Voices.';

    return 'Windows: Settings > Time & language > Speech > Manage voices > Add voices, pick the language, then restart the browser (Edge also has online "Natural" voices).';
}
const LANG_KEY = () => `synccare-agent-lang:${scope.value}`;
function setLang(code) {
    userLang.value = code;
    localSet(LANG_KEY(), code);
    langOpen.value = false;
    noVoiceNoted = false;
    stopSpeaking();
    if (nonEnglish.value && canSpeak && voices.value.length && !hasVoiceFor(voices.value, langTag.value)) noteNoVoice();
    else push({ who: 'agent', text: nonEnglish.value ? `Language: ${LANG_NAME.value}. I will answer in ${LANG_NAME.value}. Reports and menu names stay in English.` : 'Language: English.' });
}
let noVoiceNoted = false;
function noteNoVoice() {
    if (noVoiceNoted) return;
    noVoiceNoted = true;
    const have = Object.values(aiLangs.value).filter((l) => hasVoiceFor(voices.value, l.tag)).map((l) => l.name);
    push({ who: 'agent', text: `🔇 No ${LANG_NAME.value} voice on this device, so replies are shown as text.${have.length ? `\n🔊 Voices here: ${have.join(', ')}.` : ''}\n➕ To add one: ${installGuide()}` });
}
const SR = typeof window !== 'undefined' ? window.SpeechRecognition || window.webkitSpeechRecognition : null;
const canListen = !!SR;
const canSpeak = typeof window !== 'undefined' && 'speechSynthesis' in window;

// ---- what the agent remembers, per user + company, in this browser ----
const scope = computed(() => `${page.props.auth?.id ?? page.props.auth?.username ?? 'user'}:${page.props.company?.current?.id ?? 0}`);
const learner = shallowRef(createLearner(scope.value));
const learn = ref(learner.value.snapshot()); // { usage, alias } handed to the menu search
const refreshLearn = () => (learn.value = learner.value.snapshot());

const open = ref(false);
const messages = ref([]);
const input = ref('');
const typedText = ref(''); // input, debounced for the live search
const listening = ref(false);
const speaking = ref(false);
const muted = ref(localGet('synccare-agent-muted', '0') === '1'); // remembered per browser
const view = ref('chat'); // 'chat' or 'about' (How it works & safety)
const fabEl = ref(null);
const busy = ref(false);
const logEl = ref(null);
const inputEl = ref(null);
const nearBottom = ref(true);
const confirmOpen = ref(false);
const suggOpen = ref(false); // phones: the Ask / Recent chips are hidden until "Suggestions" is tapped
const gender = ref(localGet('synccare-agent-voice', 'female') === 'male' ? 'male' : 'female'); // female by default
const pending = ref({ title: '', items: [] }); // "Did you mean ..." choices after a miss (also pickable by saying "first one")
const lastMiss = ref(''); // the phrase that found no menu; the suggestion picked next is learned for it
let recognition = null;

function localGet(key, fallback) {
    try {
        return window.localStorage.getItem(key) ?? fallback;
    } catch {
        return fallback;
    }
}
function localSet(key, value) {
    try {
        window.localStorage.setItem(key, value);
    } catch { /* ignore */ }
}

// ---- chat history ----
const HELLO = () => {
    const hint = canListen ? 'Press the microphone or type.' : 'Voice input is not supported in this browser, so please type.';

    return { who: 'agent', at: Date.now(), text: `Hi, I'm SyncCare Agent. ${hint} Ask for a project overview, the daily summary, the analytics report or a company-wise report, or say a menu name (or what it does) to open it.` };
};

function persist() {
    learner.value.saveHistory(messages.value);
}

function onScroll() {
    const el = logEl.value;
    if (el) nearBottom.value = el.scrollHeight - el.scrollTop - el.clientHeight < 80;
}
async function scrollDown(force = false) {
    await nextTick();
    const el = logEl.value;
    if (!el) return;
    if (force || nearBottom.value) {
        el.scrollTop = el.scrollHeight;
        nearBottom.value = true;
    }
}
function push(message, force = false) {
    messages.value.push({ at: Date.now(), ...message });
    persist();
    scrollDown(force || message.who === 'you');
}
const say = (who, text) => push({ who, text });

const dayLabel = (ts) => {
    const d = new Date(ts);
    const days = Math.round((new Date().setHours(0, 0, 0, 0) - new Date(ts).setHours(0, 0, 0, 0)) / 86400000);

    return days === 0 ? 'Today' : days === 1 ? 'Yesterday' : d.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' });
};
const timeLabel = (ts) => new Date(ts).toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' });
// The log with a day divider wherever the day changes (last 100 messages only).
const feed = computed(() => {
    const out = [];
    let day = '';
    messages.value.slice(-100).forEach((m, i) => {
        const d = dayLabel(m.at ?? Date.now());
        if (d !== day) {
            day = d;
            out.push({ divider: d, key: 'd' + i });
        }
        out.push({ ...m, key: 'm' + i, src: m });
    });

    return out;
});

// ---- Voice: female by default; names are matched because browsers expose no gender ----
const voices = ref([]);
const loadVoices = () => { if (canSpeak) voices.value = window.speechSynthesis.getVoices(); };
// A phone: mobile user agent AND a touch screen (a plain narrow desktop window behaves like desktop).
const onPhone = typeof navigator !== 'undefined' && /Android|iPhone|iPad|iPod|Mobile/i.test(navigator.userAgent) && (navigator.maxTouchPoints || 0) > 0;
const voice = computed(() => pickVoice(voices.value, gender.value, { phone: onPhone, lang: langTag.value }));
// What happens to audio / replies depends on the browser and on the voice in use, so the text is built from both.
const brave = ref(false);
const privacy = computed(() => voicePrivacy({ userAgent: typeof navigator !== 'undefined' ? navigator.userAgent : '', brave: brave.value, canListen, canSpeak, voice: voice.value }));

// Phones are stricter than desktops: speech must be unlocked by a tap, a cancel() right before speak() drops the sound, the
// synth can be left paused, and a playing utterance can be garbage-collected. Each of those is handled below.
const liveUtterances = new Set(); // keep a reference until the utterance ends
const lastSpeechError = ref('');
const noVoices = ref(false);
let audioUnlocked = false;
let unlocking = false; // the silent unlock utterance is still queued: it must not count as 'busy'
let spokeOnce = false; // an utterance really started at least once (diagnosis)
let soundBlockedNoted = false;
let voicePoll = null;

/** The first tap speaks one silent utterance: that "unlocks" speech on iPhone and Android, where later replies come after a network wait. */
function unlockAudio() {
    if (!canSpeak || audioUnlocked) return;
    audioUnlocked = true;
    try {
        const synth = window.speechSynthesis;
        synth.resume();
        const u = new SpeechSynthesisUtterance('ok'); // a real word at near-zero volume: an empty one is ignored on Android
        u.volume = 0.01;
        u.lang = 'en-US'; // silent unlock only
        unlocking = true;
        u.onend = u.onerror = () => { unlocking = false; };
        synth.speak(u);
        setTimeout(() => { unlocking = false; }, 1500);
    } catch { /* ignore */ }
}

const RETRY_CODES = ['synthesis-failed', 'synthesis-unavailable', 'language-unavailable', 'voice-unavailable', 'network', 'audio-busy', 'audio-hardware'];
let soundFailedNoted = false;
let keepAlive = null;

function onSpeechError(code) {
    if (code === 'interrupted' || code === 'canceled') return; // caused by our own cancel()
    lastSpeechError.value = code || 'unknown';
    if (code === 'not-allowed' && !soundBlockedNoted) {
        soundBlockedNoted = true;
        push({ who: 'agent', text: 'Your phone blocked the sound. Tap the Sound button once (or About, then Test sound) and ask again.' });
    }
}
function noteSoundFailed() {
    if (soundFailedNoted) return;
    soundFailedNoted = true;
    push({ who: 'agent', text: 'Your phone could not play the sound. Raise the media volume, make sure it is not on silent, check Settings > Languages > Text-to-speech, then tap the speaker button (Test sound).' });
}
/** Chrome on Android stops a long utterance after about 15 s: a pause/resume every 10 s keeps it going. */
function startKeepAlive() {
    stopKeepAlive();
    keepAlive = setInterval(() => {
        const s = window.speechSynthesis;
        if (!s?.speaking) return stopKeepAlive();
        s.pause();
        s.resume();
    }, 10000);
}
function stopKeepAlive() {
    clearInterval(keepAlive);
    keepAlive = null;
}

/** level 0 = chosen voice, 1 = system default voice (language only), 2 = nothing set at all. */
function speak(text, tries = 0) {
    if (!canSpeak || muted.value || !text) return;
    if (nonEnglish.value && voices.value.length && !hasVoiceFor(voices.value, langTag.value)) return noteNoVoice(); // text only, said once
    // The microphone and the speaker cannot be used together on a phone: wait until the recognition is really closed.
    if (listening.value && tries < 20) {
        setTimeout(() => speak(text, tries + 1), 150);
        return;
    }
    if (tries > 0 && onPhone) {
        setTimeout(() => speakNow(text), 250); // give Android time to release the microphone's audio session
        return;
    }
    speakNow(text);
}
function speakNow(text) {
    const synth = window.speechSynthesis;
    const wasBusy = (synth.speaking || synth.pending) && !unlocking;
    if (wasBusy) synth.cancel();
    let started = false;
    const go = () => {
        try { synth.resume(); } catch { /* ignore */ }
        const chunks = speechChunks(text);
        const say1 = (i, level) => {
            const chunk = chunks[i];
            if (chunk === undefined) return;
            const u = new SpeechSynthesisUtterance(chunk);
            if (level < 2) u.lang = langTag.value;
            if (level < 1 && voice.value) u.voice = voice.value;
            u.rate = 0.92;
            u.volume = 1;
            u.pitch = gender.value === 'male' ? 0.95 : 1.05;
            liveUtterances.add(u);
            u.onstart = () => { started = true; spokeOnce = true; if (i === 0) { speaking.value = true; lastSpeechError.value = ''; startKeepAlive(); } };
            u.onend = () => {
                liveUtterances.delete(u);
                if (i === chunks.length - 1) { speaking.value = false; stopKeepAlive(); }
            };
            u.onerror = (e) => {
                liveUtterances.delete(u);
                const code = e?.error;
                if (RETRY_CODES.includes(code) && level < 2) {
                    synth.cancel();
                    setTimeout(() => say1(i, level + 1), 120); // same chunk, simpler settings
                    return;
                }
                speaking.value = false;
                stopKeepAlive();
                onSpeechError(code);
                if (RETRY_CODES.includes(code)) noteSoundFailed();
            };
            synth.speak(u);
            if (i + 1 < chunks.length) {
                // the remaining chunks follow, each at the level that worked for this one
                u.addEventListener('start', () => {}, { once: true });
                const next = u.onend;
                u.onend = () => { next(); say1(i + 1, level); };
            }
        };
        say1(0, 0);
        // Watchdog: Chrome sometimes leaves the queue paused / stuck after a cancel or a long idle, so nothing ever starts.
        setTimeout(() => {
            if (started || muted.value) return;
            try { synth.cancel(); synth.resume(); } catch { /* ignore */ }
            setTimeout(() => { if (!started) say1(0, 2); }, 150);
        }, 1500);
    };
    if (wasBusy) setTimeout(go, 80); // Chrome on Android drops a speak() that comes straight after cancel()
    else go();
}
function stopSpeaking() {
    window.speechSynthesis?.cancel();
    stopKeepAlive();
    liveUtterances.clear();
    speaking.value = false;
}
/** About screen: speaks a test sentence from a tap, which also unlocks the sound. */
function testSound() {
    unlockAudio();
    if (muted.value) {
        muted.value = false;
        localSet('synccare-agent-muted', '0');
    }
    lastSpeechError.value = '';
    spokeOnce = false;
    // Nothing is spoken when the chosen language has no voice: the status message already says why, so no false "engine stuck".
    if (nonEnglish.value && voices.value.length && !hasVoiceFor(voices.value, langTag.value)) return;
    speak('Sound check. If you can hear this, voice replies work.');
    setTimeout(() => push({ who: 'agent', text: soundDiagnosis() }, true), 2600);
}
/** Plain-language reason for "no sound", built from facts the browser gives. */
function soundDiagnosis() {
    if (!canSpeak) return 'No sound: this browser has no speech engine (speechSynthesis). Use Chrome, Edge or Safari.';
    const s = window.speechSynthesis;
    const facts = `Voices: ${voices.value.length}; chosen: ${voice.value ? voice.value.name + (voice.value.localService ? ' (device)' : ' (online)') : 'default'}; secure page: ${window.isSecureContext ? 'yes' : 'NO'}; engine: ${s.speaking ? 'speaking' : 'idle'}${s.paused ? ', PAUSED' : ''}${s.pending ? ', queued' : ''}; last error: ${lastSpeechError.value || 'none'}.`;
    if (!window.isSecureContext) return `No sound: the page is not https, so the browser blocks it. ${facts}`;
    if (!voices.value.length) return `No sound: no speech voice is installed on this device (Android: Settings > Languages > Text-to-speech; Windows: Settings > Time & language > Speech). ${facts}`;
    if (lastSpeechError.value === 'not-allowed') return `No sound: the browser blocked it. Tap anywhere on the page once, then press Test again. ${facts}`;
    if (!spokeOnce) return `No sound: the speech engine did not start (stuck or blocked). Reload the page and press Test again. ${facts}`;
    return `The speech engine started, so the sound is sent to your device. If you hear nothing: raise the MEDIA volume, turn off silent mode, unmute this tab/site and check the output device. ${facts}`;
}
const soundStatus = computed(() => {
    if (!canSpeak) return 'This browser cannot speak replies.';
    const v = voices.value.length;
    const have = Object.values(aiLangs.value).filter((l) => hasVoiceFor(voices.value, l.tag)).map((l) => l.name);
    const which = voice.value ? `using "${voice.value.name}" (${voice.value.localService ? 'on this device' : 'online voice'})` : v ? `none is ${LANG_NAME.value}, so ${nonEnglish.value ? 'replies are shown as text' : 'the default voice is used'}` : 'none found yet';
    const more = voice.value || !v ? '' : `${have.length ? `\n🔊 Voices here: ${have.join(', ')}.` : ''}\n➕ To add one: ${installGuide()}`;

    return `${plural(v, 'voice')} found, ${which}.${more}\nSpoken replies are ${muted.value ? 'muted' : 'on'}.${lastSpeechError.value ? ` Last sound error: ${lastSpeechError.value}.` : ''}`;
});
function setGender(g) {
    if (g === gender.value) return;
    gender.value = g;
    localSet('synccare-agent-voice', g);
    nextTick(() => speak("Hello, I'm SyncCare Agent."));
}

const reply = (text, card = null, extra = {}) => {
    push({ who: 'agent', text, ...(card ? { card } : {}), ...extra });
    // An AI service's answer is shown as text only: the agent's voice reads its own fixed replies, never AI-written text.
    if (!extra.ai) speak(text);
};
const plural = (n, word) => `${n} ${word}${n === 1 ? '' : 's'}`;

// ---- Data: one request at a time, short client cache ----
const cache = new Map();
let controller = null;
async function getJson(url, params = {}, ttl = 30000) {
    params = Object.fromEntries(Object.entries(params).filter(([, v]) => v !== undefined && v !== null && v !== ''));
    const key = url + '?' + new URLSearchParams(params).toString();
    const hit = cache.get(key);
    if (hit && Date.now() - hit.at < ttl) return hit.data;
    controller?.abort();
    controller = new AbortController();
    const { data } = await window.__http.get(url, { params, signal: controller.signal });
    cache.set(key, { at: Date.now(), data });

    return data;
}

// After an admin report the agent suggests the related ones (shown as the "Next" chips).
const QUICK_LABEL = { security: 'Security summary', monitor: 'System health', database: 'Database activity', attacks: 'Attacks & sign-ins', protection: 'Data protection' };
const FOLLOW_UP = { security: ['attacks', 'protection', 'database'], attacks: ['security', 'protection'], protection: ['security', 'attacks'], monitor: ['security', 'database'], database: ['security', 'attacks'] };
const QUICK_ICON = { overview: 'bi-speedometer2', security: 'bi-shield-check', monitor: 'bi-activity', database: 'bi-database', attacks: 'bi-shield-exclamation', protection: 'bi-lock', guide: 'bi-question-circle', daily: 'bi-calendar-check', analytics: 'bi-graph-up', companies: 'bi-building' };
const quickItem = (k) => ({ quick: k, key: 'q-' + k, label: QUICK_LABEL[k] ?? k });

const REPORTS = {
    overview: { url: '/voice/overview', build: overviewReport, needs: 'dashboard', failText: "I couldn't load the project overview." },
    daily: { url: '/voice/daily', build: dailyReport, needs: 'analytics', failText: "I couldn't load the daily summary." },
    companies: { url: '/voice/companies', build: companiesReport, needs: 'analytics', failText: "I couldn't load the company-wise report." },
    analytics: { url: '/voice/analytics', build: analyticsReport, needs: 'analytics', failText: "I couldn't load the analytics report." },
    cron: { url: '/voice/cron', build: cronReport, needs: 'workflow', failText: "I couldn't load the cron jobs." },
    attacks: { url: '/voice/attacks', build: attacksReport, needs: 'security', failText: "I couldn't load the attacks summary." },
    protection: { url: '/voice/protection', build: protectionReport, needs: 'security', failText: "I couldn't load the data protection summary." },
    database: { url: '/voice/database', build: databaseReport, needs: 'database-manage', failText: "I couldn't load the database activity." },
    security: { url: '/voice/security', build: securityReport, needs: 'security', failText: "I couldn't load the security summary." },
    monitor: { url: '/voice/monitor', build: monitorReport, needs: 'system-monitor', failText: "I couldn't load the system monitor summary." },
    guide: { url: '/voice/guide', build: guideReport, needs: 'settings', failText: "I couldn't load that explanation." },
    menu: { url: '/voice/menu', build: menuReport, needs: null, failText: "I couldn't load that menu's summary." }, // access is the menu itself, checked below and on the server
};

// Query params for a report, from a parsed phrase or a card's filter bar. Each report has its own default period.
const DEFAULT_RANGE = { daily: 'today', attacks: '7d', database: '24h', analytics: '24h', companies: '24h', menu: '24h' };
function paramsFor(kind, f) {
    const out = {};
    const range = f.range && f.range !== 'default' ? f.range : null;
    if (kind === 'overview') {
        if (range) out.range = range;
    } else if (kind === 'security' || kind === 'monitor') {
        // no filters
    } else if (kind === 'guide') {
        out.q = String(f.q ?? '').slice(0, 120);
    } else if (kind === 'cron') {
        if (f.state) out.state = f.state;
    } else if (kind === 'conditions') {
        if (f.kind) out.kind = f.kind;
        if (f.source) out.source = f.source;
    } else if (kind === 'menu') {
        out.key = f.key;
        out.range = range ?? DEFAULT_RANGE.menu;
    } else {
        out.range = range ?? DEFAULT_RANGE[kind];
        if (f.module && f.module !== 'all') out.module = f.module;
    }
    if (out.range === 'custom') Object.assign(out, { from: f.from, to: f.to });

    return out;
}
const analyticsRoute = (p) => `/analytics?${new URLSearchParams({ module: p.module ?? 'all', range: p.range ?? '24h', ...(p.range === 'custom' ? { from: p.from, to: p.to } : {}) })}`;

async function runReport(kind, params = {}, prefix = '') {
    const r = REPORTS[kind];
    const needs = kind === 'menu' ? params.key : r.needs;
    if (needs && !hasMenu(needs)) {
        reply(prefix.trim() || "You don't have access to that report.");
        return false;
    }
    busy.value = true;
    try {
        const data = await getJson(r.url, params);
        const { card, speech } = r.build(data, params.state);
        // A menu that is not about syncing (Settings, Users...) only gets "Opening X.", no card.
        if (!card) {
            reply(prefix.trim() || speech);
            return false;
        }
        reply(prefix + speech, card);
        const next = FOLLOW_UP[kind]?.filter((k) => hasMenu(REPORTS[k].needs)).map((k) => quickItem(k));
        if (next?.length) pending.value = { title: 'Next', items: next };
        if (kind === 'analytics' && analyticsMenu.value) {
            pending.value = { title: 'Open', items: [{ ...analyticsMenu.value, label: 'Analytics Report', route: analyticsRoute(params) }] };
        }

        return true; // a card is on screen
    } catch (e) {
        if (e?.code === 'ERR_CANCELED') return false;
        const status = e?.response?.status;
        if (kind === 'menu' && prefix) {
            reply(prefix.trim()); // opening a menu must never end in an error message
            return false;
        }
        reply(prefix + (status === 403 ? "You don't have access to that report." : status === 404 ? 'The agent is switched off for this company.' : r.failText));

        return false;
    } finally {
        busy.value = false;
    }
}

// ---- Filter bar inside report cards: change the period / module and the same card updates in place ----
const MODULE_LESS = ['overview', 'menu', 'cron', 'conditions', 'guide', 'security', 'monitor', 'database', 'attacks', 'protection'];
const MODULE_OPTS = [{ k: 'all', l: 'All' }];
const RANGE_OPTS = [
    { k: 'today', l: 'Today' }, { k: 'yesterday', l: 'Yesterday' }, { k: '30m', l: 'Last 30 minutes' }, { k: '1h', l: 'Last hour' }, { k: '6h', l: 'Last 6 hours' },
    { k: '12h', l: 'Last 12 hours' }, { k: '24h', l: 'Last 24 hours' }, { k: '7d', l: 'Last 7 days' }, { k: '14d', l: 'Last 14 days' }, { k: '30d', l: 'Last 30 days' }, { k: 'custom', l: 'Custom dates…' },
];
const rangeOptions = (kind) => (kind === 'overview' ? [{ k: 'default', l: 'Default view' }, ...RANGE_OPTS] : RANGE_OPTS);
const pad2 = (n) => String(n).padStart(2, '0');
const dateStr = (d) => `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())}`;

async function refilter(src, changes) {
    const f = { ...src.card.filter, ...changes };
    if (f.range === 'custom' && (!f.from || !f.to || f.from > f.to)) {
        src.card.filter = { ...f, error: 'Choose a valid from and to date.' };
        return;
    }
    src.card.filter = { ...f, error: '' }; // show the choice right away
    busy.value = true;
    try {
        const r = REPORTS[f.kind];
        const data = await getJson(r.url, paramsFor(f.kind, f));
        const { card, speech } = r.build(data, f.state);
        src.card = card;
        src.text = speech;
        src.at = Date.now();
        persist();
        speak(speech);
    } catch (e) {
        if (e?.code !== 'ERR_CANCELED') {
            console.error('Agent filter reload failed', e);
            src.card.filter = { ...src.card.filter, error: e?.response?.status === 429 ? 'Too many requests. Wait a moment and try again.' : 'Could not load that period. Try again.' };
        }
    } finally {
        busy.value = false;
    }
}
function onRange(src, range) {
    if (range !== 'custom') return refilter(src, { range });
    const to = new Date();
    const from = new Date();
    from.setDate(to.getDate() - 6);

    return refilter(src, { range: 'custom', from: src.card.filter.from || dateStr(from), to: src.card.filter.to || dateStr(to) });
}

async function syncStatus() {
    if (!hasMenu('dashboard')) return reply("You don't have access to the sync status.");
    busy.value = true;
    try {
        const data = await getJson('/voice/status', {}, 15000);
        if (!data.total) return reply('There are no sync runs recorded today.');
        let text = `Today there were ${plural(data.total, 'sync run')}: ${data.success} succeeded and ${data.failed} failed`;
        if (data.pending) text += `, and ${data.pending} ${data.pending === 1 ? 'is' : 'are'} still pending`;
        text += '.';
        if (data.failed && data.errors?.length) {
            const top = data.errors[0];
            text += ` The most common issue is in ${String(top.entity).replace(/_/g, ' ')}, ${plural(top.count, 'time')}. Open Sync Records for the error text.`;
        } else if (!data.failed) {
            text += ' There are no sync issues today.';
        }
        reply(text);
    } catch (e) {
        if (e?.code !== 'ERR_CANCELED') reply("Sorry, I couldn't load today's sync status.");
    } finally {
        busy.value = false;
    }
}

// ---- Suggestions: quick actions, live menu search while typing, recent menus, "Did you mean" after a miss ----
const activeIdx = ref(-1);
let debounce = null;
watch(input, (v) => {
    activeIdx.value = -1;
    clearTimeout(debounce);
    debounce = setTimeout(() => (typedText.value = v), v ? 120 : 0);
});
const typed = computed(() => (typedText.value.trim() && input.value.trim() ? suggest(typedText.value, index.value, 6, learn.value) : []));
const quick = computed(() => {
    const list = [];
    if (hasMenu('dashboard')) list.push({ quick: 'overview', key: 'q-overview', label: 'Project overview' });
    if (hasMenu('security')) list.push({ quick: 'security', key: 'q-security', label: 'Security summary' });
    if (hasMenu('system-monitor')) list.push({ quick: 'monitor', key: 'q-monitor', label: 'System health' });
    if (hasMenu('database-manage')) list.push({ quick: 'database', key: 'q-database', label: 'Database activity' });
    if (hasMenu('security')) list.push({ quick: 'attacks', key: 'q-attacks', label: 'Attacks & sign-ins' });
    if (hasMenu('security')) list.push({ quick: 'protection', key: 'q-protection', label: 'Data protection' });
    if (hasMenu('settings')) list.push({ quick: 'guide', key: 'q-guide', label: 'How does security work?' });
    if (analyticsMenu.value) {
        list.push({ quick: 'daily', key: 'q-daily', label: 'Daily summary' });
        list.push({ quick: 'analytics', key: 'q-analytics', label: 'Analytics report' });
        list.push({ quick: 'companies', key: 'q-companies', label: 'Company report' });
    }

    return list;
});
// Menus the user opened through the agent, newest first; otherwise the first few menus.
const recentItems = computed(() =>
    Object.entries(learn.value.usage ?? {})
        .sort((a, b) => (b[1].last ?? 0) - (a[1].last ?? 0))
        .map(([k]) => index.value.find((m) => m.key === k))
        .filter(Boolean)
        .slice(0, 5));
const tryMenus = computed(() => {
    if (pending.value.items.length) return pending.value;
    if (recentItems.value.length) return { title: 'Recent', items: recentItems.value };

    return { title: 'Menus', items: index.value.slice(0, 4) };
});

function pickChip(item, { fromTyping = false } = {}) {
    unlockAudio();
    suggOpen.value = false;
    const phrase = fromTyping ? input.value : lastMiss.value;
    say('you', item.label);
    input.value = '';
    typedText.value = '';
    if (item.quick) {
        pending.value = { title: '', items: [] };
        return runReport(item.quick);
    }
    teach(phrase, item);
    openMenu(item);
}

/** Learn that `phrase` meant this menu, unless the phrase already was (nearly) its name. */
function teach(phrase, item) {
    lastMiss.value = '';
    if (!phrase || !item?.key) return;
    const p = normalize(phrase);
    if (p.length < 3 || p === item.norm || item.norm.startsWith(p)) return;
    const r = learner.value.learnAlias(phrase, item.key);
    refreshLearn();
    // Chosen twice: from now on this phrase opens the menu by itself, so say so and offer Undo.
    if (r?.count === 2) push({ who: 'agent', text: `Learned: “${phrase}” now opens ${item.label}.`, undo: r.phrase });
}

function undoAlias(src) {
    learner.value.forgetAlias(src.undo);
    refreshLearn();
    src.undo = null;
    push({ who: 'agent', text: 'Okay, I forgot that phrase.' });
}

function clearInput() {
    input.value = '';
    typedText.value = '';
    inputEl.value?.focus();
}

function onKey(e) {
    if (!typed.value.length) return;
    if (e.key === 'ArrowDown') {
        e.preventDefault();
        activeIdx.value = (activeIdx.value + 1) % typed.value.length;
    } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        activeIdx.value = (activeIdx.value - 1 + typed.value.length) % typed.value.length;
    } else if (e.key === 'Enter' && activeIdx.value >= 0) {
        e.preventDefault();
        pickChip(typed.value[activeIdx.value], { fromTyping: true });
    } else if (e.key === 'Escape') {
        e.stopPropagation(); // clears the text first; a second Esc closes the panel
        clearInput();
    }
}

function closePanel() {
    // Keep the page where it was: drop the keyboard, remember the scroll, and never let focus() scroll the document.
    const y = window.scrollY;
    document.activeElement?.blur?.();
    open.value = false;
    view.value = 'chat';
    nextTick(() => {
        if (window.matchMedia('(min-width: 768px)').matches) fabEl.value?.focus({ preventScroll: true });
        if (Math.abs(window.scrollY - y) > 1) window.scrollTo({ top: y, behavior: 'instant' });
    });
}

// Bold the part of a menu name that matches what was typed.
function marked(labelText) {
    const q = input.value.trim();
    const i = q ? labelText.toLowerCase().indexOf(q.toLowerCase()) : -1;
    if (i < 0) return [{ t: labelText, b: false }];

    return [{ t: labelText.slice(0, i), b: false }, { t: labelText.slice(i, i + q.length), b: true }, { t: labelText.slice(i + q.length), b: false }].filter((p) => p.t);
}

// ---- Opening menus ----
/** Resolves when the agent has finished speaking (or after maxMs). Used before a full page load, which would cut the voice off. */
function speechDone(maxMs = 14000) {
    return new Promise((resolve) => {
        const t0 = Date.now();
        const tick = () => {
            const synth = window.speechSynthesis;
            const talking = speaking.value || synth?.speaking || synth?.pending;
            if (!talking || Date.now() - t0 > maxMs) return resolve();
            setTimeout(tick, 150);
        };
        setTimeout(tick, 350); // give a freshly queued utterance time to start
    });
}

async function openMenu(item, { speakAnalytics = false, phrase = '', undoPhrase = '' } = {}) {
    pending.value = { title: '', items: [] };
    if (item.key) {
        learner.value.recordOpen(item.key);
        refreshLearn();
    }
    let route = item.route;
    let parsed = null;
    if (item.key === 'analytics' && phrase) {
        parsed = paramsFor('analytics', parseAnalyticsPhrase(phrase));
        route = analyticsRoute(parsed);
    }

    // The summary is fetched, shown and spoken; it resolves to true when a card was shown. A menu without a summary
    // (Settings, Users, ...) only gets "Opening X." and the agent closes itself so it does not cover the page.
    let said;
    if (item.key === 'analytics' && speakAnalytics) {
        said = runReport('analytics', parsed ?? paramsFor('analytics', {}), `Opening ${item.label}. `);
    } else if (item.key === 'dashboard') {
        said = runReport('overview', {}, `Opening ${item.label}. `); // the Dashboard counts
    } else if (item.key && !NO_SUMMARY.includes(item.key) && !item.route?.includes('?')) {
        // Opening a menu also reads that menu's sync summary (a menu without sync data just says "Opening X.").
        said = runReport('menu', paramsFor('menu', { key: item.key }), `Opening ${item.label}. `);
    } else {
        reply(`Opening ${item.label}.`, null, undoPhrase ? { undo: undoPhrase } : {});
        said = Promise.resolve(false);
    }
    const closeWhenQuiet = said.then((shown) => {
        if (!shown) closePanel(); // nothing to show on the next page: the agent switches itself off (the voice keeps going)

        return shown;
    });

    // Single-page menus keep the agent (and its voice) alive, so they can open at once.
    if (isInertiaRoute(route)) return router.visit(route);

    // Other menus are full page loads: they would cut the voice off, and the browser does not allow speech right after a
    // reload. So read everything first (Stop skips the wait), keep the panel open for the next page, then go.
    let shown = false;
    try {
        shown = await closeWhenQuiet;
        await speechDone();
    } catch {
        /* go anyway */
    }
    if (shown) {
        try {
            window.sessionStorage.setItem('synccare-agent-reopen', '1'); // only when there is a card to see again
        } catch { /* ignore */ }
    }
    window.location.href = route;
}

// Menus that have their own richer report (or nothing to summarise) are opened without the extra menu summary.
const NO_SUMMARY = ['analytics'];
const ASK_ABOUT = /\b(tell|about|summary|summari[sz]e|status|fail|failed|failure|failures|error|errors|issue|issues|problem|problems|how many|any|health|wrong)\b/;

const ISSUE_WORDS = /\b(sync|syncs|issue|issues|error|errors|fail|failed|failure|failures|problem|problems|status|today)\b/;
const ORDINALS = [[/^(yes|yeah|yep|ok|okay|sure|first|first one|one|1|the first)\b/, 0], [/^(second|second one|two|2|the second)\b/, 1], [/^(third|third one|three|3|the third)\b/, 2]];
const HELP = 'You can ask for a project overview, the daily summary, the analytics report or a company-wise report, ask which cron jobs are active or off, ask for a security, system monitor, database activity, data protection or attacks summary, ask how security, feature settings, or a process works, or say a menu name, or what it does, and I will open it.';

// ---- AI fallback: for a question nothing above could match, when a super admin switched the AI assistant on for this company.
// The server picks the company's service and key (the browser never sees them) and only sends data this user may already read.
const aiOn = computed(() => !!page.props.nav?.ai);
const aiTurns = []; // last turns, so a follow-up question makes sense
/** @returns {Promise<boolean>} true when something was said (an answer or the reason there is none) */
async function askAi(text) {
    if (!aiOn.value) return false;
    busy.value = true;
    try {
        const { data } = await window.__http.post('/voice/ask', { q: text, history: aiTurns.slice(-4), lang: langCode.value });
        if (data?.ok && data.text) {
            reply(data.text, null, { ai: true, aiLabel: data.label || '', aiSwitched: !!data.fell_back });
            aiTurns.push({ role: 'user', content: text }, { role: 'assistant', content: data.text });
            aiTurns.splice(0, Math.max(0, aiTurns.length - 4));

            return true;
        }
        if (data?.error) { reply(data.error); return true; }
    } catch { /* busy / offline: the normal "did you mean" reply follows */ } finally {
        busy.value = false;
    }

    return false;
}
// ---- Actions (order status lookup, cron on/off, ...). The server decides everything: a read is answered, a change returns a
// summary and waits for the user's Master PIN; anything not allowed comes back as a fixed message with an "Open <menu>" button.
const actionDlg = ref(null); // { token, summary, pin, error, busy }
const actionCard = (title, open, opens = null) => (open ? { title, open, ...(opens && opens.length > 1 ? { opens } : {}) } : null);
/** @returns {Promise<boolean>} true when the phrase was an action (and something was said) */
const actionChoices = ref(null); // { phrase, items: [{ key, label, group }] } when several jobs fit the words
async function tryAction(text, pick = null) {
    try {
        const { data } = await window.__http.post('/voice/action/propose', { phrase: text, ...(pick ? { pick } : {}) });
        if (data.kind === 'none') return false;
        if (data.kind === 'choose') {
            actionChoices.value = { phrase: text, items: data.choices };
            reply(data.text);

            return true;
        }
        actionChoices.value = null;
        if (data.kind === 'info') {
            reply(data.text);

            return true;
        }
        if (data.kind === 'confirm') {
            actionDlg.value = { token: data.token, summary: data.summary, pin: '', error: '', busy: false };
            reply(`${data.summary}. Enter your Master PIN below to confirm, or cancel.`);

            return true;
        }
        reply(data.text, actionCard(data.kind === 'read' ? 'Result' : 'Not done', data.open, data.opens));

        return true;
    } catch {
        return false; // busy / offline / throttled: the normal reply follows
    }
}
async function confirmAction() {
    const d = actionDlg.value;
    if (!d || d.busy) return;
    if (!/^\d{4}$/.test(d.pin)) { d.error = 'Enter your 4 digit Master PIN.'; return; }
    d.busy = true;
    d.error = '';
    try {
        const { data } = await window.__http.post('/voice/action/confirm', { token: d.token, master_password: d.pin });
        actionDlg.value = null;
        reply(data.text, actionCard('Done', data.open));
    } catch (e) {
        const r = e.response;
        if (r?.status === 410) {
            actionDlg.value = null;
            reply(r.data?.text || 'This request expired. Ask the agent again.');
        } else if (r?.data?.kind === 'relay') {
            actionDlg.value = null;
            reply(r.data.text, actionCard('Not done', r.data.open));
        } else {
            d.error = r?.data?.message || 'Could not confirm. Nothing was changed.';
            d.pin = '';
            d.busy = false;
        }
    }
}
function cancelAction() {
    if (!actionDlg.value) return;
    actionDlg.value = null;
    reply('Cancelled. Nothing was changed.');
}

const looksLikeQuestion = (t) => /\?\s*$/.test(t) || t.trim().split(/\s+/).length >= 3;

async function handle(raw) {
    const text = (raw ?? '').trim();
    if (!text) return;
    say('you', text);
    actionDlg.value = null; // a new message drops an unconfirmed action
    actionChoices.value = null;
    const q = normalize(text);

    // Another language, or text with no Latin letters (normalize() would empty it): the built-in English matching cannot read it, so the AI answers.
    if ((nonEnglish.value || !q) && aiOn.value && (await askAi(text))) return;
    if (!q) return reply(`I could not read that. Please ask in English, or ask your admin to switch the AI assistant on.`);

    // "yes" / "the first one" after a "Did you mean ..." question.
    if (pending.value.items.length) {
        const pick = ORDINALS.find(([re]) => re.test(q));
        const choice = pick ? pending.value.items[pick[1]] : null;
        if (choice?.quick) return pickChip(choice);
        if (choice) {
            teach(lastMiss.value, choice);
            return openMenu(choice);
        }
    }

    if (text.split(/\s+/).length >= 2 && (await tryAction(text))) return;

    const intent = detectIntent(text);
    if (intent === 'help') return reply(HELP);
    if (intent) {
        pending.value = { title: '', items: [] };
        if (intent === 'guide') return runReport('guide', paramsFor('guide', { q: text }));
        return runReport(intent, paramsFor(intent, ['cron', 'conditions'].includes(intent) ? phraseParams(intent, text) : parseAnalyticsPhrase(text)));
    }

    const { item, exact, suggestions } = findMenu(text, index.value, learn.value);
    if (item?.key === 'analytics') return openMenu(item, { speakAnalytics: !isOpenVerb(text), phrase: text });
    // "tell me about orders", "any failures in payments yesterday": the menu's sync summary, without opening the page.
    if (item && !item.learned && !NO_SUMMARY.includes(item.key) && !isOpenVerb(text) && !exact && ASK_ABOUT.test(q)) {
        const shown = item;
        if (item.key === 'dashboard') await runReport('overview', paramsFor('overview', parseAnalyticsPhrase(text)));
        else await runReport('menu', paramsFor('menu', { ...parseAnalyticsPhrase(text), key: item.key }));
        pending.value = { title: 'Open', items: [shown] };

        return;
    }
    // A menu name opens that page, even when the phrase also contains "sync" (e.g. "Sync History").
    const asksStatus = ISSUE_WORDS.test(q) && !item?.learned;
    if (item && (exact || !asksStatus || item.norm.split(' ').some((w) => ISSUE_WORDS.test(w)))) return openMenu(item, item.learned ? { undoPhrase: normalize(text) } : {});

    // "sync issue", "any errors": a status question, unless a menu name matches strongly.
    if (ISSUE_WORDS.test(q) && !(suggestions[0]?.score >= 60)) return syncStatus();

    // No strong menu match and it reads like a question: let the company's AI answer it (falls back below when it cannot).
    if (aiOn.value && !(suggestions[0]?.score >= 60) && looksLikeQuestion(text) && (await askAi(text))) return;

    const options = suggestions.length ? suggestions : suggest(text, index.value, 3, learn.value);
    if (options.length) {
        lastMiss.value = text;
        pending.value = { title: 'Did you mean', items: options.slice(0, 3) };
        return reply(`I couldn't find that exactly. Did you mean ${options.slice(0, 3).map((s) => s.label).join(', or ')}? Say yes for the first one, or tap one.`);
    }
    if (aiOn.value && (await askAi(text))) return;
    reply("I couldn't find that. Try a project overview, the daily summary, or a menu name. Say help to hear what I can do.");
}

function submit() {
    unlockAudio();
    const text = input.value;
    input.value = '';
    typedText.value = '';
    handle(text);
}

function toggleMute() {
    unlockAudio();
    muted.value = !muted.value;
    localSet('synccare-agent-muted', muted.value ? '1' : '0');
    if (muted.value) stopSpeaking();
}

function toggleMic() {
    unlockAudio();
    if (!canListen) return;
    if (listening.value) return recognition?.stop();
    stopSpeaking();
    if (localGet('synccare-agent-mic-notice', '') !== '1') {
        localSet('synccare-agent-mic-notice', '1');
        push({ who: 'agent', text: `Voice in ${privacy.value.browser}: ${privacy.value.listen} ${privacy.value.typing} The Mute button turns the spoken replies off.` });
    }
    recognition = new SR();
    recognition.lang = langTag.value;
    recognition.interimResults = false;
    recognition.maxAlternatives = 1;
    recognition.onresult = (e) => {
        const heard = e.results[0][0].transcript;
        try { recognition.stop(); } catch { /* already stopped */ } // close the microphone before the reply is spoken
        handle(heard);
    };
    recognition.onerror = (e) => {
        if (e.error === 'not-allowed' || e.error === 'service-not-allowed') reply('Microphone access is blocked. Please allow it in your browser.');
        else if (e.error === 'no-speech') reply("I didn't hear anything. Tap the microphone and try again.");
        else if (e.error === 'audio-capture') reply('No microphone was found on this device.');
        else if (e.error === 'network') reply('Voice input needs an internet connection.');
        else if (e.error === 'language-not-supported') reply(`This browser cannot listen in ${LANG_NAME.value}. Please type your question instead.`);
    };
    recognition.onend = () => (listening.value = false);
    listening.value = true;
    recognition.start();
}

watch(open, (v) => document.body.classList.toggle('voice-open', v));

function toggleOpen() {
    unlockAudio();
    open.value = !open.value;
    if (open.value) {
        scrollDown(true);
        nextTick(() => inputEl.value?.focus());
    }
}

// ---- "How it works & safety" screen: everything here is the logged-in user's real state ----
const tz = computed(() => page.props.nav?.tz ?? '');
const about = computed(() => {
    const company = page.props.company ?? {};
    const many = (company.options?.length ?? 0) > 1;

    return {
        company: company.current?.name ?? 'Current company',
        mode: page.props.nav?.mode === 'live' ? 'live' : 'demo',
        tz: tz.value || 'server time',
        access: [
            { label: 'Project overview', ok: hasMenu('dashboard') },
            { label: 'Sync status', ok: hasMenu('dashboard') },
            { label: 'Daily summary', ok: hasMenu('analytics') },
            { label: 'Analytics report', ok: hasMenu('analytics') },
            { label: 'Cron jobs (active / off)', ok: hasMenu('workflow') },
            { label: 'Security summary (last scan, protections, alerts sent)', ok: hasMenu('security') },
            { label: 'Database activity (changes made from the screens)', ok: hasMenu('database-manage') },
            { label: 'Data protection (encrypted columns, plain-text risks)', ok: hasMenu('security') },
            { label: 'Attacks and sign-ins (lockouts, wrong PINs, file and server findings)', ok: hasMenu('security') },
            { label: 'System Monitor summary (server, disk, database, scheduler)', ok: hasMenu('system-monitor') },
            { label: 'How settings and processes work (security, features, push, pull, cron)', ok: hasMenu('settings') },
            { label: 'Company-wise report', ok: hasMenu('analytics'), note: hasMenu('analytics') ? (many ? `${company.options.length} companies you can use` : 'your company only') : '' },
        ],
    };
});
const FLOW = [
    { icon: 'bi-person', title: 'You ask', text: 'By typing, the microphone, or a quick button.' },
    { icon: 'bi-lightning-charge', title: 'Browser cache (30 s)', text: 'The same question within 30 seconds is answered without asking the server again.' },
    { icon: 'bi-lock', title: 'Server checks your permission', text: 'Each report needs the same menu access as its page (Dashboard or Analytics). 60 requests a minute at most.', lock: true },
    { icon: 'bi-hdd-stack', title: 'Server cache (45 s)', text: 'Repeated filters reuse the last result, so the database is not queried for every click.' },
    { icon: 'bi-database', title: 'Database (read only)', text: 'Sync logs and mappings for your company and the active mode. Nothing is written or changed.' },
    { icon: 'bi-card-text', title: 'Card + short spoken summary', text: 'Error texts are masked (emails, long numbers); only the entity is spoken.' },
];

// ---- history / learning housekeeping ----
function clearChat() {
    learner.value.clearHistory();
    messages.value = [HELLO()];
    persist();
    confirmOpen.value = false;
}
function forgetLearned() {
    learner.value.forgetLearned();
    refreshLearn();
    confirmOpen.value = false;
    reply("Done. I've forgotten the phrases and favourite menus I learned.");
}

/** Load this user + company's history and learned data; announce menus added since the last visit. */
function loadScope() {
    userLang.value = localGet(LANG_KEY(), '');
    learner.value = createLearner(scope.value);
    learner.value.prune(menuKeys.value);
    refreshLearn();
    const saved = learner.value.loadHistory();
    messages.value = saved.length ? saved : [HELLO()];

    const added = learner.value.syncKnown(menuKeys.value);
    if (added.length) {
        const items = added.map((k) => index.value.find((m) => m.key === k)).filter(Boolean);
        if (items.length) {
            messages.value.push({ who: 'agent', at: Date.now(), text: `New menu available: ${items.map((m) => (m.description ? `${m.label} (${m.description})` : m.label)).join('; ')}. Just say its name to open it.` });
        }
    }
    persist();
    nextTick(() => scrollDown(true));
}

watch(scope, loadScope);
// A menu added or removed while the page stays open (e.g. after a company switch) is learned too.
watch(menuKeys, (keys, old) => {
    if (JSON.stringify(keys) === JSON.stringify(old)) return;
    learner.value.prune(keys);
    const added = learner.value.syncKnown(keys);
    const items = added.map((k) => index.value.find((m) => m.key === k)).filter(Boolean);
    if (items.length) push({ who: 'agent', text: `New menu available: ${items.map((m) => m.label).join(', ')}.` });
});

onMounted(() => {
    navigator.brave?.isBrave?.().then((b) => (brave.value = !!b)).catch(() => {}); // Brave hides itself in the user agent
    loadVoices(); // voices load lazily in some browsers
    window.speechSynthesis?.addEventListener?.('voiceschanged', loadVoices);
    // Android Chrome often never fires voiceschanged: look again for a few seconds, then say so once if the phone has no voice.
    let polls = 0;
    voicePoll = setInterval(() => {
        loadVoices();
        if (voices.value.length || ++polls >= 6) {
            clearInterval(voicePoll);
            if (!voices.value.length && canSpeak) {
                noVoices.value = true;
                if (localGet('synccare-agent-novoice-note', '') !== '1') {
                    localSet('synccare-agent-novoice-note', '1');
                    push({ who: 'agent', text: 'No speech voice is installed on this device, so replies are text only. On Android: Settings, Languages, Text-to-speech.' });
                }
            }
        }
    }, 500);
    loadScope();
    // After a full page load caused by opening a menu, the agent is shown again with the summary it just read.
    try {
        if (window.sessionStorage.getItem('synccare-agent-reopen') === '1') {
            window.sessionStorage.removeItem('synccare-agent-reopen');
            open.value = true;
        }
    } catch { /* ignore */ }
});
onBeforeUnmount(() => {
    document.body.classList.remove('voice-open');
    recognition?.abort();
    controller?.abort();
    clearTimeout(debounce);
    window.speechSynthesis?.removeEventListener?.('voiceschanged', loadVoices);
    clearInterval(voicePoll);
});
</script>

<template>
    <div class="voice-agent">
        <div v-if="open" class="voice-panel card shadow" role="dialog" aria-label="SyncCare Agent" @keydown.esc="closePanel">
            <div class="voice-head">
                <span class="voice-title"><i class="bi bi-mic"></i>SyncCare Agent <small>{{ LANG_NAME }}</small></span>
                <span class="voice-tools">
                    <button v-if="speaking" type="button" class="voice-tool danger" title="Stop speaking" aria-label="Stop speaking" @click="stopSpeaking"><i class="bi bi-stop-circle"></i><span class="voice-tool-label">Stop</span></button>
                    <button v-if="aiOn" type="button" :class="['voice-tool', { on: langOpen }]" title="Language" aria-label="Language" :aria-expanded="langOpen" @click="langOpen = !langOpen; moreOpen = false"><i class="bi bi-globe2"></i><span class="voice-tool-label">{{ langCode.toUpperCase() }}</span></button>
                    <button type="button" class="voice-tool" :title="muted ? 'Unmute voice replies' : 'Mute voice replies'" @click="toggleMute">
                        <i :class="muted ? 'bi bi-volume-mute' : 'bi bi-volume-up'"></i><span class="voice-tool-label">{{ muted ? 'Muted' : 'Sound' }}</span>
                    </button>
                    <button type="button" :class="['voice-tool', { on: moreOpen }]" title="More" aria-label="More" :aria-expanded="moreOpen" @click="moreOpen = !moreOpen; langOpen = false"><i class="bi bi-three-dots"></i><span class="voice-tool-label">More</span></button>
                    <button type="button" class="voice-tool" title="Close (Esc)" aria-label="Close" @click="closePanel"><i class="bi bi-x-lg"></i><span class="voice-tool-label">Close</span></button>
                </span>
            </div>
            <div v-if="moreOpen" class="voice-confirm voice-more">
                <button v-if="canSpeak" type="button" class="voice-link" @click="moreOpen = false; testSound(); push({ who: 'agent', text: soundStatus })"><i class="bi bi-speaker"></i> Test sound</button>
                <button type="button" class="voice-link" @click="setGender(gender === 'female' ? 'male' : 'female')"><i :class="gender === 'female' ? 'bi bi-gender-female' : 'bi bi-gender-male'"></i> {{ gender === 'female' ? 'Female voice (switch to male)' : 'Male voice (switch to female)' }}</button>
                <button type="button" class="voice-link" @click="moreOpen = false; view = view === 'about' ? 'chat' : 'about'"><i class="bi bi-info-circle"></i> {{ view === 'about' ? 'Back to chat' : 'About and safety' }}</button>
                <button type="button" class="voice-link" @click="moreOpen = false; confirmOpen = !confirmOpen"><i class="bi bi-clock-history"></i> History and learning</button>
            </div>
            <div v-if="langOpen && aiOn" class="voice-sheet-back" @click.self="langOpen = false">
                <div class="voice-sheet" role="listbox" aria-label="Language">
                    <div class="voice-sheet-head"><strong><i class="bi bi-globe2 me-1"></i>Language</strong><button type="button" class="voice-sheet-x" aria-label="Close" @click="langOpen = false"><i class="bi bi-x-lg"></i></button></div>
                    <div class="voice-sheet-note">AI answers and voice use this language. Reports and menu names stay English.</div>
                    <button type="button" role="option" :aria-selected="userLang === ''" :class="['voice-opt', { on: userLang === '' }]" @click="setLang('')">
                        <span class="voice-opt-main">Company default<small>{{ aiLangs[page.props.nav?.aiLang]?.name ?? 'English' }}</small></span><i v-if="userLang === ''" class="bi bi-check-lg voice-opt-check"></i>
                    </button>
                    <button v-for="(l, code) in aiLangs" :key="code" type="button" role="option" :aria-selected="userLang === code" :class="['voice-opt', { on: userLang === code }]" @click="setLang(code)">
                        <span class="voice-opt-main">{{ l.name }}<small v-if="l.native !== l.name">{{ l.native }}</small></span>
                        <span :class="['voice-opt-badge', hasVoice(l.tag) ? 'ok' : 'text']"><i :class="hasVoice(l.tag) ? 'bi bi-volume-up' : 'bi bi-chat-text'"></i>{{ hasVoice(l.tag) ? 'Voice' : 'Text only' }}</span>
                        <i v-if="userLang === code" class="bi bi-check-lg voice-opt-check"></i>
                    </button>
                </div>
            </div>
            <div v-if="confirmOpen" class="voice-confirm">
                <span>Chat is kept in this browser for 3 days and wiped when you sign out.</span>
                <button type="button" class="voice-link" @click="clearChat"><i class="bi bi-trash"></i> Clear chat</button>
                <button type="button" class="voice-link" @click="forgetLearned"><i class="bi bi-eraser"></i> Forget learned</button>
                <button type="button" class="voice-link muted" @click="confirmOpen = false">Cancel</button>
            </div>

            <template v-if="view === 'chat'">
            <div class="voice-body">
                <div ref="logEl" class="voice-log" role="log" aria-live="polite" aria-label="Conversation" @scroll="onScroll">
                    <template v-for="m in feed" :key="m.key">
                        <div v-if="m.divider" class="voice-day"><span>{{ m.divider }}</span></div>
                        <div v-else :class="['voice-msg', m.who, { wide: m.card }]">
                            <div class="voice-bubble">
                                <span class="voice-text">{{ m.text }}</span>
                                <span v-if="m.ai" class="voice-ai" title="Written by the AI service your administrator chose. It can be wrong.">AI answer<template v-if="m.aiLabel"> · {{ m.aiLabel }}</template><template v-if="m.aiSwitched"> (another service, the first one is at its limit)</template></span>
                                <button v-if="m.undo" type="button" class="voice-link ms-1" @click="undoAlias(m.src)">Undo</button>
                                <div v-if="m.card" class="voice-report">
                                    <div class="voice-report-title">{{ m.card.title }}<span v-if="m.card.mode" :class="['voice-mode', m.card.mode]" :title="m.card.mode === 'live' ? 'Numbers from the live mode' : 'Numbers from the demo mode, not real data'">{{ m.card.mode === 'live' ? 'LIVE' : 'DEMO' }}</span></div>
                                    <div v-if="m.card.filter" class="voice-filter">
                                        <div v-if="MODULE_OPTS.length > 1 && !MODULE_LESS.includes(m.card.filter.kind)" class="voice-seg" role="group" aria-label="Module">
                                            <button v-for="o in MODULE_OPTS" :key="o.k" type="button" :class="{ active: m.card.filter.module === o.k }" @click="refilter(m.src, { module: o.k })">{{ o.l }}</button>
                                        </div>
                                        <select class="voice-select" :value="m.card.filter.range" aria-label="Period" @change="onRange(m.src, $event.target.value)">
                                            <option v-for="o in rangeOptions(m.card.filter.kind)" :key="o.k" :value="o.k">{{ o.l }}</option>
                                        </select>
                                        <div v-if="m.card.filter.range === 'custom'" class="voice-filter-custom">
                                            <input v-model="m.card.filter.from" type="date" class="voice-date" aria-label="From date" :max="m.card.filter.to || undefined" />
                                            <input v-model="m.card.filter.to" type="date" class="voice-date" aria-label="To date" :min="m.card.filter.from || undefined" />
                                            <button type="button" class="voice-apply" @click="refilter(m.src, {})">Apply</button>
                                        </div>
                                        <span v-if="m.card.filter.error" class="voice-filter-error">{{ m.card.filter.error }}</span>
                                    </div>
                                    <dl v-if="m.card.rows" class="voice-rows">
                                        <template v-for="(r, j) in m.card.rows" :key="j">
                                            <dt>{{ r.k }}</dt>
                                            <dd :class="r.tone">{{ r.v }}</dd>
                                        </template>
                                    </dl>
                                    <div v-if="m.card.table" class="voice-table-wrap">
                                        <table class="voice-table">
                                            <thead><tr><th v-for="(h, j) in m.card.table.head" :key="j" :class="{ num: j > 0 }">{{ h }}</th></tr></thead>
                                            <tbody>
                                                <tr v-for="(row, j) in m.card.table.rows.slice(0, 12)" :key="j" :class="row.tone">
                                                    <td v-for="(c, k) in row.cells" :key="k" :class="{ num: k > 0 }">{{ c }}</td>
                                                </tr>
                                            </tbody>
                                        </table>
                                        <div v-if="m.card.table.rows.length > 12" class="voice-report-note">+{{ m.card.table.rows.length - 12 }} more companies, see the Analytics Report.</div>
                                    </div>
                                    <ol v-if="m.card.steps" class="voice-steps"><li v-for="(s, j) in m.card.steps" :key="j">{{ s }}</li></ol>
                                    <template v-if="m.card.opens"><button v-for="(o, j) in m.card.opens" :key="j" type="button" class="voice-open-btn" style="margin-right:6px" @click="openMenu({ label: o.label, route: o.route })"><i class="bi bi-box-arrow-up-right"></i> Open {{ o.label }}</button></template>
                                    <button v-else-if="m.card.open" type="button" class="voice-open-btn" @click="openMenu({ label: m.card.open.label, route: m.card.open.route })"><i class="bi bi-box-arrow-up-right"></i> Open {{ m.card.open.label }}</button>
                                    <div v-if="m.card.note" class="voice-report-note">{{ m.card.note }}</div>
                                    <div v-if="m.card.filter && tz" class="voice-report-note">Times are in {{ tz }}.</div>
                                </div>
                                <span class="voice-time">{{ timeLabel(m.at) }}</span>
                            </div>
                        </div>
                    </template>
                    <div v-if="actionChoices" class="voice-msg agent">
                        <div class="voice-bubble voice-pin">
                            <div class="voice-pin-row">
                                <button v-for="c in actionChoices.items" :key="c.key" type="button" class="voice-open-btn" style="margin-top:0" @click="tryAction(actionChoices.phrase, c.key)">{{ c.label }}<small v-if="c.group"> · {{ c.group }}</small></button>
                                <button type="button" class="voice-open-btn" style="margin-top:0" @click="actionChoices = null; reply('Cancelled. Nothing was changed.')">Cancel</button>
                            </div>
                        </div>
                    </div>
                    <div v-if="actionDlg" class="voice-msg agent">
                        <div class="voice-bubble voice-pin">
                            <div class="voice-pin-row">
                                <input v-model="actionDlg.pin" type="password" inputmode="numeric" maxlength="4" autocomplete="off" class="voice-date" placeholder="Master PIN" aria-label="Master PIN" @keyup.enter="confirmAction" />
                                <button type="button" class="voice-apply" :disabled="actionDlg.busy" @click="confirmAction">Confirm</button>
                                <button type="button" class="voice-open-btn" style="margin-top:0" @click="cancelAction">Cancel</button>
                            </div>
                            <span v-if="actionDlg.error" class="voice-filter-error">{{ actionDlg.error }}</span>
                        </div>
                    </div>
                    <div v-if="busy" class="voice-msg agent"><span class="voice-bubble text-muted">Checking…</span></div>
                </div>
                <button v-if="!nearBottom" type="button" class="voice-latest" @click="scrollDown(true)"><i class="bi bi-arrow-down"></i> Latest</button>
            </div>

            <ul v-if="typed.length" class="voice-suggest" role="listbox" aria-label="Menu suggestions">
                <li v-for="(m, i) in typed" :key="m.key" role="option" :aria-selected="i === activeIdx">
                    <button type="button" :class="['voice-suggest-item', { active: i === activeIdx }]" @mousedown.prevent="pickChip(m, { fromTyping: true })" @mouseenter="activeIdx = i">
                        <i :class="'bi bi-' + (m.icon || 'list')"></i>
                        <span class="voice-suggest-text">
                            <span class="voice-suggest-name"><template v-for="(p, j) in marked(m.label)" :key="j"><b v-if="p.b">{{ p.t }}</b><template v-else>{{ p.t }}</template></template></span>
                            <span v-if="m.description" class="voice-suggest-desc">{{ m.description }}</span>
                        </span>
                        <small>{{ m.section }}</small>
                    </button>
                </li>
            </ul>
            <template v-else>
                <button v-if="quick.length || tryMenus.items.length" type="button" :class="['voice-sugg-toggle', { on: suggOpen }]" :aria-expanded="suggOpen" @click="suggOpen = !suggOpen"><i class="bi bi-lightbulb"></i> Suggestions <i class="bi bi-chevron-up voice-sugg-caret"></i></button>
                <div :class="['voice-sugg', { open: suggOpen }]">
                <div v-if="quick.length" class="voice-chips">
                    <span class="voice-chips-title">Ask</span>
                    <div class="voice-chip-list voice-chip-grid">
                        <button v-for="m in quick" :key="m.key" type="button" class="voice-chip voice-chip-quick" @click="pickChip(m)"><i :class="['bi', QUICK_ICON[m.quick] ?? 'bi-lightning']"></i>{{ m.label }}</button>
                    </div>
                </div>
                <div v-if="tryMenus.items.length" class="voice-chips">
                    <span class="voice-chips-title">{{ tryMenus.title }}</span>
                    <div class="voice-chip-list">
                        <button v-for="m in tryMenus.items" :key="m.key" type="button" class="voice-chip" :title="m.description || m.section" @click="pickChip(m)">{{ m.label }}</button>
                    </div>
                </div>
                </div>
            </template>
            <form class="voice-form" @submit.prevent="submit">
                <button type="button" :class="['btn', listening ? 'btn-danger' : 'btn-outline-primary']" :disabled="!canListen" :title="canListen ? 'Speak' : 'Voice input is not supported in this browser'" @click="toggleMic">
                    <i :class="listening ? 'bi bi-mic-fill' : 'bi bi-mic'"></i>
                </button>
                <div class="voice-input">
                    <input ref="inputEl" v-model="input" type="text" class="form-control" placeholder="Ask, or type a menu name…" autocomplete="off" aria-label="Type a menu name or question" @keydown="onKey" />
                    <button v-if="input" type="button" class="voice-clear" title="Clear" aria-label="Clear text" @click="clearInput"><i class="bi bi-x-circle-fill"></i></button>
                </div>
                <button type="submit" class="btn btn-primary" :disabled="!input.trim()"><i class="bi bi-send"></i></button>
            </form>
            </template>

            <!-- How it works & safety: what the agent can do, what this user may see, the data flow, where data is kept -->
            <div v-else class="voice-about">
                <button type="button" class="voice-link" @click="view = 'chat'"><i class="bi bi-arrow-left"></i> Back to chat</button>
                <h6 class="voice-about-h"><i class="bi bi-shield-check"></i> How it works &amp; safety</h6>

                <section>
                    <h6>What it can do</h6>
                    <p>It only <strong>reads</strong>: it opens menus and shows reports. It never creates, edits or deletes anything, by voice or by text.</p>
                    <p class="voice-about-small">When you open or ask about a menu (Orders, Payments, Products...), it also reads that menu's sync summary and failures, only for menus you have access to.</p>
                </section>

                <section>
                    <h6>Right now</h6>
                    <ul class="voice-about-env">
                        <li><span>Company</span><strong>{{ about.company }}</strong></li>
                        <li><span>Mode</span><strong :class="['voice-mode', about.mode]">{{ about.mode === 'live' ? 'LIVE' : 'DEMO' }}</strong></li>
                        <li><span>Times in</span><strong>{{ about.tz }}</strong></li>
                    </ul>
                    <p class="voice-about-small">Reports use the active mode only. Demo numbers are labelled DEMO and said aloud as demo data.</p>
                </section>

                <section>
                    <h6>What you can ask (your access)</h6>
                    <ul class="voice-about-access">
                        <li v-for="a in about.access" :key="a.label" :class="{ no: !a.ok }">
                            <i :class="a.ok ? 'bi bi-check-circle-fill' : 'bi bi-lock-fill'"></i>
                            <span>{{ a.label }}</span>
                            <small>{{ a.ok ? a.note : 'needs the menu access' }}</small>
                        </li>
                    </ul>
                </section>

                <section>
                    <h6>What happens when you ask</h6>
                    <ol class="voice-flow">
                        <li v-for="(f, i) in FLOW" :key="i" :class="{ lock: f.lock }">
                            <span class="voice-flow-dot"><i :class="'bi ' + f.icon"></i></span>
                            <div><strong>{{ f.title }}</strong><span>{{ f.text }}</span></div>
                        </li>
                    </ol>
                </section>

                <section>
                    <h6>Where your data is kept</h6>
                    <p>The chat and the phrases it learned stay <strong>only in this browser</strong>: chat for 3 days and wiped when you sign out, learned phrases until you press Forget. The agent stores nothing about your chat on the server. Reading several companies at once is noted in the activity log.</p>
                </section>

                <section>
                    <h6>Voice and privacy <span class="voice-browser">{{ privacy.browser }}</span></h6>
                    <ul class="voice-about-voice">
                        <li><i :class="canListen ? 'bi bi-mic' : 'bi bi-mic-mute'"></i><span><strong>Listening.</strong> {{ privacy.listen }}</span></li>
                        <li><i class="bi bi-volume-up"></i><span><strong>Speaking.</strong> {{ privacy.speak }}</span></li>
                        <li><i class="bi bi-speaker"></i><span><strong>This device.</strong> {{ soundStatus }}</span></li>
                        <li><i class="bi bi-keyboard"></i><span><strong>Typing.</strong> {{ privacy.typing }} Emails and long numbers in error texts are hidden.</span></li>
                    </ul>
                </section>

                <section>
                    <h6>Limits</h6>
                    <p>At most 60 requests a minute; repeated questions reuse the last answer for 30 to 45 seconds. A super admin can switch the agent off for a company in Companies, Edit.</p>
                </section>

                <div class="voice-about-actions">
                    <button type="button" class="btn btn-sm btn-outline-secondary" @click="clearChat(); view = 'chat'"><i class="bi bi-trash"></i> Clear chat</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" @click="forgetLearned(); view = 'chat'"><i class="bi bi-eraser"></i> Forget learned</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" @click="toggleMute"><i :class="muted ? 'bi bi-volume-mute' : 'bi bi-volume-up'"></i> {{ muted ? 'Unmute voice' : 'Mute voice' }}</button>
                    <button type="button" class="btn btn-sm btn-outline-primary" @click="testSound"><i class="bi bi-play-circle"></i> Test sound</button>
                </div>
            </div>
        </div>
        <button ref="fabEl" type="button" :class="['voice-fab', { listening, open }]" :title="listening ? 'Listening…' : open ? 'Close SyncCare Agent' : 'SyncCare Agent'" :aria-label="listening ? 'SyncCare Agent, listening' : 'SyncCare Agent'" @click="toggleOpen">
            <svg class="voice-mic" viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <rect x="9" y="2" width="6" height="12" rx="3" />
                <path d="M5 11a7 7 0 0 0 14 0" />
                <path d="M12 18v4" />
                <path d="M8.5 22h7" />
            </svg>
        </button>
    </div>
</template>

<style scoped>
/* Footer button, left of the version text. Uses the app theme variables, so it follows the accent colour and dark mode. */
.voice-ai { display: block; margin-top: 4px; font-size: .68rem; font-weight: 600; letter-spacing: .03em; text-transform: uppercase; opacity: .65; }
.voice-agent { position: fixed; right: 88px; bottom: 6px; z-index: 1060; }
:global(body.voice-open .scroll-to-top) { display: none; }
.voice-fab { display: inline-flex; align-items: center; justify-content: center; width: 44px; height: 44px; padding: 0; border: 0; border-radius: 50%; color: #fff; cursor: pointer; background: var(--accent); box-shadow: 0 2px 6px rgba(0, 0, 0, 0.28); transition: transform 0.15s, box-shadow 0.15s; }
.voice-fab:hover { transform: scale(1.06); box-shadow: 0 3px 10px rgba(0, 0, 0, 0.32); }
/* The icon is always white on the accent colour, in light and dark theme, whether the panel is open or not. */
.voice-fab, .voice-fab:hover, .voice-fab.open { color: #fff; }
.voice-mic { color: #fff; }
.voice-mic rect { fill: currentColor; }
.voice-fab.open { box-shadow: 0 0 0 3px rgba(var(--accent-rgb), 0.3), 0 2px 6px rgba(0, 0, 0, 0.28); }
.voice-fab.listening { animation: voice-pulse 1.2s infinite; background: #dc2626; color: #fff; }
@keyframes voice-pulse { 0% { box-shadow: 0 0 0 0 rgba(220, 38, 38, 0.55); } 100% { box-shadow: 0 0 0 12px rgba(220, 38, 38, 0); } }

/* Panel: header + input stay put, only the chat scrolls. Height follows the window so it is never clipped. */
.voice-panel { position: fixed; right: 12px; bottom: 64px; display: flex; flex-direction: column; width: min(440px, calc(100vw - 24px)); height: min(640px, calc(100vh - 100px)); min-height: 320px; overflow: hidden; background: var(--card-bg); color: var(--text-main); border: 1px solid var(--card-border); }
.voice-head { flex: none; display: flex; justify-content: space-between; align-items: center; gap: 8px; padding: 8px 12px; background: rgba(var(--accent-rgb), 0.07); border-bottom: 1px solid var(--card-border); }
.voice-title { font-weight: 700; white-space: nowrap; }
.voice-title i { color: var(--accent); margin-right: 8px; }
.voice-title small { font-weight: 500; color: var(--text-muted); }
.voice-tools { display: flex; gap: 4px; }
.voice-tool { width: 30px; height: 30px; display: inline-flex; align-items: center; justify-content: center; border: 1px solid var(--card-border); border-radius: 8px; background: var(--card-bg); color: var(--text-main); cursor: pointer; }
.voice-tool:hover { background: rgba(var(--accent-rgb), 0.12); border-color: rgba(var(--accent-rgb), 0.4); }
.voice-tool-label { display: none; }
.voice-tool.danger { color: #dc2626; border-color: rgba(220, 38, 38, 0.4); }
.voice-confirm { flex: none; display: flex; flex-wrap: wrap; align-items: center; gap: 4px 12px; padding: 6px 12px; font-size: 0.8rem; background: var(--sb-hover); border-bottom: 1px solid var(--card-border); }
.voice-confirm span { flex: 1 1 100%; color: var(--text-muted); }
.voice-link { border: 0; background: transparent; padding: 0; color: var(--accent-dark); font-weight: 600; font-size: 0.8rem; cursor: pointer; }
.voice-link.muted { color: var(--text-muted); font-weight: 500; }

.voice-body { position: relative; flex: 1 1 auto; min-height: 0; display: flex; }
.voice-log { flex: 1; min-height: 0; overflow-y: auto; overscroll-behavior: contain; display: flex; flex-direction: column; gap: 0.5rem; padding: 0.75rem; scrollbar-width: thin; scrollbar-color: rgba(var(--accent-rgb), 0.55) transparent; }
.voice-log::-webkit-scrollbar { width: 8px; }
.voice-log::-webkit-scrollbar-thumb { background: rgba(var(--accent-rgb), 0.5); border-radius: 8px; }
.voice-log::-webkit-scrollbar-track { background: transparent; }
.voice-latest { position: absolute; right: 14px; bottom: 10px; display: inline-flex; align-items: center; gap: 4px; padding: 4px 12px; border: 0; border-radius: 999px; font-size: 0.78rem; font-weight: 600; color: #fff; background: var(--accent); box-shadow: 0 2px 8px rgba(0, 0, 0, 0.3); cursor: pointer; }
.voice-day { text-align: center; font-size: 0.72rem; color: var(--text-muted); margin: 2px 0; }
.voice-day span { padding: 1px 10px; border-radius: 999px; background: var(--sb-hover); }
.voice-msg { display: flex; }
.voice-msg.you { justify-content: flex-end; }
.voice-bubble { max-width: 88%; padding: 0.4rem 0.75rem 0.3rem; border-radius: 0.9rem; background: var(--sb-hover); color: var(--text-main); font-size: 0.9rem; overflow-wrap: anywhere; }
.voice-msg.wide .voice-bubble { max-width: 100%; width: 100%; }
.voice-msg.you .voice-bubble { background: linear-gradient(135deg, var(--accent), var(--accent-2)); color: #fff; }
.voice-time { display: block; margin-top: 2px; font-size: 0.65rem; text-align: right; opacity: 0.55; }

/* Report cards inside the chat */
.voice-report { margin-top: 8px; padding: 8px 10px; border-radius: 10px; background: var(--card-bg); border: 1px solid var(--card-border); font-size: 0.8rem; }
.voice-report-title { font-weight: 700; color: var(--accent-dark); margin-bottom: 4px; }
.voice-rows { display: grid; grid-template-columns: max-content 1fr; gap: 2px 10px; margin: 0; }
.voice-rows dt { color: var(--text-muted); font-weight: 500; }
.voice-rows dd { margin: 0; word-break: break-word; }
.voice-rows dd.ok, .voice-table tr.ok { color: #15803d; }
.voice-rows dd.warn, .voice-table tr.warn { color: #b45309; }
.voice-rows dd.bad, .voice-table tr.bad { color: #dc2626; }
.voice-table-wrap { overflow-x: auto; }
.voice-table { width: 100%; border-collapse: collapse; }
.voice-table th, .voice-table td { padding: 3px 6px; border-bottom: 1px solid var(--card-border); text-align: left; white-space: nowrap; }
.voice-table th { color: var(--text-muted); font-weight: 600; }
.voice-table .num { text-align: right; }
.voice-report-note { margin-top: 6px; color: var(--text-muted); }
.voice-steps { margin: 8px 0 4px; padding-left: 1.2rem; }
.voice-steps li { margin-bottom: 3px; }
.voice-open-btn { margin-top: 6px; display: inline-flex; align-items: center; gap: 6px; border: 1px solid var(--card-border); background: var(--card-bg); color: var(--accent-dark, var(--accent)); border-radius: 999px; padding: 4px 12px; font-size: 0.8rem; font-weight: 600; cursor: pointer; }
.voice-open-btn:hover { background: rgba(var(--accent-rgb), 0.1); }
.voice-mode { margin-left: 8px; padding: 0 7px; border-radius: 999px; font-size: 0.62rem; font-weight: 700; letter-spacing: 0.04em; vertical-align: middle; }
.voice-mode.demo { color: #b45309; background: rgba(245, 158, 11, 0.18); }
.voice-mode.live { color: #15803d; background: rgba(34, 197, 94, 0.18); }
.voice-tool.on { background: rgba(var(--accent-rgb), 0.18); border-color: var(--accent); color: var(--accent-dark); }

/* How it works & safety */
.voice-about { flex: 1 1 auto; min-height: 0; overflow-y: auto; padding: 10px 14px 14px; font-size: 0.85rem; scrollbar-width: thin; scrollbar-color: rgba(var(--accent-rgb), 0.55) transparent; }
.voice-about-h { margin: 8px 0 6px; font-weight: 700; }
.voice-about-h i { color: var(--accent); margin-right: 6px; }
.voice-about section { margin-top: 12px; }
.voice-about section h6 { margin: 0 0 4px; font-size: 0.72rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: var(--text-muted); }
.voice-about p { margin: 0; line-height: 1.45; }
.voice-browser { margin-left: 6px; padding: 0 8px; border-radius: 999px; font-size: 0.65rem; text-transform: none; letter-spacing: 0; color: var(--accent-dark); background: rgba(var(--accent-rgb), 0.14); }
.voice-about-voice { list-style: none; margin: 0; padding: 0; }
.voice-about-voice li { display: grid; grid-template-columns: 22px 1fr; gap: 6px; padding: 4px 0; line-height: 1.4; }
.voice-about-voice i { color: var(--accent); }
.voice-about-small { margin-top: 4px; font-size: 0.75rem; color: var(--text-muted); }
.voice-about-env, .voice-about-access { list-style: none; margin: 0; padding: 0; }
.voice-about-env li { display: flex; justify-content: space-between; gap: 10px; padding: 3px 0; border-bottom: 1px dashed var(--card-border); }
.voice-about-env span { color: var(--text-muted); }
.voice-about-access li { display: grid; grid-template-columns: 20px 1fr auto; align-items: center; gap: 6px; padding: 3px 0; }
.voice-about-access i { color: #15803d; }
.voice-about-access li.no i, .voice-about-access li.no span { color: var(--text-muted); }
.voice-about-access small { color: var(--text-muted); font-size: 0.72rem; }
.voice-flow { list-style: none; margin: 4px 0 0; padding: 0; }
.voice-flow li { position: relative; display: grid; grid-template-columns: 28px 1fr; gap: 8px; padding-bottom: 10px; }
.voice-flow li:not(:last-child)::before { content: ''; position: absolute; left: 13px; top: 28px; bottom: 0; width: 2px; background: rgba(var(--accent-rgb), 0.25); }
.voice-flow-dot { width: 28px; height: 28px; display: inline-flex; align-items: center; justify-content: center; border-radius: 50%; color: var(--accent-dark); background: rgba(var(--accent-rgb), 0.14); }
.voice-flow li.lock .voice-flow-dot { color: #fff; background: var(--accent); }
.voice-flow strong { display: block; }
.voice-flow span:not(.voice-flow-dot) { display: block; font-size: 0.78rem; color: var(--text-muted); line-height: 1.35; }
.voice-about-actions { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 14px; padding-top: 10px; border-top: 1px solid var(--card-border); }

/* Period / module filter inside a report card (same idea as the Analytics Report filter) */
.voice-filter { display: flex; flex-wrap: wrap; align-items: center; gap: 4px; margin: 4px 0 8px; }
.voice-seg { display: inline-flex; height: 28px; border: 1px solid var(--card-border); border-radius: 8px; overflow: hidden; background: var(--card-bg); }
.voice-seg button { height: 100%; border: 0; border-right: 1px solid var(--card-border); background: transparent; color: var(--text-main); padding: 0 10px; font-size: 0.75rem; line-height: 1; cursor: pointer; }
.voice-seg button:last-child { border-right: 0; }
.voice-seg button.active { background: var(--accent); color: #fff; }
.voice-select, .voice-date, .voice-apply { height: 28px; box-sizing: border-box; font-size: 0.75rem; line-height: 1; border-radius: 8px; }
.voice-select, .voice-date { border: 1px solid var(--card-border); background-color: var(--card-bg); color: var(--text-main); color-scheme: light; max-width: 100%; }
.voice-select { appearance: none; -webkit-appearance: none; padding: 0 24px 0 9px; background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='10' height='6' viewBox='0 0 10 6'%3E%3Cpath d='M1 1l4 4 4-4' fill='none' stroke='%2394a3b8' stroke-width='1.6' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E"); background-repeat: no-repeat; background-position: right 8px center; cursor: pointer; }
.voice-date { padding: 0 6px; min-width: 0; }
.voice-select:focus, .voice-date:focus { outline: 0; border-color: var(--accent); box-shadow: 0 0 0 2px rgba(var(--accent-rgb), 0.18); }
:global([data-bs-theme='dark']) .voice-select, :global([data-bs-theme='dark']) .voice-date { color-scheme: dark; }
.voice-filter-custom { flex: 1 0 100%; display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) auto; gap: 4px; }
.voice-apply { border: 0; padding: 0 14px; font-weight: 600; color: #fff; background: var(--accent); cursor: pointer; }
.voice-pin-row { display: flex; gap: 6px; align-items: center; flex-wrap: wrap; }
.voice-pin-row input { width: 110px; }
.voice-filter-error { flex: 1 0 100%; font-size: 0.72rem; color: #dc2626; }

/* One scrollable row per chip group, so they never eat the chat height */
.voice-chips { flex: none; display: grid; grid-template-columns: 46px minmax(0, 1fr); align-items: start; gap: 4px 6px; padding: 5px 10px; border-top: 1px solid var(--card-border); }
.voice-chip-list { display: flex; flex-wrap: wrap; gap: 4px; min-width: 0; }
.voice-chip-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); }
.voice-chip-grid .voice-chip { max-width: 100%; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; border: 1px solid rgba(var(--accent-rgb), 0.3); background: rgba(var(--accent-rgb), 0.07); color: var(--accent-dark); border-radius: 999px; padding: 2px 10px; font-size: 0.78rem; line-height: 1.5; cursor: pointer; }
.voice-chips::-webkit-scrollbar { display: none; }
.voice-sugg { flex: none; }
.voice-sugg-toggle { display: none; } /* phones only (see the media query below) */
.voice-chips-title { padding-top: 3px; font-size: 0.68rem; font-weight: 600; text-transform: uppercase; letter-spacing: 0.03em; color: var(--text-muted); }
.voice-chip { max-width: 100%; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; border: 1px solid rgba(var(--accent-rgb), 0.35); background: rgba(var(--accent-rgb), 0.07); color: var(--accent-dark); border-radius: 999px; padding: 3px 11px; font-size: 0.8rem; cursor: pointer; }
.voice-chip:hover { background: var(--accent); border-color: var(--accent); color: #fff; }
.voice-chip-quick { background: rgba(var(--accent-rgb), 0.14); font-weight: 600; }
.voice-chip-quick > i { margin-right: 5px; font-size: 0.85em; opacity: 0.85; }
.voice-text { white-space: pre-line; }
.voice-more .voice-link { display: inline-flex; align-items: center; gap: 5px; padding: 4px 10px; border: 1px solid rgba(var(--accent-rgb), 0.3); border-radius: 999px; background: var(--card-bg); }
/* Language picker: a sheet over the chat, one row per language */
.voice-sheet-back { position: absolute; inset: 0; z-index: 20; background: rgba(15, 23, 42, 0.35); display: flex; align-items: flex-start; justify-content: center; padding: 56px 10px 10px; border-radius: inherit; }
.voice-sheet { width: 100%; max-height: 100%; overflow-y: auto; background: var(--card-bg); border: 1px solid var(--card-border); border-radius: 14px; box-shadow: 0 12px 30px rgba(15, 23, 42, 0.25); padding: 6px; }
.voice-sheet-head { display: flex; align-items: center; justify-content: space-between; padding: 6px 8px 2px; color: var(--text-main); }
.voice-sheet-x { border: 0; background: transparent; color: var(--text-muted); width: 30px; height: 30px; border-radius: 8px; }
.voice-sheet-note { padding: 0 8px 6px; font-size: 0.74rem; color: var(--text-muted); }
.voice-opt { display: flex; align-items: center; gap: 8px; width: 100%; min-height: 46px; text-align: left; border: 0; border-radius: 10px; background: transparent; color: var(--text-main); padding: 6px 10px; cursor: pointer; }
.voice-opt:hover { background: rgba(var(--accent-rgb), 0.08); }
.voice-opt.on { background: rgba(var(--accent-rgb), 0.14); }
.voice-opt-main { flex: 1 1 auto; min-width: 0; display: flex; flex-direction: column; font-weight: 600; font-size: 0.9rem; line-height: 1.2; }
.voice-opt-main small { font-weight: 400; color: var(--text-muted); font-size: 0.76rem; }
.voice-opt-badge { flex: none; display: inline-flex; align-items: center; gap: 4px; font-size: 0.7rem; padding: 2px 8px; border-radius: 999px; }
.voice-opt-badge.ok { background: rgba(var(--accent-rgb), 0.14); color: var(--accent-dark); }
.voice-opt-badge.text { background: rgba(148, 163, 184, 0.2); color: var(--text-muted); }
.voice-opt-check { flex: none; color: var(--accent-dark); }
.voice-more { flex-direction: column; align-items: stretch; }
.voice-more .voice-link { border-radius: 10px; padding: 8px 12px; font-size: 0.86rem; }

.voice-suggest { flex: none; list-style: none; margin: 0; padding: 4px; border-top: 1px solid var(--card-border); max-height: 36%; overflow-y: auto; background: var(--card-bg); scrollbar-width: thin; }
.voice-suggest-item { display: flex; align-items: center; gap: 10px; width: 100%; text-align: left; border: 0; background: transparent; color: var(--text-main); padding: 6px 10px; border-radius: 8px; font-size: 0.9rem; cursor: pointer; }
.voice-suggest-item i { color: var(--accent); width: 18px; text-align: center; }
.voice-suggest-text { flex: 1; min-width: 0; display: flex; flex-direction: column; }
.voice-suggest-name { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.voice-suggest-name b { color: var(--accent-dark); font-weight: 700; }
.voice-suggest-desc { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 0.72rem; color: var(--text-muted); }
.voice-suggest-item small { flex: none; color: var(--text-muted); font-size: 0.72rem; }
.voice-suggest-item.active, .voice-suggest-item:hover { background: rgba(var(--accent-rgb), 0.12); }

.voice-form { flex: none; display: flex; gap: 8px; padding: 8px; border-top: 1px solid var(--card-border); }
.voice-input { position: relative; flex: 1; min-width: 0; }
.voice-input .form-control { padding-right: 34px; background: var(--card-bg); color: var(--text-main); border-color: var(--card-border); }
.voice-clear { position: absolute; right: 8px; top: 50%; transform: translateY(-50%); border: 0; background: transparent; color: var(--text-muted); padding: 2px; line-height: 1; cursor: pointer; font-size: 1rem; }
.voice-clear:hover { color: var(--accent-dark); }
@media (max-width: 767.98px) {
    .voice-agent { right: 12px; bottom: calc(var(--bn-h, 58px) + env(safe-area-inset-bottom) + 10px); }
    .voice-fab { width: 46px; height: 46px; }
    /* While the chat is open the floating mic would sit on top of the Send button: the panel has its own Close and mic. */
    .voice-fab.open { display: none; }
    .voice-form { gap: 8px; padding: 8px 10px calc(8px + env(safe-area-inset-bottom) * 0); align-items: center; }
    .voice-form .btn { flex: none; width: 46px; height: 46px; padding: 0; display: inline-flex; align-items: center; justify-content: center; border-radius: 50%; font-size: 1.2rem; }
    .voice-form .btn-outline-primary { border-width: 2px; }
    .voice-input .form-control { height: 46px; border-radius: 23px; padding-left: 16px; }
    .voice-panel { left: 8px; right: 8px; width: auto; bottom: calc(var(--bn-h, 58px) + env(safe-area-inset-bottom) + 8px); height: min(640px, calc(100dvh - 60px - var(--bn-h, 58px) - env(safe-area-inset-bottom) - 24px)); min-height: 0; border-radius: 16px; box-shadow: 0 10px 30px rgba(15, 23, 42, 0.3); }
    .voice-head { padding: 6px 10px 4px; flex-wrap: wrap; row-gap: 2px; }
    /* Header actions: a slim row of small icon + caption buttons, no boxes (a soft tint marks the active one) */
    .voice-tools { flex-wrap: nowrap; justify-content: space-between; width: 100%; gap: 2px; padding-top: 2px; border-top: 1px solid var(--card-border); }
    .voice-tool { flex: 1 1 0; width: auto; height: auto; min-height: 36px; flex-direction: column; gap: 1px; padding: 3px 2px; border: 0; border-radius: 8px; background: transparent; color: var(--text-main); font-size: 0.95rem; }
    .voice-tool:active { background: rgba(var(--accent-rgb), 0.14); }
    .voice-tool.on { background: rgba(var(--accent-rgb), 0.14); color: var(--accent-dark); }
    .voice-tool > i { line-height: 1; }
    .voice-tool-label { display: block; font-size: 0.58rem; font-weight: 600; line-height: 1.1; letter-spacing: 0.01em; color: var(--text-muted); }
    .voice-tool.on .voice-tool-label, .voice-tool.danger .voice-tool-label { color: inherit; }
    .voice-tool.danger { border: 0; background: rgba(220, 38, 38, 0.08); }
    /* Ask / Recent: one compact line each, label on the left, chips scroll sideways with a fade on the right edge as the cue */
    .voice-chips { grid-template-columns: 44px minmax(0, 1fr); align-items: start; gap: 0 6px; padding: 3px 10px; }
    .voice-chips-title { padding-top: 0; font-size: 0.62rem; }
    .voice-chip-list, .voice-chip-grid {
        display: flex; flex-wrap: wrap; gap: 6px; padding: 2px 0;
    }
    .voice-chip-list::-webkit-scrollbar { display: none; }
    .voice-sugg-toggle { display: flex; align-items: center; justify-content: center; gap: 6px; width: 100%; border: 0; border-top: 1px solid var(--card-border); background: transparent; color: var(--accent-dark, var(--accent)); font-size: 0.78rem; font-weight: 600; padding: 7px 10px; }
    .voice-sugg-caret { font-size: 0.65rem; transition: transform 0.2s; }
    .voice-sugg-toggle.on .voice-sugg-caret { transform: rotate(180deg); }
    .voice-sugg { display: none; max-height: 34vh; overflow-y: auto; }
    .voice-sugg.open { display: block; }
    .voice-chip, .voice-chip-grid .voice-chip { flex: none; max-width: none; scroll-snap-align: start; padding: 6px 13px; font-size: 0.8rem; }
    .voice-form { padding: 8px 8px calc(8px + env(safe-area-inset-bottom) * 0); }
    .voice-input .form-control { font-size: 16px; }

    /* Cleaner phone look */
    .voice-tool { min-height: 40px; }
    .voice-tool[aria-label="Close"] { background: rgba(var(--accent-rgb), 0.1); color: var(--accent-dark); }
    .voice-log { padding: 0.6rem; gap: 0.45rem; }
    .voice-bubble { max-width: 92%; font-size: 0.92rem; line-height: 1.4; }
    .voice-msg:not(.you) .voice-bubble { border: 1px solid var(--card-border); }
    .voice-time { font-size: 0.62rem; opacity: 0.45; }
    .voice-day span { font-size: 0.68rem; opacity: 0.85; }
    .voice-form { box-shadow: 0 -4px 12px rgba(15, 23, 42, 0.06); }
}
</style>
