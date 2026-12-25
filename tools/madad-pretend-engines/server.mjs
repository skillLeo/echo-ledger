// The pretend engines: one server on this computer that answers like the vendors' own addresses, breaks on command and
// keeps every request whole. The vendors' paths differ, so one port plays all of them. README.md explains the use.
//
// Nothing is written to a file or printed: the requests live in memory until they are cleared or the program ends.

import { createServer } from 'node:http';
import assemblyaiSync from './engines/assemblyai-sync.mjs';
import azureMai from './engines/azure-mai.mjs';
import gemini from './engines/gemini-3.8-flash.mjs';
import gptTranscribe from './engines/gpt-transcribe.mjs';
import scribe from './engines/scribe-v3.mjs';
import { Mistake } from './mistake.mjs';
import { clipOf, jsonOf, partsOf, textsOf } from './read.mjs';

const ENGINES = [azureMai, assemblyaiSync, scribe, gptTranscribe, gemini];
/** Every address of every engine. `{name}` stands for one piece of a path. */
const ROUTES = ENGINES.flatMap((engine) => Object.entries({ ...engine.open, ...engine.routes }).map(([route, answer]) => ({
  engine,
  route,
  answer,
  open: !Object.hasOwn(engine.routes, route),
  fits: new RegExp(`^${route.replace(/[.*+?^$()|[\]\\]/g, '\\$&').replace(/\{(\w+)\}/g, '(?<$1>[^/:]+)')}$`),
})));

const NONSENSE = 'zub 88 zub 88 zub 88 zub 88 percent zub';
/**
 * What can be broken. `ms` stands where a number belongs to the fault, with the one it has when none is given; `row` is
 * said in place of the clip's own row; `refuse` names one of the engine's refusals.
 */
const FAULTS = {
  slow: { ms: 5000 },
  never: {},
  gone: {},
  broken: {},
  empty: { row: { text: '', writes: '' } },
  nonsense: { row: { text: NONSENSE, hears: NONSENSE } },
  refuses: { refuse: 'model' },
  'no-key': { refuse: 'key' },
  'no-money': { refuse: 'money' },
  busy: { refuse: 'busy', ms: null },
  down: { refuse: 'down' },
};
/** Above every clip and every file the drivers send. */
const LARGEST_BODY = 64 * 1024 * 1024;
/** Where a test talks to the program itself. No vendor has such a path. */
const OWN = '/_pretend/';

/** The rows of answers, checked, so a wrong field name does not turn into an answer that is quietly never given. */
function checkedRows(rows) {
  if (!Array.isArray(rows)) throw new Mistake('the answers are a list of rows');
  const known = ['engine', 'clip', 'lang', 'longer_than_ms', 'text', 'phrases', 'words', 'confidence', 'locale', 'hears', 'writes', 'ms', 'after_ms'];
  for (const [i, row] of rows.entries()) {
    const wrong = Object.keys(row ?? {}).find((name) => !known.includes(name));
    if (wrong !== undefined) throw new Mistake(`row ${i + 1} has "${wrong}"; a row has ${known.join(', ')}`);
    if (![row?.text, row?.hears, row?.writes].some((said) => typeof said === 'string') && !Array.isArray(row?.phrases)) throw new Mistake(`row ${i + 1} has no text`);
    if (row.engine !== undefined) checkedEngine(row.engine);
  }
  return rows;
}

function checkedEngine(id) {
  if (!ENGINES.some((engine) => engine.id === id)) throw new Mistake(`there is no engine ${id}; there are ${ENGINES.map((engine) => engine.id).join(', ')}`);
  return id;
}

/** A judge takes the rows that say what a judge does, every other engine the rows with words. */
const saysSomething = (engine, row) => (engine.judge ? row.hears ?? row.writes : row.text ?? row.phrases) !== undefined;

export class PretendEngines {
  #server;
  #started = performance.now();
  #rows = [];
  #faults = new Map();
  #requests = [];
  #copies = [];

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

