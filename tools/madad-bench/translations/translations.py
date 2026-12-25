"""How many translations say the same as the speaker? Two judges read every line without knowing who translated it, a third one reads only the lines
where they disagree, and the shared reader counts the key facts beside them.

    python3 translations.py test JOB [--set hard|money]                  packets with known answers: they test the judges
    python3 translations.py packets JOB rows.jsonl [more.jsonl]          packets with real translations
    python3 translations.py answers JOB --judges NAME [--company X] FILE...   takes answers in; makes packets for the third judge, or the result
    python3 translations.py line JOB                                     the line for the table of rounds

JOB is a folder outside the repository. JOB/packets/ is all a judge may see. JOB/private/ holds the key and the result. An answer file is named after
its packet, then anything: K7QD.1.jsonl, K7QD.2.jsonl. Give one packet to two judges; they must not see each other.

One row of rows.jsonl:
    {"engine": "...", "company": "...", "from": "ar", "to": "en", "said": "<the true words>", "translation": "...", "facts": [["amount", 500, "riyal"]],
     "words": "true" or "heard", "sound": "computer voices"}
words says what the translator was given: the true words, or the words an engine had heard. The judge always sees the true words, so mishearing counts
against the second number and never against the first. sound is needed with "heard". facts may be left out. An empty translation is "missing"; nobody
has to read it. A sentence counts once for an engine, however often it stands there. When its translations differ, the worst one counts.

The judges are tested first. A direction shows no number until the same judges have taken every set of known lines, and in each of them found 95 of 100
wrong lines and called at most 5 of 100 right ones wrong: known_lines.txt; known_lines_hard.txt, with longer lines, smaller shifts and right lines that
look wrong; known_lines_money.txt, with two prices in two coins, which can change places without a wrong number."""
from __future__ import annotations

import argparse
import hashlib
import json
import random
import re
import sys
import unicodedata
from collections import Counter, defaultdict
from math import ceil, comb
from pathlib import Path

HERE = Path(__file__).resolve().parent
if str(HERE) not in sys.path:
    sys.path.insert(0, str(HERE))
import facts as key_facts  # noqa: E402

LANG = {"ar": "Gulf Arabic", "ur": "Urdu", "en": "English"}
WAYS = ("ar-en", "ar-ur", "ur-en", "ur-ar", "en-ar", "en-ur")
THIRD = dict(zip(WAYS, (0, 1, 1, 2, 0, 2)))              # which third of the known lines is wrong in this direction
WORDS = ("same", "small", "missing", "wrong")            # from good to bad; the first two are right
RIGHT = WORDS[:2]
SIZE, FOUND, FALSE = 40, 95.0, 5.0
SETS = {"first": "known_lines.txt", "hard": "known_lines_hard.txt", "money": "known_lines_money.txt"}
AMONG = ("who", "name")                                  # nine lines about two prices would tell a judge what to look for: they stand among these of the first set
WRITTEN = "written sentences"


# ---------------------------------------------------------------- numbers
def span(k: int, n: int) -> tuple[float, float]:
    """The exact 95% range of k out of n, in percent."""
    if not n:
        return 0.0, 100.0

    def edge(more: bool) -> float:
        lo, hi = 0.0, 1.0
        for _ in range(50):
            p = (lo + hi) / 2
            tail = sum(comb(n, x) * p ** x * (1 - p) ** (n - x) for x in (range(k, n + 1) if more else range(k + 1)))
            lo, hi = (p, hi) if (tail < 0.025) == more else (lo, p)
        return 100 * lo
    return (edge(True) if k else 0.0), (edge(False) if k < n else 100.0)


def rate(k: int, n: int) -> dict:
    lo, hi = span(k, n)
    return {"of 100": round(100 * k / n, 1) if n else None, "count": k, "of": n, "range": [round(lo, 1), round(hi, 1)]}


def say(r: dict) -> str:
    return f"{r['of 100']:g} of 100 ({r['count']} of {r['of']}, range {r['range'][0]:.0f} to {r['range'][1]:.0f})" if r["of"] else "none"


