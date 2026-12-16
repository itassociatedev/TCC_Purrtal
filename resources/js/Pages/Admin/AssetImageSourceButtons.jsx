import React from 'react';

export default function AssetImageSourceButtons({ onSelect }) {
    const handleChange = event => {
        const file = event.target.files?.[0] || null;
        onSelect(file);
        event.target.value = '';
    };

    return (
        <div className="flex flex-col-reverse gap-2 sm:flex-row">
            <label className="flex cursor-pointer items-center justify-center rounded-md border border-indigo-200 bg-white px-3 py-3 text-center text-sm font-bold text-indigo-800 hover:bg-indigo-50 sm:py-2 sm:text-xs">
                Choose from gallery or files
                <input type="file" accept="image/*" onChange={handleChange} className="sr-only" />
            </label>
            <label className="flex cursor-pointer items-center justify-center rounded-md bg-indigo-600 px-3 py-3 text-center text-sm font-bold text-white hover:bg-indigo-700 sm:py-2 sm:text-xs">
                Take a picture
                <input type="file" accept="image/*" capture="environment" onChange={handleChange} className="sr-only" />
            </label>
        </div>
    );
}
