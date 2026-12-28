// One tone without a pause, as a WAV file: whatever is missing in a recording of it was lost on the way.
//   node steady.mjs <out.wav> <seconds>
import { writeFileSync } from "node:fs";

const [out, seconds] = [process.argv[2], Number(process.argv[3])];
const RATE = 48_000;
const samples = new Int16Array(RATE * seconds);
for (let n = 0; n < samples.length; n++) samples[n] = Math.round(0.3 * 32_767 * Math.sin((2 * Math.PI * 440 * n) / RATE));
const head = Buffer.alloc(44);
head.write("RIFF", 0); head.writeUInt32LE(36 + samples.byteLength, 4); head.write("WAVEfmt ", 8);
head.writeUInt32LE(16, 16); head.writeUInt16LE(1, 20); head.writeUInt16LE(1, 22);
head.writeUInt32LE(RATE, 24); head.writeUInt32LE(RATE * 2, 28); head.writeUInt16LE(2, 32); head.writeUInt16LE(16, 34);
head.write("data", 36); head.writeUInt32LE(samples.byteLength, 40);
writeFileSync(out, Buffer.concat([head, Buffer.from(samples.buffer)]));
