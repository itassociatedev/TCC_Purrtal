/**
 * Keeps the site usable on mobile data. A request that never reached the server, or whose answer was lost, is sent again by
 * itself; a save carries a key, so the server does it once however often it arrives (App\Http\Middleware\SaveOnce).
 */
const WAITS = [2000, 4000, 8000, 15000, 30000];
const SLOW_AFTER = 8000;
const STILL_SAVING = 'x-still-saving';

/** Saves the server recognises when they come twice. Other modules' saves are never repeated. */
const SAVES = /^\/(admin\/assets|asset-photo-review|asset-photos|my-assets|tickets)(\/|$)/;

export const SIGNED_OUT = 'Your login has ended, so this was not saved. Sign in again in a new tab, then come back and save.';

const listeners = new Set();
const waiting = new Set();
const running = new Map();
const lostSaves = new Map();
let current = 'ok';

const pathOf = config => new URL(config.url, window.location.href).pathname;
/** A save of an asset or ticket page. */
export const isAssetSave = config => SAVES.test(pathOf(config));
const isRead = config => (config.method || 'get').toLowerCase() === 'get' || /\/admin\/assets\/(rows\/|search$)/.test(config.url);

export function canRepeat(config) {
    if (config.background) return false;
    if (isRead(config)) return !header(config, 'X-Inertia-Partial-Data'); // timed refreshes simply come round again
    return Boolean(header(config, 'X-Save-Key'));
}

const header = (config, name) => config.headers?.get?.(name) ?? config.headers?.[name];

/** The same save typed twice gives the same text, so a second try after a lost answer keeps its first key. */
export function describeSave(config) {
    const { data } = config;
    const body = typeof FormData !== 'undefined' && data instanceof FormData
        ? [...data.entries()].map(([name, value]) => [name, typeof value === 'object' ? `${value.name}:${value.size}:${value.lastModified}` : value])
        : data ?? null;
    return JSON.stringify([config.method, config.url, body], (key, value) => (typeof File !== 'undefined' && value instanceof File ? `${value.name}:${value.size}:${value.lastModified}` : value));
}

export const newKey = () => globalThis.crypto?.randomUUID?.() ?? `${Date.now()}-${Math.random().toString(36).slice(2)}${Math.random().toString(36).slice(2)}`;

function state() {
    if (typeof navigator !== 'undefined' && navigator.onLine === false) return 'offline';
    if (waiting.size) return 'retrying';
    return [...running.values()].some(request => request.slow) ? 'slow' : 'ok';
}
function changed() {
    const next = state();
    if (next === current) return;
    current = next;
    listeners.forEach(listener => listener(next));
}
export const connectionState = () => current;
export const onConnection = listener => { listeners.add(listener); return () => listeners.delete(listener); };
export const isBusy = () => running.size + waiting.size > 0;

/** Mobile data, data saver or an unknown connection (Safari does not say). */
export function isLightConnection() {
    const link = navigator.connection;
    return !link || link.saveData || link.type === 'cellular' || link.effectiveType !== '4g' || link.downlink < 5;
}

/** Waits, or less when the phone says the connection is back. Stops when the request is cancelled. */
function pause(ms, signal) {
    return new Promise(resolve => {
        const done = () => {
            clearTimeout(timer);
            window.removeEventListener('online', done);
            signal?.removeEventListener?.('abort', done);
            resolve();
        };
        const timer = setTimeout(done, ms);
        window.addEventListener('online', done);
        signal?.addEventListener?.('abort', done);
    });
}

export function watchConnection(axios, signedOut = () => {}) {
    const start = config => {
        if (config.background) return;
        const request = { slow: false };
        request.timer = setTimeout(() => { request.slow = true; changed(); }, SLOW_AFTER);
        running.set(config, request);
    };
    const end = config => {
        const request = running.get(config);
        if (!request) return;
        clearTimeout(request.timer);
        running.delete(config);
        changed();
    };

    axios.interceptors.request.use(config => {
        if (!isRead(config) && SAVES.test(pathOf(config)) && !header(config, 'X-Save-Key')) {
            config.saveText = describeSave(config);
            config.headers.set('X-Save-Key', lostSaves.get(config.saveText) ?? newKey());
        }
        start(config);
        return config;
    });

    axios.interceptors.response.use(response => {
        end(response.config);
        lostSaves.delete(response.config.saveText);
        return response;
    }, async error => {
        const { config, response } = error;
        if (!config) throw error;
        end(config);
        // The page was open longer than the login lasts. Asking who is signed in also renews the key every save needs.
        if (response?.status === 419 && isAssetSave(config) && !config.signedInAgain) {
            const { data } = await axios.get('/signed-in', { background: true }).catch(() => ({}));
            if (data?.signed_in) return axios({ ...config, signedInAgain: true });
            signedOut(config);
            if (response.data?.message) response.data.message = SIGNED_OUT;
        }
        const stillSaving = response?.headers?.[STILL_SAVING];
        const lost = error.code === 'ERR_NETWORK' || error.code === 'ETIMEDOUT' || stillSaving;
        const tries = config.tries ?? 0;
        if (!lost) lostSaves.delete(config.saveText);
        else if (config.saveText) lostSaves.set(config.saveText, header(config, 'X-Save-Key'));
        if (!lost || !canRepeat(config) || tries >= WAITS.length || config.signal?.aborted) throw error;

        waiting.add(config);
        changed();
        await pause(WAITS[tries], config.signal);
        waiting.delete(config);
        changed();
        if (config.signal?.aborted) throw new axios.CanceledError(null, config);
        return axios({ ...config, tries: tries + 1 });
    });

    window.addEventListener('online', changed);
    window.addEventListener('offline', changed);
    changed();
}
