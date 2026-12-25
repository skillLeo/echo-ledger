"""The tables of the bench, from rows (what was said, what stands on the screen, where the red lines are). counting.py judges every line, this
file adds up: one table for each kind of talk, never one average, and beside every percentage how many facts it rests on and its 95% range.
    python3 bench_score.py [--json table.json] runs/<name>/rows.jsonl [more rows.jsonl ...]

The two numbers that belong together: how many of the facts that stand there without a red line are right, and how many of the facts that were
said stand there at all. An engine that writes nothing makes no mistake in the first one and gets 0 in the second one.
Facts are counted by sentence: when four voices read the same sentence, its facts count four times in the percentages, but only once in the range
and at the gate, because the same words fail for the same reason."""
from __future__ import annotations

import json
import math
import re
import sys
from collections import Counter, defaultdict
from functools import lru_cache
from pathlib import Path

from common import CLEAN_ONLY, facts_of, key_facts
from counting import DANGEROUS, GONE, UNWARNED, Verdict, count
from score import mark_places, middle

NEED = 300                  # so many facts without a single mistake prove 99 of 100


# ---------------------------------------------------------------- how sure a number is
def _beta(a: float, b: float, x: float) -> float:
    """The regularised incomplete beta function (Lentz's continued fraction)."""
    if x <= 0 or x >= 1:
        return float(x >= 1)
    if x > (a + 1) / (a + b + 2):
        return 1 - _beta(b, a, 1 - x)
    front = math.exp(math.lgamma(a + b) - math.lgamma(a) - math.lgamma(b) + a * math.log(x) + b * math.log(1 - x)) / a
    f, c, d = 1.0, 1.0, 0.0
    for i in range(400):
        k = i // 2
        top = 1.0 if i == 0 else k * (b - k) * x / ((a + 2 * k - 1) * (a + 2 * k)) if i % 2 == 0 else -(a + k) * (a + b + k) * x / ((a + 2 * k) * (a + 2 * k + 1))
        d = 1 / ((1 + top * d) or 1e-300)
        c = (1 + top / c) or 1e-300
        f *= c * d
        if abs(1 - c * d) < 1e-12:
            break
    return front * (f - 1)


@lru_cache(maxsize=20_000)
def _point(a: float, b: float, share: float) -> float:
    low, high = 0.0, 1.0
    for _ in range(50):
        x = (low + high) / 2
        low, high = (x, high) if _beta(a, b, x) < share else (low, x)
    return (low + high) / 2


def at_least(k: float, n: float, sure: float = 0.95) -> float:
    """The real rate is not below this, so sure (the exact way, Clopper and Pearson)."""
    return 0.0 if k <= 0 else _point(k, n - k + 1, 1 - sure)


def at_most(k: float, n: float, sure: float = 0.95) -> float:
    return 1.0 if k >= n else _point(k + 1, n - k, sure)


def share(good: int, n: int, different: int | None = None) -> dict | None:
    """A percentage with its number of facts and its 95% range."""
    if not n:
        return None
    m = min(n, different or n)
    return {"%": round(100 * good / n, 1), "from": round(100 * at_least(good * m / n, m, 0.975), 1), "to": round(100 * at_most(good * m / n, m, 0.975), 1), "good": good, "of": n}


def one_in_100(bad: int, shown: int, different: int | None = None) -> str:
    """The gate. Only "inside" passes. Between the two nothing is proven yet."""
    m = min(shown, different or shown)
    k = bad * m / shown if shown else 0
    if m and at_most(k, m) <= 0.01:
        return "inside 1 in 100"
    if m and at_least(k, m) > 0.01:
        return f"outside 1 in 100 ({bad} of {shown})"
    return f"not proven ({bad} of {shown}" + (f", {m} different facts)" if m < shown else ")")


def text(value) -> str:
    if isinstance(value, dict):
        return f"{value['%']} ({value['from']} to {value['to']}; {value['of']})"
    return "" if value is None else str(value)


