/** Stands for assets without an area, or without anyone assigned. */
export const NONE = '__none__';

export const sameText = value => String(value ?? '').trim().replace(/\s+/g, ' ').toLowerCase();

/** `values(asset)` gives a text or a list of texts. "Lobby" and "LOBBY " are one choice. */
export function matchesChoice(asset, values, choice) {
    if (!choice) return true;
    const keys = [values(asset)].flat().map(sameText).filter(Boolean);
    return choice === NONE ? !keys.length : keys.includes(choice);
}

/** The choices found in these assets, each with how many assets it has. The chosen one stays, also when it has none left. */
export function choicesIn(assets, values, noneLabel, chosen = null) {
    const found = new Map();
    let none = 0;
    assets.forEach(asset => {
        const names = new Map([values(asset)].flat().filter(value => sameText(value)).map(value => [sameText(value), String(value).trim()]));
        if (!names.size) none++;
        names.forEach((label, key) => found.set(key, { key, label: found.get(key)?.label ?? label, count: (found.get(key)?.count ?? 0) + 1 }));
    });
    const choices = [...found.values()].sort((a, b) => a.label.localeCompare(b.label, undefined, { numeric: true, sensitivity: 'base' }));
    if (none) choices.push({ key: NONE, label: noneLabel, count: none });
    if (chosen?.key && !choices.some(choice => choice.key === chosen.key)) choices.push({ ...chosen, count: 0 });
    return choices;
}
