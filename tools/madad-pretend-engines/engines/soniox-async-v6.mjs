// Soniox for files, as its pages describe it, read on 25 December 2026:
//   https://docs.soniox.com/api-reference/stt/files/upload_file and delete_file beside it
//   https://docs.soniox.com/api-reference/stt/transcriptions/create_transcription, get_transcription,
//   get_transcription_transcript and delete_transcription beside it
//   https://docs.soniox.com/api-reference/errors
//
// Its odd sides are kept on purpose: one clip needs four requests before its words are there, and two more to take back
// what the vendor keeps; a transcription cannot be deleted while it runs; one whose file is deleted too early fails; a
// token is a part of a word, and a space in front of it starts the next word. What the pages do not say is marked "guessed".

import { randomUUID } from 'node:crypto';
import { formOf, isLanguage, jsonOf, soundKind } from '../read.mjs';
import { phrasesOf, piecesOf } from '../said.mjs';

const MODEL = 'stt-async-v6';
/** So that a driver which asks only once is found out. */
const SHORTEST_WAIT_MS = 50;

const refuse = (status_code, error_type, message, { fields = [], headers } = {}) => ({
  status: status_code,
  json: { status_code, error_type, message, validation_errors: fields.map((location) => ({ error_type: 'invalid', location, message })), request_id: randomUUID(), more_info: `https://soniox.com/docs/errors/${error_type}` },
  headers,
});
const invalid = (field, message) => refuse(400, 'invalid_request', message, { fields: field ? [field] : [] });
const missing = (what) => refuse(404, `${what}_not_found`, `The ${what} was not found.`);

function upload({ parts, hear, store }) {
  const form = formOf(parts);
  const file = form.file('file');
  if (!file?.body.length) return invalid('file', 'file is required');
  const id = randomUUID();
  const about = { id, filename: file.filename, size: file.body.length, created_at: new Date().toISOString(), client_reference_id: form.text('client_reference_id') ?? null };
  // Any file is taken; whether it is a sound comes out when it is transcribed.
  store.keep('file', id, { id, filename: file.filename, sound: soundKind(file.body) !== null, clip: hear(file.body) });
  return { status: 201, json: about };
}

function start({ body, pick, store, now }) {
  const asked = jsonOf(body);
  if (asked === null || typeof asked !== 'object' || Array.isArray(asked)) return invalid(null, 'the body is not a JSON object');
  if (asked.model !== MODEL) return refuse(400, 'model_not_available', `The model ${asked.model} is not available.`, { fields: ['model'] });
  const listed = (value) => value === undefined || (Array.isArray(value) && value.every((one) => typeof one === 'string'));
  if (!listed(asked.language_hints) || asked.language_hints?.some((code) => !isLanguage(code))) return invalid('language_hints', 'language_hints is a list of language codes');
  for (const name of ['language_hints_strict', 'enable_speaker_diarization', 'enable_language_identification']) if (![undefined, true, false].includes(asked[name])) return invalid(name, `${name} is true or false`);
  // "object | string": a plain text is taken here, on the live address it is not.
  if (!['undefined', 'string'].includes(typeof asked.context) && (asked.context === null || typeof asked.context !== 'object' || !listed(asked.context.terms))) return invalid('context', 'context is a text, or has terms as a list of texts');
  // "8,000 tokens, about 10,000 characters."
  if (JSON.stringify(asked.context ?? '').length > 10_000) return invalid('context', 'the context is too long');
  if (typeof asked.file_id !== 'string') return invalid('file_id', 'file_id is required');
  const file = store.find('file', asked.file_id);
  if (!file) return missing('file');

  const { row, ms } = pick(file.clip, { languages: asked.language_hints, later: true });
  if (!row) return null;
  const phrases = phrasesOf(row, ms);
  const tokens = phrases.flatMap((phrase) => phrase.words.map((word) => ({ ...word, sure: word.confidence ?? phrase.confidence ?? 0.9, locale: phrase.locale }))).flatMap((word, i) => {
    const pieces = piecesOf(word.text, 4);
    const each = ((word.end_ms ?? 0) - (word.start_ms ?? 0)) / pieces.length;
    return pieces.map((piece, j) => ({
      text: (i && !j ? ' ' : '') + piece,
      ...(word.start_ms !== undefined && { start_ms: Math.floor(word.start_ms + j * each), end_ms: Math.floor(word.start_ms + (j + 1) * each) }),
      confidence: word.sure,
      ...(asked.enable_language_identification && { language: word.locale ?? asked.language_hints?.[0] ?? 'en' }),
    }));
  });
  const id = randomUUID();
  const job = store.keep('transcription', id, {
    file_id: file.id,
    tokens,
    ms,
    from: now,
    takes: Math.max(SHORTEST_WAIT_MS, row.after_ms ?? 0),
    fails: row.finish === 'error' ? 'internal_error' : file.sound ? undefined : 'invalid_audio_file',
    about: {
      id,
      created_at: new Date().toISOString(),
      model: MODEL,
      filename: file.filename,
      file_id: file.id,
      audio_url: null,
      language_hints: asked.language_hints ?? null,
      enable_speaker_diarization: asked.enable_speaker_diarization ?? false,
      enable_language_identification: asked.enable_language_identification ?? false,
      webhook_url: null,
      client_reference_id: asked.client_reference_id ?? null,
    },
  });
  return { status: 201, json: aboutJob(job, now) };
}

