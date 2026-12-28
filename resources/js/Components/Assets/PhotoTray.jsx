import { useEffect, useMemo, useRef, useState } from 'react';
import { usePage } from '@inertiajs/react';
import { Dialog, DialogPanel, DialogTitle } from '@headlessui/react';
import TextInput from '@/Components/TextInput';
import LineIcon from '@/Components/LineIcon';
import { choicesIn, matchesChoice } from '@/Utils/filterOptions.mjs';
import { matchesWords, submitMatched, suggestionsFor, tagFinder } from '@/Utils/photoTray.mjs';

const SHOWN = 20;
const PAGE = 48;
const primary = 'min-h-[2.75rem] rounded-md bg-indigo-600 px-4 py-2 text-sm font-bold text-white hover:bg-indigo-700 disabled:opacity-50';
const secondary = 'min-h-[2.75rem] rounded-md border border-gray-300 bg-white px-4 py-2 text-sm font-bold text-gray-700 hover:bg-gray-50 disabled:opacity-50';
const link = 'min-h-[2.75rem] text-sm font-bold text-indigo-700 underline';
const photos = count => `${count.toLocaleString()} ${count === 1 ? 'photo' : 'photos'}`;

const branchOf = asset => asset.branch;
const areaOf = asset => asset.area;
const peopleOf = asset => asset.assigned_to;
const NO_FILTER = { branch: null, area: null, person: null }; // each { key, label }, as in filterOptions.mjs

/** On a phone the keyboard would cover the photo, so there the person taps the search first. */
const typesAtOnce = () => window.matchMedia('(pointer: fine)').matches;

function Window({ title, onClose, children, footer }) {
    return (
        <Dialog open onClose={onClose} className="relative z-[70]">
            <div aria-hidden="true" className="fixed inset-0 bg-gray-900/60" />
            <div className="fixed inset-0 flex items-center justify-center sm:p-6">
                <DialogPanel className="flex h-full w-full flex-col bg-white pt-[env(safe-area-inset-top)] sm:h-auto sm:max-h-full sm:max-w-4xl sm:rounded-2xl sm:pt-0 sm:shadow-xl">
                    <header className="flex min-h-[3.5rem] items-center justify-between gap-3 border-b border-gray-200 pl-4 pr-2">
                        <DialogTitle className="min-w-0 break-words py-2 text-base font-black text-gray-900">{title}</DialogTitle>
                        <button type="button" onClick={onClose} aria-label="Close" className="flex h-11 w-11 shrink-0 items-center justify-center rounded-md text-gray-600 hover:bg-gray-100"><LineIcon name="close" className="h-5 w-5" /></button>
                    </header>
                    {children}
                    {footer && <footer className="flex flex-wrap gap-2 border-t border-gray-200 px-4 pb-[calc(env(safe-area-inset-bottom)+0.75rem)] pt-3">{footer}</footer>}
                </DialogPanel>
            </div>
        </Dialog>
    );
}

function AssetLine({ asset, details = false }) {
    const people = details ? [asset.assigned_to].flat().filter(Boolean).join(', ') : '';
    return (
        <span className="min-w-0">
            <span className="block break-words font-black text-gray-900">{asset.name}</span>
            <span className="block break-words text-xs text-gray-500"><span className="font-mono font-bold">{asset.asset_tag}</span>{asset.branch ? ` · ${asset.branch}` : ''}{details && asset.area ? ` · ${asset.area}` : ''}</span>
            {people && <span className="block break-words text-xs text-gray-500">Assigned to {people}</span>}
        </span>
    );
}

function Choice({ id, label, all, chosen, choices, onChoose, className = '' }) {
    return (
        <div className={`min-w-0 ${className}`}>
            <label htmlFor={id} className="block text-sm font-bold text-gray-700">{label}</label>
            <select id={id} value={chosen?.key || ''} onChange={event => onChoose(choices.find(choice => choice.key === event.target.value) || null)} className="mt-1 w-full rounded-md border-gray-300 py-3 text-base sm:py-2 sm:text-sm">
                <option value="">{all}</option>
                {choices.map(choice => <option key={choice.key} value={choice.key}>{choice.label} ({choice.count.toLocaleString()})</option>)}
            </select>
        </div>
    );
}

