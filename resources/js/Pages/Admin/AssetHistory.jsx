import React, { useState } from 'react';
import { useLiveProps } from '@/Utils/useLive';
import { Head, Link, router, usePage } from '@inertiajs/react';
import StackRow from '@/Components/StackRow';
import SidebarLayout from '@/Layouts/SidebarLayout';
import { ServerPagination } from '@/Components/PaginationControls';
import { getAssetLinks } from '@/Config/navigation';
import { photoSize } from '@/Utils/assetPhotoUrl';
import useConfirm from '@/Utils/useConfirm';

const formatDate = value => value ? new Date(value).toLocaleString() : '—';

const actionLabels = {
    'admin.assets.store': 'Add asset',
    'admin.assets.archive': 'Archive asset',
    'admin.assets.bulk-archive': 'Archive assets',
    'admin.assets.archived.restore': 'Restore asset',
    'admin.assets.update': 'Edit asset',
    'admin.assets.bulk-transfer': 'Transfer assets',
    'admin.assets.unassign': 'Unassign asset',
    'admin.assets.set': 'Make asset set',
    'admin.assets.set.remove': 'Remove from asset set',
    'admin.assets.accountability': 'Change accountability',
    'admin.assets.import': 'Import assets',
    'admin.assets.import-workbook': 'Import workbook',
    'admin.assets.import-batches.reverse': 'Reverse import',
    'admin.assets.confirm-return': 'Confirm return',
    'admin.assets.ticket-update': 'Update from ticket',
};

const statusClass = status => status === 'pending'
    ? 'bg-amber-100 text-amber-800'
    : status === 'approved' ? 'bg-emerald-100 text-emerald-800' : 'bg-red-100 text-red-800';

function Pager({ page, label, pageName }) {
    return <ServerPagination page={page} pageName={pageName} label={label} />;
}

function Empty({ colSpan, children }) {
    return (
        <tr>
            <td colSpan={colSpan} className="px-4 py-10 text-center text-sm text-gray-500">{children}</td>
        </tr>
    );
}

const th = 'whitespace-nowrap px-4 py-3 text-left text-xs font-black uppercase tracking-tighter text-gray-500';
const td = 'px-4 py-3';