# ---------------------------------------------------------------- the known lines
def fact(text: str) -> list:
    """"amount 500 riyal" -> ["amount", 500, "riyal"]"""
    kind, _, rest = text.partition(" ")
    if kind in ("amount", "number", "percent", "duration", "time"):
        value, _, unit = rest.partition(" ")
        return [kind, int(value), unit or None]
    return [kind, rest or kind, None]


def known(which: str = "first") -> list[dict]:
    out = []
    for line in (HERE / SETS[which]).read_text(encoding="utf-8").splitlines():
        if m := re.fullmatch(r"\[(\d+)\] ([\w-]+) \|(.*)", line):
            out.append({"id": m[1], "kind": m[2], "facts": [fact(part.strip()) for part in m[3].split(",") if part.strip()], "unsure": set(), **{lang: {"=": [], "~": [], "+": [], "-": []} for lang in LANG}})
        elif m := re.fullmatch(r"(ar|ur|en) ([=~+-])(\??) (.+)", line):
            out[-1][m[1]][m[2]].append(m[4])
            if m[3]:
                out[-1]["unsure"].add(m[1] + m[2])
        elif line.strip() and not line.startswith("#"):
            raise ValueError(f"{SETS[which]}: {line}")
    return out


def test_rows(which: str = "first") -> list[dict]:
    """Every known line once in every direction. First set: a third is wrong, another third in each direction with the same goal, every kind of mistake
    alike; from the right ones the clumsy version is taken when there is one, else the second wording in every other line. The other sets: a sentence has
    only one translation in each language, so the file itself says whether it is right."""
    rows, seen = [r for r in test_rows() if r["kind"] in AMONG] if which == "money" else [], Counter()
    for s in known(which):
        at = seen[s["kind"]]
        seen[s["kind"]] += 1
        for k, way in enumerate(WAYS):
            a, b = way.split("-")
            said, there = s[a]["="][0], s[b]
            wrong = at % 3 == THIRD[way] if which == "first" else bool(there["-"])
            if there["+"]:
                text = there["+"][0]
            elif wrong:
                text = said if there["-"][0] == "@original" else there["-"][0]
            else:
                text = there["~"][0] if there["~"] else there["="][-1] if (at + k) % 2 else there["="][0]
            rows.append({"engine": "known", "from": a, "to": b, "said": said, "translation": text, "facts": s["facts"], "words": "true", "sound": WRITTEN,
                         "line": s["id"], "kind": s["kind"], "truth": "wrong" if wrong else "small" if there["~"] else "same",
                         "sure": not {a + "=", b + ("-" if wrong else "+")} & s["unsure"]})
    return rows


# ---------------------------------------------------------------- packets
def pair(row: dict) -> tuple:
    return row["from"], row["to"], row["said"].strip(), row["translation"].strip()


def checked(row: dict, where: str) -> dict:
    row = {"engine": "?", "company": "?", "words": "true", "translation": "", **row}
    row["translation"] = row["translation"] or ""
    row.setdefault("sound", WRITTEN if row["words"] == "true" else None)
    if f"{row.get('from')}-{row.get('to')}" not in WAYS or not str(row.get("said", "")).strip() or row["words"] not in ("true", "heard") or not row["sound"]:
        raise SystemExit(f"{where}: needs from, to, said, translation, words (true or heard) and, for heard words, sound")
    return row


