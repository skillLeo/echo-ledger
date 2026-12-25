"""From the messages of a call (docs/MADAD_CONTRACT.md) to rows for the scorer. The bench judges only what a reader has on its screen,
so the rules of the path under test never touch the count: a stand-in, the relay, the app and a saved call all come in by this door.
    rows, reds = score_rows(read_call(messages), truth)"""
from __future__ import annotations

from dataclasses import dataclass, field

from common import key_facts

RED = ("checking", "ask", "unsure")
OPEN = ("moving", "held", "checking")


def from_u16(text: str, place: list[int]) -> tuple[int, int]:
    """The contract counts like JavaScript (UTF-16), Python counts characters: they differ after an emoji."""
    if text.isascii() or not any(ord(c) > 0xFFFF for c in text):
        return place[0], place[1]
    at, table = 0, {}
    for i, c in enumerate(text):
        table[at] = i
        at += 2 if ord(c) > 0xFFFF else 1
    table[at] = len(text)
    return table[place[0]], table[place[1]]          # a place inside a letter is a mistake of the sender: KeyError


def to_u16(text: str, a: int, b: int) -> list[int]:
    units = lambda s: len(s.encode("utf-16-le")) // 2
    return [units(text[:a]), units(text[:b])]


@dataclass
class Line:
    rec: dict
    words_ms: int | None = None            # when the first word was on the screen
    final_ms: int | None = None
    settled_ms: int | None = None
    done_ms: int | None = None             # when nothing in it was open any more
    red: dict = field(default_factory=dict)    # fact id -> {"from", "until", "end"}


@dataclass
class Call:
    header: dict = field(default_factory=dict)
    lines: dict[str, Line] = field(default_factory=dict)
    seq: int = 0
    lost: int = 0          # numbers that never came
    repeats: int = 0
    end_ms: int = 0


def read_call(messages) -> Call:
    c = Call()
    for m in messages:
        if "madad_call" in m:
            c.header = m
            continue
        if m["type"] != "call.snapshot":
            if m["seq"] <= c.seq:
                c.repeats += 1
                continue
            c.lost += m["seq"] - c.seq - 1
            c.seq = m["seq"]
        c.end_ms = max(c.end_ms, m["at_ms"])
        if m["type"] == "line.gone":
            c.lines.pop(m["data"]["line_id"], None)
        rec = m["data"].get("line")
        if rec is None:
            continue
        line = c.lines.get(rec["id"])
        if line is None:
            line = c.lines[rec["id"]] = Line(rec)
        elif rec["rev"] <= line.rec["rev"]:
            continue
        line.rec, now = rec, m["at_ms"]
        if m["type"] == "line.words" and line.words_ms is None and rec["shown"]["text"].strip():
            line.words_ms = now
        if m["type"] == "line.final":
            line.final_ms = now
            line.words_ms = now if line.words_ms is None else line.words_ms
        if m["type"] == "line.settled":
            line.settled_ms = now
        line.done_ms = None if rec["state"] in OPEN else now if line.done_ms is None else line.done_ms
        for f in rec["facts"]:
            r = line.red.get(f["id"])
            if f["state"] in RED and r is None:
                line.red[f["id"]] = {"from": now, "until": None, "end": f["state"], "in_heard": f.get("in_heard"), "missing": "heard" in f.get("missing", []), "kind": f["kind"]}
            elif r is not None:
                r["end"] = f["state"]
                r["until"] = now if f["state"] != "checking" and r["until"] is None else r["until"]
    return c


def on_screen(rec: dict) -> tuple[str, list, list]:
    """The shown words, the places with a red line and the grey ones with "Not checked". Where a question stands ("15% or 50%?") the
    first reading takes its place for the count, under its mark: a question is never counted as the right answer."""
    text, red, grey = rec["shown"]["text"], [], []
    places = sorted(((*from_u16(text, f["in_shown"]), f) for f in rec["facts"] if f.get("in_shown") and f["state"] != "clear"), key=lambda p: p[:2])
    out, at = "", 0
    for a, b, f in places:
        if a < at:                                  # two facts on the same words: one place, already marked
            (grey if f["state"] in ("held", "not_checked") else red).append([len(out) - 1, len(out)] if out else [0, 1])
            continue
        words = f["readings"][0]["text"] if f["state"] == "ask" and f.get("readings") else text[a:b]
        out += text[at:a]
        (grey if f["state"] in ("held", "not_checked") else red).append([len(out), len(out) + len(words)])
        out += words
        at = b
    return out + text[at:], red, grey


