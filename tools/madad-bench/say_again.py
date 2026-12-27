"""The Urdu sentences of a round once more, spoken by the two voices that Microsoft lists for Urdu (Pakistan), as a round of its own.

    python3 say_again.py make 7,8 [--locked]                       round 7 becomes round 107, round 8 becomes 108: the same sentences, what matters most first
    python3 say_again.py speak 107,108 --plan                      asks nobody: how many sentences, letters, minutes, dollars
    AZURE_SPEECH_KEY=... python3 say_again.py speak 107,108 --region southeastasia --usd 1.00 [--a-minute 20]

After that a round is heard and counted like every other one. Nothing is spoken twice: a stopped run goes on where it stopped.
The order: prices; numbers, per cents and codes; dates; "not"; times; names; the rest. In each of them first the sentences that only the Hindi reader
has spoken (by_voice.py). A run that ends early has said the most important ones.
Prices read on 27 December 2026 (prices.azure.com, "S1 Neural Text To Speech Characters"): US$15 for a million letters; the free tier has half a million
a month and takes 20 requests a minute. --usd counts as if every letter were paid.
A computer voice, also one from Pakistan, is easier than a person: good for finding mistakes, never a claim. Sentences of locked frames are only
taken with --locked, and never shown."""
from __future__ import annotations

import argparse
import http.client
import io
import json
import os
import sys
import tempfile
import time
import urllib.error
import urllib.request
import wave
from pathlib import Path
from xml.sax.saxutils import escape

from by_voice import HINDI, who

VOICES = ("ur-PK-UzmaNeural", "ur-PK-AsadNeural")
ORDER = (("amount",), ("number", "percent", "code"), ("date", "weekday", "month", "day"), ("not",), ("time", "duration", "per"), ("name", "new name"))
USD, RATE, NEW, SECONDS_A_LETTER = 15 / 1_000_000, 24000, 100, 0.073        # its page lists no 16 kHz with a head; seconds: from the sound of rounds 7 and 8


def matters(row: dict) -> tuple:
    kinds = {f[0] for f in row["facts"]}
    return next((i for i, some in enumerate(ORDER) if kinds & set(some)), len(ORDER)), who(row["id"]) != HINDI, row["id"]


def make(number: int, locked: bool) -> list[dict]:
    from common import WORK
    rows = [r for r in map(json.loads, (WORK / f"rounds/{number:03}.jsonl").read_text(encoding="utf-8").splitlines()) if r["lang"] == "ur" and (locked or not r["talk"].startswith("locked"))]
    new = number + NEW
    out = [{**r, "id": r["id"].replace(f"N{number:03}-", f"N{new:03}-", 1), "set": f"round-{new:03}"} for r in sorted(rows, key=matters)]
    (WORK / f"rounds/{new:03}.jsonl").write_text("".join(json.dumps(r, ensure_ascii=False) + "\n" for r in out), encoding="utf-8")
    names = WORK / f"rounds/{number:03}.names"
    if names.exists():
        (WORK / f"rounds/{new:03}.names").write_text(names.read_text(encoding="utf-8"), encoding="utf-8")
    return out


def jobs(number: int) -> list[dict]:
    """Woman and man take turns."""
    from common import SOUND, WORK
    rows = [json.loads(x) for x in (WORK / f"rounds/{number:03}.jsonl").read_text(encoding="utf-8").splitlines()]
    return [{"id": r["id"], "text": r["text"], "voice": VOICES[k % 2], "out": SOUND / f"clean/round-{number:03}" / r["talk"] / f"{r['id']}.wav"} for k, r in enumerate(rows)]