def packet(way: str, items: list[tuple], taken=()) -> tuple[str, str]:
    """(name, text). The name comes from the text, so it tells nothing. A third judge may get exactly the lines of an earlier packet: then the same text
    needs another name."""
    a, b = (LANG[x] for x in way.split("-"))
    body = "\n\n".join(f"{n}\nORIGINAL: {' '.join(said.split())}\nTRANSLATION: {' '.join(text.split())}" for n, (_, _, said, text) in enumerate(items, 1))
    text = f"""{(HERE / 'RULE.md').read_text(encoding='utf-8').strip()}

---

# Packet NAME: {len(items)} lines, {a} to {b}

Read the rule above. Then judge every line on its own, from these words only: open no file, search nothing, ask nobody. Lines are mixed and do not
belong together. There is no expected number of mistakes.

Answer with one JSON line for each number, from 1 to {len(items)}, and nothing else. First the reason (at most 12 words, in English; "" when nothing is wrong),
then the word: same, small, missing or wrong.

{{"n": 1, "why": "", "verdict": "same"}}
{{"n": 2, "why": "...", "verdict": "wrong"}}

---

{body}
"""
    digest = int(hashlib.sha256(text.encode()).hexdigest(), 16)
    name = next(x for at in range(40) if (x := "".join("ABCDEFGHJKLMNPQRSTUVWXYZ23456789"[digest >> 5 * (at + k) & 31] for k in range(5))) not in taken)
    return name, text.replace("# Packet NAME:", f"# Packet {name}:")


def pack(pairs: list[tuple], size: int = SIZE, taken=()) -> dict[str, tuple[str, list[tuple]]]:
    """Packets of one direction each. An original stands only once in a packet, or a judge would compare two translators."""
    out = {}
    for way in WAYS:
        by_said = defaultdict(list)
        for p in sorted(set(p for p in pairs if f"{p[0]}-{p[1]}" == way)):
            by_said[p[2]].append(p)
        if not by_said:
            continue
        r = random.Random(json.dumps([way, sorted(by_said)], ensure_ascii=False))
        order = list(by_said)
        r.shuffle(order)
        many = max(ceil(sum(map(len, by_said.values())) / size), max(map(len, by_said.values())))
        boxes, at = [[] for _ in range(many)], 0
        for said in order:
            for p in r.sample(by_said[said], len(by_said[said])):
                boxes[at % many].append(p)
                at += 1
        for box in boxes:
            r.shuffle(box)
            name, text = packet(way, box, {*taken, *out})
            out[name] = (text, box)
    return out


def write(job: Path, packets: dict, third: bool = False) -> list[str]:
    folder = job / ("packets-third" if third else "packets")
    folder.mkdir(parents=True, exist_ok=True)
    for name, (text, _) in packets.items():
        (folder / f"{name}.md").write_text(text, encoding="utf-8")
    return [str(folder / f"{name}.md") for name in packets]


def start(job: Path, rows: list[dict], test: str | None, size: int = SIZE) -> dict:
    """test: which set of known lines this is, or None when the rows are real translations."""
    if (job / "private/job.json").exists():
        raise SystemExit(f"{job} has a job already: take a new folder")
    packets = pack([pair(r) for r in rows if r["translation"].strip()], size)
    state = {"test": test, "rows": rows, "packets": {name: box for name, (_, box) in packets.items()}, "third": {}}
    write(job, packets)
    save(job, "job.json", state)
    return state


def save(job: Path, name: str, what: dict) -> None:
    (job / "private").mkdir(parents=True, exist_ok=True)
    (job / "private" / name).write_text(json.dumps(what, ensure_ascii=False, indent=1), encoding="utf-8")


def load(job: Path, name: str = "job.json") -> dict:
    return json.loads((job / "private" / name).read_text(encoding="utf-8"))


# ---------------------------------------------------------------- answers
def objects(text: str):
    """Every {"n": ...} in a text: one on each line as asked, or in a list, or in a list inside something else, as some judges answer."""
    at, read = 0, json.JSONDecoder().raw_decode
    while (at := text.find("{", at)) >= 0:
        try:
            a, end = read(text, at)
        except ValueError:
            a, end = {}, at
        if "n" in a:
            yield a
        at = end if "n" in a else at + 1


def read_answers(path: Path, many: int) -> list[dict]:
    """One answer for every number. A number without an answer, or with two different ones, is never guessed."""
    got, bad = {}, []
    for a in objects(path.read_text(encoding="utf-8")):
        n, verdict = a["n"], str(a.get("verdict", "")).strip().lower()
        if not isinstance(n, int) or not 1 <= n <= many or verdict not in WORDS:
            bad.append(f"no such number or word: {str(a)[:60]}")
        elif n in got and got[n]["verdict"] != verdict:
            bad.append(f"two answers for {n}")
        else:
            got[n] = {"verdict": verdict, "why": str(a.get("why", ""))}
    if lost := [n for n in range(1, many + 1) if n not in got]:
        bad.append(f"no answer for {', '.join(map(str, lost))}")
    if bad:
        raise SystemExit(f"{path.name} is not taken: " + "; ".join(bad))
    return [got[n] for n in range(1, many + 1)]


