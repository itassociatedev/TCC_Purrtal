import { useEffect, useRef, useState } from 'react';
import { Head, router, usePage } from '@inertiajs/react';
import DateRangeField from '@/Components/DateRangeField';
import LineIcon from '@/Components/LineIcon';
import SidebarLayout from '@/Layouts/SidebarLayout';
import PersonSigningWindow from '@/Components/Assets/PersonSigningWindow';
import SignedFormWindow from '@/Components/Assets/SignedFormWindow';
import SigningBadge from '@/Components/Assets/SigningBadge';
import { getAssetLinks } from '@/Config/navigation';
import { FORM_STATUS, SIGNING } from '@/Utils/signedForms.mjs';
import { useLiveProps } from '@/Utils/useLive';
import useMoreRows from '@/Utils/useMoreRows';

const when = value => value ? new Date(value).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' }) : '';

const FILTERS = {
    people: [['', 'Everyone'], ['to_accept', 'Has not accepted yet'], ['accepted', 'Has accepted'], ['not_signed', 'Accepted, to print'], ['waiting', 'Waiting for approval'], ['signed', 'Everything signed']],
    forms: [['', 'All forms'], ['printed', 'Printed, no scan yet'], ['waiting', 'Waiting for approval'], ['approved', 'Approved'], ['history', 'History'], ['returned', 'Returned to IT']],
};

// What happens to an asset after it is given to someone, in order.
const STEPS = [
    ['to_accept', 'To accept', 'Waiting for the employee', 'bg-rose-600'],
    ['not_signed', 'To print and sign', 'Accepted, IT is next', 'bg-sky-700'],
    ['waiting', 'For approval', 'Waiting for the supervisor', 'bg-amber-600'],
    ['signed', 'Signed', 'Finished', 'bg-emerald-700'],
];

