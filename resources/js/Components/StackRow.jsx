import { useState } from 'react';

/** A row of a .stack-table. On a phone it shows only the title and note; a click opens the other cells. */
export default function StackRow({ title, note, className, children }) {
    const [open, setOpen] = useState(false);
    return (
        <tr className={className} data-open={open || undefined}>
            <td className="stack-summary">
                <button type="button" aria-expanded={open} onClick={() => setOpen(current => !current)}>
                    <span><strong>{title}</strong><small>{note}</small></span>
                    <span aria-hidden="true" className="stack-arrow">▾</span>
                </button>
            </td>
            {children}
        </tr>
    );
}
