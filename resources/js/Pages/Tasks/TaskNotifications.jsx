import { createNotificationSoundPlayer } from './notificationSounds.mjs';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import NotificationBell from '@/Components/Notifications/NotificationBell';
import { tasksForPreview } from './taskDirectory.mjs';
import { notificationStorageKey, clearNotificationHistory, notificationPresentation, pendingPreviewNotifications } from './taskNotifications.mjs';

// What the panel needs, from an alert kept in this browser.
const asNotice = (event, identity) => ({
    id: event.id, created_at: event.createdAt || '', read_at: event.readBy?.includes(identity) ? event.createdAt || 'read' : null,
    data: { module: 'tasks', action: event.action, message: event.title, details: event.description },
});

// This center uses the same local workspace as tasks. Preview read states are separate for each role/scope.
export default function TaskNotifications({ storageKey, scope, onOpen, taskLookup, serverEnabled = false, notifications: site }) {
    const key = notificationStorageKey(storageKey);
    // Access-policy metadata must not reset an existing person's read/dismissal history.
    const { roleName, itDepartment, ...recipientScope } = scope;
    const identity = JSON.stringify(recipientScope);
    // The server sends the task alerts to every page; only it knows who did what. Overdue is worked out here.
    const load = () => { try { const value = JSON.parse(localStorage.getItem(key) || '[]'); return Array.isArray(value) ? value.filter(item => !serverEnabled || item.action === 'Task overdue') : []; } catch { return []; } };
    const [notifications, setNotifications] = useState(load);
    // Track push delivery per preview identity, independently from the bell's unread state.
    const previewDelivery = useRef({ key, baseline: new Set(notifications.map(item => item.id)), shown: new Map() });
    const soundPlayer = useRef(null);
    useEffect(() => {
        const player = createNotificationSoundPlayer();
        soundPlayer.current = player;
        window.addEventListener('pointerdown', player.unlock);
        window.addEventListener('keydown', player.unlock);
        return () => {
            window.removeEventListener('pointerdown', player.unlock);
            window.removeEventListener('keydown', player.unlock);
            player.destroy();
            soundPlayer.current = null;
        };
    }, []);
    const relevant = events => tasksForPreview(events.filter(event=>!event.recipientNames||event.recipientNames.includes(scope.role==='Employee'?scope.employee:scope.actor)).map(event => { const task = taskLookup?.get(event.taskId); return task ? { ...event, template: task.template, requestedBy:event.handover?.requestedBy||task.requestedBy } : {...event,requestedBy:event.handover?.requestedBy}; }), scope).filter(item => !item.clearedBy?.includes(identity)).map(item => notificationPresentation(item, scope));
    useEffect(() => {
        const refresh = event => {
            if (event.type === 'storage' && event.key !== key || event.type !== 'storage' && event.detail?.key !== key) return;
            const next = load(); setNotifications(next);
            // Storage events carry no custom payload; compare IDs to identify only newly added records.
            let fresh = (event.detail?.events || []).filter(item => !serverEnabled || item.action === 'Task overdue');
            if (event.type === 'storage') {
                try {
                    const previousIds = new Set(JSON.parse(event.oldValue || '[]').map(item => item.id));
                    fresh = next.filter(item => !previousIds.has(item.id));
                } catch { fresh = []; }
            }
            const delivered = previewDelivery.current.shown.get(identity) || new Set();
            const incoming = pendingPreviewNotifications(relevant(fresh), new Set(), delivered, identity);
            incoming.forEach(item => delivered.add(item.id));
            previewDelivery.current.shown.set(identity, delivered);
            popUp(incoming);
            soundPlayer.current?.play(incoming);
        };
        window.addEventListener('task-notifications-updated', refresh); window.addEventListener('storage', refresh);
        return () => { window.removeEventListener('task-notifications-updated', refresh); window.removeEventListener('storage', refresh); };
    }, [key, identity, taskLookup, roleName, itDepartment]);
    useEffect(() => {
        const current = load();
        setNotifications(current);
        if (previewDelivery.current.key !== key) {
            previewDelivery.current = { key, baseline: new Set(current.map(item => item.id)), shown: new Map() };
        }
        const delivery = previewDelivery.current;
        const delivered = delivery.shown.get(identity) || new Set();
        const pending = pendingPreviewNotifications(relevant(current), delivery.baseline, delivered, identity);
        pending.forEach(item => delivered.add(item.id));
        delivery.shown.set(identity, delivered);
        popUp(pending);
        soundPlayer.current?.play(pending);
    }, [key, identity, roleName, itDepartment]);
    const items = useMemo(() => relevant(notifications), [notifications, identity, taskLookup, roleName, itDepartment]);
    // Write to the whole saved list: load() may leave some of it out.
    const save = change => {
        let next = [];
        try { next = change(JSON.parse(localStorage.getItem(key) || '[]')); localStorage.setItem(key, JSON.stringify(next)); window.dispatchEvent(new CustomEvent('task-notifications-updated', { detail: { key, events: [] } })); } catch {}
        setNotifications(load());
    };
    const markRead = ids => save(all => all.map(item => ids.includes(item.id) ? { ...item, readBy: [...new Set([...(item.readBy || []), identity])] } : item));
    const show = event => { markRead([event.id]); if (event.action !== 'Task deleted') onOpen(event.taskId); };
    const showLatest = useRef(show);
    showLatest.current = show;
    function popUp(events) {
        if (events.length) window.dispatchEvent(new CustomEvent('new-notices', { detail: events.map(event => ({ ...asNotice(event, identity), open: () => showLatest.current(event) })) }));
    }

    return <NotificationBell
        notifications={site}
        extra={items.map(item => asNotice(item, identity))}
        onExtraOpen={notice => show(items.find(item => item.id === notice.id))}
        onExtraRead={markRead}
        onExtraClear={ids => ids.length && save(all => clearNotificationHistory(all, ids, identity))}
    />;
}
