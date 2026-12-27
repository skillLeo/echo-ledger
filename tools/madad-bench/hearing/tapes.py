"""The sound that every live engine hears: calls made of the open sentences of the bench's rounds, one after the other with pauses, as somebody
speaks. An engine gets a whole call in one stream, never one stream for each sentence: that is how it works in the app, and an account may open only
a few streams a minute.

    python3 tapes.py <folder> [--rounds 005,006] [--each 22] [--talks ar,ur,en,ur-en,ar-en]

One call has one kind of talk and one sound, and the sounds take turns: clean, phone (8 kHz, G.711), street (noise at 10 dB, also in the pauses),
overlap (a second voice, 6 dB lower, over the last three quarters of every sentence). Every sentence is said once, so 350 sentences are 350 different
ones. Beside each call stands what was said and when. Locked sentences are never taken. The same command makes the same calls."""
from __future__ import annotations

import argparse
import json
import random
import sys
from pathlib import Path

import numpy as np

HERE = Path(__file__).resolve().parent
sys.path[:0] = [p for p in (str(HERE), str(HERE.parent), str(HERE.parent / "match")) if p not in sys.path]
from common import SOUND, finished, sentences  # noqa: E402
from degrade import OVERLAP_DB, active_power, load, phone, save  # noqa: E402
from tape import spoken, with_noise  # noqa: E402

RATE = 16                                       # samples in a millisecond
TALKS = ("ar", "ur", "en", "ur-en", "ar-en")
SOUNDS = ("clean", "phone", "street", "overlap")
PAUSE_MS = (1300, 2100)                         # long enough to know which word belongs to which sentence
BEFORE_MS, AFTER_MS = 1000, 3000


def two_at_once(x: np.ndarray, other: np.ndarray) -> np.ndarray:
    """As degrade.overlap does it with files."""
    at = len(x) // 4
    y = other[: len(x) - at]
    gain = np.sqrt(active_power(x) / max(1e-9, active_power(y)) * 10 ** (OVERLAP_DB / 10))
    out = x.astype(float)
    out[at: at + len(y)] += gain * y
    return out


def open_rows(rounds: list[str], talk: str, voice: str = "") -> list[dict]:
    """The sentences of this kind of talk that have a voice, each text once. voice: only those that this one speaks. Urdu needs it: "supertonic" reads Urdu
    from Hindi letters, as somebody from India would; "matcha" is a computer voice that learned from Urdu."""
    out, seen = [], set()
    for name in rounds:
        who = json.loads((SOUND / f"clean/round-{name}/voices.json").read_text(encoding="utf-8")) if voice else {}
        for r in sentences(f"round-{name}"):
            wav = SOUND / f"clean/round-{name}/{talk}/{r['id']}.wav"
            if voice and who.get(r["id"], [""])[0] != voice:
                continue
            if "locked" in r["id"] or r["talk"] != talk or r["text"] in seen or not wav.exists():
                continue
            seen.add(r["text"])
            out.append({**r, "wav": str(wav)})
    return out


def spoken_rows(folder: Path) -> list[dict]:
    """Sentences that another voice said: rows.jsonl with id, lang, talk, text, facts, words and wav (a file beside it, 16,000 Hz). One without a sound is left out."""
    some = [json.loads(line) for line in (folder / "rows.jsonl").read_text(encoding="utf-8").splitlines()]
    return [{**r, "wav": str(folder / r["wav"])} for r in some if (folder / r["wav"]).exists()]


def one_call(rows: list[dict], everyone: list[dict], sound: str, dice: random.Random) -> tuple[np.ndarray, list[dict]]:
    parts, lines, at = [np.zeros(BEFORE_MS * RATE)], [], BEFORE_MS
    for r in rows:
        x = spoken(Path(r["wav"]))
        if sound == "overlap":
            x = two_at_once(x, spoken(Path(dice.choice([o for o in everyone if o["id"] != r["id"]])["wav"])))
        pause, ms = dice.randint(*PAUSE_MS), len(x) // RATE
        lines.append({"id": r["id"], "lang": r["lang"], "start_ms": at, "end_ms": at + ms, "text": r["text"], "facts": r["facts"], "words": r.get("words")})
        parts += [x, np.zeros(pause * RATE)]
        at += ms + pause
    return np.concatenate([*parts, np.zeros(AFTER_MS * RATE)]), lines


def make(folder: Path, rounds: list[str], talks: list[str], each: int, sounds: tuple[str, ...] = SOUNDS, most: int = 0, voice: str = "", from_: Path | None = None) -> list[dict]:
    out = []
    for talk in talks:
        rows, dice = [r for r in spoken_rows(from_) if r["talk"] == talk] if from_ else open_rows(rounds, talk, voice), random.Random(f"{talk} {rounds}")
        dice.shuffle(rows)
        for k in range(0, len(rows), each):
            n, sound = k // each, sounds[k // each % len(sounds)]
            if most and n >= most:
                break
            name = f"{talk}-{n:02}-{sound}"
            wav, about = folder / f"{name}.wav", folder / f"{name}.json"
            x, lines = one_call(rows[k: k + each], rows, sound, dice)
            if not about.exists():
                if sound == "street":
                    x = with_noise("street", x, name)
                with finished(wav) as tmp:
                    if sound == "phone":
                        clean = tmp.with_name("before-" + tmp.name)
                        save(clean, x)
                        phone(clean, tmp)
                        clean.unlink()
                    else:
                        save(tmp, x)
                about.write_text(json.dumps({"call": name, "talk": talk, "sound": sound, "ms": len(load(wav)) // RATE, "rounds": rounds, "lines": lines}, ensure_ascii=False, indent=1), encoding="utf-8")
            out.append(json.loads(about.read_text(encoding="utf-8")))
    return out


def main(argv: list[str] | None = None) -> int:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("folder", type=Path)
    split = lambda s: s.split(",")
    ap.add_argument("--rounds", type=split, default=["005", "006"])
    ap.add_argument("--talks", type=split, default=list(TALKS))
    ap.add_argument("--each", type=int, default=22, help="sentences in one call")
    ap.add_argument("--sounds", type=split, default=list(SOUNDS))
    ap.add_argument("--most", type=int, default=0, help="only so many calls of each kind of talk")
    ap.add_argument("--voice", default="", help="only sentences that this voice speaks: matcha for Urdu")
    ap.add_argument("--spoken", type=Path, help="a folder with rows.jsonl and the sounds of another voice, in place of the rounds")
    a = ap.parse_args(argv)
    a.folder.mkdir(parents=True, exist_ok=True)
    calls = make(a.folder, a.rounds, a.talks, a.each, tuple(a.sounds), a.most, a.voice, a.spoken)
    for talk in a.talks:
        mine = [c for c in calls if c["talk"] == talk]
        print(f"{talk}: {len(mine)} calls, {sum(len(c['lines']) for c in mine)} sentences, {sum(len(l['facts']) for c in mine for l in c['lines'])} facts, {sum(c['ms'] for c in mine) / 60000:.1f} minutes")
    print(f"all: {sum(c['ms'] for c in calls) / 60000:.1f} minutes")
    return 0


if __name__ == "__main__":
    sys.exit(main())
