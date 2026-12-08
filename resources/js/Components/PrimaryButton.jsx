// Reusable primary button component with styling
import React from 'react';
export default function PrimaryButton({
    className = '',
    disabled,
    children,
    ...props
}) {
    // Dark mode gives the default (gray-800) button its own colour (clinic-dark.css); buttons
    // that pass their own background keep it.
    const themed = /(^|\s)!?bg-/.test(className) ? '' : 'clinic-primary-button';

    return (
        <button
            {...props}
            className={`${themed} inline-flex items-center rounded-md border border-transparent bg-gray-800 px-4 py-2 text-base font-semibold uppercase tracking-widest text-white transition duration-150 ease-in-out hover:bg-gray-700 focus:bg-gray-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 active:bg-gray-900 ${disabled ? 'opacity-25' : ''} ${className}`}
            disabled={disabled}
        >
            {children}
        </button>
    );
}
