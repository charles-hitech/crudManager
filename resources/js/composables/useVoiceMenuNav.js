// Matches spoken / typed text to a sidebar menu so the SyncCare Agent can open that menu's page. The menu list is
// page.props.nav.sections, already filtered by role and company, so a menu the user cannot see can never be
// opened by voice, and any menu added later is searchable immediately (the index is rebuilt from the nav).
//
// Search looks at the menu name first, then its description, section and route words. What the user opens often,
// and phrases they taught the agent (aliases), are passed in as `learn` and only ever boost relevant results.

/** Words that carry no meaning for finding a menu. */
const FILLER = new Set([
    'open', 'go', 'to', 'show', 'me', 'take', 'the', 'page', 'menu', 'please', 'navigate', 'launch', 'start', 'view', 'screen', 'my', 'a', 'an',
    'where', 'can', 'i', 'do', 'how', 'is', 'are', 'for', 'of', 'in', 'on', 'with', 'and', 'or', 'want', 'need', 'find', 'see', 'check', 'what', 'which', 'set', 'up', 'us',
]);

export const normalize = (text) =>
    String(text ?? '')
        .toLowerCase()
        .replace(/[^a-z0-9 ]+/g, ' ')
        .replace(/\s+/g, ' ')
        .trim();

const tokensOf = (text) => normalize(text).split(' ').filter((w) => w && !FILLER.has(w));
const stripFiller = (text) => tokensOf(text).join(' ');

/** Flat list of menu items with their section name. */
export const flattenMenus = (sections) =>
    (sections ?? []).flatMap((s) => (s.items ?? []).map((i) => ({ ...i, section: s.name, norm: normalize(i.label) })));

/** Searchable index of the current menus. Rebuild it only when the nav changes. */
export function buildIndex(sections) {
    return flattenMenus(sections).map((m) => ({
        ...m,
        labelTokens: normalize(m.label).split(' ').filter(Boolean),
        descTokens: tokensOf(m.description),
        metaTokens: [...tokensOf(m.section), ...tokensOf(String(m.key ?? '').replace(/-/g, ' ')), ...tokensOf(String(m.route ?? '').replace(/[/_-]/g, ' '))],
    }));
}

const wordHit = (words, t) => words.some((w) => w === t || (t.length > 2 && w.startsWith(t)) || (w.length > 3 && t.startsWith(w)));

/** Boost for menus the user opens often / recently. Never makes an irrelevant menu appear. */
function boost(item, learn) {
    const u = learn?.usage?.[item.key];
    if (!u) return 0;
    const days = (Date.now() - (u.last ?? 0)) / 86400000;

    return Math.min(u.count ?? 0, 10) * 3 + (days < 7 ? 4 : 0);
}

function scoreMenu(item, qNorm, qTokens, learn) {
    let score = 0;
    let reason = '';
    if (item.norm === qNorm) {
        score = 100;
        reason = 'name';
    } else if (item.norm.startsWith(qNorm)) {
        score = 80;
        reason = 'name';
    } else if (qTokens.length) {
        const inLabel = qTokens.filter((t) => wordHit(item.labelTokens, t));
        const inDesc = qTokens.filter((t) => !inLabel.includes(t) && wordHit(item.descTokens, t));
        const inMeta = qTokens.filter((t) => !inLabel.includes(t) && !inDesc.includes(t) && wordHit(item.metaTokens, t));
        const covered = inLabel.length + inDesc.length + inMeta.length;
        if (covered) {
            if (inLabel.length === qTokens.length) {
                score = 60;
                reason = 'name';
            } else {
                score = 15 + 25 * (covered / qTokens.length) + inLabel.length * 8;
                if (covered === qTokens.length) score = Math.max(score, 45);
                reason = inLabel.length ? 'name and details' : inDesc.length ? 'description' : 'section';
            }
        }
    }

    return score > 0 ? { score: score + boost(item, learn), reason } : null;
}

