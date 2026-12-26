import test from 'node:test';
import assert from 'node:assert/strict';
import { csvTags } from '../resources/js/Utils/csvTags.mjs';

test('finds the tags, also after a name with a comma or an empty cell', () => {
    assert.deepEqual(csvTags('\uFEFFName,Branch,"Asset Tag"\r\n"Chair, blue",,MKT-1\r\nDesk,Makati,"MKT-2"\r\nLamp,Makati,\r\n'), ['MKT-1', 'MKT-2']);
    assert.deepEqual(csvTags('Name,Branch\nChair,Makati'), []);
    assert.deepEqual(csvTags(''), []);
});
