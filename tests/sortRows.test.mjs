import assert from 'node:assert/strict';
import test from 'node:test';
import { nextSort, sortRows } from '../resources/js/Utils/sortRows.mjs';

const tags = rows => rows.map(row => row.tag);

test('tags and numbers sort naturally with blanks last both ways', () => {
    const rows = [{ tag: 'GH-10' }, { tag: '' }, { tag: 'gh-2' }, { tag: null }];
    assert.deepEqual(tags(sortRows(rows, row => row.tag, 'asc')), ['gh-2', 'GH-10', '', null]);
    assert.deepEqual(tags(sortRows(rows, row => row.tag, 'desc')), ['GH-10', 'gh-2', '', null]);
    assert.deepEqual(sortRows([900, 1000, 0], value => value, 'desc'), [1000, 900, 0]);
});

test('a third click returns the list order', () => {
    const first = nextSort(null, 'name');
    assert.deepEqual(nextSort(first, 'name'), { col: 'name', direction: 'desc' });
    assert.equal(nextSort(nextSort(first, 'name'), 'name'), null);
});
