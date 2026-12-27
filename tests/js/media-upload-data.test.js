/*
 * 1.4.6 (BH-DEC-18): what admin/assets/js/media.js sends with media.upload.
 *
 * Runs the real media.js in Node against a fake document and a stubbed
 * Basehim.ajax.upload that records each call's data. The gateway declares
 * post_id an int, so it must leave the browser as a JSON number: the string
 * "1424" failed every upload from a saved post ("Some fields are not valid.").
 *
 * Prints a JSON list of { name, ok, error } for tests/Unit/MediaUploadDataJsTest.php.
 */
'use strict';
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const src = fs.readFileSync(path.join(__dirname, '../../admin/assets/js/media.js'), 'utf8');

function load() {
    const calls = [];
    const listeners = {};
    const document = {
        body: { dataset: { base: '', csrf: 't' } },
        addEventListener(type, fn) { (listeners[type] = listeners[type] || []).push(fn); },
        dispatchEvent(e) { (listeners[e.type] || []).forEach((fn) => fn(e)); return true; },
        createElement() { return { dataset: {}, setAttribute() {}, appendChild() {}, style: {} }; },
        querySelector() { return null; },
        querySelectorAll() { return []; },
    };
    class CustomEvent { constructor(type, init) { this.type = type; this.detail = init && init.detail; } }
    const window = {
        Basehim: {
            ajax: {
                upload(action, data, files) {
                    calls.push({ action, data, file: files && files.file });
                    return Promise.resolve({ item: { id: 7, url: '/x.png' } });
                },
                request() { return Promise.resolve({}); },
            },
        },
    };
    const ctx = { window, document, CustomEvent, Blob, File, Promise, setTimeout, console, JSON };
    window.window = window;
    vm.createContext(ctx);
    vm.runInContext(src, ctx, { filename: 'media.js' });
    return { media: window.BasehimMedia, window, calls };
}

const file = () => new File([new Uint8Array([137, 80, 78, 71])], 'photo.png', { type: 'image/png' });
const cases = [];
async function test(name, fn) {
    try { await fn(); cases.push({ name, ok: true }); }
    catch (e) { cases.push({ name, ok: false, error: String(e && e.message || e) }); }
}
function eq(a, b, what) {
    if (a !== b) throw new Error(`${what}: expected ${JSON.stringify(b)}, got ${JSON.stringify(a)}`);
}

(async () => {
    await test('1.4.6: an upload from a saved post sends post_id as a number (BH-DEC-18)', async () => {
        const { media, calls } = load();
        media.post = { id: () => 1424, label: 'Post' };
        await media.uploadFile(file(), {});
        eq(calls.length, 1, 'uploads sent');
        eq(calls[0].action, 'media.upload', 'action');
        eq(calls[0].data.post_id, 1424, 'post_id');
        eq(typeof calls[0].data.post_id, 'number', 'post_id type');
    });

    await test('1.4.6: the post id may come as a string from the page or the caller (BH-DEC-18)', async () => {
        const { media, calls } = load();
        media.post = { id: '88' };
        await media.uploadFile(file(), {});
        eq(calls[0].data.post_id, 88, 'post id from BasehimMedia.post');
        await media.uploadFile(file(), { post_id: '91' });
        eq(calls[1].data.post_id, 91, 'post id from the caller');
    });

    await test('1.4.6: a new post (no id yet) or a bad id sends no post_id (BH-DEC-18)', async () => {
        const { media, calls } = load();
        media.post = { id: () => 0 };
        await media.uploadFile(file(), {});
        eq('post_id' in calls[0].data, false, 'new post');
        await media.uploadFile(file(), { post_id: 'abc' });
        eq('post_id' in calls[1].data, false, 'not a number');
        await media.uploadFile(file(), { post_id: -3 });
        eq('post_id' in calls[2].data, false, 'negative');
    });

    await test('1.4.6: several uploads from one saved post all carry the number (gallery, BH-DEC-18)', async () => {
        const { media, calls } = load();
        media.post = { id: () => 1424 };
        await Promise.all([1, 2, 3, 4, 5, 6, 7, 8, 9].map(() => media.uploadFile(file(), {})));
        eq(calls.length, 9, 'uploads sent');
        eq(calls.every((c) => c.data.post_id === 1424), true, 'every upload has post_id 1424');
    });

    process.stdout.write(JSON.stringify(cases));
})();
