"""Lets a company's voice speak sentences of the bench, for a kind of talk that none of our own voices can speak well: Urdu with English, as in Pakistan.

    OPENAI_API_KEY=... python3 company_voice.py say  <folder> --usd 0.40 [--rounds 007,008 --talk ur-en --count 100]
    python3 company_voice.py say  <folder> --plan                          asks nobody: how many sentences, minutes, dollars
    python3 company_voice.py page <folder> --out page.html                 ten of them for a person who knows how it should sound
    python3 tapes.py <calls> --spoken <folder> --talks ur-en       the calls, as from our own voices

A sentence that has a sound is not asked for again. The model is switched off by its maker on 6 January 2027. It may read a word another way than it is written:
so a fact that every ear hears alike and "wrong" has to be listened to by a person before it counts. And an ear of the same company may know this voice well."""
from __future__ import annotations

import argparse
import base64
import html
import json
import os
import random
import sys
from pathlib import Path

import numpy as np

HERE = Path(__file__).resolve().parent
sys.path[:0] = [p for p in (str(HERE), str(HERE.parent), str(HERE.parent / "match")) if p not in sys.path]
import finished  # noqa: E402
import live  # noqa: E402
import round_sound  # noqa: E402
import tapes  # noqa: E402

URL, MODEL, RATE = "https://api.openai.com", "gpt-4o-mini-tts", 24000
VOICES = ("cedar", "marin", "ash", "coral", "echo", "sage")
HOW = ("You are an Urdu speaker from Karachi, Pakistan, on a phone call about business. Speak natural Pakistani Urdu, not Hindi. Say the English words in it as educated people "
       "in Pakistan say them. Calm, normal speed. Read exactly the words that are written, all of them, and add nothing.")
USD_A_MINUTE, LETTERS_A_SECOND = 0.015, 11          # US$12 for a million tokens of sound, about 1,250 of them in a minute; slow speech, so that the plan is not too low


def rows(rounds: list[str], talk: str, count: int) -> list[dict]:
    """Which sentences: drawn once and for all, before anybody hears them."""
    out = tapes.open_rows(rounds, talk)
    random.Random(f"company voice {talk} {rounds}").shuffle(out)
    return out[:count]


def price(text: str) -> float:
    return len(text) / LETTERS_A_SECOND / 60 * USD_A_MINUTE


def to_16k(x: np.ndarray) -> np.ndarray:
    """Everything above 8,000 Hz falls away, nothing else changes."""
    n = len(x) * 16000 // RATE
    return np.fft.irfft(np.fft.rfft(x)[: n // 2 + 1], n) * n / len(x)


def say(a: argparse.Namespace) -> int:
    a.folder.mkdir(parents=True, exist_ok=True)
    some = rows(a.rounds, a.talk, a.count)
    left = [(k, r) for k, r in enumerate(some) if not (a.folder / f"{r['id']}.wav").exists()]
    print(f"{len(left)} sentences to speak, about {sum(len(r['text']) for _, r in left) / LETTERS_A_SECOND / 60:.1f} minutes, about US${sum(price(r['text']) for _, r in left):.2f}")
    if a.plan:
        return 0
    if a.url != URL and not a.url.startswith("http://127.0.0.1:"):
        raise SystemExit("another address is only for a pretend server on this computer")
    (a.folder / "rows.jsonl").write_text("".join(json.dumps({**r, "wav": f"{r['id']}.wav", "voice": VOICES[k % len(VOICES)]}, ensure_ascii=False) + "\n" for k, r in enumerate(some)), encoding="utf-8")
    head, spent = {"Authorization": f"Bearer {os.environ['OPENAI_API_KEY']}", "Content-Type": "application/json"}, 0.0
    for k, r in left:
        if spent + price(r["text"]) > a.usd:
            print(f"stopped before US${a.usd:.2f} would be spent")
            return 1
        body = {"model": MODEL, "voice": VOICES[k % len(VOICES)], "input": r["text"], "instructions": HOW, "response_format": "pcm"}
        try:
            sound = finished.fetch("POST", f"{a.url}/v1/audio/speech", head, json.dumps(body).encode())
        except live.Failed as why:
            print(f"{r['id']}: {why}", file=sys.stderr)
            return 1
        x = np.frombuffer(sound[: len(sound) // 2 * 2], dtype="<i2").astype(float)
        spent += max(price(r["text"]), len(x) / RATE / 60 * USD_A_MINUTE)
        wav, new = a.folder / f"{r['id']}.wav", a.folder / f"new-{r['id']}.wav"
        if len(x):
            tapes.save(new, to_16k(x))
        if bad := round_sound.wrong(new):
            new.unlink(missing_ok=True)
            print(f"{r['id']}: no good sound, {bad}", file=sys.stderr)
            return 1
        new.rename(wav)
    print(f"{len(left)} spoken, about US${spent:.2f}")
    return 0


PAGE = """<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Does this sound like Pakistan?</title>
<style>
  body {{ margin: 0; background: #fff; color: #1a1a1a; font: 17px/1.5 -apple-system, "Segoe UI", Roboto, sans-serif; }}
  main {{ max-width: 640px; margin: 0 auto; padding: 32px 20px 64px; }}
  h1 {{ font-size: 24px; line-height: 1.25; margin: 0 0 12px; }}
  p {{ margin: 0 0 12px; }}
  ol {{ list-style: none; margin: 28px 0 0; padding: 0; }}
  li {{ border-top: 1px solid #ddd; padding: 18px 0; }}
  .n {{ font-weight: 600; }}
  .t {{ font: 20px/2 "Noto Nastaliq Urdu", "Geeza Pro", serif; margin: 4px 0 10px; }}
  audio {{ width: 100%; }}
</style>
</head>
<body>
<main>
<h1>Does this sound like Pakistan?</h1>
<p>Ten short sentences in Urdu with English words. A computer voice speaks them, and the sentences are invented. Nothing plays until you press play.</p>
<p>Please write back only two things:</p>
<p>1. The numbers that sound like <b>India</b> or like a foreigner.<br>2. The numbers where the voice does not say what is written.</p>
<p>If all ten are good, write "all good".</p>
<ol>
{rows}
</ol>
</main>
</body>
</html>
"""


def page(a: argparse.Namespace) -> int:
    """Ten sounds inside of one file, every voice in it."""
    some = tapes.spoken_rows(a.folder)[:10]
    line = '<li><div class="n">{n}</div><div class="t" dir="rtl" lang="ur">{text}</div><audio controls preload="none" src="data:audio/wav;base64,{sound}"></audio></li>'
    a.out.write_text(PAGE.format(rows="\n".join(line.format(n=n, text=html.escape(r["text"]), sound=base64.b64encode(Path(r["wav"]).read_bytes()).decode()) for n, r in enumerate(some, 1))), encoding="utf-8")
    print(f"{len(some)} sounds in {a.out}")
    return 0 if some else 1


def main(argv: list[str] | None = None) -> int:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("do", choices=["say", "page"])
    ap.add_argument("folder", type=Path)
    ap.add_argument("--rounds", type=lambda s: s.split(","), default=["007", "008"])
    ap.add_argument("--talk", default="ur-en")
    ap.add_argument("--count", type=int, default=100)
    ap.add_argument("--usd", type=float, default=0.0, help="stop before this much is spent")
    ap.add_argument("--plan", action="store_true")
    ap.add_argument("--url", default=URL)
    ap.add_argument("--out", type=Path, default=Path("page.html"))
    a = ap.parse_args(argv)
    return say(a) if a.do == "say" else page(a)


if __name__ == "__main__":
    sys.exit(main())
