// What Soniox and AssemblyAI hear in single lines: who is asked, what is said when one does not answer, and which line is taken.
//   node --test tools/madad-whole-call/hear.test.mjs

import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdirSync, mkdtempSync, readdirSync, readFileSync, writeFileSync } from 'node:fs';
import { createServer, request as askPlain } from 'node:http';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { after, afterEach, before, test } from 'node:test';
import { PretendEngines } from '../madad-pretend-engines/server.mjs';
import { everyTime, factsOf, hearLines, heardTable, readLines } from './hear.mjs';
import { wavOf } from './real.mjs';
import { WayOut } from './way-out.mjs';

const KEYS = { soniox: 'test-soniox-of-hear', assemblyai: 'test-assemblyai-of-hear' };
const SAID = 'I can pay fifty percent first.';
const folder = mkdtempSync(join(tmpdir(), 'madad-hear-'));
const tone = (ms) => Int16Array.from({ length: ms * 16 }, (_, i) => (i % 40 < 20 ? 6000 : -6000));

let far; // stands for the real companies
let way;
const open = async (changes = {}) => {
  const ask = (options, came) => askPlain({ ...options, agent: false, host: '127.0.0.1', port: far.port, headers: { ...options.headers, host: `127.0.0.1:${far.port}` } }, came);
  way = await WayOut.start({ keys: KEYS, pretend: far.port, most_usd: 1, ask, ...changes });
  return way.port;
};
const lines = (...names) => names.map((name) => ({ name, text: SAID, samples: tone(700) }));

before(async () => {
  far = await PretendEngines.start();
  writeFileSync(join(folder, 'lines.json'), JSON.stringify([{ name: 'fifty-1', text: SAID }, { name: 'last-1', text: 'The contract on Sunday.' }]));
  for (const name of ['fifty-1', 'last-1']) writeFileSync(join(folder, `${name}.wav`), wavOf(tone(700)));
});
after(() => far.close());
afterEach(async () => { await way?.close(); way = undefined; far.mend(); far.clear(); });

test('each line goes to both companies as often as it was said, with the real keys, and to nobody else', async () => {
  far.answers([{ engine: 'soniox-live', text: 'I can pay 15% first.', confidence: 0.61 }, { engine: 'assemblyai-sync', text: 'I can pay 50% first.', confidence: 0.97 }]);
  const rows = await hearLines({ port: await open(), lines: lines('a', 'b'), tries: 2, terms: ['Omar'] });
  assert.deepEqual(rows.map(({ name, turn }) => [name, turn]), [['a', 1], ['a', 2], ['b', 1], ['b', 2]]);
  for (const { soniox, assemblyai, says } of rows) {
    assert.deepEqual([soniox.text, soniox.sure, assemblyai.text, says], ['I can pay 15% first.', 0.61, 'I can pay 50% first.', 'they disagree']);
  }
  const clips = far.requests({ engine: 'assemblyai-sync' });
  assert.deepEqual([clips.length, ...new Set(clips.map(({ headers }) => headers.authorization))], [4, KEYS.assemblyai]);
  assert.deepEqual([...new Set(way.asked.map(({ company }) => company))].sort(), ['assemblyai', 'soniox']);
  assert.equal(far.requests().filter(({ engine }) => !/^(soniox|assemblyai)/.test(engine ?? '')).length, 0);
  assert.ok(way.usd() > 0 && way.usd() < 0.02, String(way.usd()));
});

test('AssemblyAI gets the line with a little sound around it, as the relay cuts it, and not the silence', async () => {
  far.answers([{ text: 'I can pay 50% first.' }]);
  await hearLines({ port: await open(), lines: lines('a'), tries: 1 });
  const [{ clip }] = far.requests({ engine: 'assemblyai-sync' });
  assert.ok(clip.ms >= 700 && clip.ms <= 1_500, `${clip.ms} ms`);
});

test('a company that does not answer has heard nothing wrong: it is said, and the line is not taken', async () => {
  far.answers([{ text: 'I can pay 50% first.' }]);
  far.fail('assemblyai-sync', 'down');
  const down = await hearLines({ port: await open(), lines: lines('a'), tries: 1 });
  assert.deepEqual([down[0].says, down[0].assemblyai], ['no answer', { error: 'AssemblyAI: 503' }]);
  assert.match(heardTable(down), /no answer: AssemblyAI: 503/);
  assert.deepEqual(everyTime(down), []);
  far.mend();
  far.fail('soniox-live', 'no-money');
  const [without] = await hearLines({ port: way.port, lines: lines('a'), tries: 1 });
  assert.equal(without.says, 'no answer');
  assert.match(without.soniox.error, /^Soniox: /);
});

