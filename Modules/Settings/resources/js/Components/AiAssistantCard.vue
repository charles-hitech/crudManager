<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import { pinHeaders, withMasterPin } from '@/composables/useConfirm.js';
import { startTimer } from '@/composables/useTimed.js';
import ResponseTime from '@/Components/ResponseTime.vue';
import { useCompactCards } from '@/composables/useCompactCards.js';


// Settings > AI Assistant (super admin, saved for the company you are working in).
// Services are tried from the top down: when one hits its free limit (or refuses its key) the next answers by itself,
// and the first is used again once its limit resets. API keys are write-only: the server only says whether one is saved.
const props = defineProps({ ai: { type: Object, required: true }, canWrite: Boolean, companyName: { type: String, default: '' } });

const providers = computed(() => props.ai.providers ?? {});
const max = computed(() => props.ai.max_services ?? 5);
const rowOf = (s) => ({ uid: Math.random().toString(36).slice(2), provider: s.provider, model: s.model || '', api_key: '', remove_key: false, enabled: s.enabled !== false, has_key: !!s.has_key, state: s.state || 'ready', until: s.until ?? null, code: s.code ?? null, guide: !s.has_key });

const form = useForm({
    enabled: !!props.ai.enabled,
    daily_limit: props.ai.daily_limit || 200,
    language: props.ai.language || 'en',
    languages: (props.ai.languages ?? []).map((l) => ({ ...l })),
    services: (props.ai.services ?? []).map(rowOf),
});
const langRows = (list) => (list ?? []).map((l) => ({ code: l.code, name: l.name, native: l.native, tag: l.tag, custom: !!l.custom, enabled: l.enabled !== false }));
const enabledLangs = computed(() => form.languages.filter((l) => l.enabled));
const newLang = reactive({ name: '', native: '', code: '', tag: '' });
const langError = ref('');
const customCount = computed(() => form.languages.filter((l) => l.custom).length);
function addLanguage() {
    const l = { code: newLang.code.trim().toLowerCase(), name: newLang.name.trim(), native: newLang.native.trim() || newLang.name.trim(), tag: newLang.tag.trim(), custom: true, enabled: true };
    langError.value = '';
    if (!/^[a-z]{2,3}$/.test(l.code)) langError.value = 'Code: 2 or 3 letters, e.g. "ur".';
    else if (form.languages.some((x) => x.code === l.code)) langError.value = 'That code is already in the list.';
    else if (!/^\p{L}[\p{L} -]{0,39}$/u.test(l.name)) langError.value = 'Name: letters only, e.g. "Urdu".';
    else if (!/^[a-z]{2,3}-[A-Za-z0-9]{2,4}$/.test(l.tag)) langError.value = 'Speech tag looks like "ur-PK" (language-country).';
    else if (customCount.value >= (props.ai.max_custom ?? 12)) langError.value = 'The custom language limit is reached.';
    if (langError.value) return;
    form.languages.push(l);
    Object.assign(newLang, { name: '', native: '', code: '', tag: '' });
}
function removeLanguage(l) {
    form.languages = form.languages.filter((x) => x.code !== l.code);
    if (form.language === l.code) form.language = enabledLangs.value[0]?.code ?? 'en';
}
function toggleLanguage(l) {
    l.enabled = !l.enabled;
    if (!l.enabled && form.language === l.code) form.language = enabledLangs.value[0]?.code ?? 'en';
}
const tests = reactive({}); // provider -> { busy, ok, message }
const SUBS = [
    { key: 'general', label: 'General', icon: 'bi-stars' },
    { key: 'services', label: 'Services', icon: 'bi-diagram-3' },
];
const stored = typeof sessionStorage !== 'undefined' ? sessionStorage.getItem('ai:tab') : null;
const sub = ref(SUBS.some((t) => t.key === stored) ? stored : 'general');
// Cards fold only on phones; on desktop they stay open
const { compact, shown } = useCompactCards();
const co = reactive({});
const tog = (k) => { if (compact.value) co[k] = !co[k]; };
watch(sub, (v) => { try { sessionStorage.setItem('ai:tab', v); } catch { /* private mode */ } });

