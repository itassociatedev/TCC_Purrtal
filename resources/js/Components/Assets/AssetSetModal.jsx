import { useRef } from 'react';
import Modal from '@/Components/Modal';
import SecondaryButton from '@/Components/SecondaryButton';
import { LoadingRows } from '@/Components/Assets/Loading';
import { setMembers } from '@/Utils/assetSets.mjs';

/** Shown only on an asset that is in a set. Opens the window below. */
export function SetButton({ asset, size, onOpen, className = '' }) {
    if (!size) return null;

    return (
        <button type="button" onClick={() => onOpen(asset)} aria-label={`See the set of ${asset.name}, ${size} ${size === 1 ? 'item' : 'items'}`} className={`tap-link shrink-0 whitespace-nowrap rounded-full border border-indigo-200 bg-indigo-50 px-2.5 py-0.5 text-xs font-bold text-indigo-700 hover:bg-indigo-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 ${className}`}>
            Set ({size})
        </button>
    );
}

/** Every asset of one set, main item first. Choosing one opens its details. */
export default function AssetSetModal({ asset, assets, onClose, onOpen }) {
    // Keeps the list in place while the window fades out.
    const shown = useRef(null);
    if (asset) shown.current = asset;
    const current = shown.current;
    const items = current ? setMembers(current, assets) : [];
    const loading = current?.set_size > 1 && items.length < 2;

    return (
        <Modal show={Boolean(asset)} onClose={onClose} maxWidth="lg">
            <div className="p-6">
                <h2 className="text-xl font-black text-gray-900">Assets in this set ({loading ? current.set_size : items.length})</h2>
                <p className="mt-1 text-sm text-gray-600">Choose an asset to see its details.</p>
                {loading && <LoadingRows rows={current.set_size} label="Loading the set…" className="mt-4" />}
                <ul hidden={loading} className="mt-4 max-h-[60vh] space-y-2 overflow-y-auto">
                    {items.map(item => (
                        <li key={item.id}>
                            <button type="button" onClick={() => onOpen(item)} className={`flex min-h-[44px] w-full items-center justify-between gap-3 rounded-lg border px-3 py-2.5 text-left hover:border-indigo-300 hover:bg-indigo-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-indigo-500 ${item.id === current.id ? 'border-indigo-200 bg-indigo-50' : 'border-gray-200'}`}>
                                <span className="min-w-0">
                                    <span className="block break-words text-sm font-bold text-gray-900">{item.name}</span>
                                    <span className="mt-0.5 block break-words text-xs text-gray-600">{[item.asset_tag, item.model_no, item.condition].filter(Boolean).join(' · ')}</span>
                                </span>
                                {!item.set_main_id && <span className="shrink-0 text-xs font-bold text-indigo-700">Main item</span>}
                            </button>
                        </li>
                    ))}
                </ul>
                <div className="mt-6 flex justify-end"><SecondaryButton type="button" onClick={onClose}>Close</SecondaryButton></div>
            </div>
        </Modal>
    );
}
