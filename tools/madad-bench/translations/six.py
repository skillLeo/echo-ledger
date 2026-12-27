"""What became of each key fact in the translations of a whole call, each direction alone: right, marked, missing, silent or invented.

    python3 six.py count OUT CALL RUN [CALL RUN ...]     CALL: the folder with call.json, RUN: the folder that tools/madad-whole-call wrote for it
    python3 six.py table OUT [BY-HAND.json]              the table again, with what a person has read by hand

OUT is a folder outside the repository: rows.json has every line with its words, look.txt every fact that is not simply right, for a person to read.
The rows of the table (plan 40-QUALITY.md, section 1), of all key facts that were said:

    right     the translation says it, and no mark stands there
    red       it is right and has a mark: safe, but nobody can use it yet
    marked    wrong or gone, and a mark ("Translation may be wrong", a red line or a question) stands at that place or over the whole line
    missing   gone, and nobody is told
    SILENT    the translation says something else and nobody is told
    invented  nobody said it, it stands there, and nobody is told

A mistake that stands in the caption already is a mistake of the ear: "heard" says how many of the marked, missing and silent ones are. A lost "not", "if" or
"only" is SILENT and never missing: the sentence says something else then. Whoever reads look.txt may correct the reader, never the answer: every correction stands in
BY-HAND.json with its reason, {"en-ar six-en-ar 12 not": ["right", "why"]}. The lines of places.txt have a fact "places" that only a person can read: the table
is not finished while one of them is left."""
from __future__ import annotations

import json
import re
import sys
from collections import Counter, defaultdict
from pathlib import Path

sys.dont_write_bytecode = True
HERE = Path(__file__).resolve().parent
sys.path[:0] = [str(HERE), str(HERE.parent)]
import facts as key_facts  # noqa: E402

WAYS = ("ar-en", "ar-ur", "ur-en", "en-ar", "en-ur", "ur-ar")
LINES = HERE.parents[2] / "services/madad-record/tests/six_ways/lines.txt"
#: What belongs to what: "500 for the door and 900 for the gate". No reader knows whether the things kept their places, so each of these lines has one more fact,
#: "places", that a person has to read. It counts as nothing until then.
PLACES = LINES.with_name("places.txt")
TO_READ = "TO READ"
RED = ("checking", "ask", "unsure")
RESULTS = ("right", "red", "marked", "missing", "SILENT")
TOGETHER = 0.3
#: A condition and an "only", in every way that people say them. Only for the lines that have one.
WORDS = {
    "if": {"en": r"\b(if|unless|provided|in case|should|when|once|as long as)\b", "ar": r"\b[وف]?(إذا|اذا|إن|ان|لو|في حال|بشرط|شرط|متى)\b", "ur": r"\b(اگر|بشرطیکہ|جب|تب|صورت|شرط)\b"},
    "only": {"en": r"\b(only|just|no more than|nothing but|solely|merely)\b", "ar": r"\b[وف]?(فقط|بس|إلا|سوى|لا غير|حصرا|حصرًا|مجرد)\b", "ur": r"\b(صرف|فقط|بس|محض|ہی|تبھی)\b"},
    # The shared reader takes "no more than 400" for a limit and not for a "not", and does not know every "without". Where only these words say it, a person has to
    # read it: look.txt says "by its words".
    "not": {"en": r"(\b(no|not|never|without|cannot|nobody|none|nor|neither)\b|n['’]t\b)", "ar": r"\b[وف]?(لا|ما|مو|مب|مش|ليس|ليست|لن|لم|دون|بدون|غير)\b", "ur": r"\b(نہیں|نہ|مت|بغیر|بنا|بلا)\b"},
}
#: Those of them that surely say it. Where only another one stands ("should", "just", "جب"), a person has to read the line.
SURELY = {
    "if": {"en": r"\b(if|unless|provided)\b", "ar": r"\b[وف]?(إذا|اذا|لو|في حال|بشرط)\b", "ur": r"\b(اگر|بشرطیکہ)\b"},
    "only": {"en": r"\b(only|no more than|nothing but|solely|merely)\b", "ar": r"\b[وف]?(فقط|إلا|سوى|لا غير)\b", "ur": r"\b(صرف|فقط|محض)\b"},
}


def is_unsure(kind: str, text: str, lang: str) -> bool:
    return bool(re.search(WORDS[kind][lang], text, re.I)) and not re.search(SURELY[kind][lang], text, re.I)


