"""The whole way of a line as the plan describes it, played on a call tape: ear 1 writes, ear 2 hears the finished line again, the shared
rules (settle, listen_again) compare and settle, and a question stays where nothing else helps. It gives the messages of the contract
(docs/MADAD_CONTRACT.md), and record.py judges those, not this file.

This is the bench's own model of the way, for the time before the relay does it. Then the relay takes its place and this file goes.
Time is counted, not waited for: an engine's measured milliseconds move a clock, so a run is as fast as the engines are.
Not in it yet: the translation, the judge, the names of a call, live words (ear 1 answers for the finished line)."""
from __future__ import annotations

import functools
import heapq
import itertools
import re
from dataclasses import dataclass, field
from difflib import SequenceMatcher

import numpy as np

from common import CALL_NAMES, key_facts
import listen_again
from names import arabic_letters, sounds
from key_facts import Fact, read, same, sounds_like_another, wrong_script
from ears import Wanted
from lineup import change, like, only_the_line, pair_up, value_at, word_at
from record import to_u16
from settle import settle
from tape import EDGE_MS, LONGER_MS, cut

FINAL_MS = 700      # ear 1 says "this line is final": 0.4 to 0.9 s after the last word. A live engine says it itself, and its own time counts
EAR2_MS = 300       # ear 2 starts after a pause of 0.3 s
LATE_MS = 1500      # then the line settles without ear 2
HELD_MS = 6000      # so long a fact may wait for another ear, then it is "not checked"
OR = {"ar": ("أو", "؟"), "ur": ("یا", "؟"), "en": ("or", "?")}
CANNOT_TELL = -1    # an ear that writes مديفيد again: مو ديفيد or ديفيد? No vote
WORST = ("ask", "checking", "unsure", "not_checked", "held", "clear")


@dataclass
class Reading:
    fact: Fact | None          # None: this ear did not hear it
    text: str                  # its words, as a button would show them
    line: str                  # the whole line this ear wrote
    ears: set = field(default_factory=set)
    whole: bool = False        # its words take the place of the whole word: مو كراتشي for مكراتشي


@dataclass
class Point:                   # one fact of a line, from its first doubt to its end
    id: str
    kind: str
    readings: list[Reading]
    place: tuple[int, int]     # in the base text
    heard: tuple[int, int]     # in ear 1's text
    missing: bool = False
    state: str = "held"
    now: int = 0               # which reading is shown
    edit: tuple[int, int, str] | None = None
    tries: int = 0
    question: bool = False
    gone: bool = False         # it was never said
    looping: bool = False      # listen again decides about it, nobody else
    risky: bool = True         # one ear is not enough for it: it sounds like another value, or it is a "not"


def contract_value(f: Fact | None):
    if f is None:
        return None
    if f.kind == "time":
        return {"min": int(f.value) % 720, **({"half": f.unit} if f.unit in ("am", "pm") else {})}
    if f.kind == "date":
        day, *month = str(f.value).split("-")
        return {"day": int(day), **({"month": int(month[0])} if month else {}), **({"year": int(f.unit)} if f.unit else {})}
    if f.kind == "month":
        return int(f.value)
    return int(f.value) if isinstance(f.value, float) and f.value.is_integer() else f.value


