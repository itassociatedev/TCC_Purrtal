import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import Modal from '@/Components/Modal';

/**
 * The one large photo view of the asset pages. photo: { src, fullSrc, name, tag }, or null when closed.
 * src is a size the page already shows, fullSrc the full photo (leave it out when there is only one size).
 * When it opens from a window, put it inside that window, so Escape closes only the photo.
 */
export default function PhotoViewer({ photo, onClose }) {
    // Kept while the window fades out, so it does not go blank first.
    const last = useRef(photo);
    if (photo) last.current = photo;

    // React passes clicks and keys on to the row or window this sits in, which would fold or close it too.
    const closeOnEscape = event => {
        event.stopPropagation();
        if (event.key === 'Escape') onClose();
    };

    return (
        <div className="contents" onClick={event => event.stopPropagation()} onKeyDown={closeOnEscape}>
            <Modal show={Boolean(photo)} onClose={onClose} maxWidth="7xl" layer="z-[70]">
                {last.current && <LargePhoto {...last.current} onClose={onClose} />}
            </Modal>
        </div>
    );
}

/** A small photo that opens the large view. className styles the small photo. */
export function PhotoButton({ src, fullSrc, name, tag, className }) {
    const [open, setOpen] = useState(false);

    return (
        <>
            <button type="button" aria-label={`View the photo of ${name} larger`} onClick={() => setOpen(true)} className="block max-w-full cursor-zoom-in rounded-lg focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500">
                <img loading="lazy" src={src} alt={`Photo of ${name}`} className={className} />
            </button>
            <PhotoViewer photo={open ? { src, fullSrc, name, tag } : null} onClose={() => setOpen(false)} />
        </>
    );
}

/** Shows the photo that is already on the device at once, and the full one over it when it is in. If that one fails, the first stays.
 * Clicking zooms in on that spot, because a wide photo on an upright phone is hardly larger here than on the page. */
function LargePhoto({ src, fullSrc = src, name, tag, onClose }) {
    const [sharp, setSharp] = useState(false);
    const [zoomedAt, setZoomedAt] = useState(null);
    const area = useRef(null);

    // The window around it stops touch and wheel moves when it cannot scroll itself. This area must still scroll and pinch.
    useEffect(() => {
        const element = area.current;
        const keep = event => event.stopPropagation();
        const moves = ['touchmove', 'wheel'];
        moves.forEach(move => element.addEventListener(move, keep, { passive: true }));
        return () => moves.forEach(move => element.removeEventListener(move, keep));
    }, []);

    useLayoutEffect(() => {
        if (!zoomedAt) return;
        const { scrollWidth, scrollHeight, clientWidth, clientHeight } = area.current;
        area.current.scrollTo(zoomedAt.x * scrollWidth - clientWidth / 2, zoomedAt.y * scrollHeight - clientHeight / 2);
    }, [zoomedAt]);

    const toggleZoom = event => {
        if (zoomedAt) return setZoomedAt(null);
        const box = event.currentTarget.getBoundingClientRect();
        // A click made with the keyboard has no position, so zoom in on the middle.
        setZoomedAt(event.detail ? { x: (event.clientX - box.left) / box.width, y: (event.clientY - box.top) / box.height } : { x: 0.5, y: 0.5 });
    };

    return (
        <div className="bg-black">
            <div className="flex items-center justify-between gap-4 py-2 pl-5 pr-2 text-white">
                <div className="min-w-0">
                    <h2 className="truncate text-sm font-bold">{name}</h2>
                    {tag && <p className="mt-0.5 font-mono text-xs text-gray-400">{tag}</p>}
                </div>
                <button type="button" onClick={onClose} aria-label="Close the larger photo" className="flex h-11 w-11 shrink-0 items-center justify-center rounded-full text-gray-300 hover:bg-white/10 hover:text-white focus:outline-none focus-visible:ring-2 focus-visible:ring-white">
                    <svg className="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="m6 6 12 12M18 6 6 18" /></svg>
                </button>
            </div>
            <div ref={area} className="h-[calc(100dvh-8rem)] overflow-auto overscroll-contain">
                <button type="button" onClick={toggleZoom} aria-label={zoomedAt ? 'Zoom out' : 'Zoom in'} className={`relative block focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-white ${zoomedAt ? 'h-[250%] w-[250%] cursor-zoom-out' : 'h-full w-full cursor-zoom-in'}`}>
                    <img src={src} alt={`Photo of ${name}`} className="absolute inset-0 h-full w-full object-contain" />
                    {fullSrc !== src && <img src={fullSrc} alt="" onLoad={() => setSharp(true)} className={`absolute inset-0 h-full w-full object-contain ${sharp ? '' : 'invisible'}`} />}
                </button>
            </div>
        </div>
    );
}
