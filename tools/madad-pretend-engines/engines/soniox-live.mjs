// Soniox while somebody speaks, as its pages describe it, read on 25 December 2026:
//   https://docs.soniox.com/stt/api-reference/websocket-api
//   https://docs.soniox.com/stt/rt/connection-keepalive, /real-time-transcription, /endpoint-detection and
//   /manual-finalization beside it
//   https://docs.soniox.com/guides/authentication/websocket-authentication and /migrate-websocket-authentication
//   https://docs.soniox.com/api-reference/errors
//
// Its odd sides are kept on purpose: the first words are not final and come again in every answer, sometimes as other
// words; the end of a sentence is a token, `<end>`; an empty text ends the stream, and an empty piece of sound does not;
// after 20 s without sound and without a keepalive it hangs up; an error is one more message, and then the connection
// closes, also when the key is wrong. It plays the time from 15 January 2027 on: the key goes with the connection, and one
// that stands only in the first message is refused. What the pages do not say is marked "guessed".

import { randomUUID } from 'node:crypto';
import { isLanguage, jsonOf } from '../read.mjs';
import { phrasesOf, piecesOf } from '../said.mjs';
import soniox from './soniox-async-v6.mjs';

const MODEL = /^stt-rt-(v\d+|preview)$/;
/** So much silence ends a run of words. A room is never quite silent: far below the loudest sample of the run is silence. */
const PAUSE_MS = 200;
const SILENCE = 0.02;
/** How fast words come before the end of a run is known. */
const WORD_MS = 300;
/** An answer goes out at least this often while sound comes, also without words. */
const ANSWER_MS = 240;

/** The same refusals as over HTTP, as a message of the stream. */
const asMessage = ({ json: { status_code, error_type, message, more_info, request_id } }) => ({ tokens: [], error_code: status_code, error_type, error_message: message, more_info, request_id });
const invalid = (message) => asMessage(soniox.wrong(message));

/** What stands before the key in the list of protocols, where a browser has to put it. */
const KEY_FOLLOWS = 'soniox-api-key';
const protocolsOf = ({ headers }) => (headers['sec-websocket-protocol'] ?? '').split(',').map((one) => one.trim()).filter(Boolean);
/** Guessed: that the name is what comes back. One of the two must, or a browser hangs up, and the other one is the key. */
const protocolOf = (request) => (protocolsOf(request).includes(KEY_FOLLOWS) ? KEY_FOLLOWS : undefined);

/** Why the connection is not let in; undefined when its key is there. The words are those of the pages. */
function unsigned(request, asked) {
  const list = protocolsOf(request);
  const header = request.headersDistinct.authorization?.join(', ');
  const named = list.includes(KEY_FOLLOWS);
  if (named && header !== undefined) return invalid('Send the API key either in the Authorization header or in the WebSocket protocols list, not both.');
  // Guessed: that the other order is refused, and what an older `temp:` key gets, which "is not a valid entry" of the list.
  if (named && !(list.length === 2 && list[0] === KEY_FOLLOWS && !list[1].startsWith('temp:'))) return invalid('soniox-api-key must be sent in the WebSocket protocols list together with exactly one other entry, the API key.');
  const key = named ? list[1] : /^Bearer (\S+)$/.exec(header ?? '')?.[1];
  if (header !== undefined && !key) return invalid('Authorization header must be "Bearer <api_key>".');
  if (!key) return asMessage({ json: { ...soniox.refuse.key.json, message: 'Missing API key. Send it with the connection: the Authorization header "Bearer <api_key>", or soniox-api-key and the key in the WebSocket protocols list.' } });
  if (![undefined, key].includes(asked?.api_key)) return invalid('The api_key in the start request does not match the API key sent with the connection. Send the same key or omit it.');
  return undefined;
}

