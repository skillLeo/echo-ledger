// The console's sizes in the page (an upload's progress, a request link's files), against the cases the server, the
// desktop and the phone check too (tests/Fixtures/sizes.json): resources/js/size-core.cjs, under Node.
//   node --test tests/js/size-core.test.mjs
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import assert from 'node:assert/strict';

const require = createRequire(import.meta.url);
const core = require('../../resources/js/size-core.cjs');
const { cases } = JSON.parse(readFileSync(new URL('../Fixtures/sizes.json', import.meta.url), 'utf8'));

test('every size by the one rule the apps share', () => {
    assert.ok(cases.length > 0);
    for (const { bytes, text } of cases) assert.equal(core.size(bytes), text, `${bytes} bytes`);
});
