import { useState } from 'react';
import { useForm } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import AssetPicker from '@/Components/Assets/AssetPicker';
import { applying } from '@/Utils/applying';
import { canJoin } from '@/Utils/assetSets.mjs';

/** Inside the details window of a main item: find assets and put them under it. */
export default function AddToSet({ main, assets, needsApproval }) {
    const [open, setOpen] = useState(false);
    const form = useForm({ ids: [] });
    const close = () => { setOpen(false); form.reset(); form.clearErrors(); };
    const toggle = asset => form.setData('ids', form.data.ids.includes(asset.id) ? form.data.ids.filter(id => id !== asset.id) : [...form.data.ids, asset.id]);
    const save = () => {
        form.transform(data => ({ ...data, main_id: main.id }));
        form.post(route('admin.assets.set'), { ...applying(), onSuccess: close });
    };

    if (!open) {
        return (
            <button type="button" onClick={() => setOpen(true)} className="inline-flex min-h-[2.75rem] items-center rounded-md border border-gray-300 bg-white px-3 text-xs font-bold text-gray-700 hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 sm:min-h-[2rem]">
                Add assets to this set
            </button>
        );
    }

    return (
        <div className="w-full border-t border-gray-200 pt-3 text-xs">
            <AssetPicker multiple label={`Which assets go under ${main.name}?`} assets={canJoin(main, assets)} picked={form.data.ids} onPick={toggle} />
            <p className="mt-2 text-gray-600">They get the same holder, department and area as {main.name}.</p>
            {Object.keys(form.errors).length > 0 && <p role="alert" className="mt-2 text-red-600">{Object.values(form.errors)[0]}</p>}
            <div className="mt-3 flex justify-end gap-3">
                <SecondaryButton type="button" onClick={close}>Cancel</SecondaryButton>
                <PrimaryButton type="button" className="text-xs" onClick={save} disabled={form.processing || !form.data.ids.length}>
                    {needsApproval ? 'Request' : 'Add'} {form.data.ids.length || ''} {form.data.ids.length === 1 ? 'asset' : 'assets'}
                </PrimaryButton>
            </div>
        </div>
    );
}
