// Sends the messages of a call at the call's own pace: into a stream such as standard output, or to every reader that
// connects to this computer, as a web socket or as an event stream (server-sent events), both at one address.
//
// Every reader gets its own run of the call. So a test gets the same messages in the same order every time, however many
// readers there are and whenever they come.
//
// A message is { id, at, text }: `text` is what goes out, exactly as it stands in the saved call, and `at` its moment in
// milliseconds. `id` is its seq; a part of a snapshot that is not the last one has none.

import { createHash } from 'node:crypto';
import { once } from 'node:events';
import { createServer } from 'node:http';
import { setTimeout as wait } from 'node:timers/promises';

/** Web socket frames, by their number in RFC 6455. */
const [TEXT, CLOSE, PING, PONG] = [0x1, 0x8, 0x9, 0xa];
/** What the server adds to a reader's key before it answers (RFC 6455, 1.3). */
const HANDSHAKE_GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';
/** A reader has nothing to say to a pretend call, so a frame above this is a mistake. */
const LARGEST_FROM_READER = 64 * 1024;
/** How long a reader may take to close its side after ours. */
const CLOSING_MS = 2000;

/**
 * Sends each message at its moment. `speed` 1 is real time, 10 is ten times faster, Infinity never waits. A reader that
 * is slower than the call is waited for (`write` gives a promise then), so nothing is lost.
 */
export async function inTime(messages, speed, write, signal) {
  const start = performance.now();
  for (const message of messages) {
    const early = () => start + (message.at - messages[0].at) / speed - performance.now();
    // A timer counts whole milliseconds and can end a little before its time, so the clock is asked again behind it.
    while (early() > 0) await wait(Math.ceil(early()), undefined, { signal });
    signal?.throwIfAborted();
    await write(message);
  }
}

/** Sends the messages into a stream, one on each line. */
export function toStream(messages, speed, stream) {
  return inTime(messages, speed, ({ text }) => stream.write(`${text}\n`) || once(stream, 'drain'));
}

/** One whole frame from the server: not masked, and its length in the shortest of the three forms (RFC 6455, 5.2). */
export function frame(opcode, payload) {
  const data = Buffer.from(payload);
  let head;
  if (data.length < 126) {
    head = Buffer.from([0x80 | opcode, data.length]);
  } else if (data.length < 65536) {
    head = Buffer.from([0x80 | opcode, 126, 0, 0]);
    head.writeUInt16BE(data.length, 2);
  } else {
    head = Buffer.alloc(10);
    head.set([0x80 | opcode, 127]);
    head.writeBigUInt64BE(BigInt(data.length), 2);
  }
  return Buffer.concat([head, data]);
}

/** The server's answer to a reader's key: it proves that a web socket server is here. */
export const acceptKey = (key) => createHash('sha1').update(key + HANDSHAKE_GUID).digest('base64');

/**
 * Reads what a reader sends. `answer(opcode, payload)` gets its pings and its close; its texts are read and dropped,
 * because the pretend call only sends. `refuse(code)` is called for what the protocol does not allow.
 */
function listen(socket, head, answer, refuse) {
  let rest = head;
  const take = (chunk) => {
    rest = Buffer.concat([rest, chunk]);
    while (rest.length >= 2) {
      const [first, second] = rest;
      const [whole, opcode, masked] = [first & 0x80, first & 0x0f, second & 0x80];
      let [length, start] = [second & 0x7f, 2];
      if (length === 126) [length, start] = [rest.length < 4 ? Infinity : rest.readUInt16BE(2), 4];
      else if (length === 127) [length, start] = [rest.length < 10 ? Infinity : Number(rest.readBigUInt64BE(2)), 10];
      if (length === Infinity) return undefined;
      // A reader masks what it sends, uses no extension, and its pings and closes are short and in one piece.
      if (!masked || first & 0x70 || (opcode >= CLOSE && (length > 125 || !whole))) return refuse(1002);
      if (length > LARGEST_FROM_READER) return refuse(1009);
      const end = start + 4 + length;
      if (rest.length < end) return undefined;
      const mask = rest.subarray(start, start + 4);
      const payload = Buffer.from(rest.subarray(start + 4, end).map((byte, i) => byte ^ mask[i % 4]));
      rest = rest.subarray(end);
      if (opcode >= CLOSE) answer(opcode, payload);
    }
    return undefined;
  };
  socket.on('data', take);
  take(Buffer.alloc(0));
}

