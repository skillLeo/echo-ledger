"""Tests of names as facts: their count, and the way of a line when the call has a names list. No engine, no sound.
    MADAD_STARTER=... python3 -m unittest test_names   (from this folder)"""
import json
import os
import random
import re
import sys
import tempfile
import unittest
from itertools import combinations

import new_sentences as ns

if "common" in sys.modules:
    raise unittest.SkipTest("run it alone: another test has started the rules without a list of names")
FILE = tempfile.NamedTemporaryFile("w", suffix=".json", encoding="utf-8", delete=False)      # the rules read it once, at their start
json.dump({"names": ns.names_list()}, FILE, ensure_ascii=False)
FILE.close()
os.environ["MADAD_NAMES"] = FILE.name

import bench_score  # noqa: E402
import counting  # noqa: E402
from bench_score import by_kind, judge  # noqa: E402
from test_path import BASE, Pretend, end, kinds, tape_of  # noqa: E402
from path_full import Path  # noqa: E402
from record import read_call, score_rows  # noqa: E402

NAMED = {g: [f for f in ns.frames(g)[0] if re.search(r"\{(en:)?(name|company|place)", f[0])] for g in ns.GROUPS}


def tearDownModule():
    os.unlink(FILE.name)


def row(s, heard, clip="1", marked=()):
    words = []
    truth = s.text(pieces=words)
    return {"truth": truth, "heard": heard, "truth_facts": s.facts, "words": words, "lang": s.lang, "clip": clip, "marked": list(marked), "names": True}


def some(group, times=4):
    r = random.Random(f"names {group}")
    return [ns.new(f, ns.GROUPS[group], r) for f in NAMED[group] * times], r


def of_names(rows):
    kinds = by_kind(rows)
    return {k: sum(kinds.get(g, {}).get(k, 0) for g in ("name on the list", "name not on the list")) for k in ("said", "right", "wrong", "gone")}


class Count(unittest.TestCase):
    def test_no_spelling_belongs_to_two_names(self):
        for a, b in combinations(counting.SPELLINGS, 2):
            self.assertFalse(counting.SPELLINGS[a] & counting.SPELLINGS[b], (a, b))
            for x in counting.SPELLINGS[b]:
                self.assertFalse(counting.is_name(a, (x,)), (a, x))

    def test_every_kind_of_talk_has_names_of_both_sorts(self):
        for g in ns.GROUPS:
            self.assertGreaterEqual(len(NAMED[g]), 7, g)
            found = {(ns.NAMES[f[1]]["kind"], f[2]) for s in some(g)[0] for f in s.facts if f[0] == "name"}
            self.assertGreaterEqual(len(found), 5, g)

    def test_a_perfect_engine_gets_every_name_right_in_any_spelling(self):
        for g in ns.GROUPS:
            lines, r = some(g)
            rows = [row(s, s.text(ns.written, r=r), str(i)) for i, s in enumerate(lines)]
            said = sum(f[0] == "name" for s in lines for f in s.facts)
            bad = [(x["truth"], x["heard"], [(v.kind, v.verdict, v.text) for v in judge(x).facts]) for x in rows if any(v.verdict != "right" for v in judge(x).facts)]
            self.assertEqual(bad, [], g)
            self.assertEqual(of_names(rows), {"said": said, "right": said, "wrong": 0, "gone": 0}, g)

    def test_an_engine_that_writes_other_names_gets_none_right(self):
        for g in ns.GROUPS:
            lines, r = some(g)
            others = lambda s: [ns.other(f, lang, r) if f[0] == "name" else f for f, lang in zip(s.facts, s.said_in)]
            got = of_names(rows := [row(s, s.text(ns.written, facts=others(s), r=r), str(i)) for i, s in enumerate(lines)])
            self.assertEqual((got["right"], got["wrong"]), (0, got["said"]), g)
            self.assertEqual(bench_score.numbers(rows)["wrong price or not, no red line"], 0, "no price and no not is touched")

    def test_two_names_that_changed_places_are_two_wrong_names(self):
        for g in ns.GROUPS:
            r = random.Random(1)
            for f in [f for f in NAMED[g] if "2}" in f[0]] * 5:
                s = ns.new(f, ns.GROUPS[g], r)
                a, b = [i for i, x in enumerate(s.facts) if x[0] == "name"]
                facts = [*s.facts]
                facts[a], facts[b] = facts[b], facts[a]
                self.assertEqual(of_names([row(s, s.text(ns.written, facts=facts, r=r))])["wrong"], 2, s.text())

    def test_what_becomes_of_a_name(self):
        k, h = ["name", "khalid", "listed"], ["name", "hamad", None]
        line = {"truth": "Ask Khalid, not Hamad.", "truth_facts": [k, ["not", "not", None], h], "words": ["Khalid", "not", "Hamad"], "lang": "en", "marked": [], "names": True}
        for heard, first, second in (("Ask Khaled, not Hamad.", "right", "right"), ("Ask Kelly, not Hammad.", "wrong", "wrong"), ("Ask, not Hamad.", "lost", "right"), ("Ask collect, not Ahmad.", "wrong", "wrong"),
                                     ("Ask Hamad, not Khalid.", "wrong", "wrong")):
            got = [(v.kind, v.verdict) for v in judge({**line, "heard": heard}).facts]
            self.assertEqual(got, [("name", first), ("not", "right"), ("new name", second)], heard)
        got = judge({**line, "heard": "Ask Kelly, not Hamad.", "marked": [[4, 9]]}).facts
        self.assertEqual([v.verdict for v in got], ["marked", "right", "right"])

    def test_a_name_that_nobody_said(self):
        line = {"truth": "The meeting is on Monday.", "truth_facts": [["weekday", "monday", None]], "words": ["Monday"], "lang": "en", "marked": []}
        heard = {"heard": "The meeting with Khalid is on Monday."}
        self.assertEqual([(v.kind, v.verdict) for v in judge({**line, **heard, "names": True}).facts], [("weekday", "right"), ("name", "never said")])
        self.assertEqual([(v.kind, v.verdict) for v in judge({**line, **heard}).facts], [("weekday", "right")], "rounds without names stay as they were")

    def test_a_missing_space_is_no_mistake(self):
        line = {"truth": "خالد کو بل بھیج دیں۔", "truth_facts": [["name", "khalid", "listed"]], "words": ["خالد"], "lang": "ur", "marked": [], "names": True}
        self.assertEqual([judge({**line, "heard": x}).facts[0].verdict for x in ("خالدکو بل بھیج دیں", "حامدکو بل بھیج دیں")], ["right", "wrong"])


