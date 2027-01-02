import { useEffect, useRef, useState } from 'react';
import { Link } from '@inertiajs/react';
import ApplicationLogo from '@/Components/ApplicationLogo';
import LineIcon from '@/Components/LineIcon';
import NoticeIcon, { Line } from './NoticeIcon';
import { byDay, countsOf, GROUPS, groupOf, iconOf, TAB_NAMES, timeAgo, wordsOf } from './notices.mjs';
import './notifications.css';

const TABS = ['all', ...GROUPS];
const EMPTY = {
    all: 'New tickets, assets, tasks and announcements will show here.',
    tickets: 'Updates on IT tickets will show here.',
    assets: 'Assets given to you, and answers to your asset requests, will show here.',
    tasks: 'New tasks, reviews and deadlines will show here.',
    others: 'Announcements, documents, requests and meals will show here.',
};

function Notice({ item, onOpen }) {
    const { title, details, reference } = wordsOf(item);
    return (
        <li>
            <button type="button" className={`notice ${item.read_at ? '' : 'notice-unread'}`} onClick={() => onOpen(item)}>
                <NoticeIcon name={iconOf(item)} />
                <span className="notice-words">
                    <span className="notice-title">{title}</span>
                    {details && <span className="notice-details">{details}</span>}
                    <span className="notice-foot"><time dateTime={item.created_at}>{timeAgo(item.created_at)}</time>{reference && <span>{reference}</span>}</span>
                    {item.data?.action_label && !item.read_at && <span className="notice-action">{item.data.action_label}</span>}
                </span>
                {!item.read_at && <span className="notice-dot"><span className="sr-only">Unread</span></span>}
            </button>
        </li>
    );
}

/** One bell for the whole site. `extra` holds alerts that only this browser knows, such as overdue tasks. */
export default function NotificationBell({ notifications, extra = [], onExtraOpen, onExtraRead, onExtraClear }) {
    const [open, setOpen] = useState(false);
    const [tab, setTab] = useState('all');
    const [asking, setAsking] = useState(false);
    const root = useRef(null);
    const bell = useRef(null);
    const list = useRef(null);

    useEffect(() => {
        const show = () => setOpen(true);
        window.addEventListener('open-notifications', show);
        return () => window.removeEventListener('open-notifications', show);
    }, []);
    useEffect(() => {
        if (!open) return undefined;
        const outside = event => { if (!root.current?.contains(event.target)) setOpen(false); };
        const escape = event => { if (event.key === 'Escape') { setOpen(false); bell.current?.focus(); } };
        document.addEventListener('pointerdown', outside);
        document.addEventListener('keydown', escape);
        return () => { document.removeEventListener('pointerdown', outside); document.removeEventListener('keydown', escape); };
    }, [open]);
    useEffect(() => { setAsking(false); list.current?.scrollTo(0, 0); }, [tab, open]);

    const own = countsOf(extra);
    const unreadIn = name => (name === 'all' ? GROUPS : [name]).reduce((sum, group) => sum + notifications.groups[group].unread + own[group].unread, 0);
    const inTab = item => tab === 'all' || groupOf(item) === tab;
    const loaded = notifications.items.filter(inTab);
    const local = extra.filter(inTab);
    const shown = [...local, ...loaded].sort((a, b) => (b.created_at || '').localeCompare(a.created_at || ''));
    const total = (tab === 'all' ? GROUPS : [tab]).reduce((sum, group) => sum + notifications.groups[group].total, 0);
    const unread = notifications.unread + GROUPS.reduce((sum, group) => sum + own[group].unread, 0);
    const where = tab === 'all' ? '' : ` in ${TAB_NAMES[tab]}`;

    const choose = item => {
        setOpen(false);
        if (local.includes(item)) onExtraOpen?.(item); else notifications.open(item);
    };
    const readAll = () => {
        if (local.some(item => !item.read_at)) onExtraRead?.(local.map(item => item.id));
        if (loaded.length || total) notifications.readAll(tab);
    };
    const clear = async () => {
        if (!total || await notifications.clearRead(tab)) {
            onExtraClear?.(local.filter(item => item.read_at).map(item => item.id));
            setAsking(false);
        }
    };

    return (
        <div className="notice-root" ref={root}>
            <button ref={bell} type="button" className="notice-bell rounded-full" aria-label={unread ? `Notifications, ${unread} unread` : 'Notifications'} aria-expanded={open} onClick={() => setOpen(!open)}>
                <Line name="bell" size={20} />
                {unread > 0 && <span aria-hidden="true" className="notice-count">{unread > 99 ? '99+' : unread}</span>}
            </button>

            {open && (
                <section className="notice-panel" aria-label="Notifications">
                    <header>
                        <h2>Notifications</h2>
                        {unreadIn(tab) > 0 && <button type="button" className="notice-link" disabled={Boolean(notifications.busy)} onClick={readAll}>{notifications.busy === 'read' ? 'Marking…' : 'Mark all as read'}</button>}
                        <button type="button" className="notice-close" aria-label="Close notifications" onClick={() => { setOpen(false); bell.current?.focus(); }}><LineIcon name="close" className="h-5 w-5" /></button>
                    </header>

                    <div className="notice-tabs" role="group" aria-label="Show">
                        {TABS.map(name => {
                            const count = unreadIn(name);
                            return (
                                <button key={name} type="button" aria-current={tab === name} onClick={() => setTab(name)}>
                                    {TAB_NAMES[name]}
                                    {name !== 'all' && count > 0 && <span className="notice-tab-count">{count > 99 ? '99+' : count}<span className="sr-only"> unread</span></span>}
                                </button>
                            );
                        })}
                    </div>

                    <div className="notice-list" ref={list}>
                        {byDay(shown).map(([day, items]) => (
                            <section key={day} aria-label={day}>
                                <h3>{day}</h3>
                                <ul>{items.map(item => <Notice key={item.id} item={item} onOpen={choose} />)}</ul>
                            </section>
                        ))}
                        {!shown.length && (
                            <div className="notice-empty">
                                <ApplicationLogo className="notice-cat" />
                                <p>You're all caught up</p>
                                <small>{EMPTY[tab]}</small>
                            </div>
                        )}
                        {total > loaded.length && <button type="button" className="notice-older" disabled={Boolean(notifications.busy)} onClick={() => notifications.older(tab)}>{notifications.busy === 'older' ? 'Loading…' : 'Show older'}</button>}
                    </div>

                    {(tab === 'tickets' || shown.some(item => item.read_at)) && (
                        <footer>
                            {asking ? (
                                <>
                                    <span>Remove the ones you already read{where}?</span>
                                    <button type="button" className="notice-link" onClick={() => setAsking(false)}>Keep</button>
                                    <button type="button" className="notice-remove" disabled={Boolean(notifications.busy)} onClick={clear}>{notifications.busy === 'clear' ? 'Removing…' : 'Remove'}</button>
                                </>
                            ) : (
                                <>
                                    {tab === 'tickets' && <Link href={route('tickets.dashboard')} className="notice-link">Open IT Support</Link>}
                                    {shown.some(item => item.read_at) && <button type="button" className="notice-link notice-quiet" onClick={() => setAsking(true)}>Clear read</button>}
                                </>
                            )}
                        </footer>
                    )}
                </section>
            )}
        </div>
    );
}
