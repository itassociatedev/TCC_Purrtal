import { newKey } from './connection.mjs';

/**
 * Photos taken in a photo round wait here, on the phone, and are sent one by one behind the page. They outlive a refresh.
 * Each has a key, so the server saves it once even when its answer got lost (App\Http\Middleware\SaveOnce).
 */
const WAITS = [2000, 4000, 8000, 15000, 30000, 60000];
const SERVER_TRIES = 5; // a photo the server keeps failing on must not hold up the others forever
const TIMEOUT = 5 * 60 * 1000;

const sentName = user => `photos-sent:${user}`;
const readSent = user => { try { return JSON.parse(localStorage.getItem(sentName(user))) ?? []; } catch { return []; } };
const writeSent = (user, sent) => { try { localStorage.setItem(sentName(user), JSON.stringify(sent)); } catch { /* only used to show what was sent */ } };

/** The phone's own storage. Photos are kept as plain bytes: Safari can lose a stored file. */
export function phoneStore() {
    let opened;
    const open = () => opened ??= new Promise((resolve, reject) => {
        const request = indexedDB.open('purrtal-photos', 1);
        request.onupgradeneeded = () => request.result.createObjectStore('photos', { keyPath: 'key' });
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error);
    });
    const run = async (mode, work) => {
        const database = await open();
        return new Promise((resolve, reject) => {
            const transaction = database.transaction('photos', mode);
            const request = work(transaction.objectStore('photos'));
            transaction.oncomplete = () => resolve(request.result);
            transaction.onerror = transaction.onabort = () => reject(transaction.error);
        });
    };
    return {
        put: photo => run('readwrite', photos => photos.put(photo)),
        get: key => run('readonly', photos => photos.get(key)),
        all: () => run('readonly', photos => photos.getAll()),
        remove: key => run('readwrite', photos => photos.delete(key)),
    };
}

export function createPhotoQueue({ user, store, send, waits = WAITS }) {
    let state = { photos: [], sent: readSent(user), signedOut: false, waiting: false, kept: true };
    const unsaved = new Map(); // photos the phone could not store
    const listeners = new Set();
    let running = false;
    let stopped = false;
    let wake = () => {};

    const set = next => { state = { ...state, ...next }; listeners.forEach(listener => listener()); };
    const change = (key, values) => set({ photos: state.photos.map(photo => (photo.key === key ? { ...photo, ...values } : photo)) });
    const drop = async key => {
        set({ photos: state.photos.filter(photo => photo.key !== key) });
        unsaved.delete(key);
        set({ kept: unsaved.size === 0 });
        await store.remove(key).catch(() => {});
    };
    const pause = ms => new Promise(resolve => {
        const timer = setTimeout(() => wake(), ms);
        wake = () => { clearTimeout(timer); wake = () => {}; resolve(); };
    });

    async function sendOne({ key, asset }) {
        const photo = unsaved.get(key) ?? await store.get(key).catch(() => null);
        if (!photo) return { refused: 'This photo is no longer on the phone. Please take it again.' };
        const form = new FormData();
        form.append('asset_id', asset.id);
        form.append('photo', new File([photo.bytes], photo.name, { type: photo.type }));
        try {
            await send(form, { headers: { 'X-Save-Key': key, Accept: 'application/json' }, background: true, timeout: TIMEOUT });
            return { sent: true };
        } catch (error) {
            const { status, data } = error.response ?? {};
            if (status === 401 || status === 419) return { signedOut: true };
            if (!status || [408, 409, 429].includes(status)) return { lost: true };
            if (status >= 500) return { failed: true };
            return { refused: Object.values(data?.errors ?? {}).flat()[0] || data?.message || 'This photo was not accepted.' };
        }
    }

    async function run() {
        if (running) return;
        running = true;
        let lost = 0;
        while (!stopped && !state.signedOut) {
            const photo = state.photos.find(one => one.state === 'waiting');
            if (!photo) break;
            change(photo.key, { state: 'sending' });
            const result = await sendOne(photo);
            if (stopped) break;
            if (result.sent) {
                lost = 0;
                const sent = [...state.sent, { key: photo.key, id: photo.asset.id }];
                writeSent(user, sent);
                set({ sent });
                await drop(photo.key);
            } else if (result.refused) {
                change(photo.key, { state: 'refused', reason: result.refused });
            } else if (result.signedOut) {
                change(photo.key, { state: 'waiting' });
                set({ signedOut: true });
            } else {
                const tries = (photo.tries ?? 0) + (result.failed ? 1 : 0);
                const gaveUp = tries >= SERVER_TRIES;
                // To the back of the line, so the others get their turn.
                set({ photos: [...state.photos.filter(one => one.key !== photo.key), { ...photo, tries, state: gaveUp ? 'refused' : 'waiting', reason: gaveUp ? 'The server could not save this photo.' : null }] });
                set({ waiting: true });
                await pause(waits[Math.min(lost++, waits.length - 1)]);
                set({ waiting: false });
            }
        }
        running = false;
    }

    const goOn = () => { wake(); run(); };
    const seen = () => { if (!document.hidden) goOn(); }; // a phone stops the page while its camera is open
    window.addEventListener('online', goOn);
    globalThis.document?.addEventListener('visibilitychange', seen);

    const ready = store.all().then(stored => {
        const known = new Set(state.photos.map(photo => photo.key));
        const earlier = stored.filter(photo => photo.user === user && !known.has(photo.key)).sort((a, b) => a.takenAt - b.takenAt);
        set({ photos: [...earlier.map(({ key, asset }) => ({ key, asset, state: 'waiting' })), ...state.photos] });
        run();
    }).catch(() => {});

    return {
        user,
        ready,
        subscribe: listener => { listeners.add(listener); return () => listeners.delete(listener); },
        snapshot: () => state,
        /** Resolves when the photo is safe on the phone; the sending goes on by itself. */
        async add(asset, file) {
            const key = newKey();
            const photo = { key, user, asset: { id: asset.id, name: asset.name, asset_tag: asset.asset_tag }, bytes: await file.arrayBuffer(), name: file.name, type: file.type, takenAt: Date.now() };
            try {
                await store.put(photo);
            } catch {
                unsaved.set(key, photo);
                set({ kept: false });
            }
            set({ photos: [...state.photos, { key, asset: photo.asset, state: 'waiting' }] });
            run();
            return key;
        },
        /** The photo itself, to match it to another asset. Null when it is no longer here. */
        async file(key) {
            const photo = unsaved.get(key) ?? await store.get(key).catch(() => null);
            return photo ? new File([photo.bytes], photo.name, { type: photo.type }) : null;
        },
        remove: drop,
        retry(key) {
            if (key) change(key, { state: 'waiting', tries: 0, reason: null });
            set({ signedOut: false });
            goOn();
        },
        forgetSent(keys) {
            const sent = state.sent.filter(photo => !keys.includes(photo.key));
            writeSent(user, sent);
            set({ sent });
        },
        stop() {
            stopped = true;
            wake();
            window.removeEventListener('online', goOn);
            globalThis.document?.removeEventListener('visibilitychange', seen);
        },
    };
}

let queue = null;

/** One queue for the whole visit, so photos keep going out on other pages too. */
export function photoQueueFor(user) {
    if (queue?.user !== user) {
        queue?.stop();
        queue = createPhotoQueue({ user, store: phoneStore(), send: (form, options) => window.axios.post(route('asset-photo-review.submit'), form, options) });
    }
    return queue;
}