/** One reader on a web socket: every message is one text frame; code 1000 says that the call is over. */
function overWebSocket(request, socket, head, messages, speed) {
  const gone = new AbortController();
  const { signal } = gone;
  socket.on('error', () => gone.abort()).on('close', () => gone.abort());
  socket.write(
    'HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n' +
      `Sec-WebSocket-Accept: ${acceptKey(request.headers['sec-websocket-key'])}\r\n\r\n`,
  );
  const close = (code) => {
    if (socket.writableEnded) return;
    socket.end(frame(CLOSE, [code >> 8, code & 0xff]));
    socket.setTimeout(CLOSING_MS, () => socket.destroy());
    gone.abort();
  };
  const answer = (opcode, payload) => {
    if (opcode === CLOSE) close(payload.length >= 2 ? payload.readUInt16BE(0) : 1000);
    else if (opcode === PING && !socket.writableEnded) socket.write(frame(PONG, payload));
  };
  listen(socket, head, answer, close);
  socket.on('end', () => close(1000)); // the reader's program ended without a word
  const write = ({ text }) => socket.write(frame(TEXT, text)) || once(socket, 'drain', { signal });
  inTime(messages, speed, write, signal).then(() => close(1000), unlessGone(signal));
}

/**
 * One reader on an event stream. The id of an event is the message's seq, so a browser that loses the connection asks by
 * itself for what comes after it.
 */
function overEventStream(response, messages, speed) {
  const gone = new AbortController();
  const { signal } = gone;
  response.on('error', () => gone.abort()).on('close', () => gone.abort());
  response.writeHead(200, {
    'content-type': 'text/event-stream; charset=utf-8',
    'cache-control': 'no-store',
    'access-control-allow-origin': '*',
  });
  const write = ({ id, text }) => response.write(`${id === undefined ? '' : `id: ${id}\n`}data: ${text}\n\n`) || once(response, 'drain', { signal });
  inTime(messages, speed, write, signal).then(() => response.end(), unlessGone(signal));
}

/** A reader that leaves in the middle is no error. */
const unlessGone = (signal) => (error) => {
  if (!signal.aborted) throw error;
};

/**
 * What a reader asks for: ?from= is the first message it wants, and an event stream that comes back wants the one after
 * the last it got; ?lines= is how many lines of a snapshot. `null` when it cannot be understood.
 */
function wanted(request) {
  const [path, query] = request.url.split('?');
  const asked = new URLSearchParams(query);
  const last = request.headers['last-event-id'];
  const whole = (text, least) => (text === null ? undefined : /^\d+$/.test(text) && Number(text) >= least ? Number(text) : NaN);
  const [from, lines] = [whole(last ? String(Number(last) + 1) : asked.get('from'), 1), whole(asked.get('lines'), 0)];
  return { found: path === '/', asks: Number.isNaN(from) || Number.isNaN(lines) ? null : { from, lines } };
}

/**
 * Starts the server at 127.0.0.1, where only this computer reaches it. `messagesFor({ from, lines })` gives what one
 * reader gets; both are undefined when it does not ask. Port 0 takes any free port: see `address().port`.
 */
export async function serve({ messagesFor, speed = 1, port = 0 }) {
  const server = createServer((request, response) => {
    const { found, asks } = wanted(request);
    const refusal = !found ? 404 : request.method !== 'GET' ? 405 : !asks ? 400 : null;
    const messages = refusal ? [] : messagesFor(asks);
    // 204, nothing more to send, also tells a browser that comes back after the end not to try again.
    if (messages.length > 0) overEventStream(response, messages, speed);
    else response.writeHead(refusal ?? 204, { 'access-control-allow-origin': '*' }).end();
  });
  server.on('upgrade', (request, socket, head) => {
    const { found, asks } = wanted(request);
    const { upgrade = '', 'sec-websocket-version': version, 'sec-websocket-key': key = '' } = request.headers;
    const valid = upgrade.toLowerCase() === 'websocket' && Buffer.from(key, 'base64').length === 16 && asks;
    if (found && valid && version === '13') return overWebSocket(request, socket, head, messagesFor(asks), speed);
    const refusal = !found ? '404 Not Found' : !valid ? '400 Bad Request' : '426 Upgrade Required\r\nSec-WebSocket-Version: 13';
    return socket.end(`HTTP/1.1 ${refusal}\r\nConnection: close\r\nContent-Length: 0\r\n\r\n`);
  });
  server.listen(port, '127.0.0.1');
  await once(server, 'listening');
  return server;
}