/** Accountability Forms: who accepted and signed for their assets. IT prints and uploads the papers here and the supervisor approves them. */
export default function AccountabilityForms({ filters, way, departments, branches, people, forms, totals, waitingCount, canUpload, canDecide, uploadsWithoutApproval }) {
    const { auth } = usePage().props;
    useLiveProps(['assets', 'approvals'], ['way', 'people', 'forms', 'totals', 'waitingCount', 'waitingSignedForms']);
    const { tab } = filters;
    const [search, setSearch] = useState(filters.search);
    const [person, setPerson] = useState(null);
    const [target, setTarget] = useState(null);
    const openForm = id => { setPerson(null); setTarget({ id, key: Date.now() }); };

    const [filtersOpen, setFiltersOpen] = useState(false);
    const [loading, setLoading] = useState(false);

    // Only the list is fetched again, which keeps a filter light on mobile data.
    const visit = next => router.get(route('admin.assets.forms.index'), Object.fromEntries(Object.entries({ ...filters, search: search.trim(), ...next }).filter(([, value]) => value)), {
        only: ['filters', 'people', 'forms', 'waitingCount'], preserveState: true, preserveScroll: true, replace: true, onStart: () => setLoading(true), onFinish: () => setLoading(false),
    });
    // Searches while typing, like the Asset List.
    const typed = useRef(search);
    useEffect(() => {
        if (typed.current === search) return undefined;
        const timer = setTimeout(() => { typed.current = search; if (search.trim() !== filters.search) visit({}); }, 300);
        return () => clearTimeout(timer);
    }, [search]);
    const resetSearch = () => { typed.current = ''; setSearch(''); };
    const clear = () => { resetSearch(); visit({ search: '', show: '', department: '', branch: '', from: '', to: '' }); };
    const filterCount = [filters.show, filters.department, filters.branch, filters.from || filters.to].filter(Boolean).length;
    const filtered = Boolean(filters.search || filterCount);
    const showTotal = state => { resetSearch(); visit({ tab: 'people', search: '', show: state, department: '', branch: '', from: '', to: '' }); };
    const list = tab === 'people' ? people : forms;
    const { rows, complete, failed, retry, endRef } = useMoreRows(list, route('admin.assets.forms.more'), filters);

    return (
        <SidebarLayout
            activeModule="Assets"
            sidebarLinks={getAssetLinks(auth)}
            activeSidebarLinkLabel="Accountability Forms"
            header={
                <div className="flex w-full flex-wrap items-center justify-between gap-3">
                    <h2 className="text-xl font-semibold leading-tight text-gray-800">Accountability Forms</h2>
                    {canUpload && <button type="button" onClick={() => openForm(null)} className="w-full rounded-md bg-indigo-600 px-4 py-2 text-sm font-bold text-white hover:bg-indigo-700 max-sm:min-h-[44px] sm:w-auto">Upload signed form</button>}
                </div>
            }
        >
            <Head title="Accountability Forms" />
            <div className="mx-auto max-w-7xl space-y-5 py-4 sm:px-6 lg:px-8">
                <ol aria-label="Assets by step. Tap one to see the employees." className="grid grid-cols-2 overflow-hidden rounded-xl border border-gray-200 bg-gray-200 shadow-sm gap-px lg:grid-cols-4">
                    {STEPS.map(([state, label, hint, color], index) => {
                        const chosen = tab === 'people' && filters.show === state;
                        return (
                            <li key={state} className="flex">
                                <button type="button" aria-current={chosen ? 'true' : undefined} onClick={() => showTotal(chosen ? '' : state)} className={`relative w-full px-3 py-3 text-left focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-indigo-500 sm:px-4 sm:py-4 ${chosen ? 'bg-gray-100 shadow-[inset_0_-3px_0_#111]' : 'bg-white hover:bg-gray-50'}`}>
                                    <span className="flex items-center gap-2 text-sm font-bold text-gray-900">
                                        <span aria-hidden="true" className={`flex h-5 w-5 shrink-0 items-center justify-center rounded-full text-[11px] font-black text-white ${color}`}>{index + 1}</span>
                                        {label}
                                    </span>
                                    <span className="mt-2 block text-2xl font-black tabular-nums text-gray-900">{totals[state].toLocaleString()}<span className="ml-1 text-xs font-bold text-gray-500">{totals[state] === 1 ? 'asset' : 'assets'}</span></span>
                                    <span className="block text-xs text-gray-500">{hint}</span>
                                </button>
                            </li>
                        );
                    })}
                </ol>

                <div className="flex gap-1 overflow-x-auto border-b border-gray-200" role="tablist" aria-label="Accountability forms">
                    {[['people', 'Employees'], ['waiting', `For approval (${waitingCount})`], ['forms', 'All forms']].map(([key, label]) => (
                        <button key={key} type="button" role="tab" aria-selected={tab === key} onClick={() => key !== tab && visit({ tab: key, show: '', ...(key === 'people' && { from: '', to: '' }) })} className={`shrink-0 border-b-2 px-2 py-3 text-sm font-bold min-[360px]:px-3 sm:px-4 ${tab === key ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-gray-500'}`}>{label}</button>
                    ))}
                </div>

                {tab === 'forms' && <WaySwitch way={way} />}

                <form onSubmit={event => { event.preventDefault(); typed.current = search; visit({}); }} className={`grid grid-cols-2 items-end gap-3 rounded-xl border border-gray-200 bg-white p-4 shadow-sm ${tab === 'people' ? 'lg:grid-cols-5' : 'lg:grid-cols-4'}`}>
                    <div className="col-span-2">
                        <label>
                            <span className={labelClass}>{tab === 'people' ? 'Name, department, branch or asset tag' : 'Form number, name or asset'}</span>
                            <input type="search" enterKeyHint="search" value={search} onChange={event => setSearch(event.target.value)} className={`${fieldClass} max-sm:min-h-[44px]`} />
                        </label>
                    </div>
                    <button type="button" aria-expanded={filtersOpen} aria-controls="form-filters" onClick={() => setFiltersOpen(open => !open)} className="col-span-2 flex min-h-[44px] items-center justify-between rounded-md border border-gray-300 bg-white px-4 text-sm font-bold text-gray-700 shadow-sm lg:hidden">
                        <span className="flex items-center gap-2">
                            Filters
                            {filterCount > 0 && <span className="rounded-full bg-indigo-600 px-2 py-0.5 text-xs font-black text-white">{filterCount}<span className="sr-only"> in use</span></span>}
                        </span>
                        <LineIcon name="down" className={`h-4 w-4 transition-transform motion-reduce:transition-none ${filtersOpen ? 'rotate-180' : ''}`} />
                    </button>
                    <div id="form-filters" className={`${filtersOpen ? 'contents' : 'hidden'} lg:contents`}>
                        {FILTERS[tab] && <Choice label="Status" value={filters.show} options={FILTERS[tab].filter(([value]) => value !== 'history' || way === 'move')} onChange={show => visit({ show })} />}
                        {tab !== 'people' && <DateRangeField from={filters.from} to={filters.to} onChange={(from, to) => visit({ from, to })} className="min-w-0" labelClassName={labelClass} />}
                        <Choice label="Department" value={filters.department} options={[['', 'All departments'], ...departments.map(name => [name, name])]} onChange={department => visit({ department })} />
                        <Choice label="Branch" value={filters.branch} options={[['', 'All branches'], ...branches.map(name => [name, name])]} onChange={branch => visit({ branch })} />
                    </div>
                    {filtered && <button type="button" onClick={clear} className="tap-link justify-self-start text-sm font-bold text-indigo-700 hover:underline max-lg:col-span-2 lg:py-2">Clear filters</button>}
                </form>

                <section aria-busy={loading} className={`overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm transition-opacity delay-200 motion-reduce:transition-none ${loading ? 'opacity-50' : ''}`}>
                    <ul key={tab} className="loaded-in divide-y divide-gray-100">
                        {tab === 'people' && rows.map(row => <PersonRow key={row.id} row={row} onOpen={() => setPerson(row)} />)}
                        {tab !== 'people' && rows.map(form => <FormRow key={form.id} form={form} onOpen={() => openForm(form.id)} />)}
                        {rows.length === 0 && (
                            <li className="px-4 py-10 text-center text-sm text-gray-500">
                                {filtered ? 'Nothing matches this search and these filters.' : tab === 'people' ? 'Nobody holds an asset yet.' : tab === 'waiting' ? 'No signed form is waiting for approval.' : 'No form has been printed yet. Open an employee to print one.'}
                            </li>
                        )}
                    </ul>
                    {list.total > 0 && (
                        <div ref={endRef} className="border-t border-gray-200 px-4 py-3 text-sm text-gray-500">
                            {failed
                                ? <p role="alert" className="text-amber-900">The next rows could not be loaded. <button type="button" onClick={retry} className="tap-link font-bold underline">Try again</button></p>
                                : complete ? <p>{list.total.toLocaleString()} {tab === 'people' ? (list.total === 1 ? 'employee' : 'employees') : (list.total === 1 ? 'form' : 'forms')}</p> : <p>Showing {rows.length.toLocaleString()} of {list.total.toLocaleString()}. Loading more…</p>}
                        </div>
                    )}
                </section>
            </div>

            <PersonSigningWindow person={person} onClose={() => setPerson(null)} onOpenForm={openForm} canRemind={canUpload} />
            <SignedFormWindow target={target} onClose={() => setTarget(null)} {...{ canUpload, canDecide, uploadsWithoutApproval }} />
        </SidebarLayout>
    );
}

