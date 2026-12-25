"""Tests of the whole way with pretend ears: no engine, no sound that matters, the same answer every time.
    MADAD_STARTER=... python3 -m unittest test_path   (from this folder)"""
import json
import os
import sys
import tempfile
import unittest
import wave
from datetime import date
from pathlib import Path as File
from unittest import mock

import numpy as np

import bench_score
import one_model
import tape
from bench import complete
from common import facts_of, key_facts
from ears import Ear, MoneyOver, Purse, TimeOver, Wanted
from lineup import change, only_the_line
from path_full import Path, settle as path_full_settle, written
from record import from_u16, read_call, score_rows, to_u16
from same_words import compare
from settle import Settled

BASE = {"engine": "path", "condition": "clean", "family": "f", "voice": "v"}


class Pretend:
    """says[line number] = what this ear writes; longer[line number] = what it writes for the longer clip."""
    def __init__(self, name, says, ms=500, longer=None, conf=None):
        self.engine, self.says, self.ms, self.longer, self.conf, self.calls = name, says, ms, longer or {}, conf or {}, 0

    def hear(self, sound, lang, names=()):
        n, longer = int(sound.max()), len(sound) > 16 * 3000      # every line of the tape has its number as its loudness
        self.calls += 1
        text = self.longer.get(n, self.says.get(n)) if longer else self.says.get(n)
        return {"error": "timeout", "ms": self.ms} if text is None else {"text": text, "words": [{"text": w, "conf": c} for w, c in self.conf.items()], "ms": self.ms}


def tape_of(truth, lang="en"):
    """A tape with one second for every line and three seconds between them."""
    items, sound = [], np.zeros(16 * (4000 * len(truth) + 3000))
    for n, t in enumerate(truth, 1):
        a = 4000 * n - 3000
        items.append({"clip": f"T{n}", "set": "test", "lang": lang, "start_ms": a, "end_ms": a + 1000, "truth": t, "truth_facts": facts_of(t, lang)})
        sound[a * 16: (a + 1000) * 16] = n
    return sound, items


def call(truth, one, two=None, more=(), lang="en"):
    sound, items = tape_of(truth, lang)
    return Path(sound, items, one, two, more).run(), items


def end(messages, n=1):
    return read_call(messages).lines[f"them-{n}"].rec


def kinds(messages, n=1):
    return [m["type"] for m in messages if m["data"].get("line", {}).get("id") == f"them-{n}"]


def count(messages, items, lang="en"):
    rows, reds = score_rows(read_call(messages), items, BASE)
    return bench_score.table(rows, ("lang",))[0], reds


