import { createApp, h, reactive } from 'vue';

// Toast messages for Data Studio actions (fetch calls have no server flash). Same look as the app's FlashMessage
// (the global .toast-msg classes); several toasts stack top-right, each closes by itself.
//
//   toast('success', 'Record saved.');   toast('danger', 'Could not save.');   // type: success | danger | warning | info
const toasts = reactive([]);
let host = null;
let seq = 0;

const ICON = { success: 'bi-check-circle-fill', danger: 'bi-x-circle-fill', warning: 'bi-exclamation-triangle-fill', info: 'bi-info-circle-fill' };

const STYLE = `
.dst-stack { position: fixed; top: 70px; right: 20px; z-index: 2000; display: flex; flex-direction: column; gap: 10px; pointer-events: none; }
.dst-stack .toast-msg { position: relative; top: auto; right: auto; pointer-events: auto; animation: dst-in .2s ease; }
@keyframes dst-in { from { opacity: 0; transform: translateX(16px); } }
@media (max-width: 560px) { .dst-stack { top: 62px; right: 16px; left: 16px; } .dst-stack .toast-msg { width: auto; } }
`;

function remove(id) {
    const i = toasts.findIndex((t) => t.id === id);
    if (i >= 0) {
        clearTimeout(toasts[i].timer);
        toasts.splice(i, 1);
    }
}

function arm(t, ms) {
    clearTimeout(t.timer);
    t.timer = setTimeout(() => remove(t.id), ms);
}

function mount() {
    if (host) return;
    const style = document.createElement('style');
    style.textContent = STYLE;
    document.head.appendChild(style);

    const el = document.createElement('div');
    document.body.appendChild(el);
    host = createApp({
        render: () => h('div', { class: 'dst-stack' }, toasts.map((t) => h('div', {
            key: t.id,
            class: ['toast-msg', 'toast-' + t.type],
            role: 'status',
            onMouseenter: () => clearTimeout(t.timer), // hold it while the mouse is on it
            onMouseleave: () => arm(t, 2000),
        }, [
            h('i', { class: ['bi', ICON[t.type], 'toast-icon'] }),
            h('div', { class: 'toast-text' }, t.text),
            h('button', { type: 'button', class: 'toast-close', 'aria-label': 'Close', onClick: () => remove(t.id) }, [h('i', { class: 'bi bi-x-lg' })]),
            h('span', { class: 'toast-progress', style: { animationDuration: t.ms + 'ms' } }),
        ]))),
    });
    host.mount(el);
}

/** Show a toast. Resolves nothing; returns its id (toast ids can be closed with the close button). */
export function toast(type, text, ms = 5000) {
    mount();
    const t = { id: ++seq, type: ICON[type] ? type : 'info', text: String(text), ms, timer: null };
    toasts.push(t);
    arm(t, ms);

    return t.id;
}