// What is saved right now (no secrets). Save is only possible when the form differs from it, and "Discard" goes back to it.
const snap = (d) => JSON.stringify({ e: !!d.enabled, l: Number(d.daily_limit), g: d.language, lg: (d.languages ?? []).map((x) => [x.code, x.name, x.native, x.tag, !!x.custom, !!x.enabled]), s: d.services.map((s) => [s.provider, String(s.model || '').trim(), !!s.enabled]) });
const baseline = reactive({ enabled: !!props.ai.enabled, daily_limit: props.ai.daily_limit || 200, language: props.ai.language || 'en', languages: langRows(props.ai.languages), services: (props.ai.services ?? []).map((s) => ({ provider: s.provider, model: s.model || '', enabled: s.enabled !== false, has_key: !!s.has_key })) });
const dirty = computed(() => snap(form) !== snap(baseline) || form.services.some((s) => s.api_key.trim() !== '' || s.remove_key));
function discard() {
    form.clearErrors();
    form.enabled = baseline.enabled;
    form.daily_limit = baseline.daily_limit;
    form.language = baseline.language;
    form.languages = langRows(baseline.languages);
    langError.value = '';
    form.services = baseline.services.map((s) => rowOf(s));
}
function markSaved() {
    Object.assign(baseline, { enabled: form.enabled, daily_limit: Number(form.daily_limit), language: form.language, languages: langRows(form.languages), services: form.services.map((s) => ({ provider: s.provider, model: String(s.model || '').trim(), enabled: s.enabled, has_key: s.has_key })) });
}

const unusedProviders = computed(() => Object.keys(providers.value).filter((k) => !form.services.some((s) => s.provider === k)));
const canAdd = computed(() => form.services.length < max.value && unusedProviders.value.length > 0);

function addService(key) {
    if (!key || !canAdd.value) return;
    form.services.push(rowOf({ provider: key, enabled: true, has_key: false }));
}
function removeService(i) { form.services.splice(i, 1); }
function move(i, d) {
    const j = i + d;
    if (j < 0 || j >= form.services.length) return;
    const [x] = form.services.splice(i, 1);
    form.services.splice(j, 0, x);
}
function changeProvider(s, key) {
    // A key belongs to one service: switching the service starts that row fresh.
    Object.assign(s, { provider: key, model: '', api_key: '', remove_key: false, has_key: false, state: 'ready', until: null, code: null });
}
const providerOptions = (s) => Object.keys(providers.value).filter((k) => k === s.provider || !form.services.some((o) => o.provider === k));

const hhmm = (ts) => (ts ? new Date(ts * 1000).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : '');
const REASON = { quota: 'Limit reached', auth: 'Key refused', model: 'Model not found', down: 'Service problem' };
function pill(s) {
    if (!s.has_key) return { text: 'No key', cls: 'muted' };
    if (!s.enabled) return { text: 'Off', cls: 'muted' };
    if (s.state === 'resting') return { text: `${REASON[s.code] ?? 'Resting'} · retries ${hhmm(s.until)}`, cls: 'warn' };
    return { text: 'Ready', cls: 'ok' };
}
function prefixWarning(s) {
    const k = s.api_key.trim();
    const p = providers.value[s.provider]?.prefix;
    if (!k || !p || k.startsWith(p)) return '';
    const other = Object.values(providers.value).find((x) => x.prefix && k.startsWith(x.prefix) && x.prefix !== p);
    return other ? `This looks like a ${other.label} key, but ${providers.value[s.provider].label} is selected.` : `A ${providers.value[s.provider].label} key usually starts with ${p}.`;
}
const unsavedKey = (s) => s.api_key.trim() !== '' || s.remove_key;

// What is saved on the server right now: used to tell which changes are sensitive (they need the master password).
const savedState = reactive({ enabled: !!props.ai.enabled, services: Object.fromEntries((props.ai.services ?? []).map((s) => [s.provider, { enabled: s.enabled !== false, has_key: !!s.has_key }])) });
const NAME = (k) => providers.value[k]?.label ?? k;
const sensitive = computed(() => {
    const out = [];
    for (const [p, old] of Object.entries(savedState.services)) {
        const cur = form.services.find((s) => s.provider === p);
        if (!cur) { out.push(`delete ${NAME(p)}`); continue; }
        if (old.has_key && cur.remove_key) out.push(`remove the saved ${NAME(p)} key`);
        if (old.enabled !== cur.enabled) out.push(`switch ${NAME(p)} ${cur.enabled ? 'on' : 'off'}`);
    }
    if (savedState.enabled !== form.enabled) out.push(`switch the AI assistant ${form.enabled ? 'on' : 'off'}`);
    return out;
});

