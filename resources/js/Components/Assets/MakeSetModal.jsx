import { useEffect } from 'react';
import { useForm } from '@inertiajs/react';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import { applying } from '@/Utils/applying';

/** Choose which of the ticked assets is the main item. The others go under it. */
export default function MakeSetModal({ show, assets, allAssets, needsApproval, onClose, onSaved }) {
    const form = useForm({ main_id: null });
    const isMain = id => allAssets.some(item => item.set_main_id === id);

    useEffect(() => {
        if (!show) return;
        form.clearErrors();
        // Adding to an existing set: its main item is already known.
        form.setData('main_id', assets.find(asset => isMain(asset.id))?.id ?? null);
    }, [show]);

    const submit = event => {
        event.preventDefault();
        if (!form.data.main_id) {
            form.setError('main_id', 'Choose the main item first.');
            return;
        }
        form.transform(data => ({ ...data, ids: assets.map(asset => asset.id).filter(id => id !== data.main_id) }));
        form.post(route('admin.assets.set'), { ...applying(), onSuccess: () => onSaved(assets.map(asset => asset.id)) });
    };

    // Out of the way while it saves. If that fails, it comes back with the choice still in it.
    return (
        <Modal show={show && !form.processing} onClose={onClose} maxWidth="lg">
            <form onSubmit={submit} className="p-6">
                <h2 className="text-xl font-black text-gray-900">Make a set</h2>
                <fieldset className="mt-4">
                    <legend className="text-sm text-gray-700">Which one is the main item? For a computer set, choose the PC tower.</legend>
                    <div className="mt-3 max-h-72 space-y-2 overflow-y-auto">
                        {assets.map(asset => (
                            <label key={asset.id} className={`flex cursor-pointer items-center gap-3 rounded-lg border px-3 py-2.5 ${form.data.main_id === asset.id ? 'border-indigo-200 bg-indigo-50' : 'border-gray-200'}`}>
                                <input type="radio" name="main_id" checked={form.data.main_id === asset.id} onChange={() => { form.clearErrors(); form.setData('main_id', asset.id); }} className="text-indigo-600 focus:ring-indigo-500" />
                                <span className="min-w-0 text-sm"><span className="font-bold text-gray-900">{asset.name}</span> <span className="text-gray-500">{asset.asset_tag}</span></span>
                            </label>
                        ))}
                    </div>
                </fieldset>
                <p className="mt-4 text-sm text-gray-600">The others get the same holder, department and area as the main item. Put the price of the whole set on the main item.</p>
                {Object.keys(form.errors).length > 0 && <p role="alert" className="mt-3 text-sm text-red-600">{Object.values(form.errors)[0]}</p>}
                <div className="mt-6 flex justify-end gap-3">
                    <SecondaryButton type="button" onClick={onClose}>Cancel</SecondaryButton>
                    <PrimaryButton type="submit" disabled={form.processing}>{needsApproval ? 'Request set' : 'Save set'}</PrimaryButton>
                </div>
            </form>
        </Modal>
    );
}
