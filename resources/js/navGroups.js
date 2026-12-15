// Sub-groups for the long top-bar dropdowns, per section: [name, menu_keys, icon, hint].
// Purely presentational: permissions / company / mode filtering still happen server side.
// A menu_key that is not listed lands in "More", so a newly added menu never disappears.
// No section has sub-groups at the moment (the ERPLY and Shopify sections were removed).

const GROUPS = {};

/** Sections with at most this many items stay a plain single list. */
export const MEGA_MIN_ITEMS = 7;

/** Group name for one menu item ('' when its section has no groups). */
export function groupOf(sectionName, key) {
    const defs = GROUPS[sectionName];
    if (!defs) return '';
    return defs.find(([, keys]) => keys.includes(key))?.[0] ?? 'More';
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
