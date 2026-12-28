import test from 'node:test';
import assert from 'node:assert/strict';
import { countHolders, holderNames } from '../resources/js/Utils/assetHolders.mjs';

const shared = { user_id: 1, user: { id: 1, name: 'Ana' }, accountable_users: [{ id: 1, name: 'Ana' }, { id: 2, name: 'Ben' }] };

test('everyone of a shared asset is accountable, not only its leader', () => {
    assert.deepEqual(holderNames(shared), ['Ana', 'Ben']);
    assert.deepEqual(holderNames({ user: { name: 'Ana' }, assigned_personnel: 'Ana' }), ['Ana']);
    assert.deepEqual(holderNames({ assigned_personnel: 'Old Name', accountable_users: [] }), ['Old Name']);
    assert.deepEqual([holderNames({}), holderNames(null)], [[], []]);
});

test('each person is counted once', () => {
    assert.equal(countHolders([shared, { user_id: 2, user: { name: 'Ben' } }, { assigned_personnel: 'Cy' }, { assigned_personnel: ' cy ' }, {}]), 3);
});
