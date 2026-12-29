/**
 * Pages follow what others save. The notification check (SidebarLayout) brings one mark per topic; a page asks for data
 * only when a mark differs from the one its data was read with (App\Support\LiveChanges).
 */
const QUIET = 3000; // someone typing, tapping or scrolling is left alone

const listeners = new Set();
let latest = {};
let lastTouch = 0;

const read = mark => { const [name, number] = String(mark ?? '0').split('.'); return { name, number: Number(number || 0) }; };

/** An answer that was on its way during a save can carry an older mark than the page already has. */
export function isNewer(mark, than) {
    const [a, b] = [read(mark), read(than)];
    return a.name !== b.name ? mark !== undefined : a.number > b.number;
}

export const latestMarks = () => latest;
export const onMarks = listener => { listeners.add(listener); return () => listeners.delete(listener); };

/** Called with the header of every notification check. */
export function receiveMarks(header) {
    if (!header) return;
    latest = Object.fromEntries(new URLSearchParams(header));
    listeners.forEach(listener => listener(latest));
}

let watching = false;
export function watchUse() {
    if (watching) return;
    watching = true;
    const touched = () => { lastTouch = Date.now(); };
    ['input', 'keydown', 'pointerdown', 'touchmove', 'wheel'].forEach(name => window.addEventListener(name, touched, { capture: true, passive: true }));
}
export const inUse = () => Date.now() - lastTouch < QUIET;

/**
 * Calls refresh(marks the page has, topics that moved) until it succeeds, one call at a time and never while the page is in
 * use. A failed call is tried again at the next check, so a lost connection needs nothing else.
 */
export function follow(topics, have, refresh, blocked = () => false) {
    const marks = { ...have };
    let busy = false;
    let stopped = false;
    let timer = null;

    const look = async () => {
        clearTimeout(timer);
        const now = latest;
        const moved = topics.filter(topic => topic in now && isNewer(now[topic], marks[topic]));
        if (stopped || busy || !moved.length || document.hidden) return;
        if (inUse() || blocked()) { timer = setTimeout(look, 1000); return; }

        busy = true;
        let done = null;
        try { done = await refresh({ ...marks }, moved); } catch { /* the next check tries again */ }
        busy = false;
        if (stopped || !done) return;
        moved.forEach(topic => { if (isNewer(now[topic], marks[topic])) marks[topic] = now[topic]; });
        Object.assign(marks, done === true ? {} : done);
        look();
    };

    const stopListening = onMarks(look);
    look();
    return {
        /** The page got new data by itself, for example after a save. */
        has: fresh => topics.forEach(topic => { if (fresh?.[topic] && isNewer(fresh[topic], marks[topic])) marks[topic] = fresh[topic]; }),
        stop: () => { stopped = true; clearTimeout(timer); stopListening(); },
    };
}

let settling;
/** A list that just changed may have moved a button under a finger: for a moment taps on it do nothing (app.css). */
export function settle() {
    document.documentElement.classList.add('live-settling');
    clearTimeout(settling);
    settling = setTimeout(() => document.documentElement.classList.remove('live-settling'), 600);
}