def settle(answers: list[dict]) -> dict | None:
    """The word of two judges, or of three. None: they disagree about right or wrong, and the third one has not read it yet. On the same side the
    stricter word counts."""
    sides = Counter(a["verdict"] in RIGHT for a in answers)
    side, votes = sides.most_common(1)[0]
    if votes < 2:
        return None
    return {"verdict": max((a["verdict"] for a in answers if (a["verdict"] in RIGHT) == side), key=WORDS.index), "votes": [a["verdict"] for a in answers], "why": [a["why"] for a in answers if a["why"]]}


def take(job: Path, files: list[Path], judges: str, company: str) -> tuple[dict | None, list[str]]:
    """(the result, or None; the new packets for the third judge)"""
    state = load(job)
    names = {**state["packets"], **state["third"]}
    votes, heard = defaultdict(list), Counter()
    for f in sorted(files):
        name = re.split(r"[^A-Z0-9]", f.name)[0]
        if name not in names:
            raise SystemExit(f"{f.name}: this job has no packet {name}")
        heard[name] += 1
        for p, a in zip(names[name], read_answers(f, len(names[name]))):
            votes[tuple(p)].append((name in state["third"], a))
    short = [n for n in state["packets"] if heard[n] != 2] + [n for n in state["third"] if heard[n] > 1]
    if short:
        raise SystemExit("two answer files for every packet, one for a packet of the third judge. Look at: " + ", ".join(short))
    final = {p: settle([a for _, a in sorted(v, key=lambda x: x[0])]) for p, v in votes.items()}
    waiting = [p for p, x in final.items() if x is None]
    if waiting:
        if not state["third"]:
            packets = pack(waiting, taken=state["packets"])
            state["third"] = {name: box for name, (_, box) in packets.items()}
            save(job, "job.json", state)
            return None, write(job, packets, third=True)
        if set(waiting) - {tuple(p) for box in state["third"].values() for p in box}:
            raise SystemExit("other lines are open now than when the packets for the third judge were made: an answer file of the first two has changed")
        return None, [str(job / "packets-third" / f"{n}.md") for n in state["third"] if not heard[n]]
    rows = []
    for r in state["rows"]:
        x = final.get(pair(r), {"verdict": "missing", "votes": [], "why": ["no translation came"]})
        rows.append({**r, **x, **({"check": key_facts.check(r["facts"], r["translation"], r["to"])} if "facts" in r else {})})
    out = {"judges": judges, "judges' company": company, "test": state["test"], "ways": judged(rows) if state["test"] else counted(rows), "rows": rows}
    save(job, "result.json", out)
    return out, []


# ---------------------------------------------------------------- the judges are judged
def judged(rows: list[dict]) -> dict:
    out = {}
    for way in WAYS:
        every = [r for r in rows if f"{r['from']}-{r['to']}" == way]
        mine = [r for r in every if r["sure"]]                # the others count when a native speaker has read them
        if not mine:
            continue
        wrong, right = [r for r in mine if r["truth"] == "wrong"], [r for r in mine if r["truth"] != "wrong"]
        found, false = [r for r in wrong if r["verdict"] not in RIGHT], [r for r in right if r["verdict"] not in RIGHT]
        facts = [r for r in mine if r["facts"]]
        by_number = lambda r: bool(r["check"]["wrong"] or r["check"]["added"])
        out[way] = {"wrong ones found": rate(len(found), len(wrong)), "right ones called wrong": rate(len(false), len(right)),
                    "the two agree on right or wrong": rate(sum((r["votes"][0] in RIGHT) == (r["votes"][1] in RIGHT) for r in mine), len(mine)),
                    "passed": 100 * len(found) >= FOUND * len(wrong) and 100 * len(false) <= FALSE * len(right),
                    "not found": [[r["line"], r["kind"]] for r in wrong if r not in found], "called wrong": [[r["line"], r["why"]] for r in false],
                    "wait for a native speaker": [[r["line"], r["truth"], r["verdict"]] for r in every if not r["sure"]],
                    "key facts: wrong lines found": rate(sum(by_number(r) for r in facts if r["truth"] == "wrong"), sum(r["truth"] == "wrong" for r in facts)),
                    "key facts: right lines called wrong": rate(sum(by_number(r) for r in facts if r["truth"] != "wrong"), sum(r["truth"] != "wrong" for r in facts))}
    return out


