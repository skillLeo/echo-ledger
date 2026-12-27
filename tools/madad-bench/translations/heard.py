"""The lines of a round, translated by the engine that hears them, as in a call: the rows that the judges' packets are made of.

    python3 heard.py ROUND ROWS.jsonl [--engine soniox-live-into] [--ways ar-en,ur-en] [--lines 60] [--usd 0.30] [--condition phone]
    python3 translations.py packets JOB ROWS.jsonl

One third of the lines from Arabic and from Urdu are mixed with English. Sentences whose wording is locked are never taken: a judge would read them.
Every engine gets the same lines. The engine is asked at the speed of speech, one stream for a line; what it has translated once is kept."""
from __future__ import annotations

import argparse
import json
import random
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path[:0] = [str(HERE), str(HERE.parent)]
from translations import WAYS  # noqa: E402


def talk(row: dict) -> str:
    return row.get("talk") or row["lang"]


def pick(rows: list[dict], way: str, many: int) -> list[dict]:
    """The same lines for every engine and on every day."""
    lang = way.split("-")[0]
    plain, mixed = ([r for r in rows if talk(r) == t] for t in (lang, f"{lang}-en"))
    some = min(many // 3, len(mixed)) if lang != "en" else 0
    r = random.Random(f"{way} {rows[0]['id'] if rows else ''}")
    return r.sample(plain, min(many - some, len(plain))) + r.sample(mixed, some)


def row_for(line: dict, way: str, got: dict, engine: str, company: str) -> dict:
    from_, to = way.split("-")
    return {"engine": engine, "company": company, "from": from_, "to": to, "said": line["text"], "translation": got.get("translation", ""), "facts": line["facts"], "words": "heard",
            "sound": "computer voices", "id": line["id"], "heard": got.get("text", ""), "translated_ms": got.get("translated_ms"), "error": got.get("error")}


def main(argv: list[str] | None = None) -> int:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("round", type=int)
    ap.add_argument("out", type=Path)
    ap.add_argument("--engine", default="soniox-live-into", help="the name in match/engines.json without the language at its end")
    ap.add_argument("--company", default="Soniox", help="a judge must not come from it")
    ap.add_argument("--ways", type=lambda x: x.split(","), default=list(WAYS))
    ap.add_argument("--lines", type=int, default=60, help="for each way")
    ap.add_argument("--condition", default="clean")
    ap.add_argument("--usd", type=float, default=0.30)
    a = ap.parse_args(argv)
    from common import SOUND, WORK
    from ears import Ear, Purse, Wanted
    from tape import alone
    if bad := set(a.ways) - set(WAYS):
        sys.exit(f"no such way: {', '.join(sorted(bad))}")
    lines = [json.loads(x) for x in (WORK / f"rounds/{a.round:03}.jsonl").read_text(encoding="utf-8").splitlines()]
    purse, out = Purse(a.usd), []
    for to in sorted({w.split("-")[1] for w in a.ways}):
        ear, chosen = Ear(f"{a.engine}-{to}", purse=purse), []
        for way in (w for w in a.ways if w.endswith(f"-{to}")):
            chosen += [(way, line, SOUND / f"{a.condition}/round-{a.round:03}" / talk(line) / f"{line['id']}.wav") for line in pick(lines, way, a.lines)]
        for ask in (True, False):
            for way, line, clip in chosen:
                try:
                    got = ear.hear(alone(clip), line["lang"])
                    if not ask:
                        out.append(row_for(line, way, got, a.engine.removesuffix("-into"), a.company))
                except Wanted:
                    pass
            if ask:
                ear.answer_all()
        print(f"into {to}: {len(chosen)} lines, {ear.asked} asked now, {ear.failed} failed, US${ear.usd:.4f}", flush=True)
    a.out.write_text("".join(json.dumps(x, ensure_ascii=False) + "\n" for x in out), encoding="utf-8")
    print(f"{len(out)} rows, US${purse.spent:.4f} now, US${purse.day():.4f} today")
    return 0


if __name__ == "__main__":
    sys.exit(main())
