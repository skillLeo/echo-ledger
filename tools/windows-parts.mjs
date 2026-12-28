// The Windows tests in parts (.github/workflows/desktop-windows-parts.yml): what each machine runs, and the count at the end.
// The count is by name. cargo test itself lists the tests of the build (`cargo test -- --list`), and every one of them that is
// not ignored must have passed in exactly one part, in each of the two passes. One that is missing, ran twice or failed, or a
// part that left no report, makes the run red.
//   node tools/windows-parts.mjs filter            the tests that nextest runs, as its filter
//   node tools/windows-parts.mjs one-process       the test files that run whole, in one process, as cargo test runs them
//   node tools/windows-parts.mjs count <folder>    the count, from what the machines left in <folder>
import { appendFileSync, existsSync, readFileSync, realpathSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

export const PARTS = 6;
const PACKAGE = 'echoledger-desktop';

// nextest starts a process for each test. The tests of these files share something of their process (a lock, a counter, an
// environment variable, the panic hook), so their file runs whole, the way cargo test does it. tools/windows-parts.test.mjs
// finds a new one.
export const SHARING = [
  'e2e_server', 'flac_streaming', 'madad_apart', 'madad_filing', 'madad_piece', 'panics', 'practice_no_file', 'private_sound',
  'screen_look_leaves_nothing', 'soniox_first',
];
// And files with a test that fails alone, because a test beside it sets something up: in api_client the TLS provider.
// Such a new one shows itself: it is red in its part.
export const LEANING = ['api_client'];
export const ONE_PROCESS = [...LEANING, ...SHARING];

// The tests that run once more or only by name, each with its report's name: the steps of desktop-windows.yml.
export const BY_NAME = {
  'windows-10-sound': `${PACKAGE} audio::platform::windows::tests::windows_10_sound_runs_without_sound_devices_and_falls_back`,
  'ear-1': `${PACKAGE}::caption_latency the_first_grey_word_of_a_call_on_soniox_waits_for_the_engine_and_for_nothing_else`,
  'three-hours': `${PACKAGE}::hearing_sender three_hours_with_a_wrong_clock`,
};

export const filter = () => `not (${ONE_PROCESS.map((file) => `binary_id(=${PACKAGE}::${file})`).join(' | ')})`;

const plain = (text) => text.replace(/\x1b\[[0-9;]*m/g, '').replace(/^\uFEFF/, '').replace(/\r/g, '');

/** A test program's name as nextest writes it, from cargo's line "Running unittests src\lib.rs (…)". */
function programOf(line) {
  const source = line.match(/^\s*Running (?:unittests )?(\S+) \(/)?.[1].replaceAll('\\', '/');
  if (source === 'src/lib.rs') return PACKAGE;
  if (source === 'src/main.rs') return `${PACKAGE}::bin/${PACKAGE}`;
  const file = source?.match(/^tests\/(\w+)\.rs$/)?.[1];
  if (file) return `${PACKAGE}::${file}`;
  const doc = line.match(/^\s*Doc-tests (\S+)/)?.[1];
  if (doc) return `doc ${doc}`;
  if (source) throw new Error(`a test program this count does not know: ${line.trim()}`);
  return null;
}

/** What `cargo test -- --list` printed: "program test" for each one. Its own number after each program must be the same. */
export function listed(text) {
  const names = [];
  let program = null;
  let here = 0;
  let programs = 0;
  let numbers = 0;
  for (const line of plain(text).split('\n')) {
    const next = programOf(line);
    if (next) {
      program = next;
      here = 0;
      programs += 1;
      continue;
    }
    const name = line.match(/^(\S.*): test$/)?.[1];
    if (name) {
      if (!program) throw new Error(`a test before its program: ${line}`);
      names.push(`${program} ${name}`);
      here += 1;
      continue;
    }
    const number = line.match(/^(\d+) tests?, \d+ benchmarks?$/)?.[1];
    if (number === undefined) continue;
    if (Number(number) !== here) throw new Error(`${program}: cargo test says ${number} tests, ${here} were read`);
    numbers += 1;
    here = 0;
  }
  if (!programs || !numbers) throw new Error('cargo test listed nothing');
  if (new Set(names).size !== names.length) throw new Error('cargo test listed a test twice');
  return names;
}

const decoded = (text) => text.replace(/&(lt|gt|quot|apos|amp|#(\d+)|#x([0-9a-f]+));/gi, (_, name, ten, hex) =>
  ten ? String.fromCodePoint(Number(ten)) : hex ? String.fromCodePoint(parseInt(hex, 16)) : { lt: '<', gt: '>', quot: '"', apos: "'", amp: '&' }[name.toLowerCase()]);

/** nextest's report (JUnit): each test with whether it passed the first time. */
export function reported(xml) {
  if (!/<\/testsuites>\s*$/.test(xml)) throw new Error('a report without its end');
  const all = [];
  for (const [, attributes, inside = ''] of xml.matchAll(/<testcase\b((?:\s+[\w:-]+="[^"]*")*)\s*(?:\/>|>([\s\S]*?)<\/testcase>)/g)) {
    const of = (key) => decoded(attributes.match(new RegExp(`\\s${key}="([^"]*)"`))?.[1] ?? '');
    if (/<skipped\b/.test(inside)) continue;
    all.push({ test: `${of('classname')} ${of('name')}`, ok: !/<(failure|error|flakyFailure|flakyError|rerunFailure|rerunError)\b/.test(inside) });
  }
  const said = Number(xml.match(/<testsuites\b[^>]*\stests="(\d+)"/)?.[1] ?? NaN);
  if (said !== all.length) throw new Error(`the report says ${said} tests, ${all.length} were read`);
  return all;
}

/** What a test program printed when it ran whole. Its last line must say the same number of passed ones. */
export function printed(program, text) {
  const all = [...plain(text).matchAll(/^test (\S.*?)(?: - should panic)? \.\.\. (ok|FAILED)$/gm)].map(([, name, how]) => ({ test: `${program} ${name}`, ok: how === 'ok' }));
  const ends = [...plain(text).matchAll(/^test result: (?:ok|FAILED)\. (\d+) passed; (\d+) failed;/gm)];
  if (ends.length !== 1) throw new Error(`${program}: ${ends.length} results instead of one`);
  const [passed, failed] = [Number(ends[0][1]), Number(ends[0][2])];
  if (passed !== all.filter((one) => one.ok).length || passed + failed !== all.length) throw new Error(`${program}: it says ${passed} passed and ${failed} failed, ${all.length} were read`);
  return all;
}

/** What is wrong with one pass: every expected test must have passed, once. */
export function compare(expected, ran) {
  const times = new Map();
  for (const one of ran) times.set(one.test, (times.get(one.test) ?? 0) + 1);
  const wanted = new Set(expected);
  return [
    ...expected.filter((test) => !times.has(test)).map((test) => `did not run: ${test}`),
    ...[...times].filter(([, count]) => count > 1).map(([test, count]) => `ran ${count} times: ${test}`),
    ...[...times.keys()].filter((test) => !wanted.has(test)).map((test) => `cargo test does not run it: ${test}`),
    ...ran.filter((one) => !one.ok).map((one) => `failed: ${one.test}`),
  ];
}

/** The whole count, from the machines' files: { rows, wrong }. `read` gives a file's text, or null when it is not there. */
export function count(read) {
  const wrong = [];
  const take = (file, use) => {
    const text = read(file);
    if (text === null) {
      wrong.push(`no report: ${file}`);
      return [];
    }
    try {
      return use(text);
    } catch (error) {
      wrong.push(`${file}: ${error.message}`);
      return [];
    }
  };
  const every = take('all.txt', listed);
  const ignored = new Set(take('ignored.txt', listed));
  const run = every.filter((test) => !ignored.has(test));
  const parts = (pass) => Array.from({ length: PARTS }, (_, i) => take(`${pass}-${i + 1}.xml`, reported)).flat();
  const whole = ONE_PROCESS.flatMap((file) => take(`file-${file}.txt`, (text) => printed(`${PACKAGE}::${file}`, text)));
  const doc = take('doc.txt', (text) => printed(plain(text).match(/^\s*(Doc-tests \S+)/m)?.[1].replace('Doc-tests', 'doc') ?? 'doc', text));
  const rows = [];
  const pass = (name, expected, ran) => {
    const found = compare(expected, ran);
    if (!expected.length) found.push('cargo test lists no test for it');
    rows.push({ name, cargo: expected.length, parts: ran.filter((one) => one.ok).length });
    wrong.push(...found.map((one) => `${name}: ${one}`));
  };
  pass('Every test', run, [...parts('all'), ...whole, ...doc]);
  pass("The core's tests with every Call Assistant flag on", run.filter((test) => test.startsWith(`${PACKAGE} `)), parts('flags'));
  pass('By name', Object.values(BY_NAME), Object.keys(BY_NAME).flatMap((name) => take(`name-${name}.xml`, reported)));
  for (const test of Object.values(BY_NAME)) if (!every.includes(test)) wrong.push(`By name: cargo test does not know it: ${test}`);
  return { rows, ignored: ignored.size, wrong };
}

function main([what, folder]) {
  if (what === 'filter') return console.log(filter());
  if (what === 'one-process') return console.log(ONE_PROCESS.join('\n'));
  if (what !== 'count' || !folder) throw new Error('filter, one-process or count <folder>');
  const { rows, ignored, wrong } = count((file) => (existsSync(join(folder, file)) ? readFileSync(join(folder, file), 'utf8') : null));
  const table = ['| Pass | cargo test | passed in the parts |', '|---|---|---|', ...rows.map((row) => `| ${row.name} | ${row.cargo} | ${row.parts} |`), '', `Ignored in the code, so left out by cargo test too: ${ignored}`];
  console.log([...table, ...wrong.slice(0, 200)].join('\n'));
  if (process.env.GITHUB_STEP_SUMMARY) appendFileSync(process.env.GITHUB_STEP_SUMMARY, `${[...table, '', ...wrong.slice(0, 50).map((one) => `- ${one}`)].join('\n')}\n`);
  if (!wrong.length) return;
  console.log(`::error::${wrong.length} wrong in the count of the Windows tests: ${wrong[0]}`);
  process.exitCode = 1;
}

if (process.argv[1] && realpathSync(process.argv[1]) === fileURLToPath(import.meta.url)) main(process.argv.slice(2));
