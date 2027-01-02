/** Plain rules of the notification panel: which tab, which words, which order. */
export const GROUPS = ['tickets', 'assets', 'tasks', 'others'];
export const TAB_NAMES = { all: 'All', tickets: 'Tickets', assets: 'Assets', tasks: 'Tasks', others: 'Others' };

/** Same rule as NotificationController::groupOf. */
export function groupOf(item) {
    if (/TicketNotification$/.test(item?.type || '')) return 'tickets';
    const found = { assets: 'assets', tasks: 'tasks', 'task module': 'tasks' };
    return found[String(item?.data?.module || '').trim().toLowerCase()] || 'others';
}

const ICONS = [
    [/Announcement/, 'megaphone'], [/Meal/, 'meal'], [/Schedule/, 'calendar'], [/Document/, 'document'],
    [/PRStatus|POStatus|PRPOCc|PendingApproval|DeletionRequest/, 'cart'], [/Password|AccountLocked/, 'lock'],
    [/Feedback/, 'chat'], [/Manpower/, 'people'],
];
export function iconOf(item) {
    const group = groupOf(item);
    return group !== 'others' ? group : ICONS.find(([name]) => name.test(item?.type || ''))?.[1] || 'bell';
}

const capital = text => text.charAt(0).toUpperCase() + text.slice(1);

/** A headline, one line of detail and a reference number, from the sentence the server saved. */
export function wordsOf(item) {
    const data = item?.data || {};
    // The icon already shows the kind, so the emoji in front of older alerts is not needed.
    const message = String(data.message || 'New notification').replace(/^[\p{Extended_Pictographic}\uFE0F\u200D\s]+/u, '');
    const details = data.details || data.user_email || '';
    const group = groupOf(item);
    if (group === 'tasks' && data.action) return { title: message, details: `${data.action}. ${details}`.trim(), reference: '' };
    if (group !== 'tickets') return { title: message, details, reference: '' };

    const arrived = message.match(/^New (imported )?ticket #([^\s:]+):\s*([\s\S]*)$/i);
    if (arrived) return { title: arrived[3], details: arrived[1] ? 'New imported ticket' : 'New ticket', reference: arrived[2] };
    const update = message.match(/^Ticket #([^\s:]+):?\s+([\s\S]*)$/i);
    if (!update) return { title: message, details, reference: '' };
    const rest = update[2].replace(/^has been assigned to you\.?$/i, 'Ticket assigned to you').replace(/^was /i, 'Ticket ');
    const split = rest.match(/^([^:.]{3,60})[:.]\s+([\s\S]+)$/);
    if (data.subject) return { title: data.subject, details: capital(rest), reference: update[1] };
    return { title: capital((split ? split[1] : rest).replace(/\.$/, '')), details: split ? capital(split[2]) : details, reference: update[1] };
}

export function timeAgo(date, now = new Date()) {
    const seconds = Math.floor((now - new Date(date)) / 1000);
    if (!date || Number.isNaN(seconds)) return '';
    if (seconds < 60) return 'Just now';
    if (seconds < 3600) return `${Math.floor(seconds / 60)} min ago`;
    if (seconds < 86400) return `${Math.floor(seconds / 3600)} hr ago`;
    return new Date(date).toLocaleDateString('en-PH', { month: 'short', day: 'numeric', ...(new Date(date).getFullYear() === now.getFullYear() ? {} : { year: 'numeric' }) });
}

/** Today, Yesterday and Earlier, without empty ones. */
export function byDay(items, now = new Date()) {
    const midnight = new Date(now.getFullYear(), now.getMonth(), now.getDate()).getTime();
    const yesterday = new Date(now.getFullYear(), now.getMonth(), now.getDate() - 1).getTime();
    const days = { Today: [], Yesterday: [], Earlier: [] };
    for (const item of items) {
        const at = new Date(item.created_at).getTime();
        days[at >= midnight ? 'Today' : at >= yesterday ? 'Yesterday' : 'Earlier'].push(item);
    }
    return Object.entries(days).filter(([, list]) => list.length);
}

const newest = (a, b) => (b.created_at || '').localeCompare(a.created_at || '') || String(b.id).localeCompare(String(a.id));

/**
 * Puts the newest list from the server into what is on screen. Older ones that were loaded stay;
 * one that the server no longer has (read and cleared elsewhere, or replaced by a newer one) goes.
 */
export function mergeNewest(current, incoming, complete) {
    const last = [...incoming].sort(newest).at(-1);
    const kept = complete ? [] : current.filter(item => last && newest(last, item) < 0);
    return addOlder(incoming, kept);
}
export function addOlder(current, older) {
    const known = new Set(current.map(item => item.id));
    return [...current, ...older.filter(item => !known.has(item.id) && known.add(item.id))].sort(newest);
}

/** The last one of a tab without gaps above it; "older" continues from there. */
export function lastLoaded(items, tab, groups) {
    if (tab !== 'all') return items.filter(item => groupOf(item) === tab).at(-1);
    // All: the kind whose loaded part ends first decides, as older ones of that kind are still missing.
    return ['tickets', 'rest'].map(kind => {
        const list = items.filter(item => (groupOf(item) === 'tickets') === (kind === 'tickets'));
        const total = GROUPS.filter(group => (group === 'tickets') === (kind === 'tickets')).reduce((sum, group) => sum + (groups[group]?.total || 0), 0);
        return list.length < total ? list.at(-1) : null;
    }).filter(Boolean).sort(newest)[0];
}

export function countsOf(items) {
    const counts = Object.fromEntries(GROUPS.map(group => [group, { unread: 0, total: 0 }]));
    for (const item of items) {
        counts[groupOf(item)].total++;
        if (!item.read_at) counts[groupOf(item)].unread++;
    }
    return counts;
}

/** Ones opened here count as read at once, also while that is still on its way to the server. */
export function applyReads(items, groups, readIds) {
    const counts = Object.fromEntries(GROUPS.map(group => [group, { ...groups[group] }]));
    const list = items.map(item => {
        if (item.read_at || !readIds.has(item.id)) return item;
        const count = counts[groupOf(item)];
        count.unread = Math.max(0, count.unread - 1);
        return { ...item, read_at: new Date().toISOString() };
    });
    return { items: list, groups: counts };
}
