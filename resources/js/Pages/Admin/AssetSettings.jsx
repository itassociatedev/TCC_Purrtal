import React, { useEffect, useMemo, useState } from 'react';
import { Head, router, usePage } from '@inertiajs/react';
import InputError from '@/Components/InputError';
import PageNumberInput from '@/Components/PageNumberInput';
import SidebarLayout from '@/Layouts/SidebarLayout';
import { getAssetLinks } from '@/Config/navigation';

const sections = [
    { key: 'status', label: 'Asset Status' },
    { key: 'area', label: 'Areas per Branch' },
    { key: 'category', label: 'Categories' },
    { key: 'condition', label: 'Conditions' },
];
const singularLabels = {
    status: 'Status',
    area: 'Area',
    category: 'Category',
    condition: 'Condition',
};

const protectedOption = option =>
    (option.type === 'status' && ['new', 'assigned', 'in storage'].includes(option.value?.toLowerCase()))
    || (option.type === 'condition' && option.value?.toLowerCase() === 'good');

export default function AssetSettings({ auth, branches = [], options = [] }) {
    const assetLinks = getAssetLinks(auth);
    const { flash = {}, errors = {} } = usePage().props;
    const [activeSection, setActiveSection] = useState('category');
    const [newName, setNewName] = useState('');
    const [newBranch, setNewBranch] = useState('');
    const [editing, setEditing] = useState(null);
    const [currentPage, setCurrentPage] = useState(1);

    const currentSection = sections.find(section => section.key === activeSection) || sections[0];
    const items = useMemo(() => {
        return options.filter(option => {
            if (option.type !== activeSection) return false;
            if (activeSection !== 'area') return true;

            const optionBranch = option.branch_name || option.branch?.name;
            return Boolean(newBranch) && optionBranch === newBranch;
        });
    }, [activeSection, newBranch, options]);
    const pageSize = 10;
    const totalPages = Math.max(1, Math.ceil(items.length / pageSize));
    const paginatedItems = useMemo(() => {
        const start = (currentPage - 1) * pageSize;
        return items.slice(start, start + pageSize);
    }, [currentPage, items]);

    useEffect(() => {
        if (currentPage > totalPages) setCurrentPage(totalPages);
    }, [currentPage, totalPages]);

    const resetForm = () => {
        setNewName('');
        setNewBranch('');
        setEditing(null);
    };

    const addItem = event => {
        event.preventDefault();
        router.post(route('admin.assets.settings.options.store'), {
            type: activeSection,
            value: newName,
            branch: activeSection === 'area' ? newBranch : null,
        }, {
            preserveScroll: true,
            onSuccess: () => {
                setNewName('');
                setEditing(null);
            },
        });
    };

    const startEditing = item => {
        setEditing({
            id: item.id,
            value: item.value,
        });
    };

    const saveEdit = event => {
        event.preventDefault();
        router.put(route('admin.assets.settings.options.update', editing.id), { value: editing.value }, {
            preserveScroll: true,
            onSuccess: () => setEditing(null),
        });
    };

    const removeItem = item => {
        const label = item.name || item.value;
        if (!window.confirm(`Remove "${label}" from ${currentSection.label}?`)) return;

        router.delete(route('admin.assets.settings.options.destroy', item.id), { preserveScroll: true });
    };

    const changePage = page => setCurrentPage(Math.max(1, Math.min(totalPages, page)));

    return (
        <SidebarLayout
            activeModule="Assets"
            sidebarLinks={assetLinks}
            activeSidebarLinkLabel="Settings"
            header={
                <div className="flex w-full flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                    <h2 className="shrink-0 text-xl font-semibold leading-tight text-gray-800">Asset Settings</h2>
                    <nav aria-label="Asset settings sections" className="grid w-full grid-cols-2 gap-3 sm:grid-cols-4 lg:max-w-[58rem]">
                        {sections.map(section => (
                            <button
                                key={section.key}
                                type="button"
                                aria-current={activeSection === section.key ? 'page' : undefined}
                                onClick={() => { setActiveSection(section.key); setCurrentPage(1); resetForm(); }}
                                className={`rounded-md border px-3 py-2.5 text-xs font-black uppercase tracking-wide transition ${
                                    activeSection === section.key
                                        ? 'border-indigo-300 bg-white text-gray-900 shadow-sm ring-1 ring-indigo-100'
                                        : 'border-gray-300 bg-white text-gray-600 hover:bg-gray-100 hover:text-gray-900'
                                }`}
                            >
                                {section.label}
                            </button>
                        ))}
                    </nav>
                </div>
            }
        >
            <Head title="Asset Settings" />
            <div className="min-h-[calc(100dvh-14rem)] pb-6">
                <div className="mx-auto max-w-[100rem] sm:px-6 lg:px-8">
                    <section className="flex min-h-[calc(100dvh-14rem)] flex-col rounded-xl border border-gray-200 bg-white shadow-sm">
                        <div className="flex flex-1 flex-col p-4 sm:p-5 lg:p-6">
                            {flash.success && <div role="status" className="mb-3 shrink-0 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-bold text-emerald-800">{flash.success}</div>}
                            {flash.error && <div role="alert" className="mb-3 shrink-0 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm font-bold text-red-700">{flash.error}</div>}

                            <form onSubmit={addItem} className="mb-4 shrink-0 rounded-lg border border-gray-200 bg-gray-50 p-4">
                                <h3 className="mb-3 text-sm font-black text-gray-900">Add {singularLabels[activeSection]}</h3>
                                {activeSection === 'area' && (
                                    <div className="mb-3">
                                        <label htmlFor="area-branch" className="block text-xs font-bold text-gray-700">Branch</label>
                                        <select id="area-branch" required value={newBranch} onChange={event => setNewBranch(event.target.value)} className="mt-1 w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                                            <option value="">Select branch</option>
                                            {branches.map(branch => <option key={branch.name} value={branch.name}>{branch.parent ? `${branch.parent} / ${branch.name}` : branch.name}</option>)}
                                        </select>
                                        <InputError message={errors.branch} className="mt-1" />
                                    </div>
                                )}
                                <div className="grid items-end gap-3 sm:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
                                    <div>
                                        <label htmlFor="new-setting-value" className="block text-xs font-bold text-gray-700">{singularLabels[activeSection]}</label>
                                        <input id="new-setting-value" required maxLength={255} value={newName} onChange={event => setNewName(event.target.value)} placeholder={`Enter ${singularLabels[activeSection].toLowerCase()} name`} className="mt-1 w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500" />
                                        <InputError message={errors.value || errors.option} className="mt-1" />
                                        {activeSection === 'status' && <p className="mt-2 text-xs leading-5 text-gray-500">New, Assigned, and In Storage are reserved for automatic asset workflows.</p>}
                                        {activeSection === 'condition' && <p className="mt-2 text-xs leading-5 text-gray-500">Good is the default condition and cannot be renamed or removed.</p>}
                                    </div>
                                    <button type="submit" className="inline-flex w-full items-center justify-center rounded-md bg-emerald-600 px-4 py-2.5 text-xs font-black uppercase tracking-wide text-white shadow-sm hover:bg-emerald-700">
                                        Add {singularLabels[activeSection]}
                                    </button>
                                </div>
                            </form>

                            <div className="mb-3 flex shrink-0 items-start justify-between gap-4">
                                <h2 className="text-lg font-black text-gray-900">{currentSection.label}</h2>
                                <span className="shrink-0 rounded-full bg-gray-100 px-3 py-1 text-xs font-bold text-gray-700">
                                    {items.length} items
                                </span>
                            </div>

                            <div className="h-[32rem] shrink-0 overflow-auto rounded-lg border border-gray-200">
                                <table className="relative min-w-full table-auto divide-y divide-gray-200">
                                    <thead className="sticky top-0 z-20 border-b border-gray-200 bg-gray-100 shadow-sm">
                                        <tr>
                                            <th scope="col" className="whitespace-nowrap px-4 py-3 text-left text-xs font-black uppercase tracking-tighter text-gray-500">Option</th>
                                            {activeSection === 'area' && <th scope="col" className="whitespace-nowrap px-4 py-3 text-left text-xs font-black uppercase tracking-tighter text-gray-500">Branch</th>}
                                            <th scope="col" className="whitespace-nowrap px-4 py-3 text-right text-xs font-black uppercase tracking-tighter text-gray-500">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-gray-200 bg-white">
                                        {paginatedItems.length === 0 ? (
                                            <tr>
                                                <td colSpan={activeSection === 'area' ? 3 : 2} className="px-4 py-10 text-center text-sm font-medium text-gray-500">
                                                    {activeSection === 'area' && !newBranch
                                                        ? 'Select a branch to view its areas.'
                                                        : `No ${currentSection.label.toLowerCase()} have been added.`}
                                                </td>
                                            </tr>
                                        ) : paginatedItems.map(item => {
                                            const isEditing = editing?.id === item.id;
                                            const label = item.value;

                                            return isEditing ? (
                                                <tr key={item.id} className="text-sm text-gray-700">
                                                    <td colSpan={activeSection === 'area' ? 3 : 2} className="px-4 py-2">
                                                        <form onSubmit={saveEdit} className="flex flex-col gap-2 sm:flex-row">
                                                            <input
                                                                autoFocus
                                                                required
                                                                maxLength={255}
                                                                value={editing.value}
                                                                onChange={event => setEditing(current => ({ ...current, value: event.target.value }))}
                                                                className="min-w-0 flex-1 rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                                                aria-label={`Edit ${label}`}
                                                            />
                                                            <div className="flex gap-2">
                                                                <button type="submit" className="rounded-md bg-emerald-600 px-3 py-2 text-xs font-black text-white hover:bg-emerald-700">Save</button>
                                                                <button type="button" onClick={() => setEditing(null)} className="rounded-md border border-gray-300 px-3 py-2 text-xs font-bold text-gray-700 hover:bg-gray-50">Cancel</button>
                                                            </div>
                                                        </form>
                                                    </td>
                                                </tr>
                                            ) : (
                                                <tr key={item.id} className="text-sm text-gray-700">
                                                    <td className="whitespace-nowrap px-4 py-2">
                                                        <span className="font-bold text-gray-900">{label}</span>
                                                        {protectedOption(item) && <p className="mt-0.5 text-xs font-semibold text-amber-700">Required by asset workflows</p>}
                                                    </td>
                                                    {activeSection === 'area' && (
                                                        <td className="whitespace-nowrap px-4 py-2 text-gray-600">
                                                            {item.branch_name || item.branch?.name || 'No branch assigned'}
                                                        </td>
                                                    )}
                                                    <td className="whitespace-nowrap px-4 py-2 text-right">
                                                        <div className="flex justify-end gap-3">
                                                            <button type="button" onClick={() => startEditing(item)} disabled={protectedOption(item)} className="text-xs font-bold text-indigo-700 hover:underline disabled:cursor-not-allowed disabled:text-gray-400">Edit</button>
                                                            <button type="button" onClick={() => removeItem(item)} disabled={protectedOption(item)} className="text-xs font-bold text-red-600 hover:underline disabled:cursor-not-allowed disabled:text-gray-400">Remove</button>
                                                        </div>
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>
                            <div className="mt-3 flex shrink-0 flex-wrap items-center justify-between gap-3 border-t border-gray-200 bg-white px-1 py-3">
                                <p className="text-sm font-medium text-gray-500">
                                    Showing <span className="font-bold text-gray-900">{items.length ? ((currentPage - 1) * pageSize) + 1 : 0}–{Math.min(currentPage * pageSize, items.length)}</span>
                                    {' '}of <span className="font-bold text-gray-900">{items.length}</span> options.
                                </p>
                                <div className="flex items-center gap-2">
                                    <button type="button" disabled={currentPage === 1} onClick={() => changePage(currentPage - 1)} className="rounded border px-2 py-1 text-xs disabled:opacity-40">Previous</button>
                                    <span className="flex items-center gap-1 text-xs font-bold text-gray-600">
                                        Page <PageNumberInput value={currentPage} max={totalPages} onChange={changePage} /> of {totalPages}
                                    </span>
                                    <button type="button" disabled={currentPage === totalPages} onClick={() => changePage(currentPage + 1)} className="rounded border px-2 py-1 text-xs disabled:opacity-40">Next</button>
                                </div>
                            </div>
                        </div>
                    </section>
                </div>
            </div>
        </SidebarLayout>
    );
}