/** One photo with the assets it can be. The filters stay for the next photo, because photos of one place are often taken together. */
function MatchPhoto({ tray, row, suggestion, assets, filters, onFilter, loading, left, onMatch, onSkip, onRemove, onClose }) {
    const [search, setSearch] = useState('');
    const [shown, setShown] = useState(SHOWN);
    const [large, setLarge] = useState(null);
    const [enlarged, setEnlarged] = useState(false);
    const list = useRef(null);
    const input = useRef(null);

    useEffect(() => {
        setSearch('');
        setEnlarged(false);
        if (typesAtOnce()) input.current?.focus();
        let url;
        let closed = false;
        tray.file(row.key).then(file => {
            if (closed || !file) return;
            url = URL.createObjectURL(file);
            setLarge(url);
        });
        return () => { closed = true; setLarge(null); if (url) URL.revokeObjectURL(url); };
    }, [row.key]);

    const { branch, area, person } = filters;
    const branches = useMemo(() => choicesIn(assets, branchOf, 'No branch', branch), [assets, branch]);
    const inBranch = useMemo(() => assets.filter(asset => matchesChoice(asset, branchOf, branch?.key)), [assets, branch]);
    const inArea = useMemo(() => inBranch.filter(asset => matchesChoice(asset, areaOf, area?.key)), [inBranch, area]);
    const areas = useMemo(() => (branch ? choicesIn(inBranch, areaOf, 'No area', area) : []), [inBranch, branch, area]);
    const people = useMemo(() => (branch ? choicesIn(inArea, peopleOf, 'Unassigned', person) : []), [inArea, branch, person]);
    const matches = useMemo(() => inArea.filter(asset => matchesChoice(asset, peopleOf, person?.key)
        && matchesWords([asset.name, asset.asset_tag, asset.branch, asset.area, asset.assigned_to].flat().join(' '), search)), [inArea, person, search]);
    useEffect(() => { setShown(SHOWN); if (list.current) list.current.scrollTop = 0; }, [row.key, filters, search]);
    const suggested = suggestion && !suggestion.problem ? suggestion.asset : null;

    return (
        <Window
            title={row.asset ? 'Change the asset of this photo' : 'Which asset is this?'}
            onClose={() => (enlarged ? setEnlarged(false) : onClose())}
            footer={<>
                {left > 1 && <button type="button" onClick={onSkip} className={secondary}>Next photo</button>}
                {row.asset && <button type="button" onClick={() => onMatch(null)} className={secondary}>Remove match</button>}
                <button type="button" onClick={onRemove} className={`${secondary} ml-auto text-red-700`}>Remove photo</button>
            </>}
        >
            <div className="min-h-0 flex-1 overflow-y-auto overscroll-contain sm:grid sm:grid-cols-2">
                <figure className="flex items-center gap-3 bg-gray-100 p-3 sm:block">
                    <button type="button" onClick={() => setEnlarged(true)} aria-label={`Enlarge ${row.name}`} className="block shrink-0 cursor-zoom-in sm:w-full">
                        <img src={large || row.url} alt={`Photo ${row.name}`} draggable={false} className="h-[18dvh] max-h-40 w-[40vw] object-contain sm:h-[55dvh] sm:max-h-none sm:w-full" />
                    </button>
                    <figcaption className="min-w-0 text-xs text-gray-600 [overflow-wrap:anywhere] sm:mt-2 sm:text-center">{row.name}<span className="mt-1 block font-bold sm:hidden">Tap the photo to enlarge it.</span></figcaption>
                </figure>
                <div className="space-y-3 p-4">
                    {row.asset && <div className="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm"><p className="text-xs font-bold text-emerald-800">Matched to</p><AssetLine asset={row.asset} /></div>}
                    {suggested && (
                        <div className="rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-3 text-sm">
                            <p className="text-xs font-bold text-indigo-800">The file name says</p>
                            <AssetLine asset={suggested} />
                            <button type="button" onClick={() => onMatch(suggested)} className={`${primary} mt-2 w-full`}>Confirm this asset</button>
                        </div>
                    )}
                    {suggestion?.problem && <p className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900">{suggestion.problem}</p>}
                    <div className="grid grid-cols-2 gap-3">
                        <Choice id="photo-tray-branch" label="Branch" all="All branches" chosen={branch} choices={branches} onChoose={value => onFilter({ ...NO_FILTER, branch: value })} className="col-span-2" />
                        {branch && <Choice id="photo-tray-area" label="Area" all="All areas" chosen={area} choices={areas} onChoose={value => onFilter({ branch, area: value, person: null })} />}
                        {branch && <Choice id="photo-tray-person" label="Assigned To" all="Everyone" chosen={person} choices={people} onChoose={value => onFilter({ branch, area, person: value })} />}
                    </div>
                    <div>
                        <label htmlFor="photo-tray-asset" className="block text-sm font-bold text-gray-700">Search assets</label>
                        <TextInput ref={input} id="photo-tray-asset" type="search" autoComplete="off" value={search} onChange={event => setSearch(event.target.value)}
                            onKeyDown={event => { if (event.key === 'Enter') { event.preventDefault(); if (matches.length === 1) onMatch(matches[0]); } }}
                            className="mt-1 w-full !py-3 !text-base sm:!py-2 sm:!text-sm" placeholder="Tag, name, area or person" />
                    </div>
                    {matches.length > 0 && (
                        <ul ref={list} aria-label="Assets without a photo" className="divide-y divide-gray-100 rounded-lg border border-gray-200 sm:max-h-[32dvh] sm:overflow-y-auto">
                            {matches.slice(0, shown).map(asset => (
                                <li key={asset.id}><button type="button" onClick={() => onMatch(asset)} className="flex min-h-[3.25rem] w-full items-center px-3 py-2 text-left text-sm hover:bg-indigo-50"><AssetLine asset={asset} details /></button></li>
                            ))}
                            {matches.length > shown && <li><button type="button" onClick={() => setShown(shown + SHOWN)} className={`${link} w-full px-3`}>Show more</button></li>}
                        </ul>
                    )}
                    <p role="status" className="text-xs text-gray-500">{matches.length ? `Showing ${Math.min(shown, matches.length).toLocaleString()} of ${matches.length.toLocaleString()} without a photo.` : loading ? 'No match in the assets loaded so far.' : 'No matching asset without a photo.'}</p>
                </div>
            </div>
            {enlarged && (
                <button type="button" autoFocus onClick={() => setEnlarged(false)} aria-label="Make the photo small again" className="fixed inset-0 z-10 cursor-zoom-out bg-black pb-[env(safe-area-inset-bottom)] pt-[env(safe-area-inset-top)]">
                    <img src={large || row.url} alt={`Photo ${row.name}`} draggable={false} className="h-full w-full object-contain" />
                </button>
            )}
        </Window>
    );
}

/** One asset, with a search through the photos by file name. */
export function ChoosePhoto({ asset, number, total, rows, onChoose, onSkip, onClose }) {
    const [search, setSearch] = useState('');
    useEffect(() => setSearch(''), [asset.id]);
    const free = rows.filter(row => !row.asset);
    const found = search.trim() ? free.filter(row => matchesWords(row.name, search)) : free;
    return (
        <Window title={total > 1 ? `Choose a photo (${number} of ${total})` : 'Choose a photo'} onClose={onClose} footer={total > number && <button type="button" onClick={onSkip} className={secondary}>Skip this asset</button>}>
            <div className="space-y-3 border-b border-gray-200 p-4 text-sm">
                <AssetLine asset={asset} />
                <div>
                    <label htmlFor="photo-tray-file" className="block text-sm font-bold text-gray-700">Search photos</label>
                    <TextInput id="photo-tray-file" type="search" autoComplete="off" value={search} onChange={event => setSearch(event.target.value)} className="mt-1 w-full !py-3 !text-base sm:!py-2 sm:!text-sm" placeholder="Search by file name" />
                </div>
            </div>
            <div className="min-h-0 flex-1 overflow-y-auto overscroll-contain p-4">
                {found.length ? <Grid rows={found} onOpen={onChoose} label={row => `Use ${row.name} for ${asset.name}`} /> : <p role="status" className="py-6 text-center text-sm text-gray-500">{free.length ? 'No photo with that file name.' : 'Every photo already has an asset.'}</p>}
            </div>
        </Window>
    );
}

function Grid({ rows, onOpen, label, children }) {
    const [shown, setShown] = useState(PAGE);
    return (
        <>
            <ul className="grid grid-cols-2 gap-3 sm:grid-cols-4 lg:grid-cols-6">
                {rows.slice(0, shown).map(row => (
                    <li key={row.key} className="flex min-w-0 flex-col overflow-hidden rounded-lg border border-gray-200 bg-white">
                        <button type="button" onClick={() => onOpen(row)} aria-label={label(row)} className="block w-full flex-1 text-left hover:bg-indigo-50">
                            <img src={row.url} alt="" draggable={false} className="aspect-square w-full bg-gray-100 object-cover" />
                            <span className="block truncate px-2 pt-1 text-xs text-gray-500" title={row.name}>{row.name}</span>
                            {row.asset && <span className="block px-2 pb-2 text-xs"><AssetLine asset={row.asset} /></span>}
                        </button>
                        {children?.(row)}
                    </li>
                ))}
            </ul>
            {rows.length > shown && <button type="button" onClick={() => setShown(shown + PAGE)} className={`${secondary} mt-3 w-full`}>Show more ({(rows.length - shown).toLocaleString()} left)</button>}
        </>
    );
}

/**
 * Drop or pick many photos, match each to an asset, submit them together.
 * `assets` are all the loaded ones; `free` those that can get a photo now.
 */
export default function PhotoTray({ tray, state, queue, assets, free, loading, active, askConfirm }) {
    const direct = Boolean(usePage().props.auth?.user?.asset_access?.savesOwnPhotos);
    const [openKey, setOpenKey] = useState(null);
    const [filters, setFilters] = useState(NO_FILTER);
    const [over, setOver] = useState(false);
    const [search, setSearch] = useState('');
    const [submitting, setSubmitting] = useState(false);
    const [problem, setProblem] = useState('');
    const input = useRef(null);
    const { rows, adding, refused, repeated } = state;

    const find = useMemo(() => tagFinder(assets), [assets]);
    const freeIds = useMemo(() => new Set(free.map(asset => asset.id)), [free]);
    const knownIds = useMemo(() => new Set(assets.map(asset => asset.id)), [assets]);
    const suggestions = useMemo(() => suggestionsFor(rows, find, id => freeIds.has(id)), [rows, find, freeIds]);
    const matchable = useMemo(() => { const used = new Set(rows.map(row => row.asset?.id)); return free.filter(asset => !used.has(asset.id)); }, [free, rows]);
    // While the list is still loading, an asset that is not in it yet is not a problem.
    const blocked = row => Boolean(row.asset) && !freeIds.has(row.asset.id) && (knownIds.has(row.asset.id) || !loading);

    const unmatched = rows.filter(row => !row.asset);
    const matched = rows.filter(row => row.asset);
    const canSubmit = matched.filter(row => freeIds.has(row.asset.id));
    const toConfirm = unmatched.filter(row => suggestions.get(row.key)?.problem === '');
    const visible = search.trim() ? unmatched.filter(row => matchesWords(row.name, search)) : unmatched;
    const open = rows.find(row => row.key === openKey);

    const add = files => {
        setProblem('');
        navigator.storage?.persist?.().catch(() => {}); // asks the browser not to clear these when it needs room
        tray.add(files);
    };

    // The whole tab takes photos. A drop beside a small box would make the browser leave Purrtal and open the photo.
    const addLatest = useRef(add);
    addLatest.current = add;
    useEffect(() => {
        if (!active) return undefined;
        const hasFiles = event => [...(event.dataTransfer?.types ?? [])].includes('Files');
        const drag = event => { if (hasFiles(event)) { event.preventDefault(); setOver(true); } };
        const leave = event => { if (!event.relatedTarget) setOver(false); };
        const drop = event => { if (!hasFiles(event)) return; event.preventDefault(); setOver(false); addLatest.current(event.dataTransfer.files); };
        window.addEventListener('dragover', drag);
        window.addEventListener('dragleave', leave);
        window.addEventListener('drop', drop);
        return () => { window.removeEventListener('dragover', drag); window.removeEventListener('dragleave', leave); window.removeEventListener('drop', drop); };
    }, [active]);

    /** The next photo without an asset, after this one and then from the start. */
    const nextAfter = key => {
        const at = rows.findIndex(row => row.key === key);
        return [...rows.slice(at + 1), ...rows.slice(0, at)].find(row => !row.asset)?.key ?? null;
    };
    const match = asset => {
        const next = open.asset || !asset ? null : nextAfter(open.key);
        tray.match(open.key, asset);
        setOpenKey(asset ? next : open.key);
    };
    const submit = async () => {
        setProblem('');
        setSubmitting(true);
        try {
            setProblem(await submitMatched(tray, queue, canSubmit));
        } catch {
            setProblem('Some photos could not be handed over. They are still here. Please try again.');
        }
        setSubmitting(false);
    };

    return (
        <section aria-label="Photos to match" className="space-y-4 rounded-xl border border-gray-200 p-4">
            <div className={`rounded-lg border-2 border-dashed px-4 py-4 text-center ${over ? 'border-indigo-500 bg-indigo-50' : 'border-gray-300'}`}>
                <p className="text-sm font-bold text-gray-900">{over ? 'Drop the photos anywhere here' : 'Already have the photos?'}</p>
                <p className="mb-3 mt-1 text-sm text-gray-500"><span className="sm:hidden">Choose them from your gallery</span><span className="hidden sm:inline">Drop them on this page or choose them</span>, then match each one to its asset. Only you see them, on this device, until you submit.</p>
                <button type="button" onClick={() => input.current?.click()} className={secondary}>Choose photos</button>
                <input ref={input} type="file" multiple accept="image/*,.heic,.heif" className="hidden" aria-label="Choose photos" onChange={event => { add([...event.target.files]); event.target.value = ''; }} />
            </div>

            {adding && (
                <div role="status" className="text-sm text-gray-700">
                    <p>Adding photo {Math.min(adding.done + 1, adding.total)} of {adding.total}. Keep Purrtal open until this is done.</p>
                    <div aria-hidden="true" className="mt-1 h-1.5 overflow-hidden rounded-full bg-gray-200"><div className="h-full bg-indigo-600" style={{ width: `${(adding.done / adding.total) * 100}%` }} /></div>
                </div>
            )}
            {!state.kept && <p role="alert" className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900">This device could not store some photos. Match and submit them before you close or refresh this page.</p>}
            {!adding && (refused.length > 0 || repeated > 0) && (
                <div role="status" className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900">
                    {repeated > 0 && <p>{photos(repeated)} already in this list, not added again.</p>}
                    {refused.length > 0 && <><p className="font-bold">{photos(refused.length)} not added</p><ul className="max-h-40 list-disc overflow-y-auto pl-5">{refused.map((text, index) => <li key={index} className="[overflow-wrap:anywhere]">{text}</li>)}</ul></>}
                    <button type="button" onClick={tray.clearNotes} className="min-h-[2.75rem] font-bold underline">Hide this message</button>
                </div>
            )}
            {problem && <p role="alert" className="text-sm font-bold text-red-600">{problem}</p>}

            {matched.length > 0 && (
                <div>
                    <div className="mb-2 flex flex-wrap items-center justify-between gap-2">
                        <h2 className="text-sm font-black text-gray-900">Matched ({matched.length.toLocaleString()})</h2>
                        <button type="button" disabled={submitting || !canSubmit.length} onClick={submit} className={`${primary} w-full sm:w-auto`}>{submitting ? 'Submitting…' : `${direct ? 'Save' : 'Submit'} ${photos(canSubmit.length)}${direct ? ' to the assets' : ' for review'}`}</button>
                    </div>
                    <Grid rows={matched} onOpen={row => setOpenKey(row.key)} label={row => `${row.name}, matched to ${row.asset.name} ${row.asset.asset_tag}. Change`}>
                        {row => blocked(row) && <p className="px-2 pb-2 text-xs font-bold text-amber-800">This asset already has a photo or one waiting. Choose another.</p>}
                    </Grid>
                </div>
            )}

            {unmatched.length > 0 && (
                <div>
                    <div className="mb-2 flex flex-wrap items-center justify-between gap-x-4">
                        <h2 className="text-sm font-black text-gray-900">Unmatched photos ({unmatched.length.toLocaleString()})</h2>
                        <button type="button" onClick={() => askConfirm({ title: `Remove ${photos(unmatched.length)}?`, message: 'They leave this list only. The originals stay where you got them.', confirmText: 'Remove photos', cancelText: 'Keep photos', onConfirm: () => tray.remove(unmatched.map(row => row.key)) })} className="min-h-[2.75rem] text-sm font-bold text-gray-600 underline">Remove all unmatched</button>
                    </div>
                    {toConfirm.length > 0 && (
                        <div className="mb-3 flex flex-wrap items-center justify-between gap-2 rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-2">
                            <p className="text-sm text-indigo-900">{toConfirm.length === 1 ? 'The file name of 1 photo has' : `The file names of ${toConfirm.length.toLocaleString()} photos have`} an asset tag. Check them below.</p>
                            <button type="button" onClick={() => toConfirm.forEach(row => tray.match(row.key, suggestions.get(row.key).asset))} className={secondary}>Confirm {toConfirm.length === 1 ? 'it' : `all ${toConfirm.length.toLocaleString()}`}</button>
                        </div>
                    )}
                    {unmatched.length > 6 && (
                        <div className="mb-3">
                            <label htmlFor="photo-tray-search" className="block text-sm font-bold text-gray-700">Search photos</label>
                            <TextInput id="photo-tray-search" type="search" autoComplete="off" value={search} onChange={event => setSearch(event.target.value)} className="mt-1 w-full !py-3 !text-base sm:!py-2 sm:!text-sm" placeholder="Search by file name" />
                        </div>
                    )}
                    <Grid rows={visible} onOpen={row => setOpenKey(row.key)} label={row => `Match ${row.name} to an asset`}>
                        {row => {
                            const suggestion = suggestions.get(row.key);
                            if (!suggestion) return null;
                            return suggestion.problem
                                ? <p className="px-2 pb-2 text-xs text-amber-800">{suggestion.problem}</p>
                                : <div className="px-2 pb-1 text-xs"><AssetLine asset={suggestion.asset} /><button type="button" onClick={() => tray.match(row.key, suggestion.asset)} className={link}>Confirm</button></div>;
                        }}
                    </Grid>
                    {!visible.length && <p role="status" className="py-4 text-center text-sm text-gray-500">No photo with that file name.</p>}
                </div>
            )}

            {open && (
                <MatchPhoto tray={tray} row={open} suggestion={suggestions.get(open.key)} assets={matchable} filters={filters} onFilter={setFilters} loading={loading} left={unmatched.length} onMatch={match}
                    onSkip={() => setOpenKey(nextAfter(open.key))} onRemove={() => { setOpenKey(open.asset ? null : nextAfter(open.key)); tray.remove([open.key]); }} onClose={() => setOpenKey(null)} />
            )}
        </section>
    );
}
