import { useEffect, useRef, useState } from 'react';
import LineIcon from '@/Components/LineIcon';
import { FirstFew } from '@/Components/Assets/DetailSection';
import { setMembers, setOf } from '@/Utils/assetSets.mjs';

/** The set an asset belongs to, in the asset details windows. Clicking a name opens that asset in the same window. */
export default function AssetSetField({ asset, assets, onOpen, children }) {
    const { main, parts } = setOf(asset, assets);
    const ref = useRef(null);
    const shownId = useRef(asset.id);
    const [cameFrom, setCameFrom] = useState(null);

    // The window stays open, so show its top again for the asset that was just opened.
    useEffect(() => {
        if (shownId.current === asset.id) return;
        shownId.current = asset.id;
        ref.current?.focus({ preventScroll: true });
        ref.current?.scrollIntoView({ block: 'center' });
    }, [asset.id]);

    const others = setMembers(asset, assets).filter(item => item.id !== asset.id);
    if (!others.length && !children && !(asset.set_size > 1)) return null;

    const open = item => { setCameFrom(asset.id); onOpen(item); };

    return (
        <section ref={ref} tabIndex={-1} aria-label="Set" className="mb-6 rounded-lg border border-gray-200 bg-gray-50 p-4 text-sm focus:outline-none">
            {main && cameFrom === main.id && (
                <button type="button" onClick={() => open(main)} className="mb-3 inline-flex min-h-[2.75rem] items-center gap-1 rounded-md border border-gray-300 bg-white px-3 text-xs font-bold text-gray-700 hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 sm:min-h-[2rem]">
                    <LineIcon name="left" className="h-3.5 w-3.5" />
                    Back to {main.name}
                </button>
            )}
            <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
                <h3 className="font-bold text-gray-900">{parts.length ? 'Set includes' : others.length ? 'In a set with' : asset.set_size > 1 ? 'Loading the set…' : 'Not in a set'}</h3>
                {children}
            </div>
            {others.length > 0 && (
                <FirstFew
                    key={asset.id}
                    items={others}
                    limit={6}
                    aria-label="Other assets in this set"
                    listClassName="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-2"
                    renderItem={item => (
                        <li key={item.id}>
                            <button type="button" onClick={() => open(item)} className="flex h-full min-h-[2.75rem] w-full items-center justify-between gap-3 rounded-lg border border-gray-200 bg-white px-3 py-2 text-left hover:border-indigo-300 hover:bg-indigo-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500">
                                <span className="min-w-0">
                                    <span className="block break-words font-semibold text-gray-900">{item.name}</span>
                                    <span className="mt-0.5 block break-words text-xs text-gray-500">{[item.asset_tag, item.model_no].filter(Boolean).join(' · ')}</span>
                                </span>
                                <span className="flex shrink-0 flex-col items-end gap-1 text-xs font-bold">
                                    {item.id === asset.set_main_id && <span className="text-indigo-700">Main item</span>}
                                    {item.condition && item.condition !== 'Good' && <span className="rounded-full border border-red-200 bg-red-50 px-2 py-0.5 text-red-700">{item.condition}</span>}
                                </span>
                            </button>
                        </li>
                    )}
                />
            )}
        </section>
    );
}
