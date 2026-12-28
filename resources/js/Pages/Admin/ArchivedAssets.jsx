import { useLiveProps } from '@/Utils/useLive';
import React, { useEffect, useRef, useState } from 'react';
import { Head, router } from '@inertiajs/react';
import SidebarLayout from '@/Layouts/SidebarLayout';
import SortTh from '@/Components/SortTh';
import StackRow from '@/Components/StackRow';
import { getAssetLinks } from '@/Config/navigation';
import PaginationControls from '@/Components/PaginationControls';
import { nextSort } from '@/Utils/sortRows.mjs';
import { photoSize } from '@/Utils/assetPhotoUrl';
import useConfirm from '@/Utils/useConfirm';

export default function ArchivedAssets({ auth, assets, total, filters, canRestore = false }) {
    useLiveProps(['assets'], ['assets', 'total']);
    const [search, setSearch] = useState(filters.search);
    const typing = useRef(null);
    const [confirmDialog, askConfirm] = useConfirm();
    const sort = filters.sort && { col: filters.sort, direction: filters.direction };

    // Without a page this opens page 1, as a new search or sort should.
    const load = ({ page, text = search, by = sort }) => {
        clearTimeout(typing.current);
        router.get(route('admin.assets.archived'), {
            search: text.trim() || undefined,
            sort: by?.col,
            direction: by?.direction,
            page,
        }, { preserveState: true, preserveScroll: true, replace: true });
    };
    const changeSearch = text => {
        setSearch(text);
        clearTimeout(typing.current);
        typing.current = setTimeout(() => load({ text }), 300);
    };
    useEffect(() => () => clearTimeout(typing.current), []);
    const sorting = { sort, onSort: col => load({ by: nextSort(sort, col) }) };

    const restoreAsset = asset => askConfirm({
        title: 'Restore asset?',
        message: `${asset.name} (${asset.asset_tag}) will go back to the asset list.`,
        confirmText: 'Restore',
        onConfirm: () => router.post(route('admin.assets.archived.restore', asset.id), {}, { preserveScroll: true }),
    });

    return (
        <SidebarLayout
            activeModule="Assets"
            sidebarLinks={getAssetLinks(auth)}
            activeSidebarLinkLabel="Archived Assets"
            header={
                <div className="flex w-full flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <h2 className="text-xl font-semibold leading-tight text-gray-800">Archived Assets</h2>
                    <div className="flex flex-col gap-3 sm:flex-row sm:items-center">
                        <span className="w-fit rounded-full bg-amber-100 px-3 py-1 text-xs font-bold text-amber-800">
                            {total} archived
                        </span>
                        <div className="flex flex-col gap-2 sm:flex-row">
                            <input
                                type="search"
                                value={search}
                                maxLength={120}
                                onChange={event => changeSearch(event.target.value)}
                                placeholder="Search archived assets..."
                                aria-label="Search archived assets"
                                className="w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:max-w-xs"
                            />
                            <a
                                href={route('admin.assets.archived.export')}
                                className="inline-flex items-center justify-center whitespace-nowrap rounded-md border border-emerald-700 bg-emerald-600 px-4 py-2 text-xs font-black uppercase tracking-wide text-white shadow-sm hover:bg-emerald-700"
                            >
                                Download Excel
                            </a>
                        </div>
                    </div>
                </div>
            }
        >
            <Head title="Archived Assets" />
            <div className="py-6 sm:py-12">
                <div className="mx-auto max-w-[100rem]">
                    <div className="mb-6 flex w-full flex-col overflow-hidden rounded-lg border border-gray-200 bg-white shadow-sm">
                        <div className="relative max-h-[550px] w-full overflow-auto">
                            <table className="stack-table tight-table relative w-full table-auto divide-y divide-gray-200">
                                <thead className="sticky top-0 z-20 border-b border-gray-200 bg-gray-100 shadow-sm">
                                    <tr>
                                        <SortTh col="name" {...sorting} className="px-2 py-4 text-left text-xs font-black uppercase tracking-tighter text-gray-500">Asset</SortTh>
                                        <SortTh col="asset_tag" {...sorting} className="px-2 py-4 text-left text-xs font-black uppercase tracking-tighter text-gray-500">Asset Tag</SortTh>
                                        <SortTh col="category" {...sorting} className="px-2 py-4 text-left text-xs font-black uppercase tracking-tighter text-gray-500">Category</SortTh>
                                        <SortTh col="department" {...sorting} className="px-2 py-4 text-left text-xs font-black uppercase tracking-tighter text-gray-500">Department</SortTh>
                                        <SortTh col="branch" {...sorting} className="px-2 py-4 text-left text-xs font-black uppercase tracking-tighter text-gray-500">Branch</SortTh>
                                        <SortTh col="archived_at" {...sorting} className="px-2 py-4 text-left text-xs font-black uppercase tracking-tighter text-gray-500">Archived On</SortTh>
                                        <SortTh col="archiver" {...sorting} className="px-2 py-4 text-left text-xs font-black uppercase tracking-tighter text-gray-500">Archived By</SortTh>
                                        <SortTh col="archive_reason" {...sorting} className="px-2 py-4 text-left text-xs font-black uppercase tracking-tighter text-gray-500">Reason</SortTh>
                                        <th scope="col" className="px-2 py-4 text-left text-xs font-black uppercase tracking-tighter text-gray-500">Photo</th>
                                        <th scope="col" className="px-2 py-4 text-left text-xs font-black uppercase tracking-tighter text-gray-500">Action</th>
                                    </tr>
                                </thead>
                                <tbody key={assets.current_page} className="loaded-in divide-y divide-gray-200 bg-white">
                                    {assets.data.length === 0 ? (
                                        <tr>
                                            <td colSpan="10" className="px-4 py-12 text-center text-sm font-medium text-gray-500">
                                                {total === 0 ? 'There are no archived assets.' : 'No archived assets match your search.'}
                                            </td>
                                        </tr>
                                    ) : assets.data.map(asset => (
                                        <StackRow key={asset.id} title={asset.name} note={asset.asset_tag} className="text-sm text-gray-700">
                                            <td data-label="Asset" className="px-2 py-4 font-bold text-gray-900"><div className="cell-text">{asset.name}</div></td>
                                            <td data-label="Tag" className="whitespace-nowrap px-2 py-4 font-mono font-bold">{asset.asset_tag}</td>
                                            <td data-label="Category" className="px-2 py-4">{asset.category || '-'}</td>
                                            <td data-label="Department" className="px-2 py-4">{asset.department || '-'}</td>
                                            <td data-label="Branch" className="px-2 py-4">{asset.branch || '-'}</td>
                                            <td data-label="Archived on" className="px-2 py-4">
                                                {asset.archived_at ? new Date(asset.archived_at).toLocaleDateString() : '-'}
                                            </td>
                                            <td data-label="Archived by" className="px-2 py-4">
                                                <div>{asset.archiver?.name || '-'}</div>
                                                {asset.archive_requester && asset.archive_requester.id !== asset.archiver?.id && (
                                                    <div className="text-xs text-gray-500">Requested by {asset.archive_requester.name}</div>
                                                )}
                                            </td>
                                            <td data-label="Reason" className="px-2 py-4">
                                                {asset.archive_reason === 'import_reversal' ? 'Import archived' : 'Archived'}
                                            </td>
                                            <td data-label="Photo" className="px-2 py-4">
                                                {asset.proof_url ? (
                                                    <a href={asset.proof_url} target="_blank" rel="noreferrer">
                                                        <img loading="lazy" src={photoSize(asset.proof_url, 'small')} alt={`Photo of ${asset.name}`} className="h-12 w-12 rounded object-cover" />
                                                    </a>
                                                ) : '-'}
                                            </td>
                                            <td data-label="Action" className="px-2 py-4">
                                                {canRestore ? (
                                                    <button
                                                        type="button"
                                                        onClick={() => restoreAsset(asset)}
                                                        className="font-bold text-indigo-700 hover:text-indigo-900 hover:underline"
                                                    >
                                                        Restore
                                                    </button>
                                                ) : <span className="text-xs text-gray-400">-</span>}
                                            </td>
                                        </StackRow>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                        <div className="flex flex-wrap items-center justify-between gap-3 border-t border-gray-200 bg-white px-5 py-3">
                            <p className="text-sm font-medium text-gray-500">
                                Showing <span className="font-bold text-gray-900">{assets.from ?? 0}–{assets.to ?? 0}</span>
                                {' '}of <span className="font-bold text-gray-900">{assets.total}</span> filtered result(s).
                            </p>
                            <PaginationControls currentPage={assets.current_page} totalPages={assets.last_page} onChange={page => load({ page })} />
                        </div>
                    </div>
                </div>
            </div>
            {confirmDialog}
        </SidebarLayout>
    );
}
