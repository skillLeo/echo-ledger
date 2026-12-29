"""One piece of talk and what stands on the screen for it: what is right, wrong, missing, and whether a mark warns of it. The rule is that of the set
(RULE.md of FS-01, frozen before an engine heard a piece); the lining up and the reading of facts are the bench's own (counting.py).

  a mark      red: the red line, and the question ("15% or 50%?") · grey: "not checked", told apart · none: nobody is warned
  a place     a word that is gone has a mark when the words beside its hole have one

A row: id, lang, said (the true text), facts [[kind, value, unit, start, end, words]], names / meaning / pairs [[start, end, words, ...]],
who [{who, will, not, deed, to}], and if they are there others, spoken, transcript_book (Urdu as in the dictionary: a word is right in either way), words_count
(False: only facts are counted)."""
from __future__ import annotations

import re
from collections import Counter
from dataclasses import dataclass, field

from same import NOTES, W, book_of, letters, plain
from counting import COUNT, NOTS, count, number_of, other_letters, sound_of, words
from key_facts import Fact, read

GROUPS = ("number", "date", "name", "not", "who", "meaning")
KIND = {**dict.fromkeys(("number", "amount", "percent", "per", "duration", "time", "code", "coin"), "number"),
        **dict.fromkeys(("date", "day", "month", "weekday", "event", "season"), "date"), "name": "name", "new name": "name", "not": "not"}
NEGATED = {"can": "can", "can't": "can", "cannot": "can", "did": "did", "didn't": "did"}
DATE_WORDS = {"the", "of", "on"}               # "the 23rd of May" is "May 23rd"
SMALL = {w: n for line in ("one two three four five six seven eight nine", "ایک دو تین چار پانچ چھ سات آٹھ نو", "واحد اثنين ثلاثة أربعة خمسة ستة سبعة ثمانية تسعة",
                           "واحدة ثنين ثلاث أربع خمس ست سبع ثمان تسع") for n, w in enumerate(map(letters, line.split()), 1)}          # the reader of facts leaves them alone: "one of them"


@dataclass
class Mistake:
    group: str                      # one of GROUPS, or other, gone, more for a word
    what: str                       # wrong, lost, never said
    said: str
    shown: str
    place: tuple[int, int] | None   # in the text on the screen
    at: tuple[int, int] | None      # where in the true text
    mark: str = "none"
    n: int = 1


@dataclass
class Judged:
    words: int = 0
    said: Counter = field(default_factory=Counter)          # how many of each group were said
    mistakes: list[Mistake] = field(default_factory=list)
    pairs: list[tuple[str, str, str, str]] = field(default_factory=list)      # (word, its partner, what stands there: right / swapped / other / gone, mark)
    needless: Counter = field(default_factory=Counter)      # marks on words that are right: red, grey
    marks: Counter = field(default_factory=Counter)
    answered: bool = True


def group_of(f: Fact) -> str:
    if f.kind == "number" and isinstance(f.value, int) and 1900 <= f.value <= 2100:
        return "date"
    return KIND.get(f.kind, "")


def spelled_alike(said: str, shown: str) -> bool:
    """Another way to write the same sound: Stephen and Steven, Karachi and Karatchi. At least two consonants, and both begin alike."""
    a, b = (letters(x).replace(" ", "").replace("igh", "i") for x in (said, shown))          # NITE and Night
    if not a or not b:
        return False
    first = lambda x: next(iter(sound_of(x[0])), "")                          # noqa: E731
    return a == b or first(a) == first(b) and any(len(x) >= 2 for x in sound_of(a) & sound_of(b))


def values(text: str, lang: str) -> set:
    """The numbers in some words, written in any way."""
    return {f.value for f in read(text, lang) if f.kind in COUNT} | {n for w in words(text, lang) if (n := number_of(w.word, lang)) is not None}


def value_of(text: str, lang: str) -> int | float | None:
    """The number that one word is, in letters or digits."""
    return SMALL.get(letters(text)) or number_of(letters(text), lang)


def facts_in(row: dict, truth) -> list[Fact]:
    out = []
    for kind, value, unit, a, b, *_ in row["facts"]:
        if place := truth.place(a, b):
            out.append(Fact(kind, value, unit, truth.text[place[0]:place[1]], *place))
    for f in out:                   # "arrive at ten in the morning": the reader calls the ten "am", so on the screen that is no mistake (bench_score.said_facts)
        if f.kind == "time" and not f.unit:
            f.also = [("time", x.value, x.unit) for x in read(truth.text, row["lang"]) if x.kind == "time" and x.unit and x.start < f.end and f.start < x.end]
    return out


