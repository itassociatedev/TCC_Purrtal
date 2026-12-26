/** The asset tags in a CSV file, or none when it has no Asset Tag column in its first row. */
export const csvTags = text => {
    const lines = text.split(/\r?\n/).filter(line => line.trim() !== '');
    const cells = line => (line.match(/("([^"]|"")*"|[^,"]*)(,|$)/g) || []).map(cell => cell.replace(/,$/, '').trim().replace(/^"|"$/g, '').trim());
    const column = cells(lines[0] || '').findIndex(header => ['asset tag', 'assettag'].includes(header.replace(/^\uFEFF"?/, '').toLowerCase()));

    return column < 0 ? [] : lines.slice(1).map(line => cells(line)[column]).filter(Boolean);
};
