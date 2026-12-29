import { useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import BrokenPhotoField from '@/Components/Assets/BrokenPhotoField';
import { becomesBroken, statusFor } from '@/Utils/assetFindings.mjs';
import { PhotoButton } from '@/Components/Assets/PhotoViewer';

const STEPS = ['Get the asset and check it', 'Confirm return', 'Approval in Asset Approvals', 'Ticket is resolved'];

/** Where a return is, and what to do next. */
function ReturnSteps({ asset }) {
    const returned = asset.status === 'resolved' || asset.already_released;
    const steps = STEPS.filter((step, index) => index !== 2 || !asset.confirms_directly || asset.waiting_approval);
    const now = returned ? steps.length - 1 : asset.waiting_approval ? 2 : 0;
    const next = returned ? 'The asset is off the employee’s name. Choose “Resolve Ticket” under Action below.'
        : asset.waiting_approval ? 'Wait for the IT Supervisor or EVP to approve. You will get a notification.'
            : asset.not_approved ? 'Fix what the approver asked for, then choose “Confirm return” again.'
                : asset.can_confirm ? 'Once you have the asset, choose “Confirm return” and its condition.'
                    : 'The person this ticket is assigned to, or the IT leader, confirms the return.';
    return <div className="ticket-asset-steps">
        <ol>{steps.map((step, index) => <li key={step} aria-current={index === now ? 'step' : undefined} className={index < now ? 'done' : undefined}>{step}</li>)}</ol>
        <p role="status"><strong>Next:</strong> {next} {asset.waiting_approval && <Link href={route('admin.assets.approvals.index')}>Open Asset Approvals</Link>}</p>
    </div>;
}

/** The condition and status IT found, saved to the asset together with the ticket. */
export function AssetFindings({ asset, resolving = false, condition, status, photo, onPhoto, error, onChange }) {
    const { assetConditions = [], assetStatuses = [] } = usePage().props;
    const choices = (options, current) => [...new Set([current, ...options])].filter(Boolean);
    // Assigned and In Storage follow the holder, and only an asset nobody holds can be Disposed.
    const statuses = assetStatuses.filter(option => !(asset.held ? ['In Storage', 'Disposed'] : ['Assigned']).includes(option));
    return <>
        <div className="ticket-field-row">
            <label>Condition of {asset.asset_tag}<select required value={condition} onChange={event => onChange(event.target.value, statusFor(event.target.value, asset, assetStatuses))}>
                <option value="">Select a condition</option>
                {choices(assetConditions, asset.condition).map(option => <option key={option} value={option}>{option}</option>)}
            </select></label>
            <label>Status of {asset.asset_tag}<select required value={status} onChange={event => onChange(condition, event.target.value)}>
                <option value="">Select a status</option>
                {choices(statuses, asset.asset_status).map(option => <option key={option} value={option}>{option}</option>)}
            </select></label>
        </div>
        {becomesBroken(condition, asset.condition) && <BrokenPhotoField tag={asset.asset_tag} file={photo} onChange={onPhoto} error={error} reported={asset.has_photo} />}
        <p className="ticket-form-note">{asset.updates_directly
            ? 'Saved to the asset right away, so the asset list and its history show the same.'
            : `If you change these, they go to Asset Approvals first. The asset changes after the IT Supervisor or EVP approves it${resolving ? ', and this ticket is resolved at the same time. Waiting does not use up your SLA time' : ''}.`}</p>
    </>;
}

/** The asset a ticket is about. A return is confirmed or declined here; it is still an asset change. */
export default function TicketAssetPanel({ asset, staff = false, ticketDone = false, onDone }) {
    const conditions = usePage().props.assetConditions || [];
    const [mode, setMode] = useState(null);
    const [condition, setCondition] = useState(conditions.includes(asset.condition) ? asset.condition : '');
    const [note, setNote] = useState('');
    const [photo, setPhoto] = useState(null);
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
        if (mode === 'confirm') router.post(route('admin.assets.confirm-return', asset.id), { condition_on_return: condition, resolution_note: note || null, ...(photo && becomesBroken(condition, asset.condition) ? { broken_photo: photo } : {}) }, options);
        else router.patch(route('admin.assets.staff-requests.update', asset.id), { status: 'rejected', resolution_note: note }, options);
    };
    const guided = staff && !ticketDone;
    const start = next => { setMode(next); setNote(''); setPhoto(null); setErrors({}); };

    return <section className="ticket-asset-panel" aria-labelledby="ticket-asset-title">
        <h3 id="ticket-asset-title">{asset.kind === 'return' ? 'Asset to return' : 'Asset with an issue'}</h3>
        {asset.asset_tag ? <>
            <p><strong>{asset.can_open ? <Link href={route('admin.assets.index', { view_asset: asset.asset_id })}>{asset.asset_tag}</Link> : asset.asset_tag}</strong> · {asset.asset_name}</p>
            <p>{[asset.branch, asset.condition && `Condition: ${asset.condition}`, asset.asset_status && `Status: ${asset.asset_status}`, `Held by: ${asset.holder || 'no one'}`].filter(Boolean).join(' · ')}</p>
        </> : <p>This asset is no longer in the active list. It may have been archived.</p>}
        {asset.photo_url && <PhotoButton src={asset.photo_url} name={asset.asset_name || 'this asset'} tag={asset.asset_tag} />}
        {asset.not_approved && <p className="ticket-error" role="alert">The return was not approved: {asset.not_approved}</p>}
        {guided && asset.kind === 'return' && asset.status !== 'rejected' && <ReturnSteps asset={asset} />}
        {guided && asset.kind === 'return' && asset.status === 'rejected' && <p role="status"><strong>Next:</strong> The employee keeps the asset. Resolve this ticket.</p>}
        {guided && asset.kind === 'issue' && !asset.resolves_when_approved && <p role="status"><strong>Next:</strong> Check the asset. The condition and status you choose below when you acknowledge or resolve this ticket are saved to the asset too.</p>}
        {staff && asset.update_waiting && <p role="status">Waiting for approval in Asset Approvals: {asset.update_waiting}. {asset.resolves_when_approved && 'This ticket will be resolved once it is approved. '}{asset.can_update && <Link href={route('admin.assets.approvals.index')}>Open Asset Approvals</Link>}</p>}
        {staff && asset.update_not_approved && <p className="ticket-error" role="alert">The asset update was not approved: {asset.update_not_approved}{!ticketDone && ' Fix this, then resolve the ticket again.'}</p>}
        {!guided && asset.already_released && <p role="status">This asset is no longer with the employee.</p>}
        {!guided && asset.waiting_approval && <p role="status">The return is waiting for approval in Asset Approvals.</p>}
        {asset.kind === 'return' && asset.status === 'resolved' && !asset.already_released && <p role="status">Return confirmed. The asset was received.</p>}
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
                {becomesBroken(condition, asset.condition) && <BrokenPhotoField tag={asset.asset_tag} file={photo} onChange={setPhoto} error={errors.broken_photo} reported={asset.has_photo} />}
                <p className="ticket-form-note">{asset.confirms_directly
                    ? 'The asset is released from its holder and moved to In Storage, and this ticket is resolved.'
                    : 'This goes to Asset Approvals first. The asset is released and this ticket is resolved after the IT Supervisor or EVP approves it.'}</p>
            </>}
            {mode === 'decline' && <p className="ticket-form-note">The employee keeps the asset, and this ticket is resolved.</p>}
            <label>{mode === 'confirm' ? 'Note (optional)' : 'Reason (shown to the employee)'}<textarea required={mode === 'decline'} rows={2} maxLength={1000} value={note} onChange={event => setNote(event.target.value)} /></label>
            {Object.entries(errors).filter(([key]) => key !== 'broken_photo').map(([key, error]) => <p className="ticket-error" role="alert" key={key}>{error}</p>)}
            <div className="ticket-dialog-actions">
                <button type="button" className="ticket-secondary" onClick={() => setMode(null)}>Cancel</button>
                <button type="submit" className="ticket-primary" disabled={busy}>{mode === 'decline' ? 'Decline return' : asset.confirms_directly ? 'Confirm return' : 'Send for approval'}</button>
            </div>
        </form>}
    </section>;
}