test('a company that takes the question and never answers is given up, and it is said', async () => {
  const silent = createServer(() => {});
  await new Promise((ready) => silent.listen(0, '127.0.0.1', ready));
  const ask = (options, came) => askPlain({ ...options, agent: false, host: '127.0.0.1', port: silent.address().port }, came);
  const [row] = await hearLines({ port: await open({ ask }), lines: lines('a'), tries: 1, longest_ms: 300 });
  assert.deepEqual([row.says, row.soniox, row.assemblyai], ['no answer', { error: 'Soniox: too late' }, { error: 'AssemblyAI: too late' }]);
  silent.closeAllConnections();
  await new Promise((closed) => silent.close(closed));
});

test('as in the call: one stream hears what was said before and then the line, opened as the app opens it, and only the line counts', async () => {
  far.answers([
    { engine: 'soniox-live', longer_than_ms: 1_500, text: 'For our website it is 4,000 riyals.' }, { engine: 'soniox-live', text: 'I can pay 15% first.', confidence: 0.7, translated: 'میں پہلے 15% دے سکتا ہوں۔' },
    { engine: 'assemblyai-sync', text: 'I can pay 50% first.' },
  ]);
  const before_it = new Int16Array(3_000 * 16);
  before_it.set(tone(2_000), 200 * 16);
  const opening = { model: 'stt-rt-v6', audio_format: 'pcm_s16le', sample_rate: 16_000, num_channels: 1, enable_endpoint_detection: true, max_endpoint_delay_ms: 1_000, language_hints: ['en'], translation: { type: 'one_way', target_language: 'ur' }, context: { terms: ['Harbour Works'] } };
  const [row] = await hearLines({ port: await open(), lines: lines('a'), tries: 1, before_it, opening });
  assert.deepEqual([row.soniox.text, row.soniox.sure, row.says], ['I can pay 15% first.', 0.7, 'they disagree']);
  const [stream] = far.requests({ engine: 'soniox-live' }).filter(({ clips }) => clips.length);
  assert.equal(stream.clips.length, 2, 'all of it in one stream');
  assert.ok(far.holding('max_endpoint_delay_ms', { engine: 'soniox-live' }).length === 1 && far.holding('Harbour Works', { engine: 'soniox-live' }).length === 1);
  // AssemblyAI gets the line alone, as the relay gives it.
  const [{ clip }] = far.requests({ engine: 'assemblyai-sync' });
  assert.ok(clip.ms > 700 && clip.ms < 1_500, `${clip.ms} ms`);
});

test('a number that only one of them heard is no red line that a repeat can answer, and it is told apart', async () => {
  far.answers([{ engine: 'soniox-live', text: 'I can pay first.' }, { engine: 'assemblyai-sync', text: 'I can pay 50% first.' }]);
  const rows = await hearLines({ port: await open(), lines: lines('a'), tries: 1 });
  assert.equal(rows[0].says, 'only one heard it');
  assert.deepEqual(everyTime(rows), []);
  // A day against a number is no pair either, and a day that only one heard stays red whatever the numbers do.
  for (const [one, two] of [['I can pay Thursday first.', 'I can pay 50% first.'], ['I can pay 15% first.', 'I can pay 50% Thursday.']]) {
    far.answers([{ engine: 'soniox-live', text: one }, { engine: 'assemblyai-sync', text: two }]);
    const [{ says }] = await hearLines({ port: way.port, lines: lines('a'), tries: 1 });
    assert.equal(says, 'only one heard it', `${one} / ${two}`);
  }
});

test('when the money is used up nothing more goes out, and it is said', async () => {
  far.answers([{ text: 'I can pay 50% first.' }]);
  const rows = await hearLines({ port: await open({ most_usd: 0.000_01 }), lines: lines('a', 'b', 'c'), tries: 2, at_once: 1 });
  assert.equal(rows.at(-1).says, 'no answer');
  assert.ok(way.asked.filter(({ audio_ms }) => audio_ms).length <= 2, JSON.stringify(way.asked));
});

test('only what a fact is made of is compared: the numbers, the percent and the days', () => {
  assert.deepEqual(factsOf('So, five thousand for the website, fifty percent first, and the contract on Sunday.'), ['5000', '50%', 'sunday']);
  assert.deepEqual(factsOf('Sell 5,000 for the website. 50 % first. And the contract on Sunday.'), ['5000', '50%', 'sunday']);
  assert.deepEqual(factsOf('So 5,000 for the website, 50% Thursday and the contract on Sunday'), ['5000', '50%', 'thursday', 'sunday']);
  assert.deepEqual([factsOf('I can pay fifteen per cent first'), factsOf('50. Half of it.'), factsOf('Good morning.')], [['15%'], ['50'], []]);
});

