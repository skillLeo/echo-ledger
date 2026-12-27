// The pretend engines: one server on this computer that answers like the vendors' own addresses, breaks on command and
// keeps every request whole. The vendors' paths differ, so one port plays all of them. README.md explains the use.
//
// Nothing is written to a file or printed: the requests live in memory until they are cleared or the program ends.

import { createServer } from 'node:http';
import assemblyaiSync from './engines/assemblyai-sync.mjs';
import azureMai from './engines/azure-mai.mjs';
import claude from './engines/claude-messages.mjs';
import gemini from './engines/gemini-3.8-flash.mjs';
import gptAstra from './engines/gpt-6.3-astra.mjs';
import gptLuna from './engines/gpt-6-luna.mjs';
import gptTranscribe from './engines/gpt-transcribe.mjs';
import groqWhisper from './engines/groq-whisper.mjs';
import munsit from './engines/munsit.mjs';
import sada from './engines/sada.mjs';
import scribe from './engines/scribe-v3.mjs';
import soniox from './engines/soniox-async-v6.mjs';
import sonioxLive from './engines/soniox-live.mjs';
import { notMadeUp, withoutRealKeys, withoutRealKeysIn } from './keys.mjs';
import { Mistake } from './mistake.mjs';
import { clipOf, clipsIn, jsonOf, partsOf, saidIn, textsIn, textsOf } from './read.mjs';
import { wordsOf } from './said.mjs';
import { openSocket } from './socket.mjs';

const ENGINES = [azureMai, assemblyaiSync, scribe, gptTranscribe, sada, munsit, soniox, groqWhisper, gemini, gptLuna, gptAstra, claude, sonioxLive];
/** Every address of every engine. `{name}` stands for one piece of a path. Two may have the same one: then the first that `takes` the request has it. */
const ROUTES = ENGINES.flatMap((engine) => Object.entries({ ...engine.open, ...engine.routes }).map(([route, answer]) => ({
  engine,
  route,
  answer,
  open: !Object.hasOwn(engine.routes, route),
  fits: new RegExp(`^${route.replace(/[.*+?^$()|[\]\\]/g, '\\$&').replace(/\{(\w+)\}/g, '(?<$1>[^/:]+)')}$`),
})));

const NONSENSE = 'zub 88 zub 88 zub 88 zub 88 percent zub';
/**
 * What can be broken. `ms` stands where a number belongs to the fault, with the one it has when none is given; `cut` where
 * the answer stops too early; `row` is said in place of the clip's own row; `refuse` names one of the engine's refusals.
 * An engine without that refusal does not have the fault, and neither does one without `stops`.
 */
const FAULTS = {
  slow: { ms: 5000 },
  never: {},
  gone: { cut: true },
  broken: { cut: true },
  stalls: { cut: true },
  stops: {},
  // `nothing`: not even what an engine writes for a clip in which nobody spoke.
  empty: { row: { text: '', writes: '', nothing: true } },
  nonsense: { row: { text: NONSENSE, hears: NONSENSE } },
  refuses: { refuse: 'model' },
  'no-key': { refuse: 'key' },
  'no-money': { refuse: 'money' },
  busy: { refuse: 'busy', ms: null },
  down: { refuse: 'down' },
  repeats: {},
};
/** Above every clip and every file the drivers send. */
const LARGEST_BODY = 64 * 1024 * 1024;
/** Where a test talks to the program itself. No vendor has such a path. */
const OWN = '/_pretend/';

