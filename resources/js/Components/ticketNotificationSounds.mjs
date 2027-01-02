// Match the event prefix, not the subject or employee-entered message text.
export function ticketSoundAction(message = '') {
    const text = message.replace(/^Ticket #[^:]+:\s*/i, '');
    if (/^New (?:imported )?ticket #/i.test(message)) return 'New task';
    if (/^Ticket #\S+ has been assigned to you\./i.test(message)) return 'Ping';
    if (/^Ticket #\S+ was returned for revision:/i.test(message)) return 'Revision requested';
    if (/^Ticket #\S+ was rejected:/i.test(message)) return 'Task denied';
    if (/^Ticket #\S+ was revised and resubmitted\./i.test(message)) return 'Submitted for review';
    if (/^(?:Response|Resolution) SLA (?:target breached|is overdue)/i.test(text)) return 'Task overdue';
    if (/^(?:Only 20%|A requester progress update is due|Progress update:|Delay \/ revised estimate:|Requester reply)/i.test(text)) return 'Follow-up';
    if (/^(?:Resolved\.|Closed:|Acknowledged:|Service restoration update:|Requester confirm)/i.test(text)) return 'Task approved';
    return 'Ping';
}
// Existing notifications are a silent baseline. Only new unread IDs may sound.
export function freshTicketSoundEvents(notifications, seen) {
    const fresh = notifications.filter(item => !seen.has(item.id) && !item.read_at);
    notifications.forEach(item => seen.add(item.id));
    return fresh.map(item => ({action: item.data?.action || ticketSoundAction(item.data?.message || '')}));
}
