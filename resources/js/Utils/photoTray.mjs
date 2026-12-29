import { newKey } from './connection.mjs';

/**
 * Photos dropped or picked on Submit Photo wait here, on the device, until each one is matched to an asset.
 * They outlive a refresh and use no internet. Submitting hands them to the photo queue (photoQueue.mjs).
 */

/** The picture and what is known about it are kept apart, so opening the tray reads only the small pictures. */
export function trayStore() {
    let opened;
    const open = () => opened ??= new Promise((resolve, reject) => {
        const request = indexedDB.open('purrtal-photo-tray', 1);
        request.onupgradeneeded = () => {
            request.result.createObjectStore('rows', { keyPath: 'key' });
            request.result.createObjectStore('files', { keyPath: 'key' });
        };
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error);
    });
    const run = async (mode, work) => {
        const database = await open();
        return new Promise((resolve, reject) => {
            const transaction = database.transaction(['rows', 'files'], mode);
            const request = work(transaction.objectStore('rows'), transaction.objectStore('files'));
            transaction.oncomplete = () => resolve(request.result);
            transaction.onerror = transaction.onabort = () => reject(transaction.error);
        });
    };
    return {
        put: (row, file) => run('readwrite', (rows, files) => { files.put(file); return rows.put(row); }),
        match: (key, asset) => run('readwrite', rows => {
            const found = rows.get(key);
            found.onsuccess = () => { if (found.result) rows.put({ ...found.result, asset }); };
            return found;
        }),
        file: key => run('readonly', (rows, files) => files.get(key)),
        all: () => run('readonly', rows => rows.getAll()),
        remove: key => run('readwrite', (rows, files) => { files.delete(key); return rows.delete(key); }),
    };
}

const small = asset => asset && { id: asset.id, name: asset.name, asset_tag: asset.asset_tag, branch: asset.branch };
const sourceOf = file => `${file.name}-${file.size}-${file.lastModified}`;

/** `prepare(file)` gives { file, thumb } or throws an Error whose message is shown to the person. */
export function createPhotoTray({ user, store, prepare }) {
    let state = { rows: [], ready: false, adding: null, refused: [], repeated: 0, kept: true };
    const unsaved = new Map(); // files the device could not store
    const listeners = new Set();
    let line = [];
    let running = null;
    let last = 0;

    const set = next => { state = { ...state, ...next }; listeners.forEach(listener => listener()); };
    const shown = ({ key, name, source, asset, addedAt, thumb }) => ({ key, name, source, asset: asset ?? null, addedAt, url: URL.createObjectURL(new Blob([thumb], { type: 'image/jpeg' })) });

    const ready = store.all().catch(() => []).then(stored => {
        const mine = stored.filter(row => row.user === user).sort((a, b) => a.addedAt - b.addedAt);
        set({ rows: [...mine.map(shown), ...state.rows], ready: true });
    });

    async function addOne(original) {
        const source = sourceOf(original);
        if (state.rows.some(row => row.source === source)) { set({ repeated: state.repeated + 1 }); return; }
        let photo;
        try {
            photo = await prepare(original);
        } catch (error) {
            set({ refused: [...state.refused, `${original.name}: ${error.message}`] });
            return;
        }
        const key = newKey();
        last = Math.max(last + 1, Date.now());
        // Plain bytes: Safari can lose a stored file.
        const row = { key, user, name: original.name, source, asset: null, addedAt: last, thumb: await photo.thumb.arrayBuffer() };
        try {
            await store.put(row, { key, bytes: await photo.file.arrayBuffer(), name: photo.file.name, type: photo.file.type });
        } catch {
            unsaved.set(key, photo.file);
        }
        set({ rows: [...state.rows, shown(row)], kept: unsaved.size === 0 });
    }

    // One at a time: a phone runs out of memory when it opens many large photos together.
    async function run() {
        await ready;
        while (line.length) {
            await addOne(line.shift());
            set({ adding: { done: state.adding.done + 1, total: state.adding.total } });
        }
        set({ adding: null });
        running = null;
    }

    return {
        user,
        ready,
        subscribe: listener => { listeners.add(listener); return () => listeners.delete(listener); },
        snapshot: () => state,
        /** Resolves when every photo is in the tray or refused. */
        add(files) {
            const list = [...files];
            if (!list.length) return running ?? Promise.resolve();
            line.push(...list);
            set(running
                ? { adding: { ...state.adding, total: state.adding.total + list.length } }
                : { adding: { done: 0, total: list.length }, refused: [], repeated: 0 });
            running ??= run();
            return running;
        },
        /** Pass null to take the match away. An asset has one photo, so another photo of it lets go. */
        async match(key, asset) {
            const changed = new Map([[key, small(asset) ?? null]]);
            if (asset) state.rows.forEach(row => { if (row.key !== key && row.asset?.id === asset.id) changed.set(row.key, null); });
            set({ rows: state.rows.map(row => (changed.has(row.key) ? { ...row, asset: changed.get(row.key) } : row)) });
            for (const [one, value] of changed) await store.match(one, value).catch(() => {});
        },
        async file(key) {
            if (unsaved.has(key)) return unsaved.get(key);
            const stored = await store.file(key).catch(() => null);
            return stored ? new File([stored.bytes], stored.name, { type: stored.type }) : null;
        },
        async remove(keys) {
            const gone = new Set(keys);
            state.rows.forEach(row => { if (gone.has(row.key)) URL.revokeObjectURL(row.url); });
            keys.forEach(key => unsaved.delete(key));
            set({ rows: state.rows.filter(row => !gone.has(row.key)), kept: unsaved.size === 0 });
            for (const key of keys) await store.remove(key).catch(() => {});
        },
        clearNotes: () => set({ refused: [], repeated: 0 }),
        /** Another person signed in: photos not yet read are dropped, the stored ones stay for their owner. */
        stop() {
            line = [];
            state.rows.forEach(row => URL.revokeObjectURL(row.url));
        },
    };
}