class Translated(unittest.TestCase):
    def test_a_name_in_a_translation(self):
        sys.path.insert(0, str(ns.HERE / "translations"))
        import facts
        k, h, c = ["name", "khalid", "listed"], ["name", "hamad", None], ["name", "bluelantern", "listed"]
        ask = lambda said, text, to="en": {x: y for x, y in facts.check(said, text, to).items() if x != "facts"}
        no = ["not", "not", None]
        self.assertEqual(ask([k, no, h], "Ask Khaled, not Hamad."), {"wrong": [], "added": []})
        self.assertEqual(ask([k, no, h], "Ask Hamad, not Khaled."), {"wrong": [k, h], "added": []})
        self.assertEqual(ask([k, no, h], "خالد سے پوچھیں، احمد سے نہیں۔", "ur"), {"wrong": [h], "added": [["name", "ahmed", "listed"]]})
        self.assertEqual(ask([k, c], "بلیو لینٹرن کے خالد سے بات ہوئی۔", "ur"), {"wrong": [], "added": []}, "a person and a company may change places")
        self.assertEqual(ask([["amount", 500, "riyal"]], "Khalid pays 500 riyals."), {"wrong": [], "added": []}, "without names among the facts nothing changes")


class TheWay(unittest.TestCase):
    TRUTH = "I spoke with Khalid today."
    FACT = {"truth_facts": [["name", "khalid", "listed"]], "words": ["Khalid"], "names": True}

    def play(self, one, two, more=(), longer=None):
        sound, items = tape_of([self.TRUTH])
        m = Path(sound, [{**i, **self.FACT} for i in items], Pretend("a", {1: one}), Pretend("b", {1: two}, longer={1: longer} if longer else None), more).run()
        rows, reds = score_rows(read_call(m), [{**i, **self.FACT} for i in items], BASE)
        return m, rows[0], reds

    def test_the_list_only_writes_the_name(self):
        m, r, reds = self.play("I spoke with Khaled today.", "I spoke with Khalled today.")
        self.assertEqual((r["heard"], r["ear1"], r["ear2"], reds), ("I spoke with Khalid today.", "I spoke with Khaled today.", "I spoke with Khalled today.", []))

    def test_two_ears_hear_two_names(self):
        """The red line comes at once, and it was needed: ear 1 had the wrong name."""
        m, r, reds = self.play("I spoke with Hamad today.", "I spoke with Khaled today.", [Pretend("c", {1: "I spoke with Khalid today."})], "I spoke with Khalid today.")
        self.assertIn("fact.checking", kinds(m))
        self.assertEqual([x["useful"] for x in reds], [True])
        self.assertEqual([v.verdict for v in judge(r).facts], ["right"], (r["heard"], end(m)["facts"]))

    def test_nobody_knows_the_name_so_a_question_stays(self):
        m, r, reds = self.play("I spoke with Hamad today.", "I spoke with Khaled today.", [Pretend("c", {1: "I spoke with Tariq today."})], "I spoke with Bilal today.")
        self.assertEqual(end(m)["state"], "ask")
        self.assertEqual([(v.verdict, v.red) for v in judge(r).facts if v.said], [("marked", True)], r["heard"])

    def test_an_ear_that_hears_no_name_there_is_an_answer_too(self):
        """Three ears hear three names, and the fourth none at all: the question stays, and the call goes on."""
        m, r, reds = self.play("I spoke with Hamad today.", "I spoke with Khaled today.", [Pretend("c", {1: "I spoke with Tariq today."})], "I spoke today.")
        self.assertEqual(end(m)["state"], "ask")
        self.assertEqual([(v.verdict, v.red) for v in judge(r).facts if v.said], [("marked", True)], r["heard"])


if __name__ == "__main__":
    unittest.main()