class TheWay(unittest.TestCase):
    def test_two_ears_agree(self):
        m, items = call(["the price is nine thousand riyals"], Pretend("a", {1: "the price is nine thousand riyals"}), Pretend("b", {1: "The price is 9,000 riyals."}))
        self.assertEqual(kinds(m), ["line.final", "line.settled"])
        rec = end(m)
        self.assertEqual((rec["state"], rec["facts"][0]["state"], rec["facts"][0]["ears"], rec["facts"][0]["value"], rec["ears"]), ("clear", "clear", 2, 9000, 2))
        got, reds = count(m, items)
        self.assertEqual((got["right"], got["wrong"], reds), (1, 0, []))

    def test_ear_1_was_wrong_and_the_others_agree(self):
        truth = "so it's nine thousand riyals for everything"
        m, items = call([truth], Pretend("a", {1: "so it's seven thousand riyals for everything"}), Pretend("b", {1: truth}), [Pretend("c", {1: truth})])
        rec = end(m)
        self.assertEqual((rec["shown"]["text"], rec["shown"]["corrected"], rec["heard"]["text"]), (truth, True, "so it's seven thousand riyals for everything"))
        f = rec["facts"][0]
        self.assertEqual((f["state"], f["value"], f["ears"], rec["shown"]["text"][f["in_shown"][0]:f["in_shown"][1]]), ("clear", 9000, 2, "nine thousand riyals"))
        self.assertEqual([r["value"] for r in f["readings"]], [7000, 9000])
        got, reds = count(m, items)
        self.assertEqual((got["right"], got["wrong"], [(r["end"], r["useful"]) for r in reds]), (1, 0, [("clear", True)]))

    def test_nobody_knows_so_a_question_stays(self):
        m, items = call(["fifteen percent off"], Pretend("a", {1: "fifteen percent off"}), Pretend("b", {1: "fifty percent off"}), [Pretend("c", {1: "sixty percent off"})])
        rec = end(m)
        self.assertEqual((rec["state"], rec["shown"]["text"]), ("ask", "fifteen percent or fifty percent? off"))
        self.assertEqual(kinds(m)[-1], "fact.ask")
        got, reds = count(m, items)
        self.assertEqual((got["right"], got["right, still red"], got["wrong"], got["never said"]), (0, 1, 0, 0))      # never counted as a clear right
        self.assertEqual([(r["end"], r["useful"]) for r in reds], [("ask", False)])
        m, items = call(["fifty percent off"], Pretend("a", {1: "fifteen percent off"}), Pretend("b", {1: "fifty percent off"}), [Pretend("c", {1: "sixty percent off"})])
        got, reds = count(m, items)
        self.assertEqual((got["right"], got["with a red line"], got["wrong"], reds[0]["useful"]), (0, 1, 0, True))

    def test_a_doubt_on_a_word_that_is_no_fact_of_its_own_is_seen(self):
        """The rules compare word by word: "the hundred" against "1" is a doubt, although the line alone calls only the 27 a fact."""
        first, second = "يبدأ في المائة الـ 27.", "يبدأ في 1 27"
        fact = lambda value, words, text: key_facts.Fact("number", value, None, words, text.index(words), text.index(words) + len(words))
        doubt = key_facts.Doubt("number", fact(100, "المائة", first), fact(1, "1", second), "")
        with mock.patch("path_full.settle", lambda one, two, *_: Settled(one, "ear1", [doubt, doubt] if two else [], None, [], [], "")):
            m, _ = call([first], Pretend("a", {1: first}), Pretend("b", {1: second}), lang="ar")
        text, asked = end(m)["shown"]["text"], [f for f in end(m)["facts"] if f["state"] == "ask"]
        self.assertEqual([text[slice(*from_u16(text, f["in_shown"]))] for f in asked], ["المائة أو 1؟"])

    def test_ear_2_heard_nothing_so_the_whole_line_waits(self):
        line, price = "the price is nine thousand riyals", "nine thousand riyals"
        whole = key_facts.Fact("word", line, None, line, 0, len(line))
        rules = lambda first, second, *more: Settled(first, "ear1", [], key_facts.Doubt("word", whole, None, ""), key_facts.read(first, "en"), [], "") if second == "" else path_full_settle(first, second, *more)
        with mock.patch("path_full.settle", rules), mock.patch("path_full.silence_counts", lambda: True):
            m, items = call([line], Pretend("a", {1: line}), Pretend("b", {1: ""}))                          # nothing in the longer clip either
            self.assertEqual((end(m)["state"], end(m)["shown"]["text"], end(m)["ears"]), ("unsure", line, 2))
            f = next(f for f in end(m)["facts"] if f["kind"] == "amount")
            self.assertEqual((f["state"], f["ears"]), ("not_checked", 1))
            self.assertEqual((count(m, items)[0]["right"], count(m, items)[0]["right, still red"]), (0, 1))
            m, items = call([line], Pretend("a", {1: line}), Pretend("b", {1: ""}, longer={1: line}))        # the longer clip has the words
            self.assertEqual((kinds(m)[-1], end(m)["state"], [f["ears"] for f in end(m)["facts"] if f["kind"] == "amount"]), ("fact.clear", "clear", [2]))
            self.assertNotIn("checking", [f["state"] for x in m if "line" in x["data"] for f in x["data"]["line"]["facts"]], "nobody sees the check")
            self.assertEqual(count(m, items)[0]["right"], 1)
            m, items = call([""], Pretend("a", {1: line}), Pretend("b", {1: ""}), [Pretend("c", {1: ""})])   # ear 1 made it up: two others hear nothing
            self.assertEqual((end(m)["shown"]["text"], end(m)["state"]), ("", "clear"))
            self.assertEqual(count(m, items)[0]["never said"], 0)

    def test_a_lost_no_comes_back(self):
        for lang, truth, heard in (("en", "we can't deliver in 5 days", "we can deliver in 5 days"), ("ar", "ما نقدر نسلم الأحد", "نقدر نسلم الأحد"),
                                   ("ur", "ہم اتوار سے پہلے ڈیلیور نہیں کر سکتے", "ہم اتوار سے پہلے ڈیلیور کر سکتے")):
            with self.subTest(lang):
                m, items = call([truth], Pretend("a", {1: heard}), Pretend("b", {1: truth}), [Pretend("c", {1: truth})], lang)
                rec = end(m)
                self.assertEqual((rec["shown"]["text"], rec["state"]), (truth, "clear"))
                self.assertEqual(next(f for f in rec["facts"] if f["kind"] == "not")["missing"], ["heard"])
                during = next(x["data"]["line"] for x in m if x["type"] == "line.settled")
                f = next(f for f in during["facts"] if f["kind"] == "not")
                self.assertEqual((f["state"], f["missing"], during["state"], f["readings"][0]["value"]), ("checking", ["heard", "shown"], "checking", None))
                self.assertEqual(count(m, items)[0]["wrong"], 0)

    def test_a_lost_no_that_stays_open_is_marked_at_its_place(self):
        m, items = call(["we can't deliver in 5 days"], Pretend("a", {1: "we can deliver in 5 days"}), Pretend("b", {1: "we can't deliver in 5 days"}), [Pretend("c", {})])
        self.assertEqual(end(m)["shown"]["text"], "we can or can't? deliver in 5 days")
        got, _ = count(m, items)
        self.assertEqual((got["with a red line"], got["wrong"], got["right"]), (1, 0, 1))

    def test_a_no_that_nobody_said_leaves_the_screen(self):
        truth = "we can deliver in 5 days"
        m, items = call([truth], Pretend("a", {1: "we can't deliver in 5 days"}), Pretend("b", {1: truth}), [Pretend("c", {1: truth})])
        rec = end(m)
        self.assertEqual(rec["shown"]["text"], truth)
        f = next(f for f in rec["facts"] if f["kind"] == "not")
        self.assertEqual((f["value"], f["state"], "in_shown" in f), (None, "clear", False))
        self.assertEqual(count(m, items)[0]["never said"], 0)

    def test_without_a_second_ear(self):
        m, items = call(["fifteen percent off and three pages"], Pretend("a", {1: "fifty percent off and three pages"}))
        f = {x["kind"]: x["state"] for x in end(m)["facts"]}
        self.assertEqual(f, {"percent": "not_checked", "number": "clear"})
        got, _ = count(m, items)
        self.assertEqual((got["wrong"], got["wrong under Not checked"], got["with a red line"]), (1, 1, 0))             # grey is not a red line

    def test_ear_2_down_then_the_next_one_answers(self):
        truth = "the price is nine thousand riyals"
        m, items = call([truth], Pretend("a", {1: "the price is seven thousand riyals"}), Pretend("b", {}, ms=2000), [Pretend("c", {1: truth}, ms=400)])
        self.assertEqual(kinds(m)[:2], ["line.final", "line.settled"])
        self.assertEqual(end(m)["state"], "ask")                                                         # one against one stays a question
        self.assertEqual(count(m, items)[0]["wrong"], 0)

    def test_a_fact_waits_while_another_ear_may_still_answer(self):
        """7,000 sounds like no other number in English. If it turned white when ear 2 is late, the next ear's 9,000 would come too late."""
        truth = "the price is nine thousand riyals"
        m, _ = call([truth], Pretend("a", {1: "the price is seven thousand riyals"}), Pretend("b", {1: truth}, ms=9000), [Pretend("c", {1: truth}, ms=400)])
        states = [x["data"]["line"]["facts"][0]["state"] for x in m if x["type"].startswith(("line", "fact"))]
        self.assertEqual((states[:3], states[-1], "clear" in states), (["held", "held", "checking"], "ask", False))
        m, _ = call(["we can't come"], Pretend("a", {1: "we can't come"}), Pretend("b", {}, ms=300))
        self.assertEqual(end(m)["state"], "not_checked")                                                  # a "not" always needs two ears

    def test_a_late_ear_2_still_counts_for_what_waited(self):
        t = "fifteen percent off"
        m, _ = call([t], Pretend("a", {1: t}), Pretend("b", {1: t}, ms=2500))
        self.assertEqual((kinds(m), end(m)["state"], end(m)["facts"][0]["ears"]), (["line.final", "line.settled", "fact.clear"], "clear", 2))
        m, _ = call([t], Pretend("a", {1: t}), Pretend("b", {1: t}, ms=9000))
        self.assertEqual((kinds(m), end(m)["state"]), (["line.final", "line.settled", "fact.not_checked"], "not_checked"))

    def test_a_third_ear_opens_a_clear_fact_again(self):
        """Ear 2 is slow, the next engine agrees with ear 1, so the price is white. Then ear 2 says something else."""
        truth, wrong = "fifty percent off", "fifteen percent off"
        ears = lambda ms: (Pretend("a", {1: wrong}), Pretend("b", {1: truth}, ms=ms), [Pretend("c", {1: wrong}, ms=400)])
        m, items = call([truth], *ears(2600))
        states = [x["data"]["line"]["facts"][0]["state"] for x in m if x["type"].startswith(("line", "fact"))]
        self.assertEqual((states[2], states[-1]), ("clear", "ask"))                                       # they sound alike: two against one is not enough
        self.assertEqual((count(m, items)[0]["wrong"], end(m)["shown"]["text"]), (0, "fifteen percent or fifty percent? off"))
        m, _ = call([truth], *ears(9000))                                                                 # after 6 s nothing opens by itself any more
        self.assertEqual(end(m)["state"], "clear")
        t = "the price is nine thousand riyals"
        m, _ = call([t], Pretend("a", {1: t}), Pretend("b", {1: "the price is two hundred riyals"}, ms=2600), [Pretend("c", {1: t}, ms=400)])
        self.assertEqual((kinds(m)[-2:], end(m)["shown"]["text"]), (["fact.checking", "fact.clear"], t))  # not alike: the red line comes, then two against one decides

    def test_the_neighbours_price_never_votes(self):
        one, two = Pretend("a", {1: "the shop is fifteen thousand", 2: "ok"}), Pretend("b", {1: "the shop is fifty thousand", 2: "ok"}, longer={1: "for ninety days the shop is fifty thousand and thirty percent now"})
        m, _ = call(["the shop is fifty thousand", "ok"], one, two, [Pretend("c", {1: "the shop is fifty thousand", 2: "ok"})])
        self.assertEqual({r["value"] for r in end(m)["facts"][0]["readings"]}, {15000, 50000})
        self.assertEqual(only_the_line("for ninety days the shop is fifty thousand and thirty percent now", ["the shop is fifteen thousand"], "en"), "the shop is fifty thousand")

    def test_a_quiet_check_is_seen_by_nobody(self):
        t = "the price is nine thousand riyals"
        m, _ = call([t], Pretend("a", {1: t}, conf={"nine": 0.4}), Pretend("b", {1: t}), [Pretend("c", {1: t})])
        self.assertNotIn("fact.checking", kinds(m))
        self.assertEqual((end(m)["state"], end(m)["facts"][0]["ears"]), ("clear", 3))

    def test_numbers_and_time_of_the_messages(self):
        texts = {n: f"line {n} costs {n * 1000 + 15} dollars" for n in range(1, 6)}
        wrong = {**texts, 2: "line 2 costs 2050 dollars"}
        run = lambda: call(list(texts.values()), Pretend("a", wrong), Pretend("b", texts, ms=900), [Pretend("c", texts, ms=1200)])[0]
        m = run()
        self.assertEqual([x["seq"] for x in m], list(range(1, len(m) + 1)))
        self.assertEqual(sorted(x["at_ms"] for x in m), [x["at_ms"] for x in m])
        self.assertEqual(json.dumps(m), json.dumps(run()))
        c = read_call(m)
        self.assertEqual((c.lost, c.repeats, len(c.lines)), (0, 0, 5))
        self.assertEqual(read_call(m[:3] + m[4:]).lost, 1)

    def test_every_place_covers_its_words(self):
        m, _ = call(["we need ten days and fifteen percent now"], Pretend("a", {1: "we need days and fifty percent now"}), Pretend("b", {1: "we need ten days and fifteen percent now"}),
                    [Pretend("c", {1: "we need ten days and fifteen percent now"})])
        for x in m:
            rec = x["data"].get("line")
            for f in rec["facts"] if rec else []:
                a, b = from_u16(rec["shown"]["text"], f["in_shown"])
                words = rec["shown"]["text"][a:b]
                self.assertEqual(words, words.strip())
                self.assertTrue(words and (a == 0 or rec["shown"]["text"][a - 1] == " ") and (b == len(rec["shown"]["text"]) or rec["shown"]["text"][b] == " "), (rec["shown"]["text"], words))


