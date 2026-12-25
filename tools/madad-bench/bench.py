"""The one command of the bench.

    the whole way, as the app does it     python3 bench.py --lang ur --path full --ear1 A --ear2 B [--others C,D] [--sound clean,street]
    every engine alone, clip by clip      python3 bench.py --lang ar,ur,en --engines A,B [--sound clean,phone]

The way first runs without any engine and writes down which answers it needs; then one engine after the other answers its list, and so on
until nothing is missing. So one model is in memory at a time, and no paid question is asked that the way does not need.
Answers are kept, so a stopped run goes on with the same command. Exit code 3: the time of --minutes is over. 4: the money of --usd is
spent. --fresh keeps this run's answers apart, to prove that the same command twice gives the same table (compare.py)."""
from __future__ import annotations

import argparse
import hashlib
import json
import os
import platform
import subprocess
import sys
import time
from collections import defaultdict
from datetime import datetime, timezone
from pathlib import Path

import bench_score
from common import BENCH, CLEAN_ONLY, LANGS, SOUND, STARTER, WORK, facts_of, key_facts, sentences
from common import RULES as SHIPPED
from degrade import CONDITIONS, load
from ears import Ear, MoneyOver, Purse, TimeOver, Wanted
from record import read_call, score_rows
from tape import SOUNDS, tape, voices

if PRODUCT := os.environ.get("MADAD_WAY"):           # the product's own code (real_way.py) in place of the bench's model of it
    from real_way import RealWay as Way
else:
    from path_full import Path as Way

RULES = ("key_facts.py", "names.py", "settle.py", "listen_again.py", "score.py")


def complete(ears: list[Ear], one_pass, stop_at: float = float("inf")):
    """Runs one_pass() until no engine has an open question. One engine at a time, so one model at a time."""
    while True:
        result = one_pass()
        todo = [e for e in ears if e.wanted]
        if not todo:
            return result
        for e in todo:
            print(f"  {e.engine}: {len(e.wanted)} questions", file=sys.stderr, flush=True)
            e.answer_all(stop_at)


def timed(names: list[str]) -> str:
    """What the times of a run are worth: an engine on this computer counts with a fixed one."""
    from ears import known
    every = known()
    far = [n for n in names if n in every and every[n].get("nominal_ms") is None]
    return "times measured on this computer" if far == names else f"times of {', '.join(far)} measured on this computer, the others assumed" if far else "times assumed"


