// EchoNova's speech to text, as its pages describe it, read on 25 December 2026:
//   https://echonova.ai/docs/reference/stt-transcribe-sync and https://api.echonova.ai/openapi.json
//   https://echonova.ai/docs/developers/stt-formats-and-output
//   https://echonova.ai/docs/reference/stt-get-job and stt-delete-job beside it
//   https://echonova.ai/docs/developers/rate-limits
//
// Its odd sides are kept on purpose: no word has a time and nothing says how sure it is; spoken Arabic numbers become
// digits unless numbers_as_digits is false; Arabic sent as English comes back garbled; the same sound with the same
// options gives the same old job again unless a new Idempotency-Key is sent; one that takes too long is a 202 without the
// words, and goes on as a job; the job stays with the vendor until it is deleted. What the pages do not say is marked
// "guessed".

import { createHash, randomBytes } from 'node:crypto';
import { formOf, jsonOf, soundKind } from '../read.mjs';
import { phrasesOf } from '../said.mjs';

const LANGUAGES = ['auto', 'ar', 'en'];
const [SHORTEST_MS, LONGEST_MS] = [50, 600_000];
/** How long a job goes on after its 202 when the row does not say. The real one had 220 s before that. */
const JOB_MS = 50;
const ONES = { واحد: 1, اثنان: 2, ثلاثة: 3, أربعة: 4, خمسة: 5, ستة: 6, سبعة: 7, ثمانية: 8, تسعة: 9, عشرة: 10 };

const envelope = (statusCode, data, errorMessage = null) => ({ data, success: errorMessage === null, statusCode, errorMessage });
const refuse = (status, message, headers) => ({ status, json: { ...envelope(status, null, message), docs: 'https://echonova.ai/docs/developers/errors' }, headers });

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
  // "A missing or empty field means auto."
  const language = form.text('language') || 'auto';
  if (!LANGUAGES.includes(language)) return refuse(400, `language must be one of: ${LANGUAGES.join(', ')}`);
  const yesOrNo = (name, usual) => ({ undefined: usual, true: true, 1: true, false: false, 0: false })[form.text(name)];
  const [digits, speakers] = [yesOrNo('numbers_as_digits', true), yesOrNo('identify_speakers', false)];
  if (digits === undefined || speakers === undefined) return refuse(400, `${digits === undefined ? 'numbers_as_digits' : 'identify_speakers'} must be true or false`);
  const names = form.text('terminology');
  const wrong = names !== undefined && wrongIn(names);
  if (wrong) return refuse(400, wrong);
  const key = headers['idempotency-key'];
  if (key !== undefined && !/^[!-~]{1,200}$/.test(key)) return refuse(400, 'Idempotency-Key must be 1–200 printable characters without spaces');
  // Raw samples are taken on the live address only.
  if (soundKind(files[0].body) === null) return refuse(400, 'Could not read the audio length. Try another file.');

  const { row, clip, ms } = pick(files[0].body, { languages: [language] });
  if (ms < SHORTEST_MS) return refuse(400, 'Could not read the audio length. Try another file.');
  if (ms > LONGEST_MS) return refuse(400, 'Audio exceeds the 10-minute limit.');
  if (!row) return null;

  const input = createHash('sha256').update(JSON.stringify([clip.sha256, language, digits, speakers, names])).digest('hex');
  const before = store.ever('job').find((job) => (key === undefined ? job.input === input : job.key === key));
  if (before && before.input !== input) return refuse(409, 'This Idempotency-Key was already used for a different request.');
  // "Send the same request again": it gives the same job as it is now. Guessed: that a deleted one comes back too.
  if (before) return answerOf(before);

  const phrases = phrasesOf(row, ms);
  const heard = phrases.map((phrase) => phrase.text).join(' ');
  const inEnglish = language === 'en' ? heard.replace(/\p{Script=Arabic}+/gu, 'zub') : heard;
  const text = digits ? inDigits(inEnglish) : inEnglish;
  const jobId = randomBytes(12).toString('hex');
  // "Still processing after 220 s": a 202, and the job goes on. A row with "finish": "processing" is such a clip.
  const isLong = row.finish === 'processing';
  return answerOf(store.keep('job', jobId, {
    jobId,
    input,
    key,
    created: Date.now(),
    until: isLong ? performance.now() + (row.job_ms ?? JOB_MS) : 0,
    ends: isLong ? row.job_ends ?? 'completed' : 'completed',
    asked: { language, numbersAsDigits: digits, identifySpeakers: speakers },
    durationSeconds: ms / 1000,
    text,
    speech: speakers ? phrases.map((phrase) => ({ speaker: 'spk0', start: 0, end: ms / 1000, text: phrase.text })) : [],
    // It corrects a copy of the text afterwards; this one corrects nothing.
    terminology: names === undefined ? undefined : { raw: text, corrected: text, edits: [], nearMisses: [], warnings: [], mapperStatus: 'applied', mapperVersion: '1' },
    creditsConsumed: Math.max(1, Math.round(ms / 600)),
  }));
}

