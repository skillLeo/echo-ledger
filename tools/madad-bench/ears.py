"""Every engine is a process of its own that speaks JSON lines, so a local model with its own Python, a cloud engine and a stand-in for
tests all run the same way.

    at start          {"ready": true, "engine": "...", "family": "...", "langs": [...], "settings": {...}}
    in, one a line    {"id": "7", "wav": "/abs/x.wav", "lang": "ar", "names": []}
    out, one a line   {"id": "7", "text": "...", "words": [{"text": "...", "conf": 0.61}], "ms": 640, "cost_usd": 0.0004}
                      {"id": "7", "error": "...", "ms": 1500}

Which engines there are stands in ears.json in the work folder: {"<name>": {"cmd": ["...", "..."], "nominal_ms": 500, "jobs": 4}}.
nominal_ms is for engines on this computer only: how fast it is while it is busy with other work says nothing about the product, and would
change the result. jobs: so many processes at a time, for engines that are not on this computer. together: so many questions in one go, for a
local model that can hear clips side by side; every question but the last then says "more": true, and the answers come in the same order.
The vendors' engines come from match/engines.json, the one list of them. All but the live one need the drivers' command (services/madad-engines):
MADAD_CLIP is where it stands. ears.json may add to them, and nothing else: {"mai-2": {"more": ["--region", "eastus"], "company": "Microsoft"}}.
more: only the options in OPTIONS, never another engine, model or address: what a name stands for is said by the list alone.
An entry with a cmd of its own is another engine and takes nothing over from the list, and it may not have a name of the list, also when that engine
cannot start here. "made-up voices only" stays with an engine whatever stands in ears.json: the vendor keeps or learns from what it hears, or the
model is a preview, so no real person's voice goes there (layer3.py).
live: an ear 1 that hears a call as it is spoken; its ms is when a line is final. mixed: it is told when English is mixed in, as "ar-mixed".
An engine that is not on this computer also needs "company": "Soniox", who gets the sound: layer3.py sends the sound of real people only to
companies that the call's file names, and an engine that says neither nominal_ms nor company gets none of it.

An Ear does not answer at once. hear() gives an answer it has, or writes the question down and raises Wanted; answer_all() then starts
the process, works off the list and ends it. So only one large model is in memory at a time, and nobody pays for a question nobody needs.
Answers are kept by engine, settings, sound and language: the same clip is never paid twice. Errors are not kept. When every answer is there, the
engine is not started at all: counting again with other rules needs no key, no money and no turn for a large model."""
from __future__ import annotations

import contextlib
import hashlib
import json
import os
import queue
import select
import subprocess
import sys
import tempfile
import threading
import time
import wave
from collections.abc import Iterator
from datetime import date
from pathlib import Path

import numpy as np

import one_model
from common import BENCH, WORK

BUILT_IN = {"whisper-large-v3-mlx": {"cmd": [os.environ.get("MADAD_PYTHON", sys.executable), str(BENCH / "ear_whisper.py")], "nominal_ms": 500, "together": 8}}
TRIES = 2             # an engine that is not on this computer is asked once more when it failed: a full line or a busy computer is not its mistake
WAIT_S = 180          # a local model may need a minute to load, and a busy computer longer
GIVE_UP_AFTER = 3     # errors in a row, and then also none for a clip it has answered before
HELLO = "hello.json"  # beside an engine's answers: what it said at its last start
A_DAY_USD = 5.0       # half of what all test runs together may cost in a day


def from_outside(cmd: list[str]) -> str:
    """The command and the programs in it. While they are the same, the engine says the same at its start."""
    h = hashlib.sha256(json.dumps(cmd).encode())
    for p in (Path(os.path.expandvars(os.path.expanduser(x))) for x in cmd):
        with contextlib.suppress(OSError):
            h.update(p.read_bytes() if p.is_file() else b"")
    return h.hexdigest()


@contextlib.contextmanager
def turn():
    """One large model at a time on this computer."""
    fd = None if os.environ.get(one_model.HAS_IT) else one_model.take(str(WORK))
    try:
        yield
    finally:
        if fd is not None:
            os.close(fd)


class Wanted(Exception):
    """The answer is not there yet: it stands on the engine's list."""


class TimeOver(Exception):
    pass


class MoneyOver(Exception):
    pass


MADE_UP = "made-up voices only"
ADDS = {"more", "jobs", "company", "about"}        # what ears.json may add to an engine of the list. Never that it runs on this computer
OPTIONS = {"--region": 1, "--timeout-ms": 1, "--parallel": 1, "--usd-an-hour": 1, "--opted-out": 0, "--with-english": 0}      # and how many words follow


