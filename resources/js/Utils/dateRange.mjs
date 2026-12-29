// Days are plain 'YYYY-MM-DD' text, counted in UTC, so the phone's own time zone never shifts them.
const DAY = 86400000;
const toDate = day => new Date(`${day}T00:00:00Z`);
const toDay = date => date.toISOString().slice(0, 10);
const plusDays = (day, count) => toDay(new Date(toDate(day).getTime() + count * DAY));

/** Today in the Philippines. */
export const todayInManila = (now = new Date()) => {
    const parts = Object.fromEntries(new Intl.DateTimeFormat('en-US', { timeZone: 'Asia/Manila', year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(now).map(part => [part.type, part.value]));
    return `${parts.year}-${parts.month}-${parts.day}`;
};

export const monthOf = day => day.slice(0, 7);

/** The month `count` months away from 'YYYY-MM'. */
export const plusMonths = (month, count) => {
    const [year, number] = month.split('-').map(Number);
    return monthOf(toDay(new Date(Date.UTC(year, number - 1 + count, 1))));
};

/** The days of a month in weeks that start on Sunday; null fills the places before the 1st. */
export const monthDays = month => {
    const first = `${month}-01`;
    const count = Number(plusDays(`${plusMonths(month, 1)}-01`, -1).slice(8));
    return [...Array(toDate(first).getUTCDay()).fill(null), ...Array.from({ length: count }, (_, index) => plusDays(first, index))];
};

export const quickRanges = today => {
    const thisMonth = monthOf(today);
    return [
        ['Today', today, today],
        ['Last 7 days', plusDays(today, -6), today],
        ['This month', `${thisMonth}-01`, today],
        ['Last month', `${plusMonths(thisMonth, -1)}-01`, plusDays(`${thisMonth}-01`, -1)],
    ];
};

/** The range after a tap: the first tap starts it, the second ends it (in either order), the third starts over. */
export const tapDay = ({ from, to }, day) => {
    if (!from || to) return { from: day, to: '' };
    return day < from ? { from: day, to: from } : { from, to: day };
};

const show = (day, options) => new Intl.DateTimeFormat('en-US', { timeZone: 'UTC', month: 'short', day: 'numeric', ...options }).format(toDate(day));

export const longDay = day => show(day, { month: 'long', weekday: 'long', year: 'numeric' });

/** What the button says: 'Dec 1 – Dec 28', with the year when it is not this year. */
export const rangeLabel = (from, to, today) => {
    const year = { year: 'numeric' };
    const old = [from, to].some(day => day && day.slice(0, 4) !== today.slice(0, 4));
    if (!from && !to) return '';
    if (!to) return `From ${show(from, old && year)}`;
    if (!from) return `Until ${show(to, old && year)}`;
    if (from === to) return show(from, old && year);
    return `${show(from, from.slice(0, 4) !== to.slice(0, 4) && year)} – ${show(to, old && year)}`;
};
