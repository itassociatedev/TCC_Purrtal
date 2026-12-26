import { useEffect, useRef, useState } from 'react';
import ProgressBar from '@/Components/Assets/ProgressBar';

const PART = 2000; // App\Support\AssetPageRows::PART

/**
 * Every asset of a page: it opens with the first ones and fetches the rest in parts. After a save the earlier rows stay
 * on screen until the new ones are in. `loading` is true only while some assets were never received.
 */
export default function useAssetRows(page, first, ids) {
    const known = useRef(new Map());
    const inOrder = () => ids.map(id => known.current.get(id)).filter(Boolean);
    const [state, setState] = useState(() => {
        first.forEach(row => known.current.set(row.id, row));
        return { rows: inOrder(), received: first.length, complete: first.length >= ids.length, failed: false };
    });
    const [attempt, setAttempt] = useState(0);

    useEffect(() => {
        const stop = new AbortController();
        first.forEach(row => known.current.set(row.id, row));
        const fresh = new Set(first.map(row => row.id));
        const rest = ids.filter(id => !fresh.has(id));
        const complete = ids.every(id => known.current.has(id));
        setState({ rows: inOrder(), received: first.length, complete, failed: false });

        (async () => {
            try {
                const missing = new Set();
                for (let start = 0; start < rest.length; start += PART) {
                    const part = rest.slice(start, start + PART);
                    const { data } = await window.axios.post(route('admin.assets.rows', page), { ids: part }, { signal: stop.signal });
                    const received = new Map(data.map(row => [row.id, row]));
                    part.forEach(id => (received.has(id) ? known.current.set(id, received.get(id)) : missing.add(id)));
                    setState(old => ({ ...old, received: first.length + start + part.length }));
                }
                missing.forEach(id => known.current.delete(id)); // archived or moved out of reach meanwhile
                if (rest.length) setState({ rows: inOrder(), received: ids.length, complete: true, failed: false });
            } catch {
                if (!stop.signal.aborted) setState(old => ({ ...old, failed: true }));
            }
        })();

        return () => stop.abort();
    }, [first, ids, attempt]);

    return { ...state, loading: !state.complete, inParts: first.length < ids.length, total: ids.length, retry: () => setAttempt(number => number + 1) };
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
