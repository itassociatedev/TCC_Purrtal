import { ServerPagination } from '@/Components/PaginationControls';
import React, { useState } from 'react';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import SidebarLayout from '@/Layouts/SidebarLayout';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import InputError from '@/Components/InputError';
import { getAssetLinks } from '@/Config/navigation';
import PhotoReview from '@/Pages/Assets/PhotoReview';
import AssetStaffRequests from '@/Pages/Admin/AssetStaffRequests';

const localDateTime = date => {
    const adjusted = new Date(date.getTime() - date.getTimezoneOffset() * 60000);
    return adjusted.toISOString().slice(0, 16);
};

const formatDate = value => value ? new Date(value).toLocaleString() : '—';

const requestDetailGroups = [
    { title: 'Asset', fields: [['name', 'Name'], ['asset_tag', 'Asset tag'], ['category', 'Category'], ['classification', 'Classification']] },
    { title: 'Location', fields: [['branch', 'Branch'], ['department', 'Department'], ['area', 'Area']] },
    { title: 'Assignment', fields: [['assigned_personnel', 'Assigned to'], ['accountability_type', 'Accountability'], ['type', 'Accountability']] },
    { title: 'Condition and status', fields: [['condition', 'Condition'], ['asset_status', 'Status']] },
    { title: 'Purchase and value', fields: [['purchase_date', 'Purchase date'], ['supplier_name', 'Supplier'], ['warranty_expiration', 'Warranty expiry'], ['deviation', 'Warranty period'], ['unit_value', 'Unit value'], ['qty', 'Quantity'], ['total_value', 'Total value']] },
    { title: 'Specifications', fields: [['model_no', 'Model'], ['serial_no', 'Serial number'], ['color', 'Color'], ['remarks', 'Remarks']] },
    { title: 'Import options', fields: [['fallback_branch', 'Fallback branch']] },
];

const hiddenRequestFields = new Set([
    'id', 'ids', 'user_id', 'user_ids', 'team_leader_id', 'supplier_id', 'units',
    'file', 'image', 'image_path', 'photo_path', 'accountability_form',
    'user', 'supplier', 'created_at', 'updated_at', '_token', '_method',
]);

const humanizeField = field => field
    .replace(/_/g, ' ')
    .replace(/\b\w/g, character => character.toUpperCase());

const displayNestedValue = value => {
    if (Array.isArray(value)) return value.map(displayNestedValue).filter(Boolean).join(', ');
    if (value && typeof value === 'object') {
        return Object.entries(value)
            .filter(([key, nestedValue]) => !hiddenRequestFields.has(key) && nestedValue !== null && nestedValue !== '')
            .map(([key, nestedValue]) => `${humanizeField(key)}: ${displayNestedValue(nestedValue)}`)
            .join(' · ');
    }
    if (typeof value === 'boolean') return value ? 'Yes' : 'No';
    return value === null || value === undefined ? '' : String(value);
};

const displayDetailValue = (field, value) => {
    if (value === null || value === undefined || value === '') return '';
    if (typeof value === 'boolean') return value ? 'Yes' : 'No';
    if (['unit_value', 'total_value'].includes(field) && Number.isFinite(Number(value))) {
        return Number(value).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }
    if (['purchase_date', 'warranty_expiration'].includes(field) && /^\d{4}-\d{2}-\d{2}$/.test(String(value))) {
        return new Date(`${value}T00:00:00`).toLocaleDateString();
    }
    if (['accountability_type', 'type'].includes(field)) {
        return String(value).toLowerCase() === 'shared' ? 'Shared' : 'Personal';
    }
    if (Array.isArray(value)) {
        return value.map(displayNestedValue).filter(Boolean).join(', ');
    }
    if (typeof value === 'object') {
        return Object.entries(value)
            .filter(([key, nestedValue]) => !hiddenRequestFields.has(key) && nestedValue !== null && nestedValue !== '')
            .map(([key, nestedValue]) => `${humanizeField(key)}: ${displayNestedValue(nestedValue)}`)
            .join(' · ');
    }
    return String(value);
};

