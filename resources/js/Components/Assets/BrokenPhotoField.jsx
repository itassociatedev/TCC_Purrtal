import { useEffect, useState } from 'react';
import AssetImageSourceButtons from '@/Pages/Admin/AssetImageSourceButtons';

/** The picture an asset needs when it is marked as broken. `reported`: one was already sent and is used when none is added. */
export default function BrokenPhotoField({ tag, file, onChange, error, reported = false }) {
    const [preview, setPreview] = useState(null);
    const [wrongType, setWrongType] = useState(false);
    useEffect(() => {
        if (!file) {
            setPreview(null);
            return undefined;
        }
        const url = URL.createObjectURL(file);
        setPreview(url);
        return () => URL.revokeObjectURL(url);
    }, [file]);
    const choose = next => {
        if (!next) return;
        const allowed = ['image/jpeg', 'image/png', 'image/webp'].includes(next.type);
        setWrongType(!allowed);
        if (allowed) onChange(next);
    };

    return <div className="my-3 rounded-lg border border-gray-200 p-3" role="group" aria-label={`Picture of broken asset ${tag}`}>
        <p className="mb-2 text-sm font-bold text-gray-700">Picture of the broken asset {reported ? '(optional)' : '*'}</p>
        <div className="flex flex-wrap items-center gap-3">
            {preview && <img src={preview} alt="The picture you chose" className="h-20 w-20 rounded-md object-cover" />}
            <AssetImageSourceButtons onSelect={choose} />
            {file && <button type="button" onClick={() => onChange(null)} className="text-xs font-bold text-red-600 hover:underline">Remove</button>}
        </div>
        <p className="mt-2 text-xs text-gray-500">{reported ? 'A picture was already sent and is used unless you add a new one. ' : ''}This becomes the asset's photo until it is repaired. The old photo is kept in the Old Images folder in OneDrive.</p>
        {(wrongType || error) && <p role="alert" className="mt-1 text-xs font-bold text-red-600">{wrongType ? 'Use a JPG, PNG or WebP picture.' : error}</p>}
    </div>;
}
