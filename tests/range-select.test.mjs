import test from 'node:test';
import assert from 'node:assert/strict';
import { rangeStart, withRange } from '../resources/js/Utils/rangeSelect.mjs';

const rows = [9, 4, 7, 2, 5, 1].map(id => ({ id }));
const places = new Map(rows.map((row, index) => [row.id, index]));

test('a range follows the order on screen, in both directions, and keeps what was ticked', () => {
    assert.deepEqual(withRange([4], rows, places, 4, 5), [4, 7, 2, 5]);
    assert.deepEqual(withRange([1, 5], rows, places, 5, 4), [1, 5, 7, 2, 4]);
    assert.deepEqual(withRange([30, 4, 2], rows, places, 4, 2), [30, 4, 7, 2]);
});

test('a range starts at the asset ticked last that is still shown', () => {
    assert.equal(rangeStart([4, 7, 30], places), 7);
    assert.equal(rangeStart([30], places), null);
    assert.equal(rangeStart([], places), null);
});
