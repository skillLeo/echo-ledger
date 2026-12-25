"""The shared rules as the app ships them: the Rust crate services/madad-core of one exact commit, in place of its Python reference.

    export MADAD_RULES=$(python3 rules.py <commit>)     builds it once, prints the path of the program
    python3 bench.py ...                                 now reads, compares and settles with exactly these rules

The program is the crate's own example `dump`: one JSON object in, one answer out. read, compare, answer, said_numbers, wrong_script and
settle are taken over. Listen again stays in Python: both follow one table (data/listen_again.json) and gave the same answers to all inputs."""
from __future__ import annotations

import atexit
import functools
import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
import threading
from pathlib import Path

CRATE = "services/madad-core"
LOOP = 'writeln!(out, "{}", json!({ "i": i, "out": got }))?;'
LIST = "serde_json::from_str(NAMES)"             # the program knows one names list, the one its tests use. The bench gives it the list of the call
OWN = '{ let text = match std::env::var("MADAD_NAMES") { Ok(p) => std::fs::read_to_string(&p).map_err(|e| format!("{p}: {e}"))?, Err(_) => NAMES.to_string() }; serde_json::from_str(&text) }'


def holds(program: Path, repo: Path, sha: str) -> bool:
    """Are the tables of this commit really inside the program? cargo goes by the time of a file, and the files of an older commit are older than
    what it built last: once it took the new tables for the old rules, and both looked equally good."""
    git = lambda *args: subprocess.run(["git", "-C", str(repo), *args], check=True, capture_output=True).stdout
    source = b"".join(git("show", f"{sha}:{x}").split(b"#[cfg(test)]")[0] for x in git("ls-tree", "-r", "--name-only", sha, f"{CRATE}/src").decode().split())
    tables, inside = set(re.findall(rb'include_str!\("\.\./data/([\w.]+)"\)', source)), program.read_bytes()
    return bool(tables) and all(git("show", f"{sha}:{CRATE}/data/{t.decode()}") in inside for t in tables)


def build(commit: str, repo: Path, keep: Path) -> Path:
    sha = subprocess.run(["git", "-C", str(repo), "rev-parse", "--verify", f"{commit}^{{commit}}"], check=True, capture_output=True, text=True).stdout.strip()
    program = keep / sha[:12] / "dump-names"
    if program.exists():
        if not holds(program, repo, sha):
            raise SystemExit(f"{program} does not hold the tables of {sha[:12]}: take it away and build it again")
        return program
    with tempfile.TemporaryDirectory() as t:
        tar = subprocess.run(["git", "-C", str(repo), "archive", sha, CRATE], check=True, capture_output=True).stdout
        subprocess.run(["tar", "-x", "-m", "-C", t], input=tar, check=True)          # -m: the time of today, or cargo builds nothing
        source = Path(t) / CRATE / "examples/dump.rs"
        text = source.read_text(encoding="utf-8")
        if "out.flush()?;" not in text:                  # older versions answer only when the input ends
            if text.count(LOOP) != 1:
                raise SystemExit(f"{source.name} looks different: it must answer line by line")
            text = text.replace(LOOP, LOOP + "\n        out.flush()?;")
        if text.count(LIST) != 1:
            raise SystemExit(f"{source.name} looks different: it must take the names list of the call")
        source.write_text(text.replace(LIST, OWN), encoding="utf-8")
        target = Path(os.environ.get("CARGO_TARGET_DIR", Path(tempfile.gettempdir()) / "madad-rules-target"))
        subprocess.run([os.environ.get("CARGO", "cargo"), "build", "--quiet", "--release", "--example", "dump", "--manifest-path", str(Path(t) / CRATE / "Cargo.toml"), "--target-dir", str(target)], check=True)
        program.parent.mkdir(parents=True, exist_ok=True)
        if not holds(target / "release/examples/dump", repo, sha):
            raise SystemExit(f"the program that was built does not hold the tables of {sha[:12]}")
        shutil.copy2(target / "release/examples/dump", program)
    return program


class Rules:
    def __init__(self, program: str):
        self.program, self.lock, self.n = Path(program), threading.Lock(), 0
        self.p = subprocess.Popen([program], stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True, encoding="utf-8", bufsize=1)
        atexit.register(self.close)

    def close(self) -> None:
        if self.p.poll() is None:
            self.p.stdin.close()
            self.p.wait(10)
            self.p.stdout.close()

    @functools.lru_cache(maxsize=100_000)
    def raw(self, question: str) -> str:
        with self.lock:
            self.p.stdin.write(question + "\n")
            self.p.stdin.flush()
            line = self.p.stdout.readline()
        if not line:
            raise RuntimeError(f"the rules stopped at: {question}")
        return line

    def ask(self, op: str, **more):
        question = json.dumps({"op": op, **more}, ensure_ascii=False)
        got = json.loads(self.raw(question))["out"]
        if isinstance(got, dict) and "panic" in got:
            raise RuntimeError(f"the rules broke down ({got['panic']}) at: {question}")
        return got


class Names:
    """The names list of the call as the program holds it: it read the file of MADAD_NAMES at its start."""

    def __init__(self, r: Rules):
        self.write = lambda text, lang: r.ask("names_write", text=text, lang=lang)


def take_over(program: str) -> Rules:
    """Puts the program's answers in the place of the Python functions. Call it before anything else imports them."""
    import key_facts
    r = Rules(program)
    fact = lambda f: f and key_facts.Fact(f[0], f[1], f[2], f[5], f[3], f[4], [tuple(a) for a in f[6]], f[7], f[8])
    doubt = lambda d: d and key_facts.Doubt(d[0], fact(d[1]), fact(d[2]), d[3])
    guess = key_facts.guess_lang
    key_facts.reference = key_facts.read             # the count asks both: a mistake of the rules under test must not hide in it
    key_facts.read = lambda text, lang=None: [fact(f) for f in r.ask("read", text=text, lang=lang or guess(text))]
    key_facts.compare = lambda first, second, lang=None, second_lang=None: [doubt(d) for d in r.ask("compare", first=first, second=second, lang=lang, second_lang=second_lang)]
    key_facts.answer = lambda text, lang=None: r.ask("answer", text=text, lang=lang or guess(text))
    key_facts.said_numbers = lambda text, lang=None: set(r.ask("said_numbers", text=text, lang=lang or guess(text)))
    key_facts.wrong_script = lambda text, lang: r.ask("wrong_script", text=text, lang=lang)

    import settle

    def settled(ear1, ear2, lang, confidence=None, show_from=None, names=None):
        if show_from:
            raise NotImplementedError("the bench settles with the shipped start values")
        s = r.ask("settle", ear1=ear1, ear2=ear2, lang=lang, confidence=confidence or {}, **({"names": True} if names else {}))
        return settle.Settled(s["shown"], s["came_from"], [doubt(d) for d in s["doubts"]], doubt(s["word"]), [fact(f) for f in s["quiet"]], [fact(f) for f in s["clear"]], s["note"])
    settle.settle = settled
    return r


if __name__ == "__main__":
    if len(sys.argv) != 2:
        sys.exit(__doc__)
    from common import WORK
    print(build(sys.argv[1], Path(__file__).resolve().parents[2], WORK / "rules"))
