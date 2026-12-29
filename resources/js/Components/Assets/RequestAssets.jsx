import React, { useEffect, useState } from 'react';
import { Link } from '@inertiajs/react';
import { LoadingRows } from '@/Components/Assets/Loading';
import Modal from '@/Components/Modal';
import PaginationControls from '@/Components/PaginationControls';

/** Opens every asset of an approval request, or of one entry of it, with a search. */
export default function RequestAssets({ changeId, entry, total, className = '' }) {
    const [open, setOpen] = useState(false);
    return (
        <>
            <button type="button" aria-haspopup="dialog" onClick={() => setOpen(true)} className={`text-sm font-semibold text-indigo-700 underline underline-offset-2 hover:text-indigo-900 ${className}`}>
                View all {total.toLocaleString()} assets
            </button>
            <Modal show={open} onClose={() => setOpen(false)} maxWidth="3xl">
                {open && <AssetList changeId={changeId} entry={entry} onClose={() => setOpen(false)} />}
            </Modal>
        </>
    );
}

function AssetList({ changeId, entry, onClose }) {
    const [typed, setTyped] = useState('');
    const [query, setQuery] = useState({ search: '', page: 1 });
    const [list, setList] = useState(null);
    const [failed, setFailed] = useState(false);
    const [attempt, setAttempt] = useState(0);

    useEffect(() => {
        const timer = setTimeout(() => setQuery(old => (old.search === typed.trim() ? old : { search: typed.trim(), page: 1 })), 300);
        return () => clearTimeout(timer);
    }, [typed]);
    useEffect(() => {
        const stop = new AbortController();
        setFailed(false);
        window.axios.get(route('admin.assets.approvals.index'), { params: { ...query, entry, assets_of: changeId }, signal: stop.signal })
            .then(({ data }) => setList(data))
            .catch(() => { if (!stop.signal.aborted) setFailed(true); });
        return () => stop.abort();
    }, [changeId, entry, query, attempt]);

    return (
        <div className="p-5 text-gray-900">
            <div className="flex items-start justify-between gap-4">
                <h2 className="text-lg font-semibold">Assets in this request{list ? ` (${list.total.toLocaleString()})` : ''}</h2>
                <button type="button" onClick={onClose} className="rounded-md border border-gray-300 px-3 py-1.5 text-sm font-semibold text-gray-700 hover:bg-gray-50">Close</button>
            </div>
            <label className="mt-3 block text-sm font-semibold text-gray-700">Search
                <input type="search" value={typed} maxLength="120" onChange={event => setTyped(event.target.value)} placeholder="Tag, name, branch, area or person" className="mt-1 block w-full rounded-md border-gray-300 text-sm font-normal shadow-sm" />
            </label>
            {failed && <p role="alert" className="mt-3 text-sm text-red-700">The list did not load. <button type="button" onClick={() => setAttempt(number => number + 1)} className="font-semibold underline">Load again</button></p>}
            {/* A fixed height, so the window does not jump between pages. */}
            <div className="mt-3 h-[50dvh] overflow-y-auto rounded-lg border border-gray-200" aria-busy={!list}>
                {!list ? !failed && <LoadingRows rows={8} />
                    : list.assets.length === 0 ? <p className="p-6 text-center text-sm text-gray-600">{query.search ? 'No assets match your search.' : 'These assets are no longer in the asset list.'}</p>
                        : (
                            <ul className="loaded-in divide-y divide-gray-100">
                                {list.assets.map(asset => (
                                    <li key={asset.id} className="grid gap-x-4 gap-y-0.5 px-4 py-2.5 text-sm sm:grid-cols-[7.5rem_minmax(0,1fr)_minmax(0,1fr)]">
                                        <Link href={route('admin.assets.index', { view_asset: asset.id })} className="font-mono font-semibold text-indigo-700 hover:underline">{asset.asset_tag}</Link>
                                        <span className="min-w-0 break-words font-semibold">{asset.name}</span>
                                        <span className="min-w-0 break-words text-gray-600">
                                            {[asset.branch, asset.area].filter(Boolean).join(', ') || 'No location'}
                                            <span className="block">Now: {asset.assigned_personnel ? `${asset.assigned_personnel}${asset.accountability_type === 'shared' ? ' (shared)' : ''}` : 'No one'}</span>
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
            </div>
            {list && (
                <div className="mt-3 flex flex-wrap items-center justify-between gap-3">
                    <p role="status" className="text-sm text-gray-600">{query.search ? `${list.found.toLocaleString()} found` : list.found < list.total ? `${(list.total - list.found).toLocaleString()} are no longer in the asset list` : ''}</p>
                    <PaginationControls currentPage={list.page} totalPages={list.pages} onChange={page => setQuery(old => ({ ...old, page }))} />
                </div>
            )}
        </div>
    );
}
