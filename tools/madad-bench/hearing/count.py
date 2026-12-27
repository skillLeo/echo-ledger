"""Counts what live.py wrote down: one table for each kind of talk, every engine alone, two ears together, and switch or stay.

    python3 count.py <calls> <answers> [--today soniox] [--engines soniox,assemblyai] [--out table.md] [--look 20 --look-out <file>]

Words, facts and the rule for a switch are the bench's own (counting, bench_score, match.add_up, match.Rules.together, winner.compare).
Only the letters are counted here. MADAD_RULES gives the rules as the app ships them.

  wrong words in 100       numbers that were written another way (15, fifteen) are no mistake; the second voice of "overlap" counts as wrong words
  wrong letters in 100     without spaces, dots and vowel signs, and only outside of the facts: 15 and fifteen share no letter, and facts have their own column
  wrong facts              a number, price, date, time, name or "not" that stands there and is wrong, or that nobody said. In brackets: without names
  facts gone               said, and not on the screen
  first word, settled      from the first sound of a sentence to its first word; from its last sound to its last final word
  two ears                 the bench's way of a line: what both agree on stays white, else a red line. "shown" are wrong facts of the first ear that are
                           now marked, repaired or gone; "needless" are red lines on facts that were right

An engine is compared with today's on the sentences that both heard. --look writes mistakes with their sentences into a file, to be read by a person: these
are invented sentences, and still they are never printed."""
from __future__ import annotations

import argparse
import json
import random
import sys
from collections import Counter
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path[:0] = [p for p in (str(HERE), str(HERE.parent), str(HERE.parent / "match")) if p not in sys.path]
import counting  # noqa: E402
import match  # noqa: E402
import winner  # noqa: E402
from bench_score import said_facts  # noqa: E402
import finished  # noqa: E402
import live  # noqa: E402
from live import by_sentence  # noqa: E402

ENGINES = {**live.ENGINES, **finished.ENGINES}

NAMES = ("name", "new name")
SILENT, GONE = ("wrong", "never said"), ("lost", "part lost")


def kind(folder: str) -> type[live.Engine]:
    """The engine of a folder of answers: its name, and behind it the setting that was chosen."""
    return ENGINES[next(k for k in sorted(ENGINES, key=len, reverse=True) if folder == k or folder.startswith(k + "-"))]


def distance(a: str, b: str) -> int:
    before = list(range(len(b) + 1))
    for i, x in enumerate(a, 1):
        now = [i]
        for j, y in enumerate(b, 1):
            now.append(min(before[j] + 1, now[-1] + 1, before[j - 1] + (x != y)))
        before = now
    return before[-1]


def letters(row: dict, verdicts: list) -> tuple[int, int]:
    """Wrong letters and letters, outside of the facts. A fact that is gone has no place on the screen: only its words in the truth are left out."""
    said = [(v.said.start, v.said.end) for v in verdicts if v.said is not None]
    shown = [v.place for v in verdicts if v.place and v.text]

    def rest(text: str, places: list[tuple[int, int]]) -> str:
        return "".join(w.word for w in counting.words(text, row["lang"]) if not any(w.start < b and a < w.end for a, b in places))
    truth, heard = rest(row["truth"], said), rest(row["heard"], shown)
    return distance(truth, heard), len(truth)


def load(calls: Path, answers: Path, engines: list[str] | None) -> tuple[dict[str, dict], dict[str, dict[str, dict]]]:
    """The calls by name, and for each engine what it heard of each call, sentence by sentence."""
    known = {c["call"]: c for c in (json.loads(p.read_text(encoding="utf-8")) for p in sorted(calls.glob("*.json")))}
    heard = {}
    for folder in sorted(p for p in answers.iterdir() if p.is_dir() and (not engines or p.name in engines)):
        for p in sorted(folder.glob("*.json")):
            a = json.loads(p.read_text(encoding="utf-8"))
            if a["call"] in known:
                call = known[a["call"]]
                e = ENGINES[a["engine"]](call["talk"], a["choice"])
                heard.setdefault(folder.name, {})[a["call"]] = {"usd": a["usd"], "model": a["model"], "lines": by_sentence(e, a["said"], call["lines"])}
    return known, heard


