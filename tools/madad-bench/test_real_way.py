"""Tests of the way through the product's own code, with a pretend product and pretend ears: no cargo, no engine.
    MADAD_STARTER=... python3 -m unittest test_real_way   (from this folder)"""
import os
import shutil
import subprocess
import sys
import tempfile
import unittest
import unittest.mock
from pathlib import Path as File

import real_way
from ears import Wanted
from real_way import Players, RealWay
from record import read_call, score_rows
from test_path import BASE, Pretend, tape_of

PRODUCT = """#!{python}
import json, sys
for text in sys.stdin:
    x = json.loads(text)
    if "break" in x["ear1"]["text"]:
        print(json.dumps({{"panic": "at " + x["ear1"]["text"]}}), flush=True)
        continue
    wants, words = "doubt" in x["ear1"]["text"], x["longer"].get("text") or x["ear1"]["text"]
    line = {{"id": "them-1", "side": "them", "start_ms": 500, "lang": x["lang"], "said": [], "facts": []}}
    say = lambda kind, at, **more: {{"type": kind, "at_ms": at, "data": {{"line": {{**line, "shown": {{"text": words, "lang": x["lang"], "ear": 1}}, **more}}}}}}
    print(json.dumps({{"messages": [say("line.live", 900, rev=1, state="live"), say("line.final", 1700, rev=2, state="final", end_ms=1500), say("line.settled", 2100, rev=3, state="clear", end_ms=1500, ears=2)],
                      "start_ms": 500, "end_ms": 1500, "asked": [["mai", 1000]] + [["mai", 4000]] * wants, "names": len(x["names"])}}), flush=True)
"""


class NotYet(Pretend):
    """An engine whose answer is not kept yet: the bench collects the question and asks later."""
    def hear(self, *a, **k):
        super().hear(*a, **k)
        raise Wanted


