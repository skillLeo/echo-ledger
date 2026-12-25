"""Whisper large-v3 (MIT) on this Mac as one ear: a process that speaks JSON lines (README, "An ear").
The text is exactly what mlx_whisper.transcribe writes. The confidence of a word is the lowest probability of its tokens, read in
one extra pass over the finished words, so asking for it never changes a word."""
from __future__ import annotations

import json
import re
import sys
import time
import wave
from pathlib import Path

REPO = "mlx-community/whisper-large-v3-mlx"
SETTINGS = {"model": REPO, "temperature": 0.0, "decoding": "greedy", "condition_on_previous_text": False, "fp16": True,
            "conf": "lowest token probability of the word, one extra pass over the finished text"}


class Whisper:
    name, family = "whisper-large-v3-mlx", "whisper"

    def __init__(self) -> None:
        from huggingface_hub import snapshot_download
        self.path, self.model = snapshot_download(REPO), None
        self.settings = {**SETTINGS, "revision": Path(self.path).name}

    def load(self) -> None:
        import mlx.core as mx
        import mlx_whisper
        from mlx_whisper.transcribe import ModelHolder
        self.mx, self.lib = mx, mlx_whisper
        self.model = ModelHolder.get_model(self.path, mx.float16)
        encoder, self.sound = self.model.encoder, None

        class Remember:          # keeps what the encoder made of the first window, so the extra pass does not listen twice
            def __call__(_, mel):
                out = encoder(mel)
                self.sound = out if self.sound is None else self.sound
                return out

            def __getattr__(_, name):
                return getattr(encoder, name)
        self.model.encoder = Remember()

    def hear(self, wav: Path, lang: str, words: bool = True) -> dict:
        import numpy as np
        if self.model is None:           # at the first question: a run whose answers are all there never loads it
            self.load()
        with wave.open(str(wav)) as w:
            if w.getframerate() != 16000 or w.getnchannels() != 1:
                raise ValueError("not 16 kHz mono")
            sound = np.frombuffer(w.readframes(w.getnframes()), dtype=np.int16).astype(np.float32) / 32768.0
        self.sound = None
        r = self.lib.transcribe(sound, path_or_hf_repo=self.path, language=lang, temperature=0.0, condition_on_previous_text=False,
                                fp16=True, verbose=None)
        return {"text": r["text"].strip(), "words": self.confidence(r["segments"], lang) if words else []}

    def confidence(self, segments: list[dict], lang: str) -> list[dict]:
        from mlx_whisper.tokenizer import get_tokenizer
        mx = self.mx
        tk = get_tokenizer(self.model.is_multilingual, num_languages=self.model.num_languages, language=lang, task="transcribe")
        tokens = [t for s in segments if s["seek"] == 0 for t in s["tokens"] if t < tk.eot]     # the first 30 seconds: a line is shorter
        if not tokens or self.sound is None:
            return []
        start = list(tk.sot_sequence_including_notimestamps)
        logits = self.model.logits(mx.array([start + tokens]), self.sound)[0].astype(mx.float32)
        p = mx.softmax(logits[len(start) - 1: -1], axis=-1)
        chance = [float(p[i, t]) for i, t in enumerate(tokens)]
        out, i = [], 0
        for text, toks in zip(*tk.split_to_word_tokens(tokens)):
            low, i = min(chance[i: i + len(toks)], default=0.0), i + len(toks)
            if re.search(r"\w", text):
                out.append({"text": text.strip(), "conf": round(low, 3)})
        return out


def serve(ear, out=sys.stdout, lines=sys.stdin) -> None:
    say = lambda o: print(json.dumps(o, ensure_ascii=False), file=out, flush=True)
    say({"ready": True, "engine": ear.name, "family": ear.family, "langs": ["ar", "ur", "en"], "settings": ear.settings})
    for line in lines:
        if not line.strip():
            continue
        ask, t0 = json.loads(line), time.perf_counter()
        try:
            got = ear.hear(Path(ask["wav"]), ask["lang"])
        except Exception as e:  # noqa: BLE001  one bad clip never stops the others; the reason never holds words
            got = {"error": type(e).__name__}
        say({"id": ask["id"], **got, "ms": round((time.perf_counter() - t0) * 1000)})


if __name__ == "__main__":
    real, sys.stdout = sys.stdout, sys.stderr      # libraries may chatter: only answers go to stdout
    serve(Whisper(), real)