/** Ranked menus for the text: `[{ ...menu, score, reason }]`, best first. */
export function searchMenus(text, index, learn = null, limit = 6) {
    const qNorm = stripFiller(text);
    if (!qNorm) return [];
    const qTokens = qNorm.split(' ');

    return index
        .map((m) => ({ m, r: scoreMenu(m, qNorm, qTokens, learn) }))
        .filter((x) => x.r)
        .sort((a, b) => b.r.score - a.r.score || a.m.label.localeCompare(b.m.label))
        .slice(0, limit)
        .map((x) => ({ ...x.m, score: x.r.score, reason: x.r.reason }));
}

/**
 * Menu names to offer while the user types or after a miss. Empty text gives the first few menus.
 */
export function suggest(text, index, limit = 5, learn = null) {
    if (!stripFiller(text)) return index.slice(0, limit);

    return searchMenus(text, index, learn, limit);
}

const MONTHS = { jan: 0, january: 0, feb: 1, february: 1, mar: 2, march: 2, apr: 3, april: 3, may: 4, jun: 5, june: 5, jul: 6, july: 6, aug: 7, august: 7, sep: 8, sept: 8, september: 8, oct: 9, october: 9, nov: 10, november: 10, dec: 11, december: 11 };
const MONTH_RE = 'jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|jun(?:e)?|jul(?:y)?|aug(?:ust)?|sep(?:t(?:ember)?)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?';
const DAY_MONTH = new RegExp(`\\b(\\d{1,2})(?:st|nd|rd|th)?\\s+(${MONTH_RE})(?:\\s+(\\d{4}))?\\b|\\b(${MONTH_RE})\\s+(\\d{1,2})(?:st|nd|rd|th)?(?:\\s+(\\d{4}))?\\b`, 'g');
const pad2 = (n) => String(n).padStart(2, '0');
const ymd = (d) => `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())}`;

/** A day-month mention without a year means the most recent such date (never in the future). */
function dateOf(day, month, year, now) {
    let y = year ? Number(year) : now.getFullYear();
    let d = new Date(y, MONTHS[month], Number(day));
    if (!year && d > now) d = new Date(y - 1, MONTHS[month], Number(day));

    return d;
}

/**
 * Pulls "shopify" / "erply" and a period out of a phrase.
 * @returns {{ module: 'all'|'erply'|'shopify', range: string|null, from?: string, to?: string }}
 *   range is a preset key (today, yesterday, 30m, 1h, 6h, 12h, 24h, 7d, 14d, 30d), "custom" (with from / to as YYYY-MM-DD)
 *   or null when the phrase names no period, so each report can use its own default.
 */
