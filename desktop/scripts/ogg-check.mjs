// Checks an Ogg Opus file from start to end without decoding it (the long-recording soak test, soak-windows.ps1): every
// page starts where the last ended and its CRC matches, one stream whose page numbers run without a gap, granule
// positions that never go back, the OpusHead and OpusTags headers, and an end-of-stream page last. Prints one JSON
// line: the length in milliseconds (the last granule position less the pre-skip, at 48 kHz), the channels, the pages
// and the problems found; exits 1 when there are any.
//   node desktop/scripts/ogg-check.mjs recording.ogg
// Plain Node, no packages.
import { readFileSync } from "node:fs";

/** Ogg's CRC-32 (polynomial 0x04c11db7, no reflection, initial 0), over the page with its CRC field zeroed. */
const TABLE = Array.from({ length: 256 }, (_, i) => {
  let r = i << 24;
  for (let k = 0; k < 8; k += 1) r = r & 0x80000000 ? ((r << 1) ^ 0x04c11db7) >>> 0 : (r << 1) >>> 0;
  return r >>> 0;
});
const crc = (bytes) => {
  let c = 0;
  for (const b of bytes) c = ((c << 8) ^ TABLE[((c >>> 24) ^ b) & 0xff]) >>> 0;
  return c >>> 0;
};

function check(data) {
  const problems = [];
  let at = 0;
  let pages = 0;
  let serial = null;
  let sequence = -1;
  let granule = -1n;
  let lastGranule = 0n;
  let ended = false;
  let channels = null;
  let preSkip = 0;
  let packets = 0;
  let packet = [];
  while (at < data.length) {
    if (data.toString("latin1", at, at + 4) !== "OggS") {
      problems.push(`no page at byte ${at}`);
      break;
    }
    if (ended) problems.push(`a page after the end of the stream at byte ${at}`);
    const flags = data[at + 5];
    const position = data.readBigInt64LE(at + 6);
    const pageSerial = data.readUInt32LE(at + 14);
    const pageSequence = data.readUInt32LE(at + 18);
    const stored = data.readUInt32LE(at + 22);
    const segments = data[at + 26];
    const table = data.subarray(at + 27, at + 27 + segments);
    const bodyLength = table.reduce((a, b) => a + b, 0);
    const end = at + 27 + segments + bodyLength;
    if (end > data.length) {
      problems.push(`page ${pageSequence} is cut short`);
      break;
    }
    const page = Buffer.from(data.subarray(at, end));
    page.writeUInt32LE(0, 22);
    if (crc(page) !== stored) problems.push(`page ${pageSequence}: CRC does not match`);
    if (serial === null) serial = pageSerial;
    else if (pageSerial !== serial) problems.push(`page ${pageSequence}: another stream (${pageSerial})`);
    if (pageSequence !== sequence + 1) problems.push(`page ${pageSequence} follows page ${sequence}`);
    sequence = pageSequence;
    if (position !== -1n) {
      if (position < granule) problems.push(`page ${pageSequence}: granule position goes back`);
      granule = position;
      lastGranule = position;
    }
    // The packets: segments of 255 continue a packet, a shorter one ends it.
    let offset = at + 27 + segments;
    for (const size of table) {
      packet.push(data.subarray(offset, offset + size));
      offset += size;
      if (size < 255) {
        const whole = Buffer.concat(packet);
        packet = [];
        if (packets === 0) {
          if (whole.toString("latin1", 0, 8) !== "OpusHead") problems.push("the first packet is not OpusHead");
          else {
            channels = whole[9];
            preSkip = whole.readUInt16LE(10);
          }
        } else if (packets === 1 && whole.toString("latin1", 0, 8) !== "OpusTags") problems.push("the second packet is not OpusTags");
        packets += 1;
      }
    }
    if (flags & 0x04) ended = true;
    pages += 1;
    at = end;
  }
  if (!ended) problems.push("no end-of-stream page");
  const durationMs = Number(((lastGranule - BigInt(preSkip)) * 1000n) / 48000n);
  return { durationMs, channels, pages, packets: Math.max(0, packets - 2), bytes: data.length, problems };
}

const result = check(readFileSync(process.argv[2]));
console.log(JSON.stringify(result));
process.exit(result.problems.length ? 1 : 0);
