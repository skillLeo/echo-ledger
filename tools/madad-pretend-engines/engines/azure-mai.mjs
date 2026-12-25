// Microsoft MAI-Transcribe in Azure Speech ("fast transcription", enhanced mode), as its pages describe it, read on
// 25 December 2026:
//   https://learn.microsoft.com/en-us/rest/api/speechtotext/transcriptions/transcribe?view=rest-speechtotext-2025-10-15
//   https://learn.microsoft.com/en-us/azure/ai-services/speech-service/mai-transcribe
//
// Its odd sides are kept on purpose: no word has a confidence; a phrase's confidence is 0; words come only when
// enhancedMode.modelOptions asks for them, and options put beside enhancedMode are ignored without a word; a word is
// written in small letters where the phrase has a capital. What the pages do not say is marked "guessed".

import { jsonOf, soundKind } from '../read.mjs';
import { phrasesOf } from '../said.mjs';

const MODELS = ['MAI-Transcribe-2.5', 'MAI-Transcribe-2'];

/** The error shape and its codes are on the page; which HTTP status goes with which code is guessed. */
const refuse = (status, code, message, inner) => ({
  status,
  json: { code, message, ...(inner && { innerError: { code: inner, message } }) },
});

function transcribe({ query, parts, pick }) {
  if (!query.get('api-version')) return refuse(400, 'InvalidArgument', 'The api-version query parameter is required.', 'InvalidParameterValue');
  const part = (name) => parts?.find((one) => one.name === name)?.body;
  const definition = part('definition') && jsonOf(part('definition'));
  if (definition === null || typeof definition !== 'object') return refuse(400, 'InvalidArgument', 'The definition is missing or is not JSON.', 'InvalidRequestBodyFormat');
  const mode = definition.enhancedMode;
  if (mode?.enabled !== true || !MODELS.includes(mode.model)) return refuse(400, 'InvalidArgument', `enhancedMode needs enabled: true and one of the models ${MODELS.join(', ')}.`, 'InvalidModel');
  // "Only one language can be provided here", and the table of languages has bare codes only; that others are refused is guessed.
  const locales = definition.locales ?? [];
  if (!Array.isArray(locales) || locales.length > 1 || locales.some((code) => !/^[a-z]{2,3}$/.test(code))) return refuse(400, 'InvalidArgument', 'locales takes one language code without a region.', 'InvalidLocale');
  const sound = part('audio');
  if (!sound?.length) return refuse(400, 'InvalidArgument', 'The audio file is empty.', 'EmptyAudioFile');
  // Raw samples without a file header are not one of the formats on the page.
  if (soundKind(sound) === null) return refuse(400, 'InvalidArgument', 'The format of input audio is not supported.', 'InvalidAudioFormat');

  const { row, ms } = pick(sound, { languages: locales });
  if (!row) return null;
  const timestamps = mode.modelOptions?.timestamps ?? 'none';
  const phrases = phrasesOf(row, ms, (word) => word.toLowerCase()).map(({ text, locale, confidence, words }) => ({
    ...(timestamps !== 'none' && { offsetMilliseconds: words[0].start_ms, durationMilliseconds: words.at(-1).end_ms - words[0].start_ms }),
    text,
    ...(timestamps === 'word' && {
      words: words.map((word) => ({ text: word.text, offsetMilliseconds: word.start_ms, durationMilliseconds: word.end_ms - word.start_ms })),
    }),
    // Guessed: the language that was asked for, or English when none was.
    locale: locale ?? locales[0] ?? 'en',
    confidence: confidence ?? 0,
  }));
  // Guessed for a clip without speech: both lists are empty.
  return {
    status: 200,
    json: { durationMilliseconds: ms, combinedPhrases: phrases.length ? [{ text: phrases.map((phrase) => phrase.text).join(' ') }] : [], phrases },
  };
}

export default {
  id: 'azure-mai',
  key: { header: 'ocp-apim-subscription-key' },
  routes: { 'POST /speechtotext/transcriptions:transcribe': transcribe },
  refuse: {
    key: refuse(401, 'Unauthorized', 'The subscription key is missing or invalid.'),
    money: refuse(403, 'Forbidden', 'The quota of this subscription is used up.', 'QuotaViolation'),
    busy: refuse(429, 'TooManyRequests', 'Too many requests.'),
    down: refuse(503, 'ServiceUnavailable', 'The service is temporarily unavailable.'),
  },
};
