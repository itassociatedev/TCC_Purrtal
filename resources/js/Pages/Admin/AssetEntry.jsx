import React, { useState, useMemo, useEffect, useSyncExternalStore } from 'react';
import { Head, router, usePage } from '@inertiajs/react';
import SidebarLayout from '@/Layouts/SidebarLayout';
import TextInput from '@/Components/TextInput';
import AssetRegisterForm from '@/Pages/Admin/AssetRegisterForm';
import PageNumberInput from '@/Components/PageNumberInput';
import PaginationControls from '@/Components/PaginationControls';
import { getAssetLinks } from '@/Config/navigation';
import { Figure } from '@/Components/Assets/ProgressBar';
import PhotoRound, { RefusedPhotos, sendingText } from '@/Components/Assets/PhotoRound';
import PhotoTray, { ChoosePhoto } from '@/Components/Assets/PhotoTray';
import { photoTrayFor } from '@/Utils/preparePhoto';
import { photoQueueFor } from '@/Utils/photoQueue.mjs';
import { addToRound, again, loadRound, placeInRound, saveRound } from '@/Utils/photoRound.mjs';
import { choicesIn, matchesChoice } from '@/Utils/filterOptions.mjs';
import useConfirm from '@/Utils/useConfirm';
import useLeaveWarning from '@/Utils/useLeaveWarning';
import { useLiveProps } from '@/Utils/useLive';
import useAssetRows, { AssetRowsNotice } from '@/Components/Assets/useAssetRows';

const areaOf = asset => asset.area;
const peopleOf = asset => asset.assigned_to;

/** Never says 0% when something was sent, or 100% while something is missing. */
const shareOf = (part, total) => (part && part * 100 < total ? 'less than 1%' : `${total ? Math.floor((part / total) * 100) : 0}%`);

/** Green has a photo, orange waits for review. A few among thousands would be thinner than a hair, so each keeps a visible width. */
function PhotoBar({ withPhoto, pending, total, loading, className }) {
    return (
        <span className={`flex w-full overflow-hidden rounded-full bg-gray-200 ${className}`}>
            {[[withPhoto, 'bg-emerald-500'], [pending, 'bg-amber-400']].map(([count, color]) => (
                <span key={color} className={`block h-full transition-[width] duration-300 ${color} ${loading ? '' : 'bar-fill'}`} style={{ width: `${total && !loading ? (count / total) * 100 : 0}%`, minWidth: count && !loading ? '8px' : 0 }} />
            ))}
        </span>
    );
}

