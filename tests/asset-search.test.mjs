import assert from 'node:assert/strict';
import test from 'node:test';
import { emptyAnswer, isHere, keep, partToAsk, questionOf, rowsHere, withPart } from '../resources/js/Utils/assetSearch.mjs';

const rows = (from, to) => Array.from({ length: to - from }, (_, index) => ({ id: from + index }));

test('the same filters are the same question, whatever is empty or in another order', () => {
    const plain = questionOf({});
    assert.equal(questionOf({ filters: { search: '  ', filterBranch: '', dateRangeType: 'All Time' } }), plain);
    assert.equal(questionOf({ filters: { search: 'pc ', filterBranch: 'Makati' } }), questionOf({ filters: { filterBranch: 'Makati', search: 'pc' } }));
    assert.notEqual(questionOf({ sort: { col: 'name', direction: 'asc' } }), plain);
    assert.notEqual(questionOf({ only: [] }), plain); // nothing ticked shows nothing, not everything
});

test('asks for the page on screen and the next one, and only for what is missing', () => {
    assert.deepEqual(partToAsk(undefined, 0, 20), { offset: 0, limit: 20 });
    const answer = withPart(null, { total: 35, rows: rows(0, 20) });
    assert.ok(isHere(answer, 10, 10));
    assert.ok(!isHere(answer, 20, 10));
    assert.deepEqual(partToAsk(answer, 10, 20), { offset: 20, limit: 10 });
    const more = withPart(answer, { offset: 20, total: 35, rows: rows(20, 35) });
    assert.equal(partToAsk(more, 20, 20), null);
    assert.deepEqual(rowsHere(more, 30, 10).map(row => row.id), [30, 31, 32, 33, 34]);
    assert.ok(isHere(more, 30, 10)); // the last page is shorter
    assert.ok(isHere(withPart(null, { total: 0 }), 0, 10));
    assert.deepEqual(partToAsk(undefined, 0, 900, 200), { offset: 0, limit: 200 });
});

test('a change drops what was kept: the old rows stay on screen, but are asked for again', () => {
    const old = { ...withPart(null, { total: 35, rows: rows(0, 20), totals: { units: 1 } }), old: true };
    assert.ok(isHere(old, 0, 10));
    assert.deepEqual(partToAsk(old, 10, 20), { offset: 10, limit: 20 });
    const fresh = withPart(old, { offset: 10, total: 35, rows: rows(10, 30) });
    assert.ok(!isHere(fresh, 0, 10));
    assert.equal(fresh.totals, null);
    // Someone added an asset between two pages.
    assert.ok(!isHere(withPart(fresh, { offset: 30, total: 36, rows: rows(30, 36) }), 10, 10));
});

test('totals come and go without the rows, and only the last questions are kept', () => {
    const answer = withPart(withPart(null, { total: 2, rows: rows(0, 2) }), { totals: { units: 9 } });
    assert.equal(answer.totals.units, 9);
    assert.equal(answer.rows.length, 2);
    const answers = new Map();
    for (let number = 0; number < 40; number++) keep(answers, `q${number}`, emptyAnswer());
    assert.equal(answers.size, 30);
    assert.ok(answers.has('q39') && !answers.has('q0'));
});
