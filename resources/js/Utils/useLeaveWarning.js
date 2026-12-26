import { useEffect } from 'react';

/** The browser asks before a refresh or closing the tab while `busy`. Browsers show their own words, so say why on the page. */
export default function useLeaveWarning(busy) {
    useEffect(() => {
        if (!busy) return undefined;
        const warn = event => { event.preventDefault(); event.returnValue = ''; };
        window.addEventListener('beforeunload', warn);
        return () => window.removeEventListener('beforeunload', warn);
    }, [busy]);
}