# ---------------------------------------------------------------- the translators
def sentence(row: dict) -> str:
    """What was said, so that a space, a full stop or a capital makes no new sentence of it."""
    return " ".join(unicodedata.normalize("NFKC", row["said"]).casefold().split()).strip(" .,!?؟،۔")


def once(rows: list[dict]) -> list[dict]:
    """Every sentence once: the same line three hundred times is one line, and proves no more than one. The worst translation of it counts."""
    bad = lambda r: (WORDS.index(r["verdict"]), len(r["check"]["wrong"]) + len(r["check"]["added"]) if "check" in r else 0)
    out = {}
    for r in rows:
        s = sentence(r)
        out[s] = max(out.get(s, r), r, key=bad)
    return list(out.values())


def counted(rows: list[dict]) -> list[dict]:
    groups = defaultdict(list)
    for r in rows:
        groups[r["engine"], r["company"], r["words"], r["sound"], f"{r['from']}-{r['to']}"].append(r)
    out = []
    for (engine, company, words, sound, way), every in sorted(groups.items(), key=lambda g: (g[0][:4], WAYS.index(g[0][4]))):
        rs = once(every)
        n, checks = Counter(r["verdict"] for r in rs), [r["check"] for r in rs if "check" in r]
        said = sum(c["facts"] for c in checks)
        out.append({"engine": engine, "company": company, "words": words, "sound": sound, "way": way, "the same sentence again": len(every) - len(rs), "right": rate(sum(n[w] for w in RIGHT), len(rs)), **{w: n[w] for w in WORDS},
                    "key facts right": rate(said - sum(len(c["wrong"]) for c in checks), said), "key facts added": sum(len(c["added"]) for c in checks),
                    "right for the judges, a key fact wrong for the reader": sum(r["verdict"] in RIGHT and bool(r["check"]["wrong"] or r["check"]["added"]) for r in rs if "check" in r)})
    return out


def line(result: dict, tested: dict | None) -> str:
    """One cell for the table of rounds: every direction and both numbers on their own, each with its range and where the words came from."""
    known_ways = tested["ways"] if tested else {}
    out = []
    for g in result["ways"]:
        what = "the true words" if g["words"] == "true" else "the heard words"
        head = f"{g['way']}, {g['engine']}, {what}, {g['sound']}: "
        if g["way"] not in known_ways or not known_ways[g["way"]]["passed"]:
            out.append(head + "no number, these judges have not passed every set of known lines for this direction")
        elif "?" in (g["company"], result["judges' company"]):
            out.append(head + "no number, nobody wrote down which company made the translation and which one the judges")
        elif g["company"] == result["judges' company"]:
            out.append(head + "no number, the judges are of the translator's own company")
        else:
            facts = f"; key facts {say(g['key facts right'])}, {g['key facts added']} added" if g["key facts right"]["of"] else ""
            out.append(head + f"{say(g['right'])}, {g['small']} of them clumsy{facts}")
    return "<br>".join(out)