# ---------------------------------------------------------------- one line
GLUED = re.compile("[وف]?(?:[بلك]|ال|لل)?")       # what Arabic writes onto the word behind it


def place_of(words: str, truth: str, at: int) -> int:
    """Where these words themselves stand, alone or with glued letters in front ("وما", "بخمسة"), never inside another word: "ما" is not in "تمام"."""
    for m in re.finditer(re.escape(words), truth[at:]):
        if GLUED.fullmatch(re.search(r"\w*$", truth[:at + m.start()])[0]) and not re.match(r"\w", truth[at + m.end():]):
            return at + m.start()
    return truth.index(words, at)


def said_facts(r: dict) -> list:
    """The facts of the truth as somebody wrote them down, each with its place: "words" says where, or the reader finds it."""
    truth, lang, out, at = r["truth"], r["lang"], [], 0
    if r.get("words") is not None:
        for (kind, value, unit), w in zip(r["truth_facts"], r["words"]):
            at = place_of(w, truth, at)
            out.append(key_facts.Fact(kind, value, unit, w, at, at + len(w)))
            at += len(w)
        for f in out:                       # "we leave in the morning and arrive at ten": the reader calls the ten "am", so on the screen that is no mistake
            if f.kind == "time" and not f.unit:
                f.also = [("time", x.value, x.unit) for x in key_facts.read(truth, lang) if x.kind == "time" and x.unit and x.start < f.end and f.start < x.end]
        return out
    found = key_facts.read(truth, lang)
    for kind, value, unit in r["truth_facts"]:
        k = next((i for i, f in enumerate(found) if (f.kind, f.value, f.unit) == (kind, value, unit)), None)
        f = found.pop(k) if k is not None else None
        out.append(key_facts.Fact(kind, value, unit, f.text, f.start, f.end, soft=f.soft) if f else key_facts.Fact(kind, value, unit))
    return out


JUDGED: dict[str, object] = {}              # a table asks for the same row again and again


def judge(r: dict):
    """The verdicts of one row. A grey "Not checked" is no warning: what is wrong under it stays unwarned."""
    lang = r["lang"]
    row = json.dumps([lang, r["truth"], r["heard"], r["truth_facts"], r.get("words"), r.get("marked", []), r.get("names", False)], ensure_ascii=False)
    if row not in JUDGED:
        JUDGED[row] = count(r["truth"], r["heard"], [f for f in said_facts(r) if not f.soft], mark_places(r["heard"], r.get("marked", []), lang)[0], lang, r.get("names", False))
    return JUDGED[row]


def alone(r: dict, ear: str = "ear1") -> dict:
    """The same line as one ear wrote it, before anybody checked it."""
    return {k: v for k, v in {**r, "heard": r.get(ear) or "", "marked": []}.items() if k != "not checked"}


def grey(r: dict, facts: list[Verdict]) -> int:
    places = mark_places(r["heard"], r.get("not checked", []), r["lang"])[0]
    return sum(f.verdict in UNWARNED and bool(f.place) and any(a < f.place[1] and f.place[0] < b for a, b in places) for f in facts)


