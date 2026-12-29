import React, { useMemo, useState } from 'react';
import LineIcon from '@/Components/LineIcon';
import { nextSort, sortRows } from '@/Utils/sortRows.mjs';

/** Click-to-sort for a table held in the browser. `values` maps a column to what it sorts by; default is row[col]. */
export function useSort(rows, values = {}, onChange, first = null) {
    const [sort, setSort] = useState(first);
    // shortcut: `values` is not a dependency, so a getter must depend only on the row.
    const sorted = useMemo(
        () => (sort ? sortRows(rows, values[sort.col] || (row => row?.[sort.col]), sort.direction) : rows),
        [rows, sort],
    );
    const onSort = col => { setSort(current => nextSort(current, col)); onChange?.(); };
    return [sorted, { sort, onSort }];
}

export default function SortTh({ col, sort, onSort, className = '', children }) {
    const direction = sort?.col === col ? sort.direction : null;
    return (
        <th scope="col" className={className} aria-sort={direction ? `${direction}ending` : 'none'}>
            <button type="button" onClick={() => onSort(col)} title="Sort by this column" className="inline-flex items-center gap-1 font-[inherit] uppercase tracking-[inherit] hover:text-indigo-700">
                {children}
                <LineIcon name={direction === 'desc' ? 'down' : direction ? 'up' : 'sort'} className={`h-3.5 w-3.5 ${direction ? 'text-indigo-700' : 'text-gray-400'}`} />
            </button>
        </th>
    );
}