class TheRealWay(unittest.TestCase):
    def setUp(self):
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.folder = File(folder.name)
        program = self.folder / "product"
        program.write_text(PRODUCT.format(python=sys.executable), encoding="utf-8")
        program.chmod(0o700)
        RealWay.players = Players(str(program), 2)
        self.addCleanup(lambda: (RealWay.players.close(), setattr(RealWay, "players", None)))

    def test_each_line_is_a_call_of_its_own_and_comes_back_on_its_place(self):
        says = {1: "the price is 9,000 riyals", 2: "we meet on Sunday"}
        sound, items = tape_of(list(says.values()))
        way = RealWay(sound, items, Pretend("a", says), Pretend("b", says))
        messages = way.run()
        self.assertEqual((way.count["lines"], bool(way.open), [m["seq"] for m in messages]), (2, False, list(range(1, len(messages) + 1))))
        lines = read_call(messages).lines
        self.assertEqual({k: (v.rec["shown"]["text"], v.rec["start_ms"], v.rec["end_ms"]) for k, v in lines.items()},
                         {f"them-{n}": (says[n], items[n - 1]["start_ms"], items[n - 1]["end_ms"]) for n in (1, 2)})
        settled = [m["at_ms"] - items[n]["end_ms"] for n, m in enumerate(m for m in messages if m["type"] == "line.settled")]
        self.assertEqual(settled, [600, 600])                                                              # 2,100 of a line that ended at 1,500, wherever it stands
        self.assertEqual({r["heard"] for r in score_rows(read_call(messages), items, BASE)[0]}, set(says.values()))

    def test_one_pass_asks_both_ears(self):
        sound, items = tape_of(["the price is 9,000 riyals"])
        one, two = NotYet("a", {}), NotYet("b", {})
        way = RealWay(sound, items, one, two)
        way.run()
        self.assertEqual((one.calls, two.calls, len(way.open)), (1, 1, 1))

    def test_the_longer_clip_is_heard_only_when_the_product_asks_for_it(self):
        sound, items = tape_of(["the price is 9,000 riyals"] * 2)
        two = Pretend("b", {1: "x", 2: "x"}, longer={1: "never asked", 2: "the longer clip"})
        m = RealWay(sound, items, Pretend("a", {1: "clear", 2: "a doubt"}), two).run()
        self.assertEqual(([v.rec["shown"]["text"] for v in read_call(m).lines.values()], two.calls), (["clear", "the longer clip"], 3))

    def test_nothing_heard_is_no_line(self):
        sound, items = tape_of(["the price is 9,000 riyals"])
        way = RealWay(sound, items, Pretend("a", {1: " "}), Pretend("b", {1: "x"}))
        self.assertEqual(([m["type"] for m in way.run()], way.count["no words from ear 1"]), (["call.state", "call.state"], 1))

    def test_an_error_never_repeats_what_was_said(self):
        sound, items = tape_of(["the price is 9,000 riyals"])
        with self.assertRaises(RuntimeError) as e:
            RealWay(sound, items, Pretend("a", {1: "break at 9,000"}), Pretend("b", {1: "x"})).run()
        self.assertNotIn("9,000", str(e.exception))

    def test_the_same_rules_need_no_second_program(self):
        git = lambda *a: subprocess.run(["git", "-C", str(self.folder / "repo"), "-c", "user.name=t", "-c", "user.email=t@t", *a], check=True, capture_output=True, text=True).stdout.strip()
        (self.folder / "repo").mkdir()
        git("init", "-q")
        shas = []
        for file, text in (("services/madad-core/a.rs", "1"), ("services/assist-relay/b.rs", "1"), ("services/madad-core/a.rs", "2")):
            for path in (*real_way.RULES, "services/assist-relay"):
                (self.folder / "repo" / path).mkdir(parents=True, exist_ok=True)
                (self.folder / "repo" / path / "always").write_text("x")
            (self.folder / "repo" / file).write_text(text)
            git("add", "."), git("commit", "-q", "-m", "x")
            shas.append(git("rev-parse", "HEAD"))
        first, same, other = shas
        plain, mixed = f"{same[:12]}", f"{same[:12]}-{other[:12]}"
        for name in (plain, mixed):
            (self.folder / "way" / name).mkdir(parents=True)
            (self.folder / "way" / name / real_way.PROGRAM).write_text("")                                  # built before
            shutil.copyfile(real_way.HERE / "way/play_lines.rs", self.folder / "way" / name / "play_lines.rs")
        for rules, folder in ((None, plain), (first, plain), (same, plain), (other, mixed)):
            self.assertEqual(real_way.build(same, rules, self.folder / "repo", self.folder / "way").parent.name, folder)

    def test_a_program_that_has_changed_is_built_again(self):
        stage, cargo = self.folder / "repo/services/assist-relay/tests/stage/mod.rs", self.folder / "cargo"
        stage.parent.mkdir(parents=True)
        stage.write_text(f"a\n{real_way.ONLY_RESULTS}\nb\n")
        git = lambda *a: subprocess.run(["git", "-C", str(self.folder / "repo"), "-c", "user.name=t", "-c", "user.email=t@t", *a], check=True, capture_output=True)
        git("init", "-q"), git("add", "."), git("commit", "-q", "-m", "x")
        # a pretend compiler: the program is what the example and the stage say
        cargo.write_text('#!/bin/sh\nfor last; do :; done\nmkdir -p "$last/debug/examples"\nhere=$(dirname "$6")\ncat "$here/examples/play_lines.rs" "$here/tests/stage/mod.rs" > "$last/debug/examples/play_lines"\n')
        cargo.chmod(0o755)
        with unittest.mock.patch.dict(os.environ, {"CARGO": str(cargo), "CARGO_TARGET_DIR": str(self.folder / "target")}):
            built = real_way.build("HEAD", None, self.folder / "repo", self.folder / "way")
            first = built.read_text(encoding="utf-8")
            self.assertIn('if result["type"] != "result" { return; }', first)
            self.assertNotIn(real_way.ONLY_RESULTS, first)
            built.write_text("an older one")
            self.assertEqual(real_way.build("HEAD", None, self.folder / "repo", self.folder / "way").read_text(encoding="utf-8"), "an older one")       # nothing has changed
            (built.parent / "play_lines.rs").write_text("other lines")
            self.assertEqual(real_way.build("HEAD", None, self.folder / "repo", self.folder / "way").read_text(encoding="utf-8"), first)

    def test_players_side_by_side_change_nothing(self):
        sound, items = tape_of([f"the price is {n},000 riyals" for n in range(1, 10)])
        ears = lambda: (Pretend("a", {n: f"line {n}" for n in range(1, 10)}), Pretend("b", {n: "x" for n in range(1, 10)}))
        some = RealWay(sound, items, *ears()).run()
        with unittest.mock.patch.object(RealWay, "SIDE_BY_SIDE", 1):
            self.assertEqual(some, RealWay(sound, items, *ears()).run())


if __name__ == "__main__":
    unittest.main()
