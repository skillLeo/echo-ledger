"""Tests with pretend judges and pretend translators: nobody is asked, the same answer every time.
    MADAD_STARTER=... python3 -m unittest test_translations   (from this folder)
Without MADAD_STARTER the tests of the key-fact reader are skipped and say so; the others get a pretend reader that never finds a mistake."""
import json
import re
import tempfile
import unittest
from collections import Counter
from contextlib import redirect_stdout
from io import StringIO
from pathlib import Path

import facts
import heard
import translations as t

try:
    facts.reader()
    READER = True
except SystemExit:
    READER = False
    facts.check = lambda said, translation, to: {"facts": len(said), "wrong": [], "added": []}
needs_the_rules = unittest.skipUnless(READER, "needs the rule files (MADAD_STARTER)")

TRUTH = {t.pair(r): r["truth"] for r in t.test_rows()}


def judge(text: str, says) -> str:
    """Answers a packet from its text alone, as a real judge has to. says(from, to, original, translation) gives the word."""
    a, b = (next(k for k, v in t.LANG.items() if v == x) for x in re.search(r"lines, (.+) to (.+)", text).groups())
    items = re.findall(r"^(\d+)\nORIGINAL: (.*)\nTRANSLATION: (.*)$", text, re.M)
    return "\n".join(json.dumps({"n": int(n), "why": "", "verdict": says(a, b, said, shown)}, ensure_ascii=False) for n, said, shown in items)


class Job(unittest.TestCase):
    def setUp(self):
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.d = Path(folder.name)

    def run_all(self, name, rows, one, two=None, third=None, test=None, judges="set 1", company="B"):
        """The whole way: packets, two answers for each, the third judge if needed, the result."""
        job = self.d / name
        t.start(job, rows, test)
        for k, says in enumerate((one, two or one), 1):
            for p in (job / "packets").glob("*.md"):
                (self.d / f"{p.stem}.{k}.jsonl").write_text(judge(p.read_text(encoding="utf-8"), says), encoding="utf-8")
        files = [self.d / f"{p.stem}.{k}.jsonl" for p in (job / "packets").glob("*.md") for k in (1, 2)]
        result, more = t.take(job, files, judges, company)
        self.third = len(more)
        if result is None:
            for p in map(Path, more):
                (self.d / f"{p.stem}.3.jsonl").write_text(judge(p.read_text(encoding="utf-8"), third), encoding="utf-8")
            result, _ = t.take(job, files + [self.d / f"{Path(p).stem}.3.jsonl" for p in more], judges, company)
        return result


def knows(a, b, said, shown):
    return TRUTH[a, b, said, shown]


def lines(kinds=None, sign="=", **more):
    """A translator made of the known lines: sign "=" is a perfect one, "-" makes the mistake of every line."""
    return [{"engine": "pretend", "company": "A", "from": a, "to": b, "said": s[a]["="][0], "translation": s[b][sign][0], "facts": s["facts"], "words": "true", "sound": t.WRITTEN, **more}
            for s in t.known() if kinds is None or s["kind"] in kinds for a, b in (w.split("-") for w in t.WAYS)]


