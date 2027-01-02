import '../css/app.css';
import '../css/clinic-design.css';
import '../css/clinic-preferences.css';
import '../css/clinic-dark.css';
import './Utils/displayPreferences.mjs';
import './bootstrap';
import TaskProgress from './Components/Assets/TaskProgress';
import NotificationPopups from './Components/NotificationPopups';
import ConnectionNotice from './Components/ConnectionNotice';
import { keptRows } from './Utils/assetRows.mjs';
import { isAssetSave, isBusy, isLightConnection } from './Utils/connection.mjs';

import { createInertiaApp, router } from '@inertiajs/react';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createRoot } from 'react-dom/client';

// =========================================================================
// GLOBAL TIMEZONE ENFORCEMENT (PST / ASIA/MANILA)
// =========================================================================
// 1. Save the original native Javascript time functions
const originalDateString = Date.prototype.toLocaleDateString;
const originalTimeString = Date.prototype.toLocaleTimeString;

// 2. Override them globally to strictly default to Philippine Standard Time
Date.prototype.toLocaleDateString = function (locales = 'en-US', options = {}) {
    return originalDateString.call(this, locales, { 
        timeZone: 'Asia/Manila', 
        ...options 
    });
};

Date.prototype.toLocaleTimeString = function (locales = 'en-US', options = {}) {
    return originalTimeString.call(this, locales, { 
        timeZone: 'Asia/Manila', 
        ...options 
    });
};
// =========================================================================

const say = message => window.dispatchEvent(new CustomEvent('flash-toast', { detail: { type: 'error', message } }));

// Still no connection after the automatic tries (Utils/connection.mjs): say so and keep the page, with its form and photos, as it is.
// Background refreshes ask for part of a page and stay silent.
router.on('exception', (event) => {
    const { code, config } = event.detail.exception ?? {};
    if (code !== 'ERR_NETWORK') return;
    event.preventDefault();
    if (config?.method !== 'get') say('No connection, so this may not have been saved. Keep this page open and try again when you are back online.');
    else if (!config.headers?.['X-Inertia-Partial-Data']) say('No connection, so the page could not be opened. You are still on the same page. Try again when you are back online.');
});

// The login ended while a form was open: ConnectionNotice says so, and the form stays as it is.
router.on('invalid', event => {
    if (event.detail.response?.status === 419 && isAssetSave(event.detail.response.config)) event.preventDefault();
});

// Signed out, on purpose or because the login ended: the next person on this device must not find the asset list.
router.on('navigate', event => event.detail.page.props.auth?.user || keptRows.clear());

if (window.isSecureContext && 'serviceWorker' in navigator) {
    navigator.serviceWorker.register('/service-worker.js').catch(() => {});
    // On a first visit the page's files arrive before the worker that keeps them. Hand them over, from the browser's own copy.
    if (!navigator.serviceWorker.controller) {
        navigator.serviceWorker.addEventListener('controllerchange', async () => {
            const files = new Set(performance.getEntriesByType('resource').map(entry => entry.name).filter(url => url.startsWith(`${location.origin}/build/assets/`)));
            for (const url of files) await fetch(url, { cache: 'force-cache' }).catch(() => {});
        }, { once: true });
    }
}

const pages = import.meta.glob('./Pages/**/*.jsx');
const wait = ms => new Promise(resolve => setTimeout(resolve, ms));

// A page's code can fail to arrive on a weak connection, or be gone after an update of the site.
async function openPage(name) {
    for (let tries = 0; ; tries++) {
        try {
            return await resolvePageComponent(`./Pages/${name}.jsx`, pages);
        } catch (error) {
            if (!pages[`./Pages/${name}.jsx`] || tries === 3) {
                say('This page could not be opened. Refresh it when the connection is better.');
                throw error;
            }
            await wait(1500 * 2 ** tries);
        }
    }
}

// The next pages' code, fetched once this page is quiet, so it never competes with what the user is waiting for.
// On mobile data only the asset pages, and only for someone who is in them.
window.addEventListener('load', async () => {
    do await wait(3000); while (isBusy() || document.hidden);
    if (!isLightConnection()) {
        window.dispatchEvent(new Event('prefetch-pages'));
        return;
    }
    if (navigator.connection?.saveData || !window.location.pathname.startsWith('/admin/asset')) return;
    for (const path of Object.keys(pages).filter(path => /Admin\/(Asset(s|Approvals|History|Entry|MissingDetails)|ArchivedAssets)\.jsx$/.test(path))) {
        await pages[path]().catch(() => {});
    }
});

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

createInertiaApp({
    title: (title) => title,
    resolve: openPage,
    setup({ el, App, props }) {
        const root = createRoot(el);

        root.render((
            <>
                <App {...props} />
                <ConnectionNotice />
                {/* Lower right, outside the page, so both stay while the user moves around. */}
                <div className="pointer-events-none fixed bottom-4 right-4 z-[60] flex w-80 max-w-[calc(100vw-2rem)] flex-col gap-3">
                    <NotificationPopups />
                    <TaskProgress />
                </div>
            </>
        ));
    },
    progress: {
        color: 'var(--page-bar)', // app.css; shown after 250 ms, so quick pages show no bar
    },
});