def ask(base: str, key: str, job: dict, nap: float = 5) -> bytes:
    text = f"<speak version='1.0' xml:lang='ur-PK'><voice name='{job['voice']}'>{escape(job['text'])}</voice></speak>"
    r = urllib.request.Request(f"{base}/cognitiveservices/v1", method="POST", data=text.encode(), headers={
        "Ocp-Apim-Subscription-Key": key, "Content-Type": "application/ssml+xml", "X-Microsoft-OutputFormat": f"riff-{RATE // 1000}khz-16bit-mono-pcm", "User-Agent": "bench"})
    for more in range(5, -1, -1):
        try:
            with urllib.request.urlopen(r, timeout=60) as got:
                return got.read()
        except urllib.error.HTTPError as e:                     # the company's own words may quote what we sent
            if e.code not in (429, 500, 502, 503) or not more:
                raise SystemExit({401: "the key is refused, or it belongs to another region", 403: "the key may not speak", 429: "too many requests"}.get(e.code, f"refused, {e.code}")) from None
            time.sleep(float(e.headers.get("Retry-After") or 0) or nap)
        except (OSError, http.client.HTTPException):
            if not more:
                raise SystemExit("no connection") from None
            time.sleep(nap)
    raise AssertionError


def good(sound: bytes) -> bool:
    try:
        with wave.open(io.BytesIO(sound)) as w:
            return (w.getframerate(), w.getnchannels(), w.getsampwidth()) == (RATE, 1, 2) and len(w.readframes(10 ** 9)) > RATE        # half a second
    except (wave.Error, EOFError):
        return False


def speak(numbers: list[int], base: str, key: str, usd: float, a_minute: float, nap: float = 5) -> int:
    from common import SOUND
    from speak import to16k
    spent, said, left = 0.0, 0, 0
    for number in numbers:
        mine = jobs(number)
        (SOUND / f"clean/round-{number:03}").mkdir(parents=True, exist_ok=True)
        (SOUND / f"clean/round-{number:03}/voices.json").write_text(json.dumps({j["id"]: ["azure", j["voice"]] for j in mine}, indent=1), encoding="utf-8")
        for j in mine:
            if j["out"].exists():
                continue
            if spent + len(j["text"]) * USD > usd:
                left += 1
                continue
            begin = time.monotonic()
            sound = ask(base, key, j, nap)
            spent += len(j["text"]) * USD
            if not good(sound):
                raise SystemExit(f"{j['id']}: what came is no sound")
            with tempfile.NamedTemporaryFile(suffix=".wav") as t:
                t.write(sound)
                t.flush()
                to16k(Path(t.name), j["out"])
            said += 1
            time.sleep(max(0.0, 60 / a_minute - (time.monotonic() - begin)))
    print(f"{said} sentences spoken, US${spent:.2f} at most" + (f", {left} left: --usd is too small" if left else ""))
    return 4 if left else 0


def main(argv: list[str] | None = None) -> int:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("do", choices=["make", "speak"])
    ap.add_argument("rounds", type=lambda s: [int(x) for x in s.split(",")])
    ap.add_argument("--locked", action="store_true")
    ap.add_argument("--plan", action="store_true")
    ap.add_argument("--region", default="southeastasia")
    ap.add_argument("--usd", type=float)
    ap.add_argument("--a-minute", type=float, default=20)
    a = ap.parse_args(argv)
    if a.do == "make":
        for n in a.rounds:
            if not 0 < n < NEW:
                ap.error("make takes the old number, 7 and not 107")
            rows = make(n, a.locked)
            print(f"round {n + NEW}: {len(rows)} sentences, {sum(len([f for f in r['facts'] if f[0] not in ('name', 'new name')]) for r in rows)} facts without names")
        return 0
    if any(n <= NEW for n in a.rounds):
        ap.error("speak takes the new number, 107 and not 7: nobody's sound is written over")
    if a.plan:
        todo = [j for n in a.rounds for j in jobs(n) if not j["out"].exists()]
        letters = sum(len(j["text"]) for j in todo)
        print(f"{len(todo)} sentences, {letters} letters, about {letters * SECONDS_A_LETTER / 60:.0f} minutes of sound, US${letters * USD:.2f} at most, {len(todo) / a.a_minute:.0f} minutes at {a.a_minute:g} a minute")
        return 0
    key = os.environ.get("AZURE_SPEECH_KEY", "").strip()
    if not key or a.usd is None:
        ap.error("speak needs AZURE_SPEECH_KEY in the environment and --usd")
    return speak(a.rounds, f"https://{a.region}.tts.speech.microsoft.com", key, a.usd, a.a_minute)


if __name__ == "__main__":
    sys.exit(main())
