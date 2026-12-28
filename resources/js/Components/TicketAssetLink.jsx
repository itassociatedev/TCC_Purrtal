import { useEffect, useId, useState } from 'react';
import { router } from '@inertiajs/react';

/** IT picks the asset a ticket is about, when the employee only typed the equipment. */
export default function TicketAssetLink({ ticket, onChanged }) {
    const id = useId();
    const [open, setOpen] = useState(false);
    const [search, setSearch] = useState('');
    const [found, setFound] = useState({ assets: null, failed: false, loading: false });
    const [attempt, setAttempt] = useState(0);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const words = search.trim();

    useEffect(() => {
        if (!open || !words) {
            setFound({ assets: null, failed: false, loading: false });
            return undefined;
        }
        const stop = new AbortController();
        setFound(old => ({ ...old, failed: false, loading: true }));
        const timer = setTimeout(() => {
            window.axios.get(route('tickets.assets.search', { search: words }), { signal: stop.signal })
                .then(({ data }) => setFound({ assets: data, failed: false, loading: false }))
                .catch(() => { if (!stop.signal.aborted) setFound({ assets: null, failed: true, loading: false }); });
        }, 300);
        return () => { clearTimeout(timer); stop.abort(); };
    }, [open, words, attempt]);

    const save = assetId => router.put(route('tickets.asset', ticket.id), { asset_id: assetId }, {
        preserveScroll: true, preserveState: true,
        onStart: () => { setBusy(true); setError(''); },
        onSuccess: page => { setOpen(false); setSearch(''); onChanged(page); },
        onError: errors => setError(Object.values(errors)[0]),
        onFinish: () => setBusy(false),
    });

    return <section className="ticket-asset-panel ticket-asset-link" aria-label="Link an asset">
        {ticket.asset && !open && <p>IT linked this asset. Pick another one if it is wrong.</p>}
        {!ticket.asset && <p>No asset is linked to this ticket. The employee wrote: <strong>{ticket.affected_asset || 'nothing'}</strong></p>}
        {!open && <div className="ticket-dialog-actions">
            {ticket.asset && <button type="button" className="ticket-secondary" disabled={busy} onClick={() => save(null)}>Remove link</button>}
            <button type="button" className="ticket-secondary" disabled={busy} onClick={() => setOpen(true)}>{ticket.asset ? 'Change asset' : 'Link an asset'}</button>
        </div>}
        {open && <>
            <label htmlFor={id}>Find the asset</label>
            <input id={id} type="search" autoComplete="off" autoFocus maxLength={100} value={search} onChange={event => setSearch(event.target.value)} placeholder="Tag, name, serial number or holder" />
            <div aria-live="polite">
                {found.loading && <p>Searching…</p>}
                {found.failed && <p className="ticket-error">The search did not go through. <button type="button" onClick={() => setAttempt(number => number + 1)}>Try again</button></p>}
                {!found.loading && found.assets?.length === 0 && <p>No matching asset.</p>}
                {!found.loading && found.assets?.length === 20 && <p>Showing the first 20. Type more to narrow them down.</p>}
            </div>
            {found.assets?.length > 0 && <ul>{found.assets.map(asset => <li key={asset.id}>
                <button type="button" disabled={busy || asset.id === ticket.asset?.asset_id} onClick={() => save(asset.id)}>
                    <strong>{asset.asset_tag}</strong> · {asset.name}
                    <small>{[asset.branch, `Held by: ${asset.assigned_personnel || 'no one'}`, asset.id === ticket.asset?.asset_id && 'Linked now'].filter(Boolean).join(' · ')}</small>
                </button>
            </li>)}</ul>}
            <div className="ticket-dialog-actions"><button type="button" className="ticket-secondary" disabled={busy} onClick={() => { setOpen(false); setSearch(''); setError(''); }}>Cancel</button></div>
        </>}
        {busy && <p role="status">Saving…</p>}
        {error && <p className="ticket-error" role="alert">{error}</p>}
    </section>;
}
