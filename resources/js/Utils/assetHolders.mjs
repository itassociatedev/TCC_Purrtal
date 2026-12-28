/** Everyone accountable for an asset: the whole team of a shared one, else its holder, or a name an import brought in. */
export function holderNames(asset) {
    const team = (asset?.accountable_users || []).map(person => person?.name).filter(Boolean);
    if (team.length) return team;
    const holder = asset?.user?.name || asset?.assigned_personnel;
    return holder ? [holder] : [];
}

/** How many different people are accountable for these assets. */
export function countHolders(assets) {
    const people = new Set();
    for (const asset of assets) {
        const team = asset?.accountable_users || [];
        if (team.length) team.forEach(person => people.add(`id_${person.id}`));
        else if (asset?.user_id) people.add(`id_${asset.user_id}`);
        else holderNames(asset).forEach(name => people.add(`name_${name.trim().toLowerCase()}`));
    }
    return people.size;
}
