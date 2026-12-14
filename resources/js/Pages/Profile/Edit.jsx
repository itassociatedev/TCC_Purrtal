import { getDashboardLinks } from '@/Config/navigation';
import SidebarLayout from '@/Layouts/SidebarLayout';
import { Head } from '@inertiajs/react';
import UpdatePasswordForm from './Partials/UpdatePasswordForm';
import UpdateProfileInformationForm from './Partials/UpdateProfileInformationForm';
import StaffAssetActionModal from '@/Components/Assets/StaffAssetActionModal';
import MyAssetDetailsModal from '@/Components/Assets/MyAssetDetailsModal';
import { useEffect, useRef, useState } from 'react';

const PER_PAGE = 5;

const formatDate = (value) => {
    if (!value) return '-';
    const date = new Date(value);
    return Number.isNaN(date.getTime()) ? '-' : date.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
};

function AcknowledgmentBadge({ pending }) {
    return pending
        ? <span className="px-2 py-0.5 rounded-full border text-[10px] font-black uppercase tracking-widest bg-amber-50 text-amber-700 border-amber-200">Pending</span>
        : <span className="px-2 py-0.5 rounded-full border text-[10px] font-black uppercase tracking-widest bg-emerald-50 text-emerald-700 border-emerald-200">Acknowledged</span>;
}

