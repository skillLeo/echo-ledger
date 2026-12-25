"""The way of a line through the product's own code, in place of the bench's model of it (path_full.py): the app's record (services/madad-record)
and the relay that hears a line again (services/assist-relay) of one exact commit. Only the engines pretend: they say what was kept of the real ones.

    export MADAD_WAY=$(python3 real_way.py <commit> [<commit of the shared rules>])     builds it once, prints the path of the program
    python3 round.py 4 --rules <commit> --way <commit> ...                               the same round, and the numbers of the product

With a second commit the shared rules (services/madad-core) are those: so a change of the rules can be counted before the product has it.
Every line is a call of its own, with silence before and after it. What a longer clip holds of its neighbours, ear 2 has written all the same."""
from __future__ import annotations

import json
import os
import queue
import shutil
import subprocess
import sys
import tempfile
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path as File

HERE = File(__file__).resolve().parent
RELAY, RULES = "services/assist-relay", ("services/madad-core", "web/resources/madad/data")
NEEDED = ("services", "web/resources/madad", "tools/madad-pretend-call", "docs/madad-samples", "docs/MADAD_PACK.md", "docs/MADAD_CONTRACT.md")
PROGRAM = "play_lines"
ONLY_RESULTS = 'assert_eq!(result["type"], "result", "{result}");'


def build(commit: str, rules: str | None, repo: File, keep: File) -> File:
    sha = lambda what: subprocess.run(["git", "-C", str(repo), "rev-parse", "--verify", what], check=True, capture_output=True, text=True).stdout.strip()
    way, core = sha(f"{commit}^{{commit}}"), sha(f"{rules}^{{commit}}") if rules else None
    if core and all(sha(f"{way}:{path}") == sha(f"{core}:{path}") for path in RULES):
        core = None                                      # the product has these rules already
    folder, source = keep / (way[:12] + (f"-{core[:12]}" if core else "")), HERE / "way" / f"{PROGRAM}.rs"
    if (folder / PROGRAM).exists() and (folder / source.name).exists() and (folder / source.name).read_bytes() == source.read_bytes():
        return folder / PROGRAM                          # built, and from the program as it stands today
    target = File(os.environ.get("CARGO_TARGET_DIR", File(tempfile.gettempdir()) / "madad-way-target"))
    tree = target.with_name(f"{target.name}-{folder.name}")      # it stays when somebody stops the build, and the next try goes on from there
    if not (tree / "ready").exists():
        def lay_out(of: str, path: str) -> None:
            tar = subprocess.run(["git", "-C", str(repo), "archive", of, path], capture_output=True)
            if tar.returncode == 0:                                                           # an older commit has no samples yet
                subprocess.run(["tar", "-x", "-m", "-C", tree], input=tar.stdout, check=True)  # -m: the time of today, or cargo builds nothing
        tree.mkdir(parents=True, exist_ok=True)
        for path in NEEDED:
            lay_out(way, path)
        for path in RULES if core else ():
            shutil.rmtree(tree / path)
            lay_out(core, path)
        (tree / "ready").touch()
    (tree / RELAY / "examples").mkdir(exist_ok=True)
    shutil.copyfile(source, tree / RELAY / "examples" / source.name)          # with the time of today: cargo builds only what is newer than its last build
    stage = tree / RELAY / "tests/stage/mod.rs"                              # its app knows only the messages about a line; what the relay says beside them is not ours
    text = stage.read_text(encoding="utf-8")
    if text.count(ONLY_RESULTS) != 1:
        raise SystemExit(f"the relay's stage has changed ({stage}): {ONLY_RESULTS!r} is not in it once")
    stage.write_text(text.replace(ONLY_RESULTS, 'if result["type"] != "result" { return; }'), encoding="utf-8")
    quick = {"CARGO_PROFILE_DEV_OPT_LEVEL": "0", "CARGO_PROFILE_DEV_DEBUG": "0", "CARGO_INCREMENTAL": "0", **os.environ}
    subprocess.run([os.environ.get("CARGO", "cargo"), "build", "--quiet", "--example", PROGRAM, "--manifest-path", str(tree / RELAY / "Cargo.toml"), "--target-dir", str(target)], check=True, env=quick)
    folder.mkdir(parents=True, exist_ok=True)
    shutil.copy2(target / "debug/examples" / PROGRAM, folder / PROGRAM)
    shutil.copyfile(tree / RELAY / "examples" / source.name, folder / source.name)
    shutil.rmtree(tree)
    return folder / PROGRAM


class Player:
    """The program. It answers one line after the other."""

    def __init__(self, program: str):
        self.p = subprocess.Popen([program], stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, text=True, encoding="utf-8", bufsize=1)

    def raw(self, line: str) -> str:
        self.p.stdin.write(line + "\n")
        self.p.stdin.flush()
        got = self.p.stdout.readline()
        if not got:
            raise RuntimeError("the product's own code stopped")
        return got

    def close(self) -> None:
        self.p.stdin.close()
        self.p.wait(10)
        self.p.stdout.close()


