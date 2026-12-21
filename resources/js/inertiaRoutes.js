// Which internal paths are served as Inertia (Vue) pages, so a link to them is a single-page navigation
// (no browser reload, no boot loader). Anything else falls back to a plain <a> (a normal full request).
//
// Keep in step with the backend: tests/Feature/SpaRoutesTest.php fails when a GET route that renders an Inertia
// page is not matched here.

/** Exact paths. */
export const INERTIA_ROUTES = [
    '/',
    '/analytics',
    '/orders',
    '/invoices',
    '/purchase-invoices',
    '/purchase-orders',
    '/payment-sync',
    '/inventory',
    '/products',
    '/product-mapping',
    '/product-stock',
    '/supplier-mapping',
    '/customer-mapping',
    '/brands',
    '/color-size-products',
    '/warehouses',
    '/sync-history',
    '/sync-records',
    '/logs',
    '/mode',
    '/settings',
    '/users',
    '/roles',
    '/profile',
    '/menu-manager',
    '/companies',
    '/workflow',
    '/notifications/all',
];

/** Everything below these prefixes is an Inertia page (lists, detail pages, tabs). */
export const INERTIA_PREFIXES = [
    '/sync-records/',
    '/users/',
    '/roles/',
    '/settings/',
];

/** Never an Inertia page: files, JSON APIs, auth endpoints. These stay plain links (full request). */
const PLAIN = [/^\/(login|logout)(\/|$)/, /^\/(api|v1|storage|broadcasting|up)(\/|$)/, /\/(export|download)(\/|$|\?)/, /\.(csv|xlsx?|pdf|zip|json|txt|sql)$/i];

/** Path (no query/hash) of an internal link, or null for external / non-path hrefs. */
export function internalPath(href) {
    if (typeof href !== 'string' || !href.startsWith('/') || href.startsWith('//')) return null;
    return href.split(/[?#]/)[0] || '/';
}

export function isInertiaRoute(href) {
    const path = internalPath(href);
    if (path === null) return false;
    if (PLAIN.some((re) => re.test(path))) return false;
    return INERTIA_ROUTES.includes(path) || INERTIA_PREFIXES.some((p) => path.startsWith(p));
}
