"""The engine match: every speech engine hears the same short clips, and the bench's own rules count what it wrote.

    python3 match.py clips DIR [--rounds 001] [--sound clean,phone,street]   cuts the clips. Once for each folder
    python3 match.py run   DIR --program madad-clip --plan                   who can be asked, what is missing, what it costs. Nobody is asked
    python3 match.py run   DIR --program madad-clip --usd 5 [--lang ur]      asks, keeps every answer, writes the tables
    python3 match.py count DIR                                               the tables again: no key, no net, no engine

--sound clean --each 4 takes 20 clips, the same ones every time: enough to see that an engine answers and what it bills.

Who takes part stands in engines.json, which clips there are in clips.json, each with its checksum: another clip is refused. The words that were
said stay in the bench's own folder. People's voices come from --people, a folder outside git: <open or locked>/<code>/clips.jsonl, one line for a
clip {"id", "talk", "lang", "wav", "text", "facts", "words", "country"}. What an engine wrote for a locked sentence is kept apart, in DIR/locked, and no
table shows a sentence.

Money: without --usd nothing starts. When the clips would cost more than that, or more than is left of the bench's limit for a day, nothing starts
either, because engines that stopped at different clips cannot be compared. The price of a clip is put aside before it goes out, so the sum never goes
over, however many engines are asked at a time. A clip without an answer counts as paid when the vendor may bill it. The same command again asks only
what has no answer yet; what the bench has already asked is taken from there.

Exit code 1: an engine did not finish. 2: something is missing. 4: money."""
from __future__ import annotations

import argparse
import fcntl
import hashlib
import json
import math
import os
import re
import shutil
import subprocess
import sys
import threading
import wave
from collections import Counter, defaultdict
from concurrent.futures import ProcessPoolExecutor, ThreadPoolExecutor
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.dont_write_bytecode = True
sys.path[:0] = [p for p in (str(HERE), str(HERE.parent)) if p not in sys.path]          # this folder and the bench
from winner import PERSON, decide  # noqa: E402

TALKS = {"ar": "Arabic", "ar-en": "Arabic with English words", "ur": "Urdu", "ur-en": "Urdu with English words", "en": "English"}
JOBS = ("ear 1", "ear 2", "other family")                    # what the tables can decide
CUSTOMERS = ", for customers"                                # a second answer for a job whose engine of today may hear no customer
NOT_BILLED = ("unsupported", "bad_sound", "bad_line", "refused", "busy")      # nothing went out, or it was sent back
ENOUGH = 0.95                                                # an engine with fewer answers is not compared: it would take too many clips from the others
HOLES = 0.01                                                 # with more clips than this left out, the verdict about an engine says so in its first line


# ---------------------------------------------------------------- clips
def cut_clips(folder: Path, rounds: list[str], sounds: list[str], each: int = 0) -> dict:
    """The lines of these rounds as the app cuts them out of a call (tape.alone), so what the bench has asked before is not asked again. A sentence
    that comes twice is taken once, the open one before the locked one: counted twice, it would make every range look narrower than it is."""
    from common import SOUND, finished, sentences
    from degrade import one, save
    from tape import alone
    out, taken = {}, set()
    for name in rounds:
        source, seen = SOUND / f"clean/round-{name}", Counter()
        rows, silent = defaultdict(list), 0
        for r in sorted(sentences(f"round-{name}"), key=lambda r: "locked" in r["id"]):
            kind = ("locked-" if "locked" in r["id"] else "") + (r.get("talk") or r.get("mix", r["lang"]).replace("+", "-")).removeprefix("locked-")
            if not (source / kind / f"{r['id']}.wav").exists():
                silent += 1
            elif (not each or seen[kind] < each) and (r["lang"], r["text"]) not in taken:
                taken.add((r["lang"], r["text"]))
                seen[kind] += 1
                rows[kind].append(r)
        if silent:
            print(f"round {name}: {silent} sentences have no sound yet and are not on the list", file=sys.stderr)
        for kind, mine in rows.items():
            for i in (r["id"] for r in mine):
                clean = folder / f"clips/{name}/{kind}/clean/{i}.wav"
                if not clean.exists():
                    with finished(clean) as tmp:
                        save(tmp, alone(source / kind / f"{i}.wav"))
                for s in sounds:
                    path = folder / f"clips/{name}/{kind}/{s}/{i}.wav"
                    one((s, clean, path, None))
                    out.setdefault(name, {}).setdefault(kind, {}).setdefault(s, {})[i] = checksum(path)
    return out


def pcm(path: Path) -> bytes:
    with wave.open(str(path)) as w:
        return w.readframes(w.getnframes())


def checksum(path: Path) -> str:
    return hashlib.sha256(pcm(path)).hexdigest()[:16]