class TheKnownLines(unittest.TestCase):
    def test_every_direction_has_enough_and_a_third_is_wrong(self):
        rows = t.test_rows()
        for way in t.WAYS:
            mine = [r for r in rows if f"{r['from']}-{r['to']}" == way]
            n = Counter(r["truth"] for r in mine)
            self.assertEqual((len(mine), n["wrong"]), (72, 24))
            self.assertGreaterEqual(n["small"], 6)
            self.assertEqual(set(Counter(r["kind"] for r in mine if r["truth"] == "wrong").values()), {3})
            self.assertEqual(sum(r["said"] == r["translation"] for r in mine), 1)          # one line is left in the first language

    def test_every_line_is_complete(self):
        for s in t.known():
            for lang in t.LANG:
                self.assertEqual((len(s[lang]["="]) + len(s[lang]["~"]), len(s[lang]["-"])), (2, 1), (s["id"], lang))
                self.assertEqual(len({*s[lang]["="], *s[lang]["~"], *s[lang]["-"]}), 3, (s["id"], lang))


    def test_the_hard_set_is_large_enough_without_the_unsure_lines(self):
        rows = t.test_rows("hard")
        for way in t.WAYS:
            mine = [r for r in rows if f"{r['from']}-{r['to']}" == way]
            self.assertEqual(len(mine), 117)
            n = Counter(r["truth"] for r in mine if r["sure"])
            self.assertGreaterEqual((n["wrong"] >= 72, n["same"] >= 36), (True, True), (way, n))      # 72 of 72 is what a range from 95 to 100 needs
            self.assertEqual({(k, Counter(r["truth"] for r in mine if r["kind"] == k)["wrong"]) for k in {r["kind"] for r in mine}}, {(k, 6) for k in {r["kind"] for r in mine}})

    def test_every_hard_line_is_complete(self):
        for s in t.known("hard"):
            self.assertEqual({len(s[lang]["="]) for lang in t.LANG}, {1}, s["id"])
            self.assertEqual(sorted(len(s[lang]["+"]) - len(s[lang]["-"]) for lang in t.LANG), [-1, -1, 1], s["id"])
            self.assertEqual({len({*s[lang]["="], *s[lang]["+"], *s[lang]["-"]}) for lang in t.LANG}, {2}, s["id"])
        said = [s[lang]["="][0] for which in t.SETS for s in t.known(which) for lang in t.LANG]
        self.assertEqual([x for x, n in Counter(said).items() if n > 1], [])

    def test_two_prices_change_places_in_every_direction(self):
        """Three lines are right, in three the prices changed places, in three one price or one coin is wrong."""
        lines = t.known("money")
        for s in lines:
            self.assertEqual(sorted(len(s[lang]["+"]) - len(s[lang]["-"]) for lang in t.LANG), [-1, -1, 1], s["id"])
            self.assertEqual({len({*s[lang]["="], *s[lang]["+"], *s[lang]["-"]}) for lang in t.LANG}, {2}, s["id"])
            self.assertEqual((len(s["facts"]), len({unit for _, _, unit in s["facts"]})), (2, 2), s["id"])
        for lang in t.LANG:
            self.assertEqual((len(lines), sum(bool(s[lang]["+"]) for s in lines)), (9, 3), lang)
        # the prices have changed places: the same words in another order. In the English of 207 only the two coins have
        over = lambda s, lang: s[lang]["-"] and Counter(re.findall(r"\w+", s[lang]["-"][0])) == Counter(re.findall(r"\w+", s[lang]["="][0]))
        self.assertEqual({lang: sum(bool(over(s, lang)) for s in lines) for lang in t.LANG}, {"ar": 3, "ur": 3, "en": 4})
        rows = t.test_rows("money")
        for way in t.WAYS:
            mine = [r for r in rows if f"{r['from']}-{r['to']}" == way]
            self.assertEqual((len(mine), Counter((r["kind"] == "two-prices", r["truth"] == "wrong") for r in mine)), (27, {(True, True): 6, (True, False): 3, (False, True): 6, (False, False): 12}))

    @needs_the_rules
    def test_only_a_judge_sees_prices_that_changed_places(self):
        rows = [r for r in t.test_rows("money") if r["kind"] == "two-prices"]
        seen = Counter((r["to"], bool(facts.check(r["facts"], r["translation"], r["to"])["wrong"])) for r in rows if r["truth"] == "wrong")
        self.assertEqual(seen, {(to, found): 6 for to in t.LANG for found in (True, False)})
        self.assertEqual([r["translation"] for r in rows if r["truth"] != "wrong" and any(facts.check(r["facts"], r["translation"], r["to"])[k] for k in ("wrong", "added"))], [])

    def test_the_rule_does_not_give_the_answers(self):
        """An example of the rule that is also a known line would test whether a judge can read, not whether he can judge."""
        rule = (t.HERE / "RULE.md").read_text(encoding="utf-8")
        text = "".join((t.HERE / f).read_text(encoding="utf-8").lower() for f in t.SETS.values())
        examples = [x for x in re.findall(r'"([^"]+)"', rule) if len(x.split()) > 1 and not x.startswith("a ")] + re.findall(r"\d[\d,:]{2,}", rule)
        self.assertGreater(len(examples), 6)
        self.assertEqual([x for x in examples if x.lower() in text and x not in ("at least", "God willing")], [])


