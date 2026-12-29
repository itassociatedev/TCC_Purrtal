import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { unlinkSync, writeFileSync } from 'node:fs';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { build } from 'esbuild';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';

const file = path.resolve(`tests/.my-asset-photo-${process.pid}.mjs`);
let MyAssetDetailsModal;
before(async () => {
    // The dialog itself only opens in a browser, so the test shows its contents.
    const contents = { name: 'open-modal', setup(b) {
        b.onResolve({ filter: /^@\/Components\/Modal$/ }, () => ({ path: 'modal', namespace: 'open-modal' }));
        b.onLoad({ filter: /.*/, namespace: 'open-modal' }, () => ({ contents: 'export default ({ show, children }) => show ? children : null;' }));
    } };
    const result = await build({ entryPoints: ['resources/js/Components/Assets/MyAssetDetailsModal.jsx'], bundle: true, write: false, platform: 'node', format: 'esm', jsx: 'automatic', packages: 'external', alias: { '@': path.resolve('resources/js') }, plugins: [contents] });
    writeFileSync(file, result.outputFiles[0].text);
    ({ default: MyAssetDetailsModal } = await import(pathToFileURL(file).href));
});
after(() => unlinkSync(file));

const show = asset => renderToStaticMarkup(React.createElement(MyAssetDetailsModal, { show: true, asset: { id: 7, name: 'Plastic Chair', asset_tag: 'ALB-00002', category: 'Chairs', ...asset }, onOpen() {}, onClose() {}, onAction() {} }));

test('the photo comes right after the name, before the details', () => {
    const html = show({ image_path: '/assets/7/photo?v=3' });
    assert.ok(html.indexOf('<img') > html.indexOf('ALB-00002'));
    assert.ok(html.indexOf('<img') < html.indexOf('Category'));
});

test('the photo is asked for in the medium size and has the asset name', () => {
    assert.match(show({ image_path: '/assets/7/photo?v=3' }), /<img[^>]*src="\/assets\/7\/photo\?v=3&amp;size=medium"[^>]*alt="Photo of Plastic Chair"/);
});

test('an asset without a photo has no photo box', () => {
    const html = show({ image_path: null });
    assert.doesNotMatch(html, /<img|Photo of|photo/i);
});

test('the photo is a button that opens it larger, and the full photo is not downloaded before that', () => {
    const html = show({ image_path: '/assets/7/photo?v=3' });
    assert.match(html, /<button[^>]*aria-label="View the photo of Plastic Chair larger"[^>]*><img/);
    assert.equal(html.match(/<img/g).length, 1);
});
