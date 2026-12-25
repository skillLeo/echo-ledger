// The version of a release, set in every place that holds it, on the release branch before the tag:
//   node tools/release-version.mjs <version> <phone version code>     e.g. node tools/release-version.mjs 2.3.0 44
//   node tools/release-version.mjs --check                            every place agrees (prints the version)
//
// Desktop: package.json, package-lock.json, src-tauri/Cargo.toml, Cargo.lock, tauri.conf.json and the test that holds
// it (src-tauri/tests/app_config.rs). Phone: versionName and versionCode in mobile/app/build.gradle.kts.
// It refuses a version that is not above the newest v* tag (installed apps only update to a higher version) and a
// version code that is not above every phone build installed anywhere (Android refuses a lower one): the newest tag's
// code and INSTALLED_PHONE_CODE, the highest code on a device (mobile/RELEASE.md "Version code").
// Dependency-free.

import { execFileSync } from 'node:child_process';
import { readFileSync, writeFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

/** The highest phone version code installed on any device (mobile/RELEASE.md says the same). */
export const INSTALLED_PHONE_CODE = 43;

const SEMVER = /^(\d+)\.(\d+)\.(\d+)(?:-([0-9A-Za-z.-]+))?$/;

/** a < b: -1, a = b: 0, a > b: 1 (a pre-release is below its release, as semver and the updater say). */
export function compareVersions(a, b) {
  const [x, y] = [SEMVER.exec(a), SEMVER.exec(b)];
  if (!x || !y) throw new Error(`not a version: ${!x ? a : b}`);
  for (let i = 1; i <= 3; i++) if (Number(x[i]) !== Number(y[i])) return Number(x[i]) < Number(y[i]) ? -1 : 1;
  if (x[4] === y[4]) return 0;
  if (!x[4]) return 1;
  if (!y[4]) return -1;
  return comparePreRelease(x[4].split('.'), y[4].split('.'));
}

/** Semver's order of two pre-releases, part by part: numbers as numbers (rc.9 < rc.10), a number below a word, and the
 *  shorter first when one is the start of the other. */
function comparePreRelease(a, b) {
  for (let i = 0; i < Math.min(a.length, b.length); i++) {
    if (a[i] === b[i]) continue;
    const [m, n] = [a[i], b[i]].map((part) => (/^\d+$/.test(part) ? Number(part) : null));
    if (m !== null && n !== null) {
      if (m !== n) return m < n ? -1 : 1;
    } else if (m !== null || n !== null) return m !== null ? -1 : 1;
    else return a[i] < b[i] ? -1 : 1;
  }
  return Math.sign(a.length - b.length);
}

/** Each place, read and written as text, so nothing else in the file changes. */
const PLACES = [
  { file: 'desktop/package.json', pattern: /^(  "version": ")([^"]+)(")/m },
  { file: 'desktop/package-lock.json', pattern: /^(  "version": ")([^"]+)(")/m },
  { file: 'desktop/package-lock.json', pattern: /^(    "": \{\n      "name": "echoledger-desktop",\n      "version": ")([^"]+)(")/m },
  { file: 'desktop/src-tauri/Cargo.toml', pattern: /^(\[package\]\nname = "echoledger-desktop"\nversion = ")([^"]+)(")/m },
  { file: 'desktop/src-tauri/Cargo.lock', pattern: /^(name = "echoledger-desktop"\nversion = ")([^"]+)(")/m },
  { file: 'desktop/src-tauri/tauri.conf.json', pattern: /^(  "version": ")([^"]+)(")/m },
  { file: 'desktop/src-tauri/tests/app_config.rs', pattern: /(assert_eq!\(env!\("CARGO_PKG_VERSION"\), ")([^"]+)("\);)/ },
  { file: 'desktop/src-tauri/tests/app_config.rs', pattern: /(assert_eq!\(tauri_conf\(\)\["version"\], ")([^"]+)("\);)/ },
  { file: 'mobile/app/build.gradle.kts', pattern: /^(\s*versionName = ")([^"]+)(")/m },
];
const CODE = { file: 'mobile/app/build.gradle.kts', pattern: /^(\s*versionCode = )(\d+)()/m };
const TEST_NAME = { file: 'desktop/src-tauri/tests/app_config.rs', pattern: /(fn this_release_is_version_)(\w+)(\(\))/ };

function find(rootDir, { file, pattern }) {
  const text = readFileSync(join(rootDir, file), 'utf8');
  const match = pattern.exec(text);
  if (!match) throw new Error(`${file}: the version is not where it was (${pattern})`);
  return { text, match };
}

/** Every place's version, and the phone's code. */
export function readVersions(rootDir) {
  return {
    versions: PLACES.map((place) => ({ file: place.file, version: find(rootDir, place).match[2] })),
    code: Number(find(rootDir, CODE).match[2]),
  };
}

/** The newest v* tag's version and its phone code (null without tags). */
export function newestRelease(rootDir) {
  const tags = execFileSync('git', ['tag', '-l', 'v*'], { cwd: rootDir, encoding: 'utf8' })
    .split('\n').map((t) => t.trim()).filter((t) => SEMVER.test(t.slice(1)));
  if (tags.length === 0) return null;
  const tag = tags.sort((a, b) => compareVersions(a.slice(1), b.slice(1))).at(-1);
  const gradle = execFileSync('git', ['show', `${tag}:mobile/app/build.gradle.kts`], { cwd: rootDir, encoding: 'utf8' });
  return { tag, version: tag.slice(1), code: Number(CODE.pattern.exec(gradle)?.[2] ?? 0) };
}

/** What stops this version and code, or [] (pure). */
export function refusals(version, code, newest) {
  const why = [];
  if (!SEMVER.test(version)) why.push(`${version} is not a version like 2.3.0`);
  else if (newest && compareVersions(version, newest.version) <= 0) why.push(`${version} is not above the newest release ${newest.tag}: installed apps would never update to it`);
  const floor = Math.max(INSTALLED_PHONE_CODE, newest?.code ?? 0);
  if (!Number.isInteger(code) || code <= floor) why.push(`version code ${code} is not above ${floor}, the highest installed: Android refuses it as an update`);
  return why;
}

/** Writes `version` and `code` in every place. */
export function setVersions(rootDir, version, code) {
  const texts = new Map();
  const read = (file) => texts.get(file) ?? readFileSync(join(rootDir, file), 'utf8');
  for (const place of [...PLACES, TEST_NAME, CODE]) {
    const text = read(place.file);
    if (!place.pattern.test(text)) throw new Error(`${place.file}: the version is not where it was (${place.pattern})`);
    const value = place === CODE ? String(code) : place === TEST_NAME ? version.replace(/\W/g, '_') : version;
    texts.set(place.file, text.replace(place.pattern, (_, before, _old, after) => `${before}${value}${after}`));
  }
  for (const [file, text] of texts) writeFileSync(join(rootDir, file), text);
}

function main(args) {
  const rootDir = resolve(dirname(fileURLToPath(import.meta.url)), '..');
  if (args[0] === '--check') {
    const { versions, code } = readVersions(rootDir);
    const distinct = [...new Set(versions.map((v) => v.version))];
    if (distinct.length !== 1) {
      for (const v of versions) console.error(`  ${v.version}  ${v.file}`);
      console.error('release-version: the places disagree; set them with node tools/release-version.mjs <version> <code>');
      return 1;
    }
    console.log(`${distinct[0]} (phone code ${code})`);
    return 0;
  }
  const [version, codeText] = args;
  if (!version || !codeText) {
    console.error('usage: node tools/release-version.mjs <version> <phone version code> | --check');
    return 2;
  }
  const why = refusals(version, Number(codeText), newestRelease(rootDir));
  if (why.length) {
    for (const line of why) console.error(`release-version: ${line}`);
    return 1;
  }
  setVersions(rootDir, version, Number(codeText));
  console.log(`Set ${version} (phone code ${codeText}). Check: git diff --stat (7 files), then the desktop tests and a commit.`);
  return 0;
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) process.exitCode = main(process.argv.slice(2));
