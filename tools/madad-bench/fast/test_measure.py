"""Tests of the runner for fast talk, with invented sentences, a tone for a voice and engines that only pretend: no internet, no money.
    python3 -m unittest test_measure   (from this folder; with MADAD_WAY also through the product's own relay and record)"""
import contextlib
import io
import json
import os
import sys
import tempfile
import unittest
import unittest.mock
from pathlib import Path

import numpy as np

import measure

ENGINE = """#!{python}
import json, sys
print(json.dumps({{"ready": True, "settings": {{"model": "pretend"}}}}), flush=True)
SAYS = {{"late": {{"error": "timeout", "ms": 10000}}, "net": {{"error": "network", "ms": 5}}}}
for text in sys.stdin:
    x = json.loads(text)
    with open("{log}", "a") as log:
        log.write(x["id"] + " " + x["lang"] + "\\n")
    says = SAYS.get(x["id"].split("-")[0], {{"text": "we ship nine", "words": [], "ms": 400, "cost_usd": 0.001}})
    print(json.dumps({{"id": x["id"], **says}}), flush=True)
"""


def quiet(what, *a, **k):
    with contextlib.redirect_stdout(io.StringIO()):
        return what(*a, **k)


class Case(unittest.TestCase):
    def setUp(self):
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.at, before = Path(folder.name), measure.WORK
        measure.WORK = self.at / "work"
        self.addCleanup(setattr, measure, "WORK", before)

    def piece(self, name: str, said: str = "we ship nine boxes", ms: int = 2000, **more) -> dict:
        """300 ms of quiet, a tone, 300 ms of quiet."""
        x = np.zeros(ms * 16)
        x[300 * 16: (ms - 300) * 16] = 8000 * np.sin(1 + np.arange((ms - 600) * 16) / 5)
        measure.write_wav(self.at / f"{name}.wav", x)
        return {"id": name, "lang": "en", "kind": "fast", "half": "learn", "recording": f"r-{name}", "speaker": "s", "wav": str(self.at / f"{name}.wav"), "sha": "a" * 16, "ms": ms,
                "talk": [0.3, ms / 1000 - 0.3], "transcript": said, "spoken": said, "facts": [], "names": [], "who": [], "meaning": [], "pairs": [], "others": [], **more}

    def rows(self, *pieces: dict) -> list[dict]:
        (self.at / "set.jsonl").write_text("".join(json.dumps(p) + "\n" for p in pieces), encoding="utf-8")
        return measure.rows_of([str(self.at / "set.jsonl")])

    def answer(self, r: dict, text: str, clip: str = "own", **more) -> dict:
        step = (r["ms"] - 600) // max(1, len(text.split()))
        words = [{"text": w, "start_ms": k * step, "end_ms": (k + 1) * step - 20, "conf": 0.99} for k, w in enumerate(text.split())]
        return {"id": r["id"], "sha": r["sha"], "clip": clip, "text": text, "words": words, "ms": 700, **more}


