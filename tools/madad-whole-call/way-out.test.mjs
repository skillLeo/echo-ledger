// The way out to real companies, with pretend ones in their place: who is asked, with which key, and what goes nowhere.
//   node --test tools/madad-whole-call/way-out.test.mjs

import assert from 'node:assert/strict';
import { createServer, request as askPlain } from 'node:http';
import { after, afterEach, before, beforeEach, test } from 'node:test';
import { PretendEngines } from '../madad-pretend-engines/server.mjs';
import { COMPANIES, WayOut } from './way-out.mjs';

const KEYS = { soniox: 'test-soniox-behind-the-way-out', assemblyai: 'test-assemblyai-behind-the-way-out' };
const MADE_UP = 'pretend-key-of-the-run';
const FIRST = { model: 'stt-rt-v5', audio_format: 'pcm_s16le', sample_rate: 16000, num_channels: 1, language_hints: ['en'], enable_endpoint_detection: true, max_endpoint_delay_ms: 500 };

let far; // stands for the real companies
let near; // the pretend companies of a run
let way;
let asked; // what the way out opened, before it was sent to `far`

before(async () => { [far, near] = [await PretendEngines.start(), await PretendEngines.start()]; });
after(() => Promise.all([far.close(), near.close()]));
beforeEach(() => {
  asked = [];
  far.clear();
  near.clear();
  far.answers([{ text: 'from far away' }]);
  near.answers([{ text: 'from this computer' }]);
});
afterEach(() => way?.close());

/** Opens the request at a company of this computer, and remembers whom it was meant for. */
const at = (port) => (options, came) => {
  asked.push(options);
  return askPlain({ ...options, agent: false, host: '127.0.0.1', port, headers: { ...options.headers, host: `127.0.0.1:${port}` } }, came);
};
const open = async (changes = {}) => { way = await WayOut.start({ keys: KEYS, pretend: near.port, most_usd: 1, ask: at(far.port), ...changes }); };

const sound = (ms) => {
  const clip = Buffer.alloc(ms * 32);
  for (let i = 0; i < clip.length / 2; i++) clip.writeInt16LE(i % 40 < 20 ? 3000 : -3000, i * 2);
  return clip;
};
const send = async (method, path, { body, headers = {}, key = MADE_UP } = {}) => {
  const answer = await fetch(`http://127.0.0.1:${way.port}${path}`, { method, body, headers: { authorization: key, ...headers }, redirect: 'manual' });
  const text = await answer.text();
  return { status: answer.status, text, json: answer.headers.get('content-type')?.includes('json') ? JSON.parse(text) : undefined };
};
const clip = (ms = 1000) => {
  const form = new FormData();
  form.append('config', new Blob([JSON.stringify({ language_codes: ['en'], timestamps: true, sample_rate: 16000, channels: 1 })], { type: 'application/json' }));
  form.append('audio', new Blob([sound(ms)], { type: 'audio/pcm' }), 'clip.pcm');
  return { body: form, headers: { 'x-aai-model': 'universal-3-6-pro' } };
};
const lend = () => send('POST', '/v1/auth/temporary-api-key', { key: `Bearer ${MADE_UP}`, body: JSON.stringify({ usage_type: 'transcribe_websocket', expires_in_seconds: 600 }), headers: { 'content-type': 'application/json' } });

/** Says `ms` of sound to the live address, and gives what came back, and how it closed. */
async function speak(key, ms = 1000) {
  const socket = new WebSocket(`ws://127.0.0.1:${way.port}/transcribe-websocket`, { headers: { authorization: `Bearer ${key}` } });
  const answers = [];
  const closed = new Promise((done) => { socket.onclose = ({ code }) => done(code); });
  socket.onmessage = ({ data }) => answers.push(JSON.parse(data));
  const opened = await new Promise((done) => { [socket.onopen, socket.onerror] = [() => done(true), () => done(false)]; });
  if (opened) {
    socket.send(JSON.stringify(FIRST));
    for (let sent = 0; sent < ms; sent += 100) socket.send(sound(100));
    socket.send('');
  }
  return { opened, code: await closed, text: answers.flatMap(({ tokens = [] }) => tokens).filter((token) => token.is_final).map((token) => token.text).join('') };
}
const holds = (engines, text) => engines.holding(text).length;

