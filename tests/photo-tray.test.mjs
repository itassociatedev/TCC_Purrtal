import assert from 'node:assert/strict';
import { beforeEach, test } from 'node:test';
import { createPhotoTray, matchesWords, submitMatched, suggestionsFor, tagFinder } from '../resources/js/Utils/photoTray.mjs';

const chair = { id: 1, name: 'Plastic Chair', asset_tag: 'ALB-00001', branch: 'Alabang' };
const table = { id: 2, name: 'Table', asset_tag: 'ALB-00002', branch: 'Alabang' };
const picture = (name, text = 'picture') => new File([text], name, { type: 'image/jpeg', lastModified: 5 });
const prepare = async file => {
    if (file.name.endsWith('.txt')) throw new Error('this is not a photo that can be opened.');
    return { file, thumb: new Blob(['small']) };
};

let rows, files, store;
beforeEach(() => {
    rows = new Map(); files = new Map();
    store = {
        put: async (row, file) => { rows.set(row.key, row); files.set(file.key, file); },
        match: async (key, asset) => { rows.set(key, { ...rows.get(key), asset }); },
        file: async key => files.get(key),
        all: async () => [...rows.values()],
        remove: async key => { rows.delete(key); files.delete(key); },
    };
});
const start = (user = 7, from = store) => createPhotoTray({ user, store: from, prepare });
const names = tray => tray.snapshot().rows.map(row => row.name);

test('many photos go in one at a time, in order, also when more are dropped meanwhile', async () => {
    let open = 0;
    const tray = createPhotoTray({ user: 7, store, prepare: async file => {
        assert.equal(++open, 1);
        await new Promise(resolve => setTimeout(resolve, 1));
        open--;
        return prepare(file);
    } });
    const first = tray.add([picture('a.jpg'), picture('b.jpg')]);
    await Promise.all([first, tray.add([picture('c.jpg')])]);
    assert.deepEqual(names(tray), ['a.jpg', 'b.jpg', 'c.jpg']);
    assert.equal(tray.snapshot().adding, null);
});

test('photos and matches survive a refresh, and only for the same person', async () => {
    const before = start();
    await before.add([picture('a.jpg'), picture('b.jpg')]);
    await before.match(before.snapshot().rows[0].key, chair);
    const after = start();
    await after.ready;
    assert.deepEqual(after.snapshot().rows.map(row => [row.name, row.asset?.id]), [['a.jpg', 1], ['b.jpg', undefined]]);
    assert.equal(await (await after.file(after.snapshot().rows[0].key)).text(), 'picture');
    const other = start(8);
    await other.ready;
    assert.equal(other.snapshot().rows.length, 0);
});

test('a file that is no photo is named, a repeated one is counted, the rest go in', async () => {
    const tray = start();
    await tray.add([picture('a.jpg'), picture('list.txt'), picture('a.jpg'), picture('b.jpg')]);
    assert.deepEqual(names(tray), ['a.jpg', 'b.jpg']);
    assert.deepEqual(tray.snapshot().refused, ['list.txt: this is not a photo that can be opened.']);
    assert.equal(tray.snapshot().repeated, 1);
});

test('an asset has one photo: matching another one lets the first go', async () => {
    const tray = start();
    await tray.add([picture('a.jpg'), picture('b.jpg')]);
    const [a, b] = tray.snapshot().rows;
    await tray.match(a.key, chair);
    await tray.match(b.key, chair);
    assert.deepEqual(tray.snapshot().rows.map(row => row.asset?.id), [undefined, 1]);
    assert.equal(rows.get(a.key).asset, null);
});

test('a device without room keeps the photos until the page closes, and says so', async () => {
    const tray = start(7, { ...store, put: async () => { throw new Error('no room'); } });
    await tray.add([picture('a.jpg')]);
    assert.equal(tray.snapshot().kept, false);
    const [row] = tray.snapshot().rows;
    assert.equal(await (await tray.file(row.key)).text(), 'picture');
    await tray.remove([row.key]);
    assert.equal(tray.snapshot().kept, true);
});

test('submitting moves a photo only after the queue has it, and stops when the device is full', async () => {
    const tray = start();
    await tray.add([picture('a.jpg'), picture('b.jpg'), picture('c.jpg')]);
    const [a, b] = tray.snapshot().rows;
    await tray.match(a.key, chair);
    await tray.match(b.key, table);
    let kept = true;
    const got = [];
    const queue = { snapshot: () => ({ kept }), add: async (asset, file) => { got.push([asset.id, file.name]); kept = false; } };
    const matched = tray.snapshot().rows.filter(row => row.asset);
    assert.match(await submitMatched(tray, queue, matched), /out of space/);
    assert.deepEqual(got, [[1, 'a.jpg']]);
    assert.deepEqual(names(tray), ['b.jpg', 'c.jpg']);

    const failing = { snapshot: () => ({ kept: true }), add: async () => { throw new Error('no'); } };
    await assert.rejects(submitMatched(tray, failing, tray.snapshot().rows.filter(row => row.asset)));
    assert.deepEqual(names(tray), ['b.jpg', 'c.jpg']);
});

test('the tag in a file name finds its asset, and nothing else does', () => {
    const find = tagFinder([chair, table, { id: 3, asset_tag: '4547' }, { id: 4, asset_tag: 'ALB-1' }, { id: 5, asset_tag: 'ALB-12' }, { id: 6, asset_tag: null }]);
    const id = name => find(name)?.id ?? null;
    assert.equal(id('ALB-00001.jpg'), 1);
    assert.equal(id('alb_00001 (2).JPG'), 1);
    assert.equal(id('front ALB 00002.png'), 2);
    assert.equal(id('alb00002.jpeg'), 2);
    assert.equal(id('ALB-1 2.jpg'), 4);
    assert.equal(id('ALB-000011.jpg'), null);
    assert.equal(id('IMG_4547.jpg'), null);
    assert.equal(id('ALB-00001 and ALB-00002.jpg'), null);
});

test('a suggestion is given once per asset and never for one that has a photo', () => {
    const list = ['ALB-00001.jpg', 'ALB-00001 (2).jpg', 'ALB-00002.jpg', 'IMG_1.jpg'].map((name, key) => ({ key, name, asset: null }));
    const found = suggestionsFor(list, tagFinder([chair, table]), id => id === 1);
    assert.deepEqual([...found].map(([key, one]) => [key, one.asset.id, Boolean(one.problem)]), [[0, 1, false], [1, 1, true], [2, 2, true]]);
});

test('words match in any order', () => {
    assert.ok(matchesWords('Plastic Chair ALB-00001', '00001 chair'));
    assert.ok(!matchesWords('Plastic Chair ALB-00001', 'table'));
});