def clip(row: dict, path: Path, talk: str, sound: str, locked: bool, sha: str | None = None, **more) -> dict:
    data = pcm(path)
    is_ = hashlib.sha256(data).hexdigest()[:16]
    if sha not in (None, is_):
        raise SystemExit(f"{path} is not the clip on the list")
    return {"id": row["id"], "talk": talk, "lang": row["lang"], "sound": sound, "locked": locked, "wav": path, "ms": len(data) // 32, "sha": is_, "text": row["text"], "facts": row["facts"], "words": row.get("words"),
            "voices": "computer voices", "country": None, **more}


def clips_of(folder: Path, list_: Path, people: Path | None = None, langs: list[str] | None = None, sounds: list[str] | None = None, each: int = 0) -> list[dict]:
    """The clips of the list with what was said in them, from the bench's own files. each: only the first ones of every kind of talk and sound."""
    from common import sentences
    if not list_.exists():
        raise SystemExit(f"no {list_}: first python3 match.py clips {folder} --rounds 001")
    out, seen = [], Counter()
    for name, kinds in json.loads(list_.read_text(encoding="utf-8"))["clips"].items():
        said = {r["id"]: r for r in sentences(f"round-{name}")}
        for kind, by_sound in kinds.items():
            for s, ids in by_sound.items():
                talk = kind.removeprefix("locked-")
                if (langs and talk not in langs) or (sounds and s not in sounds):
                    continue
                for i, sha in ids.items():
                    path = folder / f"clips/{name}/{kind}/{s}/{i}.wav"
                    if not path.exists():
                        raise SystemExit(f"no {path}: first python3 match.py clips {folder}")
                    out.append(clip(said[i], path, talk, s, kind != talk, sha))
    for f in sorted(people.glob("*/*/clips.jsonl")) if people else ():
        for r in map(json.loads, f.read_text(encoding="utf-8").splitlines()):
            if not langs or r["talk"] in langs:
                out.append(clip({**r, "id": f"{f.parent.name}/{r['id']}"}, f.parent / r["wav"], r["talk"], "as recorded", f.parent.parent.name == "locked", voices="people", country=r.get("country")))
    if each:
        group = lambda c: (c["voices"], c["talk"], c["country"], c["sound"], c["locked"])
        out = [c for c in out if not seen.update([group(c)]) and seen[group(c)] <= each]
    if not out:
        raise SystemExit("no clips for this choice")
    return out