test('a clip goes to AssemblyAI with the real key, and to nobody else', async () => {
  await open();
  const { status, json } = await send('POST', '/v1/transcribe', clip());
  assert.deepEqual([status, json.text], [200, 'from far away']);
  assert.deepEqual(asked.map(({ host, port, path, headers }) => [host, port, path, headers.host, headers.authorization]), [['sync.assemblyai.com', 443, '/v1/transcribe', 'sync.assemblyai.com', KEYS.assemblyai]]);
  assert.deepEqual([near.requests().length, holds(far, MADE_UP), holds(far, KEYS.soniox)], [0, 0, 0]);
  const [{ company, route, status: said, audio_ms }] = way.asked;
  assert.deepEqual([company, route, said], ['assemblyai', 'POST /v1/transcribe', 200]);
  assert.ok(audio_ms >= 1000 && audio_ms < 1100, `${audio_ms} ms`);
});

test('a clip goes to Groq with the real key, and counts for ten seconds at least', async () => {
  await open({ keys: { soniox: KEYS.soniox, groq: 'test-groq-behind-the-way-out' } });
  const wav = Buffer.concat([Buffer.from('RIFF\0\0\0\0WAVEfmt \x10\0\0\0\x01\0\x01\0\x80\x3e\0\0\0\x7d\0\0\x02\0\x10\0data', 'latin1'), Buffer.from(new Uint32Array([32_000]).buffer), sound(1_000)]);
  const form = new FormData();
  for (const [name, value] of [['model', 'whisper-large-v3'], ['response_format', 'verbose_json']]) form.append(name, value);
  form.append('file', new Blob([wav], { type: 'audio/wav' }), 'clip.wav');
  const { status, json } = await send('POST', '/openai/v1/audio/transcriptions', { body: form });
  assert.deepEqual([status, json.text.trim()], [200, 'from far away']);
  assert.deepEqual(asked.map(({ host, port, headers }) => [host, port, headers.host, headers.authorization]), [['api.groq.com', 443, 'api.groq.com', 'Bearer test-groq-behind-the-way-out']]);
  assert.deepEqual([near.requests().length, holds(far, MADE_UP)], [0, 0]);
  assert.equal(way.asked[0].audio_ms, 10_000);
});

test('a web page in a browser on this computer gets nothing out, and costs nothing', async () => {
  await open();
  const from = (method, path, headers) => new Promise((came, failed) => {
    const on = askPlain({ host: '127.0.0.1', port: way.port, method, path, headers }, (answer) => { answer.resume(); came(answer.statusCode); });
    on.once('upgrade', (answer, socket) => { socket.destroy(); came(101); }).once('error', failed).end();
  });
  const here = `127.0.0.1:${way.port}`;
  const { json } = await lend();
  const [before, stream] = [asked.length, { authorization: `Bearer ${json.api_key}`, connection: 'Upgrade', upgrade: 'websocket', 'sec-websocket-version': '13', 'sec-websocket-key': 'dGhlIHNhbXBsZSBub25jZQ==' }];
  for (const strange of [{ host: here, origin: 'https://example.com' }, { host: here, origin: 'null' }, { host: 'example.com' }, { host: `example.com:${way.port}` }]) {
    for (const [method, path] of [['POST', '/v1/transcribe'], ['POST', '/v1/auth/temporary-api-key'], ['POST', '/v1/messages']]) assert.equal(await from(method, path, { ...strange, authorization: MADE_UP }), 403, path);
    assert.equal(await from('GET', '/transcribe-websocket', { ...stream, ...strange }), 403);
  }
  assert.deepEqual([asked.length, near.requests().length], [before, 0]);
});

test('a stream goes to Soniox with the key it was lent, which nobody in the run sees', async () => {
  await open();
  const { status, json, text } = await lend();
  assert.equal(status, 201);
  assert.match(json.api_key, /^pretend-stream-/);
  const [lent] = way.secrets().filter((key) => !Object.values(KEYS).includes(key));
  assert.ok(lent && !text.includes(lent) && !text.includes(KEYS.soniox));
  const said = await speak(json.api_key);
  assert.deepEqual([said.opened, said.text], [true, 'from far away']);
  assert.deepEqual(asked.map(({ host, headers }) => [host, headers.authorization]), [['api.soniox.com', `Bearer ${KEYS.soniox}`], ['stt-rt.soniox.com', `Bearer ${lent}`]]);
  assert.deepEqual([near.requests().length, holds(far, MADE_UP), holds(far, json.api_key)], [0, 0, 0]);
  const { audio_ms } = way.asked.at(-1);
  assert.ok(audio_ms >= 1000 && audio_ms < 1100, `${audio_ms} ms`);
});

