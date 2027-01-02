/** What the Asset List holds of each question it asked the server (App\Support\AssetSearch), so going back to one is instant. */
const QUESTIONS_KEPT = 30;

/** The same filters always give the same text. Empty ones are left out. Only of no assets finds nothing, not everything. */
export function questionOf({ filters = {}, sort = null, only = null }) {
    const used = Object.entries(filters)
        .map(([name, value]) => [name, typeof value === 'string' ? value.trim() : value])
        .filter(([name, value]) => value && !(name === 'dateRangeType' && value === 'All Time'))
        .sort(([a], [b]) => (a < b ? -1 : 1));
    return JSON.stringify({ filters: Object.fromEntries(used), sort: sort && { col: sort.col, direction: sort.direction }, only: only && (only.join(',') || '0') });
}

export const emptyAnswer = () => ({ total: null, rows: [], totals: null, ids: null, old: false });

/** The rows from `start` up to the first one that is not here yet, `size` at most. */
export function rowsHere(answer, start, size) {
    const rows = [];
    for (let place = start; rows.length < size && answer?.rows[place]; place++) rows.push(answer.rows[place]);
    return rows;
}

/** True when everything the page shows now is here, also when that is nothing. */
export const isHere = (answer, start, size) => answer?.total != null && rowsHere(answer, start, size).length === Math.max(0, Math.min(size, answer.total - start));

/** The part still to ask for, { offset, limit }, or null. An old answer is asked for again from its start. */
export function partToAsk(answer, start, size, most = 200) {
    const end = Math.min(start + size, answer?.total != null && !answer.old ? answer.total : Infinity);
    let offset = start;
    while (answer && !answer.old && offset < end && answer.rows[offset]) offset++;
    return offset < end ? { offset, limit: Math.min(most, end - offset) } : null;
}

/** Puts what came in with what is there already. Anything kept from before a change is dropped. */
export function withPart(answer, { offset = 0, total, rows = [], totals }) {
    const sameList = answer && !answer.old && (total === undefined || answer.total === null || answer.total === total);
    const next = sameList ? { ...answer, rows: [...answer.rows] } : emptyAnswer();
    if (total !== undefined) next.total = total;
    if (totals) next.totals = totals;
    rows.forEach((row, index) => { next.rows[offset + index] = row; });
    return next;
}

/** Newest last; the oldest make room. */
export function keep(answers, question, answer) {
    answers.delete(question);
    answers.set(question, answer);
    while (answers.size > QUESTIONS_KEPT) answers.delete(answers.keys().next().value);
}