# ---------------------------------------------------------------- one table
def numbers(rows: list[dict]) -> dict:
    """Everything that can be said about these rows. All rows are one kind of talk, one engine, one sound."""
    n, words, by_line, extra = Counter(), Counter(), defaultdict(lambda: [0, 0]), 0
    for r in rows:
        c = judge(r)
        words["all"] += c.words
        words["wrong"] += c.wrong_words
        words["letters"] += c.other_letters
        by_line[r["clip"]][0] += c.wrong_words
        by_line[r["clip"]][1] += c.words
        n["said"] += sum(f.said is not None for f in c.facts)
        n["grey"] += grey(r, c.facts)
        for f in c.facts:
            n[("still red" if f.red else "right") if f.verdict == "right" else f.verdict] += 1
            n["not understood"] += not f.understood
            n["dangerous"] += f.verdict in UNWARNED and f.kind in DANGEROUS
    # how many of the facts are different ones: voices that read the same sentence do not make it more
    once = {r["clip"]: len(r["truth_facts"]) for r in rows}
    part = sum(once.values()) / max(1, sum(len(r["truth_facts"]) for r in rows))
    bad, gone = sum(n[k] for k in UNWARNED), sum(n[k] for k in GONE)
    shown = n["right"] + bad
    different = lambda of: math.ceil(of * part)
    p, m = words["wrong"] / max(1, words["all"]), len(by_line)
    spread = 1.96 * math.sqrt(m / max(1, m - 1) * sum((w - p * k) ** 2 for w, k in by_line.values())) / max(1, words["all"])
    return {"lines": len(rows), "different sentences": len(once), "key facts said": n["said"],
            "right of the facts without a red line %": share(n["right"], shown, different(shown)),
            "right on the screen, of all facts said %": share(n["right"] + n["still red"], n["said"], different(n["said"])),
            "mistakes with a red line %": share(n["marked"], n["marked"] + bad + gone, different(n["marked"] + bad + gone)),
            "wrong price or not, no red line": n["dangerous"], "1 in 100": one_in_100(bad, shown, different(shown)),
            "words right %": {"%": round(100 * (1 - p), 1), "from": round(100 * max(0, 1 - p - spread), 1), "to": round(100 * min(1, 1 - p + spread), 1), "good": words["all"] - words["wrong"], "of": words["all"]} if words["all"] else None,
            "right": n["right"], "right, still red": n["still red"], "with a red line": n["marked"], "wrong": n["wrong"], "never said": n["never said"], "lost": n["lost"], "part lost": n["part lost"],
            "wrong under Not checked": n["grey"], "right, but the rules do not understand it": n["not understood"], "English words in other letters": words["letters"]}


KINDS = {"price": ("amount",), "per cent": ("percent",), "number or code": ("number", "code"), "date or day": ("date", "weekday", "month", "day"), "time": ("time", "duration"), "“not”": ("not",), "name on the list": ("name",), "name not on the list": ("new name",), "a month, an hour": ("per",), "coin": ("coin",)}


def by_kind(rows: list[dict]) -> dict[str, dict]:
    """The facts of a table, one kind at a time: how many were said, how many are right on the screen, and of those without a red line how many are
    right. gone: neither on the screen nor a red line there."""
    n, name = defaultdict(Counter), {k: group for group, kinds in KINDS.items() for k in kinds}
    for r in rows:
        for f in judge(r).facts:
            k = n[name.get(f.kind, f.kind)]
            k["said"] += f.said is not None
            k["on the screen"] += f.verdict == "right"
            k["right"] += f.verdict == "right" and not f.red
            k["wrong"] += f.verdict in UNWARNED
            k["gone"] += f.verdict in GONE
            k["with a red line"] += f.verdict == "marked"
    return {k: dict(n[k]) for k in (*KINDS, *sorted(set(n) - set(KINDS))) if k in n}


def table(rows: list[dict], keys: tuple[str, ...]) -> list[dict]:
    groups = defaultdict(list)
    for r in rows:
        groups[tuple(r[k] for k in keys)].append(r)
    return [{**dict(zip(keys, g)), **numbers(rs), "failed": sum("error" in r for r in rs), "ms per clip (middle)": middle([r.get("proc_ms") for r in rs])} for g, rs in sorted(groups.items())]


def pairs_swaps(rows: list[dict]) -> list[dict]:
    """For the sound-alike pairs: how often the engine wrote the partner's number (the exact mistake the pairs test)."""
    value = {}
    for r in rows:
        if r["set"] == "pairs":
            value[r["clip"]] = r["truth_facts"][0][1]
    out = defaultdict(lambda: defaultdict(int))
    for r in rows:
        if r["set"] != "pairs":
            continue
        partner = r["clip"][:-1] + ("b" if r["clip"].endswith("a") else "a")
        got = [f.value for f in key_facts.read(r["heard"], r["lang"])]
        k = (r["lang"], r["engine"], r["condition"])
        out[k]["clips"] += 1
        out[k]["right"] += int(value[r["clip"]] in got)
        out[k]["partner's number"] += int(value.get(partner) in got and value[r["clip"]] not in got)
    return [{"lang": k[0], "engine": k[1], "condition": k[2], **v} for k, v in sorted(out.items())]


