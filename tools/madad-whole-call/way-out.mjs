// The one way out of a call with real companies. Everything of the run still asks 127.0.0.1; what stands in COMPANIES and was
// let through goes on to that company, everything else to the pretend ones.
//
// The real keys live in the memory of this program and nowhere else: the server, its database, the relay and the app know
// made-up ones, and each is changed for the real one on the way out. So no file and no log of a run can hold a real key.
// Nobody in the run can name a host: the method and the whole path choose it from the list below. A redirect is not followed.

import { createServer, request as askPlain } from 'node:http';
import { Agent, request as askSafely } from 'node:https';
import { randomBytes } from 'node:crypto';
import { connect } from 'node:net';
import { isEveryLine, isLook } from './call.mjs';
import { MOST_OF_A_PLAY, notEnough, stillGood } from './groq-day.mjs';

const HOUR_MS = 3_600_000;

/**
 * Whom a run may ask, and for what. `usd_an_hour` is for the guard of the money only, and higher than what is paid:
 * our server books 0.12 for a live stream (docs/API.md), and the rows of AssemblyAI and Groq say 0.30 and 0.111
 * (web/resources/madad/engines.jsonl). A clip counts for `least_ms` at least, as the company bills it. A model costs by
 * the token: `models` has the dollars for a million of them, in and out, and nobody else is asked. Haiku costs five times as
 * much for a question of more than 100,000 (Anthropic's price list, December 2026).
 */
export const COMPANIES = {
  soniox: {
    routes: {
      'POST /v1/auth/temporary-api-key': { host: 'api.soniox.com', gives_key: true },
      'GET /transcribe-websocket': { host: 'stt-rt.soniox.com', stream: true },
    },
    key: (key) => `Bearer ${key}`,
    usd_an_hour: 0.25,
  },
  assemblyai: {
    routes: { 'POST /v1/transcribe': { host: 'sync.eu.assemblyai.com' } },
    key: (key) => key,
    usd_an_hour: 0.45,
  },
  groq: {
    routes: { 'POST /openai/v1/audio/transcriptions': { host: 'api.groq.com' } },
    key: (key) => `Bearer ${key}`,
    usd_an_hour: 0.17,
    least_ms: 10_000,
  },
  anthropic: {
    routes: { 'POST /v1/messages': { host: 'api.anthropic.com', by_token: true }, 'GET /v1/models/claude-sonnet-5-6': { host: 'api.anthropic.com' } },
    header: 'x-api-key',
    key: (key) => key,
    usd_an_hour: 0,
    models: { 'claude-haiku-5-5': { in: 0.1, out: 0.5, long: 5 }, 'claude-sonnet-5-5': { in: 2, out: 10 }, 'claude-sonnet-5-6': { in: 2, out: 10 }, 'claude-opus-5-5': { in: 4, out: 20 } },
  },
  // The model that translates every line, and an ear, only where a start says that OpenAI may hear the voices (`openai_hears`).
  // A question about a model itself is free: it opens the connection. A clip costs 0.27 an hour, 10% more in the EU.
  openai: {
    routes: {
      'POST /v1/responses': { host: 'api.openai.com', by_token: true }, 'GET /v1/models/gpt-6-luna': { host: 'api.openai.com' },
      'POST /v1/audio/transcriptions': { host: 'api.openai.com', hears: true, usd_an_hour: 0.3 },
    },
    key: (key) => `Bearer ${key}`,
    usd_an_hour: 0,
    models: { 'gpt-6-luna': { in: 0.1, out: 0.5 } },
  },
};
/** Nobody can say more than this for one call: a slip of the hand must not cost much. An hour costs about 0.70, and the guard counts more. */
export const mostUsdOf = ({ duration_ms }) => Math.max(2, (1.2 * duration_ms) / HOUR_MS);
const LONG_QUESTION = 100_000;
/**
 * At most this part of the money is for the models. A question that is given up counts for as much as it may have become, and
 * at the end of the money the live words stop: many of those must never bring that about.
 */
const FOR_MODELS = 0.5;
/** And this part where models translate every line too. The ears of a long call need about 0.30 of 2.00 dollars. */
export const WITH_TRANSLATORS = 0.8;
/**
 * A machine that stays, for the owner's own trial: so much may all of it cost until it is stopped. The look for problems ends first,
 * and nothing else ends with it. Then the other models, and the ears last. `warn` are the parts at which the person is told.
 */
