"""Same command, same sound, same table: compares two runs' tables (bench_score.py --json). Passes when every row's words-wrong %
differs by at most 1 point and the key-fact counts (right, missing, silent, invented) differ by at most 1 point of the facts.
    python3 compare.py runs/A/table.json runs/B/table.json"""
import json, sys

a, b = (json.load(open(p, encoding="utf-8"))["by_condition"] for p in sys.argv[1:3])
key = lambda r: (r["lang"], r["engine"], r["condition"])
A, B = {key(r): r for r in a}, {key(r): r for r in b}
worst, rows = 0.0, []
for k in sorted(set(A) | set(B)):
    if k not in A or k not in B:
        rows.append(f"{k}: only in one run"); worst = 99; continue
    x, y = A[k], B[k]
    dw = abs(x["words wrong %"] - y["words wrong %"])
    df = max(abs(x[c] - y[c]) for c in ("right", "missing", "silent", "invented")) * 100 / max(1, x["key facts"])
    worst = max(worst, dw, df)
    if dw or df:
        rows.append(f"{k}: words wrong {x['words wrong %']} vs {y['words wrong %']}, facts moved {df:.1f} points")
print("\n".join(rows) if rows else "every row identical")
print(f"largest difference: {worst:.2f} points -> {'SAME (within 1 point)' if worst <= 1.0 else 'NOT THE SAME'}")
sys.exit(0 if worst <= 1.0 else 1)
