"""One round of the accuracy loop: new sentences, their sound, the whole way of a line with the rules of one commit, one table for each kind of
talk, the five mistakes that cost most, and one line for the book of rounds.

    python3 round.py 7 --rules <commit> --ear2 B [--ear1 A] [--each 230] [--changed "what changed since the last round"] [--book ROUNDS.md]
    python3 round.py 7 --rules <commit> --count runs/<folder>      counts a finished run again, after the counting itself was mended

--fresh hears everything again, without the kept answers: the same command twice has to give the same table within 1 point.
The same number again with another commit gives the same sentences: that shows whether something got worse, it proves nothing new (a rule may have
been made for exactly these mistakes). Answers of the engines are kept, so it takes seconds. Only the first hearing of a round counts.
The vendors' engines are ears too (ears.py): --ear1 soniox-live --ear2 mai-2 --usd 2, with MADAD_CLIP and each key in its environment variable. Their
times are measured. A live one hears at the speed of speech: 1,200 sentences in about forty minutes.
With MADAD_LOCKED (a folder of frames that no builder has seen) each kind of talk has a second table, "locked". Its sentences stand in locked.json
only, never in the page or in the book: a builder is told the kind of mistake, never the sentence."""
from __future__ import annotations

import argparse
import json
import os
import subprocess
import sys
from collections import Counter, defaultdict
from datetime import datetime
from pathlib import Path

HERE = Path(__file__).resolve().parent
OPEN = ("ar", "ur", "en", "ur-en", "ar-en")
NAMES = {"ar": "Arabic", "ur": "Urdu", "en": "English", "ur-en": "Urdu mixed with English", "ar-en": "Gulf Arabic mixed with English"}
NAMES |= {f"locked-{t}": f"{name}, locked" for t, name in NAMES.items()}
TALKS = (*OPEN, *(f"locked-{t}" for t in OPEN))
# What a mistake costs the user, so that the worst one is mended first: a price before a "not", then dates, names, the coin, all others.
COST = {"amount": 100, "percent": 95, "not": 90, "date": 70, "weekday": 70, "month": 65, "day": 65, "name": 60, "new name": 60, "coin": 55, "per": 50, "time": 45, "duration": 45, "number": 35, "code": 35}
WEIGHT = {"wrong": 1.0, "never said": 1.0, "lost": 0.5, "part lost": 0.4, "not understood": 0.3}
A, B, C, D, E = ("right of the facts without a red line %", "right on the screen, of all facts said %", "mistakes with a red line %", "wrong price or not, no red line", "words right %")
F = "two prices in two coins, each at its own place %"
GOALS = {A: "99", B: "not decided yet", C: "95", D: "0", E: "90 to 95", "1 in 100": "inside", "red lines a minute": "at most 2 on a clear call", "red lines gone in 6 s % (times assumed)": "80"}


def heard_before(runs: Path, number: int, commit: str) -> bool:
    """A part of a round (--talks) belongs to its first hearing, but only for the rules that heard it first: later rules may know its mistakes."""
    parts = sorted((p.with_name("rows.jsonl").stat().st_mtime, p.parent.name) for p in runs.glob(f"part-{number:03}-*/round.json"))
    return any(runs.glob(f"round-{number:03}-*/round.json")) or bool(parts) and not parts[0][1].startswith(f"part-{number:03}-{commit[:9]}-")


def vendors(names: list[str]) -> list[str]:
    """Those that are not on this computer: their times are real, and they cost money."""
    from ears import known
    every = known()
    return [n for n in names if n in every and every[n].get("nominal_ms") is None]


def can_they_start(names: list[str], again: bool = False) -> None:
    """A key that is missing is said now, and not after the voices have spoken for half an hour. A round that was heard before can be counted without,
    and so can one whose sentences this very engine has heard already: the count stops at once when one of its answers is missing."""
    from ears import Ear, Process, known
    for n in names:
        try:
            Process(n, known()[n]["cmd"]).close()
        except RuntimeError as e:
            if not again and Ear(n).last_hello() is None:
                raise
            print(f"{e}. Only the answers that are kept can be counted", file=sys.stderr, flush=True)


