import { useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import LineIcon from '@/Components/LineIcon';
import ProgressBar from '@/Components/Assets/ProgressBar';
import { newTaskId, trackTask } from '@/Utils/assetTasks';
import { csvTags } from '@/Utils/csvTags.mjs';
import useLeaveWarning from '@/Utils/useLeaveWarning';

const MAX_MB = 20;

/** Drop masterlists in, choose the branch of each one, then import. Every file is its own import. */
export default function ImportFilesModal({ show, branches, savedTags, needsApproval, onClose, onDone }) {
    const [files, setFiles] = useState([]);
    const [over, setOver] = useState(false);
    const [problem, setProblem] = useState('');
    const [noBranch, setNoBranch] = useState(false);
    const [sending, setSending] = useState(false);
    useLeaveWarning(sending);
    const input = useRef(null);
    const change = (id, values) => setFiles(old => old.map(item => (item.id === id ? { ...item, ...values } : item)));

    useEffect(() => {
        if (show) { setFiles([]); setProblem(''); setNoBranch(false); setOver(false); }
    }, [show]);

    const add = list => {
        if (sending) return;
        const refused = [];
        const added = [];
        for (const file of list) {
            const id = `${file.name}-${file.size}-${file.lastModified}`;
            if (!/\.(xlsx|xls|csv)$/i.test(file.name)) refused.push(`${file.name} is not an Excel or CSV file.`);
            else if (file.size > MAX_MB * 1024 * 1024) refused.push(`${file.name} is larger than ${MAX_MB} MB.`);
            else if (![...files, ...added].some(item => item.id === id)) added.push({ id, file, branch: '', error: '', known: 0, sent: null });
        }
        setProblem(refused.join(' '));
        setFiles(old => [...old, ...added]);
        added.filter(item => /\.csv$/i.test(item.file.name)).forEach(async item => {
            const tags = new Set(savedTags().map(tag => String(tag || '').trim().toLowerCase()));
            const known = csvTags(await item.file.text().catch(() => '')).filter(tag => tags.has(tag.toLowerCase())).length;
            if (known) change(item.id, { known });
        });
    };

    const send = item => new Promise(resolve => {
        const task = newTaskId();
        let result = { error: 'The file could not be sent. Try again.' };
        router.post(route('admin.assets.import-workbook'), {
            file: item.file, background: task, fallback_branch: item.branch,
        }, {
            forceFormData: true, preserveScroll: true, preserveState: true,
            onProgress: progress => change(item.id, { sent: progress?.percentage ?? 0 }),
            onSuccess: page => {
                // A message means it was sent for approval or is finished; otherwise the progress box takes over.
                result = { message: page?.props?.flash?.success || '' };
                if (!result.message) trackTask(task);
            },
            onError: errors => { result = { error: Object.values(errors)[0] || 'Import failed.' }; },
            onFinish: () => resolve(result),
        });
    });

    const submit = async event => {
        event.preventDefault();
        if (sending) return;
        if (!files.length) { setProblem('Add a file first.'); return; }
        if (files.some(item => !item.branch)) { setNoBranch(true); return; }
        setProblem('');
        setSending(true);
        const messages = [];
        let failed = false;
        // One after another: the page can only send one at a time.
        for (const item of files) {
            change(item.id, { sent: 0, error: '' });
            const { error, message } = await send(item);
            if (error) { failed = true; change(item.id, { error, sent: null }); continue; }
            if (message) messages.push(files.length > 1 ? `${item.file.name}: ${message}` : message);
            setFiles(old => old.filter(other => other.id !== item.id));
        }
        setSending(false);
        onDone(messages, failed);
    };

    return (
        <Modal show={show} onClose={() => { if (!sending) onClose(); }} maxWidth="lg">
            <form
                noValidate
                onSubmit={submit}
                onDragOver={event => { event.preventDefault(); setOver(true); }}
                onDragLeave={event => { if (!event.currentTarget.contains(event.relatedTarget)) setOver(false); }}
                onDrop={event => { event.preventDefault(); setOver(false); add([...event.dataTransfer.files]); }}
                className="p-5"
            >
                <h2 className="text-lg font-black text-gray-900">Import assets</h2>

                <div className={`mt-3 rounded-lg border-2 border-dashed px-4 py-4 text-center text-sm ${over ? 'border-emerald-300 bg-emerald-50' : 'border-gray-300'}`}>
                    <p className="font-bold text-gray-900">Drop your Excel file here</p>
                    <p className="my-2 text-xs text-gray-500">or</p>
                    <SecondaryButton type="button" disabled={sending} onClick={() => input.current?.click()}>Choose from computer</SecondaryButton>
                    <p className="mt-2 text-xs text-gray-500">Excel or CSV, up to {MAX_MB} MB each.</p>
                </div>
                <input ref={input} type="file" multiple accept=".csv,.xlsx,.xls" className="hidden" aria-label="Choose Excel or CSV files"
                    onChange={event => { add([...event.target.files]); event.target.value = ''; }} />

                {files.length > 0 && (
                    <ul aria-label="Files to import" className="mt-3 max-h-72 divide-y divide-gray-100 overflow-y-auto rounded-lg border border-gray-200">
                        {files.map(item => (
                            <li key={item.id} className="px-3 py-2">
                                <div className="flex items-center gap-2">
                                    <span className="min-w-0 flex-1 text-xs font-semibold leading-snug text-gray-800 [overflow-wrap:anywhere]">{item.file.name}</span>
                                    <select
                                        aria-label={`Branch of ${item.file.name}`}
                                        value={item.branch}
                                        disabled={sending}
                                        required
                                        aria-invalid={noBranch && !item.branch}
                                        onChange={event => { change(item.id, { branch: event.target.value }); }}
                                        className={`w-36 shrink-0 rounded-md py-1.5 pl-2 pr-7 text-xs font-bold ${noBranch && !item.branch ? 'border-red-300' : 'border-gray-300'}`}
                                    >
                                        <option value="" disabled>Choose branch</option>
                                        {branches.map(({ value, label }) => <option key={value} value={value}>{label}</option>)}
                                    </select>
                                    <button type="button" disabled={sending} aria-label={`Remove ${item.file.name}`} onClick={() => setFiles(old => old.filter(other => other.id !== item.id))}
                                        className="flex h-8 w-8 shrink-0 items-center justify-center rounded text-gray-400 hover:text-gray-700 disabled:opacity-40"><LineIcon name="close" /></button>
                                </div>
                                {noBranch && !item.branch && <p role="alert" className="mt-1 text-right text-xs text-red-600">Choose the branch of this file.</p>}
                                {item.sent !== null && <div className="mt-2"><ProgressBar value={item.sent < 100 ? item.sent : null} label={`Uploading ${item.file.name}`} /></div>}
                                {item.known > 0 && <p className="mt-1 text-xs text-amber-700">{item.known} asset tag(s) are already saved. Those assets will be updated.</p>}
                                {item.error && <p role="alert" className="mt-1 text-xs text-red-600">{item.error}</p>}
                            </li>
                        ))}
                    </ul>
                )}
                {files.length > 0 && <p className="mt-2 text-xs text-gray-500">Rows that name another branch, or have a branch tag like MKT, keep that branch.</p>}
                {problem && <p role="alert" className="mt-2 text-sm text-red-600">{problem}</p>}

                {sending && <p role="status" className="mt-2 text-sm font-semibold text-amber-700">Do not refresh or close this page until the upload is finished.</p>}

                <div className="mt-4 flex justify-end gap-3">
                    <SecondaryButton type="button" onClick={onClose} disabled={sending}>Cancel</SecondaryButton>
                    <PrimaryButton type="submit" disabled={sending}>{sending ? 'Uploading…' : needsApproval ? 'Send for approval' : 'Import'}</PrimaryButton>
                </div>
            </form>
        </Modal>
    );
}
