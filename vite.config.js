import { defineConfig, loadEnv } from 'vite';
import laravel from 'laravel-vite-plugin';
import vue from '@vitejs/plugin-vue';
import vuetify from 'vite-plugin-vuetify';

export default defineConfig(({ mode }) => {
    const env = loadEnv(mode, process.cwd(), '');

    return {
        plugins: [
            laravel({
                input: ['resources/js/app.js'],
                refresh: true,
            }),
            vue(),
            vuetify({ autoImport: true }),
        ],
        resolve: {
            alias: { '@': '/resources/js' },
        },
        server: {
            host: env.VITE_HOST || 'localhost',
            port: parseInt(env.VITE_DEV_PORT || '5173'),
            hmr: { host: env.VITE_HMR_HOST || undefined },
            watch: {
                ignored: ['**/storage/framework/views/**'],
            },
        },
        test: {
            environment: 'jsdom',
            globals: true,
            include: ['resources/js/**/*.test.js'],
            server: { deps: { inline: ['vuetify'] } },
        },
    };
});