def table(result: dict) -> str:
    if result["test"]:
        out = ["| | wrong ones found | right ones called wrong | the two agree | passed | not counted yet | key facts alone: found | key facts alone: false |", "|---" * 8 + "|"]
        for way, w in result["ways"].items():
            out.append(f"| {way} | {say(w['wrong ones found'])} | {say(w['right ones called wrong'])} | {say(w['the two agree on right or wrong'])} | {'yes' if w['passed'] else 'NO'} | {len(w['wait for a native speaker'])} | "
                       f"{say(w['key facts: wrong lines found'])} | {say(w['key facts: right lines called wrong'])} |")
        for way, w in result["ways"].items():
            out += [f"{way}, line {n} ({kind}): the mistake was not found" for n, kind in w["not found"]] + [f"{way}, line {n}: right, but called wrong ({'; '.join(why)})" for n, why in w["called wrong"]]
        return "\n".join(out)
    out = ["| direction | engine | the translator got | sound | right | clumsy | part missing | wrong | key facts right | added | look at |", "|---" * 11 + "|"]
    for g in result["ways"]:
        out.append(f"| {g['way']} | {g['engine']} | {g['words']} words | {g['sound']} | {say(g['right'])} | {g['small']} | {g['missing']} | {g['wrong']} | {say(g['key facts right'])} | {g['key facts added']} | "
                   f"{g['right for the judges, a key fact wrong for the reader']} |")
    out += [f"{g['way']}, {g['engine']}, {g['words']} words: {g['the same sentence again']} rows with a sentence that is there already; it counts once" for g in result["ways"] if g["the same sentence again"]]
    return "\n".join(out)


def book(job: Path) -> Path:
    """Where the results of the judges' tests stay, for each kind of judge and each set of known lines: beside the jobs."""
    return job.resolve().parent / "judges.json"


def passed(tests: dict | None) -> dict:
    """A direction is passed when these judges have taken every set of known lines and passed it there. A set nobody gave them is not passed."""
    ways = [(tests or {}).get(name, {}).get("ways", {}) for name in SETS]
    return {"ways": {way: {"passed": all(w.get(way, {}).get("passed", False) for w in ways)} for way in WAYS}}


def main(argv: list[str] | None = None) -> int:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("do", choices=["test", "packets", "answers", "line"])
    ap.add_argument("job", type=Path)
    ap.add_argument("files", type=Path, nargs="*")
    ap.add_argument("--judges", help="a name for this kind of judge; their test counts only for the same name")
    ap.add_argument("--company", default="?", help="who made the judge: never the company that made the translation")
    ap.add_argument("--size", type=int, default=SIZE)
    ap.add_argument("--set", choices=SETS, default="first", help="which known lines, for test")
    a = ap.parse_intermixed_args(argv)
    if a.do in ("test", "packets"):
        rows = test_rows(a.set) if a.do == "test" else [checked(json.loads(x), f"{f.name} line {n}") for f in a.files for n, x in enumerate(f.read_text(encoding="utf-8").splitlines(), 1) if x.strip()]
        if not rows:
            raise SystemExit("no rows")
        state = start(a.job, rows, a.set if a.do == "test" else None, a.size)
        print(f"{len(rows)} rows, {len(state['packets'])} packets, two judges for each:\n" + "\n".join(str(a.job / "packets" / f"{n}.md") for n in state["packets"]))
    elif a.do == "answers":
        if not a.judges:
            raise SystemExit("--judges NAME is needed")
        result, third = take(a.job, a.files, a.judges, a.company)
        if result is None:
            print("the two disagree on some lines. One more judge for each of these, then the same command with the new files as well:\n" + "\n".join(third))
            return 0
        if result["test"]:
            b = book(a.job)
            all_of_them = json.loads(b.read_text(encoding="utf-8")) if b.exists() else {}
            all_of_them.setdefault(a.judges, {})[result["test"]] = {"job": a.job.name, "ways": result["ways"]}
            b.write_text(json.dumps(all_of_them, ensure_ascii=False, indent=1), encoding="utf-8")
        print(table(result))
    else:
        result = load(a.job, "result.json")
        if result["test"]:
            raise SystemExit("this job tested the judges; it says nothing about a translator")
        b = book(a.job)
        print(line(result, passed(json.loads(b.read_text(encoding="utf-8")).get(result["judges"]) if b.exists() else None)))
    return 0


if __name__ == "__main__":
    sys.exit(main())