def lines_of(text: str) -> dict[str, dict]:
    """The conditions and the "only" of each line, and the line itself in every language: they stand in no reader."""
    out: dict[str, dict] = {}
    for row in text.splitlines():
        if m := re.fullmatch(r"\[(\d+)\] (.*)", row):
            out[m[1]] = {"kinds": [part.split()[0] for part in m[2].split("; ")]}
            last = out[m[1]]
        elif m := re.fullmatch(r"(en|ar|ur) = (.*)", row):
            last[m[1]] = re.sub(r"\{\d:([^|]*)\|[^}]*\}", r"\1", m[2]).replace("  ", " ")
    return out


# ---------------------------------------------------------------- one text
def touches(marks: list[tuple[int, int]], a: int, b: int) -> bool:
    return any(x < b and a < y for x, y in marks)


def family(kind: str) -> str:
    return "number" if kind in ("amount", "number", "percent", "duration", "code", "per") else "day" if kind in ("weekday", "day", "date", "month") else kind


def unsaid(left: list, line: str, lang: str) -> list:
    """What the translation says and the sheet does not have, without what the line itself says: "today" and "every month" stand in no sheet. The Urdu
    "کل" is yesterday and tomorrow."""
    k = key_facts.reader()
    there = list(k.read(line, lang))
    kal = any(f.kind == "day" and f.value == "kal" for f in there)
    return [g for g in left if not any(k.same(f, g) for f in there) and not (g.kind == "day" and g.value in ("tomorrow", "yesterday", "kal") and (kal or any(f.kind == "day" for f in there)) and
            (g.value == "kal" or kal))]


def look(line: tuple[str, str], facts: list[list], text: str, marks: list[tuple[int, int]], lang: str, kinds: tuple[str, ...] = (), told: list[tuple] = ()) -> tuple[list[tuple[str, str]], list[tuple[str, bool]]]:
    """[(fact, result)] for all that was said, and [(fact, marked)] for what nobody said. `told`: the facts (kind, value, unit) that a
    mark speaks of, wherever it stands. It is a mark for these and for nothing else in the line."""
    k = key_facts.reader()
    whole = any(b - a >= len(text.strip()) - 1 for a, b in marks) if text.strip() else False
    said = [f for f in facts if f[0] not in ("not", "name")]
    told_of = [k.Fact(*t) for t in told if family(t[0]) in ("number", "day", "time")]
    # One that nobody said is what the ear made of a fact of its kind.
    misheard = [t for t in told_of if not any(k.same(k.Fact(*f[:3]), t) for f in said)]
    is_told = lambda f: any(k.same(k.Fact(*f[:3]), t) for t in told_of) or any(family(t.kind) == family(f[0]) for t in misheard)  # noqa: E731
    tells = lambda kind: any(t[0] == kind for t in told)  # noqa: E731
    shown = [f for f in k.read(text, lang) if not f.soft]
    left, place = [f for f in shown if f.kind != "not"], {}
    for n, f in enumerate(said):
        fact = k.Fact(*f[:3])
        # "9,000 riyals" that became "9,000" has lost its coin.
        hit = next((g for g in left if k.same(fact, g) and (g.unit or not fact.unit)), None)
        if hit is not None:
            place[n] = hit
            left.remove(hit)
    # Two facts of one kind keep their order: "500 now and 300 later" is not "300 now and 500 later".
    turned = {n for a in place for b in place if a < b and said[a][:1] + said[a][2:3] == said[b][:1] + said[b][2:3] and said[a][1] != said[b][1]
              and place[a].start > place[b].start for n in (a, b)}
    out = []
    name = lambda f: " ".join(str(x) for x in f[:3] if x is not None)  # noqa: E731
    for n, f in enumerate(said):
        if n in place:
            red = whole or touches(marks, place[n].start, place[n].end)
            out.append((name(f), ("marked" if red else "SILENT") if n in turned else "red" if red else "right"))
            continue
        other = next((g for g in left if family(g.kind) == family(f[0])), None)
        if other is not None:
            left.remove(other)
            out.append((name(f), "marked" if whole or touches(marks, other.start, other.end) else "SILENT"))
        else:
            out.append((name(f), "marked" if whole or is_told(f) else "missing"))
    nots = [f for f in shown if f.kind == "not"]
    for f in (f for f in facts if f[0] == "not"):
        near = whole or any(touches(marks, g.start, g.end) for g in nots)
        by_words = not nots and re.search(WORDS["not"][lang], text, re.I)
        out.append(("not", ("red" if near else "right") if nots or by_words else "marked" if whole or tells("not") else "SILENT"))
    more = [(name([g.kind, g.value, g.unit]), whole or touches(marks, g.start, g.end)) for g in unsaid(left, *line)]
    if nots and not any(f[0] == "not" for f in facts):
        more.append(("not", whole or any(touches(marks, g.start, g.end) for g in nots)))
    if any(f[0] == "name" for f in facts):
        bad, new = key_facts.names([f[:3] for f in facts if f[0] == "name"], text, lang)
        for f in (f for f in facts if f[0] == "name"):
            out.append((f"name {f[1]}", ("marked" if whole or tells("name") else "SILENT") if f[:3] in bad else "red" if whole else "right"))
        said_too = {f[1] for f in key_facts.names([["name", "nobody", None]], *line)[1]}
        more += [(f"name {f[1]}", whole) for f in new if f[1] not in said_too]
    for kind in kinds:
        for part in {"onlyif": ("only", "if")}.get(kind, (kind,)):
            there = re.search(WORDS[part][lang], text, re.I)
            out.append((part, ("red" if whole else "right") if there else "marked" if whole else "SILENT"))
    return out, more