function ApprovalRequestDetails({ payload = {}, relatedAssets = [], relatedUsers = [] }) {
    const displayedFields = new Set(requestDetailGroups.flatMap(group => group.fields.map(([field]) => field)));
    const groupedFields = requestDetailGroups.map(group => ({
        ...group,
        values: group.fields
            .filter(([field]) => payload[field] !== null && payload[field] !== undefined && payload[field] !== '')
            .map(([field, label]) => ({ label, value: displayDetailValue(field, payload[field]) }))
            .filter(detail => detail.value),
    })).filter(group => group.values.length > 0);
    const additionalFields = Object.entries(payload)
        .filter(([field, value]) => !displayedFields.has(field) && !hiddenRequestFields.has(field) && value !== null && value !== '')
        .map(([field, value]) => ({ label: humanizeField(field), value: displayDetailValue(field, value) }))
        .filter(detail => detail.value);
    const units = Array.isArray(payload.units) ? payload.units.map((unit, index) => ({
        title: `Asset ${index + 1}`,
        values: Object.entries(unit || {})
            .filter(([field, value]) => !hiddenRequestFields.has(field) && value !== null && value !== '')
            .map(([field, value]) => ({ label: humanizeField(field), value: displayDetailValue(field, value) }))
            .filter(detail => detail.value),
    })).filter(unit => unit.values.length > 0) : [];

    if (!groupedFields.length && !additionalFields.length && !units.length && !relatedAssets.length && !relatedUsers.length) {
        return <p className="text-sm text-gray-500">This request has no additional field details.</p>;
    }

    return (
        <div className="space-y-4 border-t border-gray-200 p-4">
            {relatedAssets.length > 0 && (
                <section>
                    <h3 className="mb-2 text-xs font-bold uppercase tracking-wide text-gray-500">Affected assets</h3>
                    <div className="flex flex-wrap gap-2">
                        {relatedAssets.map(asset => (
                            <span key={asset.id} className="rounded-lg border border-indigo-100 bg-white px-3 py-2 text-sm">
                                <span className="font-mono font-bold text-indigo-700">{asset.asset_tag || `Asset #${asset.id}`}</span>
                                {asset.name && <span className="ml-2 text-gray-700">{asset.name}</span>}
                            </span>
                        ))}
                    </div>
                </section>
            )}
            {relatedUsers.length > 0 && (
                <section>
                    <h3 className="mb-2 text-xs font-bold uppercase tracking-wide text-gray-500">People involved</h3>
                    <div className="flex flex-wrap gap-2">
                        {relatedUsers.map(user => (
                            <span key={user.id} className="rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm">
                                <span className="font-semibold text-gray-800">{user.name || `Employee #${user.id}`}</span>
                                <span className="ml-2 text-xs text-gray-500">{user.role}</span>
                            </span>
                        ))}
                    </div>
                </section>
            )}
            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                {groupedFields.map(group => (
                    <section key={group.title} className="rounded-lg border border-gray-200 bg-white p-4">
                        <h3 className="mb-3 text-xs font-bold uppercase tracking-wide text-gray-500">{group.title}</h3>
                        <dl className="space-y-2">
                            {group.values.map(detail => (
                                <div key={detail.label} className="flex items-start justify-between gap-3 text-sm">
                                    <dt className="text-gray-500">{detail.label}</dt>
                                    <dd className="text-right font-semibold text-gray-900">{detail.value}</dd>
                                </div>
                            ))}
                        </dl>
                    </section>
                ))}
                {additionalFields.length > 0 && (
                    <section className="rounded-lg border border-gray-200 bg-white p-4">
                        <h3 className="mb-3 text-xs font-bold uppercase tracking-wide text-gray-500">Other request details</h3>
                        <dl className="space-y-2">
                            {additionalFields.map(detail => (
                                <div key={detail.label} className="flex items-start justify-between gap-3 text-sm">
                                    <dt className="text-gray-500">{detail.label}</dt>
                                    <dd className="break-all text-right font-semibold text-gray-900">{detail.value}</dd>
                                </div>
                            ))}
                        </dl>
                    </section>
                )}
            </div>
            {units.length > 0 && (
                <section>
                    <h3 className="mb-2 text-xs font-bold uppercase tracking-wide text-gray-500">Individual unit details</h3>
                    <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                        {units.map(unit => (
                            <div key={unit.title} className="rounded-lg border border-gray-200 bg-white p-4">
                                <h4 className="mb-3 font-bold text-gray-800">{unit.title}</h4>
                                <dl className="space-y-2">
                                    {unit.values.map(detail => (
                                        <div key={detail.label} className="flex items-start justify-between gap-3 text-sm">
                                            <dt className="text-gray-500">{detail.label}</dt>
                                            <dd className="break-all text-right font-semibold text-gray-900">{detail.value}</dd>
                                        </div>
                                    ))}
                                </dl>
                            </div>
                        ))}
                    </div>
                </section>
            )}
        </div>
    );
}

