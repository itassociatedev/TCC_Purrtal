import React, { useEffect, useState } from 'react';
import { router } from '@inertiajs/react';

const REASON_LABELS = {
    transferred: 'Transferred',
    returned: 'Returned',
    unassigned: 'Unassigned',
    archived: 'Archived',
    offboarded: 'Offboarded',
    import_reversed: 'Import reversed',
    removed_from_group: 'Removed from group',
};

const SOURCE_LABELS = {
    create: 'New asset',
    edit: 'Asset edit',
    bulk_transfer: 'Bulk transfer',
    editor: 'Accountability editor',
    import: 'Import',
    restore: 'Restored',
    backfill: 'Existing record',
    unassign: 'Unassign',
    archive: 'Archive',
    return: 'Return request',
};

const formatDate = (value) => {
    if (!value) return null;
    const date = new Date(value);
    return Number.isNaN(date.getTime())
        ? null
        : date.toLocaleDateString('en-US', { year: 'numeric', month: 'short', day: 'numeric' });
};

/** "Accountability history" section of the admin asset view modal. Loads when the asset changes. */
export default function AssetAccountabilityHistory({ assetId, canMarkPaper = false }) {
    const [state, setState] = useState({ loading: true, error: null, rows: [] });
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
        setState({ loading: true, error: null, rows: [] });
        window.axios
            .get(route('admin.assets.accountability-history', assetId))
            .then(({ data }) => { if (!cancelled) setState({ loading: false, error: null, rows: data.history || [] }); })
            .catch(() => { if (!cancelled) setState({ loading: false, error: 'The accountability history could not be loaded.', rows: [] }); });

        return () => { cancelled = true; };
    }, [assetId, reloadKey]);

    return (
        <section className="asset-history-panel mt-6 rounded-lg border border-gray-100 bg-white p-5" aria-labelledby="asset-accountability-history-heading">
            <h4 id="asset-accountability-history-heading" className="mb-3 text-[11px] font-black uppercase tracking-wider text-gray-400">
                Accountability history
            </h4>

            {state.loading && <p className="text-xs text-gray-500">Loading history…</p>}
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
                                    {row.acknowledged_at && (
                                    <div>
<dt className="inline font-bold">Acknowledged: </dt>
                                        <dd className="inline">
                                            {row.acknowledged_at
                                                ? `${formatDate(row.acknowledged_at)}${row.acknowledgment_method ? ` (${row.acknowledgment_method === 'in_app' ? 'in app' : row.acknowledgment_method})` : ''}`
                                                : 'Not yet'}
                                        </dd>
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
        </section>
    );
}
