// Reads what a driver sent: the parts of a multipart body, the sound of a clip, and every text a request holds.

import { createHash } from 'node:crypto';

/** The parts of a multipart body, in the order they were sent; null when the body is not one. */
export function partsOf(contentType, body) {
  const boundary = /^multipart\/form-data\b.*?;\s*boundary=(?:"([^"]+)"|([^;\s]+))/i.exec(contentType ?? '');
  if (!boundary) return null;
  const mark = Buffer.from(`--${boundary[1] ?? boundary[2]}`);
  const parts = [];
  let at = body.indexOf(mark);
  while (at >= 0) {
    const start = at + mark.length;
    if (body.toString('latin1', start, start + 2) === '--') return parts;
    const next = body.indexOf(Buffer.concat([Buffer.from('\r\n'), mark]), start);
    const split = body.indexOf('\r\n\r\n', start);
    if (next < 0 || split < 0 || split > next) return null;
    const head = body.toString('utf8', start + 2, split);
    const named = (name) => new RegExp(`;\\s*${name}="([^"]*)"`, 'i').exec(head)?.[1] ?? null;
    parts.push({
      name: named('name'),
      filename: named('filename') ?? unescapedOrNull(/;\s*filename\*=utf-8'[^']*'([^;\r\n]+)/i.exec(head)?.[1]),
      mime: /^content-type:\s*(.+)$/im.exec(head)?.[1].trim() ?? null,
      body: body.subarray(split + 4, next),
    });
    at = next + 2;
  }
  return null;
}

/** The fields of a multipart form: `file` is a whole part, `text` one field, `list` every field of that name. */
export function formOf(parts) {
  const named = (name) => (parts ?? []).filter((part) => part.name === name);
  return {
    file: (name) => named(name)[0],
    text: (name) => named(name)[0]?.body.toString('utf8'),
    list: (name) => named(name).map((part) => part.body.toString('utf8')),
  };
}

/** What kind of sound file it is, by its first bytes. */
export function soundKind(bytes) {
  const head = bytes.toString('latin1', 0, 12);
  if (head.startsWith('RIFF') && head.endsWith('WAVE')) return 'wav';
  if (head.startsWith('fLaC')) return 'flac';
  if (head.startsWith('OggS')) return 'ogg';
  if (head.startsWith('ftyp', 4)) return 'mp4';
  if (head.startsWith('\x1a\x45\xdf\xa3')) return 'webm';
  if (head.startsWith('ID3') || (bytes[0] === 0xff && (bytes[1] & 0xe0) === 0xe0)) return 'mp3';
  return null;
}

const sha256 = (bytes) => createHash('sha256').update(bytes).digest('hex');

/** The samples of a WAV file and how to read them; null when it is no WAV of 16 bits. */
function samplesOf(bytes) {
  if (soundKind(bytes) !== 'wav') return null;
  let format = null;
  for (let at = 12; at + 8 <= bytes.length;) {
    const [name, size] = [bytes.toString('latin1', at, at + 4), bytes.readUInt32LE(at + 4)];
    const chunk = bytes.subarray(at + 8, at + 8 + size);
    if (name === 'fmt ' && chunk.length >= 16) format = { channels: chunk.readUInt16LE(2), rate: chunk.readUInt32LE(4), bits: chunk.readUInt16LE(14) };
    if (name === 'data') return format?.bits === 16 && format.rate && format.channels ? { ...format, samples: chunk } : null;
    at += 8 + size + (size % 2);
  }
  return null;
}

/**
 * A clip as the table of answers knows it: `loudest`, its highest sample (a test gives each line of a tape its number as
 * its loudness), `ms`, and `sha256` of the samples alone, so the same sound has one name as raw samples and in every WAV
 * header. A FLAC, OGG, MP3, MP4 or WebM is not decoded here: it is known by the `sha256` of the whole file only. `raw` is
 * { rate, channels } for samples without a header.
 */
export function clipOf(bytes, raw) {
  const sound = raw ? { ...raw, samples: bytes } : samplesOf(bytes);
  if (!sound) return { loudest: null, ms: null, sha256: sha256(bytes) };
  const { samples, rate, channels } = sound;
  const count = Math.floor(samples.length / 2);
  let loudest = count ? -32768 : 0;
  for (let i = 0; i < count; i++) loudest = Math.max(loudest, samples.readInt16LE(i * 2));
  return { loudest, ms: Math.round((count / channels / rate) * 1000), sha256: sha256(samples) };
}

