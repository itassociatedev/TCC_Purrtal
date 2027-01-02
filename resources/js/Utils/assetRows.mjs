/** The other half of App\Support\AssetPageRows, and the copy of the asset rows this device keeps between visits. */
export const PART = 2000;
export const partOf = id => Math.floor(id / PART);

export function idsFrom(steps) {
    let id = 0;
    return steps.map(step => (id += step));
}

export function rowsFrom({ ids, same, fields }) {
    const lists = Object.entries(fields);
    return idsFrom(ids).map((id, index) => {
        const row = { id, ...same };
        for (const [field, values] of lists) row[field] = values[index];
        return row;
    });
}

/** Runs `work` for every item, a few at a time: one after another, each part would wait for its own trip to the server. */
export async function fewAtOnce(items, work, limit = 3) {
    const line = [...items];
    await Promise.all(Array.from({ length: Math.min(limit, line.length) }, async () => {
        while (line.length) await work(line.shift());
    }));
}

const DAYS_KEPT = 7;
const NAME = 'purrtal-asset-rows';

function store() {
    return new Promise((resolve, reject) => {
        const request = indexedDB.open(NAME, 1);
        request.onupgradeneeded = () => request.result.createObjectStore('parts', { keyPath: ['page', 'part'] });
        request.onsuccess = () => {
            request.result.onversionchange = () => request.result.close();
            resolve(request.result);
        };
        request.onerror = () => reject(request.error);
    });
}

let opened;
async function run(mode, work) {
    const database = await (opened ??= store());
    return new Promise((resolve, reject) => {
        const transaction = database.transaction('parts', mode);
        const request = work(transaction.objectStore('parts'));
        transaction.oncomplete = () => resolve(request?.result);
        transaction.onerror = transaction.onabort = () => reject(transaction.error);
    });
}

/** Every use is a bonus: without the copy (private window, full device) the rows simply come from the server. */
export const keptRows = {
    /** The parts of a page this user received here in the last days. Anyone else's are removed. */
    async read(page, user) {
        try {
            const all = await run('readonly', parts => parts.getAll(IDBKeyRange.bound([page], [page, []])));
            const oldest = Date.now() - DAYS_KEPT * 86400000;
            if (all.some(part => part.user !== user || part.at < oldest)) {
                await keptRows.clear();
                return [];
            }
            return all;
        } catch {
            return [];
        }
    },
    save: (page, user, part, version, data) => run('readwrite', parts => parts.put({ page, part, user, version, data, at: Date.now() })).catch(() => {}),
    clear: () => run('readwrite', parts => parts.clear()).catch(() => {}),
};
