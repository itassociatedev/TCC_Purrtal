import { Head } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import axios from 'axios';
import downloadSound from '@/Assets/sound_garage-cat-meow-7-fx-306186.mp3';
import SidebarLayout from '@/Layouts/SidebarLayout';
import SortTh, { useSort } from '@/Components/SortTh';
import useRangeSelect, { RangeBar } from '@/Components/Assets/useRangeSelect';
import AssetDetailsWindow from '@/Components/Assets/AssetDetailsWindow';
import useAssetRows, { AssetRowsNotice } from '@/Components/Assets/useAssetRows';
import SecondaryButton from '@/Components/SecondaryButton';
import { getAssetLinks } from '@/Config/navigation';
import PaginationControls from '@/Components/PaginationControls';
import isRowTap from '@/Utils/tapToTick';
import { newTaskId, trackTask } from '@/Utils/assetTasks';

export default function AssetStickers({ auth, assets: firstAssets, assetIds }) {
    const assetRows = useAssetRows('stickers', firstAssets, assetIds);
    const assets = assetRows.rows;
    const assetLinks = getAssetLinks(auth);
    const [search, setSearch] = useState('');
    const [branchFilter, setBranchFilter] = useState('');
    const [selectedAssets, setSelectedAssets] = useState([]);
    const [currentPage, setCurrentPage] = useState(1);
    const [openedAsset, setOpenedAsset] = useState(null);
    const [starting, setStarting] = useState(false);
    const [startError, setStartError] = useState('');

    const branchOptions = useMemo(
        () => [...new Set(assets.map(asset => asset?.branch).filter(Boolean))].sort((a, b) => String(a).localeCompare(String(b))),
        [assets],
    );

    const filteredAssets = useMemo(() => {
        const term = search.trim().toLowerCase();

        return assets.filter(asset => {
            if (branchFilter && asset?.branch !== branchFilter) return false;
            if (!term) return true;

            return [asset?.name, asset?.asset_tag, asset?.branch, asset?.department]
                .some(value => String(value || '').toLowerCase().includes(term));
        });
    }, [assets, search, branchFilter]);

    const [sortedAssets, sorting] = useSort(filteredAssets, {}, () => setCurrentPage(1));

    // Match the Asset List: show ten rows normally, and keep filtered matches together.
    const isFiltering = search.trim().length > 0 || branchFilter !== '';
    const pageSize = isFiltering ? Math.max(10, filteredAssets.length) : 10;
    const totalPages = Math.max(1, Math.ceil(filteredAssets.length / pageSize));
    const paginatedAssets = useMemo(() => {
        const start = (currentPage - 1) * pageSize;
        return sortedAssets.slice(start, start + pageSize);
    }, [sortedAssets, currentPage, pageSize]);
    const visibleIds = paginatedAssets.map(asset => asset.id);
    const allVisibleSelected = visibleIds.length > 0 && visibleIds.every(id => selectedAssets.includes(id));
    // The header checkbox covers only the rows on this page; Select All covers every match on all pages.
    const allMatchingIds = useMemo(() => filteredAssets.map(asset => asset.id), [filteredAssets]);
    const selectedSet = useMemo(() => new Set(selectedAssets), [selectedAssets]);
    const allMatchingSelected = allMatchingIds.length > 0 && allMatchingIds.every(id => selectedSet.has(id));
    const someVisibleSelected = !allVisibleSelected && visibleIds.some(id => selectedSet.has(id));

    const changePage = (page) => {
        setCurrentPage(Math.max(1, Math.min(totalPages, page)));
    };

    const range = useRangeSelect({ rows: sortedAssets, selected: selectedAssets, setSelected: setSelectedAssets, loading: assetRows.loading });

    const toggleVisibleAssets = () => {
        setSelectedAssets(previous => allVisibleSelected
            ? previous.filter(id => !visibleIds.includes(id))
            : [...new Set([...previous, ...visibleIds])]);
    };

    const toggleAllMatching = () => {
        setSelectedAssets(previous => allMatchingSelected
            ? previous.filter(id => !allMatchingIds.includes(id))
            : [...new Set([...previous, ...allMatchingIds])]);
    };

    // The server makes the PDF in the background; the progress box counts the stickers and offers the download.
    const downloadStickers = async () => {
        if (selectedAssets.length === 0 || starting) return;
        setStarting(true);
        setStartError('');
        const task = newTaskId();
        const ids = selectedAssets.join(',');
        // Without a background worker the answer only comes when the file is ready, so the box starts counting right away.
        const showProgress = setTimeout(() => { trackTask(task); setStarting(false); }, 3000);
        try {
            await axios.post(route('admin.assets.tasks.stickers'), { task, ids, count: selectedAssets.length });
            trackTask(task);
            new Audio(downloadSound).play().catch(() => {});
        } catch (error) {
            setStartError(error.response?.data?.message || 'The stickers could not be started. Check your connection and try again.');
        } finally {
            clearTimeout(showProgress);
            setStarting(false);
        }
    };

    return (
        <SidebarLayout activeModule="Assets" sidebarLinks={assetLinks} header={
            <h2 className="font-semibold text-xl text-gray-800 leading-tight">Print Asset Stickers</h2>
        }>
            <Head title="Print Asset Stickers" />
            <div className="pt-2 pb-6 sm:pb-10">
                <div className="max-w-[100rem] mx-auto sm:px-6 lg:px-8">
                    <AssetRowsNotice rows={assetRows} />
                    <div className="bg-white rounded-lg shadow border border-gray-200 w-full flex flex-col mb-6 overflow-hidden">
                        <div className="p-4 border-b border-gray-200 flex flex-col lg:flex-row lg:items-end gap-4">
                            <div className="flex-1">
                                <label htmlFor="sticker-search" className="block text-xs font-black uppercase tracking-wider text-gray-500">Search Assets</label>
                                <input id="sticker-search" type="search" value={search} onChange={event => { setSearch(event.target.value); setCurrentPage(1); }} placeholder="Search by asset name, tag, branch, or department..." className="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500" />
                            </div>
                            <div className="lg:w-56">
                                <label htmlFor="sticker-branch" className="block text-xs font-black uppercase tracking-wider text-gray-500">Branch</label>
                                <select id="sticker-branch" value={branchFilter} onChange={event => { setBranchFilter(event.target.value); setCurrentPage(1); }} className="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                                    <option value="">All branches</option>
                                    {branchOptions.map(branch => <option key={branch} value={branch}>{branch}</option>)}
                                </select>
                            </div>
                            <div className="flex flex-wrap items-center gap-3">
                                <button type="button" onClick={toggleAllMatching} disabled={assetRows.loading || allMatchingIds.length === 0} className="inline-flex items-center rounded-md border border-indigo-200 bg-indigo-50 px-4 py-2 text-xs font-black uppercase tracking-wider text-indigo-700 hover:bg-indigo-100 disabled:cursor-not-allowed disabled:opacity-50">
                                    {allMatchingSelected ? 'Deselect All' : 'Select All'}
                                </button>
                                <SecondaryButton type="button" onClick={downloadStickers} disabled={selectedAssets.length === 0 || starting} aria-busy={starting} className="!border-indigo-600 !bg-indigo-600 !text-white hover:!bg-indigo-700 disabled:cursor-not-allowed disabled:opacity-50">
                                    {starting ? 'Starting…' : `Make stickers (${selectedAssets.length.toLocaleString()})`}
                                </SecondaryButton>
                            </div>
                        </div>

                        {startError && <p role="alert" className="border-b border-red-200 bg-red-50 px-4 py-2 text-sm font-semibold text-red-700">{startError}</p>}
                        <RangeBar range={range} idle="Tap an asset to tick it. Tap its name to see its details." className="border-b border-gray-200 px-4 py-2" />

                        <div className="overflow-auto max-h-[550px] w-full relative">
                            <table className="asset-list-table min-w-full table-auto divide-y divide-gray-200 relative">
                                <thead className="bg-gray-100 sticky top-0 z-20 shadow-sm border-b border-gray-200">
                                    <tr>
                                        <th className="asset-list-main px-4 py-4 text-center w-6 whitespace-nowrap border-r border-gray-200">
                                            <input type="checkbox" aria-label="Select the rows on this page" title="Select the rows shown on this page" checked={allVisibleSelected} ref={el => { if (el) el.indeterminate = someVisibleSelected; }} onChange={toggleVisibleAssets} disabled={visibleIds.length === 0} className="rounded border-gray-300 text-indigo-600 shadow-sm h-4 w-4" />
                                        </th>
                                        <SortTh col="name" {...sorting} className="asset-list-main px-4 py-4 text-left text-xs font-black text-gray-500 uppercase tracking-tighter whitespace-nowrap pl-4">Asset Name</SortTh>
                                        <SortTh col="asset_tag" {...sorting} className="px-4 py-4 text-left text-xs font-black text-gray-500 uppercase tracking-tighter whitespace-nowrap">Asset Tag / Number</SortTh>
                                        <SortTh col="branch" {...sorting} className="px-4 py-4 text-left text-xs font-black text-gray-500 uppercase tracking-tighter whitespace-nowrap">Branch</SortTh>
                                        <SortTh col="department" {...sorting} className="px-4 py-4 text-left text-xs font-black text-gray-500 uppercase tracking-tighter whitespace-nowrap">Department</SortTh>
                                    </tr>
                                </thead>
                                <tbody key={currentPage} className="loaded-in bg-white divide-y divide-gray-200">
                                    {/* A tap anywhere on a row ticks it; the name opens the details. */}
                                    {paginatedAssets.map(asset => (
                                        <tr key={asset.id} {...range.rowProps(asset.id)} onClick={event => { if (isRowTap(event)) range.click(asset.id, event); }} className={`cursor-pointer touch-manipulation hover:bg-indigo-50/50 transition-colors text-sm text-gray-800 ${selectedAssets.includes(asset.id) ? 'bg-indigo-50 border-l-4 border-l-indigo-500' : ''}`}>
                                            <td className="asset-list-main px-4 py-4 text-center whitespace-nowrap border-r border-gray-100"><input type="checkbox" checked={selectedAssets.includes(asset.id)} onChange={event => range.click(asset.id, event.nativeEvent)} aria-label={`Select ${asset.name || 'asset'}`} className="rounded border-gray-300 text-indigo-600 shadow-sm h-4 w-4" /></td>
                                            <td className="asset-list-main px-4 py-4 whitespace-nowrap pl-4 font-black text-indigo-700"><button type="button" data-row-name aria-haspopup="dialog" onClick={() => setOpenedAsset(asset)} className="cell-text rounded text-left font-black hover:text-indigo-900 hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 max-sm:-mt-3 max-sm:pb-1 max-sm:pt-3">{asset.name || 'Unnamed Asset'}</button>
                                                {/* Phone: the other columns do not fit, so they sit under the name. */}
                                                <div className="mt-1 space-y-0.5 whitespace-normal text-xs font-normal text-gray-600 sm:hidden">
                                                    <p className="font-mono font-bold">{asset.asset_tag || 'No Asset Tag'}</p>
                                                    <p>{[asset.branch || 'Unassigned', asset.department].filter(Boolean).join(' · ')}</p>
                                                </div></td>
                                            <td className="px-4 py-4 font-mono whitespace-nowrap text-gray-600 font-bold">{asset.asset_tag || 'No Asset Tag'}</td>
                                            <td className="px-4 py-4 whitespace-nowrap font-black text-indigo-600">{asset.branch || 'Unassigned'}</td>
                                            <td className="px-4 py-4 whitespace-nowrap">{asset.department || '-'}</td>
                                        </tr>
                                    ))}
                                    {filteredAssets.length === 0 && <tr><td colSpan="5" className="asset-list-main px-4 py-12 text-center text-sm text-gray-500">{assetRows.loading ? 'No match in the assets loaded so far.' : 'No assets match your search or branch.'}</td></tr>}
                                </tbody>
                            </table>
                        </div>
                        <div className="bg-white px-5 py-3 border-t border-gray-200 flex flex-wrap gap-3 items-center justify-between">
                            <p className="text-sm text-gray-500 font-medium">Showing <span className="font-bold text-gray-900">{filteredAssets.length ? ((currentPage - 1) * pageSize) + 1 : 0}–{Math.min(currentPage * pageSize, filteredAssets.length)}</span> of <span className="font-bold text-gray-900">{filteredAssets.length}</span> filtered result(s). <span className="ml-1">{selectedAssets.length} selected.</span></p>
                            <PaginationControls currentPage={currentPage} totalPages={totalPages} onChange={changePage} />
                        </div>
                        <div className="bg-gray-50 px-5 py-2 text-xs text-gray-500 border-t border-gray-200">Every sticker has a QR code that opens the asset's page. An asset without a photo gets one there later, and its sticker stays the same.</div>
                    </div>
                </div>
            </div>
            <AssetDetailsWindow asset={openedAsset} onClose={() => setOpenedAsset(null)} />
        </SidebarLayout>
    );
}