test('a stream needs a key that was lent here', async () => {
  await open();
  for (const key of [MADE_UP, KEYS.soniox, 'pretend-stream-of-nobody']) assert.equal((await speak(key)).opened, false, key);
  assert.deepEqual([asked.length, far.requests().length], [0, 0]);
});

test('everything else goes to the pretend companies, with the key it came with', async () => {
  await open();
  await send('POST', '/openai/v1/audio/transcriptions', clip());
  await send('GET', '/v1/transcribe');
  await send('POST', '/v1/transcribe/more', clip());
  await send('DELETE', '/v1/files/1');
  assert.deepEqual([asked.length, far.requests().length, near.requests().length], [0, 0, 4]);
  assert.deepEqual(Object.values(KEYS).map((key) => holds(near, key)), [0, 0]);
});

test('a company that is not let through stays a pretend one', async () => {
  await open({ keys: { soniox: KEYS.soniox } });
  const { json } = await send('POST', '/v1/transcribe', clip());
  assert.deepEqual([json.text, asked.length], ['from this computer', 0]);
  await way.close();
  await open({ keys: { assemblyai: KEYS.assemblyai } });
  const { json: { api_key } } = await lend();
  assert.equal((await speak(api_key)).text, 'from this computer');
  assert.equal(asked.length, 0);
});

test('nobody can name another host', async () => {
  await open();
  const answer = await new Promise((came, failed) => askPlain({ host: '127.0.0.1', port: way.port, method: 'POST', path: 'http://example.com/v1/transcribe', headers: { host: 'example.com', authorization: MADE_UP } }, came).once('error', failed).end());
  answer.resume();
  assert.deepEqual([asked.length, far.requests().length], [0, 0]);
  const hosts = Object.values(COMPANIES).flatMap(({ routes }) => Object.values(routes).map(({ host }) => host));
  assert.deepEqual(hosts.sort(), ['api.groq.com', 'api.soniox.com', 'stt-rt.soniox.com', 'sync.assemblyai.com']);
});

test('a redirect is followed by nobody', async () => {
  const elsewhere = createServer((_, answer) => answer.writeHead(307, { location: 'https://example.com/v1/transcribe' }).end());
  await new Promise((ready) => elsewhere.listen(0, '127.0.0.1', ready));
  await open({ ask: at(elsewhere.address().port) });
  const { status, text } = await send('POST', '/v1/transcribe', clip());
  assert.deepEqual([status, asked.length, text.includes('example.com')], [502, 1, false]);
  await new Promise((closed) => elsewhere.close(closed));
});

test('the money of a run has an end', async () => {
  // One second of a clip is counted with a little more than 0.000125 dollars.
  await open({ most_usd: 0.0002 });
  assert.deepEqual([(await send('POST', '/v1/transcribe', clip())).status, (await send('POST', '/v1/transcribe', clip())).status, (await send('POST', '/v1/transcribe', clip())).status], [200, 200, 402]);
  assert.equal((await lend()).status, 402);
  assert.equal(far.requests().length, 2);
  assert.ok(way.usd() >= 0.0002 && way.usd() < 0.0004);
});

test('a stream ends when the money does', async () => {
  // A minute of sound is counted with a little more than 0.004 dollars.
  await open({ most_usd: 0.001 });
  const { json: { api_key } } = await lend();
  const { opened, code } = await speak(api_key, 60_000);
  assert.deepEqual([opened, code === 1000], [true, false]);
  assert.ok(way.usd() >= 0.001 && way.usd() < 0.0045, `${way.usd()} dollars`);
  assert.equal((await speak(api_key)).opened, false);
});

test('a company that does not answer, and a start that says too little', async () => {
  const closed = createServer();
  await new Promise((ready) => closed.listen(0, '127.0.0.1', ready));
  const { port } = closed.address();
  await new Promise((done) => closed.close(done));
  await open({ ask: at(port) });
  const { status, text } = await send('POST', '/v1/transcribe', clip());
  assert.deepEqual([status, Object.values(KEYS).some((key) => text.includes(key))], [502, false]);
  await assert.rejects(WayOut.start({ keys: { openai: 'test' }, pretend: near.port, most_usd: 1 }), /no way out to openai/);
  for (const most_usd of [undefined, 0, NaN]) await assert.rejects(WayOut.start({ keys: KEYS, pretend: near.port, most_usd }), /how much/);
});
