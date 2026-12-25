// The pretend engines: one server on this computer that answers like the vendors' own addresses, breaks on command and
// keeps every request whole. The vendors' paths differ, so one port plays all of them. README.md explains the use.
//
// Nothing is written to a file or printed: the requests live in memory until they are cleared or the program ends.

import { createServer } from 'node:http';
import azureMai from './engines/azure-mai.mjs';
import { clipOf, jsonOf, partsOf, textsOf } from './read.mjs';

const ENGINES = [azureMai];
/** What can be broken, and its number when none is given: for `slow`, the milliseconds an answer comes late. */
const FAULTS = { slow: 5000 };
/** Above every clip and every file the drivers send. */
const LARGEST_BODY = 64 * 1024 * 1024;
/** Where a test talks to the program itself. No vendor has such a path. */
const OWN = '/_pretend/';

/** A mistake of the test, not of the driver under test. */
export class Mistake extends Error {}

/** The rows of answers, checked, so a wrong field name does not turn into an answer that is quietly never given. */
function checkedRows(rows) {
  if (!Array.isArray(rows)) throw new Mistake('the answers are a list of rows');
  const known = ['engine', 'clip', 'lang', 'longer_than_ms', 'text', 'phrases', 'words', 'confidence', 'locale', 'ms', 'after_ms'];
  for (const [i, row] of rows.entries()) {
    const wrong = Object.keys(row ?? {}).find((name) => !known.includes(name));
    if (wrong !== undefined) throw new Mistake(`row ${i + 1} has "${wrong}"; a row has ${known.join(', ')}`);
    if (typeof row?.text !== 'string' && !Array.isArray(row?.phrases)) throw new Mistake(`row ${i + 1} has no text`);
    if (row.engine !== undefined) checkedEngine(row.engine);
  }
  return rows;
}

function checkedEngine(id) {
  if (!ENGINES.some((engine) => engine.id === id)) throw new Mistake(`there is no engine ${id}; there are ${ENGINES.map((engine) => engine.id).join(', ')}`);
  return id;
}

export class PretendEngines {
  #server;
  #started = performance.now();
  #rows = [];
  #faults = new Map();
  #requests = [];

  /** `port` 0 takes any free one. `answers` are the rows of README.md, "The answers". */
  static async start({ port = 0, answers = [] } = {}) {
    const engines = new PretendEngines();
    engines.answers(answers);
    engines.#server = createServer((request, response) => engines.#take(request, response));
    await new Promise((done, failed) => engines.#server.once('error', failed).listen(port, '127.0.0.1', done));
    return engines;
  }

  get port() {
    return this.#server.address().port;
  }

  get address() {
    return `http://127.0.0.1:${this.port}`;
  }

  /** New rows in place of the old ones. */
  answers(rows) {
    this.#rows = checkedRows(rows);
  }

  /** Breaks an engine until `mend`, or for the next `times` requests. */
  fail(engine, fault, { ms, times = Infinity } = {}) {
    if (!Object.hasOwn(FAULTS, fault)) throw new Mistake(`there is no fault ${fault}; there are ${Object.keys(FAULTS).join(', ')}`);
    const late = ms ?? FAULTS[fault];
    if (!(Number.isFinite(late) && late >= 0) || !(times > 0)) throw new Mistake('ms is a number from 0, and times a number above 0');
    this.#faults.set(checkedEngine(engine), { fault, ms: late, times });
    return { engine, fault, ms: late };
  }

  /** Makes one engine, or all of them, whole again. */
  mend(engine) {
    if (engine === undefined) this.#faults.clear();
    else this.#faults.delete(checkedEngine(engine));
  }

  /**
   * Every request since the start or the last `clear`, in the order they came: { n, engine, method, path, headers, body,
   * parts, clip, at_ms, status, fault, hung_up }. `status` is null while no answer went out; `hung_up` says that the
   * caller left before it came.
   */
  requests({ engine } = {}) {
    return this.#requests.filter((request) => engine === undefined || request.engine === engine);
  }

  /** The requests that hold this text anywhere: address, headers, body, a file's name, JSON with its escapes undone. */
  holding(text, only) {
    if (!text) throw new Mistake('say which text to look for');
    return this.requests(only).filter((request) => {
      for (const one of textsOf(request)) if (one.includes(text)) return true;
      return false;
    });
  }

  clear() {
    this.#requests = [];
  }

  async close() {
    const closed = new Promise((done) => this.#server.close(done));
    this.#server.closeAllConnections();
    await closed;
  }

  async #take(incoming, response) {
    const [path] = incoming.url.split('?', 1);
    const own = path.startsWith(OWN);
    // A web page in a browser on this computer could reach the port too. No driver and no test sends these.
    const here = [`127.0.0.1:${this.port}`, `localhost:${this.port}`].includes(incoming.headers.host);
    if (!here || incoming.headers.origin !== undefined) return send(response, { status: 403, json: { error: 'only programs on this computer' } });
    const at_ms = Math.round(performance.now() - this.#started);
    const body = await wholeBody(incoming);
    if (body === undefined) return undefined;
    if (body === null) return send(response, { status: 413, json: { error: `a body above ${LARGEST_BODY} bytes` } }, { connection: 'close' });
    return own ? this.#ownAnswer(incoming, path, body, response) : this.#play(incoming, path, body, at_ms, response);
  }

  async #play(incoming, path, body, at_ms, response) {
    const { method, headers, url } = incoming;
    const route = `${method} ${path}`;
    const engine = ENGINES.find((one) => Object.hasOwn(one.routes, route));
    const parts = partsOf(headers['content-type'], body);
    const kept = { n: (this.#requests.at(-1)?.n ?? 0) + 1, engine: engine?.id ?? null, method, path: url, headers, body, parts, clip: null, at_ms, status: null, fault: null, hung_up: false };
    this.#requests.push(kept);
    let gone;
    const left = new Promise((done) => { gone = done; });
    response.once('close', () => {
      kept.hung_up = !response.writableFinished;
      gone();
    });
    if (!engine) return this.#answer(kept, response, { status: 404, json: { error: `no pretend engine has ${route}` } });

    let row = null;
    const pick = (sound, lang) => {
      kept.clip = clipOf(sound);
      row = this.#rowFor(engine.id, kept.clip, lang) ?? null;
      return { row, clip: kept.clip };
    };
    const answer = headers[engine.key] ? engine.routes[route]({ query: new URLSearchParams(url.split('?')[1] ?? ''), headers, body, parts, pick }) : engine.refuse.key;
    const broken = this.#faultFor(engine.id);
    kept.fault = broken?.fault ?? null;
    const late = (row?.after_ms ?? 0) + (broken?.fault === 'slow' ? broken.ms : 0);
    if (late) {
      let timer;
      await Promise.race([left, new Promise((done) => { timer = setTimeout(done, late); })]);
      clearTimeout(timer);
      if (response.destroyed) return undefined;
    }
    // A clip that no row fits is a hole in the test's table, so it must not look like silence.
    return this.#answer(kept, response, answer ?? { status: 500, json: { error: `no row fits this clip for ${engine.id}: ${JSON.stringify(kept.clip)}` } });
  }

  #answer(kept, response, answer) {
    kept.status = answer.status;
    send(response, answer);
  }

  /** The first row that fits. */
  #rowFor(engine, clip, lang) {
    return this.#rows.find((row) => (row.engine ?? engine) === engine
      && (row.clip === undefined || row.clip === clip.loudest || row.clip === clip.sha256)
      && (row.lang === undefined || row.lang === lang)
      && (row.longer_than_ms === undefined || clip.ms > row.longer_than_ms));
  }