export function parseAnalyticsPhrase(text, now = new Date()) {
    const q = normalize(text);
    const module = /\bshopify\b/.test(q) ? 'shopify' : /\berply\b/.test(q) ? 'erply' : 'all';
    const custom = (from, to) => ({ module, range: 'custom', from: ymd(from), to: ymd(to) });
    const today = new Date(now.getFullYear(), now.getMonth(), now.getDate());

    // 1. Dates named in the phrase: "from 1 nov to 15 nov", "on 15 november", "nov 3 2026".
    const mentions = [...q.matchAll(DAY_MONTH)].map((m) => (m[1] ? dateOf(m[1], m[2], m[3], now) : dateOf(m[5], m[4], m[6], now)));
    if (mentions.length >= 2 && /\b(from|between)\b|\bto\b|\buntil\b|\btill\b|\band\b/.test(q)) {
        const [a, b] = mentions.sort((x, y) => x - y);

        return custom(a, b);
    }
    if (mentions.length === 1) return custom(mentions[0], mentions[0]);

    // 2. A month on its own ("in november", "november report"): the whole month ("may" is skipped: it is also a verb).
    const monthOnly = q.match(new RegExp(`\\b(jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|jun(?:e)?|jul(?:y)?|aug(?:ust)?|sep(?:t(?:ember)?)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?)\\b(?:\\s+(\\d{4}))?`));
    if (monthOnly) {
        const y = monthOnly[2] ? Number(monthOnly[2]) : now.getMonth() >= MONTHS[monthOnly[1]] ? now.getFullYear() : now.getFullYear() - 1;
        const first = new Date(y, MONTHS[monthOnly[1]], 1);
        const last = new Date(y, MONTHS[monthOnly[1]] + 1, 0);

        return custom(first, last > today ? today : last);
    }

    // 3. Relative periods.
    if (/\byesterday\b/.test(q)) return { module, range: 'yesterday' };
    if (/\blast month\b/.test(q)) return custom(new Date(now.getFullYear(), now.getMonth() - 1, 1), new Date(now.getFullYear(), now.getMonth(), 0));
    if (/\bthis month\b/.test(q)) return custom(new Date(now.getFullYear(), now.getMonth(), 1), today);
    if (/\blast week\b/.test(q)) {
        const monday = new Date(today);
        monday.setDate(today.getDate() - ((today.getDay() + 6) % 7) - 7);
        const sunday = new Date(monday);
        sunday.setDate(monday.getDate() + 6);

        return custom(monday, sunday);
    }
    if (/\bthis week\b/.test(q)) {
        const monday = new Date(today);
        monday.setDate(today.getDate() - ((today.getDay() + 6) % 7));

        return custom(monday, today);
    }
    const days = q.match(/\b(?:last|past)\s+(\d{1,3}|seven|fourteen|thirty)\s+days?\b/);
    if (days) {
        const n = { seven: 7, fourteen: 14, thirty: 30 }[days[1]] ?? Number(days[1]);
        if ([7, 14, 30].includes(n)) return { module, range: `${n}d` };
        const from = new Date(today);
        from.setDate(today.getDate() - (n - 1));

        return custom(from, today);
    }
    const hours = q.match(/\b(?:last|past)\s+(1|one|an|6|six|12|twelve|24|twenty four)?\s*hours?\b/);
    if (hours) {
        const key = { 6: '6h', six: '6h', 12: '12h', twelve: '12h', 24: '24h', 'twenty four': '24h' }[hours[1]];

        return { module, range: key ?? '1h' };
    }
    if (/\b(?:last|past)\s+(30|thirty)\s+min/.test(q)) return { module, range: '30m' };
    if (/\b(last day|past day)\b/.test(q)) return { module, range: '24h' };
    if (/\btoday\b/.test(q)) return { module, range: 'today' };

    return { module, range: null };
}
/**
 * @param {string} text
 * @param {Array} index  from buildIndex()
 * @param {{usage?: object, alias?: object}|null} learn  what the agent learned about this user
 * @returns {{ item: object|null, exact: boolean, learned: boolean, suggestions: object[] }}
 */
export function findMenu(text, index, learn = null) {
    const q = stripFiller(text);
    const none = { item: null, exact: false, learned: false, suggestions: [] };
    if (!q) return none;

    // 1. Exact menu name (or its key, e.g. "system monitor" / "system-monitor").
    const exact = index.find((m) => m.norm === q || normalize(m.key) === q);
    if (exact) return { item: exact, exact: true, learned: false, suggestions: [] };

    // 2. A phrase the user taught the agent earlier (only for menus they still have).
    const aliasKey = learn?.alias?.[normalize(text)] ?? learn?.alias?.[q];
    const taught = aliasKey ? index.find((m) => m.key === aliasKey) : null;
    if (taught) return { item: taught, exact: false, learned: true, suggestions: [] };

    // 3. The phrase contains a whole menu name ("what is the analytics report"): the longest name wins.
    const contained = index.filter((m) => m.norm && ` ${q} `.includes(` ${m.norm} `)).sort((a, b) => b.norm.length - a.norm.length);
    if (contained.length) return { item: contained[0], exact: false, learned: false, suggestions: [] };

    // 4. Every word of a menu name was said, in any order.
    const words = q.split(' ');
    const allWords = index.find((m) => m.labelTokens.length && m.labelTokens.every((w) => words.includes(w)));
    if (allWords) return { item: allWords, exact: false, learned: false, suggestions: [] };

    const found = searchMenus(text, index, learn, 3);
    // A phrase chosen only once before is not trusted to open by itself, but its menu is offered first.
    const weakKey = learn?.weak?.[normalize(text)] ?? learn?.weak?.[q];
    const weak = weakKey ? index.find((m) => m.key === weakKey) : null;

    return { ...none, suggestions: weak ? [weak, ...found.filter((m) => m.key !== weak.key)].slice(0, 3) : found };
}
