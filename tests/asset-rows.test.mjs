import assert from 'node:assert/strict';
import test from 'node:test';
import { fewAtOnce, idsFrom, partOf, rowsFrom } from '../resources/js/Utils/assetRows.mjs';

test('ids come back from their steps, in any order', () => {
    assert.deepEqual(idsFrom([9000, -1, -1, 5, -9002]), [9000, 8999, 8998, 9003, 1]);
    assert.deepEqual(idsFrom([]), []);
});

test('a part becomes one row per asset again', () => {
    assert.deepEqual(rowsFrom({ ids: [4, -1], same: { branch: 'Makati', color: null }, fields: { name: ['Desk', 'Chair'], people: [[], ['Ana']] } }), [
        { id: 4, branch: 'Makati', color: null, name: 'Desk', people: [] },
        { id: 3, branch: 'Makati', color: null, name: 'Chair', people: ['Ana'] },
    ]);
    assert.deepEqual(rowsFrom({ ids: [], same: {}, fields: {} }), []);
});

test('an id belongs to the part the server puts it in', () => assert.deepEqual([1, 1999, 2000, 8970].map(partOf), [0, 0, 1, 4]));

test('works on a few at a time, does all, and passes on a failure', async () => {
    let now = 0; let most = 0; const done = [];
    await fewAtOnce([1, 2, 3, 4, 5, 6, 7], async item => { most = Math.max(most, ++now); await new Promise(resolve => setTimeout(resolve, 2)); now--; done.push(item); });
    assert.equal(most, 3);
    assert.deepEqual(done.sort(), [1, 2, 3, 4, 5, 6, 7]);
    await assert.rejects(fewAtOnce([1], async () => { throw new Error('no'); }));
});