/** What is wrong with the names; undefined when nothing is. */
function wrongIn(names) {
  if (Buffer.byteLength(names) > 256 * 1024) return 'terminology must be at most 256 KB';
  const keywords = jsonOf(Buffer.from(names))?.keywords;
  if (!Array.isArray(keywords)) return 'terminology must be a JSON object with a keywords list';
  if (keywords.length > 500) return 'terminology allows at most 500 keywords';
  const terms = keywords.map((keyword) => (typeof keyword === 'string' ? keyword : keyword?.term));
  return terms.every((term) => typeof term === 'string' && term.length >= 1 && term.length <= 100) ? undefined : 'each terminology keyword needs a term of 1 to 100 characters';
}

const statusOf = ({ until, ends }) => (performance.now() < until ? 'processing' : ends);
/** What the job heard; nothing while it runs or when it failed. */
const heardBy = ({ asked, text, speech, terminology, durationSeconds, creditsConsumed }, isDone) => ({
  ...(isDone && { transcription: text }),
  durationSeconds,
  ...asked,
  segments: isDone ? speech : [],
  speakers: isDone && speech.length ? [{ id: 'spk0', talkTime: durationSeconds }] : [],
  ...(isDone && terminology && { terminology }),
  creditsConsumed,
});

/** The job as an answer of the call that made it. */
function answerOf(job) {
  const status = statusOf(job);
  if (status === 'processing') return { status: 202, json: envelope(202, { jobId: job.jobId, status, resultUrl: `/v1/speech-to-text/jobs/${job.jobId}` }) };
  // "Transcription was unavailable for the request": that a failed job says so when the request comes again is guessed.
  if (status === 'failed') return FAILED;
  return { status: 200, json: envelope(200, { jobId: job.jobId, status, ...heardBy(job, true) }) };
}

const FAILED = refuse(503, 'Transcription is temporarily unavailable. Please try again.');
const withJob = (does) => ({ params, store }) => {
  if (!/^[0-9a-f]{24}$/i.test(params.id)) return refuse(400, 'Invalid identifier');
  const job = store.find('job', params.id);
  return job ? does(job, store) : refuse(404, 'STT Job not found');
};

const look = withJob((job) => {
  const status = statusOf(job);
  // Guessed: the words of `error`, and that a failed job costs nothing.
  return { status: 200, json: envelope(200, { id: job.jobId, status, ...heardBy(job, status === 'completed'), ...(status === 'failed' && { error: 'Transcription failed', creditsConsumed: 0 }), createdAt: new Date(job.created).toISOString() }) };
});
const erase = withJob((job, store) => {
  if (statusOf(job) === 'processing') return refuse(400, 'Job is still processing');
  store.drop('job', job.jobId);
  return { status: 200, json: envelope(200, { deleted: true }) };
});

export default {
  id: 'sada',
  key: { header: 'authorization', prefix: 'Bearer ' },
  wrong: (message) => refuse(400, message),
  routes: { 'POST /v1/speech-to-text/sync': transcribe, 'GET /v1/speech-to-text/jobs/{id}': look, 'DELETE /v1/speech-to-text/jobs/{id}': erase },
  refuse: {
    key: refuse(401, 'Unauthorized'),
    money: refuse(402, 'Insufficient subscription balance'),
    // "The key is refused for 60 s."
    busy: refuse(429, 'ThrottlerException: Too Many Requests', { 'retry-after': '60' }),
    down: FAILED,
  },
};
