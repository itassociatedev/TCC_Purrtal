/** Where a new asset goes in the list: the order the server uses (App\Support\AssetPageRows). */
const tag = row => row.asset_tag ?? row.tag ?? '';
const before = {
    list: (a, b) => (a.created_at === b.created_at ? a.id > b.id : (a.created_at ?? '') > (b.created_at ?? '')),
    other: (a, b) => tag(a).localeCompare(tag(b), undefined, { sensitivity: 'base' }) < 0,
};

/**
 * Puts the changed rows in rowsById and returns the new order of ids, or null when the list no longer has as many assets as
 * the server counts, so it has to be read again.
 */
export function applyChanges(page, ids, rowsById, { rows, gone, total }) {
    const isBefore = before[page] ?? before.other;
    const left = new Set(gone);
    const had = new Set(ids);
    const next = left.size ? ids.filter(id => !left.has(id)) : [...ids];
    left.forEach(id => rowsById.delete(id));
    rows.forEach(row => {
        rowsById.set(row.id, row);
        if (had.has(row.id)) return;
        const place = next.findIndex(id => isBefore(row, rowsById.get(id) ?? row));
        place === -1 ? next.push(row.id) : next.splice(place, 0, row.id);
    });
    return next.length === total ? next : null;
}