def compared(rows: list[dict]) -> list[dict]:
    """Sounds are compared with the same voices only."""
    return [r for r in rows if (r.get("family"), r.get("voice")) not in CLEAN_ONLY]


def md(rows: list[dict]) -> str:
    if not rows:
        return "(none)\n"
    cols = [c for c in rows[0] if any(r.get(c) not in (None, "", 0) for r in rows) or c in ("wrong", "never said")]
    return "| " + " | ".join(cols) + " |\n|" + "---|" * len(cols) + "\n" + "".join("| " + " | ".join(text(r.get(c)) for c in cols) + " |\n" for r in rows)


def unfinished(rows: list[dict]) -> list[str]:
    """A run that was stopped halfway compares different sentences. Say so."""
    clips = defaultdict(set)
    for r in rows:
        clips[r["lang"], r["engine"], r["condition"]].add((r["family"], r["voice"], r["clip"]))
    most = defaultdict(int)
    for (lang, engine, _), c in clips.items():
        most[lang, engine] = max(most[lang, engine], len(c))
    return [f"{lang}, {engine}, {condition}: only {len(c)} of {most[lang, engine]} clips are heard" for (lang, engine, condition), c in sorted(clips.items()) if len(c) < most[lang, engine]]


def main(paths: list[str]) -> str:
    rows = [json.loads(x) for p in paths for x in Path(p).read_text(encoding="utf-8").splitlines() if x.strip()]
    misread = sorted({r["clip"] for r in rows if facts_of(r["truth"], r["lang"]) != r["truth_facts"]})
    order = {"clean": 0, "phone": 1, "whatsapp": 2, "street": 3, "office": 4, "loss2": 5, "overlap": 6}
    for r in rows:
        r["condition"] = f"{order.get(r['condition'], 9)} {r['condition']}"
    out = "Computer voices: for finding bugs, never a claim. An engine alone has no red lines yet, so nobody is warned of any mistake.\n"
    out += "Every percentage: (its 95% range; the number of facts or words it rests on).\n\n"
    out += f"Truth facts the reader misreads (they are counted from the hand-written ones): {len(misread)} {misread[:10]}\n\n"
    out += "## By language, engine and sound\n\n" + md(table(compared(rows), ("lang", "engine", "condition")))
    out += "".join(f"\nNot finished: {x}. Do not compare it with the others." for x in unfinished(compared(rows))) + "\n"
    left = sorted({f"{r['family']} {r['voice']}" for r in rows} - {f"{r['family']} {r['voice']}" for r in compared(rows)})
    out += f"\nNot in the table above, only in its own row below, because it was heard on clean sound only: {', '.join(left)}\n" if left else ""
    out += "\n## Every voice alone, clean sound (a bad voice shows here: its mistakes are not the engine's)\n\n" + md(table([r for r in rows if r["condition"].endswith("clean")], ("lang", "engine", "family", "voice")))
    out += "\n## Sound-alike pairs: right number, or the partner's number\n\n" + md(pairs_swaps(compared(rows)))
    return out


def tables(paths: list[str]) -> dict:
    rows = [json.loads(x) for p in paths for x in Path(p).read_text(encoding="utf-8").splitlines() if x.strip()]
    return {"by_condition": table(compared(rows), ("lang", "engine", "condition")), "voices": table(rows, ("lang", "engine", "condition", "family", "voice")), "pairs": pairs_swaps(compared(rows))}


if __name__ == "__main__":
    args = sys.argv[1:]
    if args and args[0] == "--json":
        out, args = args[1], args[2:]
        Path(out).write_text(json.dumps(tables(args), ensure_ascii=False, indent=1), encoding="utf-8")
    print(main(args))
