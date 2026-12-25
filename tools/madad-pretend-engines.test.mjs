// tools/madad-pretend-engines/: what the pretend engines answer, how they break, and what they remember.
//   node --test tools/madad-pretend-engines.test.mjs

import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { request as httpRequest } from 'node:http';
import { networkInterfaces, tmpdir } from 'node:os';
import { join } from 'node:path';
import { createInterface } from 'node:readline';
import { after, before, beforeEach, describe, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { clipOf, partsOf } from './madad-pretend-engines/read.mjs';
import { PretendEngines } from './madad-pretend-engines/server.mjs';

const KEY = 'pretend-key-0001';
const MAI = '/speechtotext/transcriptions:transcribe?api-version=2025-10-15';

/** A WAV clip, 16 kHz, one channel, whose highest sample is `loudest`. */
function wav(loudest, ms = 1000, extra = Buffer.alloc(0)) {
  const samples = Buffer.alloc((16 * ms) * 2);
  for (let i = 0; i < samples.length / 2; i++) samples.writeInt16LE(i % 40 < 20 ? loudest : -loudest, i * 2);
  const head = Buffer.alloc(36);
  head.write('RIFF', 0, 'latin1');
  head.writeUInt32LE(36 + extra.length + samples.length, 4);
  head.write('WAVEfmt ', 8, 'latin1');
  head.writeUInt32LE(16, 16);
  head.writeUInt16LE(1, 20);
  head.writeUInt16LE(1, 22);
  head.writeUInt32LE(16000, 24);
  head.writeUInt32LE(32000, 28);
  head.writeUInt16LE(2, 32);
  head.writeUInt16LE(16, 34);
  const data = Buffer.alloc(8);
  data.write('data', 0, 'latin1');
  data.writeUInt32LE(samples.length, 4);
  return Buffer.concat([head, extra, data, samples]);
}

/** The definition of Microsoft's page, with changes. */
const definition = (changes = {}, mode = {}) => ({
  locales: ['en'],
  enhancedMode: { enabled: true, model: 'MAI-Transcribe-2.5', modelOptions: { timestamps: 'word' }, ...mode },
  ...changes,
});

describe('the pretend engines', () => {
  /** @type {PretendEngines} */
  let engines;
  before(async () => { engines = await PretendEngines.start(); });
  after(() => engines.close());
  beforeEach(() => {
    engines.clear();
    engines.mend();
    engines.answers([]);
  });

  async function mai(sound, said = definition(), { key = KEY, path = MAI, signal } = {}) {
    const form = new FormData();
    if (sound) form.set('audio', new Blob([sound], { type: 'audio/wav' }), 'clip.wav');
    form.set('definition', typeof said === 'string' ? said : JSON.stringify(said));
    const answer = await fetch(engines.address + path, { method: 'POST', body: form, signal, headers: key ? { 'Ocp-Apim-Subscription-Key': key } : {} });
    return { status: answer.status, json: await answer.json() };
  }

  /** The program's own addresses, as a test in another language uses them. */
  async function own(method, path, body) {
    const answer = await fetch(`${engines.address}/_pretend/${path}`, { method, body: body === undefined ? undefined : JSON.stringify(body) });
    return { status: answer.status, json: await answer.json() };
  }

  describe('Azure MAI', () => {
    test('gives the words of the clip\'s row in Microsoft\'s shape, with its odd sides', async () => {
      engines.answers([{ clip: 7, text: 'The price is 9,000 riyals.' }]);
      const { status, json } = await mai(wav(7, 2000));
      assert.equal(status, 200);
      assert.deepEqual(Object.keys(json), ['durationMilliseconds', 'combinedPhrases', 'phrases']);
      assert.equal(json.durationMilliseconds, 2000);
      assert.deepEqual(json.combinedPhrases, [{ text: 'The price is 9,000 riyals.' }]);
      const [phrase] = json.phrases;
      assert.deepEqual([phrase.text, phrase.locale, phrase.confidence], ['The price is 9,000 riyals.', 'en', 0]);
      assert.deepEqual(phrase.words.map((word) => word.text), ['the', 'price', 'is', '9,000', 'riyals.']);
      for (const word of phrase.words) assert.deepEqual(Object.keys(word), ['text', 'offsetMilliseconds', 'durationMilliseconds']);
      let end = 0;
      for (const word of phrase.words) {
        assert.ok(word.offsetMilliseconds >= end && word.durationMilliseconds > 0);
        end = word.offsetMilliseconds + word.durationMilliseconds;
      }
      assert.ok(end <= 2000);
    });

    test('keeps the words, times and confidence a row names, and gives a phrase for each language', async () => {
      const words = [{ text: 'نعم', start_ms: 100, end_ms: 400 }];
      engines.answers([{ phrases: [{ text: 'نعم', locale: 'ar', confidence: 0.4, words }, { text: 'okay', locale: 'en' }] }]);
      const { json } = await mai(wav(1), definition({ locales: undefined }));
      assert.deepEqual(json.combinedPhrases, [{ text: 'نعم okay' }]);
      assert.deepEqual(json.phrases[0], {
        offsetMilliseconds: 100, durationMilliseconds: 300, text: 'نعم', words: [{ text: 'نعم', offsetMilliseconds: 100, durationMilliseconds: 300 }], locale: 'ar', confidence: 0.4,
      });
      assert.equal(json.phrases[1].locale, 'en');
    });

    test('gives words only when enhancedMode asks for them', async () => {
      engines.answers([{ text: 'hello there' }]);
      const kinds = async (said) => Object.keys((await mai(wav(1), said)).json.phrases[0]);
      assert.deepEqual(await kinds(definition({}, { modelOptions: { timestamps: 'segment' } })), ['offsetMilliseconds', 'durationMilliseconds', 'text', 'locale', 'confidence']);
      const none = ['text', 'locale', 'confidence'];
      assert.deepEqual(await kinds(definition({}, { modelOptions: undefined })), none);
      assert.deepEqual(await kinds(definition({ modelOptions: { timestamps: 'word' } }, { modelOptions: undefined })), none, 'options beside enhancedMode are ignored');
    });

    test('answers a clip without speech with empty lists', async () => {
      engines.answers([{ text: '' }]);
      assert.deepEqual((await mai(wav(0))).json, { durationMilliseconds: 1000, combinedPhrases: [], phrases: [] });
    });

    test('refuses what the real one does not take', async () => {
      engines.answers([{ text: 'hello' }]);
      const refused = async (...args) => {
        const { status, json } = await mai(...args);
        return [status, json.innerError?.code ?? json.code];
      };
      assert.deepEqual(await refused(wav(1), definition(), { key: null }), [401, 'Unauthorized']);
      assert.deepEqual(await refused(wav(1), definition(), { path: MAI.split('?')[0] }), [400, 'InvalidParameterValue']);
      assert.deepEqual(await refused(wav(1), '{"locales": ["en"'), [400, 'InvalidRequestBodyFormat']);
      assert.deepEqual(await refused(wav(1), definition({}, { model: 'MAI-Transcribe-9' })), [400, 'InvalidModel']);
      assert.deepEqual(await refused(wav(1), definition({ enhancedMode: undefined })), [400, 'InvalidModel']);
      assert.deepEqual(await refused(wav(1), definition({ locales: ['ar', 'en'] })), [400, 'InvalidLocale']);
      assert.deepEqual(await refused(wav(1), definition({ locales: ['ar-AE'] })), [400, 'InvalidLocale']);
      assert.deepEqual(await refused(null), [400, 'EmptyAudioFile']);
      assert.deepEqual(await refused(wav(1).subarray(44)), [400, 'InvalidAudioFormat'], 'raw samples without a file header');
    });
  });

  describe('the answers', () => {
    test('the first row that fits wins: by engine, clip, language and length', async () => {
      const sound = wav(9, 500);
      engines.answers([
        { clip: 3, longer_than_ms: 3000, text: 'the longer piece' },
        { clip: 3, lang: 'ur', text: 'urdu' },
        { clip: 3, engine: 'azure-mai', text: 'three' },
        { clip: clipOf(sound).sha256, text: 'by its sound' },
        { text: 'any other' },
      ]);
      const heard = async (clip, locale = 'en') => (await mai(clip, definition({ locales: [locale] }))).json.combinedPhrases[0].text;
      assert.equal(await heard(wav(3)), 'three');
      assert.equal(await heard(wav(3, 3100)), 'the longer piece');
      assert.equal(await heard(wav(3), 'ur'), 'urdu');
      assert.equal(await heard(wav(9, 500, Buffer.from('LIST\x04\0\0\0abcd', 'latin1'))), 'by its sound', 'another header, the same sound');
      assert.equal(await heard(wav(8)), 'any other');
    });

    test('a clip without a row is an error, never silence', async () => {
      engines.answers([{ clip: 1, text: 'one' }]);
      const { status, json } = await mai(wav(2));
      assert.equal(status, 500);
      assert.match(json.error, /no row fits this clip for azure-mai: \{"loudest":2,"ms":1000,/);
    });

    test('an answer takes the time its row says', async () => {
      engines.answers([{ text: 'late', after_ms: 80 }]);
      const start = performance.now();
      assert.equal((await mai(wav(1))).status, 200);
      assert.ok(performance.now() - start >= 79);
    });

    test('a mistake in the table is said at once', () => {
      assert.throws(() => engines.answers([{ text: 'a', conf: 1 }]), /row 1 has "conf"/);
      assert.throws(() => engines.answers([{ clip: 1 }]), /row 1 has no text/);
      assert.throws(() => engines.answers([{ text: 'a', engine: 'azure' }]), /no engine azure; there are azure-mai/);
      assert.throws(() => engines.answers({ text: 'a' }), /a list of rows/);
    });
  });

  describe('the fault "slow"', () => {
    beforeEach(() => engines.answers([{ text: 'hello' }]));

    test('is 5 seconds when no number is given, and a driver that gives up sooner is seen leaving', async () => {
      assert.deepEqual(engines.fail('azure-mai', 'slow'), { engine: 'azure-mai', fault: 'slow', ms: 5000 });
      const start = performance.now();
      await assert.rejects(mai(wav(1), definition(), { signal: AbortSignal.timeout(150) }), { name: 'TimeoutError' });
      assert.ok(performance.now() - start < 2000);
      const [kept] = engines.requests();
      while (!kept.hung_up) await new Promise((done) => { setTimeout(done, 5); });
      assert.deepEqual([kept.fault, kept.status, kept.hung_up], ['slow', null, true]);
    });

    test('gives the right answer late, for as many requests as asked, then the engine is whole', async () => {
      engines.fail('azure-mai', 'slow', { ms: 120, times: 1 });
      const start = performance.now();
      assert.equal((await mai(wav(1))).json.phrases[0].text, 'hello');
      assert.ok(performance.now() - start >= 119);
      await mai(wav(1));
      assert.deepEqual(engines.requests().map(({ fault, status, hung_up }) => [fault, status, hung_up]), [['slow', 200, false], [null, 200, false]]);
      engines.fail('azure-mai', 'slow');
      engines.mend('azure-mai');
      await mai(wav(1));
      assert.equal(engines.requests().at(-1).fault, null);
    });

    test('a fault or an engine that is not there is said', () => {
      assert.throws(() => engines.fail('azure-mai', 'sloow'), /no fault sloow; there are slow/);
      assert.throws(() => engines.fail('nobody', 'slow'), /no engine nobody/);
      assert.throws(() => engines.fail('azure-mai', 'slow', { ms: -1 }), /ms is a number from 0/);
    });
  });

  describe('the requests', () => {
    test('are kept whole: address, headers, every part and the sound to the last byte', async () => {
      engines.answers([{ text: 'hello' }]);
      const sound = wav(5, 700);
      const said = definition({ phraseList: { phrases: ['Farah Khan'] } });
      await mai(sound, said);
      await mai(wav(6), said, { key: null });
      const [first, second] = engines.requests({ engine: 'azure-mai' });
      assert.deepEqual([first.n, first.method, first.path, first.status, first.headers['ocp-apim-subscription-key']], [1, 'POST', MAI, 200, KEY]);
      assert.deepEqual([first.clip.loudest, first.clip.ms], [5, 700]);
      const audio = first.parts.find((part) => part.name === 'audio');
      assert.deepEqual([audio.filename, audio.mime], ['clip.wav', 'audio/wav']);
      assert.ok(audio.body.equals(sound));
      assert.deepEqual(JSON.parse(first.parts.find((part) => part.name === 'definition').body), JSON.parse(JSON.stringify(said)));
      assert.deepEqual([second.n, second.status, second.clip], [2, 401, null], 'a refused one is kept too');
    });

    test('a marker is found wherever it left the house, and only there', async () => {
      engines.answers([{ text: 'hello' }]);
      const marker = 'علامة-7731';
      await mai(wav(1), definition({ phraseList: { phrases: [marker] } }));
      await mai(wav(1), JSON.stringify(definition({ phraseList: { phrases: [marker] } })).replace(/[^\0-\x7f]/g, (c) => `\\u${c.charCodeAt(0).toString(16).padStart(4, '0')}`));
      await mai(wav(1), definition(), { path: `${MAI}&title=${encodeURIComponent(marker)}` });
      await mai(wav(1), definition(), { key: 'marker-in-a-header' });
      await mai(wav(1));
      await fetch(`${engines.address}/v1/nobody-lives-here`, { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify({ deep: [{ note: marker }] }) });
      assert.deepEqual(engines.holding(marker).map((request) => request.n), [1, 2, 3, 6]);
      assert.deepEqual(engines.holding(marker, { engine: 'azure-mai' }).map((request) => request.n), [1, 2, 3]);
      assert.deepEqual(engines.holding('marker-in-a-header').map((request) => request.n), [4]);
      assert.deepEqual(engines.holding('nothing like it'), []);
      assert.deepEqual([engines.requests().at(-1).engine, engines.requests().at(-1).status], [null, 404], 'a request to no engine is kept too');
    });
  });

  test('a test in another language does all of this over the same address', async () => {
    assert.equal((await own('PUT', 'answers', [{ clip: 4, text: 'four' }])).status, 200);
    assert.equal((await own('PUT', 'fault', { engine: 'azure-mai', fault: 'slow', ms: 1, times: 1 })).status, 200);
    await mai(wav(4));
    const { json: [kept] } = await own('GET', 'requests?engine=azure-mai');
    assert.deepEqual([kept.n, kept.fault, kept.status, kept.clip.loudest], [1, 'slow', 200, 4]);
    assert.ok(Buffer.from(kept.parts.find((part) => part.name === 'audio').base64, 'base64').equals(wav(4)));
    assert.equal(JSON.parse(kept.parts.find((part) => part.name === 'definition').text).enhancedMode.model, 'MAI-Transcribe-2.5');
    assert.equal((await own('POST', 'holding', { text: 'MAI-Transcribe' })).json.length, 1);
    assert.equal((await own('DELETE', 'fault')).status, 200);
    await own('DELETE', 'requests');
    assert.deepEqual((await own('GET', 'requests')).json, [], 'its own addresses are not among the requests');
    for (const [method, path, body] of [['PUT', 'answers', { text: 'a' }], ['PUT', 'fault', { engine: 'azure-mai', fault: 'x' }], ['POST', 'holding', {}], ['GET', 'nothing']]) {
      const { status, json } = await own(method, path, body);
      assert.equal(status, 400);
      assert.equal(typeof json.error, 'string');
    }
  });

  test('only programs on this computer reach it, and no web page', async () => {
    const ask = (host, headers) => new Promise((done) => {
      httpRequest({ host, port: engines.port, path: '/_pretend/requests', headers, timeout: 500 }, (answer) => { answer.resume(); done(answer.statusCode); })
        .on('timeout', function late() { this.destroy(); }).on('error', () => done('no connection')).end();
    });
    assert.equal(await ask('127.0.0.1', {}), 200);
    assert.equal(await ask('127.0.0.1', { origin: 'https://example.com' }), 403);
    assert.equal(await ask('127.0.0.1', { host: `example.com:${engines.port}` }), 403);
    const outside = Object.values(networkInterfaces()).flat().find((one) => one.family === 'IPv4' && !one.internal);
    if (outside) assert.equal(await ask(outside.address, {}), 'no connection');
  });
});

test('a multipart body is read part by part, and a broken one is none', () => {
  const body = Buffer.from('--b\r\nContent-Disposition: form-data; name="a"\r\n\r\none\r\n\r\ntwo\r\n--b\r\nContent-Disposition: form-data; name="f"; filename="x.wav"\r\nContent-Type: audio/wav\r\n\r\n\0\x01\r\n--b--\r\n', 'latin1');
  assert.deepEqual(partsOf('multipart/form-data; boundary="b"', body).map(({ body: bytes, ...part }) => ({ ...part, body: bytes.toString('latin1') })), [
    { name: 'a', filename: null, mime: null, body: 'one\r\n\r\ntwo' },
    { name: 'f', filename: 'x.wav', mime: 'audio/wav', body: '\0\x01' },
  ]);
  assert.equal(partsOf('multipart/form-data; boundary=b', body.subarray(0, -12)), null);
  assert.equal(partsOf('application/json', Buffer.from('{}')), null);
});

describe('the command', () => {
  const cli = fileURLToPath(new URL('./madad-pretend-engines/cli.mjs', import.meta.url));

  test('starts with its table and a broken engine, says where it is, and stops when told', async () => {
    const folder = mkdtempSync(join(tmpdir(), 'pretend-engines-'));
    const table = join(folder, 'answers.json');
    writeFileSync(table, JSON.stringify([{ text: 'from a file' }]));
    const run = spawn(process.execPath, [cli, '--answers', table, '--fail', 'azure-mai=slow:30'], { stdio: ['ignore', 'pipe', 'inherit'] });
    try {
      const [line] = await once(createInterface({ input: run.stdout }), 'line');
      const { ready, port, address } = JSON.parse(line);
      assert.deepEqual([ready, address], [true, `http://127.0.0.1:${port}`]);
      const form = new FormData();
      form.set('definition', JSON.stringify(definition()));
      form.set('audio', new Blob([wav(1)]), 'a.wav');
      const answer = await fetch(address + MAI, { method: 'POST', body: form, headers: { 'ocp-apim-subscription-key': KEY } });
      assert.equal((await answer.json()).phrases[0].text, 'from a file');
      assert.equal((await (await fetch(`${address}/_pretend/requests`)).json())[0].fault, 'slow');
    } finally {
      run.kill('SIGTERM');
      if (run.exitCode === null) await once(run, 'exit');
      rmSync(folder, { recursive: true });
    }
    assert.equal(run.exitCode, 0);
  });

  test('says a wrong option in one line and does not start', async () => {
    for (const [args, said] of [[['--fail', 'azure-mai=gone'], /there is no fault gone/], [['--port', 'x'], /--port is a number/], [['--answers', '/no/such/file'], /no such file/i]]) {
      const run = spawn(process.execPath, [cli, ...args], { stdio: ['ignore', 'ignore', 'pipe'] });
      let error = '';
      run.stderr.on('data', (piece) => { error += piece; });
      const [code] = await once(run, 'close');
      assert.equal(code, 2);
      assert.match(error, said);
    }
  });
});
