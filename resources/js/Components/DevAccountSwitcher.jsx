import { useEffect, useRef, useState } from 'react';
import axios from 'axios';
import { router } from '@inertiajs/react';

const groupAccounts = users => {
    const groups = { 'EVP / Higher Positions': [], 'Team Leaders': [], 'IT Department': [], 'IT Interns': [], 'Regular Employees': [] };
    users.forEach((target) => {
        const role = String(target.role?.name || '').toLowerCase();
        const position = String(target.position?.name || '').toLowerCase();
        const directoryPosition = String(target.directory_position || '').toLowerCase();
        const directoryBranch = String(target.directory_branch || '').toLowerCase();
        const department = String(target.department?.name || '').toLowerCase();
        const leadershipText = role + ' ' + position + ' ' + directoryPosition;
        const isIntern = (department.includes('it') || role.includes('it') || position.includes('it') || directoryBranch.includes('it department')) && (leadershipText.includes('intern') || leadershipText.includes('trainee'));
        const isHigher = directoryPosition.includes('executive vice president') || directoryPosition.includes('president') || directoryPosition.includes('chairman') || directoryPosition.includes('chief') || leadershipText.includes('evp') || leadershipText.includes('director') || leadershipText.includes('vice president');
        const isTeamLeader = directoryPosition.includes('team leader') || leadershipText.includes('team leader') || leadershipText.includes('team lead') || leadershipText.includes('supervisor') || leadershipText.includes('manager') || leadershipText.includes('department head') || leadershipText.includes(' tl');
        if (isIntern) groups['IT Interns'].push(target);
        else if (isHigher) groups['EVP / Higher Positions'].push(target);
        else if (isTeamLeader) groups['Team Leaders'].push(target);
        else if (department.includes('it') || role.includes('it') || position.includes('it') || directoryBranch.includes('it department') || directoryPosition.includes('it ')) groups['IT Department'].push(target);
        else groups['Regular Employees'].push(target);
    });
    return groups;
};

const matches = (user, words) => {
    const text = [user.name, user.email, user.position?.name, user.department?.name, user.branch?.name].join(' ').toLowerCase();
    return words.every(word => text.includes(word));
};

/** Local testing only: open the site as another account. The server decides who may use it. */
export default function DevAccountSwitcher({ isImpersonating, currentUser }) {
    const [open, setOpen] = useState(false);
    const [search, setSearch] = useState('');
    const [users, setUsers] = useState(null);
    const [problem, setProblem] = useState('');
    const [switchingTo, setSwitchingTo] = useState('');
    const box = useRef(null);

    useEffect(() => {
        if (!open) return undefined;
        let closed = false;
        setProblem('');
        axios.get(route('dev.account-switcher.users'), { timeout: 20000 })
            .then(({ data }) => { if (!closed) setUsers(data.data); })
            .catch(() => { if (!closed) setProblem('The accounts could not be loaded. Close this and open it again.'); });
        const outside = event => { if (!box.current?.contains(event.target)) setOpen(false); };
        const escape = event => { if (event.key === 'Escape') setOpen(false); };
        document.addEventListener('pointerdown', outside);
        document.addEventListener('keydown', escape);
        return () => {
            closed = true;
            document.removeEventListener('pointerdown', outside);
            document.removeEventListener('keydown', escape);
        };
    }, [open]);

    const go = (url, name) => {
        if (switchingTo) return;
        setProblem('');
        setSwitchingTo(name);
        // The new account may not be allowed on this page: go to the dashboard instead of showing an error.
        const stop = router.on('invalid', event => { event.preventDefault(); router.visit(route('dashboard')); });
        router.post(url, {}, {
            preserveScroll: true,
            onSuccess: () => { setOpen(false); setSearch(''); },
            onFinish: () => { stop(); setSwitchingTo(''); },
        });
    };

    const shown = (users || []).filter(user => matches(user, search.toLowerCase().split(/\s+/).filter(Boolean)));

    return (
        <div ref={box} className="sm:relative">
            <button type="button" onClick={() => setOpen(!open)} aria-expanded={open} aria-label="Development account switcher" className="inline-flex h-[36px] sm:h-[42px] items-center gap-1 rounded-full border border-amber-200 bg-amber-50 px-2 sm:px-3 text-[10px] sm:text-xs font-black uppercase tracking-wide text-amber-800 shadow-sm hover:bg-amber-100">
                <span>{switchingTo ? 'Switching…' : 'DEV'}</span>
                <svg className="h-3 w-3" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fillRule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293 1.414 1.414-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clipRule="evenodd" /></svg>
            </button>
            {open && (
                <div className="absolute inset-x-2 top-full z-50 mt-2 rounded-2xl border border-gray-200 bg-white p-3 shadow-xl sm:left-auto sm:right-0 sm:w-96">
                    <div className="flex items-center justify-between gap-2">
                        <div><p className="text-xs font-black uppercase tracking-wide text-amber-800">Development accounts</p><p className="text-[10px] text-gray-500">{currentUser?.name}</p></div>
                        {isImpersonating && <button type="button" disabled={!!switchingTo} onClick={() => go(route('dev.account-switcher.restore'), 'your account')} className="py-2 text-xs font-bold text-indigo-700 hover:underline disabled:opacity-50">Return</button>}
                    </div>
                    <input autoFocus value={search} onChange={event => setSearch(event.target.value)} aria-label="Search accounts" placeholder="Search name, position, department..." className="mt-3 w-full rounded border-gray-300 text-xs" />
                    {switchingTo && <p role="status" className="mt-2 text-xs font-bold text-amber-800">Switching to {switchingTo}…</p>}
                    {problem && <p role="alert" className="mt-2 text-xs text-red-600">{problem}</p>}
                    <div className="mt-2 max-h-[min(28rem,65vh)] overflow-y-auto rounded border border-gray-200 bg-white">
                        {Object.entries(groupAccounts(shown)).map(([groupName, targets]) => targets.length > 0 && (
                            <div key={groupName}>
                                <div className="sticky top-0 border-b border-gray-100 bg-gray-50 px-2 py-1 text-[10px] font-black uppercase tracking-wide text-gray-500">{groupName}</div>
                                {targets.map(target => (
                                    <button type="button" key={target.id} disabled={!!switchingTo} onClick={() => go(route('dev.account-switcher.switch', target.id), target.name)} className="block w-full border-b border-gray-50 px-2 py-2 text-left text-xs hover:bg-amber-50 disabled:opacity-50">
                                        <span className="block font-bold text-gray-800">{target.name}</span>
                                        <span className="block text-gray-500">{target.position?.name || 'No position'} · {target.department?.name || 'No department'}</span>
                                    </button>
                                ))}
                            </div>
                        ))}
                        {!shown.length && !problem && <p className="px-2 py-3 text-xs text-gray-500">{users ? 'No matching users.' : 'Loading accounts…'}</p>}
                    </div>
                </div>
            )}
        </div>
    );
}