def together(lines: list[Line], truth: list[dict]) -> list[tuple[list[Line], list[dict]]]:
    """Lays the app's lines beside what was said, by time: the app cuts lines where it wants, one line may hold two sentences and the
    other way round. They belong together when they share at least 40% of the shorter one."""
    both = [(l.rec["start_ms"], l.rec.get("end_ms", l.rec["start_ms"]), 0, l) for l in lines] + [(t["start_ms"], t["end_ms"], 1, t) for t in truth]
    parent = list(range(len(both)))

    def root(i):
        while parent[i] != i:
            i = parent[i]
        return i
    order = sorted(range(len(both)), key=lambda i: both[i][:3])
    for x, i in enumerate(order):
        for j in order[x + 1:]:
            if both[j][0] >= both[i][1]:
                break
            if both[i][2] != both[j][2]:
                shared = min(both[i][1], both[j][1]) - max(both[i][0], both[j][0])
                if shared >= 0.4 * max(1, min(both[i][1] - both[i][0], both[j][1] - both[j][0])):
                    parent[root(j)] = root(i)
    groups: dict[int, tuple[list, list]] = {}
    for i in order:
        groups.setdefault(root(i), ([], []))[both[i][2]].append(both[i][3])
    return list(groups.values())


def score_rows(call: Call, truth: list[dict], base: dict, side: str = "them") -> tuple[list[dict], list[dict]]:
    """rows for the scorer (what stands on the screen at the end), and one entry for every red line of the call."""
    rows, reds = [], []
    for lines, said in together([l for l in call.lines.values() if l.rec["side"] == side], truth):
        lang = said[0]["lang"] if said else lines[0].rec.get("lang", "en")
        text, red, grey, first, first_red, second, own = "", [], [], "", [], [], [[], []]
        for l in lines:
            shown, r, g = on_screen(l.rec)
            text, first = (text + "\n" if text else ""), (first + "\n" if first else "")
            red += [[a + len(text), b + len(text)] for a, b in r]
            grey += [[a + len(text), b + len(text)] for a, b in g]
            heard = l.rec.get("heard", l.rec["shown"])["text"]
            for x in l.red.values():
                place = from_u16(heard, x["in_heard"]) if x["in_heard"] else None
                first_red.append((x, l, (place[0] + len(first), place[1] + len(first)) if place else None))
            text, first = text + shown, first + heard
            second += [l.rec["ear2"]["text"]] if l.rec.get("ear2", {}).get("text") else []
            for k, x in enumerate(l.rec.get("as heard", ())):              # before the names list was asked: what an ear can do alone
                own[k] += [x] if x else []
        what = "\n".join(t["truth"] for t in said)
        rows.append({**base, "lang": lang, "clip": "+".join(t["clip"] for t in said) or "nothing was said", "set": "+".join(sorted({t["set"] for t in said})),
                     "truth": what, "truth_facts": [f for t in said for f in t["truth_facts"]], **({"words": [w for t in said for w in t["words"]]} if all(t.get("words") is not None for t in said) else {}), **({"names": True} if any(t.get("names") for t in said) else {}), "heard": text, "marked": red, "not checked": grey, "ear1": "\n".join(own[0]) or first, "ear2": "\n".join(own[1] or second),
                     "first_word_ms": min((l.words_ms - l.rec["start_ms"] for l in lines if l.words_ms is not None), default=None),
                     "settled_ms": max((l.settled_ms - l.rec["end_ms"] for l in lines if l.settled_ms is not None), default=None),
                     "done_ms": max((l.done_ms - l.rec["end_ms"] for l in lines if l.done_ms is not None), default=None)})
        real, seen = key_facts.read(what, lang), key_facts.read(first, lang)
        wrong = key_facts.compare_facts(real, seen)
        bad_names = []
        if rows[-1].get("names"):
            from bench_score import judge
            bad_names = [v.place for v in judge({**rows[-1], "heard": first, "marked": []}).facts if v.kind in ("name", "new name") and v.verdict != "right" and v.place]
        for x, l, place in first_red:
            useful = x["kind"] == "name" and bool(place) and any(a < place[1] and place[0] < b for a, b in bad_names) or any((d.second and place and d.second.start < place[1] and place[0] < d.second.end) or (d.second is None and x["missing"]) for d in wrong)
            reds.append({**{k: base[k] for k in base if k in ("engine", "condition", "family", "voice")}, "lang": lang, "line": l.rec["id"], "end": x["end"],
                         "ms": None if x["until"] is None else x["until"] - x["from"], "useful": useful})
    return rows, reds
