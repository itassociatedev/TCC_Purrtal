import test from 'node:test';
import assert from 'node:assert/strict';
import { addOlder, applyReads, byDay, countsOf, groupOf, lastLoaded, mergeNewest, wordsOf } from '../resources/js/Components/Notifications/notices.mjs';

const item = (id, created_at, module, read_at = null) => ({ id, created_at, read_at, type: module === 'ticketing' ? 'App\\Notifications\\TicketNotification' : 'Other', data: { module, message: id } });
const ids = list => list.map(one => one.id);

test('each module has its tab and the rest goes to Others', () => {
    assert.deepEqual(['ticketing', 'assets', 'tasks', 'Task Module', 'PR', undefined].map(module => groupOf(item('a', '1', module))), ['tickets', 'assets', 'tasks', 'tasks', 'others', 'others']);
});
test('ticket sentences become a headline, a detail and a number', () => {
    const words = message => wordsOf({ type: 'App\\Notifications\\TicketNotification', data: { message } });
    assert.deepEqual(words('New ticket #MKT-1: No internet: room 2'), { title: 'No internet: room 2', details: 'New ticket', reference: 'MKT-1' });
    assert.deepEqual(words('Ticket #MKT-1: Resolved. Please verify service.'), { title: 'Resolved', details: 'Please verify service.', reference: 'MKT-1' });
    assert.deepEqual(words('Ticket #MKT-1 has been assigned to you.'), { title: 'Ticket assigned to you', details: '', reference: 'MKT-1' });
    assert.deepEqual(words('Ticket #MKT-1 was rejected: Duplicate'), { title: 'Ticket rejected', details: 'Duplicate', reference: 'MKT-1' });
});
test('a ticket update leads with the problem when it is known', () => {
    assert.deepEqual(wordsOf({ type: 'App\\Notifications\\TicketNotification', data: { subject: 'No internet', message: 'Ticket #MKT-1: Resolved. Please verify.' } }), { title: 'No internet', details: 'Resolved. Please verify.', reference: 'MKT-1' });
});
test('an emoji in front is dropped, numbers and words stay', () => {
    assert.equal(wordsOf({ data: { message: '🍽 New Duty Meal Roster' } }).title, 'New Duty Meal Roster');
    assert.equal(wordsOf({ data: { message: '3 assets need your answer' } }).title, '3 assets need your answer');
});
test('a refresh keeps loaded older ones and drops one that was replaced', () => {
    const old = [item('c', '3', 'assets'), item('b', '2', 'assets'), item('a', '1', 'assets')];
    assert.deepEqual(ids(mergeNewest(old, [item('d', '4', 'assets'), item('b', '2', 'assets')], false)), ['d', 'b', 'a']);
    assert.deepEqual(ids(mergeNewest(old, [], true)), []);
    assert.deepEqual(ids(addOlder(old, [old[2], item('z', '0', 'assets')])), ['c', 'b', 'a', 'z']);
});
test('older ones in All continue where the first kind runs out', () => {
    const list = addOlder([], [item('t', '5', 'ticketing'), item('a', '3', 'assets')]);
    const groups = (tickets, assets) => ({ tickets: { total: tickets }, assets: { total: assets } });
    assert.equal(lastLoaded(list, 'all', groups(9, 9)).id, 't');
    assert.equal(lastLoaded(list, 'all', groups(1, 9)).id, 'a');
    assert.equal(lastLoaded(list, 'assets', groups(9, 9)).id, 'a');
});
test('one that was just opened counts as read before the server knows', () => {
    const list = [item('a', '1', 'assets'), item('b', '2', 'assets')];
    const result = applyReads(list, countsOf(list), new Set(['a']));
    assert.equal(result.groups.assets.unread, 1);
    assert.ok(result.items[0].read_at);
});
test('days without notifications are left out', () => {
    const now = new Date(2027, 0, 2, 10);
    assert.deepEqual(byDay([item('a', new Date(2027, 0, 2, 9).toISOString()), item('b', new Date(2026, 11, 1).toISOString())], now).map(([day]) => day), ['Today', 'Earlier']);
});