/** The rows of answers, checked, so a wrong field name does not turn into an answer that is quietly never given. */
function checkedRows(rows) {
  if (!Array.isArray(rows)) throw new Mistake('the answers are a list of rows');
  const known = ['engine', 'clip', 'lang', 'longer_than_ms', 'text', 'draft', 'translated', 'phrases', 'words', 'confidence', 'locale', 'asks', 'hears', 'writes', 'finish', 'job_ms', 'job_ends', 'id', 'ms', 'after_ms'];
  for (const [i, row] of rows.entries()) {
    const wrong = Object.keys(row ?? {}).find((name) => !known.includes(name));
    if (wrong !== undefined) throw new Mistake(`row ${i + 1} has "${wrong}"; a row has ${known.join(', ')}`);
    if (![row?.text, row?.hears, row?.writes].some((said) => typeof said === 'string') && !Array.isArray(row?.phrases)) throw new Mistake(`row ${i + 1} has no text`);
    for (const one of [row, ...(row.phrases ?? [])]) {
      if (one !== row && typeof one?.text !== 'string') throw new Mistake(`row ${i + 1} has a phrase without a text`);
      if (one.words !== undefined && !(Array.isArray(one.words) && one.words.length && one.words.every((word) => typeof word?.text === 'string'))) throw new Mistake(`row ${i + 1} has words that are not a list of { "text" }`);
    }
    if (row.job_ms !== undefined && !(row.job_ms >= 0)) throw new Mistake(`row ${i + 1}: job_ms is a number from 0`);
    if (![undefined, 'completed', 'failed'].includes(row.job_ends)) throw new Mistake(`row ${i + 1}: job_ends is completed or failed`);
    if (row.engine !== undefined) checkedEngine(row.engine);
  }
  return rows;
}

function checkedEngine(id) {
  if (!ENGINES.some((engine) => engine.id === id)) throw new Mistake(`there is no engine ${id}; there are ${ENGINES.map((engine) => engine.id).join(', ')}`);
  return id;
}

/** A judge takes the rows that say what a judge does, a model that only reads those that say what it writes, every other
 * engine the rows with words. */
const saysSomething = (engine, row) => (engine.reads ? row.writes : engine.judge ? row.hears ?? row.writes : row.text ?? row.phrases) !== undefined;

export class PretendEngines {
  #server;
  #started = performance.now();
  #rows = [];
  #faults = new Map();
  #requests = [];
  #copies = [];
  #streams = new Set();
  #idleMs;
  /** The clock of a job that goes on after its answer (`soniox-async-v6`). A test that looks at the job on its way puts its
   * own here: on a busy machine the real one ends the job before anybody has looked. */
  now = () => performance.now();