class Judge(unittest.TestCase):
    def test_places_after_an_emoji(self):
        text = "ok 👍 خمسة آلاف ريال"
        a = text.index("خمسة")
        self.assertEqual(to_u16(text, a, len(text)), [a + 1, len(text) + 1])
        self.assertEqual(from_u16(text, to_u16(text, a, len(text))), (a, len(text)))
        with self.assertRaises(KeyError):
            from_u16(text, [4, 6])                       # in the middle of the emoji

    def test_the_app_may_cut_the_lines_where_it_wants(self):
        said = [{"clip": "A", "set": "s", "lang": "en", "start_ms": 1000, "end_ms": 2000, "truth": "the price is 500 dollars", "truth_facts": [["amount", 500, "dollar"]]},
                {"clip": "B", "set": "s", "lang": "en", "start_ms": 2600, "end_ms": 3600, "truth": "in ten days", "truth_facts": [["duration", 10, "day"]]},
                {"clip": "C", "set": "s", "lang": "en", "start_ms": 9000, "end_ms": 9900, "truth": "not on friday", "truth_facts": [["not", "not", None], ["weekday", "friday", None]]}]
        rec = lambda i, a, b, t: {"seq": i, "type": "line.settled", "at_ms": b + 900, "data": {"line": {"id": f"them-{i}", "side": "them", "rev": 1, "state": "clear", "start_ms": a, "end_ms": b, "lang": "en",
                                                                                                    "heard": {"text": t}, "shown": {"text": t}, "facts": []}}}
        rows, _ = score_rows(read_call([rec(1, 1000, 3500, "the price is 500 dollars in ten days")]), said, BASE)
        self.assertEqual([(r["clip"], r["heard"]) for r in rows], [("A+B", "the price is 500 dollars in ten days"), ("C", "")])
        got = bench_score.table(rows, ("lang",))[0]
        self.assertEqual((got["key facts said"], got["right"], got["wrong"], got["lost"]), (4, 2, 1, 1))      # the line that never came lost a "not"
        rows, _ = score_rows(read_call([rec(1, 6000, 7000, "for 900 dollars")]), [], BASE)
        self.assertEqual((rows[0]["clip"], bench_score.table(rows, ("lang",))[0]["never said"]), ("nothing was said", 1))

    def test_what_stands_opposite(self):
        read = lambda t, lang: key_facts.read(t, lang)
        text, other = "we can come friday", "we can't come friday"
        no = next(f for f in read(other, "en") if f.kind == "not")
        self.assertEqual(change(text, None, other, no, "en"), ((3, 6), (3, 6, "can't")))
        self.assertEqual(change(other, no, text, None, "en"), ((3, 8), (3, 8, "can")))


