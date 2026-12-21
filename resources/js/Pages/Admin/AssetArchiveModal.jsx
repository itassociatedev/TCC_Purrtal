import React, { useEffect, useMemo, useState } from 'react';
import { router } from '@inertiajs/react';
import Modal from '@/Components/Modal';
import SecondaryButton from '@/Components/SecondaryButton';
import AssetImageSourceButtons from '@/Pages/Admin/AssetImageSourceButtons';

const MAX_BYTES = 10 * 1024 * 1024;
const ALLOWED = ['image/jpeg', 'image/png', 'image/webp'];

/**
 * Archive one or several assets. Every asset needs a photo of the broken item (camera or gallery),
 * and the user confirms before anything is sent. Requests from users who need approval are queued
 * by the server; the message says so.
 */
export default function AssetArchiveModal({ show, assets: incomingAssets = [], needsApproval = false, onClose, onArchived }) {
    // Keep the last assets while the dialog fades out, so it never flashes "0 assets".
    const [assets, setAssets] = useState(incomingAssets);
    useEffect(() => {
        if (incomingAssets.length > 0) setAssets(incomingAssets);
    }, [incomingAssets]);
    const [photos, setPhotos] = useState({});
    const [errors, setErrors] = useState({});
    const [confirming, setConfirming] = useState(false);
    const [processing, setProcessing] = useState(false);

    useEffect(() => {
        if (show) {
            setPhotos({});
            setErrors({});
            setConfirming(false);
            setProcessing(false);
        }
    }, [show]);

    const previews = useMemo(() => Object.fromEntries(
        Object.entries(photos).map(([id, file]) => [id, file ? URL.createObjectURL(file) : null])
    ), [photos]);
    useEffect(() => () => Object.values(previews).forEach(url => url && URL.revokeObjectURL(url)), [previews]);

    const choose = (id, file) => {
        if (!file) return;
        if (!ALLOWED.includes(file.type)) {
            setErrors(previous => ({ ...previous, [id]: 'Use a JPG, PNG or WebP photo.' }));
            return;
        }
        if (file.size > MAX_BYTES) {
            setErrors(previous => ({ ...previous, [id]: 'The photo must be 10 MB or smaller.' }));
            return;
        }
        setErrors(previous => ({ ...previous, [id]: null }));
        setPhotos(previous => ({ ...previous, [id]: file }));
    };

    const missing = assets.filter(asset => !photos[asset.id]);
    const single = assets.length === 1;

    const submit = () => {
        if (missing.length > 0 || processing) return;
        const options = {
            forceFormData: true,
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onFinish: () => setProcessing(false),
            onSuccess: () => { onArchived?.(); onClose(); },
            onError: serverErrors => {
                setConfirming(false);
                setErrors(previous => ({ ...previous, _server: Object.values(serverErrors || {}).join(' ') || 'The archive could not be saved.' }));
            },
        };

        if (single) {
            router.post(route('admin.assets.archive', assets[0].id), { proof_photo: photos[assets[0].id] }, options);
        } else {
            router.post(route('admin.assets.bulk-archive'), {
                ids: assets.map(asset => asset.id),
                proof_photos: Object.fromEntries(assets.map(asset => [asset.id, photos[asset.id]])),
            }, options);
        }
    };

    return (
        <Modal show={show} onClose={processing ? () => {} : onClose} maxWidth="2xl">
            <div className="p-6">
                <h2 className="text-lg font-black uppercase tracking-wider text-gray-900">
                    {needsApproval ? 'Request archive' : 'Archive'} {single ? 'asset' : `${assets.length} assets`}
                </h2>
                <p className="mt-2 text-sm text-gray-600">
                    Assets are never deleted. An archived asset leaves the list but keeps its tag and history and can be restored.
                    Add a photo of each broken asset{needsApproval ? '; the IT Supervisor or EVP will see it with your request.' : '.'}
                </p>

                <div className="mt-4 max-h-[50vh] space-y-3 overflow-y-auto pr-1">
                    {assets.map(asset => (
                        <div key={asset.id} className="flex flex-col gap-3 rounded-lg border border-gray-200 p-3 sm:flex-row sm:items-center">
                            <div className="min-w-0 flex-1">
                                <div className="break-words font-bold text-gray-900">{asset.name}</div>
                                <div className="font-mono text-xs text-gray-500">{asset.asset_tag}</div>
                                {errors[asset.id] && <div className="mt-1 text-xs font-bold text-red-600">{errors[asset.id]}</div>}
                            </div>
                            {previews[asset.id] && (
                                <img src={previews[asset.id]} alt={`Photo of ${asset.name}`} className="h-16 w-16 rounded object-cover" />
                            )}
                            <AssetImageSourceButtons onSelect={file => choose(asset.id, file)} />
                        </div>
                    ))}
                </div>

                {errors._server && <p className="mt-3 text-sm font-bold text-red-600">{errors._server}</p>}

                {confirming ? (
                    <div className="mt-6 rounded-lg border border-amber-200 bg-amber-50 p-4">
                        <p className="text-sm font-bold text-amber-900">
                            Are you sure? {needsApproval
                                ? `This sends ${single ? 'an archive request' : `${assets.length} archive requests`} for approval.`
                                : `${single ? 'This asset' : `These ${assets.length} assets`} will move to Archived Assets.`}
                        </p>
                        <div className="mt-4 flex justify-end gap-3">
                            <SecondaryButton type="button" onClick={() => setConfirming(false)} disabled={processing}>Back</SecondaryButton>
                            <button type="button" onClick={submit} disabled={processing} className="inline-flex items-center rounded-md bg-amber-600 px-4 py-2 text-xs font-black uppercase tracking-wider text-white hover:bg-amber-700 disabled:opacity-50">
                                {processing ? 'Sending…' : (needsApproval ? 'Yes, send request' : 'Yes, archive')}
                            </button>
                        </div>
                    </div>
                ) : (
                    <div className="mt-6 flex items-center justify-end gap-3">
                        {missing.length > 0 && <span className="mr-auto text-xs font-bold text-gray-500">{missing.length} photo(s) still needed</span>}
                        <SecondaryButton type="button" onClick={onClose}>Cancel</SecondaryButton>
                        <button type="button" onClick={() => setConfirming(true)} disabled={missing.length > 0} className="inline-flex items-center rounded-md bg-amber-600 px-4 py-2 text-xs font-black uppercase tracking-wider text-white hover:bg-amber-700 disabled:cursor-not-allowed disabled:opacity-50">
                            {needsApproval ? 'Request archive' : 'Archive'}
                        </button>
                    </div>
                )}
            </div>
        </Modal>
    );
}
