import { useEffect, useMemo, useRef, useState } from 'react';
import ProgressBar from '@/Components/Assets/ProgressBar';
import useLive from '@/Utils/useLive';
import { settle } from '@/Utils/live.mjs';
import { fewAtOnce, idsFrom } from '@/Utils/assetRows.mjs';
import { emptyAnswer, isHere, keep, partToAsk, questionOf, rowsHere, withPart } from '@/Utils/assetSearch.mjs';

const TYPING = 300;
const AHEAD = 50; // pages up to this size bring the next page along, so Next does not wait for the connection
const MOST = 200;

const ask = (body, signal) => window.axios.post(route('admin.assets.search'), body, { signal }).then(({ data }) => {
    if (!data || typeof data !== 'object') throw new Error('Not an answer'); // sent to another page: signed out
    return data;
});

/** The assets with these ids, in that order, for a window about the ticked ones. */
export async function assetsById(ids) {
    const slices = [];
    for (let at = 0; at < ids.length; at += MOST) slices.push(ids.slice(at, at + MOST));
    const byId = new Map();
    await fewAtOnce(slices, async slice => (await ask({ only: slice.join(','), limit: MOST })).rows.forEach(row => byId.set(row.id, row)));
    return ids.map(id => byId.get(id)).filter(Boolean);
}

/** A value that follows `value` once typing pauses; anything but the search box counts at once. */
function useSettled(value, typed) {
    const [settled, setSettled] = useState(value);
    const lastTyped = useRef(typed);
    useEffect(() => {
        if (value === settled) { lastTyped.current = typed; return undefined; }
        const typing = lastTyped.current !== typed && typed;
        const timer = setTimeout(() => { lastTyped.current = typed; setSettled(value); }, typing ? TYPING : 0);
        return () => clearTimeout(timer);
    }, [value, typed]);
    return settled;
}

/**
 * The assets that match, a page at a time, from the server. `first` is what came with the page; a new one, after a save,
 * replaces everything. Until an answer is in, the page keeps showing the one before (`busy`), and answers already here show
 * at once, also without a connection. What others save comes in by itself.
 * start and size: the rows on screen. withTotals: the overview is open.
 */
export default function useAssetSearch({ first, filters = {}, sort = null, only = null, start = 0, size = 10, withTotals = false, live = true }) {
    const wanted = useMemo(() => questionOf({ filters, sort, only }), [filters, sort, only]);
    const question = useSettled(wanted, filters.search || '');
    const answers = useRef(null);
    answers.current ??= new Map(first ? [[questionOf({}), withPart(null, first)]] : []);
    const [choices, setChoices] = useState(first?.choices);
    const [version, setVersion] = useState(0);
    const [attempt, setAttempt] = useState(0);
    const [failed, setFailed] = useState(false);
    const [, draw] = useState(0);
    const waiting = useRef([]); // live updates that want to know when the new answer is in
    const latest = useRef({});
    latest.current = { wanted, question };

    const save = (key, answer) => { keep(answers.current, key, answer); draw(number => number + 1); };
    const makeOld = () => answers.current.forEach((answer, key) => answers.current.set(key, { ...answer, ids: null, old: true }));

    const given = useRef(first);
    useEffect(() => {
        if (given.current === first) return;
        given.current = first;
        makeOld();
        save(questionOf({}), withPart(null, first));
        setChoices(first.choices);
        setVersion(number => number + 1);
    }, [first]);

    const answer = answers.current.get(question);
    const here = isHere(answer, start, size);
    // A list that grows while scrolling has its first rows on screen already; another page or question does not.
    const showable = here || rowsHere(answer, start, size).length > 0;

    useEffect(() => {
        const now = answers.current.get(question);
        const part = partToAsk(now, start, size <= AHEAD ? size * 2 : size, MOST);
        const totals = withTotals && (!now?.totals || now.old);
        if (!part && !totals) { setFailed(false); waiting.current.splice(0).forEach(done => done(true)); return undefined; }
        const onlyAhead = !totals && !now?.old && isHere(now, start, size);
        const refreshing = waiting.current.length > 0;
        const stop = new AbortController();
        const { filters: used, sort: by, only: ids } = JSON.parse(question);
        ask({ filters: used, sort: by, only: ids, ...(part ?? {}), totals, choices: refreshing }, stop.signal).then(data => {
            setFailed(false);
            const before = answers.current.get(question);
            save(question, withPart(before, { ...data, offset: part?.offset }));
            if (data.choices) setChoices(data.choices);
            if (refreshing) settle();
            waiting.current.splice(0).forEach(done => done(true));
        }).catch(() => {
            if (stop.signal.aborted) return;
            if (!onlyAhead) setFailed(true);
            waiting.current.splice(0).forEach(done => done(false));
        });
        return () => stop.abort();
    }, [question, start, size, withTotals, version, attempt, answer?.old, answer?.total, answer?.rows.length]);

    useLive(live ? ['assets'] : [], () => new Promise(done => {
        waiting.current.push(done);
        makeOld();
        setVersion(number => number + 1);
    }));

    const retry = () => setAttempt(number => number + 1);
    useEffect(() => {
        if (!failed) return undefined;
        window.addEventListener('online', retry);
        return () => window.removeEventListener('online', retry);
    }, [failed]);

    /** Every match in order, for Select All and ranges. Asked only when needed. */
    const allIds = async () => {
        const key = latest.current.wanted;
        const known = answers.current.get(key);
        if (known?.ids && !known.old) return known.ids;
        const { filters: used, sort: by, only: among } = JSON.parse(key);
        const ids = idsFrom((await ask({ filters: used, sort: by, only: among, ids: true })).ids);
        const now = answers.current.get(key) ?? emptyAnswer();
        if (!now.old) save(key, { ...now, ids });
        return ids;
    };

    const shown = useRef({ rows: [], total: 0, start: 0, totals: null, question });
    if (showable) shown.current = { ...shown.current, rows: rowsHere(answer, start, size), total: answer.total, start, question };
    if (answer?.totals) shown.current.totals = answer.totals;

    return {
        ...shown.current,
        choices,
        version,
        failed,
        busy: wanted !== question || !showable,
        complete: here,
        totalsBusy: wanted !== question || !answer?.totals,
        ids: wanted === question && answer && !answer.old ? answer.ids : undefined, // null: not asked for yet
        allIds,
        retry,
    };
}

/** Says when the list is not what was asked for yet. Keeps its height, so the list below does not jump. */
export function AssetSearchNotice({ busy, failed, retry, className = '' }) {
    const [late, setLate] = useState(false); // an answer that comes at once needs no words
    useEffect(() => {
        if (!busy || failed) { setLate(false); return undefined; }
        const timer = setTimeout(() => setLate(true), 400);
        return () => clearTimeout(timer);
    }, [busy, failed]);

    return (
        <div className={`relative min-h-[1.75rem] text-sm ${className}`}>
            {failed ? (
                <p role="alert" className="rounded-lg border border-amber-200 bg-amber-50 px-4 py-2 text-amber-900">
                    The server could not be reached, so this may be an earlier list. It tries again when the connection is back. <button type="button" onClick={retry} className="font-semibold underline">Try again</button>
                </p>
            ) : (
                <>
                    <p role="status" className="px-1 text-gray-600">{late ? 'Searching…' : ''}</p>
                    {late && <ProgressBar label="Searching assets" className="absolute inset-x-0 bottom-0 h-1 rounded-full" />}
                </>
            )}
        </div>
    );
}
