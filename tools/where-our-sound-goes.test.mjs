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

describe('AssemblyAI', () => {
  // The privacy page says that AssemblyAI hears our sound on servers in Europe. Which address is asked is chosen in one place,
  // by the setting "Data region" in Admin; each way from there is driven in web/tests/Feature/Stt/AssemblyAiEuropeTest.php.
  // So an address stands only in the two tables that are chosen from. An app has none: it opens the one the server gives it.
  const TABLES = {
    'web/app/Stt/Drivers/AssemblyAiDriver.php': ['api.assemblyai.com', 'api.eu.assemblyai.com', 'streaming.assemblyai.com', 'streaming.eu.assemblyai.com'],
    'services/madad-engines/src/engines/assemblyai_sync.rs': ['sync.assemblyai.com', 'sync.eu.assemblyai.com', 'sync.us.assemblyai.com'],
  };
  const isTest = (path) =>
    /(^|\/)(tests?|e2e|fixtures|testFixtures|androidTest)\/|\.test\.(mjs|tsx?)$|\.spec\.ts$|(^|\/)test_[^/]+\.py$|Test\.(php|kt)$/i.test(path);
  const isText = (path) => path.startsWith('docs/') || path.endsWith('.md');

  /** What runs of a file: without the tests that a Rust file holds at its end. */
  const code = (path) => {
    const text = readFileSync(join(root, path), 'utf8');
    return path.endsWith('.rs') ? text.split(/^#\[cfg\(test\)\]\n(?:#\[.*\n)*mod \w+ \{/m)[0] : text;
  };
  /** The addresses in a file, but for the company's pages for people (www) and its bare name (to recognise an answer of it). */
  const hosts = (text) =>
    [...new Set([...text.matchAll(/([a-z0-9{}$_.*-]*)\.assemblyai\.com/gi)].map((found) => found[0].toLowerCase()))]
      .filter((host) => !['www.assemblyai.com', '.assemblyai.com'].includes(host))
      .sort();
  const runs = tracked.filter((path) => !isTest(path) && !isText(path));

  test('an address stands only where the setting chooses it, or is the European one of a tool', () => {
    const found = Object.fromEntries(runs.map((path) => [path, hosts(code(path))]).filter(([, list]) => list.length > 0));
    for (const [path, list] of Object.entries(TABLES)) {
      assert.deepEqual(found[path], list, path);
      delete found[path];
    }
    // Tools for tests with made-up recordings: they do not ask the setting, so they always ask Europe.
    for (const [path, list] of Object.entries(found)) {
      if (path.startsWith('tools/') && list.every((host) => /^(api|streaming|sync)\.eu\.assemblyai\.com$/.test(host))) delete found[path];
    }
    assert.deepEqual(found, {}, 'a new address of AssemblyAI: take the one that AssemblyAiDriver chooses by the setting');
  });

  test('no app has an address of its own, whole or in parts', () => {
    const inApps = runs.filter((path) => /^(desktop|mobile|services\/madad-(ear|phone|record|core|sound))\//.test(path));
    assert.ok(inApps.length > 500, `only ${inApps.length} files of the apps were read`);
    assert.deepEqual(inApps.filter((path) => /assemblyai['"]?\s*[+,.]\s*['"]?\.?com\b/i.test(code(path))), []);
  });
});
