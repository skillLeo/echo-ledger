// OpenAI's GPT-6.3 Astra as a judge, as its pages describe it, read on 25 December 2026:
//   https://developers.openai.com/api/docs/guides/audio-understanding.md
//   https://developers.openai.com/api/reference/resources/responses/methods/create.md
//   https://developers.openai.com/api/reference/resources/responses/methods/delete/
//   https://developers.openai.com/api/docs/guides/structured-outputs.md
//
// Its odd sides are kept on purpose: the answer is a list whose first item is the model's thinking, without a word of the
// answer; a question it will not answer is a message with a `refusal` in place of a text; one that was cut off is a 200
// with the status incomplete; the vendor keeps the answer unless the request says store: false. What the pages do not say is
// marked "guessed".

import { randomUUID } from 'node:crypto';
import { Mistake } from '../mistake.mjs';
import { jsonOf, soundKind } from '../read.mjs';
import { fitsSchema, judgedOf } from '../said.mjs';
import { refuse, REFUSALS, wrong } from './gpt-transcribe.mjs';

const MODEL = 'gpt-6.3-astra';
/** "low is the least reasoning it takes." */
const EFFORTS = ['low', 'medium', 'high', 'xhigh', 'max'];

const invalid = (param, message, code = 'invalid_value') => refuse(400, 'invalid_request_error', code, message, { param });
const newId = (kind) => `${kind}_${randomUUID().replaceAll('-', '')}`;

/** What a strict schema must have: every field is asked for, and there is no other one. */
const isStrict = (schema) => schema?.type !== 'object' || (schema.additionalProperties === false
  && Object.keys(schema.properties ?? {}).every((name) => schema.required?.includes?.(name) && isStrict(schema.properties[name])));

const answerOf = (output, { status = 'completed', reason = null, error = null, usage, store = false, id = newId('resp') } = {}) => ({
  status: 200,
  json: { id, object: 'response', created_at: Math.floor(Date.now() / 1000), status, error, incomplete_details: reason && { reason }, model: MODEL, output, store, usage },
});
const thinking = () => ({ id: newId('rs'), type: 'reasoning', summary: [] });
const message = (content, status = 'completed') => ({ id: newId('msg'), type: 'message', status, role: 'assistant', content: [content] });

function respond({ body, pick, store }) {
  const asked = jsonOf(body);
  if (asked === null || typeof asked !== 'object' || Array.isArray(asked)) return invalid(null, 'We could not parse the JSON body of your request.');
  if (asked.model !== MODEL) return refuse(404, 'invalid_request_error', 'model_not_found', `The model '${asked.model}' does not exist or you do not have access to it.`, { param: 'model' });
  if (asked.stream) throw new Mistake('this pretend judge does not stream');
  const effort = asked.reasoning?.effort ?? 'medium';
  if (!EFFORTS.includes(effort)) return invalid('reasoning.effort', `Unsupported value: '${effort}' is not supported with the '${MODEL}' model.`, 'unsupported_value');
  const content = Array.isArray(asked.input) ? asked.input.flatMap((item) => (Array.isArray(item?.content) ? item.content : [])) : [];
  const sound = content.find((part) => part?.type === 'input_audio');
  if (!sound) throw new Mistake('this pretend judge needs a clip as input_audio');
  if (sound.file_id !== undefined && sound.audio_url !== undefined) return invalid('input', 'supply exactly one of audio_url or file_id.');
  if (sound.file_id !== undefined) throw new Mistake('this pretend judge fetches nothing and has no uploaded files, so it cannot play file_id: send the clip as audio_url');
  const [, , data] = /^data:(audio\/[^;,]+)(?:;[^,]*)?;base64,(.+)$/is.exec(sound.audio_url ?? '') ?? [];
  if (data === undefined) return invalid('input', 'audio_url must be a data URL with audio in base64.');
  const raw = sound.format?.type === 'audio/pcm' ? { rate: sound.format.sample_rate, channels: 1 } : undefined;
  const bytes = Buffer.from(data, 'base64');
  if (raw ? !Number.isInteger(raw.rate) : soundKind(bytes) === null) return invalid('input', 'The audio could not be read.');
  const format = asked.text?.format;
  if (format?.type === 'json_schema' && !(typeof format.name === 'string' && /^[\w-]{1,64}$/.test(format.name) && format.schema)) return invalid('text.format', 'text.format needs a name and a schema.');
  if (format?.strict && !isStrict(format.schema)) return invalid('text.format.schema', `Invalid schema for response_format '${format.name}': every field must be required and 'additionalProperties' must be false.`, 'invalid_json_schema');

  const question = content.map((part) => (part?.type === 'input_text' ? part.text : '')).join('\n');
  const { row, ms } = pick(bytes, { raw, question });
  if (!row) return null;
  const said = judgedOf(row, question);
  if (row.writes === undefined) fitsSchema(said, format?.schema);
  // Guessed: a model that is only told in words to write JSON often puts it into a fence.
  const text = format?.type === 'json_schema' || row.writes !== undefined ? said : `\`\`\`json\n${said}\n\`\`\``;
  const [heard, read, written] = [Math.ceil(ms / 50), Math.ceil(question.length / 4), Math.ceil(text.length / 4)];
  const usage = { input_tokens: heard + read, input_tokens_details: { cached_tokens: 0 }, output_tokens: written + 64, output_tokens_details: { reasoning_tokens: 64 }, total_tokens: heard + read + written + 64 };
  const id = newId('resp');
  const keeps = asked.store !== false;
  if (keeps) store.keep('response', id);
  if (row.finish === 'failed') return answerOf([], { id, status: 'failed', error: { code: 'server_error', message: 'The model could not finish.' }, usage, store: keeps });
  const cut = row.finish !== undefined;
  return answerOf([thinking(), message({ type: 'output_text', text, annotations: [], logprobs: [] }, cut ? 'incomplete' : 'completed')], { id, usage, store: keeps, ...(cut && { status: 'incomplete', reason: row.finish }) });
}

/** An unknown id: the answer is guessed. */
const erase = ({ params: { id }, store }) => (store.drop('response', id)
  ? { status: 200, json: { id, object: 'response.deleted', deleted: true } }
  : refuse(404, 'invalid_request_error', null, `Response with id '${id}' not found.`, { param: 'id' }));

export default {
  id: MODEL,
  judge: true,
  wrong,
  key: { header: 'authorization', prefix: 'Bearer ' },
  routes: { 'POST /v1/responses': respond, 'DELETE /v1/responses/{id}': erase },
  refuse: {
    ...REFUSALS,
    model: answerOf([thinking(), message({ type: 'refusal', refusal: "I'm sorry, but I can't help with that." })], { usage: { input_tokens: 700, output_tokens: 70, total_tokens: 770 } }),
  },
};
