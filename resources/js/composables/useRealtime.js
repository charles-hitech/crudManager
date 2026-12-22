import { ref, onMounted, onBeforeUnmount, watch, unref } from 'vue';
import { getEcho } from '../echo';

// Several components (layout bell + the page) can listen on the same channel. Echo returns one shared channel
// object per name, so leave it only when the last listener is gone.
const users = new Map();

/**
 * Subscribe to a private Reverb channel and call `onEvent` (debounced) when `event` fires.
 *
 * Returns `connected` - true only while the socket is really connected AND the channel
 * subscription succeeded. Pages keep their old polling timer as a fallback and should skip
 * a tick while `connected.value` is true.
 *
 * @param {string|import('vue').Ref<string>} channel  e.g. `company.3` (the private- prefix is added by Echo)
 * @param {string|string[]} events                    e.g. '.SyncActivity' (leading dot = custom broadcastAs name)
 * @param {Function} onEvent
 * @param {{ enabled?: boolean|import('vue').Ref<boolean>, debounce?: number }} opts
 */
export function useRealtime(channel, events, onEvent, opts = {}) {
    const connected = ref(false);
    const debounce = opts.debounce ?? 500;
    const list = Array.isArray(events) ? events : [events];
    let current = null;
    let timer = null;
    let stateHandler = null;
    let bound = null; // the Echo channel we attached our listeners to

    const fire = (data) => {
        clearTimeout(timer);
        timer = setTimeout(() => onEvent(data), debounce);
    };

    const isEnabled = () => (opts.enabled === undefined ? true : !!unref(opts.enabled));

    const leave = () => {
        if (bound) list.forEach((e) => bound.stopListening(e, fire));
        if (current && getEcho()) {
            const n = (users.get(current) ?? 1) - 1;
            if (n <= 0) {
                users.delete(current);
                getEcho().leave(current);
            } else {
                users.set(current, n);
            }
        }
        bound = null;
        current = null;
        connected.value = false;
    };

    const join = () => {
        leave();
        const name = unref(channel);
        if (!getEcho() || !name || !isEnabled()) return;

        current = name;
        users.set(name, (users.get(name) ?? 0) + 1);
        const ch = getEcho().private(name);
        bound = ch;
        list.forEach((e) => ch.listen(e, fire));
        // A channel another component already subscribed to will not fire "subscribed" again.
        if (ch.subscription?.subscribed) connected.value = true;
        ch.subscribed(() => { connected.value = true; });
        ch.error(() => { connected.value = false; });
    };

    onMounted(() => {
        join();
        // Track socket drops so polling resumes automatically; resubscribe when the socket is back.
        const conn = getEcho()?.connector?.pusher?.connection;
        if (conn) {
            stateHandler = ({ current: state }) => {
                if (state !== 'connected') connected.value = false;
                else if (current && bound?.subscription?.subscribed) connected.value = true;
            };
            conn.bind('state_change', stateHandler);
        }
    });

    onBeforeUnmount(() => {
        clearTimeout(timer);
        if (stateHandler) getEcho()?.connector?.pusher?.connection?.unbind('state_change', stateHandler);
        leave();
    });

    watch(() => [unref(channel), isEnabled()], () => { if (bound || unref(channel)) join(); });

    return { connected };
}