export const OF_A_STAND = { most_usd: 12, look_part: 0.8, models_part: 0.95, warn: [0.7, 0.9] };
const USD_A_SEARCH = 0.01;
/** Those that hear a line again, the first one first: with both, Groq is asked only in a doubt or when AssemblyAI does not answer. */
export const SECOND_EARS = ['assemblyai', 'groq'];
/** The relay asks a company that was busy again after this long. */
const HELD_BACK_S = 5;
/** Asked by `play`, and by nobody else: a play begins, and may ask Groq so often; and how often Groq was asked. */
const [PLAYS, GROQ] = ['POST /way-out/plays', 'GET /way-out/groq'];

/**
 * The live ear and one that hears a line again, or both of them, AssemblyAI first: with one ear alone it is no whole call.
 * Behind them the checking model, which also translates and writes sentences; without it a pretended one answers. And behind
 * that OpenAI, when one of its models shall translate every finished line.
 */
export function companiesOf(real) {
  const ears = [...SECOND_EARS, SECOND_EARS.join()];
  if (!ears.some((again) => [`soniox,${again}`, `soniox,${again},anthropic`, `soniox,${again},anthropic,openai`].includes(real))) throw new Error(`--real is ${ears.map((one) => `soniox,${one}`).join(' or ')}, and behind it ",anthropic" for the real checking model, and then ",openai" for the model that translates every line: one ear is not a whole call, and nobody else is let through`);
  return real.split(',');
}

/** The models that shall translate every line in a run with real companies: known ones, two at the most, of companies that are let through. */
export function translatesOf(names, companies, setting = '--translates') {
  const models = names.split(',');
  const strange = models.filter((model) => !companies.some((name) => Object.hasOwn(COMPANIES[name].models ?? {}, model)));
  if (strange.length || models.length > 2 || new Set(models).size !== models.length) throw new Error(`${setting} is one or two of the models of the companies that --real names${strange.length ? `, and not ${strange.join(', ')}` : ''}`);
  return names;
}

/** The dollars of an answer, by what it says it used. */
function usdOf({ in: input, out, long = 1 }, { input_tokens = 0, cache_creation_input_tokens: written = 0, cache_read_input_tokens: read = 0, output_tokens = 0, server_tool_use }) {
  // Written to the cache a token costs at most twice as much, read from it about a tenth.
  const times = input_tokens + written + read > LONG_QUESTION ? long : 1;
  return (times * ((input_tokens + 2 * written + read / 10) * input + output_tokens * out)) / 1_000_000 + (server_tool_use?.web_search_requests ?? 0) * USD_A_SEARCH;
}

/** What an answer says it used, also when it is written piece by piece: `{ usage, ended }`. */
function usedIn(text) {
  const read = (json) => { try { return JSON.parse(json); } catch { return undefined; } };
  const whole = read(text);
  if (whole) return { usage: whole.usage, ended: Boolean(whole.usage) };
  const events = [...text.matchAll(/^data: (.+)$/gm)].map(([, json]) => read(json)).filter(Boolean);
  const usage = Object.assign({}, ...events.map(({ usage: later, message }) => Object.fromEntries(Object.entries(later ?? message?.usage ?? {}).filter(([, value]) => value !== null))));
  return { usage, ended: events.some(({ type }) => type === 'message_delta') };
}

/** 16-bit samples, 16,000 of them in a second, one channel: what all of them get. */
const BYTES_PER_MS = 32;
const LARGEST_BODY = 64 * 1024 * 1024;
/** Those a program sets for its own connection. */
const OWN_HEADERS = ['host', 'connection', 'authorization', 'content-length', 'transfer-encoding', 'expect'];
const REFUSED = { 'content-type': 'application/json' };

const bodyOf = async (request) => {
  const parts = [];
  let size = 0;
  for await (const part of request) {
    size += part.length;
    if (size > LARGEST_BODY) throw new Error('too large');
    parts.push(part);
  }
  return Buffer.concat(parts);
};

export class WayOut {
  /** What went out: `{ company, route, status, began_ms, ms, audio_ms }`, without a word and without a key. */
  asked = [];
  #server = createServer((request, answer) => this.#ask(request, answer).catch((error) => this.#refuse(answer, 502, error.message)));
  #sockets = new Set();
  /** Connections stay open between two clips, as the relay's own do. */
  #agent = new Agent({ keepAlive: true, timeout: 90_000 });
  /** The real key of a stream, by the made-up one that the server and the app know. */
  #streams = new Map();
  #seen = new Set();
  /** What Groq said last about its day, how often it may still be asked in this play, and how often it was not for that reason. */
  #day;
  #may_ask_groq = Infinity;
  #held_back = 0;

