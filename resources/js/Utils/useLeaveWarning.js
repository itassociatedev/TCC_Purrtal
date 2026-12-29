import { useEffect } from 'react';

/** The browser asks before a refresh or closing the tab while `busy`. Browsers show their own words, so say why on the page.
 *  `oneSave`: the only thing being saved is one request. When the site was updated, Inertia answers it with a full page load, marked
 *  by this key; by then it is saved, so there is nothing to ask. */
export default function useLeaveWarning(busy, oneSave = false) {
    useEffect(() => {
        if (!busy) return undefined;
        const warn = event => { if (oneSave && sessionStorage.getItem('inertiaLocationVisit')) return; event.preventDefault(); event.returnValue = ''; };
        window.addEventListener('beforeunload', warn);
        return () => window.removeEventListener('beforeunload', warn);
    }, [busy, oneSave]);
}
