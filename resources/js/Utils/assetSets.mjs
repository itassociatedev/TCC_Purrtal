/** The main item an asset is under, and the assets under it, from the rows the page already has. */
export const setOf = (asset, assets) => ({
    main: asset?.set_main_id ? assets.find(item => item.id === asset.set_main_id) || null : null,
    parts: asset ? assets.filter(item => item.set_main_id === asset.id).sort((a, b) => a.id - b.id) : [],
});

/** Names only. Two with the same name get a detail that tells them apart. */
export const setItemLabel = (asset, siblings) => {
    const twins = siblings.filter(item => item.id !== asset.id && item.name === asset.name);
    if (!twins.length) return asset.name;
    const field = ['model_no', 'color', 'serial_no'].find(key => asset[key] && twins.every(item => item[key] !== asset[key]));
    return `${asset.name} (${asset[field] || asset.asset_tag})`;
};

const price = asset => Number(asset?.total_value) || (Number(asset?.unit_value) || 0) * (Number(asset?.qty) || 1);

/** Bought together with its main item: there is no price of its own. */
export const includedInSet = asset => Boolean(asset?.set_main_id) && !Number(asset?.unit_value);

/** One price covers the whole set. An asset with its own price was bought separately, such as a replacement. */
export const setPrices = (main, parts) => {
    const separate = parts.reduce((sum, part) => sum + price(part), 0);
    return { set: price(main), separate, total: price(main) + separate };
};

/** The assets that can still go under this main item: same branch, and not in a set yet. */
export const canJoin = (main, assets) => {
    const taken = new Set(assets.map(asset => asset.set_main_id).filter(Boolean));
    return assets.filter(asset => asset.id !== main.id && asset.branch === main.branch && !asset.set_main_id && !taken.has(asset.id));
};

/** How many assets each set has, by the id of its main item. Counted once for the whole list, so rows need no search of their own. */
export const setSizes = assets => {
    const ids = new Set(assets.map(asset => asset.id));
    const sizes = new Map();
    assets.forEach(({ set_main_id: main }) => {
        if (main) sizes.set(main, (sizes.get(main) ?? (ids.has(main) ? 1 : 0)) + 1);
    });
    return sizes;
};

/** The number of assets in this asset's set, or 0 when it is not in one. */
export const setSize = (asset, sizes) => sizes.get(asset?.set_main_id || asset?.id) || 0;

/** All assets of the set this asset is in, main item first. */
export const setMembers = (asset, assets) => {
    const mainId = asset.set_main_id || asset.id;
    return assets.filter(item => item.id === mainId || item.set_main_id === mainId)
        .sort((a, b) => Number(b.id === mainId) - Number(a.id === mainId) || a.id - b.id);
};
