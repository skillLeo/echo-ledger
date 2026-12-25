// Whisper large v3 at Groq, as its pages describe it, read on 25 December 2026:
//   https://console.groq.com/docs/speech-to-text and https://console.groq.com/docs/api-reference#audio-transcription
//   https://console.groq.com/docs/errors, https://console.groq.com/docs/spend-limits and /docs/rate-limits beside it
//
// Its odd sides are kept on purpose: it writes a stock phrase where nobody speaks, and only the numbers of the segment say
// so; no word says how sure it is, only a whole segment, as a logarithm; a text starts with a space; the spend limit is a
// 400. What the pages do not say is marked "guessed": they show no whole answer.

import { randomUUID } from 'node:crypto';
import { Mistake } from '../mistake.mjs';
import { formOf, isLanguage, soundKind } from '../read.mjs';
import { logOf, phrasesOf } from '../said.mjs';

const MODELS = ['whisper-large-v3', 'whisper-large-v3-turbo'];
const FORMATS = ['json', 'text', 'verbose_json'];
const LARGEST = 25 * 1024 * 1024;
const SHORTEST_MS = 10;

const refuse = (status, type, message, { code, headers } = {}) => ({ status, json: { error: { message, type, ...(code && { code }) } }, headers });
const invalid = (message) => refuse(400, 'invalid_request_error', message);

function transcribe({ parts, pick }) {
  const form = formOf(parts);
  const file = form.file('file');
  if (form.text('url') !== undefined) throw new Mistake('this pretend Groq fetches nothing, so it cannot play url: send the clip as file');
  if (!file?.body.length) return invalid('file or url is required');
  const model = form.text('model');
  if (!MODELS.includes(model)) return refuse(404, 'invalid_request_error', `The model \`${model}\` does not exist or you do not have access to it.`);
  if (file.body.length > LARGEST) return refuse(413, 'invalid_request_error', 'Request Entity Too Large');
  if (soundKind(file.body) === null) return invalid('file must be one of the following types: [flac mp3 mp4 mpeg mpga m4a ogg wav webm]');
  const format = form.text('response_format') ?? 'json';
  if (!FORMATS.includes(format)) return invalid(`response_format must be one of ${FORMATS.join(', ')}`);
  const times = form.list('timestamp_granularities[]');
  if (times.some((one) => !['word', 'segment'].includes(one))) return invalid('timestamp_granularities takes word and segment');
  if (times.length && format !== 'verbose_json') return invalid('timestamp_granularities needs response_format verbose_json');
  const language = form.text('language');
  if (language !== undefined && (language.length !== 2 || !isLanguage(language))) return invalid(`language ${language} is not supported`);
  const temperature = Number(form.text('temperature') ?? 0);
  if (!(temperature >= 0 && temperature <= 1)) return invalid('temperature is between 0 and 1');
  // "224 tokens": Whisper reads the end of a longer one, and does not say so.

  const { row, ms } = pick(file.body, { languages: [language].filter(Boolean) });
  if (ms < SHORTEST_MS) return invalid('Audio file is too short. Minimum audio length is 0.01 seconds.');
  if (!row) return null;
  // Nobody spoke, but the model writes what it often read at the end of a film.
  const silent = !row.nothing && !row.phrases && row.text === '';
  const phrases = phrasesOf(silent ? { text: 'Thank you.', confidence: 0.2 } : row, ms);
  const text = phrases.map((phrase) => ` ${phrase.text}`).join('');
  const x_groq = { id: `req_${randomUUID().replaceAll('-', '').slice(0, 26)}` };
  if (format === 'text') return { status: 200, text, headers: { 'content-type': 'text/plain; charset=utf-8' } };
  if (format === 'json') return { status: 200, json: { text, x_groq } };
  const said = phrases.map((phrase) => ({ ...phrase, timed: phrase.words.filter((word) => word.start_ms !== undefined) }));
  return {
    status: 200,
    json: {
      task: 'transcribe',
      language: new Intl.DisplayNames(['en'], { type: 'language' }).of(phrases[0]?.locale ?? language ?? 'en'),
      duration: ms / 1000,
      text,
      ...(times.includes('word') && { words: said.flatMap(({ timed }) => timed.map((word) => ({ word: word.text, start: word.start_ms / 1000, end: word.end_ms / 1000 }))) }),
      // Segments are there unless only words were asked for.
      ...((times.length === 0 || times.includes('segment')) && {
        segments: said.map((phrase, id) => ({
          id,
          seek: 0,
          start: (phrase.timed[0]?.start_ms ?? 0) / 1000,
          end: (phrase.timed.at(-1)?.end_ms ?? ms) / 1000,
          text: ` ${phrase.text}`,
          tokens: Array.from(phrase.words, (_, i) => 50365 + i),
          temperature,
          avg_logprob: silent ? -1.4 : logOf(phrase.confidence ?? 0.9),
          compression_ratio: silent ? 0.56 : 1.3,
          no_speech_prob: silent ? 0.93 : 0.01,
        })),
      }),
      x_groq,
    },
  };
}

export default {
  id: 'groq-whisper',
  key: { header: 'authorization', prefix: 'Bearer ' },
  wrong: invalid,
  routes: { 'POST /openai/v1/audio/transcriptions': transcribe },
  refuse: {
    key: refuse(401, 'invalid_request_error', 'Invalid API Key', { code: 'invalid_api_key' }),
    // "Will return a 400 with code blocked_api_access."
    money: refuse(400, 'invalid_request_error', 'API access is blocked: the spend limit is reached.', { code: 'blocked_api_access' }),
    busy: refuse(429, 'rate_limit_error', 'Rate limit reached for the model.', { headers: { 'retry-after': '2' } }),
    down: refuse(503, 'service_unavailable', 'The server is not ready to handle the request.'),
  },
};
