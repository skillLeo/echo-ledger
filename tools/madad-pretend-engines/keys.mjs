// Which values of a request may be a real key, and the request without them. A key can stand in a header, the address, a
// field of a form or of JSON, or a cookie. The name says so; a value that does not say "test" or "pretend" may be real.

import { jsonOf, partsOf, soundKind, unescaped } from './read.mjs';

const LEFT_OUT = '(left out: it may be a real key)';
const NOT_READ = Buffer.from('(left out: it cannot be read, and it may hold a real key)');
const IN_ITS_PARTS = Buffer.from('(left out: one of its parts may hold a real key; see parts)');

/** Names that hold one of the words and are no secret. */
const HARMLESS = /^(?:idempotency|sec websocket|prompt cache) key$|\bkey (?:terms?|words?|phrases?|points?)\b/;
/** Nothing, a short number, a yes or no, or the name that stands before Soniox's key in a list of protocols is no key. */
const NO_KEY = /^\s*(?:\d{1,9}|true|false|null|soniox-api-key)?\s*$/i;
/** A browser can send a key only in this header, so everything in it counts, however the list is written. */
const PROTOCOLS = 'sec websocket protocol';
/** { "type": "string" } is how the form of an answer says what will stand there, so it holds no key. */
const KINDS = ['string', 'number', 'integer', 'boolean', 'null', 'array', 'object'];
const isForm = (value) => value !== null && typeof value === 'object' && Object.keys(value).length === 1 && KINDS.includes(value.type);

/** Whether a name says that its value is a secret. "tokens" is how many, and "keywords" or an "author" are neither. */
export function isSecret(name) {
  const words = name.replace(/([a-z\d])([A-Z])/g, '$1 $2').toLowerCase().split(/[^a-z]+/).filter(Boolean);
  return words.join(' ') === PROTOCOLS || !HARMLESS.test(words.join(' ')) && words.some((word) => /(?:key|cookie|secret|password)s?$|token$/.test(word) || (/auth/.test(word) && !/^(?:co)?author(?:s|ed|ship)?$/.test(word)));
}

/** Several values can stand in one: a header that was sent twice, and cookies. Each must be made up. */
const isReal = (name, value) => String(value).split(/cookie/i.test(name) ? ';' : ',').some((one) => !NO_KEY.test(one) && !/test|pretend/i.test(one));

/** What was looked through: `real`, the names of the values that were left out, and whether a secret was named at all. */
class Look {
  real = new Set();
  named = false;

  value(name, value) {
    this.named = true;
    if (!isReal(name, value)) return value;
    this.real.add(name);
    return LEFT_OUT;
  }

  /** `name=value&name=value`, as in an address and in a simple form. */
  pairs(text) {
    return text.split('&').map((pair) => {
      const at = pair.indexOf('=');
      const name = unescaped(pair.slice(0, at));
      if (at < 0 || !isSecret(name)) return pair;
      const value = unescaped(pair.slice(at + 1));
      return this.value(name, value) === value ? pair : `${pair.slice(0, at + 1)}${LEFT_OUT}`;
    }).join('&');
  }

  /** `secret` is the name around the value that says so: everything in it counts. */
  json(value, secret) {
    if (Array.isArray(value)) return value.map((one) => this.json(one, secret));
    if (value !== null && typeof value === 'object') {
      return Object.fromEntries(Object.entries(value).map(([name, one]) => {
        // { "key": "domain", "value": "Health" } is how a list of pairs is written, as in the context of Soniox.
        const isPair = name === 'key' && Object.hasOwn(value, 'value');
        return [name, this.json(one, secret ?? (isSecret(name) && !isPair && !isForm(one) ? name : undefined))];
      }));
    }
    if (secret !== undefined) return this.value(secret, value);
    const inside = typeof value === 'string' && /^\s*[[{]/.test(value) ? jsonOf(Buffer.from(value)) : undefined;
    if (inside === undefined) return value;
    const look = new Look();
    const clean = look.json(inside);
    for (const name of look.real) this.real.add(name);
    this.named ||= look.named;
    return look.named ? JSON.stringify(clean) : value;
  }

  /** A body, or a part of one, that is no form. JSON with a secret in it is written again, so that no spelling gets past. */
  bytes(bytes, mime) {
    if (!bytes.length || soundKind(bytes) !== null || /^(?:audio|video)\//i.test(mime ?? '')) return bytes;
    const json = jsonOf(bytes);
    if (json === undefined) return namesSecret(bytes) ? NOT_READ : bytes;
    const look = new Look();
    const clean = look.json(json);
    for (const name of look.real) this.real.add(name);
    return look.named ? Buffer.from(JSON.stringify(clean)) : bytes;
  }
}

/** Whether broken JSON or a broken form names a secret somewhere. */
function namesSecret(bytes) {
  const text = bytes.toString('latin1').replace(/\\u00([0-9a-f]{2})/gi, (_, code) => String.fromCharCode(parseInt(code, 16)));
  return Array.from(text.matchAll(/"([^"\\]{1,80})"\s*:|\bname="([^"]{1,80})"/g), ([, inJson, inForm]) => inJson ?? inForm).some(isSecret);
}

/**
 * A request as it may be kept: { headers, url, body, parts, real }. `real` are the names of all values that may be real
 * keys. A body without a secret stays as it came, to the last byte.
 */
export function withoutRealKeys({ headers: came, headersDistinct, url }, body = Buffer.alloc(0)) {
  const look = new Look();
  const headers = { ...came };
  // Node drops a second "authorization" and joins other headers that were sent twice; this has every one.
  for (const [name, values] of Object.entries(headersDistinct)) if (isSecret(name) && values.some((value) => look.value(name, value) !== value)) headers[name] = LEFT_OUT;
  const [path, ...query] = url.split('?');
  const kept = { headers, url: query.length ? `${path}?${look.pairs(query.join('?'))}` : path, body, parts: partsOf(came['content-type'], body), real: look.real };
  if (kept.parts) {
    const parts = kept.parts.map((part) => {
      if (part.name === null || !isSecret(part.name)) return { ...part, body: look.bytes(part.body, part.mime) };
      const value = part.body.toString('utf8');
      return look.value(part.name, value) === value ? part : { ...part, body: Buffer.from(LEFT_OUT) };
    });
    if (parts.some((part, i) => part.body !== kept.parts[i].body)) [kept.parts, kept.body] = [parts, IN_ITS_PARTS];
  } else if (/x-www-form-urlencoded/i.test(came['content-type'] ?? '') || /^[\w.%+-]+=\S*$/.test(body.toString('latin1'))) {
    const text = body.toString('utf8');
    const clean = look.pairs(text);
    if (clean !== text) kept.body = Buffer.from(clean);
  } else kept.body = look.bytes(body, came['content-type']);
  return kept;
}

/** One text of a stream as it may be kept, and the names of what was left out. A text that is no JSON may hold a key too. */
export function withoutRealKeysIn(text) {
  if (text === '') return { text, real: new Set() };
  const said = jsonOf(Buffer.from(text));
  if (said === undefined) return { text: '(left out: no JSON)', real: new Set() };
  const look = new Look();
  return { text: JSON.stringify(look.json(said)), real: look.real };
}

export const notMadeUp = (real) => `${[...real].join(' and ')}: this key does not say "test" or "pretend", so it may be a real one: use a made-up key here`;
