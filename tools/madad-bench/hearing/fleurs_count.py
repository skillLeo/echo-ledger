"""Counts what the engines wrote for the sentences of FLEURS: the frozen ruler (count.py), after the rules of FLEURS.md, and beside it the names.

    python3 fleurs_count.py <calls> <answers> --rows <folder of fleurs.py spoken>/rows.jsonl [--rows ...] [--out table.md] [--look 10 --look-out look.md] [what count.py takes]

Before a sentence is counted, what the engine wrote goes the way to the screen: Hindi letters through the app's own desktop/src/lib/devanagari.ts (node reads the real file),
then through fleurs.even, like the sentence itself. Nothing in the ruler is changed."""
from __future__ import annotations

import argparse
import json
import re
import subprocess
import sys
from collections import Counter
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path[:0] = [p for p in (str(HERE), str(HERE.parent)) if p not in sys.path]
from counting import sound_of, words  # noqa: E402
from fleurs import SOURCE, even, flat  # noqa: E402

LETTERS = HERE.parents[2] / "desktop/src/lib/devanagari.ts"
HINDI = re.compile("[\u0900-\u097f]")
NODE = "import { readFileSync } from 'node:fs'; const { devanagariToUrdu } = await import(process.argv[1]); process.stdout.write(JSON.stringify(JSON.parse(readFileSync(0, 'utf8')).map(devanagariToUrdu)));"
SURE = 4                                         # so many consonants have to be the same before they alone make a name: with three, Kennedy would be Canada
RULER_SAYS = "Computer voices only: not yet checked with real people."          # over its tables; here it would be wrong
WE_SAY = f"{SOURCE}: native speakers read aloud, calm and clear, and the engines may know the sentences. It compares engines and proves nothing."


def in_urdu_letters(texts: list[str]) -> list[str]:
    """What the app makes of Hindi letters."""
    if not any(HINDI.search(t) for t in texts):
        return texts
    got = subprocess.run(["node", "--no-warnings", "--input-type=module", "-e", NODE, LETTERS.as_uri()], input=json.dumps(texts), capture_output=True, text=True, check=True).stdout
    return json.loads(got)


def name_stands(text: str, ways: list[str], lang: str, truth: str = "") -> bool:
    """Does one of the spellings stand there, or a word with the same consonants? "ال" in front of an Arabic name may be missing. truth: the whole sentence. Its
    other words are no name, however they sound."""
    here = flat(text)
    if any(re.sub("^ال", "", flat(way)) in here for way in ways):
        return True
    name = "".join(flat(way) for way in ways)
    others = {w.word for w in words(truth, lang) if flat(w.word) not in name}
    shown = [w.word for w in words(text, lang) if w.word not in others]
    for way in ways:
        said = [w.word for w in words(way, lang)]
        want = {s for s in sound_of("".join(said)) if len(s) >= SURE}
        if want and any(want & sound_of("".join(shown[a:b])) for a in range(len(shown)) for b in range(a + 1, min(len(shown), a + len(said) + 1) + 1)):
            return True
    return False


def names_table(rows: dict[str, dict], heard: dict[str, dict[str, str]]) -> str:
    """heard: engine -> sentence -> what stands on the screen. Only sentences that every engine heard."""
    both = set.intersection(*(set(got) for got in heard.values())) & set(rows) if heard else set()
    out = [f"Names, beside the ruler ({SOURCE}):", "", "| engine | " + " | ".join(langs := sorted({rows[i]["lang"] for i in both})) + " |", "|---|" + "---|" * len(langs)]
    for engine, got in heard.items():
        n = Counter()
        for i in both:
            for ways in rows[i]["names"]:
                n[rows[i]["lang"], name_stands(got[i], ways, rows[i]["lang"], rows[i].get("text", ""))] += 1
        out.append(f"| {engine} | " + " | ".join(f"{n[lang, True]} right of {n[lang, True] + n[lang, False]}" for lang in langs) + " |")
    return "\n".join(out) + "\n"


def main(argv: list[str] | None = None) -> int:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("calls", type=Path)
    ap.add_argument("answers", type=Path)
    ap.add_argument("--rows", type=Path, action="append", required=True)
    ap.add_argument("--out", type=Path)
    a, more = ap.parse_known_args(argv)
    import count                                 # the ruler: it stands beside this file and is not changed
    rows = {r["id"]: r for p in a.rows for r in map(json.loads, p.read_text(encoding="utf-8").splitlines())}
    load, table, seen, tables = count.load, count.table, {}, []

    def with_the_source(*args, **more):
        tables.append(table(*args, **more).replace(RULER_SAYS, WE_SAY))
        return tables[-1]

    def on_the_screen(*args):
        known, heard = load(*args)
        for engine, got in heard.items():
            lines = [(l, line["lang"]) for call, x in got.items() for l, line in zip(x["lines"], known[call]["lines"], strict=True)]
            hindi = Counter(lang for l, lang in lines if HINDI.search(l["text"]))
            if hindi:
                print(f"{engine}: sentences with Hindi letters, as sent: " + ", ".join(f"{lang} {n}" for lang, n in hindi.items()), file=sys.stderr)
            for (l, _), text in zip(lines, in_urdu_letters([l["text"] for l, _ in lines]), strict=True):
                l["text"] = even(text)
            seen[engine] = {l["id"]: l["text"] for l, _ in lines}
        return known, heard
    count.load, count.table = on_the_screen, with_the_source
    code = count.main([str(a.calls), str(a.answers), *more])
    print(names := names_table(rows, seen))
    if a.out:
        a.out.write_text("\n".join([*filter(None, tables), names]), encoding="utf-8")
    return code


if __name__ == "__main__":
    sys.exit(main())