const labelClass = 'block text-xs font-bold text-gray-700';
const fieldClass = 'mt-1 w-full rounded-md border-gray-300 text-sm shadow-sm';

function Choice({ label, value, options, onChange }) {
    return (
        <label className="min-w-0">
            <span className={labelClass}>{label}</span>
            <select value={value} onChange={event => onChange(event.target.value)} className={fieldClass}>
                {options.map(([key, text]) => <option key={key} value={key}>{text}</option>)}
            </select>
        </label>
    );
}

const WAYS = [
    ['keep', 'Way 1', 'Assets keep their old form', 'An older form stays active for the assets first signed on it. A new form covers only the assets added since.'],
    ['move', 'Way 2', 'Assets move to the new form', 'The newest approved form covers every asset on it. The older form becomes History and can still be opened.'],
];

/** Compares the two ways for older forms. It changes only what the site shows, so it can be switched back at any time. */
function WaySwitch({ way }) {
    const [busy, setBusy] = useState(false);
    const choose = next => next !== way && !busy && router.post(route('admin.assets.forms.way'), { way: next }, {
        preserveScroll: true, preserveState: true, onStart: () => setBusy(true), onFinish: () => setBusy(false),
    });
    return (
        <section aria-labelledby="way-title" className="rounded-lg border border-gray-200 bg-white p-4 shadow-sm">
            <h3 id="way-title" className="text-sm font-black text-gray-900">When a newer form is approved</h3>
            <div role="group" aria-labelledby="way-title" className="mt-2 grid grid-cols-2 gap-2 sm:max-w-xl">
                {WAYS.map(([key, label, short]) => (
                    <button key={key} type="button" aria-pressed={way === key} disabled={busy} onClick={() => choose(key)} className={`flex flex-col rounded-md border px-3 py-2 text-left text-sm disabled:opacity-60 ${way === key ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50'}`}><strong className="block">{label}</strong>{short}</button>
                ))}
            </div>
            <p aria-live="polite" className="mt-2 text-sm text-gray-600">{WAYS.find(([key]) => key === way)[3]}</p>
        </section>
    );
}

