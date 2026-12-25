// ElevenLabs Scribe v3, as its pages describe it, read on 25 December 2026:
//   https://elevenlabs.io/docs/api-reference/speech-to-text/convert
//   https://elevenlabs.io/docs/api-reference/speech-to-text/delete
//   https://elevenlabs.io/docs/eleven-api/resources/errors
//
// Its odd sides are kept on purpose: the spaces between the words are "words" too; how sure it is comes as a logarithm
// (`logprob`, 0 is certain); the transcript stays with the vendor until it is deleted. What the pages do not say is
// marked "guessed".

import { randomUUID } from 'node:crypto';
import { formOf, jsonOf, soundKind } from '../read.mjs';
import { phrasesOf } from '../said.mjs';

const refuse = (status, type, code, message, param = null) => ({
  status,
  json: { detail: { type, code, message, status: code, request_id: '3c807fc4c3a1705f9638ecc764a91c01', param } },
});
const invalid = (param, message) => refuse(400, 'validation_error', 'invalid_parameters', message, param);
/** The reference has a list of these for a 422; the page of errors has an object for a 400. */
const missing = (...loc) => ({ status: 422, json: { detail: [{ loc, msg: 'Field required', type: 'missing' }] } });

/** A list as one JSON text or as the same field several times. The page does not say which: guessed that both are read. */
function listOf(form, name) {
  const values = form.list(name);
  const json = values.length === 1 ? jsonOf(Buffer.from(values[0])) : undefined;
  return Array.isArray(json) ? json : values;
}

function transcribe({ query, parts, pick, store }) {
  const form = formOf(parts);
  const model = form.text('model_id');
  if (model === undefined) return missing('body', 'model_id');
  if (model !== 'scribe_v3') return invalid('model_id', `'${model}' is not one of the models this pretend engine plays: scribe_v3.`);
  const sound = form.file('file')?.body;
  if (!sound?.length) return invalid('file', 'Exactly one of the file or cloud_storage_url parameters must be provided.');
  // "May only be used by enterprise customers"; what everybody else gets is guessed.
  if (query.get('enable_logging') === 'false') return invalid('enable_logging', 'Zero retention mode is only available to enterprise customers.');
  const languages = [form.text('language_code'), ...listOf(form, 'secondary_language_codes')].filter((code) => code !== undefined);
  if (languages.some((code) => !/^[a-z]{2,3}$/.test(code))) return invalid('language_code', 'The language code is not an ISO 639-1 or ISO 639-3 code.');
  const terms = listOf(form, 'keyterms');
  if (terms.length > 1000 || terms.some((term) => term.length > 50 || term.trim().split(/\s+/).length > 5 || /[<>{}[\]\\]/.test(term))) return invalid('keyterms', 'keyterms takes 1000 terms of 50 characters and 5 words, without < > { } [ ] \\.');
  const granularity = form.text('timestamps_granularity') ?? 'word';
  if (!['none', 'word', 'character'].includes(granularity)) return invalid('timestamps_granularity', 'timestamps_granularity is none, word or character.');
  const raw = form.text('file_format') === 'pcm_s16le_16' ? { rate: 16000, channels: 1 } : undefined;
  if (!raw && soundKind(sound) === null) return invalid('file', 'The file is not a sound or video file.');

  const { row, ms } = pick(sound, { languages, raw });
  if (ms < 100) return invalid('file', 'The audio is shorter than 100 ms.');
  if (!row) return null;

  const phrases = phrasesOf(row, ms);
  const seconds = (from, to) => (granularity === 'none' || from === undefined ? {} : { start: from / 1000, end: to / 1000 });
  const words = phrases.flatMap((phrase) => phrase.words.map(({ text, type = 'word', start_ms, end_ms, confidence }) => ({
    text,
    ...seconds(start_ms, end_ms),
    type,
    logprob: Math.log(confidence ?? phrase.confidence ?? 0.9),
    speaker_id: null,
  })));
  const transcription_id = randomUUID().replaceAll('-', '').slice(0, 20);
  store.keep('transcript', transcription_id);
  return {
    status: 200,
    json: {
      language_code: phrases[0]?.locale ?? languages[0] ?? 'en',
      language_probability: 0.98,
      text: phrases.map((phrase) => phrase.text).join(' '),
      words: words.flatMap((word, i) => (i === 0 ? [word] : [{ text: ' ', ...seconds((words[i - 1].end ?? 0) * 1000, (word.start ?? 0) * 1000), type: 'spacing', logprob: 0, speaker_id: null }, word])),
      transcription_id,
      audio_duration_secs: ms / 1000,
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
  routes: { 'POST /v1/speech-to-text': transcribe, 'DELETE /v1/speech-to-text/transcripts/{id}': remove },
  refuse: {
    key: refuse(401, 'authentication_error', 'invalid_api_key', 'The provided API key is invalid.'),
    money: refuse(402, 'payment_required', 'insufficient_credits', 'Your account does not have enough credits for this operation.'),
    busy: refuse(429, 'rate_limit_error', 'concurrent_limit_exceeded', 'Maximum number of concurrent requests exceeded.'),
    down: refuse(503, 'service_unavailable', 'service_unavailable', 'The service is temporarily unavailable.'),
  },
};
