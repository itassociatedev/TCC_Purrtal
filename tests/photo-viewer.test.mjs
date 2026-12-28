import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { unlinkSync, writeFileSync } from 'node:fs';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { build } from 'esbuild';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';

const file = path.resolve(`tests/.photo-viewer-${process.pid}.mjs`);
let PhotoViewer;
let PhotoButton;
before(async () => {
    // The dialog itself only opens in a browser, so the test shows its contents.
    const contents = { name: 'open-modal', setup(b) {
        b.onResolve({ filter: /^@\/Components\/Modal$/ }, () => ({ path: 'modal', namespace: 'open-modal' }));
        b.onLoad({ filter: /.*/, namespace: 'open-modal' }, () => ({ contents: 'export default ({ show, children }) => show ? children : null;' }));
    } };
    const result = await build({ entryPoints: ['resources/js/Components/Assets/PhotoViewer.jsx'], bundle: true, write: false, platform: 'node', format: 'esm', jsx: 'automatic', packages: 'external', plugins: [contents] });
    writeFileSync(file, result.outputFiles[0].text);
    ({ default: PhotoViewer, PhotoButton } = await import(pathToFileURL(file).href));
});
after(() => unlinkSync(file));

const show = photo => renderToStaticMarkup(React.createElement(PhotoViewer, { photo, onClose() {} }));

test('nothing is downloaded while no photo is open', () => {
    assert.doesNotMatch(show(null), /<img/);
});

test('the smaller photo shows at once and the full one stays hidden until it is in', () => {
    const [small, full] = show({ src: '/a?size=small', fullSrc: '/a', name: 'Chair', tag: 'ALB-1' }).match(/<img[^>]*>/g);
    assert.match(small, /src="\/a\?size=small" alt="Photo of Chair"/);
    assert.doesNotMatch(small, /invisible/);
    assert.match(full, /src="\/a" alt=""/);
    assert.match(full, /invisible/);
});

test('a photo with one size is loaded once', () => {
    assert.equal(show({ src: 'blob:1', name: 'IMG_1.jpg' }).match(/<img/g).length, 1);
});

test('a photo button says what it opens and does not download the full photo yet', () => {
    const html = renderToStaticMarkup(React.createElement(PhotoButton, { src: '/a?size=small', fullSrc: '/a', name: 'Chair', tag: 'ALB-1', className: 'h-12' }));
    assert.match(html, /<button type="button" aria-label="View the photo of Chair larger"/);
    assert.deepEqual(html.match(/<img[^>]*>/g).map(img => img.match(/src="([^"]*)"/)[1]), ['/a?size=small']);
});