/** What is wrong with the first message; undefined when nothing is. */
function wrongIn(asked) {
  if (!MODEL.test(asked.model)) return 'model: not a model for real-time transcription';
  if (asked.audio_format !== 'pcm_s16le') return 'audio_format: this pretend Soniox hears pcm_s16le only';
  if (![asked.sample_rate / 100, asked.num_channels].every((one) => Number.isInteger(one) && one > 0)) return 'sample_rate and num_channels are required for raw audio';
  const listed = (value) => value === undefined || (Array.isArray(value) && value.every((one) => typeof one === 'string'));
  if (!listed(asked.language_hints) || asked.language_hints?.some((code) => !isLanguage(code))) return 'language_hints: a list of language codes';
  if (asked.context !== undefined && (asked.context === null || typeof asked.context !== 'object' || !listed(asked.context.terms))) return 'context: terms is a list of texts';
  for (const name of ['language_hints_strict', 'enable_endpoint_detection', 'enable_language_identification', 'enable_speaker_diarization']) if (![undefined, true, false].includes(asked[name])) return `${name}: true or false`;
  const delay = asked.max_endpoint_delay_ms;
  if (delay !== undefined && !(delay >= 500 && delay <= 3000)) return 'max_endpoint_delay_ms: from 500 to 3000';
  const to = asked.translation;
  if (to !== undefined && !(to?.type === 'one_way' && isLanguage(to.target_language)) && !(to?.type === 'two_way' && isLanguage(to.language_a) && isLanguage(to.language_b))) return 'translation: one_way with target_language, or two_way with language_a and language_b';
  return undefined;
}

/**
 * One stream. `say(answer, after_ms)` sends one message, `end(answer)` the last one, and `pick` gives the row for a run of
 * sound. It returns what to do with each piece of sound and each text, or the refusal of the first message.
 */
