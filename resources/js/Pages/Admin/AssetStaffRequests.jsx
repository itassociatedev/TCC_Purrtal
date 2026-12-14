import React, { useEffect, useState } from 'react';
import { router } from '@inertiajs/react';

const ISSUE_LABELS = {
    damaged: 'Damaged',
    needs_repair: 'Needs repair',
    lost: 'Lost',
    stolen: 'Stolen',
    other: 'Other',
};

const STATUS_BADGES = {
    open: ['Open', 'bg-amber-50 text-amber-700 border-amber-200'],
    in_progress: ['In progress', 'bg-sky-50 text-sky-700 border-sky-200'],
    resolved: ['Resolved', 'bg-emerald-50 text-emerald-700 border-emerald-200'],
    rejected: ['Rejected', 'bg-gray-100 text-gray-600 border-gray-200'],
};

const formatDate = (value) => {
    if (!value) return null;
    const date = new Date(value);
    return Number.isNaN(date.getTime())
        ? null
        : date.toLocaleDateString('en-US', { year: 'numeric', month: 'short', day: 'numeric' });
};

/**
 * "Staff Requests" tab of the admin Assets page: issue reports and return requests from employees.
 * Confirming a return releases the asset; for IT associates/interns it is queued for approval.
 */
export default function AssetStaffRequests({ conditionOptions = [], canConfirmDirectly = false }) {
    const [scope, setScope] = useState('active');
    const [state, setState] = useState({ loading: true, error: null, rows: [] });
    const [reloadKey, setReloadKey] = useState(0);
    // The request whose action form is open: { id, action: 'resolved' | 'rejected' | 'confirm' }.
    const [form, setForm] = useState(null);
    const [note, setNote] = useState('');
    const [condition, setCondition] = useState('');
    const [errors, setErrors] = useState({});
    const [busyId, setBusyId] = useState(null);

    useEffect(() => {
        let cancelled = false;
        setState((previous) => ({ ...previous, loading: true, error: null }));
        window.axios
            .get(route('admin.assets.staff-requests.index'), { params: { scope } })
            .then(({ data }) => { if (!cancelled) setState({ loading: false, error: null, rows: data.requests || [] }); })
            .catch(() => { if (!cancelled) setState({ loading: false, error: 'Staff requests could not be loaded.', rows: [] }); });

        return () => { cancelled = true; };
    }, [scope, reloadKey]);

    const openForm = (row, action) => {
        setForm({ id: row.id, action });
        setNote('');
        setCondition(row.asset_condition && conditionOptions.includes(row.asset_condition) ? row.asset_condition : '');
        setErrors({});
    };

    const requestOptions = (rowId) => ({
        preserveScroll: true,
        preserveState: true,
        onStart: () => setBusyId(rowId),
        onSuccess: () => { setForm(null); setReloadKey((key) => key + 1); },
        onError: (serverErrors) => setErrors(serverErrors || {}),
        onFinish: () => setBusyId(null),
    });

    const setStatus = (row, status, resolutionNote = null) => {
        router.patch(
            route('admin.assets.staff-requests.update', row.id),
            { status, resolution_note: resolutionNote },
            requestOptions(row.id)
        );
    };

    const submitForm = (row) => {
        if (form.action === 'confirm') {
            router.post(
                route('admin.assets.confirm-return', row.id),
                { condition_on_return: condition, resolution_note: note || null },
                requestOptions(row.id)
            );
            return;
        }
        setStatus(row, form.action, note || null);
    };

    return (
        <div className="asset-staff-requests space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <p className="text-sm text-gray-600">
                    Issue reports and return requests sent by employees from My Assets on their Profile.
                </p>
                <div className="inline-flex rounded-lg border border-gray-200 p-0.5" role="group" aria-label="Request status">
                    {[['active', 'Open'], ['closed', 'Closed']].map(([value, label]) => (
                        <button
                            key={value}
                            type="button"
                            onClick={() => { setScope(value); setForm(null); }}
                            aria-pressed={scope === value}
                            className={`px-3 py-1.5 text-xs font-bold rounded-md transition ${scope === value ? 'bg-indigo-600 text-white' : 'text-gray-600 hover:bg-gray-50'}`}
                        >
                            {label}
                        </button>
                    ))}
                </div>
            </div>

            {state.loading && <p className="text-sm text-gray-500">Loading requests…</p>}
            {!state.loading && state.error && <p className="text-sm text-red-600">{state.error}</p>}
            {!state.loading && !state.error && state.rows.length === 0 && (
                <p className="text-sm text-gray-500 py-6 text-center">
                    {scope === 'active' ? 'No open staff requests.' : 'No closed staff requests yet.'}
                </p>
            )}

            {!state.loading && state.rows.map((row) => {
                const [statusLabel, statusClasses] = STATUS_BADGES[row.status] || [row.status, STATUS_BADGES.rejected[1]];
                const isReturn = row.kind === 'return';
                const isActive = row.status === 'open' || row.status === 'in_progress';
                const formOpen = form?.id === row.id;
                const busy = busyId === row.id;

                return (
                    <div key={row.id} className="asset-staff-request-card rounded-lg border border-gray-200 bg-white p-4">
                        <div className="flex flex-wrap items-start gap-4">
                            {row.photo_url && (
                                <a href={row.photo_url} target="_blank" rel="noreferrer" className="flex-shrink-0" title="Open full photo">
                                    <img src={row.photo_url} alt={`Photo for ${row.asset_tag || 'asset'}`} className="w-20 h-20 object-cover rounded-md border border-gray-200" />
                                </a>
                            )}
                            <div className="flex-1 min-w-[16rem] space-y-1">
                                <div className="flex flex-wrap items-center gap-2">
                                    <span className={`px-2 py-0.5 rounded-full border text-[10px] font-black uppercase tracking-widest ${isReturn ? 'bg-violet-50 text-violet-700 border-violet-200' : 'bg-rose-50 text-rose-700 border-rose-200'}`}>
                                        {isReturn ? 'Return request' : `Issue · ${ISSUE_LABELS[row.issue_type] || row.issue_type || 'Other'}`}
                                    </span>
                                    <span className={`px-2 py-0.5 rounded-full border text-[10px] font-black uppercase tracking-widest ${statusClasses}`}>{statusLabel}</span>
                                    <span className="text-xs text-gray-500">#{row.id} · {formatDate(row.created_at)}</span>
                                </div>
                                <p className="text-sm font-bold text-gray-900">
                                    {row.asset_tag || `Asset #${row.asset_id}`}{row.asset_name ? ` — ${row.asset_name}` : ''}
                                    {!row.asset_exists && <span className="ml-2 text-xs font-semibold text-red-600">(asset no longer exists)</span>}
                                </p>
                                <p className="text-xs text-gray-600">
                                    From <span className="font-semibold">{row.employee || 'Unknown employee'}</span>
                                    {row.accountability_type ? ` · ${row.accountability_type}` : ''}
                                    {row.asset_condition ? ` · current condition: ${row.asset_condition}` : ''}
                                    {row.asset_branch ? ` · ${row.asset_branch}` : ''}
                                </p>
                                {row.description && <p className="text-sm text-gray-800 whitespace-pre-line">{row.description}</p>}
                                {(row.handled_by || row.resolution_note) && (
                                    <p className="text-xs text-gray-500">
                                        {row.handled_by ? `Handled by ${row.handled_by}` : ''}
                                        {row.resolved_at ? ` on ${formatDate(row.resolved_at)}` : ''}
                                        {row.resolution_note ? ` — ${row.resolution_note}` : ''}
                                    </p>
                                )}
                            </div>

                            {isActive && !formOpen && (
                                <div className="flex flex-wrap gap-2">
                                    {row.status === 'open' && (
                                        <button type="button" disabled={busy} onClick={() => setStatus(row, 'in_progress')} className="px-3 py-1.5 text-xs font-bold rounded-md border border-sky-200 text-sky-700 hover:bg-sky-50 disabled:opacity-50">
                                            Mark in progress
                                        </button>
                                    )}
                                    {isReturn ? (
                                        <button type="button" disabled={busy || !row.asset_exists} onClick={() => openForm(row, 'confirm')} className="px-3 py-1.5 text-xs font-bold rounded-md border border-emerald-200 text-emerald-700 hover:bg-emerald-50 disabled:opacity-50">
                                            Confirm return
                                        </button>
                                    ) : (
                                        <button type="button" disabled={busy} onClick={() => openForm(row, 'resolved')} className="px-3 py-1.5 text-xs font-bold rounded-md border border-emerald-200 text-emerald-700 hover:bg-emerald-50 disabled:opacity-50">
                                            Resolve
                                        </button>
                                    )}
                                    <button type="button" disabled={busy} onClick={() => openForm(row, 'rejected')} className="px-3 py-1.5 text-xs font-bold rounded-md border border-gray-200 text-gray-600 hover:bg-gray-50 disabled:opacity-50">
                                        Reject
                                    </button>
                                </div>
                            )}
                        </div>

                        {formOpen && (
                            <div className="asset-staff-request-form mt-3 rounded-md border border-gray-200 bg-gray-50 p-3 space-y-3">
                                {form.action === 'confirm' && (
                                    <div>
                                        <label htmlFor={`return-condition-${row.id}`} className="block text-xs font-black text-gray-700">Condition on return</label>
                                        <select id={`return-condition-${row.id}`} value={condition} onChange={(event) => setCondition(event.target.value)} className="mt-1 block w-full sm:w-64 border-gray-300 rounded-md shadow-sm text-sm">
                                            <option value="">Select condition…</option>
                                            {conditionOptions.map((option) => <option key={option} value={option}>{option}</option>)}
                                        </select>
                                        {errors.condition_on_return && <p className="mt-1 text-xs text-red-600">{errors.condition_on_return}</p>}
                                        <p className="mt-1 text-xs text-gray-500">
                                            The asset is released from {row.employee || 'the employee'} and moved to In Storage.
                                            {!canConfirmDirectly && ' Your confirmation goes to an IT Supervisor for approval first.'}
                                        </p>
                                    </div>
                                )}
                                <div>
                                    <label htmlFor={`request-note-${row.id}`} className="block text-xs font-black text-gray-700">
                                        {form.action === 'rejected' ? 'Reason (shown to the employee)' : 'Note (optional)'}
                                    </label>
                                    <textarea id={`request-note-${row.id}`} rows={2} maxLength={1000} value={note} onChange={(event) => setNote(event.target.value)} className="mt-1 block w-full border-gray-300 rounded-md shadow-sm text-sm" />
                                    {errors.resolution_note && <p className="mt-1 text-xs text-red-600">{errors.resolution_note}</p>}
                                    {(errors.request || errors.status) && <p className="mt-1 text-xs text-red-600">{errors.request || errors.status}</p>}
                                </div>
                                <div className="flex gap-2 justify-end">
                                    <button type="button" onClick={() => setForm(null)} className="px-3 py-1.5 text-xs font-bold rounded-md border border-gray-200 text-gray-600 hover:bg-white">Cancel</button>
                                    <button type="button" disabled={busy} onClick={() => submitForm(row)} className="px-3 py-1.5 text-xs font-bold rounded-md bg-indigo-600 text-white hover:bg-indigo-700 disabled:opacity-50">
                                        {form.action === 'confirm'
                                            ? (canConfirmDirectly ? 'Confirm return' : 'Submit for approval')
                                            : form.action === 'rejected' ? 'Reject request' : 'Mark resolved'}
                                    </button>
                                </div>
                            </div>
                        )}
                    </div>
                );
            })}
        </div>
    );
}
