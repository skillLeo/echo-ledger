// The Windows tests in parts: that the count finds a test that is missing, ran twice or failed, and that the workflow runs
// what desktop-windows.yml runs. Run: node --test tools/windows-parts.test.mjs
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdtempSync, readFileSync, readdirSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { describe, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { BY_NAME, ONE_PROCESS, PARTS, SHARING, compare, count, filter, listed, printed, reported } from './windows-parts.mjs';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const read = (path) => readFileSync(join(root, path), 'utf8');
const APP = 'echoledger-desktop';

/** cargo's list as it prints it on Windows, from { "src\\lib.rs": ["a::b"] }. */
const list = (programs) => Object.entries(programs).map(([source, tests]) => {
  const head = source.startsWith('Doc-tests') ? `   ${source}` : `     Running ${source.startsWith('src') ? 'unittests ' : ''}${source} (target\\debug\\deps\\x-0a1b.exe)`;
  return `${head}\r\n${tests.map((name) => `${name}: test\r\n`).join('')}\r\n${tests.length} tests, 0 benchmarks\r\n`;
}).join('');
const escaped = (text) => text.replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;');
const junit = (tests) => `<?xml version="1.0" encoding="UTF-8"?>\n<testsuites name="nextest-run" tests="${tests.length}" failures="0" errors="0" time="1">\n${tests.map(({ test: name, inside = '' }) => {
  const at = name.indexOf(' ');
  return `<testsuite name="${name.slice(0, at)}" tests="1"><testcase name="${escaped(name.slice(at + 1))}" classname="${name.slice(0, at)}" time="0.004">${inside}</testcase></testsuite>`;
}).join('\n')}\n</testsuites>\n`;
const whole = (names) => `\nrunning ${names.length} tests\n${names.map((name) => `test ${name} ... ok\n`).join('')}\ntest result: ok. ${names.length} passed; 0 failed; 1 ignored; 0 measured; 0 filtered out; finished in 0.01s\n`;

/** What the machines leave when all is well. */
function good() {
  const lib = Array.from({ length: 20 }, (_, i) => `core::test_${i}`);
  const [tenth, ear, hours] = ['windows-10-sound', 'ear-1', 'three-hours'].map((name) => BY_NAME[name].split(' ')[1]);
  const files = {
    'all.txt': list({
      'src\\lib.rs': [...lib, tenth], 'src\\main.rs': [], 'tests\\caption_latency.rs': [ear, 'other'], 'tests\\hearing_sender.rs': [hours, 'sends'],
      ...Object.fromEntries(ONE_PROCESS.map((file) => [`tests\\${file}.rs`, ['one', 'two']])), 'Doc-tests desktop_lib': [],
    }),
    'ignored.txt': list({ 'src\\lib.rs': [tenth], 'src\\main.rs': [], 'tests\\hearing_sender.rs': [hours] }),
    'doc.txt': `   Doc-tests desktop_lib\r\n${whole([])}`,
  };
  for (const file of ONE_PROCESS) files[`file-${file}.txt`] = whole(['one', 'two']);
  for (const [name, one] of Object.entries(BY_NAME)) files[`name-${name}.xml`] = junit([{ test: one }]);
  const core = lib.map((name) => `${APP} ${name}`);
  const all = [...core, `${APP}::caption_latency ${ear}`, `${APP}::caption_latency other`, `${APP}::hearing_sender sends`];
  for (let part = 1; part <= PARTS; part += 1) {
    files[`all-${part}.xml`] = junit(all.filter((_, i) => i % PARTS === part - 1).map((name) => ({ test: name })));
    files[`flags-${part}.xml`] = junit(core.filter((_, i) => i % PARTS === part - 1).map((name) => ({ test: name })));
  }
  return files;
}
const counted = (files) => count((file) => files[file] ?? null);

describe('the count of the Windows tests', () => {
  test('is green when every test passed once in each pass, and says both numbers', () => {
    const { rows, ignored, wrong } = counted(good());
    assert.deepEqual(wrong, []);
    const every = 20 + 3 + 2 * ONE_PROCESS.length;
    assert.deepEqual(rows.map((row) => [row.cargo, row.parts]), [[every, every], [20, 20], [3, 3]]);
    assert.equal(ignored, 2);
  });

  test('is red for a part without a report, in either pass, and for every other file that is not there', () => {
    for (const file of Object.keys(good())) {
      const files = good();
      delete files[file];
      assert.ok(counted(files).wrong.includes(`no report: ${file}`), file);
    }
  });

  test('is red for a test that did not run, ran twice, failed or was tried again', () => {
    const lost = good();
    lost['all-2.xml'] = junit([]);
    assert.ok(counted(lost).wrong.includes(`Every test: did not run: ${APP} core::test_1`));
    const twice = good();
    twice['flags-2.xml'] = twice['flags-1.xml'];
    assert.ok(counted(twice).wrong.includes(`The core's tests with every Call Assistant flag on: ran 2 times: ${APP} core::test_0`));
    for (const inside of ['<failure type="test failure">a &lt;testcase&gt;</failure>', '<flakyFailure type="test failure"/>', '<error/>']) {
      const red = good();
      red['all-1.xml'] = red['all-1.xml'].replace('time="0.004"></testcase>', `time="0.004">${inside}</testcase>`);
      assert.deepEqual(counted(red).wrong, [`Every test: failed: ${APP} core::test_0`], inside);
    }
    const file = good();
    file['file-panics.txt'] = whole(['one']);
    assert.deepEqual(counted(file).wrong, [`Every test: did not run: ${APP}::panics two`]);
  });

  test('is red for a test that cargo test does not run, and for one of the named ones that is gone', () => {
    assert.deepEqual(compare(['a x'], [{ test: 'a x', ok: true }, { test: 'a y', ok: true }]), ['cargo test does not run it: a y']);
    const gone = good();
    gone['name-ear-1.xml'] = junit([]);
    assert.deepEqual(counted(gone).wrong, [`By name: did not run: ${BY_NAME['ear-1']}`]);
  });

  test('does not believe a report or a list that was cut off', () => {
    assert.throws(() => reported(junit([{ test: 'a x' }]).replace('</testsuites>\n', '')), /without its end/);
    assert.throws(() => reported(junit([{ test: 'a x' }]).replace('tests="1" failures', 'tests="2" failures')), /says 2 tests, 1 were read/);
    assert.throws(() => listed(list({ 'src\\lib.rs': ['a'] }).replace('1 tests', '2 tests')), /says 2 tests, 1 were read/);
    assert.throws(() => listed(''), /listed nothing/);
    assert.throws(() => listed(list({ 'benches\\x.rs': ['a'] })), /does not know/);
    assert.throws(() => printed('a', 'test x ... ok\n'), /0 results/);
  });

  test('reads a name as each side writes it', () => {
    assert.deepEqual(listed(list({ 'src\\main.rs': ['a::b'], 'tests\\captions.rs': ['c'] })), [`${APP}::bin/${APP} a::b`, `${APP}::captions c`]);
    assert.deepEqual(reported(junit([{ test: 'a x<T>&' }])), [{ test: 'a x<T>&', ok: true }]);
    assert.deepEqual(printed('a', 'test x - should panic ... ok\ntest y ... FAILED\ntest z ... ignored\ntest result: FAILED. 1 passed; 1 failed; 1 ignored;'), [{ test: 'a x', ok: true }, { test: 'a y', ok: false }]);
  });

  test('the command says the table, and ends red with the first thing that is wrong', () => {
    const folder = mkdtempSync(join(tmpdir(), 'windows-parts-'));
    try {
      const run = (files) => {
        for (const [file, text] of Object.entries(files)) writeFileSync(join(folder, file), text);
        return spawnSync(process.execPath, [join(root, 'tools/windows-parts.mjs'), 'count', folder], { encoding: 'utf8', env: { ...process.env, GITHUB_STEP_SUMMARY: '' } });
      };
      const fine = run(good());
      assert.equal(fine.status, 0, fine.stdout + fine.stderr);
      assert.match(fine.stdout, new RegExp(`\\| Every test \\| ${23 + 2 * ONE_PROCESS.length} \\| ${23 + 2 * ONE_PROCESS.length} \\|`));
      const red = run({ 'all-3.xml': junit([]) });
      assert.equal(red.status, 1);
      assert.match(red.stdout, /::error::\d+ wrong in the count of the Windows tests: Every test: did not run/);
    } finally {
      rmSync(folder, { recursive: true, force: true });
    }
  });
});

describe('what the parts run', () => {
  const parts = read('.github/workflows/desktop-windows-parts.yml');
  const before = read('.github/workflows/desktop-windows.yml');

  test('a test file whose tests share something of their process runs whole', () => {
    // A static that can change, however its type wraps it, or something that belongs to the whole process.
    const shared = /\bstatic mut \w+|\bstatic \w+:[^=;]*\b(Mutex|RwLock|Once|OnceCell|OnceLock|RefCell|Cell|Atomic\w+)\b|env::(set|remove)_var|set_hook|global_allocator/;
    for (const line of ['static A: Mutex<()> =', 'static A: LazyLock<Mutex<u8>> =', 'static mut A: u8 =', 'static A: [AtomicU8; 2] =', 'static A: std::sync::Once =']) assert.match(line, shared);
    assert.doesNotMatch('static A: LazyLock<Regex> = LazyLock::new(|| Mutex);', shared);
    const folder = join(root, 'desktop/src-tauri/tests');
    const found = readdirSync(folder).filter((name) => name.endsWith('.rs') && shared.test(readFileSync(join(folder, name), 'utf8'))).map((name) => name.slice(0, -3));
    // A helper that shares something would make every file that uses it one of these: today none does.
    const helpers = readdirSync(folder, { recursive: true }).map(String).filter((name) => name.endsWith('.rs') && /[\\/]/.test(name));
    assert.ok(helpers.length > 0);
    assert.deepEqual(helpers.filter((name) => shared.test(readFileSync(join(folder, name), 'utf8'))), []);
    // On Windows mac_appkit is an empty program.
    assert.deepEqual(found.filter((name) => name !== 'mac_appkit').sort(), [...SHARING].sort());
    assert.match(read('desktop/src-tauri/tests/mac_appkit.rs'), /#\[cfg\(not\(target_os = "macos"\)\)\]\nfn main\(\) \{\}/);
    for (const file of ONE_PROCESS) assert.ok(filter().includes(`binary_id(=${APP}::${file})`), file);
  });

  test('six parts, all of them, in both passes, and nothing is tried twice', () => {
    assert.equal(PARTS, 6);
    assert.ok(parts.includes('\n        part: [1, 2, 3, 4, 5, 6]\n'));
    assert.equal(parts.split('--partition "slice:$env:PART/6"').length, 3);
    assert.doesNotMatch(parts, /--retries|secrets\.|--no-tests|--ignore-default-filter/);
    const profile = read('desktop/src-tauri/.config/nextest.toml');
    assert.match(profile, /\nretries = 0\nfail-fast = false\n/);
    assert.doesNotMatch(profile, /default-filter|overrides|slow-timeout|flaky/);
  });

  test('every test that desktop-windows.yml runs by name, every switch it sets and its clippy are here too', () => {
    const names = [...before.matchAll(/--exact (\S+)/g)].map((found) => found[1].split('::').pop());
    assert.equal(names.length, 3);
    for (const name of names) {
      assert.ok(parts.includes(name), name);
      assert.ok(Object.values(BY_NAME).some((one) => one.endsWith(name)), name);
    }
    const switches = (text) => [...new Set([...text.matchAll(/\$env:(ECHOLEDGER_\w+) = "1"/g)].map((found) => found[1]))].sort();
    assert.deepEqual(switches(parts), switches(before));
    assert.match(before, /\n {10}cargo clippy --all-targets -- -D warnings\n/);
    assert.match(parts, /\n {8}run: cargo clippy --locked --all-targets -- -D warnings\n/);
    // The steps of the tests there are the ones this file knows: a new one there is added here. The first only compiles.
    const lines = before.match(/cargo test\b[^\n]*/g).filter((line) => !line.includes('#'));
    assert.equal(lines.length, 6);
    assert.deepEqual(lines.filter((line) => line.includes('--no-run')), ['cargo test --no-run']);
    assert.equal(lines[0], 'cargo test --no-run');
  });

  test('nextest is one fixed version, and its file is checked before it is unpacked', () => {
    const script = read('.github/scripts/install-nextest.ps1');
    const version = script.match(/\$version = '([\d.]+)'/)[1];
    assert.ok(read('desktop/src-tauri/.config/nextest.toml').includes(`nextest-version = { required = "${version}" }`));
    assert.equal(script.match(/'[0-9a-f]{64}'/g).length, 2);
    assert.ok(script.indexOf('if ($got -ne $sum) { throw') < script.indexOf('Expand-Archive'));
  });
});
