import React, { useState } from 'react';
import AssetPicker from '@/Components/Assets/AssetPicker';
import InputError from '@/Components/InputError';
import { setItemLabel, setOf } from '@/Utils/assetSets.mjs';
import { savedAccountability } from '@/Pages/Admin/AssetEditAccountabilityFields';

/** Set fields of a freshly opened edit form. The set is only saved when changes_set is true. */
export const savedSet = asset => ({ changes_set: false, set_main_id: asset?.set_main_id || '' });

const linkClass = 'rounded py-1 text-sm font-bold underline underline-offset-2';

/** Part of a set, on the Edit Asset form. `assets`: the set the asset is in now. The main item decides the holder and place, so the form hides those fields while one is chosen. */
export default function AssetEditSetFields({ asset, assets, data, errors = {}, canAssign, onChange }) {
    const { parts } = setOf(asset, assets);
    const [picked, setPicked] = useState(null);
    const loading = asset?.set_size > 1 && assets.length < 2; // the list does not hold the whole set
    const isMain = parts.length > 0 || (loading && !asset.set_main_id);
    const nameOf = id => [...assets, picked].find(item => item && item.id === Number(id));
    const main = nameOf(data.set_main_id);
    const savedMain = nameOf(asset?.set_main_id);
    const leaving = Boolean(asset?.set_main_id) && !data.set_main_id;

    // Back to what is saved, so nothing typed in between moves an asset away from its main item.
    const keepSaved = () => onChange({ ...savedSet(asset), ...savedAccountability(asset), branch: asset.branch, department: asset.department || '', area: asset.area || '' });
    const choose = item => { setPicked(item); if (item.id === asset.set_main_id) keepSaved(); else onChange({ changes_set: true, set_main_id: item.id, ...savedAccountability(asset) }); };

    return (
        <div className="rounded-lg border border-indigo-100 bg-indigo-50/40 p-4">
            {isMain ? (
                <>
                    <p className="text-sm font-bold text-gray-700">Main item of a set</p>
                    <p className="mt-1 break-words text-sm text-gray-900">{loading ? 'Loading the set…' : parts.map(part => setItemLabel(part, parts)).join(', ')}</p>
                    <p className="mt-2 text-xs text-gray-600">These assets follow this one's holder, branch, department and area.</p>
                </>
            ) : data.set_main_id ? (
                <>
                    <p className="text-sm font-bold text-gray-700">Part of a set</p>
                    <div className="mt-1 flex items-center justify-between gap-3 text-sm">
                        <span className="min-w-0 break-words">{main ? <><span className="font-bold text-gray-900">{main.name}</span> <span className="text-gray-500">{main.asset_tag}</span></> : loading ? 'Loading the set…' : 'A main item you cannot open'}</span>
                        {canAssign && <button type="button" onClick={() => onChange({ changes_set: Boolean(asset.set_main_id), set_main_id: '' })} className={`${linkClass} text-amber-700`}>Remove</button>}
                    </div>
                    <p className="mt-2 text-xs text-gray-600">
                        The holder, branch, department and area are the same as {main?.name || 'the main item'}
                        {main?.assigned_personnel ? <>: <span className="font-bold">{main.assigned_personnel}</span>{main.accountability_type === 'shared' ? ' (shared)' : ''}</> : ''}. To change them, edit the main item or remove this asset from the set.
                    </p>
                </>
            ) : canAssign ? (
                <>
                    <AssetPicker
                        label="Part of a set? (Optional)"
                        find={{ as: 'main', branch: data.branch || '', except: asset?.id }}
                        picked={[]}
                        onPick={choose}
                    />
                    {leaving
                        ? <p className="mt-2 text-xs text-gray-600">Saving takes this asset out of the set of {savedMain?.name || 'its main item'}. <button type="button" onClick={keepSaved} className={`${linkClass} !text-xs text-indigo-700`}>Keep it in the set</button></p>
                        : <p className="mt-2 text-xs text-gray-600">Search for the main item, such as the PC a monitor belongs to. It must be in the same branch.</p>}
                </>
            ) : <p className="text-sm text-gray-700"><span className="font-bold">Part of a set:</span> no</p>}
            <InputError message={errors.set_main_id} className="mt-2" />
        </div>
    );
}