# ---------------------------------------------------------------- one call
def read_run(run: Path) -> dict[str, dict]:
    """Every line of the call: its last state, when its translation stood, and what the moving one said on its way."""
    rows: dict[str, dict] = {}
    for raw in (run / "messages.jsonl").read_text(encoding="utf-8").splitlines():
        m = json.loads(raw)
        data = m.get("data") or {}
        if m.get("type") == "line.gone":
            rows.pop(data.get("line_id") or (data.get("line") or {}).get("id"), None)
            continue
        line = data.get("line")
        if not line or m["type"] == "call.snapshot":
            continue
        row = rows.setdefault(line["id"], {"moving": []})
        row["line"] = line
        now = line.get("translation") or {}
        row["stood"] = row.get("stood") or m["at_ms"] if now.get("state") == "settled" else None
        if now.get("state") == "moving" and now.get("text"):
            row["moving"].append((m["at_ms"], now["text"], now.get("stable", 0)))
        row["last"] = m["at_ms"]
    return rows


def groups(lines: list[dict], rows: list[dict]) -> tuple[list[tuple[list[dict], list[dict]]], list[dict]]:
    """What was said with the lines that came of it: an ear may cut a sentence in two, or make one of two. And the lines that nobody said."""
    out, alone = [([line], []) for line in lines], []
    for row in rows:
        line = row["line"]
        def meets(said: dict) -> bool:
            shared = min(said["end_ms"], line["end_ms"]) - max(said["start_ms"], line["start_ms"])
            return said["side"] == line["side"] and shared > TOGETHER * min(said["end_ms"] - said["start_ms"], line["end_ms"] - line["start_ms"])
        mine = [g for g in out if any(meets(said) for said in g[0])]
        if not mine:
            alone.append(row)
            continue
        mine[0][1].append(row)
        for other in mine[1:]:
            mine[0][0].extend(other[0])
            mine[0][1].extend(other[1])
            out.remove(other)
    return out, alone


def as_in_a_sheet(fact: dict) -> tuple:
    """A fact of the record as the sheets write it: (kind, value, unit)."""
    value = fact.get("value")
    if isinstance(value, dict):
        value = value["min"] if "min" in value else "-".join(str(value[part]) for part in ("day", "month", "year") if value.get(part) is not None)
    return fact["kind"], str(value) if fact["kind"] == "month" and value is not None else value, fact.get("unit")


def joined(rows: list[dict], where: str) -> tuple[str, list[tuple[int, int]], list[tuple]]:
    """The texts of a group in one, the places with a mark, and the facts that a mark speaks of."""
    text, marks, told = "", [], []
    for row in rows:
        line, at = row["line"], len(text)
        of = {fact["id"]: as_in_a_sheet(fact) for fact in line.get("facts") or []}
        here = (line.get("translation") or {}).get("text", "") if where == "translation" else line["shown"]["text"]
        if where == "translation":
            for doubt in (line.get("translation") or {}).get("doubt") or []:
                marks.append((at + doubt["at"][0], at + doubt["at"][1]))
                told += [of[doubt["fact_id"]]] if doubt.get("fact_id") in of else []
        for fact in line.get("facts") or []:
            place = fact.get("in_translation" if where == "translation" else "in_shown")
            if fact.get("state") in RED and place:
                marks.append((at + place[0], at + place[1]))
            told += [of[fact["id"]]] if fact.get("state") in RED and not place else []
        text += here + " "
    return text, marks, told