class Packets(Job):
    def test_a_packet_gives_nothing_away(self):
        rows = [{**r, "engine": e} for r in lines() for e in ("Bravo", "Zulu")] + [{**r, "engine": "Zulu", "translation": r["translation"] + " x"} for r in lines(("who",))]
        t.start(self.d / "j", rows, None)
        whole = [p.read_text(encoding="utf-8") for p in (self.d / "j/packets").iterdir()]
        for text in whole:
            for word in ("Bravo", "Zulu", "pretend", "known", "true words", "heard words", "third judge"):
                self.assertNotIn(word, text)
            said = re.findall(r"^ORIGINAL: (.*)$", text, re.M)
            self.assertEqual(len(said), len(set(said)))                     # never two translations of one line side by side
            self.assertLessEqual(len(said), t.SIZE)
        self.assertEqual(sum(len(re.findall("^ORIGINAL:", x, re.M)) for x in whole), 6 * (72 + 9))      # the same translation of two engines is read once
        self.assertEqual({p.name for p in (self.d / "j").iterdir()}, {"packets", "private"})

    def test_the_test_looks_like_every_other_packet(self):
        t.start(self.d / "a", t.test_rows(), "first")
        t.start(self.d / "b", lines(), None)
        head = lambda job: {re.sub(r"Packet \w+: \d+ lines|from 1 to \d+", "", p.read_text(encoding="utf-8").split("\n1\nORIGINAL")[0]) for p in (self.d / job / "packets").iterdir()}
        self.assertEqual(head("a"), head("b"))
        self.assertEqual(len(list((self.d / "a/packets").iterdir())), 12)
        t.start(self.d / "c", t.test_rows("hard"), "hard")
        self.assertEqual(head("a"), head("c"))
        self.assertEqual(len(list((self.d / "c/packets").iterdir())), 18)
        t.start(self.d / "d", t.test_rows("money"), "money")
        self.assertEqual(head("a"), head("d"))
        self.assertEqual(len(list((self.d / "d/packets").iterdir())), 6)

    def test_a_job_is_never_written_over(self):
        t.start(self.d / "a", lines(("who",)), None)
        with self.assertRaises(SystemExit):
            t.start(self.d / "a", lines(("who",)), None)


