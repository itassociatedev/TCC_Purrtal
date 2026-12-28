import { useEffect, useRef, useState } from 'react';
import axios from 'axios';
import { router } from '@inertiajs/react';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import LineIcon from '@/Components/LineIcon';
import ProgressBar from '@/Components/Assets/ProgressBar';
import { newTaskId, trackTask } from '@/Utils/assetTasks';
import ImportCheck from '@/Components/Assets/ImportCheck';
import useLeaveWarning from '@/Utils/useLeaveWarning';

const MAX_MB = 20;

/** Drop masterlists in, choose the branch of each one, see what each would do, then import. Every file is its own import. */
export default function ImportFilesModal({ show, branches, needsApproval, onClose, onDone }) {
    const [files, setFiles] = useState([]);
    const [over, setOver] = useState(false);
    const [problem, setProblem] = useState('');
    const [noBranch, setNoBranch] = useState(false);
    const [sending, setSending] = useState(false);
    const [noChoice, setNoChoice] = useState(false);
    useLeaveWarning(sending);
    const input = useRef(null);
    const change = (id, values) => setFiles(old => old.map(item => (item.id === id ? { ...item, ...values } : item)));

    useEffect(() => {
        if (show) { setFiles([]); setProblem(''); setNoBranch(false); setNoChoice(false); setOver(false); }
    }, [show]);

    const add = list => {
        if (sending) return;
        const refused = [];
        const added = [];
        for (const file of list) {
            const id = `${file.name}-${file.size}-${file.lastModified}`;
            if (!/\.(xlsx|xls|csv)$/i.test(file.name)) refused.push(`${file.name} is not an Excel or CSV file.`);
            else if (file.size > MAX_MB * 1024 * 1024) refused.push(`${file.name} is larger than ${MAX_MB} MB.`);
            else if (![...files, ...added].some(item => item.id === id)) added.push({ id, file, branch: '', error: '', sent: null, result: null, existing: '' });
        }
        setProblem(refused.join(' '));
        setFiles(old => [...old, ...added]);
    };

    // Nothing is saved by this. The file stays on the server, so the import itself sends only its name.
    const check = async item => {
        change(item.id, { sent: 0, error: '' });
        const data = new FormData();
        data.append('file', item.file);
        data.append('fallback_branch', item.branch);
        try {
            const { data: result } = await axios.post(route('admin.assets.import-check'), data, {
                onUploadProgress: progress => change(item.id, { sent: progress.total ? (progress.loaded / progress.total) * 100 : 0 }),
            });
            change(item.id, { result, existing: '', sent: null });
        } catch (error) {
            const { errors, message } = error.response?.data ?? {};
            change(item.id, { sent: null, error: errors ? Object.values(errors).flat()[0] : message || 'The file could not be checked. Check your connection and try again.' });
        }
    };

    const send = item => new Promise(resolve => {
        const task = newTaskId();
        let result = { error: 'The file could not be sent. Try again.' };
        router.post(route('admin.assets.import-workbook'), {
            checked: item.result.checked, background: task, fallback_branch: item.branch, existing: item.existing || 'update', skip_problems: item.result.problem_count > 0,
        }, {
            preserveScroll: true, preserveState: true,
            onSuccess: page => {
                // A message means it was sent for approval or is finished; otherwise the progress box takes over.
                result = { message: page?.props?.flash?.success || '' };
                if (!result.message) trackTask(task);
            },
            onError: errors => { result = { error: Object.values(errors)[0] || 'Import failed.' }; },
            onFinish: () => resolve(result),
        });
    });

    const hasWork = ({ result, existing }) => result.created > 0 || (result.updated > 0 && existing !== 'skip');
    const checked = files.length > 0 && files.every(item => item.result);
    const nothingToDo = checked && !files.some(hasWork);

    const submit = async event => {
        event.preventDefault();
        if (sending) return;
        if (!files.length) { setProblem('Add a file first.'); return; }
        if (files.some(item => !item.branch)) { setNoBranch(true); return; }
        setProblem('');
        const unchecked = files.filter(item => !item.result);
        if (unchecked.length) {
            setSending(true);
            for (const item of unchecked) await check(item);
            setSending(false);
            return;
        }
        if (files.some(item => item.result.updated > 0 && !item.existing)) { setNoChoice(true); return; }
        setSending(true);
        const messages = [];
        let failed = false;
        // One after another: the page can only send one at a time.
        for (const item of files.filter(hasWork)) {
            change(item.id, { sent: 100, error: '' });
            const { error, message } = await send(item);
            if (error) { failed = true; change(item.id, { error, sent: null, result: null }); continue; }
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
                    <ul aria-label="Files to import" className="mt-3 max-h-[55vh] divide-y divide-gray-100 overflow-y-auto rounded-lg border border-gray-200">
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
                                        onChange={event => { change(item.id, { branch: event.target.value, result: null, error: '' }); }}
                                        className={`w-36 shrink-0 rounded-md py-1.5 pl-2 pr-7 text-xs font-bold ${noBranch && !item.branch ? 'border-red-300' : 'border-gray-300'}`}
                                    >
                                        <option value="" disabled>Choose branch</option>
                                        {branches.map(({ value, label }) => <option key={value} value={value}>{label}</option>)}
                                    </select>
                                    <button type="button" disabled={sending} aria-label={`Remove ${item.file.name}`} onClick={() => setFiles(old => old.filter(other => other.id !== item.id))}
                                        className="flex h-8 w-8 shrink-0 items-center justify-center rounded text-gray-400 hover:text-gray-700 disabled:opacity-40"><LineIcon name="close" /></button>
                                </div>
                                {noBranch && !item.branch && <p role="alert" className="mt-1 text-right text-xs text-red-600">Choose the branch of this file.</p>}
                                {item.sent !== null && <div className="mt-2"><ProgressBar value={item.sent < 100 ? item.sent : null} label={`${item.result ? 'Importing' : item.sent < 100 ? 'Uploading' : 'Checking'} ${item.file.name}`} /></div>}
                                {item.sent !== null && !item.result && <p className="mt-1 text-xs text-gray-500">{item.sent < 100 ? `Uploading, ${Math.floor(item.sent)}%` : 'Checking the rows…'}</p>}
                                {item.result && <ImportCheck name={item.file.name} result={item.result} existing={item.existing} missing={noChoice && item.result.updated > 0 && !item.existing} disabled={sending} onExisting={existing => change(item.id, { existing })} />}
                                {item.error && <p role="alert" className="mt-1 whitespace-pre-line text-xs text-red-600">{item.error}</p>}
                            </li>
                        ))}
                    </ul>
                )}
                {files.length > 0 && <p className="mt-2 text-xs text-gray-500">Rows that name another branch, or have a branch tag like MKT, keep that branch.</p>}
                {nothingToDo && <p role="status" className="mt-2 text-sm font-semibold text-gray-700">There is nothing to import. Remove the file, or choose to replace the details.</p>}
                {problem && <p role="alert" className="mt-2 text-sm text-red-600">{problem}</p>}

                {sending && <p role="status" className="mt-2 text-sm font-semibold text-amber-700">Do not refresh or close this page until this is finished.</p>}

                <div className="mt-4 flex justify-end gap-3">
                    <SecondaryButton type="button" onClick={onClose} disabled={sending}>Cancel</SecondaryButton>
                    <PrimaryButton type="submit" disabled={sending || nothingToDo}>{sending ? 'Please wait…' : !checked ? (files.length > 1 ? 'Check files' : 'Check file') : needsApproval ? 'Send for approval' : 'Import'}</PrimaryButton>
                </div>
            </form>
        </Modal>
    );
}
