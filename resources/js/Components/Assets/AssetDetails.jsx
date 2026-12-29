import { useState } from 'react';
import AssetAccountabilityHistory from '@/Pages/Admin/AssetAccountabilityHistory';
import AssetSetField from '@/Components/Assets/AssetSetField';
import DetailSection, { FirstFew } from '@/Components/Assets/DetailSection';
import { LoadingImage } from '@/Components/Assets/Loading';
import PhotoViewer from '@/Components/Assets/PhotoViewer';
import PrimaryButton from '@/Components/PrimaryButton';
import assetPhotoUrl, { photoSize } from '@/Utils/assetPhotoUrl';
import { includedInSet, setOf, setPrices } from '@/Utils/assetSets.mjs';
import { calculateDepreciationMonths, getBranchValue, getDepreciationData, isWarrantyExpired, safeFormatDate } from '@/Utils/assetValues';

const peso = amount => `₱${amount.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

/**
 * What the asset details window shows, on the Asset List and on Print Asset Stickers. `asset` and `assets` are rows of
 * the asset list; `assets` needs at least the set the asset is in. setButton and setActions are for pages that change sets.
 */
export default function AssetDetails({ asset, assets, onOpen, onClose, setButton, setActions, canMarkPaper = false }) {
    // By photo, so opening another asset of the set in the same window starts fresh.
    const [largePhoto, setLargePhoto] = useState(null);
    const [failedPhoto, setFailedPhoto] = useState(null);
    const photo = assetPhotoUrl(asset);
    const photoFailed = Boolean(photo) && failedPhoto === photo;
    // Team leader first, then everyone else by name.
    const team = [...(asset.accountable_users || [])].sort((a, b) => Number(b.pivot?.is_team_leader || 0) - Number(a.pivot?.is_team_leader || 0) || a.name.localeCompare(b.name));
    const parts = setOf(asset, assets).parts;
    const pricesOfSet = parts.length ? setPrices(asset, parts) : null;
    const price = parseFloat(asset.total_value || (asset.unit_value * asset.qty)) || 0;
    const priceLabel = pricesOfSet ? 'Price of the whole set' : price > 0 && asset.qty > 1 ? `Price (quantity ${asset.qty})` : 'Price';

    return (
        <div className="p-5 sm:p-8">
            <div className="mb-6 flex items-start justify-between gap-4 border-b border-gray-200 pb-4">
                <div className="min-w-0">
                    <h2 className="break-words text-2xl font-black text-gray-900">{asset.name}</h2>
                    <div className="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1">
                        <p className="text-sm font-bold uppercase tracking-wider text-indigo-600">{asset.asset_tag}</p>
                        {setButton}
                    </div>
                </div>
                <div className="flex shrink-0 flex-col items-end gap-2">
                    <span className={`inline-flex rounded-full border px-3 py-1 text-xs font-bold ${
                    asset.condition === 'Good' ? 'bg-emerald-50 text-emerald-700 border-emerald-200' :
                    asset.condition === 'Broken' ? 'bg-red-50 text-red-700 border-red-200' :
                    asset.condition === 'For Repair' ? 'bg-amber-50 text-amber-700 border-amber-200' :
                    asset.condition === 'Defective' ? 'bg-orange-50 text-orange-700 border-orange-200' :
                    asset.condition === 'For checking' ? 'bg-blue-50 text-blue-700 border-blue-200' :
                    asset.condition === 'Missing' ? 'bg-gray-100 text-gray-700 border-gray-300' :
                    asset.condition === 'Obsolete' ? 'bg-gray-200 text-gray-800 border-gray-400' :
                    'bg-yellow-50 text-yellow-700 border-yellow-200'
                    }`}>
                        {asset.condition || 'Unknown'}
                    </span>
                    <span className="text-xs text-gray-500">
                        Status: <span className="font-bold text-gray-700">{asset.asset_status || 'Assigned'}</span>
                    </span>
                </div>
            </div>

            <AssetSetField asset={asset} assets={assets} onOpen={onOpen}>{setActions}</AssetSetField>

            <PhotoViewer
                photo={photo && largePhoto === photo && !photoFailed ? { src: photoSize(photo, 'small'), fullSrc: photo, name: asset.name, tag: asset.asset_tag } : null}
                onClose={() => setLargePhoto(null)}
            />
            {photo && !photoFailed ? (
                <button
                    type="button"
                    onClick={() => setLargePhoto(photo)}
                    aria-label={`View the photo of ${asset.name || 'this asset'} larger`}
                    className="mb-6 flex w-full items-center gap-4 rounded-xl border border-gray-200 bg-gray-50 p-3 text-left transition hover:border-indigo-300 hover:bg-indigo-50/50 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
                >
                    <LoadingImage
                        src={photoSize(photo, 'small')}
                        alt=""
                        className="h-20 w-24 shrink-0 rounded-lg border border-gray-200 bg-white object-cover"
                        onError={() => setFailedPhoto(photo)}
                    />
                    <span className="min-w-0 flex-1">
                        <span className="block text-sm font-bold text-gray-900">Asset photo</span>
                        <span className="mt-1 block text-xs text-gray-500">Click to view it larger</span>
                    </span>
                    <svg className="h-5 w-5 shrink-0 text-indigo-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true">
                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="1.8" d="M8 3H5a2 2 0 0 0-2 2v3m13-5h3a2 2 0 0 1 2 2v3M3 16v3a2 2 0 0 0 2 2h3m13-5v3a2 2 0 0 1-2 2h-3M9 9h6v6H9z" />
                    </svg>
                </button>
            ) : (
                <div role="status" className="mb-6 flex items-center gap-3 rounded-xl border border-dashed border-gray-200 bg-gray-50 px-4 py-3">
                    <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-white text-gray-400 ring-1 ring-gray-200">
                        <svg className="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true">
                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="1.7" d="M4 5.75A1.75 1.75 0 0 1 5.75 4h12.5A1.75 1.75 0 0 1 20 5.75v12.5A1.75 1.75 0 0 1 18.25 20H5.75A1.75 1.75 0 0 1 4 18.25V5.75Z" />
                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="1.7" d="m5 16 4.5-4.5a1.5 1.5 0 0 1 2.12 0L16 16m-2.5-2.5 1.38-1.38a1.5 1.5 0 0 1 2.12 0L20 15" />
                            <circle cx="9" cy="8.5" r="1.25" strokeWidth="1.7" />
                        </svg>
                    </span>
                    <span className="min-w-0">
                        <span className="block text-sm font-bold text-gray-700">
                            {photoFailed ? 'Photo unavailable' : 'No photo linked to this asset'}
                        </span>
                        <span className="mt-0.5 block text-xs text-gray-500">
                            {photoFailed ? 'The approved OneDrive photo could not be loaded.' : 'An approved OneDrive photo will appear here.'}
                        </span>
                    </span>
                </div>
            )}

            <DetailSection title="Specifications" rows={[
                ['Category', asset.category],
                ['Classification', asset.classification],
                ['Model no.', asset.model_no],
                ...(asset.sticker_code || asset.t_number ? [['Sticker code / T-number', [asset.sticker_code, asset.t_number].filter(Boolean).join(' / ')]] : []),
                ['Serial no.', asset.serial_no],
                ['Color', asset.color],
                ['Remarks', asset.remarks, { wide: true, className: 'whitespace-pre-line text-gray-900' }],
            ]} />

            <DetailSection title="Assignment" rows={[
                ['Assigned to', team.length > 1
                    ? <FirstFew
                        key={asset.id}
                        items={team}
                        limit={6}
                        listClassName="flex flex-wrap gap-2"
                        renderItem={user => <li key={user.id} className="max-w-full break-words rounded-full border border-gray-200 bg-gray-50 px-3 py-1 text-xs text-gray-700">{user.name}{user.pivot?.is_team_leader ? ' (Team Leader)' : ''}</li>}
                    />
                    : team.length
                        ? `${team[0].name}${team[0].pivot?.is_team_leader ? ' (Team Leader)' : ''}`
                        : asset.user?.name || asset.assigned_personnel, { wide: team.length > 1 }],
                ['Accountability', asset.accountability_type === 'shared' ? 'Shared' : 'Individual'],
                ['Branch', getBranchValue(asset.branch)],
                ['Department', asset.department],
                ['Area', asset.area],
            ]} />

            <DetailSection title="Purchase and value" rows={[
                ['Supplier', asset.supplier_name],
                ['Purchase date', asset.purchase_date && safeFormatDate(asset.purchase_date)],
                ...(asset.purchase_date ? [['Depreciation time', calculateDepreciationMonths(asset.purchase_date)]] : []),
                ['Warranty', asset.warranty_expiration && `${isWarrantyExpired(asset.warranty_expiration) ? 'Expired' : 'Until'} ${safeFormatDate(asset.warranty_expiration)}`, { className: isWarrantyExpired(asset.warranty_expiration) ? 'text-red-600' : 'text-gray-900' }],
                [priceLabel, includedInSet(asset)
                    ? `Included in ${setOf(asset, assets).main?.name || 'its set'}`
                    : price > 0 && peso(price)],
                ...(pricesOfSet?.separate > 0 ? [
                    ['Bought separately', peso(pricesOfSet.separate)],
                    ['Total spent on the set', peso(pricesOfSet.total)],
                ] : []),
            ]}>
                {price > 0 && !includedInSet(asset) && (
                    <dl className="mt-3 grid grid-cols-2 gap-2 rounded-lg border border-gray-200 bg-gray-50 px-4 py-3">
                        <div>
                            <dt className="text-xs text-gray-500">Depreciation so far</dt>
                            <dd className="mt-1 whitespace-nowrap text-sm font-bold tabular-nums text-red-600 sm:text-base">−{peso(getDepreciationData(asset).accumulated)}</dd>
                        </div>
                        <div className="text-right">
                            <dt className="text-xs text-gray-500">Current book value</dt>
                            <dd className="mt-1 whitespace-nowrap text-sm font-bold tabular-nums text-emerald-700 sm:text-base">{peso(getDepreciationData(asset).current)}</dd>
                        </div>
                    </dl>
                )}
            </DetailSection>

            <AssetAccountabilityHistory assetId={asset.id} version={asset} canMarkPaper={canMarkPaper} />

            <div className="mt-8 flex flex-wrap justify-end gap-3">
                {asset.image_path && (
                    <a
                        href={route('admin.assets.sticker', asset.id)}
                        className="inline-flex items-center rounded-md border border-indigo-600 bg-indigo-600 px-4 py-2 text-xs font-black uppercase tracking-widest text-white shadow-sm transition hover:bg-indigo-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
                    >
                        Download Sticker PDF
                    </a>
                )}
                <PrimaryButton type="button" onClick={onClose} className="font-black tracking-widest uppercase text-xs">Close</PrimaryButton>
            </div>
        </div>
    );
}
