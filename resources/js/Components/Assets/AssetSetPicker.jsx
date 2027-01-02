import { useState } from 'react';
import AssetPicker from '@/Components/Assets/AssetPicker';
import InputError from '@/Components/InputError';

/** Add Asset forms: put the new asset under a main item, which then decides its holder and place. Without `assets` the server is searched. */
export default function AssetSetPicker({ assets, mainId, errors = {}, onChange }) {
    const [picked, setPicked] = useState(null);
    const main = [picked, ...(assets || [])].find(asset => asset && asset.id === mainId);

    return (
        <div className="rounded-lg border border-indigo-100 bg-indigo-50/40 p-4">
            {main ? (
                <>
                    <p className="text-sm font-bold text-gray-700">Part of a set</p>
                    <div className="mt-1 flex items-center justify-between gap-3 text-sm">
                        <span className="min-w-0 break-words"><span className="font-bold text-gray-900">{main.name}</span> <span className="text-gray-500">{main.asset_tag}</span></span>
                        <button type="button" onClick={() => onChange({ set_main_id: '' })} className="rounded py-1 font-bold text-amber-700 underline underline-offset-2">Remove</button>
                    </div>
                    <p className="mt-2 text-xs text-gray-600">The holder, branch, department and area will be the same as {main.name}. Leave the price empty if it was bought with the set.</p>
                </>
            ) : (
                <AssetPicker
                    label="Part of a set? (Optional)"
                    assets={assets?.filter(asset => !asset.set_main_id)}
                    find={assets ? null : { as: 'main' }}
                    picked={[]}
                    onPick={asset => {
                        setPicked(asset);
                        onChange({
                            set_main_id: asset.id, branch: asset.branch, department: '', area: '',
                            accountability_type: 'individual', user_id: '', user_ids: [], team_leader_id: '', excluded_user_ids: null,
                        });
                    }}
                />
            )}
            <InputError message={errors.set_main_id || errors.asset} className="mt-2" />
        </div>
    );
}
