// Where our sound goes, and what our texts say about it.
//
// Dependency-free; run from the repository root with:
//   node --test tools/where-our-sound-goes.test.mjs
//
// It reads tracked files of every folder, so it runs with the Repository checks on every push, whatever that push changed.

import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { existsSync, readFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { describe, test } from 'node:test';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const SELF = 'tools/where-our-sound-goes.test.mjs';

const tracked = execFileSync('git', ['ls-files', '-z'], { cwd: root, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 })
  .split('\0')
  .filter((path) => path !== '' && path !== SELF && existsSync(join(root, path)))
  .filter((path) => !/\.(png|ico|icns|jar|apk|webp|gif|jpe?g|woff2?|ttf|ogg|wav|mp3|m4a|pdf|zip)$/i.test(path));

/** Every line of [paths] in which [wrong] finds something, as `path:line`. */
function linesWith(paths, wrong) {
  return paths.flatMap((path) =>
    readFileSync(join(root, path), 'utf8')
      .split('\n')
      .flatMap((line, index) => (wrong(line) ? [`${path}:${index + 1}`] : [])),
  );
}

describe('the call server', () => {
  // Since 1 January 2027 it stands in India. Only the privacy page names the country, because people have a right to know it;
  // everywhere else it is "the call server", which stays true when it moves again.
  const LEFT = /malaysia|ملائیشیا|ماليزيا/i;

  test('no page, mail, guide or script says that it stands in the country it has left', () => {
    // The word lists of calls: countries that people talk about, not places of ours.
    const wordLists = /^(services\/madad-[a-z]+|web\/resources\/madad)\//;
    assert.deepEqual(linesWith(tracked.filter((path) => !wordLists.test(path)), (line) => LEFT.test(line)), []);
  });
});
