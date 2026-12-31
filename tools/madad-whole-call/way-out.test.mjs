// The way out to real companies, with pretend ones in their place: who is asked, with which key, and what goes nowhere.
//   node --test tools/madad-whole-call/way-out.test.mjs

import assert from 'node:assert/strict';
import { createServer, request as askPlain } from 'node:http';
import { readFileSync } from 'node:fs';
import { after, afterEach, before, beforeEach, test } from 'node:test';
import { PretendEngines } from '../madad-pretend-engines/server.mjs';
import { ASKS_LOOK, isLook } from './call.mjs';
import { COMPANIES, companiesOf, mostUsdOf, OF_A_STAND, translatesOf, WayOut, WITH_TRANSLATORS } from './way-out.mjs';

const KEYS = { soniox: 'test-soniox-behind-the-way-out', assemblyai: 'test-assemblyai-behind-the-way-out' };
const MADE_UP = 'pretend-key-of-the-run';
const FIRST = { model: 'stt-rt-v6', audio_format: 'pcm_s16le', sample_rate: 16000, num_channels: 1, language_hints: ['en'], enable_endpoint_detection: true, max_endpoint_delay_ms: 500 };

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
/** The same sound as a file, with the 44 bytes that say what it is. */
const wavOf = (ms) => {
  const [data, head] = [sound(ms), Buffer.alloc(44)];
  head.write('RIFF', 0); head.writeUInt32LE(36 + data.length, 4); head.write('WAVEfmt ', 8); head.writeUInt32LE(16, 16); head.writeUInt16LE(1, 20); head.writeUInt16LE(1, 22);
  head.writeUInt32LE(16_000, 24); head.writeUInt32LE(32_000, 28); head.writeUInt16LE(2, 32); head.writeUInt16LE(16, 34); head.write('data', 36); head.writeUInt32LE(data.length, 40);
  return Buffer.concat([head, data]);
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

test('what the second ear wrote is told to a run that keeps it, without the live ear and without a key', async () => {
  const kept = [];
  await open({ heard: (one) => kept.push(one) });
  await lend();
  await send('POST', '/v1/transcribe', clip());
  assert.deepEqual(kept.map(({ company, said }) => [company, JSON.parse(said).text]), [['assemblyai', 'from far away']]);
  assert.ok(kept[0].began_ms > 0 && kept[0].audio_ms >= 1000);
  for (const key of Object.values(KEYS)) assert.ok(!JSON.stringify(kept).includes(key));
});

test('one call may cost 2 dollars at most, and a long one 1.20 for each hour', () => {
  for (const [hours, usd] of [[0.1, 2], [1, 2], [3, 3.6]]) assert.equal(mostUsdOf({ duration_ms: hours * 3_600_000 }).toFixed(2), usd.toFixed(2));
});

test('a clip goes to AssemblyAI with the real key, and to nobody else', async () => {
  await open();
  const { status, json } = await send('POST', '/v1/transcribe', clip());
  assert.deepEqual([status, json.text], [200, 'from far away']);
  assert.deepEqual(asked.map(({ host, port, path, headers }) => [host, port, path, headers.host, headers.authorization]), [['sync.eu.assemblyai.com', 443, '/v1/transcribe', 'sync.eu.assemblyai.com', KEYS.assemblyai]]);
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

// ---- Groq beside AssemblyAI: it hears few clips a day, for our whole account

const THREE = { soniox: KEYS.soniox, assemblyai: KEYS.assemblyai, groq: 'test-groq-behind-the-way-out' };
const wav = () => {
  const form = new FormData();
  form.append('model', 'whisper-large-v3');
  form.append('file', new Blob([Buffer.concat([Buffer.from('RIFF\0\0\0\0WAVEfmt \x10\0\0\0\x01\0\x01\0\x80\x3e\0\0\0\x7d\0\0\x02\0\x10\0data', 'latin1'), Buffer.from(new Uint32Array([32_000]).buffer), sound(1_000)])], { type: 'audio/wav' }), 'clip.wav');
  return send('POST', '/openai/v1/audio/transcriptions', { body: form });
};
/** Groq, as its page describes it: every answer says what is left of the day. */
const groqWith = (left, status = 200) => company((response) => response.writeHead(status, { 'content-type': 'application/json', 'x-ratelimit-limit-requests': '100', 'x-ratelimit-remaining-requests': String(left = Math.max(0, left - 1)) }).end('{"text":" heard"}'));
const plays = async (more = {}) => { const answer = await fetch(`http://127.0.0.1:${way.port}/way-out/plays`, { method: 'POST', body: JSON.stringify({ lines: 15, ...more }) }); return { status: answer.status, json: await answer.json() }; };

test('beside AssemblyAI Groq gets at most six clips of a play, also when they leave in the same moment, and the next play has six of its own', async () => {
  await open({ keys: THREE });
  for (const round of [1, 2]) {
    assert.equal((await plays()).status, 200);
    const said = await Promise.all(Array.from({ length: 9 }, wav));
    assert.deepEqual(said.map(({ status }) => status).sort(), [...Array(6).fill(200), ...Array(3).fill(429)], `play ${round}`);
    // The second ear goes on.
    assert.equal((await send('POST', '/v1/transcribe', clip())).status, 200);
    assert.deepEqual([way.groq().asked, way.groq().held_back], [6 * round, 3 * round]);
  }
  assert.equal(asked.filter(({ host }) => host === 'api.groq.com').length, 12);
});

test('a clip that is held back names a wait, so that the relay takes Groq for busy and not for broken', async () => {
  await open({ keys: THREE });
  await plays();
  await Promise.all(Array.from({ length: 6 }, wav));
  const form = new FormData();
  const { status, headers } = await fetch(`http://127.0.0.1:${way.port}/openai/v1/audio/transcriptions`, { method: 'POST', body: form });
  assert.deepEqual([status, headers.get('retry-after')], [429, '5']);
});

test('what Groq says of its day is kept, and a play that would pass it is not played', async () => {
  const told = [];
  await open({ keys: THREE, ask: await groqWith(8), told: (day) => told.push(day.left) });
  assert.deepEqual([(await plays()).status, way.groq().left], [200, undefined]);
  await wav();
  await wav();
  assert.deepEqual([way.groq().left, way.groq().of, told], [6, 100, [7, 6]]);
  assert.equal((await plays()).status, 200);
  await wav();
  const { status, json } = await plays();
  assert.equal(status, 409);
  assert.match(json.error, /Groq has 5 of 100 left today.*a play may use 6/);
  // Somebody has asked Groq since then, and knows more.
  assert.equal((await plays({ left: 20 })).status, 200);
});

test('the day before counts from the first moment, and a word older than a day no more', async () => {
  const said = (hours, left) => ({ left, of: 100, said_at: new Date(Date.now() - hours * 3_600_000).toISOString() });
  await open({ keys: THREE, day: said(2, 5) });
  assert.equal((await plays()).status, 409);
  await way.close();
  await open({ keys: THREE, day: said(25, 0) });
  assert.deepEqual([(await plays()).status, way.groq().left], [200, undefined]);
});

test('a clip without a word about the day counts as one less, and a no of Groq is a word too', async () => {
  const day = { left: 9, of: 100, said_at: new Date().toISOString() };
  await open({ keys: THREE, day }); // the pretend one says nothing of its day
  await wav();
  assert.equal(way.groq().left, 8);
  await way.close();
  await open({ keys: THREE, day, ask: await groqWith(0, 429) });
  assert.equal((await wav()).status, 429);
  assert.equal(way.groq().left, 0);
  await way.close();
  await open({ keys: THREE, day, ask: at(1) }); // nobody is there
  assert.equal((await wav()).status, 502);
  assert.equal(way.groq().left, 8);
});

test('when the word about the day cannot be kept, the clip is still heard', async () => {
  await open({ keys: THREE, ask: await groqWith(8), told: () => { throw new Error('the disk is full'); } });
  assert.deepEqual([(await wav()).status, way.groq().left], [200, 7]);
  assert.equal((await plays()).status, 200);
});

test('where Groq is the only one that hears a line again, a play needs one clip for each of its lines, and nothing is held back', async () => {
  await open({ keys: { soniox: KEYS.soniox, groq: THREE.groq }, day: { left: 12, of: 100, said_at: new Date().toISOString() } });
  assert.match((await plays()).json.error, /Groq has 12 of 100 left today.*may use 15/);
  assert.equal((await plays({ lines: 10 })).status, 200);
  assert.deepEqual((await Promise.all(Array.from({ length: 8 }, wav))).map(({ status }) => status), Array(8).fill(200));
});

test('without Groq nobody counts, and a web page cannot say that a play begins', async () => {
  await open();
  assert.deepEqual([(await plays()).json, way.groq()], [{}, undefined]);
  await way.close();
  await open({ keys: THREE });
  assert.equal((await fetch(`http://127.0.0.1:${way.port}/way-out/plays`, { method: 'POST', body: '{"lines":15}', headers: { origin: 'https://example.com' } })).status, 403);
});

// ---- the checking model

const MODEL_KEYS = { ...KEYS, anthropic: 'test-anthropic-behind-the-way-out' };
const question = (more = {}) => ({ body: JSON.stringify({ model: 'claude-haiku-5-5', max_tokens: 300, messages: [{ role: 'user', content: 'What is this line about?' }], ...more }), key: 'pretend-bearer', headers: { 'content-type': 'application/json', 'x-api-key': MADE_UP, 'anthropic-version': '2026-10-21', 'accept-encoding': 'gzip' } });
/** A company that answers as the test says, piece by piece. */
async function company(answer) {
  const server = createServer((request, response) => { request.resume().on('end', () => answer(response, request)); });
  await new Promise((ready) => server.listen(0, '127.0.0.1', ready));
  after(() => { server.closeAllConnections(); server.close(); });
  return at(server.address().port);
}
const event = (data) => `event: ${data.type}\ndata: ${JSON.stringify(data)}\n\n`;

test('a question goes to the model with the real key in its own header, and costs what the answer says', async () => {
  const usage = { input_tokens: 1_000, cache_creation_input_tokens: 10_000, cache_read_input_tokens: 100_000, output_tokens: 200, server_tool_use: { web_search_requests: 1 } };
  await open({ keys: MODEL_KEYS, ask: await company((response) => response.writeHead(200, { 'content-type': 'application/json' }).end(JSON.stringify({ content: [{ type: 'text', text: 'the price' }], usage }))) });
  const { status, json } = await send('POST', '/v1/messages', question());
  assert.deepEqual([status, json.content[0].text], [200, 'the price']);
  const [{ host, port, path, headers }] = asked;
  assert.deepEqual([host, port, path, headers.host, headers['x-api-key'], headers.authorization, headers['anthropic-version'], headers['accept-encoding']], ['api.anthropic.com', 443, '/v1/messages', 'api.anthropic.com', MODEL_KEYS.anthropic, undefined, '2026-10-21', undefined]);
  // A million tokens are $0.10 and $0.50; written to the cache twice that, read from it a tenth; a search is one cent. Above
  // 100,000 tokens in one question all of it is five times as much.
  assert.ok(Math.abs(way.usd() - (5 * ((1_000 + 20_000 + 10_000) * 0.1 + 200 * 0.5) / 1e6 + 0.01)) < 1e-9, `${way.usd()}`);
  assert.equal(near.requests().length, 0);
  assert.ok(!JSON.stringify(way.asked).includes('What is this line about'));
});

test('an answer that is written piece by piece is passed on piece by piece', async () => {
  let go;
  await open({ keys: MODEL_KEYS, ask: await company((response) => {
    response.writeHead(200, { 'content-type': 'text/event-stream' });
    response.write(event({ type: 'message_start', message: { usage: { input_tokens: 1_000, output_tokens: 1 } } }));
    go = () => response.end(event({ type: 'message_delta', usage: { output_tokens: 50 } }) + event({ type: 'message_stop' }));
  }) });
  const { body, key, headers } = question({ model: 'claude-opus-5-5', max_tokens: 1_000, stream: true });
  const answer = await fetch(`http://127.0.0.1:${way.port}/v1/messages`, { method: 'POST', body, headers: { ...headers, authorization: key } });
  const reader = answer.body.getReader();
  assert.match(Buffer.from((await reader.read()).value).toString(), /message_start/, 'the first piece is here before the company has ended');
  assert.ok(way.usd() >= 0.02, 'until it ends it counts as long as it may become');
  go();
  let rest = '';
  for (let part = await reader.read(); !part.done; part = await reader.read()) rest += Buffer.from(part.value).toString();
  assert.match(rest, /message_stop/);
  assert.ok(Math.abs(way.usd() - (1_000 * 4 + 50 * 20) / 1e6) < 1e-9, `${way.usd()}`);
});

test('a question that is given up is given up at the company too, and counts as long as it may have become', async () => {
  let gone;
  const left = new Promise((done) => { gone = done; });
  await open({ keys: MODEL_KEYS, ask: await company((response) => { response.once('close', gone); }) });
  const { body, headers } = question();
  const stop = new AbortController();
  const asking = fetch(`http://127.0.0.1:${way.port}/v1/messages`, { method: 'POST', body, headers, signal: stop.signal }).catch(() => 'given up');
  while (!asked.length) await new Promise((soon) => setTimeout(soon, 10));
  stop.abort();
  assert.equal(await asking, 'given up');
  await left;
  assert.ok(way.usd() >= (300 * 0.5) / 1e6, `${way.usd()}`);
});

test('OpenAI is let through for the one model that translates every line, and for nothing else', async () => {
  const usage = { input_tokens: 1_000, input_tokens_details: { cached_tokens: 0 }, output_tokens: 40, total_tokens: 1_040 };
  await open({ keys: { ...MODEL_KEYS, openai: 'test-openai-behind-the-way-out' }, ask: await company((response) => response.writeHead(200, { 'content-type': 'application/json' }).end(JSON.stringify({ status: 'completed', output: [], usage }))) });
  const line = (more = {}) => ({ body: JSON.stringify({ model: 'gpt-6-luna', input: '<line>\nThat is fine for us.\n</line>', max_output_tokens: 240, store: false, ...more }), key: MADE_UP, headers: { 'content-type': 'application/json' } });
  // The question that opens the connection before the first line.
  assert.equal((await send('GET', '/v1/models/gpt-6-luna', { key: MADE_UP })).status, 200);
  assert.equal(way.usd(), 0);
  assert.equal((await send('POST', '/v1/responses', line())).status, 200);
  assert.deepEqual(asked.map(({ host, path, headers }) => [host, path, headers.authorization]), [['api.openai.com', '/v1/models/gpt-6-luna', 'Bearer test-openai-behind-the-way-out'], ['api.openai.com', '/v1/responses', 'Bearer test-openai-behind-the-way-out']]);
  assert.ok(Math.abs(way.usd() - (1_000 * 0.1 + 40 * 0.5) / 1e6) < 1e-12, `${way.usd()}`);
  assert.ok(!JSON.stringify(way.asked).includes('fine for us'));
  // Another model, and a question that may become as long as it likes, stay here.
  for (const more of [{ model: 'gpt-6.3-astra' }, { max_output_tokens: undefined }]) assert.equal((await send('POST', '/v1/responses', line(more))).status, 400);
  assert.equal(asked.length, 2);
});

test('OpenAI gets a clip only when the start says that it may hear, and the clip counts by its length', async () => {
  const keys = { ...KEYS, openai: 'test-openai-behind-the-way-out' };
  const heard = () => {
    const form = new FormData();
    for (const [name, value] of [['model', 'gpt-transcribe'], ['languages[]', 'en'], ['include[]', 'logprobs']]) form.append(name, value);
    form.append('file', new Blob([wavOf(36_000)], { type: 'audio/wav' }), 'clip.wav');
    return send('POST', '/v1/audio/transcriptions', { body: form, key: `Bearer ${MADE_UP}` });
  };
  await open({ keys });
  await heard();
  assert.deepEqual([asked.length, way.asked.length, near.requests().length], [0, 0, 1]);
  await way.close();
  near.clear();
  await open({ keys, openai_hears: true });
  assert.equal((await heard()).status, 200);
  assert.deepEqual(asked.map(({ host, path, headers }) => [host, path, headers.authorization]), [['api.openai.com', '/v1/audio/transcriptions', `Bearer ${keys.openai}`]]);
  assert.deepEqual([near.requests().length, holds(far, MADE_UP)], [0, 0]);
  // 36 seconds are a hundredth of an hour, at 0.30 dollars.
  assert.ok(way.usd() >= 0.003 && way.usd() < 0.00302, `${way.usd()}`);
});

test('one or two models may translate every line, of the companies that are let through, and their questions are told from the others', async () => {
  const all = companiesOf('soniox,assemblyai,groq,anthropic,openai');
  for (const right of ['claude-sonnet-5-6', 'gpt-6-luna', 'claude-sonnet-5-6,gpt-6-luna']) assert.equal(translatesOf(right, all), right);
  for (const wrong of ['', 'claude-sonnet-5-6,', 'gpt-6-lunar', 'gpt-6-luna,gpt-6-luna', 'claude-sonnet-5-6,gpt-6-luna,claude-opus-5-5']) assert.throws(() => translatesOf(wrong, all), /--translates/, wrong);
  assert.throws(() => translatesOf('gpt-6-luna', companiesOf('soniox,groq,anthropic')), /and not gpt-6-luna/);

  await open({ keys: MODEL_KEYS, ask: await company((response) => response.writeHead(200, { 'content-type': 'application/json' }).end('{"content":[],"usage":{"input_tokens":10,"output_tokens":5}}')) });
  const asks = (system) => send('POST', '/v1/messages', { body: JSON.stringify({ model: 'claude-sonnet-5-6', max_tokens: 700, system, messages: [] }), key: MADE_UP, headers: { 'content-type': 'application/json' } });
  assert.equal((await send('GET', '/v1/models/claude-sonnet-5-6', { key: MADE_UP })).status, 200);
  assert.equal(way.usd(), 0);
  await asks('Translate one line of a live business phone call from Urdu to English.');
  await asks('Look at this line.');
  assert.deepEqual(way.asked.map(({ route, every_line }) => [route, every_line]), [['GET /v1/models/claude-sonnet-5-6', undefined], ['POST /v1/messages', true], ['POST /v1/messages', undefined]]);
});

test('the money stops the model before it is asked, and a no of the company costs nothing', async () => {
  await open({ keys: MODEL_KEYS, most_usd: 0.01, ask: await company((response) => response.writeHead(529, { 'content-type': 'application/json', 'retry-after': '2' }).end('{"type":"error"}')) });
  // A thousand tokens of the largest model may cost two cents.
  assert.equal((await send('POST', '/v1/messages', question({ model: 'claude-opus-5-5', max_tokens: 1_000 }))).status, 402);
  assert.equal(asked.length, 0);
  assert.equal((await send('POST', '/v1/messages', question())).status, 529);
  assert.deepEqual([asked.length, way.usd()], [1, 0]);
});

test('in a machine that stays the look for problems ends first, and the lines are translated and heard to the end', async () => {
  // Each answer is one cent: 5,000 tokens of claude-sonnet-5-6.
  const answers = await company((response) => response.writeHead(200, { 'content-type': 'application/json' }).end(JSON.stringify({ content: [], usage: { input_tokens: 5_000, output_tokens: 0 } })));
  const { look_part, models_part } = OF_A_STAND;
  await open({ keys: MODEL_KEYS, most_usd: 1, look_part, models_part, ask: answers });
  const asks = async (text) => (await send('POST', '/v1/messages', question({ model: 'claude-sonnet-5-6', max_tokens: 100, messages: [{ role: 'user', content: text }] }))).status;
  const until_no = async (text) => { for (let n = 0; n < 200; n++) { const status = await asks(text); if (status !== 200) return status; } return 'never'; };

  // A 402 would close the way to the company for every other question too.
  assert.equal(await until_no(`${ASKS_LOOK} A price.`), 400);
  const cents = () => Math.round(way.usd() * 1e6) / 1e4; // without the crumbs of adding decimals
  assert.ok(cents() > 78 && cents() <= 100 * look_part, `${cents()}`);
  // The look has no money, and all others have: also a look that asks again and again takes none of it.
  assert.deepEqual([await asks('Translate one line of a live business phone call.'), await asks(ASKS_LOOK), await asks('What did I miss?')], [200, 400, 200]);
  assert.equal(await until_no('Translate one line of a live business phone call.'), 402);
  assert.ok(cents() > 93 && cents() <= 100 * models_part, `${cents()}`);
  // The ears are last.
  way.ask = at(far.port);
  assert.equal((await send('POST', '/v1/transcribe', clip())).status, 200);
  assert.equal((await lend()).status, 201);
});

test('the look for problems is known by the words that the relay begins with, and nothing else is taken for it', () => {
  const [look, ...others] = ['look', 'say', 'missed', 'web'].map((name) => readFileSync(new URL(`../../services/assist-relay/src/checks/${name}.rs`, import.meta.url)));
  assert.equal(look.toString('utf8').split(ASKS_LOOK).length, 2);
  for (const other of others) assert.equal(isLook({ method: 'POST', body: other }), false);
  assert.equal(isLook({ method: 'GET', body: Buffer.from(ASKS_LOOK) }), false);
});

test('a question that never left costs nothing', async () => {
  // Nobody listens at this port: the connection is refused.
  const closed = await new Promise((done) => { const server = createServer().listen(0, '127.0.0.1', () => { const { port } = server.address(); server.close(() => done(port)); }); });
  await open({ keys: MODEL_KEYS, ask: at(closed) });
  for (const n of [1, 2, 3]) assert.equal((await send('POST', '/v1/messages', question({ model: 'claude-opus-5-5', max_tokens: 1_000 }))).status, 502, `${n}`);
  assert.deepEqual([asked.length, way.usd()], [3, 0]);
  // A name with two addresses, as the company's has: the error of both together does not say what failed.
  const both = (options, came) => { asked.push(options); return askPlain({ ...options, agent: false, host: 'two.example.com', port: closed, autoSelectFamily: true, lookup: (_, __, found) => found(null, [{ address: '127.0.0.1', family: 4 }, { address: '::1', family: 6 }]) }, came); };
  way.ask = both;
  assert.equal((await send('POST', '/v1/messages', question())).status, 502);
  assert.deepEqual([asked.length, way.usd()], [4, 0]);
});

test('a question that waits for its connection until it is given up costs nothing', async () => {
  // The name is never found.
  await open({ keys: MODEL_KEYS, ask: (options, came) => { asked.push(options); return askPlain({ ...options, agent: false, host: 'slow.example.com', lookup: () => {} }, came); } });
  const { body, headers } = question();
  const stop = new AbortController();
  const asking = fetch(`http://127.0.0.1:${way.port}/v1/messages`, { method: 'POST', body, headers, signal: stop.signal }).catch(() => 'given up');
  while (!asked.length) await new Promise((soon) => setTimeout(soon, 10));
  assert.ok(way.usd() > 0, 'until then it counts');
  stop.abort();
  assert.equal(await asking, 'given up');
  for (let i = 0; i < 100 && way.usd(); i++) await new Promise((soon) => setTimeout(soon, 10));
  assert.equal(way.usd(), 0);
});

test('a question that is given up after it began costs what it was asked with, and the longest answer', async () => {
  let gone;
  const left = new Promise((done) => { gone = done; });
  await open({ keys: MODEL_KEYS, ask: await company((response) => {
    response.once('close', gone).writeHead(200, { 'content-type': 'text/event-stream' });
    response.write(event({ type: 'message_start', message: { usage: { input_tokens: 10, output_tokens: 1 } } }));
  }) });
  const { body, headers } = question({ model: 'claude-opus-5-5', max_tokens: 1_000, stream: true, system: 'x'.repeat(20_000) });
  const stop = new AbortController();
  const answer = await fetch(`http://127.0.0.1:${way.port}/v1/messages`, { method: 'POST', body, headers, signal: stop.signal });
  await answer.body.getReader().read();
  stop.abort();
  await left;
  for (let i = 0; i < 100 && way.usd() > 0.021; i++) await new Promise((soon) => setTimeout(soon, 10));
  assert.ok(Math.abs(way.usd() - (10 * 4 + 1_000 * 20) / 1e6) < 1e-9, `${way.usd()}`);
});

test('the models never use up the money of the captions', async () => {
  await open({ keys: MODEL_KEYS, most_usd: 0.1, ask: await company((response) => response.destroy()) });
  const big = () => send('POST', '/v1/messages', question({ model: 'claude-opus-5-5', max_tokens: 1_000 }));
  const said = [];
  for (let i = 0; i < 6; i++) said.push((await big()).status);
  assert.deepEqual(said, [502, 502, 402, 402, 402, 402], 'broken off, each counts its two cents, up to the half of it');
  assert.ok(way.usd() <= 0.05);
  // Where models translate every line too they get more of it, and never all.
  await way.close();
  await open({ keys: MODEL_KEYS, most_usd: 0.1, models_part: WITH_TRANSLATORS, ask: await company((response) => response.destroy()) });
  said.length = 0;
  for (let i = 0; i < 6; i++) said.push((await big()).status);
  assert.deepEqual(said, [502, 502, 502, 402, 402, 402]);
  assert.ok(way.usd() <= 0.08);
  // The live ear and the second one go on.
  way.ask = at(far.port);
  assert.equal((await send('POST', '/v1/transcribe', clip())).status, 200);
  assert.equal((await speak((await lend()).json.api_key)).text, 'from far away');
});

test('a model without a known price, or an answer without an end, is not asked for', async () => {
  await open({ keys: MODEL_KEYS });
  for (const more of [{ model: 'claude-of-tomorrow' }, { model: '__proto__' }, { max_tokens: undefined }, { max_tokens: -1 }]) assert.equal((await send('POST', '/v1/messages', question(more))).status, 400, JSON.stringify(more));
  assert.equal((await send('POST', '/v1/messages', { ...question(), body: 'no JSON' })).status, 400);
  assert.equal((await send('POST', '/v1/messages/batches', question())).status >= 400, true);
  assert.equal(asked.length, 0);
});

test('without a key of its own the model stays a pretended one', async () => {
  near.answers([{ engine: 'claude-messages', writes: 'from this computer' }]);
  await open();
  assert.match((await send('POST', '/v1/messages', question())).text, /from this computer/);
  assert.equal(asked.length, 0);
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
  assert.deepEqual(hosts.sort(), ['api.anthropic.com', 'api.anthropic.com', 'api.groq.com', 'api.openai.com', 'api.openai.com', 'api.openai.com', 'api.soniox.com', 'stt-rt.soniox.com', 'sync.eu.assemblyai.com']);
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
  await assert.rejects(WayOut.start({ keys: { nobody: 'test' }, pretend: near.port, most_usd: 1 }), /no way out to nobody/);
  for (const most_usd of [undefined, 0, NaN]) await assert.rejects(WayOut.start({ keys: KEYS, pretend: near.port, most_usd }), /how much/);
});
