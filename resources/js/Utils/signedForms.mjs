/** Words and colors for the signing state of an asset (App\Services\AccountabilityForms) and of a form (AccountabilityForm). */
export const SIGNING = {
    to_accept: { label: 'Not accepted yet', className: 'border-rose-200 bg-rose-50 text-rose-700' },
    not_signed: { label: 'Accepted, not signed', className: 'border-sky-200 bg-sky-50 text-sky-800' },
    waiting: { label: 'Waiting for approval', className: 'border-amber-200 bg-amber-50 text-amber-800' },
    signed: { label: 'Signed', className: 'border-emerald-200 bg-emerald-50 text-emerald-700' },
    leader_signs: { label: 'Team leader signs', className: 'border-gray-200 bg-gray-50 text-gray-600' },
};

export const FORM_STATUS = {
    printed: { label: 'Printed, no scan yet', className: 'border-gray-200 bg-gray-50 text-gray-600' },
    waiting: SIGNING.waiting,
    approved: { label: 'Approved', className: SIGNING.signed.className },
    history: { label: 'History', className: 'border-gray-300 bg-gray-100 text-gray-600' },
    returned: { label: 'Returned to IT', className: SIGNING.to_accept.className },
};

export const GROUPS = ['to_accept', 'not_signed', 'waiting', 'signed', 'leader_signs'];

/** How many of the assets are in each state. */
export const countStates = assets => Object.fromEntries(GROUPS.map(state => [state, assets.filter(asset => (asset.signing ?? asset.state) === state).length]));

const MAX_FILES = 10;
const MAX_BYTES = 10 * 1024 * 1024;

/** Why these files cannot be sent, or null. The server checks again. */
export function scanProblem(files) {
    if (files.length > MAX_FILES) return `Send at most ${MAX_FILES} files at once.`;
    const wrong = files.find(file => !/\.(pdf|jpe?g|png|webp)$/i.test(file.name));
    if (wrong) return `${wrong.name} cannot be used. Choose a PDF, JPG, PNG or WebP file.`;
    const large = files.find(file => file.size > MAX_BYTES);
    return large ? `${large.name} is larger than 10 MB. Scan it again at a lower quality.` : null;
}
