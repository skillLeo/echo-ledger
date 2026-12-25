// Golden calls: what a saved call has to show, second by second, and every wrong change with the check that sees it.
//   node --test tools/madad-golden.test.mjs

import assert from 'node:assert/strict';
import { execFile } from 'node:child_process';
import { describe, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { promisify } from 'node:util';
import { after, BREAKS, LANGS, right, tried } from './madad-golden/breaks.mjs';

const run = promisify(execFile);
const row = (words) => BREAKS.find(({ what }) => what === words) ?? assert.fail(`no row "${words}"`);

describe('the calls as they are', () => {
  for (const [name, seen] of right()) test(`${name}: nobody sees anything`, () => assert.deepEqual([seen.contract, seen.found], [[], []]));
});

describe('a wrong change is seen by the check that has to see it', () => {
  test('no two rows have the same text', () => assert.equal(new Set(BREAKS.map(({ what }) => what)).size, BREAKS.length));

  for (const one of BREAKS) {
    test(`${one.what} <- ${one.by}${one.open ? ' (nobody yet)' : ''}`, () => {
      for (const { lang, after: { contract, golden } } of tried(one)) {
        const seen = [...contract, ...golden];
        if (one.open) assert.ok(!seen.includes(one.by), `${lang}: this is seen now, so take the mark "open" away`);
        else assert.ok(seen.includes(one.by), `${lang}: seen by ${seen.join(', ') || 'nobody'}`);
      }
    });
  }
});

describe('the comparer', () => {
  const three = ['A card comes that nobody needs', 'A card does not come', 'A card comes a second late'].map((what) => row(what).change);

  for (const lang of LANGS) {
    test(`${lang}: one card out, one too many, one a second late: exactly these three`, () => {
      const { found } = after('story', lang, three);
      assert.deepEqual(found.map(({ what }) => what).sort(), ['card second', 'extra card', 'missing card']);
    });
  }

  test('a difference is one sentence with its second, and the command ends with 1', async () => {
    const at = (path) => fileURLToPath(new URL(path, import.meta.url));
    const [compare, golden, call] = ['madad-golden/compare.mjs', 'madad-golden/golden/story.json', 'madad-pretend-call/calls/story-en.jsonl'].map(at);
    const same = await run(process.execPath, [compare, golden, call]);
    assert.equal(same.stdout, 'no difference\n');
    const other = await run(process.execPath, [compare, golden, call, '--lang', 'ur']).catch((error) => error);
    assert.equal(other.code, 1);
    assert.match(other.stdout, /^\d+:\d\d\.\d [^\n]+\n/);
    const wrong = await run(process.execPath, [compare, golden]).catch((error) => error);
    assert.equal(wrong.code, 2);
  });
});
