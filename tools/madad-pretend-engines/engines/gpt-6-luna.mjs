// OpenAI's GPT-6 Luna as the model that translates a line, asked through the same address as the judge beside it:
//   https://developers.openai.com/api/reference/resources/responses/methods/create.md
//   and what the real one answered to 600 lines of invented calls on 27 December 2026
//
// It hears nothing: a row fits by the text of the request (`asks`). `reasoning.effort` may be `none`, and then the answer has no
// thinking in front. An answer that was cut off is a 200 with the status incomplete, a refusal is a message with a `refusal` in place
// of a text, and the vendor keeps the answer unless the request says store: false. What the pages do not say is marked "guessed".

import { randomUUID } from 'node:crypto';
import { Mistake } from '../mistake.mjs';
import { jsonOf } from '../read.mjs';
import { refuse, REFUSALS, wrong } from './gpt-transcribe.mjs';

const MODEL = 'gpt-6-luna';
const EFFORTS = ['none', 'low', 'medium', 'high', 'xhigh'];

const invalid = (param, message, code = 'invalid_value') => refuse(400, 'invalid_request_error', code, message, { param });
const newId = (kind) => `${kind}_${randomUUID().replaceAll('-', '')}`;
const isText = (value) => typeof value === 'string' && value !== '';
const modelOf = (body) => jsonOf(body)?.model;

function answerOf(asked, content, reason) {
  const [read, written] = [Math.ceil(`${asked.instructions ?? ''}${asked.input ?? ''}`.length / 4), Math.ceil((content.text ?? content.refusal).length / 4)];
  const thinks = (asked.reasoning?.effort ?? 'medium') !== 'none';
  const status = reason ? 'incomplete' : 'completed';
  return {
    status: 200,
    json: {
      id: newId('resp'), object: 'response', created_at: Math.floor(Date.now() / 1000), status, error: null, incomplete_details: reason ? { reason } : null, model: MODEL,
      output: [...(thinks ? [{ id: newId('rs'), type: 'reasoning', summary: [] }] : []), { id: newId('msg'), type: 'message', status, role: 'assistant', content: [content] }],
      store: asked.store !== false,
      usage: { input_tokens: read, input_tokens_details: { cached_tokens: 0 }, output_tokens: written, output_tokens_details: { reasoning_tokens: 0 }, total_tokens: read + written },
    },
  };
}

function respond({ body, pick }) {
  const asked = jsonOf(body);
  if (asked.stream) throw new Mistake('this pretend model does not stream');
  if (!isText(asked.input)) throw new Mistake('this pretend model reads one text as input');
  if (asked.instructions !== undefined && !isText(asked.instructions)) return invalid('instructions', 'instructions must be a text.');
  const effort = asked.reasoning?.effort ?? 'medium';
  if (!EFFORTS.includes(effort)) return invalid('reasoning.effort', `Unsupported value: '${effort}' is not supported with the '${MODEL}' model.`, 'unsupported_value');
  // The least it takes is on the page; the words of the error are guessed.
  if (asked.max_output_tokens !== undefined && !(Number.isInteger(asked.max_output_tokens) && asked.max_output_tokens >= 16)) return invalid('max_output_tokens', "Invalid 'max_output_tokens': integer below minimum value. Expected a value >= 16.", 'integer_below_min_value');
  const { row } = pick(null, { question: `${asked.instructions ?? ''}\n${asked.input}` });
  return row && answerOf(asked, { type: 'output_text', text: row.writes, annotations: [], logprobs: [] }, row.finish);
}

/** What a relay asks to have its connection open before the first line. */
const about = () => ({ status: 200, json: { id: MODEL, object: 'model', created: 1_796_083_200, owned_by: 'system' } });

export default {
  id: MODEL,
  reads: true,
  /** The judge has the same address for a question: the model that it names says whose it is. */
  takes: (body) => body.length === 0 || modelOf(body) === MODEL,
  wrong,
  key: { header: 'authorization', prefix: 'Bearer ' },
  routes: { 'POST /v1/responses': respond, [`GET /v1/models/${MODEL}`]: about },
  refuse: {
    ...REFUSALS,
    model: ({ body }) => answerOf(jsonOf(body) ?? {}, { type: 'refusal', refusal: "I'm sorry, but I can't help with that." }),
  },
};
