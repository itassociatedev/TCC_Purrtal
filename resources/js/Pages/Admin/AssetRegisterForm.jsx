import React, { useEffect, useState } from 'react';
import { useForm } from '@inertiajs/react';
import InputLabel from '@/Components/InputLabel';
import InputError from '@/Components/InputError';
import TextInput from '@/Components/TextInput';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import AssetsAddAccountabilityFields from '@/Pages/Admin/AssetsAddAccountabilityFields';
import AssetSetPicker from '@/Components/Assets/AssetSetPicker';
import { becomesBroken } from '@/Utils/assetFindings.mjs';
import NewSetItems, { setItemsToSend } from '@/Components/Assets/NewSetItems';
import AssetImageSourceButtons from '@/Pages/Admin/AssetImageSourceButtons';

// The "Register New Asset" form from Asset Overview (Ivan's layout), shown inline on
// Asset Entry. It posts to the same admin.assets.store endpoint as Asset Overview.

const getArray = value => (Array.isArray(value) ? value : (value && Array.isArray(value.data) ? value.data : []));
const branchName = branch => (typeof branch === 'object' ? branch?.name : branch);
const branchLabel = branch => {
    const name = branchName(branch);
    return typeof branch === 'object' && branch?.parent ? `${name} (${branch.parent})` : name;
};
const nameOf = value => (typeof value === 'object' ? value?.name : value);

const calculateDepreciationMonths = dateString => {
    if (!dateString) return '-';
    const purchased = new Date(dateString);
    if (isNaN(purchased.getTime())) return '-';
    const diffDays = Math.floor((Date.now() - purchased.getTime()) / (1000 * 3600 * 24));
    if (diffDays <= 30) return '0 Months';
    return `${Math.max(0, Math.floor(diffDays / 30))} Months`;
};

const blankAsset = branch => ({
    name: '', asset_tag: '', category: '', classification: '', department: '',
    branch, user_id: '', assigned_personnel: '', area: '', purchase_date: '', supplier_id: '', supplier_name: '',
    warranty_expiration: '', condition: 'Good', unit_value: 0, qty: 1, asset_status: 'New',
    accountability_type: 'individual', user_ids: [], team_leader_id: '', set_main_id: '',
    model_no: '', serial_no: '', color: '', remarks: '', image: null, units: [], parts: [],
});

