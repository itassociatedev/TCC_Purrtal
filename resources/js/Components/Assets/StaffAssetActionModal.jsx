import React, { useEffect, useState } from 'react';
import { router } from '@inertiajs/react';
import Modal from '@/Components/Modal';
import AssetImageSourceButtons from '@/Pages/Admin/AssetImageSourceButtons';

export const ISSUE_TYPE_LABELS = {
    damaged: 'Damaged',
    needs_repair: 'Needs repair',
    lost: 'Lost',
    stolen: 'Stolen',
    other: 'Other',
};

const TITLES = {
    acknowledge: 'Acknowledge asset',
    issue: 'Report an issue',
    return: 'Request a return',
};

/**
 * The employee's own actions on an asset they hold: acknowledge it, report an issue, or ask IT to take it back.
 * `asset` needs id, name, asset_tag and assignment_id (for acknowledge).
 */
export default function StaffAssetActionModal({ show, mode, asset, issueTypes = Object.keys(ISSUE_TYPE_LABELS), onClose, onDone }) {
    const [condition, setCondition] = useState('good');
    const [issueType, setIssueType] = useState('');
    const [note, setNote] = useState('');
    const [photo, setPhoto] = useState(null);
    const [errors, setErrors] = useState({});
    const [processing, setProcessing] = useState(false);

    useEffect(() => {
        if (!show) return;
        setCondition('good');
        setIssueType(mode === 'issue' ? '' : 'other');
        setNote('');
        setPhoto(null);
        setErrors({});
    }, [show, mode, asset?.id]);

    // The server accepts JPG, PNG or WebP; "Take a picture" can hand over other image types.
    const choosePhoto = (file) => {
        if (!file) return;
        if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) {
            setErrors((previous) => ({ ...previous, photo: 'Use a JPG, PNG or WebP photo.' }));
            return;
        }
        setErrors((previous) => ({ ...previous, photo: null }));
        setPhoto(file);
    };

    const wantsIssueDetails =mode === 'issue' || (mode === 'acknowledge' && condition === 'has_issue');

    const submit = (event) => {
        event.preventDefault();
        if (!asset) return;

        let url;
        let data;
        if (mode === 'acknowledge') {
            url = route('staff.assets.acknowledge', asset.assignment_id);
            data = { condition, note: note || null, ...(condition === 'has_issue' ? { issue_type: issueType || 'other', photo } : {}) };
        } else if (mode === 'issue') {
            url = route('staff.assets.issues.store', asset.id);
            data = { issue_type: issueType, description: note, photo };
        } else {
            url = route('staff.assets.return-requests.store', asset.id);
            data = { description: note || null, photo };
        }
        if (!data.photo) delete data.photo;

        router.post(url, data, {
            preserveScroll: true,
            preserveState: true,
            onStart: () => setProcessing(true),
            onSuccess: () => { onDone?.(); onClose(); },
            onError: (serverErrors) => setErrors(serverErrors || {}),
            onFinish: () => setProcessing(false),
        });
    };

    const firstError = errors.assignment || errors.request;

    return (
        <Modal show={show} onClose={onClose} maxWidth="md">
            <form onSubmit={submit} className="staff-asset-action-modal p-6 space-y-4">
                <div>
                    <h2 className="text-lg font-black text-gray-900">{TITLES[mode]}</h2>
                    {asset && <p className="text-sm text-gray-600">{asset.name} · <span className="font-mono">{asset.asset_tag}</span></p>}
                </div>

                {mode === 'acknowledge' && (
                    <fieldset>
                        <legend className="text-sm font-bold text-gray-700 mb-2">I confirm I received this asset. Its condition is:</legend>
                        <div className="flex flex-wrap gap-4">
                            <label className="inline-flex items-center gap-2 text-sm">
                                <input type="radio" name="condition" value="good" checked={condition === 'good'} onChange={() => setCondition('good')} />
                                Good, no problems
                            </label>
                            <label className="inline-flex items-center gap-2 text-sm">
                                <input type="radio" name="condition" value="has_issue" checked={condition === 'has_issue'} onChange={() => setCondition('has_issue')} />
                                It has an issue
                            </label>
                        </div>
                    </fieldset>
                )}

                {mode === 'return' && (
                    <p className="text-sm text-gray-600">
                        IT will contact you to collect it. The asset stays under your name until IT confirms they received it.
                    </p>
                )}

                {wantsIssueDetails && (
                    <div>
                        <label htmlFor="staff-issue-type" className="block text-sm font-bold text-gray-700">Issue type</label>
                        <select id="staff-issue-type" value={issueType} onChange={(event) => setIssueType(event.target.value)} className="mt-1 block w-full border-gray-300 rounded-md shadow-sm text-sm">
                            <option value="">Select…</option>
                            {issueTypes.map((type) => <option key={type} value={type}>{ISSUE_TYPE_LABELS[type] || type}</option>)}
                        </select>
                        {errors.issue_type && <p className="mt-1 text-xs text-red-600">{errors.issue_type}</p>}
                    </div>
                )}

                <div>
                    <label htmlFor="staff-asset-note" className="block text-sm font-bold text-gray-700">
                        {wantsIssueDetails ? 'Describe the issue' : mode === 'return' ? 'Reason (optional)' : 'Note (optional)'}
                    </label>
                    <textarea id="staff-asset-note" rows={3} maxLength={1000} value={note} onChange={(event) => setNote(event.target.value)} className="mt-1 block w-full border-gray-300 rounded-md shadow-sm text-sm" />
                    {(errors.note || errors.description) && <p className="mt-1 text-xs text-red-600">{errors.note || errors.description}</p>}
                </div>

                {(wantsIssueDetails || mode === 'return') && (
                    <div>
                        <p className="block text-sm font-bold text-gray-700">Photo (optional)</p>
                        {/* Same gallery / camera buttons as the archive dialog, so phones can take the photo directly. */}
                        <div className="mt-1 flex flex-wrap items-center gap-3">
                            <AssetImageSourceButtons onSelect={choosePhoto} />
                            {photo && (
                                <span className="flex min-w-0 items-center gap-2 text-xs text-gray-600">
                                    <span className="truncate">{photo.name}</span>
                                    <button type="button" onClick={() => setPhoto(null)} className="font-bold text-red-600 hover:underline">Remove</button>
                                </span>
                            )}
                        </div>
                        {errors.photo && <p className="mt-1 text-xs text-red-600">{errors.photo}</p>}
                    </div>
                )}

                {firstError && <p className="text-sm text-red-600">{firstError}</p>}

                <div className="flex justify-end gap-2 pt-2">
                    <button type="button" onClick={onClose} className="px-4 py-2 text-xs font-bold uppercase tracking-wider rounded-md border border-gray-300 text-gray-700 hover:bg-gray-50">Cancel</button>
                    <button type="submit" disabled={processing} className="px-4 py-2 text-xs font-bold uppercase tracking-wider rounded-md bg-indigo-600 text-white hover:bg-indigo-700 disabled:opacity-50">
                        {mode === 'acknowledge' ? 'Acknowledge' : mode === 'issue' ? 'Send report' : 'Send request'}
                    </button>
                </div>
            </form>
        </Modal>
    );
}
