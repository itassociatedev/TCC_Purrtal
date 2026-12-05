import { Head } from '@inertiajs/react';
import { useState } from 'react';

export default function PublicAssetImage({ asset }) {
    const [imageUnavailable, setImageUnavailable] = useState(false);
    const details = [
        { label: 'Asset tag', value: asset.assetTag },
        { label: 'Branch', value: asset.branch },
        { label: 'Location', value: asset.location },
        { label: 'Assigned personnel', value: asset.assignedPersonnel },
    ];

    return (
        <>
            <Head title={`${asset.name || 'Asset'} | The Cat Clinic`} />
            <div className="min-h-screen bg-slate-100 px-4 py-8 text-slate-900 sm:px-6 sm:py-12">
                <main className="mx-auto max-w-4xl">
                    <header className="mb-6 flex items-center justify-between gap-4">
                        <div>
                            <p className="text-xs font-bold uppercase tracking-[0.2em] text-indigo-700">The Cat Clinic</p>
                            <p className="mt-1 text-sm text-slate-500">Asset identification</p>
                        </div>
                        <span className="rounded-full border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold text-slate-600 shadow-sm">
                            Public QR view
                        </span>
                    </header>

                    <article className="overflow-hidden rounded-3xl border border-slate-200 bg-white shadow-xl shadow-slate-900/5">
                        <section className="bg-slate-50 p-4 sm:p-8">
                            <div className="flex min-h-[18rem] items-center justify-center overflow-hidden rounded-2xl border border-slate-200 bg-white p-4 sm:min-h-[30rem] sm:p-8">
                                {imageUnavailable ? (
                                    <div className="max-w-xs text-center text-slate-600" role="status">
                                        <svg className="mx-auto mb-4 h-12 w-12 text-slate-400" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                            <path d="M4 5.5A1.5 1.5 0 0 1 5.5 4h13A1.5 1.5 0 0 1 20 5.5v13a1.5 1.5 0 0 1-1.5 1.5h-13A1.5 1.5 0 0 1 4 18.5v-13Z" stroke="currentColor" strokeWidth="1.5" />
                                            <path d="m7 15 3-3 2 2 2-2 3 3M8 8.5h.01" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round" />
                                        </svg>
                                        <p className="font-semibold text-slate-900">Photo unavailable</p>
                                        <p className="mt-1 text-sm">The asset details are still available below.</p>
                                    </div>
                                ) : (
                                    <img
                                        src={asset.imageUrl}
                                        alt={asset.name ? `${asset.name} asset photo` : 'Asset photo'}
                                        className="max-h-[34rem] w-full rounded-xl object-contain"
                                        onError={() => setImageUnavailable(true)}
                                    />
                                )}
                            </div>
                        </section>

                        <section className="p-6 sm:p-9" aria-labelledby="asset-name">
                            <p className="text-xs font-bold uppercase tracking-[0.18em] text-indigo-700">Asset details</p>
                            <h1 id="asset-name" className="mt-2 text-2xl font-bold tracking-tight text-slate-950 sm:text-3xl">
                                {asset.name || 'Unnamed asset'}
                            </h1>

                            <dl className="mt-6 grid gap-3 sm:grid-cols-2">
                                {details.map(({ label, value }) => (
                                    <div key={label} className="rounded-2xl border border-slate-200 bg-slate-50 px-4 py-4">
                                        <dt className="text-xs font-semibold uppercase tracking-wide text-slate-500">{label}</dt>
                                        <dd className="mt-1 break-words text-base font-semibold text-slate-900">{value || 'Not recorded'}</dd>
                                    </div>
                                ))}
                            </dl>
                        </section>
                    </article>

                    <p className="mt-5 text-center text-xs text-slate-500">
                        Scan this code to view the asset photo and identification details.
                    </p>
                </main>
            </div>
        </>
    );
}
