import { useEffect, useState } from 'react';
import axios from 'axios';
import { router } from '@inertiajs/react';
import { addPopups } from './noticePopups.mjs';

const SHOW_MS = 6000;
const SLIDE_MS = 300;

function Popup({ item, onGone }) {
    const [inside, setInside] = useState(false);
    const [leaving, setLeaving] = useState(false);
    const [paused, setPaused] = useState(false);

    useEffect(() => {
        const timer = setTimeout(() => setInside(true), 20);
        return () => clearTimeout(timer);
    }, []);
    useEffect(() => {
        if (paused || leaving) return undefined;
        const timer = setTimeout(() => setLeaving(true), SHOW_MS);
        return () => clearTimeout(timer);
    }, [paused, leaving]);
    useEffect(() => {
        if (!leaving) return undefined;
        const timer = setTimeout(() => onGone(item.id), SLIDE_MS);
        return () => clearTimeout(timer);
    }, [leaving]);

    const open = async () => {
        setLeaving(true);
        if (item.count) {
            // Later, so the click that opens the bell is not also the click that closes it.
            setTimeout(() => document.querySelector('.mobile-notification-fix button')?.click(), 0);
            return;
        }
        await axios.post(route('notifications.read', item.id), {}, { headers: { Accept: 'application/json' } }).catch(() => {});
        if (item.data?.ticket_id) router.visit(route('tickets.all', { selected_ticket: item.data.ticket_id }));
        else if (item.data?.action_url) router.visit(item.data.action_url);
    };

    return (
        <div
            onMouseEnter={() => setPaused(true)}
            onMouseLeave={() => setPaused(false)}
            onFocus={() => setPaused(true)}
            onBlur={() => setPaused(false)}
            className={`pointer-events-auto flex items-start overflow-hidden rounded-lg border border-gray-200 bg-white text-sm text-gray-800 shadow-xl transition-transform duration-300 ease-out motion-reduce:transition-none ${inside && !leaving ? 'translate-x-0' : 'translate-x-[calc(100%+2rem)]'}`}
        >
            <button type="button" onClick={open} className="min-w-0 flex-1 px-4 py-3 text-left hover:bg-gray-50">
                <span className="line-clamp-2 block font-semibold">{item.count ? `You have ${item.count} new notifications` : item.data?.message || 'New notification'}</span>
                <span className="mt-0.5 block truncate text-xs text-gray-500">{item.count ? 'Open the notification bell to read them.' : item.data?.details || item.data?.user_email}</span>
            </button>
            <button type="button" aria-label="Dismiss notification" onClick={() => setLeaving(true)} className="flex h-11 w-11 shrink-0 items-center justify-center text-gray-400 hover:text-gray-700">✕</button>
        </div>
    );
}

/** New notifications slide in from the right for a few seconds. They stay unread in the bell until opened. */
export default function NotificationPopups() {
    const [shown, setShown] = useState([]);
    useEffect(() => {
        const add = event => setShown(old => addPopups(old, event.detail));
        window.addEventListener('new-notices', add);
        return () => window.removeEventListener('new-notices', add);
    }, []);

    return (
        <div role="status" aria-label="New notifications" className="flex flex-col gap-3">
            {shown.map(item => <Popup key={item.id} item={item} onGone={id => setShown(old => old.filter(other => other.id !== id))} />)}
        </div>
    );
}
