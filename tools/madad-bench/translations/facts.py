"""The key facts of a translation, counted by the shared reader, beside the judges. This is the only place that touches the bench: it takes
common.key_facts and from it read, same and Fact.

A fact counts wherever it stands, because another language has another order. Two facts of the same kind and unit must keep their order: "500 now
and 300 later" is not "300 now and 500 later". For a "not" only one thing is asked: is there one on both sides, or on neither."""
from __future__ import annotations

import sys
from pathlib import Path

sys.dont_write_bytecode = True


def reader():
    bench = str(Path(__file__).resolve().parent.parent)
    if bench not in sys.path:
        sys.path.insert(0, bench)
    from common import key_facts
    return key_facts


def check(facts: list[list], translation: str, to: str) -> dict:
    """facts: what was said, [kind, value, unit]. Gives how many there are, which of them are wrong or lost, and what was added."""
    k = reader()
    said = [k.Fact(*f) for f in facts if f[0] != "not"]
    shown = [f for f in k.read(translation, to)]
    left, place = [f for f in shown if f.kind != "not"], {}
    for n, f in enumerate(said):
        hit = next((g for g in left if k.same(f, g) and (g.unit or not f.unit)), None)       # "9,000 riyals" that became "9,000" has lost its coin
        if hit is not None:
            place[n] = hit
            left.remove(hit)
    bad = {n for n in range(len(said)) if n not in place}
    for a in place:
        for b in place:
            if a < b and (said[a].kind, said[a].unit) == (said[b].kind, said[b].unit) and place[a].start > place[b].start:
                bad |= {a, b}
    nots, has = sum(f[0] == "not" for f in facts), any(f.kind == "not" for f in shown)
    wrong = [[said[n].kind, said[n].value, said[n].unit] for n in sorted(bad)] + ([["not", "not", None]] * nots if not has else [])
    added = [[f.kind, f.value, f.unit] for f in left if not f.soft] + ([["not", "not", None]] if has and not nots else [])
    return {"facts": len(facts), "wrong": wrong, "added": added}
