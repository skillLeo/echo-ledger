"""Strict scoring for the bench, on top of starter/score.py:
- the true facts are the hand-written ones; a row whose truth the reader misreads is reported, never silently dropped;
- the 1-in-100 line is checked on the exact worst case (starter rounds first: 5 silent in 1,000 passed);
- red lines cover a fact only by position (marked_spans in the shown text), never by text (a mark on "5" covered "50,000");
- one table per language, engine and sound condition, plus voice families and the sound-alike pairs. Never one average.
    python3 bench_score.py [--json table.json] runs/<name>/rows.jsonl [more rows.jsonl ...]"""
from __future__ import annotations
import json, sys
from pathlib import Path
from collections import defaultdict
from common import key_facts, facts_of
import score as starter

LIMIT = 0.01


def covered_by_position(fact, spans) -> bool:
    return any(s < fact.end and fact.start < e for s, e in spans)


def facts_score(truth: str, heard: str, spans: list, lang: str) -> dict:
    real, shown = key_facts.read(truth, lang), key_facts.read(heard, lang)
    n = {"facts": len([f for f in real if not f.soft]), "right": 0, "marked": 0, "missing": 0, "silent": 0, "invented": 0}
    bad_first = 0
    for d in key_facts.compare_facts(real, shown):
        if d.first and d.second:
            k = "marked" if covered_by_position(d.second, spans) else "silent"
            n[k] += 1; bad_first += 1
        elif d.first:
            if d.kind == "not":
                n["silent" if not spans else "marked"] += 1
            else:
                n["missing"] += 1
            bad_first += 1
        else:
            n["marked" if covered_by_position(d.second, spans) else "invented"] += 1
    n["right"] = max(0, n["facts"] - bad_first)
    return n


def verdict(silent: int, facts: int) -> str:
    if facts < 300:
        return f"not proven ({facts} facts)"
    return "inside 1 in 100" if starter.worst_case(silent, facts) <= LIMIT else "outside 1 in 100"


def table(rows: list[dict], keys: tuple[str, ...]) -> list[dict]:
    groups = defaultdict(list)
    for r in rows:
        groups[tuple(r[k] for k in keys)].append(r)
    out = []
    for g, rs in sorted(groups.items()):
        lang = rs[0]["lang"]
        w = [starter.words_wrong(r["truth"], r["heard"], lang) for r in rs]
        f = defaultdict(int)
        for r in rs:
            for k, v in facts_score(r["truth"], r["heard"], r.get("marked_spans", []), lang).items():
                f[k] += v
        out.append({**dict(zip(keys, g)), "clips": len(rs), "words wrong %": round(100 * sum(x for x, _ in w) / max(1, sum(y for _, y in w)), 1),
                    "key facts": f["facts"], "right": f["right"], "missing": f["missing"], "silent": f["silent"], "invented": f["invented"],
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


def md(rows: list[dict]) -> str:
    if not rows:
        return "(none)\n"
    cols = list(rows[0])
    s = "| " + " | ".join(cols) + " |\n|" + "---|" * len(cols) + "\n"
    for r in rows:
        s += "| " + " | ".join(str(r[c]) for c in cols) + " |\n"
    return s


def main(paths: list[str]) -> str:
    rows = [json.loads(x) for p in paths for x in open(p, encoding="utf-8") if x.strip()]
    misread = sorted({r["clip"] for r in rows if facts_of(r["truth"], r["lang"]) != r["truth_facts"]})
    order = {"clean": 0, "phone": 1, "whatsapp": 2, "street": 3, "office": 4, "loss2": 5, "overlap": 6}
    for r in rows:
        r["condition"] = f"{order.get(r['condition'], 9)} {r['condition']}"
    out = "Computer voices: for finding bugs, never a claim. Engine alone: every wrong fact is silent (no red line yet).\n\n"
    out += f"Truth facts the reader misread (these rows would hide facts): {len(misread)} {misread[:10]}\n\n"
    out += "## By language, engine and sound\n\n" + md(table(rows, ("lang", "engine", "condition")))
    out += "\n## By voice family (clean sound only)\n\n" + md(table([r for r in rows if r["condition"].endswith("clean")], ("lang", "engine", "family")))
    out += "\n## Sound-alike pairs: right number, or the partner's number\n\n" + md(pairs_swaps(rows))
    return out


def tables(paths: list[str]) -> dict:
    rows = [json.loads(x) for p in paths for x in open(p, encoding="utf-8") if x.strip()]
    return {"by_condition": table(rows, ("lang", "engine", "condition")), "pairs": pairs_swaps(rows)}


if __name__ == "__main__":
    args = sys.argv[1:]
    if args and args[0] == "--json":
        out, args = args[1], args[2:]
        Path(out).write_text(json.dumps(tables(args), ensure_ascii=False, indent=1), encoding="utf-8")
    print(main(args))
