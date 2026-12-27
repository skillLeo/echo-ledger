"""Counts what the engines wrote for the sentences of FLEURS: the frozen ruler (count.py), after the rules of FLEURS.md, and beside it the names.

    python3 fleurs_count.py <calls> <answers> --rows <folder of fleurs.py spoken>/rows.jsonl [--rows ...] [--out table.md] [--look 10 --look-out look.md] [--after digits,join] [--still FROM,TO] [--without ids.txt] [what count.py takes]

Before a sentence is counted, what the engine wrote goes the way to the screen: Hindi letters through the app's own desktop/src/lib/devanagari.ts (node reads the real file),
then through fleurs.even, like the sentence itself. Nothing in the ruler is changed.

--after makes a second, milder table. Its two rules were written AFTER the first answers were read, so it stands beside the table without them and never in its place:
  digits  a small number in digits is right where the sentence has the same number as a word: "2" for "دو", "11واں" for "گیارہواں". The ruler does not take such a word
          for a number, and so it calls the digit a number that nobody said
  join    Arabic only: a number that stands there in parts is joined first (change.py, joined). No app does this today

--still 2026-12-27T23:15:50,2026-12-27T23:17:00: the internet line of this computer stood still then. A call that one engine heard at that time gives no seconds, for no engine.
Its words count. The clock decides, not how late the words came: an engine that is always late must be seen.

--without: a file with the ids of sentences, one in a line, that are left out. For the sentences whose answers somebody has read before this count was frozen."""
from __future__ import annotations

import argparse
import difflib
import json
import re
import subprocess
import sys
from collections import Counter
from datetime import datetime
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path[:0] = [p for p in (str(HERE), str(HERE.parent)) if p not in sys.path]
from counting import sound_of, words  # noqa: E402
from key_facts import DATA  # noqa: E402
from fleurs import SOURCE, even, flat, letters  # noqa: E402

LETTERS = HERE.parents[2] / "desktop/src/lib/devanagari.ts"
HINDI = re.compile("[\u0900-\u097f]")
NODE = "import { readFileSync } from 'node:fs'; const { devanagariToUrdu } = await import(process.argv[1]); process.stdout.write(JSON.stringify(JSON.parse(readFileSync(0, 'utf8')).map(devanagariToUrdu)));"
SURE = 4                                         # so many consonants have to be the same before they alone make a name: with three, Kennedy would be Canada
RULER_SAYS = "Computer voices only: not yet checked with real people."          # over its tables; here it would be wrong
WE_SAY = f"{SOURCE}: native speakers read aloud, calm and clear, and the engines may know the sentences. It compares engines and proves nothing."


FIRST = {"پہلا": 1, "پہلی": 1, "پہلے": 1, "دوسرا": 2, "دوسری": 2, "دوسرے": 2, "تیسرا": 3, "تیسری": 3, "تیسرے": 3, "چوتھا": 4, "چوتھی": 4, "چوتھے": 4, "چھٹا": 6, "چھٹی": 6, "چھٹے": 6}
IN_DIGITS = re.compile(r"(\d{1,4})(?:واں|ویں|وی|لا|لی|لے|را|ری|رے|تھا|تھی|تھے|ٹا|ٹی|ٹے|st|nd|rd|th)?")
EDGE = re.compile(r"^[\W_]+|[\W_]+$")


def small_numbers(lang: str) -> dict[str, int]:
    """The reader's own number words, one word each, and in Urdu also "the second", "the eleventh"."""
    of = DATA["numbers"][lang]
    n = {letters(w): v for w, v in of["value"].items()} | {letters(w): 100 for w in of["hundred"]}
    if lang == "ur":
        n |= {letters(w + end): v for w, v in of["value"].items() if v > 4 for end in ("واں", "ویں")} | {letters(w): v for w, v in FIRST.items()}
    return n


