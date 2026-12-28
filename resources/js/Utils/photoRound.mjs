/** A photo round: the chosen assets in order, and what happened to each one. `done` holds the photo's key, or SKIPPED. */
export const SKIPPED = 'skipped';

const small = ({ id, name, asset_tag, branch, area }) => ({ id, name, asset_tag, branch, area });

/** Starts a round, or adds to the one going on. An asset that is already in it comes up again only when it has no photo yet. */
export function addToRound(round, assets) {
    const items = round?.items ?? [];
    const done = { ...round?.done };
    assets.forEach(asset => { if (done[asset.id] === SKIPPED) delete done[asset.id]; });
    const known = new Set(items.map(item => item.id));
    return { items: [...items, ...assets.filter(asset => !known.has(asset.id)).map(small)], done };
}

export const mark = (round, id, result) => ({ ...round, done: { ...round.done, [id]: result } });

/** These assets come up again. */
export function again(round, ids) {
    const done = { ...round.done };
    ids.forEach(id => delete done[id]);
    return { ...round, done };
}

export function placeInRound(round) {
    const left = round.items.filter(item => !(item.id in round.done));
    return {
        current: left[0] ?? null,
        next: left[1] ?? null,
        left: left.length,
        total: round.items.length,
        number: round.items.length - left.length + 1,
        skipped: round.items.filter(item => round.done[item.id] === SKIPPED),
        taken: round.items.filter(item => item.id in round.done && round.done[item.id] !== SKIPPED),
    };
}

const nameFor = user => `photo-round:${user}`;

/** Kept on the phone: opening the camera can make a phone close the page and load it again. */
export function loadRound(user) {
    try {
        const round = JSON.parse(localStorage.getItem(nameFor(user)));
        return Array.isArray(round?.items) && round.items.length && round.done ? round : null;
    } catch {
        return null;
    }
}

export function saveRound(user, round) {
    try {
        round ? localStorage.setItem(nameFor(user), JSON.stringify(round)) : localStorage.removeItem(nameFor(user));
    } catch { /* no room or not allowed: the round still works until the page is closed */ }
}