def the_list() -> list[dict]:
    return json.loads((BENCH / "match/engines.json").read_text(encoding="utf-8"))["engines"]


def made_up_only() -> set[str]:
    """Out of the whole list, so it does not matter what can start on this computer."""
    return {e["name"] for e in the_list() if e.get(MADE_UP) or e.get("tests only")}


def allowed(name: str, more: object) -> list[str]:
    rest = list(more) if isinstance(more, list) and all(isinstance(x, str) for x in more) else ["?"]
    while rest:
        values = OPTIONS.get(rest[0])
        if values is None or len(rest) <= values or any(x.startswith("-") for x in rest[1:1 + values]):
            sys.exit(f"ears.json: more of {name} may only hold {', '.join(sorted(OPTIONS))}, each word on its own")
        del rest[:1 + values]
    return list(more)


def of_vendors() -> dict:
    file, program, out, closed = BENCH / "match/engines.json", os.environ.get("MADAD_CLIP"), {}, made_up_only()
    for e in the_list():
        if "cmd" in e:
            cmd = [x.format(python=sys.executable, here=file.parent) for x in e["cmd"]]
        elif "driver" in e and program:
            cmd = [program, "--engine", e["driver"], *(["--model", e["model"]] if "model" in e else [])]
        else:
            continue
        out[e["name"]] = {"cmd": cmd, "jobs": e.get("at once", 4), "live": "ear 1" in e["jobs"], "mixed": "driver" in e, MADE_UP: e["name"] in closed}
    return out


def known() -> dict:
    p, vendors, names = WORK / "ears.json", of_vendors(), {e["name"] for e in the_list()}
    out = {**BUILT_IN, **vendors}
    for name, spec in (json.loads(p.read_text(encoding="utf-8")) if p.exists() else {}).items():
        if "cmd" in spec:
            if name in names:
                sys.exit(f"ears.json: {name} is an engine of match/engines.json. Give yours another name, or add only {', '.join(sorted(ADDS))}")
            out[name] = spec
        elif too_much := set(spec) - ADDS:
            sys.exit(f"ears.json: {name} may only add {', '.join(sorted(ADDS))}, not {', '.join(sorted(too_much))}")
        elif name in vendors:
            out[name] = {**vendors[name], **spec, "cmd": [*vendors[name]["cmd"], *allowed(name, spec.get("more", []))]}
    return out


class Purse:
    """What this run may still spend. The day's sum stands in a file, so ten small runs cannot spend ten times the limit."""

    def __init__(self, usd: float, file: Path | None = None):
        self.limit, self.spent, self.file, self.lock = usd, 0.0, file or WORK / "money.json", threading.Lock()

    def day(self) -> float:
        return json.loads(self.file.read_text()).get(date.today().isoformat(), 0.0) if self.file.exists() else 0.0

    def check(self) -> None:
        if self.spent >= self.limit:
            raise MoneyOver(f"this run has spent US${self.spent:.2f}, its limit")
        if self.day() >= A_DAY_USD:
            raise MoneyOver(f"the bench has spent US${self.day():.2f} today, its limit for a day")

    def pay(self, usd: float) -> None:
        if not usd:
            return
        with self.lock:
            self.spent += usd
            days = json.loads(self.file.read_text()) if self.file.exists() else {}
            days[date.today().isoformat()] = round(days.get(date.today().isoformat(), 0.0) + usd, 6)
            tmp = self.file.with_name(f".{self.file.name}.{os.getpid()}")
            tmp.write_text(json.dumps(days, indent=1))
            os.replace(tmp, self.file)


