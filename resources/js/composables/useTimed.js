// Response time of a test / check button: the browser's round trip (network + server), shown next to the result.
//
//   const lap = startTimer();            // right before the request
//   ... await fetch(...) ...
//   result.value = { ok, text, ms: lap() };   // ms right after the answer (also for failures)
//
// or:  const { value, ms } = await timed(() => fetch(...));   (on a thrown error, err.ms is set and the error is rethrown)

const now = () => (typeof performance !== 'undefined' ? performance.now() : Date.now());

/** Returns a function that gives the whole milliseconds since startTimer() was called. */
export function startTimer() {
    const t0 = now();
    return () => Math.max(0, Math.round(now() - t0));
}

export async function timed(run) {
    const lap = startTimer();
    try {
        const value = await run();
        return { value, ms: lap() };
    } catch (e) {
        if (e && typeof e === 'object') e.ms = lap();
        throw e;
    }
}

/** fast under half a second, ok under 1.5 s, slow from there. */
export function speedClass(ms) {
    return ms < 500 ? 'fast' : ms < 1500 ? 'ok' : 'slow';
}

/** 842 -> "842 ms", 1240 -> "1.24 s". */
export function fmtMs(ms) {
    return ms < 1000 ? `${Math.round(ms)} ms` : `${(ms / 1000).toFixed(2).replace(/\.?0+$/, '')} s`;
}
