const collator = new Intl.Collator('en', { numeric: true, sensitivity: 'base' });
const isBlank = value => value === null || value === undefined || value === '' || Number.isNaN(value);

/** A sorted copy. Blanks stay at the bottom in both directions, and equal rows keep their order. */
export function sortRows(rows, value, direction) {
    return [...rows].sort((a, b) => {
        const [x, y] = [value(a), value(b)];
        if (isBlank(x) || isBlank(y)) return isBlank(x) - isBlank(y);
        const order = typeof x === 'number' && typeof y === 'number' ? x - y : collator.compare(String(x), String(y));
        return direction === 'desc' ? -order : order;
    });
}

/** Header clicks go ascending, descending, then back to the list's own order. */
export function nextSort(sort, col) {
    if (sort?.col !== col) return { col, direction: 'asc' };
    return sort.direction === 'asc' ? { col, direction: 'desc' } : null;
}
