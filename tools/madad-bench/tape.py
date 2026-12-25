"""A call tape: the sentences of one voice, one after the other with pauses, as the other side of a call. The app hears a call, not single
clips: it cuts a line out of it with 0.3 s on both sides, and listens again to a longer piece in which the neighbours' words stand too.
Where every sentence starts and ends is known, so what the app shows can be laid beside what was said. The same every run."""
from __future__ import annotations

import json
from pathlib import Path

import numpy as np

from common import SOUND, finished
from degrade import NOISE, SNR_DB, active_power, load, loss2, phone, save, seed, whatsapp

RATE = 16                       # samples in one millisecond
EDGE_MS, LONGER_MS = 300, 1500  # what the app adds to a line on both sides, and what listening again adds on top
SOUNDS = ("clean", "phone", "whatsapp", "street", "office", "loss2")


def speech_bounds(x: np.ndarray) -> tuple[int, int]:
    """First and last sample of the speech: 10 ms pieces louder than 1/1000 of the clip's loudest one, with 20 ms around them."""
    n = len(x) // 160
    if n == 0:
        return 0, len(x)
    e = (x[: n * 160].reshape(-1, 160) ** 2).mean(axis=1)
    loud = np.nonzero(e > e.max() * 1e-3)[0]
    if e.max() == 0 or len(loud) == 0:
        return 0, len(x)
    return max(0, (int(loud[0]) - 2) * 160), min(len(x), (int(loud[-1]) + 3) * 160)


def spoken(clip: Path) -> np.ndarray:
    """A clip as it stands on a tape: only its speech, in whole milliseconds, and never so loud that a whole tape is turned down for it."""
    x = load(clip)
    a, b = speech_bounds(x)
    x = x[a: a + (b - a) // RATE * RATE]
    peak = np.abs(x).max() if len(x) else 0
    return np.trunc(x * (32000 / peak)) if peak > 32000 else x


def alone(clip: Path) -> np.ndarray:
    """The same clip as the app cuts it out of the tape. Every pause is longer than the edge, so no neighbour is in it."""
    edge = np.zeros(EDGE_MS * RATE)
    return np.concatenate([edge, spoken(clip), edge])


def clean_tape(rows: list[dict], family: str, voice: str) -> tuple[np.ndarray, list[dict]]:
    order = sorted(rows, key=lambda r: seed("tape", family, voice, r["id"]))
    parts, lines, at = [np.zeros(1000 * RATE)], [], 1000 * RATE
    for r in order:
        x = spoken(SOUND / "clean" / family / voice / f"{r['id']}.wav")
        pause = (500 + seed("pause", family, voice, r["id"]) % 900) * RATE
        lines.append({"clip": r["id"], "set": r["set"], "lang": r["lang"], "start_ms": at // RATE, "end_ms": (at + len(x)) // RATE,
                      "truth": r["text"], "truth_facts": r["facts"]})
        parts += [x, np.zeros(pause)]
        at += len(x) + pause
    parts.append(np.zeros(2000 * RATE))       # room for listening again after the last line
    return np.concatenate(parts), lines


def with_noise(kind: str, x: np.ndarray, name: str) -> np.ndarray:
    n = load(NOISE[kind])
    n = np.roll(n, -(seed(kind, name) % len(n)))
    seg = np.resize(n, len(x))                # a long tape goes round the noise more than once
    return x + np.sqrt(active_power(x) / (10 ** (SNR_DB / 10)) / max(1e-9, float((seg ** 2).mean()))) * seg


def tape(rows: list[dict], family: str, voice: str, lang: str, sound: str) -> tuple[np.ndarray, list[dict]]:
    """The tape's samples and its lines. Made once and kept in the work folder; a changed list of sentences gives a new one."""
    rows = [r for r in rows if r["lang"] == lang and (SOUND / "clean" / family / voice / f"{r['id']}.wav").exists()]
    mark = f"{seed(*sorted(r['id'] + r['text'] for r in rows)):08x}"
    place = SOUND / "tapes" / lang / family / voice
    wav, clean, table = place / f"{sound}-{mark}.wav", place / f"clean-{mark}.wav", place / f"lines-{mark}.json"
    if not table.exists() or not clean.exists():
        x, lines = clean_tape(rows, family, voice)
        with finished(clean) as tmp:
            save(tmp, x)
        with finished(table) as tmp:
            tmp.write_text(json.dumps(lines, ensure_ascii=False), encoding="utf-8")
    if not wav.exists():
        with finished(wav) as tmp:
            if sound in NOISE:
                save(tmp, with_noise(sound, load(clean), f"{lang}/{family}/{voice}"))
            else:
                {"phone": phone, "whatsapp": whatsapp, "loss2": loss2}[sound](clean, tmp)
    return load(wav), json.loads(table.read_text(encoding="utf-8"))


def cut(x: np.ndarray, start_ms: int, end_ms: int, longer: bool = False) -> np.ndarray:
    edge = EDGE_MS + (LONGER_MS if longer else 0)
    return x[max(0, (start_ms - edge) * RATE): max(0, (end_ms + edge) * RATE)]


def voices(lang: str, ids: set[str]) -> list[tuple[str, str]]:
    """Every voice that speaks this language, as (family, voice)."""
    return sorted({(p.parent.parent.name, p.parent.name) for p in (SOUND / "clean").glob("*/*/*.wav") if p.stem in ids and not p.name.startswith(".")})
