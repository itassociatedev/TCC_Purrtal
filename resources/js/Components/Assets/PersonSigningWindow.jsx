import { useEffect, useRef, useState } from 'react';
import Modal from '@/Components/Modal';
import SecondaryButton from '@/Components/SecondaryButton';
import { LoadingRows } from '@/Components/Assets/Loading';
import { countStates, GROUPS, SIGNING } from '@/Utils/signedForms.mjs';

const when = value => new Date(value).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });

/** What one employee holds, in groups: not accepted, not signed, waiting for approval, signed. */
export default function PersonSigningWindow({ person, onClose, onOpenForm, canRemind }) {
    const last = useRef(person);
    if (person) last.current = person;
    return (
        <Modal show={Boolean(person)} onClose={onClose} maxWidth="2xl">
            {last.current && <Content key={last.current.id} person={last.current} onClose={onClose} onOpenForm={onOpenForm} canRemind={canRemind} />}
        </Modal>
    );
}

function Content({ person, onClose, onOpenForm, canRemind }) {
    const [assets, setAssets] = useState(null);
    const [toAccept, setToAccept] = useState(0);
    const [reminder, setReminder] = useState(''); // '', sending, sent, failed
    const remind = () => {
        setReminder('sending');
        window.axios.post(route('admin.assets.forms.remind', person.id)).then(() => setReminder('sent')).catch(() => setReminder('failed'));
    };
    const [failed, setFailed] = useState(false);
    const load = () => {
        setFailed(false);
        window.axios.get(route('admin.assets.forms.person', person.id)).then(({ data }) => { setAssets(data.assets); setToAccept(data.to_accept); }).catch(() => setFailed(true));
    };
    useEffect(load, []);
    const counts = countStates(assets ?? []);

    return (
        <div className="p-5 sm:p-6">
            <h2 className="text-xl font-black text-gray-900 [overflow-wrap:anywhere]">{person.name}</h2>
            <p className="mt-1 text-sm text-gray-600">{[person.department, person.branch].filter(Boolean).join(' · ')}</p>
            {!assets && !failed && <LoadingRows rows={5} className="mt-4" />}
            {failed && <p role="alert" className="mt-4 text-sm text-rose-700">The assets could not be loaded. <button type="button" onClick={load} className="font-bold underline">Try again</button></p>}
            {assets && GROUPS.filter(state => counts[state]).map(state => (
                <section key={state} className="mt-5">
                    <h3 className="text-sm font-black text-gray-900">{SIGNING[state].label} ({counts[state]})</h3>
                    <ul className="mt-2 divide-y divide-gray-100 rounded-lg border border-gray-200">
                        {assets.filter(asset => asset.state === state).map(asset => (
                            <li key={asset.id} className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 px-3 py-2 text-sm">
                                <div className="min-w-0">
                                    <p className="font-bold text-gray-900 [overflow-wrap:anywhere]">{asset.name}</p>
                                    <p className="text-xs text-gray-500 [overflow-wrap:anywhere]"><span className="font-mono">{asset.tag}</span>{asset.serial_no ? ` · ${asset.serial_no}` : ''}{asset.type === 'shared' ? ' · Shared' : ''}{asset.accepted_at && state !== 'leader_signs' ? ` · Accepted ${when(asset.accepted_at)}` : ''}</p>
                                </div>
                                {asset.form && <button type="button" onClick={() => onOpenForm(asset.form.id)} className="tap-link py-1 font-mono text-xs font-bold text-indigo-700 hover:underline">{asset.form.number}</button>}
                            </li>
                        ))}
                    </ul>
                </section>
            ))}
            {toAccept > 0 && (
                <div className="mt-5 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                    <p className="min-w-0 flex-1 basis-60">{person.name} has to accept {toAccept} {toAccept === 1 ? 'asset' : 'assets'} on the site first. Then you can print the form.</p>
                    {canRemind && (reminder === 'sent'
                        ? <p role="status" className="font-bold">Reminder sent</p>
                        : <button type="button" onClick={remind} disabled={reminder === 'sending'} className="rounded-md border border-amber-300 bg-white px-3 py-2 font-bold text-amber-900 hover:bg-amber-100 disabled:opacity-50 max-sm:min-h-[44px]">{reminder === 'sending' ? 'Sending…' : 'Send a reminder'}</button>)}
                    {reminder === 'failed' && <p role="alert" className="basis-full text-rose-700">The reminder could not be sent. Try again.</p>}
                </div>
            )}
            <div className="mt-6 flex flex-wrap items-stretch justify-end gap-2 border-t border-gray-200 pt-4">
                {assets?.length > 0 && !toAccept && <a href={route('admin.assets.forms.print', person.id)} target="_blank" rel="noopener noreferrer" className={`inline-flex items-center rounded-md border px-4 py-2 text-sm font-bold max-sm:min-h-[44px] ${counts.not_signed > 0 ? 'border-indigo-600 bg-indigo-600 text-white hover:bg-indigo-700' : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50'}`}>{counts.not_signed > 0 ? 'Print form to sign' : 'Print form'}</a>}
                <SecondaryButton type="button" onClick={onClose}>Close</SecondaryButton>
            </div>
        </div>
    );
}
