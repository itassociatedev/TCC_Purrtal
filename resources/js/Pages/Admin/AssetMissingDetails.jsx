import { useEffect, useMemo, useRef, useState } from 'react';
import { Head, router } from '@inertiajs/react';
import SidebarLayout from '@/Layouts/SidebarLayout';
import PaginationControls from '@/Components/PaginationControls';
import SharedTeamField from '@/Components/Assets/SharedTeamField';
import ProgressBar from '@/Components/Assets/ProgressBar';
import { useLiveProps } from '@/Utils/useLive';
import useAssetRows, { AssetRowsNotice } from '@/Components/Assets/useAssetRows';
import { getAssetLinks } from '@/Config/navigation';
import useConfirm from '@/Utils/useConfirm';

// The import's columns, in the order shown. `none` is the answer for a detail that does not exist or is not known.
const FIELDS = [
    { key: 'accountability', label: 'Accountability' },
    { key: 'unit_value', label: 'Price (₱)', type: 'number', none: "Can't find" },
    { key: 'purchase_date', label: 'Purchase date', type: 'date', none: "Can't find" },
    { key: 'category', label: 'Category', type: 'select' },
    { key: 'classification', label: 'Classification', type: 'text' },
    { key: 'supplier_name', label: 'Supplier', type: 'text', none: "Can't find" },
    { key: 'model_no', label: 'Model no.', type: 'text', none: 'No model' },
    { key: 'serial_no', label: 'Serial no.', type: 'text', none: 'No serial', onePerAsset: true },
    { key: 'sticker_code', label: 'Sticker code', type: 'text', none: 'No sticker', onePerAsset: true },
    { key: 'warranty_expiration', label: 'Warranty end', type: 'date', none: 'No warranty' },
    { key: 'color', label: 'Color', type: 'text', none: 'No color' },
    { key: 'department', label: 'Department', type: 'select' },
    { key: 'area', label: 'Area', type: 'text' },
    { key: 'condition', label: 'Condition', type: 'select' },
    { key: 'asset_status', label: 'Status', type: 'select' },
];
const FIELD = Object.fromEntries(FIELDS.map(field => [field.key, field]));
const SAVE_SIZE = 100; // assets per save, so one save stays short
const REQUEST_SIZE = 20000; // the most details and entries the server accepts in one approval request
const REQUEST_ENTRIES = 500;
const ASK_ABOVE = 5; // individual assets one person can hold before the page asks if they are shared

const uniq = values => [...new Set(values)];
const count = (number, word) => `${number.toLocaleString()} ${word}${number === 1 ? '' : 's'}`;
const isMissing = (row, key) => !row.gone && (key === 'accountability' ? !row.held : row[key] === null && !row.none.includes(key));
const control = 'w-full rounded-md border-gray-300 text-sm min-h-[44px] sm:min-h-[38px]';
const button = 'inline-flex min-h-[44px] items-center justify-center rounded-md border border-gray-300 bg-white px-3 text-sm font-semibold text-gray-700 hover:bg-gray-50 disabled:opacity-50 sm:min-h-[38px]';
const mainButton = 'inline-flex min-h-[44px] items-center justify-center rounded-md bg-indigo-600 px-4 text-sm font-semibold text-white hover:bg-indigo-700 disabled:opacity-50 sm:min-h-[38px]';
const linkButton = 'block py-1 text-left text-sm font-semibold text-indigo-700 underline';
const numberRules = { min: '0.01', step: '0.01', inputMode: 'decimal' };

function Bar({ value, none = 0, className = 'h-1.5' }) {
    return (
        <div className={`flex overflow-hidden rounded-full bg-gray-200 ${className}`}>
            <div className="bg-emerald-600" style={{ width: `${value}%` }} />
            <div className="bg-gray-400" style={{ width: `${none}%` }} />
        </div>
    );
}

/** One detail. Text saves on Enter or when leaving the box; a list saves when chosen. */
function DetailInput({ field, value, options, label, onSave, disabled }) {
    const [text, setText] = useState(value ?? '');
    useEffect(() => setText(value ?? ''), [value]);
    const save = next => { if (next.trim() !== (value ?? '')) onSave(next.trim() || null); };

    if (field.type === 'select') {
        return (
            <select aria-label={label} value={text} disabled={disabled} onChange={event => { setText(event.target.value); save(event.target.value); }} className={control}>
                <option value="">Choose</option>
                {uniq([...options, ...(text ? [text] : [])]).map(option => <option key={option}>{option}</option>)}
            </select>
        );
    }

    return (
        <input
            data-fill
            aria-label={label}
            type={field.type}
            {...(field.type === 'number' ? numberRules : {})}
            list={options.length ? `options-${field.key}` : undefined}
            maxLength={field.key === 'sticker_code' ? 50 : 255}
            autoComplete="off"
            value={text}
            disabled={disabled}
            onChange={event => setText(event.target.value)}
            onBlur={event => { if (!event.target.validity.badInput) save(text); }}
            onKeyDown={event => {
                if (event.key !== 'Enter') return;
                event.preventDefault();
                const inputs = [...document.querySelectorAll('[data-fill]:not(:disabled)')];
                const next = inputs[inputs.indexOf(event.target) + 1];
                next ? next.focus() : event.target.blur();
            }}
            className={control}
        />
    );
}

// People removed from a team on this page start removed for the next assets of that team, until this tab closes.
const removedKey = (branch, department) => `assetTeamRemoved:${branch || ''}|${department}`;
const lastRemoved = (branch, department) => {
    try {
        return JSON.parse(sessionStorage.getItem(removedKey(branch, department)));
    } catch {
        return null;
    }
};
const rememberRemoved = (branch, department, ids) => {
    try {
        sessionStorage.setItem(removedKey(branch, department), JSON.stringify(ids));
    } catch { /* Storage is off: the next assets just start with the whole team. */ }
};