# ---------------------------------------------------------------- engines and money
def price(rate: dict, ms: int) -> float:
    """What a vendor takes for a clip of this length, in dollars, rounded up as the drivers do."""
    (kind, r), = rate.items()
    billed = max(ms, r["min_billed_ms"]) if kind == "sound" else -(-max(ms, 1) // r["step_ms"]) * r["step_ms"]
    return -(-billed * r["per_hour"] // 3_600_000) / 1e6


def cost(engine: dict, c: dict) -> float:
    """silence_ms: a stream goes on after the last word until the line has ended, and that is paid too."""
    return price(engine["price"]["rate"], c["ms"] + engine.get("silence_ms", 0)) if engine["price"] else 0.0


def engines_of(file: Path, program: str | None = None, opted_out=(), regions: dict[str, str] | None = None) -> list[dict]:
    """The rows of engines.json, each with its command and with what is still missing before it can be asked."""
    regions, out = regions or {}, []
    rows = [json.loads(x) for x in subprocess.run([program, "--list"], capture_output=True, text=True, check=True).stdout.splitlines()] if program else []
    drivers = {r["id"]: r for r in rows}
    for e in json.loads(file.read_text(encoding="utf-8"))["engines"]:
        e = {"langs": [], "price": None, "family": None, "missing": [], "cmd": [], **e}
        if why := e.get("not measured"):
            e["missing"] = [why]
        elif "driver" in e:
            d = drivers.get(e["driver"])
            if d is None:
                e["missing"] = ["no such driver" if program else "the drivers' command, --program"]
            else:
                yes = e["driver"] in opted_out
                e.update(langs=d["languages"], price=d["price"], family=d["family"], key_env=d["key_env"], missing=[n for n in d["needs"] if n == "a driver" or not yes])
                e["cmd"] = [program, "--engine", e["driver"], *(["--model", e["model"]] if "model" in e else []), *(["--region", regions[e["driver"]]] if e["driver"] in regions else []), *(["--opted-out"] if yes else [])]
        else:
            e["cmd"] = [x.format(python=sys.executable, here=HERE) for x in e["cmd"]]
        if e["cmd"] and e.get("key_env") and not os.environ.get(e["key_env"]):
            e["missing"] = [*e["missing"], f"the key in {e['key_env']}"]
        out.append(e)
    return out


def of_this_computer(names: list[str]) -> list[dict]:
    """An engine of ears.json. It is asked only when somebody names it, because it needs gigabytes of memory."""
    from ears import known
    return [{"name": n, "jobs": [], "family": None, "langs": ["ar", "ur", "en"], "price": None, "missing": [], "assumed_ms": spec.get("nominal_ms", 500), "cmd": spec["cmd"]} for n, spec in known().items() if n in names]


class Ceiling:
    def __init__(self, usd: float, purse, a_day: float):
        self.usd, self.purse, self.a_day, self.aside, self.lock = usd, purse, a_day, 0.0, threading.Lock()

    def left(self) -> float:
        return min(self.usd - self.purse.spent, self.a_day - self.purse.day()) - self.aside

    def put_aside(self, usd: float) -> bool:
        with self.lock:
            enough = usd <= self.left() + 1e-9
            self.aside += usd if enough else 0
        return enough

    def pay(self, aside: float, usd: float) -> None:
        with self.lock:
            self.purse.pay(usd)
            self.aside -= aside


# ---------------------------------------------------------------- answers
class Book:
    """The answers of one engine, one line each; the last one for a clip counts. A line that a stopped run left half written is no answer. Beside them
    stands how the engine was set: answers of another setting do not count as given."""

    def __init__(self, folder: Path, engine: str):
        self.engine, self.paths, self.hello, self.got, self.lock = engine, {False: folder / f"answers/{engine}.jsonl", True: folder / f"locked/answers/{engine}.jsonl"}, {}, {}, threading.Lock()
        for path in self.paths.values():
            text = path.read_text(encoding="utf-8") if path.exists() else ""
            for line in text.splitlines():
                try:
                    x = json.loads(line)
                except json.JSONDecodeError:
                    continue
                if "hello" in x:
                    self.hello[x["set"]] = x["hello"]
                else:
                    self.got[x["sha"]] = x
            if text and not text.endswith("\n"):
                path.write_text(text + "\n", encoding="utf-8")

    def has(self, c: dict, way: str | None = None) -> bool:
        x = self.got.get(c["sha"])
        return x is not None and "error" not in x and way in (None, x["set"])

    def write(self, line: dict, locked: bool = False) -> None:
        self.paths[locked].parent.mkdir(parents=True, exist_ok=True)
        with self.lock, self.paths[locked].open("a", encoding="utf-8") as f:
            f.write(json.dumps(line, ensure_ascii=False) + "\n")

    def opens(self, hello: dict) -> str:
        way = hashlib.sha256(json.dumps([hello["engine"], hello["settings"]], sort_keys=True, ensure_ascii=False).encode()).hexdigest()[:12]
        if way not in self.hello:
            self.hello[way] = hello
            self.write({"set": way, "hello": hello})
        return way

    def add(self, c: dict, way: str, got: dict) -> None:
        self.got[c["sha"]] = {"clip": c["id"], "sound": c["sound"], "sha": c["sha"], "set": way, **got}
        self.write(self.got[c["sha"]], c["locked"])


def kept(name: str, hello: dict, c: dict, sound: bytes) -> Path:
    """Where the bench keeps the answer of this engine to this clip (Ear.kept in ears.py)."""
    from common import WORK
    key = hashlib.sha256(json.dumps([hello["engine"], hello["settings"], c["lang"], []], sort_keys=True, ensure_ascii=False).encode() + sound).hexdigest()
    return WORK / "answers" / name / key[:2] / f"{key}.json"


def from_the_bench(e: dict, hello: dict, way: str, clips: list[dict], book: Book) -> None:
    for c in clips:
        if not book.has(c, way) and (path := kept(e["name"], hello, c, pcm(c["wav"]))).exists():
            got = json.loads(path.read_text(encoding="utf-8"))
            book.add(c, way, {**got, "cost_usd": got.get("cost_usd", 0.0)})


def last_setting(name: str) -> dict | None:
    """How an engine of this computer was set in the bench's last run. When it has heard every clip there, it does not have to start."""
    from common import WORK
    runs = sorted((WORK / "runs").glob("*/manifest.json"), key=lambda p: p.stat().st_mtime, reverse=True)
    return next(({k: e[k] for k in ("engine", "family", "settings")} for p in runs for e in json.loads(p.read_text(encoding="utf-8"))["ears"].values() if e["name"] == name and "settings" in e), None)


def ask(e: dict, clips: list[dict], cmd: list[str], book: Book, money: Ceiling, stop: threading.Event) -> str:
    """One process answers these clips. Returns why it did not finish, or nothing."""
    from ears import GIVE_UP_AFTER, Process
    row, p = 0, None
    try:
        p = Process(e["name"], cmd)
        hello = {k: p.hello.get(k) for k in ("engine", "family", "settings")}
        way = book.opens({**hello, "price": e["price"]})
        from_the_bench(e, hello, way, clips, book)
        for c in clips:
            if stop.is_set() or book.has(c, way):
                continue
            aside, sound = cost(e, c), pcm(c["wav"])
            if not money.put_aside(aside):
                stop.set()
                return "the money is over"
            got, paid = {"error": "stopped"}, aside
            try:
                got, = p.ask([(c["sha"], sound, c["lang"], ())])
                paid = got.get("cost_usd", 0.0 if got.get("error") in NOT_BILLED else aside)
            finally:                                           # when the process dies, the clip may be on its way: paid
                money.pay(aside, paid)
            got.pop("id")
            book.add(c, way, {**got, "cost_usd": paid})
            row = row + 1 if "error" in got else 0
            if row >= GIVE_UP_AFTER:
                return f"{row} errors in a row, the last one: {got['error']}"
        p.p.stdin.close()
        p.p.wait(180)                                        # a driver deletes its copies at the vendor before it ends
    except (RuntimeError, OSError, subprocess.TimeoutExpired) as x:
        return str(x) or type(x).__name__
    finally:
        if p is not None and not p.p.stdout.closed:
            p.close()
    return ""


def ask_all(e: dict, clips: list[dict], folder: Path, money: Ceiling, stop: threading.Event) -> str:
    """One engine, every clip. The app tells an engine when the speakers mix English in; only the drivers have a word for it."""
    book, cmd = Book(folder, e["name"]), e["cmd"]
    if e["price"] is None and (hello := last_setting(e["name"])):
        from_the_bench(e, hello, book.opens(hello), clips, book)
        if all(map(book.has, clips)):
            return ""
    mixed = [c for c in clips if "-" in c["talk"]] if "driver" in e else []
    parts = [([c for c in clips if c not in mixed], cmd), (mixed, [*cmd, "--with-english"])]
    many = e.get("at once", 1)
    for mine, cmd in parts:
        if mine and not stop.is_set():
            with ThreadPoolExecutor(many) as pool:
                why = [w for w in pool.map(lambda k: ask(e, mine[k::many], cmd, book, money, stop), range(min(many, len(mine)))) if w]
            if why:
                return why[0]
    return ""


# ---------------------------------------------------------------- counting
def whose_rules() -> str:
    """Which rules read and compare the lines of these tables: those of the app at one commit (rules.py keeps a program in a folder of that name),
    or the bench's own in Python, which no customer has."""
    program = Path(os.environ.get("MADAD_RULES", ""))
    if not program.name:
        return "the bench's Python rules, not those of the app: MADAD_RULES is not set"
    if re.fullmatch(r"[0-9a-f]{12}", program.parent.name):
        return f"the app's, commit {program.parent.name}"
    return f"the program {hashlib.sha256(program.read_bytes()).hexdigest()[:12]}, of no known commit"


class Rules:
    """The bench's own rules. A line is counted by bench_score.judge. Two ears together go the bench's own way of a line (path_full), one clip at a time,
    with the answers they gave; asked again, an ear says the same. What stands on the screen then, with its red lines, is counted the same way."""

    def __init__(self):
        import bench_score
        import path_full
        import record
        self.judge, self.share, self.one_in_100, self.text = bench_score.judge, bench_score.share, bench_score.one_in_100, bench_score.text
        self.way, self.record = path_full.Path, record

    def together(self, c: dict, first: dict, second: dict) -> list[dict]:
        class Kept:
            def __init__(self, got: dict):
                self.engine, self.got = got["engine"], got

            def hear(self, *_) -> dict:
                return {"text": "", **self.got}
        line = {"clip": c["id"], "set": "", "lang": c["lang"], "start_ms": 300, "end_ms": c["ms"] - 300, "truth": c["text"], "truth_facts": c["facts"], "words": c["words"]}
        messages = self.way(range(c["ms"] * 16), [line], Kept(first), Kept(second)).run()          # it cuts the sound, and nobody listens to it
        return self.record.score_rows(self.record.read_call(messages), [line], {"condition": c["sound"]})[0]


def add_up(rules, rows: list[dict]) -> dict:
    """What bench_score.numbers says about these rows, and beside it what every sentence adds: the rule for a winner needs it."""
    n, words, by = Counter(), Counter(), defaultdict(lambda: [0] * 6)
    for r in rows:
        c = rules.judge(r)
        many = lambda *verdicts: sum(f.verdict in verdicts for f in c.facts)
        clear = sum(f.verdict == "right" and not f.red for f in c.facts)
        for k, v in enumerate((c.wrong_words, c.words, many("wrong", "never said"), many("marked", "right") - clear, clear, many("lost", "part lost"))):      # as winner.compare takes them
            by[r["clip"]][k] += v
        words["all"] += c.words
        words["wrong"] += c.wrong_words
        n["said"] += sum(f.said is not None for f in c.facts)
        for f in c.facts:
            n["still red" if f.verdict == "right" and f.red else f.verdict] += 1
            n["not"] += f.kind == "not" and f.verdict in ("wrong", "never said")
    once = {r["clip"]: len(r["truth_facts"]) for r in rows}
    part = sum(once.values()) / max(1, sum(len(r["truth_facts"]) for r in rows))          # the same sentence in three sounds is not three facts
    share = lambda k, of: rules.share(k, of, math.ceil(of * part))
    p, m = words["wrong"] / max(1, words["all"]), len(by)
    spread = 1.96 * math.sqrt(m / max(1, m - 1) * sum((w - p * k) ** 2 for w, k, *_ in by.values())) / max(1, words["all"])
    bad, shown = n["wrong"] + n["never said"], n["right"] + n["wrong"] + n["never said"]
    return {"words wrong %": {"%": round(100 * p, 1), "from": round(100 * max(0, p - spread), 1), "to": round(100 * min(1, p + spread), 1), "good": words["wrong"], "of": words["all"]} if words["all"] else None,
            "right %": share(n["right"] + n["still red"], n["said"]), "still red": n["still red"], "red line %": share(n["marked"], n["said"] + n["never said"]), "wrong %": share(n["wrong"], n["said"]),
            "lost %": share(n["lost"] + n["part lost"], n["said"]), "never said": n["never said"], "not": n["not"], "1 in 100": rules.one_in_100(bad, shown, math.ceil(shown * part)), "by sentence": {k: tuple(v) for k, v in by.items()}}


def middle(values: list, part: float = 0.5):
    v = sorted(x for x in values if x is not None)
    return v[max(0, math.ceil(len(v) * part) - 1)] if v else None


def label(e: str, info: dict) -> str:
    """The name of an engine, and beside it who may not be heard by it."""
    row = info.get(e, {})
    return e + (" (tests only)" if "tests only" in row else " (made-up voices only)" if row.get("made-up voices only") else "")


def no_place(e: str, job: str, info: dict, family: dict, today: dict) -> str:
    """Why this engine takes no place, whatever it hears. Two ears of one company make the same mistakes: when they agree, that proves nothing."""
    if "tests only" in info[e]:
        return "for tests only, so it takes no place"
    if job.endswith(CUSTOMERS) and info[e].get("made-up voices only"):
        return "it may hear no customer, so it takes no place here"
    others = [x for j, x in today.items() if j in ("ear 1", "ear 2") and j != job]
    if unknown := [x for x in (e, *others) if not family.get(x)]:
        return f"nobody knows the company of {unknown[0]}, so it takes no place"
    same = [x for x in others if family[x] == family[e]]
    return f"it comes from the same company as {same[0]}, so it takes no place" if same else ""


def one_table(rules, clips: list[dict], books: dict[str, Book], engines: list[dict], today: dict[str, str]) -> dict:
    """One kind of talk: every engine alone, the ears with today's other ear beside them, and who takes the place."""
    has = {e: {(c["id"], c["sound"]) for c in clips if b.has(c)} for e, b in books.items()}
    tried = {e: sum(c["sha"] in b.got for c in clips) for e, b in books.items()}
    here = [e for e in books if len(has[e]) >= ENOUGH * len(clips)]
    common = [c for c in clips if all((c["id"], c["sound"]) in has[e] for e in here)]
    info = {e["name"]: e for e in engines}
    row = lambda c, text: {"clip": c["id"], "lang": c["lang"], "truth": c["text"], "truth_facts": c["facts"], "words": c["words"], "heard": text, "marked": [], "condition": c["sound"]}
    got = {e: [(c, books[e].got[c["sha"]]) for c in common] for e in here}
    alone, pairs, lines = {}, {}, defaultdict(dict)
    for e in here:
        s = add_up(rules, [row(c, x["text"]) for c, x in got[e]])
        paid = next(iter(books[e].hello.values())).get("price")
        ms = [x["ms"] for _, x in got[e]] if paid else []
        alone[e] = {**s, "ms, middle": middle(ms), "ms, 95 of 100": middle(ms, 0.95), "first word ms": middle([x.get("first_ms") for _, x in got[e]]), "US$ an hour": round(sum(x["cost_usd"] for _, x in got[e]) / sum(c["ms"] for c in common) * 3_600_000, 3) if paid and common else None}
        for job in info.get(e, {}).get("jobs", ()):
            if job == "other family":
                lines[job][e] = s["by sentence"]
    beside = {"ear 1": today.get("ear 2"), "ear 2": today.get("ear 1")}
    for job, other in beside.items():
        for e in here:
            if job in info.get(e, {}).get("jobs", ()) and other in here:
                a, b = (e, other) if job == "ear 1" else (other, e)
                if (a, b) not in pairs:
                    rows = [r for (c, x), (_, y) in zip(got[a], got[b]) for r in rules.together(c, {**x, "engine": a}, {**y, "engine": b})]
                    pairs[a, b] = add_up(rules, rows)
                # The words on the screen are those of one ear, so they say nothing about the other one: every engine stands for its own words.
                # What a person is not warned about, both ears decide together.
                own, both = alone[e]["by sentence"], pairs[a, b]["by sentence"]
                lines[job][e] = {i: (*own[i][:2], *both[i][2:]) for i in own}
            elif job in info.get(e, {}).get("jobs", ()):
                lines[job][e] = alone[e]["by sentence"]
    verdict = {}
    family = {e: next((h["family"] for h in books[e].hello.values() if h.get("family")), None) if e in books else None for e in {*info, *books}}
    family = {e: f or info.get(e, {}).get("family") for e, f in family.items()}
    for job in (*JOBS, *(j for j in today if j.endswith(CUSTOMERS))):
        now, there = today.get(job), lines[job.removesuffix(CUSTOMERS)]
        many = len({c["id"] for c in common})
        if now not in there:
            verdict[job] = f"not decided: {now or 'the engine of today'} has no answers here"
        elif len(there) == 1:
            verdict[job] = f"not decided: only {now} has answers here"
        else:
            out = {e: why for e in there if e != now and (why := no_place(e, job, info, family, today))}
            d = decide({e: x for e, x in there.items() if e not in out}, now)
            d["why"].update(out)
            alone_ = "" if job not in beside or beside[job] in here else f" (each alone, because {beside[job]} has no answers here)"
            holes = {e: f"it gave no answer to {len(clips) - len(has[e])} of {len(clips)} clips" for e in there if len(has[e]) < len(clips)}
            d["why"] = {e: f"{why}; {holes[e]}" if e in holes else why for e, why in d["why"].items()}
            says = f"{label(d['winner'], info)} {'takes' if clips[0]['locked'] else 'would take'} the place of {label(now, info)}" if d["winner"] else f"no winner, keep {label(now, info)}"
            stays = d["winner"] or now
            if stays in holes and len(clips) - len(has[stays]) > HOLES * len(clips):          # it gave up on them, and they may be the hard ones
                says += (f", but {holes[stays]}" if d["winner"] else f". I{holes[stays][1:]}") + f", more than {100 * HOLES:.0f} in 100"
            if d["for a person"] and not d["winner"]:
                says += f"; {PERSON} about {', '.join(label(e, info) for e in d['for a person'])}"
            verdict[job] = {**d, "says": says + alone_, "sentences": many}
    return {"clips": len(clips), "compared": len(common), "sentences": len({c["id"] for c in common}), "facts": sum(len(c["facts"]) for c in common), "sounds": list(dict.fromkeys(c["sound"] for c in clips)),
            "left out for all": {e: len(clips) - len(has[e]) for e in here if len(has[e]) < len(clips)}, "too few answers": {e: len(has[e]) for e in books if tried[e] and e not in here}, "alone": alone, "pairs": {f"{a} + {b}": s for (a, b), s in pairs.items()}, "verdict": verdict}


def md(rules, rows: list[dict]) -> str:
    keep = [k for k in rows[0] if any(r[k] is not None for r in rows)]
    return "| " + " | ".join(keep) + " |\n|" + "---|" * len(keep) + "\n" + "".join("| " + " | ".join(rules.text(r[k]) for k in keep) + " |\n" for r in rows)


def page(rules, tables: dict[tuple, dict], engines: list[dict], books: dict[str, Book], about: str = "", whose: str = "") -> str:
    read_on = sorted({h["price"]["read_on"] for b in books.values() for h in b.hello.values() if h.get("price")})
    out = ["# The engine match", "", "The same clips for every engine. Behind a percentage: its 95% range, and the number of facts or words it rests on. One engine alone warns nobody, so what it",
           "hears wrong has no red line. Milliseconds: from this computer to the vendor and back; for a live engine from the end of the voice until the line is settled."
           + (f" Prices: the vendors' lists, read on {' and '.join(read_on)}. The bill is the truth." if read_on else ""), ""]
    out += [f"**Rules that counted:** {whose}. Tables of other rules are not compared with these.", ""] if whose else []
    out += ["In a call an ear is asked again about a red line, here nobody is: more red lines stay than in a call, for every engine alike.", ""]
    out += ["Who takes a place: the word mistakes are those of the engine alone, and what nobody is warned about is counted with today's other ear beside it." + (f" {about}" if about else ""), ""]
    if any(voices == "computer voices" for voices, *_ in tables):
        out += ["**Computer voices** read written sentences. That shows which engine to try first. It says nothing about how well people in a real call are heard.", ""]
    names = lambda e: label(e, {x["name"]: x for x in engines})
    for (voices, talk, country, locked), t in tables.items():
        out += [f"## {TALKS[talk]}{f' of {country}' if country else ''}, {voices}, {'locked' if locked else 'open'} sentences", "", f"{t['sentences']} sentences, {t['facts']} facts, as {', '.join(t['sounds'])}." + "".join(
            f" {e} gave no answer to {n} of {t['clips']} clips: they are left out for all." for e, n in t["left out for all"].items()) + "".join(f" {e} answered only {n} of {t['clips']} clips and is not compared." for e, n in t["too few answers"].items()), ""]
        if t["alone"] and t["compared"]:
            best = sorted(t["alone"].items(), key=lambda x: (x[1]["words wrong %"] or {"%": 0})["%"])
            out += [md(rules, [{"engine alone": names(e), "words wrong %": s["words wrong %"], "facts right %": s["right %"], "wrong %": s["wrong %"], "lost %": s["lost %"], "never said": s["never said"], "\"not\" lost or added": s["not"],
                                "ms, middle": s["ms, middle"], "ms, 95 of 100": s["ms, 95 of 100"], "first word ms": s["first word ms"], "US$ an hour": s["US$ an hour"]} for e, s in best])]
        if t["pairs"]:
            best = sorted(t["pairs"].items(), key=lambda x: (x[1]["wrong %"] or {"%": 0})["%"])
            out += [md(rules, [{"ear 1 + ear 2, as the person sees it": e, "words wrong %": s["words wrong %"], "facts right %": s["right %"], "of them still red": s["still red"], "with a red line %": s["red line %"], "wrong, no red line %": s["wrong %"], "lost, no red line %": s["lost %"],
                                "never said": s["never said"], "\"not\" lost or added": s["not"], "wrong without a red line": s["1 in 100"]} for e, s in best])]
        for job, v in t["verdict"].items():
            if isinstance(v, str):
                out += [f"- {job}: {v}"]
            else:
                out += [f"- {job}: **{v['says']}**" + ("" if locked else ". These sentences are open, and only the locked ones decide") + "".join(f"; {e}: {why}" for e, why in v["why"].items())]
        out += [""]
    asked = {e for t in tables.values() for e in (*t["alone"], *t["too few answers"])}
    left = [f"- {e['name']} ({', '.join(e['jobs'])}): {e.get('not measured', 'no answers yet')}" for e in engines if e["name"] not in asked]
    return "\n".join(out + (["## Not measured", "", *left, ""] if left else []))


def one_job(args: tuple) -> dict:
    return one_table(Rules(), *args)


def count(folder: Path, clips: list[dict], file: Path, rules=None) -> str:
    engines, who = engines_of(file), json.loads(file.read_text(encoding="utf-8"))
    today = who["today"]
    names = sorted({p.stem for p in (*folder.glob("answers/*.jsonl"), *folder.glob("locked/answers/*.jsonl"))})
    books = {n: Book(folder, n) for n in names}
    groups = defaultdict(list)
    for c in clips:
        groups[c["voices"], c["talk"], None, c["locked"]].append(c)
        if c["country"]:
            groups[c["voices"], c["talk"], c["country"], c["locked"]].append(c)          # each country alone, and the language with all of them
    order = sorted(groups, key=lambda g: (g[0], list(TALKS).index(g[1]), g[2] or "", g[3]))
    for b in books.values():
        b.lock = None                                          # a lock does not go to another process
    work = [(groups[g], books, engines, today.get(g[1], {})) for g in order]
    if rules is None:
        with ProcessPoolExecutor(min(4, len(work))) as pool:
            tables = dict(zip(order, pool.map(one_job, work)))
    else:
        tables = {g: one_table(rules, *w) for g, w in zip(order, work)}
    whose = whose_rules()
    if "MADAD_RULES" in whose:
        print(f"counted with {whose} (KEYS-DAY.md, 1)", file=sys.stderr)
    for t in tables.values():
        t["rules"] = whose
    text = page(rules or Rules(), tables, engines, books, who.get("about today", ""), whose)
    (folder / "table.md").write_text(text, encoding="utf-8")
    for t in tables.values():
        for s in (*t["alone"].values(), *t["pairs"].values()):
            s.pop("by sentence")
    (folder / "table.json").write_text(json.dumps({" · ".join([v, k, *([l] if l else []), "locked" if x else "open"]): t for (v, k, l, x), t in tables.items()}, ensure_ascii=False, indent=1), encoding="utf-8")
    return text


# ---------------------------------------------------------------- the commands
def plan(engines: list[dict], clips: list[dict], folder: Path) -> tuple[float, str]:
    total, all_, out = 0.0, 0.0, ["| engine | clips to ask | minutes of sound | US$ | still missing |", "|---|---|---|---|---|"]
    for e in engines:
        book = Book(folder, e["name"])
        e["clips"] = [c for c in clips if c["lang"] in e["langs"] and not (c["voices"] == "people" and (e.get("made-up voices only") or e.get("tests only")))]
        todo = [c for c in e["clips"] if not book.has(c)]
        usd = sum(cost(e, c) for c in todo)
        total, all_ = total + (0 if e["missing"] else usd), all_ + usd
        out.append(f"| {e['name']} | {len(todo)} of {len(e['clips'])} | {sum(c['ms'] for c in todo) / 60000:.0f} | {usd:.3f} | {', '.join(e['missing'])} |")
    return total, "\n".join(out) + f"\n\nThose with nothing missing cost about US${total:.3f} together, all of them US${all_:.3f}."


def run(a, engines: list[dict], clips: list[dict]) -> int:
    from ears import A_DAY_USD, Purse
    total, text = plan(engines, clips, a.dir)
    ready = [e for e in engines if not e["missing"] and e["clips"]]
    print(text, file=sys.stdout if a.plan else sys.stderr)
    if a.plan:
        return 0
    if not ready or a.engines and len(ready) < len(engines):
        print("nothing was asked: see what is missing", file=sys.stderr)
        return 2
    if a.usd is None and sys.stdin.isatty():
        a.usd = float(input("How many dollars may this run cost at most? "))
    if a.usd is None:
        print("nothing was asked: say with --usd how many dollars this run may cost at most", file=sys.stderr)
        return 2
    lock = (a.dir / ".lock").open("w")
    try:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
    except BlockingIOError:
        raise SystemExit("another run is asking about these clips: two would pay twice") from None
    money, stop, ended = Ceiling(a.usd, Purse(a.usd), A_DAY_USD), threading.Event(), {}
    if total > money.left():
        print(f"nothing was asked: US${max(0, money.left()):.2f} may be spent (this run at most US${a.usd:.2f}, the bench US${A_DAY_USD:.2f} a day)", file=sys.stderr)
        return 4

    def one(e: dict) -> None:
        ended[e["name"]] = ask_all(e, e["clips"], a.dir, money, stop)
        print(f"  {e['name']}: {ended[e['name']] or 'done'}", file=sys.stderr, flush=True)
    # The vendors side by side. The engines of this computer one after the other: each fills the memory.
    here = [e for e in ready if e["price"] is None]
    with ThreadPoolExecutor(len(ready)) as pool:
        for j in [pool.submit(one, e) for e in ready if e["price"]] + [pool.submit(lambda: [one(e) for e in here])]:
            j.result()
    print(f"this run has cost US${money.purse.spent:.4f} by the vendors' price lists", file=sys.stderr)
    return 4 if "the money is over" in ended.values() else 1 if any(ended.values()) else 0


def main(argv: list[str] | None = None, rules=None) -> int:
    split = lambda s: [x for x in s.split(",") if x]
    folder = lambda s: Path(s).expanduser().resolve()
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("do", choices=["clips", "run", "count"])
    ap.add_argument("dir", type=folder)
    ap.add_argument("--list", type=folder, default=HERE / "clips.json", help="which clips there are")
    ap.add_argument("--rounds", type=split, help="clips: makes the list anew from these rounds of the bench. Without it: the clips of the list")
    ap.add_argument("--each", type=int, default=0, help="only the first so many sentences of each kind of talk")
    ap.add_argument("--sound", type=split, help="only these sounds (clean, phone, street, ...)")
    ap.add_argument("--lang", type=split, help=f"only these kinds of talk ({', '.join(TALKS)})")
    ap.add_argument("--people", type=folder, help="a folder with people's voices, outside git")
    ap.add_argument("--file", type=folder, default=HERE / "engines.json", help="who takes part")
    ap.add_argument("--engines", type=split, help="only these; an engine of this computer is asked only when it stands here")
    ap.add_argument("--program", help="the drivers' command, madad-clip")
    ap.add_argument("--opted-out", type=split, default=[], help="drivers whose vendor would train on the clips, and whose account has opted out")
    ap.add_argument("--region", type=split, default=[], help="mai-2.5=eastus,...: where an account lives, when it is not the driver's first region")
    ap.add_argument("--usd", type=float, help="what this run may cost at most")
    ap.add_argument("--plan", action="store_true", help="only say what would be asked and what it costs")
    a = ap.parse_args(argv)
    if a.do == "clips":
        old = json.loads(a.list.read_text(encoding="utf-8")) if a.list.exists() else {"clips": {}}
        rounds = a.rounds or list(old["clips"])
        sounds = a.sound or ["clean", "phone", "street"]
        if a.rounds:
            for name in rounds:                                # an old cut must not get into a new list
                shutil.rmtree(a.dir / "clips" / name, ignore_errors=True)
            old = {"what": "The clips every engine hears: round of the bench, kind of talk, sound, sentence, and the first 16 letters of the sha256 of its samples. Made by match.py clips --rounds.", "clips": cut_clips(a.dir, rounds, sounds, a.each)}
            a.list.write_text(json.dumps(old, indent=1).replace("\n     ", " ") + "\n", encoding="utf-8")
        else:
            most = max(len(ids) for kinds in old["clips"].values() for by in kinds.values() for ids in by.values())
            cut_clips(a.dir, rounds, sounds, a.each or most)
        clips = clips_of(a.dir, a.list, sounds=sounds)
        for t in TALKS:
            for locked in (False, True):
                if mine := [c for c in clips if c["talk"] == t and c["locked"] == locked]:
                    print(f"{TALKS[t]}{', locked' if locked else ''}: {len({c['id'] for c in mine})} sentences, {len(mine)} clips, {sum(c['ms'] for c in mine) / 60000:.1f} minutes")
        return 0
    clips = clips_of(a.dir, a.list, a.people, a.lang, a.sound, a.each)
    done = 0
    if a.do == "run":
        rows = engines_of(a.file, os.path.expanduser(a.program) if a.program else None, a.opted_out, dict(r.split("=", 1) for r in a.region))
        chosen = [e for e in rows if e["name"] in a.engines] + of_this_computer([n for n in a.engines if n not in {e["name"] for e in rows}]) if a.engines else rows
        if a.engines and len(chosen) < len(a.engines):
            print("engines.json and ears.json have no such engine", file=sys.stderr)
            return 2
        done = run(a, chosen, clips)
        if a.plan or done == 2 or not (a.dir / "answers").exists():
            return done
    print(count(a.dir, clips, a.file, rules))
    return done


if __name__ == "__main__":
    sys.exit(main())
