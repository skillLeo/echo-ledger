"""A computer voice for Arabic, English and, through Hindi, Urdu: Supertonic 3, ten speakers, on the processor. Run it with the Python that has
the package (supertonic 1.3.1), not with the bench's own.

    in, one a line    {"id": "N001-ar-007", "text": "...", "lang": "ar", "voice": "F2", "out": "/abs/x.wav"}
    out, one a line   {"id": "N001-ar-007", "s": 2.4, "said": "<the first 12 signs of the sha256 of the text>"}

lang is ar, en or hi (Urdu is given in Devanagari: spoken, both are the same). English words inside another language are spoken by the same
speaker as English, piece by piece, or with "whole": true in one breath with the accent of the other language. The voice draws its noise at random, so it starts from the same number for every clip: the same line
always gives the same sound."""
import hashlib
import json
import os
import re
import subprocess
import sys
import tempfile

import numpy as np

os.environ["HF_HUB_DISABLE_TELEMETRY"] = "1"
os.environ["HF_HUB_OFFLINE"] = "1"
from supertonic import TTS  # noqa: E402

VOICES = [f"{s}{n}" for s in "MF" for n in range(1, 6)]
LATIN = re.compile(r"[A-Za-z][A-Za-z0-9%,.'’\- ]*[A-Za-z0-9%]|[A-Za-z]")


def pieces(text: str, lang: str) -> list[tuple[str, str]]:
    """The text cut where its language changes. A mark at the end goes with the words before it."""
    if lang == "en" or not re.search("[A-Za-z]", text):
        return [(text, lang)]
    out, at = [], 0
    for m in LATIN.finditer(text):
        out += [(text[at:m.start()], lang), (m.group(), "en")]
        at = m.end()
    out.append((text[at:], lang))
    return [(t.strip(), x) for t, x in out if re.search(r"\w", t)]


def trimmed(x: np.ndarray, rate: int, before: float = 0.03, after: float = 0.05) -> np.ndarray:
    loud = np.nonzero(np.abs(x) > 0.01 * max(1e-9, float(np.abs(x).max())))[0]
    return x[max(0, loud[0] - int(before * rate)): loud[-1] + int(after * rate)] if len(loud) else x


def main() -> None:
    tts = TTS(model="supertonic-3", model_dir=sys.argv[1], auto_download=False, intra_op_num_threads=int(os.environ.get("MADAD_VOICE_THREADS", "4")))
    rate, styles = tts.sample_rate, {}
    print(json.dumps({"ready": True, "engine": "supertonic-3", "langs": ["ar", "en", "hi"], "voices": VOICES}), flush=True)
    for line in sys.stdin:
        q = json.loads(line)
        style = styles.setdefault(q["voice"], tts.get_voice_style(voice_name=q["voice"]))
        parts = []
        for k, (text, lang) in enumerate([(q["text"], q["lang"])] if q.get("whole") else pieces(q["text"], q["lang"])):
            np.random.seed(int(hashlib.sha256(f"{q['voice']}|{lang}|{text}|{k}".encode()).hexdigest()[:8], 16))
            wav, _ = tts.synthesize(text, voice_style=style, lang=lang)
            parts.append(np.asarray(wav, dtype=np.float32).reshape(-1))
        x = trimmed(parts[0], rate, 0.1, 0.1) if len(parts) == 1 else np.concatenate([trimmed(p, rate) for p in parts])
        with tempfile.NamedTemporaryFile(suffix=".f32") as t:
            t.write((x / max(1.0, float(np.abs(x).max()))).astype("<f4").tobytes())
            t.flush()
            part = f"{q['out']}.part.wav"
            subprocess.run(["ffmpeg", "-y", "-v", "error", "-f", "f32le", "-ar", str(rate), "-ac", "1", "-i", t.name, "-ar", "16000", "-c:a", "pcm_s16le", part], check=True, stdin=subprocess.DEVNULL)      # or it reads our next orders
            os.replace(part, q["out"])
        print(json.dumps({"id": q["id"], "s": round(len(x) / rate, 2), "said": hashlib.sha256(q["text"].encode()).hexdigest()[:12]}), flush=True)


if __name__ == "__main__":
    main()
