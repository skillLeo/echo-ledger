"""Tables for the bench, on top of the shared score.py (which decides right, marked, missing, silent, invented and the gate):
- the true facts are the hand-written ones; a row whose truth the reader misreads is listed, never quietly dropped;
- one table per language, engine and sound condition, plus every voice on its own and the sound-alike pairs. Never one average.
    python3 bench_score.py [--json table.json] runs/<name>/rows.jsonl [more rows.jsonl ...]"""
from __future__ import annotations
import json, sys
from pathlib import Path
from collections import defaultdict
from common import CLEAN_ONLY, key_facts, facts_of
import score as starter

def verdict(silent: int, facts: int) -> str:
    """The shared gate (score.passed), in words that cannot be read as a claim about people's voices."""
    say = starter.passed({"key facts": facts, "silent": silent})
    return {"PASS": "inside 1 in 100", "FAIL": "outside 1 in 100"}.get(say, f"not proven ({facts} facts)")


def one(r: dict) -> dict[str, int]:
    """The counts of one row. The hand-written facts decide what was said, also where the reader misreads the truth. A wrong fact under a
    grey "Not checked" stays silent (a system that checks nothing must not pass), "grey" only says how many of the silent ones they are."""
    lang, real = r["lang"], None
    if facts_of(r["truth"], r["lang"]) != r["truth_facts"]:
        real = [key_facts.Fact(k, v, u) for k, v, u in r["truth_facts"]]
    got = starter.facts_score(r["truth"], r["heard"], r.get("marked", []), lang, real)
    if r.get("not checked"):
        both = starter.facts_score(r["truth"], r["heard"], r.get("marked", []) + r["not checked"], lang, real)
        got["grey"] = got["silent"] - both["silent"]
    return got


def table(rows: list[dict], keys: tuple[str, ...]) -> list[dict]:
    groups = defaultdict(list)
    for r in rows:
        groups[tuple(r[k] for k in keys)].append(r)
    out = []
    for g, rs in sorted(groups.items()):
        lang = rs[0]["lang"]
        w = [starter.words_wrong(r["truth"], r["heard"], lang) for r in rs]
        f, path = defaultdict(int), any("not checked" in r for r in rs)
        for r in rs:
            for k, v in one(r).items():
                f[k] += v
        out.append({**dict(zip(keys, g)), "clips": len(rs), "words wrong %": round(100 * sum(x for x, _ in w) / max(1, sum(y for _, y in w)), 1),
                    "key facts": f["facts"], "right": f["right"], **({"right but marked": f["right but marked"], "marked": f["marked"]} if path else {}),
                    "missing": f["missing"], "silent": f["silent"], **({"silent, but grey": f["grey"]} if path else {}), "invented": f["invented"],
                    "silent worst case %": round(100 * starter.worst_case(f["silent"], f["facts"]), 2), "1 in 100": verdict(f["silent"], f["facts"]),
                    "ms per clip (middle)": starter.middle([r.get("proc_ms") for r in rs])})
    return out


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
    cols = list(rows[0])
    s = "| " + " | ".join(cols) + " |\n|" + "---|" * len(cols) + "\n"
    for r in rows:
        s += "| " + " | ".join(str(r[c]) for c in cols) + " |\n"
    return s


def main(paths: list[str]) -> str:
    rows = [json.loads(x) for p in paths for x in Path(p).read_text(encoding="utf-8").splitlines() if x.strip()]
    misread = sorted({r["clip"] for r in rows if facts_of(r["truth"], r["lang"]) != r["truth_facts"]})
    order = {"clean": 0, "phone": 1, "whatsapp": 2, "street": 3, "office": 4, "loss2": 5, "overlap": 6}
    for r in rows:
        r["condition"] = f"{order.get(r['condition'], 9)} {r['condition']}"
    out = "Computer voices: for finding bugs, never a claim. Engine alone: every wrong fact is silent (no red line yet).\n\n"
    out += f"Truth facts the reader misread (these rows would hide facts): {len(misread)} {misread[:10]}\n\n"
    out += "## By language, engine and sound\n\n" + md(table(compared(rows), ("lang", "engine", "condition")))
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
