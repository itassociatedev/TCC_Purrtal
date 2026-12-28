import React, { useEffect, useMemo, useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import TextInput from '@/Components/TextInput';
import SharedTeamField from '@/Components/Assets/SharedTeamField';

const valueOf = value => (value && typeof value === 'object' ? value.name : value) || '';
const userBranches = user => [
    valueOf(user?.branch),
    user?.branch_name,
    ...(Array.isArray(user?.branches) ? user.branches.map(valueOf) : []),
].filter(Boolean);

export default function AssetsAccountabilityModal({ show, onClose, asset, users = [], branches = [], departments = [], areasByBranch = {}, onSubmit }) {
    const [isSubmitting, setIsSubmitting] = useState(false);
    const [search, setSearch] = useState('');
    const [showUserList, setShowUserList] = useState(true);
    const [branch, setBranch] = useState(valueOf(asset?.branch));
    const [department, setDepartment] = useState(valueOf(asset?.department));
    const [area, setArea] = useState(valueOf(asset?.area));
    const form = useForm({ type: 'individual', user_ids: [], team_leader_id: null, excluded_user_ids: null });
    const [droppedHolders, setDroppedHolders] = useState([]);

    useEffect(() => {
        if (!show) return;

        const nextBranch = valueOf(asset?.branch);
        const nextDepartment = valueOf(asset?.department);
        const isShared = asset?.accountability_type === 'shared';
        const currentHolders = asset?.accountable_users?.length
            ? asset.accountable_users
            : (asset?.user_id ? [{ id: asset.user_id, name: asset?.user?.name || asset?.assigned_personnel }] : []);
        // Disabled employees aren't in `users`: they drop out of the form, and saving removes them.
        const pickableIds = new Set(users.map(user => Number(user.id)));
        const existingIds = currentHolders.map(user => Number(user.id)).filter(id => pickableIds.has(id));
        const leader = asset?.accountable_users?.find(user => user.pivot?.is_team_leader);

        form.clearErrors();
        form.setData({
            type: isShared ? 'shared' : 'individual',
            user_ids: isShared ? [] : existingIds.slice(0, 1),
            team_leader_id: isShared ? (leader?.id || null) : (existingIds[0] || null),
            excluded_user_ids: null,
        });
        setDroppedHolders(currentHolders.filter(user => !pickableIds.has(Number(user.id))).map(user => user.name || `Employee #${user.id}`));
        setBranch(nextBranch);
        setDepartment(nextDepartment);
        setArea(valueOf(asset?.area));
        setSearch('');
        setShowUserList(true);
    }, [show, asset?.id]);

    // An old error must not stay next to a choice that fixes it.
    useEffect(() => form.clearErrors(), [branch, department, form.data.type]);

    const selectedUsers = useMemo(
        () => (form.data.user_ids || []).map(id => users.find(user => Number(user.id) === Number(id))).filter(Boolean),
        [form.data.user_ids, users],
    );

    const filteredUsers = useMemo(() => users.filter(user => {
        const text = `${user?.name || ''} ${valueOf(user?.position)} ${valueOf(user?.department)} ${userBranches(user).join(' ')}`;
        return text.toLowerCase().includes(search.toLowerCase());
    }), [users, search]);

    const chooseUser = userId => {
        const id = (form.data.user_ids || []).map(Number).includes(Number(userId)) ? null : Number(userId);
        form.setData(current => ({ ...current, user_ids: id ? [id] : [], team_leader_id: id }));
    };

    const handleSubmit = event => {
        event.preventDefault();
        setIsSubmitting(true);
        // transform() returns nothing, so post() cannot be chained onto it.
        form.transform(data => ({ ...data, branch, department, area, updated_at: asset.updated_at }));
        form.post(route('admin.assets.accountability', asset.id), {
            preserveScroll: true,
            onSuccess: () => {
                setIsSubmitting(false);
                onSubmit?.();
                onClose();
            },
            onError: () => setIsSubmitting(false),
        });
    };

    const areaChoices = [...new Set([...(areasByBranch[branch] || []), ...(area ? [area] : [])])].sort();
    const changeBranch = value => {
        setBranch(value);
        if (area && !(areasByBranch[value] || []).includes(area)) setArea('');
    };
    const unassign = () => {
        setIsSubmitting(true);
        router.post(route('admin.assets.accountability', asset.id), { type: 'individual', user_ids: [], team_leader_id: null, branch, department, area, updated_at: asset.updated_at }, {
            preserveScroll: true,
            onSuccess: () => { setIsSubmitting(false); onSubmit?.(); onClose(); },
            onError: failed => { form.setError(failed); setIsSubmitting(false); },
        });
    };

    return (
        <Modal show={show} onClose={onClose} maxWidth="lg">
            <form onSubmit={handleSubmit}>
                <div className="max-h-[90vh] overflow-y-auto p-6">
                    <div className="mb-4 flex items-center justify-between">
                        <div>
                            <h2 className="text-xl font-bold text-gray-900">Transfer Asset</h2>
                            <p className="text-xs text-gray-500">{asset?.asset_tag || asset?.name}</p>
                        </div>
                        <SecondaryButton type="button" onClick={onClose}>Close</SecondaryButton>
                    </div>

                    {droppedHolders.length > 0 && (
                        <div role="alert" className="mb-4 rounded-md border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800">
                            Disabled account{droppedHolders.length > 1 ? 's' : ''}: <span className="font-semibold">{droppedHolders.join(', ')}</span>.
                            {' '}Saving removes them from this asset. Choose who takes it over below.
                        </div>
                    )}

                    <div className="space-y-4">
                        <div>
                            <label className="mb-2 block text-sm font-medium text-gray-700">Accountability Type</label>
                            <div className="flex flex-wrap gap-5">
                                <label className="flex items-center gap-2">
                                    <input
                                        type="radio"
                                        checked={form.data.type === 'individual'}
                                        onChange={() => form.setData(current => ({ ...current, type: 'individual', user_ids: [], team_leader_id: null }))}
                                    />
                                    Individual (one employee)
                                </label>
                                <label className="flex items-center gap-2">
                                    <input
                                        type="radio"
                                        checked={form.data.type === 'shared'}
                                        onChange={() => form.setData(current => ({ ...current, type: 'shared', user_ids: [] }))}
                                    />
                                    Shared (whole department)
                                </label>
                            </div>
                        </div>

                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                            <div>
                                <label className="block text-xs font-bold text-gray-600">Branch</label>
                                <select className="mt-1 w-full rounded-md border-gray-300 text-sm shadow-sm" value={branch} onChange={event => changeBranch(event.target.value)}>
                                    <option value="">Select Branch</option>
                                    {branches.map(item => <option key={item.value} value={item.value}>{item.label}</option>)}
                                </select>
                            </div>
                            <div>
                                <label className="block text-xs font-bold text-gray-600">Department</label>
                                <select className="mt-1 w-full rounded-md border-gray-300 text-sm shadow-sm" value={department} onChange={event => setDepartment(event.target.value)}>
                                    <option value="">Select Department</option>
                                    {[...new Set([...departments, ...(department ? [department] : [])])].map(item => <option key={item} value={item}>{item}</option>)}
                                </select>
                            </div>
                            <div>
                                <label className="block text-xs font-bold text-gray-600">Area</label>
                                <select className="mt-1 w-full rounded-md border-gray-300 text-sm shadow-sm" value={area} onChange={event => setArea(event.target.value)} disabled={!branch}>
                                    <option value="">Select Area</option>
                                    {areaChoices.map(item => <option key={item} value={item}>{item}</option>)}
                                </select>
                            </div>
                        </div>

                        {form.data.type === 'shared' ? (
                            <SharedTeamField
                                branch={branch}
                                department={department}
                                leaderId={form.data.team_leader_id}
                                onLeaderChange={id => form.setData('team_leader_id', id)}
                                assetId={asset?.id}
                                excludedIds={form.data.excluded_user_ids}
                                onExcludedChange={ids => form.setData('excluded_user_ids', ids)}
                                error={form.errors.user_ids || form.errors.team_leader_id}
                            />
                        ) : (
                        <div>
                            <div className="mb-2 flex items-center justify-between">
                                <label className="block text-sm font-medium text-gray-700">Accountable Employee</label>
                                <div className="flex gap-2">
                                    <button type="button" className="text-xs text-indigo-700 underline" onClick={() => setShowUserList(value => !value)}>
                                        {showUserList ? 'Hide list' : 'Show list'}
                                    </button>
                                    <button
                                        type="button"
                                        className="text-xs text-red-700 underline"
                                        onClick={() => form.setData(current => ({ ...current, user_ids: [], team_leader_id: null }))}
                                    >
                                        Clear selected
                                    </button>
                                </div>
                            </div>
                            <div className="mb-2 flex flex-wrap gap-2">
                                {selectedUsers.length ? selectedUsers.map(user => (
                                    <span key={user.id} className="rounded-full bg-indigo-50 px-2 py-1 text-xs text-indigo-700">
                                        {user.name}
                                    </span>
                                )) : <span className="text-xs text-gray-500">No employee selected.</span>}
                            </div>

                            {showUserList && (
                                <>
                                    <div className="flex gap-2">
                                        <TextInput
                                            value={search}
                                            onChange={event => setSearch(event.target.value)}
                                            onKeyDown={event => event.key === 'Escape' && setShowUserList(false)}
                                            className="w-full sm:w-auto"
                                            placeholder="Search by name, position, branch, or department..."
                                        />
                                        <SecondaryButton type="button" onClick={() => { setSearch(''); setShowUserList(false); }}>Dismiss</SecondaryButton>
                                    </div>
                                    <div className="mt-2 max-h-60 overflow-y-auto rounded-md border">
                                        {filteredUsers.length === 0 ? (
                                            <p className="p-4 text-sm text-gray-500">No employees found.</p>
                                        ) : filteredUsers.map(user => (
                                            <label key={user.id} className="flex items-center border-b p-3 hover:bg-gray-50">
                                                <input
                                                    type="checkbox"
                                                    checked={(form.data.user_ids || []).map(Number).includes(Number(user.id))}
                                                    onChange={() => chooseUser(user.id)}
                                                    className="mr-3"
                                                />
                                                <span className="text-sm">
                                                    {user.name} - {valueOf(user.position) || 'No Position'}
                                                    {user.department ? ` (${valueOf(user.department)})` : ''}
                                                </span>
                                            </label>
                                        ))}
                                    </div>
                                </>
                            )}
                            {form.errors.user_ids && <p role="alert" className="mt-1 text-xs text-red-600">{form.errors.user_ids}</p>}
                        </div>
                        )}
                    </div>

                    {form.errors.asset && <p role="alert" className="mt-4 text-sm text-red-600">{form.errors.asset}</p>}
                    <div className="mt-6 flex flex-wrap justify-end gap-3">
                        <SecondaryButton type="button" onClick={unassign} disabled={isSubmitting || form.processing} className="mr-auto !text-amber-700">Unassign</SecondaryButton>
                        <SecondaryButton type="button" onClick={onClose}>Cancel</SecondaryButton>
                        <PrimaryButton disabled={isSubmitting || form.processing}>
                            {isSubmitting || form.processing ? 'Saving...' : 'Save Transfer'}
                        </PrimaryButton>
                    </div>
                </div>
            </form>
        </Modal>
    );
}
