import { ref } from 'vue';

const KEY = 'erply-theme';

function stored() {
    try {
        return localStorage.getItem(KEY);
    } catch {
        return null;
    }
}

function systemPrefersDark() {
    return window.matchMedia?.('(prefers-color-scheme: dark)').matches ?? false;
}

// Shared across all components so every toggle stays in sync.
const theme = ref(stored() ?? (systemPrefersDark() ? 'dark' : 'light'));

function apply(value) {
    document.documentElement.setAttribute('data-bs-theme', value);
}

export function useTheme() {
    function toggle() {
        theme.value = theme.value === 'dark' ? 'light' : 'dark';
        apply(theme.value);
        try {
            localStorage.setItem(KEY, theme.value);
        } catch {
            /* storage unavailable */
        }
    }

    return { theme, toggle, apply: () => apply(theme.value) };
}
