"""The switch rule. A new engine takes the place of today's only when, on the locked sentences,
  1. it makes at least 10% fewer word mistakes,
  2. it makes no more silent mistakes: a wrong fact, or one that nobody said, without a red line,
  3. and it still makes fewer word mistakes when the sentences are drawn again a thousand times.
Otherwise today's stays, and the answer says why. The same sentences give the same answer every time."""
from __future__ import annotations

import random

FEWER, DRAWS, SEED, SURE = 0.10, 1000, 20261225, 0.95
LEAST = 30          # sentences. With fewer, drawing again proves nothing


def compare(today: dict[str, tuple], new: dict[str, tuple], sure: float = SURE) -> tuple[bool, str]:
    """today, new: for each sentence (wrong words, words, silent mistakes), all its sounds together."""
    if today.keys() != new.keys():
        raise ValueError("two engines can only be compared on the same sentences")
    was, now = (sum(x[0] for x in e.values()) for e in (today, new))
    silent_was, silent_now = (sum(x[2] for x in e.values()) for e in (today, new))
    if len(today) < LEAST:
        return False, f"only {len(today)} sentences, {LEAST} are needed"
    fewer = 1 - now / was if was else 0.0
    say = f"{now} word mistakes in place of {was}, {abs(100 * fewer):.0f}% {'fewer' if fewer >= 0 else 'more'}"
    if fewer < FEWER:
        return False, f"{say}: at least {100 * FEWER:.0f}% fewer are needed"
    if silent_now > silent_was:
        return False, f"{say}, but {silent_now} silent mistakes in place of {silent_was}"
    ids, r = sorted(today), random.Random(SEED)
    better = {i: today[i][0] - new[i][0] for i in ids}
    held = sum(sum(better[i] for i in r.choices(ids, k=len(ids))) > 0 for _ in range(DRAWS))
    if held < sure * DRAWS:
        return False, f"{say}, but only in {held} of {DRAWS} draws of the sentences: it may be chance"
    return True, f"{say}, {silent_now} silent mistakes in place of {silent_was}, and it holds in {held} of {DRAWS} draws"


def decide(engines: dict[str, dict[str, tuple]], today: str) -> dict:
    """One job in one kind of talk. Of several that may take the place, the one with the fewest silent mistakes does, then with the fewest wrong words."""
    others = [e for e in engines if e != today]
    sure = 1 - (1 - SURE) / max(1, len(others))                 # the more engines try, the easier one of them wins by chance
    said = {e: compare(engines[today], engines[e], sure) for e in others}
    able = sorted((e for e in others if said[e][0]), key=lambda e: (sum(x[2] for x in engines[e].values()), sum(x[0] for x in engines[e].values()), e))
    return {"winner": able[0] if able else None, "today": today, "why": {e: why for e, (_, why) in said.items()}}