/**
 * Per-task handoff (IT Supervisor only): give one pending task to an IT Associate or Intern,
 * see who holds it, and take it back. Date-range delegation above still covers every task.
 */
function HandoffControl({ type, id, holder, associates }) {
    const [to, setTo] = useState('');
    const [busy, setBusy] = useState(false);
    const options = { preserveScroll: true, onStart: () => setBusy(true), onFinish: () => setBusy(false) };

    if (holder) {
        return (
            <div className="mt-3 flex flex-wrap items-center gap-2 rounded-md bg-sky-50 px-3 py-2 text-xs text-sky-900">
                <span>Handed to <span className="font-bold">{holder.to?.name || 'a former user'}</span></span>
                <button
                    type="button"
                    disabled={busy}
                    onClick={() => router.post(route('admin.assets.approvals.handoffs.take-back', holder.id), {}, options)}
                    className="ml-auto font-bold text-sky-700 underline hover:text-sky-900 disabled:opacity-50"
                >
                    Take back
                </button>
            </div>
        );
    }

    if (!associates.length) return null;

    return (
        <div className="mt-3 flex flex-wrap items-center gap-2 text-xs">
            <select
                value={to}
                onChange={event => setTo(event.target.value)}
                aria-label="Hand this task to"
                className="min-w-0 flex-1 rounded-md border-gray-300 py-1 text-xs shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
            >
                <option value="">Hand off to…</option>
                {associates.map(associate => (
                    <option key={associate.id} value={associate.id}>{associate.name}</option>
                ))}
            </select>
            <button
                type="button"
                disabled={!to || busy}
                onClick={() => router.post(route('admin.assets.approvals.handoffs.store'), { type, id, to_user_id: to }, { ...options, onSuccess: () => setTo('') })}
                className="rounded-md border border-gray-300 px-3 py-1.5 font-bold text-gray-700 hover:bg-gray-50 disabled:opacity-50"
            >
                Hand off
            </button>
        </div>
    );
}

