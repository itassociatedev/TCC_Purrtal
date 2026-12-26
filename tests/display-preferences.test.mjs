import test from 'node:test';
import assert from 'node:assert/strict';
import { normalizeDisplayPreferences } from '../resources/js/Utils/displayPreferences.mjs';

test('both dark themes can be saved and an unknown theme follows the device', () => {
    assert.equal(normalizeDisplayPreferences({ theme: 'dark' }).theme, 'dark');
    assert.equal(normalizeDisplayPreferences({ theme: 'gray' }).theme, 'gray');
    assert.equal(normalizeDisplayPreferences({ theme: 'pink' }).theme, 'system');
});
