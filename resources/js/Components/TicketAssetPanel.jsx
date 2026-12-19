import { useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';

/** The asset a ticket is about. A return is confirmed or declined here; it is still an asset change. */
export default function TicketAssetPanel({ asset, onDone }) {
    const conditions = usePage().props.assetConditions || [];
    const [mode, setMode] = useState(null);
    const [condition, setCondition] = useState(conditions.includes(asset.condition) ? asset.condition : '');
    const [note, setNote] = useState('');
    const [errors, setErrors] = useState({});
    const [busy, setBusy] = useState(false);
    const options = {
        preserveScroll: true,
        onStart: () => setBusy(true),
        onSuccess: onDone,
        onError: setErrors,
        onFinish: () => setBusy(false),
    };
    const submit = event => {
        event.preventDefault();
        if (mode === 'confirm') router.post(route('admin.assets.confirm-return', asset.id), { condition_on_return: condition, resolution_note: note || null }, options);
        else router.patch(route('admin.assets.staff-requests.update', asset.id), { status: 'rejected', resolution_note: note }, options);
    };
    const start = next => { setMode(next); setNote(''); setErrors({}); };

    return <section className="ticket-asset-panel" aria-labelledby="ticket-asset-title">
        <h3 id="ticket-asset-title">{asset.kind === 'return' ? 'Asset to return' : 'Asset with an issue'}</h3>
        {asset.asset_tag ? <>
            <p><strong>{asset.can_open ? <Link href={route('admin.assets.index', { view_asset: asset.asset_id })}>{asset.asset_tag}</Link> : asset.asset_tag}</strong> · {asset.asset_name}</p>
            <p>{[asset.branch, asset.condition && `Condition: ${asset.condition}`, `Held by: ${asset.holder || 'no one'}`].filter(Boolean).join(' · ')}</p>
        </> : <p>This asset is no longer in the active list. It may have been archived.</p>}
        {asset.photo_url && <a href={asset.photo_url} target="_blank" rel="noreferrer"><img src={asset.photo_url} alt="Photo sent with the request" /></a>}
        {asset.already_released && <p role="status">This asset is no longer with the employee. You can resolve the ticket.</p>}
        {asset.waiting_approval && <p role="status">The return is waiting for approval in Asset Approvals.</p>}
        {asset.kind === 'return' && asset.status === 'resolved' && <p role="status">Return confirmed. The asset was received.</p>}
        {asset.kind === 'return' && asset.status === 'rejected' && <p role="status">Return declined.</p>}
        {!mode && (asset.can_confirm || asset.can_decline) && <div className="ticket-dialog-actions">
            {asset.can_decline && <button type="button" className="ticket-secondary" onClick={() => start('decline')}>Decline return</button>}
            {asset.can_confirm && <button type="button" className="ticket-primary" onClick={() => start('confirm')}>Confirm return</button>}
        </div>}
        {mode && <form onSubmit={submit}>
            {mode === 'confirm' && <>
                <label>Condition on return<select required value={condition} onChange={event => setCondition(event.target.value)}>
                    <option value="">Select a condition</option>
                    {conditions.map(option => <option key={option} value={option}>{option}</option>)}
                </select></label>
                <p className="ticket-form-note">{asset.confirms_directly
                    ? 'The asset is released from its holder and moved to In Storage.'
                    : 'This goes to Asset Approvals first. The asset is released after the IT Supervisor or EVP approves it.'}</p>
            </>}
            <label>{mode === 'confirm' ? 'Note (optional)' : 'Reason (shown to the employee)'}<textarea required={mode === 'decline'} rows={2} maxLength={1000} value={note} onChange={event => setNote(event.target.value)} /></label>
            {Object.entries(errors).map(([key, error]) => <p className="ticket-error" role="alert" key={key}>{error}</p>)}
            <div className="ticket-dialog-actions">
                <button type="button" className="ticket-secondary" onClick={() => setMode(null)}>Cancel</button>
                <button type="submit" className="ticket-primary" disabled={busy}>{mode === 'decline' ? 'Decline return' : asset.confirms_directly ? 'Confirm return' : 'Send for approval'}</button>
            </div>
        </form>}
    </section>;
}