  /**
   * Breaks an engine until `mend`, or for the next `times` requests. `on` breaks only one kind of its requests: a method
   * ("DELETE") or one address as README.md writes it.
   */
  fail(engine, fault, { ms, times = Infinity, on } = {}) {
    if (!Object.hasOwn(FAULTS, fault)) throw new Mistake(`there is no fault ${fault}; there are ${Object.keys(FAULTS).join(', ')}`);
    const { refuse, ms: usual } = FAULTS[fault];
    if (refuse && !ENGINES.find((one) => one.id === checkedEngine(engine)).refuse[refuse]) throw new Mistake(`${engine} has no fault ${fault}`);
    if (ms !== undefined && usual === undefined) throw new Mistake(`the fault ${fault} takes no ms`);
    const number = ms ?? usual ?? undefined;
    if ((number !== undefined && !(Number.isFinite(number) && number >= 0)) || !(times > 0)) throw new Mistake('ms is a number from 0, and times a number above 0');
    const routes = ROUTES.filter((one) => one.engine.id === checkedEngine(engine) && !one.open).map((one) => one.route);
    if (on !== undefined && !routes.some((route) => isOn(on, route))) throw new Mistake(`${engine} has no ${on}; it has ${routes.join(', ')}`);
    this.#faults.set(engine, { fault, ms: number, times, on });
    return { engine, fault, ms: number, ...(on && { on }) };
  }

  /** Makes one engine, or all of them, whole again. */
  mend(engine) {
    if (engine === undefined) this.#faults.clear();
    else this.#faults.delete(checkedEngine(engine));
  }

  /**
   * Every request since the start or the last `clear`, in the order they came: { n, engine, method, path, headers, body,
   * parts, clip, at_ms, status, fault, hung_up }. `status` is null while no answer went out; `hung_up` says that the
   * caller left before the whole answer was there.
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

  /**
   * What the engines keep of us until it is deleted: { engine, kind, id, request, deleted }. `request` is the number of
   * the request that made it.
   */
  copies({ engine } = {}) {
    return this.#copies.filter((copy) => engine === undefined || copy.engine === engine).map(({ data, ...copy }) => copy);
  }

  /** Forgets the requests and the copies. */
  clear() {
    this.#requests = [];
    this.#copies = [];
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
    if (body === null) return send(response, { status: 413, json: { error: `a body above ${LARGEST_BODY} bytes` }, headers: { connection: 'close' } });
    return own ? this.#ownAnswer(incoming, path, body, response) : this.#play(incoming, path, body, at_ms, response);
  }

  async #play(incoming, path, body, at_ms, response) {
    const { method, headers, url } = incoming;
    const found = ROUTES.find((one) => one.fits.test(`${method} ${path}`));
    const engine = found?.engine;
    const parts = partsOf(headers['content-type'], body);
    const kept = { n: (this.#requests.at(-1)?.n ?? 0) + 1, engine: engine?.id ?? null, method, path: url, headers, body, parts, clip: null, at_ms, status: null, fault: null, hung_up: false };
    this.#requests.push(kept);
    const answers = (answer) => {
      kept.status = answer.status;
      send(response, answer);
    };
    if (!found) return answers({ status: 404, json: { error: `no pretend engine has ${method} ${path}` } });
    if (found.open) return answers(found.answer());

    let broken = this.#faultFor(engine.id, found.route, (fault) => !fault.row);
    let cut = false;
    let gone;
    const left = new Promise((done) => { gone = done; });
    response.once('close', () => {
      kept.hung_up = !cut && !response.writableFinished;
      gone();
    });

    let late = 0;
    const hear = (sound, raw) => { kept.clip = clipOf(sound, raw); return kept.clip; };
    /** The row for a sound, or for a clip heard before. `later`: the engine itself sees to the time the row takes. */
    const pick = (sound, { languages = [], raw, later = false } = {}) => {
      const clip = Buffer.isBuffer(sound) ? hear(sound, raw) : sound;
      const said = this.#faultFor(engine.id, found.route, (fault) => fault.row);
      broken ??= said;
      const row = FAULTS[said?.fault]?.row ?? this.#rowFor(engine, clip, languages) ?? null;
      if (!later) late = row?.after_ms ?? 0;
      return { row, clip, ms: clip.ms ?? row?.ms ?? 1000 };
    };
    const refusal = engine.refuse[FAULTS[broken?.fault]?.refuse];
    let answer;
    if (refusal) answer = refusal;
    else if (!hasKey(engine.key, headers)) answer = engine.refuse.key;
    else {
      try {
        answer = found.answer({ params: found.fits.exec(`${method} ${path}`).groups ?? {}, query: new URLSearchParams(url.split('?')[1] ?? ''), headers, body, parts, hear, pick, store: this.#storeOf(engine.id, kept.n) });
      } catch (error) {
        if (!(error instanceof Mistake)) throw error;
        answer = { status: 500, json: { error: error.message } };
      }
    }
    // A clip that no row fits is a hole in the test's table, so it must not look like silence.
    answer ??= { status: 500, json: { error: `no row fits this clip for ${engine.id}: ${JSON.stringify(kept.clip)}` } };
    kept.fault = broken?.fault ?? null;

    if (broken?.fault === 'never') return left;
    if (broken?.fault === 'slow') late += broken.ms;
    if (late) {
      let timer;
      await Promise.race([left, new Promise((done) => { timer = setTimeout(done, late); })]);
      clearTimeout(timer);
      if (response.destroyed) return undefined;
    }
    if (broken?.fault === 'busy' && broken.ms !== undefined) answer = { ...answer, headers: { ...answer.headers, 'retry-after': String(Math.ceil(broken.ms / 1000)) } };
    if (broken?.fault === 'broken') answer = { ...answer, text: half(textOf(answer)) };
    if (broken?.fault === 'gone') {
      cut = true;
      const text = textOf(answer);
      if (!text) return response.destroy();
      kept.status = answer.status;
      response.writeHead(answer.status, { 'content-type': 'application/json', ...answer.headers, 'content-length': Buffer.byteLength(text) });
      return response.write(half(text), () => response.destroy());
    }
    return answers(answer);
  }

  /** The first row that fits. */
  #rowFor(engine, clip, languages) {
    return this.#rows.find((row) => (row.engine ?? engine.id) === engine.id
      && saysSomething(engine, row)
      && (row.clip === undefined || row.clip === clip.loudest || row.clip === clip.sha256)
      && (row.lang === undefined || languages.includes(row.lang))
      && (row.longer_than_ms === undefined || clip.ms > row.longer_than_ms));
  }

  /** The fault this request runs into, and one time less of it. */
  #faultFor(engine, route, ofKind) {
    const broken = this.#faults.get(engine);
    if (!broken || !ofKind(FAULTS[broken.fault]) || !isOn(broken.on ?? route, route)) return undefined;
    if (--broken.times <= 0) this.#faults.delete(engine);
    return broken;
  }