class TheSound(Case):
    def test_a_line_stands_in_the_call_where_it_is_written(self):
        rows = self.rows(*(self.piece(f"p-{n}") for n in range(30)))
        calls = measure.make_calls(rows)
        self.assertEqual([len(c["lines"]) for c in calls], [22, 8])
        x = measure.samples(str(measure.WORK / f"calls/{calls[0]['call']}.wav")).astype(int)
        for line in calls[0]["lines"]:
            a, b = line["start_ms"] * 16, line["end_ms"] * 16
            self.assertEqual((abs(x[a - 4000:a]).max(), abs(x[b:b + 4000]).max()), (0, 0))
            self.assertGreater(abs(x[a:a + 160]).max(), 0)
            self.assertGreater(abs(x[b - 160:b]).max(), 0)
        self.assertEqual(measure.make_calls(rows), calls)

    def test_the_clip_has_what_the_relay_cuts(self):
        line, call = measure.lines_of(self.rows(self.piece("p-1"), self.piece("p-2")))["p-1"]
        self.assertEqual([len(measure.samples(str(measure.clip(line, call, longer)))) // 16 for longer in (False, True)], [1400 + 600, 1400 + 1800 + min(1800, line["start_ms"])])

    def test_the_same_piece_two_times_is_refused(self):
        with self.assertRaises(SystemExit):
            self.rows(self.piece("p-1"), self.piece("p-1"))


class WhatIsKept(Case):
    def setUp(self):
        super().setUp()
        self.log, self.program = self.at / "asked.txt", self.at / "engine"
        self.log.touch()
        self.program.write_text(ENGINE.format(python=sys.executable, log=self.log), encoding="utf-8")
        self.program.chmod(0o700)

    def ask(self, rows, usd=1.0, only_wanted=False):
        return quiet(measure.ask, "gpt-transcribe", rows, str(self.program), usd, False, only_wanted)

    def asked(self) -> list[str]:
        return sorted(self.log.read_text().splitlines())

    def test_two_sounds_of_one_piece_both_keep_their_answer(self):
        (one,), (other,) = self.rows(self.piece("p-1")), self.rows(self.piece("p-1", sha="b" * 16))
        self.assertNotEqual(one["sha"], other["sha"])
        measure.Kept("soniox").put(self.answer(one, "first"))
        measure.Kept("soniox").put(self.answer(other, "second"))
        kept = measure.Kept("soniox")
        self.assertEqual((kept.get(one)["text"], kept.get(other)["text"]), ("first", "second"))
        kept.put({"id": "p-1", "sha": "", "clip": "own", "text": ""})
        self.assertIsNone(measure.Kept("soniox").get(one), "taken back")

    def test_an_answer_is_paid_once_and_belongs_to_its_sound(self):
        rows = self.rows(self.piece("p-1"), self.piece("p-2"))
        self.assertEqual((self.ask(rows), self.ask(rows)), (0, 0))
        self.assertEqual(self.asked(), ["p-1 en", "p-2 en"])
        kept = measure.Kept("gpt-transcribe")
        self.assertIsNotNone(kept.get(rows[0]))
        self.assertIsNone(kept.get({**rows[0], "sha": "b" * 16}))

    def test_too_late_is_an_answer_without_words_and_no_internet_is_asked_again(self):
        rows = self.rows(self.piece("late-1"), self.piece("net-1"))
        self.assertEqual(self.ask(rows), 1)
        kept = measure.Kept("gpt-transcribe")
        self.assertEqual((kept.get(rows[0])["error"], kept.get(rows[1])), ("timeout", None))
        self.ask(rows)
        self.assertEqual(self.asked(), ["late-1 en", "net-1 en", "net-1 en"])

    def test_three_late_ones_in_a_row_are_a_broken_line_and_no_answers(self):
        rows = self.rows(*(self.piece(f"late-{n}") for n in range(3)), self.piece("p-1"))
        self.assertEqual(self.ask(rows), 1)
        kept = measure.Kept("gpt-transcribe")
        self.assertEqual([kept.get(r) for r in rows[:3]], [None] * 3)

    def test_more_than_the_price_asks_nobody(self):
        with self.assertRaises(SystemExit):
            self.ask(self.rows(self.piece("p-1")), usd=0.0)
        self.assertEqual(self.asked(), [])

    def test_english_inside_is_named_as_the_relay_names_it(self):
        rows = self.rows(self.piece("p-1", lang="ur"), self.piece("p-2", lang="ur"))
        with self.assertRaises(SystemExit):                      # ear 1 says whether English is in it
            self.ask(rows)
        kept = measure.Kept("soniox")
        kept.put(self.answer(rows[0], "کل meeting ہے"))
        kept.put(self.answer(rows[1], "کل ہے"))
        self.ask(rows)
        self.assertEqual(self.asked(), ["p-1 ur-mixed", "p-2 ur"])

    def test_a_longer_clip_is_asked_only_when_somebody_wants_it(self):
        rows = self.rows(self.piece("p-1"), self.piece("p-2"))
        measure.WORK.mkdir(parents=True, exist_ok=True)
        (measure.WORK / "wanted.jsonl").write_text(json.dumps({"id": "p-2", "ear": "gpt-transcribe"}) + "\n")
        self.ask(rows, only_wanted=True)
        kept = measure.Kept("gpt-transcribe")
        self.assertEqual([(kept.get(r) is not None, kept.get(r, True) is not None) for r in rows], [(False, False), (False, True)])

    def test_no_answer_is_never_words(self):
        self.assertNotIn("text", measure.says("gpt-transcribe", None))
        self.assertNotIn("text", measure.says("assemblyai-sync", {"text": "", "error": "timeout", "ms": 10000}))
        self.assertEqual(measure.says("gpt-transcribe", {"text": "कल", "ms": 5})["text"], "")

    def test_the_words_of_a_live_answer_fit_its_text(self):
        import live

        def token(text, start, end, sure):
            return {"text": text, "start_ms": start, "end_ms": end, "is_final": True, "confidence": sure}
        tokens = [token(" We", 1000, 1100, .9), token(" sh", 1100, 1200, .8), token("ip", 1200, 1300, .4), token(" nine", 1300, 1490, .99), token(".", 1490, 1500, .2)]
        said, lines = [[0.1, {"tokens": tokens}], [9.0, {"tokens": [], "finished": True}]], [{"id": "p-1", "start_ms": 1000, "end_ms": 1500, "text": "We ship nine."}]
        engine = live.ENGINES["soniox"]
        heard = live.by_sentence(engine("en", ""), said, lines)
        (words,) = measure.sure_words("soniox", engine("en", ""), said, [h["text"] for h in heard])
        self.assertEqual([(w["text"], w["conf"]) for w in words], [("We", .9), ("ship", .4), ("nine.", .99)])


class TheTable(Case):
    def table(self, rows, answers: dict[str, list[str | None]], locked: str = ""):
        for ear, texts in answers.items():
            kept = measure.Kept(ear)
            for r, text in zip(rows, texts, strict=True):
                kept.put(self.answer(r, text or "", **({} if text else {"error": "timeout"})))
        quiet(measure.table, rows, self.at / "out", locked=locked)
        return json.loads((self.at / "out/table.json").read_text(encoding="utf-8")), (self.at / "out/places-learn.jsonl").read_text(encoding="utf-8")

    def test_the_locked_half_is_in_the_numbers_and_never_in_a_list(self):
        rows = self.rows(self.piece("p-1"), self.piece("p-2", "they sell seven chairs", half="locked"))
        numbers, places = self.table(rows, {"soniox": ["we ship nine foxes", "they sell seven bears"]}, "a test")
        self.assertEqual([numbers[f"en fast {h}"]["soniox"]["word mistakes"] for h in ("learn", "locked", "both")], [1, 1, 2])
        self.assertIn("foxes", places)
        self.assertNotIn("p-2", places)
        self.assertNotIn("bears", places + (self.at / "out/table.md").read_text(encoding="utf-8"))

    def test_no_answer_stands_apart(self):
        numbers, _ = self.table(self.rows(self.piece("p-1"), self.piece("p-2")), {"soniox": ["we ship nine boxes", None]})
        n = numbers["en fast learn"]["soniox"]
        self.assertEqual((n["no answer"], n["word mistakes"], n["words"]), (1, 0, 4))

    def test_a_place_that_three_companies_write_alike_is_taken_out_and_two_are_not_enough(self):
        rows, fox, box = self.rows(self.piece("p-1")), ["we ship nine foxes"], ["we ship nine boxes"]
        three = {"soniox": fox, "assemblyai-sync": fox, "gpt-transcribe": fox, "whisper-here": box}
        self.assertEqual(self.table(rows, three)[0]["en fast learn"]["soniox"]["word mistakes"], 0)
        two = {**three, "gpt-transcribe": box, "assemblyai-3.7": fox}          # two ears of one company are one
        self.assertEqual(self.table(rows, two)[0]["en fast learn"]["soniox"]["word mistakes"], 1)

    def test_pieces_chosen_for_their_numbers_count_only_for_numbers(self):
        more = {"facts": [["number", 9, None, 8, 12, "nine"]], "meaning": [[0, 2, "we"]]}
        numbers, _ = self.table(self.rows(self.piece("p-1", **more), self.piece("p-2", kind="fast-facts", **more)), {"soniox": ["you ship five foxes", "you ship five foxes"]})
        got = {k: [n["soniox"].get(x, 0) for x in ("goal said", "goal none", "words", "word mistakes", "meaning said")] for k, n in numbers.items()}
        self.assertEqual(got, {"en fast learn": [1, 1, 4, 3, 1], "en fast-facts learn": [1, 1, 0, 0, 0], "en fast and fast-facts learn": [2, 2, 4, 3, 1]})

    def test_pieces_chosen_for_a_pair_count_only_for_it(self):
        r = self.piece("p-1", "we can ship nine", kind="pairs", pairs=[[3, 6, "can", "can't"]], facts=[["number", 9, None, 12, 16, "nine"]])
        numbers, _ = self.table(self.rows(r), {"soniox": ["we can't ship five"]})
        self.assertEqual(numbers, {})
        self.assertIn("| can | can't | 1 | right 0, **partner 1**, other 0, gone 0 |", (self.at / "out/table.md").read_text(encoding="utf-8"))

    def played(self, rows, *screens):
        """These lines as Madad shows them; its ears had heard something."""
        for r in rows:
            for ear, text in zip(("soniox", *measure.SECOND), ("we ship five boxes", "we ship four boxes", "we ship nine boxes"), strict=True):
                measure.Kept(ear).put(self.answer(r, text))
        for r, screen in zip(rows, screens, strict=True):
            measure.Played(sys.executable).put(r, {"red": [], "grey": [], "missing": [], "state": "clear", **screen})
        quiet(measure.table, rows, self.at / "out", way=sys.executable)
        return json.loads((self.at / "out/table.json").read_text(encoding="utf-8"))["en fast learn"]["Madad"]

    def test_grey_is_no_mark_and_a_line_that_is_not_checked_stands_apart(self):
        nine = {"facts": [["number", 9, None, 8, 12, "nine"]]}
        n = self.played(self.rows(self.piece("p-1", **nine), self.piece("p-2", **nine)), {"text": "we ship five boxes", "grey": [[8, 12]]}, {"text": "we ship five boxes", "grey": [[0, 18]], "state": "not_checked"})
        self.assertEqual([n[x] for x in ("goal said", "goal without", "goal grey", "goal red", "not checked", "words")], [1, 1, 1, 0, 1, 8], "the words of a line that is not checked stand on the screen and count")

    def test_the_table_also_says_what_it_would_be_with_nothing_taken_out(self):
        rows = self.rows(self.piece("p-1"), self.piece("p-2"))
        for ear in ("soniox", *measure.SECOND):
            measure.Kept(ear).put(self.answer(rows[0], "we ship seven crates"))          # all three write another word at the same place
            measure.Kept(ear).put(self.answer(rows[1], "we ship nine boxes"))
        for r, text in zip(rows, ("we ship seven crates", "we ship nine boxes"), strict=True):
            measure.Played(sys.executable).put(r, {"red": [], "grey": [], "missing": [], "state": "clear", "text": text})
        quiet(measure.table, rows, self.at / "out", way=sys.executable)
        said = (self.at / "out/table.md").read_text(encoding="utf-8")
        words = sum(len(r["said"].split()) for r in rows)
        self.assertRegex(said, r"Taken out here: [1-9]\d* places in 1 of 2 pieces\. With them counted as mistakes")
        line = next(x for x in said.splitlines() if x.startswith("Taken out here"))
        self.assertIn(f"Madad {100 * 2 / words:.1f} · ", line)
        self.assertIn(f"soniox {100 * 2 / words:.1f} · ", line)

    def test_three_companies_are_asked_also_when_only_one_is_shown_and_for_numbers_in_any_writing(self):
        rows = self.rows(self.piece("p-1", "it is fifty percent", kind="fast-facts", facts=[["percent", 50, None, 6, 19, "fifty percent"]]), self.piece("p-2"))
        for ear, text in (("soniox", "it is 15%"), ("gpt-transcribe", "it is fifteen percent"), ("assemblyai-sync", "it is 15 percent"), ("whisper-here", "it is 60%")):
            measure.Kept(ear).put(self.answer(rows[0], text))
            measure.Kept(ear).put(self.answer(rows[1], "we ship nine foxes" if ear == "gpt-transcribe" else "we ship nine boxes"))
        self.assertIsNone(quiet(measure.table, rows, self.at / "out", "soniox"))
        self.assertNotIn("gpt-transcribe", (self.at / "out/places-learn.jsonl").read_text(encoding="utf-8"), "an ear that is not shown is in no list")
        self.assertEqual(json.loads((self.at / "out/table.json").read_text())["en fast-facts learn"]["soniox"]["goal without"], 0)

    def test_no_mistake_in_n_is_at_most_three_in_n(self):
        rows = self.rows(self.piece("p-1"), self.piece("p-2"))
        self.assertEqual(measure.spread(rows, [{"answered": True, "checked": True, "all_right": True, "under_red": 0, "right_under_red": 0, "words": 100, "said": {}, "mistakes": [], "marks": {}, "needless": {}}] * 2, "word mistakes", "words"), (0.0, 1.5))

    def test_better_is_said_only_when_the_speakers_say_so(self):
        rows = self.rows(*(self.piece(f"p-{n}") for n in range(12)))
        for folder, wrong in (("before", 12), ("after", 0), ("nearly", 11)):
            for n, r in enumerate(rows):
                measure.Kept("soniox").put(self.answer(r, "we ship nine foxes" if n < wrong else "we ship nine boxes"))
            quiet(measure.table, rows, self.at / folder)
        better, nearly = (next(x for x in measure.compare(self.at / "before", self.at / y, "soniox") if "wrong words" in x) for y in ("after", "nearly"))
        self.assertIn("**better**", better)
        self.assertIn("no clear difference", nearly)

    def test_the_lines_that_are_not_checked_are_told_with_their_mistakes(self):
        nine = {"facts": [["number", 9, None, 8, 12, "nine"]], "kind": "fast-facts"}
        rows = self.rows(self.piece("p-1", **nine), self.piece("p-2", **nine), self.piece("p-3", **nine))
        right, wrong = {"text": "we ship nine boxes"}, {"text": "we ship five boxes"}
        for r in rows:
            for ear, text in zip(("soniox", *measure.SECOND), ("we ship five boxes", "we ship nine boxes", "we ship nine boxes"), strict=True):
                measure.Kept(ear).put(self.answer(r, text))
        for r, screen in zip(rows, (right, wrong, {**wrong, "state": "not_checked"}), strict=True):
            measure.Played(sys.executable).put(r, {"red": [], "grey": [], "missing": [], "state": "clear", **screen})
        quiet(measure.table, rows, self.at / "out", way=sys.executable)
        said = (self.at / "out/table.md").read_text(encoding="utf-8")
        self.assertIn("1 lines Madad calls not checked. With their facts: 2 of 3 without a mark, 66.7 in 100", said)
        self.assertIn("On the lines Madad checked: soniox 2 of 2", said)

    def test_needless_marks_are_counted_on_lines_that_are_right(self):
        rows = self.rows(*(self.piece(f"p-{n}") for n in range(5)))
        right, wrong = {"text": "we ship nine boxes"}, {"text": "we ship nine foxes"}
        n = self.played(rows, right, {**right, "red": [[8, 12]]}, {**right, "red": [[0, 2], [8, 12]]}, {**wrong, "red": [[0, 2], [13, 18]]}, {**right, "state": "not_checked"})
        self.assertEqual([n[x] for x in ("right lines", "needless on right", "needless red", "marks red")], [3, 3, 4, 5])
        self.assertIn("**100.0** in 100", (self.at / "out/table.md").read_text(encoding="utf-8"))

    def test_the_locked_half_stays_shut_until_it_is_opened_with_a_reason(self):
        rows = self.rows(self.piece("p-1"), self.piece("p-2", half="locked"))
        for r in rows:
            measure.Kept("soniox").put(self.answer(r, "we ship nine foxes"))
        quiet(measure.table, rows, self.at / "out")
        self.assertEqual([k for k in json.loads((self.at / "out/table.json").read_text(encoding="utf-8")) if not k.endswith("learn")], [])
        self.assertNotIn("p-2", (self.at / "out/counts.json").read_text(encoding="utf-8"))
        quiet(measure.table, rows, self.at / "out", locked="the end of FS-99")
        self.assertIn("en fast locked", json.loads((self.at / "out/table.json").read_text(encoding="utf-8")))
        self.assertIn("the end of FS-99", (measure.WORK / "locked-opened.txt").read_text(encoding="utf-8"))
        self.assertNotIn("p-2", (self.at / "out/places-learn.jsonl").read_text(encoding="utf-8"))

    def test_a_line_that_leaves_the_count_is_seen(self):
        rows = self.rows(*(self.piece(f"p-{n}", facts=[["number", 9, None, 8, 12, "nine"]]) for n in range(12)))
        self.played(rows, *[{"text": "we ship five boxes"}] * 12)
        (self.at / "out").rename(self.at / "before")
        (measure.WORK / "played.jsonl").unlink()
        self.played(rows, *[{"text": "we ship five boxes", "state": "not_checked"}] * 12)
        lines = measure.compare(self.at / "before", self.at / "out", "Madad")
        self.assertIn("**worse**", next(x for x in lines if "not checked" in x))
        self.assertIn("cannot be said", next(x for x in lines if "without a mark" in x))

    def test_a_judgement_is_made_once_for_the_same_line_and_the_same_code(self):
        rows = self.rows(self.piece("p-1"), self.piece("p-2"))
        texts = {"soniox": {"p-1": "we ship nine foxes", "p-2": "we ship nine boxes"}}
        jobs = lambda: [(r, "soniox", {"text": texts["soniox"][r["id"]], "red": [], "grey": []}, ()) for r in rows]          # noqa: E731
        with measure.ProcessPoolExecutor(1) as pool:
            first = measure.judge_all(pool, jobs())
            self.assertEqual(measure.judge_all(pool, jobs()), first)
            self.assertEqual(measure.LAST, {"judged": 0, "kept": 2})
            texts["soniox"]["p-1"] = "we ship nine boxes"
            again = {i: j for i, _, j in measure.judge_all(pool, jobs())}
            self.assertEqual((measure.LAST, again["p-1"]["mistakes"]), ({"judged": 1, "kept": 1}, []))
            measure.code_version.cache_clear()
            with unittest.mock.patch.object(measure, "CODE", [*measure.CODE, Path(__file__)]):
                measure.judge_all(pool, jobs())
            self.assertEqual(measure.LAST["kept"], 0, "a changed counter judges everything again")
        measure.code_version.cache_clear()

    def test_places_the_reader_reads_wrong_are_no_fact_for_a_copy_either(self):
        (self.at / "eye-v2.json").write_text(json.dumps({"p-1": {"out": [[3, 7, "ship"]], "not": []}}), encoding="utf-8")
        rows = self.rows(self.piece("p-1"), self.piece("p-1~noise", of="p-1"), self.piece("p-2"))
        self.assertEqual([r.get("facts_out") for r in rows], [[[3, 7, "ship"]], [[3, 7, "ship"]], None])
        nine = {"facts": [["number", 9, None, 8, 12, "nine"]], "kind": "fast-facts"}
        measure.NOBODY_KNOWS["p-4"] = [(8, 12)]
        self.addCleanup(measure.NOBODY_KNOWS.pop, "p-4")
        rows = self.rows(self.piece("p-4", **nine), self.piece("p-4~noise", of="p-4", **nine), self.piece("p-5", **nine))
        self.assertEqual([len(r["facts"]) for r in rows], [0, 0, 1])

    def test_words_of_a_caption_count_only_when_it_is_word_for_word(self):
        long = "caption only: the captions of this video are not word for word"
        rows = self.rows(self.piece("p-1", lang="ar", marks=["word for word"]), self.piece("p-2", lang="ar", marks=[long]), self.piece("p-3", lang="ar", marks=["caption only"]), self.piece("p-4", lang="ar", marks=["mixed"]),
                         self.piece("p-5"), self.piece("p-6", marks=[long]), self.piece("p-7", lang="ar", marks=["word for word", "mixed"], who=[{"who": [0, 2], "will": [3, 7], "not": False, "deed": [3, 7]}]))
        self.assertEqual([r["words_count"] for r in rows], [True, False, False, False, True, False, True])
        self.assertEqual([len(r["who"]) for r in rows], [0, 0, 0, 0, 0, 0, 1])

    def test_two_tables_are_counted_against_the_same_true_text(self):
        rows = self.rows(*(self.piece(f"p-{n}") for n in range(6)))
        for r in rows:
            for ear, text in (("assemblyai-sync", "we ship nine foxes"), ("gpt-transcribe", "we ship nine foxes"), ("soniox", "we ship nine boxes")):
                measure.Kept(ear).put(self.answer(r, text))
        quiet(measure.table, rows, self.at / "before")
        for r in rows:
            measure.Kept("soniox").put(self.answer(r, "we ship nine foxes"))          # the third company makes the same mistake now
        quiet(measure.table, rows, self.at / "loose")
        with self.assertRaises(SystemExit):
            measure.compare(self.at / "before", self.at / "loose", "gpt-transcribe")
        quiet(measure.table, rows, self.at / "after", places=self.at / "before")
        self.assertIn("no clear difference", next(x for x in measure.compare(self.at / "before", self.at / "after", "gpt-transcribe") if "wrong words" in x))
        self.assertIn("**worse**", next(x for x in measure.compare(self.at / "before", self.at / "after", "soniox") if "wrong words" in x))

    def test_one_speaker_and_two_halves_do_not_say_better(self):
        rows = self.rows(*(self.piece(f"p-{n}", recording="r", half="learn") for n in range(4)), *(self.piece(f"q-{n}", half="locked") for n in range(6)))
        for folder, text in (("before", "we ship nine foxes"), ("after", "we ship nine boxes")):
            for r in rows:
                measure.Kept("soniox").put(self.answer(r, text if r["half"] == "learn" else "we ship nine foxes"))
            quiet(measure.table, rows, self.at / folder, locked="a test")
        learn, locked = (next(x for x in measure.compare(self.at / "before", self.at / "after", "soniox") if "wrong words" in x and f", {h} |" in x) for h in ("learn", "locked"))
        self.assertIn("cannot be said", learn)
        self.assertIn("no clear difference", locked)

    def test_few_speakers_another_truth_and_gulf(self):
        nine = {"facts": [["number", 9, None, 8, 12, "nine"]]}
        def two(name, *pieces):
            rows = self.rows(*pieces)
            for folder, text in (("before", "we ship five foxes"), ("after", "we ship nine boxes")):
                for r in rows:
                    measure.Kept("soniox").put(self.answer(r, text))
                quiet(measure.table, rows, self.at / f"{name}-{folder}", locked="a test")
            return measure.compare(self.at / f"{name}-before", self.at / f"{name}-after", "soniox")
        self.assertTrue(all("cannot be said" in x for x in two("four", *(self.piece(f"p-{n}", **nine) for n in range(4))) if "| wrong words" in x or "without a mark" in x))
        self.assertTrue(any("**better**" in x for x in two("six", *(self.piece(f"p-{n}", **nine) for n in range(6)))))
        gulf = two("gulf", *(self.piece(f"g-{n}", lang="ar", kind="gulf", marks=["word for word"], half="learn" if n % 2 else "locked", **nine) for n in range(6)))
        self.assertEqual({x.split("|")[1].strip() for x in gulf if x.startswith("| ar")}, {"ar, gulf, whole"})
        rows = self.rows(*(self.piece(f"p-{n}") for n in range(6)))          # the same pieces, and the list has lost their number
        quiet(measure.table, rows, self.at / "other", locked="a test")
        with self.assertRaisesRegex(SystemExit, "true facts"):
            measure.compare(self.at / "six-after", self.at / "other", "soniox")
        counts = json.loads((self.at / "six-after/counts.json").read_text(encoding="utf-8"))
        (self.at / "six-after/counts.json").write_text(json.dumps({**counts, "counter": "another"}), encoding="utf-8")
        with self.assertRaisesRegex(SystemExit, "counter"):
            measure.compare(self.at / "six-before", self.at / "six-after", "soniox")

    def test_madad_as_it_would_be_is_read_from_a_file(self):
        rows = self.rows(self.piece("p-1"), self.piece("p-2"))
        for r in rows:
            measure.Kept("soniox").put(self.answer(r, "we ship nine foxes"))
            measure.Played(sys.executable).put(r, {"red": [], "grey": [], "missing": [], "state": "clear", "text": "we ship nine foxes"})
        lines = [{"id": r["id"], "sha": r["sha"], "text": "we ship nine boxes", "red": [], "grey": [], "state": "clear"} for r in rows]
        (self.at / "after.jsonl").write_text("".join(json.dumps(x) + "\n" for x in lines), encoding="utf-8")
        for folder, more in (("before", {}), ("after", {"shown": self.at / "after.jsonl"})):
            quiet(measure.table, rows, self.at / folder, way=sys.executable, **more)
        wrong = [json.loads((self.at / f / "table.json").read_text(encoding="utf-8"))["en fast learn"]["Madad"]["word mistakes"] for f in ("before", "after")]
        self.assertEqual(wrong, [2, 0])
        said = [(self.at / f / "table.md").read_text(encoding="utf-8").count("a calculation and not the product") for f in ("before", "after")]
        self.assertEqual(said, [0, 1])
        with self.assertRaisesRegex(SystemExit, "MADAD_WAY"):
            quiet(measure.table, rows, self.at / "bad", shown=self.at / "after.jsonl")
        for bad in ({"sha": "another"}, {"id": "p-9"}, {"state": None}):   # made from another sound; a piece is missing; nobody says if it was checked
            (self.at / "after.jsonl").write_text("".join(json.dumps({k: v for k, v in x.items() if v is not None}) + "\n" for x in ({**lines[0], **bad}, lines[1])), encoding="utf-8")
            with self.assertRaises(SystemExit):
                quiet(measure.table, rows, self.at / "bad", way=sys.executable, shown=self.at / "after.jsonl")

    def test_facts_of_lines_not_checked_stand_in_the_line_of_shared_pieces(self):
        nine = {"facts": [["number", 9, None, 8, 12, "nine"]]}
        rows = self.rows(self.piece("p-1", **nine), self.piece("p-2", **nine))
        for ear in ("soniox", *measure.SECOND):
            measure.Kept(ear).put(self.answer(rows[0], "we ship nine boxes"))
            measure.Kept(ear).put(self.answer(rows[1], "we ship nine boxes" if ear == "soniox" else ""))
        measure.Played(sys.executable).put(rows[0], {"red": [], "grey": [], "missing": [], "state": "not_checked", "text": "we ship five boxes"})
        measure.Played(sys.executable).put(rows[1], {"red": [], "grey": [], "missing": [], "state": "clear", "text": "we ship nine boxes"})
        quiet(measure.table, rows, self.at / "out", way=sys.executable)
        line = next(x for x in (self.at / "out/table.md").read_text(encoding="utf-8").splitlines() if x.startswith("On the 1 pieces where every ear"))
        self.assertIn("soniox 0.0 · 0.0", line)
        self.assertIn("Madad 25.0 · 100.0", line)

    def test_an_ear_without_answers_is_also_compared_on_the_same_pieces(self):
        rows = self.rows(self.piece("p-1"), self.piece("p-2"))
        self.table(rows, {"soniox": ["we ship nine foxes", "we ship nine boxes"], "gpt-transcribe": [None, "we ship nine boxes"]})
        self.assertIn("On the 1 pieces where every ear has an answer (wrong words in 100 · facts without a mark in 100): soniox 0.0", (self.at / "out/table.md").read_text(encoding="utf-8"))

    def test_what_was_said_and_the_marks_come_through_whole(self):
        rows = self.rows(self.piece("p-1", facts=[["number", 9, None, 8, 12, "nine"]]))
        for ear, text in zip(("soniox", *measure.SECOND), ("we ship five boxes", "we ship five boxes", "we ship nine boxes"), strict=True):          # three would be a wrong true text
            measure.Kept(ear).put(self.answer(rows[0], text))
        measure.Played(sys.executable).put(rows[0], {"text": "we ship five boxes", "red": [[8, 12]], "grey": [[0, 2]], "missing": []})
        quiet(measure.table, rows, self.at / "out", way=sys.executable)
        n = json.loads((self.at / "out/table.json").read_text())["en fast learn"]
        self.assertEqual([(n[w]["goal said"], n[w]["goal none"], n[w]["goal red"], n[w]["marks red"], n[w]["marks grey"], n[w]["needless grey"]) for w in ("soniox", "Madad")], [(1, 1, 0, 0, 0, 0), (1, 0, 1, 1, 1, 1)])

    def test_a_played_line_counts_only_for_its_own_answers_and_its_own_program(self):
        rows = self.rows(self.piece("p-1"))
        for ear in ("soniox", *measure.SECOND):
            measure.Kept(ear).put(self.answer(rows[0], "we ship nine boxes"))
        measure.Played(sys.executable).put(rows[0], {"text": "we ship nine boxes", "red": [], "grey": [], "missing": []})
        self.assertIsNotNone(measure.Played(sys.executable).get(rows[0]))
        self.assertIsNone(measure.Played(__file__).get(rows[0]))
        measure.Kept("soniox").put(self.answer(rows[0], "we ship five boxes"))
        self.assertIsNone(measure.Played(sys.executable).get(rows[0]))

    def test_only_what_every_ear_heard_is_compared(self):
        rows = self.rows(self.piece("p-1"), self.piece("p-2"))
        one, two = measure.Kept("soniox"), measure.Kept("whisper-here")
        one.put(self.answer(rows[0], "we ship nine boxes"))
        one.put(self.answer(rows[1], "we ship"))
        two.put(self.answer(rows[0], "we ship nine boxes"))
        quiet(measure.table, rows, self.at / "out")
        self.assertEqual(json.loads((self.at / "out/table.json").read_text())["en fast learn"]["soniox"]["pieces"], 1)


@unittest.skipUnless(os.environ.get("MADAD_WAY"), "MADAD_WAY: the program of ../real_way.py")
class ThroughTheProduct(Case):
    """The product's own relay and record, with these answers as its ears."""
    RIGHT, WRONG = "we will ship nine boxes to the harbour", "we will ship five boxes to the harbour"
    NINE = [["number", 9, None, 13, 17, "nine"]]
    NEVER = {"error": "timeout", "ms": 60_000, "text": ""}

    @classmethod
    def setUpClass(cls):
        from real_way import Players
        cls.players = Players(os.environ["MADAD_WAY"], 1)
        cls.addClassCleanup(cls.players.close)

    def shown(self, one: str, *second):
        from judge import judge
        (r,) = self.rows(self.piece("p-1", self.RIGHT, ms=3600, facts=self.NINE))
        ears = {ear: tuple(self.answer(r, says, clip) if isinstance(says, str) else says for clip in ("own", "longer")) for ear, says in zip(measure.SECOND, second, strict=True)}
        screen, _ = measure.play_one(self.players, r, self.answer(r, one), ears)
        return screen, judge(r, screen["text"], screen["red"], screen["grey"])

    def test_ears_that_agree_leave_a_clean_line(self):
        screen, j = self.shown(self.RIGHT, self.RIGHT, self.RIGHT)
        self.assertEqual((screen["text"], screen["red"], screen["grey"], j.mistakes), (self.RIGHT, [], [], []))

    def test_two_ears_with_two_numbers_never_leave_a_wrong_one_without_a_mark(self):
        screen, j = self.shown(self.WRONG, self.RIGHT, self.RIGHT)
        self.assertEqual([m for m in j.mistakes if m.group == "number" and m.mark == "none"], [], screen)

    def test_all_ears_wrong_in_the_same_way_is_wrong_without_a_mark(self):
        _, j = self.shown(self.WRONG, self.WRONG, self.WRONG)
        self.assertEqual([m.mark for m in j.mistakes if m.group == "number"], ["none"])

    def test_ears_that_never_answer_leave_the_line_not_checked_and_that_is_no_mark(self):
        screen, j = self.shown(self.WRONG, self.NEVER, self.NEVER)
        self.assertEqual(screen["red"], [])
        self.assertTrue(screen["grey"], screen)
        self.assertEqual([m.mark for m in j.mistakes if m.group == "number"], ["grey"])

    def test_the_next_ear_of_the_row_is_asked_when_the_first_fails(self):
        screen, _ = self.shown(self.RIGHT, self.NEVER, self.RIGHT)
        self.assertEqual([e for e, _ in screen["asked"]][:2], list(measure.SECOND))

    def test_a_line_of_the_old_kind_goes_the_old_way(self):
        ear = {"text": "we ship nine", "ms": 600}
        got = self.players.play({"lang": "en", "ms": 3000, "names": [], "ear1": {**ear, "words": []}, "ear2": ear, "longer": ear})
        self.assertEqual({e for e, _ in got["asked"]}, {"mai-2.5"})


if __name__ == "__main__":
    unittest.main()
