import test from 'node:test';
import assert from 'node:assert/strict';
import { monthDays, plusMonths, quickRanges, rangeLabel, tapDay, todayInManila } from '../resources/js/Utils/dateRange.mjs';

test('today follows the Philippines, not the phone', () => {
    assert.equal(todayInManila(new Date('2026-12-27T15:59:00Z')), '2026-12-27');
    assert.equal(todayInManila(new Date('2026-12-27T16:00:00Z')), '2026-12-28');
});

test('a month starts under the right weekday and has all its days', () => {
    const days = monthDays('2026-12');
    assert.deepEqual(days.slice(0, 3), [null, null, '2026-12-01']);
    assert.equal(days.at(-1), '2026-12-31');
    assert.equal(monthDays('2028-02').at(-1), '2028-02-29');
    assert.equal(plusMonths('2026-01', -1), '2025-12');
    assert.equal(plusMonths('2026-12', 1), '2027-01');
});

test('quick choices, also across a new year', () => {
    assert.deepEqual(quickRanges('2027-01-03'), [
        ['Today', '2027-01-03', '2027-01-03'],
        ['Last 7 days', '2026-12-28', '2027-01-03'],
        ['This month', '2027-01-01', '2027-01-03'],
        ['Last month', '2026-12-01', '2026-12-31'],
    ]);
});

test('two taps make a range in either order, and a third starts over', () => {
    const first = tapDay({ from: '', to: '' }, '2026-12-10');
    assert.deepEqual(first, { from: '2026-12-10', to: '' });
    assert.deepEqual(tapDay(first, '2026-12-20'), { from: '2026-12-10', to: '2026-12-20' });
    assert.deepEqual(tapDay(first, '2026-12-02'), { from: '2026-12-02', to: '2026-12-10' });
    assert.deepEqual(tapDay({ from: '2026-12-02', to: '2026-12-10' }, '2026-12-05'), { from: '2026-12-05', to: '' });
});

test('the button names the dates, with the year only when needed', () => {
    const label = (from, to) => rangeLabel(from, to, '2026-12-28');
    assert.equal(label('', ''), '');
    assert.equal(label('2026-12-01', '2026-12-28'), 'Dec 1 – Dec 28');
    assert.equal(label('2026-12-28', '2026-12-28'), 'Dec 28');
    assert.equal(label('2025-12-28', '2026-01-03'), 'Dec 28, 2025 – Jan 3, 2026');
    assert.equal(label('2025-03-01', '2025-03-31'), 'Mar 1 – Mar 31, 2025');
    assert.equal(label('2026-12-01', ''), 'From Dec 1');
    assert.equal(label('', '2026-12-28'), 'Until Dec 28');
});
