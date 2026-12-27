// ElevenLabs Scribe v3, as its pages describe it, read on 25 December 2026:
//   https://elevenlabs.io/docs/api-reference/speech-to-text/convert
//   https://elevenlabs.io/docs/api-reference/speech-to-text/delete
//   https://elevenlabs.io/docs/eleven-api/resources/errors and the file openapi.json beside them
//
// Its odd sides are kept on purpose: the spaces between the words are "words" too; how sure it is comes as a logarithm
// (`logprob`, 0 is certain); noises come as text unless tag_audio_events is false; the transcript stays with the vendor
// until it is deleted, and its id stands at the end of the answer. What the pages do not say is marked "guessed".

import { randomUUID } from 'node:crypto';
import { formOf, isLanguage, soundKind } from '../read.mjs';
import { logOf, phrasesOf } from '../said.mjs';

const refuse = (status, type, code, message, param = null) => ({
  status,
  json: { detail: { type, code, message, status: code, request_id: '3c807fc4c3a1705f9638ecc764a91c01', param } },
});
const invalid = (param, message) => refuse(400, 'validation_error', 'invalid_parameters', message, param);
/** The reference has a list of these for a 422; the page of errors has an object for a 400. */
const misread = (name, msg, type) => ({ status: 422, json: { detail: [{ loc: ['body', name], msg, type }] } });
/** The fields with a fixed list of values. */
const VALUES = {
  timestamps_granularity: ['none', 'word', 'character'],
  numbers_format: ['digits', 'words'],
  file_format: ['pcm_s16le_16', 'other'],
  ...Object.fromEntries(['diarize', 'tag_audio_events', 'no_verbatim', 'use_multi_channel'].map((name) => [name, ['true', 'false']])),
};

function transcribe({ query, parts, pick, store }) {
  const form = formOf(parts);
  const model = form.text('model_id');
  if (model === undefined) return misread('model_id', 'Field required', 'missing');
  if (model !== 'scribe_v3') return invalid('model_id', `'${model}' is not one of the models this pretend engine plays: scribe_v3.`);
  const sound = form.file('file')?.body;
  if (!sound?.length) return invalid('file', 'Exactly one of the file or cloud_storage_url parameters must be provided.');
  // "May only be used by enterprise customers"; what everybody else gets is guessed.
  if (query.get('enable_logging') === 'false') return invalid('enable_logging', 'Zero retention mode is only available to enterprise customers.');
  const wrong = Object.keys(VALUES).find((name) => ![undefined, ...VALUES[name]].includes(form.text(name)));
  if (wrong) return misread(wrong, `Input should be ${VALUES[wrong].map((value) => `'${value}'`).join(' or ')}`, 'enum');
  // A list is the same field several times. "A JSON array sent as a single string is not accepted."
  const languages = [form.text('language_code'), ...form.list('secondary_language_codes')].filter((code) => code !== undefined);
  if (languages.some((code) => !isLanguage(code))) return invalid('language_code', 'The language code is not an ISO 639-1 or ISO 639-3 code.');
  const terms = form.list('keyterms');
  if (terms.length > 1000 || terms.some((term) => term.length > 50 || term.trim().split(/\s+/).length > 5 || /[<>{}[\]\\]/.test(term))) return invalid('keyterms', 'keyterms takes 1000 terms of 50 characters and 5 words, without < > { } [ ] \\.');
  const granularity = form.text('timestamps_granularity') ?? 'word';
  const raw = form.text('file_format') === 'pcm_s16le_16' ? { rate: 16000, channels: 1 } : undefined;
  if (!raw && soundKind(sound) === null) return invalid('file', 'The file is not a sound or video file.');

  const { row, ms } = pick(sound, { languages, raw });
  if (ms < 100) return invalid('file', 'The audio is shorter than 100 ms.');
  if (!row) return null;

  const phrases = phrasesOf(row, ms);
  // Sounds that are no words are written down unless the request says no: guessed how this one reads and where it stands.
  const noise = !row.nothing && form.text('tag_audio_events') !== 'false' && { text: '(noise)', start_ms: 0, end_ms: 0, type: 'audio_event', confidence: 0.9 };
  if (noise) phrases.unshift({ text: noise.text, words: [noise] });
  const seconds = (from, to) => (granularity === 'none' || from === undefined ? {} : { start: from / 1000, end: to / 1000 });
  const words = phrases.flatMap((phrase) => phrase.words.map(({ text, type = 'word', start_ms, end_ms, confidence }) => ({
    text,
    ...seconds(start_ms, end_ms),
    type,
    logprob: logOf(confidence ?? phrase.confidence ?? 0.9),
    speaker_id: null,
  })));
  const transcription_id = randomUUID().replaceAll('-', '').slice(0, 20);
  store.keep('transcript', transcription_id);
  return {
    status: 200,
    json: {
      language_code: phrases.find((phrase) => phrase.locale)?.locale ?? languages[0] ?? 'en',
      language_probability: 0.98,
      text: phrases.map((phrase) => phrase.text).join(' '),
      words: words.flatMap((word, i) => (i === 0 ? [word] : [{ text: ' ', ...seconds((words[i - 1].end ?? 0) * 1000, (word.start ?? 0) * 1000), type: 'spacing', logprob: 0, speaker_id: null }, word])),
      audio_duration_secs: ms / 1000,
      // "Nullable": then nobody can delete the copy.
      transcription_id: row.id === null ? null : transcription_id,
    },
  };
}

/** The page names a 200 with any body, and a 422; what an unknown id gets is guessed. */
function remove({ params, store }) {
  return store.drop('transcript', params.id)
    ? { status: 200, json: { message: 'Delete completed successfully.' } }
    : refuse(404, 'not_found', 'transcript_not_found', `The transcript ${params.id} was not found.`);
}

export default {
  id: 'scribe-v3',
  key: { header: 'xi-api-key' },
  wrong: (message) => invalid(null, message),
  routes: { 'POST /v1/speech-to-text': transcribe, 'DELETE /v1/speech-to-text/transcripts/{id}': remove },
  refuse: {
    key: refuse(401, 'authentication_error', 'invalid_api_key', 'The provided API key is invalid.'),
    money: refuse(402, 'payment_required', 'insufficient_credits', 'Your account does not have enough credits for this operation.'),
    busy: refuse(429, 'rate_limit_error', 'concurrent_limit_exceeded', 'Maximum number of concurrent requests exceeded.'),
    down: refuse(503, 'service_unavailable', 'service_unavailable', 'The service is temporarily unavailable.'),
  },
};
