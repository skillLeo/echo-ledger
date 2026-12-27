"""Which computer voice spoke a sentence, and what a result is worth for each voice alone.

    python3 by_voice.py                        every round: sentences and key facts of each kind of talk with Urdu, for each voice
    python3 by_voice.py runs/<one> runs/<two>  finished runs of the whole way, counted again for each voice alone, open lines only

A line of Urdu is spoken in one of two ways (round_sound.py). Supertonic has no Urdu: its Hindi speakers read the sentence from Devanagari. The words
are the same, the sounds and the accent are those of Hindi, and an engine may write what it hears in Hindi letters. So a number that rests on this
reader says nothing about people from Pakistan. The other voice, urdu-matcha-tts, reads Urdu letters; its page names no country. The ur-PK voices
are those of say_again.py: the company that made them lists them for Urdu (Pakistan).
Who spoke stands in sound/clean/round-NNN/voices.json. The sentences of locked frames are only counted here, never shown,
and what was heard of them is left out of a run (who may count that decides who keeps them locked)."""
from __future__ import annotations

import json
import sys
from collections import Counter, defaultdict
from functools import cache
from pathlib import Path

HINDI, MATCHA, PAKISTAN = "Hindi reader", "urdu-matcha-tts", "ur-PK voices"
SOFT = ("name", "new name")


@cache
def voices(number: int) -> dict[str, list[str]]:
    from common import SOUND
    file = SOUND / f"clean/round-{number:03}/voices.json"
    return json.loads(file.read_text(encoding="utf-8")) if file.exists() else {}


def reader(engine: str, lang: str) -> str:
    """The name under which a voice is counted."""
    return HINDI if engine == "supertonic" and lang == "ur" else {"matcha": MATCHA, "azure": PAKISTAN}.get(engine, engine)


def who(sentence: str) -> str:
    """The voice of a sentence of a round, by its id: N006-ur-146. "?" when nobody wrote it down."""
    clip = sentence.split("+")[0]
    number, lang = clip.split("-")[0], clip.removeprefix(clip.split("-")[0] + "-").removeprefix("locked-")[:2]
    spoke = voices(int(number[1:])).get(clip) if number[:1] == "N" and number[1:].isdigit() else None
    return reader(spoke[0], lang) if spoke else "?"


def without_names(facts: list) -> int:
    return sum(f[0] not in SOFT for f in facts)


def rounds() -> list[dict]:
    """One row for each round, kind of talk and voice. Locked frames have their own rows."""
    from common import WORK
    n = defaultdict(Counter)
    for file in sorted((WORK / "rounds").glob("[0-9][0-9][0-9].jsonl")):
        for r in map(json.loads, file.read_text(encoding="utf-8").splitlines()):
            if r["lang"] != "ur":
                continue
            talk = r.get("talk") or r.get("mix", r["lang"]).replace("+", "-")
            c = n[file.stem, talk, who(r["id"])]
            c["sentences"] += 1
            c["facts"] += without_names(r["facts"])
            c["names"] += len(r["facts"]) - without_names(r["facts"])
    return [{"round": a, "talk": b, "voice": v, **c} for (a, b, v), c in sorted(n.items())]


def split(rows: list[dict]) -> dict[tuple[str, str], list[dict]]:
    """The open rows of a run, those with Urdu, by kind of talk and voice."""
    out = defaultdict(list)
    for r in rows:
        if r["lang"] == "ur" and not r["voice"].startswith("locked"):
            out[r["voice"], who(r["clip"])].append(r)
    return dict(sorted(out.items()))


def again(folder: Path) -> str:
    import bench_score
    rows = [json.loads(x) for x in (folder / "rows.jsonl").read_text(encoding="utf-8").splitlines()]
    out = [f"## {folder.name}", "", "| talk | voice | lines | facts said, names too | wrong, no red line | right of those without a red line % | 1 in 100 | words right % |", "|---|---|---|---|---|---|---|---|"]
    percent = lambda s: "–" if not s else f"{s['%']} ({s['from']} to {s['to']})"
    for (talk, voice), mine in split(rows).items():
        s = bench_score.numbers(mine)
        out.append(f"| {talk} | {voice} | {s['lines']} | {s['key facts said']} | {s['wrong'] + s['never said']} | {percent(s['right of the facts without a red line %'])} | {s['1 in 100']} | {percent(s['words right %'])} |")
    return "\n".join(out) + "\n"


def main(folders: list[str]) -> None:
    if folders:
        print("\n".join(again(Path(f)) for f in folders))
        return
    print("| round | talk | voice | sentences | facts without names | names |\n|---|---|---|---|---|---|")
    for r in rounds():
        print(f"| {r['round']} | {r['talk']} | {r['voice']} | {r['sentences']} | {r['facts']} | {r['names']} |")


if __name__ == "__main__":
    main(sys.argv[1:])
