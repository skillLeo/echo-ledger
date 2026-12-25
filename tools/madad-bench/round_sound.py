"""The sound of a round: every new sentence once, and the speakers take turns.

    python3 round_sound.py 1 [ar,ur]          makes what is missing in sound/clean/round-001/<kind of talk>/<id>.wav

The voices are processes of their own (voice_supertonic.py, voice_matcha.py), because each needs its own Python. How they are started stands in
voices.json in the work folder: {"supertonic": {"cmd": ["...", "..."], "jobs": 2}, "matcha": {"cmd": [...]}}. Piper is called directly."""
from __future__ import annotations

import hashlib
import json
import os
import subprocess
import sys
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path

import numpy as np

from common import SOUND, WORK
from degrade import load
from speak import piper

TEN = [("supertonic", f"{s}{n}") for n in range(1, 6) for s in "MF"]
CORI, NORTH, MATCHA = ("piper", "en_GB-cori-medium"), ("piper", "en_GB-northern_english_male-medium"), ("matcha", "urdu-matcha-tts")
TURNS = {"ar": TEN, "ar-en": TEN, "ur-en": TEN, "ur": [x for v in TEN for x in (v, MATCHA)], "en": [x for k, v in enumerate(TEN) for x in ((v, (CORI, NORTH)[k // 2 % 2]) if k % 2 else (v,))]}


def talk(row: dict) -> str:
    return row.get("talk") or row.get("mix", row["lang"]).replace("+", "-")


def plan(rows: list[dict], folder: Path) -> list[dict]:
    """Who says what. An Urdu sentence goes to a Hindi voice in Devanagari: spoken, both are the same. whole: English words are spoken in one
    breath with the rest, by the voice of the other language, as people do. (Cut into pieces, the ear lost every second English word.)"""
    count, out = {}, []
    for row in rows:
        t = talk(row)
        turns = TURNS[t.removeprefix("locked-")]
        engine, voice = turns[count.setdefault(t, 0) % len(turns)]
        count[t] += 1
        hindi = engine == "supertonic" and row["lang"] == "ur"
        out.append({"id": row["id"], "engine": engine, "voice": voice, "lang": "hi" if hindi else row["lang"], "text": row["hindi"] if hindi else row["text"], "out": str(folder / t / f"{row['id']}.wav"), "whole": True})
    return out


def speak(cmd: list[str], jobs: list[dict]) -> None:
    """The voice gives back a fingerprint of every text it spoke. A clip whose voice got other words than we wrote down is taken away: nobody
    may be blamed for words that were never said."""
    done = subprocess.run([os.path.expandvars(os.path.expanduser(x)) for x in cmd], input="".join(json.dumps(j, ensure_ascii=False) + "\n" for j in jobs), text=True, encoding="utf-8", capture_output=True)
    said = {a["id"]: a.get("said") for a in map(json.loads, done.stdout.splitlines()) if "id" in a}
    other = [j["id"] for j in jobs if said.get(j["id"]) != hashlib.sha256(j["text"].encode()).hexdigest()[:12]]
    for j in jobs:
        if j["id"] in other:
            Path(j["out"]).unlink(missing_ok=True)
    if done.returncode or other:
        raise RuntimeError(f"{cmd[-2:]}: {len(other)} of {len(jobs)} not spoken as written; {done.stderr[-500:]}")


def wrong(path: Path) -> str | None:
    """A clip nobody could understand: missing, silent, or far too short or long."""
    if not path.exists():
        return "missing"
    x = load(path)
    s, loud = len(x) / 16000, float(np.abs(x).max()) if len(x) else 0.0
    return f"{s:.1f} s long" if not 0.5 < s < 25 else "silent" if loud < 300 else None


def make(number: int, talks: list[str] | None = None) -> list[dict]:
    """talks: only these kinds of talk for now."""
    rows = [json.loads(line) for line in (WORK / f"rounds/{number:03}.jsonl").read_text(encoding="utf-8").splitlines()]
    folder = SOUND / f"clean/round-{number:03}"
    jobs = [j for j in plan(rows, folder) if not talks or Path(j["out"]).parent.name in talks]
    for t in {talk(r) for r in rows}:
        (folder / t).mkdir(parents=True, exist_ok=True)
    todo = [j for j in jobs if not Path(j["out"]).exists()]
    known = json.loads((WORK / "voices.json").read_text(encoding="utf-8"))
    work = []
    for engine in sorted({j["engine"] for j in todo} - {"piper"}):
        mine, n = [j for j in todo if j["engine"] == engine], known[engine].get("jobs", 1)
        work += [(speak, known[engine]["cmd"], mine[k::n]) for k in range(n) if mine[k::n]]
    work += [(piper, j["text"], j["voice"], Path(j["out"])) for j in todo if j["engine"] == "piper"]
    with ThreadPoolExecutor(6) as pool:
        for f in [pool.submit(what, *args) for what, *args in work]:
            f.result()
    (folder / "voices.json").write_text(json.dumps({j["id"]: [j["engine"], j["voice"]] for j in plan(rows, folder)}, indent=1), encoding="utf-8")
    bad = {j["id"]: why for j in jobs if (why := wrong(Path(j["out"])))}
    if bad:
        raise RuntimeError(f"clips that cannot be used: {bad}")
    print(f"round {number}: {len(jobs)} clips, {len(todo)} of them new")
    return jobs


if __name__ == "__main__":
    if len(sys.argv) not in (2, 3):
        sys.exit(__doc__)
    make(int(sys.argv[1]), sys.argv[2].split(",") if len(sys.argv) == 3 else None)
