import { defineConfig, loadEnv } from 'vite';
import laravel from 'laravel-vite-plugin';
import react from '@vitejs/plugin-react';

export default defineConfig(({ mode }) => {
    const env = loadEnv(mode, process.cwd(), '');
    const appUrl = env.APP_URL || 'http://localhost';
    const hmrHost = env.VITE_HMR_HOST || new URL(appUrl).hostname;

    return {
        server: {
            host: '0.0.0.0', // Listen on all network interfaces
            port: 5173,
            strictPort: true,
            hmr: {
                host: hmrHost,
                clientPort: 5173,
            },
        },
        build: {
            rollupOptions: {
                output: {
                    // Libraries change rarely; keeping them in their own files means a deploy
                    // only makes browsers re-download the app code, not React and Inertia again.
                    manualChunks(id) {
                        if (!id.includes('node_modules')) return;
                        if (/node_modules\/(react|react-dom|scheduler)\//.test(id)) return 'vendor-react';
                        if (/node_modules\/(@inertiajs|axios|ziggy-js|laravel-vite-plugin)/.test(id)) return 'vendor-app';
                    },
                },
            },
        },
        plugins: [
            laravel({
                input: 'resources/js/app.jsx',
                refresh: true,
            }),
            react(),
        ],
    };
});
