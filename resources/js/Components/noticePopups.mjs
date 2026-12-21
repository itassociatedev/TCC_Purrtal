export const MAX_POPUPS = 3;

const known = { user: null, ids: new Set(), newest: '' };

/**
 * Notices that arrived since this page was opened. The first call for a user only remembers what is there,
 * so old notices never pop up. An older unread one can also slide into the list later, hence the time check.
 */
export function newNotices(user, notices, state = known) {
    const first = state.user !== user;
    if (first) Object.assign(state, { user, ids: new Set(), newest: '' });
    const fresh = first ? [] : notices.filter(item => !item.read_at && !state.ids.has(item.id) && item.created_at >= state.newest);
    notices.forEach(item => {
        state.ids.add(item.id);
        if (item.created_at > state.newest) state.newest = item.created_at;
    });
    return fresh;
}

/** Up to three boxes; more than that become one box with the number. */
export function addPopups(shown, fresh) {
    const count = [...shown, ...fresh].reduce((sum, item) => sum + (item.count || 1), 0);
    if (!fresh.length || count <= MAX_POPUPS) return [...shown, ...fresh];
    return [{ id: `group-${count}`, count }];
}