/** Individual or Shared, then who. Saved with a button, because people are told about it. */
function AccountabilityInput({ rows, users, departments, onSave, label, saveLabel = 'Save' }) {
    const own = uniq(rows.map(row => row.department).filter(Boolean));
    const [type, setType] = useState('');
    const [userId, setUserId] = useState('');
    const [department, setDepartment] = useState(own.length === 1 ? own[0] : '');
    const [leaderId, setLeaderId] = useState('');
    const [excludedIds, setExcludedIds] = useState(null);
    const branches = uniq(rows.map(row => row.branch));
    const removed = excludedIds ?? lastRemoved(branches[0], department);
    const save = () => {
        if (type === 'individual') return onSave({ type, user_id: Number(userId) });
        if (branches.length > 1) return onSave({ type, department, leader_id: null, excluded_user_ids: null });
        rememberRemoved(branches[0], department, removed || []);
        return onSave({ type, department, leader_id: leaderId || null, excluded_user_ids: removed });
    };

    return (
        <fieldset className="min-w-0 space-y-2">
            <legend className="sr-only">Accountability for {label}</legend>
            <div className="grid grid-cols-2 overflow-hidden rounded-md border border-gray-300">
                {['individual', 'shared'].map(option => (
                    <label key={option} className={`flex min-h-[44px] cursor-pointer items-center justify-center gap-2 text-sm font-semibold capitalize sm:min-h-[38px] ${option === 'shared' ? 'border-l border-gray-300' : ''} ${type === option ? 'bg-indigo-50 text-indigo-800' : 'bg-white text-gray-700'}`}>
                        <input type="radio" checked={type === option} onChange={() => setType(option)} /> {option}
                    </label>
                ))}
            </div>
            {type === 'individual' && (
                <select aria-label="Person accountable" value={userId} onChange={event => setUserId(event.target.value)} className={control}>
                    <option value="">Choose person</option>
                    {users.map(user => <option key={user.id} value={user.id}>{user.name} - {user.department || 'No department'}</option>)}
                </select>
            )}
            {type === 'shared' && (
                <>
                    <select aria-label="Department sharing it" value={department} onChange={event => { setDepartment(event.target.value); setExcludedIds(null); }} className={control}>
                        <option value="">Choose department</option>
                        {uniq([...own, ...departments]).map(name => <option key={name}>{name}</option>)}
                    </select>
                    {department && (branches.length === 1
                        ? <SharedTeamField branch={branches[0] || ''} department={department} leaderId={leaderId} onLeaderChange={setLeaderId} excludedIds={removed} onExcludedChange={setExcludedIds} />
                        : <p className="text-xs text-gray-600">These assets are in {branches.length} branches. Each one is shared by the team in its own branch.</p>)}
                </>
            )}
            {type && (
                <button
                    type="button"
                    disabled={type === 'individual' ? !userId : !department}
                    onClick={save}
                    className={mainButton}
                >
                    {saveLabel}
                </button>
            )}
        </fieldset>
    );
}

/** One value for every ticked row. */
function BulkDetail({ field, options, total, onSave }) {
    const [value, setValue] = useState('');
    const shared = { required: true, 'aria-label': `${field.label} for ticked assets`, value, onChange: event => setValue(event.target.value), className: control };
    return (
        <form className="flex min-w-[14rem] flex-1 flex-wrap gap-2" onSubmit={event => { event.preventDefault(); onSave(value.trim()); }}>
            <div className="min-w-[10rem] flex-1">
                {field.type === 'select'
                    ? <select {...shared}><option value="">Choose</option>{options.map(option => <option key={option}>{option}</option>)}</select>
                    : <input {...shared} type={field.type} {...(field.type === 'number' ? numberRules : {})} maxLength={255} list={options.length ? `options-${field.key}` : undefined} />}
            </div>
            <button type="submit" className={mainButton}>Fill {count(total, 'asset')}</button>
        </form>
    );
}

/** Someone individually holds many assets: that usually means the whole team uses them. */
function SharedSuggestion({ person, rows, onShare, onKeep, busy, problem }) {
    const [open, setOpen] = useState(false);
    const [left, setLeft] = useState([]);
    const [leaderId, setLeaderId] = useState(person.id);
    const [excludedIds, setExcludedIds] = useState(null);
    const names = useMemo(() => uniq(rows.map(row => row.name)).map(name => [name, rows.filter(row => row.name === name)]), [rows]);
    const chosen = rows.filter(row => !left.includes(row.name));
    const branches = uniq(rows.map(row => row.branch));
    const removed = excludedIds ?? lastRemoved(branches[0], person.department);
    const share = () => {
        if (branches.length > 1) return onShare(chosen, {});
        rememberRemoved(branches[0], person.department, removed || []);
        return onShare(chosen, { leader_id: leaderId || null, excluded_user_ids: removed });
    };

    return (
        <section className="rounded-lg border border-indigo-200 bg-indigo-50 p-4">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <p className="font-bold text-gray-900">{person.name} individually holds {count(rows.length, 'asset')}.</p>
                    <p className="text-sm text-gray-600">{person.department ? `Does the whole ${person.department} team use them?` : 'This person is not active or has no department, so the assets cannot be shared from here.'}</p>
                </div>
                <div className="flex flex-wrap gap-2">
                    {person.department && <button type="button" aria-expanded={open} onClick={() => setOpen(!open)} className={button}>{open ? 'Hide assets' : 'Review assets'}</button>}
                    <button type="button" disabled={busy} onClick={() => onKeep(rows)} className={button}>Keep individual</button>
                </div>
            </div>
            {open && (
                <div className="mt-3 space-y-3">
                    <p className="text-sm text-gray-700">Ticked assets become shared by everyone in {person.department} in each asset&apos;s branch. If {person.name} cannot lead that team, its leader is shown instead.</p>
                    <div className="grid max-h-64 gap-x-4 overflow-y-auto rounded-md border border-indigo-100 bg-white p-3 sm:grid-cols-2 xl:grid-cols-3">
                        {names.map(([name, same]) => (
                            <label key={name} className="flex min-h-[38px] items-center gap-2 text-sm">
                                <input type="checkbox" checked={!left.includes(name)} onChange={() => setLeft(left.includes(name) ? left.filter(item => item !== name) : [...left, name])} className="rounded border-gray-300" />
                                <span>{name} <span className="text-gray-500">{same.length > 1 ? `x${same.length}` : same[0].tag}</span></span>
                            </label>
                        ))}
                    </div>
                    {branches.length === 1 && <SharedTeamField branch={branches[0] || ''} department={person.department} leaderId={leaderId} onLeaderChange={setLeaderId} excludedIds={removed} onExcludedChange={setExcludedIds} />}
                    <button type="button" disabled={busy || !chosen.length} onClick={share} className={mainButton}>Change {count(chosen.length, 'asset')} to shared</button>
                </div>
            )}
            {problem && <p role="alert" className="mt-2 text-sm font-semibold text-red-700">{problem}</p>}
        </section>
    );
}