def rows_of(call: dict, heard: dict) -> list[dict]:
    return [{"clip": l["id"], "lang": l["lang"], "truth": l["text"], "truth_facts": l["facts"], "words": l["words"], "heard": h["text"], "marked": [], "names": True, "condition": call["sound"],
             "first_ms": h["first_ms"], "settled_ms": h["settled_ms"], "ms": l["end_ms"] - l["start_ms"]} for l, h in zip(call["lines"], heard["lines"], strict=True)]


def alone(rules, rows: list[dict]) -> dict:
    s, n, by_sound = match.add_up(rules, rows), Counter(), {}
    for r in rows:
        c = rules.judge(r)
        wrong, all_ = letters(r, c.facts)
        n["letters wrong"] += wrong
        n["letters"] += all_
        n["empty"] += not r["heard"]
        w = by_sound.setdefault(r["condition"], [0, 0])
        w[0] += c.wrong_words
        w[1] += c.words
        for v in c.facts:
            group = "name" if v.kind in NAMES else "other"
            n[f"said {group}"] += v.said is not None
            n[f"silent {group}"] += v.verdict in SILENT
            n[f"gone {group}"] += v.verdict in GONE
    return {**s, **{k: n[k] for k in ("said name", "said other", "silent name", "silent other", "gone name", "gone other", "empty")},
            "letters wrong %": round(100 * n["letters wrong"] / max(1, n["letters"]), 1), "by sound": {k: round(100 * a / max(1, b), 1) for k, (a, b) in by_sound.items()},
            "first": [match.middle([r["first_ms"] for r in rows], p) for p in (0.5, 0.95)], "settled": [match.middle([r["settled_ms"] for r in rows], p) for p in (0.5, 0.95)]}


def together(rules, a: list[dict], b: list[dict], names: tuple[str, str]) -> dict:
    """Two live ears for the same line. What stood wrong and unmarked with the first ear alone, and what stands there now."""
    n = Counter()
    for x, y in zip(a, b, strict=True):
        n["before"] += sum(v.verdict in SILENT for v in rules.judge(x).facts)
        got = [{"engine": e, "text": r["heard"], "ms": max(0, r["settled_ms"] or 0)} for e, r in zip(names, (x, y))]
        c = {"id": x["clip"], "lang": x["lang"], "ms": x["ms"] + 600, "text": x["truth"], "facts": x["truth_facts"], "words": x["words"], "sound": x["condition"]}
        for r in rules.together(c, *got):
            for v in rules.judge({**r, "names": True}).facts:
                n["said"] += v.said is not None
                n["after"] += v.verdict in SILENT
                n["marked"] += v.verdict == "marked"
                n["needless"] += v.verdict == "right" and v.red
                n["gone"] += v.verdict in GONE
    return {**n, "shown": n["before"] - n["after"]}


def table(rules, talk: str, known: dict, heard: dict, today: list[str], pairs: bool = True) -> str:
    calls = {e: {c for c in got if known[c]["talk"] == talk} for e, got in heard.items()}
    here = [e for e in heard if calls[e]]
    if not here:
        return ""
    everyone = set.intersection(*(calls[e] for e in here))
    if not everyone:
        return f"## {talk}\n\nNo call was heard by all of {', '.join(here)}.\n"
    rows = {e: [r for c in sorted(everyone) for r in rows_of(known[c], heard[e][c])] for e in here}
    some, one = rows[here[0]], {e: alone(rules, rows[e]) for e in here}
    minutes = sum(known[c]["ms"] for c in everyone) / 60000
    out = [f"## {talk}", "", f"{len(everyone)} calls, {len(some)} sentences, {sum(len(r['truth_facts']) for r in some)} facts, {minutes:.0f} minutes. Computer voices only: not yet checked with real people.", "",
           "| engine | wrong words in 100 (from, to) | wrong letters in 100 | wrong facts (without names) | facts gone (without names) | sentences without a word | first word s, middle / 95 of 100 | settled s, middle / 95 of 100 | US$ an hour |", "|---|---|---|---|---|---|---|---|---|"]
    seconds = lambda two: " / ".join("–" if x is None else f"{x / 1000:.1f}" for x in two)
    for e in sorted(here, key=lambda e: one[e]["words wrong %"]["%"]):
        s, w = one[e], one[e]["words wrong %"]
        usd = kind(e).usd
        out.append(f"| {e}{' (today)' if e in today else ''} | {w['%']} ({w['from']}, {w['to']}) | {s['letters wrong %']} | {s['silent name'] + s['silent other']} ({s['silent other']}) of {s['said name'] + s['said other']} | "
                   f"{s['gone name'] + s['gone other']} ({s['gone other']}) | {s['empty']} | {seconds(s['first'])} | {seconds(s['settled'])} | {usd:.2f} |")
    sounds = [x for x in ("clean", "phone", "street", "overlap") if any(x in one[e]["by sound"] for e in here)]
    out += ["", "Wrong words in 100, each sound alone:", "", f"| engine | {' | '.join(sounds)} |", "|---|" + "---|" * len(sounds), *(f"| {e} | " + " | ".join(str(one[e]["by sound"].get(x, "–")) for x in sounds) + " |" for e in here), ""]
    for t in (t for t in today if t in here):
        for e in (e for e in here if e not in today):
            yes, why = winner.compare(one[t]["by sentence"], one[e]["by sentence"], 1 - (1 - winner.SURE) / max(1, len(here) - len(today)))
            out.append(f"- **{e} in place of {t}: {'SWITCH' if yes else 'STAY'}.** {why}.")
    if pairs:
        ears = [e for e in here if kind(e) in live.ENGINES.values()]
        two = [(a, b) for a in ears for b in ears if a in today and kind(a).key != kind(b).key]          # two ears of one company make the same mistakes
        if two:
            out += ["", "Two live ears together (the first one writes, the second one checks):", "", "| first + second | wrong facts of the first alone | shown by the second | still wrong and unmarked | needless red lines, of facts said | US$ an hour |", "|---|---|---|---|---|---|"]
        for a, b in two:
            p = together(rules, rows[a], rows[b], (a, b))
            usd = kind(a).usd + kind(b).usd
            out.append(f"| {a} + {b} | {p['before']} | {p['shown']} | {p.get('after', 0)} | {p.get('needless', 0)} of {p.get('said', 0)} | {usd:.2f} |")
    return "\n".join(out) + "\n"


