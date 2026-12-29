import { useEffect, useMemo, useRef, useState } from 'react';
import { usePage } from '@inertiajs/react';
import ProgressBar from '@/Components/Assets/ProgressBar';
import useLive, { reloadProps } from '@/Utils/useLive';
import { applyChanges } from '@/Utils/assetChanges.mjs';
import { fewAtOnce, idsFrom, keptRows, partOf, rowsFrom } from '@/Utils/assetRows.mjs';

// What this tab already received, per page. Coming back to a page shows it at once, and the server sends only the parts that changed.
let owner = null;
const received = new Map();

function receivedFor(page, user) {
    if (owner !== user) received.clear();
    owner = user;
    if (!received.has(page)) received.set(page, { rows: new Map(), versions: new Map() });
    return received.get(page);
}

/** The ids of each part. By id, not by place in the list, so a new or edited asset changes one part and not every part after it. Newest first. */
function inParts(ids) {
    const parts = new Map();
    ids.forEach(id => {
        const number = partOf(id);
        parts.has(number) ? parts.get(number).push(id) : parts.set(number, [id]);
    });
    return [...parts].sort(([a], [b]) => b - a);
}

/**
 * Every asset of a page: it opens with the first ones and fetches the rest in parts. After a save the earlier rows stay
 * on screen until the new ones are in. A later visit shows the copy this device kept, and only parts that changed are sent.
 * `loading` is true only while some assets were never received.
 * While the page is open, what others save comes in by itself, only the changed assets.
 */
export default function useAssetRows(page, first, steps) {
    const user = usePage().props.auth?.user?.id;
    const ids = useMemo(() => idsFrom(steps), [steps]);
    const known = useRef(null);
    known.current ??= receivedFor(page, user);
    const { rows: rowsById, versions } = known.current;
    const order = useRef(ids); // ids, plus what others added or took away since
    const inOrder = () => order.current.map(id => rowsById.get(id)).filter(Boolean);
    const take = () => {
        first.forEach(row => rowsById.set(row.id, row));
        return { rows: inOrder(), received: first.length, complete: ids.every(id => rowsById.has(id)), failed: false };
    };
    const [state, setState] = useState(take);
    const [attempt, setAttempt] = useState(0);

    useEffect(() => {
        const stop = new AbortController();
        order.current = ids;
        setState(take());

        (async () => {
            if (first.length >= ids.length) return;
            try {
                if (!versions.size) {
                    const fresh = new Set(first.map(row => row.id));
                    for (const kept of await keptRows.read(page, user)) {
                        rowsFrom(kept.data).forEach(row => fresh.has(row.id) || rowsById.set(row.id, row));
                        versions.set(kept.part, kept.version);
                    }
                    if (stop.signal.aborted) return;
                    if (versions.size) setState(old => ({ ...old, rows: inOrder(), complete: ids.every(id => rowsById.has(id)) }));
                }
                let count = 0;
                await fewAtOnce(inParts(ids), async ([number, part]) => {
                    const { data, status, headers } = await window.axios.post(route('admin.assets.rows', page), { part: number, have: versions.get(number) }, { signal: stop.signal });
                    if (status !== 204) {
                        const sent = new Map(rowsFrom(data).map(row => [row.id, row]));
                        part.forEach(id => (sent.has(id) ? rowsById.set(id, sent.get(id)) : rowsById.delete(id))); // archived or moved out of reach meanwhile
                        versions.set(number, headers['x-rows-version']);
                        keptRows.save(page, user, number, headers['x-rows-version'], data);
                    }
                    count += part.length;
                    setState(old => ({ ...old, received: count }));
                });
                setState({ rows: inOrder(), received: ids.length, complete: true, failed: false });
            } catch {
                if (!stop.signal.aborted) setState(old => ({ ...old, failed: true }));
            }
        })();

        return () => stop.abort();
    }, [first, ids, attempt]);

    useLive(['assets'], async marks => {
        const { data } = await window.axios.get(route('admin.assets.live', page), { params: { since: marks.assets }, background: true, timeout: 30000 });
        const next = data.full ? null : applyChanges(page, order.current, rowsById, data);
        if (!next) return reloadProps(['assets', 'assetIds']); // too much changed, or something slipped through: read the list again
        if (data.rows.length || next.length !== order.current.length) {
            order.current = next;
            setState(old => ({ ...old, rows: inOrder() }));
        }
        return { assets: data.mark };
    }, () => !state.complete);

    const retry = () => setAttempt(number => number + 1);
    useEffect(() => {
        if (!state.failed) return undefined;
        window.addEventListener('online', retry);
        return () => window.removeEventListener('online', retry);
    }, [state.failed]);

    return { ...state, loading: !state.complete, inParts: first.length < ids.length, total: order.current.length, retry };
}

/** Stays in place after loading, with the same height, so the list below it does not jump. */
export function AssetRowsNotice({ rows, className = 'mb-4' }) {
    if (!rows.inParts && !rows.failed) return null;
    const busy = rows.loading && !rows.failed;
    return (
        <div className={`relative overflow-hidden rounded-lg border px-4 py-2 text-sm ${rows.failed ? 'border-amber-200 bg-amber-50 text-amber-900' : busy ? 'border-indigo-200 bg-indigo-50 text-indigo-900' : 'border-transparent text-gray-500'} ${className}`}>
            <p role="status" className="flex min-h-[2.5rem] items-center tabular-nums sm:min-h-0">
                {rows.failed ? (
                    <span>The asset list could not be fully loaded, so it may be out of date or incomplete. <button type="button" onClick={rows.retry} className="font-semibold underline">Try again</button></span>
                ) : busy
                    ? `Loading ${rows.received.toLocaleString()} of ${rows.total.toLocaleString()} assets. The list is not complete yet.`
                    : `All ${rows.total.toLocaleString()} assets are loaded.`}
            </p>
            {busy && <ProgressBar value={(rows.received / rows.total) * 100} label="Loading assets" className="absolute inset-x-0 bottom-0 h-1" />}
        </div>
    );
}
