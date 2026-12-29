import { useState } from 'react';

/** One titled part of an asset details window. Rows without a value share one line at the end, so the filled ones are quick to read.
 * A row is [label, value], or [label, value, { wide, className }]. */
export default function DetailSection({ title, rows, children }) {
    const filled = rows.filter(([, value]) => value);
    const empty = rows.filter(([, value]) => !value).map(([label]) => label);

    return (
        <section className="mt-8">
            <h3 className="text-sm font-bold text-gray-900">{title}</h3>
            {filled.length > 0 && (
                <dl className="mt-1 grid grid-cols-1 gap-x-8 text-sm sm:grid-cols-2">
                    {filled.map(([label, value, { wide, className = 'text-gray-900' } = {}]) => (
                        <div key={label} className={`border-b border-gray-100 py-2 ${wide ? 'sm:col-span-2' : 'flex justify-between gap-4'}`}>
                            <dt className="shrink-0 text-gray-500">{label}</dt>
                            <dd className={`min-w-0 break-words font-semibold ${wide ? 'mt-1' : 'text-right'} ${className}`}>{value}</dd>
                        </div>
                    ))}
                </dl>
            )}
            {empty.length > 0 && <p className="mt-3 text-xs text-gray-500">Not filled in: {empty.join(', ')}</p>}
            {children}
        </section>
    );
}

/** The first few of a list, and a button under it for the rest, so the list never moves around the button. */
export function FirstFew({ items, limit, listClassName, renderItem, ...list }) {
    const [all, setAll] = useState(false);
    // One hidden item would take as much room as the button.
    const cut = items.length > limit + 1;

    return (
        <>
            <ul className={listClassName} {...list}>{(cut && !all ? items.slice(0, limit) : items).map(renderItem)}</ul>
            {cut && (
                <button type="button" aria-expanded={all} onClick={() => setAll(!all)} className="mt-1 inline-flex min-h-[2.75rem] items-center rounded text-xs font-bold text-indigo-700 underline underline-offset-2 hover:text-indigo-900 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 sm:min-h-[2rem]">
                    {all ? 'Show less' : `Show ${items.length - limit} more`}
                </button>
            )}
        </>
    );
}