function post(pin = null) {
    return new Promise((resolve) => {
        form.transform((d) => ({ ...d, services: d.services.map(({ provider, model, api_key, remove_key, enabled }) => ({ provider, model, api_key, remove_key, enabled })) }))
            .post('/settings/ai', {
                preserveScroll: true,
                headers: pin ? pinHeaders(pin) : {},
                onSuccess: () => {
                    form.services.forEach((s) => { if (s.api_key.trim()) s.has_key = true; if (s.remove_key) s.has_key = false; s.api_key = ''; s.remove_key = false; });
                    markSaved();
                    Object.keys(tests).forEach((k) => delete tests[k]); // an old test result no longer describes what is saved
                    savedState.enabled = form.enabled;
                    savedState.services = Object.fromEntries(form.services.map((s) => [s.provider, { enabled: s.enabled, has_key: s.has_key }]));
                    refresh();
                    resolve(false);
                },
                // A wrong master password is shown in the PIN box (and asked again); any other error stays on the form.
                onError: (errs) => resolve(errs.master_password ? String(errs.master_password) : false),
            });
    });
}
async function save() {
    if (!dirty.value) return;
    if (!sensitive.value.length) return post();
    await withMasterPin({ title: 'Confirm AI settings change', message: `You are about to ${sensitive.value.join(', ')}. Enter your master password to continue.`, confirmText: 'Save', tone: 'danger' }, (pin) => post(pin));
}

// Model names the saved key can really use (a name that was retired gives "model not found"): fills the Model box's suggestion list.
const models = reactive({}); // provider -> { busy, list, error }
async function loadModels(s) {
    models[s.provider] = { busy: true, list: [], error: '' };
    try {
        const csrf = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
        const res = await fetch('/settings/ai/models', { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify({ provider: s.provider }) });
        const b = await res.json().catch(() => ({}));
        models[s.provider] = { busy: false, list: b.models ?? [], error: b.ok ? (b.models?.length ? '' : 'No chat models were listed.') : (b.error || 'Could not load the models.') };
    } catch {
        models[s.provider] = { busy: false, list: [], error: 'Could not reach the server.' };
    }
}

async function testService(s) {
    tests[s.provider] = { busy: true, ok: null, ms: null, message: '' };
    const lap = startTimer();
    try {
        const csrf = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
        const res = await fetch('/settings/ai/test', { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify({ provider: s.provider, model: String(s.model || '').trim() }) });
        const b = await res.json().catch(() => ({}));
        const unsaved = String(s.model || '').trim() !== String(baseline.services.find((x) => x.provider === s.provider)?.model || '').trim();
        tests[s.provider] = { busy: false, ok: !!b.ok, ms: lap(), message: (b.message || 'No answer.') + (b.ok && unsaved ? ' This model is not saved yet: press Save AI settings to keep it.' : '') };
        refresh();
    } catch {
        tests[s.provider] = { busy: false, ok: false, ms: lap(), message: 'Could not reach the server.' };
    }
}