def judge(row: dict, heard: str, red: list = (), grey: list = (), wrong_truth: list = ()) -> Judged:
    """wrong_truth: places of the true text (start, end) that three engines wrote in the same other way: not counted for anybody."""
    lang, out = row["lang"], Judged()
    skip = lambda a, b: any(a < y and x < b for x, y in wrong_truth)          # noqa: E731
    book = book_of(row["said"], row["transcript_book"], lang) if row.get("transcript_book") else None
    names = {letters(w) for a, b, *_ in row.get("names", ()) for w in re.findall(rf"[{W}]+", row["said"][a:b])}
    has = lambda text, w: re.search(rf"(?<![{W}])(?:{w})(?![{W}])", text)     # noqa: E731
    truth = plain(row["said"], lang, names, book)
    screen = plain(heard, lang, names, book, means_not=lang == "ur" and bool(has(truth.text, "نہیں")) and not has(truth.text, "نئی"))
    c = count(truth.text, screen.text, facts_in(row, truth), [], lang)
    old = lambda place: truth.back(*place) if place else None                 # noqa: E731
    out.answered = bool(words(screen.text, lang))

    def mark(place: tuple[int, int] | None) -> str:
        """place: in the changed text of the screen."""
        if not place or place[1] <= place[0]:
            return "none"
        a, b = screen.back(*place)
        return next((name for name, marks in (("red", red), ("grey", grey)) if any(x < b and a < y for x, y in marks)), "none")

    # where a word that is gone should stand: between its neighbours
    steps, holes = c.steps, []
    for k, s in enumerate(steps):
        before = next((x.shown for x in reversed(steps[:k]) if x.shown), None)
        after = next((x.shown for x in steps[k + 1:] if x.shown), None)
        holes.append(s.shown or ((before or after)[0], (after or before)[1]) if s.shown or before or after else None)

    # small words of listeners, words that were broken off, a name in another spelling: no mistakes
    small = Counter(w.word for x in row.get("others", ()) for w in words(plain(x[0], lang).text, lang))
    broken = [letters(x.strip("{}[]- ")) for x in NOTES.findall(row.get("spoken") or "") if x.startswith("{")]
    right = {k for k, s in enumerate(steps) if s.what == "right"}
    name_places = [(a, b) for a, b, *_ in row.get("names", ())]
    for k, s in enumerate(steps):
        shown = screen.text[slice(*s.shown)] if s.shown else ""
        if s.what == "more":
            w = "".join(x.word for x in words(shown, lang))
            if small[w] > 0:
                small[w] -= 1
                right.add(k)
            elif cut := next((x for x in broken if x and (w.startswith(x) or x.startswith(w)) and w), None):
                broken.remove(cut)
                right.add(k)
        elif s.what == "other" and s.said and any(a < old(s.said)[1] and old(s.said)[0] < b for a, b in name_places) and spelled_alike(truth.text[slice(*s.said)], shown):
            right.add(k)
        elif s.what == "other" and s.said and other_letters(letters(shown), letters(truth.text[slice(*s.said)])):
            right.add(k)                                                      # an English word that the true text has in Arabic letters
        elif s.what == "other" and s.said and re.search(r"\d", shown) and value_of(shown, lang) == value_of(truth.text[slice(*s.said)], lang) is not None:
            right.add(k)                                                      # "one or two" is "1 or 2"
        if s.said and skip(*old(s.said)):
            right.add(k)
    for k, s in enumerate(steps[:-1]):                                        # a name and the word behind it written as one: NITE clock, Nightclock
        two = steps[k: k + 2]
        if not {k, k + 1} & right and all(x.said for x in two) and sum(x.shown is not None for x in two) == 1 and any(a < old(x.said)[1] and old(x.said)[0] < b for a, b in name_places for x in two):
            if spelled_alike(truth.text[two[0].said[0]: two[1].said[1]], next(screen.text[slice(*x.shown)] for x in two if x.shown)):
                right |= {k, k + 1}
    dates = {truth.place(a, b) for kind, _, _, a, b, *_ in row["facts"] if kind == "date"}
    for k, s in enumerate(steps):
        beside = any(0 <= i < len(steps) and steps[i].what == "right" and steps[i].said in dates for i in (k - 1, k + 1))
        if s.what in ("gone", "more") and beside and letters(truth.text[slice(*s.said)] if s.said else screen.text[slice(*s.shown)]) in DATE_WORDS:
            right.add(k)

    counted = row.get("words_count", True)
    out.words = c.words if counted else 0
    if counted:
        for k, s in enumerate(steps):
            if k not in right:
                out.mistakes.append(Mistake(s.what, s.what, truth.text[slice(*s.said)] if s.said else "", screen.text[slice(*s.shown)] if s.shown else "", s.shown and screen.back(*s.shown), old(s.said), mark(holes[k]), s.wrong))

    # numbers, dates and "not": the bench's own judgement of a fact
    for v in c.facts:
        group = group_of(v.said or v.shown) if v.said or v.shown else ""
        if group not in ("number", "date", "not"):
            continue
        if v.said and v.said.end and skip(*old((v.said.start, v.said.end))):
            continue
        out.said[group] += v.said is not None
        if v.verdict != "right":
            if v.said is None and v.place and any(k in right and s.shown == v.place for k, s in enumerate(steps)):
                continue                                                      # a "no" of a listener
            out.mistakes.append(Mistake(group, "never said" if v.said is None else "lost" if v.verdict in ("lost", "part lost") or group == "not" else "wrong", v.said.text if v.said else "", v.text,
                                        v.place and screen.back(*v.place), old((v.said.start, v.said.end)) if v.said and v.said.end else None, mark(v.place)))

    # what is said at a place of the true text, whole and right?
    def fault(a: int, b: int, name: bool = False) -> int | None:
        """The first step that is not right there."""
        return next((k for k, s in enumerate(steps) if s.said and (old(s.said)[0] < b and a < old(s.said)[1]) and k not in right), None)

    def add(group: str, a: int, b: int, k: int | None) -> None:
        out.said[group] += 1
        if k is not None:
            s = steps[k]
            out.mistakes.append(Mistake(group, "lost" if s.what == "gone" else "wrong", row["said"][a:b], screen.text[slice(*s.shown)] if s.shown else "", s.shown and screen.back(*s.shown), (a, b), mark(holes[k])))
    for group in ("name", "meaning"):
        for a, b, *_ in row.get({"name": "names"}.get(group, group), ()):
            if not skip(a, b) and truth.place(a, b):
                add(group, a, b, fault(a, b))
    is_not = lambda s: s.shown and bool({w.word for w in words(screen.text[slice(*s.shown)], lang)} & NOTS)          # noqa: E731
    for x in row.get("who", ()):
        parts = [p for p in (x["who"], x["will"], x["deed"], x.get("to")) if p]
        a, b = min(p[0] for p in parts), max(p[1] for p in parts)
        if any(skip(p[0], p[1]) for p in parts):
            continue
        inside = [k for k, s in enumerate(steps) if s.said and old(s.said)[0] < x["deed"][1] and x["who"][0] < old(s.said)[1]]
        turned = next((k for k in range(min(inside), max(inside) + 1) if k not in right and (is_not(steps[k]) and steps[k].what != "right" or steps[k].said and {w.word for w in words(truth.text[slice(*steps[k].said)], lang)} & NOTS)), None) if inside else None
        add("who", a, b, next((k for p in parts if (k := fault(p[0], p[1])) is not None), turned))

    for a, b, said, partner in row.get("pairs", ()):
        if skip(a, b):
            continue
        k = next((k for k, s in enumerate(steps) if s.said and old(s.said)[0] < b and a < old(s.said)[1]), None)
        if k is None:
            continue
        s, base = steps[k], NEGATED.get(letters(said))
        shown = screen.text[slice(*s.shown)] if s.shown else ""
        how = "right" if k in right else "gone" if s.what == "gone" else "swapped" if letters(partner) in {w.word for w in words(shown, lang)} | {letters(shown)} or values(partner, lang) & values(shown, lang) else "other"
        if base and k in right:                                    # "can't" is two words: is its "not" the one that was said?
            here = [i for i in (k, k + 1) if i < len(steps)]
            wanted = letters(said) != base
            there = any(is_not(steps[i]) and steps[i].shown for i in here)
            how, k = ("right", k) if wanted == there else ("swapped", here[-1])
        out.pairs.append((letters(said), letters(partner), how, mark(holes[k])))

    bad = [m.place for m in out.mistakes if m.place] + [screen.back(*holes[k]) for k in range(len(steps)) if k not in right and holes[k] and holes[k][1] > holes[k][0]]
    for name, marks in (("red", red), ("grey", grey)):
        out.marks[name] = len(marks)
        out.needless[name] = sum(not any(x < b and a < y for x, y in bad) for a, b in marks)
    return out