class Answers(Job):
    def file(self, text):
        p = self.d / "X.1.jsonl"
        p.write_text(text, encoding="utf-8")
        return p

    def test_words_around_the_answer_do_not_matter(self):
        got = t.read_answers(self.file('Here it is:\n```json\n{"n": 1, "why": "", "verdict": "Same"}\n{"n": 2, "why": "50 for 15", "verdict": "wrong"},\n```'), 2)
        self.assertEqual([a["verdict"] for a in got], ["same", "wrong"])

    def test_a_list_is_taken_as_well(self):
        two = [{"n": 1, "why": "a { in the reason", "verdict": "same"}, {"n": 2, "why": "", "verdict": "missing"}]
        for text in (json.dumps(two), json.dumps(two, indent=2), json.dumps({"answers": two}), "```json\n" + json.dumps({"answers": two}, indent=2) + "\n```"):
            self.assertEqual([a["verdict"] for a in t.read_answers(self.file(text), 2)], ["same", "missing"])
        with self.assertRaisesRegex(SystemExit, "no answer for 2"):
            t.read_answers(self.file(json.dumps({"answers": two})[:-20]), 2)                # cut off in the middle

    def test_a_hole_is_never_filled(self):
        good = '{"n": 1, "why": "", "verdict": "same"}\n'
        for text, why in ((good, "no answer for 2"), (good + '{"n": 2, "verdict": "fine"}', "no such number or word"), (good + '{"n": 1, "verdict": "wrong"}\n{"n": 2, "verdict": "same"}', "two answers for 1"),
                          (good + '{"n": 2, "verdict": "same"}\n{"n": 3, "verdict": "same"}', "no such number"), (good + '{"n": 2, "verdict": "same"', "no answer for 2")):
            with self.subTest(why), self.assertRaisesRegex(SystemExit, why):
                t.read_answers(self.file(text), 2)

    def test_both_judges_must_have_read_everything(self):
        t.start(self.d / "j", lines(("who",)), None)
        p = next((self.d / "j/packets").iterdir())
        f = self.d / f"{p.stem}.1.jsonl"
        f.write_text(judge(p.read_text(encoding="utf-8"), lambda *_: "same"), encoding="utf-8")
        with self.assertRaisesRegex(SystemExit, "two answer files"):
            t.take(self.d / "j", [f], "set 1", "B")
        with self.assertRaisesRegex(SystemExit, "no packet"):
            t.take(self.d / "j", [self.file("")], "set 1", "B")

    def test_the_third_judge_sees_only_what_is_open(self):
        rows = lines(("who",))
        odd = {t.pair(r) for r in rows if r["to"] == "ur"}
        strict = lambda *p: "wrong" if p in odd else "small"
        result = self.run_all("j", rows, lambda *_: "same", strict, third=lambda *_: "missing")
        self.assertEqual(self.third, 2)                                                 # ar-ur and en-ur
        self.assertEqual(Counter(r["verdict"] for r in result["rows"]), {"wrong": 18, "small": 36})
        self.assertEqual({len(r["votes"]) for r in result["rows"] if r["to"] == "ur"}, {3})
        first, third = ({p.name for p in (self.d / "j" / x).iterdir()} for x in ("packets", "packets-third"))
        self.assertFalse(first & third)                                                 # every line was open, so the text is the same: the name is not
        self.assertNotIn("third judge", next((self.d / "j/packets-third").iterdir()).read_text(encoding="utf-8"))

    def test_nobody_changes_an_answer_after_the_third_judge_was_asked(self):
        rows = [r for r in lines(("who",)) if (r["from"], r["to"]) == ("ar", "en")]
        t.start(self.d / "j", rows, None)
        p = next((self.d / "j/packets").iterdir())
        files = [self.d / f"{p.stem}.{k}.jsonl" for k in (1, 2)]
        say = lambda f, odd: f.write_text("\n".join(json.dumps({"n": n, "verdict": "wrong" if n == odd else "same"}) for n in range(1, 10)), encoding="utf-8")
        say(files[0], 1), say(files[1], 0)
        self.assertEqual(len(t.take(self.d / "j", files, "set 1", "B")[1]), 1)
        self.assertEqual(len(t.take(self.d / "j", files, "set 1", "B")[1]), 1)                # asked again: the same packet, no new one
        say(files[0], 2)
        with self.assertRaisesRegex(SystemExit, "has changed"):
            t.take(self.d / "j", files, "set 1", "B")

    def test_an_empty_translation_is_missing_and_nobody_reads_it(self):
        rows = lines(("who",))
        result = self.run_all("j", [{**r, "translation": ""} if r["to"] == "en" else r for r in rows], lambda *_: "same")
        self.assertEqual({g["way"]: (g["right"]["count"], g["missing"]) for g in result["ways"]}["ar-en"], (0, 9))


