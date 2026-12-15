// JSON calls for the CRUD Builder pages. Resolves { ok, status, body } and never throws on an HTTP error.
const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content ?? '';

export async function api(url, method = 'GET', data = null, headers = {}) {
    const res = await fetch(url, {
        method,
        credentials: 'same-origin',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf(), ...headers },
        body: data === null ? undefined : JSON.stringify(data),
    });
    const body = await res.json().catch(() => ({}));
    return { ok: res.ok, status: res.status, body };
}

/** Laravel validation errors ({ field: [msg] }) -> { field: msg }. */
export function fieldErrors(body) {
    const out = {};
    for (const [k, v] of Object.entries(body?.errors ?? {})) out[k] = Array.isArray(v) ? v[0] : String(v);
    return out;
}

export const errorText = (r) => r.body?.message || (r.body?.errors ? Object.values(r.body.errors)[0]?.[0] : '') || `Request failed (${r.status}).`;
