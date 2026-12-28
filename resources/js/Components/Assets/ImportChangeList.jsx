/** Now and after, for the saved assets a file would change. The server sends the first 100. */
export default function ImportChangeList({ changes, total }) {
    return (
        <ul className="clear-both max-h-48 divide-y divide-amber-200 overflow-y-auto pt-1 text-gray-800">
            {changes.map(asset => (
                <li key={asset.asset_tag} className="py-1.5">
                    <p className="font-semibold">{asset.name} <span className="font-mono font-normal text-gray-600">{asset.asset_tag}</span></p>
                    <ul>
                        {asset.changes.map(({ label, now, then }) => (
                            <li key={label} className="[overflow-wrap:anywhere]">{label}: <span className="text-gray-500 line-through">{now || 'empty'}</span> <span className="sr-only">becomes</span><span aria-hidden="true">→</span> <span className="font-semibold">{then || 'empty'}</span></li>
                        ))}
                    </ul>
                </li>
            ))}
            {total > changes.length && <li className="py-1.5">and {(total - changes.length).toLocaleString()} more.</li>}
        </ul>
    );
}
