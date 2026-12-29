import test from 'node:test';
import assert from 'node:assert/strict';
import { canJoin, setItemLabel, setMembers, setOf, setPrices, setSize, setSizes } from '../resources/js/Utils/assetSets.mjs';

const tower = { id: 1, name: 'PC tower', unit_value: '25000.00', qty: 1, set_main_id: null };
const aopen = { id: 2, name: 'Monitor', model_no: 'AOPEN', asset_tag: 'MKT-2', unit_value: 0, set_main_id: 1 };
const nvision = { id: 3, name: 'Monitor', model_no: 'N-Vision', asset_tag: 'MKT-3', unit_value: 0, set_main_id: 1 };
const mouse = { id: 4, name: 'Mouse', asset_tag: 'MKT-4', unit_value: '500.00', qty: 1, set_main_id: 1 };
const all = [tower, aopen, nvision, mouse, { id: 5, name: 'Chair', set_main_id: null }];

test('a set is found from either side', () => {
    assert.deepEqual(setOf(tower, all).parts, [aopen, nvision, mouse]);
    assert.equal(setOf(mouse, all).main, tower);
    assert.deepEqual(setOf(all[4], all), { main: null, parts: [] });
});

test('names only, with a detail when two are the same', () => {
    assert.equal(setItemLabel(mouse, [aopen, mouse]), 'Mouse');
    assert.equal(setItemLabel(aopen, [aopen, nvision]), 'Monitor (AOPEN)');
    assert.equal(setItemLabel(aopen, [aopen, { ...nvision, model_no: 'AOPEN' }]), 'Monitor (MKT-2)');
});

test('one price for the set, and a replacement on top', () => {
    assert.deepEqual(setPrices(tower, [aopen, nvision, mouse]), { set: 25000, separate: 500, total: 25500 });
});

test('only free assets of the same branch can go under a main item', () => {
    const at = (id, extra = {}) => ({ id, branch: 'Makati', set_main_id: null, ...extra });
    const rows = [at(1), at(2, { set_main_id: 1 }), at(3), at(4, { branch: 'Alabang' }), at(5), at(6, { set_main_id: 5 })];
    assert.deepEqual(canJoin(rows[0], rows).map(row => row.id), [3]);
});

test('the size and the assets of a set are the same from the main item and from a part', () => {
    const sizes = setSizes(all);
    assert.deepEqual(all.map(asset => setSize(asset, sizes)), [4, 4, 4, 4, 0]);
    assert.deepEqual(setMembers(mouse, [mouse, nvision, tower, aopen, all[4]]), [tower, aopen, nvision, mouse]);
    // A main item this user cannot see is not counted, but its part is still in a set.
    assert.equal(setSize(mouse, setSizes([mouse])), 1);
});