test('a line is taken when the two disagree every time, and never when both hear the wrong number', () => {
  const row = (name, turn, says) => ({ name, turn, says });
  assert.deepEqual(everyTime([
    row('a', 1, 'they disagree'), row('a', 2, 'they disagree'), row('b', 1, 'they disagree'), row('b', 2, 'both right'),
    row('c', 1, 'BOTH WRONG'), row('c', 2, 'they disagree'), row('d', 1, 'they disagree'), row('d', 2, 'no answer'),
  ]), ['a']);
  assert.deepEqual(everyTime([row('a', 1, 'both right'), row('a', 2, 'both right'), row('b', 1, 'both right'), row('b', 2, 'they disagree')], 'both right'), ['a']);
});

test('both wrong is the dangerous one, for nobody could see it', async () => {
  far.answers([{ text: 'I can pay 15% first.' }]);
  const [{ says }] = await hearLines({ port: await open(), lines: lines('a'), tries: 1 });
  assert.equal(says, 'BOTH WRONG');
});

test('the folder says what is said in each file, and the beginning of a name chooses', () => {
  assert.deepEqual(readLines(folder).map(({ name, text, samples }) => [name, text, samples.length]), [['fifty-1', SAID, 11_200], ['last-1', 'The contract on Sunday.', 11_200]]);
  assert.deepEqual(readLines(folder, 'last').map(({ name }) => name), ['last-1']);
  assert.throws(() => readLines(folder, 'nothing'), /no line/);
});

test('the command asks these two and nobody else, and leaves no key behind', () => {
  const run = (args, env = {}) => spawnSync(process.execPath, ['tools/madad-whole-call/cli.mjs', 'hear', '--folder', folder, ...args], { encoding: 'utf8', env: { PATH: process.env.PATH, HOME: process.env.HOME, ...env } });
  for (const real of ['soniox,assemblyai,groq', 'soniox,assemblyai,anthropic', 'soniox,groq']) {
    const { status, stderr } = run(['--real', real, '--practice']);
    assert.deepEqual([status, /only Soniox and AssemblyAI/.test(stderr)], [1, true], `${real}: ${stderr}`);
  }
  const { status: without, stderr } = run(['--real', 'soniox,assemblyai'], { SONIOX_TEST_KEY: 'test-only-one' });
  assert.deepEqual([without, /ASSEMBLYAI_TEST_KEY is empty/.test(stderr), stderr.includes('test-only-one')], [1, true, false]);
  const { status, stdout } = run(['--real', 'soniox,assemblyai', '--practice', '--only', 'fifty', '--tries', '1']);
  assert.equal(status, 0, stdout);
  assert.match(stdout, /fifty-1 +1 .*both right/);
  assert.match(stdout, /the two disagree: no line\n.*both right: fifty-1\n/);
  // In its place in a call: the three belong together, and the line must be there.
  const call = join(folder, 'call');
  mkdirSync(call, { recursive: true });
  writeFileSync(join(call, 'call.json'), JSON.stringify({ duration_ms: 3_000, lines: [{ n: 1, side: 'them', start_ms: 200, end_ms: 900 }, { n: 2, side: 'them', start_ms: 1_800, end_ms: 2_500 }] }));
  for (const side of ['me', 'them']) writeFileSync(join(call, `${side}.wav`), wavOf(new Int16Array(3_000 * 16)));
  writeFileSync(join(folder, 'opening.json'), JSON.stringify({ first: { model: 'stt-rt-v6', audio_format: 'pcm_s16le', sample_rate: 16_000, num_channels: 1, enable_endpoint_detection: true }, terms: ['Omar'] }));
  const once = ['--real', 'soniox,assemblyai', '--practice', '--only', 'fifty', '--tries', '1', '--call', call];
  assert.match(run(once).stderr, /belong together/);
  assert.match(run([...once, '--line', '7', '--opening', join(folder, 'opening.json')]).stderr, /no line 7/);
  const there = run([...once, '--line', '2', '--opening', join(folder, 'opening.json')]);
  assert.match(there.stdout, /fifty-1 +1 .*both right/, there.stderr);
  const [file] = readdirSync(folder).filter((name) => name.startsWith('heard-'));
  assert.ok(file && !/test-key/.test(readFileSync(join(folder, file), 'utf8')));
});