def command(a: argparse.Namespace, out: Path) -> list[str]:
    cmd = [sys.executable, str(HERE / "bench.py"), "--usd", str(a.usd), "--path", "full", "--set", f"round-{a.number:03}", "--ear1", a.ear1, "--ear2", a.ear2, "--others", a.others, "--sound", a.sound, "--out", str(out)]
    return cmd + ["--fresh"] * a.fresh + (["--voices", ",".join(a.talks)] if a.talks else [])


def judge(row: dict) -> list[dict]:
    """Every fact of a line with its verdict and its cause: which ear had it right."""
    import bench_score
    from counting import count, words
    lang, out, said = row["lang"], [], bench_score.said_facts(row)
    ears = {n: row.get(k, "") for n, k in (("1", "ear1"), ("2", "ear2")) if row.get(k)}
    here = {n: "".join(w.word for w in words(text, lang)) for n, text in ears.items()}
    from score import mark_places
    facts = count(row["truth"], row["heard"], [f for f in said if not f.soft], mark_places(row["heard"], row["marked"], lang)[0], lang, row.get("names", False)).facts
    right_in = {}                            # only a line with a mistake is asked which ear had it right
    if any(v.said is not None and v.verdict != "right" for v in facts):
        right_in = {n: {id(v.said) for v in count(row["truth"], text, said, [], lang, row.get("names", False)).facts if v.said and v.verdict == "right"} for n, text in ears.items()}
    for v in facts:
        f = v.said
        if f is None:
            has = [n for n, text in here.items() if "".join(w.word for w in words(v.text, lang)) in text]
            cause = f"heard by ear {' and '.join(has)}" if has else "made by the rules"
        elif v.verdict == "right":
            cause = "" if v.understood else "the words are right, the rules do not understand them"
        else:
            has = [n for n, good in right_in.items() if id(f) in good]
            cause = "both ears heard it wrong" if not has else "both ears had it right" if len(has) == 2 else f"ear {has[0]} had it right and lost"
        out.append({"kind": v.kind, "verdict": "not understood" if v.verdict == "right" and not v.understood else v.verdict, "red": v.red, "cause": cause,
                    "fact": f and [f.kind, f.value, f.unit], "said": f and f.text, "shown": v.text or None, "read": v.shown and [v.shown.kind, v.shown.value, v.shown.unit]})
    return out


def two_coins(rows: list[dict]) -> dict[str, dict]:
    """The sentences with two prices in two coins, for each kind of talk: in how many does each price stand at its own place? A translation can let
    the two change places without a wrong number, so these are also the lines in which that would be seen."""
    import bench_score
    good, every = Counter(), Counter()
    for r in rows:
        if len({unit for kind, _, unit in r["truth_facts"] if kind == "amount"}) > 1:
            every[r["voice"]] += 1
            good[r["voice"]] += all(f["verdict"] in ("right", "not understood") for f in judge(r) if f["fact"] and f["fact"][0] == "amount")
    return {t: bench_score.share(good[t], n) for t, n in every.items()}


def worst(rows: list[dict], folder: Path, many: int = 5) -> tuple[list[dict], list[dict]]:
    """The mistakes nobody was warned of, the dearest first; the same kind of mistake is one entry with its number."""
    found, every = defaultdict(list), []
    for r in rows:
        for f in judge(r):
            if f["verdict"] in WEIGHT:
                case = {"talk": r["voice"], "lang": r["lang"], "clip": r["clip"], **f, "truth": r["truth"], "on the screen": r["heard"], "ear 1": r["ear1"], "ear 2": r.get("ear2", ""),
                        "sound": str(folder / r["voice"] / f"{r['clip'].split('+')[0]}.wav")}
                every.append(case)
                found[r["voice"], f["kind"], f["verdict"], f["cause"]].append(case)
    price = lambda c: COST.get(c["kind"], 20) * WEIGHT[c["verdict"]]
    order = sorted(found.values(), key=lambda c: -price(c[0]) * len(c) ** 0.5)
    return [{"how often": len(c), **c[0]} for c in order[:many]], sorted(every, key=lambda c: -price(c))


