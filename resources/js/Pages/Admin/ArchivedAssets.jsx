import React, { useEffect, useMemo, useState } from 'react';
import { Head, router } from '@inertiajs/react';
import SidebarLayout from '@/Layouts/SidebarLayout';
import SortTh, { useSort } from '@/Components/SortTh';
import StackRow from '@/Components/StackRow';
import { getAssetLinks } from '@/Config/navigation';
import PaginationControls from '@/Components/PaginationControls';

const getArray = value => Array.isArray(value) ? value : Array.isArray(value?.data) ? value.data : [];

export default function ArchivedAssets({ auth, assets, canRestore = false }) {
    const archivedAssets = getArray(assets);
    const [search, setSearch] = useState('');
    const [currentPage, setCurrentPage] = useState(1);
    const filteredAssets = useMemo(() => {
        const query = search.trim().toLowerCase();
        if (!query) return archivedAssets;

        return archivedAssets.filter(asset =>
            [asset.name, asset.asset_tag, asset.category, asset.department, asset.branch]
                .some(value => String(value || '').toLowerCase().includes(query))
        );
    }, [archivedAssets, search]);
    const [sortedAssets, sorting] = useSort(filteredAssets, { archiver: asset => asset.archiver?.name }, () => setCurrentPage(1));
    const pageSize = 10;
    const totalPages = Math.max(1, Math.ceil(filteredAssets.length / pageSize));
    const paginatedAssets = useMemo(() => {
        const start = (currentPage - 1) * pageSize;
        return sortedAssets.slice(start, start + pageSize);
    }, [currentPage, sortedAssets]);

    useEffect(() => {
        if (currentPage > totalPages) setCurrentPage(totalPages);
    }, [currentPage, totalPages]);

    const changePage = page => setCurrentPage(Math.max(1, Math.min(totalPages, page)));

    const restoreAsset = asset => {
        if (!window.confirm(`Restore ${asset.name} (${asset.asset_tag}) to the asset list?`)) return;
        router.post(route('admin.assets.archived.restore', asset.id), {}, { preserveScroll: true });
    };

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
                            {archivedAssets.length} archived
                        </span>
                        <div className="flex flex-col gap-2 sm:flex-row">
                            <input
                                type="search"
                                value={search}
                                onChange={event => {
                                    setSearch(event.target.value);
                                    setCurrentPage(1);
                                }}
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
                                <tbody className="divide-y divide-gray-200 bg-white">
                                    {paginatedAssets.length === 0 ? (
                                        <tr>
                                            <td colSpan="10" className="px-4 py-12 text-center text-sm font-medium text-gray-500">
                                                {archivedAssets.length === 0 ? 'There are no archived assets.' : 'No archived assets match your search.'}
                                            </td>
                                        </tr>
                                    ) : paginatedAssets.map(asset => (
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
                                                        <img loading="lazy" decoding="async" src={asset.proof_url} alt={`Photo of ${asset.name}`} className="h-12 w-12 rounded object-cover" />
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
                                Showing <span className="font-bold text-gray-900">{filteredAssets.length ? ((currentPage - 1) * pageSize) + 1 : 0}–{Math.min(currentPage * pageSize, filteredAssets.length)}</span>
                                {' '}of <span className="font-bold text-gray-900">{filteredAssets.length}</span> filtered result(s).
                            </p>
                            <PaginationControls currentPage={currentPage} totalPages={totalPages} onChange={changePage} />
                        </div>
                    </div>
                </div>
            </div>
        </SidebarLayout>
    );
}
