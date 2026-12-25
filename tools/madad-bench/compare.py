"""Same command, same sound, same table: compares two runs of bench.py. Passes when in every row the words wrong and the counts of key facts
(right, marked, missing, silent, invented) differ by at most 1 point.
    python3 compare.py runs/A/table.json runs/B/table.json"""
from __future__ import annotations

import json
import sys

COUNTS = ("right", "right but marked", "marked", "missing", "silent", "invented")


def compare(a: list[dict], b: list[dict]) -> tuple[float, list[str]]:
    """The largest difference in points, and one sentence for every row that moved."""
    key = lambda r: (r["lang"], r["engine"], r["condition"])
    A, B, worst, said = {key(r): r for r in a}, {key(r): r for r in b}, 0.0, []
    for k in sorted(set(A) | set(B)):
        if k not in A or k not in B:
            worst = 100.0
            said.append(f"{k}: only in one run")
            continue
        x, y = A[k], B[k]
        if (x["clips"], x["key facts"]) != (y["clips"], y["key facts"]):
            worst = 100.0
            said.append(f"{k}: not the same test: {x['clips']} clips with {x['key facts']} facts, and {y['clips']} with {y['key facts']}")
            continue
        words = abs(x["words wrong %"] - y["words wrong %"])
        moved = {c: y[c] - x[c] for c in COUNTS if c in x and c in y and x[c] != y[c]}
        points = max((abs(n) for n in moved.values()), default=0) * 100 / max(1, x["key facts"])
        worst = max(worst, words, points)
        if words or moved:
            said.append(f"{k}: words wrong {x['words wrong %']} and {y['words wrong %']}, " + (", ".join(f"{c} {n:+}" for c, n in moved.items()) or "no fact moved"))
    return worst, said


if __name__ == "__main__":
    one, two = (json.load(open(p, encoding="utf-8"))["by_condition"] for p in sys.argv[1:3])
    if not one or not two:
        sys.exit("an empty table proves nothing")
    worst, said = compare(one, two)
    print("\n".join(said) or "every row identical")
    print(f"largest difference: {worst:.2f} points -> {'SAME (within 1 point)' if worst <= 1.0 else 'NOT THE SAME'}")
    sys.exit(0 if worst <= 1.0 else 1)
