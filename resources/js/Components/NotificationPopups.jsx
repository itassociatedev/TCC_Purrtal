import { useEffect, useState } from 'react';
import LineIcon from './LineIcon';
import NoticeIcon from './Notifications/NoticeIcon';
import { iconOf, wordsOf } from './Notifications/notices.mjs';
import { openNotice, saveRead } from './Notifications/useNotifications';
import './Notifications/notifications.css';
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

    const open = () => {
        setLeaving(true);
        if (item.count) {
            // Later, so the click that opens the panel is not also the click that closes it.
            setTimeout(() => window.dispatchEvent(new CustomEvent('open-notifications')), 0);
            return;
        }
        if (item.open) { item.open(); return; }
        saveRead(item.id).catch(() => {});
        openNotice(item);
    };
    const { title, details } = item.count
        ? { title: `${item.count} new notifications`, details: 'Open the bell to read them.' }
        : wordsOf(item);

    return (
        <div
            onMouseEnter={() => setPaused(true)}
            onMouseLeave={() => setPaused(false)}
            onFocus={() => setPaused(true)}
            onBlur={() => setPaused(false)}
            className={`notice-popup transition-transform duration-300 ease-out motion-reduce:transition-none ${inside && !leaving ? 'translate-x-0' : 'translate-x-[calc(100%+2rem)]'}`}
        >
            <button type="button" onClick={open} className="notice-popup-open">
                <NoticeIcon name={item.count ? 'bell' : iconOf(item)} />
                <span className="notice-words">
                    <span className="notice-title">{title}</span>
                    {details && <span className="notice-details">{details}</span>}
                </span>
            </button>
            <button type="button" aria-label="Dismiss notification" onClick={() => setLeaving(true)} className="notice-close"><LineIcon name="close" className="h-4 w-4" /></button>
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