def digits(truth: str, heard: str, lang: str, facts: list[str] = ()) -> str:
    """Where the sentence has a small number as a word and the same number stands there in digits, the word is put back. Another number stays, and so does a number in another place.
    facts: the words of the sentence's facts. The ruler reads those itself, in digits too, so they are left alone."""
    small, a, b = small_numbers(lang), truth.split(), heard.split()
    bare = lambda w: letters(EDGE.sub("", w))
    known = set()
    for fact in map(str.split, facts):
        n = next((n for n in range(len(a)) if n not in known and [*map(bare, a[n:n + len(fact)])] == [*map(bare, fact)]), None)
        known |= set(range(n, n + len(fact))) if n is not None else set()
    for op, i, j, p, q in difflib.SequenceMatcher(None, [*map(bare, a)], [*map(bare, b)], False).get_opcodes():
        if op != "replace":
            continue
        for k in range(p, q):
            m = IN_DIGITS.fullmatch(EDGE.sub("", b[k]))
            at = next((n for n in range(i, j) if m and n not in known and small.get(bare(a[n])) == int(m[1])), None)
            if at is not None:
                b[k], i = a[at], at + 1
    return " ".join(b)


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


def heard_then(answer: dict, begin: datetime, end: datetime) -> bool:
    """Was this call heard, at least partly, between the two times? live.py writes "asked" at the end of the call, and the last message knows how long it took."""
    at = datetime.strptime(answer["asked"], "%Y-%m-%dT%H:%M:%S%z").replace(tzinfo=None).timestamp()
    return at - (answer["said"][-1][0] if answer["said"] else 0) / 1000 < end.timestamp() and at > begin.timestamp()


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
    ap.add_argument("--after", type=lambda s: s.split(","), default=[], help="digits, join: a second, milder table")
    ap.add_argument("--still", type=lambda s: [datetime.fromisoformat(t) for t in s.split(",")])
    ap.add_argument("--without", type=lambda p: set(Path(p).read_text(encoding="utf-8").split()), default=set())
    a, more = ap.parse_known_args(argv)
    if set(a.after) - {"digits", "join"}:
        ap.error("--after: digits, join")
    import count                                 # the ruler: it stands beside this file and is not changed
    joined = __import__("change").joined if "join" in a.after else None
    rows = {r["id"]: r for p in a.rows for r in map(json.loads, p.read_text(encoding="utf-8").splitlines())}
    load, table, seen, tables = count.load, count.table, {}, []

    def with_the_source(*args, **more):
        tables.append(table(*args, **more).replace(RULER_SAYS, WE_SAY + (f" MILDER RULES ({', '.join(a.after)}), written after the first answers were read." if a.after else "") + (f" Without {len(a.without)} sentences whose answers were read before this count was frozen; the minutes are those of the whole calls." if a.without else "")))
        return tables[-1]

    def on_the_screen(*args):
        known, heard = load(*args)
        for got in heard.values() if a.without else ():
            for call, x in got.items():
                x["lines"] = [l for l, line in zip(x["lines"], known[call]["lines"], strict=True) if line["id"] not in a.without]
        for call in known.values() if a.without else ():
            call["lines"] = [line for line in call["lines"] if line["id"] not in a.without]
        still = {call for engine, got in heard.items() for call in got if a.still and heard_then(json.loads((a.answers / engine / f"{call}.json").read_text(encoding="utf-8")), *a.still)}
        if still:
            print(f"no seconds from {len(still)} calls, the line stood still: {', '.join(sorted(still))}", file=sys.stderr)
        for l in (l for got in heard.values() for call in still & set(got) for l in got[call]["lines"]):
            l["first_ms"] = l["settled_ms"] = None
        for engine, got in heard.items():
            lines = [(l, line) for call, x in got.items() for l, line in zip(x["lines"], known[call]["lines"], strict=True)]
            hindi = Counter(line["lang"] for l, line in lines if HINDI.search(l["text"]))
            if hindi:
                print(f"{engine}: sentences with Hindi letters, as sent: " + ", ".join(f"{lang} {n}" for lang, n in hindi.items()), file=sys.stderr)
            for (l, line), text in zip(lines, in_urdu_letters([l["text"] for l, _ in lines]), strict=True):
                l["text"] = even(text)
                if joined and line["lang"] == "ar":
                    l["text"] = joined(l["text"])
                if "digits" in a.after:
                    l["text"] = digits(line["text"], l["text"], line["lang"], line["words"])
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