/** What is missing, and who holds many assets, is only right with every asset here, so the page starts when they all are. */
export default function AssetMissingDetails({ assets, assetIds, ...props }) {
    const assetRows = useAssetRows('missing-details', assets, assetIds);
    useLiveProps(['approvals', 'settings'], ['waiting', 'assetOptions']);

    return (
        <SidebarLayout activeModule="Assets" sidebarLinks={getAssetLinks(props.auth)} header={<h2 className="text-xl font-semibold leading-tight text-gray-800">Missing Details</h2>}>
            <Head title="Missing Details" />
            <div className="mx-auto max-w-[100rem] space-y-4 px-3 pb-6 pt-2 sm:px-6 lg:px-8">
                {!assetRows.loading ? <div className="loaded-in space-y-4"><MissingDetails {...props} assets={assetRows.rows} /></div>
                    : assetRows.failed ? <AssetRowsNotice rows={assetRows} />
                        : <LoadingDetails rows={assetRows} canAssign={props.canAssign} />}
            </div>
        </SidebarLayout>
    );
}

/** The outline of the page below: same cards, columns and row heights, so it does not jump when the assets are in. */
function LoadingDetails({ rows, canAssign }) {
    const percent = (rows.received / rows.total) * 100;
    const block = 'loading-block rounded bg-gray-200';
    return (
        <>
            <section className="rounded-lg border border-gray-200 bg-white p-4 shadow">
                <div className="flex items-baseline justify-between gap-3 tabular-nums">
                    <p role="status" className="min-h-[2.5rem] text-sm text-gray-600 sm:min-h-0">Loading {rows.received.toLocaleString()} of {rows.total.toLocaleString()} assets</p>
                    <p className="text-2xl font-bold text-gray-900">{Math.floor(percent)}%</p>
                </div>
                <ProgressBar value={percent} label="Loading assets" className="mt-2 h-3 rounded-full" />
            </section>
            <div aria-hidden="true" className="grid items-start gap-4 lg:grid-cols-[15rem_minmax(0,1fr)]">
                <div className="hidden rounded-lg border border-gray-200 bg-white p-2 shadow lg:block">
                    {FIELDS.filter(({ key }) => canAssign || key !== 'accountability').map(({ key, label }) => (
                        <div key={key} className="px-3 py-2 text-sm text-gray-500"><span className="mb-1 block">{label}</span><Bar value={0} /></div>
                    ))}
                </div>
                <div className="text-sm lg:hidden"><span className={`${block} inline-block h-3 w-24`} /><div className={`${block} mt-1 h-[44px] sm:h-[38px]`} /></div>
                <div className="overflow-hidden rounded-lg border border-gray-200 bg-white shadow">
                    <div className="p-4">
                        <div className={`${block} my-1 h-5 w-36`} />
                        <div className={`${block} mt-2 h-3 w-64 max-w-full`} />
                        <div className="mt-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                            {['Show', 'Branch', 'Room', 'Search'].map(name => <div key={name} className="text-sm font-semibold text-gray-500">{name}<div className={`${block} mt-1 h-[44px] sm:h-[38px]`} /></div>)}
                        </div>
                    </div>
                    {Array.from({ length: 8 }, (_, index) => (
                        <div key={index} className="flex min-h-[4rem] items-center gap-3 border-t border-gray-200 px-4 py-3">
                            <div className={`${block} h-4 w-4 shrink-0`} />
                            <div className="min-w-0 flex-1 space-y-2"><div className={`${block} h-4 w-1/2`} /><div className={`${block} h-3 w-1/3`} /></div>
                        </div>
                    ))}
                </div>
            </div>
        </>
    );
}

