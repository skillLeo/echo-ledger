"""A second computer voice for Urdu, with one speaker: urdu-matcha-tts with the vocos vocoder, on the processor. Run it with a Python that has
onnxruntime. The same lines in and out as voice_supertonic.py; lang is ur, and numbers must be written in words (the voice knows no digits).

    python voice_matcha.py <folder with matcha_tts.onnx and vocab.json> <folder with mel_spec_22khz_univ.onnx>"""
import hashlib
import json
import os
import subprocess
import sys
import tempfile
from pathlib import Path

import numpy as np
import onnxruntime as ort

RATE, FFT, HOP = 22050, 1024, 256


def sound(mag: np.ndarray, cos: np.ndarray, sin: np.ndarray) -> np.ndarray:
    """The inverse Fourier transform the vocoder leaves to us (padding "same", periodic Hann window)."""
    window = np.hanning(FFT + 1)[:-1]
    frames = np.fft.irfft((mag.astype(np.float64) * (cos + 1j * sin))[0], n=FFT, axis=0) * window[:, None]
    n = frames.shape[1]
    y, power = np.zeros((n - 1) * HOP + FFT), np.zeros((n - 1) * HOP + FFT)
    for i in range(n):
        y[i * HOP:i * HOP + FFT] += frames[:, i]
        power[i * HOP:i * HOP + FFT] += window ** 2
    pad = (FFT - HOP) // 2
    return (y[pad:-pad] / power[pad:-pad]).astype("<f4")


def main() -> None:
    voice, vocoder = Path(sys.argv[1]), Path(sys.argv[2])
    letters = json.loads((voice / "vocab.json").read_text(encoding="utf-8"))
    o = ort.SessionOptions()
    o.intra_op_num_threads = int(os.environ.get("MADAD_VOICE_THREADS", "4"))
    vocos = ort.InferenceSession(str(vocoder / "mel_spec_22khz_univ.onnx"), o, providers=["CPUExecutionProvider"])
    print(json.dumps({"ready": True, "engine": "urdu-matcha-tts", "langs": ["ur"], "voices": ["urdu-matcha-tts"]}), flush=True)
    for line in sys.stdin:
        q = json.loads(line)
        if any(c.isdigit() for c in q["text"]):
            sys.exit(f"{q['id']}: numbers must be in words")
        ids = [0] * (2 * len(q["text"]) + 1)
        ids[1::2] = [letters.get(c, letters[" "]) for c in q["text"]]
        ort.set_seed(1234)          # with a fresh session, so the same line always gives the same sound
        speak = ort.InferenceSession(str(voice / "matcha_tts.onnx"), o, providers=["CPUExecutionProvider"])
        mel, _ = speak.run(None, {"x": np.array([ids], dtype=np.int64), "x_lengths": np.array([len(ids)], dtype=np.int64), "scales": np.array([0.667, 1.0], dtype=np.float32)})
        x = sound(*vocos.run(None, {"mels": mel.astype(np.float32)}))
        with tempfile.NamedTemporaryFile(suffix=".f32") as t:
            t.write(x.tobytes())
            t.flush()
            part = f"{q['out']}.part.wav"
            subprocess.run(["ffmpeg", "-y", "-v", "error", "-f", "f32le", "-ar", str(RATE), "-ac", "1", "-i", t.name, "-ar", "16000", "-c:a", "pcm_s16le", part], check=True, stdin=subprocess.DEVNULL)
            os.replace(part, q["out"])
        print(json.dumps({"id": q["id"], "s": round(len(x) / RATE, 2), "said": hashlib.sha256(q["text"].encode()).hexdigest()[:12]}), flush=True)


if __name__ == "__main__":
    main()
