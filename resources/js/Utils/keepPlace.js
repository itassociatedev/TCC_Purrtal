import { useEffect, useRef, useState } from 'react';

const FRESH = 2 * 60 * 1000;
const scroller = () => document.querySelector('main.clinic-content');

function placeLeft(key) {
    try {
        const place = JSON.parse(sessionStorage.getItem(key));
        sessionStorage.removeItem(key);
        return place && place.url === window.location.pathname && Date.now() - place.at < FRESH ? place : null;
    } catch {
        return null;
    }
}

/**
 * The browser loads the whole page again on a refresh, and also by itself after a save when the site was updated meanwhile.
 * This hands the page what it was showing just before, so the user stays where they were. Opening it from the menu starts fresh.
 */
export function usePlaceLeft(key) {
    return useState(() => placeLeft(key))[0];
}

/** `ready` turns true when the page has all its rows. Only then do its later pages exist (`onReady`), and is it long enough to scroll back. */
export function useKeepPlace(key, shown, place, ready, onReady) {
    const latest = useRef(shown);
    latest.current = shown;

    useEffect(() => {
        const leave = () => {
            try {
                sessionStorage.setItem(key, JSON.stringify({ ...latest.current, url: window.location.pathname, at: Date.now(), scroll: [window.scrollY, scroller()?.scrollTop || 0] }));
            } catch { /* Storage is full or off: the page opens at its start, as before. */ }
        };
        window.addEventListener('pagehide', leave);
        return () => window.removeEventListener('pagehide', leave);
    }, [key]);

    const waiting = useRef(place);
    useEffect(() => {
        if (!ready || !waiting.current) return undefined;
        const [page, inside] = waiting.current.scroll;
        waiting.current = null;
        onReady();
        const timer = setTimeout(() => { window.scrollTo(0, page); scroller()?.scrollTo(0, inside); }, 50);
        return () => clearTimeout(timer);
    }, [ready]);
}
