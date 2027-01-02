import { useEffect, useRef, useState } from 'react';

const STEP = 30;
const MOST = 200;

/**
 * A list that grows while scrolling instead of having pages. `first` is { total, data }, the first rows, which come with the
 * page; the rest is asked from `url` with the same filters. Put endRef on something after the last row.
 * A new `first` for the same list, after a save or a live update, brings the rows already on screen up to date too.
 */
export default function useMoreRows(first, url, filters) {
    const question = JSON.stringify(filters);
    const [more, setMore] = useState({ question, rows: [] });
    const [failed, setFailed] = useState(false);
    const [attempt, setAttempt] = useState(0);
    const endRef = useRef(null);
    const busy = useRef(null);
    const extra = more.question === question ? more.rows : [];
    const shown = new Set(first.data.map(row => row.id));
    const rows = [...first.data, ...extra.filter(row => !shown.has(row.id) && shown.add(row.id))];
    const reached = first.data.length + extra.length;

    const ask = (offset, limit) => {
        busy.current?.abort();
        const stop = busy.current = new AbortController();
        const params = { ...Object.fromEntries(Object.entries(filters).filter(([, value]) => value)), offset, limit };
        return window.axios.get(url, { params, signal: stop.signal })
            .then(({ data }) => { if (!Array.isArray(data?.data)) throw new Error('Not an answer'); setFailed(false); return data.data; }) // sent to another page: signed out
            .catch(() => { if (!stop.signal.aborted) setFailed(true); return null; })
            .finally(() => { if (busy.current === stop) busy.current = null; });
    };

    const given = useRef(first);
    useEffect(() => {
        if (given.current === first) return;
        given.current = first;
        busy.current?.abort();
        busy.current = null;
        setFailed(false);
        // More than fits in one answer: the rest loads again on scrolling.
        if (extra.length) ask(first.data.length, Math.min(MOST, extra.length)).then(data => data && setMore({ question, rows: data }));
    }, [first]);
    useEffect(() => () => busy.current?.abort(), []);

    useEffect(() => {
        if (failed || reached >= first.total || !endRef.current) return undefined;
        const observer = new IntersectionObserver(([end]) => {
            if (end.isIntersecting && !busy.current) ask(reached, STEP).then(data => data && setMore({ question, rows: [...extra, ...data] }));
        }, { rootMargin: '600px' });
        observer.observe(endRef.current);
        return () => observer.disconnect();
    }, [question, reached, first, failed, attempt]);

    const retry = () => { setFailed(false); setAttempt(number => number + 1); };
    useEffect(() => {
        if (!failed) return undefined;
        window.addEventListener('online', retry);
        return () => window.removeEventListener('online', retry);
    }, [failed]);

    return { rows, complete: reached >= first.total, failed, retry, endRef };
}
