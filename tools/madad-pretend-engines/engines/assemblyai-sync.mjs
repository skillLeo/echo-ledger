// AssemblyAI's Sync API, as its page describes it, read on 25 December 2026:
//   https://www.assemblyai.com/docs/llms-full/sync-stt-1.txt
//
// Its odd sides are kept on purpose: words are always there, but their times only with `timestamps`; a word it cannot
// place has no times at all (a row can say so: a word without start_ms and end_ms); a word is written without the comma
// it has in the text; `sample_rate` or `channels` make any sound raw samples. What the page does not say is marked "guessed".

import { randomUUID } from 'node:crypto';
import { jsonOf, soundKind } from '../read.mjs';
import { phrasesOf } from '../said.mjs';

const LANGUAGES = ['en', 'es', 'de', 'fr', 'it', 'pt', 'tr', 'nl', 'sv', 'no', 'da', 'fi', 'hi', 'vi', 'he', 'ur', 'en_au', 'ko', 'ca', 'gl', 'ru', 'ro', 'et', 'fa', 'yue', 'af', 'mr', 'zu', 'xh', 'nn', 'ar', 'ja', 'zh', 'en_uk'];
const RATES = [8000, 16000, 22050, 24000, 32000, 44100, 48000];
const FILES = ['audio/wav', 'audio/aac', 'audio/mpeg', 'audio/mp4', 'audio/ogg', 'audio/flac', 'audio/webm'];
const [SHORTEST_MS, LONGEST_MS] = [80, 1_200_000];

const refuse = (status, title, detail, headers) => ({ status, json: { status, title, detail }, headers: { 'content-type': 'application/problem+json', ...headers } });

function transcribe({ headers, parts, pick }) {
  // What comes without this header is not on the page; that it is refused so is guessed.
  if (headers['x-aai-model'] !== 'universal-3-6-pro') return refuse(400, 'Bad Request', 'the X-AAI-Model header is required');
  const audio = parts?.find((part) => part.name === 'audio');
  if (!audio) return refuse(400, 'Bad Request', 'the audio part is missing');
  const sent = parts.find((part) => part.name === 'config');
  const config = sent ? jsonOf(sent.body) : {};
  if (config === null || typeof config !== 'object' || Array.isArray(config)) return refuse(400, 'Bad Request', 'the config part is not valid JSON');
  const listed = (value) => Array.isArray(value) && value.every((one) => typeof one === 'string');
  if (config.keyterms_prompt !== undefined && !listed(config.keyterms_prompt)) return refuse(400, 'Bad Request', 'keyterms_prompt must be a list of texts');
  if (![config.sample_rate, config.channels].every((one) => one === undefined || (Number.isInteger(one) && one > 0))) return refuse(400, 'Bad Request', 'sample_rate and channels must be whole numbers');
  if (config.timestamps !== undefined && typeof config.timestamps !== 'boolean') return refuse(400, 'Bad Request', 'timestamps must be true or false');
  const terms = (config.keyterms_prompt ?? []).map((term) => term.trim()).filter(Boolean);
  if (terms.length > 100 || terms.join('').length > 8000) return refuse(400, 'Bad Request', 'keyterms_prompt takes 100 terms and 8000 characters');
  const languages = [config.language_codes ?? []].flat();
  if (languages.some((code) => !LANGUAGES.includes(code))) return refuse(400, 'Bad Request', `language_codes takes ${LANGUAGES.join(', ')}`);

  let raw;
  if (audio.mime === 'audio/pcm' || config.sample_rate !== undefined || config.channels !== undefined) {
    raw = { rate: config.sample_rate, channels: config.channels };
    if (!raw.rate || !raw.channels) return refuse(400, 'Bad Audio', 'raw PCM needs sample_rate and channels');
    if (audio.body.length % (2 * raw.channels)) return refuse(400, 'Bad Audio', 'the PCM data is misaligned');
    if (!RATES.includes(raw.rate)) return refuse(415, 'Unsupported Media Type', `sample rate ${raw.rate} is not supported`);
  } else if (!FILES.includes(audio.mime)) {
    return refuse(415, 'Unsupported Media Type', `${audio.mime} is not supported`);
  } else if (audio.mime === 'audio/wav' && soundKind(audio.body) !== 'wav') {
    return refuse(400, 'Bad Audio', 'malformed WAV');
  }
  const { row, ms } = pick(audio.body, { languages, raw });
  if (ms < SHORTEST_MS) return refuse(400, 'Audio Too Short', `audio duration ${ms} ms is below ${SHORTEST_MS} ms`);
  if (ms > LONGEST_MS) return refuse(413, 'Audio Too Large', `audio duration ${ms} ms exceeds limit ${LONGEST_MS} ms`);
  if (!row) return null;

  const phrases = phrasesOf(row, ms, (word) => word.replace(/^[("']+|[.,!?;:…،؛؟)"']+$/g, '') || word);
  const sure = row.confidence ?? phrases.find((phrase) => phrase.confidence !== undefined)?.confidence ?? 0.9;
  // Guessed for a clip without speech: an empty text, no words and a confidence of 0.
  return {
    status: 200,
    json: {
      text: phrases.map((phrase) => phrase.text).join(' '),
      words: phrases.flatMap((phrase) => phrase.words.map(({ text, start_ms, end_ms, confidence }) => ({
        text,
        ...(config.timestamps === true && start_ms !== undefined && { start: start_ms, end: end_ms }),
        confidence: confidence ?? phrase.confidence ?? sure,
      }))),
      confidence: phrases.length ? sure : 0,
      audio_duration_ms: ms,
      session_id: randomUUID(),
      request_time_ms: 243.7,
    },
  };
}

export default {
  id: 'assemblyai-sync',
  key: { header: 'authorization' },
  wrong: (message) => refuse(400, 'Bad Request', message),
  routes: { 'POST /v1/transcribe': transcribe },
  /** Opens the connection before the first clip. It needs no key. */
  open: { 'GET /v1/warm': () => ({ status: 200, json: { warm: 'toasty' } }) },
  refuse: {
    key: refuse(401, 'Unauthorized', 'missing or invalid API key'),
    // The page has no answer for an empty account: guessed.
    money: refuse(402, 'Payment Required', 'the account has no balance'),
    busy: refuse(429, 'Too Many Requests', 'over 200 requests per minute', { 'retry-after': '1' }),
    down: refuse(503, 'Capacity Exceeded', 'no capacity is free, try again shortly', { 'retry-after': '1' }),
  },
};