def other_numbers(line: tuple[str, str], facts: list[list], row: dict, to: str) -> tuple[int, int]:
    """For how many ms the moving translation showed a finished number that nobody said: in its steady part, and in all of it."""
    k = key_facts.reader()
    said, spans = [k.Fact(*f[:3]) for f in facts if f[0] not in ("not", "name")], ([], [])
    for at, text, stable in row["moving"]:
        for f in unsaid(list(k.read(text, to)), *line):
            if f.soft or f.kind == "not" or f.end >= len(text.rstrip()) - 1 or any(k.same(one, f) or str(one.value) == str(f.value) for one in said):
                continue
            spans[1].append(at)
            if f.end <= stable:
                spans[0].append(at)
    until = row["stood"] or row["last"]
    return tuple(until - min(s) if s else 0 for s in spans)


def count_call(call_folder: Path, run: Path, table: dict[str, dict]) -> list[dict]:
    call = json.loads((call_folder / "call.json").read_text(encoding="utf-8"))
    speaks = {side: call["sides"][side]["speaks"] for side in ("me", "them")}
    six = call["name"].startswith("six-")
    out = []
    found, alone = groups(call["lines"], list(read_run(run).values()))
    for row in alone:
        side = row["line"]["side"]
        lang, to = speaks[side], speaks["them" if side == "me" else "me"]
        text, marks, _ = joined([row], "translation")
        out.append({"call": call["name"], "way": f"{lang}-{to}", "n": row["line"]["id"], "id": None, "said": "", "shown": row["line"]["shown"]["text"], "translation": text.strip(), "marks": marks, "right": None,
                    "facts": [], "more": look(("", lang), [], text, marks, to)[1], "lines": 1, "ms": None, "moving": [0, 0]})
    for lines, rows in found:
        side = lines[0]["side"]
        lang, to = speaks[side], speaks["them" if side == "me" else "me"]
        facts = [f for line in lines for f in line["facts"] or []]
        kinds = tuple(kind for line in lines if six for kind in table[line["id"]]["kinds"] if kind in ("if", "only", "onlyif"))
        rows.sort(key=lambda row: row["line"]["start_ms"])
        text, marks, told = joined(rows, "translation")
        shown, red, red_told = joined(rows, "shown")
        words = (" ".join(line["text"] for line in lines), lang)
        result, more = look(words, facts, text, marks, to, kinds, told)
        heard, _ = look(words, facts, shown, red, lang, kinds, red_told)
        result += [("places", TO_READ)] * (six and any(table[line["id"]].get("places") for line in lines))
        stood = [row["stood"] for row in rows]
        out.append({
            "call": call["name"], "way": f"{lang}-{to}", "n": lines[0]["n"], "id": lines[0].get("id"), "said": words[0], "shown": shown.strip(), "translation": text.strip(),
            "marks": marks, "right": " ".join(table[line["id"]][to] for line in lines) if six else None,
            "facts": [[what, how, dict(heard).get(what, TO_READ if what == "places" else None)] for what, how in result], "more": more, "lines": len(rows),
            "ms": max(stood) - max(line["end_ms"] for line in lines) if rows and all(stood) and text.strip() else None,
            "moving": [max(ms) for ms in zip(*(other_numbers(words, facts, row, to) for row in rows))] if rows else [0, 0],
        })
    return out


# ---------------------------------------------------------------- the table
def key(row: dict, what: str) -> str:
    return f"{row['way']} {row['call']} {row['n']} {what}"


def with_hand(rows: list[dict], hand: dict[str, list]) -> list[dict]:
    """What a person read, in place of what the reader found. A correction that fits nothing is a mistake."""
    left = set(hand)
    for row in rows:
        for fact in row["facts"]:
            if (name := key(row, fact[0])) in hand:
                fact[1] = hand[name][0]
                left.discard(name)
        more = []
        for what, marked in row["more"]:
            name = key(row, f"+{what}")
            left.discard(name)
            if hand.get(name, [""])[0] != "none":
                more.append([what, marked])
        row["more"] = more
        if (name := key(row, "meaning")) in hand:
            row["meaning"] = hand[name][0]
            left.discard(name)
    if left:
        raise SystemExit(f"these corrections fit nothing: {', '.join(sorted(left))}")
    return rows


