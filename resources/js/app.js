import './bootstrap';
import { createApp, h } from 'vue';
import { createInertiaApp, router } from '@inertiajs/vue3';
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
    window.axios.defaults.headers.common['X-CSRF-TOKEN'] = token;
}
router.on('navigate', (event) => syncCsrf(event.detail.page.props.csrf));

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
    },
});

// Register the service worker for everyone (not only after switching push on): it keeps the build files and the CDN
// styles in a cache, so the installed app / home screen shortcut opens without downloading them again. Needs https or localhost.
if ('serviceWorker' in navigator && window.isSecureContext) {
    window.addEventListener('load', () => {
        (window.requestIdleCallback || ((fn) => setTimeout(fn, 1500)))(() => navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(() => {}));
    });
}
