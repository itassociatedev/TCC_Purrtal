import { useEffect, useRef, useState } from 'react';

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

    return { ...state, loading: !state.complete, total: ids.length, retry: () => setAttempt(number => number + 1) };
}

export function AssetRowsNotice({ rows, className = 'mb-4' }) {
    if (!rows.loading && !rows.failed) return null;
    return (
        <div role="status" className={`rounded-lg border border-indigo-200 bg-indigo-50 px-4 py-3 text-sm font-semibold text-indigo-900 ${className}`}>
            {rows.failed ? (
                <>The asset list could not be fully loaded, so it may be out of date or incomplete. <button type="button" onClick={rows.retry} className="underline">Try again</button></>
            ) : (
                <>
                    Loading assets: {rows.received.toLocaleString()} of {rows.total.toLocaleString()}. Totals and searches are complete when this is done.
                    <div className="mt-2 h-1.5 overflow-hidden rounded-full bg-indigo-100"><div className="h-full bg-indigo-600" style={{ width: `${(rows.received / rows.total) * 100}%` }} /></div>
                </>
            )}
        </div>
    );
}
