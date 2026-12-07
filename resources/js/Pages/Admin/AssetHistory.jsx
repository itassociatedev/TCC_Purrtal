import React, { useState } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import SidebarLayout from '@/Layouts/SidebarLayout';
import { getAssetLinks } from '@/Config/navigation';

const formatDate = value => value ? new Date(value).toLocaleString() : '—';

const actionLabels = {
    'admin.assets.store': 'Add asset',
    'admin.assets.archive': 'Archive asset',
    'admin.assets.bulk-archive': 'Archive assets',
    'admin.assets.archived.restore': 'Restore asset',
};

const statusClass = status => status === 'pending'
    ? 'bg-amber-100 text-amber-800'
    : status === 'approved' ? 'bg-emerald-100 text-emerald-800' : 'bg-red-100 text-red-800';

function Pager({ page, label }) {
    if (!page?.links || page.links.length <= 3) return null;
    return (
        <nav className="flex flex-wrap justify-center gap-1 border-t border-gray-200 p-4" aria-label={label}>
            {page.links.map((link, index) => {
                const text = String(link.label).replace('&laquo;', '<').replace('&raquo;', '>');
                return link.url ? (
                    <Link
                        key={`${index}-${link.label}`}
                        href={link.url}
                        preserveScroll
                        preserveState
                        className={`rounded border px-3 py-1.5 text-sm ${link.active ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-gray-300 text-gray-700 hover:bg-gray-50'}`}
                    >
                        {text}
                    </Link>
                ) : (
                    <span key={`${index}-${link.label}`} className="rounded border border-gray-200 px-3 py-1.5 text-sm text-gray-400">{text}</span>
                );
            })}
        </nav>
    );
}

function Empty({ colSpan, children }) {
    return (
        <tr>
            <td colSpan={colSpan} className="px-4 py-10 text-center text-sm text-gray-500">{children}</td>
        </tr>
    );
}

const th = 'whitespace-nowrap px-4 py-3 text-left text-xs font-black uppercase tracking-tighter text-gray-500';
const td = 'whitespace-nowrap px-4 py-3';

