import { createApp, h, reactive } from 'vue';
import { router } from '@inertiajs/vue3';
import ConfirmModal from '@/Components/ConfirmModal.vue';

// In-app replacement for window.confirm().
//
//   if (!(await confirmDialog({ title: 'Delete user?', message: '...', confirmText: 'Delete', tone: 'danger' }))) return;
//
// Resolves to true (confirmed) or false (cancelled / dismissed). The dialog is mounted straight into
// <body> on demand, so it does not depend on any layout or on shared state.
let current = null; // { close(result) } of the dialog currently open

function open(options, finish) {
    current?.close(false); // a second dialog cancels the first

    return new Promise((resolve) => {
        const host = document.createElement('div');
        document.body.appendChild(host);

        const app = createApp({
            render: () =>
                h(ConfirmModal, {
                    ...options,
                    onClose: (result, text, checked) => close(result, text, checked),
                }),
        });

        let done = false;
        function close(result, text, checked) {
            if (done) return;
            done = true;
            if (current && current.close === close) current = null;
            app.unmount();
            host.remove();
            resolve(finish(!!result, text, !!checked));
        }

        current = { close };
        app.mount(host);
    });
}

export function confirmDialog(options = {}) {
    return open(options, (ok) => ok);
}

// Same dialog with a tick box (pass `checkboxLabel`, optional `checkboxHint`): resolves null when cancelled,
// otherwise { checked } (false unless the user ticked it).
//
//   const r = await confirmWithOption({ title: 'Sign out?', checkboxLabel: 'Keep alerts on this device' });
//   if (!r) return;
export function confirmWithOption(options = {}) {
    return open(options, (ok, _text, checked) => (ok ? { checked } : null));
}

// Same dialog with a free-text field (pass `inputLabel`): resolves null when cancelled, otherwise the
// trimmed text (an empty string when the user typed nothing, so the text can stay optional).
//
//   const reason = await promptDialog({ title: 'Skip?', inputLabel: 'Reason (optional)', confirmText: 'Skip' });
//   if (reason === null) return;
export function promptDialog(options = {}) {
    return open({ inputLabel: 'Note', ...options }, (ok, text) => (ok ? text ?? '' : null));
}

// Asks for the master password (a 4 digit PIN, set in My Profile) in one small modal that also carries the
// message of the action. Resolves null when cancelled, else the digits. Use it for actions that have no modal
// of their own; a page that already has a modal puts <PinField> inside it instead (see usePinRequest).
//
//   const pin = await pinDialog({ title: 'Delete job?', message: 'This cannot be undone.' });
//   if (pin === null) return;
//   router.delete(url, { headers: pinHeaders(pin) });
export function pinDialog(options = {}) {
    return open(
        { inputLabel: 'Master password', inputKind: 'pin', icon: 'bi-shield-lock', tone: 'warning', confirmText: 'Continue', ...options },
        (ok, text) => (ok && /^\d{4}$/.test(text ?? '') ? text : null),
    );
}

/** The user has no master password yet: offer the Profile page instead of asking for one that does not exist. */
export async function offerSetMasterPin() {
    const go = await confirmDialog({
        title: 'Master password needed',
        message: 'Set a master password in My Profile first, then try again.',
        confirmText: 'Open My Profile',
        icon: 'bi-shield-lock',
    });
    if (go) router.visit('/profile#master');
}

// Ask for the master password and run the request with it; a wrong one re-asks with the server's message
// (attempts left, lock countdown). `run(pin)` must resolve null when the request is finished (done, or failed for
// another reason) or a string (the master_password error) to ask again. Resolves false when the user cancelled.
//
//   await withMasterPin({ title: 'Delete job?', message: '...' }, (pin) => new Promise((resolve) => router.delete(url, {
//       headers: pinHeaders(pin), onSuccess: () => resolve(null), onError: (e) => resolve(e.master_password ?? null),
//       onCancel: () => resolve(null),
//   })));
export async function withMasterPin(options, run) {
    let error = '';
    for (;;) {
        const pin = await pinDialog({ message: 'Enter your master password to continue.', ...options, error });
        if (pin === null) return false;
        const result = await run(pin);
        if (!result) return true;
        error = String(result);
        if (/set a master password first/i.test(error)) {
            await offerSetMasterPin();
            return false;
        }
    }
}

/** Header that carries the master password on Inertia / fetch calls (read by the master.pin middleware). */
export function pinHeaders(pin) {
    return { 'X-Master-Pin': pin };
}

// For a page that already has its own modal: keep the PIN, the error and the busy flag here and put
// <PinField v-model="pinReq.state.pin" :error="pinReq.state.error" @enter="..." /> inside that modal.
//
//   const pinReq = usePinRequest();
//   pinReq.send('/mode/toggle-cron', { mode_name }, { onSuccess: () => (modal.value = null) });
//
// A wrong PIN shows its message under the field (attempts left / lock countdown) and the modal stays open.
// Errors that are not about the PIN go to `onError(errors)`.
export function usePinRequest() {
    const state = reactive({ pin: '', error: '', busy: false });
    const reset = () => Object.assign(state, { pin: '', error: '', busy: false });

    function send(url, data = {}, opts = {}) {
        if (!/^\d{4}$/.test(state.pin)) {
            state.error = 'Enter your 4 digit master password.';
            return;
        }
        state.busy = true;
        state.error = '';
        router[opts.method ?? 'post'](url, data, {
            headers: pinHeaders(state.pin),
            preserveScroll: true,
            onSuccess: (page) => {
                opts.onSuccess?.(page);
                reset();
            },
            onError: (errors) => {
                state.pin = '';
                if (errors.master_password) {
                    state.error = errors.master_password;
                    if (/set a master password first/i.test(errors.master_password)) offerSetMasterPin();
                } else {
                    opts.onError?.(errors);
                }
            },
            onFinish: () => {
                state.busy = false;
                opts.onFinish?.();
            },
        });
    }

    return { state, send, reset };
}