export default function AssetRegisterForm({ assets = [], departments = [], branches = [], assetOptions = {}, users = [], homeBranch = null }) {
    const safeUsers = getArray(users);
    let safeBranches = getArray(branches);
    if (safeBranches.length === 0) safeBranches = ['Makati', 'Greenhills', 'Alabang'];
    const defaultBranch = homeBranch || branchName(safeBranches[0]);

    const configuredCategories = getArray(assetOptions?.categories);
    const configuredStatuses = getArray(assetOptions?.statuses);
    const configuredConditions = getArray(assetOptions?.conditions);
    const areasByBranch = assetOptions?.areasByBranch || {};
    const assetDepartments = [...new Set([
        ...getArray(departments).map(nameOf),
        ...getArray(assets).map(asset => asset?.department),
        ...safeUsers.map(user => nameOf(user?.department)),
    ].filter(Boolean))].sort();

    const [imagePreview, setImagePreview] = useState(null);
    const [unitIndex, setUnitIndex] = useState(0);
    const [previewTags, setPreviewTags] = useState([]);
    const [unitPreviews, setUnitPreviews] = useState({});
    const { data, setData, post, processing, clearErrors, errors, setError, transform } = useForm(blankAsset(defaultBranch));

    const categoryOptionsFor = selected => [...new Set([...configuredCategories, ...(selected ? [selected] : [])])].sort();
    const conditionOptionsFor = selected => [...new Set([...configuredConditions, ...(selected ? [selected] : [])])].sort();
    const statusOptionsFor = selected => [...new Set([...configuredStatuses, ...(selected ? [selected] : [])])].sort();
    const areaOptionsFor = (branch, selected) => [...new Set([...getArray(areasByBranch[branch]), ...(selected ? [selected] : [])])].sort();
    const changeAssetBranch = branch => {
        const validAreas = getArray(areasByBranch[branch]);
        setData({ ...data, branch, area: validAreas.includes(data.area) ? data.area : '' });
    };

    // Keep the tag in step with the branch and quantity.
    const qtyNumber = Math.min(50, Math.max(1, parseInt(data.qty, 10) || 1));
    const isMulti = qtyNumber >= 2;
    useEffect(() => {
        if (!data.branch) {
            setPreviewTags([]);
            setData('asset_tag', '');
            clearErrors('asset_tag');
            return undefined;
        }
        let cancelled = false;
        clearErrors('asset_tag');
        fetch(route('admin.assets.next-tag', { branch: data.branch, count: qtyNumber }), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then(response => {
                if (!response.ok) throw new Error('Unable to load the asset tag preview.');
                return response.json();
            })
            .then(result => {
                if (cancelled) return;
                const tags = Array.isArray(result.tags) ? result.tags : [];
                setPreviewTags(tags);
                setData('asset_tag', tags[0] || '');
                if (!tags.length) setError('asset_tag', 'A tag could not be generated for this branch.');
            })
            .catch(error => {
                if (cancelled) return;
                console.error('Unable to load the asset tag preview.', error);
                setPreviewTags([]);
                setData('asset_tag', '');
                setError('asset_tag', 'Unable to load the asset tag preview. Please try again.');
            });
        return () => { cancelled = true; };
    }, [data.branch, qtyNumber]);

    // Quantity 2 or more: one details block per tag. New units copy unit 1 (serial left blank).
    useEffect(() => {
        if (qtyNumber < 2) {
            const [firstUnit] = data.units || [];
            if (firstUnit) {
                setData({
                    ...data,
                    serial_no: firstUnit.serial_no || '', model_no: firstUnit.model_no || '', color: firstUnit.color || '',
                    remarks: firstUnit.remarks || '', condition: firstUnit.condition || 'Good', image: firstUnit.image || null,
                    units: [],
                });
                setImagePreview(unitPreviews[0] || null);
            }
            setUnitIndex(0);
            return;
        }
        const current = data.units || [];
        if (current.length === qtyNumber) return;
        const first = current[0] || { serial_no: data.serial_no || '', model_no: data.model_no || '', color: data.color || '', remarks: data.remarks || '', condition: data.condition || 'Good', image: data.image || null };
        setData('units', Array.from({ length: qtyNumber }, (_, i) => current[i] || (i === 0 ? first : { ...first, serial_no: '', image: null, ...('user_id' in first ? { user_id: '' } : {}) })));
        if (!current.length && imagePreview) setUnitPreviews(previews => ({ ...previews, 0: imagePreview }));
        setUnitIndex(index => Math.min(index, qtyNumber - 1));
    }, [qtyNumber]);

    const unitValue = (field, fallback = '') => (isMulti ? (data.units?.[unitIndex]?.[field] ?? fallback) : (data[field] ?? fallback));
    const setUnitValue = (field, value) => {
        if (isMulti) setData(now => ({ ...now, units: (now.units || []).map((unit, i) => (i === unitIndex ? { ...unit, [field]: value } : unit)) }));
        else setData(field, value);
    };

    const brokenNow = becomesBroken(unitValue('condition', 'Good'), '');
    const setItems = data.parts || [];

    const clearForm = () => {
        setData(blankAsset(defaultBranch));
        clearErrors();
        setImagePreview(null);
        setUnitIndex(0);
        setPreviewTags([]);
        setUnitPreviews({});
    };

    const handleSubmit = e => {
        e.preventDefault();
        if (data.purchase_date && data.warranty_expiration && new Date(data.warranty_expiration) < new Date(data.purchase_date)) {
            setError('warranty_expiration', 'Warranty cannot be earlier than purchase date.');
            return;
        }
        clearErrors('warranty_expiration');
        transform(payload => ({ ...payload, asset_tag: '', qty: qtyNumber, units: isMulti ? payload.units : [], parts: isMulti || payload.set_main_id ? [] : setItemsToSend(payload.parts || []) }));
        post(route('admin.assets.store'), {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                clearForm();
                window.scrollTo({ top: 0, behavior: 'smooth' });
            },
        });
    };

    return (
        <section className="rounded-2xl border border-gray-100 bg-white shadow-sm">
            <form onSubmit={handleSubmit} className="p-8">
                <h2 className="text-2xl font-black text-gray-900 mb-6 border-b pb-4">Register New Asset</h2>

                <div className="grid grid-cols-1 md:grid-cols-3 gap-x-8 gap-y-6">
                    <div className="space-y-4">
                        <h3 className="text-xs font-black text-indigo-500 uppercase tracking-widest border-b border-indigo-100 pb-2">Basic Info</h3>
                        <div><InputLabel value="Asset Name *" /><TextInput className="w-full mt-1 text-sm font-bold" value={data.name || ''} onChange={e => setData('name', e.target.value)} required />{errors.name && <InputError message={errors.name} className="mt-1" />}</div>
                        <div>
                            <InputLabel value="Asset Tag" />
                            {isMulti ? (
                                <select className="w-full mt-1 border-gray-300 rounded-md shadow-sm text-sm font-mono font-bold py-2 bg-gray-50" value={unitIndex} onChange={e => setUnitIndex(Number(e.target.value))}>
                                    {previewTags.map((tag, i) => <option key={tag} value={i}>{tag}</option>)}
                                </select>
                            ) : (
                                <TextInput className="w-full mt-1 text-sm font-mono font-bold bg-gray-100 text-gray-500 cursor-not-allowed" value={data.asset_tag || ''} readOnly tabIndex={-1} placeholder={!data.branch ? 'Choose a branch to generate a tag' : ''} />
                            )}
                            {errors.asset_tag && <InputError message={errors.asset_tag} className="mt-1" />}
                            <p className="mt-1 text-xs text-gray-500">
                                {isMulti
                                    ? `${previewTags[0] || ''} to ${previewTags[previewTags.length - 1] || ''}: ${qtyNumber} separate assets will be created. Pick a tag to edit that unit's own details.`
                                    : 'Assigned automatically from the branch. Change the branch to change the tag.'}
                            </p>
                        </div>
                        <div>
                            <InputLabel value="Category" />
                            <select className="w-full mt-1 border-gray-300 rounded-md shadow-sm text-sm font-bold py-2" value={data.category || ''} onChange={e => setData('category', e.target.value)}>
                                <option value="">Select Category</option>
                                {categoryOptionsFor(data.category).map(category => <option key={category} value={category}>{category}</option>)}
                            </select>
                        </div>
                        <div><InputLabel value="Classification" /><TextInput className="w-full mt-1 text-sm font-bold" value={data.classification || ''} onChange={e => setData('classification', e.target.value)} placeholder="e.g. Laptop, Chair" /></div>
                        <div>
                            <InputLabel value="Condition *" />
                            <select required className="w-full mt-1 border-gray-300 rounded-md shadow-sm text-sm font-bold py-2" value={unitValue('condition', 'Good') || 'Good'} onChange={e => setUnitValue('condition', e.target.value)}>
                                {conditionOptionsFor(unitValue('condition', 'Good')).map(condition => <option key={condition} value={condition}>{condition}</option>)}
                            </select>
                            {brokenNow && !unitValue('image', null) && <p role="status" className="mt-1 text-xs font-bold text-amber-700">Add a photo below that shows it is broken.</p>}
                        </div>
                    </div>

                    <div className="space-y-4">
                        <h3 className="text-xs font-black text-emerald-500 uppercase tracking-widest border-b border-emerald-100 pb-2">Identification</h3>
                        {isMulti && <div className="rounded-md border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs font-bold text-emerald-800">Editing {previewTags[unitIndex]} ({unitIndex + 1} of {qtyNumber}). Model, serial, color, remarks, condition and photo are saved per tag. Everything else is shared.</div>}
                        <div><InputLabel value="Model No." /><TextInput className="w-full mt-1 text-sm font-bold" value={unitValue('model_no')} onChange={e => setUnitValue('model_no', e.target.value)} /></div>
                        <div><InputLabel value="Serial No." /><TextInput className="w-full mt-1 text-sm font-mono font-bold" value={unitValue('serial_no')} onChange={e => setUnitValue('serial_no', e.target.value)} /></div>
                        <div><InputLabel value="Color" /><TextInput className="w-full mt-1 text-sm font-bold" value={unitValue('color')} onChange={e => setUnitValue('color', e.target.value)} /></div>
                        <div><InputLabel value="Remarks" /><textarea rows={3} maxLength={1000} className="w-full mt-1 border-gray-300 rounded-md shadow-sm text-sm" value={unitValue('remarks')} onChange={e => setUnitValue('remarks', e.target.value)} placeholder="Optional notes about this asset" />{errors?.remarks && <p className="mt-1 text-xs font-bold text-red-600">{errors.remarks}</p>}</div>
                        <div>
                            <InputLabel value="Asset Status *" />
                            <select required className="w-full mt-1 border-gray-300 rounded-md shadow-sm text-sm font-bold py-2" value={data.asset_status || 'New'} onChange={e => setData('asset_status', e.target.value)}>
                                {statusOptionsFor(data.asset_status || 'New').map(status => <option key={status} value={status}>{status}</option>)}
                            </select>
                        </div>
                        <div className="grid grid-cols-2 gap-4">
                            <div><InputLabel value="Quantity" /><TextInput type="number" min="1" max={50} disabled={setItems.length > 0} className="w-full mt-1 text-sm text-center font-bold" value={data.qty || ''} onChange={e => setData('qty', e.target.value === '' ? e.target.value : Math.min(50, Math.max(1, parseInt(e.target.value, 10) || 1)))} /></div>
                            <div><InputLabel value="Unit Value (₱)" /><TextInput type="number" step="0.01" className="w-full mt-1 text-sm text-right font-bold text-emerald-600" value={data.unit_value || ''} onChange={e => setData('unit_value', e.target.value)} /></div>
                        </div>
                    </div>

                    <div className="space-y-4">
                        <h3 className="text-xs font-black text-amber-500 uppercase tracking-widest border-b border-amber-100 pb-2">Location & Records</h3>
                        {setItems.length === 0 && <AssetSetPicker assets={getArray(assets)} mainId={data.set_main_id} errors={errors} onChange={changes => setData(current => ({ ...current, ...changes }))} />}
                        <div>
                            <InputLabel value="Branch *" />
                            <select required disabled={!!data.set_main_id} className="w-full mt-1 border-gray-300 rounded-md shadow-sm text-sm font-bold py-2" value={data.branch || ''} onChange={e => changeAssetBranch(e.target.value)}>
                                <option value="">Select Branch</option>
                                {safeBranches.map((branch, idx) => { const name = branchName(branch); return name ? <option key={idx} value={name}>{branchLabel(branch)}</option> : null; })}
                            </select>
                        </div>
                        {!data.set_main_id && <><div>
                            <InputLabel value="Department" />
                            <select className="w-full mt-1 border-gray-300 rounded-md shadow-sm text-sm font-bold py-2" value={data.department || ''} onChange={e => setData('department', e.target.value)}>
                                <option value="">Select Department</option>
                                {assetDepartments.map((dept, idx) => <option key={idx} value={dept}>{dept}</option>)}
                            </select>
                        </div>
                        <AssetsAddAccountabilityFields
                            users={safeUsers}
                            branch={data.branch}
                            department={data.department}
                            accountabilityType={data.accountability_type}
                            userId={data.user_id}
                            teamLeaderId={data.team_leader_id}
                            excludedIds={data.excluded_user_ids}
                            units={isMulti ? data.units : []}
                            tags={previewTags}
                            errors={errors}
                            onChange={changes => setData(current => ({ ...current, ...changes }))}
                        />
                        <div>
                            <InputLabel value="Area" className="font-black text-xs" />
                            <select className="w-full mt-1 border-gray-300 rounded-md shadow-sm text-sm font-bold py-2" value={data.area || ''} onChange={e => setData('area', e.target.value)} disabled={!data.branch}>
                                <option value="">Select Area</option>
                                {areaOptionsFor(data.branch, data.area).map(area => <option key={area} value={area}>{area}</option>)}
                            </select>
                        </div></>}
                        <div><InputLabel value="Supplier Name" /><TextInput className="w-full mt-1 text-sm font-bold" value={data.supplier_name || ''} onChange={e => setData('supplier_name', e.target.value)} placeholder="e.g. PC Express" /></div>
                        <div className="grid grid-cols-2 gap-4">
                            <div className="col-span-1"><InputLabel value="Purchased Date" /><TextInput type="date" className="w-full mt-1 text-xs font-bold" value={data.purchase_date || ''} onChange={e => setData('purchase_date', e.target.value)} /></div>
                            <div className="col-span-1">
                                <InputLabel value="Warranty Exp." />
                                <TextInput type="date" className="w-full mt-1 text-xs font-bold" value={data.warranty_expiration || ''} onChange={e => setData('warranty_expiration', e.target.value)} />
                                {errors.warranty_expiration && <InputError message={errors.warranty_expiration} className="mt-2" />}
                            </div>
                        </div>
                        <div><InputLabel value="Depreciation (Months)" /><TextInput className="w-full mt-1 text-xs font-bold bg-gray-100 text-gray-500 cursor-not-allowed" value={calculateDepreciationMonths(data.purchase_date)} readOnly placeholder="Auto-calc" /></div>
                    </div>
                </div>

                <div className="mt-6 pt-6 border-t border-gray-100">
                    <InputLabel value={isMulti ? 'Asset Image for ' + (previewTags[unitIndex] || 'this tag') + (brokenNow ? ' (broken, required)' : ' (Optional)') : brokenNow ? 'Photo of the broken asset *' : 'Asset Image (Optional)'} className="mb-2" />
                    <div className="flex flex-col sm:flex-row gap-6 items-start">
                        <div className="w-full sm:w-1/3">
                            <AssetImageSourceButtons onSelect={file => {
                                clearErrors('image', `units.${unitIndex}.image`);
                                if (isMulti) {
                                    setUnitValue('image', file || null);
                                    setUnitPreviews(previews => ({ ...previews, [unitIndex]: file ? URL.createObjectURL(file) : null }));
                                    return;
                                }
                                setData('image', file);
                                setImagePreview(file ? URL.createObjectURL(file) : null);
                            }} />
                            <p className="mt-1 text-xs text-gray-500">Choose an existing image or take a picture. For multiple assets, each photo is saved with the selected tag.</p>
                            {errors.image && <InputError message={errors.image} className="mt-2" />}
                                {isMulti && data.units.map((_, i) => errors[`units.${i}.image`] && <InputError key={i} message={`${previewTags[i] || `Asset ${i + 1}`}: ${errors[`units.${i}.image`]}`} className="mt-2" />)}
                        </div>
                        <div className="w-full sm:w-2/3">
                            <div className="w-full h-48 bg-gray-50 rounded-lg border-2 border-dashed border-gray-300 overflow-hidden flex items-center justify-center">
                                {(isMulti ? unitPreviews[unitIndex] : imagePreview) ? (
                                    <img src={isMulti ? unitPreviews[unitIndex] : imagePreview} alt="Preview" className="h-full w-full object-contain p-2" />
                                ) : (
                                    <div className="text-center">
                                        <svg className="mx-auto h-8 w-8 text-gray-300" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" /></svg>
                                        <span className="mt-2 block text-xs font-medium text-gray-400">No Image Uploaded</span>
                                    </div>
                                )}
                            </div>
                        </div>
                    </div>
                </div>

                {!isMulti && !data.set_main_id && <NewSetItems items={setItems} categories={categoryOptionsFor('')} conditions={configuredConditions} errors={errors} onChange={parts => { clearErrors(); setData(current => ({ ...current, parts })); }} />}

                <div className="mt-8 flex justify-end gap-3 border-t border-gray-100 pt-6">
                    <SecondaryButton type="button" onClick={clearForm} className="font-black uppercase tracking-wider text-xs">Clear</SecondaryButton>
                    <PrimaryButton type="submit" disabled={processing} className="font-black uppercase tracking-wider text-xs bg-indigo-600 hover:bg-indigo-700">
                        {processing ? 'Saving…' : 'Save New Asset'}
                    </PrimaryButton>
                </div>
            </form>
        </section>
    );
}
