// tools/release-version.mjs: a release's version in every place at once, never one installed apps can't update to.
//   node --test tools/release-version.test.mjs

import assert from 'node:assert/strict';
import { cpSync, mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { describe, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { INSTALLED_PHONE_CODE, compareVersions, readVersions, refusals, setVersions } from './release-version.mjs';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const FILES = [
  'desktop/package.json', 'desktop/package-lock.json', 'desktop/src-tauri/Cargo.toml', 'desktop/src-tauri/Cargo.lock',
  'desktop/src-tauri/tauri.conf.json', 'desktop/src-tauri/tests/app_config.rs', 'mobile/app/build.gradle.kts',
];

describe('release version', () => {
  test('every place in the repository holds the same version', () => {
    const { versions } = readVersions(root);
    assert.equal(new Set(versions.map((v) => v.version)).size, 1, versions.map((v) => `${v.version} ${v.file}`).join('\n'));
  });

  test('the highest installed phone code is the one mobile/RELEASE.md names', () => {
    const doc = readFileSync(join(root, 'mobile/RELEASE.md'), 'utf8');
    assert.match(doc, new RegExp(`the highest installed is ${INSTALLED_PHONE_CODE}\\b`));
  });

  test('a version is set in all seven files and nothing else in them changes', () => {
    const copy = mkdtempSync(join(tmpdir(), 'release-version-'));
    try {
      for (const file of FILES) cpSync(join(root, file), join(copy, file), { recursive: true });
      const before = Object.fromEntries(FILES.map((f) => [f, readFileSync(join(copy, f), 'utf8')]));
      // Never the repository's own version, or nothing would change on a release branch.
      setVersions(copy, '99.8.7', 9987);
      const { versions, code } = readVersions(copy);
      assert.deepEqual([...new Set(versions.map((v) => v.version))], ['99.8.7']);
      assert.equal(code, 9987);
      const rust = readFileSync(join(copy, 'desktop/src-tauri/tests/app_config.rs'), 'utf8');
      assert.match(rust, /fn this_release_is_version_99_8_7\(\)/);
      for (const file of FILES) {
        const [a, b] = [before[file].split('\n'), readFileSync(join(copy, file), 'utf8').split('\n')];
        assert.equal(b.length, a.length, file);
        const changed = a.filter((line, i) => line !== b[i]).length;
        assert.ok(changed >= 1 && changed <= 3, `${file}: ${changed} lines changed`);
      }
    } finally {
      rmSync(copy, { recursive: true, force: true });
    }
  });

  test('refuses a version installed apps would not update to, and a phone code Android would refuse', () => {
    const newest = { tag: 'v2.2.0', version: '2.2.0', code: 42 };
    assert.deepEqual(refusals('2.3.0', 44, newest), []);
    assert.equal(refusals('2.2.0', 44, newest).length, 1);
    assert.equal(refusals('1.6.0', 44, newest).length, 1);
    assert.equal(refusals('2.3.0-beta.1', 44, { tag: 'v2.3.0', version: '2.3.0', code: 44 }).length, 2);
    assert.equal(refusals('2.3.0', INSTALLED_PHONE_CODE, newest).length, 1);
    assert.equal(refusals('2.3.0', 42, newest).length, 1);
    assert.equal(refusals('two', 44, newest).length, 1);
  });

  test('versions compare as semver does (a pre-release is below its release)', () => {
    assert.equal(compareVersions('2.10.0', '2.9.9'), 1);
    assert.equal(compareVersions('1.6.0-beta.1', '1.6.0'), -1);
    assert.equal(compareVersions('2.2.0', '2.2.0'), 0);
    // semver.org's own list, lowest first.
    const order = ['2.3.0-alpha', '2.3.0-alpha.1', '2.3.0-alpha.beta', '2.3.0-beta', '2.3.0-beta.2', '2.3.0-beta.11', '2.3.0-rc.1', '2.3.0-rc.9', '2.3.0-rc.10', '2.3.0'];
    for (let i = 0; i < order.length; i++) for (let j = 0; j < order.length; j++) assert.equal(compareVersions(order[i], order[j]), Math.sign(i - j), `${order[i]} and ${order[j]}`);
  });
});
