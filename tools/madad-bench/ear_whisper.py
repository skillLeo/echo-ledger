"""Whisper large-v3 (MIT) on this Mac as one ear: a process that speaks JSON lines (README, "An ear").
The text is exactly what mlx_whisper.transcribe writes. The confidence of a word is the lowest probability of its tokens, read in
one extra pass over the finished words, so asking for it never changes a word.

Several questions in one language can be answered together ("more": true, README). Then the first 30 seconds of all of them are written side by side,
and the program waits for the chip after every eighth piece of a word, not after each one: on a busy computer every wait costs up to a second. The words
stay the same: same_words.py proves it with answers that were heard one by one.

    --turbo   the small, fast model of the same family (large-v3-turbo) in place of large-v3
    --names   the names of the call as the prompt, the way the product's driver for Whisper sends them (assist-relay to_listen_for, madad-engines
              TermRules): those in the letters of the line first, 20 names and 300 letters at most. They stand in the file $MADAD_NAMES"""
from __future__ import annotations

import argparse
import hashlib
import json
import os
import re
import sys
import time
import wave
from functools import lru_cache
from itertools import groupby
from pathlib import Path

REPO, TURBO = "mlx-community/whisper-large-v3-mlx", "mlx-community/whisper-large-v3-turbo"
MOST_NAMES, MOST_LETTERS = 20, 300
SETTINGS = {"model": REPO, "temperature": 0.0, "decoding": "greedy", "condition_on_previous_text": False, "fp16": True,
            "conf": "lowest token probability of the word, one extra pass over the finished text"}