class Tape(unittest.TestCase):
    def test_a_clip_heard_early_is_the_clip_the_bench_cuts_out_of_its_tape(self):
        """To the sample: only then is an answer that was kept early the answer to the later question. Odd lengths, and one clip that is too loud."""
        r = np.random.default_rng(7)
        rows = [{"id": f"N009-en-{n}", "set": "round-009", "lang": "en", "text": f"line {n}", "facts": []} for n in range(5)]
        with tempfile.TemporaryDirectory() as d, mock.patch.object(tape, "SOUND", File(d)):
            clip = lambda row: File(d) / f"clean/round-009/en/{row['id']}.wav"
            for n, row in enumerate(rows):
                clip(row).parent.mkdir(parents=True, exist_ok=True)
                with wave.open(str(clip(row)), "wb") as w:
                    w.setnchannels(1), w.setsampwidth(2), w.setframerate(16000)
                    w.writeframes(np.concatenate([np.zeros(1000 + 7 * n), r.uniform(-1, 1, 16003 + 1237 * n) * (32767 if n == 3 else 9000)]).astype("<i2").tobytes())
            sound, lines = tape.tape(rows, "round-009", "en", "en", "clean")
            self.assertEqual(len(lines), 5)
            for line in lines:
                now, early = tape.cut(sound, line["start_ms"], line["end_ms"]), tape.alone(clip({"id": line["clip"]}))
                self.assertTrue(np.array_equal(now.astype("<i2"), early.astype("<i2")), line["clip"])


