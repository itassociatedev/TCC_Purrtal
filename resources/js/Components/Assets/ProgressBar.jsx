/** Slim bar for real progress. `value` is 0 to 100; null means the amount is not known, so no percentage is shown or announced. */
export default function ProgressBar({ value = null, label, className = 'h-1.5 rounded-full' }) {
    const known = value !== null;
    return (
        <div role="progressbar" aria-label={label} aria-valuemin={0} aria-valuemax={100} aria-valuenow={known ? Math.floor(value) : undefined} className={`overflow-hidden bg-gray-200 ${className}`}>
            <div
                key={known ? 'known' : 'unknown'}
                className={`h-full rounded-full bg-indigo-600 dark:bg-indigo-400 ${known ? `transition-transform duration-300 ease-out ${value < 100 ? 'progress-moving' : ''}` : 'progress-unknown'}`}
                style={known ? { transform: `translateX(${value - 100}%)` } : undefined}
            />
        </div>
    );
}

/** A number that is not final yet: a gray block with the size of the number, so nothing moves when it is. */
export function Figure({ loading, children }) {
    return loading
        ? <span key="loading" aria-hidden="true" className="loading-block select-none rounded bg-gray-200 text-transparent">{children}</span>
        : <span key="ready" className="loaded-in">{children}</span>;
}