export default function Edit({ mustVerifyEmail, status, accountability = {}, issueTypes }) {

    const dashboardLinks = getDashboardLinks();
    const summary = accountability.summary || { personal: 0, shared: 0, pending: 0, open_requests: 0 };
    const lists = { personal: accountability.personal || [], shared: accountability.shared || [] };
    const pendingAssets = [...lists.personal, ...lists.shared].filter(asset => asset.pending);
    const hasAssets = lists.personal.length + lists.shared.length > 0;
    const [tab, setTab] = useState('personal');
    const [pages, setPages] = useState({ personal: 1, shared: 1 });
    const [search, setSearch] = useState('');
    const sectionRef = useRef(null);

    // Kept by id, so the dialogs show fresh data after an action. The shown asset stays set while a dialog closes.
    const allAssets = [...lists.personal, ...lists.shared];
    const [details, setDetails] = useState({ open: false, id: null });
    const [action, setAction] = useState({ open: false, mode: 'acknowledge', id: null });
    const assetById = (id) => allAssets.find(asset => asset.id === id) || null;
    const openAction = (mode, asset) => setAction({ open: true, mode, id: asset.id });

    // Notifications and the old My Assets address land here: /profile?assets=1 or /profile?asset=12.
    useEffect(() => {
        const params = new URLSearchParams(window.location.search);
        if (!params.has('asset') && !params.has('assets')) return;
        sectionRef.current?.scrollIntoView({ block: 'start' });
        const requested = assetById(Number(params.get('asset')));
        if (requested) {
            setTab(requested.type === 'shared' ? 'shared' : 'personal');
            setDetails({ open: true, id: requested.id });
        }
    }, []);

    const term = search.trim().toLowerCase();
    const items = lists[tab].filter(asset => !term || [asset.name, asset.asset_tag, asset.serial_no, asset.sticker_code, asset.t_number].some(value => String(value || '').toLowerCase().includes(term)));
    const pageCount = Math.max(1, Math.ceil(items.length / PER_PAGE));
    const page = Math.min(pages[tab], pageCount);
    const pageItems = items.slice((page - 1) * PER_PAGE, page * PER_PAGE);
    const setPage = (next) => setPages(previous => ({ ...previous, [tab]: Math.max(1, Math.min(pageCount, next)) }));

    return (
        <SidebarLayout

            activeModule="Profile"
            sidebarLinks={dashboardLinks}
            header={
                <h2 className="text-xl font-semibold leading-tight text-gray-800">
                    Profile
                </h2>
            }
        >
            <Head title="Profile" />

            <div className="pb-12 pt-2">
                <div className="mx-auto max-w-7xl space-y-6 sm:px-6 lg:px-8">
                    <div className="bg-white p-4 shadow sm:rounded-lg sm:p-8">
                        <UpdateProfileInformationForm
                            mustVerifyEmail={mustVerifyEmail}
                            status={status}
                            className="max-w-xl"
                        />
                    </div>

                    <div id="my-assets" ref={sectionRef} className="scroll-mt-24 p-4 sm:p-8 bg-white shadow sm:rounded-lg">
                        <section className="profile-accountability">
                            <header className="flex items-center gap-3">
                                <div className="p-2 bg-indigo-50 text-indigo-600 rounded-lg">
                                    <svg className="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M9 3v2m6-2v2M9 19v2m6-2v2M5 9H3m2 6H3m18-6h-2m2 6h-2M7 19h10a2 2 0 002-2V7a2 2 0 00-2-2H7a2 2 0 00-2 2v10a2 2 0 002 2zM9 9h6v6H9V9z" />
                                    </svg>
                                </div>
                                <div>
                                    <h2 className="text-lg font-medium text-gray-900">My Assets</h2>
                                    <p className="mt-1 text-sm text-gray-600">Company assets you are accountable for.</p>
                                </div>
                            </header>

                            <dl className="mt-6 grid grid-cols-2 gap-3 sm:grid-cols-4">
                                {[['Personal', summary.personal], ['Shared', summary.shared], ['Pending acknowledgment', summary.pending], ['Open requests', summary.open_requests]].map(([label, value]) => (
                                    <div key={label} className="rounded-lg border border-gray-200 bg-gray-50 px-4 py-3">
                                        <dt className="text-[11px] font-black uppercase tracking-tighter text-gray-500">{label}</dt>
                                        <dd className="text-2xl font-black text-gray-900">{value}</dd>
                                    </div>
                                ))}
                            </dl>

                            {pendingAssets.length > 0 && (
                                <div role="status" className="profile-pending-banner mt-4 rounded-lg border border-amber-200 bg-amber-50 p-4">
                                    <p className="text-sm font-bold text-amber-800">
                                        You have {pendingAssets.length} asset{pendingAssets.length === 1 ? '' : 's'} to acknowledge.
                                    </p>
                                    <ul className="mt-2 divide-y divide-amber-100">
                                        {pendingAssets.map(asset => (
                                            <li key={asset.assignment_id} className="flex flex-wrap items-center justify-between gap-2 py-2">
                                                <span className="text-sm text-gray-800"><span className="font-bold">{asset.name}</span> <span className="font-mono text-xs text-gray-500">{asset.asset_tag}</span></span>
                                                <button type="button" onClick={() => openAction('acknowledge', asset)} className="rounded-md bg-amber-600 px-3 py-1.5 text-xs font-bold uppercase tracking-wider text-white hover:bg-amber-700">
                                                    Acknowledge
                                                </button>
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            )}

                            <div className="mt-6 flex gap-2 border-b border-gray-200" role="tablist" aria-label="Accountability type">
                                {[['personal', 'Personal'], ['shared', 'Shared']].map(([key, label]) => (
                                    <button key={key} type="button" role="tab" aria-selected={tab === key} onClick={() => { setTab(key); setSearch(''); }} className={`px-4 py-2 text-xs font-black uppercase tracking-wider border-b-2 ${tab === key ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-gray-500 hover:text-gray-700'}`}>
                                        {label} ({lists[key].length})
                                    </button>
                                ))}
                            </div>

                            {lists[tab].length > PER_PAGE && (
                                <input type="search" value={search} onChange={(event) => { setSearch(event.target.value); setPages({ personal: 1, shared: 1 }); }} placeholder="Search by name, tag or serial number" aria-label="Search my assets" className="mt-4 block w-full rounded-md border-gray-300 text-sm shadow-sm sm:max-w-sm" />
                            )}

                            <ul className="divide-y divide-gray-100">
                                {pageItems.map(asset => (
                                    <li key={asset.id}>
                                        <button type="button" onClick={() => setDetails({ open: true, id: asset.id })} className="flex w-full flex-wrap items-center justify-between gap-3 px-2 text-left py-3 rounded-md hover:bg-indigo-50">
                                            <div className="min-w-0">
                                                <p className="text-sm font-bold text-indigo-700">{asset.name}</p>
                                                <p className="text-xs text-gray-500">
                                                    <span className="font-mono">{asset.asset_tag}</span> · {asset.condition || 'Unknown'} · Assigned {formatDate(asset.assigned_at)}
                                                    {asset.type === 'shared' && (asset.is_team_leader ? '' : ` · Leader: ${asset.leader_name || 'none'}`)}
                                                </p>
                                            </div>
                                            <div className="flex items-center gap-2">
                                                {asset.type === 'shared' && asset.is_team_leader && (
                                                    <span className="px-2 py-0.5 rounded-full border text-[10px] font-black uppercase tracking-widest bg-indigo-50 text-indigo-700 border-indigo-200">You are the leader</span>
                                                )}
                                                <AcknowledgmentBadge pending={asset.pending} />
                                            </div>
                                        </button>
                                    </li>
                                ))}
                                {pageItems.length === 0 && <li className="py-6 text-center text-sm text-gray-500">{term && lists[tab].length > 0 ? 'No assets match your search.' : `No ${tab} assets assigned.`}</li>}
                            </ul>

                            {pageCount > 1 && (
                                <div className="mt-3 flex items-center justify-between">
                                    <button type="button" disabled={page === 1} onClick={() => setPage(page - 1)} className="rounded border px-3 py-1 text-xs font-bold disabled:opacity-40">Previous</button>
                                    <span className="text-xs font-bold text-gray-500">Page {page} of {pageCount}</span>
                                    <button type="button" disabled={page === pageCount} onClick={() => setPage(page + 1)} className="rounded border px-3 py-1 text-xs font-bold disabled:opacity-40">Next</button>
                                </div>
                            )}

                            {hasAssets && (
                                <div className="mt-4 flex flex-wrap justify-end gap-2">
                                    <a href={route('staff.assets.export-excel')} className="inline-flex items-center px-4 py-2 bg-white border border-gray-300 rounded-md font-semibold text-xs text-gray-700 uppercase tracking-widest shadow-sm hover:bg-gray-50">
                                        Download Excel
                                    </a>
                                    <a href={route('staff.assets.accountability-pdf')} className="inline-flex items-center px-4 py-2 bg-indigo-600 border border-indigo-600 rounded-md font-semibold text-xs text-white uppercase tracking-widest shadow-sm hover:bg-indigo-700">Download Accountability Form</a>
                                </div>
                            )}
                        </section>
                    </div>

                    <MyAssetDetailsModal
                        show={details.open && Boolean(assetById(details.id))}
                        asset={assetById(details.id)}
                        onClose={() => setDetails(previous => ({ ...previous, open: false }))}
                        onAction={(mode) => { setDetails(previous => ({ ...previous, open: false })); openAction(mode, assetById(details.id)); }}
                    />

                    <StaffAssetActionModal
                        show={action.open && Boolean(assetById(action.id))}
                        mode={action.mode}
                        asset={assetById(action.id)}
                        issueTypes={issueTypes}
                        onClose={() => setAction(previous => ({ ...previous, open: false }))}
                    />

                    <div className="bg-white p-4 shadow sm:rounded-lg sm:p-8">
                        <UpdatePasswordForm className="max-w-xl" />
                    </div>


                </div>
            </div>
        </SidebarLayout>
    );
}
