import { useEffect, useMemo, useState } from 'react';
import { rangeStart, withRange } from '@/Utils/rangeSelect.mjs';

/**
 * Ticking everything between two assets of a list: hold Shift and click, as in Windows, or press "Select a range" (RangeBar)
 * and click the last one. rows: the whole list in the order shown, all pages. loading: some of its assets are still missing.
 */
export default function useRangeSelect({ rows, selected, setSelected, loading = false }) {
    const [asked, setAsked] = useState(false);
    const [added, setAdded] = useState(0);
    const places = useMemo(() => new Map(rows.map((row, index) => [row.id, index])), [rows]);
    const startId = rangeStart(selected, places);
    const picking = asked && startId !== null;

    useEffect(() => { if (!selected.length) { setAsked(false); setAdded(0); } }, [selected.length]);
    useEffect(() => {
        if (!picking) return undefined;
        const cancel = event => { if (event.key === 'Escape') setAsked(false); };
        window.addEventListener('keydown', cancel);
        return () => window.removeEventListener('keydown', cancel);
    }, [picking]);

    const endsRange = event => startId !== null && (picking || Boolean(event.shiftKey));

    /** A click that ticks: on the box, its cell or the row. */
    const click = (id, event) => {
        setAdded(0);
        if (!endsRange(event) || id === startId) {
            if (!picking) setSelected(ids => (ids.includes(id) ? ids.filter(item => item !== id) : [...ids, id]));
            return;
        }
        if (loading) {
            window.dispatchEvent(new CustomEvent('flash-toast', { detail: { type: 'error', message: 'The list is still loading. Select a range once all assets are in, so none are left out.' } }));
            return;
        }
        const next = withRange(selected, rows, places, startId, id);
        setAdded(next.length - selected.length);
        setSelected(next);
        setAsked(false);
    };

    /** For the row. While a range is being ended, also a click on the name (data-row-name) ends it instead of opening the asset. */
    const rowProps = id => ({
        onMouseDown: event => { if (event.shiftKey && selected.length) event.preventDefault(); }, // no blue text
        onClickCapture: event => {
            if (!endsRange(event) || event.target.closest('a, input, label, select, button:not([data-row-name])')) return;
            event.stopPropagation();
            click(id, event);
        },
    });

    return { click, rowProps, picking, added, loading, start: startId === null ? null : rows[places.get(startId)], ask: () => { setAdded(0); setAsked(true); }, cancel: () => setAsked(false) };
}

/** The visible way to a range, for people who do not know Shift and for phones. */
export function RangeBar({ range, idle = null, className = '' }) {
    const { picking, start, added } = range;
    const button = 'inline-flex min-h-[2.75rem] shrink-0 items-center rounded-md border border-indigo-200 bg-white px-3 text-xs font-bold text-indigo-700 hover:bg-indigo-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 disabled:cursor-not-allowed disabled:opacity-50 sm:min-h-[2rem]';

    return (
        <div className={`flex min-h-[2.75rem] flex-wrap items-center gap-x-3 gap-y-1 text-sm text-gray-600 sm:min-h-[2rem] ${className}`}>
            {picking
                ? <button type="button" onClick={range.cancel} className={button}>Cancel</button>
                : start && <button type="button" onClick={range.ask} disabled={range.loading} title={range.loading ? 'Available once all assets are loaded' : undefined} className={button}>Select a range</button>}
            <p role="status" className="min-w-0 flex-1 basis-40">
                {picking
                    ? <span className="font-semibold text-indigo-800">Now choose the last asset. Everything from {start.name ? `${start.name} (${start.asset_tag})` : 'the asset ticked last'} up to it will be ticked, also across pages.</span>
                    : added > 0
                        ? <span className="font-semibold text-indigo-800">{added.toLocaleString()} more ticked.</span>
                        : start ? <span className="hidden text-xs [@media(hover:hover)]:inline">Or hold Shift and click the last asset.</span> : idle}
            </p>
        </div>
    );
}
