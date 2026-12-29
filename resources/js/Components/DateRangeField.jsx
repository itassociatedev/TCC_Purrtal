import { useId, useState } from 'react';
import LineIcon from '@/Components/LineIcon';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import { longDay, monthDays, monthOf, plusMonths, quickRanges, rangeLabel, tapDay, todayInManila } from '@/Utils/dateRange.mjs';

const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
const FIRST_YEAR = 2000;

function Calendar({ from, to, today, onTap }) {
    const [month, setMonth] = useState(monthOf(to || from || today));
    const [year, number] = month.split('-');
    const thisMonth = monthOf(today);
    const goTo = next => setMonth(next > thisMonth ? thisMonth : next);
    const firstYear = Math.min(FIRST_YEAR, Number(year));
    const arrow = 'flex h-11 w-11 shrink-0 items-center justify-center rounded-md text-gray-700 hover:bg-gray-100 disabled:opacity-30';
    const picker = 'h-11 min-w-0 rounded-md border-gray-300 py-0 pl-2.5 pr-7 text-base font-semibold text-gray-900 shadow-sm sm:text-sm';

    return (
        <div>
            <div className="flex items-center justify-between gap-1">
                <button type="button" aria-label="Previous month" onClick={() => goTo(plusMonths(month, -1))} className={arrow}><LineIcon name="left" className="h-5 w-5" /></button>
                <div className="flex min-w-0 gap-2">
                    <select aria-label="Month" value={number} onChange={event => goTo(`${year}-${event.target.value}`)} className={picker}>
                        {months.map((name, index) => {
                            const value = String(index + 1).padStart(2, '0');
                            return <option key={name} value={value} disabled={`${year}-${value}` > thisMonth}>{name}</option>;
                        })}
                    </select>
                    <select aria-label="Year" value={year} onChange={event => goTo(`${event.target.value}-${number}`)} className={picker}>
                        {Array.from({ length: Number(today.slice(0, 4)) - firstYear + 1 }, (_, index) => Number(today.slice(0, 4)) - index).map(value => <option key={value} value={value}>{value}</option>)}
                    </select>
                </div>
                <button type="button" aria-label="Next month" disabled={month >= thisMonth} onClick={() => goTo(plusMonths(month, 1))} className={arrow}><LineIcon name="right" className="h-5 w-5" /></button>
            </div>
            <div aria-hidden="true" className="mt-3 grid grid-cols-7 text-center text-xs font-semibold text-gray-500">
                {['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'].map(name => <span key={name}>{name}</span>)}
            </div>
            <div className="mt-1 grid grid-cols-7 gap-y-1">
                {monthDays(month).map((day, index) => {
                    if (!day) return <span key={`empty-${index}`} />;
                    const end = day === from || day === to;
                    const between = from && to && day > from && day < to;
                    const look = end ? 'rounded-md bg-indigo-600 font-bold text-white'
                        : between ? 'bg-indigo-100 text-indigo-900'
                            : `rounded-md text-gray-900 hover:bg-gray-100 disabled:opacity-30 ${day === today ? 'font-bold ring-1 ring-inset ring-gray-400' : ''}`;
                    return (
                        <button key={day} type="button" aria-label={longDay(day)} aria-current={day === today ? 'date' : undefined} aria-pressed={Boolean(end || between)} disabled={day > today} onClick={() => onTap(day)} className={`h-11 text-sm tabular-nums focus-visible:outline focus-visible:outline-2 focus-visible:outline-indigo-500 sm:h-10 ${look}`}>
                            {Number(day.slice(8))}
                        </button>
                    );
                })}
            </div>
        </div>
    );
}

function Picker({ title, from, to, onPick }) {
    const today = todayInManila();
    const [range, setRange] = useState({ from, to });
    const label = rangeLabel(range.from, range.to, today);

    return (
        <div className="p-4 sm:p-5">
            <h2 className="text-base font-semibold text-gray-900">{title}</h2>
            <div className="mt-3 grid grid-cols-2 gap-2">
                {quickRanges(today).map(([name, start, end]) => {
                    const chosen = range.from === start && range.to === end;
                    return <button key={name} type="button" aria-pressed={chosen} onClick={() => onPick(start, end)} className={`min-h-[44px] rounded-md border px-3 text-sm font-semibold sm:min-h-[40px] ${chosen ? 'border-indigo-600 bg-indigo-50 text-indigo-700' : 'border-gray-300 text-gray-700 hover:bg-gray-50'}`}>{name}</button>;
                })}
            </div>
            <div className="mt-4 border-t border-gray-200 pt-4">
                <Calendar from={range.from} to={range.to} today={today} onTap={day => setRange(current => tapDay(current, day))} />
            </div>
            <p role="status" className="mt-3 min-h-[2.5rem] text-sm text-gray-700">
                {!label && 'Tap the first day, then the last day.'}
                {label && <span className="font-semibold text-gray-900">{range.from && !range.to ? rangeLabel(range.from, range.from, today) : label}</span>}
                {range.from && !range.to && <span className="block">Tap the last day, or use this day only.</span>}
            </p>
            <div className="mt-3 flex gap-2">
                <SecondaryButton type="button" onClick={() => onPick('', '')} className="min-h-[44px] flex-1 justify-center !px-3 !text-sm !normal-case !tracking-normal">Any date</SecondaryButton>
                <PrimaryButton type="button" disabled={!label} onClick={() => onPick(range.from, range.to || range.from)} className="min-h-[44px] flex-1 justify-center !px-3 !text-sm !normal-case !tracking-normal">{range.from && !range.to ? 'Use this day' : 'Use these dates'}</PrimaryButton>
            </div>
        </div>
    );
}

/** One button for a from and to date. Use it instead of two date inputs: an empty one is a blank box on an iPhone. */
export default function DateRangeField({ label = 'Date', title = 'Choose dates', from = '', to = '', onChange, className = '', labelClassName = '', buttonClassName = 'text-sm' }) {
    const id = useId();
    const [open, setOpen] = useState(false);
    const value = rangeLabel(from, to, todayInManila());

    return (
        <div className={className}>
            <label id={`${id}-label`} htmlFor={`${id}-button`} className="block"><span className={`block ${labelClassName}`}>{label}</span></label>
            <button type="button" id={`${id}-button`} aria-labelledby={`${id}-label ${id}-button`} aria-haspopup="dialog" onClick={() => setOpen(true)} className={`field-button mt-1 flex w-full items-center justify-between gap-2 rounded-md border border-gray-300 bg-white px-3 py-2 text-left shadow-sm focus:border-indigo-500 focus:outline-none focus:ring-1 focus:ring-indigo-500 ${buttonClassName}`}>
                <span className={`truncate ${value ? 'text-gray-900' : 'text-gray-500'}`}>{value || 'Any date'}</span>
                <LineIcon name="calendar" className="h-4 w-4 text-gray-500" />
            </button>
            <Modal show={open} maxWidth="sm" onClose={() => setOpen(false)}>
                <Picker title={title} from={from} to={to} onPick={(start, end) => { onChange(start, end); setOpen(false); }} />
            </Modal>
        </div>
    );
}