class Players:
    """Some of them side by side, because every line is a call of its own. What a line gave once it gives again without a new call."""

    def __init__(self, program: str, many: int):
        self.all, self.free, self.told = [Player(program) for _ in range(many)], queue.SimpleQueue(), {}
        for player in self.all:
            self.free.put(player)

    def play(self, line: dict) -> dict:
        text = json.dumps(line, ensure_ascii=False)
        if text not in self.told:
            player = self.free.get()
            try:
                self.told[text] = player.raw(text)
            finally:
                self.free.put(player)
        got = json.loads(self.told[text])
        if "panic" in got:
            raise RuntimeError("the product's own code broke down at a line of the round")          # never the line itself: it may be a locked one
        return got

    def close(self) -> None:
        for player in self.all:
            player.close()


def answer(got: dict) -> dict:
    return {"ms": int(got["ms"])} if "error" in got else {"text": got.get("text", ""), "ms": int(got["ms"])}


def on_the_tape(messages: list[dict], n: int, item: dict, start_ms: int, heard: list) -> list[dict]:
    """What the record said of its only line, as line `n` of the tape, with what each ear had written (only for the count, as in path_full.py)."""
    text = json.dumps([m for m in messages if m["data"].get("line") or m["type"] == "line.gone"], ensure_ascii=False)
    shift, out = item["start_ms"] - start_ms, json.loads(text.replace('"them-1"', f'"them-{n}"').replace('"them-1/', f'"them-{n}/'))
    for m in out:
        m["at_ms"] += shift
        if line := m["data"].get("line"):
            line["as heard"] = heard
            line["start_ms"] += shift
            if "end_ms" in line:
                line["end_ms"] = item["end_ms"]
    return out


if __name__ == "__main__":
    if len(sys.argv) not in (2, 3):
        sys.exit(__doc__)
    from common import WORK
    print(build(sys.argv[1], sys.argv[2] if len(sys.argv) == 3 else None, HERE.parents[1], WORK / "way"))
else:
    from ears import Wanted
    from path_full import FINAL_MS, Path

    class RealWay(Path):
        players: Players | None = None
        SIDE_BY_SIDE = int(os.environ.get("MADAD_PLAYERS", 3))

        def names(self) -> list[dict]:
            file = os.environ.get("MADAD_NAMES")
            return json.loads(File(file).read_text(encoding="utf-8"))["names"] if file else []

        def run(self) -> list[dict]:
            RealWay.players = RealWay.players or Players(os.environ["MADAD_WAY"], self.SIDE_BY_SIDE)
            names, all_of_them = self.names(), []
            self.state("live")
            self.count["lines"] += len(self.lines)
            with ThreadPoolExecutor(self.SIDE_BY_SIDE) as pool:
                for line, played in [(line, pool.submit(self.one, n, line, names)) for n, line in enumerate(self.lines, 1)]:
                    try:
                        all_of_them += played.result()
                    except Wanted:
                        self.open.add(line)
                    except BaseException:
                        pool.shutdown(cancel_futures=True)
                        raise
            all_of_them.sort(key=lambda m: m["at_ms"])
            self.out += [{**m, "seq": k} for k, m in enumerate(all_of_them, len(self.out) + 1)]
            self.now = max(len(self.sound) // 16, max((m["at_ms"] for m in all_of_them), default=0))
            self.state("ended")
            return self.out

        def one(self, n: int, line, names: list[dict]) -> list[dict]:
            both, wanted = [], None                          # one pass asks both ears
            for ear in (self.ear1, *self.row[:1]):
                try:
                    both.append(self.hear(ear, line))
                except Wanted as w:
                    wanted = w
            if wanted:
                raise wanted
            first = both[0]
            if not first.get("text", "").strip():
                self.count["no words from ear 1"] += 1
                return []
            item = line.item
            words = [{"text": w["text"], "conf": w["conf"]} for w in first.get("words") or []]
            ask = {"lang": item["lang"], "ms": item["end_ms"] - item["start_ms"], "names": names, "ear2": answer(both[1]) if len(both) > 1 else {}, "longer": {},
                   "ear1": {"text": first["text"].strip(), "words": words, "ms": int(first["ms"]) if getattr(self.ear1, "live", False) else FINAL_MS}}
            got = RealWay.players.play(ask)
            if len(got["asked"]) > 1 and len(both) > 1:
                got = RealWay.players.play({**ask, "longer": answer(self.hear(self.row[0], line, longer=True))})
            return on_the_tape(got["messages"], n, item, got["start_ms"], [b.get("text", "").strip() for b in both])
