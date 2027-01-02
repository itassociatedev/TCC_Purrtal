import BrokenPhotoField from '@/Components/Assets/BrokenPhotoField';
import { becomesBroken } from '@/Utils/assetFindings.mjs';
import { ServerPagination } from '@/Components/PaginationControls';
import React, { useEffect, useState } from 'react';
import useLive, { reloadProps } from '@/Utils/useLive';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import SidebarLayout from '@/Layouts/SidebarLayout';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import InputError from '@/Components/InputError';
import { getAssetLinks } from '@/Config/navigation';
import isRowTap from '@/Utils/tapToTick';
import PhotoReview from '@/Pages/Assets/PhotoReview';
import assetPhotoUrl, { photoSize } from '@/Utils/assetPhotoUrl';
import { trackTask } from '@/Utils/assetTasks';
import RequestAssets from '@/Components/Assets/RequestAssets';
import { claimFlashEvent } from '@/Components/flashEvents.mjs';
import useConfirm from '@/Utils/useConfirm';
import DateRangeField from '@/Components/DateRangeField';
import { PhotoButton } from '@/Components/Assets/PhotoViewer';

const localDateTime = date => {
    const adjusted = new Date(date.getTime() - date.getTimezoneOffset() * 60000);
    return adjusted.toISOString().slice(0, 16);
};

const formatDate = value => value ? new Date(value).toLocaleString() : '—';

const requestDetailGroups = [
    { title: 'Asset', fields: [['name', 'Name'], ['asset_tag', 'Asset tag'], ['sticker_code', 'Sticker code'], ['t_number', 'T-number'], ['category', 'Category'], ['classification', 'Classification']] },
    { title: 'Location', fields: [['branch', 'Branch'], ['department', 'Department'], ['area', 'Area']] },
    { title: 'Assignment', fields: [['assigned_personnel', 'Assigned to'], ['accountability_type', 'Accountability'], ['type', 'Accountability']] },
    { title: 'Condition and status', fields: [['condition', 'Condition'], ['asset_status', 'Status']] },
    { title: 'Purchase and value', fields: [['purchase_date', 'Purchase date'], ['supplier_name', 'Supplier'], ['warranty_expiration', 'Warranty expiry'], ['deviation', 'Warranty period'], ['unit_value', 'Unit value'], ['qty', 'Quantity'], ['total_value', 'Total value']] },
    { title: 'Specifications', fields: [['model_no', 'Model'], ['serial_no', 'Serial number'], ['color', 'Color'], ['remarks', 'Remarks']] },
    { title: 'Import options', fields: [['fallback_branch', 'Branch']] },
];