/** Asset History: what a user added, archived or asked to restore. Executives and the IT Supervisor see everyone's. */
export default function AssetHistory({ added, archived, requests, seesEverything = false }) {
    const { auth } = usePage().props;
    const [tab, setTab] = useState('archived');
    const addedRows = added?.data || [];
    const archivedRows = archived?.data || [];
    const requestRows = requests?.data || [];

    const restore = (asset, asRequest) => {
        const message = asRequest
            ? `Send a request to restore ${asset.name} (${asset.asset_tag})? The IT Supervisor or EVP must approve it.`
            : `Restore ${asset.name} (${asset.asset_tag}) to the asset list?`;
        if (!window.confirm(message)) return;
        router.post(route('admin.assets.archived.restore', asset.id), {}, { preserveScroll: true });
    };

    const tabs = [
        ['archived', `Archived (${archived?.total ?? archivedRows.length})`],
        ['added', `Added (${added?.total ?? addedRows.length})`],
        ['requests', `Requests (${requests?.total ?? requestRows.length})`],
    ];

    return (
        <SidebarLayout
            activeModule="Assets"
            sidebarLinks={getAssetLinks(auth)}
            activeSidebarLinkLabel="Asset History"
            header={
                <div className="flex w-full flex-col gap-1 sm:flex-row sm:items-center sm:justify-between">
                    <h2 className="text-xl font-semibold leading-tight text-gray-800">Asset History</h2>
                    <span className="w-fit rounded-full bg-gray-100 px-3 py-1 text-xs font-bold text-gray-700">
                        {seesEverything ? 'Everyone' : 'Your own activity'}
                    </span>
                </div>
            }
        >
            <Head title="Asset History" />
            <div className="mx-auto max-w-7xl space-y-6 px-4 py-6 sm:px-6 lg:px-8">
                <div className="flex gap-2 border-b border-gray-200" role="tablist" aria-label="Asset history sections">
                    {tabs.map(([key, label]) => (
                        <button
                            key={key}
                            type="button"
                            role="tab"
                            aria-selected={tab === key}
                            onClick={() => setTab(key)}
                            className={`border-b-2 px-4 py-3 text-sm font-bold ${tab === key ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-gray-500'}`}
                        >
                            {label}
                        </button>
                    ))}
                </div>

                <section className="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
                    <div className="overflow-x-auto">
                        {tab === 'archived' && (
                            <table className="min-w-full divide-y divide-gray-200 text-sm text-gray-700">
                                <thead className="bg-gray-50">
                                    <tr>
                                        {['Asset', 'Tag', 'Branch', 'Archived', 'By', 'Reason', 'Photo', 'Restore'].map(label => <th key={label} className={th}>{label}</th>)}
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-gray-100">
                                    {archivedRows.length === 0 ? <Empty colSpan={8}>No archived assets yet.</Empty> : archivedRows.map(asset => (
                                        <tr key={asset.id}>
                                            <td className={`${td} font-bold text-gray-900`}>{asset.name}</td>
                                            <td className={`${td} font-mono`}>{asset.asset_tag}</td>
                                            <td className={td}>{asset.branch || '—'}</td>
                                            <td className={td}>{formatDate(asset.archived_at)}</td>
                                            <td className={td}>
                                                <div>{asset.archived_by?.name || '—'}</div>
                                                {asset.requested_by && asset.requested_by.id !== asset.archived_by?.id && (
                                                    <div className="text-xs text-gray-500">Requested by {asset.requested_by.name}</div>
                                                )}
                                            </td>
                                            <td className={td}>{asset.archive_reason === 'import_reversal' ? 'Import archived' : 'Archived'}</td>
                                            <td className={td}>
                                                {asset.proof_url ? (
                                                    <a href={asset.proof_url} target="_blank" rel="noreferrer">
                                                        <img src={asset.proof_url} alt={`Photo of ${asset.name}`} className="h-10 w-10 rounded object-cover" />
                                                    </a>
                                                ) : '—'}
                                            </td>
                                            <td className={td}>
                                                {asset.restore_pending ? (
                                                    <span className="rounded-full bg-amber-100 px-2.5 py-1 text-xs font-bold text-amber-800">Restore pending</span>
                                                ) : asset.can_restore ? (
                                                    <button type="button" onClick={() => restore(asset, false)} className="font-bold text-indigo-700 hover:underline">Restore</button>
                                                ) : asset.can_request_restore ? (
                                                    <button type="button" onClick={() => restore(asset, true)} className="font-bold text-indigo-700 hover:underline">Request restore</button>
                                                ) : <span className="text-xs text-gray-400">—</span>}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        )}

                        {tab === 'added' && (
                            <table className="min-w-full divide-y divide-gray-200 text-sm text-gray-700">
                                <thead className="bg-gray-50">
                                    <tr>
                                        {['Asset', 'Tag', 'Branch', 'Department', 'Added by', 'Added on'].map(label => <th key={label} className={th}>{label}</th>)}
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-gray-100">
                                    {addedRows.length === 0 ? <Empty colSpan={6}>No added assets recorded yet.</Empty> : addedRows.map(asset => (
                                        <tr key={asset.id}>
                                            <td className={`${td} font-bold text-gray-900`}>{asset.name}</td>
                                            <td className={`${td} font-mono`}>{asset.asset_tag}</td>
                                            <td className={td}>{asset.branch || '—'}</td>
                                            <td className={td}>{asset.department || '—'}</td>
                                            <td className={td}>{asset.creator?.name || '—'}</td>
                                            <td className={td}>{formatDate(asset.created_at)}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        )}

                        {tab === 'requests' && (
                            <table className="min-w-full divide-y divide-gray-200 text-sm text-gray-700">
                                <thead className="bg-gray-50">
                                    <tr>
                                        {['Request', 'Details', 'Requested by', 'Sent', 'Status', 'Reviewed by', 'Note'].map(label => <th key={label} className={th}>{label}</th>)}
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-gray-100">
                                    {requestRows.length === 0 ? <Empty colSpan={7}>No requests yet.</Empty> : requestRows.map(change => (
                                        <tr key={change.id}>
                                            <td className={`${td} font-bold text-gray-900`}>{actionLabels[change.action] || change.action}</td>
                                            <td className="px-4 py-3">{change.summary}</td>
                                            <td className={td}>{change.requester?.name || '—'}</td>
                                            <td className={td}>{formatDate(change.created_at)}</td>
                                            <td className={td}>
                                                <span className={`rounded-full px-2.5 py-1 text-xs font-bold uppercase ${statusClass(change.status)}`}>{change.status}</span>
                                            </td>
                                            <td className={td}>{change.reviewer?.name ? `${change.reviewer.name} · ${formatDate(change.reviewed_at)}` : '—'}</td>
                                            <td className="px-4 py-3">{change.review_note || '—'}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        )}
                    </div>
                    {tab === 'archived' && <Pager page={archived} label="Archived asset pages" />}
                    {tab === 'added' && <Pager page={added} label="Added asset pages" />}
                    {tab === 'requests' && <Pager page={requests} label="Request pages" />}
                </section>
            </div>
        </SidebarLayout>
    );
}
