"""Sentences of FLEURS, read aloud by native speakers, as sound for the bench: one voice after the other for tapes.py, and whole calls with two sides.

    python3 -IB fleurs.py spoken <fleurs> <folder> --lang ur --about about.json [--parts test,dev] [--most 240]     rows.jsonl and sounds for tapes.py --spoken
    python3 -IB fleurs.py auto   <fleurs> <folder> --about about.json --kinds ur,ar,en,sides,changes                5 calls of each kind, two files each: nobody named a language

<fleurs> is a folder with ur_pk/test.tsv, ur_pk/test/test.tar.gz and so on, as they come from huggingface.co/datasets/google/fleurs (Google, CC BY 4.0: name the
source wherever a number is shown). Nothing is unpacked: only sounds that a .tsv names are read out of an archive, as numbers. No sound and no sentence goes into git.

It is calm read speech from encyclopedias and news, and the engines may have learned from it. So it compares engines and proves nothing about a call.
It names no reader, only "female" or "male". "The same person" in a call is therefore only the same gender and the same loudness.

about.json is written by hand, before an engine is heard:  {"leave": {"ur": {"1846": "why"}}, "text": {"ur": {"1930": [["wrong", "right"]]}}, "not a fact": {"ur": {"1999": ["words"]}},
"fact": {"ur": {"1930": [["number", 6, null, "words"]]}}, "names": {"ur": {"1722": [["Cuomo", "one way", "another way"]]}}}

The rules for the text stand in FLEURS.md. They only touch how something is written, never what was said."""
from __future__ import annotations

import argparse
import json
import random
import re
import struct
import sys
import tarfile
from concurrent.futures import ThreadPoolExecutor
from itertools import zip_longest
from pathlib import Path

import numpy as np

HERE = Path(__file__).resolve().parent
sys.path[:0] = [p for p in (str(HERE), str(HERE.parent)) if p not in sys.path]
from common import finished, key_facts  # noqa: E402
from counting import letters  # noqa: E402
from degrade import active_power, load, phone, save  # noqa: E402
from tape import speech_bounds  # noqa: E402

CODES = {"ur": "ur_pk", "ar": "ar_eg", "en": "en_us"}
CALLS = ("ur", "ar", "en", "sides", "changes")
SOURCE = "FLEURS, Google, CC BY 4.0"
KINDS = ("amount", "number", "percent", "duration", "time", "date", "month", "weekday")          # what counts as a fact here
RATE, LOUD = 16, 2000.0                          # samples in a millisecond; how loud every sentence is made (its speech, as a sample's middle size)
PAUSE_MS, BREATH_MS = (1300, 2100), (300, 600)   # between two sentences; where one person changes the language without a stop
BEFORE_MS, AFTER_MS = 1000, 3000
LONGEST_MS, BIGGEST = 16000, 20_000_000          # a longer sentence is no talk; a bigger file is no sentence
LETTER = "[\u0621-\u065f\u066e-\u06d3]"         # of Arabic and Urdu, without their numbers
ORDINAL = "واں|ویں|وی|th|st|nd|rd|s"           # what may stand right behind a number


# ---------------------------------------------------------------- the text
def even(text: str) -> str:
    """The same words, written as our reader knows them: 19،500 is 19,500, ٢ ٠ ١ ١ is one number, a number does not stick to its neighbour, and the small sign for "AD" behind a year
    (1990ء) is gone: alone it is no word, and our reader stops at it. What an engine wrote goes through here too, before it is counted."""
    text = re.sub("[\u200e\u200f\u202a-\u202e\ufeff]", "", text)
    text = re.sub(r"(?<!\w)ـ+(?!\w)", " ", text)           # the Arabic stretching sign, written as a dash
    text = re.sub(r"(?<![\d٠-٩])[٠-٩](?: [٠-٩])+(?![\d٠-٩])", lambda m: m[0].replace(" ", ""), text)
    text = re.sub(r"(?<=\d)[،٬](?=\d{3}(?!\d))", ",", text)
    text = re.sub(r"(?<=\d)ء(?=\d)", ".", text)               # 7ء5 is the Urdu way to write 7.5
    text = re.sub(r"(?<=\d)\s?ء(?![^\W_])", "", text)
    text = re.sub(rf"(?<=\d)(?!(?:{ORDINAL})(?![^\W\d_]))(?={LETTER})", " ", text)
    text = re.sub(rf"(?<={LETTER})(?=\d)", " ", text)
    return re.sub(r"\s+", " ", text).strip()


