import React, { useState, useMemo, useEffect } from 'react';
import { Head, useForm, usePage } from '@inertiajs/react';
import SidebarLayout from '@/Layouts/SidebarLayout';
import PrimaryButton from '@/Components/PrimaryButton';
import TextInput from '@/Components/TextInput';
import AssetRegisterForm from '@/Pages/Admin/AssetRegisterForm';
import AssetImageSourceButtons from '@/Pages/Admin/AssetImageSourceButtons';
import PaginationControls from '@/Components/PaginationControls';
import { getAssetLinks } from '@/Config/navigation';
import { Figure } from '@/Components/Assets/ProgressBar';
import useAssetRows, { AssetRowsNotice } from '@/Components/Assets/useAssetRows';

export default function AssetEntry({ assets: firstAssets, assetIds, suppliers = [], departments = [], branches = [], assetOptions = {}, users = [], canEnterAssets = false, canAddAssetRecords = false, canSubmitPhotos = false }) {
    const { auth } = usePage().props;
    const assetLinks = getAssetLinks(auth);
    const assetRows = useAssetRows('entry', firstAssets, assetIds);
    const assets = assetRows.rows;
    // Tier flags from App\Support\AssetAccess; the server checks every action again.
    const access = auth?.user?.asset_access || {};
    const branchOptions = useMemo(() => {
        const branchNames = (Array.isArray(branches) ? branches : [])
            .map(branch => typeof branch === 'object' ? branch?.name : branch)
            .filter(Boolean);
        const assetBranchNames = assets.map(asset => asset.branch).filter(Boolean);
        return [...new Set([...branchNames, ...assetBranchNames])];
    }, [branches, assets]);
    const canAdd = canAddAssetRecords || !!access.canAdd;
    const canEnter = canEnterAssets || !!access.canOpenEntry;
    const canPhoto = canSubmitPhotos || !!access.canSubmitPhotos;

    // Tabs: Register New Asset and Submit Photo. Both stay mounted so a half-filled form survives a tab switch.
    const [activeTab, setActiveTab] = useState(canAdd ? 'register' : 'photo');
    const tabs = [canAdd && { key: 'register', label: 'Register New Asset' }, canPhoto && { key: 'photo', label: 'Submit Photo' }].filter(Boolean);
    const currentTab = tabs.some(tab => tab.key === activeTab) ? activeTab : (tabs[0]?.key || 'register');

    // Form for photo submission
    const [search, setSearch] = useState('');
    const [photoBranch, setPhotoBranch] = useState('');
    const [successMessage, setSuccessMessage] = useState('');
    const [previewUrl, setPreviewUrl] = useState('');
    const form = useForm({ asset_id: '', photo: null });

    useEffect(() => {
        const currentUrl = new URL(window.location.href);
        const requestedAssetId = currentUrl.searchParams.get('asset_id');
        const requestedAsset = assets.find(asset => String(asset.id) === String(requestedAssetId));
        if (!requestedAsset) return;

        setActiveTab('photo');
        setPhotoBranch(requestedAsset.branch || '');
        setSearch(requestedAsset.asset_tag || requestedAsset.name || '');
        form.setData('asset_id', requestedAsset.id);
        currentUrl.searchParams.delete('asset_id');
        window.history.replaceState(
            window.history.state,
            '',
            `${currentUrl.pathname}${currentUrl.search}${currentUrl.hash}`
        );
    }, [assets]);

    // Searchable asset list
    const selectedAssetId = form.data.asset_id;
    const photoEligibleAssets = useMemo(() => assets.filter(asset => (
        (!asset.image_path && !asset.has_approved_photo && !asset.has_pending_photo) ||
        String(asset.id) === String(selectedAssetId)
    )), [assets, selectedAssetId]);
    const allMatches = useMemo(() => photoEligibleAssets.filter(asset =>
        (!photoBranch || String(asset.branch || '').trim().toLowerCase() === photoBranch.trim().toLowerCase()) &&
        `${asset.name} ${asset.asset_tag}`.toLowerCase().includes(search.trim().toLowerCase())
    ), [photoEligibleAssets, search, photoBranch]);

    // Same paging as the other asset lists: 10 per page, and while searching or filtering the page grows to fit every match.
    const [photoPage, setPhotoPage] = useState(1);
    const isFilteringPhotos = Boolean(search.trim() || photoBranch);
    const photoPageSize = isFilteringPhotos ? Math.max(10, allMatches.length) : 10;
    const photoTotalPages = Math.max(1, Math.ceil(allMatches.length / photoPageSize));
    const matches = useMemo(() => allMatches.slice((photoPage - 1) * photoPageSize, photoPage * photoPageSize), [allMatches, photoPage, photoPageSize]);
    useEffect(() => { setPhotoPage(1); }, [search, photoBranch]);
    useEffect(() => { if (photoPage > photoTotalPages) setPhotoPage(photoTotalPages); }, [photoPage, photoTotalPages]);

    // Progress: which assets (in the chosen branch, or all) already have a photo, are waiting for IT review, or still need one.
    const selectedAsset = assets.find(asset => String(asset.id) === String(selectedAssetId));
    const sameBranch = (asset, name) => String(asset.branch || '').trim().toLowerCase() === String(name || '').trim().toLowerCase();
    const hasPhoto = asset => Boolean(asset.image_path) || Boolean(asset.has_approved_photo);
    const progress = useMemo(() => {
        const scoped = assets.filter(asset => !photoBranch || sameBranch(asset, photoBranch));
        const withPhoto = scoped.filter(hasPhoto).length;
        const pending = scoped.filter(asset => !hasPhoto(asset) && asset.has_pending_photo).length;
        const total = scoped.length;
        const needed = total - withPhoto - pending;
        return { total, withPhoto, pending, needed, percent: total ? Math.round(((withPhoto + pending) / total) * 100) : 0 };
    }, [assets, photoBranch]);
    const branchProgress = useMemo(() => branchOptions.map(name => {
        const rows = assets.filter(asset => sameBranch(asset, name));
        const submitted = rows.filter(asset => hasPhoto(asset) || asset.has_pending_photo).length;
        return { name, total: rows.length, needed: rows.length - submitted, percent: rows.length ? Math.round((submitted / rows.length) * 100) : 0 };
    }).filter(branch => assetRows.loading || branch.total > 0), [assets, branchOptions, assetRows.loading]);

    const choosePhoto = file => {
        form.setData('photo', file);
        form.clearErrors('photo');
        setPreviewUrl(file ? URL.createObjectURL(file) : '');
    };

    const submit = event => {
        event.preventDefault();
        setSuccessMessage('');
        form.post(route('asset-photo-review.submit'), {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                form.reset('asset_id', 'photo');
                setPreviewUrl('');
                setSearch('');
                setSuccessMessage('Photo submitted successfully and is now waiting for IT review.');
            }
        });
    };

    if (!canEnter) {
        return <SidebarLayout activeModule="Assets" sidebarLinks={assetLinks} header={<h2 className="font-semibold text-xl text-gray-800">Asset Entry</h2>}>
            <Head title="Asset Entry" />
            <div className="min-h-[calc(100dvh-8rem)] pt-2 pb-[calc(env(safe-area-inset-bottom)+2rem)] px-4 sm:px-6 lg:px-8">
                <section className="mx-auto max-w-4xl rounded-2xl border border-gray-100 bg-gray-50 p-6 shadow-sm">
                    <h1 className="text-xl font-black text-gray-900">Asset Entry</h1>
                    <p className="mt-2 text-sm text-gray-500">You do not have permission to access asset entry. Contact your administrator for access.</p>
                </section>
            </div>
        </SidebarLayout>;
    }

    return <SidebarLayout activeModule="Assets" sidebarLinks={assetLinks} header={<h2 className="font-semibold text-xl text-gray-800">Asset Entry</h2>}>
        <Head title="Asset Entry" />
        <div className="min-h-[calc(100dvh-8rem)] pt-2 pb-[calc(env(safe-area-inset-bottom)+2rem)] max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            {tabs.length > 1 && (
                <div role="tablist" aria-label="Asset entry" className="flex gap-1 border-b border-gray-200">
                    {tabs.map(tab => (
                        <button
                            key={tab.key}
                            type="button"
                            role="tab"
                            id={`entry-tab-${tab.key}`}
                            aria-selected={currentTab === tab.key}
                            aria-controls={`entry-panel-${tab.key}`}
                            onClick={() => setActiveTab(tab.key)}
                            className={`-mb-px flex-1 border-b-2 px-5 py-3 text-center text-sm font-black transition-colors sm:flex-none ${currentTab === tab.key ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700'}`}
                        >{tab.label}</button>
                    ))}
                </div>
            )}

            {/* Authorized entry users register new assets inline (same form as Asset Overview). */}
            {canAdd && (
                <div role="tabpanel" id="entry-panel-register" aria-labelledby="entry-tab-register" hidden={currentTab !== 'register'}>
                    <AssetRegisterForm
                        assets={assets}
                        departments={departments}
                        branches={branches}
                        assetOptions={assetOptions}
                        users={users}
                    />
                </div>
            )}

            {/* Photo Capture Section */}
            {canPhoto && <section role="tabpanel" id="entry-panel-photo" aria-labelledby="entry-tab-photo" hidden={currentTab !== 'photo'} className="rounded-2xl border border-indigo-100 bg-white p-4 shadow-sm sm:p-6">
                <form onSubmit={submit} className="space-y-5">
                    <div>
                        <h1 className="text-lg font-black text-gray-900">Submit an asset photo</h1>
                        <p className="mt-1 text-sm text-gray-500">Use the phone camera or choose an existing image. Photos remain private until IT approves them. Assets with an existing or pending photo are hidden from this selection.</p>
                    </div>
                    {successMessage && <div role="status" className="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-bold text-emerald-800">{successMessage}</div>}

                    <AssetRowsNotice rows={assetRows} className="" />

                    {/* Progress: what still needs a photo, for the chosen branch (or all). Tap a branch below to work on it. */}
                    <div className="rounded-xl border border-gray-200 bg-gray-50 p-4">
                        <div className="flex flex-wrap items-end justify-between gap-2">
                            <div>
                                <p className="text-xs font-black uppercase tracking-wide text-gray-500">Photo progress · {photoBranch || 'All branches'}</p>
                                <p className="mt-1 text-2xl font-black text-gray-900"><Figure loading={assetRows.loading}>{progress.needed}</Figure> <span className="text-sm font-bold text-gray-500">still need a photo</span></p>
                            </div>
                            <p className="text-sm font-bold text-gray-700"><Figure loading={assetRows.loading}>{progress.withPhoto + progress.pending} of {progress.total} done ({progress.percent}%)</Figure></p>
                        </div>
                        <div
                            role="progressbar"
                            aria-hidden={assetRows.loading}
                            aria-label="Assets with a photo"
                            aria-valuemin={0}
                            aria-valuemax={progress.total}
                            aria-valuenow={progress.withPhoto + progress.pending}
                            className="mt-3 flex h-3 w-full overflow-hidden rounded-full bg-gray-200"
                        >
                            <div className={`h-full bg-emerald-500 ${assetRows.loading ? '' : 'bar-fill'}`} style={{ width: `${progress.total && !assetRows.loading ? (progress.withPhoto / progress.total) * 100 : 0}%` }} />
                            <div className={`h-full bg-amber-400 ${assetRows.loading ? '' : 'bar-fill'}`} style={{ width: `${progress.total && !assetRows.loading ? (progress.pending / progress.total) * 100 : 0}%` }} />
                        </div>
                        <div className="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-xs font-bold text-gray-600">
                            <span className="inline-flex items-center gap-1"><span className="h-2.5 w-2.5 rounded-full bg-emerald-500" />With photo <Figure loading={assetRows.loading}>{progress.withPhoto}</Figure></span>
                            <span className="inline-flex items-center gap-1"><span className="h-2.5 w-2.5 rounded-full bg-amber-400" />Waiting for IT review <Figure loading={assetRows.loading}>{progress.pending}</Figure></span>
                            <span className="inline-flex items-center gap-1"><span className="h-2.5 w-2.5 rounded-full bg-gray-300" />Still needed <Figure loading={assetRows.loading}>{progress.needed}</Figure></span>
                        </div>
                        {!photoBranch && branchProgress.length > 1 && (
                            <div className="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-3">
                                {branchProgress.map(branch => (
                                    <button
                                        type="button"
                                        key={branch.name}
                                        onClick={() => { setPhotoBranch(branch.name); form.setData('asset_id', ''); }}
                                        className="rounded-lg border border-gray-200 bg-white p-3 text-left hover:border-indigo-300 hover:bg-indigo-50"
                                    >
                                        <span className="flex items-center justify-between gap-2 text-sm font-black text-gray-900"><span>{branch.name}</span><span className="text-xs font-bold text-gray-500"><Figure loading={assetRows.loading}>{branch.needed} left</Figure></span></span>
                                        <span className="mt-2 block h-1.5 w-full overflow-hidden rounded-full bg-gray-200"><span className="block h-full bg-indigo-500" style={{ width: `${assetRows.loading ? 0 : branch.percent}%` }} /></span>
                                    </button>
                                ))}
                            </div>
                        )}
                    </div>

                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <label htmlFor="photo-capture-branch" className="block text-sm font-bold text-gray-700">Branch</label>
                            <select
                                id="photo-capture-branch"
                                value={photoBranch}
                                onChange={event => {
                                    setPhotoBranch(event.target.value);
                                    form.setData('asset_id', '');
                                }}
                                className="mt-1 w-full rounded-md border-gray-300 py-3 text-base sm:py-2 sm:text-sm"
                            >
                                <option value="">All branches</option>
                                {branchOptions.map(branch => <option key={branch} value={branch}>{branch}</option>)}
                            </select>
                        </div>
                        <div>
                            <label className="block text-sm font-bold text-gray-700">Search & Select Asset</label>
                            <TextInput value={search} onChange={event => setSearch(event.target.value)} className="mt-1 w-full !py-3 !text-base sm:!py-2 sm:!text-sm" placeholder="Search by asset tag or name" />
                        </div>
                    </div>
                    <div>
                        <div className="mt-2 rounded-md border sm:max-h-[28rem] sm:overflow-y-auto">
                            {matches.map(asset => (
                                <button
                                    type="button"
                                    key={asset.id}
                                    onClick={() => form.setData('asset_id', asset.id)}
                                    aria-pressed={String(form.data.asset_id) === String(asset.id)}
                                    className={`flex min-h-[3.5rem] w-full items-center justify-between gap-3 border-b border-gray-100 px-3 py-3 text-left text-sm last:border-b-0 hover:bg-indigo-50 ${String(form.data.asset_id) === String(asset.id) ? 'bg-indigo-50 ring-2 ring-inset ring-indigo-500' : ''}`}
                                >
                                    <span className="min-w-0">
                                        <span className="block break-words font-black text-gray-900">{asset.name}</span>
                                        <span className="block truncate text-xs text-gray-500"><span className="font-mono font-bold">{asset.asset_tag}</span>{asset.branch ? ` · ${asset.branch}` : ''}</span>
                                    </span>
                                    {String(form.data.asset_id) === String(asset.id) && <span className="shrink-0 rounded-full bg-indigo-600 px-2.5 py-1 text-xs font-black text-white">Selected</span>}
                                </button>
                            ))}
                            {matches.length === 0 && (
                                <div className="px-3 py-2 text-sm text-gray-500">
                                    {assetRows.loading ? 'No match in the assets loaded so far.' : photoEligibleAssets.length === 0
                                        ? 'All assets already have a photo or are waiting for photo review.'
                                        : (search || photoBranch)
                                            ? 'No matching assets without a submitted photo were found.'
                                            : 'No assets available for photo submission.'}
                                </div>
                            )}
                        </div>
                        <div className="mt-2 flex flex-wrap items-center justify-between gap-3">
                            <p className="text-sm font-medium text-gray-500">Showing <span className="font-bold text-gray-900">{allMatches.length ? ((photoPage - 1) * photoPageSize) + 1 : 0}–{Math.min(photoPage * photoPageSize, allMatches.length)}</span> of <span className="font-bold text-gray-900">{allMatches.length}</span> asset(s) without a photo.</p>
                            <PaginationControls currentPage={photoPage} totalPages={photoTotalPages} onChange={page => setPhotoPage(Math.max(1, Math.min(photoTotalPages, page)))} />
                        </div>
                    </div>

                    <div>
                        {selectedAsset && <p className="mb-2 rounded-lg bg-indigo-50 px-3 py-2 text-sm font-bold text-indigo-900">Photo for: <span className="font-mono">{selectedAsset.asset_tag}</span> — {selectedAsset.name}</p>}
                        <label className="block text-sm font-bold text-gray-700">Take a photo or upload one</label>
                        <div className="mt-2"><AssetImageSourceButtons onSelect={choosePhoto} /></div>
                        <p className="mt-1 text-xs text-gray-500">Choose an existing image or take a picture. JPG, PNG, or WebP photos up to 10 MB are accepted.</p>
                        {previewUrl && <div className="mt-3 rounded-lg border bg-gray-50 p-3"><p className="mb-2 text-xs font-black uppercase tracking-wide text-gray-500">Photo preview</p><img src={previewUrl} alt="Selected asset preview" className="max-h-64 w-full rounded-md object-contain" /></div>}
                        {form.errors.photo && <p className="mt-1 text-sm font-bold text-red-600">{form.errors.photo}</p>}
                    </div>

                    <div className={`z-10 -mx-4 border-t ${form.data.asset_id && form.data.photo ? 'sticky bottom-0' : ''} border-gray-200 bg-white/95 px-4 py-3 pb-[calc(env(safe-area-inset-bottom)+0.75rem)] backdrop-blur sm:static sm:mx-0 sm:border-0 sm:bg-transparent sm:p-0 sm:backdrop-blur-none`}>
                        <PrimaryButton className="w-full justify-center !py-3 text-sm sm:w-auto sm:!py-2" disabled={form.processing || !form.data.asset_id || !form.data.photo}>{form.processing ? 'Submitting…' : 'Submit for review'}</PrimaryButton>
                    </div>
                </form>
            </section>}
        </div>
    </SidebarLayout>;
}
