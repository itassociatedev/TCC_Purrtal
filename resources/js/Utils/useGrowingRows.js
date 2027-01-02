import { useEffect, useRef, useState } from 'react';

const STEP = 50;

/**
 * How many rows of a long list to draw: 50 at first, and 50 more each time the end comes near. Thousands of rows at once
 * freeze the page. ready: false while the rows asked for are still on their way. Put endRef on the row after the last one. key: something that changes when another list is shown.
 */
export default function useGrowingRows(total, on, key, ready = true) {
    const [grown, setGrown] = useState({ key, rows: STEP });
    const rows = grown.key === key ? grown.rows : STEP;
    const endRef = useRef(null);
    useEffect(() => {
        if (!on || !ready || rows >= total || !endRef.current) return undefined;
        const observer = new IntersectionObserver(([end]) => {
            if (end.isIntersecting) setGrown({ key, rows: rows + STEP });
        }, { rootMargin: '600px' });
        observer.observe(endRef.current);
        return () => observer.disconnect();
    }, [on, rows, total, key, ready]);

    return [on ? Math.min(rows, total) : total, endRef];
}