class LiveAndGlued(unittest.TestCase):
    def test_a_live_ear_says_itself_when_a_line_is_final(self):
        says = {1: "the price is nine thousand riyals"}
        at = lambda messages, kind: next(m["at_ms"] for m in messages if m["type"] == kind)
        for live, ms, final, settled in ((False, 1800, 700, 800), (True, 420, 420, 800), (True, 1800, 1800, 1800), (True, 7000, 7000, 7000)):
            with self.subTest(live=live, ms=ms):
                one, two = Pretend("a", says, ms=ms), Pretend("b", says)
                one.live = live
                m, items = call([says[1]], one, two)
                end_ms = items[0]["end_ms"]
                self.assertEqual((at(m, "line.final") - end_ms, at(m, "line.settled") - end_ms), (final, settled))
                self.assertEqual(end(m)["facts"][0]["state"], "clear")

    def test_a_live_ear_that_is_late_and_alone_never_settles_before_it_is_final(self):
        one = Pretend("a", {1: "the price is nine thousand riyals"}, ms=7000)
        one.live = True
        m, items = call(["the price is nine thousand riyals"], one, Pretend("b", {}))
        self.assertEqual(kinds(m)[:2], ["line.final", "line.settled"])
        self.assertEqual(end(m)["facts"][0]["state"], "not_checked")

    def test_an_engine_is_told_that_english_is_mixed_in(self):
        asked = []

        class Asks(Pretend):
            def hear(self, sound, lang, names=()):
                asked.append((self.engine, lang))
                return super().hear(sound, lang, names)
        a, b = Asks("a", {1: "yes"}), Asks("b", {1: "yes"})
        b.mixed = True
        sound, items = tape_of(["yes"])
        for mixed in (True, False):
            Path(sound, [{**items[0], "mixed": mixed}], a, b).run()
        self.assertEqual(asked, [("a", "en"), ("b", "en-mixed"), ("a", "en"), ("b", "en")])

    def test_a_word_stands_on_the_screen_as_the_rules_write_it(self):
        def rules(first, second, lang, *_more, **_names):
            s = path_full_settle(first, second, lang, {})
            s.shown = s.shown.replace("reals", "riyals")
            return s
        said = "the flat is not above 750 reals, we agreed for 10 days"
        with mock.patch("path_full.settle", rules):
            m, _ = call(["the flat is not above 750 riyals, we agreed for 10 days"], Pretend("a", {1: said}), Pretend("b", {1: said}))
            shown = end(m)["shown"]["text"]
            self.assertEqual((shown, end(m)["heard"]["text"]), (said.replace("reals", "riyals"), said))
            places = [slice(*from_u16(shown, f["in_shown"])) for f in end(m)["facts"]]
            self.assertEqual([shown[p] for p in places], ["not", "750", "10 days"])          # every place behind the longer word has moved
            other = said.replace("750", "950")                             # the value changes and the coin beside it is still written well
            m, _ = call([other.replace("reals", "riyals")], Pretend("a", {1: said}), Pretend("b", {1: other}), [Pretend("c", {1: other})])
            self.assertEqual(end(m)["shown"]["text"], other.replace("reals", "riyals"))
        with self.assertRaises(RuntimeError):
            written("nine riyals", "nine riyals more")

    # The rules write a "not" apart that an engine glued to a name (glued.rs). The Python reference does not do it yet, so a small one does it here.
    CITY = "كراتشي"

    def rules(self, first, second, lang, *_more, **_names):
        one, two = (t and t.replace("مو" + self.CITY, "مو " + self.CITY) for t in (first, second))
        s, word = path_full_settle(one, two, lang, {}), "م" + self.CITY
        if word in one or word in (two or ""):
            text = one if two is None else two                                 # the doubt stands at this place in ear 2's text, whichever ear wrote the word
            w = word if word in text else self.CITY
            f = key_facts.Fact("not", "not", None, w, text.index(w), text.index(w) + len(w))
            if two is None:
                s.quiet.append(f)
            else:
                s.doubts.append(key_facts.Doubt("not", None, f, "only second"))
                s.came_from, s.shown = "ear1", one
        return s

    def glued(self, one, two, more=()):
        import path_full
        path_full.one_ear.cache_clear()
        self.addCleanup(path_full.one_ear.cache_clear)
        with mock.patch("path_full.settle", self.rules):
            return call(["نروح مو " + self.CITY], one, two, more, lang="ar")

    def test_a_glued_not_is_written_apart_on_the_screen(self):
        for a, b in ((f"نروح مو{self.CITY}",) * 2, (f"نروح مو{self.CITY}", f"نروح مو {self.CITY}")):
            m, items = self.glued(Pretend("a", {1: a}), Pretend("b", {1: b}))
            self.assertEqual((end(m)["shown"]["text"], [(f["kind"], f["state"]) for f in end(m)["facts"]]), (f"نروح مو {self.CITY}", [("not", "clear")]))

    def test_a_glued_not_that_only_one_ear_heard_is_a_doubt_and_the_next_answer_is_read_the_same_way(self):
        m, _ = self.glued(Pretend("a", {1: f"نروح {self.CITY}"}), Pretend("b", {1: f"نروح مو{self.CITY}"}), [Pretend("c", {1: f"نروح مو{self.CITY}"})])
        self.assertIn("fact.checking", kinds(m))
        fact, = end(m)["facts"]
        self.assertEqual((fact["state"], end(m)["shown"]["text"]), ("clear", f"نروح مو {self.CITY}"))      # two of three heard it, once it is read apart

    def test_a_word_that_may_hold_a_not_gets_no_vote_from_the_same_word(self):
        may = f"نروح م{self.CITY}"
        m, _ = self.glued(Pretend("a", {1: f"نروح {self.CITY}"}), Pretend("b", {1: may}), [Pretend("c", {1: may})])
        fact, = end(m)["facts"]
        self.assertIn(fact["state"], ("ask", "unsure"))
        m, _ = self.glued(Pretend("a", {1: f"نروح {self.CITY}"}), Pretend("b", {1: may}, longer={1: f"نروح {self.CITY}"}), [Pretend("c", {1: f"نروح {self.CITY}"})])
        fact, = end(m)["facts"]
        self.assertEqual((fact["state"], end(m)["shown"]["text"]), ("clear", f"نروح {self.CITY}"))
        for a, b in ((may, may), (may, f"نروح {self.CITY}"), (f"نروح {self.CITY}", may)):
            with self.subTest(a=a, b=b):
                m, _ = self.glued(Pretend("a", {1: a}), Pretend("b", {1: b}, longer={1: f"نروح مو {self.CITY}"}), [Pretend("c", {1: f"نروح مو{self.CITY}"})])
                fact, = end(m)["facts"]
                self.assertEqual((fact["state"], end(m)["shown"]["text"]), ("clear", f"نروح مو {self.CITY}"))
                m, _ = self.glued(Pretend("a", {1: a}), Pretend("b", {1: b}, longer={1: f"نروح {self.CITY}"}), [Pretend("c", {1: f"نروح {self.CITY}"})])
                fact, = end(m)["facts"]
                self.assertNotIn(fact["state"], ("checking", "held"))
                self.assertNotIn("مو", end(m)["shown"]["text"])


