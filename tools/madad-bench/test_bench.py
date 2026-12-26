"""Tests of the bench itself:  MADAD_STARTER=... python3 -m unittest test_bench   (from this folder)"""
import io
import json
import os
import sys
import tempfile
import unittest
from pathlib import Path
from unittest import mock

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


class Voices(unittest.TestCase):
    """What a voice says is what we wrote down. Once ffmpeg read from the list of orders on the voice's own input and ate letters out of it."""

    VOICE = ("import sys,json,hashlib\n"
             "for l in sys.stdin:\n q=json.loads(l); t=q['text']%s\n open(q['out'],'w').write(t)\n"
             " print(json.dumps({'id':q['id'],'said':hashlib.sha256(t.encode()).hexdigest()[:12]}))\n%s")

    def orders(self, folder: str) -> list[dict]:
        return [{"id": f"x{i}", "text": f"Total {i} riyals", "out": f"{folder}/x{i}.wav"} for i in range(3)]

    def test_a_voice_that_says_what_is_written(self):
        from round_sound import speak
        with tempfile.TemporaryDirectory() as d:
            speak([sys.executable, "-c", self.VOICE % ("", "")], self.orders(d))
            self.assertEqual(sorted(os.listdir(d)), ["x0.wav", "x1.wav", "x2.wav"])

    def test_a_clip_with_other_words_is_taken_away_and_said(self):
        from round_sound import speak
        with tempfile.TemporaryDirectory() as d:
            with self.assertRaisesRegex(RuntimeError, "1 of 3 not spoken as written"):
                speak([sys.executable, "-c", self.VOICE % ("[:5] if q['id'] == 'x1' else q['text']", "")], self.orders(d))
            self.assertEqual(sorted(os.listdir(d)), ["x0.wav", "x2.wav"])

    def test_a_voice_that_stops_keeps_only_what_it_said(self):
        from round_sound import speak
        with tempfile.TemporaryDirectory() as d:
            with self.assertRaisesRegex(RuntimeError, "2 of 3 not spoken as written"):
                speak([sys.executable, "-c", self.VOICE % ("", " sys.stdout.flush(); sys.exit(1)\n")], self.orders(d))
            self.assertEqual(os.listdir(d), ["x0.wav"])

    def test_no_helper_program_reads_our_input(self):
        for path in Path(__file__).parent.rglob("*.py"):
            for n, line in enumerate(path.read_text(encoding="utf-8").splitlines(), 1):
                if '["ffmpeg", "-y"' in line and path.name != Path(__file__).name:
                    self.assertIn("stdin=subprocess.DEVNULL", line, f"{path.name}:{n}")


