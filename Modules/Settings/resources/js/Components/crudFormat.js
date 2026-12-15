// How one list cell of a data screen is shown, from its column config.
// Returns { kind: 'empty' | 'bool' | 'num' | 'text', text, title, yes? }; the page decides the markup (pill, right-aligned...).

const MAX = 90;

// `label` = the name of the linked row (columns linked to another table): shown instead of the raw id.
export function formatCell(c, v, label = null) {
    if (v === null || v === undefined || v === '') return { kind: 'empty', text: '—', title: '' };
    if (label) return { kind: 'text', text: label, title: label + ' (#' + v + ')' };

    switch (c.field_type) {
        case 'switch':
            {
            const yes = Number(v) !== 0 && v !== false;

            return { kind: 'bool', yes, text: yes ? 'Yes' : 'No', title: '' };
        }
        case 'select': {
            const label = (c.options ?? []).find((o) => o.value === String(v))?.label ?? String(v);
            return { kind: 'text', text: label, title: label };
        }
        case 'number':
            return { kind: 'num', text: String(v), title: '' };
        case 'date':
            return { kind: 'text', text: String(v).slice(0, 10), title: String(v) };
        case 'datetime': {
            const full = String(v).replace('T', ' ');
            return { kind: 'text', text: full.slice(0, 16), title: full };
        }
        case 'json':
        case 'textarea': {
            const flat = String(v).replace(/\s+/g, ' ').trim();
            return { kind: 'text', text: flat.length > MAX ? flat.slice(0, MAX) + '…' : flat, title: String(v).slice(0, 600) };
        }
        default: {
            const s = String(v);
            return { kind: 'text', text: s, title: s };
        }
    }
}