/** Asset History: what a user added, archived or asked to restore, and everything of theirs IT rejected. Executives and the IT Supervisor see everyone's. */
export default function AssetHistory({ counts = {}, added, archived, requests, rejected, changes, seesAllChanges = false, canOpenTickets = false, rejectedScope = 'all', canSwitchRejectedScope = false, seesEverything = false, filters = {} }) {
    const { auth } = usePage().props;
    useLiveProps(['assets', 'approvals'], ['counts', 'added', 'archived', 'requests', 'rejected', 'changes']);
    const tab = filters.tab || 'archived';
    const [search, setSearch] = useState(filters.search || '');
    const [from, setFrom] = useState(filters.from || '');
    const [to, setTo] = useState(filters.to || '');
    const [status, setStatus] = useState(filters.status || '');
    const [action, setAction] = useState(filters.action || '');
    const [confirmDialog, askConfirm] = useConfirm();
    const addedRows = added?.data || [];
    const archivedRows = archived?.data || [];
    const requestRows = requests?.data || [];
    const rejectedRows = rejected?.data || [];
    const changeRows = changes?.data || [];
    const canRetakePhotos = Boolean(auth?.user?.asset_access?.canOpenEntry);
    const hasActiveFilters = Boolean(search.trim() || from || to || (tab === 'requests' && (status || action)));

    const applyFilters = event => {
        event.preventDefault();
        const params = { tab, search: search.trim(), from, to };
        if (tab === 'requests') {
            params.status = status;
            params.action = action;
        }
        if (tab === 'rejected' && canSwitchRejectedScope) params.scope = rejectedScope;
        router.get(route('admin.assets.history'), params, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    // IT staff send requests and also see everyone's: the switch starts on their own rejections.
    const switchRejectedScope = scope => router.get(route('admin.assets.history'), { tab: 'rejected', scope, search: search.trim(), from, to }, { preserveState: true, preserveScroll: true, replace: true });

    const clearFilters = () => {
        setSearch('');
        setFrom('');
        setTo('');
        setStatus('');
        setAction('');
        router.get(route('admin.assets.history'), tab === 'rejected' && canSwitchRejectedScope ? { tab, scope: rejectedScope } : { tab }, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    const restore = (asset, asRequest) => askConfirm({
        title: asRequest ? 'Request restore?' : 'Restore asset?',
        message: asRequest
            ? `${asset.name} (${asset.asset_tag}) goes back to the asset list once the IT Supervisor or EVP approves it.`
            : `${asset.name} (${asset.asset_tag}) will go back to the asset list.`,
        confirmText: asRequest ? 'Send request' : 'Restore',
        onConfirm: () => router.post(route('admin.assets.archived.restore', asset.id), {}, { preserveScroll: true }),
    });

    const tabs = [
        ['archived', `Archived (${counts.archived ?? 0})`],
        ['changes', `Changes (${counts.changes ?? 0})`],
        ['added', `Added (${counts.added ?? 0})`],
        ['requests', `Requests (${counts.requests ?? 0})`],
        ['rejected', `Rejected (${counts.rejected ?? 0})`],
    ];

    const changeTab = nextTab => {
        if (nextTab === tab) return;
        setStatus('');
        setAction('');
        const params = { tab: nextTab, search: search.trim(), from, to };
        if (canSwitchRejectedScope && rejectedScope === 'all') params.scope = 'all';
        router.get(route('admin.assets.history'), params, { preserveState: true, preserveScroll: true });
    };

    return (
        <SidebarLayout
            activeModule="Assets"
            sidebarLinks={getAssetLinks(auth)}
            activeSidebarLinkLabel="Asset History"
            header={
                <div className="flex w-full flex-col gap-1 sm:flex-row sm:items-center sm:justify-between">
                    <h2 className="text-xl font-semibold leading-tight text-gray-800">Asset History</h2>
                    <span className="w-fit rounded-full bg-gray-100 px-3 py-1 text-xs font-bold text-gray-700">
                        {seesEverything || (tab === 'changes' && seesAllChanges) ? 'Everyone' : 'Your own activity'}
                    </span>
                </div>
            }
        >
            <Head title="Asset History" />
            <div className="mx-auto max-w-7xl space-y-6 px-4 py-6 sm:px-6 lg:px-8">
                <div className="flex flex-wrap gap-2 border-b border-gray-200" role="tablist" aria-label="Asset history sections">
                    {tabs.map(([key, label]) => (
                        <button
                            key={key}
                            type="button"
                            role="tab"
                            aria-selected={tab === key}
                            onClick={() => changeTab(key)}
                            className={`border-b-2 px-4 py-3 text-sm font-bold ${tab === key ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-gray-500'}`}
                        >
                            {label}
                        </button>
                    ))}
                </div>

                {tab === 'rejected' && canSwitchRejectedScope && (
                    <div role="group" aria-label="Whose rejections" className="inline-flex rounded-lg border border-gray-200 bg-white p-1 shadow-sm">
                        {[['mine', 'Mine'], ['all', 'Everyone']].map(([value, label]) => (
                            <button key={value} type="button" aria-pressed={rejectedScope === value} onClick={() => switchRejectedScope(value)} className={`rounded-md px-4 py-1.5 text-sm font-bold ${rejectedScope === value ? 'bg-indigo-600 text-white' : 'text-gray-600 hover:bg-gray-50'}`}>{label}</button>
                        ))}
                    </div>
                )}

                <form onSubmit={applyFilters} className="rounded-xl border border-gray-200 bg-white p-4 shadow-sm">
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-6">
                        <label className="xl:col-span-2">
                            <span className="block text-xs font-bold text-gray-700">Search history</span>
                            <input type="search" value={search} onChange={event => setSearch(event.target.value)} placeholder="Asset, tag, branch, person, or details" className="mt-1 w-full rounded-md border-gray-300 text-sm shadow-sm" />
                        </label>
                        <label>
                            <span className="block text-xs font-bold text-gray-700">From</span>
                            <input type="date" value={from} onChange={event => setFrom(event.target.value)} className="mt-1 w-full rounded-md border-gray-300 text-sm shadow-sm" />
                        </label>
                        <label>
                            <span className="block text-xs font-bold text-gray-700">To</span>
                            <input type="date" value={to} onChange={event => setTo(event.target.value)} className="mt-1 w-full rounded-md border-gray-300 text-sm shadow-sm" />
                        </label>
                        {tab === 'requests' && <>
                            <label>
                                <span className="block text-xs font-bold text-gray-700">Request type</span>
                                <select value={action} onChange={event => setAction(event.target.value)} className="mt-1 w-full rounded-md border-gray-300 text-sm shadow-sm">
                                    <option value="">All request types</option>
                                    {Object.entries(actionLabels).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
                                </select>
                            </label>
                            <label>
                                <span className="block text-xs font-bold text-gray-700">Status</span>
                                <select value={status} onChange={event => setStatus(event.target.value)} className="mt-1 w-full rounded-md border-gray-300 text-sm shadow-sm">
                                    <option value="">All statuses</option>
                                    {['pending', 'approved', 'rejected'].map(value => <option key={value} value={value}>{value[0].toUpperCase() + value.slice(1)}</option>)}
                                </select>
                            </label>
                        </>}
                        <div className="flex flex-wrap items-end justify-end gap-2 sm:col-span-2 xl:col-span-2">
                            <button type="button" onClick={clearFilters} disabled={!hasActiveFilters} className="rounded-md border border-gray-300 px-4 py-2 text-sm font-bold text-gray-700 hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-50">Clear filters</button>
                            <button type="submit" className="rounded-md bg-indigo-600 px-4 py-2 text-sm font-bold text-white hover:bg-indigo-700">Apply filters</button>
                        </div>
                    </div>
                </form>

                <section className="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
                    <div className="overflow-x-auto">
                        {tab === 'archived' && (
                            <table className="stack-table w-full divide-y divide-gray-200 text-sm text-gray-700">
                                <thead className="bg-gray-50">
                                    <tr>
                                        {['Asset', 'Tag', 'Branch', 'Archived', 'By', 'Reason', 'Photo', 'Restore'].map(label => <th key={label} className={th}>{label}</th>)}
                                    </tr>
                                </thead>
                                <tbody key={archived?.current_page} className="loaded-in divide-y divide-gray-100">
                                    {archivedRows.length === 0 ? <Empty colSpan={8}>{hasActiveFilters ? 'No archived assets match these filters.' : 'No archived assets yet.'}</Empty> : archivedRows.map(asset => (
                                        <StackRow key={asset.id} title={asset.name} note={asset.asset_tag}>
                                            <td data-label="Asset" className={`${td} font-bold text-gray-900`}><div className="cell-text">{asset.name}</div></td>
                                            <td data-label="Tag" className={`${td} whitespace-nowrap font-mono`}>{asset.asset_tag}</td>
                                            <td data-label="Branch" className={td}>{asset.branch || '—'}</td>
                                            <td data-label="Archived" className={td}>{formatDate(asset.archived_at)}</td>
                                            <td data-label="By" className={td}>
                                                <div>{asset.archived_by?.name || '—'}</div>
                                                {asset.requested_by && asset.requested_by.id !== asset.archived_by?.id && (
                                                    <div className="text-xs text-gray-500">Requested by {asset.requested_by.name}</div>
                                                )}
                                            </td>
                                            <td data-label="Reason" className={td}>{asset.archive_reason === 'import_reversal' ? 'Import archived' : 'Archived'}</td>
                                            <td data-label="Photo" className={td}>
                                                {asset.proof_url ? (
                                                    <a href={asset.proof_url} target="_blank" rel="noreferrer">
                                                        <img loading="lazy" src={photoSize(asset.proof_url, 'small')} alt={`Photo of ${asset.name}`} className="h-10 w-10 rounded object-cover" />
                                                    </a>
                                                ) : '—'}
                                            </td>
                                            <td data-label="Restore" className={td}>
                                                {asset.restore_pending ? (
                                                    <span className="rounded-full bg-amber-100 px-2.5 py-1 text-xs font-bold text-amber-800">Restore pending</span>
                                                ) : asset.can_restore ? (
                                                    <button type="button" onClick={() => restore(asset, false)} className="font-bold text-indigo-700 hover:underline">Restore</button>
                                                ) : asset.can_request_restore ? (
                                                    <button type="button" onClick={() => restore(asset, true)} className="font-bold text-indigo-700 hover:underline">Request restore</button>
                                                ) : <span className="text-xs text-gray-400">—</span>}
                                            </td>
                                        </StackRow>
                                    ))}
                                </tbody>
                            </table>
                        )}

                        {tab === 'changes' && (
                            <table className="stack-table w-full divide-y divide-gray-200 text-sm text-gray-700">
                                <thead className="bg-gray-50">
                                    <tr>
                                        {['Asset', 'Tag', 'What changed', 'Changed by', 'When', 'Ticket'].map(label => <th key={label} className={th}>{label}</th>)}
                                    </tr>
                                </thead>
                                <tbody key={changes?.current_page} className="loaded-in divide-y divide-gray-100">
                                    {changeRows.length === 0 ? <Empty colSpan={6}>{hasActiveFilters ? 'No asset changes match these filters.' : 'No asset changes recorded yet. Every edit from now on shows here.'}</Empty> : changeRows.map(change => (
                                        <StackRow key={change.id} title={change.asset_name} note={change.asset_tag}>
                                            <td data-label="Asset" className={`${td} font-bold text-gray-900`}><div className="cell-text">{change.asset_name}</div></td>
                                            <td data-label="Tag" className={`${td} whitespace-nowrap font-mono`}>{change.asset_tag}</td>
                                            <td data-label="What changed" className={td}>
                                                <ul className="space-y-1">
                                                    {change.details.map(({ label, from, to }) => <li key={label} className="break-words"><span className="font-bold">{label}:</span> {from || 'Blank'} → <span className="font-bold text-gray-900">{to || 'Blank'}</span></li>)}
                                                </ul>
                                            </td>
                                            <td data-label="Changed by" className={td}>
                                                <div>{change.requester?.name || change.user?.name || 'System'}</div>
                                                {change.requester && change.user && change.requester.id !== change.user.id && <div className="text-xs text-gray-500">Approved by {change.user.name}</div>}
                                            </td>
                                            <td data-label="When" className={td}>{formatDate(change.created_at)}</td>
                                            <td data-label="Ticket" className={`${td} whitespace-nowrap`}>
                                                {!change.ticket ? '—' : canOpenTickets
                                                    ? <Link href={route('tickets.all', { selected_ticket: change.ticket.id })} className="font-bold text-indigo-700 hover:underline">{change.ticket.ticket_code}</Link>
                                                    : change.ticket.ticket_code}
                                            </td>
                                        </StackRow>
                                    ))}
                                </tbody>
                            </table>
                        )}

                        {tab === 'added' && (
                            <table className="stack-table w-full divide-y divide-gray-200 text-sm text-gray-700">
                                <thead className="bg-gray-50">
                                    <tr>
                                        {['Asset', 'Tag', 'Branch', 'Department', 'Added by', 'Added on'].map(label => <th key={label} className={th}>{label}</th>)}
                                    </tr>
                                </thead>
                                <tbody key={added?.current_page} className="loaded-in divide-y divide-gray-100">
                                    {addedRows.length === 0 ? <Empty colSpan={6}>{hasActiveFilters ? 'No added assets match these filters.' : 'No added assets recorded yet.'}</Empty> : addedRows.map(asset => (
                                        <StackRow key={asset.id} title={asset.name} note={asset.asset_tag}>
                                            <td data-label="Asset" className={`${td} font-bold text-gray-900`}><div className="cell-text">{asset.name}</div></td>
                                            <td data-label="Tag" className={`${td} whitespace-nowrap font-mono`}>{asset.asset_tag}</td>
                                            <td data-label="Branch" className={td}>{asset.branch || '—'}</td>
                                            <td data-label="Department" className={td}>{asset.department || '—'}</td>
                                            <td data-label="Added by" className={td}>{asset.creator?.name || '—'}</td>
                                            <td data-label="Added on" className={td}>{formatDate(asset.created_at)}</td>
                                        </StackRow>
                                    ))}
                                </tbody>
                            </table>
                        )}

                        {tab === 'rejected' && (
                            <table className="stack-table w-full divide-y divide-gray-200 text-sm text-gray-700">
                                <thead className="bg-gray-50">
                                    <tr>
                                        {['Type', 'Asset / Details', 'Sent by', 'Rejected', 'Rejected by', 'Reason'].map(label => <th key={label} className={th}>{label}</th>)}
                                    </tr>
                                </thead>
                                <tbody key={rejected?.current_page} className="loaded-in divide-y divide-gray-100">
                                    {rejectedRows.length === 0 ? <Empty colSpan={6}>{hasActiveFilters ? 'No rejected items match these filters.' : 'Nothing has been rejected.'}</Empty> : rejectedRows.map(item => (
                                        <StackRow key={item.key} title={item.kind === 'photo' ? (item.asset_name || 'New asset') : item.summary} note={item.kind === 'photo' ? (item.asset_tag || 'Photo submission') : (actionLabels[item.action] || item.action)}>
                                            <td data-label="Type" className={`${td} font-bold text-gray-900`}>{item.kind === 'photo' ? 'Photo submission' : (actionLabels[item.action] || item.action)}</td>
                                            <td data-label="Asset / Details" className="px-4 py-3">
                                                {item.kind === 'photo' ? (
                                                    <>
                                                        <div className="font-bold text-gray-900">{item.asset_tag ? <span className="font-mono">{item.asset_tag}</span> : 'New asset'}{item.asset_name ? ` — ${item.asset_name}` : ''}</div>
                                                        <div className="text-xs text-gray-500">{item.summary}</div>
                                                        {item.asset_id && canRetakePhotos && <Link href={route('admin.assets.entry', { asset_id: item.asset_id })} className="mt-1 inline-flex text-xs font-black text-indigo-700 hover:underline">Retake this photo</Link>}
                                                    </>
                                                ) : item.summary}
                                            </td>
                                            <td data-label="Sent by" className={td}>{item.submitted_by?.name || '—'}</td>
                                            <td data-label="Rejected" className={td}>{formatDate(item.rejected_at)}</td>
                                            <td data-label="Rejected by" className={td}>
                                                <div>{item.reviewed_by?.name || '—'}</div>
                                                {item.on_behalf_of && item.on_behalf_of.id !== item.reviewed_by?.id && <div className="text-xs text-gray-500">For {item.on_behalf_of.name}</div>}
                                            </td>
                                            <td data-label="Reason" className="px-4 py-3 text-red-800">{item.reason || 'No rejection message was provided.'}</td>
                                        </StackRow>
                                    ))}
                                </tbody>
                            </table>
                        )}

                        {tab === 'requests' && (
                            <table className="stack-table w-full divide-y divide-gray-200 text-sm text-gray-700">
                                <thead className="bg-gray-50">
                                    <tr>
                                        {['Request', 'Details', 'Requested by', 'Sent', 'Status', 'Reviewed by', 'Note'].map(label => <th key={label} className={th}>{label}</th>)}
                                    </tr>
                                </thead>
                                <tbody key={requests?.current_page} className="loaded-in divide-y divide-gray-100">
                                    {requestRows.length === 0 ? <Empty colSpan={7}>{hasActiveFilters ? 'No requests match these filters.' : 'No requests yet.'}</Empty> : requestRows.map(change => (
                                        <StackRow key={change.id} title={change.summary} note={`${actionLabels[change.action] || change.action} · ${change.status}`}>
                                            <td data-label="Request" className={`${td} font-bold text-gray-900`}>{actionLabels[change.action] || change.action}</td>
                                            <td data-label="Details" className="px-4 py-3">{change.summary}</td>
                                            <td data-label="Requested by" className={td}>{change.requester?.name || '—'}</td>
                                            <td data-label="Sent" className={td}>{formatDate(change.created_at)}</td>
                                            <td data-label="Status" className={td}>
                                                <span className={`rounded-full px-2.5 py-1 text-xs font-bold uppercase ${statusClass(change.status)}`}>{change.status}</span>
                                            </td>
                                            <td data-label="Reviewed by" className={td}>{change.reviewer?.name ? `${change.reviewer.name} · ${formatDate(change.reviewed_at)}` : '—'}</td>
                                            <td data-label="Note" className="px-4 py-3">{change.review_note || '—'}</td>
                                        </StackRow>
                                    ))}
                                </tbody>
                            </table>
                        )}
                    </div>
                    {tab === 'archived' && <Pager page={archived} pageName="archived_page" label="archived asset(s)" />}
                    {tab === 'changes' && <Pager page={changes} pageName="changes_page" label="asset change(s)" />}
                    {tab === 'added' && <Pager page={added} pageName="added_page" label="added asset(s)" />}
                    {tab === 'requests' && <Pager page={requests} pageName="requests_page" label="request(s)" />}
                    {tab === 'rejected' && <Pager page={rejected} pageName="rejected_page" label="rejected item(s)" />}
                </section>
            </div>
            {confirmDialog}
        </SidebarLayout>
    );
}
