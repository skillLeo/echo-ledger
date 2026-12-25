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
  const openai = (sound, fields = {}, { key = `Bearer ${KEY}`, signal } = {}) => form('/v1/audio/transcriptions', key ? { Authorization: key } : {}, sound, { model: 'gpt-transcribe', 'languages[]': 'en', 'include[]': 'logprobs', ...fields }, signal);

  /** The judge's question: the sentence with its gap, and the two readings. */
  const question = (a, b) => `Two programs wrote different words at one place.\nSentence: "the price is ___"  A: "${a}"  B: "${b}"\nAnswer as JSON.`;
  const JSON_ONLY = { responseFormat: { text: { mimeType: 'APPLICATION_JSON', schema: { type: 'object' } } }, thinkingConfig: { thinkingLevel: 'low' } };
  async function gemini(sound, { ask = question('seven', 'nine'), config = JSON_ONLY, store = false, data, model = 'gemini-3.8-flash', mime = 'audio/wav', key = KEY, signal } = {}) {
    const body = { contents: [{ role: 'user', parts: [{ inlineData: { mimeType: mime, data: data ?? sound.toString('base64') } }, { text: ask }] }], generationConfig: config, store };
    const answer = await fetch(`${engines.address}/v1beta/models/${model}:generateContent`, { method: 'POST', body: JSON.stringify(body), signal, headers: { 'content-type': 'application/json', ...(key && { 'x-goog-api-key': key }) } });
    return { status: answer.status, headers: answer.headers, json: await answer.json() };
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
      assert.throws(() => engines.fail('scribe-v3', 'slow', { missing: 5 }), /for the faults gone and broken/);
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

  // Everything that can go wrong with an engine: it stops (never, gone, down), is slow, writes nonsense or broken JSON, the
  // key is taken away, the money is used up. `money` and `wait` are what this engine sends for no-money, and for busy as Retry-After.
  for (const { engine, ask, textOf, money, wait } of [
    { engine: 'azure-mai', ask: (options) => mai(wav(1), definition(), options), textOf: (json) => json.combinedPhrases.map((phrase) => phrase.text).join(' '), money: 403, wait: null },
    { engine: 'assemblyai-sync', ask: (options) => assemblyai(pcm(1), {}, options), textOf: (json) => json.text, money: 402, wait: '1' },
    { engine: 'scribe-v3', ask: (options) => scribe(wav(1), {}, options), textOf: (json) => json.text, money: 402, wait: null },
    { engine: 'gpt-transcribe', ask: (options) => openai(wav(1), {}, options), textOf: (json) => json.text, money: 429, wait: null },
    { engine: 'gemini-3.8-flash', ask: (options) => gemini(wav(1), options), textOf: (json) => { const text = written(json); return text && JSON.parse(text).words; }, money: 402, wait: null },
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
        for (const [fault, status] of [['no-key', 401], ['no-money', money], ['busy', 429], ['down', 503]]) {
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

  test('a fault can break one kind of request only', async () => {
    engines.answers([{ text: 'hello' }]);
    engines.fail('scribe-v3', 'busy', { on: 'DELETE', times: 2 });
    const { transcription_id: id } = (await scribe(wav(1))).json;
    const erase = async () => (await fetch(`${engines.address}/v1/speech-to-text/transcripts/${id}`, { method: 'DELETE', headers: { 'xi-api-key': KEY } })).status;
    assert.deepEqual([await erase(), await erase(), await erase()], [429, 429, 200]);
    assert.equal(engines.fail('scribe-v3', 'gone', { on: 'POST /v1/speech-to-text' }).on, 'POST /v1/speech-to-text');
    assert.throws(() => engines.fail('scribe-v3', 'busy', { on: 'GET' }), /scribe-v3 has no GET; it has POST \/v1\/speech-to-text, DELETE/);
    assert.throws(() => engines.fail('scribe-v3', 'refuses'), /scribe-v3 has no fault refuses/);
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
