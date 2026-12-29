import { useEffect, useState } from 'react';
import axios from 'axios';
import AssetImageSourceButtons from '@/Pages/Admin/AssetImageSourceButtons';

const button = 'min-h-[3rem] rounded-md px-4 py-3 text-sm font-bold disabled:opacity-50';

/** Adds or replaces the photo right after a scan; the new one takes the place of the current one (children). The save repeats by itself when the connection drops (Utils/connection.mjs). */
export default function QrPhotoUpload({ assetId, waiting, name, hasPhoto, children }) {
    const [shot, setShot] = useState(null); // { file, url }
    const [sending, setSending] = useState(false);
    const [done, setDone] = useState('');
    const [problem, setProblem] = useState('');

    useEffect(() => () => { if (shot) URL.revokeObjectURL(shot.url); }, [shot]);

    const choose = file => {
        setProblem('');
        if (file) setShot({ file, url: URL.createObjectURL(file) });
    };
    const send = async () => {
        setSending(true);
        setProblem('');
        const form = new FormData();
        form.append('asset_id', assetId);
        form.append('photo', shot.file);
        try {
            const { data } = await axios.post(route('asset-photos.submit'), form, { headers: { Accept: 'application/json' } });
            setDone(data.message);
        } catch (error) {
            const { data } = error.response ?? {};
            setProblem(Object.values(data?.errors ?? {}).flat()[0] || data?.message || 'The photo was not sent. Check your connection and try again.');
        }
        setSending(false);
    };

    if (waiting) return <>{children}<p className="text-sm font-semibold text-amber-700">A photo is waiting for IT review.</p></>;

    return (
        <section aria-label="Upload a photo" className="space-y-3">
            {shot ? <img src={shot.url} alt={`New photo of ${name}`} className="aspect-[4/3] w-full rounded-lg border border-gray-200 bg-gray-50 object-contain" /> : children}
            {problem && <p role="alert" className="text-sm font-bold text-red-600">{problem}</p>}
            {done ? <p role="status" className="text-sm font-bold text-emerald-700">{done}</p> : shot ? (
                <div className="grid grid-cols-2 gap-2">
                    <button type="button" disabled={sending} onClick={() => setShot(null)} className={`${button} border border-gray-300 bg-white text-gray-700 hover:bg-gray-50`}>Choose another</button>
                    <button type="button" disabled={sending} onClick={send} className={`${button} bg-indigo-600 text-white hover:bg-indigo-700`}>{sending ? 'Uploading…' : 'Upload photo'}</button>
                </div>
            ) : (
                <>
                    <h2 className="text-sm font-bold text-gray-900">{hasPhoto ? 'Replace the photo' : 'Upload a photo'}</h2>
                    <AssetImageSourceButtons onSelect={choose} />
                </>
            )}
        </section>
    );
}
