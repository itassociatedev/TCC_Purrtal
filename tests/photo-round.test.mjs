import assert from 'node:assert/strict';
import { beforeEach, test } from 'node:test';

const kept = new Map();
globalThis.localStorage = { getItem: name => kept.get(name) ?? null, setItem: (name, value) => kept.set(name, value), removeItem: name => kept.delete(name) };
globalThis.window = new EventTarget();
const { createPhotoQueue } = await import('../resources/js/Utils/photoQueue.mjs');
const { addToRound, again, loadRound, mark, placeInRound, saveRound, SKIPPED } = await import('../resources/js/Utils/photoRound.mjs');

const chair = { id: 1, name: 'Plastic Chair', asset_tag: 'ALB-00002', branch: 'Alabang', area: null };
const table = { id: 2, name: 'Table', asset_tag: 'ALB-00001', branch: 'Alabang', area: null };
const picture = () => new File(['picture'], 'asset.jpg', { type: 'image/jpeg' });
const until = async check => { for (let i = 0; i < 200 && !check(); i++) await new Promise(resolve => setTimeout(resolve, 5)); assert.ok(check()); };

let phone, asked, answers, queues;
const store = { put: async photo => { phone.set(photo.key, photo); }, get: async key => phone.get(key), all: async () => [...phone.values()], remove: async key => { phone.delete(key); } };
const start = (user = 7, from = store) => {
    const queue = createPhotoQueue({ user, store: from, waits: [5], send: async (form, options) => {
        asked.push({ asset: form.get('asset_id'), key: options.headers['X-Save-Key'], size: form.get('photo').size });
        const answer = answers.shift();
        if (answer) throw answer;
    } });
    queues.push(queue);
    return queue;
};
beforeEach(() => { queues?.forEach(queue => queue.stop()); kept.clear(); phone = new Map(); asked = []; answers = []; queues = []; });

test('photos go out one by one and leave the phone when they arrived', async () => {
    const queue = start();
    await Promise.all([queue.add(chair, picture()), queue.add(table, picture())]);
    await until(() => queue.snapshot().sent.length === 2);
    assert.deepEqual(asked.map(one => one.size), [7, 7]);
    assert.equal(phone.size, 0);
    assert.equal(queue.snapshot().photos.length, 0);
});

test('a photo with a lost answer is sent again with the same key', async () => {
    answers = [new Error('Network Error')];
    const queue = start();
    const key = await queue.add(chair, picture());
    await until(() => queue.snapshot().sent.length === 1);
    assert.deepEqual(asked.map(one => one.key), [key, key]);
});

test('photos survive a refresh, and only for the same person', async () => {
    answers = [{ response: { status: 401 } }];
    const before = start();
    const key = await before.add(chair, picture());
    await until(() => before.snapshot().signedOut);
    before.stop();

    const other = start(8);
    await other.ready;
    assert.equal(other.snapshot().photos.length, 0);

    const after = start();
    await until(() => after.snapshot().sent.length === 1);
    assert.deepEqual(asked.map(one => one.key), [key, key]);
});

test('a refused photo says why and does not hold up the next one', async () => {
    answers = [{ response: { status: 422, data: { errors: { photo: ['This asset already has a photo waiting for IT review.'] } } } }];
    const queue = start();
    await queue.add(chair, picture());
    await queue.add(table, picture());
    await until(() => queue.snapshot().sent.length === 1);
    assert.deepEqual(queue.snapshot().photos.map(photo => [photo.asset.id, photo.state, photo.reason]), [[1, 'refused', 'This asset already has a photo waiting for IT review.']]);
});

test('a photo the server keeps failing on lets the others through, then stops', async () => {
    answers = [{ response: { status: 500 } }, null, ...Array(4).fill({ response: { status: 500 } })];
    const queue = start();
    await Promise.all([queue.add(chair, picture()), queue.add(table, picture())]);
    await until(() => queue.snapshot().photos[0]?.state === 'refused');
    assert.equal(queue.snapshot().sent.length, 1);
    assert.equal(asked.length, 6);
});

test('a phone that cannot store photos still sends them, and says so meanwhile', async () => {
    answers = [new Error('Network Error')];
    const fail = async () => { throw new Error('no room'); };
    const queue = start(7, { put: fail, get: fail, all: fail, remove: fail });
    const adding = queue.add(chair, picture());
    await until(() => !queue.snapshot().kept);
    await adding;
    await until(() => queue.snapshot().sent.length === 1);
    assert.ok(queue.snapshot().kept);
});

test('a round goes in the ticked order, and skipped assets can come back', () => {
    let round = addToRound(null, [chair, table]);
    assert.deepEqual([placeInRound(round).current.id, placeInRound(round).next.id, placeInRound(round).number, placeInRound(round).total], [1, 2, 1, 2]);
    round = mark(round, 1, 'key');
    round = mark(round, 2, SKIPPED);
    assert.equal(placeInRound(round).current, null);
    assert.deepEqual([placeInRound(round).taken.map(one => one.id), placeInRound(round).skipped.map(one => one.id)], [[1], [2]]);
    assert.equal(placeInRound(again(round, [2])).current.id, 2);
    assert.equal(placeInRound(addToRound(round, [chair, table])).left, 1); // the taken one stays taken
});

test('a round is still there after the phone reloads the page', () => {
    const round = mark(addToRound(null, [chair, table]), 1, 'key');
    saveRound(7, round);
    assert.deepEqual(loadRound(7), round);
    assert.equal(loadRound(8), null);
    saveRound(7, null);
    assert.equal(loadRound(7), null);
});
