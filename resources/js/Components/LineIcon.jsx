const paths = {
    sort: 'M8 9l4-4 4 4M8 15l4 4 4-4',
    up: 'M5 15l7-7 7 7',
    down: 'M19 9l-7 7-7-7',
    left: 'M15 19l-7-7 7-7',
    right: 'M9 5l7 7-7 7',
    calendar: 'M8 3v4M16 3v4M4 10h16M6 5h12a2 2 0 012 2v11a2 2 0 01-2 2H6a2 2 0 01-2-2V7a2 2 0 012-2z',
    close: 'M6 18L18 6M6 6l12 12',
};

/** Small icon drawn as a picture. Use it instead of a symbol such as ↕ or ✕, which some devices show as an emoji. */
export default function LineIcon({ name, className = 'h-4 w-4' }) {
    return (
        <svg aria-hidden="true" className={`shrink-0 ${className}`} fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth="2">
            <path strokeLinecap="round" strokeLinejoin="round" d={paths[name]} />
        </svg>
    );
}