/** Every sound a request holds: its `bytes`, and `from`, the part, body or text it stands in. */
function* soundsOf({ headers, body, parts }) {
  const isSound = (bytes, mime, maybe = false) => bytes.length > 0 && (soundKind(bytes) !== null || maybe || /^(audio|video)\//i.test(mime ?? ''));
  function* inJson(value) {
    if (typeof value === 'string') {
      const [, mime, data] = /^data:((?:audio|video)\/[^,]*);base64,(.*)$/is.exec(value) ?? [];
      const bytes = Buffer.from(data ?? '', 'base64');
      if (isSound(bytes, mime)) yield { bytes, from: value };
    } else if (value !== null && typeof value === 'object') {
      const { data } = value;
      const bytes = Buffer.from(typeof data === 'string' && !data.startsWith('data:') ? data : '', 'base64');
      if (isSound(bytes, value.mimeType ?? value.mime_type)) yield { bytes, from: data };
      for (const one of Object.values(value)) yield* inJson(one);
    }
  }
  if (parts) {
    for (const part of parts) if (isSound(part.body, part.mime, part.filename !== null && [null, 'application/octet-stream'].includes(part.mime))) yield { bytes: part.body, from: part.body };
  } else if (/json/i.test(headers['content-type'] ?? '') || body[0] === 0x7b) yield* inJson(jsonOf(body));
  else if (isSound(body, headers['content-type'])) yield { bytes: body, from: body };
}

/**
 * Every sound a request holds, as clips, whatever its address and whether it is taken or not: file parts, a body that is a
 * sound, and base64 inside JSON. Samples without a header are read as 16 kHz with one channel until the engine knows better.
 */
export const clipsIn = (request) => Array.from(soundsOf(request), ({ bytes }) => clipOf(bytes, soundKind(bytes) === null ? { rate: 16000, channels: 1 } : undefined));

/** Every text of a request, however long, each once: its address, its headers, its fields and the texts in its JSON. */
export function saidIn(request) {
  const sounds = new Set(Array.from(soundsOf(request), ({ from }) => from));
  const texts = new Set([unescaped(request.path), ...Object.values(request.headers).map(String)]);
  for (const { name, filename, body } of request.parts ?? [{ body: request.body }]) {
    for (const text of [name, filename]) if (text) texts.add(text);
    if (sounds.has(body)) continue;
    const json = jsonOf(body);
    for (const text of json === undefined ? [body.toString('utf8')] : textsIn(json)) if (text && !text.includes('\0') && !sounds.has(text)) texts.add(text);
  }
  return [...texts].filter(Boolean);
}

/** Whether a code names a language. */
export function isLanguage(code) {
  return /^[a-z]{2,3}$/.test(code) && new Intl.DisplayNames(['en'], { type: 'language', fallback: 'none' }).of(code) !== undefined;
}

/** Every key and text in a JSON value, and what is written as JSON inside one of its texts. */
export function* textsIn(value) {
  if (typeof value === 'string') {
    yield value;
    const inside = /^\s*[[{"]/.test(value) ? jsonOf(Buffer.from(value)) : undefined;
    if (inside !== undefined) yield* textsIn(inside);
  }
  else if (typeof value === 'number') yield String(value);
  else if (Array.isArray(value)) for (const one of value) yield* textsIn(one);
  else if (value !== null && typeof value === 'object') {
    for (const [key, one] of Object.entries(value)) {
      yield key;
      yield* textsIn(one);
    }
  }
}

export function jsonOf(bytes) {
  try {
    return JSON.parse(bytes.toString('utf8'));
  } catch {
    return undefined;
  }
}

export function unescaped(text) {
  try {
    return decodeURIComponent(text.replaceAll('+', ' '));
  } catch {
    return text;
  }
}

const unescapedOrNull = (text) => (text === undefined ? null : unescaped(text));

/**
 * Every place a request can hold a text, each as it was sent and as a person would read it: the escapes of an address and
 * of JSON are undone, also those in a piece of JSON in the middle of a text.
 */
export function* textsOf(request) {
  for (const text of placesOf(request)) {
    yield text;
    if (/\\u[0-9a-f]{4}/i.test(text)) yield text.replace(/\\u([0-9a-f]{4})/gi, (_, code) => String.fromCharCode(parseInt(code, 16)));
  }
}

function* placesOf({ path, headers, body, parts }) {
  yield path;
  yield unescaped(path);
  for (const [name, value] of Object.entries(headers)) {
    yield `${name}: ${value}`;
    // Node reads a header byte by byte: this is the same one as UTF-8.
    yield Buffer.from(String(value), 'latin1').toString('utf8');
  }
  for (const part of parts ?? []) {
    yield part.name ?? '';
    yield part.filename ?? '';
  }
  for (const bytes of [body, ...(parts ?? []).map((part) => part.body)]) {
    const text = bytes.toString('utf8');
    yield text;
    const json = jsonOf(bytes);
    if (json !== undefined) yield* textsIn(json);
  }
  if (/x-www-form-urlencoded/i.test(headers['content-type'] ?? '')) yield unescaped(body.toString('utf8'));
}
