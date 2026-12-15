// What the SyncCare Agent remembers, in this browser, separately for each user + company:
//   history  - the chat (last 100 messages, 3 days; wiped at logout, see clearAllAgentHistory)
//   usage    - how often / when each menu was opened through the agent (ranks suggestions, "Recent")
//   alias    - phrases the user taught it ("mail setup" -> the menu they then picked). A phrase opens its menu by itself
//              only after it was chosen twice; chosen once it is just suggested first (so one wrong tap does no harm).
//   known    - menu keys it has already seen, so a newly added menu can be announced once
// Nothing here goes to the server. Storage may be blocked or full; every call then quietly does nothing.

export const HISTORY_LIMIT = 100;
export const HISTORY_DAYS = 3;
const ALIAS_LIMIT = 200;

const DAY = 86400000;
const aliasKey = (v) => (typeof v === 'string' ? v : v?.key);
const aliasCount = (v) => (typeof v === 'string' ? 2 : v?.count ?? 1); // old format (a plain key) counts as confirmed
const normalizePhrase = (p) => String(p ?? '').toLowerCase().replace(/[^a-z0-9 ]+/g, ' ').replace(/\s+/g, ' ').trim();

const defaultStorage = () => {
    try {
        return typeof window !== 'undefined' ? window.localStorage : null;
    } catch {
        return null;
    }
};

/** @param {string} scope e.g. "alice:3" (username : company id) @param {Storage|null} [storage] */
export function createLearner(scope, storage = defaultStorage()) {
    const key = (kind) => `synccare-agent:${scope}:${kind}`;
    const read = (kind, fallback) => {
        try {
            const raw = storage?.getItem(key(kind));

            return raw ? JSON.parse(raw) : fallback;
        } catch {
            return fallback;
        }
    };
    const write = (kind, value) => {
        try {
            storage?.setItem(key(kind), JSON.stringify(value));
        } catch {
            /* full or blocked */
        }
    };

    return {
        // ---- chat history
        loadHistory(now = Date.now()) {
            const saved = read('history', []);
            if (!Array.isArray(saved)) return [];

            return saved.filter((m) => m && typeof m.text === 'string' && (m.at ?? now) > now - HISTORY_DAYS * DAY).slice(-HISTORY_LIMIT);
        },
        saveHistory(messages) {
            write('history', messages.slice(-HISTORY_LIMIT));
        },
        clearHistory() {
            try {
                storage?.removeItem(key('history'));
            } catch {
                /* ignore */
            }
        },

        // ---- usage + aliases (passed to the menu search as `learn`)
        /** usage + confirmed aliases (open by themselves) + weak aliases (chosen once: only suggested first). */
        snapshot() {
            const alias = {};
            const weak = {};
            for (const [p, v] of Object.entries(read('alias', {}))) (aliasCount(v) >= 2 ? alias : weak)[p] = aliasKey(v);

            return { usage: read('usage', {}), alias, weak };
        },
        recordOpen(menuKey, now = Date.now()) {
            const usage = read('usage', {});
            usage[menuKey] = { count: (usage[menuKey]?.count ?? 0) + 1, last: now };
            write('usage', usage);
        },
        /** Remember that `phrase` meant `menuKey`; returns how many times it was chosen (2 = it now opens that menu by itself). */
        learnAlias(phrase, menuKey) {
            const p = normalizePhrase(phrase);
            if (p.length < 3 || !menuKey) return null;
            const alias = read('alias', {});
            const prev = alias[p];
            const count = aliasKey(prev) === menuKey ? aliasCount(prev) + 1 : 1;
            delete alias[p]; // re-insert last so it counts as the newest
            alias[p] = { key: menuKey, count };
            const keys = Object.keys(alias);
            if (keys.length > ALIAS_LIMIT) keys.slice(0, keys.length - ALIAS_LIMIT).forEach((k) => delete alias[k]);
            write('alias', alias);

            return { phrase: p, key: menuKey, count };
        },
        forgetAlias(phrase) {
            const alias = read('alias', {});
            delete alias[normalizePhrase(phrase)];
            write('alias', alias);
        },        /** Most recently opened menu keys, newest first, limited to the ones the user still has. */
        recent(availableKeys, n = 5) {
            const usage = read('usage', {});

            return Object.entries(usage)
                .filter(([k]) => availableKeys.includes(k))
                .sort((a, b) => (b[1].last ?? 0) - (a[1].last ?? 0))
                .slice(0, n)
                .map(([k]) => k);
        },
        /** Drop usage / aliases of menus that no longer exist. */
        prune(availableKeys) {
            const usage = read('usage', {});
            const alias = read('alias', {});
            let changed = false;
            Object.keys(usage).forEach((k) => { if (!availableKeys.includes(k)) { delete usage[k]; changed = true; } });
            Object.keys(alias).forEach((p) => { if (!availableKeys.includes(aliasKey(alias[p]))) { delete alias[p]; changed = true; } });
            if (changed) {
                write('usage', usage);
                write('alias', alias);
            }
        },
        forgetLearned() {
            try {
                storage?.removeItem(key('usage'));
                storage?.removeItem(key('alias'));
            } catch {
                /* ignore */
            }
        },

        // ---- new menu detection
        /** @returns {string[]} keys not seen on an earlier visit (empty on the very first visit) */
        syncKnown(menuKeys) {
            const stored = read('known', null);
            write('known', menuKeys);
            if (!Array.isArray(stored)) return [];

            return menuKeys.filter((k) => !stored.includes(k));
        },
    };
}

/** Wipes every saved agent chat in this browser (all users and companies). Called at logout; learned menu phrases stay. */
export function clearAllAgentHistory(storage = defaultStorage()) {
    try {
        const keys = [];
        for (let i = 0; i < (storage?.length ?? 0); i++) {
            const k = storage.key(i);
            if (k && k.startsWith('synccare-agent:') && k.endsWith(':history')) keys.push(k);
        }
        keys.forEach((k) => storage.removeItem(k));
    } catch {
        /* storage blocked */
    }
}