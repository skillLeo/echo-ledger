// OpenAI's gpt-transcribe, as its pages describe it, read on 25 December 2026:
//   https://developers.openai.com/api/reference/resources/audio/subresources/transcriptions/methods/create/
//   https://developers.openai.com/api/docs/guides/speech-to-text
//   https://developers.openai.com/api/docs/guides/error-codes
//
// Its odd sides are kept on purpose: no word has a time; how sure it is comes only with include[]=logprobs, and then for
// pieces of words, as a logarithm; an account without money gets a 429, like one that asks too often. What the pages do
// not say is marked "guessed".

import { formOf, isLanguage, soundKind } from '../read.mjs';
import { logOf, phrasesOf, piecesOf } from '../said.mjs';

const LARGEST = 25 * 1024 * 1024;
const ENDINGS = /\.(flac|m4a|mp3|mp4|mpeg|mpga|oga|ogg|wav|webm)$/i;

export const refuse = (status, type, code, message, { param = null, headers } = {}) => ({ status, json: { error: { message, type, param, code } }, headers });
/** Status and shape are on the page; which code goes with which mistake is guessed. */
const invalid = (param, message) => refuse(400, 'invalid_request_error', 'invalid_value', message, { param });

/** The same for every address of OpenAI. */
export const REFUSALS = {
  key: refuse(401, 'invalid_request_error', 'invalid_api_key', 'Incorrect API key provided.'),
  money: refuse(429, 'insufficient_quota', 'credit_balance_exhausted', 'Your credit balance is exhausted.'),
  // "Follow the Retry-After header when it's present": whether it is always there is not on the page.
  busy: refuse(429, 'rate_limit_error', 'slow_down', 'You are sending requests too quickly.'),
  down: refuse(503, 'service_unavailable_error', 'server_is_overloaded', 'The model is temporarily overloaded.', { headers: { 'retry-after-ms': '500', 'retry-after': '1' } }),
};

function transcribe({ parts, pick }) {
  const form = formOf(parts);
  const sound = form.file('file')?.body;
  if (!sound?.length) return invalid('file', 'you must provide a file parameter');
  const model = form.text('model');
  if (model === undefined) return invalid('model', 'you must provide a model parameter');
  if (model !== 'gpt-transcribe') return refuse(404, 'invalid_request_error', 'model_not_found', `The model '${model}' does not exist.`, { param: 'model' });
  if (sound.length > LARGEST) return refuse(413, 'invalid_request_error', null, 'Maximum content size limit (26214400) exceeded.');
  // The reference recommends a name with an ending; that one without is refused is guessed.
  if (soundKind(sound) === null || !ENDINGS.test(form.file('file').filename ?? '')) return invalid('file', "Invalid file format. Supported formats: ['flac', 'm4a', 'mp3', 'mp4', 'mpeg', 'mpga', 'oga', 'ogg', 'wav', 'webm']");
  const format = form.text('response_format') ?? 'json';
  if (format !== 'json') return invalid('response_format', `response_format '${format}' is not compatible with model 'gpt-transcribe'. Use 'json' instead.`);
  if (form.list('timestamp_granularities[]').length) return invalid('timestamp_granularities', 'timestamp_granularities is only supported for whisper-1.');
  const [one, many] = [form.list('language'), form.list('languages[]')];
  if (one.length && many.length) return invalid('languages', 'Send language or languages, not both.');
  const languages = [...one, ...many];
  // "The API rejects unsupported or incorrectly formatted language codes."
  if (languages.some((code) => code.length !== 2 || !isLanguage(code))) return invalid('languages', 'A language is an ISO 639-1 code.');
  if (form.list('keywords[]').some((word) => /[<>\r\n]/.test(word))) return invalid('keywords', 'A keyword is one line without < or >.');

  const { row, ms } = pick(sound, { languages });
  if (!row) return null;
  const phrases = phrasesOf(row, ms);
  const said = phrases.flatMap((phrase) => phrase.words.map((word) => ({ sure: word.confidence ?? phrase.confidence ?? 0.9, text: word.text })));
  const tokens = said.flatMap(({ text, sure }, i) => piecesOf((i ? ' ' : '') + text, 4).map((token) => ({ token, logprob: logOf(sure), bytes: [...Buffer.from(token)] })));
  const heard = Math.ceil(ms / 100);
  return {
    status: 200,
    json: {
      text: phrases.map((phrase) => phrase.text).join(' '),
      // "An empty array indicates that no language could be reliably detected."
      languages: [...new Set(phrases.map((phrase) => phrase.locale ?? languages[0] ?? 'en'))].map((code) => ({ code })),
      ...(form.list('include[]').includes('logprobs') && { logprobs: tokens }),
      usage: { type: 'tokens', input_tokens: heard, input_token_details: { text_tokens: 0, audio_tokens: heard }, output_tokens: tokens.length, total_tokens: heard + tokens.length },
    },
  };
}

/** The answer to a request that is wrong, in OpenAI's shape. */
export const wrong = (message) => invalid(null, message);

export default {
  id: 'gpt-transcribe',
  key: { header: 'authorization', prefix: 'Bearer ' },
  wrong,
  routes: { 'POST /v1/audio/transcriptions': transcribe },
  refuse: REFUSALS,
};
