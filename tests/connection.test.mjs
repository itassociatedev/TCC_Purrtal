import assert from 'node:assert/strict';
import { beforeEach, test } from 'node:test';
import axios from 'axios';

globalThis.window = Object.assign(new EventTarget(), { location: { href: 'http://localhost/admin/assets' } });
Object.defineProperty(globalThis, 'navigator', { value: { onLine: true }, configurable: true });
const { watchConnection, connectionState } = await import('../resources/js/Utils/connection.mjs');

let sent, answers, site;
const lost = config => Promise.reject(new axios.AxiosError('Network Error', 'ERR_NETWORK', config));
const saved = config => Promise.resolve({ data: 'ok', status: 200, headers: {}, config });
beforeEach(() => {
    sent = []; answers = [];
    site = axios.create({ adapter: config => { sent.push(config.headers.get('X-Save-Key')); return (answers.shift() ?? saved)(config); } });
    site.CanceledError = axios.CanceledError;
    watchConnection(site);
});
const online = async () => { await new Promise(resolve => setTimeout(resolve, 20)); window.dispatchEvent(new Event('online')); };

test('a save that got lost is sent again with the same key', async () => {
    answers = [lost];
    const save = site.post('/admin/assets', { name: 'Laptop' });
    await online();
    assert.equal((await save).data, 'ok');
    assert.equal(sent.length, 2);
    assert.ok(sent[0]);
    assert.equal(sent[0], sent[1]);
    assert.equal(connectionState(), 'ok');
});

test('says that it is trying again', async () => {
    answers = [lost];
    const save = site.post('/admin/assets', {});
    await new Promise(resolve => setTimeout(resolve, 20));
    assert.equal(connectionState(), 'retrying');
    await online();
    await save;
});

test('pressing Save again after giving up keeps the key; a new save gets a new one', async () => {
    answers = Array(6).fill(lost);
    const save = site.post('/tickets', { subject: 'Broken' }).catch(error => error.code);
    for (let i = 0; i < 5; i++) await online();
    assert.equal(await save, 'ERR_NETWORK');
    await site.post('/tickets', { subject: 'Broken' });
    assert.equal(new Set(sent).size, 1);
    await site.post('/tickets', { subject: 'Broken' });
    assert.equal(new Set(sent).size, 2);
});

test('another module\'s save is never repeated', async () => {
    answers = [lost];
    await assert.rejects(site.post('/hr/requests', {}));
    assert.deepEqual(sent, [undefined]);
});

test('a cancelled request stops waiting', async () => {
    answers = [lost];
    const stop = new AbortController();
    const save = site.get('/admin/assets', { signal: stop.signal });
    await new Promise(resolve => setTimeout(resolve, 20));
    stop.abort();
    await assert.rejects(save, error => axios.isCancel(error));
    assert.equal(sent.length, 1);
});

test('a save after the login was renewed goes through, and one without a login is told', async () => {
    const expired = config => Promise.reject(new axios.AxiosError('419', 'ERR_BAD_REQUEST', config, null, { status: 419, data: { message: 'CSRF token mismatch.' }, headers: {}, config }));
    const signedIn = yes => config => Promise.resolve({ data: { signed_in: yes }, status: 200, headers: {}, config });
    let told = 0;
    const page = axios.create({ adapter: config => (answers.shift() ?? saved)(config) });
    watchConnection(page, () => told++);
    answers = [expired, signedIn(true)];
    assert.equal((await page.post('/admin/assets', {})).data, 'ok');
    answers = [expired, signedIn(true), expired];
    await assert.rejects(page.post('/admin/assets', {}));
    assert.equal(told, 0);
    answers = [expired, signedIn(false)];
    const error = await page.post('/admin/assets', {}).catch(caught => caught);
    assert.match(error.response.data.message, /Sign in again/);
    assert.equal(told, 1);
});
