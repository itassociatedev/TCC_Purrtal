/** Where a range starts: the asset ticked last that is still in the list as it is shown now. places: id => position in that list. */
export const rangeStart = (selected, places) => {
    for (let i = selected.length - 1; i >= 0; i--) if (places.has(selected[i])) return selected[i];
    return null;
};

/** The ticked ids after a range from start to end, both included, in the order of the list. end comes last, so the next range starts there. */
export const withRange = (selected, rows, places, start, end) => {
    const [from, to] = [places.get(start), places.get(end)].sort((a, b) => a - b);
    const range = rows.slice(from, to + 1).map(row => row.id);
    return [...new Set([...selected, ...range])].filter(id => id !== end).concat(end);
};