  #faultFor(engine) {
    const broken = this.#faults.get(engine);
    if (broken && --broken.times <= 0) this.#faults.delete(engine);
    return broken;
  }

  /** The addresses under /_pretend/, for tests that are not written in JavaScript. */
  #ownAnswer({ method, url }, path, body, response) {
    const query = new URLSearchParams(url.split('?')[1] ?? '');
    const only = { engine: query.get('engine') ?? undefined };
    const wanted = body.length ? jsonOf(body) : {};
    const does = {
      'GET requests': () => this.requests(only).map(shown),
      'DELETE requests': () => this.clear(),
      'POST holding': () => this.holding(wanted?.text, only).map(shown),
      'PUT answers': () => this.answers(wanted),
      'PUT fault': () => this.fail(wanted?.engine, wanted?.fault, { ms: wanted?.ms, times: wanted?.times }),
      'DELETE fault': () => this.mend(only.engine),
    }[`${method} ${path.slice(OWN.length)}`];
    try {
      if (!does) throw new Mistake(`there is no ${method} ${path}`);
      send(response, { status: 200, json: does() ?? { ok: true } });
    } catch (error) {
      if (!(error instanceof Mistake)) throw error;
      send(response, { status: 400, json: { error: error.message } });
    }
  }
}

/** A request as JSON: its texts as texts, its sound and every other byte as base64. */
function shown({ body, parts, ...request }) {
  const inJson = (bytes) => {
    const text = bytes.toString('utf8');
    return Buffer.from(text, 'utf8').equals(bytes) ? { text } : { base64: bytes.toString('base64') };
  };
  return {
    ...request,
    ...(parts ? { parts: parts.map(({ body: bytes, ...part }) => ({ ...part, ...inJson(bytes) })) } : { body: inJson(body) }),
  };
}

/** The body; null when it is too large, undefined when the caller left in the middle. */
async function wholeBody(incoming) {
  const pieces = [];
  let size = 0;
  try {
    for await (const piece of incoming) {
      size += piece.length;
      if (size > LARGEST_BODY) return null;
      pieces.push(piece);
    }
  } catch {
    return undefined;
  }
  return Buffer.concat(pieces);
}

function send(response, { status, json }, headers = {}) {
  const body = Buffer.from(JSON.stringify(json));
  response.writeHead(status, { 'content-type': 'application/json; charset=utf-8', 'content-length': body.length, ...headers }).end(body);
}
