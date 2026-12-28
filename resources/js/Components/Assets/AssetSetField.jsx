import { useEffect, useRef, useState } from 'react';
import LineIcon from '@/Components/LineIcon';
import { setItemLabel, setOf } from '@/Utils/assetSets.mjs';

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

    if (!main && !parts.length && !children) return null;

    const open = item => { setCameFrom(asset.id); onOpen(item); };
    const link = item => (
        <>
            <button type="button" onClick={() => open(item)} className="break-words rounded py-1 text-right font-bold text-indigo-700 underline underline-offset-2 hover:text-indigo-900 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500">
                {setItemLabel(item, parts)}
            </button>
            {item.condition && item.condition !== 'Good' && <span className="ml-2 rounded-full border border-red-200 bg-red-50 px-2 py-0.5 text-[10px] font-bold text-red-700">{item.condition}</span>}
        </>
    );

    return (
        <div ref={ref} tabIndex={-1} className="mb-6 rounded-lg border border-indigo-100 bg-indigo-50/50 p-4 text-xs focus:outline-none">
            {main && cameFrom === main.id && (
                <button type="button" onClick={() => open(main)} className="mb-3 inline-flex items-center gap-1 rounded-md border border-gray-300 bg-white px-3 py-1.5 font-bold text-gray-700 hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500">
                    <LineIcon name="left" className="h-3.5 w-3.5" />
                    Back to {main.name}
                </button>
            )}
            {(main || parts.length > 0) && <div className="flex items-start justify-between gap-4">
                <span className="shrink-0 py-1 font-bold text-gray-500">{main ? 'Part of:' : 'Set includes:'}</span>
                <span className="min-w-0 text-right">{link(main || parts[0])}</span>
            </div>}
            {!main && parts.length > 1 && (
                <details key={asset.id} className="group">
                    <summary className="ml-auto w-fit cursor-pointer list-none rounded py-1 font-bold text-indigo-700 underline underline-offset-2 [&::-webkit-details-marker]:hidden">
                        <span className="group-open:hidden">See {parts.length - 1} more</span>
                        <span className="hidden group-open:inline">See less</span>
                    </summary>
                    <ul aria-label="Also in this set" className="mt-1 max-h-48 space-y-1 overflow-y-auto pr-1 text-right">
                        {parts.slice(1).map(item => <li key={item.id}>{link(item)}</li>)}
                    </ul>
                </details>
            )}
            {children}
        </div>
    );
}
