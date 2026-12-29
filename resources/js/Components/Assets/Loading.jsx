import { useEffect, useState } from 'react';
import { router } from '@inertiajs/react';

const ASSET_PAGE = /\/(my-assets|assets|asset-entry|asset-photo-review)(\/|$)/;

/** Gray rows in the place of a list that is still on its way. */
export function LoadingRows({ rows = 6, label = 'Loading assets…', className = '' }) {
    return (
        <div role="status" className={`placeholder-late divide-y divide-gray-100 ${className}`}>
            <span className="sr-only">{label}</span>
            {Array.from({ length: rows }, (_, index) => (
                <div key={index} aria-hidden="true" className="flex items-center gap-4 px-4 py-3">
                    <span className="loading-block h-4 w-24 shrink-0 rounded bg-gray-200" />
                    <span className={`loading-block h-4 rounded bg-gray-200 ${index % 2 ? 'w-1/2' : 'w-2/3'}`} />
                </div>
            ))}
        </div>
    );
}

/** A photo from storage can take seconds: a moving gray box until it is in, then it fades in. */
export function LoadingImage({ className = '', loadingClassName = '', onLoad, onError, ...props }) {
    const [settled, setSettled] = useState(null);
    const waiting = settled !== props.src;
    const settle = handler => event => { setSettled(props.src); handler?.(event); };
    return <img {...props} onLoad={settle(onLoad)} onError={settle(onError)} className={`${className} ${waiting ? `loading-block loading-image ${loadingClassName}` : 'loaded-in'}`} />;
}

/** True while another asset page is being opened and the wait is long enough to notice. The page left behind stays mounted. */
export function useOpeningAssetPage() {
    const [opening, setOpening] = useState(false);
    useEffect(() => {
        let timer;
        let current;
        const stopStart = router.on('start', ({ detail: { visit } }) => {
            const opensPage = visit.method === 'get' && !visit.async && !visit.prefetch && !visit.only.length && !visit.except.length;
            if (!opensPage || visit.url.pathname === window.location.pathname || !ASSET_PAGE.test(visit.url.pathname)) return;
            clearTimeout(timer);
            current = visit;
            timer = setTimeout(() => setOpening(true), 250); // same wait as the page bar in app.jsx
        });
        const stopFinish = router.on('finish', ({ detail: { visit } }) => {
            if (visit.url.href !== current?.url.href) return;
            clearTimeout(timer);
            setOpening(false);
        });
        return () => { clearTimeout(timer); stopStart(); stopFinish(); };
    }, []);
    return opening;
}

/** The outline of an asset page: title, filters and a list. */
export function AssetPageSkeleton() {
    const [slow, setSlow] = useState(false);
    useEffect(() => {
        const timer = setTimeout(() => setSlow(true), 6000);
        return () => clearTimeout(timer);
    }, []);
    const block = 'loading-block rounded bg-gray-200';
    return (
        <div className="loaded-in">
            <p role="status" className={slow ? 'loaded-in mb-3 text-sm text-gray-600' : 'sr-only'}>{slow ? 'Still loading. The connection is slow, so this can take a little longer.' : 'Loading the page…'}</p>
            <div aria-hidden="true">
                <div className="clinic-page-heading mb-6 rounded-lg bg-white p-4 shadow-sm"><div className={`${block} h-7 w-48 max-w-full`} /></div>
                <div className="mx-auto max-w-[100rem] space-y-6 sm:px-6 lg:px-8">
                    <div className="grid gap-4 rounded-lg border border-gray-200 bg-white p-4 shadow-sm sm:grid-cols-3">
                        {[0, 1, 2].map(index => <div key={index} className={`${block} h-10`} />)}
                    </div>
                    <div className="divide-y divide-gray-100 overflow-hidden rounded-lg border border-gray-200 bg-white shadow-sm">
                        {Array.from({ length: 8 }, (_, index) => (
                            <div key={index} className="flex min-h-[3.5rem] items-center gap-6 px-4">
                                <div className={`${block} h-4 w-24 shrink-0`} />
                                <div className={`${block} h-4 ${index % 2 ? 'w-1/3' : 'w-1/2'}`} />
                                <div className={`${block} ml-auto hidden h-4 w-20 shrink-0 sm:block`} />
                            </div>
                        ))}
                    </div>
                </div>
            </div>
        </div>
    );
}