def short(case: dict) -> str:
    said = f"“{case['said']}” " if case["said"] else "nothing "
    shows = {"wrong": f"stands as “{case['shown']}”" if case["shown"] else "is gone", "lost": f"stands as “{case['shown']}”" if case["shown"] else "is gone", "part lost": f"stands as “{case['shown']}”",
             "never said": f"became “{case['shown']}”", "not understood": "is right, but the rules read it wrong"}[case["verdict"]]
    return f"{NAMES[case['talk']]}, {case['kind']}: {said}{shows} ({case['cause']}; {case['how often']}x)"


def kinds_table(kinds: dict[str, dict], talks: list[str]) -> list[str]:
    every = list(dict.fromkeys(k for t in talks for k in kinds.get(t, {})))

    def cell(x: dict | None) -> str:
        if not x or not x["said"]:
            return ""
        shown = x["right"] + x["wrong"]
        return (f"{x['right']} of {shown} right" if shown else "all with a red line") + "".join(f", {x[k]} {k}" for k in ("wrong", "gone") if x[k]) + f"; {round(100 * x['on the screen'] / x['said'])}% of {x['said']}"
    return ["| |" + "".join(f" {NAMES[t]} |" for t in talks), "|---|" + "---|" * len(talks), *(f"| {k} |" + "".join(f" {cell(kinds.get(t, {}).get(k))} |" for t in talks) for k in every), ""]


def page(number: int, tables: dict, five: list[dict], about: list[str], kinds: dict[str, dict]) -> str:
    from bench_score import text
    out = [f"# Round {number}", "", *about, ""]
    for talks in ([t for t in OPEN if t in tables], [t for t in TALKS if t.startswith("locked") and t in tables]):
        if talks:
            out += ["| |" + "".join(f" {NAMES[t]} |" for t in talks) + " goal |", "|---|" + "---|" * (len(talks) + 1)]
            out += [f"| {k} |" + "".join(f" {text(tables[t].get(k))} |" for t in talks) + f" {GOALS.get(k, '')} |" for k in tables[talks[0]] if k not in ("lang", "engine", "condition")] + [""]
    out += ["## By kind of fact", "", "First what stands on the screen without a red line: how many are right, how many are wrong, and what is gone without a sign. Then: right on the screen, of all that were said.", ""]
    out += [x for talks in (OPEN, TALKS[len(OPEN):]) if (some := [t for t in talks if t in tables]) for x in kinds_table(kinds, some)]
    out += ["## The next five", "", *(f"{i}. {short(c)}\n   - said: {c['truth']}\n   - screen: {c['on the screen']}\n   - ear 1: {c['ear 1']}\n   - ear 2: {c['ear 2']}" for i, c in enumerate(five, 1))]
    return "\n".join(out) + "\n"


def line(number: int, tables: dict, five: list[dict], commit: str, changed: str, note: str) -> str:
    """One line of the book. Every percentage with its range and its number of facts."""
    from bench_score import text

    def one(t: str) -> str:
        x = tables[t]
        names = "".join(f" · {k.removesuffix(', right on the screen %')} right on the screen {text(v)}" for k, v in x.items() if k.startswith("name"))
        ears = " and ".join(x[f"ear {n} alone: right, of all facts said %"]["%"].__str__() for n in "12" if x.get(f"ear {n} alone: right, of all facts said %"))
        return (f"**{NAMES[t]}**: right without a red line {text(x[A])} · on the screen at all {text(x[B])} · mistakes with a red line {text(x[C])} · wrong price or “not” {x[D]} · {x['red lines a minute']} red a minute, "
                f"gone in 6 s {text(x['red lines gone in 6 s % (times assumed)'])} · words right {text(x[E])} · the two ears alone {ears} of 100 facts right · two prices in two coins {text(x.get(F)) or 'none said'}{names} · {x['1 in 100']}")
    return f"| {number} | {datetime.now():%d %b %H:%M} | {commit} | " + "<br>".join(one(t) for t in TALKS if t in tables) + f"<br>{note} | {changed} | " + "<br>".join(f"{i}. {short(c)}" for i, c in enumerate(five, 1)) + " |\n"


