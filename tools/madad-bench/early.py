"""Hears the clips of a round as soon as they are there, while the voices still speak the rest.

    python3 one_model.py python3 early.py 2 whisper-large-v3-mlx [--minutes 6]      ends with 3 when clips are left, spoken or not

Every clip is cut as the bench cuts it out of its tape, so the round finds these answers kept and asks nobody again. It prints how many clips were
heard and never what was heard: nobody knows a result before the round counts it. In slices, so that a round that is ready gets its turn."""
from __future__ import annotations

import argparse
import json
import sys
import time

from common import SOUND, WORK
from ears import Ear, TimeOver, Wanted
from round_sound import talk
from tape import alone

if __name__ == "__main__":
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("number", type=int)
    ap.add_argument("engine")
    ap.add_argument("--minutes", type=float, default=6)
    a = ap.parse_args()
    stop_at, ear, there = time.monotonic() + a.minutes * 60, Ear(a.engine), 0
    if ear.nominal_ms is None:
        sys.exit("only for engines on this computer: a paid one hears a clip when the round needs it")
    rows = [json.loads(line) for line in (WORK / f"rounds/{a.number:03}.jsonl").read_text(encoding="utf-8").splitlines()]
    for r in rows:
        clip = SOUND / f"clean/round-{a.number:03}" / talk(r) / f"{r['id']}.wav"
        if clip.exists() and time.time() - clip.stat().st_mtime > 5:          # not one that is being written now
            there += 1
            try:
                ear.hear(alone(clip), r["lang"])
            except Wanted:
                pass
    over = False
    try:
        ear.answer_all(stop_at)
    except TimeOver:
        over = True
    print(f"{time.strftime('%H:%M')} {a.engine}: {len(ear.got)} of {len(rows)} heard, {ear.asked} of them now, {len(rows) - there} not spoken yet, {ear.failed} failed", flush=True)
    sys.exit(3 if over or there < len(rows) else 0)
