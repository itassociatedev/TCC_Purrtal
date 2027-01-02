import { useState } from 'react';
import { router } from '@inertiajs/react';

/** The employee reads what was given to them and the terms, and accepts all of it at once. IT prints the form after this. */
export default function AcceptAssets({ assets, statement, onOpen }) {
    const [sending, setSending] = useState(false);
    const [problem, setProblem] = useState('');
    const accept = () => {
        if (sending) return;
        setSending(true);
        setProblem('');
        router.post(route('staff.assets.accept'), { assignments: assets.map(asset => asset.assignment_id) }, {
            preserveScroll: true,
            preserveState: true,
            onError: errors => setProblem(Object.values(errors)[0]),
            onFinish: () => setSending(false),
        });
    };
    const many = assets.length > 1;
    return (
        <section aria-labelledby="accept-title" className="mt-6 rounded-xl border border-indigo-200 bg-indigo-50 p-4 sm:p-5">
            <h3 id="accept-title" className="text-base font-black text-gray-900">Accept your accountability for {many ? `${assets.length} assets` : 'this asset'}</h3>
            <ul tabIndex={assets.length > 5 ? 0 : undefined} aria-label="Assets to accept" className="mt-3 max-h-64 divide-y divide-gray-100 overflow-y-auto rounded-lg border border-gray-200 bg-white">
                {assets.map(asset => (
                    <li key={asset.id}>
                        <button type="button" onClick={() => onOpen(asset)} className="block w-full px-3 py-2.5 text-left hover:bg-gray-50">
                            <span className="block text-sm font-bold text-gray-900 [overflow-wrap:anywhere]">{asset.name}</span>
                            <span className="block text-xs text-gray-500 [overflow-wrap:anywhere]"><span className="font-mono">{asset.asset_tag}</span>{asset.serial_no ? ` · ${asset.serial_no}` : ''} · {asset.condition || 'Unknown'}{asset.type === 'shared' ? ' · Shared' : ''}</span>
                        </button>
                    </li>
                ))}
            </ul>
            <p className="mt-3 max-w-prose text-sm leading-relaxed text-gray-800">{statement}</p>
            <p className="mt-2 max-w-prose text-sm text-gray-600">Is something wrong with an asset, or is it not yours? Open it above and report it to IT before you accept.</p>
            {problem && <p role="alert" className="mt-3 text-sm text-rose-700">{problem}</p>}
            <button type="button" onClick={accept} disabled={sending} className="mt-4 w-full rounded-md bg-indigo-600 px-5 py-2.5 text-sm font-bold text-white hover:bg-indigo-700 disabled:opacity-50 max-sm:min-h-[44px] sm:w-auto">{sending ? 'Saving…' : many ? `Accept all ${assets.length} assets` : 'Accept this asset'}</button>
        </section>
    );
}