const rowClass = 'flex w-full flex-wrap items-center justify-between gap-x-4 gap-y-2 px-4 py-3 text-left hover:bg-indigo-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-indigo-500';

const Chip = ({ state, children }) => <span className={`whitespace-nowrap rounded-full border px-2.5 py-0.5 text-[11px] font-bold ${SIGNING[state].className}`}>{children}</span>;

function PersonRow({ row, onOpen }) {
    const [signed, waiting, notSigned, toAccept] = [Number(row.signed), Number(row.waiting), Number(row.not_signed), Number(row.to_accept)];
    const total = signed + waiting + notSigned + toAccept;
    return (
        <li>
            <button type="button" onClick={onOpen} className={rowClass}>
                <span className="min-w-0">
                    <span className="block text-sm font-bold text-gray-900 [overflow-wrap:anywhere]">{row.name}{row.status === 'Disabled' && <span className="font-normal text-gray-500"> (disabled account)</span>}</span>
                    <span className="block text-xs text-gray-500">{[row.department, row.branch].filter(Boolean).join(' · ') || 'No department'}</span>
                </span>
                <span className="flex flex-wrap items-center gap-2">
                    <span className="text-sm tabular-nums text-gray-700"><strong>{signed} of {total}</strong> signed</span>
                    {toAccept > 0 && <Chip state="to_accept">{toAccept} to accept</Chip>}
                    {notSigned > 0 && <Chip state="not_signed">{toAccept ? `${notSigned} accepted` : 'Accepted, ready to print'}</Chip>}
                    {waiting > 0 && <Chip state="waiting">{waiting} for approval</Chip>}
                    {signed === total && <SigningBadge state="signed" />}
                </span>
            </button>
        </li>
    );
}

function FormRow({ form, onOpen }) {
    const last = form.status === 'printed' ? `Printed ${when(form.printed_at)}`
        : form.status === 'waiting' ? `Uploaded ${when(form.uploaded_at)}${form.uploaded_by ? ` by ${form.uploaded_by}` : ''}`
            : `${form.status === 'returned' ? 'Returned' : 'Approved'} ${when(form.decided_at)}${form.decided_by ? ` by ${form.decided_by}` : ''}`;
    return (
        <li>
            <button type="button" onClick={onOpen} className={rowClass}>
                <span className="w-full">
                    <span className="flex items-start justify-between gap-3">
                        <span className="min-w-0 text-sm font-bold text-gray-900 [overflow-wrap:anywhere]"><span className="whitespace-nowrap font-mono">{form.number}</span><span className="max-sm:hidden"> · </span><span className="max-sm:block">{form.person}</span></span>
                        <SigningBadge state={form.status} states={FORM_STATUS} />
                    </span>
                    {(form.department || form.branch) && <span className="block text-xs text-gray-500">{[form.department, form.branch].filter(Boolean).join(' · ')}</span>}
                    <span className="block text-xs text-gray-500">{form.assets} {form.assets === 1 ? 'asset' : 'assets'} on the paper · {last}</span>
                    {form.replaced_by && <span className="mt-0.5 block text-xs text-gray-600">Replaced by <span className="font-mono font-bold">{form.replaced_by}</span></span>}
                    {form.covers?.length > 0 && <span className="mt-0.5 block text-xs text-gray-700 [overflow-wrap:anywhere]"><strong>Covers {form.covers.length} now:</strong> {form.covers.slice(0, 5).join(', ')}{form.covers.length > 5 ? ` and ${form.covers.length - 5} more` : ''}</span>}
                </span>
            </button>
        </li>
    );
}
