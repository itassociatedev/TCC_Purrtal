import { useState } from 'react';
import PhotoViewer from '@/Components/Assets/PhotoViewer';
import { LoadingImage } from '@/Components/Assets/Loading';

/** The photo at the top of an asset's details, which opens the large view. The box keeps its height while the photo loads, so the text below stays still.
 * className styles the outside of the box, imageClassName its height. */
export default function AssetPhoto({ src, fullSrc, name, tag, className = '', imageClassName = 'h-56' }) {
    const [failed, setFailed] = useState(false);
    const [large, setLarge] = useState(false);

    if (failed) {
        return (
            <p role="status" className={`flex flex-wrap items-center justify-between gap-3 rounded-lg border border-gray-200 bg-gray-50 px-4 py-3 text-sm text-gray-600 ${className}`}>
                The photo did not load.
                <button type="button" onClick={() => setFailed(false)} className="rounded-md border border-gray-300 bg-white px-3 py-1.5 text-xs font-bold text-gray-700 hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500">Try again</button>
            </p>
        );
    }

    return (
        <>
            <button type="button" onClick={() => setLarge(true)} aria-label={`View the photo of ${name} larger`} className={`relative block w-full cursor-zoom-in rounded-lg focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 focus-visible:ring-offset-2 ${className}`}>
                <LoadingImage src={src} alt={`Photo of ${name}`} onError={() => setFailed(true)} className={`w-full rounded-lg border border-gray-200 bg-gray-50 object-contain ${imageClassName}`} />
                <span aria-hidden="true" className="absolute bottom-2 right-2 rounded-md bg-black/60 p-1.5 text-white">
                    <svg className="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M15 3h6v6M9 21H3v-6M21 3l-7 7M3 21l7-7" /></svg>
                </span>
            </button>
            <PhotoViewer photo={large ? { src, fullSrc, name, tag } : null} onClose={() => setLarge(false)} />
        </>
    );
}
