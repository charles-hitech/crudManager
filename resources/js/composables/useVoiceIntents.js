// Pure helpers for the SyncCare Agent: what the user asked for, how each report is shown (a card for the
// chat, a short sentence for the voice) and which speech voice to use. No Vue and no network in here.
import { normalize, parseAnalyticsPhrase } from '@/composables/useVoiceMenuNav.js';

// ---------------------------------------------------------------- intents
const OPEN_VERB = /^(open|go to|goto|show me|take me|navigate|launch|switch to)\b/;
const TELL_VERB = /\b(tell|what|what's|whats|how|read|say|summary|summarize|summarise|explain|about|report on|give me|status of)\b/;

// Cron-job and condition questions: only phrases that ask something (a bare "cron jobs" is still the menu name).
const CRON_WORDS = /\b(cron|crons|cronjob|cronjobs|scheduled jobs?|scheduler)\b/;
const CRON_OFF = /\b(off|disabled|disable|stopped|paused|inactive|not running|turned off|switched off|not active)\b/;
const CRON_ON = /\b(active|running|on|enabled|working|turned on|switched on)\b/;
const ASKING = /\b(which|what|whats|list|show|why|how many|any|are|is|tell|read|status|have|there|do we|set)\b/;
const CONDITION_WORDS = /\b(conditions?|filters?)\b/;
const CONDITION_CONTEXT = /\b(push|pull|pushes|pulls|pushing|pulling|shopify|erply|sync|which|what|whats|list|show|any|how many|tell|read|have|set)\b/;

// "How does X work": an explanation question about a setting or process (not a status question like "which cron jobs are off").
const HOW_WORKS = /\b(how (does|do|did|to)|explain|works?|working of|process of|the process)\b/;
const GUIDE_TOPICS = /\b(security|secure|two factor|2fa|authenticator|master pin|pin|ip restriction|ip whitelist|whitelist|rate limits?|throttle|login limits?|login security|encryption|encrypt|data protection|scan|backup|backups|features?|settings?|realtime|socket|live updates?|voice agent|push|pull|erply pull|shopify push|cron|cron jobs?|scheduler|conditions?|sync records?|sync history)\b/;

// Summary questions about the Security scan / System Monitor (a bare "security" or "system monitor" is still the menu name).
const SUMMARY_WORDS = /\b(summary|summari[sz]e|status|health|healthy|report|result|results|overview|findings?|alerts?|threats?|vulnerabilit(y|ies)|safe|secure|ok|okay|problems?|issues?|check|how is|how s)\b/;
const SECURITY_WORDS = /\b(security|secure|safe|scan|threats?|vulnerabilit(y|ies)|malware|hack|hacked|tamper(ed|ing)?)\b/;
const MONITOR_WORDS = /\b(system monitor|server|monitor|system health|disk|memory|cpu|ram|uptime|scheduler|database health|db health|performance)\b/;

// Database activity: what was changed from the screens ("database activity", "who changed the database", "recent schema changes").
const DB_WORDS = /\b(database|db|schema|migrations?|tables?|sql)\b/;
const DB_ACTIVITY = /\b(activity|activities|changes?|changed|history|audit|who|recent|log|logs|did|done|dropped|deleted|truncated|failed)\b/;

// Attacks and unauthorized actions; encryption / data protection status.
const ATTACK_WORDS = /\b(attacks?|attacked|attackers?|brute ?force|unauthori[sz]ed|intruders?|intrusions?|hackers?|breach(es)?|suspicious|login attempts?|failed (logins?|sign ?ins?|attempts?)|wrong (passwords?|pins?)|locked out|lockouts?|tampered files?|changed files?|file attacks?|malware|server attacks?|rate limits?|too many requests|floods?|flooding|ddos|spam(ming)?)\b/;
const PROTECT_WORDS = /\b(encrypt(ed|ion)?|data protection|protected columns?|column (values?|data)|sensitive (data|columns?)|plain ?text|exposed (data|columns?))\b/;
const PROTECT_ASK = /\b(summary|summari[sz]e|status|which|what|how many|any|are|is|report|exposed|check|list|show)\b/;

/** @returns {'help'|'overview'|'daily'|'companies'|'analytics'|'issues'|'cron'|'conditions'|'guide'|'security'|'monitor'|'database'|'attacks'|'protection'|null} */
export function detectIntent(text) {
    const q = normalize(text);
    if (!q) return null;
    if (/^(help|what can you do|commands)\b/.test(q)) return 'help';
    if (OPEN_VERB.test(q)) return null; // "open ..." is a menu request
    if (HOW_WORKS.test(q) && GUIDE_TOPICS.test(q)) return 'guide';
    if (/^(project |app |system )?(features?|feature settings?|project features?|project feature settings?)$/.test(q)) return 'guide'; // a bare "feature"
    if (/^(column |data )?(encryption|encrypted columns?|encrypted data)$/.test(q)) return 'protection'; // a bare "encryption"
    if (ATTACK_WORDS.test(q)) return 'attacks';
    if (PROTECT_WORDS.test(q) && PROTECT_ASK.test(q)) return 'protection';
    if (DB_WORDS.test(q) && DB_ACTIVITY.test(q)) return 'database';
    if (SECURITY_WORDS.test(q) && SUMMARY_WORDS.test(q)) return 'security';
    if (MONITOR_WORDS.test(q) && (SUMMARY_WORDS.test(q) || /\bhow is\b/.test(q))) return 'monitor';

    if (CRON_WORDS.test(q) && (CRON_OFF.test(q) || CRON_ON.test(q) || ASKING.test(q))) return 'cron';
    if (CONDITION_WORDS.test(q) && CONDITION_CONTEXT.test(q)) return 'conditions';
    if (/\b(company wise|companywise|by company|per company|each company|all companies|every company|company report|companies report)\b/.test(q)) return 'companies';
    if (/\b(project overview|overview|whole project|entire project|full project|everything|whole system|how is the system|system status|project summary|project status)\b/.test(q)) return 'overview';
    if (/\b(daily|today s|todays|today summary|summary of today|daily summary|daily report|day summary)\b/.test(q) || /^today\b/.test(q)) return 'daily';
    if ((/\banalytic(s)?\b|\breport\b/.test(q)) && TELL_VERB.test(q)) return 'analytics';

    // A period in the phrase is enough: "report for 3 dec" -> analytics, "sync summary yesterday" -> daily summary.
    if (parseAnalyticsPhrase(text).range) {
        if (/\banalytic(s)?\b|\breport\b/.test(q)) return 'analytics';
        if (/\bsummary\b|\bsyncs?\b/.test(q)) return 'daily';
    }

    return null;
}

/** Query params for the cron / conditions questions: "cron jobs that are off" -> {state:'off'}, "erply pull conditions" -> {kind:'pull', source:'erply'}. */
export function phraseParams(intent, text) {
    const q = normalize(text);
    if (intent === 'cron') return CRON_OFF.test(q) ? { state: 'off' } : CRON_ON.test(q) ? { state: 'active' } : {};
    if (intent === 'conditions') {
        const out = {};
        const pull = /\b(pull|pulls|pulling|pulled)\b/.test(q);
        const push = /\b(push|pushes|pushing|pushed)\b/.test(q);
        if (pull !== push) out.kind = pull ? 'pull' : 'push';
        const shop = /\bshopify\b/.test(q);
        const erp = /\berply\b/.test(q);
        if (shop !== erp) out.source = shop ? 'shopify' : 'erply';

        return out;
    }

    return {};
}

export const isOpenVerb = (text) => OPEN_VERB.test(normalize(text));

// ---------------------------------------------------------------- small formatters
const plural = (n, word) => `${n} ${word}${n === 1 ? '' : 's'}`;
const pct = (n, total) => (total ? Math.round((n / total) * 100) : 0);
const label = (s) => String(s ?? '').replace(/_/g, ' ');
const cap = (s) => label(s).replace(/\b\w/g, (c) => c.toUpperCase());

/** "12 min ago" / "3 h ago" / date, from a "YYYY-MM-DD HH:mm:ss" server time. */
export function ago(value) {
    if (!value) return 'never';
    const t = new Date(String(value).replace(' ', 'T'));
    if (Number.isNaN(t.getTime())) return String(value);
    const min = Math.round((Date.now() - t.getTime()) / 60000);
    if (min < 1) return 'just now';
    if (min < 60) return `${min} min ago`;
    if (min < 1440) return `${Math.round(min / 60)} h ago`;

    return t.toLocaleString('en-US', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
}

/** "in the last 24 hours" / "in the period from 1 Nov to 15 Nov" / "in yesterday" is wrong, so today and yesterday take no "the". */
const inLabel = (l) => (['today', 'yesterday'].includes(l) || String(l).startsWith('the ') ? l : 'the ' + l);
const onLabel = (l) => (['today', 'yesterday'].includes(l) ? l : `in ${inLabel(l)}`);
const upper = (s) => s.charAt(0).toUpperCase() + s.slice(1);

/** Demo numbers must never be mistaken for live ones: the card shows the mode, and demo data is also said aloud. */
const demoNote = (d) => (d?.mode === 'demo' ? ' This is demo data.' : '');

const counts = (c) => `${c.total} runs · ${c.success} ok · ${c.failed} failed`;
const tone = (c) => (c.failed ? 'bad' : c.total ? 'ok' : '');

function change(now, before) {
    if (!before) return now ? 'new activity' : 'no change';
    const d = Math.round(((now - before) / before) * 100);

    return d === 0 ? 'same as before' : `${Math.abs(d)}% ${d > 0 ? 'more' : 'fewer'}`;
}

/** What the card's filter bar edits: the report kind plus module / range / dates (YYYY-MM-DD). */
const filterOf = (kind, f = {}) => ({ kind, module: f.module ?? 'all', range: f.range ?? 'default', from: f.from ?? '', to: f.to ?? '', key: f.key ?? '' });

// ---------------------------------------------------------------- reports: { card, speech }
export function overviewReport(d) {
    const sel = d.selected;
    const rows = [];
    rows.push({ k: 'Company', v: `${d.company ?? 'Current company'} (${d.mode} mode)` });
    const conn = [];
    if (d.connections.erply !== null) conn.push(`ERPLY ${d.connections.erply ? 'connected' : 'not connected'}`);
    if (d.connections.shopify !== null) conn.push(`Shopify ${d.connections.shopify ? 'connected' : 'not connected'}`);
    if (conn.length) rows.push({ k: 'Connections', v: conn.join(' · '), tone: Object.values(d.connections).includes(false) ? 'warn' : 'ok' });
    if (sel) {
        rows.push({ k: 'Period', v: sel.filter.label });
        rows.push({ k: 'Runs', v: `${counts(sel.now)} · ${pct(sel.now.success, sel.now.total)}% success`, tone: tone(sel.now) });
        rows.push({ k: 'Vs previous', v: `${sel.previous.total} runs (${change(sel.now.total, sel.previous.total)})` });
        if (sel.now.pending) rows.push({ k: 'Pending', v: String(sel.now.pending), tone: 'warn' });
    } else {
        rows.push({ k: 'Today', v: counts(d.today), tone: tone(d.today) });
        rows.push({ k: 'Yesterday', v: counts(d.yesterday), tone: '' });
        rows.push({ k: 'Last 7 days', v: `${counts(d.week)} · ${pct(d.week.success, d.week.total)}% success`, tone: '' });
        if (d.today.pending) rows.push({ k: 'Pending', v: `${d.today.pending} today`, tone: 'warn' });
    }
    rows.push({ k: 'Last sync', v: ago(d.lastSyncAt) });
    if (d.topError) rows.push({ k: 'Top error today', v: `${cap(d.topError.entity)}: ${d.topError.message || 'no message'} (${d.topError.count}x)`, tone: 'bad' });

    let shopifyLine = null;
    if (d.shopify) {
        const t = d.shopify.totals;
        rows.push({ k: 'Shopify push', v: `${t.synced} synced · ${t.pending} pending · ${t.failed} failed of ${t.total}`, tone: t.failed ? 'bad' : t.pending ? 'warn' : 'ok' });
        const attention = d.shopify.entities.filter((e) => e.failed || e.pending).slice(0, 4);
        if (attention.length) rows.push({ k: 'Needs attention', v: attention.map((e) => `${e.label} ${e.failed ? e.failed + ' failed' : ''}${e.failed && e.pending ? ', ' : ''}${e.pending ? e.pending + ' pending' : ''}`).join(' · '), tone: 'warn' });
        shopifyLine = t.failed || t.pending ? `Shopify has ${t.pending} pending and ${t.failed} failed.` : 'Shopify push is up to date.';
    }
    rows.push({ k: 'Cron jobs', v: d.cron.count ? `${plural(d.cron.count, 'job')} failing: ${d.cron.jobs.slice(0, 3).join(', ')}` : 'All running fine', tone: d.cron.count ? 'bad' : 'ok' });

    let speech = `Overview for ${d.company ?? 'your company'}. `;
    if (sel) {
        speech += sel.now.total ? `${upper(onLabel(sel.filter.label))} there were ${plural(sel.now.total, 'sync run')}, ${sel.now.failed} failed, a ${pct(sel.now.success, sel.now.total)} percent success rate. ` : `There were no syncs ${onLabel(sel.filter.label)}. `;
    } else {
        speech += d.today.total ? `Today there were ${plural(d.today.total, 'sync run')}, ${d.today.failed} failed. ` : 'No syncs have run today. ';
        speech += `Over the last 7 days the success rate was ${pct(d.week.success, d.week.total)} percent. `;
    }
    if (shopifyLine) speech += `${shopifyLine} `;
    speech += d.cron.count ? `${plural(d.cron.count, 'cron job')} ${d.cron.count === 1 ? 'needs' : 'need'} attention.` : 'All cron jobs are fine.';

    return { card: { title: 'Project overview', mode: d.mode, filter: filterOf('overview', sel?.filter), rows }, speech: speech + demoNote(d) };
}

export function dailyReport(d) {
    const n = d.now;
    const f = d.filter;
    const isToday = f.range === 'today';
    const vsWhat = isToday ? 'Vs yesterday' : f.range === 'yesterday' ? 'Vs the day before' : 'Vs previous period';
    const vsNote = isToday ? ' by this time' : '';
    const rows = [
        { k: 'Period', v: `${upper(f.label)} · ${d.date}` },
        { k: isToday ? 'Today so far' : 'Runs', v: `${counts(n)} · ${pct(n.success, n.total)}% success`, tone: tone(n) },
        { k: vsWhat, v: `${d.previous.total} runs${vsNote} (${change(n.total, d.previous.total)})`, tone: '' },
    ];
    if (n.pending) rows.push({ k: 'Pending', v: String(n.pending), tone: 'warn' });
    if (n.retried) rows.push({ k: 'Retried', v: String(n.retried), tone: 'warn' });
    if (d.modules.erply.total || d.modules.shopify.total) {
        rows.push({ k: 'ERPLY', v: `${d.modules.erply.total} runs · ${d.modules.erply.failed} failed`, tone: d.modules.erply.failed ? 'bad' : '' });
        rows.push({ k: 'Shopify', v: `${d.modules.shopify.total} runs · ${d.modules.shopify.failed} failed`, tone: d.modules.shopify.failed ? 'bad' : '' });
    }
    if (d.entities.length) rows.push({ k: 'Busiest entities', v: d.entities.slice(0, 4).map((e) => `${cap(e.entity)} ${e.total}`).join(' · ') });
    d.topErrors.forEach((e, i) => rows.push({ k: i === 0 ? 'Top errors' : '', v: `${cap(e.entity)}: ${e.message || 'no message'} (${e.count}x)`, tone: 'bad' }));
    if (d.busiest) rows.push({ k: 'Busiest hour', v: `${d.busiest.title} (${d.busiest.total})` });
    rows.push({ k: 'Last sync', v: ago(d.lastSyncAt) });

    const forModule = f.module === 'all' ? '' : ` for ${MODULE_NAME[f.module]}`;
    let speech;
    if (!n.total) speech = isToday ? `Nothing has synced${forModule} today yet.` : `There were no syncs${forModule} ${onLabel(f.label)}.`;
    else {
        speech = `${isToday ? 'Today so far' : upper(onLabel(f.label))}${forModule} there were ${plural(n.total, 'sync run')}: ${n.success} succeeded and ${n.failed} failed, compared with ${d.previous.total} ${isToday ? 'by this time yesterday' : 'in the period before'}. `;
        // The error text stays in the card; only the entity is spoken (it can contain names or numbers).
        speech += d.topErrors.length ? `The main issue is in ${label(d.topErrors[0].entity)}, ${plural(d.topErrors[0].count, 'failure')}.` : 'There are no failures.';
    }

    return { card: { title: 'Daily sync summary', mode: d.mode, filter: filterOf('daily', f), rows }, speech: speech + demoNote(d) };
}

export function companiesReport(d) {
    const head = ['Company', 'Runs', 'Failed', 'Rate', 'ERPLY', 'Shopify'];
    const table = d.rows.map((r) => ({
        cells: [r.name, r.all.total, r.all.failed, r.all.total ? pct(r.all.success, r.all.total) + '%' : '–', r.erply.total, r.shopify.total],
        tone: r.error ? 'warn' : r.all.failed ? 'bad' : '',
    }));
    const t = d.totals;
    const forModule = d.filter.module === 'all' ? '' : ` · ${MODULE_NAME[d.filter.module]} only`;
    const note = `${plural(d.rows.length, 'company')} · ${counts(t)} · ${d.label}${forModule}`;
    const when = onLabel(d.label);

    let speech;
    if (!d.rows.length) speech = 'I could not find any company for you.';
    else if (!t.total) speech = `There was no sync activity ${when} for ${d.rows.length === 1 ? d.rows[0].name : `${d.rows.length} companies`}.`;
    else {
        const worst = d.rows[0];
        speech = d.rows.length === 1
            ? `${worst.name} had ${plural(t.total, 'sync run')} ${when}, ${t.failed} failed.`
            : `Across ${d.rows.length} companies ${when} there were ${plural(t.total, 'sync run')}, ${t.failed} failed. ${worst.all.failed ? `${worst.name} has the most failures with ${worst.all.failed}.` : 'No company has failures.'}`;
    }

    return { card: { title: 'Company-wise report', mode: d.mode, filter: filterOf('companies', d.filter), table: { head, rows: table }, note: d.more ? `${note} · +${d.more} more companies not listed` : note }, speech: speech + demoNote(d) };
}

/** Analytics sentence from /voice/analytics (same numbers as the Analytics Report page). */
const MODULE_NAME = { erply: 'ERPLY', shopify: 'Shopify' };
export function analyticsReport(d) {
    const forModule = d.module === 'all' ? '' : ` for ${MODULE_NAME[d.module]}`;
    const n = d.now;
    const rows = [
        { k: 'Period', v: `${upper(d.label)}${forModule}` },
        { k: 'Runs', v: counts(n), tone: tone(n) },
        { k: 'Success rate', v: `${pct(n.success, n.total)}%`, tone: n.total && pct(n.success, n.total) < 90 ? 'warn' : 'ok' },
    ];
    if (d.previous.total) rows.push({ k: 'Vs previous period', v: `${d.previous.total} runs (${change(n.total, d.previous.total)})` });
    if (d.modules) rows.push({ k: 'By module', v: `ERPLY ${d.modules.erply.total} · Shopify ${d.modules.shopify.total}` });
    if (n.pending) rows.push({ k: 'Pending', v: String(n.pending), tone: 'warn' });
    if (d.topError) rows.push({ k: 'Top error', v: `${cap(d.topError.entity)}: ${d.topError.message || 'no message'} (${d.topError.count}x)`, tone: 'bad' });
    if (d.busiest) rows.push({ k: 'Busiest', v: d.busiest.title });

    let speech;
    if (!n.total) speech = `There were no sync runs${forModule} ${onLabel(d.label)}.`;
    else {
        speech = `${upper(onLabel(d.label))}${forModule}, there were ${plural(n.total, 'sync run')}: ${n.success} succeeded and ${n.failed} failed, a ${pct(n.success, n.total)} percent success rate. `;
        if (d.previous.total) speech += `That is ${change(n.total, d.previous.total)} runs than the previous period. `;
        speech += d.topError ? `The most common error is in ${label(d.topError.entity)}, ${plural(d.topError.count, 'time')}.` : n.failed ? '' : 'There are no failures.';
    }

    return { card: { title: 'Analytics report', mode: d.mode, filter: filterOf('analytics', d.filter), rows }, speech: speech.trim() + demoNote(d) };
}
/**
 * Sync / failure summary of one menu (/voice/menu). Returns `card: null` for menus that are not about syncing
 * (Settings, Users, ...): the agent then only says "Opening X.".
 */
export function menuReport(d) {
    const m = d.menu;
    const s = d.sync;
    const sh = d.shopify;
    if (!s && !sh) return { card: null, speech: '' };

    const f = d.filter;
    const rows = [{ k: 'Menu', v: `${m.label} · ${m.section}` }, { k: 'Period', v: upper(f.label) }];
    let speech = `${m.label}`;

    if (s) {
        const n = s.now;
        rows.push({ k: 'Runs', v: n.total ? `${counts(n)} · ${pct(n.success, n.total)}% success` : 'No sync runs recorded', tone: tone(n) });
        if (s.previous.total || n.total) rows.push({ k: 'Vs previous', v: `${s.previous.total} runs (${change(n.total, s.previous.total)})` });
        if (n.pending) rows.push({ k: 'Pending', v: String(n.pending), tone: 'warn' });
        if (n.retried) rows.push({ k: 'Retried', v: String(n.retried), tone: 'warn' });
        rows.push({ k: 'Last sync', v: ago(s.lastSyncAt) });
        if (n.total && !s.topFailures.length) rows.push({ k: 'Failures', v: 'None', tone: 'ok' });
        s.topFailures.forEach((x, i) => rows.push({ k: i === 0 ? 'Top failures' : '', v: `${x.count}× ${x.message || 'no message'}${x.ids.length ? ` (${x.ids.join(', ')})` : ''}`, tone: 'bad' }));
        s.recentFailures.forEach((x, i) => rows.push({ k: i === 0 ? 'Recent' : '', v: `${ago(x.at)} · ${x.record || '—'} · ${x.message || 'no message'}${x.retries ? ` · ${x.retries} retries` : ''}`, tone: 'bad' }));

        speech += n.total
            ? `, ${onLabel(f.label)}: ${plural(n.total, 'sync run')}, ${n.failed} failed${n.pending ? `, ${n.pending} pending` : ''}. `
            : `: no syncs ${onLabel(f.label)}. `;
        if (s.topFailures.length) speech += `The main issue is in ${label(s.topFailures[0].entity)}, ${plural(s.topFailures[0].count, 'failure')}. `;
        else if (n.total) speech += 'No failures. ';
        if (s.lastSyncAt) speech += `Last sync ${ago(s.lastSyncAt)}. `;
    }
    if (sh) {
        const t = sh.totals;
        rows.push({ k: sh.label, v: `${t.synced} synced · ${t.pending} pending · ${t.failed} failed of ${t.total}`, tone: t.failed ? 'bad' : t.pending ? 'warn' : 'ok' });
        if (sh.attention.length) rows.push({ k: 'Needs attention', v: sh.attention.map((e) => `${e.label} ${e.failed} failed, ${e.pending} pending`).join(' · '), tone: 'warn' });
        if (t.failed) rows.push({ k: '', v: `Open ${m.label} to see the failed records.`, tone: '' });
        speech += s ? '' : ': ';
        speech += t.failed || t.pending ? `${t.pending} pending and ${t.failed} failed of ${t.total}. ` : (t.total ? 'Up to date. ' : 'nothing to push. ');
    }

    return { card: { title: `${m.label} sync summary`, mode: d.mode, filter: filterOf('menu', { ...f, key: m.key }), rows }, speech: speech.trim() + demoNote(d) };
}

// ---------------------------------------------------------------- speech
/** Spoken text reads better without symbols; Chrome also cuts long utterances, so we speak sentence by sentence. */
export function speechChunks(text) {
    const clean = String(text)
        .replace(/%/g, ' percent')
        .replace(/·/g, ',')
        .replace(/(\d)x\b/g, '$1 times')
        .replace(/\s+/g, ' ')
        .trim();
    const parts = clean.match(/[^.!?]+[.!?]*/g) ?? [clean];

    return parts.map((p) => p.trim()).filter(Boolean);
}

const FEMALE = /female|aria|jenny|zira|hazel|susan|libby|sonia|michelle|emma|ava|allison|joanna|samantha|karen|moira|tessa|victoria|serena|fiona|catherine|kate/i;
const MALE = /\bmale\b|david|mark|guy|ryan|george|daniel|alex|fred|oliver|thomas|james|brian|eric|roger/i;

/**
 * Browsers expose no gender, so voices are matched by their usual names. Natural / online / Google voices first,
 * then US, UK and AU English, then any English voice; undefined when the browser has no English voice at all.
 */
export function pickVoice(voices, gender = 'female', { phone = false, lang = 'en-US' } = {}) {
    const base = String(lang || 'en-US').toLowerCase().split(/[-_]/)[0];
    const english = voices.filter((v) => String(v.lang || '').replace('_', '-').toLowerCase().split('-')[0] === base);
    if (!english.length) return undefined;

    const want = gender === 'male' ? MALE : FEMALE;
    const avoid = gender === 'male' ? FEMALE : MALE;
    const score = (v) => {
        let s = 0;
        if (want.test(v.name)) s += 100;
        if (avoid.test(v.name) && !want.test(v.name)) s -= 100;
        // Phones: a voice stored on the device always plays; network voices ("Google", "online") often stay silent there.
        if (phone) s += v.localService ? 60 : -20;
        else {
            if (/natural|online/i.test(v.name)) s += 30;
            if (/google/i.test(v.name)) s += 15;
        }
        const vl = v.lang.replace('_', '-').toLowerCase();
        if (vl === String(lang || 'en-US').toLowerCase().replace('_', '-')) s += 10; // the exact region asked for
        else if (base === 'en' && (vl === 'en-gb' || vl === 'en-au')) s += 6;

        return s;
    };

    return [...english].sort((a, b) => score(b) - score(a))[0];
}

/** Does this device have any speech voice for the language (a BCP-47 tag such as "ne-NP")? */
export function hasVoiceFor(voices, lang) {
    const base = String(lang || '').toLowerCase().split(/[-_]/)[0];

    return voices.some((v) => String(v.lang || '').replace('_', '-').toLowerCase().split('-')[0] === base);
}

// ---------------------------------------------------------------- voice privacy (differs per browser)
/** Which browser is this? Order matters: Edge, Opera and Samsung also say "Chrome" in their user agent. */
export function detectBrowser(ua = '', brave = false) {
    if (brave) return 'Brave';
    if (/Edg(e|A|iOS)?\//.test(ua)) return 'Edge';
    if (/OPR\/|Opera/.test(ua)) return 'Opera';
    if (/SamsungBrowser/.test(ua)) return 'Samsung Internet';
    if (/Firefox\/|FxiOS/.test(ua)) return 'Firefox';
    if (/Chrome\/|CriOS/.test(ua)) return 'Chrome';
    if (/Safari\//.test(ua)) return 'Safari';

    return 'your browser';
}

/**
 * What happens to the microphone audio and to the spoken replies in THIS browser, in plain words.
 * @param {{ userAgent?: string, brave?: boolean, canListen: boolean, canSpeak: boolean, voice?: {name: string, localService?: boolean} }} o
 * @returns {{ browser: string, listen: string, speak: string, typing: string }}
 */
export function voicePrivacy({ userAgent = '', brave = false, canListen, canSpeak, voice }) {
    const browser = detectBrowser(userAgent, brave);
    const typing = 'Typing needs no speech service at all.';
    const notStored = 'The app itself never stores or uploads your audio.';

    let listen;
    if (!canListen) {
        listen = browser === 'Firefox'
            ? 'Firefox has no speech recognition, so the microphone button is off. Type your questions; replies can still be spoken.'
            : browser === 'Brave'
                ? 'Brave blocks the browser speech service by default, so the microphone button is off. Type your questions instead.'
                : `${browser === 'your browser' ? 'This browser' : browser} has no speech recognition, so the microphone button is off. Type your questions instead.`;
    } else if (browser === 'Edge') {
        listen = `Microphone audio is sent to Microsoft's online speech service to turn it into text. ${notStored}`;
    } else if (browser === 'Safari') {
        listen = `Microphone audio is handled by Apple's speech recognition, on your device or on Apple's servers depending on your Siri & Dictation settings. ${notStored}`;
    } else if (browser === 'Opera' || browser === 'Samsung Internet' || browser === 'Chrome') {
        listen = `Microphone audio is sent to Google's speech service to turn it into text. ${notStored}`;
    } else {
        listen = `Microphone audio is sent to your browser's speech service to turn it into text. ${notStored}`;
    }

    let speak;
    if (!canSpeak) speak = 'This browser cannot speak replies, so you will only read them.';
    else if (voice && voice.localService === false) speak = `The voice "${voice.name}" is an online voice: the text of each reply is sent to its provider to be spoken. Choose an offline voice in your system settings for fully on-device speech.`;
    else if (voice && voice.localService === true) speak = `Replies are spoken by "${voice.name}", a voice on your device. Nothing is sent anywhere. Only a short summary is spoken; error texts stay on screen.`;
    else speak = 'Replies are spoken by your browser\'s voices. Only a short summary is spoken; error texts stay on screen.';

    if (canSpeak && /Android|iPhone|iPad|iPod/i.test(userAgent)) speak += ' On a phone, turn the media volume up; an iPhone\'s silent switch also mutes spoken replies.';

    return { browser, listen, speak, typing };
}
// ---------------------------------------------------------------- cron jobs and conditions
/** Cron jobs from /voice/cron: which run, which are off and why (state = active | off | all, applied here so one cached report serves all). */
export function cronReport(d, state = 'all') {
    const showActive = state !== 'off';
    const showOff = state !== 'active';
    const rows = [];
    rows.push({ k: 'Cron jobs', v: `${d.active_count} active · ${d.off_count} off` + (d.hidden_count ? ` · ${d.hidden_count} hidden` : ''), tone: d.off_count ? 'warn' : 'ok' });
    if (d.failing.length) rows.push({ k: 'Failing', v: d.failing.slice(0, 4).join(', '), tone: 'bad' });
    const table = { head: ['Job', 'State', 'Detail'], rows: [] };
    if (showActive) d.active.forEach((j) => table.rows.push({ cells: [j.label, 'Active', `${j.schedule}${j.last_ago ? ' · last ' + j.last_ago : ''}`], tone: j.last_ok === false ? 'bad' : 'ok' }));
    if (showOff) d.off.forEach((j) => table.rows.push({ cells: [j.label, 'Off', j.reason], tone: 'warn' }));
    const listed = (showActive ? d.active.length : 0) + (showOff ? d.off.length : 0);
    const total = (showActive ? d.active_count : 0) + (showOff ? d.off_count : 0);
    const note = (listed < total ? `Showing ${listed} of ${total}. ` : '') + (d.hidden_count ? `${plural(d.hidden_count, 'job')} hidden by switches or missing integrations (not scheduled).` : '');

    const names = (list) => list.slice(0, 5).map((j) => j.label).join(', ') + (list.length > 5 ? `, and ${list.length - 5} more` : '');
    let speech;
    if (!d.total) speech = 'There are no cron jobs for this company.';
    else if (state === 'off') {
        speech = d.off_count
            ? `${plural(d.off_count, 'cron job')} ${d.off_count === 1 ? 'is' : 'are'} off: ${d.off.slice(0, 4).map((j) => `${j.label} (${j.reason})`).join('; ')}${d.off_count > 4 ? `, and ${d.off_count - 4} more` : ''}.`
            : 'No cron job is off. All of them are active.';
    } else if (state === 'active') {
        speech = d.active_count ? `${plural(d.active_count, 'cron job')} ${d.active_count === 1 ? 'is' : 'are'} active: ${names(d.active)}.` : 'No cron job is active right now.';
    } else {
        speech = `${plural(d.active_count, 'cron job')} ${d.active_count === 1 ? 'is' : 'are'} active and ${d.off_count} ${d.off_count === 1 ? 'is' : 'are'} off.`;
        if (d.off_count) speech += ` Off: ${names(d.off)}.`;
    }
    if (d.failing.length) speech += ` ${plural(d.failing.length, 'job')} ${d.failing.length === 1 ? 'has' : 'have'} errors: ${d.failing.slice(0, 3).join(', ')}.`;

    return { card: { title: state === 'off' ? 'Cron jobs that are off' : state === 'active' ? 'Active cron jobs' : 'Cron jobs', mode: d.mode, rows, table, note }, speech: speech + demoNote(d) };
}

const SCAN_STATUS = { ok: ['All clear', 'ok'], warning: ['Warnings', 'warn'], danger: ['Danger', 'bad'], compromised: ['Possible compromise', 'bad'] };
const onOff = (v) => (v ? 'On' : 'Off');

/** Column encryption from /voice/protection: encrypted columns and the sensitive-looking ones still stored as plain text. */
export function protectionReport(d) {
    const title = 'Data protection';
    const rows = [{ k: 'Monitoring', v: onOff(d.enabled), tone: d.enabled ? 'ok' : 'warn' }];
    rows.push({ k: 'Encrypted columns', v: d.encrypted_columns ? `${d.encrypted_columns} in ${plural(d.encrypted_tables, 'table')}` : 'None yet', tone: d.encrypted_columns ? 'ok' : 'warn' });
    if (d.encrypted_list?.length) rows.push({ k: 'Examples', v: d.encrypted_list.join(', ') });
    rows.push({ k: 'Encryption key', v: d.key_set ? 'Set' : 'Missing', tone: d.key_set ? 'ok' : 'bad' });
    if (!d.enabled) return { card: { title, mode: d.mode, rows, note: 'Switch monitoring on in Data Protection to scan for sensitive columns.' }, speech: `Data protection monitoring is off. ${d.encrypted_columns} columns are encrypted.` + demoNote(d) };
    if (!d.scanned) return { card: { title, mode: d.mode, rows }, speech: `${plural(d.encrypted_columns, 'column')} ${d.encrypted_columns === 1 ? 'is' : 'are'} encrypted. The sensitive-column scan could not run.` + demoNote(d) };

    const exposed = (d.high_exposed ?? 0) + (d.medium_exposed ?? 0);
    rows.push({ k: 'Still plain text', v: exposed ? `${d.high_exposed} high risk · ${d.medium_exposed} medium risk` : 'None found', tone: d.high_exposed ? 'bad' : exposed ? 'warn' : 'ok' });
    const table = d.exposed?.length ? { head: ['Column', 'Type', 'Risk'], rows: d.exposed.map((e) => ({ cells: [e.column, cap(e.kind || '-'), cap(e.risk)], tone: e.risk === 'high' ? 'bad' : 'warn' })) } : null;

    let speech = `${plural(d.encrypted_columns, 'column')} ${d.encrypted_columns === 1 ? 'is' : 'are'} encrypted in ${plural(d.encrypted_tables, 'table')}. `;
    speech += exposed ? `${plural(exposed, 'sensitive column')} ${exposed === 1 ? 'is' : 'are'} still stored as plain text, ${d.high_exposed} of them high risk. Open Data Protection to encrypt them.` : 'No sensitive column is stored as plain text.';

    return { card: { title, mode: d.mode, rows, table, note: table ? 'Column names only; no stored value is shown here.' : undefined }, speech: speech + demoNote(d) };
}

const ATTACK_ROWS = [
    ['failed', 'Wrong sign-in attempts', 'Wrong password, unknown user or wrong code'],
    ['locked', 'Sign-in lockouts', 'IP blocked after too many wrong passwords'],
    ['refused', 'Attempts while locked', 'Tried again from a locked IP'],
    ['ip_blocked', 'Blocked by IP whitelist', 'Right user, not an allowed IP'],
    ['twofa', 'Two-factor lockouts', 'Too many wrong codes'],
    ['pin', 'Wrong master PIN', 'On a protected action'],
    ['unauthorized', 'Reported as not me', 'A user reported a sign-in'],
    ['rate', 'Request floods', 'Blocked by a rate limit'],
];
const SCAN_TYPE = { integrity: 'Changed files', code: 'Suspicious code in files', sast: 'Risky code patterns', config: 'Server configuration', website: 'Website exposure', database: 'Database settings', package: 'Vulnerable packages', packages: 'Vulnerable packages' };

/** Unauthorized actions, sign-in attacks and file / server findings from /voice/attacks. */
export function attacksReport(d) {
    const title = 'Attacks and sign-ins';
    const rows = [{ k: 'Period', v: upper(d.label) }];
    rows.push({ k: 'Suspicious events', v: d.total ? String(d.total) : 'None', tone: d.total ? 'warn' : 'ok' });
    ATTACK_ROWS.filter(([k]) => d.counts[k]).forEach(([k, name]) => rows.push({ k: name, v: `${d.counts[k]} · last ${d.last[k]}`, tone: ['locked', 'twofa', 'pin', 'unauthorized'].includes(k) ? 'bad' : 'warn' }));
    if (d.unknown?.count) rows.push({ k: 'Unknown-user attempts', v: `${d.unknown.count} from ${plural(d.unknown.ips, 'IP')}${d.unknown.names?.length ? ` · tried: ${d.unknown.names.slice(0, 4).join(', ')}` : ''}`, tone: 'bad' });
    if (d.top_ip) rows.push({ k: 'Busiest IP', v: `${d.top_ip.ip} (${d.top_ip.count} events)` });

    const s = d.scan;
    const types = s ? Object.entries(s.types ?? {}) : [];
    const fileTypes = types.filter(([t]) => ['integrity', 'code', 'sast'].includes(t));
    const serverTypes = types.filter(([t]) => !['integrity', 'code', 'sast'].includes(t));
    const line = (list) => list.map(([t, v]) => `${SCAN_TYPE[t] ?? cap(t)} ${v.count}${v.serious ? ` (${v.serious} serious)` : ''}`).join(' · ');
    if (s) {
        rows.push({ k: 'Files (last scan)', v: fileTypes.length ? `${line(fileTypes)}` : 'No file problems', tone: fileTypes.some(([, v]) => v.serious) ? 'bad' : fileTypes.length ? 'warn' : 'ok' });
        rows.push({ k: 'Server (last scan)', v: serverTypes.length ? line(serverTypes) : 'No server problems', tone: serverTypes.some(([, v]) => v.serious) ? 'bad' : serverTypes.length ? 'warn' : 'ok' });
        rows.push({ k: 'Scan', v: `${upper(String(s.status))} · ${s.ago ?? 'unknown'}` });
    } else {
        rows.push({ k: 'File and server scan', v: 'Never run', tone: 'warn' });
    }
    const table = d.recent?.length ? { head: ['When', 'What'], rows: d.recent.map((r) => ({ cells: [r.ago, r.what], tone: 'warn' })) } : null;

    let speech = d.total ? `${upper(onLabel(d.label))} there ${d.total === 1 ? 'was' : 'were'} ${plural(d.total, 'suspicious sign-in event')}. ` : `No suspicious sign-in events ${onLabel(d.label)}. `;
    const bits = ATTACK_ROWS.filter(([k]) => d.counts[k]).map(([k, name]) => `${d.counts[k]} ${name.toLowerCase()}, the last ${d.last[k]}`);
    if (bits.length) speech += `${bits.slice(0, 3).join('; ')}. `;
    if (d.unknown?.count) speech += `${plural(d.unknown.count, 'attempt')} came from people who are not users of the system, from ${plural(d.unknown.ips, 'IP address')}. `;
    if (s) {
        const serious = types.reduce((n, [, v]) => n + (v.serious ?? 0), 0);
        speech += serious ? `The last file scan has ${plural(serious, 'serious finding')}${s.integrity_changed ? `, with ${plural(s.integrity_changed, 'changed file')}` : ''}.` : 'The last file scan found nothing serious.';
    } else {
        speech += 'No file scan has been run yet.';
    }

    return { card: { title, mode: d.mode, rows, table, note: 'Open Activity Logs (category auth) for every event, or Security for the file findings.' }, speech: speech.trim() + demoNote(d) };
}

/** Database work done from the UI, from /voice/database: how many changes, risky ones, who and when. */
export function databaseReport(d) {
    const title = 'Database activity';
    if (!d.total) return { card: { title, mode: d.mode, rows: [{ k: 'Period', v: upper(d.label) }, { k: 'Changes', v: 'None', tone: 'ok' }], note: 'Nothing was changed from Database Manage, Data Studio or the migrations page in this period.' }, speech: `No database changes were made from the screens ${onLabel(d.label)}.` + demoNote(d) };

    const rows = [
        { k: 'Period', v: upper(d.label) },
        { k: 'Changes', v: `${d.total}${d.capped ? '+' : ''}`, tone: '' },
        { k: 'Risky', v: d.risky ? `${d.risky} (drops, empties, deleted rows, killed processes)` : 'None', tone: d.risky ? 'warn' : 'ok' },
        { k: 'Failed', v: String(d.failed), tone: d.failed ? 'bad' : 'ok' },
    ];
    if (d.by_event.length) rows.push({ k: 'Most common', v: d.by_event.slice(0, 4).map((e) => `${e.event} ${e.count}`).join(' · ') });
    if (d.users.length) rows.push({ k: 'Done by', v: d.users.map((u) => `${u.user} (${u.count})`).join(' · ') });
    if (d.last) rows.push({ k: 'Last change', v: `${d.last.ago} by ${d.last.user}` });
    const table = { head: ['When', 'Who', 'What'], rows: d.recent.map((r) => ({ cells: [r.ago, r.user, r.what], tone: r.level === 'error' ? 'bad' : r.risky ? 'warn' : '' })) };

    let speech = `${upper(onLabel(d.label))} there ${d.total === 1 ? 'was' : 'were'} ${plural(d.total, 'database change')} from the screens. `;
    speech += d.risky ? `${plural(d.risky, 'change')} ${d.risky === 1 ? 'was' : 'were'} risky, like dropping or emptying a table or deleting rows. ` : 'None of them were risky. ';
    if (d.failed) speech += `${d.failed} failed. `;
    if (d.last) speech += `The last one was ${d.last.ago} by ${d.last.user}.`;

    return { card: { title, mode: d.mode, rows, table, note: 'Newest changes. The full trail with IP addresses is in Activity Logs.' }, speech: speech.trim() + demoNote(d) };
}

/** Security scan summary from /voice/security: last scan result, baseline and the protections that are on. */
export function securityReport(d) {
    const title = 'Security summary';
    const p = d.protect ?? {};
    const protect = [
        { k: 'Two-factor', v: p.two_factor_required ? 'Required' : p.two_factor_allowed ? 'Allowed' : 'Off', tone: p.two_factor_required ? 'ok' : '' },
        { k: 'Master PIN', v: onOff(p.master_pin_allowed), tone: '' },
        { k: 'Data Protection', v: onOff(p.data_protection), tone: p.data_protection ? 'ok' : 'warn' },
    ];
    if (!d.scanned) {
        const rows = [{ k: 'Scan', v: 'Never run', tone: 'warn' }, { k: 'Baseline', v: d.baseline === 'ok' ? 'Saved' : 'Not saved yet', tone: 'warn' }, ...protect];

        return { card: { title, mode: d.mode, rows, note: 'Open Security and run a scan to check the project files.' }, speech: `No security scan has been run yet. Open Security and run one. Data protection is ${onOff(p.data_protection).toLowerCase()}.` + demoNote(d) };
    }
    const [statusText, statusTone] = SCAN_STATUS[d.status] ?? [cap(d.status), ''];
    const c = d.counts ?? {};
    const found = ['critical', 'high', 'medium', 'low'].filter((k) => c[k]).map((k) => `${c[k]} ${k}`);
    const rows = [
        { k: 'Result', v: statusText, tone: statusTone },
        { k: 'Last scan', v: `${d.ago ?? 'unknown'}${d.stale ? ' (old, run it again)' : ''}`, tone: d.stale ? 'warn' : '' },
        { k: 'Findings', v: found.length ? found.join(' · ') : 'None', tone: found.length ? (c.critical || c.high ? 'bad' : 'warn') : 'ok' },
        { k: 'Files checked', v: String(d.files) },
        { k: 'Baseline', v: d.baseline === 'ok' ? 'Saved' : d.baseline === 'tampered' ? 'Changed, check it' : 'Not saved yet', tone: d.baseline === 'ok' ? 'ok' : 'warn' },
    ];
    if (d.integrity_changed) rows.push({ k: 'Changed files', v: String(d.integrity_changed), tone: 'bad' });
    if (d.alerts) rows.push({ k: 'Open alerts', v: String(d.alerts), tone: 'bad' });
    if (d.ignored) rows.push({ k: 'Ignored', v: String(d.ignored) });
    rows.push(...protect);
    const h = d.history ?? {};
    if (h.raised_30d !== undefined) {
        rows.push({ k: 'Alerts raised', v: `${h.raised_7d} in 7 days · ${h.raised_30d} in 30 days`, tone: h.raised_7d ? 'warn' : 'ok' });
        rows.push({ k: 'Last alert', v: h.last_ago ?? 'None in 30 days', tone: h.last_ago && d.alerts ? 'bad' : '' });
        rows.push({ k: 'Alert e-mail', v: h.email_on ? 'On (developers are e-mailed)' : 'Off (log and push only)', tone: h.email_on ? 'ok' : 'warn' });
    }
    const table = d.top?.length ? { head: ['Severity', 'Finding', 'File'], rows: d.top.map((f) => ({ cells: [cap(f.severity), cap(f.rule || f.type), f.path], tone: ['critical', 'high'].includes(f.severity) ? 'bad' : 'warn' })) } : null;

    let speech = `The last security scan ${d.ago ?? ''} says: ${statusText.toLowerCase()}. `;
    speech += found.length ? `It found ${found.join(', ')}. ` : 'It found no problems. ';
    if (d.integrity_changed) speech += `${plural(d.integrity_changed, 'file')} changed since the baseline. `;
    if (d.stale) speech += 'That scan is old, so run it again. ';
    if (d.baseline !== 'ok') speech += 'There is no saved baseline yet. ';
    if (h.raised_30d) speech += `${plural(h.raised_30d, 'alert')} ${h.raised_30d === 1 ? 'was' : 'were'} raised in the last 30 days, the last one ${h.last_ago}. `;
    else if (h.raised_30d === 0) speech += 'No security alert was raised in the last 30 days. ';

    return { card: { title, mode: d.mode, rows, table, note: table ? 'Top findings. Open Security for the full list and the options to ignore or accept them.' : undefined }, speech: speech.trim() + demoNote(d) };
}

const pctText = (v) => (v === null || v === undefined ? 'n/a' : `${Math.round(v)}%`);
const levelTone = (v, warn, bad) => (v === null || v === undefined ? '' : v >= bad ? 'bad' : v >= warn ? 'warn' : 'ok');

/** System Monitor summary from /voice/monitor: one verdict, then server, disk, memory, database, scheduler and cron. */
export function monitorReport(d) {
    const v = d.verdict ?? { level: 'ok', reasons: [] };
    const my = d.mysql;
    const rows = [
        { k: 'Overall', v: v.level === 'ok' ? 'Healthy' : v.level === 'warn' ? 'Needs attention' : 'Problem', tone: v.level === 'ok' ? 'ok' : v.level === 'warn' ? 'warn' : 'bad' },
    ];
    if (v.reasons.length) rows.push({ k: 'Why', v: upper(v.reasons.join(', ')), tone: v.level === 'bad' ? 'bad' : 'warn' });
    if (d.uptime) rows.push({ k: 'Server up for', v: d.uptime });
    rows.push({ k: 'CPU', v: pctText(d.cpu), tone: levelTone(d.cpu, 85, 90) });
    rows.push({ k: 'Memory', v: pctText(d.memory), tone: levelTone(d.memory, 85, 90) });
    rows.push({ k: 'Disk used', v: pctText(d.disk), tone: levelTone(d.disk, 80, 90) });
    if (my) {
        rows.push({ k: 'Database', v: `${my.connections ?? '?'} of ${my.max ?? '?'} connections${my.percent !== null && my.percent !== undefined ? ` (${Math.round(my.percent)}%)` : ''}`, tone: levelTone(my.percent, 75, 90) });
        rows.push({ k: 'Slow queries', v: `${my.slow ?? 0} · ${my.aborted ?? 0} aborted connections`, tone: '' });
    }
    rows.push({ k: 'Scheduler', v: d.scheduler === 'running' ? `Running (${d.scheduler_ago ?? 'just now'})` : d.scheduler === 'stopped' ? `Stopped (last ${d.scheduler_ago ?? 'unknown'})` : 'No heartbeat yet', tone: d.scheduler === 'running' ? 'ok' : d.scheduler === 'stopped' ? 'bad' : 'warn' });
    rows.push({ k: 'Cron jobs', v: d.cron_problems ? `${d.cron_problems} of ${d.cron_total} need attention: ${d.cron_names.slice(0, 4).join(', ')}` : `${d.cron_total} fine`, tone: d.cron_problems ? 'warn' : 'ok' });
    rows.push({ k: 'Security alerts', v: String(d.security_alerts ?? 0), tone: d.security_alerts ? 'bad' : 'ok' });

    let speech = v.level === 'ok' ? 'The system looks healthy. ' : `${v.level === 'bad' ? 'There is a problem' : 'The system needs attention'}: ${v.reasons.join(', ')}. `;
    speech += `CPU ${pctText(d.cpu)}, memory ${pctText(d.memory)}, disk ${pctText(d.disk)}. `;
    if (my?.percent !== null && my?.percent !== undefined) speech += `Database connections ${Math.round(my.percent)} percent. `;
    speech += d.scheduler === 'running' ? 'The scheduler is running.' : d.scheduler === 'stopped' ? 'The scheduler has stopped.' : '';

    return { card: { title: 'System Monitor summary', mode: d.mode, rows, note: 'Live numbers. Open System Monitor for charts, processes and the database tabs.' }, speech: speech.trim() + demoNote(d) };
}

/** "How does X work" from /voice/guide: the live state (rows), numbered steps and a button to the page that changes it. */
export function guideReport(d) {
    const state = (d.rows ?? []).filter((r) => r.v);
    const stateLine = state.length ? ` Right now: ${state.slice(0, 4).map((r) => `${r.k} ${String(r.v).toLowerCase()}`).join(', ')}.` : '';
    const speech = `${d.summary}${stateLine} ${d.steps.length} steps are shown on the card.`;

    return { card: { title: d.title, mode: d.mode, rows: state.length ? state : undefined, steps: d.steps, open: d.open, note: d.summary }, speech: speech + demoNote(d) };
}

const OPERATOR_WORDS = { '=': 'equals', '!=': 'is not', in: 'is one of', not_in: 'is not one of', like: 'contains', not_like: 'does not contain', '>': 'is above', '>=': 'is at least', '<': 'is below', '<=': 'is at most', is_null: 'is empty', not_null: 'is not empty' };
const ruleText = (r) => `${label(r.field)} ${OPERATOR_WORDS[r.operator] ?? r.operator}${['is_null', 'not_null'].includes(r.operator) ? '' : ' ' + r.values.join(', ') + (r.more ? ` and ${r.more} more` : '')}`;

/** Push / pull conditions from /voice/conditions. */
export function conditionsReport(d) {
    const kindText = d.kind === 'push' ? 'push ' : d.kind === 'pull' ? 'pull ' : '';
    const source = d.source === 'shopify' ? ' for Shopify' : d.source === 'erply' ? ' for ERPLY' : '';
    const title = kindText ? `${upper(kindText)}conditions` : 'Push and pull conditions';
    if (!d.available) return { card: { title, mode: d.mode, rows: [{ k: 'Status', v: 'Push and pull conditions are not set up yet.', tone: 'warn' }] }, speech: 'Push and pull conditions are not set up yet.' };
    if (!d.entities.length) return { card: { title, mode: d.mode, rows: [{ k: 'Status', v: `No ${kindText}conditions are available${source}.`, tone: '' }] }, speech: `There are no ${kindText}conditions available${source} for this company.` };

    const withRules = d.entities.filter((e) => e.active_count > 0);
    const table = {
        head: ['Where', 'Record', 'Conditions', 'Matches'],
        rows: d.entities.map((e) => ({
            cells: [e.flow, e.name, e.active_count ? e.rules.map(ruleText).join(e.logic === 'OR' ? ' OR ' : ' AND ') : 'none (everything)', e.matching !== null && e.rows !== null ? `${e.matching} of ${e.rows}` : '–'],
            tone: e.active_count ? 'ok' : '',
        })),
    };
    const note = `${withRules.length} of ${d.entities.length} ${kindText}${d.entities.length === 1 ? 'setting has' : 'settings have'} active conditions. Edit them under Settings → Push conditions (super admin).`;

    let speech;
    if (!withRules.length) speech = `No ${kindText}conditions${source} are set. Everything is ${d.kind === 'pull' ? 'pulled' : d.kind === 'push' ? 'pushed' : 'pushed or pulled'}.`;
    else {
        const parts = withRules.slice(0, 4).map((e) => `${e.name}, ${e.flow}: ${e.rules.map(ruleText).join(e.logic === 'OR' ? ' or ' : ' and ')}${e.matching !== null && e.rows !== null ? `, matching ${e.matching} of ${e.rows}` : ''}`);
        speech = `${plural(withRules.length, 'place')} ${withRules.length === 1 ? 'has' : 'have'} ${kindText}conditions${source}. ${parts.join('. ')}.${withRules.length > 4 ? ` And ${withRules.length - 4} more.` : ''} ${d.without_conditions} ${d.without_conditions === 1 ? 'has' : 'have'} none.`;
    }

    return { card: { title, mode: d.mode, table, note }, speech: speech + demoNote(d) };
}
