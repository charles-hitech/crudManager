import './bootstrap';
import { createApp, h } from 'vue';
import { createInertiaApp, http, router } from '@inertiajs/vue3';
import AppLayout from '@/Components/AppLayout.vue';
import { initEcho } from './echo';

// Pages live in resources/js/Pages (name "Foo") or in a module:
// Modules/<Module>/resources/js/Pages/<Page>.vue (name "<Module>::<Page>").
const appPages = import.meta.glob('./Pages/**/*.vue');
const modulePages = import.meta.glob('../../Modules/*/resources/js/Pages/**/*.vue');

function resolvePage(name) {
    if (name.includes('::')) {
        const [module, page] = name.split('::');
        const loader = modulePages[`../../Modules/${module}/resources/js/Pages/${page}.vue`];
        if (!loader) throw new Error(`Inertia page not found: ${name}`);
        return loader();
    }
    const loader = appPages[`./Pages/${name}.vue`];
    if (!loader) throw new Error(`Inertia page not found: ${name}`);
    return loader();
}

// Keep the CSRF <meta> tag (read by the plain fetch() calls in the sync pages) and axios in step with the session.
function syncCsrf(token) {
    if (!token) return;
    const meta = document.head.querySelector('meta[name="csrf-token"]');
    if (meta) meta.setAttribute('content', token);
    window.__http.defaults.headers.common['X-CSRF-TOKEN'] = token;
}
router.on('navigate', (event) => syncCsrf(event.detail.page.props.csrf));

// The server's readable CSRF cookie is "_xt", not Laravel's default "XSRF-TOKEN" (App\Http\Middleware\ValidateCsrfToken).
http.setClient({ xsrfCookieName: '_xt' });

createInertiaApp({
    progress: { delay: 250, color: 'var(--bs-primary, #29d)', showSpinner: false },
    resolve: async (name) => {
        const module = await resolvePage(name);
        const page = module.default;
        // Default layout unless the page opts out with `layout: null`.
        if (page.layout === undefined) page.layout = AppLayout;
        return module;
    },
    setup({ el, App, props, plugin }) {
        initEcho(props.initialPage?.props?.realtime?.client);
        createApp({ render: () => h(App, props) }).use(plugin).mount(el);
        document.getElementById('boot-loader')?.remove();
        // Inspect blocked (Settings > General): drop the markers technology-detect extensions read (Inertia data-page, Vue app handle).
        if (props.initialPage?.props?.app?.guard) {
            const hideMarkers = () => {
                el.removeAttribute('data-page');
                // Inertia 2 keeps the first page in <script data-page="app" type="application/json">; it is only read at start-up.
                document.querySelectorAll('script[data-page], script[data-inertia-devtools-id]').forEach((n) => n.remove());
                document.querySelectorAll('[data-v-app]').forEach((n) => n.removeAttribute('data-v-app'));
                try { delete el.__vue_app__; } catch (e) { /* ignore */ }
                // Dev / feature-flag globals that tell scanners "Vue".
                ['__VUE__', '__VUE_OPTIONS_API__', '__VUE_PROD_DEVTOOLS__', '__VUE_PROD_HYDRATION_MISMATCH_DETAILS__'].forEach((k) => { try { delete window[k]; } catch (e) { /* ignore */ } });
            };
            hideMarkers();
            // Vue puts the markers back on some renders: clean again when the root's attributes change.
            new MutationObserver(hideMarkers).observe(el, { attributes: true, attributeFilter: ['data-page', 'data-v-app'] });
        }
        // The switch changed since this page was loaded: guard.js is only added / removed on a full load, so reload once.
        const guard0 = !!props.initialPage?.props?.app?.guard;
        router.on('navigate', (event) => {
            if (!!event.detail.page.props.app?.guard !== guard0) window.location.reload();
        });
    },
});

// Register the service worker for everyone (not only after switching push on): it keeps the build files and the CDN
// styles in a cache, so the installed app / home screen shortcut opens without downloading them again. Needs https or localhost.
if ('serviceWorker' in navigator && window.isSecureContext) {
    window.addEventListener('load', () => {
        (window.requestIdleCallback || ((fn) => setTimeout(fn, 1500)))(() => navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(() => {}));
    });
}