// Live status pills: the server knows which services are resting (a free limit was hit), so ask now and then while the tab is open.
async function refresh() {
    try {
        const res = await fetch('/settings/ai/status', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        if (!res.ok) return;
        const b = await res.json();
        for (const live of b.services ?? []) {
            const row = form.services.find((s) => s.provider === live.provider);
            if (row) Object.assign(row, { state: live.state, until: live.until, code: live.code });
        }
    } catch { /* offline: keep what is shown */ }
}
let timer = null;
onMounted(() => { timer = setInterval(() => { if (!document.hidden) refresh(); }, 30000); });
onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <div class="ai-root">
    <!-- Sub-tabs, same look as Settings > Notifications -->
    <ul class="np-tabs st-sub" role="tablist">
        <li v-for="t in SUBS" :key="t.key">
            <button type="button" role="tab" :aria-selected="sub === t.key" :class="['np-tab', { on: sub === t.key }]" @click="sub = t.key">
                <i :class="['bi', t.icon]"></i><span>{{ t.label }}</span>
                <span v-if="t.key === 'services'" class="np-badge">{{ form.services.length }}</span>
                <span v-else-if="t.key === 'general'" :class="['np-dot', form.enabled ? 'ok' : 'warn']" :title="form.enabled ? 'On' : 'Off'"></span>
            </button>
        </li>
    </ul>
    <div :class="['ai-wrap', { 'ai-fold': compact }]">
    <div v-show="sub === 'general'" :class="['gs-card ai-card', { open: shown(co.general) }]">
        <div class="gs-head" :style="{ cursor: compact ? 'pointer' : 'default' }" @click="tog('general')">
            <span class="gs-icon"><i class="bi bi-stars"></i></span>
            <h5>AI assistant</h5>
            <span :class="['gs-pill', form.enabled ? 'ok' : 'muted']">{{ form.enabled ? 'On' : 'Off' }}</span>
            <span class="gs-pill muted">This company{{ companyName ? ': ' + companyName : '' }}</span>
        </div>
        <p class="gs-note mb-2"><i class="bi bi-building me-1"></i>These settings are saved <strong>only for {{ companyName || 'the company you are working in' }}</strong>. Every other company keeps its own services and keys (or none), so switch company at the top to set another one.</p>

        <div class="gs-row">
            <div>
                <label class="fw-semibold" for="ai_enabled">Let SyncCare Agent answer other questions with AI</label>
                <div class="small text-muted">When the agent does not know a question, it asks the services below. Only the agent's own summaries the user may already see are sent (no keys, passwords or emails). Answers are marked "AI answer" and can be wrong.</div>
            </div>
            <div class="form-check form-switch m-0"><input id="ai_enabled" v-model="form.enabled" class="form-check-input" type="checkbox" role="switch" :disabled="!canWrite" /></div>
        </div>

        <div class="row g-2 mt-2">
            <div class="col-md-8">
                <label class="form-label small mb-1" for="ai_limit">Questions per day (all services together)</label>
                <input id="ai_limit" v-model.number="form.daily_limit" class="form-control form-control-sm" type="number" min="1" max="5000" :disabled="!canWrite" />
                <div v-if="form.errors.daily_limit" class="text-danger small">{{ form.errors.daily_limit }}</div>
            </div>
        </div>

        <div class="ai-summary mt-3">
            <div class="small"><i class="bi bi-diagram-3 me-1"></i><strong>{{ form.services.length }}</strong> service{{ form.services.length === 1 ? '' : 's' }} · tried from the top down<span v-if="form.services.length">: {{ form.services.map((s) => providers[s.provider]?.label).join(' → ') }}</span></div>
            <div v-if="form.errors.services" class="text-danger small mt-1">{{ form.errors.services }}</div>
            <button type="button" class="btn btn-sm btn-outline-primary mt-2" @click="sub = 'services'"><i class="bi bi-sliders me-1"></i>Manage services and keys</button>
        </div>
    </div>

    <div v-show="sub === 'services'" :class="['gs-card ai-card ai-full', { open: shown(co.services) }]">
        <div class="gs-head" :style="{ cursor: compact ? 'pointer' : 'default' }" @click="tog('services')">
            <span class="gs-icon"><i class="bi bi-diagram-3"></i></span>
            <h5>Services</h5>
            <span class="gs-pill muted">{{ form.services.length }}</span>
        </div>
        <div class="ai-order-note mt-1"><i class="bi bi-arrow-repeat me-1"></i><strong>Services are tried from the top down.</strong> If a service reaches its free limit (or refuses its key) the next one answers automatically. The first service is used again as soon as its limit resets, so put the free ones first.</div>
        <div v-if="form.errors.services" class="text-danger small mt-1">{{ form.errors.services }}</div>

        <div v-for="(s, i) in form.services" :key="s.uid" class="ai-svc">
            <div class="ai-svc-head">
                <span class="ai-rank">{{ i + 1 }}</span>
                <select :value="s.provider" class="form-select form-select-sm ai-svc-select" :disabled="!canWrite" :aria-label="'Service ' + (i + 1)" @change="changeProvider(s, $event.target.value)">
                    <option v-for="k in providerOptions(s)" :key="k" :value="k">{{ providers[k].label }}{{ providers[k].free ? ' (free tier)' : ' (paid key)' }}</option>
                </select>
                <span :class="['gs-pill', pill(s).cls]">{{ pill(s).text }}</span>
                <div class="ai-svc-tools">
                    <button type="button" class="btn btn-sm btn-outline-secondary" title="Try this service earlier" :disabled="!canWrite || i === 0" @click="move(i, -1)"><i class="bi bi-arrow-up"></i></button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" title="Try this service later" :disabled="!canWrite || i === form.services.length - 1" @click="move(i, 1)"><i class="bi bi-arrow-down"></i></button>
                    <div class="form-check form-switch m-0" title="Use this service"><input v-model="s.enabled" class="form-check-input" type="checkbox" role="switch" :disabled="!canWrite" :aria-label="providers[s.provider].label + ' on or off'" /></div>
                    <button type="button" class="btn btn-sm btn-outline-danger" title="Remove this service" :disabled="!canWrite" @click="removeService(i)"><i class="bi bi-trash"></i></button>
                </div>
            </div>
            <div v-if="!providers[s.provider].free" class="small text-warning mt-1"><i class="bi bi-currency-dollar me-1"></i>Paid service: it is only used after the services above it are resting, and it may cost money.</div>

            <div class="row g-2 mt-1">
                <div class="col-md-5">
                    <label class="form-label small mb-1" :for="'ai_model_' + s.uid">Model</label>
                    <input :id="'ai_model_' + s.uid" v-model="s.model" class="form-control form-control-sm" type="text" maxlength="80" :list="'ai_models_' + s.uid" :placeholder="providers[s.provider].model" :disabled="!canWrite" autocomplete="off" @input="delete tests[s.provider]" />
                    <datalist :id="'ai_models_' + s.uid"><option v-for="m in models[s.provider]?.list ?? []" :key="m" :value="m" /></datalist>
                    <div class="form-text">Blank = {{ providers[s.provider].model }}. Not found? Save the key, then press "Load models" and pick one.</div>
                </div>
                <div class="col-md-7">
                    <label class="form-label small mb-1" :for="'ai_key_' + s.uid">API key</label>
                    <input :id="'ai_key_' + s.uid" v-model="s.api_key" class="form-control form-control-sm" type="password" maxlength="400" :placeholder="s.has_key && !s.remove_key ? '•••••••• saved (leave blank to keep)' : 'Paste the key, ' + providers[s.provider].key_hint" :disabled="!canWrite" autocomplete="new-password" />
                    <div v-if="prefixWarning(s)" class="text-warning small"><i class="bi bi-exclamation-triangle me-1"></i>{{ prefixWarning(s) }}</div>
                    <label v-if="s.has_key" class="form-check small mt-1"><input v-model="s.remove_key" class="form-check-input" type="checkbox" :disabled="!canWrite" /> <span class="form-check-label">Remove the saved key</span></label>
                </div>
            </div>

            <div class="d-flex flex-wrap align-items-center gap-2 mt-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" :disabled="!canWrite || tests[s.provider]?.busy || !s.has_key || unsavedKey(s)" :title="unsavedKey(s) ? 'Save first, the test uses the saved key' : 'Uses the saved key'" @click="testService(s)"><i class="bi bi-plug me-1"></i>{{ tests[s.provider]?.busy ? 'Testing…' : 'Test' }}</button>
                <button type="button" class="btn btn-sm btn-outline-secondary" :disabled="!canWrite || models[s.provider]?.busy || !s.has_key || unsavedKey(s)" :title="unsavedKey(s) ? 'Save first, this uses the saved key' : 'Ask the service which models this key can use'" @click="loadModels(s)"><i class="bi bi-list-ul me-1"></i>{{ models[s.provider]?.busy ? 'Loading…' : 'Load models' }}</button>
                <button type="button" class="btn btn-sm btn-link p-0" @click="s.guide = !s.guide"><i class="bi bi-key me-1"></i>{{ s.guide ? 'Hide' : 'How to get' }} the {{ providers[s.provider].label }} key</button>
                <ResponseTime v-if="tests[s.provider]?.ms != null" inline :ms="tests[s.provider].ms" />
                <span v-if="tests[s.provider]?.message" :class="['small', tests[s.provider].ok ? 'text-success' : 'text-danger']">{{ tests[s.provider].message }}</span>
            </div>
            <div v-if="models[s.provider]?.error" class="text-danger small mt-1">{{ models[s.provider].error }}</div>
            <div v-else-if="models[s.provider]?.list?.length" class="ai-models mt-2">
                <span class="small text-muted me-1">Click a model to use it ({{ models[s.provider].list.length }} found):</span>
                <button v-for="m in models[s.provider].list" :key="m" type="button" :class="['btn btn-sm rounded-pill ai-model-chip', s.model === m ? 'btn-success' : 'btn-outline-secondary']" :disabled="!canWrite" @click="s.model = m; delete tests[s.provider]">{{ m }}</button>
            </div>
            <div v-show="s.guide" class="ai-guide-body">
                <ol class="mb-2 ps-3"><li v-for="(st, k) in providers[s.provider].steps ?? []" :key="k">{{ st }}</li></ol>
                <div class="small text-muted mb-2"><i class="bi bi-info-circle me-1"></i>{{ providers[s.provider].limits }}</div>
                <a :href="providers[s.provider].key_url" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-outline-primary"><i class="bi bi-box-arrow-up-right me-1"></i>Open the {{ providers[s.provider].label }} key page</a>
            </div>
        </div>

        <div v-if="!form.services.length" class="ai-empty">No service yet. Add one below (Google Gemini and Groq have a free tier).</div>

        <div v-if="canWrite && canAdd" class="d-flex flex-wrap align-items-center gap-2 mt-3">
            <span class="small fw-semibold">Add another service:</span>
            <button v-for="k in unusedProviders" :key="k" type="button" class="btn btn-sm btn-outline-primary ai-add" @click="addService(k)"><i class="bi bi-plus-lg me-1"></i>{{ providers[k].label }}<span class="ms-1 small ai-tag">{{ providers[k].free ? 'free' : 'paid' }}</span></button>
        </div>

    </div>

    <!-- Its own block, top right next to the AI assistant block (below it on phones); same form and Save button -->
    <aside v-show="sub === 'general'" :class="['gs-card ai-lang-card', { open: shown(co.lang) }]" aria-label="Agent languages">
        <div class="gs-head" :style="{ cursor: compact ? 'pointer' : 'default' }" @click="tog('lang')">
            <span class="gs-icon"><i class="bi bi-translate"></i></span>
            <h5>Agent languages</h5>
            <span class="gs-pill muted">{{ enabledLangs.length }} on</span>
        </div>
        <div class="mb-3">
            <label class="form-label small mb-1" for="ai_lang">Default language (company)</label>
            <select id="ai_lang" v-model="form.language" class="form-select form-select-sm" :disabled="!canWrite">
                <option v-for="l in enabledLangs" :key="l.code" :value="l.code">{{ l.name }}{{ l.native !== l.name ? ' · ' + l.native : '' }}</option>
            </select>
            <div class="form-text">AI answers and the agent's voice use this language. Each person can pick their own in the agent (globe button). Spoken replies need a voice for that language installed on the device, otherwise the reply is shown as text. Built-in reports and menu names stay English.</div>
            <div v-if="form.errors.language" class="text-danger small">{{ form.errors.language }}</div>
        </div>
        <div class="small text-muted mb-1">Switch a language off to hide it from everyone in this company. Add your own (the AI answers in it). Save to apply.</div>
        <div v-for="l in form.languages" :key="l.code" class="ai-lang-row">
            <div class="form-check form-switch m-0"><input :id="'lg_' + l.code" class="form-check-input" type="checkbox" role="switch" :checked="l.enabled" :disabled="!canWrite || (l.enabled && enabledLangs.length <= 1)" :aria-label="l.name + ' on or off'" @change="toggleLanguage(l)" /></div>
            <label :for="'lg_' + l.code" class="ai-lang-name">{{ l.name }}<span v-if="l.native !== l.name" class="text-muted"> · {{ l.native }}</span></label>
            <span class="ai-lang-tag">{{ l.tag }}</span>
            <span v-if="form.language === l.code" class="gs-pill ok">default</span>
            <button v-if="l.custom" type="button" class="btn btn-sm btn-outline-danger ms-auto" title="Delete this language" :disabled="!canWrite" @click="removeLanguage(l)"><i class="bi bi-trash"></i></button>
        </div>
        <div v-if="canWrite && customCount < (ai.max_custom ?? 12)" class="ai-lang-add">
            <input v-model="newLang.name" class="form-control form-control-sm" type="text" maxlength="40" placeholder="Name (Urdu)" aria-label="Language name" />
            <input v-model="newLang.native" class="form-control form-control-sm" type="text" maxlength="40" placeholder="Native (اردو)" aria-label="Native name" />
            <input v-model="newLang.code" class="form-control form-control-sm" type="text" maxlength="3" placeholder="Code (ur)" aria-label="Language code" />
            <input v-model="newLang.tag" class="form-control form-control-sm" type="text" maxlength="10" placeholder="Speech tag (ur-PK)" aria-label="Speech tag" />
            <button type="button" class="btn btn-sm btn-outline-primary" @click="addLanguage"><i class="bi bi-plus-lg me-1"></i>Add language</button>
        </div>
        <div v-if="langError || form.errors.languages" class="text-danger small mt-1">{{ langError || form.errors.languages }}</div>
    </aside>
    </div>

    <!-- Stays at the bottom of the screen while the page scrolls, so Save is always in reach (one form for every sub-tab) -->
    <div class="ai-savebar">
        <button type="button" class="btn btn-sm btn-primary" :disabled="!canWrite || !dirty || form.processing" @click="save"><i :class="['bi me-1', sensitive.length ? 'bi-lock' : 'bi-check2']"></i>{{ form.processing ? 'Saving…' : 'Save AI settings' }}</button>
        <button v-if="dirty" type="button" class="btn btn-sm btn-outline-secondary" :disabled="form.processing" @click="discard"><i class="bi bi-arrow-counterclockwise me-1"></i>Discard changes</button>
        <span v-if="dirty && sensitive.length" class="small text-warning"><i class="bi bi-shield-lock me-1"></i>Needs your master password: {{ sensitive.join(', ') }}.</span>
        <span v-else-if="dirty" class="small text-muted"><i class="bi bi-pencil me-1"></i>Unsaved changes</span>
        <span v-else class="small text-muted"><i class="bi bi-check-circle me-1"></i>All changes saved</span>
    </div>
    <div class="small text-muted mt-2"><i class="bi bi-shield-lock me-1"></i>Deleting a service, removing a saved key and switching a service or the assistant on or off ask for your master password when you save. Order, model, daily limit, languages and adding a service do not.</div>
    <small class="text-muted d-block mt-2">Saved for the company you are working in. Keys are stored encrypted and are never shown again. The order, switches and status apply to this company only.</small>
    </div>
</template>

<style scoped>
/* Desktop: cards are always open, so hide the fold arrow */
.ai-wrap:not(.ai-fold) .gs-head::after { display: none; }
/* Sub-tabs (same look as Notifications) and two equal blocks side by side; one column on phones and tablets */
.ai-root { width: 100%; }
.np-tabs { display: inline-flex; flex-wrap: wrap; gap: 2px; list-style: none; padding: 3px; margin: 0 0 14px; border-radius: 10px; background: rgba(128, 128, 128, .1); }
.np-tab { display: inline-flex; align-items: center; gap: 7px; height: 32px; padding: 0 12px; border: 0; border-radius: 8px; background: transparent; color: var(--text-muted, #64748b); font-size: .83rem; font-weight: 600; transition: background .15s, color .15s, box-shadow .15s; }
.np-tab > i { font-size: .95rem; }
.np-tab:hover:not(.on) { color: inherit; background: rgba(128, 128, 128, .12); }
.np-tab.on { background: var(--card-bg, #fff); color: rgb(var(--accent-rgb, 5, 150, 105)); box-shadow: 0 1px 4px rgba(0, 0, 0, .14); }
.np-badge { font-size: .7rem; padding: 1px 8px; border-radius: 999px; background: rgba(128, 128, 128, .15); color: var(--text-muted, #64748b); }
.np-tab.on .np-badge { background: rgba(var(--accent-rgb, 5, 150, 105), .18); color: inherit; }
.np-dot { width: 8px; height: 8px; border-radius: 50%; background: #94a3b8; }
.np-dot.ok { background: #16a34a; }
.np-dot.warn { background: #f59e0b; }
.ai-wrap { display: grid; grid-template-columns: minmax(0, 1fr); gap: 20px; align-items: start; }
.ai-wrap > * { margin: 0; min-width: 0; }
@media (min-width: 1100px) { .ai-wrap { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); } }
.ai-wrap > .ai-full { grid-column: 1 / -1; }
/* Phones: the sub-tabs fill the width as two equal buttons, language rows and the add form stack, taps are 40px+ */
@media (max-width: 767.98px) {
    .ai-lang-add { grid-template-columns: 1fr 1fr; }
    .ai-lang-add .btn { grid-column: 1 / -1; height: 40px; }
    .ai-lang-row { padding: 9px 0; }
    .ai-svc-select { max-width: none; }
}
.ai-summary { padding: 10px 12px; border-radius: 10px; background: rgba(var(--accent-rgb, 5, 150, 105), .06); }
.ai-order-note { padding: 8px 12px; border-radius: 10px; background: rgba(var(--accent-rgb, 5, 150, 105), .07); font-size: .84rem; }
.ai-svc { margin-top: 12px; padding: 12px; border: 1px solid var(--bs-border-color, #dee2e6); border-radius: 12px; }
.ai-svc-head { display: flex; align-items: center; flex-wrap: wrap; gap: 8px; }
.ai-rank { flex: none; width: 24px; height: 24px; border-radius: 50%; background: rgb(var(--accent-rgb, 5, 150, 105)); color: #fff; font-size: .76rem; font-weight: 700; display: inline-flex; align-items: center; justify-content: center; }
.ai-svc-select { flex: 1 1 200px; min-width: 0; max-width: 280px; }
.ai-svc-tools { display: flex; align-items: center; gap: 6px; margin-left: auto; }
.ai-guide-body { margin-top: 8px; padding: 10px 14px; font-size: .84rem; border-radius: 10px; background: rgba(var(--accent-rgb, 5, 150, 105), .05); }
.ai-guide-body li { margin-bottom: 3px; }
.ai-models { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; max-height: 150px; overflow: auto; }
.ai-model-chip { --bs-btn-padding-y: .1rem; --bs-btn-padding-x: .65rem; --bs-btn-font-size: .76rem; }
.ai-savebar { position: sticky; bottom: 0; z-index: 5; display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin: 14px -4px 0; padding: 10px 12px; border-top: 1px solid var(--bs-border-color, #dee2e6); border-radius: 0 0 14px 14px; background: var(--bs-body-bg, #fff); box-shadow: 0 -6px 14px rgba(15, 23, 42, .06); }
@media (max-width: 767.98px) { .ai-savebar { bottom: calc(var(--bn-h, 58px) + env(safe-area-inset-bottom)); } }
.ai-add .ai-tag { color: var(--bs-secondary-color, #6c757d); }
.ai-add:hover, .ai-add:focus-visible, .ai-add:active { color: #fff; }
.ai-add:hover .ai-tag, .ai-add:focus-visible .ai-tag, .ai-add:active .ai-tag { color: rgba(255, 255, 255, .85); }
.ai-lang-row { display: flex; align-items: center; flex-wrap: wrap; gap: 8px 10px; padding: 6px 0; border-top: 1px solid var(--bs-border-color, #dee2e6); }
.ai-lang-row:first-of-type { border-top: 0; }
.ai-lang-name { font-weight: 600; margin: 0; }
.ai-lang-tag { font-size: .75rem; color: var(--bs-secondary-color, #6c757d); font-family: ui-monospace, monospace; }
.ai-lang-add { display: grid; grid-template-columns: repeat(auto-fit, minmax(110px, 1fr)); gap: 8px; margin-top: 10px; }
.ai-empty { margin-top: 12px; padding: 14px; text-align: center; font-size: .86rem; color: var(--bs-secondary-color, #6c757d); border: 1px dashed var(--bs-border-color, #dee2e6); border-radius: 12px; }
.gs-pill.warn { background: rgba(245, 158, 11, .16); color: #b45309; }
@media (max-width: 575.98px) { .ai-svc-tools { margin-left: 0; width: 100%; } }
</style>