  /**
   * `port` 0 takes any free one. `answers` are the rows of README.md, "The answers". `idleMs` is how long a stream may
   * send nothing.
   */
  static async start({ port = 0, answers = [], idleMs = 20_000 } = {}) {
    const engines = new PretendEngines();
    engines.#idleMs = idleMs;
    engines.answers(answers);
    engines.#server = createServer((request, response) => engines.#take(request, response).catch((error) => {
      // Whatever a request does to an engine here, the next one still gets its answer.
      if (response.headersSent) response.destroy();
      else send(response, { status: 500, json: { error: `the pretend engine could not read this request: ${error.message}` } });
    }));
    engines.#server.on('upgrade', (request, socket, head) => engines.#listen(request, socket, head));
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
   * ("DELETE") or one address as README.md writes it. Each kind has one fault, and the most exact `on` wins. `missing` is
   * how many characters of a cut answer never come: half of them when it is not said.
   */
  fail(engine, fault, { ms, times = Infinity, on, missing } = {}) {
    if (!Object.hasOwn(FAULTS, fault)) throw new Mistake(`there is no fault ${fault}; there are ${Object.keys(FAULTS).join(', ')}`);
    const { refuse, cut, ms: usual } = FAULTS[fault];
    const { refuse: refusals, stops } = ENGINES.find((one) => one.id === checkedEngine(engine));
    if ((refuse && !refusals[refuse]) || (fault === 'stops' && !stops)) throw new Mistake(`${engine} has no fault ${fault}`);
    if (ms !== undefined && usual === undefined) throw new Mistake(`the fault ${fault} takes no ms`);
    const number = ms ?? usual ?? undefined;
    if ((number !== undefined && !(Number.isFinite(number) && number >= 0)) || !(times > 0)) throw new Mistake('ms is a number from 0, and times a number above 0');
    if (missing !== undefined && !(cut && Number.isInteger(missing) && missing > 0)) throw new Mistake('missing is a whole number above 0, for the faults gone, broken and stalls');
    const routes = ROUTES.filter((one) => one.engine.id === checkedEngine(engine) && !one.open).map((one) => one.route);
    if (on !== undefined && !routes.some((route) => isOn(on, route))) throw new Mistake(`${engine} has no ${on}; it has ${routes.join(', ')}`);
    this.#faults.set(engine, [...(this.#faults.get(engine) ?? []).filter((one) => one.on !== on), { fault, ms: number, times, on, missing }]);
    return { engine, fault, ms: number, ...(on && { on }) };
  }

  /** Makes one engine, or all of them, whole again. */
  mend(engine) {
    if (engine === undefined) this.#faults.clear();
    else this.#faults.delete(checkedEngine(engine));
  }

  /**
   * Every request since the start or the last `clear`, in the order they came: { n, engine, method, path, headers, body,
   * parts, clips, clip, at_ms, ended_ms, status, fault, hung_up }. `clips` are all sounds it holds, whether it was taken or not, and
   * `clip` is the one the engine heard, else the first. `status` is null while no answer went out; `hung_up` says that
   * the caller left before the whole answer was there.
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
    for (const socket of this.#streams) socket.destroy();
    await closed;
  }

  async #take(incoming, response) {
    const [path] = incoming.url.split('?', 1);
    const own = path.startsWith(OWN);
    if (!this.#isFromHere(incoming)) return send(response, { status: 403, json: { error: 'only programs on this computer' } });
    const at_ms = Math.round(performance.now() - this.#started);
    const body = await wholeBody(incoming);
    if (body === undefined) return undefined;
    if (body === null) return send(response, { status: 413, json: { error: `a body above ${LARGEST_BODY} bytes` }, headers: { connection: 'close' } });
    return own ? this.#ownAnswer(incoming, path, body, response) : this.#play(incoming, path, body, at_ms, response);
  }

  /** A web page in a browser on this computer could reach the port too. No driver and no test sends these. */
  #isFromHere({ headers }) {
    return [`127.0.0.1:${this.port}`, `localhost:${this.port}`].includes(headers.host) && headers.origin === undefined;
  }

  /**
   * A WebSocket. It is kept as one request: `body` is every text it sent, one in a line, the part `audio` its whole sound,
   * and `clips` each run of sound between two silences. `status` is 101, or the error_code of its last message.
   */
  #listen(incoming, socket, head) {
    socket.on('error', () => {});
    const [path] = incoming.url.split('?', 1);
    const no = (status) => socket.end(`HTTP/1.1 ${status}\r\nConnection: close\r\nContent-Length: 0\r\n\r\n`);
    if (!this.#isFromHere(incoming)) return no('403 Forbidden');
    const found = ROUTES.find((one) => one.fits.test(`WS ${path}`));
    const engine = found?.engine;
    const [texts, sound] = [[], []];
    const { headers, url, real: realKeys } = withoutRealKeys(incoming);
    const kept = {
      n: (this.#requests.at(-1)?.n ?? 0) + 1,
      engine: engine?.id ?? null,
      method: 'WS',
      path: url,
      headers,
      get body() { return Buffer.from(texts.join('\n')); },
      parts: [{ name: 'audio', filename: null, mime: 'audio/pcm', get body() { return Buffer.concat(sound); } }],
      clips: [],
      clip: null,
      at_ms: Math.round(performance.now() - this.#started),
      status: null,
      fault: null,
      hung_up: false,
    };
    this.#requests.push(kept);
    if (!found) return no('404 Not Found');

    let stream;
    let idle;
    const later = new Set();
    const line = openSocket(incoming, socket, head, {
      message: (bytes, isText) => {
        idle.refresh();
        try {
          if (!stream) open(isText ? bytes.toString('utf8') : null);
          else if (isText) {
            const text = bytes.toString('utf8');
            texts.push(withoutRealKeysIn(text).text);
            stream.text(text);
          } else {
            sound.push(bytes);
            stream.sound(bytes);
          }
        } catch (error) {
          end({ error_code: 500, error_type: 'pretend', error_message: error.message, tokens: [] });
        }
      },
      closed: (byCaller) => {
        kept.hung_up = byCaller;
        clearTimeout(idle);
        for (const timer of later) clearTimeout(timer);
        this.#streams.delete(socket);
      },
    }, engine.protocolOf(incoming));
    if (!line) return no('400 Bad Request');
    this.#streams.add(socket);
    kept.status = 101;

    const broken = this.#faultFor(engine.id, found.route, (fault) => !fault.row);
    const said = this.#faultFor(engine.id, found.route, (fault) => fault.row);
    kept.fault = [broken, said].filter(Boolean).map((one) => one.fault).join(' and ') || null;
    const refused = engine.refuse[FAULTS[broken?.fault]?.refuse];
    let quiet = broken?.fault === 'never';
    let spoilt = false;
    idle = setTimeout(() => end({ tokens: [], error_code: 408, error_type: 'request_timeout', error_message: 'No sound and no keepalive came.' }), this.#idleMs);
    idle.unref();

    /** The rows that were heard so far. */
    const rows = new Set();
    /** One message goes out, or what the fault makes of it. The first one with words is where a stream breaks. */
    const out = (message, isLast) => {
      if (quiet || !line.open) return;
      if (broken?.fault === 'repeats' && !spoilt && message.error_type !== 'pretend') {
        const words = [...rows].flatMap(wordsOf);
        if (words.length && message.tokens?.length) {
          spoilt = true;
          return out(engine.asMessage(engine.wrong(sayAgain(saidIn({ ...kept, parts: texts.map((text) => ({ body: Buffer.from(text) })) }), words))), true);
        }
        if (isLast) message = { tokens: [], error_code: 500, error_type: 'pretend', error_message: `repeats had no words to say again: ${message.error_message ?? 'no row with words fits what was heard'}` };
      }
      const text = JSON.stringify(message);
      const breaks = message.tokens?.length && !spoilt && ['gone', 'broken', 'stalls', 'stops'].includes(broken?.fault);
      spoilt ||= Boolean(breaks);
      if (breaks && broken.fault === 'gone') return line.cut(text, broken.missing ?? Math.floor(text.length / 2));
      line.send(breaks && broken.fault === 'broken' ? cutShort(text, broken.missing) : text);
      if (breaks && broken.fault === 'stalls') quiet = true;
      if (breaks && broken.fault === 'stops') return out(engine.asMessage(engine.refuse.down), true);
      if (message.error_code) kept.status = message.error_code;
      if (isLast) line.close();
    };
    /** Messages keep their order, also when one takes longer. */
    let free = 0;
    const say = (message, after_ms = 0, isLast = false) => {
      const wait = after_ms + (broken?.fault === 'slow' ? broken.ms : 0);
      const at = Math.max(free, performance.now() + wait);
      free = at;
      if (at <= performance.now()) return out(message, isLast);
      const timer = setTimeout(() => { later.delete(timer); out(message, isLast); }, at - performance.now());
      later.add(timer);
    };
    const end = (message) => say(message, 0, true);
    const pick = (clip, { languages = [], raw } = {}) => {
      if (Buffer.isBuffer(clip)) {
        clip = clipOf(clip, raw);
        kept.clips.push(clip);
        kept.clip ??= clip;
      }
      const row = FAULTS[said?.fault]?.row ?? this.#rowFor(engine, clip, languages, '') ?? null;
      if (row) rows.add(row);
      return { row, ms: clip.ms };
    };

    /** The first message says how the sound is written. The key came with the connection. */
    const open = (text) => {
      stream = { sound() {}, text() {} };
      const asked = text === null ? undefined : jsonOf(Buffer.from(text));
      const { text: clean, real } = withoutRealKeysIn(text ?? '');
      texts.push(clean);
      if (real.size || realKeys.size) return end({ tokens: [], error_code: 500, error_type: 'pretend', error_message: notMadeUp([...realKeys, ...real]) });
      if (refused) return end(engine.asMessage(refused));
      const unsigned = engine.unsigned(incoming, asked);
      if (unsigned) return end(unsigned);
      if (asked === null || typeof asked !== 'object') return end(engine.asMessage(engine.wrong('the first message is not a JSON object')));
      if (asked.type === 'keepalive') {
        // The connection was opened early: it waits for its first message.
        stream = undefined;
        return undefined;
      }
      const wanted = found.answer({ asked, say, end, pick });
      if (wanted.refusal) return end(wanted.refusal);
      stream = wanted;
      return undefined;
    };
    return undefined;
  }

  async #play(incoming, path, body, at_ms, response) {
    const { method } = incoming;
    const found = ROUTES.find((one) => one.fits.test(`${method} ${path}`) && (one.engine.takes?.(body) ?? true));
    const kept = { n: (this.#requests.at(-1)?.n ?? 0) + 1, engine: found?.engine.id ?? null, method, path, headers: {}, body: Buffer.from(UNREADABLE), parts: null, clips: [], clip: null, at_ms, ended_ms: null, status: null, fault: null, hung_up: false };
    this.#requests.push(kept);
    response.once('close', () => { kept.ended_ms = Math.round(performance.now() - this.#started); });
    try {
      return await this.#answer(incoming, path, body, found, kept, response);
    } catch (error) {
      if (!response.headersSent) kept.status = 500;
      throw error;
    }
  }

  async #answer(incoming, path, body, found, kept, response) {
    const { method, headers } = incoming;
    const engine = found?.engine;
    const { url, real, ...clean } = withoutRealKeys(incoming, body);
    Object.assign(kept, clean, { path: url });
    const parts = partsOf(headers['content-type'], body);
    kept.clips = clipsIn({ headers, body, parts });
    kept.clip = kept.clips[0] ?? null;
    const answers = (answer) => {
      kept.status = answer.status;
      return send(response, answer);
    };
    if (real.size) return answers({ status: 500, json: { error: notMadeUp(real) } });
    if (!found) return answers({ status: 404, json: { error: `no pretend engine has ${method} ${path}` } });
    if (found.open) return answers(found.answer());

    const broken = this.#faultFor(engine.id, found.route, (fault) => !fault.row);
    let cut = false;
    let gone;
    const left = new Promise((done) => { gone = done; });
    response.once('close', () => {
      kept.hung_up = !cut && !response.writableFinished;
      gone();
    });

    let late = 0;
    let said;
    let heard = false;
    let picked;
    const hear = (sound, raw) => {
      heard = true;
      kept.clip = clipOf(sound, raw);
      kept.clips = [kept.clip, ...kept.clips.filter((clip) => clip.sha256 !== kept.clip.sha256)];
      return kept.clip;
    };
    /**
     * The row for a sound, for a clip heard before, or for no sound at all (null). `question` is what the request says in
     * words. `later`: the engine itself sees to the time the row takes.
     */
    const pick = (sound, { languages = [], raw, question = '', later = false } = {}) => {
      const clip = Buffer.isBuffer(sound) ? hear(sound, raw) : sound ?? {};
      said = this.#faultFor(engine.id, found.route, (fault) => fault.row);
      picked = FAULTS[said?.fault]?.row ?? this.#rowFor(engine, clip, languages, question) ?? null;
      if (!later) late = picked?.after_ms ?? 0;
      return { row: picked, clip, ms: clip.ms ?? picked?.ms ?? 1000 };
    };
    const refusal = engine.refuse[FAULTS[broken?.fault]?.refuse];
    const repeats = broken?.fault === 'repeats';
    let answer;
    if (refusal) answer = typeof refusal === 'function' ? refusal({ body }) : refusal;
    else if (!hasKey(engine.key, headers)) answer = engine.refuse.key;
    else {
      try {
        answer = found.answer({ params: found.fits.exec(`${method} ${path}`).groups ?? {}, query: new URLSearchParams(url.split('?')[1] ?? ''), headers, body, parts, hear, pick, now: this.now(), store: this.#storeOf(engine.id, kept.n, repeats) });
      } catch (error) {
        if (!(error instanceof Mistake)) throw error;
        answer = { status: 500, json: { error: error.message } };
      }
    }
    if (repeats) answer = this.#repeated(engine, kept, answer, picked === undefined && heard ? this.#rows.filter((row) => this.#fits(row, engine, kept.clip)) : [picked].filter(Boolean));
    // A clip that no row fits is a hole in the test's table, so it must not look like silence.
    answer ??= { status: 500, json: { error: engine.reads ? `no row fits this request for ${engine.id}` : `no row fits this clip for ${engine.id}: ${JSON.stringify(kept.clip)}` } };
    kept.fault = [broken, said].filter(Boolean).map((one) => one.fault).join(' and ') || null;

    if (broken?.fault === 'never') return left;
    if (broken?.fault === 'slow') late += broken.ms;
    if (late) {
      let timer;
      await Promise.race([left, new Promise((done) => { timer = setTimeout(done, late); })]);
      clearTimeout(timer);
      if (response.destroyed) return undefined;
    }
    if (broken?.fault === 'busy' && broken.ms !== undefined) answer = { ...answer, headers: { ...answer.headers, 'retry-after': String(Math.ceil(broken.ms / 1000)) } };
    if (broken?.fault === 'broken') answer = { ...answer, text: cutShort(textOf(answer), broken.missing) };
    if (broken?.fault === 'stops') answer = answer.events ? { ...answer, text: answer.events.slice(0, Math.ceil(answer.events.length / 2)).join('') + engine.stops } : engine.refuse.down;
    if (broken?.fault === 'gone' || broken?.fault === 'stalls') {
      cut = broken.fault === 'gone';
      const text = textOf(answer);
      if (!text) return cut ? response.destroy() : left;
      kept.status = answer.status;
      response.writeHead(answer.status, { 'content-type': 'application/json', ...answer.headers, ...(!answer.events && { 'content-length': Buffer.byteLength(text) }) });
      await new Promise((done) => { response.write(cutShort(text, broken.missing), done); });
      return cut ? response.destroy() : left;
    }
    return answers(answer);
  }

  /** Whether a row is one of this engine's and fits this clip. */
  #fits(row, engine, clip) {
    return (row.engine ?? engine.id) === engine.id
      && saysSomething(engine, row)
      && (row.clip === undefined || row.clip === clip.loudest || row.clip === clip.sha256)
      && (row.longer_than_ms === undefined || clip.ms > row.longer_than_ms);
  }

  /** The first row that fits. */
  #rowFor(engine, clip, languages, question) {
    return this.#rows.find((row) => this.#fits(row, engine, clip)
      && (row.asks === undefined || question.includes(row.asks))
      && (row.lang === undefined || languages.includes(row.lang)));
  }

  /** The fault this request runs into, and one time less of it. */
  #faultFor(engine, route, ofKind) {
    const all = this.#faults.get(engine) ?? [];
    const exact = ({ on }) => (on === undefined ? 0 : on === route ? 2 : 1);
    const [broken] = all.filter((one) => ofKind(FAULTS[one.fault]) && isOn(one.on ?? route, route)).sort((a, b) => exact(b) - exact(a));
    if (broken && --broken.times <= 0) this.#faults.set(engine, all.filter((one) => one !== broken));
    return broken;
  }

  /**
   * The error that says too much, in place of `answer`, the one this request would have had: its words come from the same
   * row. A test of a log passes by mistake when there is nothing to say again, so that is a mistake of the test.
   */
  #repeated(engine, kept, answer, rows) {
    if (!answer || (kept.clip && !rows.length && answer.status < 400)) return undefined;
    const why = (reason) => ({ status: 500, json: { error: `repeats has nothing to say again: ${reason}` } });
    if (answer.status >= 400) return answer.status === 500 && answer.json.error ? answer : why(`${engine.id} refuses this request itself, with a ${answer.status}`);
    const words = rows.length ? rows.flatMap(wordsOf) : [...textsIn(answer.json)];
    if (rows.length && !words.length) return why('the row of this clip has no words');
    return engine.wrong(sayAgain(saidIn(kept), words));
  }

  /** What one engine keeps: a file, a transcript, with the data its later answers need. `onlyLook` changes none of it. */
  #storeOf(engine, request, onlyLook) {
    const given = (data) => (onlyLook ? structuredClone(data) : data);
    const all = (kind) => this.#copies.filter((copy) => copy.engine === engine && copy.kind === kind && !copy.deleted);
    const copyOf = (kind, id) => all(kind).find((copy) => copy.id === id);
    return {
      all: (kind) => all(kind).map((copy) => given(copy.data)),
      /** Also what was deleted. */
      ever: (kind) => this.#copies.filter((copy) => copy.engine === engine && copy.kind === kind).map((copy) => given(copy.data)),
      find: (kind, id) => given(copyOf(kind, id)?.data),
      keep: (kind, id, data = {}) => {
        if (!onlyLook) this.#copies.push({ engine, kind, id, request, deleted: false, data });
        return data;
      },
      drop: (kind, id) => {
        const copy = copyOf(kind, id);
        if (copy && !onlyLook) copy.deleted = true;
        return copy !== undefined;
      },
    };
  }

  /** The addresses under /_pretend/, for tests that are not written in JavaScript. */
  #ownAnswer({ method, url }, path, body, response) {
    const query = new URLSearchParams(url.split('?')[1] ?? '');
    const only = { engine: query.get('engine') ?? undefined };
    const show = (request) => shown(request, query.get('sound') !== 'no');
    const wanted = body.length ? jsonOf(body) : {};
    const does = {
      'GET requests': () => this.requests(only).map(show),
      'DELETE requests': () => this.clear(),
      'GET copies': () => this.copies(only),
      'POST holding': () => this.holding(wanted?.text, only).map(show),
      'PUT answers': () => this.answers(wanted),
      'PUT fault': () => this.fail(wanted?.engine, wanted?.fault, { ms: wanted?.ms, times: wanted?.times, on: wanted?.on, missing: wanted?.missing }),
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

const UNREADABLE = '(left out: this request could not be read, so it may hold a real key)';
const sayAgain = (...texts) => ['The request could not be used.', ...new Set(texts.flat())].join(' ');

/** A request as JSON: its texts as texts, its sound and every other byte as base64, or only as their number. */
function shown({ body, parts, ...request }, withSound) {
  const inJson = (bytes) => {
    const text = bytes.toString('utf8');
    if (Buffer.from(text, 'utf8').equals(bytes)) return { text: withSound ? text : text.replace(/[A-Za-z0-9+/]{400,}=*/g, (sound) => `(${sound.length} characters of base64)`) };
    return withSound ? { base64: bytes.toString('base64') } : { bytes: bytes.length };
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

const cutShort = (text, missing = Math.floor(text.length / 2)) => text.slice(0, Math.max(1, text.length - missing));
const isOn = (on, route) => route === on || route.startsWith(`${on} `);
const hasKey = ({ header, prefix = '' }, headers) => headers[header]?.startsWith(prefix) && headers[header].length > prefix.length;
/** The body of an answer; empty for one that has none, as a 204. */
const textOf = ({ json, text, events }) => text ?? events?.join('') ?? (json === undefined ? '' : JSON.stringify(json));
/** So short that a line, and a letter of several bytes, often ends in the next piece. */
const PIECE = 37;

async function send(response, answer) {
  const text = textOf(answer);
  if (answer.events) {
    const bytes = Buffer.from(text);
    response.writeHead(answer.status, answer.headers);
    for (let at = 0; at < bytes.length && !response.destroyed; at += PIECE) {
      response.write(bytes.subarray(at, at + PIECE));
      await new Promise((next) => { setImmediate(next); });
    }
    return response.end();
  }
  const about = text && { 'content-type': 'application/json; charset=utf-8', ...answer.headers, 'content-length': Buffer.byteLength(text) };
  return response.writeHead(answer.status, about || answer.headers).end(text);
}