class Programs(unittest.TestCase):
    """The rules of an older commit were once built with the tables of a newer one, and the two looked equally good."""

    def test_a_program_with_the_tables_of_another_commit_is_found(self):
        import subprocess
        import rules
        with tempfile.TemporaryDirectory() as d:
            repo, sha = Path(d) / "repo", {}
            for folder in ("src", "data"):
                (repo / rules.CRATE / folder).mkdir(parents=True)
            git = lambda *a: subprocess.run(["git", "-C", str(repo), "-c", "user.name=t", "-c", "user.email=t@t", *a], check=True, capture_output=True, text=True).stdout.strip()
            git("init", "-q")
            (repo / rules.CRATE / "src/data.rs").write_text('pub const A: &str = include_str!("../data/words.json");\n#[cfg(test)]\nmod t { const B: &str = include_str!("../data/cases.json"); }\n')
            for name in ("old", "new"):
                (repo / rules.CRATE / "data/words.json").write_text(f'{{"riyal": "{name}"}}')
                (repo / rules.CRATE / "data/cases.json").write_text(name)
                git("add", "-A")
                git("commit", "-q", "-m", name)
                sha[name] = git("rev-parse", "HEAD")
                (Path(d) / name).write_bytes(b"\x00code" + (repo / rules.CRATE / "data/words.json").read_bytes() + b"\x00")
            self.assertEqual([rules.holds(Path(d) / program, repo, sha[commit]) for program in ("old", "new") for commit in ("old", "new")], [True, False, False, True])

    def test_a_new_sentence_never_has_the_same_value_twice(self):
        """"On Thursday, no, sorry, on Thursday" corrects nothing, and "it was 5,000, now it is 5,000" is no new price."""
        import random
        import new_sentences as ns
        for lang, frame in (("en", "[No|not], sorry, on {weekday}, [not|not] on {weekday}."), ("en", "It was {amount}, now it is {amount}."), ("ar", "غيّر لي الحجز من {date} إلى {date}.")):
            for k in range(300):
                values = [f for f in ns.new((frame, "", ""), lang, random.Random(k)).facts if f[0] != "not"]
                self.assertEqual(len(values), 2)
                self.assertNotEqual(*values)

    def test_wording_that_waits_for_a_later_round_is_not_used(self):
        import random
        import new_sentences as ns
        with tempfile.TemporaryDirectory() as d, mock.patch.object(ns, "HERE", Path(d)):
            (Path(d) / "frames").mkdir()
            (Path(d) / "frames/en.txt").write_text("It costs {amount}.\n# round 5\nI pay {amount}.\n# round 6\nGive me {amount}.\n# ordinary\nHello.\n# round 6\nBye.\n", encoding="utf-8")
            self.assertEqual([[f[0] for f in part] for part in ns.frames("en", until=5)], [["It costs {amount}.", "I pay {amount}."], ["Hello."]])
            self.assertEqual([[f[0] for f in part] for part in ns.frames("en", since=5, until=5)], [["I pay {amount}."], []])
            with self.assertRaises(SystemExit):                 # and says so when there is none yet
                ns.draw("en", 1, random.Random(1), set(), since=7, until=7)

    def test_a_part_of_a_round_is_a_look_and_not_another_round(self):
        import argparse
        import round as rounds
        with tempfile.TemporaryDirectory() as d:
            runs, first, later = Path(d), "a" * 12, "b" * 12

            def heard(name, when):
                (runs / name).mkdir()
                for file in ("rows.jsonl", "round.json"):
                    (runs / name / file).write_text("{}")
                os.utime(runs / name / "rows.jsonl", (when, when))
            self.assertFalse(rounds.heard_before(runs, 4, first))
            heard(f"part-004-{first[:9]}-1231-2350", 1000)
            heard(f"part-004-{later[:9]}-0101-0010", 2000)
            self.assertFalse(rounds.heard_before(runs, 4, first))            # the same rules go on hearing the same round
            self.assertTrue(rounds.heard_before(runs, 4, later))             # these may have been made for the mistakes of the first look
            self.assertFalse(rounds.heard_before(runs, 5, later))
            heard(f"round-004-{first[:9]}-0101-0020", 3000)
            self.assertTrue(rounds.heard_before(runs, 4, first))
        a = argparse.Namespace(number=4, ear1="A", ear2="B", others="", sound="clean", fresh=False, talks=["ar", "ur"], usd=1.0)
        self.assertEqual(rounds.command(a, Path("x"))[-2:], ["--voices", "ar,ur"])
        a.talks = []
        self.assertNotIn("--voices", rounds.command(a, Path("x")))

    def test_what_the_list_of_engines_may_be_told(self):
        """An engine of a vendor must never look like one on this computer: then a real call would go out."""
        import ears
        with tempfile.TemporaryDirectory() as d, mock.patch.object(ears, "WORK", Path(d)), mock.patch.dict(os.environ, {"MADAD_CLIP": "/x/madad-clip"}):
            say = lambda x: (Path(d) / "ears.json").write_text(json.dumps(x))
            free = ears.known()
            self.assertEqual((free["soniox-live"]["live"], free["mai-2"]["live"], free["mai-2"]["mixed"]), (True, False, True))
            self.assertEqual([n for n, s in free.items() if s.get(ears.MADE_UP)], ["soniox-live-v5", "mai-2.5", "sada", "munsit", "munsit-en-ar"])
            self.assertEqual([n for n, s in free.items() if "nominal_ms" in s], ["whisper-large-v3-mlx"])
            say({"whisper-large-v3-mlx": {"cmd": ["far-away"]}, "mai-2": {"more": ["--region", "eastus"], "company": "Microsoft"}, "sada": {"company": "EchoNova"}, "nobody": {"company": "x"}})
            got = ears.known()
            self.assertEqual(got["whisper-large-v3-mlx"], {"cmd": ["far-away"]})                                # another engine takes nothing over
            self.assertEqual((got["mai-2"]["cmd"][-2:], got["mai-2"]["company"], got["sada"][ears.MADE_UP], "nobody" in got), (["--region", "eastus"], "Microsoft", True, False))
            say({"mai-2": {"more": ["--region", "eastus", "--opted-out", "--timeout-ms", "9000"]}, "soniox-live": {"more": ["--usd-an-hour", "0.12"]}})
            self.assertEqual(ears.known()["mai-2"]["cmd"][-5:], ["--region", "eastus", "--opted-out", "--timeout-ms", "9000"])
            more = lambda *x: {"mai-2": {"more": list(x)}}
            another = [more("--engine", "sada"), more("--model", "MAI-Transcribe-2.5"), more("--region", "--engine"), more("--engine=sada"), more("--opted-out", "sada"), more("--region"),
                       more(3), {"mai-2": {"more": "--opted-out"}}, {"soniox-live": {"more": ["--url", "ws://example.com"]}}]      # a name must not stand for another engine or place
            for wrong in ({"mai-2": {"nominal_ms": 500}}, {"sada": {ears.MADE_UP: False}}, {"soniox-live": {"cmd": ["x"], "nominal_ms": 500}}, *another):
                say(wrong)
                with self.assertRaises(SystemExit, msg=str(wrong)):
                    ears.known()
        with mock.patch.dict(os.environ):
            os.environ.pop("MADAD_CLIP", None)
            self.assertEqual([n for n in ears.of_vendors()], ["soniox-live", "soniox-live-names", "soniox-live-v5", *(f"soniox-live-{n}into-{x}" for x in ("en", "ar", "ur") for n in ("", "names-"))])                  # the others need the drivers' command
            self.assertEqual(ears.made_up_only(), {"soniox-live-v5", "mai-2.5", "sada", "munsit", "munsit-en-ar", "sada, live", "munsit, live"})
            with tempfile.TemporaryDirectory() as d, mock.patch.object(ears, "WORK", Path(d)):
                for name in ("sada", "mai-2", "deepgram"):                                                      # and a name of the list stays taken without it
                    (Path(d) / "ears.json").write_text(json.dumps({name: {"cmd": ["x"], "nominal_ms": 500}}))
                    with self.assertRaises(SystemExit, msg=name):
                        ears.known()

    def test_what_the_times_of_a_run_are_worth(self):
        import bench
        import round as rounds
        engines = {"near": {"cmd": ["x"], "nominal_ms": 500}, "live": {"cmd": ["y"], "live": True}, "far": {"cmd": ["z"]}}
        with mock.patch("ears.known", lambda: engines):
            self.assertEqual(rounds.vendors(["near", "live", "far"]), ["live", "far"])
            self.assertEqual([bench.timed(n) for n in (["live", "far"], ["near", "far"], ["near"])],
                             ["times measured on this computer", "times of far measured on this computer, the others assumed", "times assumed"])

    def test_a_vendor_without_a_key_is_told_before_anything_starts(self):
        import round as rounds
        no_key = {"live": {"cmd": [sys.executable, "-c", "print('{\"ready\": false, \"error\": \"no_key\"}')"]}}
        with mock.patch("ears.known", lambda: no_key), self.assertRaisesRegex(RuntimeError, "no_key"):
            rounds.can_they_start(["live"])
        with mock.patch("ears.known", lambda: no_key), mock.patch("sys.stderr", io.StringIO()) as said:
            rounds.can_they_start(["live"], again=True)                                      # heard before: its answers are kept
        self.assertIn("no_key", said.getvalue())

    def test_an_engine_that_has_heard_the_round_already_needs_no_key_to_be_counted(self):
        import round as rounds
        from ears import HELLO, Ear, from_outside
        spec = {"cmd": [sys.executable, "-c", "print('{\"ready\": false, \"error\": \"no_key\"}')"]}
        with tempfile.TemporaryDirectory() as work, mock.patch("ears.known", lambda: {"live": spec}), mock.patch("ears.WORK", Path(work)), mock.patch("sys.stderr", io.StringIO()) as said:
            Ear.write(Path(work) / "answers/live" / HELLO, {"hello": {"ready": True, "engine": "live", "settings": {}}, "from outside": from_outside(spec["cmd"])})
            rounds.can_they_start(["live"])
            self.assertIn("no_key", said.getvalue())
            Ear.write(Path(work) / "answers/live" / HELLO, {"hello": {"ready": True, "engine": "live", "settings": {}}, "from outside": "another program"})
            with self.assertRaisesRegex(RuntimeError, "no_key"):                              # what it said then is not about this one
                rounds.can_they_start(["live"])

    def test_the_check_without_sound_names_what_was_lost(self):
        from read_check import misread, on_it, same_fact
        morning, open_hour = ["time", 270, "am"], ["time", 270, None]
        assert same_fact(open_hour, morning) and not same_fact(["time", 270, "pm"], morning) and not same_fact(["time", 330, None], morning)
        no, one = ["not", "not", None], ["amount", 7100, "dirham"]
        assert misread([no, one, no], [no, one], ["no", "7,100 dirhams", "nor"]) == "not (in words) -> nothing"
        assert misread([one], [["amount", 1000, "dirham"]], ["7,100 dirhams"]) == "amount (9,9 dirhams) -> amount"
        fact = lambda kind, value, unit: type("F", (), {"kind": kind, "value": value, "unit": unit})()
        red = [type("D", (), {"first": fact("time", 330, "am"), "second": fact("time", 390, "am")})()]
        assert on_it(red, ["time", 330, None], ["time", 390, None]) and not on_it(red, ["time", 331, None], ["time", 391, None])
        far = [type("D", (), {"first": fact("day", "day after tomorrow", None), "second": fact("day", "kal", None)})()]
        assert on_it(far, ["day", "parson", None], ["day", "kal", None]) and not on_it(far, ["day", "today", None], ["day", "today", None])


if __name__ == "__main__":
    unittest.main()
