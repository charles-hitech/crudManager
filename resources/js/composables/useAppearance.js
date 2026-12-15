import { ref } from 'vue';

const LAYOUT_KEY = 'erply-layout';

export const LAYOUTS = [
    { key: 'left', label: 'Left' },
    { key: 'right', label: 'Right' },
    { key: 'top', label: 'Top' },
];
export const ACCENTS = [
    { key: 'blue', label: 'Blue', color: '#2563eb' },
    { key: 'indigo', label: 'Indigo', color: '#4f46e5' },
    { key: 'emerald', label: 'Emerald', color: '#059669' },
    { key: 'rose', label: 'Rose', color: '#e11d48' },
    { key: 'amber', label: 'Amber', color: '#d97706' },
    { key: 'slate', label: 'Slate', color: '#475569' },
    { key: 'sky', label: 'Sky', color: '#0284c7' },
    { key: 'teal', label: 'Teal', color: '#0d9488' },
    { key: 'lime', label: 'Lime', color: '#65a30d' },
    { key: 'violet', label: 'Violet', color: '#7c3aed' },
    { key: 'fuchsia', label: 'Fuchsia', color: '#c026d3' },
    { key: 'pink', label: 'Pink', color: '#db2777' },
    { key: 'orange', label: 'Orange', color: '#ea580c' },
    { key: 'brown', label: 'Brown', color: '#92400e' },
];

function stored(key, allowed, fallback) {
    try {
        const v = localStorage.getItem(key);
        return allowed.some((a) => a.key === v) ? v : fallback;
    } catch {
        return fallback;
    }
}
function save(key, value) {
    try {
        localStorage.setItem(key, value);
    } catch {
        /* storage unavailable */
    }
}

// Shared across components so every control stays in sync.
const layout = ref(stored(LAYOUT_KEY, LAYOUTS, 'top'));
// Accent comes from the current company (set in Companies, or by a super admin from the header), not from the browser.
const accent = ref('emerald');

function apply() {
    const root = document.documentElement;
    root.setAttribute('data-layout', layout.value);
    root.setAttribute('data-accent', accent.value);
}

export function useAppearance() {
    return {
        layout,
        accent,
        setLayout(v) {
            layout.value = v;
            save(LAYOUT_KEY, v);
            apply();
        },
        /** Apply a company accent (not persisted locally). */
        setAccent(v) {
            if (!ACCENTS.some((a) => a.key === v)) return;
            accent.value = v;
            apply();
        },
        apply,
    };
}
