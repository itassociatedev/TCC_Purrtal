import TicketSidebarIcon from './TicketSidebarIcon';

// One ordered role-based definition prevents FAQ pages from losing links or falling back to placeholder icons.
export function ticketSidebarNavigation({role,active,canViewLeaderboard=false,href=(_,name)=>route(name)}) {
    const staff=role==='leader'||role==='member';
    const pages=[['dashboard','Dashboard'],['create','Create Ticket'],
        ...(role==='leader' ? [['leaderboard','Leaderboard'],['admin','Admin'],['all','All Tickets'],['assigned','Assigned To Me']]
            : role==='member' ? [['assigned','Assigned To Me'],['revisions','Pending Revisions'],['all','All Tickets']]
            : [...(canViewLeaderboard?[['leaderboard','Leaderboard']]:[]),['all','All My Tickets']]),
        ...(role==='member'?[['faq','Manage FAQs']]:[]),
    ];
    return pages.map(([key,label])=>{
        const name=key==='faq'?'tickets.faq.admin':key==='faq_approvals'?'tickets.faq.approvals':`tickets.${key}`;
        // Approval is a child page of Manage FAQs, not a separate sidebar destination.
        const selected=active===key||active===name||(key==='admin'&&role==='leader'&&['tickets.faq.admin','tickets.faq.approvals'].includes(active));
        return {label,href:href(key,name),active:selected,icon:()=> <TicketSidebarIcon kind={key} active={selected}/>};
    });
}