/** Moves matched photos to the queue. A photo leaves the tray only after the queue has it. Returns why it stopped early, or ''. */
export async function submitMatched(tray, queue, rows) {
    for (const row of rows) {
        // The queue holds a photo only in memory when the device is full: do not add more of those.
        if (!queue.snapshot().kept) return 'This device is out of space. The other photos stay here. Submit them after the first ones are sent.';
        const file = await tray.file(row.key);
        if (!file) return `${row.name} is no longer on this device. Remove it and add it again.`;
        await queue.add(row.asset, file);
        await tray.remove([row.key]);
    }
    return '';
}

const parts = text => String(text ?? '').toLowerCase().split(/[^a-z0-9]+/).filter(Boolean);

/** Finds the asset whose tag is in a file name, such as "ALB-00001 (2).jpg" or "alb00001.png". Null when none or more than one fits. */
export function tagFinder(assets) {
    const byTag = new Map();
    const remember = (name, asset) => byTag.set(name, byTag.has(name) && byTag.get(name) !== asset ? null : asset);
    let longest = 1;
    assets.forEach(asset => {
        const tag = parts(asset.asset_tag);
        // A tag of only digits would fit camera names such as IMG_4547.
        if (!/[a-z]/.test(tag.join('')) || !/\d/.test(tag.join(''))) return;
        longest = Math.max(longest, tag.length);
        remember(tag.join('-'), asset);
        if (tag.length > 1) remember(tag.join(''), asset);
    });
    return fileName => {
        const words = parts(String(fileName).replace(/\.[^.]+$/, ''));
        for (let length = Math.min(longest, words.length); length > 0; length--) {
            const found = new Set();
            for (let from = 0; from + length <= words.length; from++) {
                const name = words.slice(from, from + length).join('-');
                if (byTag.has(name)) found.add(byTag.get(name));
            }
            if (found.size) return found.size === 1 ? [...found][0] : null;
        }
        return null;
    };
}

/** What the file names say about the photos without an asset: a free asset to confirm, or why the named one can't be used. */
export function suggestionsFor(rows, find, isFree) {
    const used = new Set(rows.map(row => row.asset?.id).filter(Boolean));
    const result = new Map();
    rows.filter(row => !row.asset).forEach(row => {
        const asset = find(row.name);
        if (!asset) return;
        if (!isFree(asset.id)) result.set(row.key, { asset, problem: `${asset.asset_tag} already has a photo or one waiting.` });
        else if (used.has(asset.id)) result.set(row.key, { asset, problem: `Another photo here is already for ${asset.asset_tag}.` });
        else { used.add(asset.id); result.set(row.key, { asset, problem: '' }); }
    });
    return result;
}

/** Every word must be somewhere in the text, in any order. */
export const matchesWords = (text, search) => {
    const whole = String(text ?? '').toLowerCase();
    return search.trim().toLowerCase().split(/\s+/).every(word => whole.includes(word));
};
