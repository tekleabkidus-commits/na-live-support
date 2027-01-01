import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import vue from '@vitejs/plugin-vue';
import tailwindcss from '@tailwindcss/vite';

// No external font/CDN inputs: all assets are local (parity + the egress
// allowlist stance of CLAUDE.md §3 applies to the browser bundle too).
export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/css/customer-page.css', 'resources/js/app.ts'],
            refresh: true,
        }),
        vue({
            template: {
                transformAssetUrls: {
                    base: null,
                    includeAbsolute: false,
                },
            },
        }),
        tailwindcss(),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
