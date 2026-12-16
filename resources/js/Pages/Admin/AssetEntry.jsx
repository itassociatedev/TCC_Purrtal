import React, { useState, useMemo, useEffect } from 'react';
import { Head, useForm, usePage } from '@inertiajs/react';
import SidebarLayout from '@/Layouts/SidebarLayout';
import PrimaryButton from '@/Components/PrimaryButton';
import TextInput from '@/Components/TextInput';
import AssetRegisterForm from '@/Pages/Admin/AssetRegisterForm';
import AssetImageSourceButtons from '@/Pages/Admin/AssetImageSourceButtons';
import { getAssetLinks } from '@/Config/navigation';

export default function AssetEntry({ assets = [], suppliers = [], departments = [], branches = [], assetOptions = {}, users = [], leaderUserIds = [], canEnterAssets = false, canAddAssetRecords = false, canSubmitPhotos = false }) {
    const { auth } = usePage().props;
    const assetLinks = getAssetLinks(auth);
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
    const matches = useMemo(() => photoEligibleAssets.filter(asset =>
        (!photoBranch || String(asset.branch || '').trim().toLowerCase() === photoBranch.trim().toLowerCase()) &&
        `${asset.name} ${asset.asset_tag}`.toLowerCase().includes(search.toLowerCase())
    ).slice(0, 30), [photoEligibleAssets, search, photoBranch]);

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
                            className={`-mb-px border-b-2 px-5 py-3 text-sm font-black transition-colors ${currentTab === tab.key ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700'}`}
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
                        leaderUserIds={leaderUserIds}
                    />
                </div>
            )}

            {/* Photo Capture Section */}
            {canPhoto && <section role="tabpanel" id="entry-panel-photo" aria-labelledby="entry-tab-photo" hidden={currentTab !== 'photo'} className="rounded-2xl border border-indigo-100 bg-white p-6 shadow-sm">
                <form onSubmit={submit} className="space-y-5">
                    <div>
                        <h1 className="text-lg font-black text-gray-900">Submit an asset photo</h1>
                        <p className="mt-1 text-sm text-gray-500">Use the phone camera or choose an existing image. Photos remain private until IT approves them. Assets with an existing or pending photo are hidden from this selection.</p>
                    </div>
                    {successMessage && <div role="status" className="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-bold text-emerald-800">{successMessage}</div>}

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
                                className="mt-1 w-full rounded-md border-gray-300"
                            >
                                <option value="">All branches</option>
                                {branchOptions.map(branch => <option key={branch} value={branch}>{branch}</option>)}
                            </select>
                        </div>
                        <div>
                            <label className="block text-sm font-bold text-gray-700">Search & Select Asset</label>
                            <TextInput value={search} onChange={event => setSearch(event.target.value)} className="mt-1 w-full" placeholder="Search by asset tag or name" />
                        </div>
                    </div>
                    <div>
                        <div className="mt-2 max-h-48 overflow-y-auto border rounded-md">
                            {matches.map(asset => (
                                <button
                                    type="button"
                                    key={asset.id}
                                    onClick={() => form.setData('asset_id', asset.id)}
                                    className={`block w-full text-left px-3 py-2 text-sm hover:bg-indigo-50 ${String(form.data.asset_id) === String(asset.id) ? 'bg-indigo-50 font-bold' : ''}`}
                                >
                                    {asset.asset_tag} — {asset.name}{asset.branch ? ` · ${asset.branch}` : ''}
                                </button>
                            ))}
                            {matches.length === 0 && (
                                <div className="px-3 py-2 text-sm text-gray-500">
                                    {photoEligibleAssets.length === 0
                                        ? 'All assets already have a photo or are waiting for photo review.'
                                        : (search || photoBranch)
                                            ? 'No matching assets without a submitted photo were found.'
                                            : 'No assets available for photo submission.'}
                                </div>
                            )}
                        </div>
                    </div>

                    <div>
                        <label className="block text-sm font-bold text-gray-700">Take a photo or upload one</label>
                        <div className="mt-2"><AssetImageSourceButtons onSelect={choosePhoto} /></div>
                        <p className="mt-1 text-xs text-gray-500">Choose an existing image or take a picture. JPG, PNG, or WebP photos up to 10 MB are accepted.</p>
                        {previewUrl && <div className="mt-3 rounded-lg border bg-gray-50 p-3"><p className="mb-2 text-xs font-black uppercase tracking-wide text-gray-500">Photo preview</p><img src={previewUrl} alt="Selected asset preview" className="max-h-64 w-full rounded-md object-contain" /></div>}
                        {form.errors.photo && <p className="mt-1 text-sm font-bold text-red-600">{form.errors.photo}</p>}
                    </div>

                    <PrimaryButton disabled={form.processing || !form.data.asset_id || !form.data.photo}>{form.processing ? 'Submitting…' : 'Submit for review'}</PrimaryButton>
                </form>
            </section>}
        </div>
    </SidebarLayout>;
}
