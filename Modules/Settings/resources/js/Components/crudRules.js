// The rule logic of a data screen's conditions, in the page (the server enforces the same rules).
// A rule is { column, op, value }; a condition is { scope, target, logic: 'AND' | 'OR', rules }.

export function testRule(r, row) {
    const have = row[r.column] ?? null;
    const s = have === null ? null : String(have);
    const list = () => String(r.value).split(',').map((x) => x.trim()).filter(Boolean);
    switch (r.op) {
        case '=': return s !== null && s === r.value;
        case '!=': return s === null || s !== r.value;
        case '>': return s !== null && Number(s) > Number(r.value);
        case '<': return s !== null && Number(s) < Number(r.value);
        case 'in': return s !== null && list().includes(s);
        case 'not_in': return s === null || !list().includes(s);
        case 'like': return s !== null && r.value !== '' && s.toLowerCase().includes(String(r.value).toLowerCase());
        case 'null': return s === null;
        case 'not_null': return s !== null;
        default: return false;
    }
}

/** Does the row satisfy every condition of this scope + target? No condition = yes. */
export function passes(conditions, scope, target, row) {
    return (conditions ?? []).filter((c) => c.scope === scope && c.target === target).every((cond) => {
        const res = cond.rules.map((r) => testRule(r, row));
        return cond.logic === 'OR' ? res.some(Boolean) : res.every(Boolean);
    });
}

/** The columns the Add / Edit form can show (before "field visible" rules). */
// In which form a column shows: 'none' | 'add' | 'edit' | 'both' (a column saved before this option follows its old show_in_form flag).
export const formIn = (c) => c.form_in ?? (c.show_in_form ? 'both' : 'none');
export const inForm = (c, mode) => { const f = formIn(c); return f === 'both' || f === mode; };

/** The columns a form can show. mode 'add' | 'edit' = that form only; no mode = every column that is in any form. */
export const formFields = (def, mode = null) => def.columns.filter((c) => !c.readonly && c.name !== def.pk && (mode ? inForm(c, mode) : formIn(c) !== 'none'));

/** Empty form values for a new record. */
export function blankForm(def) {
    const f = {};
    for (const c of formFields(def, 'add')) f[c.name] = c.field_type === 'switch' ? 0 : null;
    return f;
}
