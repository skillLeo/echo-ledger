"""Does an ear that hears several clips in one go write the same words as when it hears them one by one?

    python3 one_model.py python3 same_words.py 2 whisper-large-v3-mlx [--many 24]          clips of round 2, so many for each language

It asks for every clip twice, first alone and then beside others, and keeps no answer. It prints numbers and never a word."""
from __future__ import annotations

import argparse
import json
import random
import sys
import time

from common import SOUND, WORK
from ears import Process, known
from round_sound import talk
from tape import alone


def compare(name: str, spec: dict, questions: list[tuple]) -> dict:
    """questions: (id, sound, language, names), one language after the other."""
    p, took, n = Process(name, spec["cmd"]), {}, spec["together"]
    try:
        for how, size in (("alone", 1), ("together", n)):
            t = time.monotonic()
            took[how] = [got for k in range(0, len(questions), size) for got in p.ask(questions[k:k + size])]
            took[f"s a clip, {how}"] = round((time.monotonic() - t) / max(1, len(questions)), 2)
    finally:
        p.close()
    pairs = list(zip(took.pop("alone"), took.pop("together")))
    score = lambda got: [w["conf"] for w in got.get("words", [])]
    return {"clips": len(pairs), "other words": sum(a.get("text", a.get("error")) != b.get("text", b.get("error")) for a, b in pairs), "errors": sum("error" in b for _, b in pairs),
            "largest difference of a confidence": round(max((abs(x - y) for a, b in pairs for x, y in zip(score(a), score(b))), default=0.0), 3), **took}


if __name__ == "__main__":
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("round", type=int)
    ap.add_argument("engine")
    ap.add_argument("--many", type=int, default=24)
    a = ap.parse_args()
    spec, r, ask = known()[a.engine], random.Random(a.round), []
    if "together" not in spec:
        sys.exit(f"{a.engine} hears one clip at a time")
    rows = [json.loads(line) for line in (WORK / f"rounds/{a.round:03}.jsonl").read_text(encoding="utf-8").splitlines()]
    clips = {lang: [c for x in rows if x["lang"] == lang and (c := SOUND / f"clean/round-{a.round:03}" / talk(x) / f"{x['id']}.wav").exists()] for lang in ("ar", "ur", "en")}
    for lang, some in clips.items():
        ask += [(f"{lang}{k}", alone(c).astype("<i2").tobytes(), lang, ()) for k, c in enumerate(r.sample(some, min(a.many, len(some))))]
    got = compare(a.engine, spec, ask)
    print(json.dumps(got, indent=1))
    sys.exit(1 if got["other words"] or got["errors"] else 0)
