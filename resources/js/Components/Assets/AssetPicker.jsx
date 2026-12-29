import { useId, useMemo, useState } from 'react';
import TextInput from '@/Components/TextInput';

const SHOWN = 20;

/** Search assets by name or tag and pick from the matches. The picked ones stay visible while searching for more. */
export default function AssetPicker({ label, assets, picked, onPick, multiple = false }) {
    const id = useId();
    const [search, setSearch] = useState('');
    const words = search.trim().toLowerCase().split(/\s+/).filter(Boolean);
    const matches = useMemo(
        () => (words.length ? assets.filter(asset => words.every(word => `${asset.name} ${asset.asset_tag}`.toLowerCase().includes(word))) : []),
        [assets, search],
    );
    const chosen = assets.filter(asset => picked.includes(asset.id));
    const rows = [...chosen, ...matches.filter(asset => !picked.includes(asset.id)).slice(0, SHOWN)];

    return (
        <div>
            <label htmlFor={id} className="block text-sm font-bold text-gray-700">{label}</label>
            <TextInput id={id} type="search" autoComplete="off" className="mt-1 w-full text-sm" value={search} onChange={event => setSearch(event.target.value)}
                onKeyDown={event => { if (event.key === 'Enter') event.preventDefault(); }} placeholder="Search by name or tag" />
            {rows.length > 0 && (
                <div className="mt-2 max-h-56 overflow-y-auto rounded-lg border border-gray-200 bg-white">
                    {rows.map(asset => (
                        <label key={asset.id} className="flex cursor-pointer items-center gap-3 border-b border-gray-100 px-3 py-2.5 last:border-0">
                            <input type={multiple ? 'checkbox' : 'radio'} name={id} checked={picked.includes(asset.id)} onChange={() => onPick(asset)} className="text-indigo-600 focus:ring-indigo-500" />
                            <span className="min-w-0 break-words text-sm"><span className="font-bold text-gray-900">{asset.name}</span> <span className="text-gray-500">{asset.asset_tag}</span></span>
                        </label>
                    ))}
                </div>
            )}
            {words.length > 0 && <p role="status" className="mt-1 text-xs text-gray-500">{matches.length > SHOWN ? `${matches.length} matches. Type more to narrow them down.` : matches.length ? '' : 'No matching asset.'}</p>}
        </div>
    );
}
