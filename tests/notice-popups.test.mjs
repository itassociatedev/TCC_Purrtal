import test from 'node:test';
import assert from 'node:assert/strict';
import { addPopups, newNotices } from '../resources/js/Components/noticePopups.mjs';

const notice = (id, created_at, read_at = null) => ({ id, created_at, read_at });

test('only unread notices that arrive after the page opened pop up, once', () => {
    const state = { user: null, ids: new Set(), newest: '' };
    const old = notice('old', '2026-12-20T01:00:00Z');
    assert.deepEqual(newNotices(1, [old], state), []);
    const fresh = notice('fresh', '2026-12-20T02:00:00Z');
    const older = notice('older', '2026-12-19T01:00:00Z');
    assert.deepEqual(newNotices(1, [fresh, old, older, notice('read', '2026-12-20T02:00:00Z', 'read')], state).map(n => n.id), ['fresh']);
    assert.deepEqual(newNotices(1, [fresh, old], state), []);
    assert.deepEqual(newNotices(2, [fresh], state), [], 'another account starts quiet');
});

test('more than three become one box that keeps counting', () => {
    const three = [1, 2, 3].map(id => ({ id }));
    assert.equal(addPopups([], three).length, 3);
    const group = addPopups(three, [{ id: 4 }]);
    assert.deepEqual(group.map(item => item.count), [4]);
    assert.deepEqual(addPopups(group, [{ id: 5 }, { id: 6 }]).map(item => item.count), [6]);
    assert.deepEqual(addPopups(group, []), group);
});
