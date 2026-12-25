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
      filename: named('filename'),
      mime: /^content-type:\s*(.+)$/im.exec(head)?.[1].trim() ?? null,
      body: body.subarray(split + 4, next),
    });
    at = next + 2;
  }
  return null;
}

/** What kind of sound file it is, by its first bytes. */
export function soundKind(bytes) {
  const head = bytes.toString('latin1', 0, 12);
  if (head.startsWith('RIFF') && head.endsWith('WAVE')) return 'wav';
  if (head.startsWith('fLaC')) return 'flac';
  if (head.startsWith('OggS')) return 'ogg';
  if (head.startsWith('ID3') || (bytes[0] === 0xff && (bytes[1] & 0xe0) === 0xe0)) return 'mp3';
  return null;
}

/**
 * A clip as the table of answers knows it: `loudest`, its highest sample (a test gives each line of a tape its number as
 * its loudness), `ms`, and `sha256` of the samples alone, so the same sound has one name in every WAV header. A FLAC, OGG
 * or MP3 is not decoded here: it is known by the `sha256` of the whole file only.
 */
export function clipOf(bytes) {
  const hash = (of) => createHash('sha256').update(of).digest('hex');
  const unknown = { loudest: null, ms: null, sha256: hash(bytes) };
  if (soundKind(bytes) !== 'wav') return unknown;
  let [rate, channels, bits] = [0, 0, 0];
  for (let at = 12; at + 8 <= bytes.length;) {
    const [name, size] = [bytes.toString('latin1', at, at + 4), bytes.readUInt32LE(at + 4)];
    const chunk = bytes.subarray(at + 8, at + 8 + size);
    if (name === 'fmt ' && chunk.length >= 16) {
      [channels, rate, bits] = [chunk.readUInt16LE(2), chunk.readUInt32LE(4), chunk.readUInt16LE(14)];
    } else if (name === 'data') {
      if (bits !== 16 || !rate || !channels) return unknown;
      const samples = Math.floor(chunk.length / 2);
      let loudest = samples ? -32768 : 0;
      for (let i = 0; i < samples; i++) loudest = Math.max(loudest, chunk.readInt16LE(i * 2));
      return { loudest, ms: Math.round((samples / channels / rate) * 1000), sha256: hash(chunk) };
    }
    at += 8 + size + (size % 2);
  }
  return unknown;
}

/** Every key and text in a JSON value. */
function* textsIn(value) {
  if (typeof value === 'string') yield value;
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

function unescaped(text) {
  try {
    return decodeURIComponent(text.replaceAll('+', ' '));
  } catch {
    return text;
  }
}

/** Every place a request can hold a text, each as a person would read it: escapes in JSON and in an address are undone. */
export function* textsOf({ path, headers, body, parts }) {
  yield path;
  yield unescaped(path);
  for (const [name, value] of Object.entries(headers)) yield `${name}: ${value}`;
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
