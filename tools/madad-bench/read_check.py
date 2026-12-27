"""A round without sound: thousands of new sentences, their true facts known, given to the rules alone. It finds the rules' own holes in
seconds, before any engine is asked, and it costs nothing.

    python3 read_check.py 1000 [--start 1] [--groups ar,ur] [--rows out.json]        with MADAD_RULES: the rules as the app ships them

Six questions about every sentence:
    words          read as people say it: "fifteen thousand riyals"
    digits         read as engines write it: "15,000 riyals", "SAR 15,000", "15k riyals"
    ears agree     the first ear wrote words, the second digits, both are right: no red line may come
    ears differ    the second ear has one wrong value, or lost the "not": the red line must come, and on that fact
    translated     the right translation, in both directions: no red line may come
    mistranslated  the translation has one wrong value, or lost the "not": the red line must come, and on that fact
What goes wrong only because a text was misread is counted as well: for the user it is the same mistake."""
from __future__ import annotations

import argparse
import json
import random
import re
import sys
from collections import Counter, defaultdict

from common import RULES, facts_of, key_facts
from new_sentences import GROUPS, draw, other, say, swapped, written

ASKED = ("words", "digits", "ears agree", "ears differ", "translated", "mistranslated")
# The rules keep "SAR" apart from "riyal" (there are more riyals than the Saudi one) and take both for the same when they compare. So does this check.
COIN = {"SAR": "riyal", "AED": "dirham", "USD": "dollar", "GBP": "pound", "PKR": "rupee", "KWD": "dinar"}
MEANS = {"words": "wrong", "digits": "wrong", "ears agree": "false red line", "ears differ": "silent", "translated": "false red line", "mistranslated": "silent"}


def plain(facts: list) -> list:
    return [[kind, value, COIN.get(unit, unit)] for kind, value, unit in facts]


def named(f: list) -> str:
    return f[0] if f[1] is None or f[0] in ("amount", "percent", "number", "duration", "date", "time", "code", "month", "not") else f"{f[0]} {f[1]}"


# Urdu has one word for tomorrow and yesterday, and one for the day behind each. English and Arabic say which.
DAYS = {"kal": ("tomorrow", "yesterday"), "parson": ("day after tomorrow", "day before yesterday")}


def same_fact(true: list | None, got: list | None) -> bool:
    """"We leave in the morning and arrive at half past four": the morning belongs to the leaving. Nobody said it for the hour, so the reader may."""
    if not true or not got or true[0] != got[0]:
        return False
    if true[0] == "time":
        return true[1] == got[1] and true[2] in (None, got[2])
    return true == got or true[0] == "day" and (true[1] in DAYS.get(got[1], ()) or got[1] in DAYS.get(true[1], ()))


def misread(true: list, got: list, pieces: list[str]) -> str:
    """The same hole in a hundred sentences is one hole: what the lost fact looked like, and what was read in its place. Two "not" need two."""
    left, lost = list(got), []
    for f, p in zip(true, pieces):
        at = next((k for k, g in enumerate(left) if same_fact(f, g)), None)
        if at is None:
            lost.append((f, re.sub(r"[\d٠-٩۰-۹]+", "9", p)))
        else:
            left.pop(at)
    new = " + ".join(sorted({named(f) for f in left})) or "nothing"
    if not lost:
        return f"nothing was there -> {new}"
    how = {p if "9" in p else "in words" for _, p in lost}
    return f"{' + '.join(sorted({named(f) for f, _ in lost}))} ({' + '.join(sorted(how))}) -> {new}"


def changed(true: list, wrong: list | None) -> str:
    if wrong is None:
        return f'{true[0]}: lost' if true[0] == "not" else f"{true[0]} {true[1]}: lost"
    if true[2] != wrong[2]:
        return f"{true[0]}: another {'coin' if true[0] == 'amount' else 'unit'}"
    if true[0] in ("amount", "percent", "number"):
        a, b = true[1], wrong[1]
        if b in (a * 10, a / 10):
            return f"{true[0]}: a nought {'more' if b > a else 'less'}"
        size = 1000 if a % 1000 == 0 else 100 if a % 100 == 0 else 10 if true[0] == "amount" else 1
        return f"{true[0]}: {'fifteen for fifty' if b // size in swapped(a // size) else 'a little more or less'}"
    return f"{true[0]}: another one"


def on_it(doubts: list, true: list, wrong: list | None) -> bool:
    """A red line on this very fact, not somewhere in the line."""
    fact = lambda f: f and plain([[f.kind, f.value, f.unit]])[0]
    return any(same_fact(true, fact(d.first)) or same_fact(true, fact(d.second)) or wrong is not None and (same_fact(wrong, fact(d.first)) or same_fact(wrong, fact(d.second))) for d in doubts)