class Process:
    def __init__(self, name: str, cmd: list[str]):
        self.name = name
        self.log = open((WORK / "logs" if (WORK / "logs").is_dir() else Path(tempfile.gettempdir())) / f"ear-{name}.log", "ab")
        self.p = subprocess.Popen([os.path.expandvars(os.path.expanduser(x)) for x in cmd], stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=self.log)
        self.buffer = b""
        self.hello = self.read()
        if not self.hello.get("ready"):
            self.close()
            raise RuntimeError(f"{name} did not start ({self.hello.get('error', 'no reason given')}): see {self.log.name}")

    def read(self) -> dict:
        while b"\n" not in self.buffer:
            ready, _, _ = select.select([self.p.stdout], [], [], WAIT_S)
            piece = os.read(self.p.stdout.fileno(), 65536) if ready else b""
            if not piece:
                self.close()
                raise RuntimeError(f"{self.name} {'stopped' if ready else 'gave no answer in time'}: see {self.log.name}")
            self.buffer += piece
        line, self.buffer = self.buffer.split(b"\n", 1)
        return json.loads(line)

    def ask(self, questions: list[tuple[str, bytes, str, tuple[str, ...]]]) -> Iterator[dict]:
        """questions: (id, sound, language, names)"""
        with tempfile.TemporaryDirectory() as d:
            for n, (i, pcm, lang, names) in enumerate(questions, 1):
                file = os.path.join(d, f"{n}.wav")
                with wave.open(file, "wb") as w:
                    w.setnchannels(1); w.setsampwidth(2); w.setframerate(16000); w.writeframes(pcm)
                more = {"more": True} if n < len(questions) else {}
                self.p.stdin.write((json.dumps({"id": i, "wav": file, "lang": lang, "names": list(names), **more}, ensure_ascii=False) + "\n").encode())
            self.p.stdin.flush()
            for i, *_ in questions:
                got = self.read()
                if got.get("id") != i:
                    raise RuntimeError(f"{self.name} answered another clip")
                yield got

    def close(self) -> None:
        try:
            self.p.stdin.close()
        except BrokenPipeError:
            pass
        try:
            self.p.wait(20)
        except subprocess.TimeoutExpired:
            self.p.kill()
            self.p.wait()
        self.p.stdout.close()
        self.log.close()


