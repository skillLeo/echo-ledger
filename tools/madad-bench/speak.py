"""Computer voices for layer 1. Each family is a different voice engine. Output: sound/clean/<family>/<voice>/<id>.wav (16 kHz mono).
Licence-checked families only (licences/): espeak-ng (program GPL; its speech is ours to use), Piper voices with a commercial-use
dataset licence (en_GB cori CC BY 4.0, en_GB northern_english_male CC BY-SA 4.0). Not used: macOS voices (personal, non-commercial
use only), Piper ar_JO kareem (no dataset licence), lessac/ryan/hfc/alan (non-commercial or all rights reserved).
    python3 speak.py espeak|piper [--lang ar,ur,en]"""
from __future__ import annotations
import argparse, json, os, subprocess, tempfile
from pathlib import Path
from common import SOUND, WORK

VOICES = {
    "espeak": {"ar": ["ar+m3", "ar+f2"], "ur": ["ur+m3", "ur+f2"], "en": ["en-gb+m3", "en-us+f2"]},
    "piper": {"en": ["en_GB-cori-medium", "en_GB-northern_english_male-medium"]},
}
PIPER_DIR = WORK / "voices/piper"
PIPER = os.environ.get("MADAD_PIPER", "piper")


def to16k(src: Path, dst: Path) -> None:
    dst.parent.mkdir(parents=True, exist_ok=True)
    subprocess.run(["ffmpeg", "-y", "-v", "error", "-i", str(src), "-ac", "1", "-ar", "16000", "-c:a", "pcm_s16le", str(dst)], check=True)


def espeak(text: str, voice: str, dst: Path) -> None:
    with tempfile.NamedTemporaryFile(suffix=".wav") as t:
        subprocess.run(["espeak-ng", "-v", voice, "-s", "150", "-w", t.name, text], check=True)
        to16k(Path(t.name), dst)


def piper(text: str, voice: str, dst: Path) -> None:
    model = PIPER_DIR / f"{voice}.onnx"
    with tempfile.NamedTemporaryFile(suffix=".wav") as t:
        subprocess.run([PIPER, "-m", str(model), "-f", t.name], input=text.encode(), check=True,
                       stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        to16k(Path(t.name), dst)


def main() -> None:
    ap = argparse.ArgumentParser()
    ap.add_argument("family", choices=sorted(VOICES))
    ap.add_argument("--lang", default="ar,ur,en")
    a = ap.parse_args()
    langs = a.lang.split(",")
    rows = [json.loads(x) for x in open(SOUND / "sentences.jsonl", encoding="utf-8")]
    made = 0
    for r in rows:
        if r["lang"] not in langs:
            continue
        for voice in VOICES[a.family].get(r["lang"], []):
            dst = SOUND / "clean" / a.family / voice / f"{r['id']}.wav"
            if dst.exists():
                continue
            (espeak if a.family == "espeak" else piper)(r["text"], voice, dst)
            made += 1
    print(f"{a.family}: {made} new clips")


if __name__ == "__main__":
    main()
