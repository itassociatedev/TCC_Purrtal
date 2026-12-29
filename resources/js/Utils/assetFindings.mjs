/** What the ticket form fills in for a reported asset. IT can still change both. */
const REPORTED = { damaged: 'Broken', needs_repair: 'For Repair', lost: 'Missing', stolen: 'Missing' };
const STATUS = {
    broken: 'Maintenance', 'for repair': 'Maintenance', defective: 'Maintenance', 'for checking': 'Maintenance', poor: 'Maintenance',
    missing: 'Inactive', obsolete: 'Inactive',
};
const WORKING = ['excellent', 'good', 'fair'];
const key = value => String(value || '').trim().toLowerCase();

/** The same list is in app/Services/BrokenAssetPhotos.php. */
const BROKEN = ['broken', 'for repair', 'defective'];

/** A picture is needed when a working asset is marked as broken. */
export const becomesBroken = (condition, current) => BROKEN.includes(key(condition)) && !BROKEN.includes(key(current));

/** The condition a report describes. An asset already marked as not working keeps the condition it has. */
export function reportedCondition(asset, conditions) {
    const reported = REPORTED[asset.issue_type];
    return reported && conditions.includes(reported) && (!asset.condition || WORKING.includes(key(asset.condition))) ? reported : asset.condition || '';
}

/** The status that goes with a condition. A working asset is Assigned while someone holds it, else In Storage. */
export function statusFor(condition, asset, statuses) {
    if (key(condition) === key(asset.condition)) return asset.asset_status || '';
    const status = WORKING.includes(key(condition)) ? (asset.held ? 'Assigned' : 'In Storage') : STATUS[key(condition)];
    return status && statuses.includes(status) ? status : asset.asset_status || '';
}
