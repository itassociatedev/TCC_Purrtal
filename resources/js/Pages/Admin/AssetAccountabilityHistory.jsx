import React, { useEffect, useState } from 'react';
import { Link, router } from '@inertiajs/react';

const REASON_LABELS = {
    transferred: 'Transferred',
    returned: 'Returned',
    unassigned: 'Unassigned',
    archived: 'Archived',
    offboarded: 'Offboarded',
    import_reversed: 'Import reversed',
    removed_from_group: 'Removed from group',
    type_changed: 'Changed between individual and shared',
};

const SOURCE_LABELS = {
    create: 'New asset',
    edit: 'Asset edit',
    bulk_transfer: 'Bulk transfer',
    editor: 'Accountability editor',
    import: 'Import',
    import_reversal: 'Import undone',
    restore: 'Restored',
    backfill: 'Existing record',
    unassign: 'Unassign',
    archive: 'Archive',
    return: 'Return request',
    staff_change: 'Staff change',
};

const formatDate = (value) => {
    if (!value) return null;
    const date = new Date(value);
    return Number.isNaN(date.getTime())
        ? null
        : date.toLocaleDateString('en-US', { year: 'numeric', month: 'short', day: 'numeric' });
};

const TICKET_STATUS = { not_started: 'Not started', in_progress: 'In progress', resolved: 'Resolved', closed: 'Closed', revision_requested: 'Pending revision', rejected: 'Denied' };

