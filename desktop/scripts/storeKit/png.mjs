// The few PNG facts the store rules ask about (size, whether the file has an alpha channel, whether every pixel is
// opaque), and the two conversions they need: an opaque picture without its alpha channel (24-bit, Play's feature
// graphic and screenshots, Apple's icon) and with one (32-bit, Play's icon). 8-bit RGB and RGBA only, no packages.
import { crc32, deflateSync, inflateSync } from "node:zlib";

const SIGNATURE = Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]);
const RGB = 2;
const RGBA = 6;

/** Width, height, colour type and bit depth, from the header only. */
export function pngInfo(buf) {
  if (!buf.subarray(0, 8).equals(SIGNATURE)) throw new Error("not a PNG");
  return { width: buf.readUInt32BE(16), height: buf.readUInt32BE(20), bitDepth: buf[24], colorType: buf[25], alpha: buf[25] === RGBA || buf[25] === 4 };
}

function chunks(buf) {
  const out = [];
  for (let at = 8; at < buf.length;) {
    const length = buf.readUInt32BE(at);
    out.push({ type: buf.toString("latin1", at + 4, at + 8), data: buf.subarray(at + 8, at + 8 + length) });
    at += 12 + length;
  }
  return out;
}

/** The picture's pixels, unfiltered: { width, height, channels, pixels } with one byte per channel. */
export function decode(buf) {
  const { width, height, bitDepth, colorType } = pngInfo(buf);
  if (bitDepth !== 8 || (colorType !== RGB && colorType !== RGBA)) throw new Error(`only 8-bit RGB or RGBA (bit depth ${bitDepth}, colour type ${colorType})`);
  if (buf[28] !== 0) throw new Error("interlaced PNGs are not read");
  const channels = colorType === RGBA ? 4 : 3;
  const raw = inflateSync(Buffer.concat(chunks(buf).filter((c) => c.type === "IDAT").map((c) => c.data)));
  const stride = width * channels;
  const pixels = Buffer.alloc(stride * height);
  for (let y = 0; y < height; y += 1) {
    const filter = raw[y * (stride + 1)];
    const line = raw.subarray(y * (stride + 1) + 1, (y + 1) * (stride + 1));
    const row = pixels.subarray(y * stride, (y + 1) * stride);
    const up = y > 0 ? pixels.subarray((y - 1) * stride, y * stride) : Buffer.alloc(stride);
    for (let x = 0; x < stride; x += 1) {
      const a = x >= channels ? row[x - channels] : 0;
      const b = up[x];
      const c = x >= channels ? up[x - channels] : 0;
      let add = 0;
      if (filter === 1) add = a;
      else if (filter === 2) add = b;
      else if (filter === 3) add = (a + b) >> 1;
      else if (filter === 4) {
        const p = a + b - c;
        const [pa, pb, pc] = [Math.abs(p - a), Math.abs(p - b), Math.abs(p - c)];
        add = pa <= pb && pa <= pc ? a : pb <= pc ? b : c;
      } else if (filter !== 0) throw new Error(`unknown PNG filter ${filter}`);
      row[x] = (line[x] + add) & 0xff;
    }
  }
  return { width, height, channels, pixels };
}

function chunk(type, data) {
  const head = Buffer.alloc(8);
  head.writeUInt32BE(data.length, 0);
  head.write(type, 4, "latin1");
  const crc = Buffer.alloc(4);
  crc.writeUInt32BE(crc32(Buffer.concat([head.subarray(4), data])) >>> 0, 0);
  return Buffer.concat([head, data, crc]);
}

export function encode({ width, height, channels, pixels }) {
  const ihdr = Buffer.alloc(13);
  ihdr.writeUInt32BE(width, 0);
  ihdr.writeUInt32BE(height, 4);
  ihdr[8] = 8;
  ihdr[9] = channels === 4 ? RGBA : RGB;
  const stride = width * channels;
  const raw = Buffer.alloc((stride + 1) * height);
  for (let y = 0; y < height; y += 1) pixels.copy(raw, y * (stride + 1) + 1, y * stride, (y + 1) * stride);
  return Buffer.concat([SIGNATURE, chunk("IHDR", ihdr), chunk("IDAT", deflateSync(raw, { level: 9 })), chunk("IEND", Buffer.alloc(0))]);
}

/** Whether every pixel is fully opaque (a picture without an alpha channel always is). */
export function opaque(picture) {
  if (picture.channels === 3) return true;
  for (let i = 3; i < picture.pixels.length; i += 4) if (picture.pixels[i] !== 255) return false;
  return true;
}

/** The same picture with (4) or without (3) an alpha channel. Dropping it refuses a picture that isn't opaque. */
export function withChannels(picture, channels) {
  if (picture.channels === channels) return picture;
  if (channels === 3 && !opaque(picture)) throw new Error("the picture has see-through pixels, so its alpha channel can't be dropped");
  const count = picture.width * picture.height;
  const pixels = Buffer.alloc(count * channels);
  for (let i = 0; i < count; i += 1) {
    picture.pixels.copy(pixels, i * channels, i * picture.channels, i * picture.channels + 3);
    if (channels === 4) pixels[i * 4 + 3] = 255;
  }
  return { ...picture, channels, pixels };
}
