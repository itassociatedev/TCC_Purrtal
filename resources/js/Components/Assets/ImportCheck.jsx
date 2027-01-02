import ChangeList from '@/Components/Assets/ImportChangeList';

const rows = count => `${count.toLocaleString()} ${count === 1 ? 'row' : 'rows'}`;
const assets = count => `${count.toLocaleString()} ${count === 1 ? 'asset' : 'assets'}`;

/** What importing one file will do. Nothing is saved yet: the user corrects the file, or says what may happen. */
export default function ImportCheck({ name, result, existing, missing, disabled, onExisting }) {
    const { created, updated, same, changes, problems, problem_count: wrong, warnings = [], notes } = result;
    return (
        <div className="mt-2 space-y-3 text-xs text-gray-700">
            <p className="font-semibold text-gray-900">
                {created > 0 ? `${assets(created)} will be added. ` : 'No new assets. '}
                {same > 0 && `${assets(same)} already saved, with nothing new. `}
            </p>

            {wrong > 0 && <section aria-label={`Rows to correct in ${name}`} className="rounded-md border border-red-200 bg-red-50 p-3">
                <h3 className="font-bold text-red-800">{rows(wrong)} to correct</h3>
                <ul className="mt-1 max-h-40 space-y-1 overflow-y-auto text-red-800">
                    {problems.map(row => <li key={row.row}><span className="font-semibold">Row {row.row}{row.name && ` (${row.name})`}:</span> {row.problems.join(' ')}</li>)}
                    {wrong > problems.length && <li>and {rows(wrong - problems.length)} more.</li>}
                </ul>
                <p className="mt-2 text-gray-700">{wrong === 1 ? 'This row is' : 'These rows are'} left out if you import now. To include {wrong === 1 ? 'it' : 'them'}, correct the file and add it again.</p>
            </section>}

            {warnings.length > 0 && <section aria-label={`Saved differently from ${name}`} className="rounded-md border border-amber-200 bg-amber-50 p-3">
                <h3 className="font-bold text-amber-900">Some rows are saved differently from the file</h3>
                <ul className="mt-1 max-h-40 list-disc space-y-1 overflow-y-auto pl-4 text-gray-800">{warnings.map(warning => <li key={warning}>{warning}</li>)}</ul>
            </section>}

            {updated > 0 && <fieldset disabled={disabled} className={`rounded-md border p-3 ${missing ? 'border-red-300' : 'border-amber-200'} bg-amber-50`}>
                <legend className="float-left w-full font-bold text-amber-900">{assets(updated)} already in Purrtal {updated === 1 ? 'has' : 'have'} other details in this file</legend>
                <ChangeList changes={changes} total={updated} />
                <div className="mt-2 space-y-1 text-sm text-gray-800">
                    {[['skip', 'Keep what is in Purrtal'], ['update', 'Replace with the details in the file']].map(([value, label]) => (
                        <label key={value} className="flex min-h-9 cursor-pointer items-center gap-2">
                            <input type="radio" name={`existing-${name}`} value={value} checked={existing === value} onChange={() => onExisting(value)} className="border-gray-300 text-indigo-600 focus:ring-indigo-500" />
                            {label}
                        </label>
                    ))}
                </div>
                {missing && <p role="alert" className="mt-1 text-red-600">Choose what to do with {updated === 1 ? 'this asset' : 'these assets'}.</p>}
            </fieldset>}

            {notes.length > 0 && <ul aria-label="Good to know" className="max-h-28 list-disc space-y-1 overflow-y-auto pl-4 text-gray-600">{notes.map(note => <li key={note}>{note}</li>)}</ul>}
        </div>
    );
}