class Processes(unittest.TestCase):
    """A toy engine says how many samples it got; a clip under 200 samples is an error, and every answer costs a cent. In LOG it writes + for a question
    after which more come in the same go, and . for the last one."""
    TOY = ("import json,sys,wave\nprint(json.dumps({'ready':True,'engine':'toy','family':'toy','langs':['en'],'settings':{'v':VERSION}}),flush=True)\n"
           "for l in sys.stdin:\n q=json.loads(l)\n n=wave.open(q['wav']).getnframes()\n open(LOG,'a').write('+' if q.get('more') else '.')\n"
           " print(json.dumps({'id':q['id'],'error':'too short','ms':3} if n<200 else {'id':q['id'],'text':f'{n} samples','words':[],'ms':7,'cost_usd':0.01}),flush=True)\n")

    def setUp(self):
        folder, turn = tempfile.TemporaryDirectory(), mock.patch.dict(os.environ, {one_model.HAS_IT: "1"})        # no test waits for a real model
        turn.start()
        self.addCleanup(turn.stop)
        self.addCleanup(folder.cleanup)
        self.d = File(folder.name)

    def ear(self, version=1, **more):
        spec = {"cmd": [sys.executable, "-c", self.TOY.replace("VERSION", str(version)).replace("LOG", repr(str(self.d / "log")))], **{k: v for k, v in more.items() if k in ("nominal_ms", "jobs", "together")}}
        return Ear("toy", spec, keep=self.d, purse=more.get("purse"))

    def ask(self, ear, *sizes, **more):
        for n in sizes:
            with self.assertRaises(Wanted):
                ear.hear(np.zeros(n), "en")
        ear.answer_all(**more)
        return [ear.hear(np.zeros(n), "en") for n in sizes]

    def test_answers_are_kept_and_errors_are_not(self):
        e = self.ear()
        self.assertEqual([x.get("text", x.get("error")) for x in self.ask(e, 300, 100)], ["300 samples", "too short"])
        self.assertEqual((e.asked, e.failed, e.about()["asked twice"], e.wanted), (3, 1, 1, {}))             # what failed is asked once more
        e = self.ear(nominal_ms=500)
        got = self.ask(e, 300, 100)[0]
        self.assertEqual((got["ms"], got["real_ms"], e.asked, e.reused), (500, 7, 1, 1))                   # only the error is asked again
        e = self.ear(version=2)
        self.ask(e, 300)
        self.assertEqual((e.asked, e.reused), (1, 0))                                                      # another version of the engine is another answer

    def test_an_engine_that_is_not_here_is_asked_again_when_it_failed_and_a_model_here_is_not(self):
        flaky = self.TOY.replace("if n<200 else", "if n<200 and open(LOG).read().count('.')<2 else")
        for more, asked, text in (({}, 2, "100 samples"), ({"nominal_ms": 500}, 1, None)):
            with self.subTest(more):
                (self.d / "log").unlink(missing_ok=True)
                e = Ear("toy", {"cmd": [sys.executable, "-c", flaky.replace("VERSION", repr(str(more))).replace("LOG", repr(str(self.d / "log")))], **more}, keep=self.d)
                got, = self.ask(e, 100)
                self.assertEqual((got.get("text"), e.asked, e.failed), (text, asked, int(text is None)))

    def test_three_errors_in_a_row_stop_the_run(self):
        with self.assertRaisesRegex(RuntimeError, "3 errors in a row, last: too short"):
            self.ask(self.ear(), 100, 101, 102, 103)

    def test_clips_that_always_fail_stop_no_run_that_works_otherwise(self):
        for together in (1, 2):
            with self.subTest(together=together):
                e = self.ear(version=together, together=together)
                got = self.ask(e, 300, 100, 101, 102, 103, 104, 301)
                self.assertEqual([x.get("text", x.get("error")) for x in got], ["300 samples", *["too short"] * 5, "301 samples"])
                self.assertEqual((e.failed, e.wanted), (5, {}))
                again = self.ear(version=together, together=together)                      # the next run finds only those open, and may not stop at once
                self.ask(again, 300, 100, 101, 102, 103, 104, 301)
                self.assertEqual((again.reused, again.failed), (2, 5))

    def test_an_engine_that_goes_down_stops_the_run(self):
        """It has answered before, and does not any more, whatever it is asked."""
        down = self.TOY.replace("if n<200 else", "if open(LOG).read().count('.')>2 else")
        e = Ear("toy", {"cmd": [sys.executable, "-c", down.replace("VERSION", "1").replace("LOG", repr(str(self.d / "log")))]}, keep=self.d)
        with self.assertRaisesRegex(RuntimeError, "3 errors in a row"):
            self.ask(e, *range(300, 320))
        self.assertEqual((self.d / "log").read_text(), "." * 6)                              # two answers, three errors, and the one it had answered before

    def test_counting_again_starts_no_engine(self):
        """Nor needs its key: every answer is there. With one new question it is started, and other settings are never mixed in."""
        self.ask(self.ear(), 300, 301)
        spec = self.ear().spec
        with mock.patch("ears.Process", side_effect=AssertionError("started")):
            e = Ear("toy", spec, keep=self.d)
            self.assertEqual([x["text"] for x in self.ask(e, 301, 300)], ["301 samples", "300 samples"])
            self.assertEqual((e.asked, e.reused, e.about()["engine"], e.about()["settings"], e.wanted), (0, 2, "toy", {"v": 1}, {}))
            with self.assertRaisesRegex(AssertionError, "started"):
                self.ask(e, 302)
            with self.assertRaisesRegex(AssertionError, "started"):                          # another program is asked itself
                self.ask(self.ear(version=2), 300)
        self.assertEqual(self.ask(Ear("toy", spec, keep=self.d), 300, 302)[1]["text"], "302 samples")
        file = self.d / "settings"
        moody = self.TOY.replace("VERSION", f"open({str(file)!r}).read()").replace("LOG", repr(str(self.d / "log")))
        file.write_text("old")
        one = lambda: Ear("moody", {"cmd": [sys.executable, "-c", moody]}, keep=self.d / "moody")
        self.ask(one(), 300)
        file.write_text("new")
        e = one()
        self.ask(e, 300)
        with self.assertRaisesRegex(RuntimeError, "other settings now"):
            self.ask(e, 301)
        e = one()
        self.ask(e, 300, 301)
        self.assertEqual((e.asked, e.about()["settings"]), (2, {"v": "new"}))

    def test_only_a_model_on_this_computer_waits_for_its_turn_and_only_for_something_new(self):
        import ears
        order = []

        class Turn:
            def __enter__(self):
                order.append("turn")

            def __exit__(self, *_):
                order.append("over")
        with mock.patch.object(ears, "turn", Turn):
            self.ask(self.ear(nominal_ms=500), 300)
            self.ask(self.ear(nominal_ms=500), 300)
            self.ask(self.ear(jobs=2), 301)
            self.assertEqual(order, ["turn", "over"])

    def test_the_turn_is_one_for_the_whole_computer(self):
        import fcntl
        import ears
        with mock.patch.object(ears, "WORK", self.d), mock.patch.dict(os.environ):
            os.environ.pop(one_model.HAS_IT)

            def is_free():
                with open(self.d / ".one-model.lock", "a") as f:
                    try:
                        fcntl.flock(f, fcntl.LOCK_EX | fcntl.LOCK_NB)
                    except BlockingIOError:
                        return False
                    return True
            with ears.turn():
                self.assertFalse(is_free())
            self.assertTrue(is_free())
            os.environ[one_model.HAS_IT] = "1"
            with ears.turn():
                self.assertTrue(is_free())                                                   # started under one_model.py: that one holds it

    def test_many_processes_give_the_same_answers(self):
        sizes = range(300, 340)
        self.assertEqual([x["text"] for x in self.ask(self.ear(jobs=4), *sizes)], [f"{n} samples" for n in sizes])

    def test_several_questions_in_one_go_give_the_same_answers(self):
        first = self.ask(self.ear(together=3), *range(300, 308))
        self.assertEqual([x["text"] for x in first], [f"{n} samples" for n in range(300, 308)])
        e = self.ear(together=3)                        # two are kept, and an error costs no other clip its answer
        self.assertEqual([x.get("text", x.get("error")) for x in self.ask(e, 300, 320, 100, 307, 321, 322)], ["300 samples", "320 samples", "too short", "307 samples", "321 samples", "322 samples"])
        self.assertEqual((e.asked, e.reused, e.failed, e.wanted), (5, 2, 1, {}))
        self.assertEqual((self.d / "log").read_text(), "++.++.+." + "++." + "+.")
        with self.assertRaisesRegex(RuntimeError, "4 errors in a row"):                                    # what was asked in one go is read to its end
            self.ask(self.ear(together=2), 100, 101, 102)

    def test_both_ways_of_asking_are_compared(self):
        ask = lambda *sizes: [(str(n), b"\0\0" * n, "en", ()) for n in sizes]
        spec = {"cmd": self.ear().spec["cmd"], "together": 3}
        got = compare("toy", spec, ask(300, 301, 302, 303))
        self.assertEqual((got["clips"], got["other words"], got["errors"], (self.d / "log").read_text()), (4, 0, 0, "....++.."))
        spec["cmd"] = [x.replace("f'{n} samples'", "f'{n} samples' + q.get('more', False) * '!'") for x in spec["cmd"]]
        self.assertEqual(compare("toy", spec, ask(300, 301, 302, 303))["other words"], 2)

    def test_the_time_is_over_and_the_next_run_goes_on(self):
        e = self.ear()
        with self.assertRaises(TimeOver):
            self.ask(e, 300, 301, stop_at=0)
        self.assertEqual((e.asked, len(e.wanted)), (0, 2))
        self.assertEqual(len(self.ask(self.ear(), 300, 301)), 2)

    def test_the_money_has_two_limits(self):
        file = self.d / "money.json"
        e = self.ear(purse=Purse(0.02, file))
        with self.assertRaises(MoneyOver):
            self.ask(e, *range(300, 310))
        self.assertEqual((e.asked, round(e.purse.spent, 2), round(e.purse.day(), 2)), (2, 0.02, 0.02))
        file.write_text(json.dumps({date.today().isoformat(): 5.0}))                                        # today's sum counts for every run
        e = self.ear(purse=Purse(1.0, file))
        with self.assertRaises(MoneyOver):
            self.ask(e, 320)
        self.assertEqual(e.asked, 0)

    def test_an_ear_that_dies_says_so(self):
        for cmd in ("print('{}')", "import sys; print('{\"ready\": true, \"engine\": \"x\", \"settings\": {}}', flush=True); sys.stdin.readline()"):
            e = Ear("dead", {"cmd": [sys.executable, "-c", cmd]}, keep=self.d)
            with self.assertRaises(RuntimeError):
                self.ask(e, 300)

    def test_the_way_collects_its_questions_and_gives_the_same_result(self):
        """The way with process ears needs a few passes, and ends with the messages it gives when every answer is there from the start."""
        truth = ["the price is nine thousand riyals", "fifty percent off", "we can't come"]
        says = {"a": ["the price is seven thousand riyals", "fifteen percent off", "we can come"], "b": truth, "c": [truth[0], "sixty percent off", truth[2]]}
        ways = lambda *ears: [Path(*tape_of(truth), ears[0], ears[1], [ears[2]])]
        want = ways(*(Pretend(n, {i: t for i, t in enumerate(says[n], 1)}) for n in "abc"))[0].run()
        code = ("import json,sys,wave,struct\nsays=" + repr(says) + "[sys.argv[1]]\nprint(json.dumps({'ready':True,'engine':sys.argv[1],'family':'t','langs':['en'],'settings':{}}),flush=True)\n"
                "for l in sys.stdin:\n q=json.loads(l)\n w=wave.open(q['wav'])\n f=w.readframes(w.getnframes())\n n=max(struct.unpack(f'<{len(f)//2}h',f))\n"
                " print(json.dumps({'id':q['id'],'text':says[n-1],'words':[],'ms':500}),flush=True)\n")
        ears = [Ear(n, {"cmd": [sys.executable, "-c", code, n]}, keep=self.d) for n in "abc"]
        passes = []

        def one_pass():
            w = ways(*ears)[0]
            passes.append(w)
            return w.run()
        self.assertEqual(json.dumps(complete(ears, one_pass)), json.dumps(want))
        self.assertEqual((len(passes), [e.asked for e in ears]), (3, [3, 6, 3]))                           # both ears, then the tries; ear 2 hears each doubt once more


if __name__ == "__main__":
    unittest.main()
