#!/usr/bin/env python3
"""Accuracy check for the desktop upload format (STO-E): the same speech transcribed from lossless FLAC (the format
before) and from the app's Ogg Opus at several bitrates, scored against human references (WER and CER).

Samples (nothing is recorded, nothing leaves this computer except the download of the public set):
  - FLEURS sentences (Google, CC BY 4.0) in Urdu (ur_pk, test split) and English (en_us, validation split), 16 kHz,
    with their human transcriptions, fetched once into <work>/cache;
  - calls: an Urdu sentence on the left (Me) and an English one on the right (Client), encoded as one stereo file and
    split again as the server does, so each side is scored on its own;
  - optionally private fixtures (--fixture file.opus|wav ...): a reference beside the file (file.txt) is used when there
    is one; otherwise the fixture is scored against its own lossless transcript (how much the words change).

Every condition goes through the same steps as on the server: decoded with ffmpeg to 16 kHz mono (one channel at a
time for a call), then transcribed by the same model with the same settings (faster-whisper, beam 5 with timestamps,
language set).

Usage:
  cargo build --release --example encode_upload   (in desktop/src-tauri)
  uv venv -p 3.12 .venv && uv pip install -p .venv/bin/python faster-whisper
  .venv/bin/python tools/audio-eval/eval.py --encoder <target>/release/examples/encode_upload --work /tmp/audio-eval \
      [--count 12] [--bitrates 16000,24000,32000] [--model large-v3-turbo] [--fixture path ...] \
      [--device mps --compute-type float16]
"""

from __future__ import annotations

import argparse
import json
import os
import re
import subprocess
import sys
import unicodedata
import urllib.request
import wave
from pathlib import Path

ROWS = "https://datasets-server.huggingface.co/rows?dataset=google/fleurs&config={config}&split={split}&offset={offset}&length={length}"


def run(*args: str) -> None:
    subprocess.run(args, check=True, stdout=subprocess.DEVNULL, stderr=subprocess.PIPE)


def fetch_fleurs(config: str, split: str, count: int, cache: Path) -> list[dict]:
    folder = cache / f"{config}-{split}"
    folder.mkdir(parents=True, exist_ok=True)
    index = folder / "rows.json"
    if index.exists():
        rows = json.loads(index.read_text())
    else:
        with urllib.request.urlopen(ROWS.format(config=config, split=split, offset=0, length=min(count, 100)), timeout=60) as r:
            data = json.load(r)
        rows = []
        for item in data["rows"][:count]:
            row = item["row"]
            wav = folder / f"{row['id']}.wav"
            with urllib.request.urlopen(row["audio"][0]["src"], timeout=120) as r:
                raw = r.read()
            tmp = folder / f"{row['id']}.src.wav"
            tmp.write_bytes(raw)
            run("ffmpeg", "-y", "-v", "error", "-i", str(tmp), "-ac", "1", "-ar", "16000", "-c:a", "pcm_s16le", str(wav))
            tmp.unlink()
            rows.append({"id": row["id"], "wav": str(wav), "text": row["transcription"]})
        index.write_text(json.dumps(rows, ensure_ascii=False, indent=1))
    return rows[:count]


def seconds(wav: Path) -> float:
    with wave.open(str(wav)) as w:
        return w.getnframes() / w.getframerate()


def to_mono16k(src: Path, dst: Path, channel: int | None = None) -> Path:
    """Decodes as the server's AudioPrep does: one channel (or the whole file) to 16 kHz mono PCM."""
    af = ["-af", f"pan=mono|c0=c{channel}"] if channel is not None else ["-ac", "1"]
    run("ffmpeg", "-y", "-v", "error", "-i", str(src), *af, "-ar", "16000", "-c:a", "pcm_s16le", str(dst))
    return dst


def encode(kind: str, wavs: list[Path], out: Path, encoder: str) -> Path:
    if kind == "flac":
        if len(wavs) == 1:
            run("ffmpeg", "-y", "-v", "error", "-i", str(wavs[0]), "-c:a", "flac", str(out))
        else:
            # The shorter side padded with silence to the longer one, as the recorder writes a call.
            length = max(seconds(w) for w in wavs)
            run("ffmpeg", "-y", "-v", "error", "-i", str(wavs[0]), "-i", str(wavs[1]), "-filter_complex",
                f"[0:a]apad=whole_dur={length}[l];[1:a]apad=whole_dur={length}[r];[l][r]join=inputs=2:channel_layout=stereo[a]",
                "-map", "[a]", "-c:a", "flac", str(out))
        return out
    bits = kind.removeprefix("opus")
    run(encoder, str(out), bits, *map(str, wavs))
    return out


DIACRITICS = re.compile("[ً-ٰٟۖ-ۭ]")


def words(text: str) -> list[str]:
    text = unicodedata.normalize("NFKC", text).lower()
    text = DIACRITICS.sub("", text)
    text = text.replace("ي", "ی").replace("ى", "ی").replace("ك", "ک").replace("ە", "ہ").replace("‌", "")
    text = "".join(" " if unicodedata.category(c)[0] in "PS" else c for c in text)
    return text.split()


def distance(a: list, b: list) -> int:
    prev = list(range(len(b) + 1))
    for i, x in enumerate(a, 1):
        cur = [i]
        for j, y in enumerate(b, 1):
            cur.append(min(prev[j] + 1, cur[j - 1] + 1, prev[j - 1] + (x != y)))
        prev = cur
    return prev[-1]


