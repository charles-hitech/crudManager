import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import vue from '@vitejs/plugin-vue';

import path from 'path';
import { fileURLToPath } from 'url';

export default defineConfig({
    resolve: { alias: { '@': fileURLToPath(new URL('./resources/js', import.meta.url)).split(path.sep).join('/') } },
    build: {
        rollupOptions: {
            // Vue and Inertia rarely change: their own file stays cached (browser + service worker) when only our code changes.
            output: {
                manualChunks: (id) => (/node_modules[\\/](vue|@vue|@inertiajs)[\\/]/.test(id) ? 'vendor' : undefined),
            },
        },
    },
    plugins: [
        laravel({
            input: ['resources/js/app.js'],
            refresh: false, // no full browser reload when blade/PHP files change (Vue edits still hot-update)
        }),
        vue({
            template: {
                transformAssetUrls: { base: null, includeAbsolute: false },
            },
        }),
    ],
});
