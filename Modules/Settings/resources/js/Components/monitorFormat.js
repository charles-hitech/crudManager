// Shared formatting helpers for the System Monitor pages.
export function bytes(n) {
    if (n == null) return '—';
    const u = ['B', 'KB', 'MB', 'GB', 'TB'];
    let i = 0;
    let v = Number(n);
    while (v >= 1024 && i < u.length - 1) { v /= 1024; i++; }
    return `${v.toFixed(i ? 1 : 0)} ${u[i]}`;
}

export const num = (n) => Number(n ?? 0).toLocaleString();

export function barClass(p) {
    return p >= 90 ? 'bg-danger' : p >= 75 ? 'bg-warning' : 'bg-success';
}
