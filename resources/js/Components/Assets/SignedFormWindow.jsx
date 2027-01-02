import { useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import Modal from '@/Components/Modal';
import SecondaryButton from '@/Components/SecondaryButton';
import { LoadingRows } from '@/Components/Assets/Loading';
import ProgressBar from '@/Components/Assets/ProgressBar';
import { PhotoButton } from '@/Components/Assets/PhotoViewer';
import SigningBadge from '@/Components/Assets/SigningBadge';
import { FORM_STATUS, scanProblem } from '@/Utils/signedForms.mjs';
import smallerPhoto from '@/Utils/smallerPhoto';
import useLeaveWarning from '@/Utils/useLeaveWarning';

const when = value => value ? new Date(value).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' }) : '';
const button = 'max-sm:min-h-[44px] rounded-md px-4 py-2 text-sm font-bold disabled:cursor-not-allowed disabled:opacity-50';
const firstError = errors => Object.values(errors)[0];

/**
 * One accountability form. `target` is { id } for a form from a list, or { id: null } to type the number on the paper.
 * IT adds the scan here, and the supervisor compares it with the list and decides.
 */
export default function SignedFormWindow({ target, onClose, canUpload, canDecide, uploadsWithoutApproval }) {
    const last = useRef(target);
    if (target) last.current = target;
    const [sending, setSending] = useState(false);
    return (
        <Modal show={Boolean(target)} onClose={onClose} closeable={!sending} maxWidth="4xl">
            {last.current && <Content key={last.current.key} start={last.current.id} {...{ onClose, canUpload, canDecide, uploadsWithoutApproval, sending, setSending }} />}
        </Modal>
    );
}

function Content({ start, onClose, canUpload, canDecide, uploadsWithoutApproval, sending, setSending }) {
    const [id, setId] = useState(start);
    const [form, setForm] = useState(null);
    const [problem, setProblem] = useState('');

    const load = async () => {
        setProblem('');
        try {
            const { data } = await window.axios.get(route('admin.assets.forms.show', id));
            setForm(data);
        } catch {
            setProblem('This form could not be loaded.');
        }
    };
    useEffect(() => { if (id && form?.id !== id) load(); }, [id]);

    return (
        <div className="p-5 sm:p-6">
            <div className="flex items-start justify-between gap-4 border-b border-gray-200 pb-4">
                <div className="min-w-0">
                    <h2 className="text-xl font-black text-gray-900">{form ? form.number : 'Upload signed form'}</h2>
                    {form && <p className="mt-1 text-sm text-gray-600 [overflow-wrap:anywhere]">{[form.person, form.department, form.branch].filter(Boolean).join(' · ')}</p>}
                </div>
                {form && <SigningBadge state={form.status} states={FORM_STATUS} />}
            </div>

            {!id && <FindForm onFound={found => { setForm(found); setId(found.id); }} />}
            {id && !form && !problem && <LoadingRows rows={4} label="Loading the form…" className="mt-4" />}
            {problem && <p role="alert" className="mt-4 text-sm text-rose-700">{problem} <button type="button" onClick={load} className="font-bold underline">Try again</button></p>}

            {form && <Details form={form} />}
            {form && canUpload && ['printed', 'returned'].includes(form.status) && <Upload {...{ form, uploadsWithoutApproval, sending, setSending, onClose }} />}
            {form && canDecide && ['waiting', 'approved', 'history'].includes(form.status) && <Decide {...{ form, sending, setSending, onClose }} />}

            <div className="mt-6 flex flex-wrap items-center justify-between gap-3 border-t border-gray-200 pt-4">
                {form ? <a href={route('admin.assets.forms.print-again', form.id)} target="_blank" rel="noopener noreferrer" className="tap-link text-sm font-bold text-indigo-700 hover:underline">Print this form again</a> : <span />}
                <SecondaryButton type="button" onClick={onClose} disabled={sending}>Close</SecondaryButton>
            </div>
        </div>
    );
}

function FindForm({ onFound }) {
    const [number, setNumber] = useState('');
    const [busy, setBusy] = useState(false);
    const [problem, setProblem] = useState('');
    const find = async event => {
        event.preventDefault();
        if (busy || !number.trim()) return;
        setBusy(true);
        setProblem('');
        try {
            const { data } = await window.axios.get(route('admin.assets.forms.find'), { params: { number } });
            onFound(data);
        } catch (error) {
            setProblem(error.response?.status === 404 ? error.response.data.message : 'The form could not be looked up. Check the connection and try again.');
            setBusy(false);
        }
    };
    return (
        <form onSubmit={find} className="mt-4">
            <label htmlFor="form-number" className="block text-sm font-bold text-gray-700">Form number</label>
            <p id="form-number-hint" className="mt-0.5 text-sm text-gray-500">It is at the bottom of every page of the paper.</p>
            <div className="mt-2 flex flex-wrap gap-2">
                <input id="form-number" value={number} onChange={event => { setNumber(event.target.value); setProblem(''); }} aria-describedby="form-number-hint" aria-invalid={Boolean(problem)} placeholder="AF-00012" autoComplete="off" autoFocus className="w-44 rounded-md border-gray-300 font-mono text-sm shadow-sm" />
                <button type="submit" disabled={busy || !number.trim()} className={`${button} bg-indigo-600 text-white hover:bg-indigo-700`}>{busy ? 'Looking…' : 'Find form'}</button>
            </div>
            {problem && <p role="alert" className="mt-2 text-sm text-rose-700">{problem}</p>}
        </form>
    );
}

function Details({ form }) {
    const steps = [
        ['Printed', when(form.printed_at)],
        ['Uploaded', form.uploaded_at && `${when(form.uploaded_at)}${form.uploaded_by ? ` by ${form.uploaded_by}` : ''}`],
        [form.status === 'returned' ? 'Returned' : 'Approved', form.decided_at && `${when(form.decided_at)}${form.decided_by ? ` by ${form.decided_by}` : ''}`],
    ].filter(([, value]) => value);
    return (
        <>
            <dl className="mt-4 flex flex-wrap gap-x-6 gap-y-1 text-sm">
                {steps.map(([label, value]) => <div key={label}><dt className="inline text-gray-500">{label}: </dt><dd className="inline font-bold text-gray-900">{value}</dd></div>)}
            </dl>
            {form.status === 'returned' && form.return_reason && <p className="mt-3 rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700 [overflow-wrap:anywhere]"><strong>What to fix:</strong> {form.return_reason}</p>}

            {/* On a wide screen the scan and the list sit side by side, so the supervisor can compare them. */}
            <div className={`mt-5 grid gap-5 ${form.scans.length ? 'lg:grid-cols-2' : ''}`}>
                {form.scans.length > 0 && (
                    <section aria-label="Scan of the signed form" className="min-w-0">
                        <h3 className="text-sm font-black text-gray-900">Signed paper</h3>
                        <ul className="mt-2 space-y-3">
                            {form.scans.map((scan, index) => (
                                <li key={scan.url}>
                                    {scan.image
                                        ? <PhotoButton src={scan.url} fullSrc={scan.url} name={`${form.number}, page ${index + 1}`} tag={form.person} className="max-h-96 w-full rounded-lg border border-gray-200 bg-white object-contain" />
                                        : <iframe src={scan.url} title={`${form.number}, ${scan.name}`} className="hidden h-96 w-full rounded-lg border border-gray-200 sm:block" />}
                                    <a href={scan.url} target="_blank" rel="noopener noreferrer" className="mt-1 inline-block py-3 text-sm font-bold text-indigo-700 sm:py-1 [overflow-wrap:anywhere] hover:underline">Open {scan.name}</a>
                                </li>
                            ))}
                        </ul>
                    </section>
                )}
                <section aria-label="Assets on this form" className="min-w-0">
                    <h3 className="text-sm font-black text-gray-900">Assets on this form ({form.items.length})</h3>
                    <ul className="mt-2 max-h-96 divide-y divide-gray-100 overflow-y-auto rounded-lg border border-gray-200">
                        {form.items.map(item => (
                            <li key={item.id} className="px-3 py-2 text-sm">
                                <p className="font-bold text-gray-900 [overflow-wrap:anywhere]">{item.name}</p>
                                <p className="text-xs text-gray-500 [overflow-wrap:anywhere]"><span className="font-mono">{item.tag}</span>{item.serial_no ? ` · ${item.serial_no}` : ''}{item.type === 'shared' ? ' · Shared' : ''}</p>
                                {!item.still_held && <p className="text-xs font-bold text-amber-800">No longer with this employee</p>}
                                {item.other_form && <p className="text-xs text-gray-500">{form.status === 'approved' || form.status === 'history' ? 'Now under' : 'Already signed on'} {item.other_form}</p>}
                            </li>
                        ))}
                    </ul>
                    {form.missing > 0 && <p className="mt-2 text-sm text-gray-600">{form.missing} more {form.missing === 1 ? 'asset is' : 'assets are'} not signed and not on this paper. {form.missing === 1 ? 'It needs' : 'They need'} another form.</p>}
                </section>
            </div>
        </>
    );
}

function Upload({ form, uploadsWithoutApproval, sending, setSending, onClose }) {
    const [files, setFiles] = useState([]);
    const [problem, setProblem] = useState('');
    const [progress, setProgress] = useState(null);
    useLeaveWarning(sending, true);

    const choose = event => {
        const chosen = [...event.target.files];
        event.target.value = '';
        const all = [...files, ...chosen];
        const wrong = scanProblem(chosen.filter(file => !file.type.startsWith('image/'))) ?? (all.length > 10 ? scanProblem(all) : null);
        setProblem(wrong ?? '');
        if (!wrong) setFiles(all);
    };
    const send = async () => {
        if (sending) return;
        setSending(true);
        setProblem('');
        // Phone photos of the paper are made smaller first, for mobile data.
        const small = await Promise.all(files.map(file => smallerPhoto(file)));
        const wrong = scanProblem(small);
        if (wrong) {
            setSending(false);
            setProblem(wrong);
            return;
        }
        router.post(route('admin.assets.forms.upload', form.id), { files: small }, {
            forceFormData: true,
            preserveScroll: true,
            preserveState: true,
            onProgress: event => setProgress(event?.percentage ?? null),
            onSuccess: onClose,
            onError: errors => setProblem(firstError(errors)),
            onFinish: () => { setSending(false); setProgress(null); },
        });
    };
    return (
        <section aria-label="Upload the signed paper" className="mt-5 rounded-lg border border-indigo-200 bg-indigo-50 p-4">
            <h3 className="text-sm font-black text-gray-900">Upload the signed paper</h3>
            <p className="mt-1 text-sm text-gray-600">Check that the employee and IT both signed, then add every page. {uploadsWithoutApproval ? 'Your upload is approved right away.' : 'The supervisor approves it next.'}</p>
            {files.length > 0 && (
                <ul className="mt-3 space-y-1">
                    {files.map((file, index) => (
                        <li key={`${file.name}-${index}`} className="flex items-center justify-between gap-3 rounded-md border border-gray-200 bg-white px-3 py-1.5 text-sm text-gray-700">
                            <span className="min-w-0 [overflow-wrap:anywhere]">{file.name}</span>
                            <button type="button" disabled={sending} onClick={() => setFiles(files.filter((_, other) => other !== index))} aria-label={`Remove ${file.name}`} className="tap-link shrink-0 py-1 font-bold text-rose-700 hover:underline disabled:opacity-50">Remove</button>
                        </li>
                    ))}
                </ul>
            )}
            <div className="mt-3 flex flex-wrap items-center gap-2">
                <label className={`${button} inline-flex cursor-pointer items-center border border-gray-300 bg-white text-gray-700 focus-within:ring-2 focus-within:ring-indigo-500 hover:bg-gray-50 ${sending ? 'pointer-events-none opacity-50' : ''}`}>
                    {files.length ? 'Add another page' : 'Choose scan'}
                    <input type="file" multiple accept=".pdf,image/*" disabled={sending} onChange={choose} className="sr-only" />
                </label>
                {files.length > 0 && <button type="button" onClick={send} disabled={sending} className={`${button} bg-indigo-600 text-white hover:bg-indigo-700`}>{sending ? 'Uploading…' : 'Upload signed form'}</button>}
            </div>
            {sending && <ProgressBar value={progress} label="Uploading the scan" className="mt-3 h-1.5 rounded-full" />}
            {problem && <p role="alert" className="mt-2 text-sm text-rose-700">{problem}</p>}
        </section>
    );
}

function Decide({ form, sending, setSending, onClose }) {
    const approved = form.status !== 'waiting'; // also an older one shown as History
    const [returning, setReturning] = useState(false);
    const [reason, setReason] = useState('');
    const [problem, setProblem] = useState('');
    const decide = (action, data = {}) => {
        if (sending) return;
        setSending(true);
        setProblem('');
        router.post(route(`admin.assets.forms.${action}`, form.id), { seen: form.uploaded_at, ...data }, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: onClose,
            onError: errors => setProblem(firstError(errors)),
            onFinish: () => setSending(false),
        });
    };
    return (
        <section aria-label="Decision" className="mt-5 rounded-lg border border-gray-200 bg-gray-50 p-4">
            {!approved && <p className="text-sm text-gray-600">Check that the paper has both signatures and the same assets as the list.</p>}
            {returning ? (
                <form onSubmit={event => { event.preventDefault(); decide('return', { reason }); }}>
                    <label htmlFor="return-reason" className="mt-2 block text-sm font-bold text-gray-700">What has to be fixed?</label>
                    <textarea id="return-reason" rows={2} maxLength={500} required value={reason} onChange={event => setReason(event.target.value)} autoFocus className="mt-1 w-full rounded-md border-gray-300 text-sm shadow-sm" />
                    {approved && <p className="mt-1 text-sm text-gray-600">The assets signed on this form are not signed any more.</p>}
                    <div className="mt-2 flex flex-wrap gap-2">
                        <button type="submit" disabled={sending || !reason.trim()} className={`${button} bg-rose-600 text-white hover:bg-rose-700`}>{sending ? 'Saving…' : approved ? 'Undo approval' : 'Return to IT'}</button>
                        <button type="button" disabled={sending} onClick={() => setReturning(false)} className={`${button} border border-gray-300 bg-white text-gray-700 hover:bg-gray-50`}>Cancel</button>
                    </div>
                </form>
            ) : (
                <div className={`flex flex-wrap gap-2 ${approved ? '' : 'mt-3'}`}>
                    {!approved && <button type="button" disabled={sending} onClick={() => decide('approve')} className={`${button} bg-emerald-700 text-white hover:bg-emerald-800`}>{sending ? 'Saving…' : 'Approve form'}</button>}
                    <button type="button" disabled={sending} onClick={() => setReturning(true)} className={`${button} border border-rose-200 bg-white text-rose-700 hover:bg-rose-50`}>{approved ? 'Undo approval' : 'Return to IT'}</button>
                </div>
            )}
            {problem && <p role="alert" className="mt-2 text-sm text-rose-700">{problem}</p>}
        </section>
    );
}