def facts(text: str, lang: str, no: list[str] = (), more: list[list] = ()) -> tuple[list[list], list[str]]:
    """The facts of a sentence and the words of each, in the order in which they stand there. no and more are what a person saw better than the reader."""
    found = [(f.start, [f.kind, f.value, f.unit], f.text) for f in key_facts.read(text, lang) if f.kind in KINDS and f.text not in no]
    found += [(text.index(words), [kind, value, unit], words) for kind, value, unit, words in more]
    found.sort(key=lambda f: f[0])
    return [f for _, f, _ in found], [w for _, _, w in found]


def flat(text: str) -> str:
    return re.sub(r"[\W_]+", "", letters(text))


def names(text: str, all_: list[list[str]], where: str) -> list[list[str]]:
    """The names that stand in this sentence, each with its spellings. A name of an Urdu or Arabic sentence that stands nowhere in it is a mistake of the list."""
    here = [n for n in all_ if any(flat(way) in flat(text) for way in n)]
    missing = [n[0] for n in all_ if n not in here]
    if missing and where[:2] != "en":
        raise SystemExit(f"{where}: {', '.join(missing)} does not stand there")
    return here


def sentences(fleurs: Path, lang: str, parts: list[str], about: dict) -> dict[int, dict]:
    """Every sentence once, with all its recordings as (part, file, gender)."""
    mine = lambda key: about.get(key, {}).get(lang, {})
    out: dict[int, dict] = {}
    for part in parts:
        for line in (fleurs / CODES[lang] / f"{part}.tsv").read_text(encoding="utf-8").splitlines():
            number, file, text, *_, gender = line.split("\t")
            if number in mine("leave"):
                continue
            if not re.fullmatch(r"\d+\.wav", file):
                raise SystemExit(f"{part}.tsv names a file that is no sound")
            if int(number) not in out:
                for wrong, right in mine("text").get(number, []):
                    if wrong not in text:
                        raise SystemExit(f"{lang} {number}: the words to repair do not stand there")
                    text = text.replace(wrong, right)
                text = even(text)
                what, words = facts(text, lang, mine("not a fact").get(number, []), mine("fact").get(number, []))
                out[int(number)] = {"id": f"F-{lang}-{number}", "number": int(number), "lang": lang, "talk": lang, "text": text, "facts": what, "words": words,
                                    "names": names(text, mine("names").get(number, []), f"{lang} {number}"), "said": []}
            out[int(number)]["said"].append((part, file, gender))
    return out


