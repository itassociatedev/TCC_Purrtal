import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { router } from '@inertiajs/react';
import { forgetTask, trackedTasks } from '@/Utils/assetTasks';

const titles = { import: 'Importing', approval: 'Approving', export: 'Downloading' };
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
                    const { data } = await axios.get(route('admin.assets.tasks.show', id));
                    if (stopped) return;
                    setTasks(old => ({ ...old, [id]: { ...data, since: old[id]?.since || Date.now() } }));
                    // The list behind the box still says "Approving".
                    if (data.type === 'approval' && finished(data) && route().current('admin.assets.approvals.index')) router.reload();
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

    const shown = ids.filter(id => tasks[id]);
    if (!shown.length) return null;
    const busy = shown.filter(id => !finished(tasks[id])).length;

    return (
        <section aria-label="Imports and downloads" className="pointer-events-auto overflow-hidden rounded-lg border border-gray-200 bg-white text-sm text-gray-800 shadow-xl">
            <button type="button" onClick={() => setOpen(!open)} aria-expanded={open} className="flex w-full items-center justify-between bg-gray-100 px-4 py-2 text-left font-bold">
                <span>{busy ? `${busy} in progress` : 'Finished'}</span>
                <span aria-hidden="true">{open ? '▾' : '▴'}</span>
            </button>
            {open && <ul className="max-h-72 divide-y divide-gray-100 overflow-auto">
                {shown.map(id => {
                    const task = tasks[id];
                    const percent = task.total ? Math.round((task.done / task.total) * 100) : null;
                    const stuck = task.state === 'queued' && Date.now() - task.since > 30000;
                    return (
                        <li key={id} className="space-y-1 px-4 py-3">
                            <div className="flex items-start justify-between gap-2">
                                <p className="min-w-0 truncate font-semibold" title={task.label}>{finished(task) ? '' : `${titles[task.type]}: `}{task.label}</p>
                                {(finished(task) || stuck) && <button type="button" aria-label={`Dismiss ${task.label}`} onClick={() => forgetTask(id)} className="text-gray-400 hover:text-gray-700">✕</button>}
                            </div>
                            {!finished(task) && <>
                                <div role="progressbar" aria-label={task.label} aria-valuemin="0" aria-valuemax="100" aria-valuenow={percent ?? undefined} className="h-2 overflow-hidden rounded bg-gray-200">
                                    <div className={`h-full bg-indigo-600 ${percent === null ? 'w-full animate-pulse' : ''}`} style={percent === null ? undefined : { width: `${percent}%` }} />
                                </div>
                                <p className="text-xs text-gray-500">
                                    {stuck ? 'Still waiting. The background worker may not be running.' : task.state === 'queued' ? 'Waiting to start…' : percent === null ? (task.type === 'export' ? 'Preparing the file…' : 'Reading the file…') : `${task.done.toLocaleString()} of ${task.total.toLocaleString()} assets (${percent}%)`}
                                </p>
                            </>}
                            {finished(task) && <p role="status" className={`text-xs ${task.state === 'failed' ? 'text-red-600' : 'text-gray-600'}`}>{task.message}</p>}
                            {task.state === 'done' && task.type === 'export' && <a href={route('admin.assets.tasks.download', id)} className="inline-block font-bold text-indigo-700 hover:underline">Download file</a>}
                            {task.state === 'done' && task.type === 'import' && <button type="button" onClick={() => router.reload()} className="font-bold text-indigo-700 hover:underline">Refresh list</button>}
                        </li>
                    );
                })}
            </ul>}
        </section>
    );
}
