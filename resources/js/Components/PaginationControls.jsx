import React from 'react';
import { router } from '@inertiajs/react';
import PageNumberInput from '@/Components/PageNumberInput';

/**
 * The shared pager used across the Asset Management module (same look as the Asset List):
 * Previous · Page [n] of N · Next.
 */
export default function PaginationControls({ currentPage, totalPages, onChange, disabled = false, className = '' }) {
    const lastPage = Math.max(1, totalPages);
    return (
        <div className={`flex flex-wrap items-center gap-1 sm:gap-2 ${className}`}>
            <button type="button" disabled={disabled || currentPage <= 1} onClick={() => onChange(currentPage - 1)} className="rounded border px-2 py-2 text-xs disabled:opacity-40 sm:px-2 sm:py-1">Previous</button>
            <span className="flex items-center gap-1 whitespace-nowrap text-xs font-bold text-gray-600">Page <PageNumberInput className="max-sm:w-11" value={currentPage} max={lastPage} onChange={onChange} /> of {lastPage}</span>
            <button type="button" disabled={disabled || currentPage >= lastPage} onClick={() => onChange(currentPage + 1)} className="rounded border px-2 py-2 text-xs disabled:opacity-40 sm:px-2 sm:py-1">Next</button>
        </div>
    );
}

/**
 * Footer for a Laravel-paginated list (Inertia). `pageName` is the query-string key the
 * controller paginates with (e.g. 'added_page'); other query params are kept.
 */
export function ServerPagination({ page, pageName = 'page', label = 'items', only }) {
    if (!page || !page.total) return null;

    const go = (target) => {
        const url = new URL(window.location.href);
        url.searchParams.set(pageName, String(target));
        router.get(url.pathname + url.search, {}, { preserveScroll: true, preserveState: true, ...(only ? { only } : {}) });
    };

    return (
        <div className="bg-white px-5 py-3 border-t border-gray-200 flex flex-wrap gap-3 items-center justify-between">
            <p className="text-sm text-gray-500 font-medium">Showing <span className="font-bold text-gray-900">{page.from ?? 0}–{page.to ?? 0}</span> of <span className="font-bold text-gray-900">{page.total}</span> {label}.</p>
            <PaginationControls currentPage={page.current_page} totalPages={page.last_page} onChange={go} />
        </div>
    );
}
