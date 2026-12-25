// Google's Gemini 3.8 Flash as the judge that hears the clip, as its pages describe it, read on 25 December 2026:
//   https://aistudio.google.com/api-reference/generate-content
//   https://aistudio.google.com/docs/structured-output?generate-content=true
//   https://aistudio.google.com/docs/api-errors
//   https://aistudio.google.com/docs/logs-policy
//
// Its odd sides are kept on purpose: the JSON it writes comes as a text inside the JSON of the answer; it is plain JSON
// only when the request asks for that, and then it has the fields of the request's schema; a question it will not answer
// gets a 200 without any candidate; the vendor keeps the request in its logs unless the request says store: false. What
// the pages do not say is marked "guessed".

import { randomUUID } from 'node:crypto';
import { Mistake } from '../mistake.mjs';
import { jsonOf } from '../read.mjs';
import { fitsSchema, judgedOf } from '../said.mjs';

const MODEL = 'gemini-3.8-flash';
const SOUNDS = ['wav', 'mp3', 'aiff', 'aac', 'ogg', 'flac', 'mpeg', 'm4a', 'l16', 'opus', 'alaw', 'mulaw', 'webm'].map((kind) => `audio/${kind}`);
const LARGEST = 20 * 1024 * 1024;

/** The codes and the names are on the pages; no page shows the body of an error here, so its shape is guessed. */
const refuse = (status, name, message) => ({ status, json: { error: { code: status, message, status: name } } });
const invalid = (message) => refuse(400, 'INVALID_ARGUMENT', message);

function generate({ params, body, pick, store }) {
  if (params.model !== MODEL) return refuse(404, 'NOT_FOUND', `models/${params.model} is not found for API version v1beta.`);
  if (body.length > LARGEST) return invalid('Request payload size exceeds the limit: 20971520 bytes.');
  const asked = jsonOf(body);
  const parts = asked?.contents?.flatMap?.((content) => content?.parts ?? []);
  if (!parts?.length) return invalid('contents is not specified');
  // Both ways of writing a name stand on the pages.
  const either = (from, camel) => from?.[camel] ?? from?.[camel.replace(/[A-Z]/g, (letter) => `_${letter.toLowerCase()}`)];
  const config = either(asked, 'generationConfig');
  const thinking = either(either(config, 'thinkingConfig'), 'thinkingLevel');
  if (thinking !== undefined && !['low', 'medium', 'high'].includes(String(thinking).toLowerCase())) return invalid(`Thinking level ${thinking} is not supported for this model.`);

  const sound = parts.map((part) => either(part, 'inlineData')).find(Boolean);
  if (sound === undefined) throw new Mistake('this pretend judge needs a clip as inlineData');
  if (typeof sound?.data !== 'string' || !sound.data) return invalid('Invalid value at inline_data.data (TYPE_BYTES).');
  const [mime, ...options] = String(either(sound, 'mimeType')).toLowerCase().split(/;\s*/);
  if (!SOUNDS.includes(mime)) return invalid(`Unsupported MIME type: ${mime}`);
  const rate = Number(options.find((option) => option.startsWith('rate='))?.slice(5));
  if (mime === 'audio/l16' && !rate) return invalid('audio/l16 needs a rate.');
  const question = parts.map((part) => part?.text ?? '').join('\n');
  const { row, ms } = pick(Buffer.from(sound.data, 'base64'), { question, ...(mime === 'audio/l16' && { raw: { rate, channels: 1 } }) });
  if (!row) return null;

  const said = judgedOf(row, question);
  const format = config?.responseFormat?.text;
  const asJson = format?.mimeType === 'APPLICATION_JSON' || either(config, 'responseMimeType') === 'application/json';
  if (row.writes === undefined) fitsSchema(said, format?.schema ?? either(config, 'responseJsonSchema') ?? either(config, 'responseSchema'));
  // Guessed: a model that is only told in words to write JSON often puts it into a fence.
  const text = asJson || row.writes !== undefined ? said : `\`\`\`json\n${said}\n\`\`\``;
  // "Logs are kept for 55 days", for new projects too unless the request or the project says no. Nobody can delete one.
  const responseId = randomUUID().replaceAll('-', '').slice(0, 22);
  if (asked.store !== false) store.keep('log', responseId);
  const counts = { heard: Math.ceil((ms / 1000) * 32), read: Math.ceil(question.length / 4), written: Math.ceil(text.length / 4), thought: 64 };
  return {
    status: 200,
    json: {
      candidates: [{ content: { ...(text && { parts: [{ text }] }), role: 'model' }, finishReason: row.finish ?? 'STOP', index: 0 }],
      usageMetadata: {
        promptTokenCount: counts.heard + counts.read,
        candidatesTokenCount: counts.written,
        totalTokenCount: counts.heard + counts.read + counts.written + counts.thought,
        promptTokensDetails: [{ modality: 'TEXT', tokenCount: counts.read }, { modality: 'AUDIO', tokenCount: counts.heard }],
        thoughtsTokenCount: counts.thought,
      },
      modelVersion: MODEL,
      responseId,
    },
  };
}

export default {
  id: 'gemini-3.8-flash',
  judge: true,
  wrong: invalid,
  key: { header: 'x-goog-api-key' },
  routes: { 'POST /v1beta/models/{model}:generateContent': generate },
  refuse: {
    // The page of errors says 401; the page of troubles counts a wrong key among the 400s.
    key: refuse(401, 'UNAUTHENTICATED', 'The API key is missing, invalid, or expired.'),
    money: refuse(402, 'FAILED_PRECONDITION', 'Your Prepay credit balance is depleted.'),
    busy: refuse(429, 'RESOURCE_EXHAUSTED', 'Too many requests in a short period.'),
    down: refuse(503, 'UNAVAILABLE', 'The model is overloaded. Please try again later.'),
    // "If set, the prompt was blocked and no candidates are returned."
    model: { status: 200, json: { promptFeedback: { blockReason: 'PROHIBITED_CONTENT' }, usageMetadata: { promptTokenCount: 700, totalTokenCount: 700 }, modelVersion: MODEL, responseId: 'pretend' } },
  },
};
