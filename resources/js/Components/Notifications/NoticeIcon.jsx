const paths = {
    tickets: 'M4 14v-2a8 8 0 0116 0v2M4 14h3v5H6a2 2 0 01-2-2v-3zm16 0h-3v5h1a2 2 0 002-2v-3z',
    assets: 'M5 5h14a1 1 0 011 1v9H4V6a1 1 0 011-1zM2.5 19h19',
    tasks: 'M4 6.5l1.5 1.5L8 5.5M4 13l1.5 1.5L8 12M12 7h8M12 13.5h8M12 19h5M5 19h1.5',
    bell: 'M18 9a6 6 0 00-12 0c0 6-2.5 7-2.5 7h17S18 15 18 9M10 20a2.2 2.2 0 004 0',
    megaphone: 'M4 10v4h3l8 4V6l-8 4H4zM18.5 9.5a4 4 0 010 5M7.5 14l1 5H11l-1-4',
    document: 'M7 3.5h7l4 4V20a.5.5 0 01-.5.5h-11A.5.5 0 016 20V4.5a1 1 0 011-1zM14 3.5v4h4M9 12.5h6M9 16h4',
    meal: 'M7 3.5v17M4.5 3.5V8a2.5 2.5 0 005 0V3.5M17 20.5v-7M17 13.5c-2 0-2.5-2-2.5-5s1-5 2.5-5v10z',
    calendar: 'M8 3.5v3M16 3.5v3M4.5 10h15M6 5h12a1.5 1.5 0 011.5 1.5v12A1.5 1.5 0 0118 20H6a1.5 1.5 0 01-1.5-1.5v-12A1.5 1.5 0 016 5z',
    cart: 'M3.5 4.5h2l2.2 10.5h10l2-7.5H6.3M9 19.5h.01M16.5 19.5h.01',
    lock: 'M7.5 10.5V8a4.5 4.5 0 019 0v2.5M6 10.5h12v9H6z',
    chat: 'M5 5h14a1 1 0 011 1v9a1 1 0 01-1 1h-7l-4.5 3.5V16H5a1 1 0 01-1-1V6a1 1 0 011-1z',
    people: 'M9 11a3 3 0 100-6 3 3 0 000 6zM3.5 19c0-3 2.5-5 5.5-5s5.5 2 5.5 5M16 11a2.5 2.5 0 000-5M17 14c2 .4 3.5 2.2 3.5 5',
};

export function Line({ name, size = 19 }) {
    return <svg aria-hidden="true" width={size} height={size} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7" strokeLinecap="round" strokeLinejoin="round"><path d={paths[name]} /></svg>;
}

/** The round mark in front of a notification; its color tells the kind. */
export default function NoticeIcon({ name }) {
    return <span className={`notice-icon notice-icon-${['tickets', 'assets', 'tasks'].includes(name) ? name : 'others'}`}><Line name={name} /></span>;
}