def main() -> int:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("number", type=int)
    ap.add_argument("--rules", required=True, help="the commit whose rules are measured")
    ap.add_argument("--way", help="every line goes through the product's own code of this commit with these rules (real_way.py), and not through the bench's model of it")
    ap.add_argument("--ear1", default="whisper-large-v3-mlx")
    ap.add_argument("--ear2", default="")
    ap.add_argument("--others", default="")
    ap.add_argument("--each", type=int, default=230, help="sentences with facts for each kind of talk: 230 have about 300 facts")
    ap.add_argument("--sound", default="clean")
    ap.add_argument("--changed", default="")
    ap.add_argument("--note", help="what a reader has to know beside the numbers (default: whose voices, whose engines, which times)")
    ap.add_argument("--usd", type=float, default=1.0, help="stop when the vendors' engines have cost this much in this run")
    ap.add_argument("--book", help="add the round's line to this file")
    ap.add_argument("--fresh", action="store_true", help="hear every sentence again, nothing from the kept answers: the same command twice has to give the same table")
    ap.add_argument("--talks", default=[], type=lambda v: [x.strip() for x in v.split(",") if x.strip()], help="only these kinds of talk (ar,ur), as soon as they are heard: a look, in a folder that begins with part-")
    ap.add_argument("--count", type=Path, help="the folder of a finished run: only count it again, nobody hears anything")
    a = ap.parse_args()
    if not a.ear2 and not a.count:
        ap.error("--ear2: which engine is the second ear?")
    if unknown := set(a.talks) - set(TALKS):
        ap.error(f"--talks: {', '.join(sorted(unknown))}? There are: {', '.join(TALKS)}")
    import rules
    work = Path(os.environ["MADAD_BENCH_WORK"]).expanduser()
    os.environ["MADAD_RULES"] = str(rules.build(a.rules, HERE.parents[1], work / "rules"))
    from common import SOUND, WORK          # from here on everything reads with these rules
    if a.way and not a.count:
        import real_way
        os.environ["MADAD_WAY"] = str(real_way.build(a.way, a.rules, HERE.parents[1], work / "way"))
    import bench
    import new_sentences
    import round_sound
    sentences = WORK / f"rounds/{a.number:03}.jsonl"
    ran = a.count and (a.count if a.count.is_absolute() else WORK / a.count)
    if not sentences.exists():
        new_sentences.write(a.number, a.each, WORK / "rounds")
    with_names = json.loads(sentences.read_text(encoding="utf-8").split("\n", 1)[0]).get("names", False)
    if with_names:                       # the names a user would write down before the call: the rules of this run read them at their start
        os.environ["MADAD_NAMES"] = str(sentences.with_suffix(".names"))
        Path(os.environ["MADAD_NAMES"]).write_text(json.dumps({"names": new_sentences.names_list()}, ensure_ascii=False, indent=1), encoding="utf-8")
    commit = Path(os.environ["MADAD_RULES"]).parent.name
    again = json.loads((ran / "round.json").read_text(encoding="utf-8"))["again"] if ran else heard_before(WORK / "runs", a.number, commit)
    out = WORK / f"runs/{'part' if a.talks else 'round'}-{a.number:03}-{commit[:9]}-{datetime.now():%m%d-%H%M}"
    if ran:
        import shutil
        out.mkdir(parents=True)
        for name in ("rows.jsonl", "reds.jsonl", "manifest.json"):
            shutil.copy2(ran / name, out / name)
        about = json.loads((ran / "manifest.json").read_text(encoding="utf-8"))
        if about["rules"] != os.environ["MADAD_RULES"]:
            sys.exit(f"that run was made with other rules: {about['rules']}")
        a.ear1, a.ear2 = (about["ears"].get(k, {}).get("name", "") for k in ("ear 1", "ear 2"))
    names = [n for n in (a.ear1, a.ear2, *a.others.split(",")) if n]
    far = vendors(names)
    timed = bench.timed(names)
    a.note = a.note or f"computer voices, {'the engines of the vendors' if far == names else 'some engines of vendors' if far else 'local engines'}, {timed}: no claim"
    if not ran:
        can_they_start(far, again)
        round_sound.make(a.number, a.talks or None)
    if not ran and (code := subprocess.run(command(a, out), stdout=subprocess.DEVNULL).returncode):
        return code
    rows, reds = ([json.loads(x) for x in (out / f"{name}.jsonl").read_text(encoding="utf-8").splitlines()] for name in ("rows", "reds"))
    manifest = json.loads((out / "manifest.json").read_text(encoding="utf-8"))
    minutes, missing = manifest["minutes"], [f"{ear} ({e['name']}): {e['failed']}" for ear, e in manifest["ears"].items() if e.get("failed")]
    made = json.loads((out / "table.json").read_text(encoding="utf-8")).get("by_condition") if (out / "table.json").exists() else None      # the count has made it a moment ago
    made = made or bench.way_table(rows, reds, {(r["voice"], r["engine"], r["condition"]): minutes[r["voice"]] for r in rows}, "voice")
    import bench_score
    kinds = {t: bench_score.by_kind([r for r in rows if r["voice"] == t]) for t in TALKS if any(r["voice"] == t for r in rows)}
    two = two_coins(rows)
    on_screen = lambda t: {f"{k}, right on the screen %": bench_score.share(x["on the screen"], x["said"]) for k, x in kinds[t].items() if k.startswith("name") and x["said"]}
    tables = {t: {**x, F: two.get(t), **on_screen(t)} for t in TALKS for x in made if x["lang"] == t}
    folder, hidden = SOUND / f"clean/round-{a.number:03}", lambda r: r["voice"].startswith("locked")
    five, every = worst([r for r in rows if not hidden(r)], folder)
    about = [f"Rules of {commit}; the way of a line: {manifest.get('way', 'the bench’s model')}; ear 1 {a.ear1}, ear 2 {a.ear2}{', then ' + a.others if a.others else ''}; sound: {a.sound}. {a.note[:1].upper()}{a.note[1:]}." + (" **Heard before: shows only whether something got worse.**" if again else " First hearing of new sentences."),
             "Behind every percentage: its 95% range, and the number of facts, words or red lines it rests on. " +
             (f"Names are key facts here: {len(new_sentences.names_list())} of the {len(new_sentences.NAMES)} invented ones stand on the list of the call. Talking over one another is not in it yet." if with_names else "Names and talking over one another are not in it yet."),
             "Translations are not in it: judges read them, see translations/. Two prices that change places would be seen in the lines with two prices in two coins.",
             "The sound is denser with facts than a real call, so the red lines a minute are only for comparing rounds.",
             "“Locked”: sentences in a wording that no builder of the rules has seen.",
             *([f"**Answers that did not come, also not the second time: {', '.join(missing)}.** The same command asks for them again."] if missing else [])]
    (out / "round.md").write_text(page(a.number, tables, five, about, kinds).replace("(times assumed)", f"({timed})"), encoding="utf-8")
    (out / "round.json").write_text(json.dumps({"round": a.number, "rules": commit, "again": again, "tables": tables, "kinds": kinds, "five": five, "mistakes": every}, ensure_ascii=False, indent=1), encoding="utf-8")
    if any(map(hidden, rows)):
        (out / "locked.json").write_text(json.dumps(worst([r for r in rows if hidden(r)], folder, 20)[1], ensure_ascii=False, indent=1), encoding="utf-8")
    print((out / "round.md").read_text(encoding="utf-8"), f"\n-> {out}")
    if a.book:
        with open(a.book, "a", encoding="utf-8") as f:
            f.write(line(a.number, tables, five, commit[:9], a.changed + (" (heard before)" if again else ""), a.note))
    return 0


if __name__ == "__main__":
    sys.exit(main())
