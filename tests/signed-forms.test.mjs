import test from 'node:test';
import assert from 'node:assert/strict';
import { countStates, scanProblem } from '../resources/js/Utils/signedForms.mjs';

test('counts assets by signing state, for My Assets and for the IT page', () => {
    assert.deepEqual(countStates([{ signing: 'signed' }, { state: 'signed' }, { signing: 'waiting' }]), { to_accept: 0, not_signed: 0, waiting: 1, signed: 2, leader_signs: 0 });
});

test('says why a scan cannot be sent', () => {
    const file = (name, size = 1000) => ({ name, size });
    assert.equal(scanProblem([file('form.PDF'), file('page 2.jpg')]), null);
    assert.match(scanProblem([file('form.docx')]), /form\.docx cannot be used/);
    assert.match(scanProblem([file('big.pdf', 11 * 1024 * 1024)]), /larger than 10 MB/);
    assert.match(scanProblem(Array.from({ length: 11 }, (_, index) => file(`${index}.jpg`))), /at most 10/);
});
