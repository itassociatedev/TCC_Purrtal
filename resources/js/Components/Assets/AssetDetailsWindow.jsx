import { useEffect, useRef, useState } from 'react';
import Modal from '@/Components/Modal';
import SecondaryButton from '@/Components/SecondaryButton';
import AssetDetails from '@/Components/Assets/AssetDetails';
import { LoadingRows } from '@/Components/Assets/Loading';

/**
 * The details window for a page that only has the name, tag and place of its assets: the rest is fetched when it opens.
 * asset: a row of that page, or null when closed. View only; sets are changed on the Asset List.
 */
export default function AssetDetailsWindow({ asset, onClose }) {
    // Kept while the window fades out, so it does not go blank first.
    const last = useRef(asset);
    if (asset) last.current = asset;
    const opened = last.current;

    const [rows, setRows] = useState([]);
    const [shownId, setShownId] = useState(null);
    const [failed, setFailed] = useState(null);
    const [attempt, setAttempt] = useState(0);

    useEffect(() => {
        if (!asset) return undefined;
        const stop = new AbortController();
        setRows([]);
        setShownId(asset.id);
        setFailed(null);
        window.axios.get(route('admin.assets.details', asset.id), { signal: stop.signal, timeout: 30000 })
            .then(({ data }) => (Array.isArray(data) ? setRows(data) : setFailed('gone'))) // sent to another page: no access, or signed out
            .catch(error => {
                if (!stop.signal.aborted) setFailed([403, 404].includes(error.response?.status) ? 'gone' : 'connection');
            });
        return () => stop.abort();
    }, [asset?.id, attempt]);

    // The connection is back: try again without being asked.
    useEffect(() => {
        if (!asset || failed !== 'connection') return undefined;
        const retry = () => setAttempt(number => number + 1);
        window.addEventListener('online', retry);
        return () => window.removeEventListener('online', retry);
    }, [asset, failed]);

    // Another asset of the set can be open in the same window. Its row came with the first one.
    const details = rows.find(row => row.id === shownId);

    return (
        <Modal show={Boolean(asset)} onClose={onClose} maxWidth="3xl">
            {details ? <AssetDetails asset={details} assets={rows} onOpen={item => setShownId(item.id)} onClose={onClose} /> : opened && (
                <div className="p-5 sm:p-8">
                    <h2 className="break-words text-2xl font-black text-gray-900">{opened.name || 'Unnamed Asset'}</h2>
                    <p className="mt-1 text-sm font-bold uppercase tracking-wider text-indigo-600">{opened.asset_tag || 'No Asset Tag'}</p>
                    <div className="mt-6 border-t border-gray-200 pt-4">
                        {failed ? (
                            <p role="alert" className="text-sm text-gray-700">
                                {failed === 'gone' ? 'This asset is no longer available to you. It may have been moved or removed.' : 'The details could not be loaded. Check your connection, then try again.'}
                            </p>
                        ) : <LoadingRows rows={5} label="Loading the asset details…" />}
                    </div>
                    <div className="mt-6 flex flex-wrap justify-end gap-3">
                        {failed === 'connection' && <SecondaryButton type="button" onClick={() => setAttempt(number => number + 1)}>Try again</SecondaryButton>}
                        <SecondaryButton type="button" onClick={onClose}>Close</SecondaryButton>
                    </div>
                </div>
            )}
        </Modal>
    );
}
