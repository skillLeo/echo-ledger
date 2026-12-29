"""Fast and swallowed talk, measured: what each ear writes alone, what Madad shows, and which mistakes stand there without a mark.

    export FAST=<work folder, outside the repository>   and what the bench wants (../README.md: MADAD_STARTER, MADAD_BENCH_WORK, MADAD_RULES)
    python3 measure.py calls <set.jsonl> ...           the pieces as calls for the live ear, with pauses between them           -> $FAST/calls
    python3 ../hearing/live.py soniox $FAST/calls $FAST/live --usd 0.20             ear 1, at the speed of speech, all calls once
    python3 ../hearing/finished.py assemblyai-3.7 $FAST/calls $FAST/live --usd 0.20
    python3 measure.py keep <set.jsonl> ...            what they wrote, piece by piece                                          -> $FAST/answers
    python3 measure.py ask assemblyai-sync <set.jsonl> ... --clip <madad-clip> --usd 0.30 [--plan]     ear 2 and 3 through the product's own driver
    python3 measure.py here <set.jsonl> ...            Whisper large-v3 on this computer: no internet, no money
    python3 measure.py play <set.jsonl> ...            each piece as a line of a call through the product's relay and record ($MADAD_WAY)
    python3 measure.py table <set.jsonl> ... [--out <folder>] [--ears soniox,Madad]      asks nobody: everything again from what is kept, in about a minute

    python3 measure.py compare <folder before> <folder after> [--ears soniox]      better, worse or no clear difference, with the range

What is kept is never asked again, also after a stop in the middle. An answer belongs to one sound: when the piece has changed since, its answer is
refused. A listen again wants a clip with more around the line. The first `play` writes down which ones ($FAST/wanted.jsonl), `ask --wanted` asks only
those, and the second `play` has them. Until then the table says how many are missing.

The counting rule stands in judge.py and same.py. Pieces of the half "locked" are in the numbers and never in a list of places."""
from __future__ import annotations

import argparse
import hashlib
import json
import os
import random
import re
import sqlite3
import subprocess
import sys
import time
import wave
import zlib
from collections import Counter, defaultdict
from concurrent.futures import ProcessPoolExecutor
from functools import lru_cache
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path[:0] = [p for p in (str(HERE), str(HERE.parent), str(HERE.parent / "hearing"), str(HERE.parent / "match")) if p not in sys.path]
sys.dont_write_bytecode = True
WORK = Path(os.environ.get("FAST", "~/madad-fast")).expanduser()
RATE, EDGE_MS, AROUND_MS = 16, 300, 1800           # samples in a ms; what the relay takes around a line, and when it listens again
LONGER_MS = 900                                    # a clip with more than this around its line is a longer one: a plain one has 600 to 700, a longer one 1,300 and more
PAUSE_MS, EACH = (1300, 2100), 22
FAMILY = {"soniox": "soniox", "assemblyai-sync": "assemblyai", "assemblyai-3.7": "assemblyai", "gpt-transcribe": "openai", "whisper-here": "whisper"}
LIVE = ("soniox", "assemblyai-3.7")                 # asked with whole calls
SECOND = ("assemblyai-sync", "gpt-transcribe")      # the second ears of the product's row, in its order
USD = {"assemblyai-sync": 0.30, "gpt-transcribe": 0.27}
HINDI = re.compile("[\u0900-\u097f\u1cd0-\u1cff\ua8e0-\ua8ff]")
ENGLISH_INSIDE = re.compile("[A-Za-z]{2,}")
PAIRS_ONLY = "pairs"                                # chosen because one of the dangerous pairs is in it: only for these
NOBODY_KNOWS = {"ur-e9c07572-110078": [(120, 141)]}  # the text and its form in books give two different numbers
FACTS_ONLY = "fast-facts"                           # chosen because a number or a date is in it: only for numbers, dates, names and "not"


def rows_of(files: list[str]) -> list[dict]:
    """The pieces of a set. A piece without words cannot be counted."""
    from judge import letters
    rows = [json.loads(line) for f in files for line in Path(f).read_text(encoding="utf-8").splitlines() if line.strip()]
    out = {i: x["out"] for f in {Path(f).with_name("eye-v2.json") for f in files} if f.exists() for i, x in json.loads(f.read_text(encoding="utf-8")).items()}
    list_of = {letters(w) for f in {Path(f).with_name("english-ur.txt") for f in files} if f.exists() for line in f.read_text(encoding="utf-8").splitlines() if not line.startswith("#") for w in line.split()}
    if twice := [i for i, n in Counter(r["id"] for r in rows).items() if n > 1]:
        raise SystemExit(f"{len(twice)} pieces stand in the set two times")
    for r in rows:
        if r["lang"] == "ur" and (more := {w for w in re.findall(r"[^\W\d_]+", r["transcript"]) if letters(w) in list_of} - set(r.get("english") or ())):
            r["english"] = [*(r.get("english") or ()), *sorted(more)]          # the field stands only where two or more English words are
        r["said"] = r["transcript"]                        # all places of a piece are in this text
        if places := [place for i in {r["id"], r.get("of")} for place in (*out.get(i, ()), *NOBODY_KNOWS.get(i, ()))]:
            r["facts_out"] = places                                # places where the app's reader reads the true text wrong: no fact there for anybody
            r["facts"] = [f for f in r["facts"] if not any(f[3] < b and a < f[4] for a, b, *_ in places)]
        marked = lambda what, r=r: any(str(m).startswith(what) for m in r.get("marks", ()))          # noqa: E731  ("caption only: the captions of this video are ...")
        r["words_count"] = not marked("caption only") and (r["lang"] != "ar" or marked("word for word")) and r["kind"] not in (FACTS_ONLY, PAIRS_ONLY)
        for group in ("who", "meaning", "names", "facts") if r["kind"] == PAIRS_ONLY else () if r["words_count"] else ("who", "meaning"):
            r[group] = []
        r["talk_ms"] = [round(1000 * x) for x in r["talk"]] if r.get("talk") else [EDGE_MS, r["ms"] - EDGE_MS]
        r["who_speaks"] = f"{r.get('recording', '')} {r.get('speaker', '')}" if r["lang"] == "en" else r.get("recording") if r["lang"] == "ar" else r.get("speaker") or r["id"]
    return rows


def samples(wav: str):
    import numpy as np
    with wave.open(wav) as w:
        if (w.getframerate(), w.getnchannels(), w.getsampwidth()) != (16000, 1, 2):
            raise SystemExit(f"{wav}: not 16,000 Hz, one channel, 16 bit")
        return np.frombuffer(w.readframes(w.getnframes()), np.int16)


