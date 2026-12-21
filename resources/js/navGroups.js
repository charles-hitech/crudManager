// Sub-groups for the long top-bar dropdowns, per section: [name, menu_keys, icon, hint].
// Purely presentational: permissions / company / mode filtering still happen server side.
// A menu_key that is not listed lands in "More", so a newly added menu never disappears.

const GROUPS = {};

/** Sections with at most this many items stay a plain single list. */
export const MEGA_MIN_ITEMS = 7;

/** Group name for one menu item ('' when its section has no groups). */
export function groupOf(sectionName, key) {
    const defs = GROUPS[sectionName];
    if (!defs) return '';
    return defs.find(([, keys]) => keys.includes(key))?.[0] ?? 'More';
}

// Menu pickers (Company menus, Role permissions) group by direction when a section defines groups.
const PICKER_MERGE = {};
const PICKER_META = {};

/** [{ name, icon, hint, tone, items }] for a menu picker (always with the pull / push split), or null when the section has no groups. Items keep their order. */
export function subGroups(sectionName, items, keyField = 'menu_key') {
    if (!GROUPS[sectionName]) return null;
    const merge = PICKER_MERGE[sectionName] ?? {};
    const buckets = new Map();
    for (const item of items) {
        const g = groupOf(sectionName, item[keyField]);
        const name = merge[g] ?? g;
        if (!buckets.has(name)) buckets.set(name, []);
        buckets.get(name).push(item);
    }
    if (!buckets.size) return null; // one group is still shown with its heading (e.g. a company that only has the Pull menus)
    const defs = GROUPS[sectionName];
    const order = [];
    for (const [g] of defs) { const n = merge[g] ?? g; if (!order.includes(n)) order.push(n); }
    order.push('More');
    return order.filter((n) => buckets.has(n)).map((name) => {
        const def = defs.find(([g]) => g === name);
        const meta = PICKER_META[name] ?? {};
        return { name, icon: meta.icon ?? def?.[2] ?? 'three-dots', tone: meta.tone ?? (name === 'Setup' ? 'setup' : 'other'), hint: meta.hint ?? def?.[3] ?? 'Other pages', items: buckets.get(name) };
    });
}

/** [{ name, icon, hint, items }] in the defined order (empty groups dropped), or null when the section stays a plain list. */
export function groupSection(section) {
    const defs = GROUPS[section.name];
    if (!defs || section.items.length < MEGA_MIN_ITEMS) return null;
    const meta = new Map(defs.map(([name, , icon, hint]) => [name, { icon, hint }]));
    const order = [...defs.map(([name]) => name), 'More'];
    const buckets = new Map(order.map((n) => [n, []]));
    for (const item of section.items) buckets.get(groupOf(section.name, item.key)).push(item);
    const out = order
        .map((name) => ({ name, icon: meta.get(name)?.icon ?? 'three-dots', hint: meta.get(name)?.hint ?? 'Other pages', items: buckets.get(name) }))
        .filter((g) => g.items.length);
    return out.length > 1 ? out : null;
}
