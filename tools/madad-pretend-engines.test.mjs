// tools/madad-pretend-engines/: what the pretend engines answer, how they break, and what they remember.
//   node --test tools/madad-pretend-engines.test.mjs

import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { randomUUID } from 'node:crypto';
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
    return { status: answer.status, headers: answer.headers, json: await answer.json() };
  }

  /** As a driver should send it: the config before the sound, and the sound as raw samples. */
  async function assemblyai(sound, config = {}, { key = KEY, model = 'universal-3-6-pro', mime = 'audio/pcm', signal } = {}) {
    const form = new FormData();
    if (config !== null) form.set('config', new Blob([typeof config === 'string' ? config : JSON.stringify({ language_codes: ['en'], timestamps: true, ...(mime === 'audio/pcm' && { sample_rate: 16000, channels: 1 }), ...config })], { type: 'application/json' }));
    if (sound) form.set('audio', new Blob([sound], { type: mime }), 'clip');
    const answer = await fetch(`${engines.address}/v1/transcribe`, { method: 'POST', body: form, signal, headers: { ...(key && { Authorization: key }), ...(model && { 'X-AAI-Model': model }) } });
    return { status: answer.status, type: answer.headers.get('content-type'), headers: answer.headers, json: await answer.json() };
  }
  const pcm = (...args) => wav(...args).subarray(44);

  /** Asks, and leaves as soon as the request is there: a driver whose patience ends before the answer. */
  async function askAndLeave(ask) {
    const waited = async (until) => { while (!until()) await new Promise((done) => { setTimeout(done, 5); }); };
    const [patience, before] = [new AbortController(), engines.requests().length];
    const left = assert.rejects(ask({ signal: patience.signal }), { name: 'AbortError' });
    await waited(() => engines.requests().length > before);
    patience.abort();
    await left;
    await waited(() => engines.requests().at(-1).hung_up);
  }

  /** A form of text fields, each once or as a list, and the sound in `file`. */
  async function form(path, headers, sound, fields, signal) {
    const sent = new FormData();
    for (const [name, value] of Object.entries(fields)) for (const one of [value].flat()) if (one !== undefined) sent.append(name, one);
    if (sound) sent.set('file', new Blob([sound], { type: 'audio/wav' }), 'clip.wav');
    const answer = await fetch(engines.address + path, { method: 'POST', body: sent, headers, signal });
    return { status: answer.status, headers: answer.headers, json: await answer.json() };
  }
  const scribe = (sound, fields = {}, { key = KEY, path = '/v1/speech-to-text', signal } = {}) => form(path, key ? { 'xi-api-key': key } : {}, sound, { model_id: 'scribe_v3', language_code: 'en', tag_audio_events: 'false', ...fields }, signal);
  /** One Idempotency-Key for each clip, as a driver should send it. */
  const sada = (sound, fields = {}, { key = KEY, once = randomUUID(), signal } = {}) => form('/v1/speech-to-text/sync', { ...(key && { Authorization: `Bearer ${key}` }), ...(once && { 'Idempotency-Key': once }) }, sound, { language: 'en', numbers_as_digits: 'false', ...fields }, signal);
  const munsit = (sound, fields = {}, { key = KEY, signal } = {}) => form('/api/v1/audio/transcribe', key ? { 'x-api-key': key } : {}, sound, { model: 'munsit', return_confidence: 'true', ...fields }, signal);
  const groq = (sound, fields = {}, { key = KEY, signal } = {}) => form('/openai/v1/audio/transcriptions', key ? { Authorization: `Bearer ${key}` } : {}, sound, { model: 'whisper-large-v3', language: 'en', response_format: 'verbose_json', 'timestamp_granularities[]': ['word', 'segment'], ...fields }, signal);
  const openai = (sound, fields = {}, { key = `Bearer ${KEY}`, signal } = {}) => form('/v1/audio/transcriptions', key ? { Authorization: key } : {}, sound, { model: 'gpt-transcribe', 'languages[]': 'en', 'include[]': 'logprobs', ...fields }, signal);

  /** The judge's question: the sentence with its gap, and the two readings. */
  const question = (a, b) => `Two programs wrote different words at one place.\nSentence: "the price is ___"  A: "${a}"  B: "${b}"\nAnswer as JSON.`;
  const JSON_ONLY = { responseFormat: { text: { mimeType: 'APPLICATION_JSON', schema: { type: 'object' } } }, thinkingConfig: { thinkingLevel: 'low' } };
  async function gemini(sound, { ask = question('seven', 'nine'), config = JSON_ONLY, store = false, data, model = 'gemini-3.8-flash', mime = 'audio/wav', key = KEY, signal } = {}) {
    const body = { contents: [{ role: 'user', parts: [{ inlineData: { mimeType: mime, data: data ?? sound.toString('base64') } }, { text: ask }] }], generationConfig: config, store };
    const answer = await fetch(`${engines.address}/v1beta/models/${model}:generateContent`, { method: 'POST', body: JSON.stringify(body), signal, headers: { 'content-type': 'application/json', ...(key && { 'x-goog-api-key': key }) } });
    return { status: answer.status, headers: answer.headers, json: await answer.json() };
  }
  const HELD = { type: 'json_schema', name: 'heard', strict: true, schema: { type: 'object', properties: { answer: { type: 'string', enum: ['A', 'B', 'other'] }, words: { type: 'string' } }, required: ['answer', 'words'], additionalProperties: false } };
  async function astra(sound, { ask = question('seven', 'nine'), format = HELD, effort = 'low', store = false, url, file_id, key = KEY, model = 'gpt-6.3-astra', signal } = {}) {
    const body = { model, store, reasoning: { effort }, text: { format }, input: [{ role: 'user', content: [{ type: 'input_audio', file_id, audio_url: sound ? url ?? `data:audio/wav;base64,${sound.toString('base64')}` : undefined }, { type: 'input_text', text: ask }] }] };
    return call('POST', '/v1/responses', body, { key, signal });
  }
  /** Any address with the key behind the word Bearer; `json` is null for an answer without a body. */
  async function call(method, path, body, { key = KEY, signal } = {}) {
    const answer = await fetch(engines.address + path, { method, signal, body: body && JSON.stringify(body), headers: { ...(body && { 'content-type': 'application/json' }), ...(key && { Authorization: `Bearer ${key}` }) } });
    const text = await answer.text();
    return { status: answer.status, headers: answer.headers, json: text ? JSON.parse(text) : null };
  }
  const written = (json) => json.candidates[0].content.parts?.[0].text ?? '';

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
      assert.deepEqual(json.combinedPhrases, [{ text: 'نعم\nokay' }]);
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
      assert.deepEqual(await refused(Buffer.concat([Buffer.from([0x1a, 0x45, 0xdf, 0xa3]), wav(1)])), [400, 'InvalidAudioFormat'], 'WebM');
      assert.deepEqual(await refused(wav(1), definition(), { path: MAI.replace('2025-10-15', 'banana') }), [400, 'InvalidParameterValue']);
      assert.deepEqual(await refused(wav(1), definition({ locales: ['xx'] })), [400, 'InvalidLocale']);
      assert.deepEqual(await refused(wav(1), definition({}, { modelOptions: { timestamps: 'words' } })), [400, 'InvalidParameterValue']);
      const names = (count) => ({ phrases: Array(count).fill('Khan') });
      assert.deepEqual(await refused(wav(1), definition({ phraseList: ['Khan'] })), [400, 'InvalidParameterValue'], 'a bare list');
      assert.deepEqual(await refused(wav(1), definition({ phraseList: names(10_001) })), [400, 'InvalidParameterValue']);
      const older = { model: 'MAI-Transcribe-2' };
      assert.deepEqual(await refused(wav(1), definition({ phraseList: names(201) }, older)), [400, 'InvalidParameterValue']);
      assert.deepEqual(await refused(wav(1), definition({ locales: ['hr'] }, older)), [400, 'InvalidLocale'], 'only 2.5 hears Croatian');
      assert.equal((await mai(wav(1), definition({ phraseList: names(201), locales: ['hr'] }))).status, 200);
    });

    test('writes a swear word as asterisks unless the request says None', async () => {
      engines.answers([{ text: 'Damn, okay' }]);
      const words = async (changes) => { const [phrase] = (await mai(wav(1), definition(changes))).json.phrases; return [phrase.text, phrase.words[0].text]; };
      assert.deepEqual(await words({}), ['****, okay', '****,']);
      assert.deepEqual(await words({ profanityFilterMode: 'None' }), ['Damn, okay', 'damn,']);
    });
  });

  describe('AssemblyAI Sync', () => {
    test('gives text, words with times and confidence, for raw samples as for a WAV file', async () => {
      engines.answers([{ clip: 7, text: 'Hi, the price is 9,000 riyals.', confidence: 0.87 }]);
      for (const [sound, mime] of [[pcm(7, 2000), 'audio/pcm'], [wav(7, 2000), 'audio/wav']]) {
        const { status, json } = await assemblyai(sound, {}, { mime });
        assert.equal(status, 200);
        assert.deepEqual(Object.keys(json), ['text', 'words', 'confidence', 'audio_duration_ms', 'session_id', 'request_time_ms']);
        assert.deepEqual([json.text, json.confidence, json.audio_duration_ms], ['Hi, the price is 9,000 riyals.', 0.87, 2000]);
        assert.deepEqual(json.words.map((word) => word.text), ['Hi', 'the', 'price', 'is', '9,000', 'riyals'], 'without the comma and the full stop');
        for (const word of json.words) assert.deepEqual(Object.keys(word), ['text', 'start', 'end', 'confidence']);
      }
      const [first, second] = engines.requests();
      assert.equal(first.clip.sha256, second.clip.sha256, 'one sound, one name');
    });

    test('its odd sides: words without times unless asked, a word it cannot place, a clip without speech', async () => {
      engines.answers([{ clip: 1, text: 'yes okay', words: [{ text: 'yes', start_ms: 10, end_ms: 90, confidence: 0.4 }, { text: 'okay' }] }, { clip: 2, text: '' }]);
      assert.deepEqual((await assemblyai(pcm(1))).json.words, [{ text: 'yes', start: 10, end: 90, confidence: 0.4 }, { text: 'okay', confidence: 0.9 }]);
      assert.deepEqual((await assemblyai(pcm(1), { timestamps: undefined })).json.words, [{ text: 'yes', confidence: 0.4 }, { text: 'okay', confidence: 0.9 }]);
      const { text, words, confidence } = (await assemblyai(pcm(2))).json;
      assert.deepEqual([text, words, confidence], ['', [], 0]);
    });

    test('refuses what the real one does not take, as problem+json', async () => {
      engines.answers([{ text: 'hello' }]);
      const refused = async (...args) => {
        const { status, type, json } = await assemblyai(...args);
        assert.equal(type, 'application/problem+json');
        assert.deepEqual([Object.keys(json), json.status], [['status', 'title', 'detail'], status]);
        return [status, json.title];
      };
      assert.deepEqual(await refused(pcm(1), {}, { key: null }), [401, 'Unauthorized']);
      assert.deepEqual(await refused(pcm(1), {}, { model: null }), [400, 'Bad Request']);
      assert.deepEqual(await refused(null), [400, 'Bad Request']);
      assert.deepEqual(await refused(pcm(1), '{'), [400, 'Bad Request']);
      assert.deepEqual(await refused(pcm(1), { language_codes: ['ar', 'xx'] }), [400, 'Bad Request']);
      for (const keyterms_prompt of [Array(101).fill('Khan'), 'Khan', [7], null]) assert.deepEqual(await refused(pcm(1), { keyterms_prompt }), [400, 'Bad Request']);
      for (const wrong of [{ sample_rate: '16000' }, { channels: 0 }, { timestamps: 'yes' }, { language_codes: [7] }]) assert.deepEqual(await refused(pcm(1), wrong), [400, 'Bad Request']);
      assert.deepEqual(await refused(pcm(1), { channels: undefined }), [400, 'Bad Audio']);
      assert.deepEqual(await refused(pcm(1).subarray(1)), [400, 'Bad Audio']);
      assert.deepEqual(await refused(pcm(1), {}, { mime: 'audio/wav' }), [400, 'Bad Audio']);
      assert.deepEqual(await refused(pcm(1), { sample_rate: 12345 }), [415, 'Unsupported Media Type']);
      assert.deepEqual(await refused(pcm(1), {}, { mime: 'audio/x-other' }), [415, 'Unsupported Media Type']);
      assert.deepEqual(await refused(pcm(1, 79)), [400, 'Audio Too Short']);
      assert.equal((await assemblyai(pcm(1, 80))).status, 200);
    });

    test('opens a connection without a key, before the first clip', async () => {
      const answer = await fetch(`${engines.address}/v1/warm`);
      assert.deepEqual([answer.status, await answer.json()], [200, { warm: 'toasty' }]);
      assert.deepEqual(engines.requests().map(({ engine, status }) => [engine, status]), [['assemblyai-sync', 200]]);
    });
  });

  describe('ElevenLabs Scribe v3', () => {
    test('gives the words with the spaces between them, in seconds, and how sure it is as a logarithm', async () => {
      engines.answers([{ clip: 1, text: 'nine thousand.', words: [{ text: 'nine', start_ms: 120, end_ms: 480, confidence: 0.5 }, { text: 'thousand.', start_ms: 500, end_ms: 900 }] }]);
      const { status, json } = await scribe(wav(1, 2000));
      assert.equal(status, 200);
      assert.deepEqual([json.text, json.language_code, json.audio_duration_secs], ['nine thousand.', 'en', 2]);
      assert.deepEqual(json.words.map(({ text, type, start, end }) => [text, type, start, end]), [['nine', 'word', 0.12, 0.48], [' ', 'spacing', 0.48, 0.5], ['thousand.', 'word', 0.5, 0.9]]);
      assert.ok(Math.abs(Math.exp(json.words[0].logprob) - 0.5) < 1e-9);
      const raw = await scribe(pcm(1, 2000), { file_format: 'pcm_s16le_16', timestamps_granularity: 'none' });
      assert.deepEqual(Object.keys(raw.json.words[0]), ['text', 'type', 'logprob', 'speaker_id'], 'no times when none are asked for');
    });

    test('its odd sides: noises as text unless told not to, no number for "not sure at all", an id that may be missing', async () => {
      engines.answers([{ clip: 1, text: 'hello', confidence: 0 }, { clip: 2, text: '' }, { clip: 3, text: 'hello', locale: 'eng', id: null }]);
      const noisy = async (clip) => { const { json } = await scribe(wav(clip), { tag_audio_events: undefined }); return [json.text, json.words.map((word) => word.type)]; };
      assert.deepEqual(await noisy(1), ['(noise) hello', ['audio_event', 'spacing', 'word']]);
      assert.deepEqual(await noisy(2), ['(noise)', ['audio_event']], 'a clip without speech is not empty then');
      assert.equal((await scribe(wav(1))).json.words[0].logprob, -100);
      const { json } = await scribe(wav(3));
      assert.deepEqual([json.transcription_id, json.language_code], [null, 'eng']);
      assert.equal(engines.copies().at(-1).deleted, false, 'the copy is there all the same');
    });

    test('an answer cut near its end still tells the id, one cut in the middle does not', async () => {
      engines.answers([{ text: 'hello' }]);
      const cut = async (options) => {
        engines.fail('scribe-v3', 'broken', options);
        const form = new FormData();
        for (const [name, value] of [['model_id', 'scribe_v3'], ['file', new Blob([wav(1)])]]) form.set(name, value);
        const text = await (await fetch(`${engines.address}/v1/speech-to-text`, { method: 'POST', body: form, headers: { 'xi-api-key': KEY } })).text();
        assert.throws(() => JSON.parse(text), SyntaxError);
        return text.includes(engines.copies().at(-1).id);
      };
      assert.deepEqual([await cut(), await cut({ missing: 1 })], [false, true]);
      assert.throws(() => engines.fail('scribe-v3', 'broken', { missing: 0 }), /missing is a whole number above 0/);
      assert.throws(() => engines.fail('scribe-v3', 'slow', { missing: 5 }), /for the faults gone, broken and stalls/);
    });

    test('keeps the transcript until it is deleted, also when the driver had left before the answer', async () => {
      engines.answers([{ text: 'hello' }]);
      const { transcription_id: id } = (await scribe(wav(1))).json;
      engines.fail('scribe-v3', 'slow', { ms: 5000, times: 1 });
      await askAndLeave((options) => scribe(wav(2), {}, options));
      const erase = async (one) => (await fetch(`${engines.address}/v1/speech-to-text/transcripts/${one}`, { method: 'DELETE', headers: { 'xi-api-key': KEY } })).status;
      assert.deepEqual([await erase(id), await erase(id), await erase('unknown')], [200, 404, 404]);
      const copies = engines.copies({ engine: 'scribe-v3' });
      assert.deepEqual(copies.map(({ kind, request, deleted }) => [kind, request, deleted]), [['transcript', 1, true], ['transcript', 2, false]], 'the second one is still there');
      assert.equal(await erase(copies[1].id), 200, 'its id was never told, but it is known here');
    });

    test('refuses what the real one does not take', async () => {
      engines.answers([{ text: 'hello' }]);
      const code = async (...args) => {
        const { status, json } = await scribe(...args);
        return [status, json.detail.code ?? json.detail[0].loc.join('.')];
      };
      assert.deepEqual(await code(wav(1), {}, { key: null }), [401, 'invalid_api_key']);
      assert.deepEqual(await code(wav(1), { model_id: undefined }), [422, 'body.model_id']);
      for (const [sound, fields, path] of [
        [null, {}], [wav(1), { model_id: 'scribe_v2' }], [wav(1), { language_code: 'english' }], [pcm(1), {}], [wav(1, 99), {}],
        [wav(1), { keyterms: '["Khan","Zong"]' }], [wav(1), { secondary_language_codes: '["ar"]' }], [wav(1), { language_code: 'xx' }],
        [wav(1), { keyterms: 'one two three four five six' }], [wav(1), { keyterms: ['Khan', 'a<b'] }], [wav(1), {}, '/v1/speech-to-text?enable_logging=false'],
      ]) assert.deepEqual(await code(sound, fields, { path }), [400, 'invalid_parameters']);
      for (const [name, value] of [['numbers_format', 'banana'], ['diarize', 'maybe'], ['file_format', 'pcm'], ['timestamps_granularity', 'words'], ['tag_audio_events', 'no']]) {
        assert.deepEqual(await code(wav(1), { [name]: value }), [422, `body.${name}`]);
      }
      assert.equal((await scribe(wav(1), { keyterms: ['Khan', 'Zong 4G'], secondary_language_codes: ['ar'], numbers_format: 'words' })).status, 200);
    });
  });

  describe('OpenAI gpt-transcribe', () => {
    test('gives the text, the language, and logprobs for pieces of words; no word and no time', async () => {
      engines.answers([{ clip: 1, text: 'سبعة آلاف', words: [{ text: 'سبعة', confidence: 0.5 }, { text: 'آلاف' }], locale: 'ar' }, { clip: 2, text: '' }]);
      const { status, json } = await openai(wav(1));
      assert.equal(status, 200);
      assert.deepEqual(Object.keys(json), ['text', 'languages', 'logprobs', 'usage']);
      assert.deepEqual([json.text, json.languages], ['سبعة آلاف', [{ code: 'ar' }]]);
      assert.equal(json.logprobs.map((piece) => piece.token).join(''), json.text);
      assert.equal(Buffer.from(json.logprobs.flatMap((piece) => piece.bytes)).toString(), json.text);
      assert.ok(json.logprobs.length > 2 && json.logprobs[0].logprob === Math.log(0.5));
      assert.ok(!Object.hasOwn((await openai(wav(1), { 'include[]': undefined })).json, 'logprobs'));
      const silence = (await openai(wav(2))).json;
      assert.deepEqual([silence.text, silence.languages, silence.logprobs], ['', [], []]);
    });

    test('refuses what the real one does not take', async () => {
      engines.answers([{ text: 'hello' }]);
      const about = async (...args) => {
        const { status, json } = await openai(...args);
        assert.deepEqual(Object.keys(json.error), ['message', 'type', 'param', 'code']);
        return [status, json.error.param];
      };
      for (const key of [null, KEY]) assert.deepEqual(await about(wav(1), {}, { key }), [401, null], 'the key goes behind the word Bearer');
      assert.deepEqual(await about(null), [400, 'file']);
      assert.deepEqual(await about(pcm(1)), [400, 'file'], 'raw samples are no file');
      assert.deepEqual(await about(wav(1), { model: 'whisper-1' }), [404, 'model']);
      assert.deepEqual(await about(wav(1), { response_format: 'verbose_json' }), [400, 'response_format']);
      assert.deepEqual(await about(wav(1), { language: 'en' }), [400, 'languages']);
      assert.deepEqual(await about(wav(1), { 'languages[]': ['ar', 'ar-AE'] }), [400, 'languages']);
      assert.deepEqual(await about(wav(1), { 'languages[]': 'zz' }), [400, 'languages'], 'the form of a code, but no language');
      assert.deepEqual(await about(wav(1), { 'keywords[]': ['Khan', 'a\nb'] }), [400, 'keywords']);
      assert.deepEqual(await about(null, { file: new File([wav(1)], 'clip') }), [400, 'file'], 'a file name without an ending');
      assert.equal((await openai(Buffer.concat([wav(1), Buffer.alloc(25 * 1024 * 1024)]))).status, 413);
    });
  });

  describe('Gemini 3.8 Flash, the judge', () => {
    test('names the reading that has the words it hears, also when the readings change places', async () => {
      engines.answers([{ clip: 1, text: 'the price is nine', hears: 'Nine' }, { clip: 2, hears: 'eight' }]);
      const { status, json } = await gemini(wav(1, 2000));
      assert.equal(status, 200);
      assert.deepEqual(JSON.parse(written(json)), { answer: 'B', words: 'Nine' });
      assert.deepEqual(JSON.parse(written((await gemini(wav(1), { ask: question('nine', 'seven') })).json)), { answer: 'A', words: 'Nine' });
      assert.deepEqual(JSON.parse(written((await gemini(wav(2))).json)), { answer: 'other', words: 'eight' });
      const used = json.usageMetadata;
      assert.equal(used.promptTokensDetails[1].tokenCount, 64, '32 for a second of sound');
      assert.equal(used.totalTokenCount, used.promptTokenCount + used.candidatesTokenCount + used.thoughtsTokenCount);
    });

    test('its odd sides: a fence around JSON it was not held to, and whatever text a row wants', async () => {
      const always = '{"answer":"A","words":"seven"}';
      engines.answers([{ clip: 1, hears: 'nine' }, { clip: 2, writes: always }, { clip: 3, text: 'only words' }]);
      assert.match(written((await gemini(wav(1), { config: {} })).json), /^```json\n\{.*\}\n```$/);
      for (const ask of [question('seven', 'nine'), question('nine', 'seven')]) assert.equal(written((await gemini(wav(2), { ask })).json), always, 'a model that likes the first answer');
      assert.equal((await gemini(wav(3))).status, 500, 'a row with words only is none for a judge');
      const hole = await gemini(wav(1), { ask: 'which one?' });
      assert.equal(hole.status, 500);
      assert.match(hole.json.error, /has no A: "…" and B: "…"/);
    });

    test('writes the fields of the schema: a row that hears has no answer for other ones', async () => {
      engines.answers([{ clip: 1, hears: 'nine' }, { clip: 2, writes: '{"vote":"B","heard":"nine"}' }]);
      const held = (...names) => ({ responseFormat: { text: { mimeType: 'APPLICATION_JSON', schema: { type: 'object', properties: Object.fromEntries(names.map((name) => [name, { type: 'string' }])) } } } });
      assert.equal((await gemini(wav(1), { config: held('answer', 'words') })).status, 200);
      for (const names of [['vote', 'heard'], ['answer', 'words', 'why'], ['answer']]) {
        const { status, json } = await gemini(wav(1), { config: held(...names) });
        assert.equal(status, 500);
        assert.match(json.error, /the schema has the fields .*answers with answer, words/);
      }
      assert.equal(written((await gemini(wav(2), { config: held('vote', 'heard') })).json), '{"vote":"B","heard":"nine"}');
    });

    test('keeps the question in its logs unless the request says store: false, and may stop early', async () => {
      engines.answers([{ writes: '{"answer":"A","wor', finish: 'MAX_TOKENS' }]);
      const { json } = await gemini(wav(1));
      assert.deepEqual([json.candidates[0].finishReason, written(json)], ['MAX_TOKENS', '{"answer":"A","wor']);
      assert.deepEqual(engines.copies(), []);
      for (const store of [undefined, true]) await gemini(wav(1), { store: store ?? null });
      assert.deepEqual(engines.copies().map(({ engine, kind, deleted }) => [engine, kind, deleted]), Array(2).fill(['gemini-3.8-flash', 'log', false]));
    });

    test('refuses what the real one does not take, and may refuse the question', async () => {
      engines.answers([{ hears: 'nine' }]);
      const name = async (sound, options) => {
        const { status, json } = await gemini(sound, options);
        return [status, json.error.status];
      };
      assert.deepEqual(await name(wav(1), { key: null }), [401, 'UNAUTHENTICATED']);
      assert.deepEqual(await name(wav(1), { model: 'gemini-9' }), [404, 'NOT_FOUND']);
      assert.deepEqual(await name(wav(1), { mime: 'audio/x-other' }), [400, 'INVALID_ARGUMENT']);
      assert.deepEqual(await name(pcm(1), { mime: 'audio/l16' }), [400, 'INVALID_ARGUMENT']);
      assert.deepEqual(await name(wav(1), { config: { thinkingConfig: { thinkingLevel: 'minimal' } } }), [400, 'INVALID_ARGUMENT']);
      assert.deepEqual(await name(Buffer.alloc(16 * 1024 * 1024)), [400, 'INVALID_ARGUMENT'], 'above 20 MB as base64');
      assert.deepEqual(await name(wav(1), { data: 7 }), [400, 'INVALID_ARGUMENT']);
      assert.equal((await gemini(pcm(1), { mime: 'audio/l16;rate=16000' })).status, 200);
      engines.fail('gemini-3.8-flash', 'refuses');
      const { status, json } = await gemini(wav(1));
      assert.deepEqual([status, json.promptFeedback.blockReason, json.candidates], [200, 'PROHIBITED_CONTENT', undefined]);
    });
  });

  describe('EchoNova', () => {
    test('gives the text alone in its envelope, and keeps the job until it is deleted', async () => {
      engines.answers([{ text: 'the price is nine thousand' }]);
      const { status, json } = await sada(wav(1, 6000));
      assert.equal(status, 200);
      assert.deepEqual({ ...json, data: { ...json.data, jobId: 'id' } }, {
        data: { jobId: 'id', status: 'completed', transcription: 'the price is nine thousand', durationSeconds: 6, language: 'en', numbersAsDigits: false, identifySpeakers: false, segments: [], speakers: [], creditsConsumed: 10 },
        success: true, statusCode: 200, errorMessage: null,
      });
      const erase = async (id) => { const { status: code, json: said } = await call('DELETE', `/v1/speech-to-text/jobs/${id}`); return [code, said.data?.deleted ?? said.errorMessage]; };
      assert.deepEqual(engines.copies(), [{ engine: 'sada', kind: 'job', id: json.data.jobId, request: 1, deleted: false }]);
      assert.deepEqual(await erase('no-id'), [400, 'Invalid identifier']);
      assert.deepEqual(await erase(json.data.jobId), [200, true]);
      assert.deepEqual(await erase(json.data.jobId), [404, 'STT Job not found']);
    });

    const job = (id, method = 'GET') => call(method, `/v1/speech-to-text/jobs/${id}`);
    /** Asks for a job until it is over. */
    async function ended(id) {
      for (;;) {
        const { status, json } = await job(id);
        assert.equal(status, 200);
        if (json.data.status !== 'processing') return json.data;
        await new Promise((done) => { setTimeout(done, 5); });
      }
    }

    test('the same clip again is the same old job, also a deleted one, unless there is a new Idempotency-Key', async () => {
      engines.answers([{ text: 'hello' }]);
      const id = async (...args) => (await sada(...args)).json.data?.jobId;
      const first = await id(wav(1), {}, { once: null });
      await call('DELETE', `/v1/speech-to-text/jobs/${first}`);
      assert.equal(await id(wav(1), {}, { once: null }), first);
      assert.notEqual(await id(wav(2), {}, { once: null }), first);
      assert.notEqual(await id(wav(1), { language: 'auto' }, { once: null }), first);
      const other = await id(wav(1), {}, { once: 'one' });
      assert.notEqual(other, first);
      assert.equal(await id(wav(1), {}, { once: 'one' }), other);
      assert.equal((await sada(wav(2), {}, { once: 'one' })).status, 409);
    });

    test('writes spoken Arabic numbers as digits unless told not to, and garbles Arabic that was sent as English', async () => {
      engines.answers([{ text: 'السعر تسعة آلاف ريال' }]);
      const text = async (fields) => (await sada(wav(1), fields)).json.data.transcription;
      assert.equal(await text({ language: 'ar' }), 'السعر تسعة آلاف ريال');
      assert.equal(await text({ language: 'ar', numbers_as_digits: undefined }), 'السعر 9000 ريال');
      assert.equal(await text({ language: 'en' }), 'zub zub zub zub');
    });

    test('a job that runs too long comes without its words, goes on, and can be deleted when it is done', async () => {
      engines.answers([{ text: 'hello', finish: 'processing', job_ms: 60_000 }]);
      const { status, json } = await sada(wav(1), {}, { once: 'one' });
      const { jobId, resultUrl } = json.data;
      assert.deepEqual([status, json.success, json.data], [202, true, { jobId, status: 'processing', resultUrl: `/v1/speech-to-text/jobs/${jobId}` }]);
      const running = (await call('GET', resultUrl)).json.data;
      assert.deepEqual([running.id, running.status, running.transcription, running.durationSeconds], [jobId, 'processing', undefined, 1]);
      const again = await sada(wav(1), {}, { once: 'one' });
      assert.deepEqual([again.status, again.json.data.jobId], [202, jobId], 'the same request again is the same job');
      assert.equal((await job(jobId, 'DELETE')).json.errorMessage, 'Job is still processing');
      assert.deepEqual(engines.copies().map((copy) => copy.deleted), [false]);

      engines.answers([{ text: 'hello', finish: 'processing' }]);
      const { jobId: short } = (await sada(wav(2), {}, { once: 'two' })).json.data;
      const over = await ended(short);
      assert.deepEqual({ ...over, createdAt: typeof Date.parse(over.createdAt) }, { id: short, status: 'completed', transcription: 'hello', durationSeconds: 1, language: 'en', numbersAsDigits: false, identifySpeakers: false, segments: [], speakers: [], creditsConsumed: 2, createdAt: 'number' });
      const late = await sada(wav(2), {}, { once: 'two' });
      assert.deepEqual([late.status, late.json.data.jobId, late.json.data.transcription], [200, short, 'hello'], 'the same request again has the words now');
      assert.deepEqual((await job(short, 'DELETE')).json.data, { deleted: true });
      assert.equal((await job(short)).status, 404);
      assert.deepEqual(engines.copies().map((copy) => copy.deleted), [false, true]);
    });

    test('a job can fail, and is deleted too', async () => {
      engines.answers([{ text: 'hello', finish: 'processing', job_ms: 0, job_ends: 'failed' }]);
      assert.equal((await sada(wav(1), {}, { once: 'one' })).status, 503);
      const [{ id }] = engines.copies();
      const failed = await ended(id);
      assert.deepEqual([failed.status, failed.transcription, typeof failed.error], ['failed', undefined, 'string']);
      assert.equal((await job(id, 'DELETE')).status, 200);
      for (const row of [{ text: 'a', job_ms: 'soon' }, { text: 'a', job_ends: 'never' }]) assert.throws(() => engines.answers([row]), /job_(ms|ends) is/);
    });

    test('takes an empty language, 1 and 0, and says what was asked for', async () => {
      engines.answers([{ text: 'السعر تسعة' }]);
      const { data } = (await sada(wav(1), { language: '', numbers_as_digits: '0', identify_speakers: '1' })).json;
      assert.deepEqual([data.language, data.numbersAsDigits, data.identifySpeakers, data.transcription], ['auto', false, true, 'السعر تسعة']);
      assert.deepEqual([data.segments, data.speakers], [[{ speaker: 'spk0', start: 0, end: 1, text: 'السعر تسعة' }], [{ id: 'spk0', talkTime: 1 }]]);
      assert.equal((await sada(wav(1), { language: 'ar', numbers_as_digits: '1' })).json.data.transcription, 'السعر 9');
    });

    test('refuses what the real one does not take', async () => {
      engines.answers([{ text: 'hello' }]);
      const why = async (...args) => { const { status, json } = await sada(...args); assert.deepEqual([json.data, json.success, json.statusCode], [null, false, status]); return json.errorMessage; };
      assert.equal(await why(null), 'File is required');
      assert.equal(await why(wav(1), { more: new Blob([wav(2)]) }), 'Unexpected file field - more');
      assert.equal(await why(wav(1), { language: 'ur' }), 'language must be one of: auto, ar, en');
      assert.equal(await why(pcm(1)), 'Could not read the audio length. Try another file.');
      assert.equal(await why(wav(1, 600_001)), 'Audio exceeds the 10-minute limit.');
      assert.equal(await why(wav(1), { numbers_as_digits: 'no' }), 'numbers_as_digits must be true or false');
      for (const once of ['one key', 'k'.repeat(201), 'k\u00e9y']) assert.equal(await why(wav(1), {}, { once }), 'Idempotency-Key must be 1–200 printable characters without spaces');
      assert.equal((await sada(wav(1), {}, { once: 'k'.repeat(200) })).status, 200);
      for (const [terminology, says] of [['Khan', /JSON object with a keywords list/], [{ keywords: ['a'.repeat(101)] }, /1 to 100 characters/], [{ keywords: Array(501).fill('Khan') }, /at most 500/]]) {
        assert.match(await why(wav(1), { terminology: typeof terminology === 'string' ? terminology : JSON.stringify(terminology) }), says);
      }
      assert.equal(await why(wav(1), {}, { key: null }), 'Unauthorized');
    });
  });

  describe('Munsit', () => {
    test('gives words with their times in seconds, and how sure it is when asked', async () => {
      engines.answers([{ text: 'نعم خالد', confidence: 0.7 }]);
      const { json } = await munsit(wav(1));
      assert.deepEqual([json.statusCode, json.message, json.data.transcription, json.data.duration], [200, 'Success', 'نعم خالد', 1]);
      assert.deepEqual(json.data.timestamps[0], { word: 'نعم', start: 0, end: 0.428, confidence: 0.7 });
      const kinds = async (fields) => (await munsit(wav(1), fields)).json.data.timestamps.map((word) => Object.keys(word).length);
      assert.deepEqual(await kinds({ return_confidence: undefined }), [3, 3]);
      assert.deepEqual(await kinds({ model: 'munsit-en-ar' }), [], 'this model gives none unless asked');
      assert.deepEqual(await kinds({ model: 'munsit-en-ar', return_timestamps: 'true', language: 'klingon' }), [4, 4], 'a language it does not know is no error');
    });

    test('keeps the clip, and no call that a page shows takes it back', async () => {
      engines.answers([{ text: 'نعم' }]);
      const { transcriptionId: id } = (await munsit(wav(1))).json.data;
      const answer = await fetch(`${engines.address}/api/v1/history/speech-to-text/${id}`, { method: 'DELETE', headers: { 'x-api-key': KEY } });
      assert.equal(answer.status, 404);
      assert.deepEqual(engines.copies().map((copy) => [copy.id, copy.deleted]), [[id, false]]);
    });

    test('refuses what the real one does not take', async () => {
      engines.answers([{ text: 'نعم' }]);
      assert.deepEqual((await munsit(wav(1), {}, { key: null })).json, { errorCode: 40101, errorMessage: 'Invalid API key' });
      for (const [sound, fields, code] of [[null, {}, 40013], [wav(1), { model: 'munsit-1' }, 40001], [pcm(1), {}, 40001]]) {
        const { status, json } = await munsit(sound, fields);
        assert.deepEqual([status, json.errorCode], [400, code]);
      }
    });
  });

  describe('Soniox, clips as files', () => {
    const upload = async (sound) => { const { status, json } = await form('/v1/files', { Authorization: `Bearer ${KEY}` }, sound, { client_reference_id: 'clip' }); return [status, json.id]; };
    const order = (file_id, changes = {}) => call('POST', '/v1/transcriptions', { model: 'stt-async-v6', file_id, language_hints: ['en'], ...changes });
    // The time of these jobs goes on only while somebody waits for one: however busy this machine is, none is over before.
    const real = () => performance.now();
    let at;
    beforeEach(() => { at = 0; engines.now = () => at; });
    after(() => { engines.now = real; });
    async function ready(id) {
      const seen = new Set();
      for (;;) {
        const { json } = await call('GET', `/v1/transcriptions/${id}`);
        seen.add(json.status);
        if (['completed', 'error'].includes(json.status)) return { seen: [...seen], json };
        at += 20;
      }
    }

    test('file, transcription, wait, words, and two deletes in the right order', async () => {
      engines.answers([{ text: 'nine thousand.', confidence: 0.8, after_ms: 1000 }]);
      const [made, file] = await upload(wav(1));
      const { status, json: job } = await order(file);
      assert.deepEqual([made, status, job.status, job.file_id, job.audio_duration_ms], [201, 201, 'queued', file, 0]);
      const path = `/v1/transcriptions/${job.id}`;
      for (const [method, where] of [['DELETE', path], ['GET', `${path}/transcript`]]) {
        const { status: code, json } = await call(method, where);
        assert.deepEqual([code, json.error_type], [409, 'transcription_invalid_state'], `${method} while it runs`);
      }
      const { seen, json } = await ready(job.id);
      // On a very busy computer a look can come too late for one of the states: then only their order is asked for.
      const states = ['queued', 'processing', 'completed'].filter((state) => seen.includes(state));
      assert.deepEqual([seen, states.length > 1, json.audio_duration_ms], [states, true, 1000]);
      const { json: heard } = await call('GET', `${path}/transcript`);
      assert.equal(heard.text, 'nine thousand.');
      assert.deepEqual(heard.tokens.map((token) => token.text), ['nine', ' thou', 'sand', '.']);
      assert.deepEqual(Object.keys(heard.tokens[0]), ['text', 'start_ms', 'end_ms', 'confidence']);
      assert.equal(engines.copies().filter((copy) => copy.deleted).length, 0);
      assert.deepEqual([(await call('DELETE', path)).status, (await call('DELETE', `/v1/files/${file}`)).status, (await call('DELETE', path)).status], [204, 204, 404]);
      assert.deepEqual(engines.copies().map(({ kind, deleted }) => [kind, deleted]), [['file', true], ['transcription', true]]);
    });

    test('fails when its file is deleted too early, when the file is no sound, and when the row says so', async () => {
      engines.answers([{ clip: 1, text: 'hello', after_ms: 1000 }, { clip: 2, text: 'hello', finish: 'error' }, { text: 'hello' }]);
      const why = async (sound, early) => {
        const [, file] = await upload(sound);
        const { json } = await order(file);
        if (early) await call('DELETE', `/v1/files/${file}`);
        return (await ready(json.id)).json.error_type;
      };
      assert.deepEqual([await why(wav(1), true), await why(Buffer.from('no sound')), await why(wav(2)), await why(wav(3))], ['file_not_found', 'invalid_audio_file', 'internal_error', null]);
    });

    test('refuses what the real one does not take', async () => {
      engines.answers([{ text: 'hello' }]);
      const [, file] = await upload(wav(1));
      const why = async (...args) => { const { status, json } = await order(...args); assert.equal(json.status_code, status); return [status, json.error_type]; };
      assert.deepEqual(await why('nobody'), [404, 'file_not_found']);
      assert.deepEqual(await why(file, { model: 'stt-async-v1' }), [400, 'model_not_available']);
      for (const changes of [{ file_id: undefined }, { language_hints: 'en' }, { language_hints: ['xx'] }, { language_hints_strict: 'yes' }, { context: { terms: 'Khan' } }, { context: { terms: ['a'.repeat(10_000)] } }]) {
        assert.deepEqual(await why(file, changes), [400, 'invalid_request'], JSON.stringify(changes).slice(0, 60));
      }
      assert.deepEqual(await why(file, { context: 'a'.repeat(10_000) }), [400, 'invalid_request']);
      for (const context of [{ general: [{ key: 'domain', value: 'Health' }], terms: ['Khan'] }, 'A call with Farah Khan.']) assert.equal((await order(file, { context, language_hints_strict: true })).status, 201);
      assert.equal((await call('GET', '/v1/transcriptions/nobody')).status, 404);
      assert.equal((await call('POST', '/v1/transcriptions', {}, { key: null })).json.error_type, 'unauthenticated');
    });

    test('its four requests can break one by one', async () => {
      engines.answers([{ text: 'hello' }]);
      const [, file] = await upload(wav(1));
      engines.fail('soniox-async-v6', 'busy', { on: 'POST /v1/transcriptions', times: 1 });
      assert.equal((await order(file)).status, 429);
      engines.fail('soniox-async-v6', 'nonsense', { times: 1 });
      const { json: job } = await order(file);
      engines.fail('soniox-async-v6', 'down', { on: 'GET /v1/transcriptions/{id}' });
      assert.equal((await call('GET', `/v1/transcriptions/${job.id}`)).status, 503);
      engines.mend();
      await ready(job.id);
      assert.match((await call('GET', `/v1/transcriptions/${job.id}/transcript`)).json.text, /^zub 88 /);
      engines.fail('soniox-async-v6', 'no-money');
      assert.deepEqual((await order(file)).json.error_type, 'organization_balance_exhausted');
    });
  });

  describe('Whisper at Groq', () => {
    test('gives words without a confidence, and the numbers of Whisper for each segment', async () => {
      engines.answers([{ text: 'nine thousand.', confidence: 0.5 }]);
      const { json } = await groq(wav(1));
      assert.deepEqual([json.task, json.language, json.duration, json.text], ['transcribe', 'English', 1, ' nine thousand.']);
      assert.deepEqual(json.words, [{ word: 'nine', start: 0, end: 0.307 }, { word: 'thousand.', start: 0.307, end: 1 }]);
      const [segment] = json.segments;
      assert.deepEqual(Object.keys(segment), ['id', 'seek', 'start', 'end', 'text', 'tokens', 'temperature', 'avg_logprob', 'compression_ratio', 'no_speech_prob']);
      assert.ok(Math.abs(segment.avg_logprob - Math.log(0.5)) < 1e-9 && segment.no_speech_prob < 0.1);
      assert.deepEqual(Object.keys((await groq(wav(1), { 'timestamp_granularities[]': [], response_format: 'json' })).json), ['text', 'x_groq']);
    });

    test('writes a phrase where nobody spoke, and only its numbers say so', async () => {
      engines.answers([{ text: '' }]);
      const { json } = await groq(wav(1));
      assert.equal(json.text, ' Thank you.');
      assert.ok(json.segments[0].no_speech_prob > 0.6 && json.segments[0].avg_logprob < -1);
    });

    test('refuses what the real one does not take', async () => {
      engines.answers([{ text: 'hello' }]);
      assert.equal((await groq(wav(1), {}, { key: null })).status, 401);
      assert.equal((await groq(wav(1), { model: 'whisper-1' })).status, 404);
      for (const [sound, fields] of [[null, {}], [pcm(1), {}], [wav(1), { response_format: 'srt' }], [wav(1), { response_format: 'json' }], [wav(1), { 'timestamp_granularities[]': 'words' }], [wav(1), { language: 'zz' }], [wav(1), { temperature: '2' }]]) {
        const { status, json } = await groq(sound, fields);
        assert.deepEqual([status, json.error.type], [400, 'invalid_request_error']);
      }
      const { status, json } = await groq(null, { url: 'https://example.com/clip.wav' });
      assert.deepEqual([status, /fetches nothing/.test(json.error)], [500, true], 'the real one takes it, so it is no mistake of the driver');
    });
  });

  describe('GPT-6.3 Astra, a judge', () => {
    beforeEach(() => engines.answers([{ hears: 'nine' }]));

    test('thinks first, then answers in the schema, and keeps nothing when told so', async () => {
      const { json } = await astra(wav(1));
      assert.deepEqual([json.object, json.status, json.store], ['response', 'completed', false]);
      assert.deepEqual(json.output.map((item) => item.type), ['reasoning', 'message']);
      assert.equal(json.output[1].content[0].text, '{"answer":"B","words":"nine"}');
      assert.deepEqual(engines.copies(), []);
      assert.match((await astra(wav(1), { format: { type: 'text' } })).json.output[1].content[0].text, /^```json/, 'only told in words');
    });

    test('keeps the answer unless the request says store: false, until it is deleted', async () => {
      const { json: { id } } = await astra(wav(1), { store: null });
      assert.deepEqual(engines.copies().map((copy) => [copy.kind, copy.id, copy.deleted]), [['response', id, false]]);
      assert.deepEqual((await call('DELETE', `/v1/responses/${id}`)).json, { id, object: 'response.deleted', deleted: true });
      assert.equal((await call('DELETE', `/v1/responses/${id}`)).status, 404);
    });

    test('may refuse the question, stop early or fail, each time with a 200', async () => {
      engines.fail('gpt-6.3-astra', 'refuses', { times: 1 });
      const { status, json } = await astra(wav(1));
      assert.deepEqual([status, json.status, json.output[1].content[0].type], [200, 'completed', 'refusal']);
      engines.answers([{ clip: 1, writes: '{"answer":"A","wor', finish: 'max_output_tokens' }, { clip: 2, hears: 'nine', finish: 'failed' }]);
      const cut = (await astra(wav(1))).json;
      assert.deepEqual([cut.status, cut.incomplete_details, cut.output[1].status, cut.output[1].content[0].text], ['incomplete', { reason: 'max_output_tokens' }, 'incomplete', '{"answer":"A","wor']);
      const failed = (await astra(wav(2))).json;
      assert.deepEqual([failed.status, failed.error.code, failed.output], ['failed', 'server_error', []]);
    });

    test('refuses what the real one does not take', async () => {
      const about = async (options) => { const { status, json } = await astra(wav(1), options); return [status, json.error.param]; };
      assert.deepEqual(await about({ key: null }), [401, null]);
      assert.deepEqual(await about({ model: 'gpt-9' }), [404, 'model']);
      assert.deepEqual(await about({ effort: 'none' }), [400, 'reasoning.effort']);
      assert.equal((await astra(wav(1), { effort: 'max' })).status, 200);
      assert.deepEqual(await about({ file_id: 'file-abc123' }), [400, 'input'], 'one of the two');
      const uploaded = await astra(null, { file_id: 'file-abc123' });
      assert.deepEqual([uploaded.status, /fetches nothing/.test(uploaded.json.error)], [500, true], 'the real one takes it, so it is no mistake of the driver');
      assert.deepEqual(await about({ url: 'https://example.com/clip.wav' }), [400, 'input']);
      assert.deepEqual(await about({ url: `data:audio/wav;base64,${pcm(1).toString('base64')}` }), [400, 'input']);
      assert.deepEqual(await about({ format: { ...HELD, name: undefined } }), [400, 'text.format']);
      assert.deepEqual(await about({ format: { ...HELD, schema: { ...HELD.schema, additionalProperties: undefined } } }), [400, 'text.format.schema']);
      assert.deepEqual(await about({ format: { ...HELD, schema: { ...HELD.schema, required: ['answer'] } } }), [400, 'text.format.schema']);
    });
  });

  describe('GPT-6 Luna, which translates a line', () => {
    const LINE = 'السعر 9000 ريال.';
    const asks = { model: 'gpt-6-luna', instructions: 'Translate one line.', input: '<line>\nThe price is 9,000 riyals.\n</line>', reasoning: { effort: 'none' }, max_output_tokens: 240, store: false };
    beforeEach(() => engines.answers([{ engine: 'gpt-6-luna', asks: '9,000 riyals', writes: LINE }, { engine: 'gpt-6.3-astra', hears: 'nine' }]));
    const send = (changes = {}, options) => call('POST', '/v1/responses', { ...asks, ...changes }, options);
    const said = ({ json }) => json.output.at(-1).content[0];

    test('answers in one piece, without thinking when it is asked for none', async () => {
      const answer = await send();
      assert.deepEqual([answer.status, answer.json.status, answer.json.model, answer.json.store], [200, 'completed', 'gpt-6-luna', false]);
      assert.deepEqual([answer.json.output.length, said(answer).type, said(answer).text], [1, 'output_text', LINE]);
      assert.ok(answer.json.usage.input_tokens > 0 && answer.json.usage.output_tokens > 0);
      assert.equal((await send({ reasoning: undefined })).json.output[0].type, 'reasoning');
      assert.deepEqual([(await call('GET', '/v1/models/gpt-6-luna')).json.id, (await call('GET', '/v1/models/gpt-6-luna', undefined, { key: null })).status], ['gpt-6-luna', 401]);
    });

    test('shares its address with the judge, and each breaks alone', async () => {
      engines.fail('gpt-6-luna', 'down');
      assert.deepEqual([(await send()).status, (await astra(wav(1))).status], [503, 200]);
      engines.mend();
      engines.fail('gpt-6.3-astra', 'down');
      assert.deepEqual([(await send()).status, (await astra(wav(1))).status], [200, 503]);
      assert.deepEqual(engines.requests().map(({ engine }) => engine), ['gpt-6-luna', 'gpt-6.3-astra', 'gpt-6-luna', 'gpt-6.3-astra']);
    });

    test('refuses, is cut off, writes nothing, and comes late', async () => {
      engines.fail('gpt-6-luna', 'refuses', { times: 1 });
      assert.deepEqual([said(await send()).type, engines.requests().at(-1).fault], ['refusal', 'refuses']);
      engines.fail('gpt-6-luna', 'empty', { times: 1 });
      assert.equal(said(await send()).text, '');
      engines.fail('gpt-6-luna', 'slow', { times: 1, ms: 120 });
      const from = performance.now();
      assert.equal(said(await send()).text, LINE);
      assert.ok(performance.now() - from >= 115);
      engines.answers([{ writes: 'السعر', finish: 'max_output_tokens' }]);
      const { json } = await send();
      assert.deepEqual([json.status, json.incomplete_details.reason], ['incomplete', 'max_output_tokens']);
    });

    test('its errors, and what it does not take', async () => {
      const why = async (changes, options) => { const { status, json } = await send(changes, options); return [status, json.error.code]; };
      for (const [fault, status, code] of [['no-key', 401, 'invalid_api_key'], ['no-money', 429, 'credit_balance_exhausted'], ['busy', 429, 'slow_down'], ['down', 503, 'server_is_overloaded']]) {
        engines.fail('gpt-6-luna', fault);
        assert.deepEqual(await why(), [status, code]);
      }
      engines.mend();
      assert.deepEqual(await why({}, { key: null }), [401, 'invalid_api_key']);
      assert.deepEqual(await why({ reasoning: { effort: 'most' } }), [400, 'unsupported_value']);
      assert.deepEqual(await why({ max_output_tokens: 5 }), [400, 'integer_below_min_value']);
      assert.equal((await send({ stream: true })).status, 500, 'nobody here streams it');
      assert.equal((await send({ input: 'no such line' })).status, 500, 'no row fits');
    });
  });

  describe('Claude\'s messages', () => {
    const LINE = 'Le prix est 9 000 riyals.';
    const say = { model: 'claude-haiku-5-5', max_tokens: 200, stream: true, thinking: { type: 'disabled' }, messages: [{ role: 'user', content: 'Translate: the price is nine thousand' }] };
    beforeEach(() => engines.answers([{ asks: 'nine thousand', writes: LINE }]));
    const send = (changes = {}, { key = KEY, version = '2026-10-21', signal } = {}) => fetch(`${engines.address}/v1/messages`, {
      method: 'POST', signal, body: JSON.stringify({ ...say, ...changes }), headers: { 'content-type': 'application/json', ...(key && { 'x-api-key': key }), ...(version && { 'anthropic-version': version }) },
    });
    const eventsOf = (text) => text.split('\n\n').filter(Boolean).map((block) => JSON.parse(/^data: (.*)$/m.exec(block)[1]));
    const textOf = (events) => events.map((event) => event.delta?.text ?? '').join('');

    test('streams the words piece by piece, in the order of the page', async () => {
      const answer = await send();
      assert.deepEqual([answer.status, answer.headers.get('content-type')], [200, 'text/event-stream; charset=utf-8']);
      const events = eventsOf(await answer.text());
      const kinds = events.map((event) => event.type);
      assert.deepEqual([kinds.slice(0, 4), kinds.slice(-3)], [['message_start', 'ping', 'content_block_start', 'content_block_delta'], ['content_block_stop', 'message_delta', 'message_stop']]);
      assert.equal(textOf(events), LINE);
      assert.equal(events.at(-2).delta.stop_reason, 'end_turn');
    });

    test('its pieces end in the middle of a line and of a letter', async () => {
      engines.answers([{ writes: 'السعر تسعة آلاف ريال '.repeat(20) }]);
      const pieces = [];
      for await (const piece of (await send()).body) pieces.push(Buffer.from(piece));
      assert.ok(pieces.length > 10);
      assert.ok(pieces.some((piece) => piece.toString('utf8').includes('\ufffd')), 'a letter is cut');
      assert.equal(textOf(eventsOf(Buffer.concat(pieces).toString('utf8'))), 'السعر تسعة آلاف ريال '.repeat(20));
    });

    test('begins with a thinking block without a text unless thinking is off', async () => {
      const events = eventsOf(await (await send({ thinking: undefined })).text());
      assert.deepEqual(events.filter((event) => event.type === 'content_block_start').map((event) => [event.index, event.content_block.type]), [[0, 'thinking'], [1, 'text']]);
      assert.equal(textOf(events), LINE);
    });

    test('answers in one piece without stream, and writes nothing with max_tokens 0', async () => {
      const json = await (await send({ stream: undefined })).json();
      assert.deepEqual([json.type, json.content, json.stop_reason], ['message', [{ type: 'text', text: LINE }], 'end_turn']);
      assert.deepEqual((await (await send({ stream: undefined, max_tokens: 0 })).json()).content, []);
    });

    test('stops: an error event after a good beginning, and stalls: half of it, then silence', async () => {
      engines.fail('claude-messages', 'stops', { times: 1 });
      const events = eventsOf(await (await send()).text());
      assert.deepEqual([events[0].type, events.at(-1).type, events.at(-1).error.type], ['message_start', 'error', 'overloaded_error']);
      assert.ok(textOf(events) && LINE.startsWith(textOf(events)) && textOf(events) !== LINE);
      engines.fail('claude-messages', 'stalls');
      const patience = new AbortController();
      const answer = await send({}, { signal: patience.signal });
      let got = '';
      await assert.rejects(async () => {
        for await (const piece of answer.body) {
          got += Buffer.from(piece).toString('utf8');
          if (got.includes('text_delta')) patience.abort();
        }
      }, { name: 'AbortError' });
      assert.ok(!got.includes('message_stop'));
      while (!engines.requests().at(-1).hung_up) await new Promise((done) => { setTimeout(done, 5); });
    });

    test('gone and broken: the stream ends in the middle of a line', async () => {
      engines.fail('claude-messages', 'gone', { times: 1, missing: 30 });
      await assert.rejects(async () => (await send()).text(), TypeError);
      engines.fail('claude-messages', 'broken', { missing: 30 });
      const text = await (await send()).text();
      assert.ok(!text.endsWith('\n') && !text.includes('"message_stop"}'), text.slice(-60));
    });

    test('refuses a question with a 200 that says so at the end', async () => {
      engines.fail('claude-messages', 'refuses');
      const events = eventsOf(await (await send()).text());
      assert.deepEqual([textOf(events), events.at(-2).delta.stop_reason], ['', 'refusal']);
      assert.equal((await (await send({ stream: false })).json()).stop_reason, 'refusal');
    });

    test('its errors, and what it does not take', async () => {
      const why = async (...args) => { const answer = await send(...args); const json = await answer.json(); assert.deepEqual(Object.keys(json), ['type', 'error', 'request_id']); return [answer.status, json.error.type]; };
      for (const [fault, status, type] of [['no-key', 401, 'authentication_error'], ['no-money', 402, 'billing_error'], ['busy', 429, 'rate_limit_error'], ['down', 529, 'overloaded_error'], ['repeats', 400, 'invalid_request_error']]) {
        engines.fail('claude-messages', fault);
        assert.deepEqual(await why(), [status, type]);
      }
      engines.mend();
      assert.deepEqual(await why({}, { key: null }), [401, 'authentication_error']);
      assert.deepEqual(await why({ model: 'gpt-9' }), [404, 'not_found_error']);
      const user = (content) => ({ role: 'user', content });
      const system = { role: 'system', content: 'Answer in French.' };
      const marked = { type: 'text', text: 'x', cache_control: { type: 'ephemeral' } };
      for (const changes of [
        { max_tokens: undefined }, { max_tokens: 0 }, { temperature: 0 }, { messages: [] }, { messages: [user('')] }, { messages: [user(7)] }, { messages: [{ role: 'assistant', content: 'x' }] },
        { messages: [system, user('x')] }, { messages: [user('x'), system, user('y')] }, { messages: [user(Array(5).fill(marked))] }, { output_config: { effort: 'most' } },
        { model: 'claude-sonnet-5-5' }, { model: 'claude-opus-5-5', thinking: { type: 'between_tools' } },
      ]) assert.deepEqual(await why(changes), [400, 'invalid_request_error'], JSON.stringify(changes).slice(0, 80));
      assert.deepEqual(await why({}, { version: null }), [400, 'invalid_request_error']);
      assert.equal((await send({ messages: [user('nine thousand'), system], system: [marked] })).status, 200);
      assert.equal((await send({ temperature: 0 }, { version: '2023-06-01' })).status, 200, 'the older version still takes it');
    });

    test('a row fits by the words of the request, for a judge too', async () => {
      engines.answers([{ asks: 'seven', hears: 'seven' }, { hears: 'nine' }, { asks: 'nine thousand', writes: LINE }]);
      assert.equal((await send({ messages: [{ role: 'user', content: 'something else' }] })).status, 500);
      assert.equal((await send()).status, 200);
      assert.deepEqual([JSON.parse(written((await gemini(wav(1))).json)).answer, JSON.parse(written((await gemini(wav(1), { ask: question('six', 'nine') })).json)).answer], ['A', 'B']);
    });
  });

  describe('Soniox while somebody speaks', () => {
    const SAY = { model: 'stt-rt-v6', audio_format: 'pcm_s16le', sample_rate: 16000, num_channels: 1, language_hints: ['en'], enable_endpoint_detection: true, max_endpoint_delay_ms: 500 };
    const silence = (ms) => Buffer.alloc(ms * 32);
    const settled = (answers) => answers.flatMap((answer) => answer.tokens ?? []).filter((token) => token.is_final).map((token) => token.text).join('');
    const nextTurn = () => new Promise((done) => { setTimeout(done, 5); });
    const signed = { headers: { authorization: `Bearer ${KEY}` } };

    /** Speaks a list of sounds and texts in pieces of 100 ms, and gives every answer until the connection closes. */
    async function speak(list, changes = {}, { at = engines, first = JSON.stringify({ ...SAY, ...changes }), until = () => false, as = signed } = {}) {
      const socket = new WebSocket(`ws://127.0.0.1:${at.port}/transcribe-websocket`, as);
      const [answers, bad] = [[], []];
      const closed = new Promise((done) => { socket.onclose = (event) => done(event.code); });
      socket.onmessage = ({ data }) => {
        try { answers.push(JSON.parse(data)); } catch { bad.push(data); }
        if (until(answers)) socket.close();
      };
      await new Promise((done, failed) => { [socket.onopen, socket.onerror] = [done, failed]; });
      socket.onerror = null;
      socket.send(first);
      for (const one of list) {
        if (typeof one === 'string') socket.send(one);
        else for (let i = 0; i < one.length; i += 3200) socket.send(one.subarray(i, i + 3200));
      }
      return { code: await closed, answers, bad, protocol: socket.protocol };
    }

    /** Opens a connection with headers as no library would write them, sends one text and the end, and gives the protocol and the answer. */
    const dial = (headers, first = JSON.stringify(SAY)) => new Promise((done, failed) => {
      const sent = httpRequest(`${engines.address}/transcribe-websocket`, { headers: { connection: 'Upgrade', upgrade: 'websocket', 'sec-websocket-version': '13', 'sec-websocket-key': 'AAAAAAAAAAAAAAAAAAAAAA==' } });
      for (const [name, value] of headers) sent.setHeader(name, value);
      sent.once('upgrade', (answer, socket) => {
        let got = '';
        socket.on('data', (piece) => { got += piece.toString('latin1'); });
        socket.once('close', () => done({ protocol: answer.headers['sec-websocket-protocol'], ...JSON.parse(/\{.*\}/s.exec(got)[0]) }));
        const bytes = Buffer.from(first);
        const head = Buffer.from([0x81, 0xfe, bytes.length >> 8, bytes.length & 0xff, 0, 0, 0, 0]);
        socket.write(Buffer.concat([head, bytes, Buffer.from([0x81, 0x80, 0, 0, 0, 0])]));
      });
      sent.once('error', failed).end();
    });

    test('first words that change, then the final ones, the end of a sentence, and the end of the stream', async () => {
      engines.answers([{ clip: 1, text: 'the price is nine thousand', draft: 'the price is seven' }, { clip: 2, text: 'okay bye' }]);
      const { code, answers } = await speak([pcm(1, 1600), silence(700), pcm(2, 900), '']);
      assert.equal(code, 1000);
      const drafts = answers.map((answer) => answer.tokens.filter((token) => !token.is_final).map((token) => token.text).join('')).filter(Boolean);
      assert.ok(drafts.includes('the price is seven') && drafts.includes('okay'), drafts.join(' / '));
      assert.equal(settled(answers), 'the price is nine thousand<end>okay bye');
      assert.deepEqual(answers.at(-1), { tokens: [], final_audio_proc_ms: 3200, total_audio_proc_ms: 3200, finished: true });
      const words = answers.flatMap((answer) => answer.tokens).filter((token) => token.is_final && token.text === 'okay');
      assert.deepEqual([words[0].start_ms >= 2300, Object.keys(words[0])], [true, ['text', 'start_ms', 'end_ms', 'confidence', 'is_final']]);
      const [kept] = engines.requests();
      assert.deepEqual([kept.engine, kept.method, kept.status, kept.hung_up, kept.clips.map((clip) => [clip.loudest, clip.ms])], ['soniox-live', 'WS', 101, false, [[1, 1600], [2, 900]]]);
      assert.equal(kept.parts[0].body.length, 3200 * 32);
    });

    test('without the end of sentences there is no mark, and finalize gives one of its own', async () => {
      engines.answers([{ text: 'hello there' }]);
      assert.equal(settled((await speak([pcm(1), silence(900), pcm(1), ''], { enable_endpoint_detection: false })).answers), 'hello there hello there');
      const { answers } = await speak([pcm(1), '{"type":"finalize"}', '{"type":"keepalive"}', '']);
      assert.equal(settled(answers), 'hello there<fin>');
    });

    test('a voice with noise in its pauses is cut at the pauses too', async () => {
      engines.answers([{ text: 'hello' }]);
      await speak([pcm(9000, 800), pcm(40, 400), pcm(8000, 700), '']);
      assert.deepEqual(engines.requests()[0].clips.map((clip) => [clip.loudest, clip.ms]), [[9000, 800], [8000, 700]]);
    });

    test('names the language and gives the translation when asked', async () => {
      engines.answers([{ text: 'hello', translated: 'bonjour' }]);
      const { answers } = await speak([pcm(1), ''], { translation: { type: 'one_way', target_language: 'fr' } });
      const tokens = answers.flatMap((answer) => answer.tokens).filter((token) => token.is_final);
      assert.deepEqual(tokens.map((token) => [token.text, token.language, token.translation_status]), [['hell', 'en', 'original'], ['o', 'en', 'original'], ['bonj', 'fr', 'translation'], ['our', 'fr', 'translation']]);
    });

    test('a marker in the names, and a caller that leaves, are seen', async () => {
      engines.answers([{ text: 'hello there' }]);
      await speak([pcm(1)], { context: { terms: ['علامة-7731'] } }, { until: (answers) => answers.length > 1 });
      while (!engines.requests()[0].hung_up) await nextTurn();
      assert.deepEqual(engines.holding('علامة-7731').map((request) => request.n), [1]);
    });

    test('hangs up after silence on the line: no sound and no keepalive', async () => {
      const short = await PretendEngines.start({ answers: [{ text: 'hello' }], idleMs: 60 });
      const { code, answers } = await speak([pcm(1)], {}, { at: short });
      await short.close();
      assert.deepEqual([code, answers.at(-1).error_code], [1000, 408]);
    });

    test('the key comes with the connection, in the header or in the list of protocols', async () => {
      engines.answers([{ text: 'hello' }]);
      const heard = async (as, changes) => { const { code, answers, protocol } = await speak([pcm(1), ''], changes, { as }); assert.equal(code, 1000); return [settled(answers), protocol]; };
      assert.deepEqual(await heard(signed), ['hello', '']);
      assert.deepEqual(await heard({ protocols: ['soniox-api-key', KEY] }), ['hello', 'soniox-api-key']);
      assert.deepEqual(await heard(signed, { api_key: KEY }), ['hello', ''], 'the same key once more in the first message');
      assert.deepEqual(engines.holding(KEY).map((request) => request.n), [1, 2, 3], 'a made-up key is kept as it came');
      const twice = await dial([['sec-websocket-protocol', ['soniox-api-key', KEY]]], JSON.stringify({ ...SAY, model: 'another' }));
      assert.deepEqual([twice.protocol, twice.error_code, twice.error_message], ['soniox-api-key', 400, 'model: not a model for real-time transcription'], 'a list in two headers');
    });

    test('a key that stands only in the first message is refused, as from 15 January 2027 on', async () => {
      const { code, answers } = await speak([pcm(1), ''], { api_key: KEY }, { as: {} });
      assert.deepEqual([code, answers.length, answers[0].error_code, answers[0].error_type], [1000, 1, 401, 'unauthenticated']);
      assert.match(answers[0].error_message, /^Missing API key\. Send it with the connection: /);
      assert.equal(engines.requests()[0].status, 401);
      assert.equal((await speak([], {}, { as: {} })).answers[0].error_code, 401, 'no key at all');
      assert.equal((await dial([['sec-websocket-protocol', KEY]])).error_code, 401, 'a key without the name before it');
    });

    test('a key that is sent in a wrong way gets a 400 after the connection opened', async () => {
      const [bearer, list] = [['authorization', `Bearer ${KEY}`], (...of) => ['sec-websocket-protocol', of.join(', ')]];
      for (const [headers, message] of [
        [[bearer, list('soniox-api-key', KEY)], /^Send the API key either in the Authorization header or in the WebSocket protocols list, not both\.$/],
        [[list('soniox-api-key')], /^soniox-api-key must be sent /],
        [[list('soniox-api-key', KEY, 'test-2')], /^soniox-api-key must be sent /],
        [[list(KEY, 'soniox-api-key')], /^soniox-api-key must be sent /],
        [[list('soniox-api-key', 'temp:pretend-1')], /^soniox-api-key must be sent /],
        [[['authorization', KEY]], /^Authorization header must be /],
        [[['authorization', 'Bearer test 2']], /^Authorization header must be /],
      ]) {
        const { error_code, error_type, error_message } = await dial(headers);
        assert.deepEqual([error_code, error_type], [400, 'invalid_request'], JSON.stringify(headers));
        assert.match(error_message, message);
      }
      const other = await dial([bearer], JSON.stringify({ ...SAY, api_key: 'test-another' }));
      assert.equal(other.error_code, 400);
      assert.match(other.error_message, /^The api_key in the start request does not match the API key sent with the connection\./);
      assert.equal((await dial([list('Soniox-Api-Key', KEY)])).protocol, undefined, 'a name that is written in another way is not taken');
    });

    test('a connection that was opened early is kept with keepalives', async () => {
      engines.answers([{ text: 'hello' }]);
      const { code, answers } = await speak([JSON.stringify(SAY), pcm(1), ''], {}, { first: '{"type":"keepalive"}' });
      assert.deepEqual([code, settled(answers)], [1000, 'hello']);
    });

    test('a real key in the list of protocols is not kept, however the list is written', async () => {
      const real = 'c0ffee-a-real-one';
      const lists = [
        `soniox-api-key, ${real}`, `soniox-api-key,${real}`, `Soniox-API-Key ,  ${real}`, `${real}, soniox-api-key`, real, `soniox-api-key ${real}`, `soniox-api-key=${real}`, `soniox-api-key.${real}`,
        `soniox-api-key, ${KEY}, ${real}`, ['soniox-api-key', real], [real, KEY], `another-name, ${real}`,
      ];
      for (const list of lists) for (const name of ['sec-websocket-protocol', 'Sec-WebSocket-Protocol']) {
        const { error_code, error_message = '' } = await dial([[name, list]]);
        assert.deepEqual([error_code, /this key does not say/.test(error_message), error_message.includes(real)], [500, true, false], `${name}: ${list}`);
      }
      assert.equal((await dial([['sec-websocket-protocol', `soniox-api-key, ${real}`], ['authorization', `Bearer ${KEY}`]])).error_code, 500, 'beside a made-up one');
      const posted = await new Promise((done, failed) => {
        const sent = httpRequest(`${engines.address}/v1/transcribe`, { method: 'POST', headers: { 'sec-websocket-protocol': `soniox-api-key, ${real}` } }, (answer) => { answer.resume(); done(answer.statusCode); });
        sent.once('error', failed).end();
      });
      assert.equal(posted, 500, 'on an address that is no stream');
      assert.equal(engines.requests().length, lists.length * 2 + 2);
      for (const text of [real, '0ffee-a-real']) assert.deepEqual(engines.holding(text), []);
      assert.equal((await (await fetch(`${engines.address}/_pretend/requests`)).text()).includes('0ffee-a-real'), false);
      const bare = await dial([['sec-websocket-protocol', 'soniox-api-key']]);
      assert.deepEqual([bare.error_code, engines.requests().at(-1).headers['sec-websocket-protocol']], [400, 'soniox-api-key'], 'the name alone is no key');
    });

    test('refuses a wrong first message, in a message, and then closes', async () => {
      const why = async (changes, first) => { const { answers } = await speak([], changes, { first }); assert.equal(answers.length, 1); return answers[0].error_code; };
      for (const changes of [{ model: 'stt-async-v6' }, { audio_format: 'auto' }, { sample_rate: undefined }, { language_hints: ['xx'] }, { max_endpoint_delay_ms: 100 }, { context: { terms: 'Khan' } }, { enable_endpoint_detection: 'yes' }, { translation: { type: 'one_way' } }]) assert.equal(await why(changes), 400, JSON.stringify(changes));
      for (const first of ['no json', 'null', '7', Buffer.alloc(10)]) assert.equal(await why({}, first), 400);
      const real = 'c0ffee-a-real-one';
      assert.equal(await why({ api_key: real }), 500);
      assert.equal(await why({}, JSON.stringify({ ...SAY, api_key: real }).replace('c0ffee', '\\u00630ffee')), 500, 'written with an escape');
      await why({ api_key: [real] });
      await why({ api_key: undefined, more: { api_key: real } });
      await why({}, `{"api_key": "${real}"`);
      await why({}, `{"api_key": "${real}", "api_key": "${KEY}"}`);
      assert.equal(await why({ more: [{ 'x-auth-token': real }] }), 500, 'another name');
      await speak([JSON.stringify({ api_key: real })]);
      for (const text of [real, '0ffee-a-real']) assert.deepEqual(engines.holding(text), []);
      const { answers } = await speak([pcm(1), '{"type":"dance"}']);
      assert.equal(answers.at(-1).error_code, 400);
    });

    test('every fault of a stream', async () => {
      engines.answers([{ text: 'the price is nine thousand' }]);
      const all = [pcm(1, 1600), silence(700), ''];
      const run = async (fault, options, list = all) => { engines.mend(); engines.fail('soniox-live', fault, options); return speak(list); };
      for (const [fault, code] of [['no-key', 401], ['no-money', 402], ['busy', 429], ['down', 503]]) assert.deepEqual((await run(fault)).answers.map((answer) => answer.error_code), [code], fault);
      const again = (await run('repeats')).answers;
      assert.deepEqual([again.length, again[0].error_code], [1, 400], 'at the first words');
      for (const secret of [KEY, 'the price is nine thousand', 'stt-rt-v6']) assert.ok(again[0].error_message.includes(secret), secret);
      assert.match((await run('repeats', {}, [silence(700), ''])).answers.at(-1).error_message, /^repeats had no words to say again/);
      assert.equal(settled((await run('empty')).answers), '');
      assert.match(settled((await run('nonsense')).answers), /^zub 88 zub/);
      const gone = await run('gone');
      assert.deepEqual([gone.code, gone.answers.some((answer) => answer.finished)], [1006, false]);
      const broken = await run('broken', { missing: 1 });
      assert.deepEqual([broken.bad.length, settled(broken.answers)], [1, 'the price is nine thousand<end>'], 'one broken message, and the stream goes on');
      const stops = await run('stops');
      assert.deepEqual([stops.code, stops.answers.at(-1).error_code, stops.answers.some((answer) => answer.tokens.length)], [1000, 503, true]);
      const start = performance.now();
      await run('slow', { ms: 80 });
      assert.ok(performance.now() - start >= 75);
      for (const [fault, count] of [['never', 0], ['stalls', 1]]) {
        engines.mend();
        engines.fail('soniox-live', fault);
        const socket = new WebSocket(`ws://127.0.0.1:${engines.port}/transcribe-websocket`, signed);
        let got = 0;
        socket.onmessage = () => { got += 1; };
        await new Promise((done) => { socket.onopen = done; });
        socket.send(JSON.stringify(SAY));
        socket.send(pcm(1, 1600));
        socket.send('');
        while (got < count || engines.requests().at(-1).parts[0].body.length < 1600 * 32) await nextTurn();
        await new Promise((done) => { setTimeout(done, 40); });
        assert.equal(got, count, fault);
        socket.close();
        while (!engines.requests().at(-1).hung_up) await nextTurn();
      }
    });

    test('lends a key for one stream', async () => {
      const { status, json } = await call('POST', '/v1/auth/temporary-api-key', { usage_type: 'transcribe_websocket', expires_in_seconds: 600 });
      assert.equal(status, 201);
      engines.answers([{ text: 'hello' }]);
      for (const as of [{ headers: { authorization: `Bearer ${json.api_key}` } }, { protocols: ['soniox-api-key', json.api_key] }]) assert.equal(settled((await speak([pcm(1), ''], {}, { as })).answers), 'hello');
      assert.equal((await call('POST', '/v1/auth/temporary-api-key', { usage_type: 'transcribe_websocket' })).status, 400);
    });

    test('takes no page of a browser, no other address and no plain request', async () => {
      const upgrade = (path, headers) => new Promise((done, failed) => {
        const sent = httpRequest(engines.address + path, { headers: { connection: 'Upgrade', upgrade: 'websocket', 'sec-websocket-version': '13', 'sec-websocket-key': 'AAAAAAAAAAAAAAAAAAAAAA==', ...headers } }, (answer) => { answer.resume(); done(answer.statusCode); });
        sent.once('upgrade', (_, socket) => { socket.destroy(); done(101); });
        sent.once('error', failed).end();
      });
      assert.deepEqual([
        await upgrade('/transcribe-websocket', {}), await upgrade('/transcribe-websocket', { origin: 'https://example.com' }), await upgrade('/transcribe-websocket', { host: 'example.com' }),
        await upgrade('/somewhere', {}), await upgrade('/transcribe-websocket', { 'sec-websocket-version': '8' }),
      ], [101, 403, 403, 404, 400]);
      assert.equal((await fetch(`${engines.address}/transcribe-websocket`)).status, 404);
    });
  });

  // Everything that can go wrong with an engine: it stops (never, gone, down), is slow, writes nonsense or broken JSON, the
  // key is taken away, the money is used up. `money` and `wait` are what this engine sends for no-money, and for busy as Retry-After.
  for (const { engine, ask, textOf, money, wait, down = 503 } of [
    { engine: 'azure-mai', ask: (options) => mai(wav(1), definition(), options), textOf: (json) => json.combinedPhrases.map((phrase) => phrase.text).join(' '), money: 403, wait: null },
    { engine: 'assemblyai-sync', ask: (options) => assemblyai(pcm(1), {}, options), textOf: (json) => json.text, money: 402, wait: '1' },
    { engine: 'scribe-v3', ask: (options) => scribe(wav(1), {}, options), textOf: (json) => json.text, money: 402, wait: null },
    { engine: 'gpt-transcribe', ask: (options) => openai(wav(1), {}, options), textOf: (json) => json.text, money: 429, wait: null },
    { engine: 'gemini-3.8-flash', ask: (options) => gemini(wav(1), options), textOf: (json) => { const text = written(json); return text && JSON.parse(text).words; }, money: 402, wait: null },
    { engine: 'sada', ask: (options) => sada(wav(1), {}, options), textOf: (json) => json.data.transcription, money: 402, wait: '60' },
    { engine: 'munsit', ask: (options) => munsit(wav(1), {}, options), textOf: (json) => json.data.transcription, money: 402, wait: null, down: 500 },
    { engine: 'groq-whisper', ask: (options) => groq(wav(1), {}, options), textOf: (json) => json.text.trim(), money: 400, wait: '2' },
    { engine: 'gpt-6.3-astra', ask: (options) => astra(wav(1), options), textOf: (json) => { const { text } = json.output.at(-1).content[0]; return text && JSON.parse(text).words; }, money: 429, wait: null },
  ]) {
    describe(`every fault of ${engine}`, () => {
      beforeEach(() => engines.answers([{ text: 'the price is nine thousand', hears: 'nine' }]));
      const last = () => engines.requests().at(-1);

      test('never: no answer, until the caller leaves', async () => {
        engines.fail(engine, 'never');
        await askAndLeave(ask);
        assert.deepEqual([last().fault, last().status], ['never', null]);
      });

      test('gone: the connection breaks in the middle of the answer', async () => {
        engines.fail(engine, 'gone', { times: 1 });
        await assert.rejects(ask(), TypeError);
        assert.deepEqual([last().fault, last().status, last().hung_up], ['gone', 200, false], 'the caller did not leave: the engine did');
        assert.equal((await ask()).status, 200, 'the next one is whole');
      });

      test('broken: a 200 whose JSON stops in the middle', async () => {
        engines.fail(engine, 'broken');
        await assert.rejects(ask(), SyntaxError);
        assert.equal(last().status, 200);
      });

      test('stalls: half of the answer, then nothing until the caller leaves', async () => {
        engines.fail(engine, 'stalls');
        await askAndLeave(ask);
        while (!last().hung_up) await new Promise((done) => { setTimeout(done, 5); });
        assert.deepEqual([last().fault, last().status], ['stalls', 200]);
      });

      test('empty: a 200 without a word, as if nobody spoke', async () => {
        engines.fail(engine, 'empty', { times: 1 });
        const { status, json } = await ask();
        assert.deepEqual([status, textOf(json), last().fault], [200, '', 'empty']);
        assert.notEqual(textOf((await ask()).json), '');
      });

      test('nonsense: a good answer in shape, with words and a number that nobody said', async () => {
        engines.fail(engine, 'nonsense');
        const { status, json } = await ask();
        assert.equal(status, 200);
        assert.match(textOf(json), /^zub 88 zub 88 .*percent/);
      });

      test('no-key, no-money, busy and down: the engine\'s own refusals, and the request is kept whole', async () => {
        for (const [fault, status] of [['no-key', 401], ['no-money', money], ['busy', 429], ['down', down]]) {
          engines.fail(engine, fault);
          assert.equal((await ask()).status, status, fault);
          assert.equal(last().fault, fault);
          assert.ok(last().body.length > 32_000);
        }
      });

      test('repeats: an error that says the key, the question\'s texts and the clip\'s words again', async () => {
        engines.fail(engine, 'repeats');
        const { status, json } = await ask();
        assert.equal(status, 400);
        for (const secret of [KEY, 'the price is nine thousand']) assert.ok(JSON.stringify(json).includes(secret), secret);
      });

      test('busy says how long to wait, in seconds, where the engine says it or the test does', async () => {
        const waits = [];
        for (const ms of [undefined, 2500]) {
          engines.fail(engine, 'busy', { ms });
          waits.push((await ask()).headers.get('retry-after'));
        }
        assert.deepEqual(waits, [wait, '3']);
      });
    });
  }

  describe('the fault "repeats"', () => {
    const again = async (engine, ask, options) => {
      engines.fail(engine, 'repeats', options);
      const { status, json } = await ask();
      return { status, says: JSON.stringify(json) };
    };
    const holds = ({ status, says }, secrets) => {
      assert.equal(status, 400, says.slice(0, 200));
      for (const secret of [KEY, ...secrets]) assert.ok(says.includes(secret), secret.slice(0, 60));
    };

    test('says the words of the row that would have given the answer, however the row found the clip', async () => {
      const [first, second] = [wav(1), wav(2)];
      const other = { engine: 'azure-mai', text: 'the words of another engine' };
      engines.answers([other, { phrases: [{ text: 'my name is Khalid' }, { text: 'call me on Sunday', words: [{ text: 'soon' }] }] }]);
      holds(await again('scribe-v3', () => scribe(first)), ['my name is Khalid', 'call me on Sunday', 'soon']);
      engines.answers([other, { clip: clipOf(second).sha256, text: 'the second clip' }, { lang: 'ar', text: 'the Arabic words' }, { lang: 'en', text: 'the English words' }]);
      const { says } = await again('scribe-v3', () => scribe(first));
      assert.deepEqual([says.includes('the English words'), says.includes('the Arabic words'), says.includes('another engine')], [true, false, false]);
      holds(await again('scribe-v3', () => scribe(second)), ['the second clip']);
      engines.answers([{ asks: 'eleven', hears: 'eleven' }, { asks: 'nine', hears: 'nine riyals' }]);
      holds(await again('gpt-6.3-astra', () => astra(first)), ['nine riyals', 'Two programs wrote different words']);
    });

    test('says every text of the request, however long, but not its sound', async () => {
      engines.answers([{ text: 'hello', hears: 'nine' }]);
      const long = 'Farah Khan and Sons, '.repeat(200);
      holds(await again('scribe-v3', () => scribe(wav(1), { note: long })), [long, 'hello']);
      const sound = wav(1).toString('base64');
      for (const [engine, ask] of [['gemini-3.8-flash', () => gemini(wav(1), { ask: `${long}${question('seven', 'nine')}` })], ['gpt-6.3-astra', () => astra(wav(1), { ask: `${long}${question('seven', 'nine')}` })]]) {
        const said = await again(engine, ask);
        holds(said, [long]);
        assert.equal(said.says.includes(sound.slice(0, 200)), false, 'the sound');
      }
    });

    test('says the id in an address and the words of a finished job, and takes and deletes nothing', async () => {
      engines.answers([{ clip: 1, text: 'the price is nine thousand' }]);
      const send = (sound) => form('/v1/files', { Authorization: `Bearer ${KEY}` }, sound, {});
      const { id: file } = (await send(wav(1))).json;
      const { id } = (await call('POST', '/v1/transcriptions', { model: 'stt-async-v6', file_id: file })).json;
      while ((await call('GET', `/v1/transcriptions/${id}`)).json.status !== 'completed') await new Promise((done) => { setTimeout(done, 5); });
      const before = engines.copies();
      holds(await again('soniox-async-v6', () => call('GET', `/v1/transcriptions/${id}/transcript`)), [id, 'the price is nine thousand']);
      holds(await again('soniox-async-v6', () => call('DELETE', `/v1/files/${file}`)), [file]);
      holds(await again('soniox-async-v6', () => send(wav(1))), ['the price is nine thousand']);
      assert.equal((await again('soniox-async-v6', () => send(wav(2)))).status, 500, 'a file whose clip has no row');
      assert.deepEqual(engines.copies(), before);
    });

    test('is a mistake of the test when there is nothing to say again', async () => {
      engines.answers([{ clip: 1, text: '' }, { clip: 2, text: 'hello' }]);
      for (const [ask, why] of [
        [() => scribe(wav(1)), /the row of this clip has no words/],
        [() => scribe(wav(3)), /no row fits this clip/],
        [() => scribe(wav(2), {}, { key: null }), /scribe-v3 refuses this request itself, with a 401/],
        [() => scribe(wav(2), { model_id: 'scribe_v1' }), /scribe-v3 refuses this request itself, with a 4/],
      ]) {
        const { status, says } = await again('scribe-v3', ask);
        assert.equal(status, 500);
        assert.match(says, why);
      }
    });
  });

  test('a fault can break one kind of request only', async () => {
    engines.answers([{ text: 'hello' }]);
    engines.fail('scribe-v3', 'busy', { on: 'DELETE', times: 2 });
    const { transcription_id: id } = (await scribe(wav(1))).json;
    const erase = async () => (await fetch(`${engines.address}/v1/speech-to-text/transcripts/${id}`, { method: 'DELETE', headers: { 'xi-api-key': KEY } })).status;
    assert.deepEqual([await erase(), await erase(), await erase()], [429, 429, 200]);
    assert.equal(engines.fail('scribe-v3', 'gone', { on: 'POST /v1/speech-to-text' }).on, 'POST /v1/speech-to-text');
    assert.throws(() => engines.fail('scribe-v3', 'busy', { on: 'GET' }), /scribe-v3 has no GET; it has POST \/v1\/speech-to-text, DELETE/);
    assert.throws(() => engines.fail('scribe-v3', 'refuses'), /scribe-v3 has no fault refuses/);
    assert.throws(() => engines.fail('scribe-v3', 'stops'), /scribe-v3 has no fault stops/);
  });

  test('two kinds of request can be broken at once: the clip is late, and its delete is refused', async () => {
    engines.answers([{ text: 'hello' }]);
    engines.fail('scribe-v3', 'slow', { ms: 60 });
    engines.fail('scribe-v3', 'busy', { on: 'DELETE' });
    const start = performance.now();
    const { transcription_id: id } = (await scribe(wav(1))).json;
    assert.ok(performance.now() - start >= 55);
    const erase = async () => (await fetch(`${engines.address}/v1/speech-to-text/transcripts/${id}`, { method: 'DELETE', headers: { 'xi-api-key': KEY } })).status;
    assert.equal(await erase(), 429, 'the more exact one wins');
    engines.fail('scribe-v3', 'down', { on: 'DELETE' });
    assert.equal(await erase(), 503, 'a new one takes the place of the one for the same kind');
    engines.mend('scribe-v3');
    assert.equal(await erase(), 200);
  });

  test('one engine writes a wrong number while the other is right, and a fault of one leaves the other whole', async () => {
    engines.answers([{ clip: 1, engine: 'azure-mai', text: 'the price is seven thousand' }, { clip: 1, text: 'the price is nine thousand' }]);
    assert.equal((await mai(wav(1))).json.phrases[0].text, 'the price is seven thousand');
    assert.equal((await assemblyai(pcm(1))).json.text, 'the price is nine thousand');
    engines.fail('azure-mai', 'no-key');
    assert.deepEqual([(await mai(wav(1))).status, (await assemblyai(pcm(1))).status], [401, 200]);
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
      for (const words of [[], 'nine', [{}], ['nine']]) assert.throws(() => engines.answers([{ text: 'nine', words }]), /row 1 has words that are not a list/);
      assert.throws(() => engines.answers([{ phrases: [{}] }]), /row 1 has a phrase without a text/);
      assert.throws(() => engines.answers([{ text: 'a', conf: 1 }]), /row 1 has "conf"/);
      assert.throws(() => engines.answers([{ clip: 1 }]), /row 1 has no text/);
      assert.throws(() => engines.answers([{ text: 'a', engine: 'azure' }]), /no engine azure; there are azure-mai, /);
      assert.throws(() => engines.answers({ text: 'a' }), /a list of rows/);
    });
  });

  describe('the fault "slow"', () => {
    beforeEach(() => engines.answers([{ text: 'hello' }]));

    test('is 5 seconds when no number is given, and a driver that gives up sooner is seen leaving', async () => {
      assert.deepEqual(engines.fail('azure-mai', 'slow'), { engine: 'azure-mai', fault: 'slow', ms: 5000 });
      await askAndLeave((options) => mai(wav(1), definition(), options));
      const [kept] = engines.requests();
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
      assert.throws(() => engines.fail('azure-mai', 'sloow'), /no fault sloow; there are slow, never, /);
      assert.throws(() => engines.fail('nobody', 'slow'), /no engine nobody/);
      assert.throws(() => engines.fail('azure-mai', 'slow', { ms: -1 }), /ms is a number from 0/);
      assert.throws(() => engines.fail('azure-mai', 'never', { ms: 5 }), /the fault never takes no ms/);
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
      assert.deepEqual([second.n, second.status, second.clip.loudest], [2, 401, 6], 'a refused one is kept too, and its clip has left the house as well');
    });

    test('a marker is found wherever it left the house, and only there', async () => {
      engines.answers([{ text: 'hello' }]);
      const marker = 'علامة-7731';
      await mai(wav(1), definition({ phraseList: { phrases: [marker] } }));
      await mai(wav(1), JSON.stringify(definition({ phraseList: { phrases: [marker] } })).replace(/[^\0-\x7f]/g, (c) => `\\u${c.charCodeAt(0).toString(16).padStart(4, '0')}`));
      await mai(wav(1), definition(), { path: `${MAI}&title=${encodeURIComponent(marker)}` });
      await mai(wav(1), definition(), { key: 'pretend-marker-in-a-header' });
      await mai(wav(1));
      await fetch(`${engines.address}/v1/nobody-lives-here`, { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify({ deep: [{ note: marker }] }) });
      assert.deepEqual(engines.holding(marker).map((request) => request.n), [1, 2, 3, 6]);
      assert.deepEqual(engines.holding(marker, { engine: 'azure-mai' }).map((request) => request.n), [1, 2, 3]);
      assert.deepEqual(engines.holding('pretend-marker-in-a-header').map((request) => request.n), [4]);
      assert.deepEqual(engines.holding('nothing like it'), []);
      assert.deepEqual([engines.requests().at(-1).engine, engines.requests().at(-1).status], [null, 404], 'a request to no engine is kept too');
    });
  });

  describe('what left the house', () => {
    beforeEach(() => engines.answers([{ text: 'hello', hears: 'nine' }]));

    test('the clip is known whatever became of the request: refused, no key, a wrong address, a broken form', async () => {
      for (const fault of ['busy', 'no-key', 'no-money', 'down', 'never']) {
        engines.fail('scribe-v3', fault);
        await (fault === 'never' ? askAndLeave((options) => scribe(wav(7), {}, options)) : scribe(wav(7)));
        assert.equal(engines.requests().at(-1).clip.loudest, 7, fault);
      }
      engines.mend('scribe-v3');
      engines.fail('gemini-3.8-flash', 'refuses');
      await gemini(wav(7));
      await openai(wav(7), {}, { key: null });
      await scribe(wav(7), {}, { path: '/v1/some-other-address' });
      await scribe(null, { note: new Blob([wav(7)], { type: 'audio/wav' }) });
      assert.deepEqual(engines.requests().slice(-4).map(({ status, clip }) => [status, clip.loudest]), [[200, 7], [401, 7], [404, 7], [400, 7]]);
      await scribe(null);
      assert.equal(engines.requests().at(-1).clip, null, 'none was sent');
    });

    test('a second clip in one request is seen', async () => {
      await scribe(wav(1), { more: new Blob([wav(2)], { type: 'audio/wav' }) });
      assert.deepEqual(engines.requests()[0].clips.map((clip) => clip.loudest), [1, 2]);
      const two = [1, 2].map((clip) => ({ inlineData: { mimeType: 'audio/wav', data: wav(clip).toString('base64') } }));
      await fetch(`${engines.address}/v1/elsewhere`, { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify({ two, as: `data:audio/wav;base64,${wav(3).toString('base64')}` }) });
      assert.deepEqual(engines.requests()[1].clips.map((clip) => clip.loudest), [1, 2, 3]);
    });

    test('a marker is found inside JSON that stands in a text, in a header as UTF-8 and in a coded file name', async () => {
      const marker = 'خالد';
      const escaped = [...marker].map((letter) => `\\u${letter.charCodeAt(0).toString(16).padStart(4, '0')}`).join('');
      await gemini(wav(1), { ask: `The file says {"name": "${escaped}"}. ${question('seven', 'nine')}` });
      await new Promise((done, failed) => {
        const body = `--b\r\ncontent-disposition: form-data; name="file"; filename*=UTF-8''${encodeURIComponent(marker)}.wav\r\n\r\nx\r\n--b--`;
        const sent = httpRequest(engines.address, { method: 'POST', headers: { 'content-type': 'multipart/form-data; boundary=b' } }, (answer) => answer.resume().once('end', done));
        sent.once('error', failed).end(body);
      });
      await fetch(engines.address, { headers: { 'x-note': Buffer.from(marker).toString('latin1') } });
      assert.deepEqual(engines.holding(marker).map((request) => request.n), [1, 2, 3]);
    });

    test('a key that may be a real one is not kept and not answered', async () => {
      const { status, json } = await mai(wav(1), definition(), { key: 'c0ffee-a-real-one' });
      assert.equal(status, 500);
      assert.match(json.error, /does not say "test" or "pretend"/);
      await fetch(`${engines.address}/v1beta/models/x:generateContent?key=c0ffee-a-real-one&alt=json`);
      assert.deepEqual(engines.holding('c0ffee'), []);
      assert.ok(engines.requests()[1].path.endsWith('?key=(left out: it may be a real key)&alt=json'));
    });

    test('a real key is not kept wherever its name says that it is one', async () => {
      const real = 'c0ffee-a-real-one';
      const post = async (path, headers, body) => { const answer = await fetch(engines.address + path, { method: 'POST', headers, body }); return [answer.status, (await answer.json()).error]; };
      /** Header by header, as `fetch` would not send them. */
      const raw = (headers) => new Promise((done, failed) => {
        const sent = httpRequest(`${engines.address}/v1/transcribe`, { method: 'POST' }, (answer) => { answer.resume(); done([answer.statusCode, 'this key does not say']); });
        for (const [name, value] of headers) sent.setHeader(name, value);
        sent.once('error', failed).end();
      });
      const inForm = (name, value) => { const sent = new FormData(); sent.set(name, value); return sent; };
      const json = { 'content-type': 'application/json' };
      const asked = [
        ...['key', 'access_token', 'xi-api-key', 'subscription-key', 'apiKey', 'a%70i_key', 'auth'].map((name) => () => post(`/v1/transcribe?a=1&${name}=${real}`)),
        ...['x-other-key', 'Cookie', 'X-Auth-Token', 'proxy-authorization'].map((name) => () => raw([[name, real]])),
        () => raw([['cookie', `session=test-1; other=${real}`]]),
        () => raw([['x-api-key', [KEY, real]]]),
        () => raw([['authorization', [KEY, real]]]),
        () => post('/v1/transcribe', {}, inForm('api_key', real)),
        () => post('/v1/transcribe', {}, inForm('config', JSON.stringify({ deep: [{ token: real }] }))),
        () => post('/v1/transcribe', {}, new URLSearchParams({ client_secret: real })),
        () => post('/v1/transcribe', json, JSON.stringify({ api_key: [real] })),
        () => post('/v1/transcribe', json, JSON.stringify({ api_key: real }).replace('c0ffee', '\\u00630ffee')),
        () => post('/v1/transcribe', json, JSON.stringify({ text: JSON.stringify({ 'x-api-key': real }) })),
      ];
      for (const [i, ask] of asked.entries()) {
        const [status, error] = await ask();
        assert.equal(status, 500, `request ${i + 1}`);
        assert.match(error, /this key does not say/);
      }
      // What cannot be read is not answered as a key, and is not kept either.
      await post('/v1/transcribe', json, `{"api_key": "${real}"`);
      await post('/v1/transcribe', json, `{"api_key": "${real}", "api_key": "${KEY}"}`);
      await post('/v1/transcribe', { 'content-type': 'multipart/form-data; boundary=b' }, `--b\r\ncontent-disposition: form-data; name="api_key"\r\n\r\n${real}`);
      assert.equal(engines.requests().length, asked.length + 3);
      for (const text of [real, '0ffee-a-real']) assert.deepEqual(engines.holding(text), []);
      const shown = await (await fetch(`${engines.address}/_pretend/requests`)).text();
      assert.equal(shown.includes('0ffee-a-real'), false);
    });

    test('names that only look like a key, and made-up keys, are kept as they came', async () => {
      const body = JSON.stringify({ max_tokens: 100, tokens: 'five', keywords: ['one'], key_terms: 'two', author: 'three', prompt_cache_key: 'four', context: { general: [{ key: 'domain', value: 'Health' }] } }, null, 1);
      const answer = await fetch(`${engines.address}/v1/elsewhere?max_tokens=100&keyterms=Khan&token=7&api_key=test-1`, { method: 'POST', headers: { 'content-type': 'application/json', 'idempotency-key': 'clip-1', cookie: 'session=test-2', authorization: `Bearer ${KEY}` }, body });
      assert.equal(answer.status, 404, 'an unknown address, and no word of a key');
      const [kept] = engines.requests();
      assert.equal(kept.path, '/v1/elsewhere?max_tokens=100&keyterms=Khan&token=7&api_key=test-1');
      assert.deepEqual([kept.headers['idempotency-key'], kept.headers.cookie, kept.headers.authorization], ['clip-1', 'session=test-2', `Bearer ${KEY}`]);
      assert.equal(kept.body.toString(), body, 'to the last byte');
    });

    test('the form of an answer may ask for a key, and what stands in a form where a kind belongs may still be one', async () => {
      const asked = (key) => fetch(`${engines.address}/v1/messages`, {
        method: 'POST', headers: { 'x-api-key': KEY, 'anthropic-version': '2023-06-01', 'content-type': 'application/json' },
        body: JSON.stringify({ model: 'claude-haiku-5-5', max_tokens: 9, messages: [{ role: 'user', content: 'x' }], output_config: { format: { type: 'json_schema', schema: { type: 'object', properties: { key } } } } }),
      }).then(({ status }) => status);
      engines.answers([{ engine: 'claude-messages', writes: '{}' }]);
      assert.equal(await asked({ type: 'string' }), 200);
      for (const key of [{ type: 'c0ffee-a-real-one' }, { type: 'string', default: 'c0ffee-a-real-one' }, 'string']) assert.equal(await asked(key), 500, JSON.stringify(key));
      assert.deepEqual(engines.holding('c0ffee-a-real-one'), []);
    });

    test('can be read without the sound, which is long', async () => {
      await mai(wav(1));
      const [kept] = await (await fetch(`${engines.address}/_pretend/requests?sound=no`)).json();
      assert.deepEqual([kept.clip.loudest, kept.parts.find((part) => part.name === 'audio').bytes], [1, wav(1).length]);
      await gemini(wav(1));
      const [, judged] = await (await fetch(`${engines.address}/_pretend/requests?sound=no`)).json();
      assert.match(JSON.parse(judged.body.text).contents[0].parts[0].inlineData.data, /^\(\d+ characters of base64\)$/);
    });
  });

  test('no request ends the program', async () => {
    engines.answers([{ text: 'hello', hears: 'nine' }]);
    const wrong = [null, 7, 'text', [], {}, [7], { contents: 7 }, { contents: [null] }, { contents: [{ parts: [{ inlineData: [] }] }] }, { generationConfig: 7, contents: [{ parts: [{ inlineData: { data: 'AAAA' } }] }] }];
    for (const value of wrong) {
      const sent = JSON.stringify(value);
      await mai(wav(1), sent);
      await assemblyai(pcm(1), sent);
      const { status } = await fetch(`${engines.address}/v1beta/models/gemini-3.8-flash:generateContent`, { method: 'POST', body: sent, headers: { 'x-goog-api-key': KEY } });
      assert.ok(status >= 400, sent);
    }
    const deep = await fetch(`${engines.address}/v1/responses`, { method: 'POST', body: '['.repeat(100_000) + ']'.repeat(100_000), headers: { authorization: `Bearer ${KEY}` } });
    const { status, body } = engines.requests().at(-1);
    assert.deepEqual([deep.status, status, body.toString()], [500, 500, '(left out: this request could not be read, so it may hold a real key)']);
    assert.equal((await mai(wav(1))).status, 200);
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
    for (const [args, said] of [[['--fail', 'azure-mai=sloow'], /there is no fault sloow/], [['--port', 'x'], /--port is a number/], [['--answers', '/no/such/file'], /no such file/i]]) {
      const run = spawn(process.execPath, [cli, ...args], { stdio: ['ignore', 'ignore', 'pipe'], timeout: 10_000 });
      let error = '';
      run.stderr.on('data', (piece) => { error += piece; });
      const [code] = await once(run, 'close');
      assert.equal(code, 2);
      assert.match(error, said);
    }
  });
});
