import { useEffect, useId, useMemo, useState } from 'react';
import TextInput from '@/Components/TextInput';

const SHOWN = 20;

const NOTHING = { text: '', rows: [], total: 0 };

/** The matches from the server, for a page that does not hold every asset. find: see AssetController::pick, or null. */
function useFound(find, text) {
    const [found, setFound] = useState(NOTHING);
    const [failed, setFailed] = useState(false);
    const [attempt, setAttempt] = useState(0);
    const asked = find && text ? JSON.stringify({ ...find, search: text }) : '';
    useEffect(() => {
        setFailed(false);
        if (!asked) { setFound(NOTHING); return undefined; }
        const stop = new AbortController();
        const timer = setTimeout(() => {
            window.axios.get(route('admin.assets.pick'), { params: JSON.parse(asked), signal: stop.signal })
                .then(({ data }) => setFound({ ...data, text: asked }))
                .catch(() => { if (!stop.signal.aborted) setFailed(true); });
        }, 300);
        return () => { clearTimeout(timer); stop.abort(); };
    }, [asked, attempt]);
    return { ...found, busy: asked !== found.text && !failed, failed, retry: () => setAttempt(number => number + 1) };
}

/**
 * Search assets by name or tag and pick from the matches. The picked ones stay visible while searching for more.
 * assets: all that can be picked, or find: what to ask the server for.
 */
export default function AssetPicker({ label, assets = [], find = null, picked, onPick, multiple = false }) {
    const id = useId();
    const [search, setSearch] = useState('');
    const words = search.trim().toLowerCase().split(/\s+/).filter(Boolean);
    const matches = useMemo(
        () => (words.length && !find ? assets.filter(asset => words.every(word => `${asset.name} ${asset.asset_tag}`.toLowerCase().includes(word))) : []),
        [assets, search],
    );
    const found = useFound(find, words.join(' '));
    const [seen, setSeen] = useState([]); // picked from the server's answers, which the next search replaces
    const chosen = (find ? seen : assets).filter(asset => picked.includes(asset.id));
    const rows = [...chosen, ...(find ? found.rows : matches).filter(asset => !picked.includes(asset.id)).slice(0, SHOWN)];
    const total = find ? found.total : matches.length;
    const pick = asset => { setSeen(before => [...before.filter(item => item.id !== asset.id), asset]); onPick(asset); };

    return (
        <div>
            <label htmlFor={id} className="block text-sm font-bold text-gray-700">{label}</label>
            <TextInput id={id} type="search" autoComplete="off" className="mt-1 w-full text-sm" value={search} onChange={event => setSearch(event.target.value)}
                onKeyDown={event => { if (event.key === 'Enter') event.preventDefault(); }} placeholder="Search by name or tag" />
            {rows.length > 0 && (
                <div className="mt-2 max-h-56 overflow-y-auto rounded-lg border border-gray-200 bg-white">
                    {rows.map(asset => (
                        <label key={asset.id} className="flex cursor-pointer items-center gap-3 border-b border-gray-100 px-3 py-2.5 last:border-0">
                            <input type={multiple ? 'checkbox' : 'radio'} name={id} checked={picked.includes(asset.id)} onChange={() => pick(asset)} className="text-indigo-600 focus:ring-indigo-500" />
                            <span className="min-w-0 break-words text-sm"><span className="font-bold text-gray-900">{asset.name}</span> <span className="text-gray-500">{asset.asset_tag}</span></span>
                        </label>
                    ))}
                </div>
            )}
            {words.length > 0 && <p role="status" className="mt-1 text-xs text-gray-500">{find && found.failed
                ? <>The search did not reach the server. <button type="button" onClick={found.retry} className="font-semibold underline">Try again</button></>
                : find && found.busy ? 'Searching…' : total > SHOWN ? `${total.toLocaleString()} matches. Type more to narrow them down.` : total ? '' : 'No matching asset.'}</p>}
        </div>
    );
}