class Line:
    def __init__(self, n: int, item: dict, side: str):
        self.id, self.n, self.side, self.item, self.rev = f"{side}-{n}", n, side, item, 0
        self.first = self.base = ""
        self.origin, self.second, self.ears, self.points, self.corrected, self.counter = "ear1", None, 1, [], False, 0
        self.settled = self.final = False
        self.second_text, self.second_name, self.asked, self.waiting, self.sure = None, None, 0, 0, {}
        self.usual: list[tuple[int, int, str]] = []                 # words of the base text that the rules write in another way on the screen

    def new(self, kind: str, readings: list[Reading], place, heard, **more) -> Point:
        self.counter += 1
        p = Point(f"{self.id}/f{self.counter}", kind, readings, place, heard, **more)
        self.points.append(p)
        return p

    def compose(self) -> tuple[str, dict[str, tuple[int, int]]]:
        """The shown text with every change in it, and where each fact stands there."""
        edits, last = [], 0
        for p in sorted((p for p in self.points if p.edit), key=lambda p: (p.edit[0], p.edit[1])):
            if p.edit[0] >= last:                                   # two changes on the same words: the first one stays
                edits.append((*p.edit, p.id))
                last = p.edit[1]
        edits += [(a, b, new, None) for a, b, new in self.usual if all(b <= x or y <= a for x, y, _, _ in edits)]      # a change of the value comes first
        edits.sort(key=lambda e: e[:2])
        out, at = "", 0
        for a, b, new, _ in edits:
            out += self.base[at:a] + new
            at = b

        def where(x: int, end: bool, own: str) -> int:
            """A place of the base text in the shown one. Words put in at exactly this place belong to the fact that needed them."""
            moved = 0
            for a, b, new, i in edits:
                if a == b == x:
                    moved += len(new) if end == (i == own) else 0
                elif b <= x:
                    moved += len(new) - (b - a)
                elif a < x:
                    return a + moved + (len(new) if end else 0)
            return x + moved
        places = {}
        for p in self.points:
            a, b = p.place if p.edit is None else (min(p.place[0], p.edit[0]), max(p.place[1], p.edit[1]))
            places[p.id] = (where(a, False, p.id), where(b, True, p.id))
        return out + self.base[at:], places

    def record(self) -> dict:
        text, places = self.compose()
        states = [p.state for p in self.points if not p.gone] or ["clear" if self.settled else "held"]
        facts = []
        for p in sorted(self.points, key=lambda p: places[p.id]):
            r, (a, b) = p.readings[p.now], places[p.id]
            dur, whole = self.item["end_ms"] - self.item["start_ms"], max(1, len(self.first))
            fact = {"id": p.id, "kind": p.kind, "value": None if p.gone else r.text if p.kind == "word" else contract_value(r.fact or next((x.fact for x in p.readings if x.fact), None)),
                    "state": p.state, "ears": max(1, len(r.ears)), "tries": p.tries, "in_heard": to_u16(self.first, *p.heard)}
            unit = r.fact.unit if r.fact and p.kind not in ("time", "date") else None
            if unit:
                fact["unit"] = unit
            if b > a and not p.gone:
                fact["in_shown"] = to_u16(text, a, b)
            if p.missing:
                fact["missing"] = ["heard"] if p.state == "clear" and r.fact else ["heard", "shown"]
            fact["sound"] = [self.item["start_ms"] + dur * p.heard[0] // whole, self.item["start_ms"] + dur * p.heard[1] // whole]
            fact["readings"] = [{"value": r.text if p.kind == "word" else contract_value(r.fact), **({"unit": r.fact.unit} if r.fact and r.fact.unit and p.kind not in ("time", "date") else {}),
                                 "text": r.text, "ears": max(1, len(r.ears))} for r in p.readings]
            if p.question:
                fact["question"] = {"lang": self.item["lang"], "text": text[a:b]}
            facts.append(fact)
        rec = {"id": self.id, "side": self.side, "n": self.n, "rev": self.rev, "state": min(states, key=WORST.index), "start_ms": self.item["start_ms"],
               "end_ms": self.item["end_ms"], "lang": self.item["lang"], "ears": self.ears, "heard": {"text": self.first},
               "shown": {"text": text, "from": self.origin, **({"corrected": True} if self.corrected else {})}, "facts": facts}
        if self.second:
            rec["ear2"] = self.second
        if CALL_NAMES:
            rec["as heard"] = self.heard                 # what each ear wrote before the list of names was asked. Not in the contract, only for the count
        return rec


def written(text: str, shown: str) -> list[tuple[int, int, str]]:
    """The words of an ear that the rules write in another way on the screen: "750 reals" stands there as "750 riyals"."""
    words = lambda t: [(m.start(), m.end()) for m in re.finditer(r"\S+", t)]
    a, b, out = words(text), words(shown), []
    for tag, i, j, k, l in SequenceMatcher(None, [text[x:y] for x, y in a], [shown[x:y] for x, y in b], autojunk=False).get_opcodes():
        if tag == "replace":
            pairs = zip(a[i:j], b[k:l]) if j - i == l - k else [((a[i][0], a[j - 1][1]), (b[k][0], b[l - 1][1]))]
            out += [(*x, shown[slice(*y)]) for x, y in pairs]
    back, at = "", 0
    for x, y, new in out:
        back, at = back + text[at:x] + new, y
    if back + text[at:] != shown:
        raise RuntimeError(f"the rules show a line that the bench cannot place: {text!r}, {shown!r}")
    return out


def quiet_alone(doubt) -> bool:
    """One ear only has ever heard it, and nobody else could be asked."""
    return doubt.quiet and len(doubt.votes) < 2


@functools.lru_cache(maxsize=1)
def silence_counts() -> bool:
    """Do the rules know an ear 2 that listened and heard nothing? Then the line waits as a whole, because an engine can invent a sentence. Older
    rules take it for an ear that did not answer."""
    return settle("we will come on Monday", "", "en", {}).word is not None


@functools.lru_cache(maxsize=100_000)
def one_ear(text: str, lang: str):
    """What the rules make of one ear's text before anybody compares it."""
    return settle(text, None, lang, {}, **({"names": CALL_NAMES} if CALL_NAMES else {}))


def named(text: str, lang: str) -> str:
    """The names of the call as its list writes them, where the sound is the same: the list never decides what was said. And in Arabic a "not" that
    the engine wrote into the word beside it (موكراتشي) apart, as the rules do it for the screen. Every answer is read like this, also those of
    listen again: the rules' reader alone does not see such a "not"."""
    if lang == "ar" and text.strip():
        return one_ear(text, lang).shown
    return CALL_NAMES.write(text, lang) if CALL_NAMES and text else text


def may_hold_a_not(text: str, lang: str) -> list[Fact]:
    """Words such as مديفيد: مو ديفيد or ديفيد? The rules hold them like a "not", and their reader lists none there."""
    sure = {(f.start, f.end) for f in read(text, lang) if f.kind == "not"}
    return [f for f in one_ear(text, lang).quiet if f.kind == "not" and (f.start, f.end) not in sure] if lang == "ar" and text.strip() else []


def same_name(a: str, b: str, lang: str) -> bool:
    """Two spellings of one name, as the shared rules see it: Arabic letters must be the same, all others must have the same sounds."""
    if key_facts.fold(a, lang) == key_facts.fold(b, lang):
        return True
    return bool(sounds(a)) and sounds(a) == sounds(b) and not (arabic_letters(a) and arabic_letters(b))


class Path:
    def __init__(self, sound: np.ndarray, lines: list[dict], ear1, ear2=None, others=(), call: str = "c_bench", side: str = "them"):
        self.sound, self.side, self.call = sound, side, call
        self.ear1, self.row = ear1, [e for e in (ear2, *others) if e is not None]
        self.by_name = {e.engine: e for e in self.row}
        self.queue, self.order, self.now, self.out = [], itertools.count(), 0, []
        self.open: set[Line] = set()             # lines that need an answer which is not there yet: this pass gives no result for them
        self.count = {"lines": 0, "no words from ear 1": 0, "two changes on the same words": 0, "real ms": {}}
        langs = {i["lang"] for i in lines}
        for lang in langs:                       # the engines of this run instead of the names in the shared rules
            listen_again.SECOND_FAMILY[lang] = [e.engine for e in self.row[1:]]
        self.lines = [Line(n, item, side) for n, item in enumerate(sorted(lines, key=lambda i: i["start_ms"]), 1)]

    # ---------------------------------------------------------------- clock and messages
    def at(self, when: int, line: Line, what) -> None:
        heapq.heappush(self.queue, (max(when, self.now), next(self.order), line, what))

    def say(self, kind: str, data: dict) -> None:
        self.out.append({"v": 1, "seq": len(self.out) + 1, "type": kind, "call": self.call, "at_ms": self.now, "data": data})

    def tell(self, line: Line, kind: str, **more) -> None:
        line.rev += 1
        self.say(kind, {"line": line.record(), **more})

    def state(self, state: str) -> None:
        self.say("call.state", {"contract": "1.1.0", "state": state, "captions": "on", "checks": "on" if self.row else "off", "wall": "2027-01-04T10:00:00+03:00",
                                "level": "captions", "sides": {"me": {"lang": "en"}, "them": {"lang": self.lines[0].item["lang"]}}})

    def run(self) -> list[dict]:
        self.state("live")
        for line in self.lines:
            self.at(line.item["end_ms"] + EAR2_MS, line, lambda line=line: self.begin(line))
        while self.queue:
            when, _, line, what = heapq.heappop(self.queue)
            if line in self.open:
                continue
            self.now = when
            try:
                what()
            except Wanted:
                self.open.add(line)
        self.now = max(self.now, len(self.sound) // 16)
        self.state("ended")
        return self.out

    def hear(self, ear, line: Line, longer: bool = False) -> dict:
        mixed = "-mixed" if line.item.get("mixed") and getattr(ear, "mixed", False) else ""       # the app tells an engine when the speakers mix English in
        got = ear.hear(cut(self.sound, line.item["start_ms"], line.item["end_ms"], longer), line.item["lang"] + mixed)
        if got.get("real_ms") is not None:
            self.count["real ms"].setdefault(ear.engine, []).append(got["real_ms"])
        return got

    # ---------------------------------------------------------------- one line
    def begin(self, line: Line) -> None:
        self.count["lines"] += 1
        both, wanted = [], None                          # both ears hear every line: one pass asks for both answers
        for ear in (self.ear1, *self.row[:1]):
            try:
                both.append(self.hear(ear, line))
            except Wanted as w:
                wanted = w
        if wanted:
            raise wanted
        got = both[0]
        line.heard = [got.get("text", "").strip(), None]
        line.first = line.base = named(line.heard[0], line.item["lang"])
        if not key_facts.tokens(line.first, line.item["lang"]):
            self.count["no words from ear 1"] += 1       # no line, so nothing to check: these facts are missing
            return
        for w in got.get("words") or []:
            line.sure[w["text"]] = min(w["conf"], line.sure.get(w["text"], 1.0))
        final = int(got["ms"]) if getattr(self.ear1, "live", False) else FINAL_MS
        for wait, what in ((final, self.finish), (max(final, LATE_MS), self.late), (max(final, HELD_MS), self.nobody)):       # nothing settles before it is final
            self.at(line.item["end_ms"] + wait, line, lambda what=what: what(line))
        self.ask_row(line, 0, *both[1:])

    def finish(self, line: Line) -> None:
        line.final = True
        for f in read(line.first, line.item["lang"]):
            line.new(f.kind, [Reading(f, f.text, line.first, {self.ear1.engine})], (f.start, f.end), (f.start, f.end))
        self.tell(line, "line.final")
        if line.second_text is not None:
            self.settle(line, line.second_text, line.second_name)
        elif not self.row:
            self.settle(line, None, None)

    def ask_row(self, line: Line, k: int, got: dict | None = None) -> None:
        """Ear 2, and the next engine in the row when it fails, writes in the wrong letters or is late."""
        line.asked = k
        if k >= len(self.row):
            if line.settled and not line.waiting:
                self.nobody(line)
            return
        ear = self.row[k]
        got = got or self.hear(ear, line)
        if k == 0 and "error" not in got:
            line.heard[1] = got["text"]
        got = {**got, "text": named(got.get("text", ""), line.item["lang"])}
        good = "error" not in got and (got["text"].strip() != "" or silence_counts()) and not wrong_script(got["text"], line.item["lang"])
        line.waiting += 1
        self.at(self.now + int(got["ms"]), line, lambda: self.answered(line, ear, k, got["text"] if good else None))

    def answered(self, line: Line, ear, k: int, text: str | None) -> None:
        line.waiting -= 1
        if text is not None and (line.settled or line.second_text is not None) and not key_facts.tokens(text, line.item["lang"]):
            text = None                              # nothing heard, and too late for the line to wait: it says nothing about a single fact
        if line.second_text is not None:             # another engine of the row was faster
            if text is not None and self.now <= line.item["end_ms"] + HELD_MS:
                self.third(line, text, ear.engine)
            return
        if text is None:
            if k == line.asked:
                self.ask_row(line, k + 1)
            return
        line.second_text, line.second_name = text, ear.engine
        if line.settled:
            self.after_late(line, text, ear.engine)
        elif line.final:
            self.settle(line, text, ear.engine)

    def late(self, line: Line) -> None:
        if line.settled:
            return
        self.settle(line, None, None)
        if line.second_text is None:
            self.ask_row(line, line.asked + 1)

    def settle(self, line: Line, text: str | None, name: str | None) -> None:
        lang = line.item["lang"]
        s = settle(line.first, text, lang, line.sure, **({"names": CALL_NAMES} if CALL_NAMES else {}))
        line.settled = True
        silent = text is not None and not key_facts.tokens(text, lang)
        if text is not None:
            line.ears = 2
            line.second = {"ms": self.now - line.item["end_ms"], "agrees": not s.doubts and s.word is None and like(line.first, text) > 0.95, "text": text}
        spot = lambda f: (f.kind, f.start, f.end)
        mine = {spot(p.readings[0].fact): p for p in line.points}
        if s.came_from == "ear2":                    # no doubt anywhere: the better ear's words, facts in both
            line.base, line.origin = text, "ear2"
            theirs = read(text, lang)
            kept = []
            for a, b in pair_up([p.readings[0].fact for p in line.points], theirs):
                p = mine[spot(a)]
                p.place, p.readings[0].ears = (b.start, b.end), {self.ear1.engine, name}
                mine[spot(b)] = p
                kept.append(p)
            for b in theirs:                         # "a week" that only one ear wrote: soft, and it stands on the screen
                if spot(b) not in mine or mine[spot(b)] not in kept:
                    where = change(line.first, None, text, b, lang)[0]
                    kept.append(line.new(b.kind, [Reading(b, b.text, text, {name})], (b.start, b.end), where))
                    mine[spot(b)] = kept[-1]
            line.points = kept
        elif text is not None and not silent:
            for p in line.points:
                p.readings[0].ears = {self.ear1.engine, name}
        line.usual = written(line.base, s.shown)
        for f in s.clear:
            if spot(f) in mine:
                mine[spot(f)].risky = f.kind == "not"
                # Without ear 2 every fact waits for the next engine of the row, also one that sounds like no other value (contract, 5).
                mine[spot(f)].state = "held" if text is None else "clear"
        loops = self.doubts(line, s.doubts, text, name) + ([self.word(line, s.word, text, name)] if s.word else [])
        for f in s.quiet:
            if text is not None and spot(f) in mine:
                loops.append((mine[spot(f)], True, False))
        if text is None and not line.waiting and line.asked >= len(self.row) - 1:
            for p in line.points:                    # nobody is left who could answer
                p.state = "held" if p.risky else "clear"
            self.tell(line, "line.settled", changed=False)
            self.nobody(line)
            return
        self.tell(line, "line.settled", changed=line.compose()[0] != line.first)
        for p, quiet, ordinary in loops:
            self.listen(line, p, quiet, ordinary, name)

    def doubts(self, line: Line, found, text: str, name: str) -> list:
        lang, out = line.item["lang"], []
        for d in found:
            if d.first:
                p = self.point_of(line, d.first)
                if any(p is q for q, _, _ in out):
                    continue                             # two doubts on one point: it wears its red line already
                p.readings[0].ears = {self.ear1.engine}
                words = d.second.text if d.second else word_at(line.first, d.first.start, d.first.end, text, lang)
                p.readings = [p.readings[0], Reading(d.second, words, text, {name})]
            else:
                place, edit = change(line.first, None, text, d.second, lang)
                p = line.new(d.kind, [Reading(None, line.first[place[0]:place[1]], line.first, {self.ear1.engine}), Reading(d.second, self.with_it(line.first, place, edit), text, {name})], place, place, missing=True)
            p.state = "checking"
            out.append((p, False, False))
        return out

    @staticmethod
    def point_of(line: Line, f: Fact) -> Point:
        """Where the line shows this fact. The rules compare word by word, so a doubt may stand on a number word that the line alone does
        not call a fact: it belongs to the point it lies in, or it is a new one. It is never dropped: nobody would see the doubt."""
        known = [(p, p.readings[0].fact) for p in line.points if p.readings[0].fact]
        for p, g in known:
            if (g.start, g.end, g.kind) == (f.start, f.end, f.kind):
                return p
        for p, g in known:
            if g.start < f.end and f.start < g.end:
                return p
        return line.new(f.kind, [Reading(f, f.text, line.first, set())], (f.start, f.end), (f.start, f.end))

    @staticmethod
    def with_it(text: str, place: tuple[int, int], edit: tuple[int, int, str]) -> str:
        """The words at this place as they would read with the lost fact in them: "can't", "ten days"."""
        here, (a, b, new) = text[place[0]:place[1]], edit
        return new if a < b else new + here if a <= place[0] else here + new

    def word(self, line: Line, d, text: str, name: str):
        p = line.new("word", [Reading(d.first, d.first.text, line.first, {self.ear1.engine}), Reading(d.second, d.second.text if d.second else "", text, {name})], (d.first.start, d.first.end), (d.first.start, d.first.end))
        return p, False, True

    def nobody(self, line: Line) -> None:
        for p in line.points:
            if p.state == "held" and not p.looping:
                p.state = "not_checked" if p.risky else "clear"
                self.tell(line, "fact.not_checked" if p.risky else "fact.clear", fact_id=p.id, **({} if p.risky else {"changed": False, "by": "ear2"}))

    def after_late(self, line: Line, text: str, name: str) -> None:
        """An engine answers after the line was settled without one: only what waited is decided now, and what it alone heard is a doubt."""
        lang, line.ears = line.item["lang"], 2
        line.second = {"ms": self.now - line.item["end_ms"], "agrees": False, "text": text}
        waiting = [p for p in line.points if p.state == "held" and not p.looping]
        found = key_facts.compare_facts([p.readings[0].fact for p in line.points if p.readings[0].fact], read(text, lang))
        loops = self.doubts(line, [d for d in found if d.first is None or any(p.readings[0].fact is d.first for p in waiting)], text, name)
        for p in waiting:
            if p.state == "held":
                p.state = "clear"
                p.readings[0].ears.add(name)
                self.tell(line, "fact.clear", fact_id=p.id, changed=False, by="ear2")
        for p, quiet, ordinary in loops:
            self.listen(line, p, quiet, ordinary, name)

    def third(self, line: Line, text: str, name: str) -> None:
        """Ear 2 comes after another engine took its place. It moves no word, but a value it hears differently is a doubt again, also on
        a fact that is already clear (contract, 5). All three votes count, but the red line comes first and one more try is made: two
        against one never wins without anybody seeing it."""
        settled = [p for p in line.points if p.state == "clear" and not p.looping and p.readings[p.now].fact]
        busy = [f for p in line.points if p.looping for r in p.readings if (f := r.fact)]
        for d in key_facts.compare_facts([p.readings[p.now].fact for p in settled], read(text, line.item["lang"])):
            if d.first is None and any(same(d.second, f) for f in busy):
                continue                             # listen again is at work on this one
            if d.first is None:
                (p, _, _), = self.doubts(line, [d], text, name)
                before = {self.ear1.engine, line.second_name}
            else:
                p = next(p for p in settled if p.readings[p.now].fact is d.first)
                before = set(p.readings[p.now].ears)
                p.readings = [p.readings[p.now], Reading(d.second, d.second.text if d.second else "", text, {name})]
                p.now = 0
            p.readings[0].ears = before
            self.listen(line, p, False, False, name, tuple(sorted(before - {self.ear1.engine})))

    # ---------------------------------------------------------------- listen again
    def listen(self, line: Line, p: Point, quiet: bool, ordinary: bool, second: str, agreed: tuple[str, ...] = ()) -> None:
        """agreed: engines beside ear 1 that have already heard the first reading."""
        lang = line.item["lang"]
        a, b = p.readings[0].fact, p.readings[-1].fact
        vote = lambda k: None if p.readings[k].fact is None else k
        alike = bool(not quiet and not ordinary and a and b and sounds_like_another(a, lang) and sounds_like_another(b, lang))
        doubt = listen_again.Doubt(p.id, lang, (self.ear1.engine, vote(0)), (second, vote(0 if quiet else 1)), self.now, sounds_alike=alike, not_sure=quiet, off=agreed, ordinary=ordinary)
        doubt.votes.update({e: vote(0) for e in agreed})
        if quiet and (deaf := {self.ear1.engine, second} - p.readings[0].ears):      # one ear wrote in the wrong letters or heard nothing: only the other one has a vote
            for e in deaf:
                del doubt.votes[e]
            doubt.need_votes = 2
            if second in deaf:                       # the longer clip that is asked for the whole line answers for its facts too
                doubt.plan.insert(0, {"engine": second, "clip": "longer"})
        p.looping = True
        begin = doubt.start(self.now) if not agreed else doubt.show_red() + [a for _ in range(min(2, len(doubt.plan) - 1)) for a in doubt.next_try(self.now)]
        self.act(line, p, doubt, begin)
        self.at(doubt.born + listen_again.LIMIT_MS, line, lambda: self.act(line, p, doubt, doubt.tick(self.now)))

    def act(self, line: Line, p: Point, doubt, actions) -> None:
        if not actions or p.gone:
            return
        for k, r in enumerate(p.readings):
            r.ears = {e for e, v in doubt.votes.items() if v == (None if r.fact is None else k)} or r.ears
        told, wanted = False, None
        for a in actions:
            if a.do == "show_red":
                p.state = "checking"
            elif a.do == "start_try":
                p.tries = a.data["try"]
                try:
                    self.start_try(line, p, doubt, a.data)
                except Wanted as w:                      # tries 1 and 2 start together: both answers go on the list in this pass
                    wanted = w
                if p.state == "checking":
                    self.tell(line, "fact.checking", fact_id=p.id, by="ears")
                    told = True
            elif a.do == "change_word":
                self.change_to(line, p, a.data["to"])
            elif a.do == "clear":
                p.gone = p.readings[p.now].fact is None
                for q in line.points if p.gone and p.kind == "word" else ():
                    if p.place[0] <= q.place[0] and q.place[1] <= p.place[1]:
                        q.gone, q.state = True, "clear"          # nobody said the words, so nobody said what stands in them
                p.state = "clear" if p.gone or len(p.readings[p.now].ears) > 1 or not quiet_alone(doubt) else "not_checked"
                kind = {"clear": "fact.clear", "not_checked": "fact.not_checked"}[p.state]
                self.tell(line, kind, fact_id=p.id, **({"changed": p.now != 0, "by": "listen_again"} if p.state == "clear" else {}))
            elif a.do == "ask":
                p.state, p.question = "ask", True
                self.both(line, p, a.data["readings"])
                self.tell(line, "fact.ask", fact_id=p.id)
            elif a.do == "release" and doubt.state == "unsure":
                p.state = "unsure"
                self.tell(line, "fact.unsure", fact_id=p.id)
        if wanted:
            raise wanted
        if actions[0].do == "show_red" and p.state == "checking" and not told:
            self.tell(line, "fact.checking", fact_id=p.id, by="ears")

    def start_try(self, line: Line, p: Point, doubt, step: dict) -> None:
        name = step["engine"]
        ear = self.by_name.get(name)
        if ear is None:                                  # no judge yet: no vote
            self.at(self.now, line, lambda: self.act(line, p, doubt, doubt.heard(name, None, self.now, False)))
            return
        longer = step["clip"] == "longer"
        begin = max(self.now, line.item["end_ms"] + EDGE_MS + LONGER_MS) if longer else self.now     # the longer clip must have been spoken first
        got = self.hear(ear, line, longer)
        got = {**got, "text": named(got.get("text", ""), line.item["lang"])}
        words = "error" not in got and got["text"].strip() != "" and not wrong_script(got["text"], line.item["lang"])
        ok = words or "error" not in got and got["text"].strip() == "" and p.kind == "word" and p.readings[1].text == ""       # it heard nothing either
        vote = self.vote(line, p, got["text"], longer) if words else None
        if vote == CANNOT_TELL:
            vote, ok = None, False
        self.at(begin + int(got["ms"]), line, lambda: self.act(line, p, doubt, doubt.heard(name, vote, self.now, ok)))

    def vote(self, line: Line, p: Point, text: str, longer: bool) -> int | None:
        """Which reading this answer supports. A value nobody heard before becomes a new reading."""
        lang = line.item["lang"]
        if longer:
            text = only_the_line(text, [r.line for r in p.readings], lang)
        if p.kind == "name":
            _, known = next((k, r) for k, r in enumerate(p.readings) if r.fact is not None)
            words = word_at(known.line, known.fact.start, known.fact.end, text, lang)
            for k, r in enumerate(p.readings):
                if r.text and same_name(words, r.text, lang):
                    return k
            if not words:
                return self.nothing(p, words, text)
            p.readings.append(Reading(Fact("name", words, text=words, start=(at := max(0, text.find(words))), end=at + len(words)), words, text))
            return len(p.readings) - 1
        if p.kind == "word":
            words = word_at(line.base, *p.place, text, lang)
            for k, r in enumerate(p.readings):
                if like(key_facts.fold(words, lang), key_facts.fold(r.text, lang)) >= 0.8:
                    return k
            if not words:
                return self.nothing(p, words, text)
            p.readings.append(Reading(Fact("word", words, text=words), words, text))
            return len(p.readings) - 1
        k, known = next((k, r) for k, r in enumerate(p.readings) if r.fact is not None)
        base = read(known.line, lang)
        words = word_at(known.line, known.fact.start, known.fact.end, text, lang)
        listed = next((f for f in base if (f.start, f.end, f.kind) == (known.fact.start, known.fact.end, known.fact.kind)), None)
        if p.kind == "not" and not listed and not any(f.kind == "not" for f in read(known.fact.text, lang)):
            return self.maybe_not(p, k, words, text, lang)
        if listed:
            fact = value_at(listed, base, read(text, lang))
            if fact is listed:
                return k
        elif like(key_facts.fold(words, lang), key_facts.fold(known.fact.text, lang)) >= 0.8:
            return k                                     # a number word the line alone does not call a fact: the words at its place decide
        else:
            fact = next(iter(read(words, lang)), None)
        if fact is None:
            return self.nothing(p, words, text)
        for k, r in enumerate(p.readings):
            if r.fact is not None and same(r.fact, fact):
                return k
        words = self.with_it(line.first, *change(line.first, None, text, fact, lang)) if p.missing else fact.text
        p.readings.append(Reading(fact, words, text))
        return len(p.readings) - 1

    def maybe_not(self, p: Point, k: int, words: str, text: str, lang: str) -> int | None:
        """مديفيد may be مو ديفيد. A "not" right beside the name says so, the name alone says no, and such a word again says nothing."""
        at = text.find(words) if words else -1
        near = lambda f: at >= 0 and f.start < at + len(words) and at - 2 <= f.end
        if f := next((f for f in read(text, lang) if f.kind == "not" and near(f)), None):
            a, b = min(f.start, at), max(f.end, at + len(words))
            p.readings[k] = Reading(f, text[a:b], text, p.readings[k].ears, whole=True)
            return k
        return CANNOT_TELL if any(map(near, may_hold_a_not(text, lang))) else self.nothing(p, words, text)

    def nothing(self, p: Point, words: str, text: str) -> None:
        """An ear that hears no such thing at this place: a reading of its own, once for the point, because a question may have to name it."""
        if not any(r.fact is None for r in p.readings):
            p.readings.append(Reading(None, words, text))

    def pick(self, p: Point, vote: int | None) -> int:
        return next(k for k, r in enumerate(p.readings) if r.fact is None) if vote is None else vote

    def change_to(self, line: Line, p: Point, vote: int | None) -> None:
        k = self.pick(p, vote)
        if k == 0:
            p.now, p.edit = 0, None
            return
        r, first = p.readings[k], p.readings[0]
        if r.whole:
            p.edit, p.now, line.corrected = (*p.place, r.text), k, True
            return
        here = first.fact if not p.missing and line.origin == "ear1" else None if p.missing else Fact(p.kind, None, text=line.base[p.place[0]:p.place[1]], start=p.place[0], end=p.place[1])
        p.place, p.edit = change(line.base, here, r.line, r.fact, line.item["lang"])
        p.now, line.corrected = k, True

    def both(self, line: Line, p: Point, votes: list) -> None:
        word, mark = OR[line.item["lang"]]
        names = [p.readings[self.pick(p, v)].text for v in votes]
        a, b = p.place
        p.edit = (a, b, f" {word} ".join(n for n in names if n) + mark)