export default function AssetApprovals({
    requests,
    pendingChangeIds = [],
    myRequests,
    history,
    pendingSubmissions,
    rejectedSubmissions,
    pendingCount = 0,
    canDecidePhotos = false,
    delegations = [],
    associates = [],
    canApprove = false,
    canManageDelegations = false,
    canHandOff = false,
    changeHandoffs = {},
    photoHandoffs = {},
    canHandleStaffRequests = false,
    openStaffRequestCount = 0,
    canConfirmReturnsDirectly = false,
    conditionOptions = [],
    initialTab = 'changes',
    initialRequestView = 'queue',
    initialPhotoTab = 'pending',
}) {
    const { auth } = usePage().props;
    const assetLinks = getAssetLinks(auth);
    const requestRows = Array.isArray(requests) ? requests : (requests?.data || []);
    const myRequestRows = Array.isArray(myRequests) ? myRequests : (myRequests?.data || []);
    const historyRows = Array.isArray(history) ? history : (history?.data || []);
    const delegationRows = Array.isArray(delegations) ? delegations : (delegations?.data || []);
    const [tab, setTab] = useState(initialTab);
    const [requestView, setRequestView] = useState(initialRequestView);
    const requestPage = requestView === 'mine' ? myRequests : requestView === 'history' ? history : requests;
    const visibleRequestRows = requestView === 'mine' ? myRequestRows : requestView === 'history' ? historyRows : requestRows;
    const [notes, setNotes] = useState({});
    const [selectedIds, setSelectedIds] = useState([]);
    const queueActive = requestView === 'queue' && canApprove;
    const pagePendingIds = requestRows.filter(change => change.status === 'pending').map(change => change.id);
    const allOnPageSelected = pagePendingIds.length > 0 && pagePendingIds.every(id => selectedIds.includes(id));
    const toggleOne = id => setSelectedIds(current => current.includes(id) ? current.filter(item => item !== id) : [...current, id]);
    const togglePage = () => setSelectedIds(current => allOnPageSelected
        ? current.filter(id => !pagePendingIds.includes(id))
        : [...new Set([...current, ...pagePendingIds])]);
    const bulkAcknowledge = () => {
        if (selectedIds.length === 0) return;
        if (!window.confirm(`Acknowledge and apply ${selectedIds.length} asset request(s)?`)) return;
        router.post(route('admin.assets.approvals.bulk-approve'), { ids: selectedIds }, {
            preserveScroll: true,
            onSuccess: () => setSelectedIds([]),
        });
    };
    const delegationForm = useForm({
        associate_id: '',
        starts_at: localDateTime(new Date()),
        ends_at: '',
    });

    const review = (change, decision) => {
        const note = (notes[change.id] || '').trim();
        if (decision === 'reject' && !note) return;
        router.post(route(`admin.assets.approvals.${decision}`, change.id), {
            note,
        }, { preserveScroll: true });
    };

    const createDelegation = event => {
        event.preventDefault();
        delegationForm.post(route('admin.assets.approvals.delegations.store'), {
            preserveScroll: true,
            onSuccess: () => delegationForm.reset('associate_id', 'ends_at'),
        });
    };

    const revokeDelegation = delegation => {
        router.delete(route('admin.assets.approvals.delegations.revoke', delegation.id), {
            preserveScroll: true,
        });
    };

    return (
        <SidebarLayout
            activeModule="Assets"
            sidebarLinks={assetLinks}
            header={<h2 className="text-xl font-semibold text-gray-800">Asset Approvals</h2>}
        >
            <Head title="Asset Approvals" />
            <div className="mx-auto max-w-7xl space-y-6 px-4 py-6 sm:px-6 lg:px-8">
                <div className="flex gap-2 border-b border-gray-200" role="tablist" aria-label="Asset approval sections">
                    <button
                        type="button"
                        role="tab"
                        aria-selected={tab === 'changes'}
                        onClick={() => setTab('changes')}
                        className={`border-b-2 px-4 py-3 text-sm font-bold ${tab === 'changes' ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-gray-500'}`}
                    >
                        Asset Changes
                    </button>
                    <button
                        type="button"
                        role="tab"
                        aria-selected={tab === 'photos'}
                        onClick={() => setTab('photos')}
                        className={`border-b-2 px-4 py-3 text-sm font-bold ${tab === 'photos' ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-gray-500'}`}
                    >
                        Photo Submissions ({pendingCount})
                    </button>
                    {canHandleStaffRequests && (
                        <button
                            type="button"
                            role="tab"
                            aria-selected={tab === 'staffRequests'}
                            onClick={() => setTab('staffRequests')}
                            className={`border-b-2 px-4 py-3 text-sm font-bold inline-flex items-center gap-2 ${tab === 'staffRequests' ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-gray-500'}`}
                        >
                            Staff Requests
                            {openStaffRequestCount > 0 && <span className="min-w-[1.25rem] rounded-full bg-amber-500 px-1.5 py-0.5 text-[10px] leading-none text-white">{openStaffRequestCount}</span>}
                        </button>
                    )}
                </div>

                {tab === 'changes' && canManageDelegations && (
                    <section className="rounded-xl border border-gray-200 bg-white p-5 shadow-sm">
                        <div className="mb-4">
                            <h1 className="text-lg font-black text-gray-900">Temporary approval delegates</h1>
                            <p className="mt-1 text-sm text-gray-500">Choose an IT Associate or IT Intern and the period when they may approve asset changes on your behalf.</p>
                        </div>
                        <form onSubmit={createDelegation} className="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
                            <label className="text-sm font-semibold text-gray-700">
                                IT Associate or IT Intern
                                <select
                                    value={delegationForm.data.associate_id}
                                    onChange={event => delegationForm.setData('associate_id', event.target.value)}
                                    className="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                    required
                                >
                                    <option value="">Select an IT Associate or Intern</option>
                                    {associates.map(associate => (
                                        <option key={associate.id} value={associate.id}>
                                            {associate.name}{associate.position ? ` — ${associate.position}` : ''}
                                        </option>
                                    ))}
                                </select>
                                <InputError message={delegationForm.errors.associate_id} className="mt-1" />
                            </label>
                            <label className="text-sm font-semibold text-gray-700">
                                Starts
                                <input
                                    type="datetime-local"
                                    value={delegationForm.data.starts_at}
                                    onChange={event => delegationForm.setData('starts_at', event.target.value)}
                                    className="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                    required
                                />
                                <InputError message={delegationForm.errors.starts_at} className="mt-1" />
                            </label>
                            <label className="text-sm font-semibold text-gray-700">
                                Ends
                                <input
                                    type="datetime-local"
                                    value={delegationForm.data.ends_at}
                                    onChange={event => delegationForm.setData('ends_at', event.target.value)}
                                    className="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                    required
                                />
                                <InputError message={delegationForm.errors.ends_at} className="mt-1" />
                            </label>
                            <div className="flex items-end">
                                <PrimaryButton disabled={delegationForm.processing} className="w-full justify-center">
                                    Create delegation
                                </PrimaryButton>
                            </div>
                        </form>

                        <div className="mt-5 divide-y divide-gray-100 border-t border-gray-100">
                            {delegationRows.length === 0 ? (
                                <p className="py-4 text-sm text-gray-500">No delegations have been created.</p>
                            ) : delegationRows.map(delegation => {
                                const active = !delegation.revoked_at && new Date(delegation.starts_at) <= new Date() && new Date(delegation.ends_at) > new Date();
                                return (
                                    <div key={delegation.id} className="flex flex-col gap-3 py-3 sm:flex-row sm:items-center sm:justify-between">
                                        <div>
                                            <p className="font-bold text-gray-900">{delegation.associate?.name || 'Associate unavailable'}</p>
                                            <p className="text-xs text-gray-500">{formatDate(delegation.starts_at)} — {formatDate(delegation.ends_at)}</p>
                                        </div>
                                        <div className="flex items-center gap-3">
                                            <span className={`rounded-full px-2.5 py-1 text-xs font-bold ${delegation.revoked_at ? 'bg-gray-100 text-gray-600' : active ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800'}`}>
                                                {delegation.revoked_at ? 'Revoked' : active ? 'Active' : 'Scheduled / expired'}
                                            </span>
                                            {!delegation.revoked_at && (
                                                <SecondaryButton type="button" onClick={() => revokeDelegation(delegation)} className="!px-3 !py-1.5 text-xs">
                                                    Revoke
                                                </SecondaryButton>
                                            )}
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    </section>
                )}

                {tab === 'changes' && (
                <section className="rounded-xl border border-gray-200 bg-white shadow-sm">
                    <div className="border-b border-gray-200 p-5">
                        <h1 className="text-lg font-black text-gray-900">
                            {requestView === 'mine' ? 'My submissions and feedback' : requestView === 'history' ? 'Asset approval history' : 'Asset change requests'}
                        </h1>
                        <p className="mt-1 text-sm text-gray-500">
                            {requestView === 'history'
                                ? 'Approved and rejected asset changes, including reviewer feedback.'
                                : 'Every asset addition, edit, import, assignment and archive made by IT staff, Inventory or Procurement waits here until the IT Supervisor acknowledges it. The IT Supervisor and EVP apply their own changes directly.'}
                        </p>
                        <div className="mt-4 flex gap-2" role="tablist" aria-label="Asset change request lists">
                            <button
                                type="button"
                                role="tab"
                                aria-selected={requestView === 'queue'}
                                onClick={() => setRequestView('queue')}
                                className={`rounded-md px-3 py-2 text-sm font-semibold ${requestView === 'queue' ? 'bg-indigo-100 text-indigo-800' : 'text-gray-600 hover:bg-gray-100'}`}
                            >
                                Review queue
                            </button>
                            <button
                                type="button"
                                role="tab"
                                aria-selected={requestView === 'mine'}
                                onClick={() => setRequestView('mine')}
                                className={`rounded-md px-3 py-2 text-sm font-semibold ${requestView === 'mine' ? 'bg-indigo-100 text-indigo-800' : 'text-gray-600 hover:bg-gray-100'}`}
                            >
                                My submissions
                            </button>
                            <button
                                type="button"
                                role="tab"
                                aria-selected={requestView === 'history'}
                                onClick={() => setRequestView('history')}
                                className={`rounded-md px-3 py-2 text-sm font-semibold ${requestView === 'history' ? 'bg-indigo-100 text-indigo-800' : 'text-gray-600 hover:bg-gray-100'}`}
                            >
                                History ({history?.total ?? historyRows.length})
                            </button>
                        </div>
                        {requestView === 'queue' && !canApprove && (
                            <p className="mt-3 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-800">
                                You can review request details, but only the IT Supervisor, the EVP, a delegated approver, or someone a task was handed to can approve or reject them.
                            </p>
                        )}
                    </div>
                    {queueActive && pagePendingIds.length > 0 && (
                        <div className="flex flex-wrap items-center gap-3 border-b border-gray-200 bg-indigo-50/60 px-5 py-3">
                            <label className="inline-flex items-center gap-2 text-sm font-bold text-gray-700">
                                <input type="checkbox" checked={allOnPageSelected} onChange={togglePage} className="h-4 w-4 rounded border-gray-300 text-indigo-600" />
                                Select this page
                            </label>
                            {pendingChangeIds.length > pagePendingIds.length && (
                                <button type="button" onClick={() => setSelectedIds(pendingChangeIds)} className="text-sm font-bold text-indigo-700 underline">
                                    Select all {pendingChangeIds.length} pending
                                </button>
                            )}
                            {selectedIds.length > 0 && (
                                <button type="button" onClick={() => setSelectedIds([])} className="text-sm font-semibold text-gray-500 underline">Clear</button>
                            )}
                            <span className="text-sm text-gray-600">{selectedIds.length} selected</span>
                            <PrimaryButton type="button" disabled={selectedIds.length === 0} onClick={bulkAcknowledge} className="ml-auto">
                                Acknowledge selected ({selectedIds.length})
                            </PrimaryButton>
                        </div>
                    )}
                    <div className="divide-y divide-gray-100">
                        {visibleRequestRows.length === 0 ? (
                            <p className="p-8 text-center text-sm text-gray-500">
                                {requestView === 'mine'
                                    ? 'You have not submitted any asset changes.'
                                    : requestView === 'history'
                                        ? 'No approved or rejected asset changes yet.'
                                        : 'No pending asset change requests.'}
                            </p>
                        ) : visibleRequestRows.map(change => (
                            <article key={change.id} className="space-y-4 p-5">
                                <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                                    {queueActive && change.status === 'pending' && (
                                        <input type="checkbox" aria-label={`Select request ${change.id}`} checked={selectedIds.includes(change.id)} onChange={() => toggleOne(change.id)} className="mt-1 h-4 w-4 shrink-0 rounded border-gray-300 text-indigo-600" />
                                    )}
                                    <div className="flex-1">
                                        <p className="font-bold text-gray-900">{change.summary}</p>
                                        <p className="mt-1 text-xs text-gray-500">
                                            Submitted by {change.requester?.name || 'Former user'} · {formatDate(change.created_at)}
                                        </p>
                                    </div>
                                    <span className={`w-fit rounded-full px-2.5 py-1 text-xs font-bold uppercase ${change.status === 'pending' ? 'bg-amber-100 text-amber-800' : change.status === 'approved' ? 'bg-emerald-100 text-emerald-800' : 'bg-red-100 text-red-800'}`}>
                                        {change.status}
                                    </span>
                                </div>

                                {change.files?.length > 0 && (
                                    <div className="rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-700">
                                        <span className="font-semibold">Attachments:</span>
                                        <ul className="mt-1 space-y-1">
                                            {change.files.map((file, index) => (
                                                <li key={`${file.name}-${index}`}>
                                                    {file.download_url ? (
                                                        <a href={file.download_url} className="inline-flex items-center gap-2 text-indigo-700 underline hover:text-indigo-900">
                                                            {String(file.mime || '').startsWith('image/') && (
                                                                <img src={file.download_url} alt={file.name} className="h-16 w-16 rounded object-cover" />
                                                            )}
                                                            {file.name}
                                                        </a>
                                                    ) : file.name}
                                                </li>
                                            ))}
                                        </ul>
                                    </div>
                                )}

                                <details className="overflow-hidden rounded-lg border border-gray-200 bg-gray-50">
                                    <summary className="flex cursor-pointer items-center justify-between gap-3 px-4 py-3 text-sm font-semibold text-indigo-700 hover:bg-indigo-50">
                                        <span>View request details</span>
                                        <span className="text-xs font-medium text-gray-500">Asset, assignment, and change information</span>
                                    </summary>
                                    <ApprovalRequestDetails
                                        payload={change.payload}
                                        relatedAssets={change.related_assets}
                                        relatedUsers={change.related_users}
                                    />
                                </details>

                                {change.failure_message && (
                                    <p className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">
                                        Approval could not be applied: {change.failure_message}
                                    </p>
                                )}
                                {change.status === 'rejected' && (
                                    <p className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-800">
                                        Supervisor feedback: {change.review_note || 'No feedback was recorded.'}
                                    </p>
                                )}
                                {change.status === 'approved' && change.review_note && (
                                    <p className="rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-700">
                                        Review note: {change.review_note}
                                    </p>
                                )}
                                {change.status !== 'pending' && (
                                    <p className="text-xs text-gray-500">
                                        Reviewed by {change.reviewer?.name || 'Former user'}{change.approved_for?.name ? ` on behalf of ${change.approved_for.name}` : ''} · {formatDate(change.reviewed_at)}
                                    </p>
                                )}

                                {change.status === 'pending' && canHandOff && requestView === 'queue' && (
                                    <HandoffControl type="change" id={change.id} holder={changeHandoffs[change.id]} associates={associates} />
                                )}

                                {change.status === 'pending' && canApprove && (
                                    <div className="space-y-3 rounded-md border border-indigo-100 bg-indigo-50/50 p-3">
                                        <label className="block text-sm font-semibold text-gray-700">
                                            Review note (required when rejecting)
                                            <textarea
                                                value={notes[change.id] || ''}
                                                onChange={event => setNotes(current => ({ ...current, [change.id]: event.target.value }))}
                                                rows="2"
                                                maxLength="1000"
                                                className="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                            />
                                        </label>
                                        <div className="flex flex-wrap justify-end gap-2">
                                            <SecondaryButton type="button" disabled={!(notes[change.id] || '').trim()} onClick={() => review(change, 'reject')} className="!text-red-700">
                                                Reject
                                            </SecondaryButton>
                                            <PrimaryButton type="button" onClick={() => review(change, 'approve')}>
                                                Approve and apply
                                            </PrimaryButton>
                                        </div>
                                    </div>
                                )}
                            </article>
                        ))}
                    </div>
                    <ServerPagination page={requestPage} pageName={requestView === 'mine' ? 'my_requests_page' : requestView === 'history' ? 'history_page' : 'requests_page'} label="request(s)" />
                </section>
                )}

                {tab === 'photos' && (
                    <PhotoReview
                        embedded
                        initialTab={initialPhotoTab}
                        pendingSubmissions={pendingSubmissions}
                        rejectedSubmissions={rejectedSubmissions}
                        pendingCount={pendingCount}
                        canDecide={canDecidePhotos}
                        renderHandoff={canHandOff
                            ? submission => <HandoffControl type="photo" id={submission.id} holder={photoHandoffs[submission.id]} associates={associates} />
                            : null}
                    />
                )}

                {tab === 'staffRequests' && canHandleStaffRequests && (
                    <section className="rounded-xl border border-gray-200 bg-white p-5 shadow-sm">
                        <AssetStaffRequests conditionOptions={conditionOptions} canConfirmDirectly={canConfirmReturnsDirectly} />
                    </section>
                )}
            </div>
        </SidebarLayout>
    );
}
