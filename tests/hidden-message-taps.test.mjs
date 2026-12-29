import assert from 'node:assert/strict';
import { test } from 'node:test';
import { unlinkSync, writeFileSync } from 'node:fs';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { build } from 'esbuild';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';

// The message box is always on the page. While hidden it must not take taps meant for what is under it, such as Close in a window on a phone.
test('a hidden message does not take taps', async () => {
    const file = path.resolve(`tests/.hidden-message-${process.pid}.mjs`);
    const page = { name: 'page', setup(b) {
        b.onResolve({ filter: /^@inertiajs\/react$/ }, () => ({ path: 'page', namespace: 'page' }));
        b.onLoad({ filter: /.*/, namespace: 'page' }, () => ({ contents: 'export const usePage = () => ({ props: {} });' }));
    } };
    const result = await build({ entryPoints: ['resources/js/Components/FlashMessage.jsx'], bundle: true, write: false, platform: 'node', format: 'esm', jsx: 'automatic', packages: 'external', plugins: [page] });
    writeFileSync(file, result.outputFiles[0].text);
    try {
        const { default: FlashMessage } = await import(pathToFileURL(file).href);
        assert.doesNotMatch(renderToStaticMarkup(React.createElement(FlashMessage)), /pointer-events-auto/);
    } finally { unlinkSync(file); }
});