function MissingDetails({ assets = [], users = [], departments = [], suppliers = [], assetOptions = {}, needsApproval = false, canAssign = false, waiting = [] }) {
    const [byId, setById] = useState(() => new Map(assets.map(row => [row.id, row])));
    // What others save meanwhile. The rows on screen stay where they are; one that was archived no longer counts as missing.
    useEffect(() => setById(old => {
        const now = new Map(assets.map(row => [row.id, row]));
        return new Map([...now, ...[...old].filter(([id]) => !now.has(id)).map(([id, row]) => [id, { ...row, gone: true }])]);
    }), [assets]);
    const [current, setCurrent] = useState(canAssign ? 'accountability' : 'unit_value');
    const [groupBy, setGroupBy] = useState(canAssign ? 'area' : 'name');
    const [branch, setBranch] = useState('');
    const [area, setArea] = useState('');
    const [search, setSearch] = useState('');
    const [term, setTerm] = useState('');
    const [page, setPage] = useState(1);
    const [size, setSize] = useState(10);
    const [ticked, setTicked] = useState([]);
    const [opened, setOpened] = useState([]);
    const [problems, setProblems] = useState({});
    const [busy, setBusy] = useState(0);
    const [notice, setNotice] = useState(null); // { text, undo }
    const [drafts, setDrafts] = useState([]); // entries not sent yet, for users whose changes need approval
    const [sending, setSending] = useState(false);
    const [bulkKey, setBulkKey] = useState(0);
    const mine = useRef(new Map()); // "id:field" => value saved on this page, which may be corrected or undone
    const chain = useRef(Promise.resolve());
    const heading = useRef(null);
    const leaving = useRef(false);
    const [confirmDialog, askConfirm] = useConfirm();

    const rows = useMemo(() => [...byId.values()], [byId]);
    const fields = canAssign ? FIELDS : FIELDS.filter(field => field.key !== 'accountability');
    const field = FIELD[current];
    const missing = useMemo(() => Object.fromEntries(FIELDS.map(({ key }) => [key, rows.filter(row => isMissing(row, key)).length])), [rows]);
    const waitingSet = useMemo(() => new Set(waiting), [waiting]);
    const draftOf = useMemo(() => new Map(drafts.flatMap(entry => entry.ids.map(id => [`${id}:${entry.field}`, entry]))), [drafts]);

    const options = useMemo(() => {
        const known = key => uniq(rows.map(row => row[key]).filter(Boolean)).sort();
        return {
            category: assetOptions.categories || [],
            condition: assetOptions.conditions || [],
            asset_status: (assetOptions.statuses || []).filter(status => !['Assigned', 'In Storage'].includes(status)),
            department: departments,
            classification: uniq(['NONCURRENT', 'SUPPLIES', ...known('classification')]),
            supplier_name: uniq([...suppliers, ...known('supplier_name')]),
            area: uniq([...Object.values(assetOptions.areasByBranch || {}).flat(), ...known('area')]).sort(),
        };
    }, [rows, assetOptions, departments, suppliers]);

    // Built only when a column or filter is chosen, not after each save, so rows stay in place while they are being filled.
    const groups = useMemo(() => {
        const found = new Map();
        rows.forEach(row => {
            if (!isMissing(row, current) || (branch && row.branch !== branch) || (area && row.area !== area)) return;
            if (term && !`${row.name} ${row.tag}`.toLowerCase().includes(term.toLowerCase())) return;
            const key = groupBy === 'one' ? row.id : groupBy === 'area' ? `${row.branch}|${row.area}` : row.name;
            found.has(key) ? found.get(key).push(row.id) : found.set(key, [row.id]);
        });
        return [...found.values()].sort((a, b) => b.length - a.length);
    }, [current, groupBy, branch, area, term]);
    const pages = Math.max(1, Math.ceil(groups.length / size));
    const shown = groups.slice((page - 1) * size, page * size);
    useEffect(() => { setPage(1); setOpened([]); setProblems({}); setBulkKey(key => key + 1); }, [groups, size]);
    useEffect(() => setTicked([]), [groups, size, page]);

    useEffect(() => {
        if (!drafts.length) return undefined;
        const warn = event => { event.preventDefault(); event.returnValue = ''; };
        window.addEventListener('beforeunload', warn);
        const stop = router.on('before', ({ detail: { visit } }) => {
            // Preloading a hovered link and background refreshes do not leave the page.
            if (leaving.current || visit.method !== 'get' || visit.prefetch || visit.async) return true;
            askConfirm({
                title: 'Leave this page?',
                message: 'Your entries were not sent for approval yet. They will be lost if you leave.',
                confirmText: 'Leave page',
                cancelText: 'Stay',
                danger: true,
                onConfirm: () => {
                    leaving.current = true;
                    router.visit(visit.url, visit);
                    leaving.current = false; // the check above has already run for this visit
                },
            });
            return false;
        });
        return () => { window.removeEventListener('beforeunload', warn); stop(); };
    }, [drafts.length]);

    const choose = key => {
        setCurrent(key);
        setGroupBy(['accountability', 'department'].includes(key) ? 'area' : FIELD[key].onePerAsset ? 'one' : 'name');
        heading.current?.focus();
    };

    /** One save after the other, so a correction never arrives before the entry it corrects. */
    const post = entries => {
        const job = chain.current.then(async () => {
            const saved = [];
            let skipped = 0;
            for (const entry of entries) {
                for (let start = 0; start < entry.ids.length; start += SAVE_SIZE) {
                    const part = { ...entry, ids: entry.ids.slice(start, start + SAVE_SIZE) };
                    const { data } = await window.axios.post(route('admin.assets.missing-details.fill'), { entries: [part] });
                    skipped += data.skipped;
                    saved.push({ ...part, ids: data.saved });
                    const fresh = new Map(data.assets.map(row => [row.id, row]));
                    data.saved.forEach(id => {
                        const key = `${id}:${entry.field}`;
                        entry.value ? mine.current.set(key, fresh.get(id)?.[entry.field]) : mine.current.delete(key);
                    });
                    setById(old => new Map([...old, ...fresh]));
                }
            }
            return { saved, skipped };
        });
        chain.current = job.catch(() => {});
        return job;
    };

    /** Saves now, or keeps the entries until they are sent for approval. */
    const submit = async (where, allEntries, text) => {
        setProblems(old => ({ ...old, [where]: null }));
        const entries = allEntries.filter(entry => entry.ids.length);
        if (!entries.length) return;
        if (needsApproval) {
            setDrafts(old => [
                ...old.map(draft => ({ ...draft, ids: draft.ids.filter(id => !entries.some(entry => entry.field === draft.field && entry.ids.includes(id))) })).filter(draft => draft.ids.length),
                ...entries.filter(entry => entry.value || entry.none || entry.type || entry.field === 'keep_individual'),
            ]);
            return;
        }

        setBusy(number => number + 1);
        try {
            const { saved, skipped } = await post(entries);
            const total = saved.reduce((sum, entry) => sum + entry.ids.length, 0);
            const canUndo = total > 0 && !['accountability', 'keep_individual'].includes(entries[0].field);
            setNotice({
                text: `${text}: ${count(total, 'asset')} saved.${skipped ? ` ${count(skipped, 'asset')} left alone, because someone already changed them.` : ''}`,
                undo: canUndo ? saved.map(entry => ({ ids: entry.ids, field: entry.field, value: entry.was ?? null, was: entry.none ? null : entry.value })) : null,
            });
        } catch (failure) {
            const errors = failure.response?.data?.errors;
            setProblems(old => ({ ...old, [where]: errors ? Object.values(errors).flat()[0] : failure.response?.status === 403 ? failure.response.data.message : 'This was not saved. Check the connection and try again.' }));
        } finally {
            setBusy(number => number - 1);
        }
    };

    const saveDetail = (where, ids, key, value, none = false) => {
        // Blank details, plus the ones filled on this page, each with the value it is expected to still have.
        const expected = new Map();
        ids.forEach(id => {
            const now = byId.get(id)[key];
            if (waitingSet.has(`${id}:${key}`) || (now !== null && mine.current.get(`${id}:${key}`) !== now)) return;
            expected.has(now) ? expected.get(now).push(id) : expected.set(now, [id]);
        });
        return submit(where, [...expected].map(([was, part]) => ({ ids: part, field: key, value, none, was })), FIELD[key].label);
    };
    const saveHolder = (where, ids, choice) => submit(where, [{ ids: ids.filter(id => !byId.get(id).held && !waitingSet.has(`${id}:accountability`)), field: 'accountability', ...choice }], 'Accountability');

    const send = async () => {
        const requests = [[]];
        drafts.forEach(entry => {
            const used = requests.at(-1).reduce((sum, item) => sum + item.ids.length, 0);
            const full = requests.at(-1).length === REQUEST_ENTRIES || used + entry.ids.length > REQUEST_SIZE;
            full ? requests.push([entry]) : requests.at(-1).push(entry);
        });
        setSending(true);
        setProblems({});
        for (let index = 0; index < requests.length; index++) {
            let problem = 'These entries were not sent. Check the connection and try again.';
            await new Promise(done => {
                router.post(route('admin.assets.missing-details.fill'), { entries: requests[index] }, {
                    preserveState: true,
                    preserveScroll: true,
                    only: ['waiting', 'flash', 'errors'],
                    onSuccess: () => { problem = null; },
                    onError: errors => { problem = Object.values(errors)[0]; },
                    onFinish: done,
                });
            });
            if (problem) {
                setDrafts(requests.slice(index).flat());
                setProblems({ send: problem });
                setSending(false);
                return;
            }
        }
        setDrafts([]);
        setSending(false);
    };

    const suggestions = useMemo(() => {
        if (!canAssign) return [];
        const answered = id => ['accountability', 'keep_individual'].some(key => waitingSet.has(`${id}:${key}`) || draftOf.has(`${id}:${key}`));
        const held = new Map();
        rows.forEach(row => {
            if (row.held !== 'individual' || !row.holder || row.kept || answered(row.id)) return;
            held.has(row.holder) ? held.get(row.holder).push(row) : held.set(row.holder, [row]);
        });
        return [...held].filter(([, list]) => list.length > ASK_ABOVE)
            .map(([id, list]) => ({ person: users.find(user => user.id === id) || { id, name: list[0].person }, list }))
            .sort((a, b) => b.list.length - a.list.length);
    }, [rows, users, canAssign, waitingSet, draftOf]);

    const sharedValue = (ids, key) => {
        const values = uniq(ids.map(id => draftOf.get(`${id}:${key}`)?.value ?? byId.get(id)[key]));
        return values.length === 1 ? values[0] : null;
    };
    const dropDraft = (ids, key) => setDrafts(old => old.map(item => (item.field === key ? { ...item, ids: item.ids.filter(id => !ids.includes(id)) } : item)).filter(item => item.ids.length));

    const status = (where, ids, key) => {
        const spec = FIELD[key];
        if (ids.every(id => waitingSet.has(`${id}:${key}`))) return <span className="text-sm font-semibold text-amber-700">Waiting for approval</span>;
        if (ids.every(id => draftOf.has(`${id}:${key}`))) return <span className="text-sm font-semibold text-indigo-700">{draftOf.get(`${ids[0]}:${key}`).none ? spec.none : 'Ready to send'}</span>;
        const left = ids.filter(id => isMissing(byId.get(id), key));
        if (!left.length) return <span className="text-sm font-semibold text-emerald-700">{ids.every(id => byId.get(id).none.includes(key)) ? spec.none : 'Saved'}</span>;
        if (spec.none) return <button type="button" onClick={() => saveDetail(where, left, key, null, true)} className={`${button} w-full`}>{spec.none}</button>;
        return left.length < ids.length ? <span className="text-sm text-gray-600">{left.length} left</span> : null;
    };

    const holderEntry = (where, ids, label) => {
        const list = ids.map(id => byId.get(id));
        if (list.every(row => row.held)) {
            return <p className="text-sm text-gray-800">{uniq(list.map(row => `${row.held === 'shared' ? 'Shared, shown: ' : 'Individual: '}${row.person || 'no leader'}`)).join('; ')}</p>;
        }
        if (ids.every(id => waitingSet.has(`${id}:accountability`))) return null;
        const draft = draftOf.get(`${ids[0]}:accountability`);
        if (draft) {
            return (
                <div className="text-sm text-gray-800">
                    {draft.type === 'shared' ? `Shared by ${draft.department}${draft.excluded_user_ids?.length ? `, ${draft.excluded_user_ids.length} not included` : ''}` : `Individual: ${users.find(user => user.id === draft.user_id)?.name}`}
                    <button type="button" onClick={() => dropDraft(ids, 'accountability')} className={linkButton}>Change</button>
                </div>
            );
        }
        return <AccountabilityInput rows={list} users={users} departments={departments} label={label} saveLabel={needsApproval ? 'Add to request' : 'Save'} onSave={choice => saveHolder(where, ids, choice)} />;
    };

    const entryFor = (where, ids, key, label) => {
        const spec = FIELD[key];
        return (
            <>
                <div className="min-w-0">
                    {key === 'accountability' ? holderEntry(where, ids, label)
                        : spec.onePerAsset && ids.length > 1 ? <p className="text-sm text-gray-600">Each asset has its own. Show each asset to enter them.</p>
                            : <DetailInput field={spec} value={sharedValue(ids, key)} options={options[key] || []} label={`${spec.label} for ${label}`} disabled={ids.every(id => waitingSet.has(`${id}:${key}`))} onSave={value => (value === null && needsApproval ? dropDraft(ids, key) : saveDetail(where, ids, key, value))} />}
                    {problems[where] && <p role="alert" className="mt-1 text-sm font-semibold text-red-700">{problems[where]}</p>}
                </div>
                <div className="flex items-center empty:hidden">{status(where, ids, key)}</div>
            </>
        );
    };

    const hintFor = ids => {
        const list = ids.map(id => byId.get(id));
        if (!list.some(row => isMissing(row, current)) || ids.some(id => draftOf.has(`${id}:${current}`) || waitingSet.has(`${id}:${current}`))) return null;
        if (current === 'accountability') {
            const people = uniq(list.map(row => row.person).filter(Boolean));
            return people.length > 0 && <p className="text-sm text-gray-600">Name on record: {people.slice(0, 3).join(', ')}{people.length > 3 ? ' and more' : ''}</p>;
        }
        const names = uniq(list.map(row => row.name));
        if (field.onePerAsset || names.length !== 1) return null;
        const known = uniq(rows.filter(row => row.name === names[0] && row[current] && !ids.includes(row.id)).map(row => row[current]));
        return known.length === 1 && <button type="button" onClick={() => saveDetail(`row:${ids[0]}`, ids, current, known[0])} className={linkButton}>Same as the others: {known[0]}</button>;
    };

    const tickedIds = shown.filter(ids => ticked.includes(ids[0])).flat();
    const afterBulk = () => { setTicked([]); setBulkKey(key => key + 1); };
    const total = rows.length * fields.length;
    const left = fields.reduce((sum, { key }) => sum + missing[key], 0);
    const none = rows.reduce((sum, row) => sum + row.none.filter(key => row[key] === null).length, 0);
    const complete = rows.filter(row => fields.every(({ key }) => !isMissing(row, key))).length;
    const percent = total ? Math.floor(((total - left) / total) * 100) : 100;
    const ordered = [...fields].sort((a, b) => !missing[a.key] - !missing[b.key]);
    const places = uniq(rows.filter(row => !branch || row.branch === branch).map(row => row.area).filter(Boolean)).sort();
    const branches = uniq(rows.map(row => row.branch).filter(Boolean)).sort();
    const rowGrid = 'grid grid-cols-[1.25rem_minmax(0,1fr)] gap-3 border-t border-gray-200 px-4 py-3 xl:grid-cols-[1.25rem_minmax(0,1fr)_minmax(0,17rem)_7.5rem] xl:items-center max-xl:[&>*:nth-child(n+3)]:col-start-2';
    const childGrid = 'grid gap-3 border-t border-gray-200 bg-gray-50 py-3 pl-12 pr-4 xl:grid-cols-[minmax(0,1fr)_minmax(0,17rem)_7.5rem] xl:items-center';

    return (
        <>
            <section className="rounded-lg border border-gray-200 bg-white p-4 shadow">
                <div className="flex items-baseline justify-between gap-3">
                    <p className="text-sm text-gray-600">{complete.toLocaleString()} of {count(rows.length, 'asset')} complete, {count(left, 'detail')} left{none > 0 && `, ${none.toLocaleString()} marked none or not known (gray)`}</p>
                    <p className="text-2xl font-bold text-gray-900">{percent}%</p>
                </div>
                <div role="progressbar" aria-label="Details completed" aria-valuemin={0} aria-valuemax={100} aria-valuenow={percent} className="mt-2">
                    <Bar className="h-3" value={total ? ((total - left - none) / total) * 100 : 100} none={total ? (none / total) * 100 : 0} />
                </div>
                {needsApproval && <p className="mt-3 text-sm text-gray-700">Your entries need approval. Fill in as many as you like, then send them together.</p>}
            </section>

            {suggestions.map(({ person, list }) => (
                <SharedSuggestion
                    key={person.id}
                    person={person}
                    rows={list}
                    busy={busy > 0}
                    problem={problems[`person:${person.id}`]}
                    onShare={(chosen, team) => submit(`person:${person.id}`, [{ ids: chosen.map(row => row.id), field: 'accountability', type: 'shared', department: person.department, leader_id: person.id, from: person.id, ...team }], `Shared by ${person.department}`)}
                    onKeep={kept => submit(`person:${person.id}`, [{ ids: kept.map(row => row.id), field: 'keep_individual', from: person.id }], `${person.name} stays individual`)}
                />
            ))}

            <div className="grid items-start gap-4 lg:grid-cols-[15rem_minmax(0,1fr)]">
                <nav aria-label="Columns with missing details" className="hidden rounded-lg border border-gray-200 bg-white p-2 shadow lg:block">
                    {ordered.map(({ key, label }) => (
                        <button key={key} type="button" aria-pressed={current === key} onClick={() => choose(key)} className={`block w-full rounded-md px-3 py-2 text-left text-sm ${current === key ? 'bg-indigo-50 font-bold text-indigo-800' : 'text-gray-700 hover:bg-gray-50'}`}>
                            <span className="mb-1 flex justify-between gap-2"><span>{label}</span><span className={missing[key] ? '' : 'text-emerald-700'}>{missing[key] ? missing[key].toLocaleString() : 'Done'}</span></span>
                            <Bar value={rows.length ? (1 - missing[key] / rows.length) * 100 : 100} />
                        </button>
                    ))}
                </nav>
                <label className="block text-sm font-semibold text-gray-700 lg:hidden">Column to fill
                    <select value={current} onChange={event => choose(event.target.value)} className={`${control} mt-1`}>
                        {ordered.map(({ key, label }) => <option key={key} value={key}>{label} ({missing[key] || 'done'})</option>)}
                    </select>
                </label>

                <section className="overflow-hidden rounded-lg border border-gray-200 bg-white shadow">
                    <div className="p-4">
                        <h3 ref={heading} tabIndex={-1} className="text-lg font-bold text-gray-900 focus:outline-none">{field.label}</h3>
                        <p className="text-sm text-gray-600">{missing[current] ? `${count(missing[current], 'asset')} missing this.${current === 'accountability' || needsApproval ? '' : ' Entries save as you go.'}` : 'Every asset has this detail.'}</p>
                        {current === 'accountability' && <p className="text-sm text-gray-600"><b>Individual</b> means one person. <b>Shared</b> means the whole department, with the leader&apos;s name shown. Use × to remove people; the next assets of that team start with the same people removed.</p>}
                        <div className="mt-3 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                            <label className="text-sm font-semibold text-gray-700">Show
                                <select value={groupBy} onChange={event => setGroupBy(event.target.value)} className={`${control} mt-1 font-normal`}>
                                    <option value="name">Same items together</option>
                                    <option value="area">Same room together</option>
                                    <option value="one">One by one</option>
                                </select>
                            </label>
                            <label className="text-sm font-semibold text-gray-700">Branch
                                <select value={branch} onChange={event => { setBranch(event.target.value); setArea(''); }} className={`${control} mt-1 font-normal`}>
                                    <option value="">All branches</option>
                                    {branches.map(name => <option key={name}>{name}</option>)}
                                </select>
                            </label>
                            <label className="text-sm font-semibold text-gray-700">Room
                                <select value={area} onChange={event => setArea(event.target.value)} className={`${control} mt-1 font-normal`}>
                                    <option value="">All rooms</option>
                                    {places.map(name => <option key={name}>{name}</option>)}
                                </select>
                            </label>
                            <form role="search" onSubmit={event => { event.preventDefault(); setTerm(search.trim()); }}>
                                <label className="text-sm font-semibold text-gray-700">Search
                                    <input type="search" value={search} onChange={event => { setSearch(event.target.value); if (!event.target.value) setTerm(''); }} onBlur={() => setTerm(search.trim())} placeholder="Name or tag, then Enter" className={`${control} mt-1 font-normal`} />
                                </label>
                            </form>
                        </div>
                    </div>

                    {shown.length === 0 && <p className="border-t border-gray-200 p-6 text-sm text-gray-600">{missing[current] ? 'No missing details match these filters.' : 'Nothing is missing here. Choose another column.'}</p>}

                    {shown.length > 0 && (
                        <>
                            <div className="flex flex-wrap items-start gap-3 border-t border-gray-200 bg-gray-50 px-4 py-3">
                                <label className="flex min-h-[44px] items-center gap-2 text-sm font-semibold text-gray-700 sm:min-h-[38px]">
                                    <input type="checkbox" checked={shown.every(ids => ticked.includes(ids[0]))} onChange={event => setTicked(event.target.checked ? shown.map(ids => ids[0]) : [])} className="rounded border-gray-300" /> Tick this page
                                </label>
                                {tickedIds.length > 0 && (
                                    <div className="flex min-w-[14rem] flex-1 flex-wrap items-start gap-3">
                                        {current === 'accountability' && <div className="w-full max-w-md"><AccountabilityInput key={`${bulkKey}-${tickedIds.join()}`} rows={tickedIds.map(id => byId.get(id))} users={users} departments={departments} label="ticked assets" saveLabel={`Fill ${count(tickedIds.length, 'asset')}`} onSave={choice => { saveHolder('bulk', tickedIds, choice); afterBulk(); }} /></div>}
                                        {current !== 'accountability' && !field.onePerAsset && <BulkDetail key={bulkKey} field={field} options={options[current] || []} total={tickedIds.length} onSave={value => { saveDetail('bulk', tickedIds, current, value); afterBulk(); }} />}
                                        {field.none && <button type="button" onClick={() => { saveDetail('bulk', tickedIds, current, null, true); afterBulk(); }} className={button}>Mark {count(tickedIds.length, 'asset')}: {field.none}</button>}
                                    </div>
                                )}
                                {problems.bulk && <p role="alert" className="w-full text-sm font-semibold text-red-700">{problems.bulk}</p>}
                            </div>
                            {shown.map(ids => {
                                const first = byId.get(ids[0]);
                                const one = ids.length === 1;
                                const name = !one && groupBy === 'area' ? first.area || 'No room' : first.name;
                                const parts = uniq(ids.map(id => (groupBy === 'area' ? byId.get(id).name : byId.get(id).area || 'No room')));
                                const isOpen = opened.includes(ids[0]);
                                const others = one ? fields.filter(({ key }) => key !== current && (isMissing(first, key) || first.none.includes(key) || mine.current.has(`${first.id}:${key}`))) : [];
                                return (
                                    <div key={ids[0]}>
                                        <div className={rowGrid}>
                                            <input type="checkbox" aria-label={`Tick ${name}${one ? ` ${first.tag}` : ''}`} checked={ticked.includes(ids[0])} onChange={() => setTicked(ticked.includes(ids[0]) ? ticked.filter(id => id !== ids[0]) : [...ticked, ids[0]])} className="mt-1 rounded border-gray-300 xl:mt-0" />
                                            <div className="min-w-0">
                                                <p className="font-bold text-gray-900">{name}</p>
                                                <p className="break-words text-sm text-gray-600">{one ? `${first.tag}, ${first.area || 'No room'}` : `${count(ids.length, 'asset')}: ${parts.slice(0, 4).join(', ')}${parts.length > 4 ? ' and more' : ''}`}</p>
                                                {hintFor(ids)}
                                                <button type="button" aria-expanded={isOpen} onClick={() => setOpened(isOpen ? opened.filter(id => id !== ids[0]) : [...opened, ids[0]])} className={linkButton}>{one ? (isOpen ? 'Hide other details' : 'Fill its other details') : (isOpen ? 'Hide assets' : 'Show each asset')}</button>
                                            </div>
                                            {entryFor(`row:${ids[0]}`, ids, current, one ? `${first.name} ${first.tag}` : name)}
                                        </div>
                                        {isOpen && one && others.map(({ key, label }) => (
                                            <div key={key} className={childGrid}><p className="text-sm font-semibold text-gray-800">{label}</p>{entryFor(`${first.id}:${key}`, ids, key, `${first.name} ${first.tag}`)}</div>
                                        ))}
                                        {isOpen && one && others.length === 0 && <p className="border-t border-gray-200 bg-gray-50 px-12 py-3 text-sm text-gray-600">No other details are missing.</p>}
                                        {isOpen && !one && ids.map(id => byId.get(id)).map(row => (
                                            <div key={row.id} className={childGrid}>
                                                <div><p className="text-sm font-semibold text-gray-800">{row.name}</p><p className="text-sm text-gray-600">{row.tag}, {row.area || 'No room'}</p></div>
                                                {entryFor(`one:${row.id}`, [row.id], current, `${row.name} ${row.tag}`)}
                                            </div>
                                        ))}
                                    </div>
                                );
                            })}
                            <div className="flex flex-wrap items-center justify-between gap-3 border-t border-gray-200 px-4 py-3">
                                <p className="text-sm text-gray-600">{(page - 1) * size + 1} to {Math.min(page * size, groups.length)} of {groups.length.toLocaleString()} {groupBy === 'one' ? 'assets' : 'groups'}</p>
                                <div className="flex flex-wrap items-center gap-3">
                                    <label className="flex items-center gap-2 text-sm text-gray-600">Rows <select value={size} onChange={event => setSize(Number(event.target.value))} className="rounded-md border-gray-300 text-sm">{[10, 25, 50].map(option => <option key={option}>{option}</option>)}</select></label>
                                    <PaginationControls currentPage={page} totalPages={pages} onChange={next => { setPage(next); heading.current?.focus(); }} />
                                </div>
                            </div>
                        </>
                    )}
                </section>
            </div>

            {(busy > 0 || notice || drafts.length > 0) && (
                <div className="sticky bottom-4 z-30 mx-auto flex max-w-xl flex-wrap items-center justify-between gap-3 rounded-lg bg-gray-900 px-4 py-3 text-sm text-white shadow-lg">
                    <p role="status">{drafts.length > 0 ? `${count(drafts.reduce((sum, entry) => sum + entry.ids.length, 0), 'detail')} ready. Nothing changes until approved.` : busy > 0 ? 'Saving…' : notice.text}</p>
                    {drafts.length > 0 && (
                        <span className="flex flex-wrap gap-2">
                            <button type="button" disabled={sending} onClick={() => setDrafts(drafts.slice(0, -1))} className="min-h-[38px] rounded-md border border-gray-500 px-3 font-semibold">Remove last</button>
                            <button type="button" disabled={sending} onClick={send} className="min-h-[38px] rounded-md bg-white px-3 font-semibold text-gray-900 disabled:opacity-60">{sending ? 'Sending…' : 'Send for approval'}</button>
                        </span>
                    )}
                    {!drafts.length && busy === 0 && notice && (
                        <span className="flex gap-2">
                            {notice.undo && <button type="button" onClick={() => submit('undo', notice.undo, 'Undo')} className="min-h-[38px] rounded-md bg-white px-3 font-semibold text-gray-900">Undo</button>}
                            <button type="button" onClick={() => setNotice(null)} className="min-h-[38px] rounded-md border border-gray-500 px-3 font-semibold">Close</button>
                        </span>
                    )}
                    {(problems.send || problems.undo) && <p role="alert" className="w-full font-semibold text-red-300">{problems.send || problems.undo}</p>}
                </div>
            )}
            {confirmDialog}
            {/* Last, so the page spacing does not count them. */}
            {Object.entries(options).map(([key, list]) => FIELD[key].type === 'text' && <datalist key={key} id={`options-${key}`}>{list.map(option => <option key={option} value={option} />)}</datalist>)}
        </>
    );
}