  /** What one engine keeps: a file, a transcript, with the data its later answers need. */
  #storeOf(engine, request) {
    const all = (kind) => this.#copies.filter((copy) => copy.engine === engine && copy.kind === kind && !copy.deleted);
    const copyOf = (kind, id) => all(kind).find((copy) => copy.id === id);
    return {
      all: (kind) => all(kind).map((copy) => copy.data),
      find: (kind, id) => copyOf(kind, id)?.data,
      keep: (kind, id, data = {}) => {
        this.#copies.push({ engine, kind, id, request, deleted: false, data });
        return data;
      },
      drop: (kind, id) => {
        const copy = copyOf(kind, id);
        if (copy) copy.deleted = true;
        return copy !== undefined;
      },
    };
  }

  /** The addresses under /_pretend/, for tests that are not written in JavaScript. */
  #ownAnswer({ method, url }, path, body, response) {
    const query = new URLSearchParams(url.split('?')[1] ?? '');
    const only = { engine: query.get('engine') ?? undefined };
    const wanted = body.length ? jsonOf(body) : {};
    const does = {
      'GET requests': () => this.requests(only).map(shown),
      'DELETE requests': () => this.clear(),
      'GET copies': () => this.copies(only),
      'POST holding': () => this.holding(wanted?.text, only).map(shown),
      'PUT answers': () => this.answers(wanted),
      'PUT fault': () => this.fail(wanted?.engine, wanted?.fault, { ms: wanted?.ms, times: wanted?.times, on: wanted?.on }),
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

const half = (text) => text.slice(0, Math.ceil(text.length / 2));
const isOn = (on, route) => route === on || route.startsWith(`${on} `);
const hasKey = ({ header, prefix = '' }, headers) => headers[header]?.startsWith(prefix) && headers[header].length > prefix.length;
/** The body of an answer; empty for one that has none, as a 204. */
const textOf = ({ json, text }) => text ?? (json === undefined ? '' : JSON.stringify(json));

function send(response, answer) {
  const text = textOf(answer);
  const about = text && { 'content-type': 'application/json; charset=utf-8', ...answer.headers, 'content-length': Buffer.byteLength(text) };
  response.writeHead(answer.status, about || answer.headers).end(text);
}
