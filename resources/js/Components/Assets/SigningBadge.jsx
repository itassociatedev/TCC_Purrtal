import { SIGNING } from '@/Utils/signedForms.mjs';

/** Small label: not signed, waiting, signed. `states` is SIGNING for an asset or FORM_STATUS for a form. */
export default function SigningBadge({ state, states = SIGNING }) {
    const { label, className } = states[state] ?? states[Object.keys(states)[0]];
    return <span className={`inline-block whitespace-nowrap rounded-full border px-2.5 py-0.5 text-[11px] font-bold ${className}`}>{label}</span>;
}
