import React, { useEffect, useMemo, useRef, useState } from 'react';
import { Figure } from '@/Components/Assets/ProgressBar';
import useAssetSearch, { AssetSearchNotice } from '@/Components/Assets/useAssetSearch';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import PaginationControls from '@/Components/PaginationControls';

const peso = (value) => `₱${Number(value || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

const branchLabel = (branch) => {
    if (!branch) return 'No branch';
    if (typeof branch === 'object') return branch.name || branch.code || 'No branch';
    const text = String(branch);
    if (text.startsWith('{')) {
        try { const parsed = JSON.parse(text); return parsed.name || parsed.code || 'No branch'; } catch { return text; }
    }
    return text;
};

const lineValue = (asset) => (Number(asset.unit_value) || 0) * Math.max(1, Number(asset.qty) || 1);

const PAGE = 10;

/**
 * Read-only overview of what the Excel masterlist will contain: the ticked assets, by id. The search box and paging below
 * only change what is listed here; the file always contains every one of them.
 */
export default function AssetsExportOverviewModal({ show, ...props }) {
    const last = useRef(props); // the window fades out with what it showed
    if (show) last.current = props;
    return (
        <Modal show={show} onClose={props.onClose} maxWidth="3xl">
            <Overview {...last.current} onClose={props.onClose} />
        </Modal>
    );
}

const byCount = (group, label) => Object.entries(group || {}).map(([name, { records }]) => [label(name), records]).sort((a, b) => b[1] - a[1]);

function Overview({ onClose, ids, onDownload }) {
    const [query, setQuery] = useState('');
    const [page, setPage] = useState(1);
    useEffect(() => { setPage(1); }, [query]);

    const all = useAssetSearch({ only: ids, size: PAGE, withTotals: true, live: false });
    const filters = useMemo(() => (query.trim() ? { search: query, everywhere: '1' } : {}), [query]);
    const list = useAssetSearch({ only: ids, filters, start: (page - 1) * PAGE, size: PAGE, live: false });
    const totals = all.totals || {};
    const count = ids.length;
    const totalPages = Math.max(1, Math.ceil(list.total / PAGE));
    const pageRows = list.rows;
    const start = list.start;
    const figure = value => <Figure loading={all.totalsBusy}>{value}</Figure>;

    const stat = (label, value) => (
        <div className="rounded-lg border border-gray-200 bg-gray-50 px-4 py-3">
            <div className="text-[11px] font-black uppercase tracking-wider text-gray-400">{label}</div>
            <div className="mt-1 break-words text-lg font-black text-gray-900 sm:text-xl">{value}</div>
        </div>
    );

    const breakdown = (title, rows) => (
        <div className="rounded-lg border border-gray-200 p-4">
            <div className="text-[11px] font-black uppercase tracking-wider text-gray-400">{title}</div>
            <ul className="mt-2 space-y-1 text-sm">
                {rows.map(([name, count]) => (
                    <li key={name} className="flex justify-between gap-3"><span className="font-bold text-gray-700">{name}</span><span className="font-mono text-gray-500">{count}</span></li>
                ))}
            </ul>
        </div>
    );

    return (
            <div className="p-6">
                <div className="flex items-start justify-between gap-4">
                    <div>
                        <h2 className="text-xl font-bold text-gray-900">Export Asset Excel</h2>
                        <p className="mt-1 text-sm text-gray-500">Overview of what will be in the Excel file: only the rows you ticked in the table.</p>
                    </div>
                    <SecondaryButton onClick={onClose}>Close</SecondaryButton>
                </div>

                <p className="mt-3 text-xs text-gray-400">To change what is exported, close this window and tick or untick rows in the table.</p>

                <div className="mt-5 grid grid-cols-2 gap-3 sm:grid-cols-4">
                    {stat('Assets', count)}
                    {stat('Total units', figure(totals.units ?? 0))}
                    {stat('Assigned', figure(`${totals.assigned ?? 0} / ${count}`))}
                    {stat('Total value', figure(peso(totals.list_value)))}
                </div>

                <div className="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2">
                    {breakdown('By branch', byCount(totals.branches, name => (name === 'Unassigned' ? 'No branch' : branchLabel(name))))}
                    {breakdown('By condition', byCount(totals.conditions, name => name || '—'))}
                </div>

                <div className="mt-5 flex flex-wrap items-center justify-between gap-3">
                    <div className="text-[11px] font-black uppercase tracking-wider text-gray-400">All {count} assets in the file</div>
                    <div className="flex flex-wrap items-center gap-3">
                        <input
                            type="search"
                            value={query}
                            onChange={(e) => setQuery(e.target.value)}
                            placeholder="Search this list..."
                            className="w-56 rounded-md border-gray-300 text-xs font-bold shadow-sm"
                        />
                    </div>
                </div>

                <AssetSearchNotice busy={list.busy} failed={list.failed || all.failed} retry={() => { list.retry(); all.retry(); }} className="mt-2" />
                <div className="max-h-72 overflow-auto rounded-lg border border-gray-200">
                    <table className="min-w-full text-xs">
                        <thead className="sticky top-0 bg-[#2C4676] text-white">
                            <tr>{['#', 'Name', 'Tag', 'Branch', 'Assigned To', 'Condition', 'Total Value'].map((head) => <th key={head} className="px-3 py-2 text-left font-bold">{head}</th>)}</tr>
                        </thead>
                        <tbody aria-busy={list.busy} className={`divide-y divide-gray-100 transition-opacity ${list.busy ? 'opacity-50' : ''}`}>
                            {pageRows.map((asset, index) => (
                                <tr key={asset.id}>
                                    <td className="px-3 py-2 text-gray-400">{start + index + 1}</td>
                                    <td className="px-3 py-2 font-bold text-gray-800">{asset.name}</td>
                                    <td className="px-3 py-2 font-mono text-gray-600">{asset.asset_tag}</td>
                                    <td className="px-3 py-2 text-gray-600">{branchLabel(asset.branch)}</td>
                                    <td className="px-3 py-2 text-gray-600">{asset.user?.name || asset.assigned_personnel || '—'}</td>
                                    <td className="px-3 py-2 text-gray-600">{asset.condition || '—'}</td>
                                    <td className="px-3 py-2 text-right font-mono text-gray-700">{peso(lineValue(asset))}</td>
                                </tr>
                            ))}
                            {pageRows.length === 0 && !list.busy && <tr><td colSpan={7} className="px-3 py-6 text-center font-bold text-gray-400">No assets match your search.</td></tr>}
                        </tbody>
                    </table>
                </div>

                <div className="mt-3 flex flex-wrap items-center justify-between gap-3 text-xs text-gray-500">
                    <span>
                        {list.total === 0 ? 'Showing 0' : `Showing ${start + 1} to ${Math.min(start + PAGE, list.total)} of ${list.total}`}
                        {query.trim() && ` (filtered from ${count})`}
                    </span>
                    <PaginationControls currentPage={page} totalPages={totalPages} onChange={setPage} />
                </div>

                <div className="mt-6 flex justify-end gap-3 border-t border-gray-100 pt-4">
                    <SecondaryButton onClick={onClose}>Cancel</SecondaryButton>
                    <PrimaryButton type="button" disabled={count === 0} onClick={onDownload}>Download Excel</PrimaryButton>
                </div>
            </div>
    );
}
