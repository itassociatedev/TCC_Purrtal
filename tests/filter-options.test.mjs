import assert from 'node:assert/strict';
import { test } from 'node:test';
import { choicesIn, matchesChoice, NONE } from '../resources/js/Utils/filterOptions.mjs';

const assets = [
    { id: 1, area: 'Room 10', assigned_to: ['Ana Cruz', 'Ben Lim'] },
    { id: 2, area: 'Room 2', assigned_to: ['ana cruz '] },
    { id: 3, area: ' room 2', assigned_to: [] },
    { id: 4, area: null, assigned_to: ['Ben Lim'] },
];
const area = asset => asset.area;
const people = asset => asset.assigned_to;
const ids = (values, choice) => assets.filter(asset => matchesChoice(asset, values, choice)).map(asset => asset.id);

test('one choice per area however it was typed, with counts and natural order', () => {
    assert.deepEqual(choicesIn(assets, area, 'No area'), [
        { key: 'room 2', label: 'Room 2', count: 2 }, { key: 'room 10', label: 'Room 10', count: 1 }, { key: NONE, label: 'No area', count: 1 },
    ]);
    assert.deepEqual(ids(area, 'room 2'), [2, 3]);
    assert.deepEqual(ids(area, NONE), [4]);
    assert.deepEqual(ids(area, ''), [1, 2, 3, 4]);
});

test('a shared asset is found under every person who has it', () => {
    assert.deepEqual(choicesIn(assets, people, 'Unassigned').map(one => [one.label, one.count]), [['Ana Cruz', 2], ['Ben Lim', 2], ['Unassigned', 1]]);
    assert.deepEqual(ids(people, 'ben lim'), [1, 4]);
});

test('the chosen one stays in the list after its last asset got a photo', () => {
    assert.deepEqual(choicesIn([], area, 'No area', { key: 'room 2', label: 'Room 2' }), [{ key: 'room 2', label: 'Room 2', count: 0 }]);
});
