import { Head } from '@inertiajs/react';
import ApplicationLogo from '@/Components/ApplicationLogo';
import AssetPhoto from '@/Components/Assets/AssetPhoto';
import QrPhotoUpload from '@/Components/Assets/QrPhotoUpload';
import QrUploadSwitch from '@/Components/Assets/QrUploadSwitch';

/** What a sticker's QR code opens, without a login: on a phone, the photo and every detail fit on one screen. */
export default function PublicAssetImage({ asset, upload }) {
    const name = asset.name || 'Unnamed asset';
    const details = [
        ['Branch', asset.branch],
        ['Location', asset.location],
        ['Assigned to', asset.assignedPersonnel],
    ];

    const picture = asset.imageUrl ? (
        <AssetPhoto src={asset.imageUrl} fullSrc={asset.fullImageUrl} name={name} tag={asset.assetTag} imageClassName="aspect-[4/3]" />
    ) : (
        <div className="flex aspect-[4/3] w-full flex-col items-center justify-center gap-2 rounded-lg border border-dashed border-gray-300 bg-gray-50 text-sm font-semibold text-gray-500">
            <svg aria-hidden="true" className="h-12 w-12 text-gray-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.5"><path strokeLinecap="round" strokeLinejoin="round" d="M4 5h16a1 1 0 011 1v12a1 1 0 01-1 1H4a1 1 0 01-1-1V6a1 1 0 011-1zM3 16l5-5 4 4 3-3 6 5M15.5 9h.01" /></svg>
            No photo yet
        </div>
    );

    return (
        <>
            <Head title={`${name} | The Cat Clinic`} />
            <main className="mx-auto min-h-[100dvh] max-w-4xl px-4 py-5 sm:py-10">
                <div className="mb-4 flex items-center gap-2.5 text-sm font-semibold text-gray-700">
                    <ApplicationLogo className="h-8" />
                    The Cat Clinic
                </div>

                <article className="grid gap-5 rounded-2xl border border-gray-200 bg-white p-4 sm:grid-cols-2 sm:gap-8 sm:p-6">
                    <div className="min-w-0 space-y-4">
                        {upload.assetId ? <QrPhotoUpload assetId={upload.assetId} waiting={upload.waiting} name={name} hasPhoto={Boolean(asset.imageUrl)}>{picture}</QrPhotoUpload> : picture}
                        {upload.signInUrl && <a href={upload.signInUrl} className="flex min-h-[2.75rem] items-center text-sm font-bold text-indigo-700 underline">Staff: sign in to upload a photo</a>}
                    </div>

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
                        <QrUploadSwitch on={upload.on} className="mt-4 border-t border-gray-100 pt-3" />
                    </div>
                </article>
            </main>
        </>
    );
}
