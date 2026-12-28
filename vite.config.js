import { defineConfig, loadEnv } from 'vite';
import laravel from 'laravel-vite-plugin';
import react from '@vitejs/plugin-react';

// Without this the small shared parts become some 20 files of under 2 KB, and on a phone each one costs a trip to the server.
const parts = /\/resources\/js\/(Components\/(ApplicationLogo|PrimaryButton|SecondaryButton|DangerButton|TextInput|InputLabel|InputError|SelectInput|Checkbox|PaginationControls|PageNumberInput|SortTh|LineIcon|useDisplayPreferences|useTicketNotificationSounds|ticketNotificationSounds)|Utils\/(sortRows|date))\./;
const modals = /\/resources\/js\/(Components\/(Modal|ConfirmModal)|Utils\/useConfirm)\.|\/node_modules\/(@headlessui|@react-aria|@react-stately|@floating-ui|use-sync-external-store|@tanstack)\//;
const assetParts = /\/resources\/js\/(Components\/Assets\/(AssetSetField|AssetSetPicker|SharedTeamField|BrokenPhotoField|AssetPicker|ProgressBar)|Utils\/(assetFindings|assetPhotoUrl|assetSets|smallerPhoto)|Pages\/Admin\/AssetImageSourceButtons)\./;
// Changes only when a package is updated, so phones keep it through updates of the site.
const vendor = /vite\/preload-helper|\/node_modules\/(react|react-dom|scheduler|@inertiajs|axios|lodash-es|laravel-vite-plugin|laravel-precognition|qs|side-channel[\w-]*|object-inspect|get-intrinsic|get-proto|call-[\w-]+|es-[\w-]+|dunder-proto|function-bind|gopd|has-symbols|hasown|math-intrinsics)\//;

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
                    manualChunks: id => (vendor.test(id) && 'vendor') || (parts.test(id) && 'parts') || (modals.test(id) && 'modals') || (assetParts.test(id) && 'asset-parts') || undefined,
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
