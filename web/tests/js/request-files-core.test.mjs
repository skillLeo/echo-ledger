// A request link's files page (share/request.blade.php, while request_messages is off): what it says about a file the
// server refused or could not finish, resources/js/request-files-core.cjs, under Node.
//   node --test tests/js/request-files-core.test.mjs
import { createRequire } from 'node:module';
import { test } from 'node:test';
import assert from 'node:assert/strict';

const require = createRequire(import.meta.url);
const core = require('../../resources/js/request-files-core.cjs');
const sizes = require('../../resources/js/size-core.cjs');

const words = {
    offline: 'offline', storageFull: 'full', gone: 'gone', tooMany: 'up to 3 files', notTaken: 'not taken', onlySound: 'sound only',
    tooLarge: 'larger than :size', documentTooLarge: 'documents up to :size', alreadySent: 'already sent', serverTrouble: 'server',
    rateLimited: 'later', damaged: 'damaged', failed: 'failed',
};
const config = { maxBytes: 10 * 1024 * 1024, maxDocumentBytes: 20 * 1024 * 1024, documents: ['pdf', 'docx'] };
const said = (status, json = {}, options = {}) => core.refusal({ status, json }, words, { audio: true, config, size: sizes.size, ...options });

test('a refused file says the page\'s own words, never the server\'s', () => {
    // The server's English texts, and the framework's for an address it does not know.
    assert.equal(said(404, { message: 'The route r/abc/files could not be found.' }), 'gone');
    assert.equal(said(410, { message: 'Gone.' }), 'gone');
    assert.equal(said(409, { message: 'Recording upload is already complete.', code: 'upload_refused' }), 'already sent');
    assert.equal(said(413, { message: 'Chunk is larger than expected.', code: 'upload_refused' }), 'failed');
    assert.equal(said(429, { message: 'Too Many Attempts.' }), 'later');
    assert.equal(said(422, { message: 'The given data was invalid.', code: 'validation_failed' }), 'failed');
    assert.equal(said(419, { message: 'CSRF token mismatch.' }), 'failed');
    assert.equal(said(500, { message: 'Server Error' }), 'server');
    assert.equal(said(503, {}), 'server');
    assert.equal(said(0, { code: 'offline' }), 'offline');
    assert.equal(said(0), 'offline');
    assert.equal(core.refusal(undefined, words), 'offline');
});

test('a known refusal keeps its own words, filled from the page\'s settings', () => {
    assert.equal(said(507, { code: 'storage_full', message: 'This link cannot take more files right now.' }), 'full');
    assert.equal(said(404, { code: 'not_found', message: 'This upload is no longer here.' }), 'gone');
    assert.equal(said(422, { code: 'too_many_files', message: 'This link takes at most 3 files.' }), 'up to 3 files');
    assert.equal(said(422, { code: 'unsupported_type', message: 'This link takes sound and video files only.' }), 'not taken');
    assert.equal(said(422, { code: 'unsupported_type' }, { config: { ...config, documents: [] } }), 'sound only');
    assert.equal(said(413, { code: 'too_large', message: 'Files can be at most 10 MB here.' }), 'larger than 10 MB');
    assert.equal(said(413, { code: 'too_large', message: 'Documents and images can be at most 20 MB.' }, { audio: false }), 'documents up to 20 MB');
    assert.equal(said(409, { code: 'upload_complete', message: 'This file is already sent.' }), 'already sent');
    assert.equal(said(409, { code: 'upload_finished', message: 'The file could not be read.' }), 'failed');
    assert.equal(said(422, { code: 'upload_incomplete', missing_chunks: [2] }), 'server');
    assert.equal(said(422, { code: 'verification_failed', message: 'The uploaded file did not match its checksum. Send it again.' }), 'damaged');
});

test('isolates a filled-in size in a right-to-left page, as the server\'s words are', () => {
    assert.equal(said(413, { code: 'too_large' }, { rtl: true }), 'larger than \u206810 MB\u2069');
    assert.equal(core.fill('Sending… :percent', { percent: '40%' }), 'Sending… 40%');
    assert.equal(core.fill(':percent بھیجا', { percent: '40%' }, true), '\u206840%\u2069 بھیجا');
});
