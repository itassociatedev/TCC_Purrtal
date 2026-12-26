// Thin outline icons match the reference: muted blue normally, black when active. Dark mode colors are in clinic-dark.css.
// Inline SVG stays crisp at sidebar size and needs no image or icon dependency.
export default function TicketSidebarIcon({ kind, active }) {
    const paths = {
        faq: 'M9 9a3 3 0 1 1 5 2c-2 1-2 2-2 3M12 17h.01M22 12a10 10 0 1 1-20 0 10 10 0 0 1 20 0Z',
        faq_approvals: 'M9 12l2 2 4-4M5 3h14v18H5z',
        admin: 'M4 6h16M4 12h16M4 18h16M8 3v6m8 0v6m-6 0v6',
        handover: 'M3 8h16m-4-4 4 4-4 4M21 16H5m4-4-4 4 4 4',
        // Spiral notebook and pencil from the Pending revisions reference.
        revisions: 'M5.5 4.5H5A2 2 0 0 0 3 6.5v13A2 2 0 0 0 5 21.5h10a2 2 0 0 0 2-2V16m0-4.5v-5a2 2 0 0 0-2-2h-.5M6.5 4.5H8m1 0h2m1 0h1.5M5.5 5V3.5a.5.5 0 0 1 1 0V5a.5.5 0 0 1-1 0Zm2.5 0V3.5a.5.5 0 0 1 1 0V5a.5.5 0 0 1-1 0Zm3 0V3.5a.5.5 0 0 1 1 0V5a.5.5 0 0 1-1 0Zm2.5 0V3.5a.5.5 0 0 1 1 0V5a.5.5 0 0 1-1 0ZM5.8 8.5h8.4m-8.4 3h8.4m-8.4 3h6m-6 3h5m2.7.2.5-2.2 6-6a1 1 0 0 1 1.4 0l.4.4a1 1 0 0 1 0 1.4l-6 6-2.3.4Zm.5-2.2 1.8 1.8m3.3-6.8 1.8 1.8',
        locations: 'M20 10c0 5-8 11-8 11S4 15 4 10a8 8 0 1 1 16 0ZM12 7a3 3 0 1 0 0 6 3 3 0 0 0 0-6Z',
        leaderboard: 'M8 3h8v7a4 4 0 0 1-8 0V3ZM8 5H4v3a4 4 0 0 0 4 4m8-7h4v3a4 4 0 0 1-4 4m-4 2v5m-4 2h8',
        dashboard: 'M3 10 12 3l9 7v11h-7v-7h-4v7H3V10Z',
        create: 'M12 5H5v16h14v-7M15 3l6 6M10 14l2-5 6-6 3 3-6 6-5 2Z',
        all: 'm3 6 1 1 2-3M9 6h12M3 12l1 1 2-3M9 12h12M3 18l1 1 2-3M9 18h12',
        open: 'M12 8v5l3 2M22 12a10 10 0 1 1-20 0 10 10 0 0 1 20 0Z',
        closed: 'M3 3h18v5H3V3Zm2 5v13h14V8M9 12h6',
        assigned: 'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M16 3a4 4 0 0 1 0 8M22 21v-2a4 4 0 0 0-3-3.87M13 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0Z',
    };
    return <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true" focusable="false" style={{ color: active ? '#111111' : '#5262a1', flexShrink: 0 }}><path d={paths[kind] || paths.all} /></svg>;
}
