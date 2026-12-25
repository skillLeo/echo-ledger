// Microsoft MAI-Transcribe in Azure Speech ("fast transcription", enhanced mode), as its pages describe it, read on
// 25 December 2026:
//   https://learn.microsoft.com/en-us/rest/api/speechtotext/transcriptions/transcribe?view=rest-speechtotext-2025-10-15
//   https://learn.microsoft.com/en-us/azure/ai-services/speech-service/mai-transcribe
//   https://learn.microsoft.com/en-us/azure/ai-services/speech-service/fast-transcription-create
//   https://microsoft.ai/pdf/MAI-Transcribe-2.5-Model-Card-Memo.pdf (a real answer)
//
// Its odd sides are kept on purpose: no word has a confidence; a phrase's confidence is 0; words come only when
// enhancedMode.modelOptions asks for them, and options put beside enhancedMode are ignored without a word; a word is
// written in small letters where the phrase has a capital; the whole text has a line end between its phrases; a swear word
// comes as asterisks unless profanityFilterMode is None. What the pages do not say is marked "guessed". A limit that is
// on a page is an error here, also where the page does not say what happens above it.

import { jsonOf, soundKind } from '../read.mjs';
import { phrasesOf } from '../said.mjs';

const LANGUAGES = ['af', 'ar', 'as', 'az', 'bg', 'bn', 'bs', 'ca', 'cs', 'da', 'de', 'el', 'en', 'es', 'et', 'fa', 'fi', 'fil', 'fr', 'gl', 'gu', 'he', 'hi', 'hu', 'hy', 'id', 'is', 'it', 'ja', 'kk', 'kn', 'ko', 'lt', 'lv', 'mk', 'ml', 'mr', 'ms', 'nb', 'ne', 'nl', 'or', 'pa', 'pl', 'pt', 'ro', 'ru', 'sk', 'sl', 'sv', 'sw', 'ta', 'te', 'th', 'tr', 'uk', 'ur', 'vi', 'yue', 'zh'];
/** For each model its languages, and how many names it takes: 2.5 counts their words, 2 the names. */
const MODELS = {
  'MAI-Transcribe-2.5': { languages: [...LANGUAGES, 'cy', 'hr', 'jv', 'my', 'sr'], names: (all) => all.join(' ').split(/\s+/).length <= 10_000 },
  'MAI-Transcribe-2': { languages: LANGUAGES, names: (all) => all.length <= 200 },
};
const SOUNDS = ['wav', 'mp3', 'flac', 'ogg'];
/** Stands for every swear word: a row that has it shows what the filter does. */
const SWEAR_WORD = /\bdamn\b/gi;

/** The error shape and its codes are on the page; which HTTP status goes with which code is guessed. */
const refuse = (status, code, message, inner) => ({
  status,
  json: { code, message, ...(inner && { innerError: { code: inner, message } }) },
});

function transcribe({ query, parts, pick }) {
  if (query.get('api-version') !== '2025-10-15') return refuse(400, 'InvalidArgument', 'The api-version query parameter must be 2025-10-15.', 'InvalidParameterValue');
  const part = (name) => parts?.find((one) => one.name === name)?.body;
  const definition = part('definition') && jsonOf(part('definition'));
  if (definition === null || typeof definition !== 'object') return refuse(400, 'InvalidArgument', 'The definition is missing or is not JSON.', 'InvalidRequestBodyFormat');
  const mode = definition.enhancedMode;
  const model = Object.hasOwn(MODELS, mode?.model) && MODELS[mode.model];
  if (mode?.enabled !== true || !model) return refuse(400, 'InvalidArgument', `enhancedMode needs enabled: true and one of the models ${Object.keys(MODELS).join(', ')}.`, 'InvalidModel');
  const { timestamps = 'none', transcribeStyle = 'verbatim' } = mode.modelOptions ?? {};
  if (!['none', 'segment', 'word'].includes(timestamps) || !['verbatim', 'clean'].includes(transcribeStyle)) return refuse(400, 'InvalidArgument', 'modelOptions takes timestamps none, segment or word, and transcribeStyle verbatim or clean.', 'InvalidParameterValue');
  const filter = definition.profanityFilterMode ?? 'Masked';
  if (!['None', 'Masked', 'Removed', 'Tags'].includes(filter)) return refuse(400, 'InvalidArgument', 'profanityFilterMode is None, Masked, Removed or Tags.', 'InvalidParameterValue');
  const names = definition.phraseList === undefined ? [] : definition.phraseList?.phrases;
  if (!Array.isArray(names) || names.some((name) => typeof name !== 'string') || !model.names(names)) return refuse(400, 'InvalidArgument', 'phraseList is { "phrases": [texts] } within the limit of the model.', 'InvalidParameterValue');
  // "Only one language can be provided here", and the table of languages has bare codes only; that others are refused is guessed.
  const locales = definition.locales ?? [];
  if (!Array.isArray(locales) || locales.length > 1 || locales.some((code) => !model.languages.includes(code))) return refuse(400, 'InvalidArgument', 'locales takes one language code of the model, without a region.', 'InvalidLocale');
  const sound = part('audio');
  if (!sound?.length) return refuse(400, 'InvalidArgument', 'The audio file is empty.', 'EmptyAudioFile');
  // Raw samples without a file header are not one of the formats on the page, and neither are WebM and MP4.
  if (!SOUNDS.includes(soundKind(sound))) return refuse(400, 'InvalidArgument', 'The format of input audio is not supported.', 'InvalidAudioFormat');

  const { row, ms } = pick(sound, { languages: locales });
  if (!row) return null;
  const shown = (text) => (filter === 'None' ? text : text.replace(SWEAR_WORD, (word) => '*'.repeat(word.length)));
  const phrases = phrasesOf(row, ms, (word) => word.toLowerCase()).map(({ text, locale, confidence, words }) => ({
    ...(timestamps !== 'none' && { offsetMilliseconds: words[0].start_ms, durationMilliseconds: words.at(-1).end_ms - words[0].start_ms }),
    text: shown(text),
    ...(timestamps === 'word' && {
      words: words.map((word) => ({ text: shown(word.text), offsetMilliseconds: word.start_ms, durationMilliseconds: word.end_ms - word.start_ms })),
    }),
    // Guessed: the language that was asked for, or English when none was.
    locale: locale ?? locales[0] ?? 'en',
    confidence: confidence ?? 0,
  }));
  // Guessed for a clip without speech: both lists are empty.
  return {
    status: 200,
    json: { durationMilliseconds: ms, combinedPhrases: phrases.length ? [{ text: phrases.map((phrase) => phrase.text).join('\n') }] : [], phrases },
  };
}

export default {
  id: 'azure-mai',
  key: { header: 'ocp-apim-subscription-key' },
  wrong: (message) => refuse(400, 'InvalidArgument', message, 'InvalidRequest'),
  routes: { 'POST /speechtotext/transcriptions:transcribe': transcribe },
  refuse: {
    key: refuse(401, 'Unauthorized', 'The subscription key is missing or invalid.'),
    money: refuse(403, 'Forbidden', 'The quota of this subscription is used up.', 'QuotaViolation'),
    busy: refuse(429, 'TooManyRequests', 'Too many requests.'),
    down: refuse(503, 'ServiceUnavailable', 'The service is temporarily unavailable.'),
  },
};