/** "Accountability history" section of the admin asset view modal. Loads when the asset changes. */
export default function AssetAccountabilityHistory({ assetId, version, canMarkPaper = false }) {
    const [state, setState] = useState({ loading: true, error: null, rows: [], tickets: [] });
    const [reloadKey, setReloadKey] = useState(0);
    const [markingId, setMarkingId] = useState(null);

    // Records that this holder signed the paper accountability form today.
    const markPaper = (row) => {
        setMarkingId(row.id);
        router.post(route('admin.assets.assignments.acknowledge-paper', row.id), {}, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => setReloadKey((key) => key + 1),
            onFinish: () => setMarkingId(null),
        });
    };

    useEffect(() => {
        if (!assetId) return undefined;
        let cancelled = false;
        // Same asset again (after a save): keep its rows until the new ones are in.
        setState(old => ({ assetId, loading: true, error: null, rows: old.assetId === assetId ? old.rows : [], tickets: old.assetId === assetId ? old.tickets : [] }));
        window.axios
            .get(route('admin.assets.accountability-history', assetId))
            .then(({ data }) => { if (!cancelled) setState({ assetId, loading: false, error: null, rows: data.history || [], tickets: data.tickets || [] }); })
            .catch(() => { if (!cancelled) setState({ assetId, loading: false, error: 'The accountability history could not be loaded.', rows: [], tickets: [] }); });

        return () => { cancelled = true; };
    }, [assetId, version, reloadKey]);

    return (
        <section className="mt-8" aria-labelledby="asset-accountability-history-heading">
            <h3 id="asset-accountability-history-heading" className="mb-3 text-sm font-bold text-gray-900">
                Accountability history
            </h3>

            {state.loading && state.rows.length === 0 && <p role="status" className="asset-history-row placeholder-late flex min-h-[3.5rem] items-center rounded-md border border-gray-200 bg-gray-50 px-3 py-2 text-xs text-gray-500">Loading history…</p>}
            {state.error && <p role="alert" className="text-xs font-bold text-red-600">{state.error}</p>}
            {!state.loading && !state.error && state.rows.length === 0 && (
                <p className="text-xs text-gray-500">No one has been recorded as accountable for this asset yet.</p>
            )}

            {state.rows.length > 0 && (
                <ol className="space-y-3">
                    {state.rows.map((row) => {
                        const current = !row.released_at;
                        return (
                            <li key={row.id} className={`asset-history-row rounded-md border px-3 py-2 text-xs ${current ? 'asset-history-row-current border-indigo-200 bg-indigo-50' : 'border-gray-200 bg-gray-50'}`}>
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <span className="font-black text-gray-900">
                                        {row.user_name}
                                        <span className="ml-2 font-bold capitalize text-gray-500">
                                            {row.accountability_type}{row.is_team_leader ? ', team leader' : ''}
                                        </span>
                                    </span>
                                    <span className={`rounded-full px-2 py-0.5 text-[10px] font-black uppercase tracking-wider ${current ? 'bg-indigo-600 text-white' : 'bg-gray-200 text-gray-700'}`}>
                                        {current ? 'Current' : (REASON_LABELS[row.release_reason] || 'Released')}
                                    </span>
                                </div>
                                <dl className="mt-1 grid grid-cols-1 gap-x-4 gap-y-0.5 text-gray-600 sm:grid-cols-2">
                                    <div>
                                        <dt className="inline font-bold">Assigned: </dt>
                                        <dd className="inline">
                                            {formatDate(row.assigned_at) || '-'}
                                            {row.assigned_by ? ` by ${row.assigned_by}` : ''}
                                            {row.requested_by && row.requested_by !== row.assigned_by ? ` (requested by ${row.requested_by})` : ''}
                                            {SOURCE_LABELS[row.source] ? ` · ${SOURCE_LABELS[row.source]}` : ''}
                                        </dd>
                                    </div>
                                    {!current && (
                                        <div>
                                            <dt className="inline font-bold">Released: </dt>
                                            <dd className="inline">
                                                {formatDate(row.released_at) || '-'}
                                                {row.released_by ? ` by ${row.released_by}` : ''}
                                                {row.condition_on_return ? ` · condition: ${row.condition_on_return}` : ''}
                                            </dd>
                                        </div>
                                    )}
                                    {row.signed_form && (
                                        <div className="sm:col-span-2">
                                            <dt className="inline font-bold">Signed: </dt>
                                            <dd className="inline">
                                                {formatDate(row.signed_form.signed_at) || 'yes'} · {row.signed_form.number}
                                                {row.signed_form.scans.map((scan, index) => (
                                                    <a key={scan.url} href={scan.url} target="_blank" rel="noopener noreferrer" className="ml-2 font-bold text-indigo-700 hover:underline">{index ? `Page ${index + 1}` : 'Open scan'}</a>
                                                ))}
                                            </dd>
                                        </div>
                                    )}
                                    {current && row.form_url && (
                                        <div className="sm:col-span-2">
                                            <a href={row.form_url} target="_blank" rel="noopener noreferrer" className="tap-link mt-1 inline-block text-[11px] font-black uppercase tracking-wider text-indigo-700 hover:text-indigo-900">Print accountability form</a>
                                        </div>
                                    )}
                                    {canMarkPaper && current && !row.acknowledged_at && (
                                        <div className="sm:col-span-2">
                                            <button
                                                type="button"
                                                onClick={() => markPaper(row)}
                                                disabled={markingId === row.id}
                                                className="mt-1 text-[11px] font-black uppercase tracking-wider text-emerald-700 hover:text-emerald-900 disabled:opacity-50"
                                            >
                                                {markingId === row.id ? 'Saving…' : 'Mark acknowledged on paper'}
                                            </button>
                                        </div>
                                    )}
                                </dl>
                            </li>
                        );
                    })}
                </ol>
            )}

            {state.tickets.length > 0 && (
                <>
                    <h3 className="mb-3 mt-5 text-sm font-bold text-gray-900">Tickets about this asset</h3>
                    <ul className="space-y-2">
                        {state.tickets.map((ticket) => (
                            <li key={ticket.id} className="flex flex-wrap items-center justify-between gap-2 rounded-md border border-gray-200 bg-gray-50 px-3 py-2 text-xs text-gray-700">
                                <span className="min-w-0 break-words">
                                    {ticket.can_open
                                        ? <Link href={route('tickets.all', { selected_ticket: ticket.id })} className="font-bold text-indigo-700 hover:underline">{ticket.code}</Link>
                                        : <span className="font-bold">{ticket.code}</span>}
                                    {' · '}{ticket.subject} · {formatDate(ticket.created_at)}
                                </span>
                                <span className="font-bold">{TICKET_STATUS[ticket.status] || ticket.status}</span>
                            </li>
                        ))}
                    </ul>
                </>
            )}
        </section>
    );
}