def middle(values: list, share: float = 0.5):
    """The value that this share of all values does not exceed."""
    v = sorted(x for x in values if x is not None)
    return v[min(len(v) - 1, max(0, -(-len(v) * share // 1).__int__() - 1))] if v else None


def way_table(rows: list[dict], reds: list[dict], minutes: dict, by_talk: str = "lang") -> list[dict]:
    """The table of the whole way. by_talk: what makes a table of its own. In a round that is the kind of talk (its folder of clips), so mixed
    talk never hides in Urdu."""
    by, red, key = defaultdict(list), defaultdict(list), (by_talk, "engine", "condition")
    for r in rows:
        by[tuple(r[k] for k in key)].append(r)
    for x in reds:
        red[tuple(x[k] for k in key)].append(x)
    out = []
    for k, rs in sorted(by.items()):
        xs, first, second = red[k], *(bench_score.numbers([bench_score.alone(r, ear) for r in rs]) for ear in ("ear1", "ear2"))
        part = lambda n: bench_score.share(n, len(xs))
        out.append({"lang": k[0], "engine": k[1], "condition": k[2], **bench_score.numbers(rs), "ear 1 alone: right, of all facts said %": first["right on the screen, of all facts said %"],
                    "ear 2 alone: right, of all facts said %": second["right on the screen, of all facts said %"],
                    "red lines": len(xs), "red lines a minute": round(len(xs) / minutes[k], 1), "red lines gone in 6 s % (times assumed)": part(sum(x["end"] == "clear" and x["ms"] is not None and x["ms"] <= 6000 for x in xs)),
                    "red lines that became a question %": part(sum(x["end"] == "ask" for x in xs)), "red lines on a real mistake of ear 1 %": part(sum(x["useful"] for x in xs)),
                    "settled ms, middle and slowest 5 of 100 (times assumed)": f"{middle([r['settled_ms'] for r in rs])}, {middle([r['settled_ms'] for r in rs], 0.95)}"})
    return out


def the_way(a, sounds: list[str], ears: list[Ear], stop_at: float, out: Path) -> dict:
    ear1, row = ears[0], ears[1:]
    name, tapes, minutes = "way: " + " + ".join(e.engine for e in ears), [], defaultdict(float)
    by_talk = "lang" if a.set == "layer1" else "voice"
    for lang in a.lang:
        rows = [r for r in sentences(a.set) if r["lang"] == lang]
        rows = rows[: a.lines] if a.lines else rows
        words = {r["id"]: {"words": r.get("words"), "names": r.get("names", False)} for r in rows}              # which words are the facts, when we made the sentence
        for family, voice in voices(lang, {r["id"] for r in rows}):
            if a.voices and voice not in a.voices:
                continue
            for c in sounds:
                if c != "clean" and (family, voice) in CLEAN_ONLY:
                    continue
                x, lines = tape(rows, family, voice, lang, c)
                mixed = by_talk == "voice" and voice.removeprefix("locked-").endswith("-en")
                lines = [{**line, **words.get(line["clip"], {"words": None}), "mixed": mixed} for line in lines]
                tapes.append(({"engine": name, "condition": c, "family": family, "voice": voice}, lang, x.astype("<i2"), lines))
                minutes[lang if by_talk == "lang" else voice, name, c] += len(x) / 16000 / 60
    if not tapes:
        sys.exit("no sound for this choice: python3 speak.py, then python3 degrade.py")

    def one_pass() -> list:
        done = [Way(x, lines, ear1, row[0] if row else None, row[1:]) for _, _, x, lines in tapes]
        return [(w, w.run()) for w in done]
    ways = complete(ears, one_pass, stop_at)
    rows, reds, counts = [], [], defaultdict(int)
    (out / "messages").mkdir(exist_ok=True)
    for (base, lang, _, lines), (w, messages) in zip(tapes, ways):
        (out / "messages" / f"{lang}-{base['family']}-{base['voice']}-{base['condition']}.jsonl").write_text("".join(json.dumps(m, ensure_ascii=False) + "\n" for m in messages), encoding="utf-8")
        r, x = score_rows(read_call(messages), lines, base)
        rows, reds = rows + r, reds + x
        for k, v in w.count.items():
            counts[k] += v if isinstance(v, int) else 0
    (out / "reds.jsonl").write_text("".join(json.dumps(x, ensure_ascii=False) + "\n" for x in reds), encoding="utf-8")
    kept = bench_score.compared(rows)
    return {"rows": rows, "tables": {"by_condition": way_table(kept, [x for x in reds if (x["family"], x["voice"]) not in CLEAN_ONLY], minutes, by_talk),
                                     "voices": bench_score.table(rows, ("lang", "condition", "family", "voice")), "pairs": bench_score.pairs_swaps(kept)},
            "counts": {k: v for k, v in counts.items() if k != "real ms"}, "minutes of sound": round(sum(minutes.values()), 1), "minutes": {k: round(sum(v for x, v in minutes.items() if x[0] == k), 3) for k in {x[0] for x in minutes}}}


def engines_alone(a, sounds: list[str], ears: list[Ear], stop_at: float) -> dict:
    clips = []
    for lang in a.lang:
        rows = [r for r in sentences(a.set) if r["lang"] == lang]
        for family, voice in voices(lang, {r["id"] for r in rows}):
            if a.voices and voice not in a.voices:
                continue
            mine = [r for r in rows if (SOUND / "clean" / family / voice / f"{r['id']}.wav").exists()]
            for c in sounds:
                if c == "clean" or (family, voice) not in CLEAN_ONLY:
                    clips += [(c, family, voice, r, load(SOUND / c / family / voice / f"{r['id']}.wav").astype("<i2")) for r in (mine[: a.lines] if a.lines else mine)]
    if not clips:
        sys.exit("no sound for this choice: python3 speak.py, then python3 degrade.py")

    def one_pass() -> list[dict]:
        out = []
        for e in ears:
            for c, family, voice, r, x in clips:
                try:
                    got = e.hear(x, r["lang"])
                except Wanted:
                    continue
                out.append({"engine": e.engine, "lang": r["lang"], "clip": r["id"], "set": r["set"], "condition": c, "family": family, "voice": voice, "truth": r["text"],
                            "truth_facts": r["facts"], "heard": got.get("text", ""), "marked": [], "proc_ms": got.get("real_ms"), **({"error": got["error"]} if "error" in got else {})})
        return out
    rows = complete(ears, one_pass, stop_at)
    kept = bench_score.compared(rows)
    return {"rows": rows, "tables": {"by_condition": bench_score.table(kept, ("lang", "engine", "condition")), "voices": bench_score.table(rows, ("lang", "engine", "condition", "family", "voice")),
                                     "pairs": bench_score.pairs_swaps(kept)}, "counts": {"clips": len(rows), "errors": sum("error" in r for r in rows)}}


def sha(paths) -> str:
    h = hashlib.sha256()
    for p in sorted(paths):
        h.update(p.read_bytes())
    return h.hexdigest()[:16]


def git(*args: str) -> str:
    return subprocess.run(["git", "-C", str(BENCH), *args], capture_output=True, text=True).stdout.strip()


def page(result: dict, title: str, sounds: list[str]) -> str:
    order = {c: i for i, c in enumerate(sounds)}
    first = sorted(result["tables"]["by_condition"], key=lambda t: (t["lang"], t["engine"], order.get(t["condition"], 99)))
    lines = [f"# {title}", "", "Computer voices: for finding bugs, never a claim. One table for each language, never one average.",
             "Behind every percentage: its 95% range, and the number of facts, words or red lines it rests on.", ""]
    for i, lang in enumerate(sorted({t["lang"] for t in first})):
        mine = [t for t in first if t["lang"] == lang]
        lines += [f"## {lang}", "", "| |" + "".join(f" {t['engine'] + ', ' if len({x['engine'] for x in mine}) > 1 else ''}{t['condition']} |" for t in mine), "|---|" + "---|" * len(mine)]
        lines += [f"| {k} |" + "".join(f" {bench_score.text(t.get(k))} |" for t in mine) for k in mine[0] if k not in ("lang", "engine", "condition")] + [""]
    lines += ["## Every voice alone (a bad voice shows here: its mistakes are not the engine's)", "", bench_score.md(result["tables"]["voices"]),
              "## Sound-alike pairs: right number, or the partner's number", "", bench_score.md(result["tables"]["pairs"])]
    return "\n".join(lines) + "\n"


def main(argv: list[str] | None = None) -> int:
    split = lambda s: [x for x in s.split(",") if x]
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--set", default="layer1", help="which sound: layer1, or round-007 (people reading and real calls join when there are any)")
    ap.add_argument("--lang", default="ar,ur,en", type=split)
    ap.add_argument("--path", choices=["full"], help="the whole way instead of single engines")
    ap.add_argument("--engines", type=split, help="engines to hear alone")
    ap.add_argument("--ear1", default="whisper-large-v3-mlx")
    ap.add_argument("--ear2")
    ap.add_argument("--others", default="", type=split, help="the next engines, in the order they are asked")
    ap.add_argument("--sound", type=split, help="default: clean,phone,whatsapp,street,office,loss2, for engines alone also overlap")
    ap.add_argument("--voices", type=split, help="only these voices")
    ap.add_argument("--lines", type=int, default=0, help="only the first N sentences of each language")
    ap.add_argument("--out", help="folder for the results (default: runs/<name and time>)")
    ap.add_argument("--fresh", action="store_true", help="ask every question again; the answers stay in the results folder")
    ap.add_argument("--minutes", type=float, default=0, help="stop after this time; the same command goes on later")
    ap.add_argument("--usd", type=float, default=1.0, help="stop when paid engines have cost this much in this run")
    a = ap.parse_args(argv)
    if not a.path and not a.engines:
        ap.error("--engines A,B or --path full")
    if set(a.lang) - set(LANGS):
        ap.error(f"--lang knows {', '.join(LANGS)}")
    allowed = SOUNDS if a.path else ("clean", *CONDITIONS)
    sounds = a.sound or list(allowed)
    if set(sounds) - set(allowed):
        ap.error(f"--sound knows {', '.join(allowed)}")
    if a.fresh and not a.out:
        ap.error("--fresh needs --out, so that a stopped run finds its own answers again")
    names = [a.ear1, *([a.ear2] if a.ear2 else []), *a.others] if a.path else a.engines
    if len(set(names)) != len(names):
        ap.error("one engine can only be one ear")
    out = Path(a.out or f"runs/{'way' if a.path else 'alone'}-{datetime.now():%Y-%m-%d_%H%M%S}")
    out = out if out.is_absolute() else WORK / out
    out.mkdir(parents=True, exist_ok=True)
    purse, started = Purse(a.usd), datetime.now(timezone.utc).isoformat(timespec="seconds")
    ears = [Ear(n, keep=out / "answers" if a.fresh else None, purse=purse) for n in names]
    stop_at = time.monotonic() + a.minutes * 60 if a.minutes else float("inf")
    try:
        result = the_way(a, sounds, ears, stop_at, out) if a.path else engines_alone(a, sounds, ears, stop_at)
    except (TimeOver, MoneyOver) as e:
        print(f"not finished: {e or 'the time is over'}. The same command goes on" + (f": --out {out}" if not a.out else ""), file=sys.stderr)
        return 3 if isinstance(e, TimeOver) else 4
    title = " ".join(["the whole way" if a.path else "engines alone", "·", ", ".join(names), "·", ",".join(a.lang)])
    misread = sorted({r["clip"] for r in result["rows"] if r["clip"] != "nothing was said" and "+" not in r["clip"] and facts_of(r["truth"], r["lang"]) != r["truth_facts"]})
    manifest = {"started": started, "finished": datetime.now(timezone.utc).isoformat(timespec="seconds"), "command": sys.argv[1:] if argv is None else argv,
                "ears": {("ear 1" if i == 0 else "ear 2" if i == 1 else f"next {i - 1}") if a.path else e.engine: {"name": e.engine, **e.about()} for i, e in enumerate(ears)},
                "money_usd": round(purse.spent, 4), "machine": f"{platform.machine()} {platform.mac_ver()[0]}", "bench": git("rev-parse", "HEAD") + ("+" if git("status", "--porcelain", ".") else ""),
                "way": f"the product's own code, {Path(PRODUCT).parent.name}" if PRODUCT else "the bench's model", "rules": SHIPPED or "the Python reference", "rules_sha": sha([Path(SHIPPED)] if SHIPPED else [STARTER / n for n in RULES] + list((STARTER / "data").glob("*.json"))),
                "set": a.set, "sentences_sha": sha([SOUND / "sentences.jsonl" if a.set == "layer1" else WORK / f"rounds/{a.set.removeprefix('round-')}.jsonl"]),
                "truth the reader misreads": misread, **{k: v for k, v in result.items() if k not in ("rows", "tables")}, "note": "computer voices: for finding bugs, never a claim"}
    for name, text in (("rows.jsonl", "".join(json.dumps(r, ensure_ascii=False) + "\n" for r in result["rows"])), ("table.json", json.dumps(result["tables"], ensure_ascii=False, indent=1)),
                       ("table.md", page(result, title, sounds).replace("(times assumed)", f"({timed(names)})")), ("manifest.json", json.dumps(manifest, ensure_ascii=False, indent=1))):
        (out / name).write_text(text, encoding="utf-8")
    print((out / "table.md").read_text(encoding="utf-8"))
    print(f"-> {out}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
