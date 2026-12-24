/**
 * A short mono 16 kHz WAV tone, made in memory so the suite keeps no audio files. Its pitch is random by default: the
 * server recognises a file it already has and keeps the earlier recording.
 */
export function toneWav(seconds = 3, rate = 16_000, hertz = 300 + Math.floor(Math.random() * 600)): Buffer {
    const samples = seconds * rate;
    const wav = Buffer.alloc(44 + samples * 2);
    wav.write('RIFF', 0);
    wav.writeUInt32LE(36 + samples * 2, 4);
    wav.write('WAVE', 8);
    wav.write('fmt ', 12);
    wav.writeUInt32LE(16, 16);
    wav.writeUInt16LE(1, 20);
    wav.writeUInt16LE(1, 22);
    wav.writeUInt32LE(rate, 24);
    wav.writeUInt32LE(rate * 2, 28);
    wav.writeUInt16LE(2, 32);
    wav.writeUInt16LE(16, 34);
    wav.write('data', 36);
    wav.writeUInt32LE(samples * 2, 40);
    for (let i = 0; i < samples; i++) {
        wav.writeInt16LE(Math.round(Math.sin((2 * Math.PI * hertz * i) / rate) * 8_000), 44 + i * 2);
    }

    return wav;
}
