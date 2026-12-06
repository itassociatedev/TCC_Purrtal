import React, { useEffect, useState } from 'react';
import { useForm } from '@inertiajs/react';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import TextInput from '@/Components/TextInput';
import AssetsAddAccountabilityFields from '@/Pages/Admin/AssetsAddAccountabilityFields';
import AssetImageSourceButtons from '@/Pages/Admin/AssetImageSourceButtons';

const optionName = option => typeof option === 'object' ? option?.name : option;

const initialFormData = branch => ({
    name: '',
    asset_tag: '',
    category: '',
    classification: '',
    department: '',
    branch,
    area: '',
    assigned_personnel: '',
    user_id: '',
    user_ids: [],
    team_leader_id: '',
    accountability_type: 'personal',
    purchase_date: '',
    supplier_id: '',
    warranty_expiration: '',
    condition: 'Good',
    unit_value: '',
    qty: 1,
    asset_status: 'New',
    model_no: '',
    serial_no: '',
    color: '',
    remarks: '',
    image: null,
});

export default function AddAssetModal({ show, onClose, suppliers = [], departments = [], branches = [], assetOptions = {}, users = [], leaderUserIds = [], onSubmit }) {
    const [isSubmitting, setIsSubmitting] = useState(false);
    const [imagePreview, setImagePreview] = useState('');
    const branchOptions = [...new Set((Array.isArray(branches) ? branches : []).map(optionName).filter(Boolean))];
    if (!branchOptions.length) branchOptions.push('Greenhills', 'Makati', 'Alabang');
    const departmentOptions = [...new Set((Array.isArray(departments) ? departments : []).map(optionName).filter(Boolean))];
    const defaultBranch = branchOptions.find(branch => String(branch).toLowerCase() === 'makati') || branchOptions[0] || '';
    const categories = Array.isArray(assetOptions?.categories) ? assetOptions.categories : [];
    const conditions = Array.isArray(assetOptions?.conditions) ? assetOptions.conditions : ['Good'];
    const statuses = Array.isArray(assetOptions?.statuses) ? assetOptions.statuses : ['New', 'Assigned', 'In Storage'];
    const form = useForm(initialFormData(defaultBranch));
    const areas = Array.isArray(assetOptions?.areasByBranch?.[form.data.branch])
        ? assetOptions.areasByBranch[form.data.branch]
        : [];
    const changeBranch = branch => {
        const availableAreas = Array.isArray(assetOptions?.areasByBranch?.[branch])
            ? assetOptions.areasByBranch[branch]
            : [];
        form.setData(current => ({
            ...current,
            branch,
            area: availableAreas.includes(current.area) ? current.area : '',
        }));
    };

    useEffect(() => {
        if (!show) return undefined;
        form.setData(initialFormData(defaultBranch));
        form.clearErrors();
        setImagePreview('');
        setIsSubmitting(false);
    }, [show, defaultBranch]);

    useEffect(() => {
        if (!show) return undefined;
        if (!form.data.branch) {
            form.setData('asset_tag', '');
            form.clearErrors('asset_tag');
            return undefined;
        }

        let cancelled = false;
        form.clearErrors('asset_tag');
        fetch(route('admin.assets.next-tag', { branch: form.data.branch, count: Math.min(50, Math.max(1, parseInt(form.data.qty, 10) || 1)) }), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then(response => {
                if (!response.ok) throw new Error('Unable to load the asset tag preview.');
                return response.json();
            })
            .then(result => {
                if (cancelled) return;
                const tags = Array.isArray(result.tags) ? result.tags : [];
                form.setData('asset_tag', tags.length > 1 ? tags[0] + ' to ' + tags[tags.length - 1] : (tags[0] || ''));
                if (!tags.length) form.setError('asset_tag', 'A tag could not be generated for this branch.');
            })
            .catch(error => {
                if (cancelled) return;
                console.error('Unable to load the asset tag preview.', error);
                form.setData('asset_tag', '');
                form.setError('asset_tag', 'Unable to load the asset tag preview. Please try again.');
            });
        return () => { cancelled = true; };
    }, [show, form.data.branch, form.data.qty]);

    const handleClose = () => {
        form.setData(initialFormData(defaultBranch));
        form.clearErrors();
        setImagePreview('');
        setIsSubmitting(false);
        onClose?.();
    };

    const handleSubmit = (e) => {
        e.preventDefault();
        setIsSubmitting(true);
        form.transform(payload => ({ ...payload, asset_tag: '' }));
        form.post(route('admin.assets.store'), {
            preserveScroll: true,
            onSuccess: () => {
                setIsSubmitting(false);
                onSubmit?.();
                handleClose();
            },
            onError: (errors) => {
                setIsSubmitting(false);
            },
            forceFormData: true,
        });
    };

    return (
        <Modal show={show} onClose={handleClose} maxWidth="xl">
            <form onSubmit={handleSubmit}>
                <div className="p-6">
                    <div className="flex justify-between items-center mb-4">
                        <h2 className="text-xl font-bold text-gray-900">Add New Asset</h2>
                        <SecondaryButton type="button" onClick={handleClose}>Close</SecondaryButton>
                    </div>
                    {Object.keys(form.errors).length > 0 && <div className="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm font-bold text-red-700">{Object.values(form.errors).join(' ')}</div>}

                    <div className="space-y-4">
                        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <div>
                                <label className="block text-sm font-medium text-gray-700">Asset Name *</label>
                                <TextInput value={form.data.name} onChange={e => form.setData('name', e.target.value)} className="mt-1 w-full" required />
                            </div>
                            <div>
                                <label className="block text-sm font-medium text-gray-700">Asset Tag</label>
                                <TextInput value={form.data.asset_tag} readOnly tabIndex={-1} className="mt-1 w-full font-mono bg-gray-100 text-gray-500 cursor-not-allowed" placeholder="Choose a branch to generate a tag" />
                                <p className="mt-1 text-xs text-gray-500">Assigned automatically from the branch. A quantity of 2 or more creates that many separate assets, one tag each (up to 50).</p>
                            </div>
                        </div>

                        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <div>
                                <label className="block text-sm font-medium text-gray-700">Category</label>
                                <select value={form.data.category} onChange={e => form.setData('category', e.target.value)} className="mt-1 w-full rounded-md border-gray-300">
                                    <option value="">Select category</option>
                                    {categories.map(category => <option key={category} value={category}>{category}</option>)}
                                </select>
                            </div>
                            <div>
                                <label className="block text-sm font-medium text-gray-700">Classification</label>
                                <TextInput value={form.data.classification} onChange={e => form.setData('classification', e.target.value)} className="mt-1 w-full" />
                            </div>
                        </div>

                        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <div>
                                <label className="block text-sm font-medium text-gray-700">Department</label>
                                <select value={form.data.department} onChange={e => form.setData('department', e.target.value)} className="mt-1 w-full rounded-md border-gray-300">
                                    <option value="">Select department</option>
                                    {departmentOptions.map(department => <option key={department} value={department}>{department}</option>)}
                                </select>
                            </div>
                            <div>
                                <label className="block text-sm font-medium text-gray-700">Branch *</label>
                                <select required value={form.data.branch} onChange={e => changeBranch(e.target.value)} className="mt-1 w-full rounded-md border-gray-300">
                                    <option value="">Select branch</option>
                                    {(Array.isArray(branches) && branches.length ? branches : branchOptions).map(branch => {
                                        const name = optionName(branch);
                                        const label = typeof branch === 'object' && branch?.parent ? `${name} (${branch.parent})` : name;
                                        return name ? <option key={name} value={name}>{label}</option> : null;
                                    })}
                                </select>
                            </div>
                        </div>

                        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <div className="md:col-span-2">
                                <AssetsAddAccountabilityFields
                                    users={users}
                                    leaderUserIds={leaderUserIds}
                                    branch={form.data.branch}
                                    department={form.data.department}
                                    accountabilityType={form.data.accountability_type}
                                    userId={form.data.user_id}
                                    userIds={form.data.user_ids}
                                    teamLeaderId={form.data.team_leader_id}
                                    errors={form.errors}
                                    onChange={changes => form.setData(current => ({ ...current, ...changes }))}
                                />
                            </div>
                            <div>
                                <label className="block text-sm font-medium text-gray-700">Area</label>
                                <select value={form.data.area} onChange={e => form.setData('area', e.target.value)} className="mt-1 w-full rounded-md border-gray-300" disabled={!form.data.branch}>
                                    <option value="">Select area</option>
                                    {areas.map(area => <option key={area} value={area}>{area}</option>)}
                                </select>
                            </div>
                        </div>

                        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <div>
                                <label className="block text-sm font-medium text-gray-700">Purchase Date</label>
                                <TextInput type="date" value={form.data.purchase_date} onChange={e => form.setData('purchase_date', e.target.value)} className="mt-1 w-full" />
                            </div>
                            <div>
                                <label className="block text-sm font-medium text-gray-700">Warranty Expiration</label>
                                <TextInput type="date" value={form.data.warranty_expiration} onChange={e => form.setData('warranty_expiration', e.target.value)} className="mt-1 w-full" />
                            </div>
                        </div>

                        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <div>
                                <label className="block text-sm font-medium text-gray-700">Supplier</label>
                                <select
                                    value={form.data.supplier_id}
                                    onChange={e => form.setData('supplier_id', e.target.value)}
                                    className="mt-1 w-full rounded-md border-gray-300"
                                >
                                    <option value="">Select supplier</option>
                                    {suppliers?.map(s => (
                                        <option key={s.id} value={s.id}>{s.name}</option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="block text-sm font-medium text-gray-700">Condition *</label>
                                <select
                                    required
                                    value={form.data.condition}
                                    onChange={e => form.setData('condition', e.target.value)}
                                    className="mt-1 w-full rounded-md border-gray-300"
                                >
                                    {conditions.map(condition => <option key={condition} value={condition}>{condition}</option>)}
                                </select>
                            </div>
                        </div>

                        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <div>
                                <label className="block text-sm font-medium text-gray-700">Asset Status *</label>
                                <select
                                    required
                                    value={form.data.asset_status}
                                    onChange={e => form.setData('asset_status', e.target.value)}
                                    className="mt-1 w-full rounded-md border-gray-300"
                                >
                                    {[...new Set([...statuses, form.data.asset_status].filter(Boolean))].map(status => <option key={status} value={status}>{status}</option>)}
                                </select>
                            </div>
                            <div>
                                <label className="block text-sm font-medium text-gray-700">Quantity</label>
                                <TextInput
                                    type="number"
                                    min="1"
                                    value={form.data.qty}
                                    onChange={e => form.setData('qty', Math.min(50, Math.max(1, parseInt(e.target.value) || 1)))}
                                    className="mt-1 w-full"
                                />
                            </div>
                        </div>

                        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <div>
                                <label className="block text-sm font-medium text-gray-700">Unit Value</label>
                                <TextInput
                                    type="number"
                                    value={form.data.unit_value}
                                    onChange={e => form.setData('unit_value', e.target.value)}
                                    className="mt-1 w-full"
                                    placeholder="₱0.00"
                                />
                            </div>
                            <div>
                                <label className="block text-sm font-medium text-gray-700">Serial No.</label>
                                <TextInput value={form.data.serial_no} onChange={e => form.setData('serial_no', e.target.value)} className="mt-1 w-full" />
                            </div>
                        </div>

                        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <div>
                                <label className="block text-sm font-medium text-gray-700">Model No.</label>
                                <TextInput value={form.data.model_no} onChange={e => form.setData('model_no', e.target.value)} className="mt-1 w-full" />
                            </div>
                            <div>
                                <label className="block text-sm font-medium text-gray-700">Color</label>
                                <TextInput value={form.data.color} onChange={e => form.setData('color', e.target.value)} className="mt-1 w-full" />
                            </div>
                        </div>

                        <div>
                            <label className="block text-sm font-medium text-gray-700">Remarks</label>
                            <textarea rows={3} maxLength={1000} value={form.data.remarks} onChange={e => form.setData('remarks', e.target.value)} className="mt-1 w-full border-gray-300 rounded-md shadow-sm text-sm" placeholder="Optional notes about this asset" />
                        </div>

                        <div>
                            <label className="block text-sm font-medium text-gray-700">Asset Photo (optional)</label>
                            <div className="mt-2">
                                <AssetImageSourceButtons onSelect={file => {
                                    form.setData('image', file);
                                    form.clearErrors('image');
                                    setImagePreview(file ? URL.createObjectURL(file) : '');
                                }} />
                            </div>
                            {imagePreview && <img src={imagePreview} alt="New asset preview" className="mt-3 max-h-48 w-full rounded-md object-contain border bg-gray-50 p-2" />}
                            <p className="mt-1 text-xs text-gray-500">Choose an existing image or take a new picture. JPG, PNG, or WebP images up to 5 MB are accepted.</p>
                        </div>
                    </div>

                    <div className="mt-6 flex justify-end gap-3">
                        <SecondaryButton type="button" onClick={handleClose}>Cancel</SecondaryButton>
                        <PrimaryButton disabled={isSubmitting || form.processing}>
                            {isSubmitting || form.processing ? 'Saving...' : 'Save Asset'}
                        </PrimaryButton>
                    </div>
                </div>
            </form>
        </Modal>
    );
}