class TheJudgesAreJudged(Job):
    def test_good_ones_pass(self):
        r = self.run_all("j", t.test_rows(), knows, test="first")
        self.assertEqual({w: (x["passed"], x["wrong ones found"]["of 100"], x["right ones called wrong"]["count"]) for w, x in r["ways"].items()}, {w: (True, 100.0, 0) for w in t.WAYS})

    def test_two_missed_or_three_false_ones_are_too_many(self):
        for wrong, false, passed in ((1, 2, True), (2, 0, False), (0, 3, False)):
            miss = {p for w in t.WAYS for p in [p for p, x in TRUTH.items() if "-".join(p[:2]) == w and x == "wrong"][:wrong]}
            harsh = {p for w in t.WAYS for p in [p for p, x in TRUTH.items() if "-".join(p[:2]) == w and x == "same"][:false]}
            with self.subTest((wrong, false)):
                r = self.run_all(f"j{wrong}{false}", t.test_rows(), lambda *p: "same" if p in miss else "wrong" if p in harsh else TRUTH[p], test="first")
                self.assertEqual({x["passed"] for x in r["ways"].values()}, {passed})

    def test_judges_who_always_say_the_same_word_fail(self):
        for which in t.SETS:
            for word in t.WORDS:
                r = self.run_all(which + word, t.test_rows(which), lambda *_: word, test=which)
                self.assertEqual({x["passed"] for x in r["ways"].values()}, {False})

    def test_a_line_the_writer_was_not_sure_of_does_not_count(self):
        rows = t.test_rows("hard")
        turned = {t.pair(r): r["truth"] if r["sure"] else "same" if r["truth"] == "wrong" else "wrong" for r in rows}
        r = self.run_all("j", rows, lambda *p: turned[p], test="hard")
        self.assertEqual({(x["passed"], x["wrong ones found"]["of 100"], x["right ones called wrong"]["count"]) for x in r["ways"].values()}, {(True, 100.0, 0)})
        self.assertEqual(sum(len(x["wait for a native speaker"]) for x in r["ways"].values()), sum(not x["sure"] for x in rows))

    def test_every_set_has_to_be_taken_and_passed(self):
        way = lambda ok: {"ways": {w: {"passed": ok or w != "ar-en"} for w in t.WAYS}}
        ways = lambda tests: {w for w, x in t.passed(tests)["ways"].items() if x["passed"]}
        everything = {name: way(True) for name in t.SETS}
        self.assertEqual(ways(everything), set(t.WAYS))
        self.assertEqual(ways(None), set())
        for name in t.SETS:
            self.assertEqual(ways({k: v for k, v in everything.items() if k != name}), set())              # one set was never given to them
            self.assertEqual(ways({**everything, name: way(False)}), set(t.WAYS) - {"ar-en"})

    def test_the_command_shows_no_number_before_every_set_is_passed(self):
        """The whole way with the command itself, one set after the other."""
        def job(*start):
            with redirect_stdout(StringIO()):
                t.main(start)
                for k in (1, 2):
                    for p in (Path(start[1]) / "packets").glob("*.md"):
                        (self.d / f"{p.stem}.{k}.jsonl").write_text(judge(p.read_text(encoding="utf-8"), lambda *p: known.get(p, "same")), encoding="utf-8")
                t.main(["answers", start[1], *(str(self.d / f"{p.stem}.{k}.jsonl") for p in (Path(start[1]) / "packets").glob("*.md") for k in (1, 2)), "--judges", "J", "--company", "B"])
        known = {t.pair(r): r["truth"] for which in t.SETS for r in t.test_rows(which)}
        rows = self.d / "rows.jsonl"
        rows.write_text("".join(json.dumps(r, ensure_ascii=False) + "\n" for r in lines(("who",))), encoding="utf-8")
        job("packets", str(self.d / "real"), str(rows))
        for which in ("none", *t.SETS):
            if which != "none":
                job("test", str(self.d / which), "--set", which)
            out = StringIO()
            with redirect_stdout(out):
                t.main(["line", str(self.d / "real")])
            self.assertEqual(out.getvalue().count(" of 100 "), 6 if which == list(t.SETS)[-1] else 0, which)


