import { Head } from '@inertiajs/react';
import ApplicationLogo from '@/Components/ApplicationLogo';
import AssetPhoto from '@/Components/Assets/AssetPhoto';

/** What a sticker's QR code opens, without a login: on a phone, the photo and every detail fit on one screen. */
export default function PublicAssetImage({ asset }) {
    const name = asset.name || 'Unnamed asset';
    const details = [
        ['Branch', asset.branch],
        ['Location', asset.location],
        ['Assigned to', asset.assignedPersonnel],
    ];

    return (
        <>
            <Head title={`${name} | The Cat Clinic`} />
            <main className="mx-auto min-h-[100dvh] max-w-4xl px-4 py-5 sm:py-10">
                <div className="mb-4 flex items-center gap-2.5 text-sm font-semibold text-gray-700">
                    <ApplicationLogo className="h-8" />
                    The Cat Clinic
                </div>

                <article className="grid gap-5 rounded-2xl border border-gray-200 bg-white p-4 sm:grid-cols-2 sm:gap-8 sm:p-6">
                    <AssetPhoto src={asset.imageUrl} fullSrc={asset.fullImageUrl} name={name} tag={asset.assetTag} imageClassName="aspect-[4/3]" />

                    <div className="min-w-0">
                        <h1 className="break-words text-2xl font-bold leading-tight text-gray-900">{name}</h1>
                        {asset.assetTag && <p className="mt-1 font-mono text-base font-bold text-indigo-600">{asset.assetTag}</p>}

                        <dl className="mt-4 text-base">
                            {details.map(([label, value]) => (
                                <div key={label} className="flex justify-between gap-6 border-t border-gray-100 py-3 last:pb-0">
                                    <dt className="shrink-0 text-gray-500">{label}</dt>
                                    <dd className={`min-w-0 break-words text-right ${value ? 'font-semibold text-gray-900' : 'text-gray-500'}`}>{value || 'Not recorded'}</dd>
                                </div>
                            ))}
                        </dl>
                    </div>
                </article>
            </main>
        </>
    );
}