function statusOf({ from, takes, fails, broke }, now) {
  const passed = now - from;
  if (broke) return 'error';
  if (passed < takes) return passed < takes / 2 ? 'queued' : 'processing';
  return fails ? 'error' : 'completed';
}

function aboutJob(job, now) {
  const status = statusOf(job, now);
  const error_type = status === 'error' ? job.broke ?? job.fails : null;
  return { ...job.about, status, audio_duration_ms: status === 'queued' ? 0 : job.ms, error_type, error_message: error_type && 'The transcription failed.' };
}

const withJob = (does) => (request) => {
  const job = request.store.find('transcription', request.params.id);
  return job ? does(job, request) : missing('transcription');
};
const notNow = (message) => refuse(409, 'transcription_invalid_state', message);

const look = withJob((job, { now }) => ({ status: 200, json: aboutJob(job, now) }));
const fetchWords = withJob((job, { params, now }) => (statusOf(job, now) === 'completed'
  ? { status: 200, json: { id: params.id, text: job.tokens.map((token) => token.text).join(''), tokens: job.tokens } }
  : notNow('The transcription is not completed.')));
const eraseJob = withJob((job, { params, store, now }) => {
  if (['queued', 'processing'].includes(statusOf(job, now))) return notNow('The transcription is still processing.');
  store.drop('transcription', params.id);
  return { status: 204 };
});

function eraseFile({ params, store, now }) {
  if (!store.drop('file', params.id)) return missing('file');
  for (const job of store.all('transcription')) if (job.file_id === params.id && ['queued', 'processing'].includes(statusOf(job, now))) job.broke = 'file_not_found';
  return { status: 204 };
}

export default {
  id: 'soniox-async-v6',
  key: { header: 'authorization', prefix: 'Bearer ' },
  wrong: (message) => invalid(null, message),
  routes: {
    'POST /v1/files': upload,
    'POST /v1/transcriptions': start,
    'GET /v1/transcriptions/{id}': look,
    'GET /v1/transcriptions/{id}/transcript': fetchWords,
    'DELETE /v1/transcriptions/{id}': eraseJob,
    'DELETE /v1/files/{id}': eraseFile,
  },
  refuse: {
    key: refuse(401, 'unauthenticated', 'Incorrect API key provided.'),
    money: refuse(402, 'organization_balance_exhausted', 'The balance of the organization is exhausted.'),
    busy: refuse(429, 'limit_exceeded', 'Too many requests.'),
    // Guessed: the page of errors has a 503 for its live addresses, and only a 500 for this one.
    down: refuse(503, 'service_unavailable', 'The service is temporarily unavailable.'),
  },
};