class TheTranslators(Job):
    def words(self, *p):
        return self.word[p]

    def ask(self, name, rows, word):
        self.word = {t.pair(r): word(r) for r in rows}
        return self.run_all(name, rows, self.words)

    def test_a_perfect_one_gets_100(self):
        r = self.ask("j", lines(), lambda r: "same")
        self.assertEqual({g["right"]["of 100"] for g in r["ways"]}, {100.0})
        self.assertEqual(len(r["ways"]), 6)

    def test_one_that_changes_every_price_gets_0(self):
        rows = [r for r in lines(("number",), "-") if r["facts"][0][0] == "amount"]
        r = self.ask("j", rows, lambda r: "wrong")
        self.assertEqual({(g["right"]["of 100"], g["way"]) for g in r["ways"]}, {(0.0, w) for w in t.WAYS})

    @needs_the_rules
    def test_the_reader_sees_every_changed_price_without_a_judge(self):
        rows = [r for r in lines(("number",), "-") if r["facts"][0][0] == "amount"]
        self.assertGreaterEqual(len(rows), 12)
        self.assertEqual([r["translation"] for r in rows if not facts.check(r["facts"], r["translation"], r["to"])["wrong"]], [])

    @needs_the_rules
    def test_one_that_loses_every_not_is_caught_in_every_line(self):
        rows = [r for r in lines(("not",), "-") if not re.search("without|بدون|بغیر", r["translation"], re.I)]
        self.assertGreaterEqual(len(rows), 48)
        self.assertEqual([r["translation"] for r in rows if ["not", "not", None] not in facts.check(r["facts"], r["translation"], r["to"])["wrong"]], [])

    @needs_the_rules
    def test_what_the_reader_counts(self):
        ask = lambda said, text, to="en": {k: v for k, v in facts.check(said, text, to).items() if k != "facts"}
        clean = {"wrong": [], "added": []}
        self.assertEqual(ask([["amount", 500, "dollar"], ["weekday", "friday", None]], "On Friday we pay $500"), clean)                       # another order of two different things
        self.assertEqual(ask([["amount", 500, "dollar"], ["amount", 300, "dollar"]], "300 dollars now and 500 dollars later")["wrong"], [["amount", 500, "dollar"], ["amount", 300, "dollar"]])
        self.assertEqual(ask([["amount", 9000, "riyal"]], "it is 9,000")["wrong"], [["amount", 9000, "riyal"]])                                 # the coin is lost
        self.assertEqual(ask([], "we can't come")["added"], [["not", "not", None]])
        self.assertEqual(ask([["not", "not", None]], "ما نقدر نجي ولا ندفع", "ar"), clean)                                                      # one "not" may become two

    def test_two_numbers_and_never_one(self):
        rows = lines(("who",)) + lines(("who",), "-", words="heard", sound="computer voices")
        wrong = {t.pair(r) for r in rows if r["words"] == "heard"}
        r = self.ask("j", rows, lambda r: "wrong" if t.pair(r) in wrong else "same")
        self.assertEqual({(g["words"], g["right"]["of 100"]) for g in r["ways"]}, {("true", 100.0), ("heard", 0.0)})


    def test_a_sentence_counts_once_however_often_it_stands_there(self):
        one = [r for r in lines(("who",)) if (r["from"], r["to"]) == ("ar", "en")]
        rows = one[:1] * 300 + [{**one[0], "said": f" {one[0]['said'].rstrip('.')} "}]
        g, = self.ask("j", rows, lambda r: "same")["ways"]
        self.assertEqual((g["right"], g["the same sentence again"]), ({"of 100": 100.0, "count": 1, "of": 1, "range": [2.5, 100.0]}, 300))
        self.assertIn("300 rows with a sentence that is there already", t.table({"test": None, "ways": [g]}))
        g, = self.ask("k", one, lambda r: "same")["ways"]
        self.assertEqual((g["right"]["of"], g["the same sentence again"]), (9, 0))

    def test_of_two_translations_of_one_sentence_the_worst_one_counts(self):
        one = next(r for r in lines(("who",)) if (r["from"], r["to"]) == ("ar", "en"))
        other = {**one, "translation": one["translation"] + " x"}
        for rows in ([one, other], [other, one]):
            g, = self.ask(f"j{rows[0] is one}", rows, lambda r: "wrong" if r is other else "same")["ways"]
            self.assertEqual((g["right"]["count"], g["right"]["of"], g["wrong"]), (0, 1, 1))
        g = self.ask("k", [one, {**other, "engine": "another"}], lambda r: "wrong" if r is not one else "same")["ways"]
        self.assertEqual(sorted((x["engine"], x["right"]["count"], x["right"]["of"]) for x in g), [("another", 0, 1), ("pretend", 1, 1)])       # each engine for itself


