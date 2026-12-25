// EchoNova's speech to text, as its pages describe it, read on 25 December 2026:
//   https://echonova.ai/docs/reference/stt-transcribe-sync and https://api.echonova.ai/openapi.json
//   https://echonova.ai/docs/developers/stt-formats-and-output
//   https://echonova.ai/docs/reference/stt-delete-job
//   https://echonova.ai/docs/developers/rate-limits
//
// Its odd sides are kept on purpose: no word has a time and nothing says how sure it is; spoken Arabic numbers become
// digits unless numbers_as_digits is false; Arabic sent as English comes back garbled; the same sound with the same
// options gives the same old job again, also a deleted one, unless a new Idempotency-Key is sent; the job stays with the
// vendor until it is deleted. What the pages do not say is marked "guessed".

import { createHash, randomBytes } from 'node:crypto';
import { formOf, jsonOf, soundKind } from '../read.mjs';
import { phrasesOf } from '../said.mjs';

const LANGUAGES = ['auto', 'ar', 'en'];
const [SHORTEST_MS, LONGEST_MS] = [50, 600_000];
const ONES = { واحد: 1, اثنان: 2, ثلاثة: 3, أربعة: 4, خمسة: 5, ستة: 6, سبعة: 7, ثمانية: 8, تسعة: 9, عشرة: 10 };

const envelope = (statusCode, data, errorMessage = null) => ({ data, success: errorMessage === null, statusCode, errorMessage });
const refuse = (status, message, headers) => ({ status, json: envelope(status, null, message), headers });

/** Enough to see that a driver forgot to turn it off: one to ten, a hundred, and thousands. */
const inDigits = (text) => text
  .replace(new RegExp(`(?<!\\p{L})(${Object.keys(ONES).join('|')})(\\s+آلاف)?(?!\\p{L})`, 'gu'), (_, one, thousands) => String(ONES[one] * (thousands ? 1000 : 1)))
  .replace(/(?<!\p{L})ألف(?!\p{L})/gu, '1000')
  .replace(/(?<!\p{L})(?:مئة|مائة)(?!\p{L})/gu, '100');

function transcribe({ headers, parts, pick, store }) {
  const form = formOf(parts);
  const other = parts?.find((part) => part.filename !== null && part.name !== 'file');
  if (other) return refuse(400, `Unexpected file field - ${other.name}`);
  const files = parts?.filter((part) => part.name === 'file') ?? [];
  if (files.length !== 1 || !files[0].body.length) return refuse(400, files.length > 1 ? 'Unexpected file field - file' : 'File is required');
  const language = form.text('language') ?? 'auto';
  if (!LANGUAGES.includes(language)) return refuse(400, `language must be one of: ${LANGUAGES.join(', ')}`);
  // Guessed: how a wrong yes or no, and a wrong list of names, are refused.
  const yesOrNo = (name, usual) => ({ undefined: usual, true: true, false: false })[form.text(name)];
  const [digits, speakers] = [yesOrNo('numbers_as_digits', true), yesOrNo('identify_speakers', false)];
  if (digits === undefined || speakers === undefined) return refuse(400, `${digits === undefined ? 'numbers_as_digits' : 'identify_speakers'} must be a boolean value`);
  const names = form.text('terminology');
  if (names !== undefined && !Array.isArray(jsonOf(Buffer.from(names))?.keywords)) return refuse(400, 'terminology must be a JSON object with keywords');
  // Raw samples are taken on the live address only.
  if (soundKind(files[0].body) === null) return refuse(400, 'Could not read the audio length. Try another file.');

  const { row, clip, ms } = pick(files[0].body, { languages: [language] });
  if (ms < SHORTEST_MS) return refuse(400, 'Could not read the audio length. Try another file.');
  if (ms > LONGEST_MS) return refuse(400, 'Audio exceeds the 10-minute limit.');
  if (!row) return null;

  const key = headers['idempotency-key'];
  const input = createHash('sha256').update(JSON.stringify([clip.sha256, language, digits, speakers, names])).digest('hex');
  const before = store.ever('job').find((job) => (key === undefined ? job.input === input : job.key === key));
  if (before && before.input !== input) return refuse(409, 'This Idempotency-Key was used for another request.');
  if (before) return { status: 200, json: before.answer };

  const phrases = phrasesOf(row, ms);
  const heard = phrases.map((phrase) => phrase.text).join(' ');
  const inEnglish = language === 'en' ? heard.replace(/\p{Script=Arabic}+/gu, 'zub') : heard;
  const text = digits ? inDigits(inEnglish) : inEnglish;
  const jobId = randomBytes(12).toString('hex');
  // The page: "still running after 220 s" gives a 202 with the job. A row with "finish": "processing" is such a clip.
  const done = row.finish === undefined;
  const answer = envelope(done ? 200 : 202, {
    jobId,
    status: row.finish ?? 'completed',
    ...(done ? {
      transcription: text,
      durationSeconds: ms / 1000,
      language: language === 'auto' ? (/\p{Script=Arabic}/u.test(text) ? 'ar' : 'en') : language,
      numbersAsDigits: digits,
      identifySpeakers: speakers,
      segments: speakers ? phrases.map((phrase) => ({ speaker: 'SPEAKER_00', start: 0, end: ms / 1000, text: phrase.text })) : [],
      speakers: speakers && phrases.length ? ['SPEAKER_00'] : [],
      // It corrects a copy of the text afterwards; this one corrects nothing.
      ...(names !== undefined && { terminology: { raw: text, corrected: text, edits: [], nearMisses: [], warnings: [] } }),
      creditsConsumed: Math.max(1, Math.round(ms / 600)),
    } : { resultUrl: `/v1/speech-to-text/jobs/${jobId}` }),
  });
  store.keep('job', jobId, { input, key, answer, done });
  return { status: answer.statusCode, json: answer };
}

function erase({ params, store }) {
  if (!/^[0-9a-f]{24}$/.test(params.id)) return refuse(400, 'Invalid identifier');
  if (store.find('job', params.id)?.done === false) return refuse(400, 'Job is still processing');
  return store.drop('job', params.id) ? { status: 200, json: envelope(200, { deleted: true }) } : refuse(404, 'STT Job not found');
}

export default {
  id: 'sada',
  key: { header: 'authorization', prefix: 'Bearer ' },
  wrong: (message) => refuse(400, message),
  routes: { 'POST /v1/speech-to-text/sync': transcribe, 'DELETE /v1/speech-to-text/jobs/{id}': erase },
  refuse: {
    key: refuse(401, 'Unauthorized'),
    money: refuse(402, 'Insufficient subscription balance'),
    // "The key is refused for 60 s."
    busy: refuse(429, 'ThrottlerException: Too Many Requests', { 'retry-after': '60' }),
    down: refuse(503, 'Transcription is temporarily unavailable. Please try again.'),
  },
};