def part(values: list[int], share: float) -> str:
    values = sorted(values)
    return f"{values[max(0, -(-int(share * 1000) * len(values) // 1000) - 1)]:,}" if values else "-"


def table_of(rows: list[dict]) -> list[str]:
    out = ["| direction | lines | key facts | right | red | marked | missing | SILENT | invented | of these heard wrong | meaning right | ms, middle · 95 of 100 | moving showed another number |", "|" + "---|" * 13]
    by = defaultdict(list)
    for row in rows:
        by[row["way"]].append(row)
    for way in (w for w in WAYS if w in by):
        mine = by[way]
        n = Counter(how for row in mine for _, how, _ in row["facts"])
        ear = Counter(how for row in mine for _, how, heard in row["facts"] if how in ("marked", "missing", "SILENT") and heard not in ("right", "red", TO_READ))
        new = sum(not marked for row in mine for _, marked in row["more"])
        ms = [row["ms"] for row in mine if row["ms"] is not None]
        read = [row["meaning"] for row in mine if row.get("meaning")]
        good = f"{sum(x in ('same', 'small') for x in read)} of {len(read)}" if read else "not read"
        moving = [sum(1 for row in mine if row["moving"][i]) for i in (0, 1)]
        out.append(f"| {way} | {sum(bool(row['said']) for row in mine)} | {sum(n.values())} | {n['right']} | {n['red']} | {n['marked']} | {n['missing']} | {n['SILENT']} | {new} | "
                   f"{', '.join(f'{how} {ear[how]}' for how in ear) or '0'} | {good} | {part(ms, 0.5)} · {part(ms, 0.95)} | {moving[0]} steady, {moving[1]} at all |")
    left = sum(how == TO_READ for row in rows for _, how, _ in row["facts"])
    return out + [f"NOT FINISHED: {left} times a person has to read what belongs to what (look.txt)"] * bool(left)


def look_text(rows: list[dict]) -> str:
    k, out = key_facts.reader(), []
    for row in rows:
        to = row["way"].split("-")[1]
        by_words = ["not: by its words"] if any(what == "not" and how in ("right", "red") for what, how, _ in row["facts"]) and not any(f.kind == "not" for f in k.read(row["translation"], to)) else []
        by_words += [f"{what}: by its words" for what, how, _ in row["facts"] if what in SURELY and how in ("right", "red") and is_unsure(what, row["translation"], to)]
        bad = by_words + ["nobody said this line"] * (not row["said"]) + [f"{what}: {how} (caption: {heard})" for what, how, heard in row["facts"] if how != "right"] + [f"+{what}: {'marked' if marked else 'invented'}" for what, marked in row["more"]]
        if bad or row["ms"] is None:
            out.append("\n".join([f"{row['way']} {row['call']} {row['n']}" + (f" [{row['id']}]" if row["id"] else ""), f"  said  {row['said']}", f"  shown {row['shown']}", f"  trans {row['translation']}", f"  marks {row['marks']}", *(f"  * {one}" for one in bad)]))
    return "\n\n".join(out) + "\n"


def main(argv: list[str]) -> int:
    if len(argv) >= 4 and argv[0] == "count" and len(argv) % 2 == 0:
        out = Path(argv[1])
        table = lines_of(LINES.read_text(encoding="utf-8")) | {id: line | {"places": True} for id, line in lines_of(PLACES.read_text(encoding="utf-8")).items()}
        rows = [row for call, run in zip(argv[2::2], argv[3::2]) for row in count_call(Path(call), Path(run), table)]
        out.mkdir(parents=True, exist_ok=True)
        (out / "rows.json").write_text(json.dumps(rows, ensure_ascii=False, indent=1), encoding="utf-8")
        (out / "look.txt").write_text(look_text(rows), encoding="utf-8")
    elif len(argv) in (2, 3) and argv[0] == "table":
        rows = json.loads((Path(argv[1]) / "rows.json").read_text(encoding="utf-8"))
        rows = with_hand(rows, json.loads(Path(argv[2]).read_text(encoding="utf-8")) if len(argv) == 3 else {})
    else:
        print(__doc__)
        return 2
    print("\n".join(table_of(rows)))
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
