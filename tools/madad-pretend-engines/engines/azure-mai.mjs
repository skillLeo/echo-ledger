// Microsoft MAI-Transcribe in Azure Speech ("fast transcription", enhanced mode), as its pages describe it, read on
// 25 December 2026:
//   https://learn.microsoft.com/en-us/rest/api/speechtotext/transcriptions/transcribe?view=rest-speechtotext-2025-10-15
//   https://learn.microsoft.com/en-us/azure/ai-services/speech-service/mai-transcribe
//
// Its odd sides are kept on purpose: no word has a confidence; a phrase's confidence is 0; words come only when
// enhancedMode.modelOptions asks for them, and options put beside enhancedMode are ignored without a word; a word is
// written in small letters where the phrase has a capital. What the pages do not say is marked "assumed".

import { jsonOf, soundKind } from '../read.mjs';

const MODELS = ['MAI-Transcribe-2.5', 'MAI-Transcribe-2'];

/** The error shape is on the page; which status goes with which code is assumed. */
const refuse = (status, code, message, inner) => ({
  status,
  json: { code, message, ...(inner && { innerError: { code: inner, message } }) },
});

/** Words one after the other over the time they have, each as long as its letters. */
function spread(text, from, ms) {
  const words = text.split(/\s+/).filter(Boolean);
  const letters = words.reduce((sum, word) => sum + word.length, 0);
  let before = 0;
  return words.map((word) => {
    const offset = from + Math.floor((before / letters) * ms);
    before += word.length;
    return { text: word.toLowerCase(), offsetMilliseconds: offset, durationMilliseconds: from + Math.floor((before / letters) * ms) - offset };
  });
}

function phrasesOf(row, ms, timestamps, asked) {
  // A phrase of its own for each language or speaker: a row may say so with `phrases`.
  const said = (row.phrases ?? [{ text: row.text, words: row.words, locale: row.locale, confidence: row.confidence }]).filter((phrase) => phrase.text);
  const each = said.length ? Math.floor(ms / said.length) : 0;
  return said.map((phrase, i) => {
    const words = phrase.words?.map((word) => ({
      text: word.text,
      offsetMilliseconds: word.start_ms,
      durationMilliseconds: word.end_ms - word.start_ms,
    })) ?? spread(phrase.text, i * each, each);
    const last = words.at(-1);
    return {
      ...(timestamps !== 'none' && {
        offsetMilliseconds: words[0].offsetMilliseconds,
        durationMilliseconds: last.offsetMilliseconds + last.durationMilliseconds - words[0].offsetMilliseconds,
      }),
      text: phrase.text,
      ...(timestamps === 'word' && { words }),
      // Assumed: the language that was asked for, or English when none was.
      locale: phrase.locale ?? asked ?? 'en',
      confidence: phrase.confidence ?? 0,
    };
  });
}

export default {
  id: 'azure-mai',
  key: 'ocp-apim-subscription-key',
  routes: { 'POST /speechtotext/transcriptions:transcribe': transcribe },
  refuse: { key: refuse(401, 'Unauthorized', 'Access denied due to a missing or invalid subscription key.') },
};

function transcribe({ query, parts, pick }) {
  if (!query.get('api-version')) return refuse(400, 'InvalidArgument', 'The api-version query parameter is required.', 'InvalidParameterValue');
  const part = (name) => parts?.find((one) => one.name === name)?.body;
  const definition = part('definition') && jsonOf(part('definition'));
  if (definition === null || typeof definition !== 'object') return refuse(400, 'InvalidArgument', 'The definition is missing or is not JSON.', 'InvalidRequestBodyFormat');
  const mode = definition.enhancedMode;
  if (mode?.enabled !== true || !MODELS.includes(mode.model)) return refuse(400, 'InvalidArgument', `enhancedMode needs enabled: true and one of the models ${MODELS.join(', ')}.`, 'InvalidModel');
  // "Only one language can be provided here", and the table of languages has bare codes only; that others are refused is assumed.
  const locales = definition.locales ?? [];
  if (!Array.isArray(locales) || locales.length > 1 || locales.some((code) => !/^[a-z]{2,3}$/.test(code))) return refuse(400, 'InvalidArgument', 'locales takes one language code without a region.', 'InvalidLocale');
  const sound = part('audio');
  if (!sound?.length) return refuse(400, 'InvalidArgument', 'The audio file is empty.', 'EmptyAudioFile');
  // Raw samples without a file header are not one of the formats on the page.
  if (soundKind(sound) === null) return refuse(400, 'InvalidArgument', 'The format of input audio is not supported.', 'InvalidAudioFormat');

  const { row, clip } = pick(sound, locales[0]);
  if (!row) return null;
  const ms = clip.ms ?? row.ms ?? 1000;
  const phrases = phrasesOf(row, ms, mode.modelOptions?.timestamps ?? 'none', locales[0]);
  // Assumed for a clip without speech: both lists are empty.
  return {
    status: 200,
    json: { durationMilliseconds: ms, combinedPhrases: phrases.length ? [{ text: phrases.map((phrase) => phrase.text).join(' ') }] : [], phrases },
  };
}