# ---------------------------------------------------------------- the sound
def sound(data: bytes) -> np.ndarray:
    """A WAV as FLEURS has it (one voice, 16,000 Hz, 32 bit with a point), as samples of 16 bit. Anything else is refused."""
    if data[:4] != b"RIFF" or data[8:12] != b"WAVE":
        raise ValueError("no WAV")
    at, how = 12, None
    while at + 8 <= len(data):
        name, size = data[at: at + 4], struct.unpack("<I", data[at + 4: at + 8])[0]
        piece = data[at + 8: at + 8 + size]
        if name == b"fmt ":
            how = struct.unpack("<HHIIHH", piece[:16])
        elif name == b"data":
            if how is None or (how[0], how[1], how[2], how[5]) != (3, 1, 16000, 32):
                raise ValueError("another kind of WAV")
            x = np.frombuffer(piece[: len(piece) // 4 * 4], dtype="<f4").astype(float) * 32768
            if not np.isfinite(x).all():
                raise ValueError("a sample is no number")
            return x
        at += 8 + size + size % 2
    raise ValueError("no sound in it")


def as_loud(x: np.ndarray) -> np.ndarray:
    """Only its speech, in whole milliseconds, every sentence equally loud and none of them cut off at the top."""
    a, b = speech_bounds(x)
    x = x[a: a + (b - a) // RATE * RATE]
    return np.trunc(x * min(LOUD / max(1e-9, active_power(x)) ** 0.5, 32000 / max(1e-9, np.abs(x).max()))) if len(x) else x


def sounds(fleurs: Path, lang: str, wanted: set[tuple[str, str]]) -> dict[tuple[str, str], np.ndarray]:
    """The wanted recordings, by (part, file), read out of the archives."""
    out = {}
    for part in sorted({p for p, _ in wanted}):
        with tarfile.open(fleurs / CODES[lang] / part / f"{part}.tar.gz", "r|gz") as t:
            for m in t:
                key = (part, m.name.rsplit("/", 1)[-1])
                if key in wanted and m.isreg() and m.size <= BIGGEST:
                    try:
                        out[key] = as_loud(sound(t.extractfile(m).read()))
                    except ValueError as why:
                        print(f"{lang} {part}: a recording is left out, {why}", file=sys.stderr)
    return out


def spoken(fleurs: Path, some: dict[int, dict], gender: str = "") -> dict[int, dict]:
    """One recording for each sentence. Left out: another gender, and recordings that are much too short or too long for their text, for then something else was read."""
    lang = next(iter(some.values()))["lang"]
    mine = {n: [(p, f) for p, f, g in r["said"] if not gender or g == gender] for n, r in some.items()}
    heard = sounds(fleurs, lang, {k for all_ in mine.values() for k in all_})
    pace = lambda n, k: len(heard[k]) / RATE / max(1, len(flat(some[n]["text"])))
    usual = float(np.median([pace(n, k) for n, all_ in mine.items() for k in all_ if k in heard]))
    out = {}
    for n, all_ in mine.items():
        good = sorted(k for k in all_ if k in heard and usual / 2 < pace(n, k) < usual * 2 and len(heard[k]) / RATE <= LONGEST_MS)
        if good:
            x = heard[random.Random(f"voice {lang} {n}").choice(good)]
            out[n] = {**some[n], "sound": x, "ms": len(x) // RATE}
    return out


# ---------------------------------------------------------------- calls with two sides
class Side:
    """One file: what one person says, on the clock of the call."""

    def __init__(self) -> None:
        self.parts, self.lines, self.at = [], [], 0

    def quiet(self, until: int) -> None:
        self.parts.append(np.zeros((until - self.at) * RATE))
        self.at = until

    def says(self, r: dict, at: int) -> int:
        self.quiet(at)
        self.parts.append(r["sound"])
        self.at = at + r["ms"]
        self.lines.append({"id": r["id"], "lang": r["lang"], "start_ms": at, "end_ms": self.at, "text": r["text"], "facts": r["facts"], "words": r["words"], "names": r["names"]})
        return self.at


class Pile:
    """The sentences of each voice in a fixed order, those with a fact or a name first. Each is taken once in all calls, whenever they are made. The twin
    of a sentence in the other language comes only when nothing else is left, and never in the same call. In Arabic every second sentence has a number, as long
    as there are some: which engine hears live Arabic is decided with these calls too."""

    def __init__(self, rows: dict[str, dict[int, dict]], urdu: set[int], used: set[str]):
        self.used, self.here, self.rows = set(used), set(), {}
        for voice, mine in rows.items():
            order = [r for _, r in sorted(mine.items())]
            random.Random(f"auto {voice}").shuffle(order)
            self.rows[voice] = sorted(order, key=lambda r: (r["lang"] != "ur" and r["number"] in urdu, not (r["facts"] or r["names"])))
            if voice == "ar":
                with_, without = [r for r in order if r["facts"]], [r for r in self.rows[voice] if not r["facts"]]
                self.rows[voice] = [r for two in zip_longest(with_, without) for r in two if r]

    def new_call(self) -> None:
        self.here = set()

    def take(self, voice: str) -> dict:
        free = [r for r in self.rows[voice] if r["id"] not in self.used and r["number"] not in self.here]
        if not free:
            raise SystemExit(f"not enough sentences in {voice}")
        alone = (r for r in free if voice == "ar" or not any(f"F-{lang}-{r['number']}" in self.used for lang in CODES))
        r = next(alone, free[0])
        self.used.add(r["id"])
        self.here.add(r["number"])
        return r


VOICES = {"ur": ("ur", "FEMALE"), "ar": ("ar", "FEMALE"), "en": ("en", "FEMALE"), "man": ("en", "MALE")}          # Urdu and Arabic have only women
NEEDS = {"ur": ("ur",), "ar": ("ar",), "en": ("en", "man"), "sides": ("ur", "man"), "changes": ("ur", "en")}


def plan(kind: str, n: int, pile: Pile, long_ms: int, dice: random.Random) -> list[tuple[str, dict, int]]:
    """Who says what, and the pause before it. en, ur, ar: both sides one language. sides: one side Urdu, the other English. One side never changes from a woman to a man. changes: "me" goes from one language to the
    other at least three times, every second time without a stop, and "them" speaks Urdu."""
    out, ms = [], 0
    pile.new_call()

    def add(side: str, voice: str, pause: tuple[int, int] = PAUSE_MS) -> None:
        nonlocal ms
        r, wait = pile.take(voice), dice.randint(*pause)
        out.append((side, r, wait))
        ms += r["ms"] + wait
    if kind != "changes":
        voice = {"me": kind, "them": "man" if kind == "en" else kind} if kind != "sides" else {"me": "man", "them": "ur"} if n < 3 else {"me": "ur", "them": "man"}
        side = "me"
        while ms < long_ms:
            for _ in range(dice.randint(1, 3)):
                if ms < long_ms:
                    add(side, voice[side])
            side = "them" if side == "me" else "me"
        return out
    lang, changes = "en" if n < 3 else "ur", 0
    add("me", lang)
    while ms < 21000 + 2 * PAUSE_MS[1] or len(out) < 2:           # at least 20 seconds of the first language
        add("me", lang)
    while changes < 3 or ms < long_ms:
        lang, changes = "ur" if lang == "en" else "en", changes + 1
        add("me", lang, PAUSE_MS if changes % 2 else BREATH_MS)
        add("them", "ur")
        add("me", lang)
    return out


def call(rows: list[tuple[str, dict, int]]) -> tuple[dict[str, np.ndarray], dict[str, list[dict]]]:
    sides, at = {"me": Side(), "them": Side()}, BEFORE_MS
    for k, (side, r, wait) in enumerate(rows):
        at = sides[side].says(r, at + (wait if k else 0))
    for s in sides.values():
        s.quiet(at + AFTER_MS)
    return {k: np.concatenate(s.parts) for k, s in sides.items()}, {k: s.lines for k, s in sides.items()}


def write(place: Path, x: np.ndarray, how: str) -> None:
    with finished(place) as tmp:
        if how == "phone":
            clean = tmp.with_name("before-" + tmp.name)
            save(clean, x)
            phone(clean, tmp)
            clean.unlink()
        else:
            save(tmp, x)


def auto(fleurs: Path, folder: Path, about: dict, parts: list[str], kinds: list[str], many: int = 5, long_ms: int = 175000) -> list[dict]:
    """The kinds may be made one after the other: what stands in the folder already is not said again. A kind that is made again takes back its own sentences."""
    known = [json.loads(p.read_text(encoding="utf-8")) for p in sorted(folder.glob("*.json"))]
    used = {l["id"] for c in known if c["kind"] not in kinds for l in c["lines"]}
    voices = {v: VOICES[v] for v in VOICES if any(v in NEEDS[kind] for kind in kinds)}
    all_ = {lang: sentences(fleurs, lang, parts, about) for lang in sorted({"ur", *(lang for lang, _ in voices.values())})}
    pile, out = Pile({v: spoken(fleurs, all_[lang], gender) for v, (lang, gender) in voices.items()}, set(all_["ur"]), used), []
    made = []
    for kind in kinds:
        for n in range(many):
            how, pair = "phone" if n % 2 else "clean", f"{kind}-{n:02}-{'phone' if n % 2 else 'clean'}"
            x, lines = call(plan(kind, n, pile, long_ms, random.Random(pair)))
            for side in ("me", "them"):
                langs = {l["lang"] for l in lines[side]}
                made.append((folder / f"{pair}-{side}.wav", x[side], how))
                out.append({"call": f"{pair}-{side}", "talk": "ur-en" if len(langs) > 1 else langs.pop(), "sound": how, "ms": 0, "rounds": ["fleurs"], "source": SOURCE,
                            "kind": kind, "side": side, "pair": pair, "lines": lines[side]})
    with ThreadPoolExecutor(2) as pool:                           # everything is planned before the first file is written, so a pile that is too small leaves nothing behind
        list(pool.map(lambda one: write(*one), made))
    for c in out:
        c["ms"] = len(load(folder / f"{c['call']}.wav")) // RATE
        (folder / f"{c['call']}.json").write_text(json.dumps(c, ensure_ascii=False, indent=1), encoding="utf-8")
    return out


def for_tapes(fleurs: Path, folder: Path, lang: str, parts: list[str], most: int, about: dict) -> list[dict]:
    """rows.jsonl and one sound for each sentence, the form of tapes.py --spoken. Sentences with a fact or a name go first when not all are wanted."""
    rows = [r for _, r in sorted(spoken(fleurs, sentences(fleurs, lang, parts, about)).items())]
    random.Random(f"spoken {lang}").shuffle(rows)
    rows = sorted(rows, key=lambda r: not (r["facts"] or r["names"]))[: most or None]
    out = []
    for r in sorted(rows, key=lambda r: r["number"]):
        save(folder / f"{r['id']}.wav", r["sound"])
        out.append({k: r[k] for k in ("id", "lang", "talk", "text", "facts", "words", "names", "ms")} | {"wav": f"{r['id']}.wav", "source": SOURCE})
    (folder / "rows.jsonl").write_text("".join(json.dumps(r, ensure_ascii=False) + "\n" for r in out), encoding="utf-8")
    return out


def main(argv: list[str] | None = None) -> int:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("what", choices=("spoken", "auto"))
    ap.add_argument("fleurs", type=Path)
    ap.add_argument("folder", type=Path)
    ap.add_argument("--about", type=Path, required=True)
    ap.add_argument("--lang", choices=tuple(CODES), default="ur")
    ap.add_argument("--parts", type=lambda s: s.split(","), default=["test"])
    ap.add_argument("--kinds", type=lambda s: s.split(","), default=list(CALLS), help="which calls to make: " + ", ".join(CALLS))
    ap.add_argument("--most", type=int, default=0, help="only so many sentences")
    a = ap.parse_args(argv)
    if set(a.kinds) - set(CALLS):
        ap.error("kinds are " + ", ".join(CALLS))
    a.folder.mkdir(parents=True, exist_ok=True)
    about = json.loads(a.about.read_text(encoding="utf-8"))
    if a.what == "spoken":
        rows = for_tapes(a.fleurs, a.folder, a.lang, a.parts, a.most, about)
        print(f"{a.lang}: {len(rows)} sentences, {sum(len(r['facts']) for r in rows)} facts, {sum(len(r['names']) for r in rows)} names, {sum(r['ms'] for r in rows) / 60000:.1f} minutes of speech")
        return 0
    for c in (calls := auto(a.fleurs, a.folder, about, a.parts, a.kinds)):
        print(f"{c['call']}: {c['talk']}, {c['ms'] / 1000:.0f} s, {len(c['lines'])} sentences, {sum(len(l['facts']) for l in c['lines'])} facts, {sum(len(l['names']) for l in c['lines'])} names")
    print(f"all: {len(calls)} files, {sum(c['ms'] for c in calls) / 60000:.1f} minutes, each side counted")
    return 0


if __name__ == "__main__":
    sys.exit(main())
