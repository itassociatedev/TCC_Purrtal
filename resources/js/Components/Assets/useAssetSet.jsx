import { useEffect, useRef, useState } from 'react';

/**
 * The newest row of the asset open in a window, and every asset of its set. The list only has the page on screen, so the
 * rest of the set is fetched when the window opens. version: changes when others saved something.
 */
export default function useAssetSet(asset, version) {
    const [found, setFound] = useState({ id: null, rows: [] });
    const [attempt, setAttempt] = useState(0);
    const opened = useRef({});
    if (opened.current.id !== asset?.id) opened.current = { id: asset?.id, version };
    const needed = Boolean(asset) && (asset.set_size > 0 || version !== opened.current.version);

    useEffect(() => {
        if (!needed) return undefined;
        const stop = new AbortController();
        const again = () => setAttempt(number => number + 1);
        window.axios.get(route('admin.assets.details', asset.id), { signal: stop.signal })
            .then(({ data }) => { if (Array.isArray(data)) setFound({ id: asset.id, rows: data }); })
            .catch(() => { if (!stop.signal.aborted) window.addEventListener('online', again, { once: true, signal: stop.signal }); });
        return () => stop.abort();
    }, [asset?.id, needed, version, attempt]);

    if (!asset) return { asset: null, rows: [] };
    // Another asset of the same set can be opened in the window: its set is here already.
    const rows = found.rows.some(row => row.id === asset.id) ? found.rows : [asset];
    return { asset: (found.id === asset.id && rows.find(row => row.id === asset.id)) || asset, rows };
}