class Whisper:
    name, family = "whisper-large-v3-mlx", "whisper"

    def __init__(self, turbo: bool = False, names: list[dict] | None = None) -> None:
        from huggingface_hub import snapshot_download
        repo = TURBO if turbo else REPO
        self.path, self.model, self.names = snapshot_download(repo), None, names
        self.settings = {**SETTINGS, "model": repo, "revision": Path(self.path).name}
        if turbo:
            self.name = "whisper-large-v3-turbo-mlx"
        if names is not None:
            self.settings["names"] = f"{len(names)}, {hashlib.sha256(json.dumps(names, sort_keys=True).encode()).hexdigest()[:12]}"

    def prompt(self, lang: str) -> str | None:
        return the_names(self.names, lang) if self.names else None

    def tokens(self, lang: str) -> list[int]:
        """The prompt as transcribe() makes it."""
        from mlx_whisper.tokenizer import get_tokenizer
        text = self.prompt(lang)
        tk = get_tokenizer(self.model.is_multilingual, num_languages=self.model.num_languages, language=lang, task="transcribe")
        return tk.encode(" " + text.strip()) if text else []

    def load(self) -> None:
        import mlx.core as mx
        import mlx_whisper
        from mlx_whisper.transcribe import ModelHolder
        self.mx, self.lib = mx, mlx_whisper
        mx.set_cache_limit(256 << 20)            # freed memory goes back: without a limit the program grows to 8 GB and pushes everybody's work out
        self.model = ModelHolder.get_model(self.path, mx.float16)
        encoder, write, self.sound, self.written = self.model.encoder, self.model.decode, None, None

        def decode(mel, options):          # the first window of a clip may be written already
            done, self.written = self.written, None
            return done or write(mel, options)

        class Remember:          # keeps what the encoder made of the first window, so the extra pass does not listen twice
            def __call__(_, mel):
                out = encoder(mel)
                self.sound = out if self.sound is None else self.sound
                return out

            def __getattr__(_, name):
                return getattr(encoder, name)
        self.model.encoder, self.model.decode, self.encoder = Remember(), decode, encoder

    def samples(self, wav: Path):
        import numpy as np
        with wave.open(str(wav)) as w:
            if w.getframerate() != 16000 or w.getnchannels() != 1:
                raise ValueError("not 16 kHz mono")
            return np.frombuffer(w.readframes(w.getnframes()), dtype=np.int16).astype(np.float32) / 32768.0

    def hear_together(self, wavs: list[Path], lang: str) -> list[dict]:
        if self.model is None:
            self.load()
        from mlx_whisper.audio import N_FRAMES, N_SAMPLES, log_mel_spectrogram, pad_or_trim
        from mlx_whisper.decoding import DecodingOptions
        mx, sounds = self.mx, []
        for wav in wavs:                 # as transcribe() cuts its first window
            mel = log_mel_spectrogram(self.samples(wav), n_mels=self.model.dims.n_mels, padding=N_SAMPLES)
            sounds.append(self.encoder(pad_or_trim(mel[: min(N_FRAMES, mel.shape[-2] - N_FRAMES)], N_FRAMES, axis=-2).astype(mx.float16)[None]))
        mx.eval(sounds)
        written = side_by_side()(self.model, DecodingOptions(language=lang, temperature=0.0, prompt=self.tokens(lang), fp16=True)).run(mx.concatenate(sounds))
        texts, segments = zip(*(self.transcribe(wav, lang, sound, first) for wav, sound, first in zip(wavs, sounds, written)))
        return [{"text": t, "words": w} for t, w in zip(texts, self.confidence(segments, sounds, lang))]

    def transcribe(self, wav: Path, lang: str, sound=None, written=None) -> tuple[str, list[dict]]:
        self.sound, self.written = sound, written
        r = self.lib.transcribe(self.samples(wav), path_or_hf_repo=self.path, language=lang, temperature=0.0, condition_on_previous_text=False,
                                fp16=True, verbose=None, initial_prompt=self.prompt(lang))
        return r["text"].strip(), r["segments"]

    def hear(self, wav: Path, lang: str, words: bool = True) -> dict:
        if self.model is None:           # at the first question: a run whose answers are all there never loads it
            self.load()
        text, segments = self.transcribe(wav, lang)
        return {"text": text, "words": self.confidence([segments], [self.sound], lang)[0] if words else []}

    def confidence(self, clips: list[list[dict]], sounds: list, lang: str) -> list[list[dict]]:
        from mlx_whisper.tokenizer import get_tokenizer
        mx = self.mx
        tk = get_tokenizer(self.model.is_multilingual, num_languages=self.model.num_languages, language=lang, task="transcribe")
        every = [[t for s in segments if s["seek"] == 0 for t in s["tokens"] if t < tk.eot] for segments in clips]     # the first 30 seconds: a line is shorter
        ask = [i for i, tokens in enumerate(every) if tokens and sounds[i] is not None]
        if not ask:
            return [[] for _ in clips]
        told = self.tokens(lang)[-(self.model.dims.n_text_ctx // 2 - 1):]            # as the model saw them when it wrote the words
        start, longest = ([tk.sot_prev, *told] if told else []) + list(tk.sot_sequence_including_notimestamps), max(len(every[i]) for i in ask)
        # what stands behind the end of a shorter line changes nothing before it: the model only looks back
        logits = self.model.logits(mx.array([start + every[i] + [tk.eot] * (longest - len(every[i])) for i in ask]), mx.concatenate([sounds[i] for i in ask])).astype(mx.float32)
        p = mx.softmax(logits[:, len(start) - 1: -1], axis=-1)
        chances = mx.concatenate([p[k, mx.arange(len(every[i])), mx.array(every[i])] for k, i in enumerate(ask)]).tolist()
        out: list[list[dict]] = [[] for _ in clips]
        for i in ask:
            chance, chances, at = chances[: len(every[i])], chances[len(every[i]):], 0
            for text, toks in zip(*tk.split_to_word_tokens(every[i])):
                low, at = min(chance[at: at + len(toks)], default=0.0), at + len(toks)
                if re.search(r"\w", text):
                    out[i].append({"text": text.strip(), "conf": round(low, 3)})
        return out


def the_names(names: list[dict], lang: str) -> str:
    """The prompt of the product: every way a name is written, those in the letters of the line first."""
    latin = lambda text: not any("\u0600" <= c <= "\u06ff" for c in text)
    out, letters = [], 0
    for form in sorted((form for name in names for form in name["forms"]), key=lambda form: latin(form) != (lang == "en")):
        if len(out) < MOST_NAMES and form not in out and letters + len(form) <= MOST_LETTERS:
            out.append(form)
            letters += len(form)
    return ", ".join(out) + "."


@lru_cache(maxsize=1)
def side_by_side():
    """The package's DecodingTask at temperature 0, step for step the same. Only the rule for the time marks reads its last two pieces on the chip, so
    that the program need not wait for them. (In the package's own rule the part "times never go back" has no effect: it compares a place in the line with
    the number of a mark. It is left out here, so that the words stay the same.)"""
    import mlx.core as mx
    from mlx_whisper import decoding as d

    class Times(d.LogitFilter):
        def __init__(self, old, vocab: int):
            tk, ids = old.tokenizer, mx.arange(vocab)
            self.begin, self.tb = old.sample_begin, tk.timestamp_begin
            self.text, self.time, self.below = ids < tk.eot, ids >= self.tb, ids < self.tb
            never = ids == tk.no_timestamps if tk.no_timestamps is not None else mx.zeros(vocab, dtype=mx.bool_)
            last = self.tb + old.max_initial_timestamp_index if old.max_initial_timestamp_index is not None else vocab
            self.any, self.first = mx.where(never, -mx.inf, 0.0)[None], mx.where(never | self.below | (ids > last), -mx.inf, 0.0)[None]

        def apply(self, logits, tokens):
            said = tokens.shape[1] - self.begin
            if said == 0:
                mask = self.first
            else:
                last = tokens[:, -1:] >= self.tb
                before = tokens[:, -2:-1] >= self.tb if said > 1 else mx.ones_like(last)
                mask = mx.where((last & before & self.time) | (last & ~before & self.text), -mx.inf, self.any)
            chance = logits - mx.logsumexp(logits, axis=-1, keepdims=True)
            times, best = chance[:, self.tb:].logsumexp(axis=-1, keepdims=True), chance[:, : self.tb].max(axis=-1, keepdims=True)
            return logits + mx.where((times > best) & self.below, -mx.inf, mask)

    class SideBySide(d.DecodingTask):
        def __init__(self, model, options):
            super().__init__(model, options)
            self.logit_filters = [Times(f, model.dims.n_vocab) if isinstance(f, d.ApplyTimestampRules) else f for f in self.logit_filters]

        def _main_loop(self, audio_features, tokens):
            total, ask, silent = mx.zeros(tokens.shape[0]), tokens, None
            for step in range(self.sample_len):
                if step and tokens.shape[-1] > self.n_ctx:
                    break
                every = self.inference.logits(ask, audio_features)
                if step == 0:
                    silent = mx.softmax(every[:, self.sot_index], axis=-1)[:, self.tokenizer.no_speech]
                logits = every[:, -1]
                for f in self.logit_filters:
                    logits = f.apply(logits, tokens)
                tokens, done, total = self.decoder.update(tokens, logits, total)
                ask = tokens[:, -1:]
                if step % 8 == 7:
                    mx.eval(tokens, total, silent, done)
                    if done.item():
                        break
            return tokens, total, silent
    return SideBySide


def serve(ear, out=sys.stdout, lines=sys.stdin) -> None:
    say = lambda o: print(json.dumps(o, ensure_ascii=False), file=out, flush=True)
    say({"ready": True, "engine": ear.name, "family": ear.family, "langs": ["ar", "ur", "en"], "settings": ear.settings})

    def one(ask: dict) -> dict:
        try:
            return ear.hear(Path(ask["wav"]), ask["lang"])
        except Exception as e:  # noqa: BLE001  one bad clip never stops the others; the reason never holds words
            return {"error": type(e).__name__}
    asked: list[dict] = []
    for line in lines:
        if not line.strip():
            continue
        asked.append(json.loads(line))
        if asked[-1].get("more"):
            continue
        for lang, some in groupby(asked, key=lambda a: a["lang"]):
            t0, some, got = time.perf_counter(), list(some), []
            if len(some) > 1:
                try:
                    got = ear.hear_together([Path(a["wav"]) for a in some], lang)
                except Exception:  # noqa: BLE001  then each for itself, so that one bad clip never costs the others their answer
                    got = []
            got = got or [one(a) for a in some]
            for a, g in zip(some, got):
                say({"id": a["id"], **g, "ms": round((time.perf_counter() - t0) * 1000 / len(some))})
        asked = []


if __name__ == "__main__":
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--turbo", action="store_true")
    ap.add_argument("--names", action="store_true")
    a = ap.parse_args()
    told = json.loads(Path(os.environ["MADAD_NAMES"]).read_text(encoding="utf-8"))["names"] if a.names else None
    real, sys.stdout = sys.stdout, sys.stderr      # libraries may chatter: only answers go to stdout
    serve(Whisper(a.turbo, told), real)