const hiddenRequestFields = new Set([
    'id', 'ids', 'user_id', 'user_ids', 'team_leader_id', 'excluded_user_ids', 'changes_accountability', 'changes_set', 'supplier_id', 'units', 'parts', 'set_main_id',
    'file', 'image', 'image_path', 'photo_path', 'accountability_form',
    'user', 'supplier', 'created_at', 'updated_at', '_token', '_method',
    'accountable_users', 'accountableUsers', 'qr_code', 'created_by', 'needs_new_leader', 'acknowledgment_status',
    'pending_assignment_ids', 'disabled_holders', 'branch_id', 'asset_count',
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
        return String(value).toLowerCase() === 'shared' ? 'Shared' : 'Individual';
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

function ApprovalRequestDetails({ changeId, payload = {}, relatedAssets = [], assetTotal = 0, relatedUsers = [], files = [] }) {
    const photos = files.filter(file => file.download_url && String(file.mime || '').startsWith('image/'));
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
    const nameOfUser = id => relatedUsers.find(user => String(user.id) === String(id))?.name || `Employee #${id}`;
    const ownPeople = Array.isArray(payload.units) && payload.units.some(unit => unit?.user_id);
    // Assets of one quantity, or the items that come with the main item of a new set.
    const listed = [
        ...(Array.isArray(payload.units) ? payload.units : []).map(unit => (ownPeople ? { ...unit, assigned_to: unit?.user_id ? nameOfUser(unit.user_id) : 'Unassigned' } : unit)),
        ...(Array.isArray(payload.parts) ? payload.parts : []).map((part, index) => ({ title: `Item ${index + 1} of the set`, ...part })),
    ];
    const units = listed.map((unit, index) => ({
        title: unit?.title || `Asset ${index + 1}`,
        total: unit?.asset_count || 0,
        values: Object.entries(unit || {})
            .filter(([field, value]) => field !== 'title' && !hiddenRequestFields.has(field) && value !== null && value !== '')
            .map(([field, value]) => ({ label: humanizeField(field), value: displayDetailValue(field, value) }))
            .filter(detail => detail.value),
    })).filter(unit => unit.values.length > 0);

    if (!groupedFields.length && !additionalFields.length && !units.length && !relatedAssets.length && !relatedUsers.length && !photos.length) {
        return <p className="text-sm text-gray-500">This request has no additional field details.</p>;
    }

    return (
        <div className="space-y-4 border-t border-gray-200 p-2 sm:p-4">
            {photos.length > 0 && (
                <section>
                    <h3 className="mb-2 text-xs font-bold uppercase tracking-wide text-gray-500">Attached photo{photos.length > 1 ? 's' : ''}</h3>
                    <div className="flex flex-wrap gap-3">
                        {photos.map((file, index) => (
                            <PhotoButton key={`${file.name}-${index}`} src={file.download_url} name={file.name} className="max-h-64 max-w-full rounded-lg border border-gray-200 bg-white object-contain" />
                        ))}
                    </div>
                </section>
            )}
            {relatedAssets.length > 0 && (
                <section>
                    <h3 className="mb-2 text-xs font-bold uppercase tracking-wide text-gray-500">Affected assets</h3>
                    <div className="flex flex-wrap gap-2">
                        {relatedAssets.map(asset => (
                            <span key={asset.id} className="flex items-center gap-3 rounded-lg border border-indigo-100 bg-white px-3 py-2 text-sm">
                                {assetPhotoUrl(asset) && <img loading="lazy" src={photoSize(assetPhotoUrl(asset), 'small')} alt="" onError={event => { event.currentTarget.style.display = 'none'; }} className="h-12 w-12 rounded-md border border-gray-200 object-cover" />}
                                <span><span className="font-mono font-bold text-indigo-700">{asset.asset_tag || `Asset #${asset.id}`}</span>
                                {asset.name && <span className="ml-2 text-gray-700">{asset.name}</span>}</span>
                            </span>
                        ))}
                    </div>
                    <MoreAssets changeId={changeId} shown={relatedAssets.length} total={assetTotal} />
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
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3">
                {groupedFields.map(group => (
                    <section key={group.title} className="rounded-lg border border-gray-200 bg-white p-3 sm:p-4">
                        <h3 className="mb-3 text-xs font-bold uppercase tracking-wide text-gray-500">{group.title}</h3>
                        <dl className="space-y-2">
                            {group.values.map(detail => (
                                <div key={detail.label} className="flex flex-wrap items-start justify-between gap-x-3 text-sm lg:flex-nowrap">
                                    <dt className="text-gray-500">{detail.label}</dt>
                                    <dd className="ml-auto max-w-full break-words text-right lg:min-w-0 font-semibold text-gray-900">{detail.value}</dd>
                                </div>
                            ))}
                        </dl>
                    </section>
                ))}
                {additionalFields.length > 0 && (
                    <section className="rounded-lg border border-gray-200 bg-white p-3 sm:p-4">
                        <h3 className="mb-3 text-xs font-bold uppercase tracking-wide text-gray-500">Other request details</h3>
                        <dl className="space-y-2">
                            {additionalFields.map(detail => (
                                <div key={detail.label} className="flex flex-wrap items-start justify-between gap-x-3 text-sm lg:flex-nowrap">
                                    <dt className="text-gray-500">{detail.label}</dt>
                                    <dd className="ml-auto max-w-full break-all text-right font-semibold text-gray-900">{detail.value}</dd>
                                </div>
                            ))}
                        </dl>
                    </section>
                )}
            </div>
            {units.length > 0 && (
                <section>
                    <h3 className="mb-2 text-xs font-bold uppercase tracking-wide text-gray-500">{payload.parts?.length ? 'Items of the set' : 'Details per asset'}</h3>
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3">
                        {units.map((unit, index) => (
                            <div key={index} className="rounded-lg border border-gray-200 bg-white p-3 sm:p-4">
                                <h4 className="mb-3 font-bold text-gray-800">{unit.title}</h4>
                                <dl className="space-y-2">
                                    {unit.values.map(detail => (
                                        <div key={detail.label} className="flex flex-wrap items-start justify-between gap-x-3 text-sm lg:flex-nowrap">
                                            <dt className="text-gray-500">{detail.label}</dt>
                                            <dd className="ml-auto max-w-full break-words text-right lg:min-w-0 font-semibold text-gray-900">{detail.value}</dd>
                                        </div>
                                    ))}
                                </dl>
                                {unit.total > 10 && <RequestAssets changeId={changeId} entry={index} total={unit.total} className="mt-3" />}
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
function HandoffControl({ type, id, ids = [id], holder, associates, onDone, onHanded }) {
    const [to, setTo] = useState('');
    const [busy, setBusy] = useState(false);
    const options = { preserveScroll: true, onStart: () => setBusy(true), onFinish: () => { setBusy(false); onDone?.(); } };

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
                className="min-w-0 flex-1 basis-full rounded-md border-gray-300 py-1 text-xs shadow-sm sm:basis-0 focus:border-indigo-500 focus:ring-indigo-500"
            >
                <option value="">Hand off to…</option>
                {associates.map(associate => (
                    <option key={associate.id} value={associate.id}>{associate.name}</option>
                ))}
            </select>
            <button
                type="button"
                disabled={!to || busy}
                onClick={() => router.post(route('admin.assets.approvals.handoffs.store'), { type, ...(ids.length > 1 ? { ids } : { id }), to_user_id: to }, {
                    ...options,
                    onSuccess: ({ props }) => {
                        setTo('');
                        const holders = props[`${type}Handoffs`] || {};
                        onHanded?.(ids.filter(item => String(holders[item]?.to?.id) === to)); // what could not go stays ticked
                    },
                })}
                className="rounded-md border border-gray-300 px-3 py-1.5 font-bold text-gray-700 hover:bg-gray-50 disabled:opacity-50"
            >
                {ids.length > 1 ? `Hand off ${ids.length}` : 'Hand off'}
            </button>
        </div>
    );
}

/** From a ticked one, all the ticked ones go together. Those someone already holds stay out: they are taken back first. */
const handoffIds = (id, ticked, holders) => (ticked.includes(id) ? ticked.filter(item => !holders[item]) : [id]);

const statusPill = status => status === 'pending'
    ? 'bg-amber-50 text-amber-700 ring-amber-200'
    : status === 'approved' ? 'bg-emerald-50 text-emerald-700 ring-emerald-200' : 'bg-red-50 text-red-700 ring-red-200';

/** What kind of change a request is, as a short colour-coded label (readable without reading the sentence). */
const requestTypes = {
    'admin.assets.store': ['New', 'bg-emerald-50 text-emerald-700 ring-emerald-200'],
    'admin.assets.update': ['Edit', 'bg-sky-50 text-sky-700 ring-sky-200'],
    'admin.assets.missing-details.fill': ['Details', 'bg-sky-50 text-sky-700 ring-sky-200'],
    'admin.assets.archive': ['Archive', 'bg-orange-50 text-orange-700 ring-orange-200'],
    'admin.assets.bulk-archive': ['Archive', 'bg-orange-50 text-orange-700 ring-orange-200'],
    'admin.assets.archived.restore': ['Restore', 'bg-teal-50 text-teal-700 ring-teal-200'],
    'admin.assets.accountability': ['Transfer', 'bg-indigo-50 text-indigo-700 ring-indigo-200'],
    'admin.assets.bulk-transfer': ['Transfer', 'bg-indigo-50 text-indigo-700 ring-indigo-200'],
    'admin.assets.set': ['Set', 'bg-indigo-50 text-indigo-700 ring-indigo-200'],
    'admin.assets.set.remove': ['Set', 'bg-indigo-50 text-indigo-700 ring-indigo-200'],
    'admin.assets.unassign': ['Unassign', 'bg-indigo-50 text-indigo-700 ring-indigo-200'],
    'admin.assets.confirm-return': ['Returned', 'bg-violet-50 text-violet-700 ring-violet-200'],
    'admin.assets.ticket-update': ['From ticket', 'bg-violet-50 text-violet-700 ring-violet-200'],
    'admin.assets.import': ['Import', 'bg-fuchsia-50 text-fuchsia-700 ring-fuchsia-200'],
    'admin.assets.import-workbook': ['Import', 'bg-fuchsia-50 text-fuchsia-700 ring-fuchsia-200'],
    ...Object.fromEntries(['options.store', 'options.update', 'options.destroy', 'locations.store', 'locations.update', 'locations.destroy', 'branch-prefixes.update']
        .map(action => [`admin.assets.settings.${action}`, ['Settings', 'bg-slate-100 text-slate-700 ring-slate-300']])),
    'admin.assets.import-batches.reverse': ['Undo import', 'bg-rose-50 text-rose-700 ring-rose-200'],
};

/** "Edit asset: AST-1D78 — Litter Box" -> "AST-1D78 — Litter Box": the type already has its own label. */
const requestTarget = summary => {
    const text = String(summary || '');
    const index = text.indexOf(': ');
    return index > -1 ? text.slice(index + 2) : text;
};

const timeAgo = value => {
    if (!value) return '—';
    const minutes = Math.round((Date.now() - new Date(value).getTime()) / 60000);
    if (minutes < 1) return 'just now';
    if (minutes < 60) return `${minutes} min ago`;
    const hours = Math.round(minutes / 60);
    if (hours < 24) return `${hours} h ago`;
    const days = Math.round(hours / 24);
    return days < 8 ? `${days} d ago` : new Date(value).toLocaleDateString();
};

const compact = '!px-3 !py-2 !text-sm !normal-case !tracking-normal';
// Columns on a wide screen; on a smaller one the same parts wrap, so the buttons stay in view.
const rowGrid = 'flex flex-wrap xl:grid xl:grid-cols-[1.25rem_1.25rem_5.5rem_minmax(0,1fr)_7rem_5.5rem_11.5rem] items-center gap-x-3 gap-y-2';

/** The arrow of a row that opens. Also there for the keyboard, and while a click on the row itself ticks it. */
function Chevron({ open, onClick }) {
    return (
        <button type="button" aria-expanded={open} aria-label={open ? 'Hide the details' : 'Show the details'} onClick={event => { event.stopPropagation(); onClick(); }} className="-m-3 rounded-md p-3 text-gray-400 hover:text-gray-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-indigo-500">
            <svg className={`h-4 w-4 transition-transform ${open ? 'rotate-90' : ''}`} viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                <path fillRule="evenodd" d="M7.21 14.77a.75.75 0 01.02-1.06L11.168 10 7.23 6.29a.75.75 0 111.04-1.08l4.5 4.25a.75.75 0 010 1.08l-4.5 4.25a.75.75 0 01-1.06-.02z" clipRule="evenodd" />
            </svg>
        </button>
    );
}

/** Only the first assets of a large request are sent to the page. */
function MoreAssets({ changeId, shown, total }) {
    return total > shown ? <p className="mt-2 text-sm text-gray-600">Showing the first {shown.toLocaleString()}. <RequestAssets changeId={changeId} total={total} /></p> : null;
}

function ChangesTable({ rows, before, after, line }) {
    return (
        <table className="changes-table mt-1 w-full table-fixed text-left text-sm">
            <thead><tr className="text-xs"><th className="w-40 py-1 pr-4 font-semibold">Detail</th><th className="py-1 pr-4 font-semibold">{before}</th><th className="py-1 font-semibold">{after}</th></tr></thead>
            <tbody>
                {rows.map(row => (
                    <tr key={row.label} className={`border-t align-top ${line}`}><td className="py-1.5 pr-4">{row.label}</td><td data-label={before} className="break-words py-1.5 pr-4">{row.now || 'Empty'}</td><td data-label={after} className="break-words py-1.5 font-semibold">{row.then || 'Empty'}</td></tr>
                ))}
            </tbody>
        </table>
    );
}

/** What the request changes, next to the details the asset had when it was sent. */
function BeforeAfter({ changeId, assets, total }) {
    return (
        <section className="max-h-96 space-y-4 overflow-y-auto rounded-lg border border-gray-200 bg-white p-4 text-gray-900">
            <h3 className="text-sm font-semibold">What changes</h3>
            {assets.map(asset => (
                <div key={asset.id}>
                    <p className="text-xs text-gray-600"><span className="font-mono">{asset.asset_tag}</span> {asset.name}</p>
                    {asset.changes.length > 0
                        ? <ChangesTable rows={asset.changes} before="Before" after="After" line="border-gray-200" />
                        : <p className="mt-1 text-sm text-gray-600">No listed details change.</p>}
                </div>
            ))}
            <MoreAssets changeId={changeId} shown={assets.length} total={total} />
        </section>
    );
}

/** The asset was saved after this request was sent: compare before choosing. */
function NewerChangesNotice({ assets, total, busy, canApprove, onApprove }) {
    return (
        <div className="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
            <p className="font-semibold">This asset was changed after the request was sent. Approving replaces the current details below.</p>
            {assets.map(asset => (
                <div key={asset.id} className="mt-3 overflow-x-auto">
                    <p className="text-xs">{asset.asset_tag} · last changed {formatDate(asset.changed_at)}</p>
                    {asset.changes.length > 0 ? (
                        <ChangesTable rows={asset.changes} before="Now" after="If you approve" line="border-amber-200" />
                    ) : <p className="mt-1 text-xs">Open the asset to check its current details first.</p>}
                </div>
            ))}
            {total > assets.length && <p className="mt-2">and {(total - assets.length).toLocaleString()} more changed assets</p>}
            {canApprove && <button type="button" disabled={busy} onClick={onApprove} className="mt-3 rounded-md border border-amber-600 bg-white px-3 py-1.5 text-sm font-semibold text-amber-900 hover:bg-amber-100 disabled:opacity-50">Approve anyway</button>}
        </div>
    );
}

/** Who gets the assets changed while the request waited. */
function PeopleChangedNotice({ changes, busy, onApprove }) {
    return (
        <div className="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
            <p className="font-semibold">The people changed after this request was sent.</p>
            <ul className="mt-2 space-y-1">
                {changes.map((row, index) => <li key={index}>{row.label}: <span className="font-semibold">{row.names}</span></li>)}
            </ul>
            {onApprove && <button type="button" disabled={busy} onClick={onApprove} className="mt-3 rounded-md border border-amber-600 bg-white px-3 py-1.5 text-sm font-semibold text-amber-900 hover:bg-amber-100 disabled:opacity-50">Approve anyway</button>}
        </div>
    );
}

/** The asset or the people changed while it waited, so it cannot be approved together with others. */
const needsCheck = change => (change.newer_assets || []).length > 0 || (change.people?.changes || []).length > 0;

/** Requests from one person that ask for the same thing: one decision, with every request still there to open. */
function SameRequests({ changes, busy, onApprove, children }) {
    const [open, setOpen] = useState(false);
    const [typeLabel, typeStyle] = requestTypes[changes[0].action] || ['Change', 'bg-gray-100 text-gray-700 ring-gray-200'];
    // Missing details list what they fill in per entry; entries that ask the same are named once.
    const files = changes[0].action === 'admin.assets.import-workbook';
    const asks = files ? changes.map(change => requestTarget(change.summary)).join(', ') : [...new Set((changes[0].comparison?.[0]?.changes || changes[0].payload?.units || [])
        .map(row => `${row.label || row.title}: ${row.then || row.new_value || 'Empty'}`))].slice(0, 5).join(', ');
    const assets = changes.reduce((total, change) => total + Math.max(1, change.asset_total || 0), 0);
    return (
        <div>
            <div className="flex flex-wrap items-center gap-x-4 gap-y-2 px-5 py-3">
                <span className={`rounded-md px-2 py-0.5 text-xs font-semibold ring-1 ring-inset ${typeStyle}`}>{typeLabel}</span>
                <div className="min-w-0 flex-1">
                    <p className="text-sm font-semibold text-gray-900">{files ? `${changes.length} files to import` : `${changes.length} same requests for ${assets.toLocaleString()} assets`}</p>
                    <p className="break-words text-sm text-gray-600">From {changes[0].requester?.name || 'Former user'}{asks ? ` · ${asks}` : ''}</p>
                </div>
                <SecondaryButton type="button" className={compact} aria-expanded={open} onClick={() => setOpen(value => !value)}>{open ? 'Hide requests' : 'Show requests'}</SecondaryButton>
                <PrimaryButton type="button" className={compact} disabled={busy} onClick={onApprove}>{busy ? 'Starting…' : `Approve all ${changes.length}`}</PrimaryButton>
            </div>
            {open && <div className="divide-y divide-gray-100 border-t border-gray-100">{children}</div>}
        </div>
    );
}

/** One request = one quiet row. Everything else (details, files, hand-off, reject reason) opens on demand. */
function ChangeRow({ change, queueActive, canApprove, canHandOff, showHandoff, holder, handoffIds, associates, selected, picking, onToggle, onHanded }) {
    const [open, setOpen] = useState(false);
    const [rejecting, setRejecting] = useState(false);
    const [note, setNote] = useState('');
    const [busy, setBusy] = useState(false);
    const pending = change.status === 'pending';
    const newerAssets = change.newer_assets || [];
    const peopleChanges = change.people?.changes || [];
    const checkFirst = needsCheck(change);
    const canTick = queueActive && pending && !change.applying;
    // Once one request is ticked, a click on a row ticks it. The arrow still opens the details.
    const ticks = picking && canTick && !checkFirst;
    const [typeLabel, typeStyle] = requestTypes[change.action] || ['Change', 'bg-gray-100 text-gray-700 ring-gray-200'];
    const send = (decision, body) => router.post(route(`admin.assets.approvals.${decision}`, change.id), body, {
        preserveScroll: true,
        onStart: () => setBusy(true),
        onFinish: () => setBusy(false),
    });
    const stop = event => event.stopPropagation();

    return (
        <div className={selected ? 'bg-indigo-50/50' : ''}>
            <div className={`${rowGrid} cursor-pointer px-5 py-3 hover:bg-gray-50`} onClick={ticks ? event => { if (isRowTap(event)) onToggle(); } : () => setOpen(value => !value)}>
                <span onClick={stop} className="flex">
                    {canTick
                        ? <input type="checkbox" disabled={checkFirst} title={checkFirst ? 'Check this one on its own' : undefined} aria-label={`Select request ${change.id}`} checked={selected} onChange={onToggle} className="h-4 w-4 rounded border-gray-300 text-indigo-600 disabled:cursor-not-allowed disabled:bg-gray-100" />
                        : null}
                </span>
                <Chevron open={open} onClick={() => setOpen(value => !value)} />
                <span className={`w-fit rounded-md px-2 py-0.5 text-xs font-semibold ring-1 ring-inset ${typeStyle}`}>{typeLabel}</span>
                <span className="min-w-0 grow basis-48">
                    <span className="block break-words text-sm font-semibold text-gray-900" title={change.summary}>{typeLabel === 'Settings' ? change.summary : requestTarget(change.summary)}</span>
                    {change.failure_message && <span className="block text-xs font-medium text-red-600">Could not be applied</span>}
                    {change.asset_total > 1 && <span className="block text-xs font-medium text-indigo-700">Bulk request, {change.asset_total.toLocaleString()} assets</span>}
                    {newerAssets.length > 0 && <span className="block text-xs font-medium text-amber-700">Asset changed since this request</span>}
                    {peopleChanges.length > 0 && <span className="block text-xs font-medium text-amber-700">People changed since this request</span>}
                </span>
                <span className="min-w-0 break-words text-sm text-gray-600" title={change.requester?.name}>{change.requester?.name || 'Former user'}</span>
                <span className="text-sm text-gray-500" title={formatDate(change.created_at)}>{timeAgo(change.created_at)}</span>
                <span onClick={stop} className="ml-auto flex items-center justify-end gap-2">
                    {change.applying ? <span role="status" className="text-sm font-semibold text-gray-600">Approving…</span> : pending && canApprove ? (
                        <>
                            <button type="button" disabled={busy} onClick={() => { setOpen(true); setRejecting(true); }} className="rounded-md border border-red-200 bg-white px-3 py-1.5 text-sm font-semibold text-red-700 hover:bg-red-50 disabled:opacity-50">Reject</button>
                            <button type="button" disabled={busy} onClick={() => checkFirst ? setOpen(true) : send('approve', { note: '' })} className="rounded-md bg-emerald-600 px-3.5 py-1.5 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-50">{newerAssets.length > 0 ? 'Compare' : 'Approve'}</button>
                        </>
                    ) : (
                        <span className={`rounded-full px-2.5 py-0.5 text-xs font-semibold capitalize ring-1 ring-inset ${statusPill(change.status)}`}>{change.status}</span>
                    )}
                </span>
            </div>

            {open && (
                <div className="space-y-3 border-t border-gray-100 bg-gray-50/70 px-5 py-4 xl:pl-[3.75rem]">
                    <p className="text-sm text-gray-700">{change.summary}</p>
                    {change.ticket && (
                        <p className="text-sm text-gray-700">
                            {change.action === 'admin.assets.confirm-return' ? 'Return ticket' : 'Ticket'}: {change.ticket.can_open
                                ? <Link href={route('tickets.all', { selected_ticket: change.ticket.id })} className="font-semibold text-indigo-700 underline underline-offset-2">#{change.ticket.code}</Link>
                                : <span className="font-semibold">#{change.ticket.code}</span>}
                            {pending ? `. ${change.action === 'admin.assets.confirm-return' ? 'Approving moves the asset to In Storage. ' : change.ticket.resolves ? 'Approving also resolves the ticket. ' : ''}Rejecting sends your reason to the ticket.` : ''}
                        </p>
                    )}
                    {newerAssets.length > 0 && <NewerChangesNotice assets={newerAssets} total={change.newer_total} busy={busy} canApprove={canApprove} onApprove={() => send('approve', { note: '', approve_anyway: true })} />}
                    {peopleChanges.length > 0 && <PeopleChangedNotice changes={peopleChanges} busy={busy} onApprove={canApprove && newerAssets.length === 0 ? () => send('approve', { note: '', approve_anyway: true }) : null} />}
                    {change.people?.team?.length > 0 && (
                        <section className="rounded-lg border border-gray-200 bg-white p-4 text-sm text-gray-900">
                            <h3 className="font-semibold">Accountable if you approve now ({change.people.team.length})</h3>
                            <p className="mt-1 text-gray-700">{change.people.team.join(', ')}</p>
                        </section>
                    )}
                    {newerAssets.length === 0 && change.comparison?.length > 0 && <BeforeAfter changeId={change.id} assets={change.comparison} total={change.asset_total} />}
                    {!pending && (
                        <p className="text-xs text-gray-500">
                            {change.status === 'approved' ? 'Approved' : 'Rejected'} by {change.reviewer?.name || 'Former user'}{change.approved_for?.name ? ` for ${change.approved_for.name}` : ''} · {formatDate(change.reviewed_at)}
                            {change.review_note ? ` · “${change.review_note}”` : ''}
                        </p>
                    )}
                    {change.failure_message && <p className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">Could not be applied: {change.failure_message}</p>}
                    {change.files?.length > 0 && (
                        <p className="flex flex-wrap items-center gap-2 text-xs text-gray-500">
                            Files:
                            {change.files.map((file, index) => file.download_url
                                ? <a key={`${file.name}-${index}`} href={file.download_url} className="rounded bg-white px-2 py-0.5 font-semibold text-indigo-700 ring-1 ring-gray-200 hover:bg-indigo-50">{file.name}</a>
                                : <span key={`${file.name}-${index}`} className="rounded bg-white px-2 py-0.5 ring-1 ring-gray-200">{file.name}</span>)}
                        </p>
                    )}
                    <div className="overflow-hidden rounded-lg border border-gray-200 bg-white">
                        <ApprovalRequestDetails changeId={change.id} payload={change.payload} relatedAssets={change.related_assets} assetTotal={change.asset_total} relatedUsers={change.related_users} files={change.files} />
                    </div>
                    {pending && canHandOff && showHandoff && (
                        <HandoffControl type="change" id={change.id} ids={handoffIds} holder={holder} associates={associates} onHanded={onHanded} />
                    )}
                    {rejecting && pending && canApprove && (
                        <div className="flex flex-wrap items-center gap-2">
                            <input autoFocus value={note} onChange={event => setNote(event.target.value)} maxLength="1000" placeholder="Why are you rejecting this? (required)" className="min-w-0 flex-1 basis-full rounded-md border-gray-300 text-sm shadow-sm sm:basis-0 focus:border-red-400 focus:ring-red-400" />
                            <button type="button" disabled={busy || !note.trim()} onClick={() => send('reject', { note: note.trim() })} className="rounded-md bg-red-600 px-3 py-1.5 text-sm font-semibold text-white hover:bg-red-700 disabled:opacity-50">Reject request</button>
                            <button type="button" onClick={() => { setRejecting(false); setNote(''); }} className="text-sm text-gray-500 hover:underline">Cancel</button>
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}

const ISSUE_LABELS = { damaged: 'Damaged', needs_repair: 'Needs repair', lost: 'Lost', stolen: 'Stolen', other: 'Other' };

/**
 * An employee's issue report or return request, shown in the same list as asset changes.
 * It is handled (in progress / resolved / rejected / return confirmed) rather than approved.
 */
function StaffRequestRow({ row, conditionOptions, canConfirmDirectly: canConfirmByDefault, canHandOff = false, associates = [], onChanged }) {
    // A request the supervisor handed to an IT Associate/Intern is confirmed by them directly.
    const canConfirmDirectly = row.can_confirm_directly ?? canConfirmByDefault;
    const [open, setOpen] = useState(false);
    const [action, setAction] = useState(null);
    const [photo, setPhoto] = useState(null);
    const [note, setNote] = useState('');
    const [condition, setCondition] = useState('');
    const [errors, setErrors] = useState({});
    const [busy, setBusy] = useState(false);
    const isReturn = row.kind === 'return';
    const active = row.status === 'open' || row.status === 'in_progress';
    const [typeLabel, typeStyle] = isReturn
        ? ['Return', 'bg-violet-50 text-violet-700 ring-violet-200']
        : ['Issue', 'bg-rose-50 text-rose-700 ring-rose-200'];
    const stop = event => event.stopPropagation();

    const options = {
        preserveScroll: true,
        preserveState: true,
        onStart: () => setBusy(true),
        onSuccess: () => { setAction(null); setNote(''); onChanged(); },
        onError: serverErrors => setErrors(serverErrors || {}),
        onFinish: () => setBusy(false),
    };
    const setStatus = (status, resolutionNote = null) => router.patch(route('admin.assets.staff-requests.update', row.id), { status, resolution_note: resolutionNote }, options);
    const begin = next => {
        setOpen(true);
        setAction(next);
        setPhoto(null);
        setNote('');
        setErrors({});
        setCondition(row.asset_condition && conditionOptions.includes(row.asset_condition) ? row.asset_condition : '');
    };
    const submit = () => {
        if (action === 'confirm') {
            router.post(route('admin.assets.confirm-return', row.id), { condition_on_return: condition, resolution_note: note || null, ...(photo && becomesBroken(condition, row.asset_condition) ? { broken_photo: photo } : {}) }, options);
        } else {
            setStatus(action, note || null);
        }
    };

    return (
        <div>
            <div className={`${rowGrid} cursor-pointer px-5 py-3 hover:bg-gray-50`} onClick={() => setOpen(value => !value)}>
                <span />
                <Chevron open={open} onClick={() => setOpen(value => !value)} />
                <span className={`w-fit rounded-md px-2 py-0.5 text-xs font-semibold ring-1 ring-inset ${typeStyle}`}>{typeLabel}</span>
                <span className="min-w-0 grow basis-48">
                    <span className="block break-words text-sm font-semibold text-gray-900">
                        {row.asset_tag || `Asset #${row.asset_id}`}{row.asset_name ? ` — ${row.asset_name}` : ''}
                    </span>
                </span>
                <span className="min-w-0 break-words text-sm text-gray-600" title={row.employee}>{row.employee || 'Unknown'}</span>
                <span className="text-sm text-gray-500" title={formatDate(row.created_at)}>{timeAgo(row.created_at)}</span>
                <span onClick={stop} className="ml-auto flex items-center justify-end gap-2">
                    {active ? (
                        <>
                            {row.status === 'in_progress' && <span className="rounded-full bg-sky-50 px-2 py-0.5 text-xs font-semibold text-sky-700 ring-1 ring-inset ring-sky-200">In progress</span>}
                            <button type="button" onClick={() => setOpen(value => !value)} className="rounded-md border border-gray-300 bg-white px-3 py-1.5 text-sm font-semibold text-gray-700 hover:bg-gray-50">Handle</button>
                        </>
                    ) : (
                        <span className={`rounded-full px-2.5 py-0.5 text-xs font-semibold capitalize ring-1 ring-inset ${row.status === 'resolved' ? 'bg-emerald-50 text-emerald-700 ring-emerald-200' : 'bg-gray-100 text-gray-600 ring-gray-200'}`}>{row.status}</span>
                    )}
                </span>
            </div>

            {open && (
                <div className="space-y-3 border-t border-gray-100 bg-gray-50/70 px-5 py-4 xl:pl-[3.75rem]">
                    <div className="flex flex-wrap items-start gap-4">
                        {row.photo_url && (
                            <PhotoButton src={row.photo_url} name={row.asset_name || 'this asset'} tag={row.asset_tag} className="h-24 w-24 rounded-lg border border-gray-200 object-cover" />
                        )}
                        <div className="min-w-[14rem] flex-1 space-y-1 text-sm text-gray-700">
                            <p className="font-semibold text-gray-900">
                                {isReturn ? 'Wants to return this asset' : `Issue reported: ${ISSUE_LABELS[row.issue_type] || row.issue_type || 'Other'}`}
                            </p>
                            {row.description && <p className="whitespace-pre-line">{row.description}</p>}
                            <p className="text-xs text-gray-500">
                                {row.accountability_type ? `${row.accountability_type} accountability` : ''}
                                {row.asset_condition ? ` · condition: ${row.asset_condition}` : ''}
                                {row.asset_branch ? ` · ${row.asset_branch}` : ''}
                                {!row.asset_exists ? ' · asset no longer exists' : ''}
                                {row.ticket_code ? ` · Ticket ${row.ticket_code}` : ''}
                            </p>
                            {(row.handled_by || row.resolution_note) && (
                                <p className="text-xs text-gray-500">
                                    {row.handled_by ? `Handled by ${row.handled_by}` : ''}{row.resolved_at ? ` · ${formatDate(row.resolved_at)}` : ''}{row.resolution_note ? ` — ${row.resolution_note}` : ''}
                                </p>
                            )}
                        </div>
                    </div>

                    {active && canHandOff && (
                        <div onClick={stop}>
                            <HandoffControl type="staff" id={row.id} holder={row.handoff} associates={associates} onDone={onChanged} />
                        </div>
                    )}

                    {active && !action && (
                        <div className="flex flex-wrap gap-2">
                            {row.status === 'open' && !row.ticket_code && (
                                <button type="button" disabled={busy} onClick={() => setStatus('in_progress')} className="rounded-md border border-sky-200 bg-white px-3 py-1.5 text-sm font-semibold text-sky-700 hover:bg-sky-50 disabled:opacity-50">Mark in progress</button>
                            )}
                            {isReturn
                                ? <button type="button" disabled={busy || !row.asset_exists} onClick={() => begin('confirm')} className="rounded-md bg-emerald-600 px-3 py-1.5 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-50">Confirm return</button>
                                : <button type="button" disabled={busy} onClick={() => begin('resolved')} className="rounded-md bg-emerald-600 px-3 py-1.5 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-50">Resolve</button>}
                            <button type="button" disabled={busy} onClick={() => begin('rejected')} className="rounded-md border border-red-200 bg-white px-3 py-1.5 text-sm font-semibold text-red-700 hover:bg-red-50 disabled:opacity-50">Reject</button>
                        </div>
                    )}

                    {active && action && (
                        <div className="space-y-3 rounded-lg border border-gray-200 bg-white p-3">
                            {action === 'confirm' && (
                                <div>
                                    <label className="block text-xs font-bold text-gray-700">Condition on return</label>
                                    <select value={condition} onChange={event => setCondition(event.target.value)} className="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm sm:w-64">
                                        <option value="">Select condition…</option>
                                        {conditionOptions.map(option => <option key={option} value={option}>{option}</option>)}
                                    </select>
                                    {becomesBroken(condition, row.asset_condition) && <BrokenPhotoField tag={row.asset_tag} file={photo} onChange={setPhoto} error={errors.broken_photo} reported={Boolean(row.photo_url)} />}
                                    {errors.condition_on_return && <p className="mt-1 text-xs text-red-600">{errors.condition_on_return}</p>}
                                    <p className="mt-1 text-xs text-gray-500">
                                        The asset is released from {row.employee || 'the employee'} and moved to In Storage.
                                        {!canConfirmDirectly && ' Your confirmation goes to the IT Supervisor for approval first.'}
                                    </p>
                                </div>
                            )}
                            <div>
                                <label className="block text-xs font-bold text-gray-700">{action === 'rejected' ? 'Reason (shown to the employee)' : 'Note (optional)'}</label>
                                <textarea rows={2} maxLength={1000} value={note} onChange={event => setNote(event.target.value)} className="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm" />
                                {errors.resolution_note && <p className="mt-1 text-xs text-red-600">{errors.resolution_note}</p>}
                                {(errors.request || errors.status) && <p className="mt-1 text-xs text-red-600">{errors.request || errors.status}</p>}
                            </div>
                            <div className="flex justify-end gap-2">
                                <button type="button" onClick={() => setAction(null)} className="text-sm text-gray-500 hover:underline">Cancel</button>
                                <button type="button" disabled={busy} onClick={submit} className={`rounded-md px-3 py-1.5 text-sm font-semibold text-white disabled:opacity-50 ${action === 'rejected' ? 'bg-red-600 hover:bg-red-700' : 'bg-emerald-600 hover:bg-emerald-700'}`}>
                                    {action === 'confirm' ? (canConfirmDirectly ? 'Confirm return' : 'Submit for approval') : action === 'rejected' ? 'Reject request' : 'Mark resolved'}
                                </button>
                            </div>
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}

export default function AssetApprovals({
    requests,
    pendingChangeIds = [],
    pendingTotal = 0,
    filters = {},
    actionOptions = {},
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
    startedTasks = [],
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
    // The server sends only the opened list, so the address decides which one is shown.
    const tab = initialTab;
    const requestView = initialRequestView;
    const [filterForm, setFilterForm] = useState(filters);
    const setFilter = event => setFilterForm(current => ({ ...current, [event.target.name]: event.target.value }));
    const hasFilters = Object.values(filters).some(Boolean);
    const openList = (nextTab, view, nextFilters = filters) => {
        setSelectedIds([]); // never approve requests that are no longer on screen
        setFilterForm(nextFilters);
        const params = Object.fromEntries(Object.entries({ tab: nextTab, view, ...nextFilters }).filter(([, value]) => value));
        router.get(route('admin.assets.approvals.index'), params, { preserveState: true, preserveScroll: true });
    };
    const requestPage = requestView === 'mine' ? myRequests : requestView === 'history' ? history : requests;
    const visibleRequestRows = requestView === 'mine' ? myRequestRows : requestView === 'history' ? historyRows : requestRows;
    const [notes, setNotes] = useState({});
    // Employee issue reports and return requests ride in the same list (open ones under Pending, closed ones under History).
    const [staffRows, setStaffRows] = useState([]);
    const [staffKey, setStaffKey] = useState(0);
    useEffect(() => {
        if (!canHandleStaffRequests || !['queue', 'history'].includes(requestView)) {
            setStaffRows([]);
            return undefined;
        }
        let cancelled = false;
        window.axios
            .get(route('admin.assets.staff-requests.index'), { params: { scope: requestView === 'history' ? 'closed' : 'active' } })
            .then(({ data }) => { if (!cancelled) setStaffRows(data.requests || []); })
            .catch(() => {}); // what is shown stays until the next try
        return () => { cancelled = true; };
    }, [requestView, staffKey, canHandleStaffRequests]);
    const shownStaffRows = staffRows.filter(row => {
        if (filters.action || filters.status) return false; // those filters are for asset changes
        const sent = row.created_at ? localDateTime(new Date(row.created_at)).slice(0, 10) : '';
        return (!filters.from || sent >= filters.from) && (!filters.to || sent <= filters.to)
            && [row.asset_tag, row.asset_name, row.employee, row.description, row.resolution_note].join(' ').toLowerCase().includes((filters.search || '').trim().toLowerCase());
    });
    const staffChanged = () => {
        setStaffKey(key => key + 1);
        router.reload({ only: ['requests', 'pendingChangeIds', 'pendingTotal', 'openStaffRequestCount', 'pendingAssetApprovals'], preserveScroll: true });
    };
    const [selectedIds, setSelectedIds] = useState([]);
    // Requests that others send or decide. A changed asset also changes what a request on it is compared with.
    useLive(['approvals', 'assets'], async (marks, moved) => {
        const done = await reloadProps(['requests', 'myRequests', 'history', 'pendingChangeIds', 'pendingTotal', 'openStaffRequestCount', 'pendingSubmissions',
            'rejectedSubmissions', 'pendingCount', 'delegations', 'changeHandoffs', 'photoHandoffs', 'startedTasks']);
        if (done && moved.includes('approvals')) setStaffKey(key => key + 1);
        return done;
    });
    useEffect(() => setSelectedIds(ids => (ids.every(id => pendingChangeIds.includes(id)) ? ids : ids.filter(id => pendingChangeIds.includes(id)))), [pendingChangeIds]);
    // Import approvals running in the background: show them in the progress box, once each.
    useEffect(() => {
        startedTasks.forEach(id => { if (claimFlashEvent(`task:${id}`)) trackTask(id); });
    }, [startedTasks.join()]);
    // Follow running approvals until they finish, also after a refresh, a lost connection or when someone else started them.
    const anyApplying = visibleRequestRows.some(change => change.applying);
    const [checks, setChecks] = useState(0);
    useEffect(() => {
        if (!anyApplying) return undefined;
        const timer = setTimeout(() => router.reload({
            only: ['requests', 'myRequests', 'pendingChangeIds', 'pendingTotal', 'startedTasks', 'pendingAssetApprovals'],
            onFinish: () => setChecks(count => count + 1),
        }), 4000);
        return () => clearTimeout(timer);
    }, [anyApplying, checks]);
    const queueActive = requestView === 'queue' && canApprove;
    const pagePendingIds = requestRows.filter(change => change.status === 'pending' && !change.applying && !needsCheck(change)).map(change => change.id);
    const [approving, setApproving] = useState(false);
    const [confirmDialog, askConfirm] = useConfirm();
    const groups = queueActive ? [...requestRows
        .filter(change => change.same_key && pagePendingIds.includes(change.id))
        .reduce((all, change) => all.set(change.same_key, [...(all.get(change.same_key) || []), change]), new Map())
        .values()].filter(changes => changes.length > 1) : [];
    const groupedIds = new Set(groups.flat().map(change => change.id));
    const singleRows = visibleRequestRows.filter(change => !groupedIds.has(change.id));
    // The server approves at most 500 in one go.
    const applyingIds = requestRows.filter(change => change.applying).map(change => change.id);
    const selectableIds = pendingChangeIds.filter(id => !applyingIds.includes(id)).slice(0, 500);
    const allOnPageSelected = pagePendingIds.length > 0 && pagePendingIds.every(id => selectedIds.includes(id));
    const toggleOne = id => setSelectedIds(current => current.includes(id) ? current.filter(item => item !== id) : [...current, id]);
    const togglePage = () => setSelectedIds(current => allOnPageSelected
        ? current.filter(id => !pagePendingIds.includes(id))
        : [...new Set([...current, ...pagePendingIds])]);
    const approveMany = ids => {
        if (ids.length === 0) return;
        const label = ids.length === 1 ? '1 request' : `${ids.length} requests`;
        askConfirm({
            title: `Approve ${label}?`,
            message: 'The asset changes will be applied.',
            confirmText: 'Approve',
            onConfirm: () => router.post(route('admin.assets.approvals.bulk-approve'), { ids }, {
                preserveScroll: true,
                onStart: () => setApproving(true),
                onSuccess: () => setSelectedIds([]),
                onFinish: () => setApproving(false),
            }),
        });
    };
    const isActive = delegation => !delegation.revoked_at && new Date(delegation.starts_at) <= new Date() && new Date(delegation.ends_at) > new Date();
    const activeDelegations = delegationRows.filter(isActive).length;
    const renderRow = change => (
        <ChangeRow
            key={change.id}
            change={change}
            queueActive={queueActive}
            canApprove={canApprove}
            canHandOff={canHandOff}
            showHandoff={requestView === 'queue'}
            holder={changeHandoffs[change.id]}
            handoffIds={handoffIds(change.id, selectedIds, changeHandoffs)}
            associates={associates}
            selected={selectedIds.includes(change.id)}
            picking={selectedIds.length > 0}
            onToggle={() => toggleOne(change.id)}
            onHanded={handed => setSelectedIds(current => current.filter(id => !handed.includes(id)))}
        />
    );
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
            {/* Room at the end, so the progress box never covers the last Approve or Reject button. */}
            <div className="live-list mx-auto max-w-7xl space-y-6 px-4 pb-64 pt-6 sm:px-6 lg:px-8">
                <div className="flex gap-2 border-b border-gray-200" role="tablist" aria-label="Asset approval sections">
                    <button
                        type="button"
                        role="tab"
                        aria-selected={tab === 'changes'}
                        onClick={() => openList('changes', 'queue', {})}
                        className={`border-b-2 px-4 py-3 text-sm font-bold ${tab === 'changes' ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-gray-500'}`}
                    >
                        Asset Changes
                    </button>
                    <button
                        type="button"
                        role="tab"
                        aria-selected={tab === 'photos'}
                        onClick={() => openList('photos', '', {})}
                        className={`border-b-2 px-4 py-3 text-sm font-bold ${tab === 'photos' ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-gray-500'}`}
                    >
                        Photo Submissions ({pendingCount})
                    </button>
                </div>

                {tab === 'changes' && canManageDelegations && (
                    <details className="rounded-xl border border-gray-200 bg-white p-5 shadow-sm">
                        <summary className="cursor-pointer font-semibold text-gray-900">
                            Temporary approval delegates{activeDelegations > 0 ? ` (${activeDelegations} active)` : ''}
                        </summary>
                        <p className="mb-4 mt-1 text-sm text-gray-500">Choose an IT Associate or IT Intern and the period when they may approve asset changes on your behalf.</p>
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
                                const active = isActive(delegation);
                                const ended = new Date(delegation.ends_at) <= new Date();
                                return (
                                    <div key={delegation.id} className="flex flex-col gap-3 py-3 sm:flex-row sm:items-center sm:justify-between">
                                        <div>
                                            <p className="font-bold text-gray-900">{delegation.associate?.name || 'Associate unavailable'}</p>
                                            <p className="text-xs text-gray-500">{formatDate(delegation.starts_at)} — {formatDate(delegation.ends_at)}</p>
                                        </div>
                                        <div className="flex items-center gap-3">
                                            <span className={`rounded-full px-2.5 py-1 text-xs font-bold ${delegation.revoked_at || ended ? 'bg-gray-100 text-gray-600' : active ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800'}`}>
                                                {delegation.revoked_at ? 'Revoked' : active ? 'Active' : ended ? 'Ended' : 'Scheduled'}
                                            </span>
                                            {!delegation.revoked_at && !ended && (
                                                <SecondaryButton type="button" onClick={() => revokeDelegation(delegation)} className="!px-3 !py-1.5 text-xs">
                                                    Revoke
                                                </SecondaryButton>
                                            )}
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    </details>
                )}

                {tab === 'changes' && (
                <section className="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
                    <div className="flex flex-wrap items-center justify-between gap-3 border-b border-gray-200 px-5 pt-4">
                        <div className="flex gap-6" aria-label="Asset change request lists">
                            {[['queue', `Pending${pendingTotal + openStaffRequestCount ? ` (${pendingTotal + openStaffRequestCount})` : ''}`], ['mine', 'My requests'], ['history', 'History']].map(([key, label]) => (
                                <button
                                    key={key}
                                    type="button"
                                    aria-current={requestView === key ? 'true' : undefined}
                                    onClick={() => openList('changes', key, { ...filters, status: '' })}
                                    className={`-mb-px border-b-2 pb-3 text-sm font-semibold ${requestView === key ? 'border-gray-900 text-gray-900' : 'border-transparent text-gray-500 hover:text-gray-800'}`}
                                >
                                    {label}
                                </button>
                            ))}
                        </div>
                        {requestView === 'queue' && !canApprove && (
                            <p className="pb-3 text-xs text-amber-700">View only: the IT Supervisor, EVP or a delegate approves these.</p>
                        )}
                    </div>

                    <form onSubmit={event => { event.preventDefault(); openList('changes', requestView, filterForm); }} className="grid grid-cols-2 items-end gap-3 border-b border-gray-200 px-5 py-3 sm:flex sm:flex-wrap text-xs font-semibold text-gray-700">
                        <label className="max-sm:col-span-2 flex-1 sm:min-w-[14rem]">Search
                            <input type="search" name="search" maxLength="120" value={filterForm.search || ''} onChange={setFilter} placeholder="Person, asset tag, asset name or note" className="mt-1 block w-full rounded-md border-gray-300 text-sm font-normal shadow-sm" />
                        </label>
                        <label className={`min-w-0 max-w-full ${requestView === 'queue' ? 'max-sm:col-span-2' : ''}`}>Request type
                            <select name="action" value={filterForm.action || ''} onChange={setFilter} className="mt-1 block max-w-full max-sm:w-full rounded-md border-gray-300 text-sm font-normal shadow-sm">
                                <option value="">All types</option>
                                {Object.entries(actionOptions).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
                            </select>
                        </label>
                        {requestView !== 'queue' && (
                            <label className="min-w-0">Status
                                <select name="status" value={filterForm.status || ''} onChange={setFilter} className="mt-1 block max-sm:w-full rounded-md border-gray-300 text-sm font-normal shadow-sm">
                                    <option value="">All statuses</option>
                                    {requestView === 'mine' && <option value="pending">Pending</option>}
                                    <option value="approved">Approved</option>
                                    <option value="rejected">Rejected</option>
                                </select>
                            </label>
                        )}
                        <DateRangeField label="Date sent" from={filterForm.from} to={filterForm.to} onChange={(from, to) => setFilterForm(current => ({ ...current, from, to }))} className="min-w-0 max-sm:col-span-2 sm:w-56" buttonClassName="text-sm font-normal" />
                        <PrimaryButton type="submit" className={`${compact} justify-center max-sm:col-span-2 max-sm:min-h-[44px]`}>Search requests</PrimaryButton>
                        {hasFilters && <SecondaryButton type="button" className={`${compact} justify-center max-sm:col-span-2 max-sm:min-h-[44px]`} onClick={() => openList('changes', requestView, {})}>Clear filters</SecondaryButton>}
                    </form>

                    {queueActive && requestRows.length > 0 && (
                        <div className="flex flex-wrap items-center gap-3 border-b border-indigo-100 bg-indigo-50 px-5 py-3 text-sm">
                            <label className="flex items-center gap-2 font-semibold text-indigo-900">
                                <input type="checkbox" checked={allOnPageSelected} disabled={pagePendingIds.length === 0} onChange={togglePage} className="h-4 w-4 rounded border-gray-300 text-indigo-600" />
                                Select this page
                            </label>
                            {selectableIds.length > pagePendingIds.length && (
                                <button type="button" onClick={() => setSelectedIds(selectableIds)} className="font-medium text-indigo-700 hover:underline">Select {selectableIds.length === 500 ? 'the oldest' : 'all'} {selectableIds.length}</button>
                            )}
                            <span role="status" className="text-indigo-900">{selectedIds.length > 0 ? `${selectedIds.length} selected` : 'Tick requests to approve several at once.'}</span>
                            {selectedIds.length > 0 && <button type="button" onClick={() => setSelectedIds([])} className="text-gray-700 hover:underline">Clear selection</button>}
                            <PrimaryButton type="button" disabled={selectedIds.length === 0 || approving} onClick={() => approveMany(selectedIds)} className={`ml-auto ${compact}`}>{approving ? 'Starting…' : `Approve selected (${selectedIds.length})`}</PrimaryButton>
                        </div>
                    )}
                    {groups.length > 0 && (
                        <section aria-label="Same requests" className="border-b border-gray-200">
                            <h3 className="px-5 pt-4 text-sm font-semibold text-gray-900">Same requests, approve together</h3>
                            <div className="divide-y divide-gray-100">
                                {groups.map(changes => (
                                    <SameRequests key={changes[0].same_key} changes={changes} busy={approving} onApprove={() => approveMany(changes.map(change => change.id))}>
                                        {changes.map(renderRow)}
                                    </SameRequests>
                                ))}
                            </div>
                        </section>
                    )}
                    {groups.length > 0 && singleRows.length + shownStaffRows.length > 0 && <h3 className="px-5 pb-2 pt-4 text-sm font-semibold text-gray-900">Different requests, check one by one</h3>}
                    <div>
                    {(singleRows.length > 0 || shownStaffRows.length > 0) && (
                        <div className={`${rowGrid} !hidden xl:!grid border-b border-gray-200 bg-gray-50 px-5 py-2 text-xs font-semibold uppercase tracking-wide text-gray-500`}>
                            <span />
                            <span />
                            <span>Type</span>
                            <span>Request</span>
                            <span>From</span>
                            <span>When</span>
                            <span className="text-right">{requestView === 'queue' ? '' : 'Status'}</span>
                        </div>
                    )}

                    <div className="divide-y divide-gray-100">
                        {visibleRequestRows.length === 0 && shownStaffRows.length === 0 ? (
                            <p className="p-10 text-center text-sm text-gray-500">
                                {hasFilters ? 'No requests match these filters.' : requestView === 'mine'
                                    ? 'You have not submitted any asset changes.'
                                    : requestView === 'history'
                                        ? 'Nothing approved or rejected yet.'
                                        : 'All caught up. Nothing is waiting for approval.'}
                            </p>
                        ) : <>
                        {shownStaffRows.map(row => (
                            <StaffRequestRow key={`staff-${row.id}`} row={row} conditionOptions={conditionOptions} canConfirmDirectly={canConfirmReturnsDirectly} canHandOff={canHandOff} associates={associates} onChanged={staffChanged} />
                        ))}
                        {singleRows.map(renderRow)}
                        </>}
                    </div>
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
                            ? (submission, ticked, untick) => <HandoffControl type="photo" id={submission.id} ids={handoffIds(submission.id, ticked, photoHandoffs)} holder={photoHandoffs[submission.id]} associates={associates} onHanded={untick} />
                            : null}
                    />
                )}
            </div>
            {confirmDialog}
        </SidebarLayout>
    );
}