def write_wav(path: Path, x) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_name(f".{path.name}.{os.getpid()}")
    with wave.open(str(tmp), "wb") as w:
        w.setnchannels(1), w.setsampwidth(2), w.setframerate(16000)
        w.writeframes(x.astype("int16").tobytes())
    tmp.chmod(0o600)
    tmp.rename(path)


# ---------------------------------------------------------------- the sound
def make_calls(rows: list[dict]) -> list[dict]:
    """The pieces as they are, nothing cut off a quiet end, with silence between them. The same set makes the same calls."""
    import numpy as np
    out, groups = [], defaultdict(list)
    for r in rows:
        groups[r["lang"], r["kind"]].append(r)
    for (lang, kind), some in sorted(groups.items()):
        some.sort(key=lambda r: hashlib.sha256(r["id"].encode()).hexdigest())
        for k in range(0, len(some), EACH):
            part = some[k: k + EACH]
            name = f"{lang}-{kind}-{k // EACH:02}-" + hashlib.sha256("".join(r["id"] + r["sha"] for r in part).encode()).hexdigest()[:6]
            about = WORK / f"calls/{name}.json"
            if not about.exists():
                dice, at, sound, lines = random.Random(name), 1000, [np.zeros(1000 * RATE, "int16")], []
                for r in part:
                    x, pause = samples(r["wav"]), dice.randint(*PAUSE_MS)
                    x = x[: len(x) // RATE * RATE]
                    a, b = r["talk_ms"]
                    lines.append({"id": r["id"], "sha": r["sha"], "lang": lang, "start_ms": at + a, "end_ms": min(at + b, at + len(x) // RATE), "text": r["said"], "facts": [], "words": []})
                    sound += [x, np.zeros(pause * RATE, "int16")]
                    at += len(x) // RATE + pause
                sound.append(np.zeros(3000 * RATE, "int16"))
                whole = np.concatenate(sound)
                write_wav(about.with_suffix(".wav"), whole)
                about.write_text(json.dumps({"call": name, "talk": lang, "sound": kind, "ms": len(whole) // RATE, "lines": lines}, ensure_ascii=False, indent=1), encoding="utf-8")
                about.chmod(0o600)
            out.append(json.loads(about.read_text(encoding="utf-8")))
    return out


def clip(line: dict, call: str, longer: bool) -> Path:
    """What the relay cuts for a second ear: 300 ms around the line, 1,800 when it listens again."""
    around, to = AROUND_MS if longer else EDGE_MS, WORK / f"clips/{line['id']}.{'longer' if longer else 'own'}.{line['sha'][:6]}.wav"
    if not to.exists():
        x = samples(str(WORK / f"calls/{call}.wav"))
        write_wav(to, x[max(0, line["start_ms"] - around) * RATE: (line["end_ms"] + around) * RATE])
    return to


# ---------------------------------------------------------------- what is kept
class Kept:
    """$FAST/answers/<ear>.jsonl: one line for each answer, {id, sha, clip: own or longer, text, words [{text, start_ms, end_ms, conf}], ms, ...}."""

    def __init__(self, ear: str):
        self.file, self.all = WORK / f"answers/{ear}.jsonl", {}
        if self.file.exists():
            for line in self.file.read_text(encoding="utf-8").splitlines():
                a = json.loads(line)
                self.keep(a)

    def get(self, r: dict, longer: bool = False) -> dict | None:
        """None: it was not asked, or it heard another sound than this one."""
        return self.all.get((r["id"], "longer" if longer else "own"), {}).get(r["sha"])

    def keep(self, a: dict) -> None:
        """One piece may stand in two sets with another sound: both answers stay. A line without a sha takes back what was kept of the piece."""
        self.all[a["id"], a["clip"]] = {**self.all.get((a["id"], a["clip"]), {}), a["sha"]: a} if a["sha"] else {}

    def put(self, a: dict) -> None:
        self.keep(a)
        self.file.parent.mkdir(parents=True, exist_ok=True)
        with open(self.file, "a", encoding="utf-8", opener=lambda p, f: os.open(p, f, 0o600)) as out:
            out.write(json.dumps(a, ensure_ascii=False) + "\n")


def sure_words(name: str, e, kept: list[list], lines: list[dict]) -> list[list[dict]]:
    """The final words of a live answer with their times and how sure the engine was, sentence by sentence, cut exactly where live.py cuts the text."""
    import live
    words = []
    for _, m in e.tidy(kept):
        if name == "soniox":
            tokens = [(piece, t) for t in m.get("tokens", []) if t["text"] not in live.MARKS for piece in t["text"].split(" ") if piece]
            for (text, start, end, final), (_, t) in zip(e.read(m), tokens, strict=True):
                if final and text[0].isspace() or final and not words:
                    words.append({"text": text.strip(), "start_ms": start, "end_ms": end, "conf": t.get("confidence")})
                elif final:
                    w = words[-1]
                    w["text"], w["end_ms"] = w["text"] + text, end
                    if any(c.isalnum() for c in text) and t.get("confidence") is not None:
                        w["conf"] = min(w["conf"] or 1, t["confidence"])
        else:
            words += [{"text": w["text"], "start_ms": w["start"], "end_ms": w["end"], "conf": w.get("confidence")} for w in m.get("words") or []]
    words.sort(key=lambda w: (w["start_ms"] + w["end_ms"]) / 2)
    out, at = [], 0
    for text in lines:
        n = len(text.split())
        out.append(words[at: at + n])
        at += n
    if [" ".join(w["text"] for w in part) for part in out] != lines:
        raise SystemExit(f"{name}: words and text do not fit together")
    return out


def keep(rows: list[dict]) -> None:
    import live
    import finished
    by = {r["id"]: r for r in rows}
    for ear in LIVE:
        kept, new = Kept(ear), 0
        for file in sorted((WORK / f"live/{ear}").glob("*.json")):
            a = json.loads(file.read_text(encoding="utf-8"))
            call = json.loads((WORK / f"calls/{a['call']}.json").read_text(encoding="utf-8"))
            if all((r := by.get(line["id"])) is None or kept.get(r) for line in call["lines"]):
                continue
            engine = {**live.ENGINES, **finished.ENGINES}[ear]
            heard = live.by_sentence(engine(call["talk"], a["choice"]), a["said"], call["lines"])
            words = sure_words(ear, engine(call["talk"], a["choice"]), a["said"], [h["text"] for h in heard])
            for line, h, w in zip(call["lines"], heard, words, strict=True):
                if (r := by.get(line["id"])) and r["sha"] == line["sha"] and not kept.get(r):
                    own = [{**x, "start_ms": x["start_ms"] - line["start_ms"], "end_ms": x["end_ms"] - line["start_ms"]} for x in w]
                    kept.put({"id": r["id"], "sha": r["sha"], "clip": "own", "text": h["text"], "words": own, "first_ms": h["first_ms"], "ms": h["settled_ms"], "model": a["model"], "asked": a["asked"]})
                    new += 1
        print(f"{ear}: {new} new, {sum(kept.get(r) is not None for r in rows)} of {len(rows)} pieces")


# ---------------------------------------------------------------- the ears that get one clip
def lines_of(rows: list[dict]) -> dict[str, tuple[dict, str]]:
    return {line["id"]: (line, call["call"]) for call in make_calls(rows) for line in call["lines"]}


def wanted() -> dict[str, set[str]]:
    """What the last play had no answer for: ear -> pieces, always the longer clip."""
    out, file = defaultdict(set), WORK / "wanted.jsonl"
    for line in file.read_text(encoding="utf-8").splitlines() if file.exists() else ():
        w = json.loads(line)
        out[w["ear"]].add(w["id"])
    return out


def ask(ear: str, rows: list[dict], program: str, usd: float, plan: bool, only_wanted: bool, parallel: int = 3) -> int:
    """As the relay asks: the language of the line, and English with it when ear 1 wrote English into it. No names."""
    kept, one, where = Kept(ear), Kept("soniox"), lines_of(rows)
    todo = [r for r in rows if not kept.get(r, only_wanted) and (not only_wanted or r["id"] in wanted()[ear])]
    ms = lambda r: r["talk_ms"][1] - r["talk_ms"][0] + 2 * (AROUND_MS if only_wanted else EDGE_MS)          # noqa: E731
    price = sum(map(ms, todo)) / 3.6e6 * USD[ear]
    print(f"{ear}: {len(todo)} clips, {sum(map(ms, todo)) / 60000:.1f} minutes, US${price:.3f}", flush=True)
    if plan or not todo:
        return 0
    if price > usd:
        raise SystemExit("more than --usd: nothing was asked")
    if no_first := [r for r in todo if r["lang"] != "en" and not one.get(r)]:
        raise SystemExit(f"ear 1 has not heard {len(no_first)} of these pieces: it says whether English is in them")
    p = subprocess.Popen([program, "--engine", ear, "--timeout-ms", "10000", "--parallel", str(parallel), *(["--opted-out", "--region", "eu"] if ear == "assemblyai-sync" else [])],
                         stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, text=True, encoding="utf-8", bufsize=1)
    hello = json.loads(p.stdout.readline())
    if not hello.get("ready"):
        raise SystemExit(f"not ready: {hello.get('error')}")
    by, waiting, spent, bad, done = {r["id"]: r for r in todo}, iter(todo), 0.0, 0, 0
    late = []                                       # too late is an answer without words, but three in a row are a broken line and nobody's answer

    def put() -> bool:
        if r := next(waiting, None):
            mixed = r["lang"] != "en" and ENGLISH_INSIDE.search(one.get(r)["text"])
            p.stdin.write(json.dumps({"id": r["id"], "wav": str(clip(*where[r["id"]], only_wanted)), "lang": r["lang"] + ("-mixed" if mixed else "")}) + "\n")
            p.stdin.flush()
        return bool(r)
    running = sum(put() for _ in range(parallel))
    while running:
        a = json.loads(p.stdout.readline())
        running, spent, r = running - 1, spent + (a.get("cost_usd") or 0), by[a["id"]]
        bad = bad + 1 if a.get("error") else 0
        if a.get("error") in (None, "timeout", "unsupported"):                # everything else is no answer of the engine: it is asked again another time
            late.append({"id": r["id"], "sha": r["sha"], "clip": "longer" if only_wanted else "own", "text": a.get("text", ""), "words": a.get("words", []), "ms": a.get("ms"), "usd": a.get("cost_usd"),
                         "model": hello.get("settings", {}).get("model"), "asked": time.strftime("%FT%T%z"), **({"error": a["error"]} if a.get("error") else {})})
        if not a.get("error"):
            for x in late:
                kept.put(x)
            done, late = done + len(late), []
        if bad >= 3 or spent > usd:
            print("three errors in a row: stopped" if bad >= 3 else "the money of this run is used up")
            break
        running += put()
    if bad < 3:
        for x in late:
            kept.put(x)
        done += len(late)
    p.stdin.close()
    p.kill()
    p.wait()
    p.stdout.close()
    print(f"answered {done} of {len(todo)}, US${spent:.3f}")
    return 0 if done == len(todo) else 1


def here(rows: list[dict]) -> None:
    """Whisper large-v3 on this computer, as the bench's ear asks it, with the product's rules for made-up parts (groq_whisper.rs)."""
    from ear_whisper import Whisper
    kept, where = Kept("whisper-here"), lines_of(rows)
    todo = [r for r in rows if not kept.get(r)]
    print(f"whisper-here: {len(todo)} clips", flush=True)
    if not todo:
        return
    ear = Whisper()
    ear.load()
    for n, r in enumerate(todo, 1):
        t = time.monotonic()
        a = ear.lib.transcribe(ear.samples(clip(*where[r["id"]], False)), path_or_hf_repo=ear.path, language=r["lang"], temperature=0.0, condition_on_previous_text=False, fp16=True, verbose=None, word_timestamps=True)
        real = [s for s in a["segments"] if not (s["no_speech_prob"] > 0.6 and s["avg_logprob"] < -1 or s["compression_ratio"] > 2.4)]
        kept.put({"id": r["id"], "sha": r["sha"], "clip": "own", "text": "".join(s["text"] for s in real).strip(), "ms": None, "took_ms": round(1000 * (time.monotonic() - t)), "model": ear.name, "asked": time.strftime("%FT%T%z"),
                  "words": [{"text": w["word"].strip(), "start_ms": round(1000 * w["start"]), "end_ms": round(1000 * w["end"]), "conf": round(float(w["probability"]), 3)} for s in real for w in s.get("words", [])]})
        if n % 50 == 0:
            print(n, "of", len(todo), flush=True)


# ---------------------------------------------------------------- Madad as a whole
def says(ear: str, a: dict | None) -> dict:
    """An answer as the product's driver gives it on: Hindi letters are no answer of gpt-transcribe, and an error has no text."""
    if a is None or a.get("error"):
        return {"ms": int((a or {}).get("ms") or 4000)}
    return {"text": "" if ear == "gpt-transcribe" and HINDI.search(a["text"]) else a["text"].replace("|", " "), "ms": int(a["ms"] or 700)}


def on_line(got: dict) -> dict:
    """What stands on the screen at the end of a played line."""
    from record import on_screen, read_call
    call = read_call([{**m, "seq": n} for n, m in enumerate(got["messages"], 1)])
    out = {"text": [], "red": [], "grey": [], "asked": got["asked"]}
    for line in sorted((x for x in call.lines.values() if x.rec["side"] == "them"), key=lambda x: x.rec["start_ms"]):
        text, red, grey = on_screen(line.rec)
        shift = sum(len(t) + 1 for t in out["text"])
        out["red"] += [[a + shift, b + shift] for a, b in red]
        out["grey"] += [[a + shift, b + shift] for a, b in grey]
        out["text"].append(text)
        out |= {"state": line.rec["state"], "line": line.rec, **{k: v - got["end_ms"] for k, v in (("final_ms", line.final_ms), ("settled_ms", line.settled_ms), ("done_ms", line.done_ms)) if v is not None}}
    return {**out, "text": "\n".join(out["text"])}


def play_one(player, r: dict, one: dict, ears: dict[str, tuple[dict | None, dict | None]]) -> tuple[dict, set[str]]:
    """The line once, or again until every ear has said for each clip what it heard in exactly this one. ears: (its answer to the line, to the longer clip)."""
    ms = r["talk_ms"][1] - r["talk_ms"][0]
    words = [{**{k: w[k] for k in ("text", "conf")}, "start_ms": 500 + max(0, w["start_ms"]), "end_ms": 500 + max(0, w["end_ms"])} for w in one["words"]]
    order, missing = {ear: [False, True] for ear in ears}, set()
    for _ in range(6):
        ask = {"lang": r["lang"], "ms": ms, "names": [], "live": "soniox", "ear1": {"text": one["text"], "words": words, "ms": int(one["ms"] or 700)},
               "ears": {ear: [says(ear, ears[ear][longer]) for longer in order[ear]] for ear in ears}}
        got = player.play(ask)
        asked = {ear: [clip_ms > ms + LONGER_MS for e, clip_ms in got["asked"] if e == ear] for ear in ears}
        missing = {ear for ear in ears if any(asked[ear]) and ears[ear][1] is None}
        fits = lambda ear: all(order[ear][min(k, len(order[ear]) - 1)] == longer for k, longer in enumerate(asked[ear]))          # noqa: E731
        if all(map(fits, ears)):
            return on_line(got), missing
        order = {ear: asked[ear] or order[ear] for ear in ears}
    raise SystemExit(f"{r['id']}: the ears are asked in another order each time")


class Played:
    """$FAST/played.jsonl. A line belongs to the program that made it and to exactly the answers it was made from."""

    def __init__(self, program: str):
        self.file = WORK / "played.jsonl"
        self.made_by = hashlib.sha256(Path(program).read_bytes()).hexdigest()[:12]
        self.one, self.second = Kept("soniox"), {ear: Kept(ear) for ear in SECOND}
        self.all = {(x := json.loads(line))["key"]: x for line in self.file.read_text(encoding="utf-8").splitlines()} if self.file.exists() else {}

    def key(self, r: dict) -> str | None:
        """None: an ear has not heard it yet."""
        if not self.one.get(r) or not all(k.get(r) for k in self.second.values()):
            return None
        about = [self.made_by, LONGER_MS, self.one.get(r), {e: [k.get(r), k.get(r, True)] for e, k in self.second.items()}, r["talk_ms"], r["lang"]]
        return hashlib.sha256(json.dumps(about, sort_keys=True).encode()).hexdigest()[:20]

    def get(self, r: dict) -> dict | None:
        return self.all.get(self.key(r))

    def put(self, r: dict, screen: dict) -> None:
        x = {"key": self.key(r), "id": r["id"], "way": self.made_by, **screen}
        self.all[x["key"]] = x
        with open(self.file, "a", encoding="utf-8", opener=lambda p, f: os.open(p, f, 0o600)) as out:
            out.write(json.dumps(x, ensure_ascii=False) + "\n")


def play(rows: list[dict], program: str, many: int = 4) -> None:
    from concurrent.futures import ThreadPoolExecutor, as_completed
    from real_way import Players
    played = Played(program)
    ready = [r for r in rows if played.key(r)]
    todo, players = [r for r in ready if not played.get(r)], Players(program, many)

    def go(r: dict) -> dict:
        one = played.one.get(r)
        if not one["text"].strip():
            return {"text": "", "red": [], "grey": [], "asked": [], "missing": []}
        screen, missing = play_one(players, r, one, {e: (k.get(r), k.get(r, True)) for e, k in played.second.items()})
        return {**screen, "missing": sorted(missing)}
    with ThreadPoolExecutor(many) as pool:
        jobs = {pool.submit(go, r): r for r in todo}
        for job in as_completed(jobs):                             # each one is written down at once: a stop in the middle loses nothing
            played.put(jobs[job], job.result())
    players.close()
    now = [played.get(r) for r in ready]
    mine = {r["id"] for r in rows}
    file = WORK / "wanted.jsonl"
    others = [w for line in file.read_text(encoding="utf-8").splitlines() if (w := json.loads(line))["id"] not in mine] if file.exists() else []
    file.write_text("".join(json.dumps(w) + "\n" for w in [*others, *({"id": x["id"], "ear": ear} for x in now for ear in x["missing"])]), encoding="utf-8")
    print(f"played {len(todo)} new, {len(now)} of {len(rows)} pieces stand; longer clips not heard yet: {dict(Counter(ear for x in now for ear in x['missing']))}")


# ---------------------------------------------------------------- the table
def judged(job: tuple) -> tuple:
    from judge import judge
    r, ear, screen, wrong_truth = job
    j = judge(r, screen["text"], screen["red"], screen["grey"], wrong_truth)
    return r["id"], ear, {**vars(j), "checked": screen.get("state") != "not_checked", "mistakes": [dict(vars(m)) for m in j.mistakes]}          # not asdict: it breaks a Counter


CODE = [HERE / n for n in ("judge.py", "same.py", "same_name.py", "same_number.py")] + [HERE.parent / n for n in ("counting.py", "rules.py", "common.py", "names.tsv")]
LAST = {"judged": 0, "kept": 0}
JUDGED = ("id", "lang", "said", "facts", "names", "meaning", "pairs", "who", "others", "spoken", "transcript_book", "english", "words_count", "facts_out")          # what judge() reads of a piece


@lru_cache(maxsize=1)
def code_version() -> str:
    """Everything that decides what a mistake is: the counter, the program with the rules, and the reader beside it."""
    from judge import number_of  # noqa: F401  (it finds the bench, and with it the reader)
    key_facts = sys.modules["key_facts"]
    files = [*CODE, Path(key_facts.__file__), *(Path(p) for p in (os.environ.get("MADAD_RULES"),) if p)]
    return hashlib.sha256(b"".join(f.read_bytes() for f in files if f.exists())).hexdigest()


def judge_all(pool: ProcessPoolExecutor, jobs: list[tuple]) -> list[tuple]:
    """judged() for each job, but a line that was judged before by the same code is taken from judged.sqlite. That file holds mistakes of the locked half
    too: nobody opens it, it is there to save time."""
    jobs = [({k: r[k] for k in JUDGED if k in r}, ear, {k: s[k] for k in ("text", "red", "grey", "state") if k in s}, wrong) for r, ear, s, wrong in jobs]
    keys = [hashlib.sha256(json.dumps([code_version(), *job], sort_keys=True, ensure_ascii=False).encode()).digest() for job in jobs]
    file = WORK / "judged.sqlite"
    WORK.mkdir(parents=True, exist_ok=True)
    db = sqlite3.connect(file, timeout=60)
    file.chmod(0o600)
    db.execute("create table if not exists judged (key blob primary key, what blob) without rowid")
    kept = {}
    for n in range(0, len(keys), 500):
        some = keys[n: n + 500]
        kept |= dict(db.execute(f"select key, what from judged where key in ({','.join('?' * len(some))})", some))
    new = [(key, job) for key, job in zip(keys, jobs, strict=True) if key not in kept]
    made = {key: zlib.compress(json.dumps(j, ensure_ascii=False).encode()) for (key, _), j in zip(new, pool.map(judged, [job for _, job in new], chunksize=8), strict=True)}
    with db:
        db.executemany("insert or ignore into judged values (?, ?)", made.items())
    db.close()
    LAST.update(judged=len(new), kept=len(jobs) - len(new))
    return [tuple(json.loads(zlib.decompress(made[key] if key in made else kept[key]))) for key in keys]


def every_judgement(pool: ProcessPoolExecutor, rows: list[dict], heard: dict[str, dict[str, dict]], known: dict[str, list] | None = None) -> tuple[dict, dict]:
    """Two times: first each ear alone, to find where three companies wrote the same other thing and the true text is probably wrong. known: such places
    of an earlier table; for its pieces they are taken as they are, so that two tables are counted against the same true text.
    Gives the judgements, the places, and the judgements with nothing taken out."""
    by = {r["id"]: r for r in rows}
    first = {(i, ear): j for i, ear, j in judge_all(pool, [(by[i], ear, s, ()) for ear in heard if ear in FAMILY for i, s in heard[ear].items()])}
    same = defaultdict(set)
    for (i, ear), j in first.items():
        for at, wrote in j["votes"]:
            same[i, tuple(at), wrote].add(FAMILY[ear])
    wrong = defaultdict(list)
    for (i, at, _), who in same.items():
        if len(who) >= 3 and i not in (known or {}):
            wrong[i].append(at)
    for i, places in (known or {}).items():
        if i in by and places:
            wrong[i] = [tuple(p) for p in places]
    again = [(by[i], ear, s, wrong.get(i, ())) for ear in heard for i, s in heard[ear].items() if ear not in FAMILY or i in wrong]
    bare = [(by[i], ear, s, ()) for ear in heard if ear not in FAMILY for i, s in heard[ear].items()]
    return {**first, **{(i, ear): j for i, ear, j in judge_all(pool, again)}}, wrong, {**first, **{(i, ear): j for i, ear, j in judge_all(pool, bare)}}


GROUPS = {"number": "numbers", "date": "dates", "name": "names", "not": "“not”", "who": "who does what", "meaning": "words that carry the meaning"}
GOAL = ("number", "date", "name", "not")
MADAD = "Madad"


def add_up(js: list[dict], unchecked_too: bool = False) -> Counter:
    """unchecked_too: the facts of the lines that Madad calls not checked count like those of all other lines."""
    n = Counter(pieces=len(js))
    for j in js:
        if not j["answered"]:                                      # both are no answer and stand apart (RULE.md 4)
            n["no answer"] += 1
            continue
        n["words"] += j["words"]
        if not j["checked"] and not unchecked_too:                                       # its facts stand apart; its words are on the screen and count
            n["not checked"] += 1
            j = {**j, "said": {}, "marks": {}, "needless": {}, "all_right": False, "under_red": 0, "right_under_red": 0, "mistakes": [m for m in j["mistakes"] if m["group"] in ("other", "gone", "more")]}
        for g, k in j["said"].items():
            n[f"{g} said"] += k
        for m in j["mistakes"]:
            n[f"{m['group']} {m['mark']}"] += m["n"] if m["group"] in ("other", "gone", "more") else 1
        n["under red"] += j["under_red"]
        n["right under red"] += j["right_under_red"]
        if j["all_right"]:
            n["right lines"] += 1
            n["needless on right"] += j["marks"].get("red", 0)
        for k in ("red", "grey"):
            n[f"marks {k}"] += j["marks"].get(k, 0)
            n[f"needless {k}"] += j["needless"].get(k, 0)
    for g in GROUPS:
        n[f"{g} without"] = n[f"{g} none"] + n[f"{g} grey"]        # no red line stands there: grey says "not checked" and warns of nothing wrong
    n["no judgement"] = n["no answer"] + n["not checked"]
    n["goal said"] = sum(n[f"{g} said"] for g in GOAL)
    for mark in ("none", "red", "grey", "without"):
        n[f"goal {mark}"] = sum(n[f"{g} {mark}"] for g in GOAL)
    for mark in ("none", "red", "grey"):
        n[f"word mistakes {mark}"] = sum(n[f"{w} {mark}"] for w in ("other", "gone", "more"))
    n["word mistakes"] = sum(n[f"word mistakes {m}"] for m in ("none", "red", "grey"))
    return n


def spread(rows: list[dict], js: list[dict], top: str, under: str, draws: int = 10_000) -> tuple[float, float] | None:
    """The 95% range of a share: the speakers and recordings are drawn again, not single pieces."""
    import numpy as np
    groups = defaultdict(list)
    for r, j in zip(rows, js, strict=True):
        groups[r["who_speaks"]].append(j)
    a = np.array([[n[top], n[under]] for n in (add_up(g) for g in groups.values())], float)
    if a[:, 1].sum() == 0 or len(a) < 2:
        return None
    if a[:, 0].sum() == 0:
        return 0.0, round(min(100.0, 300 / a[:, 1].sum()), 1)              # nothing found in N: the honest border is 3 in N
    pick = np.random.default_rng(99).multinomial(len(a), [1 / len(a)] * len(a), size=draws) @ a
    x = 100 * pick[:, 0] / np.maximum(pick[:, 1], 1)
    return round(float(np.percentile(x, 2.5)), 1), round(float(np.percentile(x, 97.5)), 1)


ARABIC_NOTE = ("The Arabic number of wrong words may be a little too kind: only videos whose captions two free ears could follow count word for word. "
               "The others count only for numbers, dates, names and “not”.")


def in_100(a: float, b: float) -> str:
    return f"{100 * a / b:.1f}" if b else "–"


def table_of(name: str, rows: list[dict], ears: dict[str, list[dict]], bare: dict[str, list[dict]], out_of: list[int]) -> list[str]:
    """ears: who -> the judgements of these rows, in their order. bare: the same with nothing taken out. out_of: how many places are taken out of each row."""
    minutes = sum(r["ms"] for r in rows) / 60000
    out = [f"### {name}: {len(rows)} pieces, {minutes:.1f} minutes, {len({r['who_speaks'] for r in rows})} speakers", "",
           "| who hears | wrong words in 100 (range) | another word | missing | added | with a red mark | no answer | not checked |", "|---|---|---|---|---|---|---|---|"]
    sums = {who: add_up(js) for who, js in ears.items()}
    words_too = any(r["words_count"] for r in rows)
    if not words_too:
        out = [*out[:2], "Not for wrong words in 100: these pieces were chosen because of their numbers and dates. No answer: " + ", ".join(f"{who} {n['no answer']}" for who, n in sums.items()) + "."]
    for who, n in sums.items() if words_too else ():
        r = spread(rows, ears[who], "word mistakes", "words")
        kinds = [in_100(sum(n[f"{k} {m}"] for m in ("none", "red", "grey")), n["words"]) for k in ("other", "gone", "more")]
        out.append(f"| {who} | {in_100(n['word mistakes'], n['words'])}{f' ({r[0]} to {r[1]})' if r else ''} | " + " | ".join(kinds) + f" | {n['word mistakes red']} of {n['word mistakes']} | {n['no answer']} | {n['not checked'] if who == MADAD else '–'} |")
    if any(out_of):
        with_all = {who: add_up(js) for who, js in bare.items()}
        out += ["", f"Taken out here: {sum(out_of)} places in {sum(map(bool, out_of))} of {len(rows)} pieces. With them counted as mistakes (wrong words in 100 · facts without a mark in 100): "
                + ", ".join(f"{who} {in_100(n['word mistakes'], n['words'])} · {in_100(n['goal without'], n['goal said'])}" for who, n in with_all.items()) + "."]
    shared = [k for k in range(len(rows)) if all(js[k]["answered"] for js in ears.values())]
    if 0 < len(shared) < len(rows):
        some = {who: add_up([js[k] for k in shared], unchecked_too=True) for who, js in ears.items()}
        out += ["", f"On the {len(shared)} pieces where every ear has an answer (wrong words in 100 · facts without a mark in 100): " + ", ".join(f"{who} {in_100(n['word mistakes'], n['words'])} · {in_100(n['goal without'], n['goal said'])}" for who, n in some.items()) + "."]
    if MADAD in ears and (n := sums[MADAD]["not checked"]):
        whole, checked = add_up(ears[MADAD], unchecked_too=True), [k for k, j in enumerate(ears[MADAD]) if j["checked"] and j["answered"]]
        on_these = {who: add_up([js[k] for k in checked]) for who, js in ears.items() if who != MADAD}
        out += ["", f"{n} lines Madad calls not checked. With their facts: {whole['goal without']} of {whole['goal said']} without a mark, {in_100(whole['goal without'], whole['goal said'])} in 100. "
                "On the lines Madad checked: " + ", ".join(f"{who} {x['goal without']} of {x['goal said']}" for who, x in on_these.items()) + "."]
    out += ["", "Wrong or lost **without a mark** of all that were said. An engine alone has no marks. Madad, in brackets: besides these so many with a red mark or a question / so many of these stand grey, “not checked”.", "",
            "| who hears | **numbers, dates, names, “not” together** (range) | " + " | ".join(GROUPS.values()) + " |", "|---" * (len(GROUPS) + 2) + "|"]
    for who, n in sums.items():
        r = spread(rows, ears[who], "goal without", "goal said")
        cell = lambda g, n=n: f"{n[f'{g} without']} of {n[f'{g} said']}" + (f" ({n[f'{g} red']} / {n[f'{g} grey']})" if who == MADAD else "")          # noqa: E731
        out.append(f"| {who} | **{in_100(n['goal without'], n['goal said'])}** in 100{f' ({r[0]} to {r[1]})' if r else ''}: {cell('goal')} | " + " | ".join(cell(g) for g in GROUPS) + " |")
    return [*out, ""]


def pairs_of(ears: dict[str, list[dict]]) -> list[str]:
    said = Counter(p[0] for p in ([p for j in next(iter(ears.values()), []) for p in j["pairs"]]))
    if not said:
        return []
    out = ["| said | partner | how often | " + " | ".join(ears) + " |", "|---" * (len(ears) + 3) + "|"]
    partner = {p[0]: p[1] for js in ears.values() for j in js for p in j["pairs"]}
    for word, _ in said.most_common():
        cells = []
        for js in ears.values():
            n = Counter((p[2], p[3] != "none") for j in js if j["answered"] for p in j["pairs"] if p[0] == word)
            swapped, marked = n["swapped", False] + n["swapped", True], n["swapped", True]
            cells.append(f"right {n['right', False] + n['right', True]}, **partner {swapped}**" + (f" ({marked} marked)" if marked else "") + f", other {n['other', False] + n['other', True]}, gone {n['gone', False] + n['gone', True]}")
        out.append(f"| {word} | {partner[word]} | {said[word]} | " + " | ".join(cells) + " |")
    return [*out, ""]


def shown_in(file: Path, rows: list[dict]) -> dict[str, dict]:
    """Madad's lines from a file and not from the player: what it would show with a new rule on the saved answers. Every piece must be there, made from the same sound."""
    lines = {x["id"]: x for x in map(json.loads, file.read_text(encoding="utf-8").splitlines())}
    if bad := [r["id"] for r in rows if lines.get(r["id"], {}).get("sha") != r["sha"]]:
        raise SystemExit(f"{file}: {len(bad)} pieces are missing or were made from another sound, as {bad[0]}")
    if bad := [i for i in (r["id"] for r in rows) if not {"text", "red", "grey", "state"} <= lines[i].keys()]:
        raise SystemExit(f"{file}: {len(bad)} pieces do not say text, red, grey and state, as {bad[0]}")
    return {r["id"]: {"missing": [], **lines[r["id"]]} for r in rows}


def table(rows: list[dict], to: Path, only: str = "", way: str = "", locked: str = "", places: Path | None = None, shown: Path | None = None) -> None:
    """locked: why the locked half is opened, once, at the end of a card. Without it only the learning half is read, so nobody chooses with the other.
    places: the folder of an earlier table, to count against the same true text as there. shown: a file with Madad's lines instead of the played ones."""
    began = time.monotonic()
    if locked:
        with open(WORK / "locked-opened.txt", "a", encoding="utf-8") as out:
            out.write(f"{time.strftime('%F %T')} {len(rows)} pieces: {locked}\n")
    else:
        rows = [r for r in rows if r["half"] == "learn"]
    if shown and not way:
        raise SystemExit("--shown needs MADAD_WAY")
    kept = {ear: Kept(ear) for ear in FAMILY}
    alone = lambda a: {"text": a["text"], "red": [], "grey": []}              # noqa: E731
    heard = {ear: {r["id"]: alone(a) for r in rows if (a := k.get(r))} for ear, k in kept.items()}
    if way:
        played = Played(way)
        heard["Madad"] = shown_in(shown, rows) if shown else {r["id"]: x for r in rows if (x := played.get(r))}
    heard = {who: h for who, h in heard.items() if h}              # all of them say where the true text is wrong, also when only some are shown
    with ProcessPoolExecutor(6) as pool:
        J, wrong, bare = every_judgement(pool, rows, heard, json.loads((places / "counts.json").read_text(encoding="utf-8"))["places"] if places else None)
    heard = {who: h for who, h in heard.items() if not only or who in only.split(",")}
    both = [r for r in rows if all(r["id"] in h for h in heard.values())]
    from_file = [f"Madad here is a calculation and not the product: its lines come from {shown.name} (sha256 {hashlib.sha256(shown.read_bytes()).hexdigest()[:12]})."] if shown else []
    lines = [*from_file, f"Pieces: {len(rows)}, heard by every ear of this table: {len(both)}. Only these are counted. " + ", ".join(f"{who} {len(h)}" for who, h in heard.items()) + ".",
             f"Places where three companies wrote the same other word, so that the true text is probably wrong (taken out for all): {sum(map(len, wrong.values()))}.",
             f"Longer clips that Madad wanted and nobody has heard yet: {sum(len(x['missing']) for x in heard.get('Madad', {}).values())}.", ""]
    numbers = {}
    talks = sorted({r["lang"] for r in both}) + (["mixed"] if any("mixed" in r.get("marks", ()) for r in both) else [])
    for lang in talks:
        lines += [f"## {lang}", "", *([ARABIC_NOTE, ""] if lang == "ar" else [])]
        mine = [r for r in both if ("mixed" in r.get("marks", ()) if lang == "mixed" else r["lang"] == lang)]
        kinds = {k: (k,) for k in sorted({r["kind"] for r in mine} - {PAIRS_ONLY}, key=lambda k: (k != "fast", k != "normal", k))}
        if {"fast", FACTS_ONLY} <= set(kinds):
            kinds["fast and fast-facts"] = ("fast", FACTS_ONLY)
        for kind, of in kinds.items():
            for half in ("locked", "learn", "both"):
                some = [r for r in mine if r["kind"] in of and half in ("both", r.get("half", "learn"))]
                if not some or half == "both" and len({r.get("half") for r in some}) < 2:
                    continue
                ears = {who: [J[r["id"], who] for r in some] for who in heard}
                lines += table_of(f"{lang}, {kind}, {'both halves' if half == 'both' else half}", some, ears, {who: [bare[r["id"], who] for r in some] for who in heard}, [len(wrong.get(r["id"], ())) for r in some])
                numbers[f"{lang} {kind} {half}"] = {who: dict(add_up(js)) for who, js in ears.items()}
                if half == "both" or len({r.get("half") for r in mine if r["kind"] in of}) < 2:
                    if n := numbers[f"{lang} {kind} {half}"].get("Madad"):
                        some_ms = [sorted(x[k] for r in some if (x := heard["Madad"][r["id"]]).get(k) is not None) for k in ("final_ms", "done_ms")]
                        at = lambda v, q: f"{v[min(len(v) - 1, int(q * len(v)))] / 1000:.1f}" if v else "–"          # noqa: E731
                        lines += [f"Madad's marks: {n.get('marks red', 0)} red or a question, **{n.get('needless red', 0)} of them on words that were right**. **{in_100(n.get('needless on right', 0), n.get('right lines', 0))}** in 100 lines that were wholly right ({n.get('needless on right', 0)} marks on {n.get('right lines', 0)} lines). Red touches {n.get('under red', 0)} words, {n.get('right under red', 0)} of them right. {n.get('marks grey', 0)} “not checked”, {n.get('needless grey', 0)} on right words. "
                                  f"Seconds after the last sound: the line is final {at(some_ms[0], .5)} (slowest 5 of 100: {at(some_ms[0], .95)}), nothing open any more {at(some_ms[1], .5)} ({at(some_ms[1], .95)}).", ""]
        for name, of in (("fast talk", ("fast", FACTS_ONLY, PAIRS_ONLY)), ("normal talk", ("normal",))):
            some = [r for r in mine if r["kind"] in of]
            if pairs := pairs_of({who: [J[r["id"], who] for r in some] for who in heard}):
                lines += [f"### {lang}, {name}: the dangerous pairs, {'both halves' if locked else 'learn'}", "", *pairs]
    to.mkdir(parents=True, exist_ok=True)
    (to / "table.md").write_text("\n".join(lines) + "\n", encoding="utf-8")
    (to / "table.json").write_text(json.dumps(numbers, ensure_ascii=False, indent=1), encoding="utf-8")
    true = {r["id"]: hashlib.sha256(json.dumps([r["said"], r["words_count"], *(r.get(k) for k in ("facts", "names", "meaning", "who", "pairs", "facts_out"))], ensure_ascii=False).encode()).hexdigest()[:12] for r in both}
    counts = {"counter": code_version(), "true": true, "pieces": {r["id"]: [r["lang"], r["kind"], r["who_speaks"], r["half"]] for r in both}, "places": {r["id"]: sorted(wrong.get(r["id"], [])) for r in both}, "ears": {who: {r["id"]: dict(add_up([J[r["id"], who]])) for r in both} for who in heard}}
    (to / "counts.json").write_text(json.dumps(counts, ensure_ascii=False), encoding="utf-8")          # numbers of each piece and no words: for compare
    learn = {r["id"]: r for r in rows if r["half"] == "learn"}
    with open(to / "places-learn.jsonl", "w", encoding="utf-8", opener=lambda p, f: os.open(p, f, 0o600)) as file:
        for (i, who), j in sorted(J.items()):
            if i in learn and who in heard and j["answered"]:
                file.writelines(json.dumps({"id": i, "who": who, **m, "said_line": learn[i]["said"], "shown_line": heard[who][i]["text"]}, ensure_ascii=False) + "\n" for m in j["mistakes"])
    print(f"{to / 'table.md'}: {len(both)} pieces, {time.monotonic() - began:.0f} s, {LAST['kept']} judgements from before")


def compare(before: Path, after: Path, who: str, draws: int = 10_000) -> list[str]:
    """Two tables of the same pieces, each half for itself. Words and facts are compared on the lines that have an answer (facts: that are checked) in both,
    for a bad line that leaves the count is no progress; those lines have their own row. Better and worse are said only when 95 of 100 draws of whole
    speakers say so (RULE.md 7)."""
    import numpy as np
    a, b = (json.loads((x / "counts.json").read_text(encoding="utf-8")) for x in (before, after))
    ids = [i for i in a["pieces"] if i in b["pieces"] and i in a["ears"].get(who, {}) and i in b["ears"].get(who, {})]
    if other := sum(a["places"][i] != b["places"][i] for i in ids):
        raise SystemExit(f"{other} pieces are counted against another true text. Make the later table with --places {before}")
    if other := sum(a["true"][i] != b["true"][i] for i in ids):
        raise SystemExit(f"{other} pieces have other true facts in the two tables: make both from the same lists")
    if a["counter"] != b["counter"]:
        raise SystemExit("the two tables were made by two versions of the counter: make both again")
    out = [f"{who}: {len(ids)} pieces that both tables have.", "", "| talk | what | before | after | difference (range) | |", "|---|---|---|---|---|---|"]
    groups = defaultdict(list)
    for i in ids:
        lang, kind, _, half = a["pieces"][i]
        half = "whole" if kind == "gulf" else half                 # Gulf is judged as a whole, never by its halves (ADDED.md)
        groups[lang, kind, half].append(i)
        if kind in ("fast", FACTS_ONLY):
            groups[lang, "fast and fast-facts", half].append(i)
    left = {i: max(t["ears"][who][i].get("no answer", 0) for t in (a, b)) + 2 * max(t["ears"][who][i].get("not checked", 0) for t in (a, b)) for i in ids}
    for (lang, kind, half), every in sorted(groups.items()):
        for what, top, under in (("wrong words in 100", "word mistakes", "words"), ("facts wrong without a mark in 100", "goal without", "goal said"), ("lines not checked or without an answer in 100", "no judgement", "pieces"), ("needless red marks in 100 right lines", "needless on right", "right lines"), ("right words under a red mark in 100 words", "right under red", "words")):
            some = [i for i in every if not left[i] or top == "no judgement" or left[i] == 2 and top == "word mistakes"]
            who_says = sorted({a["pieces"][i][2] for i in some})
            row = {w: k for k, w in enumerate(who_says)}
            n = np.zeros((len(who_says), 4))
            for i in some:
                n[row[a["pieces"][i][2]]] += [t["ears"][who][i].get(x, 0) for t in (a, b) for x in (top, under)]
            t = n.sum(0)
            if top == "goal without" and not some:
                out.append(f"| {lang}, {kind}, {half} | {what} | – | – | no line is checked in both | cannot be said |")
            if not t[1] or not t[3] or what[0] == "w" and "facts" in kind:
                continue
            if len(n) < 5:                                         # drawing two or three speakers again and again says nothing about others
                out.append(f"| {lang}, {kind}, {half} | {what} | {in_100(t[0], t[1])} | {in_100(t[2], t[3])} | only {len(n)} speaker{'s' * (len(n) > 1)} | cannot be said |")
                continue
            d = np.random.default_rng(99).multinomial(len(n), [1 / len(n)] * len(n), size=draws) @ n
            x = 100 * (d[:, 2] / np.maximum(d[:, 3], 1) - d[:, 0] / np.maximum(d[:, 1], 1))
            low, high = np.percentile(x, 2.5), np.percentile(x, 97.5)
            out.append(f"| {lang}, {kind}, {half} | {what} | {in_100(t[0], t[1])} | {in_100(t[2], t[3])} | {100 * (t[2] / t[3] - t[0] / t[1]):+.1f} ({low:+.1f} to {high:+.1f}) | {'**better**' if high < 0 else '**worse**' if low > 0 else 'no clear difference'} |")
    return out


def main(argv: list[str] | None = None) -> int:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("do", choices=["calls", "keep", "ask", "here", "play", "table", "compare"])
    ap.add_argument("sets", nargs="+", help="for ask: the ear first; for compare: two folders of --out, before and after")
    ap.add_argument("--clip", default=str(HERE.parents[2] / "services/madad-engines/target/release/madad-clip"))
    ap.add_argument("--usd", type=float, default=0.0)
    ap.add_argument("--plan", action="store_true")
    ap.add_argument("--wanted", action="store_true", help="only the longer clips that the last play wanted")
    ap.add_argument("--out", type=Path, default=WORK)
    ap.add_argument("--locked", default="", metavar="WHY", help="for table: open the locked half too, once at the end; it is written down")
    ap.add_argument("--places", type=Path, help="for table: the folder of an earlier table; a true text that was wrong there is wrong at the same places here")
    ap.add_argument("--shown", type=Path, help="for table: a file with Madad's lines (id, sha, text, red, grey, state) instead of the played ones, for a rule that is not built in yet")
    ap.add_argument("--ears", default="", help="for table: only these, as soniox,Madad; for compare: whom (Madad)")
    a = ap.parse_args(argv)
    if a.do == "ask":
        if a.sets[0] not in SECOND:
            ap.error(f"the ear is one of {', '.join(SECOND)}")
        return ask(a.sets[0], rows_of(a.sets[1:]), a.clip, a.usd, a.plan, a.wanted)
    if a.do == "compare":
        print("\n".join(compare(Path(a.sets[0]), Path(a.sets[1]), a.ears or MADAD)))
        return 0
    rows = rows_of(a.sets)
    if a.do == "calls":
        calls = make_calls(rows)
        print(f"{len(calls)} calls, {sum(len(c['lines']) for c in calls)} pieces, {sum(c['ms'] for c in calls) / 60000:.1f} minutes")
    elif a.do == "play":
        if not os.environ.get("MADAD_WAY"):
            ap.error("MADAD_WAY is not set: ../real_way.py builds the program")
        play(rows, os.environ["MADAD_WAY"])
    elif a.do == "table":
        table(rows, a.out, a.ears, os.environ.get("MADAD_WAY", ""), a.locked, a.places, a.shown)
    else:
        {"keep": keep, "here": here}[a.do](rows)
    return 0


if __name__ == "__main__":
    sys.exit(main())
