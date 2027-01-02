import { useEffect, useMemo, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import axios from 'axios';
import { isLightConnection } from '@/Utils/connection.mjs';
import { receiveMarks } from '@/Utils/live.mjs';
import { newNotices } from '@/Components/noticePopups.mjs';
import useTicketNotificationSounds from '@/Components/useTicketNotificationSounds';
import { addOlder, applyReads, countsOf, groupOf, lastLoaded, mergeNewest } from './notices.mjs';

// Kept while the person moves from page to page, so an opened one does not turn unread again.
const readIds = new Set();

const tell = message => window.dispatchEvent(new CustomEvent('flash-toast', { detail: { message, type: 'error' } }));
const TICKETS_SENT = 30;
const OTHERS_SENT = 20;

export const openNotice = (item) => {
    if (item.data?.ticket_id) router.visit(route('tickets.all', { selected_ticket: item.data.ticket_id }));
    else if (item.data?.action_url) router.visit(item.data.action_url);
};

/** Saves it in the background: on a slow connection the page behind it should not wait for this. */
export function saveRead(id) {
    readIds.add(id);
    return axios.post(route('notifications.read', id), {}, { background: true });
}

export default function useNotifications(auth) {
    const user = auth?.user?.id;
    const start = useMemo(() => [...(auth?.notifications || []), ...(auth?.ticketNotifications || [])], [auth?.notifications, auth?.ticketNotifications]);
    const [items, setItems] = useState(() => addOlder([], start));
    const [groups, setGroups] = useState(null);
    const [busy, setBusy] = useState('');
    const [, readAgain] = useState(0);
    // An answer that was already on its way when something was marked or cleared is out of date.
    const revision = useRef(0);
    const saving = useRef(0);
    const request = useRef(null);

    const show = (tickets, others, totals) => {
        setItems(old => [
            ...mergeNewest(old.filter(item => groupOf(item) === 'tickets'), tickets, tickets.length < TICKETS_SENT),
            ...mergeNewest(old.filter(item => groupOf(item) !== 'tickets'), others, others.length < OTHERS_SENT),
        ].sort((a, b) => (b.created_at || '').localeCompare(a.created_at || '') || String(b.id).localeCompare(String(a.id))));
        if (totals) setGroups(totals);
        const fresh = newNotices(user, [...others, ...tickets].filter(item => !readIds.has(item.id)));
        if (fresh.length) window.dispatchEvent(new CustomEvent('new-notices', { detail: fresh }));
    };

    useEffect(() => {
        if (user) show(auth.ticketNotifications || [], auth.notifications || [], null);
    }, [start, user]);

    useEffect(() => {
        if (!user) return undefined;
        let stopped = false;
        let asking = false;
        const refresh = async () => {
            if (asking || document.hidden || navigator.onLine === false || saving.current) return;
            asking = true;
            const asked = revision.current;
            try {
                const { data, headers } = await axios.get(route('notifications.ticketing-feed'), { background: true, timeout: 30000 });
                receiveMarks(headers['x-live']);
                if (!stopped && asked === revision.current) show(data.notifications, data.portal.notifications, data.groups);
            } catch (error) { console.error('Unable to refresh notifications', error); } finally { asking = false; }
        };
        request.current = refresh;
        refresh();
        const timer = setInterval(refresh, isLightConnection() ? 30000 : 10000);
        // Back in this tab, or back online: catch up at once. A phone does not always say "focus" when it is unlocked.
        const events = [[window, 'focus'], [window, 'online'], [document, 'visibilitychange']];
        events.forEach(([target, name]) => target.addEventListener(name, refresh));
        return () => { stopped = true; clearInterval(timer); events.forEach(([target, name]) => target.removeEventListener(name, refresh)); };
    }, [user]);

    // Until the first check, the numbers of the page itself: tabs count what is loaded, the bell is exact.
    const shown = applyReads(items, groups || countsOf(items), readIds);
    const unread = groups
        ? Object.values(shown.groups).reduce((sum, group) => sum + group.unread, 0)
        : Math.max(0, (auth?.unreadNotificationsCount || 0) + (auth?.ticketUnreadNotificationsCount || 0) - items.filter(item => !item.read_at && readIds.has(item.id)).length);

    const withSound = useMemo(() => items.filter(item => ['tickets', 'tasks'].includes(groupOf(item))), [items]);
    useTicketNotificationSounds(withSound, `${user}:self`, groups !== null);

    const change = async (name, work, failure) => {
        if (busy) return false;
        setBusy(name);
        saving.current++;
        revision.current++;
        try { await work(); return true; } catch { if (failure) tell(failure); return false; } finally {
            saving.current--;
            revision.current++;
            setBusy('');
            request.current?.();
        }
    };

    return {
        items: shown.items,
        groups: shown.groups,
        unread,
        busy,
        open(item) {
            if (!item.read_at) {
                saveRead(item.id).catch(() => { readIds.delete(item.id); readAgain(n => n + 1); tell('That notification could not be marked as read. It stays unread for now.'); });
                readAgain(n => n + 1);
            }
            openNotice(item);
        },
        readAll: group => change('read', async () => {
            await axios.post(route('notifications.mark-all-read'), { group });
            const at = new Date().toISOString();
            const mine = item => group === 'all' || groupOf(item) === group;
            setItems(old => old.map(item => (mine(item) && !item.read_at ? { ...item, read_at: at } : item)));
            setGroups(old => old && Object.fromEntries(Object.entries(old).map(([name, count]) => [name, group === 'all' || name === group ? { ...count, unread: 0 } : count])));
        }, 'The notifications could not be marked as read. Check your connection and try again.'),
        clearRead: group => change('clear', async () => {
            await axios.post(route('notifications.clear'), { group });
            setItems(old => old.filter(item => !(item.read_at || readIds.has(item.id)) || (group !== 'all' && groupOf(item) !== group)));
        }, 'The notifications could not be cleared. Check your connection and try again.'),
        older: group => change('older', async () => {
            const last = lastLoaded(items, group, shown.groups);
            const { data } = await axios.get(route('notifications.load-more'), { params: { group, before: last?.id, offset: 0 } });
            setItems(old => addOlder(old, data.notifications));
        }, 'Older notifications could not be loaded. Check your connection and try again.'),
    };
}