  /**
   * `keys` holds the real key of each company that is let through. `most_usd` is all that this way out may cost: nothing new
   * goes out once it is reached, and a stream that runs then is closed. `models_part` of it at the most is for the models. With
   * `look_part` the look for problems ends when so much of all is out, and both parts are counted from everything that went out.
   * `ask` opens a request; tests give their own. `day` is
   * what Groq said last about its day (groq-day.mjs), and `told` hears each new word. `heard` gets each answer of an ear that
   * heard a line again, only when a run of an invented call wants to keep it. OpenAI gets a clip only with `openai_hears`.
   */
  static async start({ keys, pretend, most_usd, models_part = FOR_MODELS, look_part, ask = askSafely, day, told = () => {}, heard = () => {}, openai_hears = false }) {
    const unknown = Object.keys(keys).filter((name) => !Object.hasOwn(COMPANIES, name));
    if (unknown.length) throw new Error(`no way out to ${unknown.join(', ')}; there is one to ${Object.keys(COMPANIES).join(', ')}`);
    if (!(most_usd > 0)) throw new Error('say how much the run may cost');
    const way = new WayOut();
    Object.assign(way, { keys, pretend, most_usd, models_part, look_part, ask, told, heard, openai_hears });
    way.#day = day;
    for (const key of Object.values(keys)) way.#seen.add(key);
    way.#server.on('upgrade', (request, socket, head) => way.#stream(request, socket, head)).on('connection', (socket) => {
      way.#sockets.add(socket.once('close', () => way.#sockets.delete(socket)));
    });
    await new Promise((ready, failed) => way.#server.once('error', failed).listen(0, '127.0.0.1', ready));
    way.port = way.#server.address().port;
    return way;
  }

  /** What has gone out so far costs at most this. */
  usd() {
    return this.#usdOf(this.asked);
  }

  #usdOf(rows) {
    return rows.reduce((sum, { company, route, audio_ms, usd }) => sum + (usd ?? (audio_ms / HOUR_MS) * (COMPANIES[company].routes[route]?.usd_an_hour ?? COMPANIES[company].usd_an_hour)), 0);
  }

  /** How often Groq was asked since the start, and what is left of its day; undefined when it is none of the companies. */
  groq() {
    if (!this.keys.groq) return undefined;
    return { asked: this.asked.filter(({ company }) => company === 'groq').length, held_back: this.#held_back, ...stillGood(this.#day) };
  }

  /**
   * A play of so many lines begins. Behind AssemblyAI Groq gets a few clips of it, alone it may get one for each line: a play
   * for which too little of its day is left does not begin. `left` is what somebody knows better than its last word.
   */
  plays({ lines, left }) {
    if (!this.keys.groq) return;
    if (left !== undefined) this.#knowsOfDay({ left, of: this.#day?.of, said_at: new Date().toISOString() });
    const is_third = this.keys.assemblyai !== undefined;
    const [needs, day] = [is_third ? MOST_OF_A_PLAY : lines, stillGood(this.#day)];
    if (day && day.left < needs) throw notEnough(day, needs);
    this.#may_ask_groq = is_third ? MOST_OF_A_PLAY : Infinity;
  }

  #knowsOfDay(day) {
    this.#day = day;
    try {
      this.told(day);
    } catch {
      // Only the next machine misses it. The call goes on.
    }
  }

  /** What an answer of Groq says of its day. One that says nothing, or never came, counts as one clip. */
  #hearOfDay(headers = {}) {
    const [left, of] = ['remaining', 'limit'].map((name) => /^\d+$/.test(headers[`x-ratelimit-${name}-requests`] ?? '') ? Number(headers[`x-ratelimit-${name}-requests`]) : undefined);
    if (left !== undefined) this.#knowsOfDay({ left, of: of ?? this.#day?.of, said_at: new Date().toISOString() });
    else if (this.#day) this.#knowsOfDay({ ...this.#day, left: Math.max(0, this.#day.left - 1) });
  }

  /** Every real key that this program has held, to look for them in what the run left. */
  secrets() {
    return [...this.#seen];
  }

  /** A web page in a browser on this computer could reach the port too, and spend money. No program of a run sends these. */
  #isFromHere({ headers }) {
    return [`127.0.0.1:${this.port}`, `localhost:${this.port}`].includes(headers.host) && headers.origin === undefined;
  }

  /** Where a request goes; undefined when it goes to the pretend companies. */
  #placeOf({ method, url }) {
    const route = `${method} ${url.split('?')[0]}`;
    const company = Object.keys(this.keys).find((name) => Object.hasOwn(COMPANIES[name].routes, route));
    const place = company && { company, route, ...COMPANIES[company].routes[route] };
    return place?.hears && !this.openai_hears ? undefined : place;
  }

  #refuse(answer, status, why, headers) {
    if (answer.headersSent) return answer.destroy();
    answer.writeHead(status, { ...REFUSED, ...headers }).end(JSON.stringify({ error: `the way out: ${why}` }));
  }

  #headersFor(place, headers, key) {
    const { header = 'authorization', key: written } = COMPANIES[place.company];
    const kept = Object.fromEntries(Object.entries(headers).filter(([name]) => !OWN_HEADERS.includes(name) && name !== header));
    return { ...kept, host: place.host, [header]: written(key) };
  }

  /** A row of `asked`, and what is left to do when its answer is there. */
  #note({ company, route }) {
    const row = { company, route, status: 0, began_ms: Date.now(), ms: 0, audio_ms: 0 };
    this.asked.push(row);
    return { row, ended: (status) => Object.assign(row, { status, ms: Date.now() - row.began_ms }) };
  }

  async #ask(request, answer) {
    if (!this.#isFromHere(request)) return this.#refuse(answer, 403, 'only programs on this computer');
    const place = this.#placeOf(request);
    const body = await bodyOf(request);
    const own = `${request.method} ${request.url}`;
    if (own === PLAYS || own === GROQ) return this.#ofGroq(own === PLAYS && body, answer);
    if (!place) return this.#pretend(request, body, answer);
    if (place.stream) return this.#refuse(answer, 426, 'this address is a stream');
    if (place.by_token) return this.#askModel(place, request, body, answer);
    if (this.usd() >= this.most_usd) return this.#refuse(answer, 402, `the ${this.most_usd} dollars of this run are used up`);

    const is_groq = place.company === 'groq';
    if (is_groq && this.#may_ask_groq <= 0) {
      this.#held_back += 1;
      return this.#refuse(answer, 429, `this play has asked Groq ${MOST_OF_A_PLAY} times`, { 'retry-after': String(HELD_BACK_S) });
    }
    if (is_groq) this.#may_ask_groq -= 1;
    const { row, ended } = this.#note(place);
    // The sound in a form is nearly all of it, so this counts a little too much.
    if (!place.gives_key) row.audio_ms = Math.max(COMPANIES[place.company].least_ms ?? 0, Math.ceil(body.length / BYTES_PER_MS));
    const options = { agent: this.#agent, rejectUnauthorized: true, host: place.host, port: 443, method: request.method, path: request.url, headers: { ...this.#headersFor(place, request.headers, this.keys[place.company]), 'content-length': body.length } };
    const came = await new Promise((ready, failed) => this.ask(options, ready).once('error', () => {
      if (is_groq) this.#hearOfDay();
      failed(new Error(`${place.host} did not answer`));
    }).end(body));
    if (is_groq) this.#hearOfDay(came.headers);
    const said = await bodyOf(came);
    ended(came.statusCode);
    if (SECOND_EARS.includes(place.company) && came.statusCode < 300) this.heard({ company: place.company, began_ms: row.began_ms, audio_ms: row.audio_ms, said: said.toString('utf8') });
    if (came.statusCode >= 300 && came.statusCode < 400) return this.#refuse(answer, 502, `${place.host} sends somewhere else, and nobody goes there`);
    const headers = Object.fromEntries(['content-type', 'retry-after'].filter((name) => came.headers[name]).map((name) => [name, came.headers[name]]));
    answer.writeHead(came.statusCode, headers).end(place.gives_key && came.statusCode < 300 ? this.#withoutKey(said) : said);
  }

  #ofGroq(play, answer) {
    try {
      if (play) this.plays(JSON.parse(play));
    } catch (error) {
      return this.#refuse(answer, 409, error.message);
    }
    answer.writeHead(200, REFUSED).end(JSON.stringify(this.groq() ?? {}));
  }

  /**
   * A question to a model. Its answer goes on as it comes, for a sentence is read while it is written. Until it has said what
   * it used, it counts for as much as it may become; so also when nobody waits for it any more.
   */
  async #askModel(place, request, body, answer) {
    let asks;
    try { asks = JSON.parse(body); } catch { /* It is refused below. */ }
    const { models } = COMPANIES[place.company];
    const price = Object.hasOwn(models, asks?.model) && models[asks.model];
    const most_tokens = asks?.max_tokens ?? asks?.max_output_tokens;
    if (!price || !(Number.isInteger(most_tokens) && most_tokens > 0)) return this.#refuse(answer, 400, 'a model whose price is known, and a number for max_tokens');
    // A faster answer costs twice as much. A token has about two bytes or more, also in Arabic and Urdu.
    const times = asks.speed === 'fast' ? 2 : 1;
    const searches = (asks.tools ?? []).reduce((sum, { type, max_uses = 5 }) => sum + (/^web_search/.test(type) ? max_uses : 0), 0);
    const costs = (usage) => times * usdOf(price, usage);
    const most = costs({ cache_creation_input_tokens: Math.ceil(body.length / 2), output_tokens: most_tokens, server_tool_use: { web_search_requests: searches } });
    if (this.usd() + most > this.most_usd) return this.#refuse(answer, 402, `the ${this.most_usd} dollars of this run are used up`);
    // A 400 is trouble of this question alone. After a 402 the relay would leave the company alone, and no line had its translation.
    if (this.look_part && isLook({ method: request.method, body }) && this.usd() + most > this.most_usd * this.look_part) return this.#refuse(answer, 400, 'what the look for problems may cost here is used up');
    const out_already = this.look_part ? this.usd() : this.#usdOf(this.asked.filter(({ model }) => model));
    if (out_already + most > this.most_usd * this.models_part) return this.#refuse(answer, 402, 'what the models may cost in this run is used up');

    const { row, ended } = this.#note(place);
    Object.assign(row, { model: asks.model, usd: most, ...(isEveryLine({ method: request.method, body }) && { every_line: true }) });
    const headers = { ...this.#headersFor(place, request.headers, this.keys[place.company]), 'content-length': body.length };
    delete headers['accept-encoding']; // what it used is read out of the answer
    const out = this.ask({ agent: this.#agent, rejectUnauthorized: true, host: place.host, port: 443, method: request.method, path: request.url, headers });
    answer.once('close', () => { if (!answer.writableFinished) out.destroy(); });
    // Without a connection nothing left, so nobody can want money for it.
    let connected = false;
    out.once('socket', (socket) => {
      if (!socket.connecting) connected = true; // one that is open since the question before
      else socket.once(socket.encrypted ? 'secureConnect' : 'connect', () => { connected = true; });
    });
    return new Promise((done) => {
      out.once('error', () => {
        if (!connected) row.usd = 0;
        ended(row.status || 502);
        this.#refuse(answer, 502, `${place.host} did not answer`);
        done();
      });
      out.once('response', (came) => {
        row.status = came.statusCode;
        if (came.statusCode >= 300) row.usd = 0;
        if (came.statusCode >= 300 && came.statusCode < 400) {
          came.resume();
          ended(came.statusCode);
          this.#refuse(answer, 502, `${place.host} sends somewhere else, and nobody goes there`);
          return done();
        }
        answer.writeHead(came.statusCode, Object.fromEntries(['content-type', 'retry-after', 'request-id'].filter((name) => came.headers[name]).map((name) => [name, came.headers[name]])));
        const parts = [];
        came.on('data', (part) => { parts.push(part); answer.write(part); });
        came.once('close', () => {
          ended(came.statusCode);
          const { usage, ended: is_whole } = usedIn(Buffer.concat(parts).toString('utf8'));
          if (came.statusCode < 300 && came.complete && is_whole) row.usd = costs(usage);
          // Given up on its way: what it was asked with is known, and the answer may have become as long as it was allowed.
          else if (came.statusCode < 300 && usage?.input_tokens !== undefined) row.usd = Math.min(most, costs({ ...usage, output_tokens: most_tokens, server_tool_use: { web_search_requests: searches } }));
          if (came.complete) answer.end(); else answer.destroy();
          done();
        });
      });
      out.end(body);
    });
  }

  /** The answer with a made-up key in the place of the real one, which opens one stream and is kept here. */
  #withoutKey(said) {
    const given = JSON.parse(said.toString('utf8'));
    const [real, made_up] = [given.api_key, `pretend-stream-${randomBytes(18).toString('hex')}`];
    if (typeof real !== 'string' || !real) throw new Error('an answer without a key');
    this.#seen.add(real);
    this.#streams.set(made_up, real);
    return JSON.stringify({ ...given, api_key: made_up });
  }

  #pretend(request, body, answer) {
    return new Promise((done, failed) => {
      const headers = { ...request.headers, host: `127.0.0.1:${this.pretend}`, 'content-length': body.length };
      delete headers['transfer-encoding'];
      const on = askPlain({ host: '127.0.0.1', port: this.pretend, method: request.method, path: request.url, headers }, (came) => {
        answer.writeHead(came.statusCode, came.headers);
        came.pipe(answer);
        came.once('end', done).once('error', failed);
      });
      on.once('error', failed).end(body);
    });
  }

  /** A stream: its first request with the real key, and from then on every byte as it is, both ways. */
  #stream(request, socket, head) {
    socket.on('error', () => {});
    const place = this.#placeOf(request);
    const no = (status, why) => socket.end(`HTTP/1.1 ${status}\r\ncontent-type: text/plain\r\nconnection: close\r\n\r\nthe way out: ${why}`);
    if (!this.#isFromHere(request)) return no('403 Forbidden', 'only programs on this computer');
    if (!place) return this.#pretendStream(request, socket, head);
    if (!place.stream) return no('400 Bad Request', 'this address is no stream');
    if (this.usd() >= this.most_usd) return no('402 Payment Required', `the ${this.most_usd} dollars of this run are used up`);
    const made_up = /^Bearer (\S+)$/.exec(request.headers.authorization ?? '')?.[1];
    const key = this.#streams.get(made_up);
    if (!key) return no('401 Unauthorized', 'nobody gave this key');

    const { row, ended } = this.#note(place);
    const headers = { ...this.#headersFor(place, request.headers, key), connection: 'Upgrade', upgrade: 'websocket' };
    const out = this.ask({ agent: false, rejectUnauthorized: true, host: place.host, port: 443, method: 'GET', path: request.url, headers });
    out.once('error', () => { ended(502); no('502 Bad Gateway', `${place.host} did not answer`); });
    out.once('response', (came) => { came.resume(); ended(came.statusCode); no(`${came.statusCode} ${came.statusMessage}`, `${place.host} said no`); });
    out.once('upgrade', (came, far, first) => {
      row.status = 101;
      const lines = Object.entries(came.headers).map(([name, value]) => `${name}: ${value}`);
      socket.write(`HTTP/1.1 101 Switching Protocols\r\n${lines.join('\r\n')}\r\n\r\n`);
      this.#sockets.add(far);
      for (const one of [socket, far]) one.setNoDelay?.(true);
      far.on('error', () => {}).once('close', () => { this.#sockets.delete(far); ended(101); socket.destroy(); });
      socket.once('close', () => far.destroy());
      socket.on('data', (bytes) => {
        row.audio_ms += bytes.length / BYTES_PER_MS;
        if (this.usd() >= this.most_usd) far.destroy();
      });
      if (first.length) socket.write(first);
      if (head.length) far.write(head);
      far.pipe(socket);
      socket.pipe(far);
    });
    out.end();
  }

  #pretendStream(request, socket, head) {
    const on = connect(this.pretend, '127.0.0.1', () => {
      const lines = [];
      for (let i = 0; i < request.rawHeaders.length; i += 2) {
        const [name, value] = request.rawHeaders.slice(i, i + 2);
        lines.push(`${name}: ${/^host$/i.test(name) ? `127.0.0.1:${this.pretend}` : value}`);
      }
      on.write(`${request.method} ${request.url} HTTP/1.1\r\n${lines.join('\r\n')}\r\n\r\n`);
      if (head.length) on.write(head);
      on.pipe(socket);
      socket.pipe(on);
    });
    on.on('error', () => socket.destroy()).once('close', () => socket.destroy());
    socket.once('close', () => on.destroy());
  }

  close() {
    for (const socket of this.#sockets) socket.destroy();
    this.#agent.destroy();
    return new Promise((closed) => this.#server.close(closed));
  }
}