class Ear:
    def __init__(self, name: str, spec: dict | None = None, keep: Path | None = None, purse: Purse | None = None):
        self.spec = spec or known().get(name)
        if self.spec is None:
            sys.exit(f"unknown engine {name}; known: {', '.join(sorted(known()))}")
        self.engine, self.nominal_ms, self.keep = name, self.spec.get("nominal_ms"), (keep or WORK / "answers") / name
        self.live, self.mixed = self.spec.get("live", False), self.spec.get("mixed", False)
        self.purse = purse if self.nominal_ms is None else None        # an engine on this computer costs nothing
        self.wanted: dict[str, tuple] = {}
        self.got: dict[str, dict] = {}
        self.hello, self.asked, self.reused, self.failed, self.errors_in_a_row, self.usd = None, 0, 0, 0, 0, 0.0
        self.tried: dict[str, int] = {}
        self.sure: tuple | None = None                  # a question it has answered

    @staticmethod
    def question(sound: np.ndarray, lang: str, names: tuple[str, ...]) -> str:
        return hashlib.sha256(json.dumps([lang, list(names)], ensure_ascii=False).encode() + sound.astype("<i2").tobytes()).hexdigest()

    def hear(self, sound: np.ndarray, lang: str, names: tuple[str, ...] = ()) -> dict:
        q = self.question(sound, lang, tuple(names))
        if q not in self.got:
            self.wanted.setdefault(q, (sound, lang, tuple(names)))
            raise Wanted(self.engine)
        got = self.got[q]
        # ms is what the path counts with, real_ms what it took on this computer
        return {**got, "real_ms": got.get("ms"), "ms": self.nominal_ms if self.nominal_ms is not None else got.get("ms", 0)}

    def answer_all(self, stop_at: float = float("inf")) -> None:
        if self.all_kept():
            return
        with turn() if self.nominal_ms is not None else contextlib.nullcontext():
            self.start_and_ask(stop_at)

    def last_hello(self) -> dict | None:
        """What this very engine said at its last start. Its kept answers count without a new start."""
        file = self.keep / HELLO
        last = json.loads(file.read_text(encoding="utf-8")) if file.exists() else {}
        return last["hello"] if last and last["from outside"] == from_outside(self.spec["cmd"]) else None

    def all_kept(self) -> bool:
        """Takes the answers without starting the engine, when all of them are there."""
        hello = self.hello or self.last_hello()
        files = {q: self.file_of(hello, q) for q in self.wanted} if hello else {}
        if not files or not all(file.exists() for file in files.values()):
            return False
        self.hello = hello
        for q, file in files.items():
            self.got[q] = json.loads(file.read_text(encoding="utf-8"))
            self.sure = self.wanted.pop(q)
        self.reused += len(files)
        return True

    def start(self) -> Process:
        p = Process(self.engine, self.spec["cmd"])
        same = self.hello is None or all(self.hello[k] == p.hello[k] for k in ("engine", "settings"))
        self.write(self.keep / HELLO, {"hello": p.hello, "from outside": from_outside(self.spec["cmd"])})
        if not same:
            p.close()
            raise RuntimeError(f"{self.engine} has other settings now than those whose answers this run has taken: start the run again")
        self.hello = p.hello
        return p

    def start_and_ask(self, stop_at: float) -> None:
        todo, stop, broken = queue.SimpleQueue(), threading.Event(), []
        for q in self.wanted:
            todo.put(q)

        def work() -> None:
            p = None
            try:
                p = self.start()
                some: list[tuple[str, Path]] = []
                while not stop.is_set():
                    try:
                        q = todo.get_nowait()
                    except queue.Empty:
                        q = None
                    if q is not None and (kept := self.kept(p, q)):
                        some.append((q, kept))
                    if some and (q is None or len(some) == self.spec.get("together", 1)):
                        for again in self.ask(p, some, stop_at):
                            todo.put(again)
                            q = q or again
                        some = []
                    if q is None:
                        return
            except BaseException as e:  # noqa: BLE001  handed to the caller, below
                broken.append(e)
                stop.set()
            finally:
                if p is not None and p.p.returncode is None:
                    p.close()
        jobs = [threading.Thread(target=work) for _ in range(min(self.spec.get("jobs", 1), max(1, len(self.wanted))))]
        for j in jobs:
            j.start()
        for j in jobs:
            j.join()
        for q in [q for q in self.wanted if q in self.got]:
            del self.wanted[q]
        if broken:
            raise broken[0]

    def file_of(self, hello: dict, q: str) -> Path:
        sound, lang, names = self.wanted[q]
        key = hashlib.sha256(json.dumps([hello["engine"], hello["settings"], lang, list(names)], sort_keys=True, ensure_ascii=False).encode() + sound.astype("<i2").tobytes()).hexdigest()
        return self.keep / key[:2] / f"{key}.json"

    def kept(self, p: Process, q: str) -> Path | None:
        """Takes the answer that is there already. If there is none: the file for it."""
        file = self.file_of(p.hello, q)
        if not file.exists():
            return file
        self.reused += 1
        self.got[q], self.sure = json.loads(file.read_text(encoding="utf-8")), self.wanted[q]
        return None

    @staticmethod
    def write(file: Path, what: dict) -> None:
        file.parent.mkdir(parents=True, exist_ok=True)
        tmp = file.with_name(f".{file.name}.{os.getpid()}.{threading.get_ident()}")
        tmp.write_text(json.dumps(what, ensure_ascii=False), encoding="utf-8")
        os.replace(tmp, file)

    def pay(self, got: dict) -> None:
        self.usd += got.get("cost_usd", 0.0)
        if self.purse:
            self.purse.pay(got.get("cost_usd", 0.0))

    def lives(self, p: Process) -> bool:
        """Some clips failed one after another. Is it the engine, or is it those clips? It gets one again that it has answered before."""
        if self.sure is None:
            return False
        sound, lang, names = self.sure
        got, = p.ask([("again", sound.astype("<i2").tobytes(), lang, names)])
        self.pay(got)
        return "error" not in got

    def ask(self, p: Process, some: list[tuple[str, Path]], stop_at: float) -> list[str]:
        """Returns the questions that failed and are to be asked once more, at the end of the list."""
        if time.monotonic() > stop_at:
            raise TimeOver
        if self.purse:
            self.purse.check()
        self.asked += len(some)
        again, last = [], None
        questions = [(file.stem[:12], sound.astype("<i2").tobytes(), lang, names) for q, file in some for sound, lang, names in [self.wanted[q]]]
        for (q, file), got in zip(some, p.ask(questions)):
            self.pay(got)
            got.pop("id")
            self.got[q] = got                       # an error counts as this run's answer, but the next run asks again
            if "error" in got:
                self.errors_in_a_row, last = self.errors_in_a_row + 1, got["error"]
                self.tried[q] = self.tried.get(q, 0) + 1
                if self.nominal_ms is None and self.tried[q] < TRIES:
                    again.append(q)
                else:
                    self.failed += 1
                continue
            self.errors_in_a_row, self.sure = 0, self.wanted[q]
            self.write(file, got)
        if self.errors_in_a_row >= GIVE_UP_AFTER:
            if not self.lives(p):
                raise RuntimeError(f"{self.engine}: {self.errors_in_a_row} errors in a row, last: {last}")
            self.errors_in_a_row = 0
        return again

    def about(self) -> dict:
        ms = sorted(g["ms"] for g in self.got.values() if g.get("ms") is not None and "error" not in g)
        return {**{k: v for k, v in (self.hello or {}).items() if k != "ready"}, "asked now": self.asked, "from kept answers": self.reused, "failed": self.failed, "asked twice": len(self.tried),
                "usd": round(self.usd, 4), "ms on this computer (middle)": ms[len(ms) // 2] if ms else None, **({"ms counted": self.nominal_ms} if self.nominal_ms is not None else {})}