class TheLine(Job):
    def result(self, judges="set 1", company="B", **more):
        return self.run_all(f"r{judges}{company}{more}", lines(("number",), **more), lambda *_: "same", judges=judges, company=company)

    def test_no_number_without_a_test(self):
        tested = self.run_all("t", t.test_rows(), knows, test="first")
        result = self.result()
        self.assertNotIn("of 100", t.line(result, None))
        tested["ways"]["ar-ur"]["passed"] = False
        cells = {c.split(",")[0]: c for c in t.line(result, tested).split("<br>")}
        self.assertIn("100 of 100 (9 of 9, range 66 to 100)", cells["ar-en"])
        self.assertIn("no number", cells["ar-ur"])
        self.assertNotIn("of 100", cells["ar-ur"])

    def test_nobody_judges_his_own_house(self):
        tested = self.run_all("t", t.test_rows(), knows, test="first")
        self.assertNotIn("of 100", t.line(self.result(company="A"), tested))
        self.assertNotIn("of 100", t.line(self.result(company="?"), tested))

    def test_every_number_says_its_range_and_where_the_words_came_from(self):
        tested = self.run_all("t", t.test_rows(), knows, test="first")
        for more in ({}, {"words": "heard", "sound": "computer voices"}):
            for c in t.line(self.result(**more), tested).split("<br>"):
                self.assertRegex(c, r"(written sentences|computer voices): [\d.]+ of 100 \(\d+ of \d+, range \d+ to \d+\)")
                self.assertNotIn("accura", c.lower())

    def test_the_test_of_the_judges_is_no_result(self):
        self.run_all("t", t.test_rows(), knows, test="first")
        with self.assertRaisesRegex(SystemExit, "nothing about a translator"):
            t.main(["line", str(self.d / "t")])

    def test_heard_words_need_their_sound(self):
        with self.assertRaises(SystemExit):
            t.checked({"from": "ar", "to": "en", "said": "x", "translation": "y", "words": "heard"}, "row")

    def test_the_range(self):
        for k, n, lo, hi in ((24, 24, 85.8, 100), (0, 300, 0, 1.2), (55, 60, 81.6, 97.2), (0, 0, 0, 100)):
            self.assertEqual([round(x, 1) for x in t.span(k, n)], [lo, hi])


class TheLinesOfARound(unittest.TestCase):
    ROWS = [{"id": f"N1-{t}-{n:03}", "lang": t.removeprefix("locked-").split("-")[0], "talk": t, "text": f"{t} {n}", "facts": []}
            for t in ("ar", "ar-en", "en", "locked-ar", "locked-ar-en") for n in range(50)]

    def test_a_third_is_mixed_and_nothing_locked_is_taken(self):
        for way, talks in (("ar-ur", {"ar": 20, "ar-en": 10}), ("en-ur", {"en": 30})):
            got = heard.pick(self.ROWS, way, 30)
            self.assertEqual({t: sum(r["talk"] == t for r in got) for t in {r["talk"] for r in got}}, talks)
            self.assertEqual((got, len({r["id"] for r in got})), (heard.pick(self.ROWS, way, 30), 30))
        self.assertEqual(len(heard.pick(self.ROWS, "ar-en", 500)), 100)          # no more than there are
        self.assertEqual(heard.pick(self.ROWS, "ur-en", 30), [])

    def test_a_row_can_go_to_the_judges_also_when_the_engine_failed(self):
        for got, text in (({"text": "x", "translation": "The price is 9.", "translated_ms": 700}, "The price is 9."), ({"error": "network"}, "")):
            row = heard.row_for(self.ROWS[0], "ar-en", got, "soniox-live", "Soniox")
            self.assertEqual((t.checked(row, "row 1")["translation"], row["words"], row["said"]), (text, "heard", "ar 0"))


if __name__ == "__main__":
    unittest.main()
