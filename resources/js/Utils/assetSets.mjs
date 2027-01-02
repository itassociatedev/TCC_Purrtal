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

/** All assets of the set this asset is in, main item first. */
export const setMembers = (asset, assets) => {
    const mainId = asset.set_main_id || asset.id;
    return assets.filter(item => item.id === mainId || item.set_main_id === mainId)
        .sort((a, b) => Number(b.id === mainId) - Number(a.id === mainId) || a.id - b.id);
};