function listen({ asked, say, end, pick }) {
  const wrong = wrongIn(asked);
  if (wrong) return { refusal: invalid(wrong) };
  const raw = { rate: asked.sample_rate, channels: asked.num_channels };
  const block = Math.round(raw.rate / 100) * raw.channels * 2;
  const patience = asked.max_endpoint_delay_ms ?? 2000;
  const target = asked.translation && (asked.translation.target_language ?? asked.translation.language_a);
  let left = Buffer.alloc(0);
  let now = 0;
  let settled = 0;
  let answered = 0;
  let shown = 0;
  let silence = 0;
  let noise = 0;
  /** The run of sound that is heard now. */
  let run = null;
  /** Something was said since the last `<end>`. */
  let speaking = false;
  let first = true;

  const about = () => ({ final_audio_proc_ms: settled, total_audio_proc_ms: now });
  const tokensOf = (words, is_final, { locale, confidence } = {}) => words.flatMap((word, i) => {
    const pieces = piecesOf(word.text, 4);
    const each = ((word.end_ms ?? 0) - (word.start_ms ?? 0)) / pieces.length;
    return pieces.map((piece, j) => ({
      text: (j || (first && !i) ? '' : ' ') + piece,
      ...(word.start_ms !== undefined && { start_ms: Math.floor(word.start_ms + j * each), end_ms: Math.floor(word.start_ms + (j + 1) * each) }),
      confidence: word.confidence ?? confidence ?? 0.9,
      is_final,
      ...(asked.enable_speaker_diarization && { speaker: '1' }),
      ...((asked.enable_language_identification || target) && { language: locale ?? asked.language_hints?.[0] ?? 'en' }),
      ...(target && { translation_status: 'original' }),
    }));
  });
  const mark = (text) => ({ text, start_ms: now, end_ms: now, confidence: 1, is_final: true });

  /** The words so far, none of them final: `draft` of the row, or its own words. */
  function drafts() {
    const { row } = pick({ loudest: run.loudest, ms: now - run.from }, { languages: asked.language_hints });
    if (!row) return [];
    const words = (row.draft ?? phrasesOf(row, 1000).map((phrase) => phrase.text).join(' ')).split(/\s+/).filter(Boolean);
    return words.slice(0, Math.floor((now - silence - run.from) / WORD_MS)).map((text, i) => ({ text, start_ms: run.from + i * WORD_MS, end_ms: run.from + (i + 1) * WORD_MS }));
  }

  /** The run is over: its words are final. Null when no row fits it. */
  function settle() {
    if (!run) return { tokens: [], after_ms: 0 };
    const { row, ms } = pick(Buffer.concat(run.sound), { raw, languages: asked.language_hints });
    const { from } = run;
    run = null;
    settled = now;
    if (!row) return null;
    const tokens = phrasesOf(row, ms).flatMap((phrase) => {
      const words = phrase.words.map((word) => (word.start_ms === undefined ? word : { ...word, start_ms: from + word.start_ms, end_ms: from + word.end_ms }));
      const all = tokensOf(words, true, phrase);
      first &&= !all.length;
      return all;
    });
    speaking ||= tokens.length > 0;
    // Guessed: that the translation comes with the final words. It has no times.
    if (target && row.translated) tokens.push(...piecesOf(row.translated, 4).map((text) => ({ text, confidence: 0.9, is_final: true, translation_status: 'translation', language: target, source_language: asked.language_hints?.[0] ?? 'en' })));
    return { tokens, after_ms: row.after_ms ?? 0 };
  }
  const finals = (last) => {
    const heard = settle();
    if (!heard) return end(asMessage({ json: { status_code: 500, error_type: 'pretend', message: 'no row fits this run of sound for soniox-live', request_id: randomUUID() } }));
    if (last) heard.tokens.push(mark(last));
    if (last === '<end>') [speaking, first] = [false, true];
    [answered, shown] = [now, 0];
    return heard.tokens.length && say({ tokens: heard.tokens, ...about() }, heard.after_ms);
  };

  return {
    sound(bytes) {
      left = Buffer.concat([left, bytes]);
      while (left.length >= block) {
        const piece = left.subarray(0, block);
        left = left.subarray(block);
        now += 10;
        let loudest = 0;
        for (let at = 0; at < block; at += 2) loudest = Math.max(loudest, Math.abs(piece.readInt16LE(at)));
        // Between two runs: no louder than twice the noise of the pause.
        const isSilent = loudest <= (run ? run.loudest * SILENCE : noise * 2);
        if (run) noise = isSilent ? Math.max(noise, loudest) : 0;
        silence = isSilent ? silence + 10 : 0;
        if (!isSilent) run ??= { from: now - 10, loudest: 0, sound: [], waiting: [] };
        if (run) run.loudest = Math.max(run.loudest, loudest);
        if (run) {
          // The silence at its end is not a part of it.
          run.waiting.push(piece);
          if (!isSilent) run.sound.push(...run.waiting.splice(0));
        }
        if (run && silence >= PAUSE_MS) finals();
        if (speaking && asked.enable_endpoint_detection && silence >= patience) finals('<end>');
      }
      const words = run ? drafts() : [];
      if (words.length === shown && now - answered < ANSWER_MS) return;
      [answered, shown] = [now, words.length];
      say({ tokens: tokensOf(words, false), ...about() });
    },
    text(message) {
      if (message === '') {
        finals();
        return end({ tokens: [], ...about(), finished: true });
      }
      const type = jsonOf(Buffer.from(message))?.type;
      if (type === 'keepalive') return undefined;
      if (type === 'finalize') return finals('<fin>');
      return end(invalid('unknown control message'));
    },
  };
}

/** A key for one stream, which an app may have. Its status is guessed. */
function lendKey({ body }) {
  const asked = jsonOf(body);
  if (asked?.usage_type !== 'transcribe_websocket') return soniox.wrong('usage_type: transcribe_websocket');
  const seconds = asked.expires_in_seconds;
  if (!(Number.isInteger(seconds) && seconds >= 1 && seconds <= 3600)) return soniox.wrong('expires_in_seconds: from 1 to 3600');
  return { status: 201, json: { api_key: `snx_temp_pretend-${randomUUID()}`, expires_at: new Date(Date.now() + seconds * 1000).toISOString() } };
}

export default {
  id: 'soniox-live',
  key: soniox.key,
  wrong: soniox.wrong,
  routes: { 'WS /transcribe-websocket': listen, 'POST /v1/auth/temporary-api-key': lendKey },
  asMessage,
  protocolOf,
  unsigned,
  stops: true,
  refuse: soniox.refuse,
};
