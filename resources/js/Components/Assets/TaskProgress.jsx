import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { router } from '@inertiajs/react';
import ProgressBar from '@/Components/Assets/ProgressBar';
import LineIcon from '@/Components/LineIcon';
import { claimDownload, forgetTask, trackedTasks } from '@/Utils/assetTasks';
import useLeaveWarning from '@/Utils/useLeaveWarning';

const titles = { import: 'Importing', approval: 'Approving', export: 'Downloading', stickers: 'Making stickers' };
// These end in a file to download. The server finishes them whatever happens to the page.
const makesFile = task => task.type === 'export' || task.type === 'stickers';
const CLOSE_AFTER = 10000;
const download = id => Object.assign(document.createElement('a'), { href: route('admin.assets.tasks.download', id), download: '' }).click();
const finished = task => task.state === 'done' || task.state === 'failed';

/** Lower-right box for background imports and downloads. It lives outside the page, so it stays while the user moves around. */
export default function TaskProgress() {
    const [ids, setIds] = useState(trackedTasks);
    const [tasks, setTasks] = useState({});
    const [open, setOpen] = useState(true);

    useEffect(() => {
        const read = () => { setIds(trackedTasks()); setOpen(true); };
        window.addEventListener('asset-tasks', read);
        window.addEventListener('storage', read);
        read(); // the page may have added tasks just before this box was listening
        return () => { window.removeEventListener('asset-tasks', read); window.removeEventListener('storage', read); };
    }, []);

    const waiting = ids.filter(id => !tasks[id] || !finished(tasks[id])).join(',');
    useEffect(() => {
        if (!waiting) return undefined;
        let stopped = false;
        let timer;
        const poll = async () => {
            for (const id of waiting.split(',')) {
                try {
                    const { data } = await axios.get(route('admin.assets.tasks.show', id), { timeout: 15000 });
                    if (stopped) return;
                    setTasks(old => ({ ...old, [id]: { ...data, since: old[id]?.since || Date.now() } }));
                    if (data.state === 'done' && makesFile(data) && claimDownload(id)) download(id);
                } catch (error) {
                    // Gone or not ours (expired, or the request went to approval instead): drop it. Anything else: retry.
                    if ([403, 404].includes(error.response?.status)) forgetTask(id);
                }
            }
            if (!stopped) timer = setTimeout(poll, 2000);
        };
        timer = setTimeout(poll, 500);
        return () => { stopped = true; clearTimeout(timer); };
    }, [waiting]);

    // Failures and downloads stay until closed: the message and the file link are only here.
    const closing = ids.filter(id => tasks[id]?.state === 'done' && !makesFile(tasks[id])).join(',');
    useEffect(() => {
        if (!closing) return undefined;
        const timer = setTimeout(() => closing.split(',').forEach(forgetTask), CLOSE_AFTER);
        return () => clearTimeout(timer);
    }, [closing]);

    const shown = ids.filter(id => tasks[id]);
    const busy = shown.filter(id => !finished(tasks[id])).length;
    const working = shown.some(id => tasks[id].state === 'running');
    const isStuck = task => task.state === 'queued' && !working && Date.now() - task.since > 30000;
    const mustStay = shown.some(id => !finished(tasks[id]) && !makesFile(tasks[id]));
    useLeaveWarning(shown.some(id => !finished(tasks[id]) && !makesFile(tasks[id]) && !isStuck(tasks[id])));
    if (!shown.length) return null;

    return (
        <section aria-label="Imports and downloads" className="pointer-events-auto overflow-hidden rounded-lg border border-gray-200 bg-white text-sm text-gray-800 shadow-xl">
            <div className="flex items-center bg-gray-100">
                <button type="button" onClick={() => setOpen(!open)} aria-expanded={open} className="flex min-w-0 flex-1 items-center justify-between px-4 py-3 text-left font-bold">
                    <span>{busy ? `${busy} in progress` : 'Finished'}</span>
                    <LineIcon name={open ? 'down' : 'up'} />
                </button>
                {!busy && <button type="button" aria-label="Close" onClick={() => shown.forEach(forgetTask)} className="flex h-11 w-11 shrink-0 items-center justify-center text-gray-400 hover:text-gray-700"><LineIcon name="close" /></button>}
            </div>
            {open && busy > 0 && <p className="border-b border-gray-100 px-4 py-2 text-xs text-gray-600">{mustStay ? 'You can open other pages. Please do not refresh until this is finished.' : 'You can open other pages or refresh. This goes on, and the file downloads by itself when ready.'}</p>}
            {open && <ul className="max-h-72 divide-y divide-gray-100 overflow-auto">
                {shown.map(id => {
                    const task = tasks[id];
                    const percent = task.total ? Math.min(100, (task.done / task.total) * 100) : null;
                    const stuck = isStuck(task);
                    return (
                        <li key={id} className="space-y-1 px-4 py-3">
                            <div className="flex items-start justify-between gap-2">
                                <p className="min-w-0 truncate font-semibold" title={task.label}>{finished(task) ? '' : `${titles[task.type]}: `}{task.label}</p>
                                {(finished(task) || stuck) && <button type="button" aria-label={`Dismiss ${task.label}`} onClick={() => forgetTask(id)} className="-my-3 -mr-4 flex h-11 w-11 shrink-0 items-center justify-center text-gray-400 hover:text-gray-700"><LineIcon name="close" /></button>}
                            </div>
                            {!finished(task) && <>
                                {!stuck && <ProgressBar value={percent} label={task.label} />}
                                <p className="flex justify-between gap-2 text-xs tabular-nums text-gray-500">
                                    {stuck ? 'Still waiting. The background worker may not be running.' : task.state === 'queued' ? (working ? 'Next in line…' : 'Waiting to start…') : percent === null ? (makesFile(task) ? 'Preparing the file…' : 'Reading the file…') : <><span>{task.done.toLocaleString()} of {task.total.toLocaleString()} {task.type === 'stickers' ? 'stickers' : 'assets'}</span><span className="font-semibold">{Math.floor(percent)}%</span></>}
                                </p>
                            </>}
                            {finished(task) && <p role="status" className={`max-h-48 overflow-y-auto whitespace-pre-line text-xs ${task.state === 'failed' ? 'text-red-600' : 'text-gray-600'}`}>{task.message}</p>}
                            {task.state === 'done' && makesFile(task) && <a href={route('admin.assets.tasks.download', id)} download className="inline-block font-bold text-indigo-700 hover:underline">Download again</a>}
                            {task.state === 'done' && task.type === 'import' && <button type="button" onClick={() => router.reload()} className="font-bold text-indigo-700 hover:underline">Refresh list</button>}
                        </li>
                    );
                })}
            </ul>}
        </section>
    );
}
