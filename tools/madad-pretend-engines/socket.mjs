// The server's side of a WebSocket (RFC 6455), as much of it as a speech engine needs: whole and split messages, ping,
// close. No extensions.

import { createHash } from 'node:crypto';

const GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';
const [TEXT, BINARY, CLOSE, PING, PONG] = [1, 2, 8, 9, 10];
const LARGEST_MESSAGE = 16 * 1024 * 1024;

function frameOf(opcode, bytes) {
  const long = bytes.length > 65535 ? 8 : bytes.length > 125 ? 2 : 0;
  const head = Buffer.alloc(2 + long);
  head[0] = 0x80 | opcode;
  head[1] = long === 8 ? 127 : long === 2 ? 126 : bytes.length;
  if (long === 2) head.writeUInt16BE(bytes.length, 2);
  if (long === 8) head.writeBigUInt64BE(BigInt(bytes.length), 2);
  return Buffer.concat([head, bytes]);
}

/**
 * Takes the connection over. `on` has message(bytes, isText) and closed(byCaller). It gives { open, send(text), cut(text,
 * missing), close(code, reason) }, or null when the request does not ask for a WebSocket. `protocol` is the one of the
 * caller's protocols that is taken, if any: a caller that named some hangs up when none is.
 */
export function openSocket({ headers }, socket, head, on, protocol) {
  const key = headers['sec-websocket-key'];
  if (headers.upgrade?.toLowerCase() !== 'websocket' || headers['sec-websocket-version'] !== '13' || !key) return null;
  socket.setNoDelay(true);
  socket.write(`HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: ${createHash('sha1').update(key + GUID).digest('base64')}\r\n${protocol ? `Sec-WebSocket-Protocol: ${protocol}\r\n` : ''}\r\n`);

  let open = true;
  let ended = false;
  let waiting = head;
  let message = null;
  const over = (byCaller) => {
    open = false;
    if (ended) return;
    ended = true;
    on.closed(byCaller);
  };
  const write = (opcode, bytes) => { if (open && socket.writable) socket.write(frameOf(opcode, bytes)); };
  const close = (code = 1000, reason = '') => {
    if (!open) return;
    const bytes = Buffer.alloc(2 + Buffer.byteLength(reason));
    bytes.writeUInt16BE(code);
    bytes.write(reason, 2);
    write(CLOSE, bytes);
    over(false);
    socket.end();
  };

  /** One frame from what has come; false when more is needed. */
  function next() {
    if (waiting.length < 2) return false;
    const [first, second] = waiting;
    const [opcode, short] = [first & 0x0f, second & 0x7f];
    const long = short === 127 ? 8 : short === 126 ? 2 : 0;
    // A caller masks every frame, and nobody asked for an extension.
    if (first & 0x70 || !(second & 0x80)) { close(1002, 'protocol error'); return false; }
    if (waiting.length < 6 + long) return false;
    const size = long === 8 ? Number(waiting.readBigUInt64BE(2)) : long === 2 ? waiting.readUInt16BE(2) : short;
    if (size > LARGEST_MESSAGE) { close(1009, 'message too big'); return false; }
    const start = 6 + long;
    if (waiting.length < start + size) return false;
    const mask = waiting.subarray(start - 4, start);
    const bytes = Buffer.from(waiting.subarray(start, start + size));
    for (let i = 0; i < size; i++) bytes[i] ^= mask[i & 3];
    waiting = waiting.subarray(start + size);

    if (opcode === CLOSE) {
      write(CLOSE, bytes.subarray(0, 2));
      over(true);
      socket.end();
      return false;
    }
    if (opcode === PING) write(PONG, bytes);
    if (opcode === TEXT || opcode === BINARY) message = { isText: opcode === TEXT, pieces: [] };
    if (opcode <= BINARY) {
      if (!message) { close(1002, 'protocol error'); return false; }
      message.pieces.push(bytes);
      if (first & 0x80) {
        const { isText, pieces } = message;
        message = null;
        on.message(Buffer.concat(pieces), isText);
      }
    }
    return open;
  }
  const take = () => { while (open && next()); };
  socket.on('data', (piece) => { waiting = Buffer.concat([waiting, piece]); take(); });
  socket.on('error', () => over(true));
  socket.on('close', () => over(true));
  if (head.length) setImmediate(take);

  return {
    get open() { return open; },
    send: (text) => write(TEXT, Buffer.from(text)),
    /** Breaks the connection in the middle of a message. */
    cut: (text, missing) => {
      const frame = frameOf(TEXT, Buffer.from(text));
      socket.write(frame.subarray(0, Math.max(3, frame.length - missing)), () => socket.destroy());
      over(false);
    },
    close,
  };
}
