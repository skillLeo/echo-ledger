"""Tests of the bench itself:  MADAD_STARTER=... python3 -m unittest test_bench   (from this folder)"""
import json
import os
import tempfile
import unittest
from pathlib import Path

import bench_score
from bench import middle
from common import RULES, finished, facts_of, sentences
from compare import compare


def row(truth, heard, lang="en", clip="R1", facts=None, condition="clean", set_="reading"):
    return {"engine": "x", "lang": lang, "clip": clip, "set": set_, "condition": condition, "family": "f", "voice": "v", "truth": truth,
            "truth_facts": facts if facts is not None else facts_of(truth, lang), "heard": heard, "marked": [], "proc_ms": 5}


class Bench(unittest.TestCase):
    @unittest.skipIf(RULES, "the shipped rules have a longer table of their own, and their own test for it")
    def test_reader_agrees_with_every_hand_written_truth(self):
        self.assertEqual([r["id"] for r in sentences() if facts_of(r["text"], r["lang"]) != r["facts"]], [])

    def test_ids_are_unique_and_pairs_come_in_twos(self):
        ids = [r["id"] for r in sentences()]
        self.assertEqual(len(ids), len(set(ids)))
        pairs = {i for i in ids if i.startswith("P-")}
        self.assertEqual({i for i in pairs if i[:-1] + ("b" if i[-1] == "a" else "a") not in pairs}, set())

    def test_the_line_of_1_in_100(self):
        """The exact limits: 299 facts without a mistake, 473 with one, 628 with two, 773 with three, 913 with four."""
        for bad, n in enumerate((299, 473, 628, 773, 913)):
            self.assertEqual(bench_score.one_in_100(bad, n), "inside 1 in 100")
            self.assertEqual(bench_score.one_in_100(bad, n - 1), f"not proven ({bad} of {n - 1})")
        self.assertEqual(bench_score.one_in_100(5, 80), "outside 1 in 100 (5 of 80)")
        self.assertEqual(bench_score.one_in_100(1, 80), "not proven (1 of 80)")
        self.assertEqual(bench_score.one_in_100(0, 0), "not proven (0 of 0)")
        self.assertEqual(bench_score.one_in_100(0, 408, 102), "not proven (0 of 408, 102 different facts)")       # four voices, 102 facts

    def test_every_percentage_has_its_range(self):
        self.assertEqual(bench_score.share(76, 80), {"%": 95.0, "from": 87.7, "to": 98.6, "good": 76, "of": 80})
        self.assertEqual(bench_score.share(80, 80)["from"], 95.5)
        self.assertEqual(bench_score.share(396, 408, 102)["from"], 91.6)
        self.assertIsNone(bench_score.share(0, 0))

    def test_languages_and_sounds_are_never_mixed(self):
        rows = [row("ten days", "ten days"), row("ten days", "two days", condition="phone"), row("دو ہفتے", "نو ہفتے", "ur")]
        got = {(t["lang"], t["condition"]): t["wrong"] for t in bench_score.table(rows, ("lang", "engine", "condition"))}
        self.assertEqual(got, {("en", "clean"): 0, ("en", "phone"): 1, ("ur", "clean"): 1})

    def test_the_partner_number_is_counted_as_a_swap(self):
        a = row("fifteen percent now", "fifty percent now", clip="P-en-03a", set_="pairs")
        b = row("fifty percent now", "fifty percent now", clip="P-en-03b", set_="pairs")
        self.assertEqual({k: v for k, v in bench_score.pairs_swaps([a, b])[0].items() if k in ("clips", "right", "partner's number")},
                         {"clips": 2, "right": 1, "partner's number": 1})

    def test_a_truth_the_reader_misreads_is_listed(self):
        with tempfile.TemporaryDirectory() as d:
            p = Path(d) / "rows.jsonl"
            p.write_text(json.dumps(row("ten days", "ten days", clip="R9", facts=[["duration", 11, "day"]])) + "\n", encoding="utf-8")
            self.assertIn("(they are counted from the hand-written ones): 1 ['R9']", bench_score.main([str(p)]))

    def test_two_runs_are_the_same_within_one_point(self):
        words = lambda x: {"words right %": {"%": x}}
        t = lambda **more: [{"lang": "ur", "engine": "x", "condition": "clean", "lines": 200, "key facts said": 200, **words(90.0), "right": 190, "lost": 5, "wrong": 5, "never said": 0, **more}]
        self.assertEqual(compare(t(), t()), (0.0, []))
        self.assertEqual(compare(t(), t(right=188, wrong=7))[0], 1.0)
        self.assertGreater(compare(t(), t(right=187, wrong=8))[0], 1.0)
        self.assertGreater(compare(t(), t(**words(88.9)))[0], 1.0)
        self.assertEqual(compare(t(), t(lines=199))[0], 100.0)                       # fewer lines is another test, not the same result
        self.assertEqual(compare(t(), t() + t(lang="en"))[0], 100.0)

    def test_a_run_that_was_stopped_says_so(self):
        rows = [row("ten days", "ten days", clip="R1"), row("two weeks", "two weeks", clip="R2"), row("ten days", "ten days", clip="R1", condition="phone")]
        self.assertEqual(bench_score.unfinished(rows), ["en, x, phone: only 1 of 2 clips are heard"])

    def test_middle_and_95_of_100(self):
        self.assertEqual([middle(list(range(1, 101)), s) for s in (0.5, 0.95, 1.0)], [50, 95, 100])
        self.assertEqual([middle([7]), middle([None, 3, 1]), middle([])], [7, 1, None])

    def test_a_stopped_run_leaves_no_half_clip(self):
        with tempfile.TemporaryDirectory() as d:
            dst = Path(d) / "a" / "clip.wav"
            with self.assertRaises(RuntimeError):
                with finished(dst) as tmp:
                    tmp.write_bytes(b"half")
                    raise RuntimeError("stopped")
            self.assertEqual(os.listdir(dst.parent), [])
            with finished(dst) as tmp:
                tmp.write_bytes(b"whole")
            self.assertEqual(os.listdir(dst.parent), ["clip.wav"])


if __name__ == "__main__":
    unittest.main()
