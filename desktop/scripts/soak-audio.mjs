// The long-recording soak test's call (soak-windows.ps1): one minute of two made-up voices taking turns, played over
// and over into the virtual sound card. Each turn is 3 to 9 seconds of a voiced sound with its own pitch (a lower one and
// a higher one), a gliding pitch and 4 to 6 syllables a second; turns are split by pauses of 0.3 to 1.5 seconds, and
// each minute has one silence of 4 seconds, as a call has. Always the same minute (a fixed seed). 48 kHz, 16-bit,
// mono WAV.
//   node desktop/scripts/soak-audio.mjs call.wav
// Plain Node, no packages.
import { writeFileSync } from "node:fs";

const RATE = 48_000;
const SECONDS = 60;
const samples = new Int16Array(RATE * SECONDS);

/** A fixed sequence of numbers in [0, 1). */
let seed = 0x5eed;
const random = () => {
  seed = (seed * 1_103_515_245 + 12_345) & 0x7fffffff;
  return seed / 0x80000000;
};

const voices = [
  { pitch: 120, harmonics: [1, 0.55, 0.3, 0.18, 0.1] },
  { pitch: 210, harmonics: [1, 0.45, 0.22, 0.12] },
];
let at = 0;
let speaker = 0;
const silenceAt = Math.floor(RATE * (20 + random() * 20));
while (at < samples.length) {
  const voice = voices[speaker];
  const length = Math.floor(RATE * (3 + random() * 6));
  const syllables = 4 + random() * 2;
  let phase = 0;
  for (let i = 0; i < length && at + i < samples.length; i += 1) {
    const t = i / RATE;
    const pitch = voice.pitch * (1 + 0.08 * Math.sin(2 * Math.PI * 0.7 * t) + 0.03 * Math.sin(2 * Math.PI * 5 * t));
    phase += (2 * Math.PI * pitch) / RATE;
    let value = 0;
    voice.harmonics.forEach((amplitude, h) => {
      value += amplitude * Math.sin((h + 1) * phase);
    });
    // Syllables: the level rises and falls 4 to 6 times a second, and the turn fades in and out.
    const syllable = Math.max(0, Math.sin(Math.PI * syllables * t)) ** 0.6;
    const edge = Math.min(1, t / 0.05, (length / RATE - t) / 0.05);
    samples[at + i] = Math.round(value * syllable * edge * 7_000);
  }
  at += length + Math.floor(RATE * (0.3 + random() * 1.2));
  speaker = 1 - speaker;
}
// The minute's long silence.
samples.fill(0, silenceAt, silenceAt + RATE * 4);

const header = Buffer.alloc(44);
header.write("RIFF", 0, "ascii");
header.writeUInt32LE(36 + samples.byteLength, 4);
header.write("WAVEfmt ", 8, "ascii");
header.writeUInt32LE(16, 16);
header.writeUInt16LE(1, 20);
header.writeUInt16LE(1, 22);
header.writeUInt32LE(RATE, 24);
header.writeUInt32LE(RATE * 2, 28);
header.writeUInt16LE(2, 32);
header.writeUInt16LE(16, 34);
header.write("data", 36, "ascii");
header.writeUInt32LE(samples.byteLength, 40);
writeFileSync(process.argv[2], Buffer.concat([header, Buffer.from(samples.buffer)]));
