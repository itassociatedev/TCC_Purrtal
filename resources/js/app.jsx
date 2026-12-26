import '../css/app.css';
import '../css/clinic-design.css';
import '../css/clinic-preferences.css';
import '../css/clinic-dark.css';
import './Utils/displayPreferences.mjs';
import './bootstrap';
import TaskProgress from './Components/Assets/TaskProgress';
import NotificationPopups from './Components/NotificationPopups';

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

// Lost connection while saving: say so and keep the page, with its form and photos, as it is.
// Background refreshes are GET requests and stay silent.
router.on('exception', (event) => {
    const { code, config } = event.detail.exception ?? {};
    if (code !== 'ERR_NETWORK' || config?.method === 'get') return;
    event.preventDefault();
    window.dispatchEvent(new CustomEvent('flash-toast', {
        detail: { type: 'error', message: 'No connection, so this may not have been saved. Keep this page open and try again when you are back online.' },
    }));
});

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

createInertiaApp({
    title: (title) => title,
    resolve: (name) =>
        resolvePageComponent(
            `./Pages/${name}.jsx`,
            import.meta.glob('./Pages/**/*.jsx'),
        ),
    setup({ el, App, props }) {
        const root = createRoot(el);

        root.render((
            <>
                <App {...props} />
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