def look(rules, known: dict, heard: dict, many: int) -> str:
    """Mistakes to read by eye: is the engine wrong, or do we only not know its way to write?"""
    out = []
    for e, got in heard.items():
        for talk in sorted({known[c]["talk"] for c in got}):
            found = [(r, v) for c in sorted(got) if known[c]["talk"] == talk for r in rows_of(known[c], got[c]) for v in rules.judge(r).facts if v.verdict in SILENT + GONE]
            random.Random(f"{talk}").shuffle(found)
            out += [f"## {e}, {talk}: {len(found)} mistakes, {min(many, len(found))} of them", ""]
            out += [f"- {v.verdict}, {v.kind}, said {v.said and (v.said.value, v.said.unit)}, shown {v.shown and (v.shown.value, v.shown.unit)} [{v.text}] ({r['condition']}, {r['clip']})\n  - said: {r['truth']}\n  - heard: {r['heard']}" for r, v in found[:many]] + [""]
    return "\n".join(out)


def main(argv: list[str] | None = None) -> int:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("calls", type=Path)
    ap.add_argument("answers", type=Path)
    ap.add_argument("--today", type=lambda s: s.split(","), default=["soniox", "assemblyai-now"], help="soniox: what Madad hears with; assemblyai-now: the captions of customers; for finished calls scribe-v2, whisper, assemblyai-3.5")
    ap.add_argument("--engines", type=lambda s: s.split(","))
    ap.add_argument("--no-pairs", action="store_true")
    ap.add_argument("--out", type=Path)
    ap.add_argument("--look", type=int, default=0)
    ap.add_argument("--look-out", type=Path)
    a = ap.parse_args(argv)
    if a.look and not a.look_out:
        ap.error("--look needs --look-out: sentences are not printed")
    known, heard = load(a.calls, a.answers, a.engines)
    rules = match.Rules()
    talks = [t for t in ("ar", "ur", "en", "ur-en", "ar-en") if any(c["talk"] == t for c in known.values())]
    spent = {e: sum(x["usd"] for x in got.values()) for e, got in heard.items()}
    text = "\n".join([f"Rules: {match.whose_rules()}. Asked for these tables: " + ", ".join(f"{e} US${v:.2f}" for e, v in spent.items()) + ".", "", *filter(None, (table(rules, t, known, heard, a.today, not a.no_pairs) for t in talks))])
    if a.look:
        a.look_out.write_text(look(rules, known, heard, a.look), encoding="utf-8")
    if a.out:
        a.out.write_text(text, encoding="utf-8")
    print(text)
    return 0


if __name__ == "__main__":
    sys.exit(main())