export default function AssetEntry({ assets: firstAssets, assetIds, suppliers = [], departments = [], branches = [], assetOptions = {}, users = [], homeBranch = null, canEnterAssets = false, canAddAssetRecords = false, canSubmitPhotos = false }) {
    const { auth } = usePage().props;
    const assetLinks = getAssetLinks(auth);
    const assetRows = useAssetRows('entry', firstAssets, assetIds);
    useLiveProps(['approvals', 'settings'], ['rejectedPhotoSubmissions', 'assetOptions', 'branches']);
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

    // Photo round: the ticked assets, in the order they were ticked, are photographed one after another.
    const [search, setSearch] = useState('');
    const [photoBranch, setPhotoBranch] = useState('');
    const [photoArea, setPhotoArea] = useState(null); // { key, label }, as in the list of choices
    const [photoPerson, setPhotoPerson] = useState(null);
    const chooseBranch = name => { setPhotoBranch(name); setPhotoArea(null); setPhotoPerson(null); };
    const [picked, setPicked] = useState([]);
    const [retakeId, setRetakeId] = useState(null);
    const [round, setRound] = useState(() => loadRound(auth?.user?.id));
    const [roundOpen, setRoundOpen] = useState(() => Boolean(canPhoto && round));
    const [confirmDialog, askConfirm] = useConfirm();
    const queue = photoQueueFor(auth?.user?.id);
    const sending = useSyncExternalStore(queue.subscribe, queue.snapshot);
    const tray = photoTrayFor(auth?.user?.id);
    const trayState = useSyncExternalStore(tray.subscribe, tray.snapshot);
    const [choosing, setChoosing] = useState(null); // { ids, at }: the ticked assets, each getting a photo that is already here
    useLeaveWarning(!sending.kept || !trayState.kept || Boolean(trayState.adding));

    const changeRound = next => { saveRound(auth?.user?.id, next); setRound(next); };
    const startRound = chosen => {
        changeRound(addToRound(round, chosen));
        setPicked([]);
        setRoundOpen(true);
    };
    const endRound = () => { changeRound(null); setRoundOpen(false); };
    const retake = photo => {
        queue.remove(photo.key);
        changeRound(again(addToRound(round, [assets.find(asset => asset.id === photo.asset.id) || photo.asset]), [photo.asset.id]));
        setRoundOpen(true);
    };
    const backToTray = async photo => {
        const file = await queue.file(photo.key);
        if (!file) return;
        await tray.add([file]);
        await queue.remove(photo.key);
    };
    const unsent = sending.photos.filter(photo => photo.state !== 'refused').length;
    // Once everything is sent and the round is over, the list is read again and shows these assets as waiting for review.
    useEffect(() => {
        if (round || unsent || !sending.sent.length) return;
        const keys = sending.sent.map(photo => photo.key);
        router.reload({ only: ['assets', 'assetIds'], onSuccess: () => queue.forgetSent(keys) });
    }, [round, unsent, sending.sent]);

    useEffect(() => {
        const currentUrl = new URL(window.location.href);
        const requestedAssetId = currentUrl.searchParams.get('asset_id');
        const requestedAsset = assets.find(asset => String(asset.id) === String(requestedAssetId));
        if (!requestedAsset) return;

        setActiveTab('photo');
        chooseBranch(requestedAsset.branch || '');
        setSearch(requestedAsset.asset_tag || requestedAsset.name || '');
        setRetakeId(requestedAsset.id);
        setPicked([requestedAsset.id]);
        currentUrl.searchParams.delete('asset_id');
        window.history.replaceState(
            window.history.state,
            '',
            `${currentUrl.pathname}${currentUrl.search}${currentUrl.hash}`
        );
    }, [assets]);

    // Searchable asset list
    const onPhone = useMemo(() => new Set([...sending.photos.map(photo => photo.asset.id), ...sending.sent.map(photo => photo.id)]), [sending.photos, sending.sent]);
    const photoEligibleAssets = useMemo(() => assets.filter(asset => !onPhone.has(asset.id) && (
        (!asset.image_path && !asset.has_approved_photo && !asset.has_pending_photo) || asset.id === retakeId
    )), [assets, onPhone, retakeId]);
    // Area and Assigned To belong to one branch, so they show only after it is chosen, with what is in that branch.
    const branchAssets = useMemo(() => photoEligibleAssets.filter(asset => !photoBranch || String(asset.branch || '').trim().toLowerCase() === photoBranch.trim().toLowerCase()), [photoEligibleAssets, photoBranch]);
    const areaAssets = useMemo(() => branchAssets.filter(asset => matchesChoice(asset, areaOf, photoArea?.key)), [branchAssets, photoArea]);
    const areaChoices = useMemo(() => (photoBranch ? choicesIn(branchAssets, areaOf, 'No area', photoArea) : []), [photoBranch, branchAssets, photoArea]);
    const personChoices = useMemo(() => (photoBranch ? choicesIn(areaAssets, peopleOf, 'Unassigned', photoPerson) : []), [photoBranch, areaAssets, photoPerson]);
    const allMatches = useMemo(() => areaAssets.filter(asset =>
        matchesChoice(asset, peopleOf, photoPerson?.key) &&
        `${asset.name} ${asset.asset_tag}`.toLowerCase().includes(search.trim().toLowerCase())
    ), [areaAssets, search, photoPerson]);

    // Same paging as the asset list (New-Miel): 10 per page; while searching or filtering, a chosen number of rows or every match.
    const [photoPage, setPhotoPage] = useState(1);
    const [photoRows, setPhotoRows] = useState(10);
    const [showAllMatches, setShowAllMatches] = useState(false);
    const isFilteringPhotos = Boolean(search.trim() || photoBranch);
    const photoPageSize = !isFilteringPhotos ? 10 : showAllMatches ? Math.max(10, allMatches.length) : photoRows;
    const photoTotalPages = Math.max(1, Math.ceil(allMatches.length / photoPageSize));
    const matches = useMemo(() => allMatches.slice((photoPage - 1) * photoPageSize, photoPage * photoPageSize), [allMatches, photoPage, photoPageSize]);
    useEffect(() => { setPhotoPage(1); }, [search, photoBranch, photoArea, photoPerson]);
    useEffect(() => { if (photoPage > photoTotalPages) setPhotoPage(photoTotalPages); }, [photoPage, photoTotalPages]);

    const togglePicked = id => setPicked(old => (old.includes(id) ? old.filter(one => one !== id) : [...old, id]));
    // Picks stay when the page or the filters change, so "all" can reach past the page that is shown.
    const isPicked = list => { const ids = new Set(picked); return list.length > 0 && list.every(asset => ids.has(asset.id)); };
    const toggleList = list => {
        const ids = new Set(list.map(asset => asset.id));
        setPicked(old => (isPicked(list) ? old.filter(id => !ids.has(id)) : [...new Set([...old, ...ids])]));
    };
    const pickedAssets = useMemo(() => {
        const byId = new Map(photoEligibleAssets.map(asset => [asset.id, asset]));
        return picked.map(id => byId.get(id)).filter(Boolean);
    }, [picked, photoEligibleAssets]);
    const pickedPlace = useMemo(() => new Map(pickedAssets.map((asset, index) => [asset.id, index + 1])), [pickedAssets]);
    const unmatchedPhotos = trayState.rows.filter(row => !row.asset).length;
    const choosingAsset = choosing && photoEligibleAssets.find(asset => asset.id === choosing.ids[choosing.at]);
    const chooseNext = () => setChoosing(now => (now.at + 1 < now.ids.length ? { ...now, at: now.at + 1 } : null));
    // The asset got a photo from someone else meanwhile.
    useEffect(() => { if (choosing && !choosingAsset) chooseNext(); }, [choosing, choosingAsset]);
    const choosePhoto = row => {
        tray.match(row.key, choosingAsset);
        setPicked(old => old.filter(id => id !== choosingAsset.id));
        unmatchedPhotos > 1 ? chooseNext() : setChoosing(null);
    };
    const roundPlace = round && placeInRound(round);

    // Progress: which assets (in the chosen branch, or all) already have a photo, are waiting for IT review, or still need one.
    const sameBranch = (asset, name) => String(asset.branch || '').trim().toLowerCase() === String(name || '').trim().toLowerCase();
    const hasPhoto = asset => Boolean(asset.image_path) || Boolean(asset.has_approved_photo);
    const progress = useMemo(() => {
        const scoped = assets.filter(asset => !photoBranch || sameBranch(asset, photoBranch));
        const withPhoto = scoped.filter(hasPhoto).length;
        const pending = scoped.filter(asset => !hasPhoto(asset) && asset.has_pending_photo).length;
        const total = scoped.length;
        return { total, withPhoto, pending, needed: total - withPhoto - pending };
    }, [assets, photoBranch]);
    const branchProgress = useMemo(() => branchOptions.map(name => {
        const rows = assets.filter(asset => sameBranch(asset, name));
        const withPhoto = rows.filter(hasPhoto).length;
        const pending = rows.filter(asset => !hasPhoto(asset) && asset.has_pending_photo).length;
        return { name, total: rows.length, withPhoto, pending, needed: rows.length - withPhoto - pending };
    }).filter(branch => assetRows.loading || branch.total > 0), [assets, branchOptions, assetRows.loading]);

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
        {confirmDialog}
        {canPhoto && round && roundOpen && <PhotoRound round={round} queue={queue} sending={sending} onChange={changeRound} onRetake={retake} onClose={() => setRoundOpen(false)} onFinish={endRound} />}
        {choosingAsset && <ChoosePhoto asset={choosingAsset} number={choosing.at + 1} total={choosing.ids.length} rows={trayState.rows} onChoose={choosePhoto} onSkip={chooseNext} onClose={() => setChoosing(null)} />}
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
                        homeBranch={homeBranch}
                    />
                </div>
            )}

            {/* Photo Capture Section */}
            {canPhoto && <section role="tabpanel" id="entry-panel-photo" aria-labelledby="entry-tab-photo" hidden={currentTab !== 'photo'} className="rounded-2xl border border-indigo-100 bg-white p-4 shadow-sm sm:p-6">
                <div className="space-y-5">
                    <div>
                        <h1 className="text-lg font-black text-gray-900">Submit asset photos</h1>
                        <p className="mt-1 text-sm text-gray-500">Tick one or more assets, then take their photos one after another. You can also use photos you already have. Photos remain private until IT approves them. Assets with an existing or pending photo are hidden from this selection.</p>
                    </div>
                    {round && (
                        <div className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-indigo-200 bg-indigo-50 px-4 py-3">
                            <p className="text-sm font-bold text-indigo-900">{roundPlace.left ? `Photo round paused: ${roundPlace.left} of ${roundPlace.total} left.` : 'Your photo round is done.'}</p>
                            <span className="flex flex-wrap gap-2">
                                {roundPlace.left > 0 && <button type="button" onClick={() => askConfirm({ title: 'End this photo round?', message: 'Photos you already took are kept and sent. The assets without a photo go back to the list.', confirmText: 'End round', cancelText: 'Keep round', onConfirm: endRound })} className="min-h-[2.75rem] px-2 text-sm font-bold text-indigo-900 underline">End round</button>}
                                <button type="button" onClick={() => setRoundOpen(true)} className="min-h-[2.75rem] rounded-md bg-indigo-600 px-4 text-sm font-bold text-white hover:bg-indigo-700">{roundPlace.left ? 'Continue' : 'See result'}</button>
                            </span>
                        </div>
                    )}
                    {sendingText(sending) && (
                        <p role="status" className="rounded-lg border border-gray-200 bg-gray-50 px-4 py-3 text-sm text-gray-700">
                            {sendingText(sending)} {sending.signedOut
                                ? <button type="button" onClick={() => queue.retry()} className="font-bold underline">Try again</button>
                                : sending.kept ? 'You can keep working while Purrtal is open.' : 'Keep this page open, because this phone could not store them.'}
                        </p>
                    )}
                    <RefusedPhotos photos={sending.photos} onRetry={photo => queue.retry(photo.key)} onRetake={retake} onReturn={backToTray} onRemove={photo => queue.remove(photo.key)} />

                    <PhotoTray tray={tray} state={trayState} queue={queue} assets={assets} free={photoEligibleAssets} loading={assetRows.loading} active={currentTab === 'photo'} askConfirm={askConfirm} />

                    <AssetRowsNotice rows={assetRows} className="" />

                    {/* Progress: what still needs a photo, for the chosen branch (or all). Tap a branch below to work on it. */}
                    <div className="rounded-xl border border-gray-200 bg-gray-50 p-4">
                        <div className="flex flex-wrap items-end justify-between gap-2">
                            <div>
                                <p className="text-xs font-black uppercase tracking-wide text-gray-500">Photo progress · {photoBranch || 'All branches'}</p>
                                <p className="mt-1 text-2xl font-black text-gray-900"><Figure loading={assetRows.loading}>{progress.needed}</Figure> <span className="text-sm font-bold text-gray-500">still need a photo</span></p>
                            </div>
                            <p className="text-sm font-bold text-gray-700"><Figure loading={assetRows.loading}>{(progress.withPhoto + progress.pending).toLocaleString()} of {progress.total.toLocaleString()} submitted ({shareOf(progress.withPhoto + progress.pending, progress.total)})</Figure></p>
                        </div>
                        <div
                            role="progressbar"
                            aria-hidden={assetRows.loading}
                            aria-label="Assets with a photo or waiting for review"
                            aria-valuemin={0}
                            aria-valuemax={progress.total}
                            aria-valuenow={progress.withPhoto + progress.pending}
                            aria-valuetext={`${progress.withPhoto} with a photo, ${progress.pending} waiting for IT review, ${progress.needed} still needed`}
                            className="mt-3"
                        >
                            <PhotoBar {...progress} loading={assetRows.loading} className="h-3" />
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
                                        onClick={() => chooseBranch(branch.name)}
                                        className="rounded-lg border border-gray-200 bg-white p-3 text-left hover:border-indigo-300 hover:bg-indigo-50"
                                    >
                                        <span className="flex items-center justify-between gap-2 text-sm font-black text-gray-900"><span>{branch.name}</span><span className="text-xs font-bold text-gray-500"><Figure loading={assetRows.loading}>{branch.needed} left</Figure></span></span>
                                        <PhotoBar {...branch} loading={assetRows.loading} className="mt-2 h-1.5" />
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
                                onChange={event => chooseBranch(event.target.value)}
                                className="mt-1 w-full rounded-md border-gray-300 py-3 text-base sm:py-2 sm:text-sm"
                            >
                                <option value="">All branches</option>
                                {branchOptions.map(branch => <option key={branch} value={branch}>{branch}</option>)}
                            </select>
                        </div>
                        {photoBranch && [
                            { id: 'photo-capture-area', label: 'Area', all: 'All areas', chosen: photoArea, choices: areaChoices, choose: choice => { setPhotoArea(choice); setPhotoPerson(null); } },
                            { id: 'photo-capture-person', label: 'Assigned To', all: 'Everyone', chosen: photoPerson, choices: personChoices, choose: setPhotoPerson },
                        ].map(filter => (
                            <div key={filter.id} className="min-w-0">
                                <label htmlFor={filter.id} className="block text-sm font-bold text-gray-700">{filter.label}</label>
                                <select
                                    id={filter.id}
                                    value={filter.chosen?.key || ''}
                                    onChange={event => filter.choose(filter.choices.find(choice => choice.key === event.target.value) || null)}
                                    className="mt-1 w-full rounded-md border-gray-300 py-3 text-base sm:py-2 sm:text-sm"
                                >
                                    <option value="">{filter.all}</option>
                                    {filter.choices.map(choice => <option key={choice.key} value={choice.key}>{choice.label} ({choice.count.toLocaleString()})</option>)}
                                </select>
                            </div>
                        ))}
                        <div>
                            <label htmlFor="photo-capture-search" className="block text-sm font-bold text-gray-700">Search assets</label>
                            <TextInput id="photo-capture-search" value={search} onChange={event => setSearch(event.target.value)} className="mt-1 w-full !py-3 !text-base sm:!py-2 sm:!text-sm" placeholder="Search by asset tag or name" />
                        </div>
                    </div>
                    <div>
                        {matches.length > 0 && (
                            <div className="flex min-h-[2.75rem] flex-wrap items-center justify-between gap-x-4">
                                <span className="flex flex-wrap gap-x-5">
                                    <button type="button" onClick={() => toggleList(matches)} className="min-h-[2.75rem] text-sm font-bold text-indigo-700 underline">{isPicked(matches) ? 'Unselect' : 'Select'} {photoTotalPages > 1 ? 'this page' : 'all'} ({matches.length.toLocaleString()})</button>
                                    {isFilteringPhotos && photoTotalPages > 1 && <button type="button" onClick={() => toggleList(allMatches)} className="min-h-[2.75rem] text-sm font-bold text-indigo-700 underline">{isPicked(allMatches) ? 'Unselect' : 'Select'} all matches ({allMatches.length.toLocaleString()})</button>}
                                </span>
                                {pickedAssets.length > 0 && <button type="button" onClick={() => setPicked([])} className="min-h-[2.75rem] text-sm font-bold text-gray-600 underline">Clear selection</button>}
                            </div>
                        )}
                        <div className="rounded-md border sm:max-h-[28rem] sm:overflow-y-auto">
                            {matches.map(asset => (
                                <button
                                    type="button"
                                    key={asset.id}
                                    onClick={() => togglePicked(asset.id)}
                                    role="checkbox"
                                    aria-checked={pickedPlace.has(asset.id)}
                                    className={`flex min-h-[3.5rem] w-full items-center justify-between gap-3 border-b border-gray-100 px-3 py-3 text-left text-sm last:border-b-0 hover:bg-indigo-50 ${pickedPlace.has(asset.id) ? 'bg-indigo-50 ring-2 ring-inset ring-indigo-500' : ''}`}
                                >
                                    <span className="min-w-0">
                                        <span className="block break-words font-black text-gray-900">{asset.name}</span>
                                        <span className="block break-words text-xs text-gray-500"><span className="font-mono font-bold">{asset.asset_tag}</span>{[asset.branch, asset.area].filter(Boolean).map(place => ` · ${place}`).join('')}</span>
                                    </span>
                                    <span aria-hidden="true" className={`flex h-7 min-w-[1.75rem] shrink-0 items-center justify-center rounded-full border-2 px-1.5 text-xs font-black tabular-nums ${pickedPlace.has(asset.id) ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-gray-300'}`}>{pickedPlace.get(asset.id)}</span>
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
                            <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                                {isFilteringPhotos && (
                                    <div className="flex items-center gap-2 text-xs font-bold text-gray-600">
                                        {!showAllMatches && <span className="flex items-center gap-1">Rows <PageNumberInput label="Rows per page" value={photoRows} max={Math.max(10, assets.length)} onChange={rows => { setPhotoRows(rows); setPhotoPage(1); }} /></span>}
                                        <button type="button" onClick={() => { setShowAllMatches(!showAllMatches); setPhotoPage(1); }} className="rounded border px-3 py-2 text-xs sm:px-2 sm:py-1">{showAllMatches ? `Show ${photoRows} rows` : 'Show all matches'}</button>
                                    </div>
                                )}
                                <p className="text-sm font-medium text-gray-500">Showing <span className="font-bold text-gray-900">{allMatches.length ? ((photoPage - 1) * photoPageSize) + 1 : 0}–{Math.min(photoPage * photoPageSize, allMatches.length)}</span> of <span className="font-bold text-gray-900">{allMatches.length}</span> asset(s) without a photo.</p>
                            </div>
                            <PaginationControls currentPage={photoPage} totalPages={photoTotalPages} onChange={page => setPhotoPage(Math.max(1, Math.min(photoTotalPages, page)))} />
                        </div>
                    </div>

                    <div className={`z-10 -mx-4 border-t ${pickedAssets.length ? 'photo-round-bar' : ''} border-gray-200 bg-white/95 px-4 py-3 pb-[calc(env(safe-area-inset-bottom)+0.75rem)] backdrop-blur sm:mx-0 sm:px-0`}>
                        <button type="button" disabled={!pickedAssets.length} onClick={() => startRound(pickedAssets)} className="min-h-[3rem] w-full rounded-md bg-indigo-600 px-5 py-3 text-sm font-bold text-white hover:bg-indigo-700 disabled:opacity-50 sm:w-auto">
                            {!pickedAssets.length ? 'Tick the assets to photograph' : `${roundPlace?.left ? 'Add to the round' : 'Take photos'} (${pickedAssets.length.toLocaleString()})`}
                        </button>
                        {pickedAssets.length > 0 && unmatchedPhotos > 0 && (
                            <button type="button" onClick={() => setChoosing({ ids: pickedAssets.map(asset => asset.id), at: 0 })} className="mt-2 min-h-[3rem] w-full rounded-md border border-gray-300 bg-white px-5 py-3 text-sm font-bold text-gray-700 hover:bg-gray-50 sm:ml-2 sm:mt-0 sm:w-auto">Choose from my photos</button>
                        )}
                    </div>
                </div>
            </section>}
        </div>
    </SidebarLayout>;
}
