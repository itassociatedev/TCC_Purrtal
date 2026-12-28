import assert from 'node:assert/strict';
import { beforeEach, test } from 'node:test';

globalThis.window = new EventTarget();
globalThis.document = { hidden: false };
const { follow, isNewer, receiveMarks, watchUse } = await import('../resources/js/Utils/live.mjs');
const { applyChanges } = await import('../resources/js/Utils/assetChanges.mjs');
watchUse();

const wait = ms => new Promise(resolve => setTimeout(resolve, ms));
let asked, stop;
const start = (have, answer = () => true, blocked) => { asked = []; stop = follow(['assets'], have, async (marks, moved) => { asked.push([marks.assets, moved]); return answer(); }, blocked); };
beforeEach(() => { stop?.stop(); document.hidden = false; receiveMarks('assets=a.1'); });

test('asks once when the mark moved, and not again for the same mark', async () => {
    start({ assets: 'a.1' });
    receiveMarks('assets=a.1');
    await wait(5);
    assert.equal(asked.length, 0);
    receiveMarks('assets=a.2');
    await wait(5);
    receiveMarks('assets=a.2');
    await wait(5);
    assert.deepEqual(asked, [['a.1', ['assets']]]);
});

test('a lost request is tried again at the next check, from the same mark', async () => {
    let online = false;
    start({ assets: 'a.1' }, () => { if (!online) throw new Error('offline'); return true; });
    receiveMarks('assets=a.2');
    await wait(5);
    online = true;
    receiveMarks('assets=a.3');
    await wait(5);
    receiveMarks('assets=a.3');
    await wait(5);
    assert.deepEqual(asked.map(([mark]) => mark), ['a.1', 'a.1']);
});

test('a page that already has newer data does not ask', async () => {
    start({ assets: 'a.1' });
    stop.has({ assets: 'a.5' });
    receiveMarks('assets=a.4');
    await wait(5);
    assert.equal(asked.length, 0);
    assert.ok(isNewer('b.1', 'a.9')); // the server forgot its marks
    assert.ok(!isNewer('a.9', 'a.10'));
});

test('waits in a hidden tab, and while the page is in use or blocked', async () => {
    let blocked = true;
    document.hidden = true;
    start({ assets: 'a.1' }, () => true, () => blocked);
    receiveMarks('assets=a.2');
    await wait(5);
    document.hidden = false;
    receiveMarks('assets=a.2');
    await wait(1100);
    assert.equal(asked.length, 0);
    window.dispatchEvent(new Event('input'));
    blocked = false;
    await wait(1100);
    assert.equal(asked.length, 0);
    await wait(3000);
    assert.equal(asked.length, 1);
});

test('puts changed, new and removed assets in place', () => {
    const row = (id, created_at, asset_tag) => ({ id, created_at, asset_tag });
    const rows = new Map([row(3, '2026-03', 'C'), row(2, '2026-02', 'A'), row(1, '2026-01', 'B')].map(one => [one.id, one]));
    const order = applyChanges('list', [3, 2, 1], rows, { rows: [{ ...row(2, '2026-02', 'A'), name: 'New name' }, row(4, '2026-04', 'D')], gone: [1], total: 3 });
    assert.deepEqual(order, [4, 3, 2]);
    assert.equal(rows.get(2).name, 'New name');
    assert.ok(!rows.has(1));
    assert.deepEqual(applyChanges('stickers', [2, 3], rows, { rows: [row(5, null, 'B')], gone: [], total: 3 }), [2, 5, 3]);
    assert.equal(applyChanges('list', [4, 3, 2], rows, { rows: [], gone: [], total: 9 }), null);
});
