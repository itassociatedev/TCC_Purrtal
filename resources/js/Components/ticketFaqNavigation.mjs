import {ticketSidebarNavigation} from './ticketSidebarNavigation.jsx';
// FAQ management and approval pages retain the same links and SVG icons as the ticket dashboard.
export function ticketFaqNavigation(supervisor,active) {
    return ticketSidebarNavigation({role:supervisor?'leader':'member',active});
}