class Score:
    def __init__(self) -> None:
        self.word_edits = self.words = self.char_edits = self.chars = 0

    def add(self, reference: str, hypothesis: str) -> None:
        ref, hyp = words(reference), words(hypothesis)
        self.word_edits += distance(ref, hyp)
        self.words += len(ref)
        rc, hc = list("".join(ref)), list("".join(hyp))
        self.char_edits += distance(rc, hc)
        self.chars += len(rc)

    def wer(self) -> float:
        return 100.0 * self.word_edits / max(1, self.words)

    def cer(self) -> float:
        return 100.0 * self.char_edits / max(1, self.chars)


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--encoder", required=True)
    parser.add_argument("--work", required=True)
    parser.add_argument("--count", type=int, default=12)
    parser.add_argument("--bitrates", default="16000,24000,32000")
    parser.add_argument("--model", default="large-v3-turbo")
    parser.add_argument("--fixture", action="append", default=[])
    parser.add_argument("--device", default="cpu", help="cpu, or mps on Apple silicon (much faster, but experimental: it once heard a note as music, so check an odd line on cpu)")
    parser.add_argument("--compute-type", default="int8", help="int8 on cpu, float16 on mps")
    args = parser.parse_args()

    from faster_whisper import WhisperModel  # imported here so --help works without it

    work = Path(args.work)
    (work / "out").mkdir(parents=True, exist_ok=True)
    model = WhisperModel(args.model, device=args.device, compute_type=args.compute_type)

    def transcribe(wav: Path, language: str | None) -> str:
        import numpy as np  # comes with faster-whisper

        # Handed over as samples: the server already decoded the file (to_mono16k), so nothing decodes it again here.
        with wave.open(str(wav)) as w:
            samples = np.frombuffer(w.readframes(w.getnframes()), dtype=np.int16).astype(np.float32) / 32768.0
        # Beam search with timestamps, as Whisper is normally run: without timestamps it stops early on longer notes.
        segments, _ = model.transcribe(samples, language=language, beam_size=5, temperature=0.0,
                                       condition_on_previous_text=False, vad_filter=False)
        return " ".join(s.text.strip() for s in segments)

    conditions = ["flac"] + [f"opus{b}" for b in args.bitrates.split(",")]
    # English from the validation split: the service will not page the en_us test split (its row groups are too big).
    sets = {"ur": fetch_fleurs("ur_pk", "test", args.count, work / "cache"), "en": fetch_fleurs("en_us", "validation", args.count, work / "cache")}
    results: dict[tuple[str, str], Score] = {}
    sizes: dict[tuple[str, str], list[float]] = {}

    def record(key: tuple[str, str], reference: str, hypothesis: str, size: int | None = None, length: float | None = None) -> None:
        results.setdefault(key, Score()).add(reference, hypothesis)
        if size is not None and length:
            sizes.setdefault(key, []).append(size * 3600 / length / 1024 / 1024)

    for language, rows in sets.items():
        for row in rows:
            wav = Path(row["wav"])
            for kind in conditions:
                file = encode(kind, [wav], work / "out" / f"{language}-{row['id']}.{kind}.{'flac' if kind == 'flac' else 'ogg'}", args.encoder)
                text = transcribe(to_mono16k(file, work / "out" / "decoded.wav"), language)
                record((f"{language} voice note (mono)", kind), row["text"], text, file.stat().st_size, seconds(wav))

    # Calls: Urdu on the left (Me), English on the right (Client), one stereo file, each side scored on its own.
    for ur, en in zip(sets["ur"], sets["en"]):
        left, right = Path(ur["wav"]), Path(en["wav"])
        length = max(seconds(left), seconds(right))
        for kind in conditions:
            file = encode(kind, [left, right], work / "out" / f"call-{ur['id']}-{en['id']}.{kind}.{'flac' if kind == 'flac' else 'ogg'}", args.encoder)
            me = transcribe(to_mono16k(file, work / "out" / "me.wav", 0), "ur")
            client = transcribe(to_mono16k(file, work / "out" / "client.wav", 1), "en")
            record(("call, Me (ur, left)", kind), ur["text"], me, file.stat().st_size, length)
            record(("call, Client (en, right)", kind), en["text"], client)

    for fixture in map(Path, args.fixture):
        wav = to_mono16k(fixture, work / "out" / f"{fixture.stem}.src.wav")
        note = fixture.with_suffix(".txt")
        texts = {}
        for kind in conditions:
            file = encode(kind, [wav], work / "out" / f"{fixture.stem}.{kind}.{'flac' if kind == 'flac' else 'ogg'}", args.encoder)
            texts[kind] = transcribe(to_mono16k(file, work / "out" / "decoded.wav"), "ur")
            print(f"[{fixture.name} {kind}] {texts[kind]}", file=sys.stderr)
        reference = note.read_text() if note.exists() else texts["flac"]
        label = f"{fixture.name} ({'reference' if note.exists() else 'vs its own lossless transcript'})"
        for kind in conditions:
            record((label, kind), reference, texts[kind], (work / "out" / f"{fixture.stem}.{kind}.{'flac' if kind == 'flac' else 'ogg'}").stat().st_size, seconds(wav))

    print(f"\nModel {args.model} (beam 5), {args.count} FLEURS sentences per language; WER/CER in %, size in MB per hour.\n")
    print("| Set | Format | WER | CER | MB/hour |")
    print("|---|---|---:|---:|---:|")
    for (label, kind), score in results.items():
        size = sizes.get((label, kind))
        mb = f"{sum(size) / len(size):.1f}" if size else ""
        print(f"| {label} | {kind} | {score.wer():.1f} | {score.cer():.1f} | {mb} |")
    return 0


if __name__ == "__main__":
    sys.exit(main())
