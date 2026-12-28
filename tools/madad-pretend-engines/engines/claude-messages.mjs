// Claude's messages address, as Anthropic's pages describe it, read on 25 December 2026:
//   https://platform.claude.com/docs/en/api/messages, /api/errors and /build-with-claude/streaming beside it
//   /api/models/retrieve, read on 27 December 2026
//   and the facts that services/assist-relay/src/provider/anthropic.rs keeps, checked in November 2026
//
// It hears nothing: a row fits by the text of the request (`asks`). Its odd sides are kept on purpose: a stream comes in
// pieces that end in the middle of a line and of a letter, with a ping among them; a model that thinks begins with a block
// that has no text; an error can come after a good beginning; a refusal is a 200 whose stop_reason says so; too many
// people at once is a 529. What the pages do not say is marked "guessed".

import { randomUUID } from 'node:crypto';
import { jsonOf } from '../read.mjs';
import { piecesOf } from '../said.mjs';

const VERSIONS = ['2023-06-01', '2026-10-21'];
const EFFORTS = ['low', 'medium', 'high', 'xhigh', 'max'];
const SAMPLING = ['temperature', 'top_p', 'top_k'];

const newId = (kind) => `${kind}_${randomUUID().replaceAll('-', '').slice(0, 24)}`;
const wrong = (type, message) => ({ type: 'error', error: { type, message }, request_id: newId('req') });
const refuse = (status, type, message, headers) => ({ status, json: wrong(type, message), headers });
const invalid = (message) => refuse(400, 'invalid_request_error', message);
const event = (data) => `event: ${data.type}\ndata: ${JSON.stringify(data)}\n\n`;

const isObject = (value) => value !== null && typeof value === 'object' && !Array.isArray(value);
/** The blocks of a system text or of a message; null when it is neither a text nor a list of blocks. */
const blocksOf = (content) => (typeof content === 'string' ? [{ type: 'text', text: content }] : Array.isArray(content) && content.every(isObject) ? content : null);

/** What is wrong with a request; undefined when nothing is. */
function wrongIn(asked, version) {
  if (!isObject(asked)) return 'The request body is not valid JSON';
  if (!Number.isInteger(asked.max_tokens) || asked.max_tokens < 0) return 'max_tokens: Field required';
  if (asked.max_tokens === 0 && asked.stream) return 'max_tokens: 0 cannot be used with stream';
  const sampling = SAMPLING.find((name) => asked[name] !== undefined);
  if (version === '2026-10-21' && sampling) return `${sampling}: Extra inputs are not permitted`;
  if (!Array.isArray(asked.messages) || !asked.messages.length) return 'messages: at least one message is required';
  const all = [];
  for (const [i, message] of asked.messages.entries()) {
    const blocks = blocksOf(message?.content);
    if (!blocks || !['user', 'assistant', 'system'].includes(message.role)) return `messages.${i}: a message has a role and content`;
    if (message.role === 'system' && (i === 0 || i !== asked.messages.length - 1)) return `messages.${i}: a system message is the last one, after a user message`;
    all.push(...blocks);
  }
  if (asked.messages[0].role !== 'user') return 'messages: the first message must use the user role';
  const system = asked.system === undefined ? [] : blocksOf(asked.system);
  if (!system) return 'system: a text or a list of blocks';
  all.push(...system);
  if (all.some((block) => block.type === 'text' && !(typeof block.text === 'string' && block.text))) return 'messages: text content blocks must be non-empty';
  if (all.filter((block) => block.cache_control).length > 4) return 'A maximum of 4 blocks with cache_control may be provided.';
  const effort = asked.output_config?.effort;
  if (effort !== undefined && !EFFORTS.includes(effort)) return `output_config.effort: one of ${EFFORTS.join(', ')}`;
  const off = asked.thinking?.type;
  if (off !== undefined && /opus/.test(asked.model)) return `thinking.type: ${off} is not supported for this model`;
  if (off === 'disabled' && /sonnet/.test(asked.model)) return 'thinking.type: disabled is not supported for this model';
  return undefined;
}

