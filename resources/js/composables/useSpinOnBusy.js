// Reload / refresh / restart / sync buttons: the arrow icon spins while the request that the click started is running.
// Works app-wide with no change in the pages: it watches clicks on buttons that hold such an icon and the number of
// requests in flight (fetch, XHR/axios, so Inertia visits too).
const ICONS = ['bi-arrow-clockwise', 'bi-arrow-repeat', 'bi-arrow-counterclockwise', 'bi-arrow-clockwise', 'bi-arrow-left-right', 'bi-arrow-repeat'];
const SELECTOR = ICONS.map((c) => 'i.' + c).join(',');
const MIN_MS = 600; // visible even for a very fast answer
const WAIT_MS = 500; // no request started by then: stop (the click was not a request)

let pending = 0;
let installed = false;
const spinners = new Set();

function patch() {
    if (installed) return;
    installed = true;
    const done = () => { pending = Math.max(0, pending - 1); };
    const f = window.fetch?.bind(window);
    if (f) {
        window.fetch = (...a) => { pending++; return f(...a).finally(done); };
    }
    const send = XMLHttpRequest.prototype.send;
    XMLHttpRequest.prototype.send = function (...a) {
        pending++;
        let ended = false;
        const end = () => { if (!ended) { ended = true; done(); } };
        this.addEventListener('loadend', end);
        return send.apply(this, a);
    };
}

function spin(icon) {
    if (spinners.has(icon)) return;
    spinners.add(icon);
    icon.classList.add('spin-on');
    const t0 = Date.now();
    let started = false;
    const tick = () => {
        if (pending > 0) started = true;
        const age = Date.now() - t0;
        const finished = started ? pending === 0 && age >= MIN_MS : age >= WAIT_MS && pending === 0;
        if (finished || !icon.isConnected || age > 120000) {
            icon.classList.remove('spin-on');
            spinners.delete(icon);
            return;
        }
        setTimeout(tick, 120);
    };
    setTimeout(tick, 120);
}

function onClick(e) {
    const btn = e.target.closest?.('button, a.btn, .btn');
    if (!btn || btn.disabled) return;
    const icon = btn.querySelector(SELECTOR);
    if (icon) spin(icon);
}

export function installSpinOnBusy() {
    patch();
    document.addEventListener('click', onClick, true);
    return () => document.removeEventListener('click', onClick, true);
}