def ask(s, lang: str, r: random.Random) -> list[tuple[str, str | None, dict]]:
    """(question, the hole or None, what a person needs to see it) for one sentence. Names are no facts for the reader: it must read nothing in them."""
    out, pieces, own = [], {}, {}
    real = [k for k, f in enumerate(s.facts) if f[0] != "name"]
    known = [s.facts[k] for k in real]
    for how, f in (("words", say), ("digits", written)):
        pieces[how] = []
        own[how] = s.text(f, r=random.Random(r.random()), pieces=pieces[how])
        got = plain(facts_of(own[how], lang))
        out.append((how, None if len(got) == len(known) and all(map(same_fact, known, got)) else misread(known, got, [pieces[how][k] for k in real]), {"text": own[how], "facts": known, "read": got}))
    if not real:
        return out
    at = r.choice(real)
    true = s.facts[at]
    wrong = other(true, s.said_in[at], r) if true[0] not in ("not", "per") else None
    try_wrong = true[0] != "per"
    facts = [wrong if k == at and wrong else f for k, f in enumerate(s.facts)]
    bad = s.text(written, facts=facts, lost=true[0] == "not", r=random.Random(r.random()))

    def pair(question: str, first: str, second: str, a: str, b: str, right: bool) -> None:
        doubts = key_facts.compare(first, second, a, b)
        show = {"first": first, "second": second, "lang": a, "second_lang": b, "red lines": [[d.kind, d.first and d.first.text, d.second and d.second.text, d.reason] for d in doubts]}
        if right:
            hole = " + ".join(sorted({f"{d.kind}: {d.reason}" for d in doubts})) if doubts else None
        else:
            hole = None if on_it(doubts, true, wrong) else changed(true, wrong) + (" (a red line, but on another fact)" if doubts else "")
            show.update({"true": true, "wrong": wrong})
        out.append((question, hole, show))
    pair("ears agree", own["words"], own["digits"], lang, lang, True)
    if try_wrong:
        pair("ears differ", own["words"], bad, lang, lang, False)
    if s.english:
        style = r.choice([say, written])
        good = s.text(style, "english", r=random.Random(r.random()))
        source = own[r.choice(["words", "digits"])]
        pair("translated", source, good, lang, "en", True)
        pair("translated", good, source, "en", lang, True)
        if try_wrong:
            pair("mistranslated", source, s.text(style, "english", facts=facts, lost=true[0] == "not", r=random.Random(r.random())), lang, "en", False)
            pair("mistranslated", good, bad, "en", lang, False)
    return out


def look(n: int, start: int, groups: list[str]) -> dict:
    out = {}
    for group in groups:
        r = random.Random(f"read {start} {group}")
        asked, holes = Counter(), defaultdict(list)
        for s in draw(group, n, r, set()):
            for question, hole, show in ask(s, GROUPS[group], r):
                asked[question] += 1
                if hole:
                    holes[question, hole].append(show)
        out[group] = (asked, holes)
    return out


def table(result: dict) -> str:
    lines = ["| |" + "".join(f" {q} |" for q in ASKED), "|---|" + "---|" * len(ASKED)]
    for group, (asked, holes) in result.items():
        bad = Counter()
        for (q, _), cases in holes.items():
            bad[q] += len(cases)
        lines.append(f"| {group} |" + "".join(f" {bad[q]} of {asked[q]} ({100 * bad[q] / asked[q]:.1f}%) |" if asked[q] else " |" for q in ASKED))
    return "\n".join(lines)


if __name__ == "__main__":
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("n", type=int)
    ap.add_argument("--start", type=int, default=1, help="another number gives other sentences")
    ap.add_argument("--groups", default=",".join(GROUPS), type=lambda s: s.split(","))
    ap.add_argument("--rows", help="write examples of every hole to this file")
    ap.add_argument("--examples", type=int, default=1, help="how many to print")
    ap.add_argument("--keep", type=int, default=5, help="how many to write to --rows for every hole")
    a = ap.parse_args()
    result = look(a.n, a.start, a.groups)
    print(f"rules: {RULES or 'the Python reference'} · start {a.start} · {a.n} sentences for each kind of talk\n\n{table(result)}")
    for group, (asked, holes) in result.items():
        for (q, hole), cases in sorted(holes.items(), key=lambda k: (ASKED.index(k[0][0]), -len(k[1]))):
            print(f"\n{group} · {q} · {MEANS[q]} · {len(cases)} x {hole}")
            for c in cases[: a.examples]:
                print("    " + "\n    ".join(f"{k}: {v if isinstance(v, str) else json.dumps(v, ensure_ascii=False)}" for k, v in c.items() if k not in ("lang", "second_lang")))
    if a.rows:
        rows = [{"group": g, "question": q, "means": MEANS[q], "hole": hole, "how often": len(cases), **c} for g, (_, holes) in result.items() for (q, hole), cases in holes.items() for c in cases[: a.keep]]
        with open(a.rows, "w", encoding="utf-8") as f:
            json.dump({"rules": RULES, "start": a.start, "sentences for each kind of talk": a.n, "rows": rows}, f, ensure_ascii=False, indent=1)
        print(f"\n{len(rows)} rows -> {a.rows}", file=sys.stderr)