/** The answer as one JSON, or as the events of a stream. */
function answerOf(asked, text, stop_reason) {
  const about = { id: newId('msg'), type: 'message', role: 'assistant', model: asked.model, content: [], stop_reason: null, stop_sequence: null };
  const input = { input_tokens: Math.ceil(JSON.stringify([asked.system, asked.messages]).length / 4), cache_creation_input_tokens: 0, cache_read_input_tokens: 0 };
  const output_tokens = Math.ceil(text.length / 4);
  if (!asked.stream) return { status: 200, json: { ...about, content: text ? [{ type: 'text', text }] : [], stop_reason, usage: { ...input, output_tokens } } };
  // Without thinking only when the request turned it off: its text is never sent, only that there was some.
  const blocks = [
    ...(asked.thinking ? [] : [{ block: { type: 'thinking', thinking: '', signature: '' }, deltas: [{ type: 'signature_delta', signature: 'cHJldGVuZA==' }] }]),
    ...(text ? [{ block: { type: 'text', text: '' }, deltas: piecesOf(text, 4).map((piece) => ({ type: 'text_delta', text: piece })) }] : []),
  ];
  const events = [
    { type: 'message_start', message: { ...about, usage: { ...input, output_tokens: 1 } } },
    { type: 'ping' },
    ...blocks.flatMap(({ block, deltas }, index) => [
      { type: 'content_block_start', index, content_block: block },
      ...deltas.map((delta) => ({ type: 'content_block_delta', index, delta })),
      { type: 'content_block_stop', index },
    ]),
    { type: 'message_delta', delta: { stop_reason, stop_sequence: null }, usage: { output_tokens } },
    { type: 'message_stop' },
  ];
  return { status: 200, events: events.map(event), headers: { 'content-type': 'text/event-stream; charset=utf-8', 'cache-control': 'no-cache' } };
}

function answer({ headers, body, pick }) {
  const version = headers['anthropic-version'];
  if (!VERSIONS.includes(version)) return invalid(version ? `anthropic-version: "${version}" is not a valid version` : 'anthropic-version: header is required');
  const asked = jsonOf(body);
  if (isObject(asked) && !/^claude-[a-z0-9-]+$/.test(asked.model)) return refuse(404, 'not_found_error', `model: ${asked.model}`);
  const mistake = wrongIn(asked, version);
  if (mistake) return invalid(mistake);
  // It fills the cache and writes nothing.
  if (asked.max_tokens === 0) return answerOf(asked, '', 'max_tokens');
  const question = [asked.system, ...asked.messages.map((message) => message.content)].flatMap((content) => (content === undefined ? [] : blocksOf(content))).map((block) => block.text ?? '').join('\n');
  const { row } = pick(null, { question });
  return row && answerOf(asked, row.writes ?? row.hears, row.finish ?? 'end_turn');
}

/** What a relay asks to have its connection open before the first line. */
const about = (id) => () => ({ status: 200, json: { type: 'model', id, display_name: id, created_at: '2026-01-01T00:00:00Z' } });

export default {
  id: 'claude-messages',
  reads: true,
  key: { header: 'x-api-key' },
  wrong: invalid,
  routes: { 'POST /v1/messages': answer, 'GET /v1/models/claude-sonnet-5-6': about('claude-sonnet-5-6') },
  /** What comes after a good beginning, when the engine is overloaded in the middle of a stream. */
  stops: event(wrong('overloaded_error', 'Overloaded')),
  refuse: {
    key: refuse(401, 'authentication_error', 'invalid x-api-key'),
    money: refuse(402, 'billing_error', 'Your credit balance is too low to access the API.'),
    // That it says how long to wait is on the page of limits; how long is guessed.
    busy: refuse(429, 'rate_limit_error', 'This request would exceed your rate limit.', { 'retry-after': '1' }),
    down: refuse(529, 'overloaded_error', 'Overloaded'),
    model: ({ body }) => answerOf(jsonOf(body) ?? {}, '', 'refusal'),
  },
};
