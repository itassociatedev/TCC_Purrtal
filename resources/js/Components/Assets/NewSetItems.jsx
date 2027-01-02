import React from 'react';
import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import TextInput from '@/Components/TextInput';
import AssetImageSourceButtons from '@/Pages/Admin/AssetImageSourceButtons';
import { becomesBroken } from '@/Utils/assetFindings.mjs';

const MOST = 19; // the server's limit
const blankItem = () => ({ key: `${Date.now()}-${Math.random()}`, name: '', category: '', model_no: '', serial_no: '', condition: 'Good', unit_value: '', image: null });

/** The other assets of a new set, on the Add form. The asset of the form itself is the main item. */
export default function NewSetItems({ items, categories = [], conditions = [], errors = {}, onChange }) {
    const change = (index, changes) => onChange(items.map((item, i) => (i === index ? { ...item, ...changes } : item)));
    const select = 'mt-1 w-full rounded-md border-gray-300 py-2 text-sm font-bold shadow-sm';

    return (
        <section aria-label="Items of this set" className="mt-6 border-t border-gray-100 pt-6">
            <h3 className="text-sm font-bold text-gray-900">Does it come with other items?</h3>
            <p className="mt-1 text-sm text-gray-600">
                For example a PC with its monitor and mouse. The asset above is the main item. Each item gets its own tag and has the same branch, department, area, person, status, supplier and dates.
            </p>
            {errors.parts && <InputError message={errors.parts} className="mt-2" />}

            {items.length > 0 && (
                <ol className="mt-4 space-y-4">
                    {items.map((item, index) => {
                        const id = field => `set-item-${item.key}-${field}`;
                        const error = field => errors[`parts.${index}.${field}`];
                        const needsPhoto = becomesBroken(item.condition, '');
                        const text = (field, label, props = {}) => (
                            <div>
                                <InputLabel htmlFor={id(field)} value={label} />
                                <TextInput id={id(field)} className="mt-1 w-full text-sm font-bold" value={item[field]} onChange={event => change(index, { [field]: event.target.value })} {...props} />
                                <InputError message={error(field)} className="mt-1" />
                            </div>
                        );
                        return (
                            <li key={item.key} className="rounded-lg border border-gray-200 bg-gray-50 p-4">
                                <div className="mb-3 flex items-center justify-between gap-3">
                                    <h4 className="min-w-0 break-words text-sm font-bold text-gray-800">Item {index + 1}{item.name && `: ${item.name}`}</h4>
                                    <button type="button" onClick={() => onChange(items.filter((_, i) => i !== index))} aria-label={`Remove item ${index + 1}${item.name ? `, ${item.name}` : ''}`} className="shrink-0 rounded-md px-3 py-2 text-sm font-bold text-red-700 hover:bg-red-50">Remove</button>
                                </div>
                                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
                                    {text('name', 'Name *', { required: true, maxLength: 255 })}
                                    <div>
                                        <InputLabel htmlFor={id('category')} value="Category" />
                                        <select id={id('category')} className={select} value={item.category} onChange={event => change(index, { category: event.target.value })}>
                                            <option value="">Select Category</option>
                                            {categories.map(category => <option key={category} value={category}>{category}</option>)}
                                        </select>
                                        <InputError message={error('category')} className="mt-1" />
                                    </div>
                                    <div>
                                        <InputLabel htmlFor={id('condition')} value="Condition *" />
                                        <select id={id('condition')} required className={select} value={item.condition} onChange={event => change(index, { condition: event.target.value })}>
                                            {[...new Set([...conditions, item.condition])].map(condition => <option key={condition} value={condition}>{condition}</option>)}
                                        </select>
                                        <InputError message={error('condition')} className="mt-1" />
                                    </div>
                                    {text('model_no', 'Model No.', { maxLength: 255 })}
                                    {text('serial_no', 'Serial No.', { maxLength: 255 })}
                                    {text('unit_value', 'Unit Value (₱)', { type: 'number', min: 0, step: '0.01' })}
                                </div>
                                <div className="mt-4">
                                    <p className="mb-2 text-sm font-medium text-gray-700">{needsPhoto ? 'Photo that shows it is broken *' : 'Photo (optional)'}</p>
                                    <div className="flex flex-wrap items-center gap-3">
                                        {item.preview && <img src={item.preview} alt={`Photo of ${item.name || `item ${index + 1}`}`} className="h-20 w-20 rounded-md border border-gray-200 bg-white object-cover" />}
                                        <AssetImageSourceButtons onSelect={file => file && change(index, { image: file, preview: URL.createObjectURL(file) })} />
                                    </div>
                                    <InputError message={error('image')} className="mt-2" />
                                </div>
                            </li>
                        );
                    })}
                </ol>
            )}

            {items.length < MOST
                ? <button type="button" onClick={() => onChange([...items, blankItem()])} className="mt-4 rounded-md border border-indigo-200 bg-white px-4 py-3 text-sm font-bold text-indigo-800 hover:bg-indigo-50">{items.length ? 'Add another item' : 'Add an item to this set'}</button>
                : <p className="mt-4 text-sm text-gray-600">A new set can have {MOST} items. Add more later from the Asset List.</p>}
        </section>
    );
}

/** What the server needs; the key and the preview are only for the screen. */
export const setItemsToSend = items => items.map(({ key, preview, image, ...item }) => (image ? { ...item, image } : item));
