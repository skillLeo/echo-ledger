"""Tests with pretend engines: no key, no net, nothing is paid.
    MADAD_STARTER=... python3 -m unittest test_match   (from this folder)
Without MADAD_STARTER a simple counter for English takes the place of the bench's rules, and the test of the real ones is skipped and says so."""
import hashlib
import json
import math
import os
import re
import socket
import struct
import subprocess
import sys
import tempfile
import threading
import unittest
import wave
from array import array
from contextlib import redirect_stderr, redirect_stdout
from difflib import SequenceMatcher
from io import StringIO
from pathlib import Path
from types import SimpleNamespace as Thing

HERE = Path(__file__).resolve().parent
SENTENCES = 48


# ---------------------------------------------------------------- the pretend drivers: this file is also the program they are
def drivers() -> list[dict]:
    rate = {"sound": {"per_hour": 360_000, "min_billed_ms": 0, "terms_per_hour": 0, "per_term": 0}}
    one = lambda i, **more: {"id": i, "kind": "engine", "built": True, "needs": [], "family": i, "models": [i], "languages": ["en"], "key_env": "PRETEND_KEY", "price": {"rate": rate, "read_on": "2026-12-25"}, **more}
    return [*(one(i) for i in ("usual", "second", "same", "perfect", "empty", "prices", "nots", "hole", "fails", "dies")), one("steps", price={"rate": {"steps": {"per_hour": 540_000, "step_ms": 1000}}, "read_on": "2026-12-25"}),
            one("twin", family="usual"), one("trains", needs=["the vendor's opt-out from training, then --opted-out"]), one("later", needs=["a driver"])]


def pretend(args: list[str]) -> int:
    if args == ["--list"]:
        print("\n".join(map(json.dumps, drivers())))
        return 0
    name = args[args.index("--engine") + 1]
    said = json.loads(Path(os.environ["PRETEND_SAID"]).read_text(encoding="utf-8"))
    row = next(d for d in drivers() if d["id"] == name)
    print(json.dumps({"ready": True, "engine": name, "family": row["family"], "langs": ["en"], "settings": {"with_english": "--with-english" in args}}), flush=True)
    for n, line in enumerate(sys.stdin):
        x = json.loads(line)
        with open(os.environ["PRETEND_SAID"] + ".asked", "a", encoding="utf-8") as f:
            f.write(f"{name}\n")
        with wave.open(x["wav"]) as w:
            sound = w.readframes(w.getnframes())
        text = said[hashlib.sha256(sound).hexdigest()[:16]]
        if name == "dies" and n == 2:
            return 1
        if name == "fails" or name == "hole" and " 507 " in text["true"]:
            print(json.dumps({"id": x["id"], "error": "timeout", "ms": 4000}), flush=True)
            continue
        print(json.dumps({"id": x["id"], "text": text.get(name, text["true"]), "words": [], "ms": 500 + n, "cost_usd": match.price(row["price"]["rate"], len(sound) // 32)}), flush=True)
    return 0


sys.path.insert(0, str(HERE))
sys.dont_write_bytecode = True
RULES = bool(os.environ.get("MADAD_STARTER"))
EMPTY = tempfile.TemporaryDirectory()
if not RULES:
    # the bench reads its folders only when the rule files are there; the money and the processes need none of the rules
    Path(EMPTY.name, "key_facts.py").write_text("")
    os.environ["MADAD_STARTER"] = EMPTY.name
os.environ["MADAD_BENCH_WORK"] = str(Path(EMPTY.name, "work"))          # never the real one: it holds the money of the day
import live_ear  # noqa: E402
import match  # noqa: E402
import winner  # noqa: E402

needs_the_rules = unittest.skipUnless(RULES, "needs the rule files (MADAD_STARTER)")


def tearDownModule():
    EMPTY.cleanup()


class Simple:
    """Counts English lines with a price or a "not" in them. Where two ears say another number, the first one wears a red line."""
    share = staticmethod(lambda k, n, different=None: {"%": round(100 * k / n, 1), "from": 0, "to": 100, "good": k, "of": n} if n else None)
    one_in_100 = staticmethod(lambda bad, shown, different=None: f"{bad} of {shown}")
    text = staticmethod(lambda v: "" if v is None else f"{v['%']} ({v['of']})" if isinstance(v, dict) else str(v))

    def judge(self, row):
        a, b = ([w.strip(".").lower() for w in row[k].split()] for k in ("truth", "heard"))
        same = sum(m.size for m in SequenceMatcher(None, a, b, autojunk=False).get_matching_blocks())
        numbers, facts = [w for w in b if w.isdigit()], []
        for kind, value, _ in row["truth_facts"]:
            good = str(value) in numbers if kind == "amount" else "not" in b
            red = bool(row["marked"])
            facts.append(Thing(kind=kind, said=value, red=red, verdict="right" if good else "marked" if red else "wrong" if kind == "not" or numbers else "lost"))
        return Thing(words=len(a), wrong_words=len(a) - same, facts=facts)

    def together(self, c, first, second):
        number = lambda x: re.findall(r"\d+", x.get("text", ""))
        return [{"clip": c["id"], "lang": c["lang"], "truth": c["text"], "truth_facts": c["facts"], "words": c["words"], "heard": first["text"], "marked": [[0, 1]] if number(first) != number(second) else [], "condition": c["sound"]}]


def said_by_all(i: int) -> dict[str, str]:
    """What every pretend engine writes for sentence i."""
    true = f"The desk costs {500 + i} dollars." if i % 2 else f"We can not send table {('one', 'two', 'three', 'four')[i // 2 % 4]} before {('spring', 'summer', 'autumn', 'winter', 'Easter', 'Ramadan')[i // 8]}."
    usual = true.replace("send table", "sent cable") if not i % 2 else true.replace("507", "570")
    return {"true": true, "usual": usual, "same": usual, "second": true, "empty": "", "prices": re.sub(r"\d+", lambda m: str(int(m[0]) + 100), true), "nots": true.replace("can not", "can")}


class Match(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        """Forty-eight sentences, every one a clip of another length: the open ones in English, the same number locked."""
        cls.folder = tempfile.TemporaryDirectory()
        cls.addClassCleanup(cls.folder.cleanup)
        cls.d = Path(cls.folder.name)
        work = Path(os.environ["MADAD_BENCH_WORK"])
        (work / "rounds").mkdir(parents=True, exist_ok=True)
        rows, table, said = [], {"en": {"clean": {}}, "locked-en": {"clean": {}}}, {}
        for kind in table:
            for i in range(SENTENCES):
                text = said_by_all(i)
                sid = f"N901-{'locked-' if kind != 'en' else ''}en-{i:03}"
                path = cls.d / f"clips/901/{kind}/clean/{sid}.wav"
                path.parent.mkdir(parents=True, exist_ok=True)
                with wave.open(str(path), "wb") as w:
                    w.setnchannels(1), w.setsampwidth(2), w.setframerate(16000)
                    w.writeframes(array("h", [1000 + i + 100 * (kind != "en")] * (16 * (900 + 10 * i))).tobytes())
                sha = match.checksum(path)
                table[kind]["clean"][sid], said[sha] = sha, text
                facts, words = ([["amount", 500 + i, "dollar"]], [f"{500 + i} dollars"]) if i % 2 else ([["not", "not", None]], ["not"])
                rows.append({"id": sid, "set": "round-901", "lang": "en", "talk": kind, "text": text["true"], "facts": facts, "words": words})
        (work / "rounds/901.jsonl").write_text("".join(json.dumps(r) + "\n" for r in rows), encoding="utf-8")
        cls.list = cls.d / "clips.json"
        cls.list.write_text(json.dumps({"clips": {"901": table}}), encoding="utf-8")
        cls.said = cls.d / "said.json"
        cls.said.write_text(json.dumps(said), encoding="utf-8")
        os.environ["PRETEND_SAID"] = str(cls.said)
        cls.program = cls.d / "drivers"
        cls.program.write_text(f'#!/bin/sh\nexec "{sys.executable}" "{HERE / "test_match.py"}" pretend "$@"\n')
        cls.program.chmod(0o755)
        cls.rules = match.Rules() if RULES else Simple()

    def setUp(self):
        os.environ["PRETEND_KEY"] = "pretend-test-key"
        for p in (self.d / "answers", self.d / "locked"):
            subprocess.run(["rm", "-rf", str(p)], check=True)
        for p in (Path(str(self.said) + ".asked"), Path(os.environ["MADAD_BENCH_WORK"]) / "money.json"):
            p.unlink(missing_ok=True)
        subprocess.run(["rm", "-rf", str(Path(os.environ["MADAD_BENCH_WORK"]) / "answers")], check=True)

    def go(self, do: str, *names: str, more=(), jobs=("other family",), today=None):
        """One command. names: who takes part; "usual" is the engine of today."""
        rows = [{"name": n, "driver": n, "jobs": list(jobs)} if isinstance(n, str) else n for n in names]
        file = self.d / "engines.json"
        file.write_text(json.dumps({"today": {"en": today or {"other family": "usual"}}, "engines": rows}), encoding="utf-8")
        out, err = StringIO(), StringIO()
        with redirect_stdout(out), redirect_stderr(err):
            code = match.main([do, str(self.d), "--list", str(self.list), "--file", str(file), *(["--program", str(self.program)] if do == "run" else []), *more], self.rules)
        return code, out.getvalue(), err.getvalue()

    def table(self, part="locked"):
        return json.loads((self.d / "table.json").read_text(encoding="utf-8"))[f"computer voices · en · {part}"]

    def asked(self) -> int:
        p = Path(str(self.said) + ".asked")
        return len(p.read_text().splitlines()) if p.exists() else 0

    # ------------------------------------------------------------ who wins
    def test_the_perfect_one_takes_the_place_and_the_bad_ones_never_do(self):
        code, page, err = self.go("run", "usual", "perfect", "same", "empty", "prices", "nots", more=("--usd", "1"))
        self.assertEqual(code, 0, err)
        v = self.table()["verdict"]["other family"]
        self.assertEqual((v["winner"], v["says"]), ("perfect", "perfect takes the place of usual"))
        self.assertIn("0% fewer: at least 10% fewer are needed", v["why"]["same"])
        self.assertIn("more: at least 10% fewer are needed", v["why"]["empty"])
        self.assertIn("but 24 silent mistakes in place of 1", v["why"]["prices"])
        self.assertIn("but 24 silent mistakes in place of 1", v["why"]["nots"])
        self.assertIn("**perfect takes the place of usual**", page)
        self.assertIn("**perfect would take the place of usual**. These sentences are open", page)
        for bad in ("same", "empty", "prices", "nots"):
            with self.subTest(bad):
                self.go("count", "usual", bad)
                v = self.table()["verdict"]["other family"]
                self.assertNotEqual(v["winner"], bad)

    def test_two_equal_ones_give_no_winner(self):
        self.go("run", "usual", "same", more=("--usd", "1"))
        v = self.table()["verdict"]["other family"]
        self.assertEqual((v["winner"], v["says"]), (None, "no winner, keep usual"))

    def test_one_for_tests_only_is_measured_and_takes_no_place(self):
        _, page, _ = self.go("run", "usual", {"name": "perfect", "driver": "perfect", "jobs": ["other family"], "tests only": "a preview"}, more=("--usd", "1"))
        v = self.table()["verdict"]["other family"]
        self.assertEqual((v["winner"], v["why"]), (None, {"perfect": "for tests only, so it takes no place"}))
        self.assertIn("| perfect (tests only) | 0.0", page)

    def test_the_rule_itself(self):
        today = {str(i): (4, 20, i == 0, 0, 1, 0) for i in range(50)}
        new = lambda wrong, silent=1: {str(i): (wrong(i), 20, i < silent, 0, 1, 0) for i in range(50)}
        self.assertTrue(winner.compare(today, new(lambda i: 3 if i % 2 else 4))[0])                      # 12% fewer
        self.assertIn("at least 10% fewer", winner.compare(today, new(lambda i: 3 if i % 3 == 0 else 4))[1])   # 8% fewer
        ok, why = winner.compare(today, new(lambda i: 3 if i % 5 < 3 else 4, 2))                          # 15% fewer, one more silent mistake
        self.assertEqual((ok, why), (False, "170 word mistakes in place of 200, 15% fewer, but 2 silent mistakes in place of 1"))
        ok, why = winner.compare(today, new(lambda i: 0 if i < 8 else 4))                                 # 16% fewer, all of it in eight sentences: it holds
        self.assertTrue(ok, why)
        one = {**{str(i): (0, 20, 0, 0, 1, 0) for i in range(50)}, "0": (10, 20, 0, 0, 1, 0)}                               # the whole difference is one sentence: chance
        self.assertIn("it may be chance", winner.compare(one, {**one, "0": (5, 20, 0, 0, 1, 0)})[1])
        self.assertIn("30 are needed", winner.compare(dict(list(today.items())[:29]), dict(list(new(lambda i: 0).items())[:29]))[1])
        self.assertEqual(winner.compare(today, new(lambda i: 3)), winner.compare(today, new(lambda i: 3)))
        with self.assertRaises(ValueError):
            winner.compare(today, {"0": (0, 1, 0, 0, 1, 0)})
        red = {i: (1, 20, 0, 1, 0, 0) if int(i) < 9 else (1, 20, 0, 0, 1, int(i) == 9) for i in today}     # nothing silent, but nine red lines and one fact gone
        ok, why = winner.compare(today, red)
        self.assertEqual((ok, why), (False, "50 word mistakes in place of 200, 75% fewer, 0 silent mistakes in place of 1, 9 facts with a red line in place of 0, 1 facts gone in place of 0: "
                                            "only 41 facts are right without a red line in place of 50, so a person decides"))
        self.assertEqual((winner.decide({"a": today, "b": red}, "a")["winner"], winner.decide({"a": today, "b": red}, "a")["for a person"]), (None, ["b"]))
        d = winner.decide({"a": today, "b": new(lambda i: 2), "c": new(lambda i: 3, 0)}, "a")
        self.assertEqual(d["winner"], "c")                                                                # fewer silent mistakes go before fewer wrong words

    def test_open_sentences_decide_nothing(self):
        _, page, _ = self.go("run", "usual", "perfect", more=("--usd", "1"))
        first, second = page.split("## English, computer voices, locked sentences")
        self.assertIn("only the locked ones decide", first)
        self.assertNotIn("only the locked ones decide", second)

    def test_a_better_second_ear_wins_with_its_own_words(self):
        """The screen shows the words of ear 1, so the pair has as many wrong words with a perfect ear 2 as with today's."""
        self.go("run", {"name": "usual", "driver": "usual", "jobs": ["ear 1"]}, {"name": "same", "driver": "same", "jobs": ["ear 2"]}, {"name": "perfect", "driver": "perfect", "jobs": ["ear 2"]},
                more=("--usd", "1"), today={"ear 1": "usual", "ear 2": "same"})
        t = self.table()
        self.assertEqual(t["pairs"]["usual + same"]["words wrong %"]["good"], t["pairs"]["usual + perfect"]["words wrong %"]["good"])
        v = t["verdict"]["ear 2"]
        self.assertEqual((v["winner"], v["says"]), ("perfect", "perfect takes the place of same"))
        self.assertIn(f"0 word mistakes in place of {t['alone']['same']['words wrong %']['good']}, 100% fewer, 0 silent mistakes in place of 1", v["why"]["perfect"])

    def test_the_company_of_the_other_ear_takes_no_place(self):
        """twin hears every word right, and comes from the company of ear 1."""
        rows = [{"name": "usual", "driver": "usual", "jobs": ["ear 1"]}, {"name": "same", "driver": "same", "jobs": ["ear 2", "other family"]}, {"name": "twin", "driver": "twin", "jobs": ["ear 2", "other family"]}]
        today = {"ear 1": "usual", "ear 2": "same", "other family": "same"}
        self.go("run", *rows, more=("--usd", "1"), today=today)
        for again in (False, True):
            if again:
                self.go("count", *rows, today=today)                                                      # without the drivers' command: the company stands beside the answers
            for job in ("ear 2", "other family"):
                v = self.table()["verdict"][job]
                self.assertEqual((v["winner"], v["why"]["twin"]), (None, "it comes from the same company as usual, so it takes no place"))
        self.assertIn("nobody knows the company of usual", match.no_place("twin", "ear 2", {"twin": {}}, {"twin": "usual"}, today))

    def test_who_may_hear_no_customer_is_marked_and_customers_have_an_answer_of_their_own(self):
        made_up = {"name": "usual", "driver": "usual", "jobs": ["other family"], "made-up voices only": True}
        _, page, _ = self.go("run", made_up, "same", "perfect", more=("--usd", "1"), today={"other family": "usual", "other family, for customers": "same"})
        v = self.table()["verdict"]
        self.assertEqual(v["other family"]["says"], "perfect takes the place of usual (made-up voices only)")
        self.assertEqual((v["other family, for customers"]["says"], v["other family, for customers"]["why"]["usual"]), ("perfect takes the place of same", "it may hear no customer, so it takes no place here"))
        self.assertIn("| usual (made-up voices only) |", page)

    def test_two_ears_wear_red_lines(self):
        """The price that ear 1 hears wrong is silent alone, and wears a red line beside an ear that hears it right. By the letter of the rule it
        would win, but every second fact would be red: that is for a person."""
        self.go("run", {"name": "usual", "driver": "usual", "jobs": ["ear 1"]}, {"name": "prices", "driver": "prices", "jobs": ["ear 1"]}, {"name": "second", "driver": "second", "jobs": ["ear 2"]},
                more=("--usd", "1"), today={"ear 1": "usual", "ear 2": "second"})
        t = self.table()
        self.assertEqual(set(t["pairs"]), {"usual + second", "prices + second"})
        self.assertEqual((t["alone"]["prices"]["wrong %"]["good"], t["pairs"]["prices + second"]["wrong %"]["good"], t["pairs"]["prices + second"]["red line %"]["good"]), (24, 0, 24))
        v = t["verdict"]["ear 1"]
        self.assertEqual((v["winner"], v["for a person"], v["says"]), (None, ["prices"], "no winner, keep usual; a person decides about prices"))
        self.assertIn("24 facts with a red line in place of 1, 0 facts gone in place of 0: only 24 facts are right without a red line in place of 47, so a person decides", v["why"]["prices"])

    # ------------------------------------------------------------ the same clips, the same table
    def test_the_second_run_pays_nothing_and_says_the_same(self):
        names = ("usual", "perfect", "steps")
        code, page, _ = self.go("run", *names, more=("--usd", "1"))
        first = self.asked()
        self.assertEqual((code, first), (0, 3 * 2 * SENTENCES))
        code, again, err = self.go("run", *names, more=("--usd", "1"))
        self.assertEqual((code, again, self.asked()), (0, page, first))
        self.assertIn("US$0.0000", err)
        self.assertEqual(self.go("count", *names)[1], page)

    def test_the_plan_says_what_is_paid_and_asks_nobody(self):
        code, page, _ = self.go("run", "usual", "steps", more=("--plan",))
        self.assertEqual((code, self.asked()), (0, 0))
        plan = float(re.search(r"about US\$([\d.]+)", page)[1])
        _, _, err = self.go("run", "usual", "steps", more=("--usd", "1"))
        paid = float(re.search(r"has cost US\$([\d.]+)", err)[1])
        self.assertAlmostEqual(plan, paid, delta=max(0.005, 0.05 * paid))                                 # the plan is rounded to a cent
        rate = {"sound": {"per_hour": 111_000, "min_billed_ms": 10_000}}
        self.assertEqual([match.price(rate, ms) for ms in (2000, 10_000, 20_000)], [0.000309, 0.000309, 0.000617])      # at least ten seconds are billed
        self.assertEqual(match.price({"steps": {"per_hour": 540_000, "step_ms": 1000}}, 2400), 0.00045)

    def test_a_clip_that_one_engine_did_not_answer_is_left_out_for_all_and_said(self):
        code, page, _ = self.go("run", "usual", "hole", more=("--usd", "1"))
        self.assertEqual(code, 0)
        t = self.table()
        self.assertEqual((t["clips"], t["compared"], t["left out for all"]), (48, 47, {"hole": 1}))
        self.assertEqual({s["words wrong %"]["of"] for s in t["alone"].values()}, {t["alone"]["usual"]["words wrong %"]["of"]})
        self.assertIn("hole gave no answer to 1 of 48 clips: they are left out for all.", page)
        # One in 48 is more than one in a hundred: whoever reads that it wins, or why it does not, reads this too.
        v = t["verdict"]["other family"]
        self.assertEqual((v["winner"], v["says"]), ("hole", "hole takes the place of usual, but it gave no answer to 1 of 48 clips, more than 1 in 100"))
        self.assertTrue(v["why"]["hole"].endswith("; it gave no answer to 1 of 48 clips"), v["why"]["hole"])
        self.assertIn("**hole takes the place of usual, but it gave no answer to 1 of 48 clips, more than 1 in 100**", page)

    def test_a_loser_and_the_engine_of_today_do_not_hide_what_they_left_out(self):
        self.go("run", "usual", "hole", more=("--usd", "1"), today={"other family": "hole"})
        v = self.table()["verdict"]["other family"]
        self.assertEqual((v["winner"], v["says"]), (None, "no winner, keep hole. It gave no answer to 1 of 48 clips, more than 1 in 100"))
        self.assertNotIn("gave no answer", v["why"]["usual"])

    # ------------------------------------------------------------ whose rules have counted
    def test_every_table_says_whose_rules_have_counted(self):
        before = os.environ.pop("MADAD_RULES", None)
        self.addCleanup(lambda: os.environ.pop("MADAD_RULES", None) if before is None else os.environ.update(MADAD_RULES=before))
        self.go("run", "usual", "perfect", more=("--usd", "1"))
        for program, says in ((None, "the bench's Python rules, not those of the app: MADAD_RULES is not set"),
                              ("/bench/rules/0123456789ab/dump-names", "the app's, commit 0123456789ab"),
                              (str(self.program), f"the program {hashlib.sha256(self.program.read_bytes()).hexdigest()[:12]}, of no known commit")):
            with self.subTest(says):
                os.environ.pop("MADAD_RULES", None) if program is None else os.environ.update(MADAD_RULES=program)
                _, page, err = self.go("count", "usual", "perfect")
                self.assertIn(f"\n**Rules that counted:** {says}.", page.split("\n## ")[0])
                self.assertEqual({t["rules"] for t in json.loads((self.d / "table.json").read_text(encoding="utf-8")).values()}, {says})
                self.assertEqual("MADAD_RULES" in err, program is None, err)          # said aloud too: the table may be read much later

    def test_the_page_says_that_nobody_is_asked_a_second_time(self):
        _, page, _ = self.go("run", "usual", "second", more=("--usd", "1"), jobs=("ear 1", "ear 2"), today={"ear 1": "usual", "ear 2": "second"})
        self.assertIn("In a call an ear is asked again about a red line, here nobody is: more red lines stay than in a call, for every engine alike.", page)

    def test_an_engine_that_does_not_answer_ends_and_is_not_compared(self):
        code, page, err = self.go("run", "usual", "fails", more=("--usd", "1"))
        self.assertEqual(code, 1)
        self.assertIn("3 errors in a row, the last one: timeout", err)
        self.assertEqual(set(self.table("open")["alone"]), {"usual"})
        self.assertIn("fails answered only 0 of 48 clips and is not compared", page)

    def test_an_engine_that_dies_has_been_paid_for_the_clip_on_its_way(self):
        code, _, err = self.go("run", "dies", more=("--usd", "1"))
        self.assertEqual((code, self.asked()), (1, 3))
        lines = [json.loads(x) for x in (self.d / "answers/dies.jsonl").read_text().splitlines()]
        kept = sum(x.get("cost_usd", 0) for x in lines)
        self.assertGreater(float(re.search(r"has cost US\$([\d.]+)", err)[1]), kept * 1.3)

    def test_another_clip_is_refused(self):
        list_ = json.loads(self.list.read_text())
        list_["clips"]["901"]["en"]["clean"]["N901-en-000"] = "0" * 16
        other = self.d / "other.json"
        other.write_text(json.dumps(list_))
        with self.assertRaisesRegex(SystemExit, "is not the clip on the list"):
            self.go("run", "usual", more=("--usd", "1", "--list", str(other)))
        self.assertEqual(self.asked(), 0)

    def test_half_a_line_of_a_stopped_run_is_no_answer(self):
        self.go("run", "usual", more=("--usd", "1"))
        path, asked = self.d / "answers/usual.jsonl", self.asked()
        path.write_bytes(path.read_bytes()[:-20])
        code, _, _ = self.go("run", "usual", more=("--usd", "1"))
        self.assertEqual((code, self.asked()), (0, asked + 1))
        self.assertEqual(self.table("open")["compared"], 48)

    def test_twenty_first_are_the_same_twenty_and_are_not_paid_again(self):
        code, _, _ = self.go("run", "usual", more=("--usd", "1", "--each", "10"))
        self.assertEqual((code, self.asked(), self.table("open")["compared"], self.table()["compared"]), (0, 20, 10, 10))
        self.go("run", "usual", more=("--usd", "1"))
        self.assertEqual((self.asked(), self.table("open")["compared"]), (2 * SENTENCES, 48))

    def test_two_clips_with_the_same_sound_are_both_there(self):
        list_ = json.loads(self.list.read_text())
        ids, folder = list_["clips"]["901"]["en"]["clean"], self.d / "clips/901/en/clean"
        ids["N901-en-047"] = ids["N901-en-045"]
        keep = (folder / "N901-en-047.wav").read_bytes()
        (folder / "N901-en-047.wav").write_bytes((folder / "N901-en-045.wav").read_bytes())
        self.addCleanup((folder / "N901-en-047.wav").write_bytes, keep)
        other = self.d / "other.json"
        other.write_text(json.dumps(list_))
        self.go("run", "usual", more=("--usd", "1", "--list", str(other)))
        self.assertEqual((self.table("open")["compared"], self.table("open")["left out for all"], self.asked()), (48, {}, 2 * SENTENCES - 1))

    def test_the_list_is_made_from_a_round(self):
        """Six sentences: one comes twice, one has no sound yet. The list has four, and says what is missing."""
        work = Path(os.environ["MADAD_BENCH_WORK"])
        rows = [{"id": f"N902-{k}en-{n}", "lang": "en", "talk": k.replace("locked-", "locked-en") or "en", "text": t, "facts": []} for k, n, t in
                (("locked-", 1, "Good evening."), ("locked-", 2, "Good night."), ("", 1, "Good evening."), ("", 2, "Good morning."), ("", 3, "Good luck."), ("", 4, "No sound."))]
        (work / "rounds/902.jsonl").write_text("".join(json.dumps(r) + "\n" for r in rows))
        for k, r in enumerate(rows[:5]):
            path = work / f"sound/clean/round-902/{r['talk']}/{r['id']}.wav"
            path.parent.mkdir(parents=True, exist_ok=True)
            with wave.open(str(path), "wb") as w:
                w.setnchannels(1), w.setsampwidth(2), w.setframerate(16000)
                w.writeframes(array("h", [0] * 16000 + [int((3000 + 7000 * k) * math.sin(i / 9)) for i in range(16000)] + [0] * 16000).tobytes())
        list_, where, out, err = self.d / "902.json", self.d / "902", StringIO(), StringIO()
        with redirect_stdout(out), redirect_stderr(err):
            self.assertEqual(match.main(["clips", str(where), "--list", str(list_), "--rounds", "902", "--sound", "clean"]), 0)
            made = list_.read_text()
            self.assertEqual(match.main(["clips", str(where), "--list", str(list_), "--sound", "clean"]), 0)
        self.assertEqual(list_.read_text(), made)
        self.assertEqual({k: sorted(v["clean"]) for k, v in json.loads(made)["clips"]["902"].items()}, {"en": ["N902-en-1", "N902-en-2", "N902-en-3"], "locked-en": ["N902-locked-en-2"]})
        self.assertIn("round 902: 1 sentences have no sound yet and are not on the list", err.getvalue())
        self.assertIn("English: 3 sentences, 3 clips, 0.1 minutes\nEnglish, locked: 1 sentences, 1 clips", out.getvalue())
        ms = [c["ms"] for c in match.clips_of(where, list_)]
        self.assertTrue(all(1600 <= x <= 1660 for x in ms), ms)                                            # the second of voice, and 0.3 s on both sides

    # ------------------------------------------------------------ money
    def test_nothing_starts_without_a_ceiling_or_above_it(self):
        with open(os.devnull) as nobody:
            old, sys.stdin = sys.stdin, nobody
            try:
                self.assertEqual(self.go("run", "usual")[0], 2)
            finally:
                sys.stdin = old
        code, _, err = self.go("run", "usual", more=("--usd", "0.001"))
        self.assertEqual(code, 4)
        self.assertIn("nothing was asked", err)
        (Path(os.environ["MADAD_BENCH_WORK"]) / "money.json").write_text(json.dumps({__import__("datetime").date.today().isoformat(): 4.9999}))
        self.assertEqual(self.go("run", "usual", more=("--usd", "1"))[0], 4)                              # the limit of the bench for a day
        self.assertEqual(self.asked(), 0)

    def test_many_at_a_time_never_go_over(self):
        purse = Thing(spent=0.0, day=lambda: 0.0)
        purse.pay = lambda usd: setattr(purse, "spent", purse.spent + usd)
        money, went = match.Ceiling(1.0, purse, 5.0), []

        def one():
            while money.put_aside(0.03):
                went.append(1)
                money.pay(0.03, 0.03)
        jobs = [threading.Thread(target=one) for _ in range(8)]
        [j.start() for j in jobs], [j.join() for j in jobs]
        self.assertEqual((len(went), round(purse.spent, 6), round(money.aside, 6)), (33, 0.99, 0.0))

    # ------------------------------------------------------------ nothing is hidden, nothing is told
    def test_what_is_missing_is_said_and_nobody_is_asked(self):
        rows = ("usual", "trains", "later", {"name": "nobody", "driver": "nobody", "jobs": ["ear 2"]}, {"name": "a judge", "jobs": ["judge"], "not measured": "it cannot be asked yet"})
        _, page, _ = self.go("run", *rows, more=("--plan",))
        for text in ("the vendor's opt-out from training", "a driver", "no such driver", "it cannot be asked yet"):
            self.assertIn(text, page)
        code, page, _ = self.go("run", *rows, more=("--usd", "1"))
        self.assertEqual(code, 0)
        self.assertIn("## Not measured\n\n- trains (other family): no answers yet\n- later (other family): no answers yet\n- nobody (ear 2): no answers yet\n- a judge (judge): it cannot be asked yet", page)
        self.assertEqual(self.go("run", "trains", more=("--usd", "1", "--opted-out", "trains"))[0], 0)
        del os.environ["PRETEND_KEY"]
        self.assertIn("the key in PRETEND_KEY", self.go("run", "usual", more=("--plan",))[1])
        self.assertEqual(self.go("run", "usual", more=("--usd", "1"))[0], 2)

    def test_no_table_shows_a_sentence_and_locked_answers_are_kept_apart(self):
        code, page, err = self.go("run", "usual", "perfect", "hole", more=("--usd", "1"))
        everything = page + err + (self.d / "table.json").read_text() + (self.d / "table.md").read_text()
        for i in range(SENTENCES):
            self.assertNotIn(said_by_all(i)["true"][:16], everything)
        self.assertNotIn("N901-locked", everything + (self.d / "answers/usual.jsonl").read_text())
        self.assertEqual(sum('"clip"' in x for x in (self.d / "locked/answers/usual.jsonl").read_text().splitlines()), SENTENCES)

    def test_people_are_told_apart_from_computer_voices(self):
        people = self.d / "people"
        for part, code in (("open", "UR-01"), ("locked", "UR-02")):
            folder = people / part / code
            folder.mkdir(parents=True, exist_ok=True)
            source = next((self.d / "clips/901/en/clean").glob("*-003.wav"))
            (folder / "1.wav").write_bytes(source.read_bytes())
            (folder / "clips.jsonl").write_text(json.dumps({"id": "1", "talk": "en", "lang": "en", "wav": "1.wav", "text": "The desk costs 503 dollars.", "facts": [["amount", 503, "dollar"]], "words": ["503 dollars"], "country": "Pakistan"}) + "\n")
        made_up = {"name": "second", "driver": "second", "jobs": ["other family"], "made-up voices only": True}
        _, page, _ = self.go("run", "usual", made_up, more=("--usd", "1", "--people", str(people)))
        self.assertIn("## English of Pakistan, people, locked sentences", page)
        self.assertIn("## English, people, open sentences", page)
        tables = json.loads((self.d / "table.json").read_text())
        self.assertEqual((tables["people · en · open"]["compared"], tables["computer voices · en · open"]["compared"]), (1, 48))

    def test_the_list_of_engines_leaves_no_job_of_the_plan_out(self):
        file = json.loads((HERE / "engines.json").read_text(encoding="utf-8"))
        names = {e["name"] for e in file["engines"]}
        self.assertEqual({j for e in file["engines"] for j in e["jobs"]}, {"ear 1", "ear 2", "other family", "judge", "translation", "after the call"})
        self.assertEqual(set(file["today"]), set(match.TALKS))
        for talk, jobs in file["today"].items():
            row = {job: next(e for e in file["engines"] if e["name"] == name) for job, name in jobs.items()}
            self.assertEqual({job.removesuffix(match.CUSTOMERS) for job in jobs}, set(match.JOBS))
            for job, e in row.items():
                self.assertIn(job.removesuffix(match.CUSTOMERS), e["jobs"], (talk, job))
                self.assertEqual("made-up voices only" in e, job + match.CUSTOMERS in jobs, (talk, job))     # then customers need another one
            self.assertTrue(row["ear 1"]["family"] and row["ear 2"]["family"] and row["ear 1"]["family"] != row["ear 2"]["family"])
        for e in file["engines"]:
            self.assertEqual(sum(k in e for k in ("driver", "cmd", "not measured")), 1, e["name"])
        self.assertEqual(len(names), len(file["engines"]))

    @needs_the_rules
    def test_the_sums_are_those_of_the_bench(self):
        import bench_score
        rows = []
        for i in range(SENTENCES):
            text = said_by_all(i)
            for k, who in enumerate(("usual", "prices", "nots", "empty")):
                rows.append({"clip": str(i), "lang": "en", "truth": text["true"], "truth_facts": [["amount", 500 + i, "dollar"]] if i % 2 else [["not", "not", None]], "words": [f"{500 + i} dollars"] if i % 2 else ["not"], "heard": text[who],
                             "marked": [[0, 12]] if k == 1 else [], "condition": str(k)})
        mine, n = match.add_up(self.rules, rows), bench_score.numbers(rows)
        self.assertEqual((mine["right %"], mine["1 in 100"], mine["never said"]), (n["right on the screen, of all facts said %"], n["1 in 100"], n["never said"]))
        self.assertEqual((mine["wrong %"]["good"], mine["lost %"]["good"], mine["red line %"]["good"], mine["still red"]), (n["wrong"], n["lost"] + n["part lost"], n["with a red line"], n["right, still red"]))
        words = n["words right %"]
        self.assertEqual((round(100 - words["%"], 1), round(100 - words["to"], 1), round(100 - words["from"], 1)), tuple(mine["words wrong %"][k] for k in ("%", "from", "to")))


# ---------------------------------------------------------------- the live ear
class PretendLive:
    """Soniox as its page describes it, as far as one clip needs it: drafts while sound comes, the final words after 0.5 s of silence, then <end>.
    A | in the text is a pause: what stands behind it is said after the next sound."""

    def __init__(self, text: str, error: int = 0):
        self.text, self.error, self.start, self.sound, self.head = text, error, None, 0, ""
        self.s = socket.create_server(("127.0.0.1", 0))
        self.url = f"ws://127.0.0.1:{self.s.getsockname()[1]}/transcribe-websocket"
        threading.Thread(target=self.serve, daemon=True).start()

    def say(self, c, **message):
        body = json.dumps(message, ensure_ascii=False).encode()
        c.sendall(bytes([129]) + (bytes([len(body)]) if len(body) < 126 else bytes([126]) + struct.pack(">H", len(body))) + body)

    def serve(self):
        while True:
            c, _ = self.s.accept()
            with c, c.makefile("rb") as f:
                while (line := f.readline()) != b"\r\n":
                    self.head += line.decode()
                c.sendall(b"HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n\r\n")
                quiet, drafted, runs = 0, False, self.text.split("|")
                while True:
                    first, second = f.read(2)
                    n = second & 127
                    n = struct.unpack(">H", f.read(2))[0] if n == 126 else n
                    mask = f.read(4)
                    body = bytes(b ^ mask[i % 4] for i, b in enumerate(f.read(n)))
                    if first & 15 == 1 and body:
                        self.start = json.loads(body)
                        if self.error:
                            self.say(c, tokens=[], error_code=self.error, error_type="x", error_message=f"the key {self.head}")
                            break
                    elif first & 15 == 1:
                        self.say(c, tokens=[], finished=True)
                        break
                    else:
                        self.sound += n
                        quiet = quiet + n if not any(body) else 0
                        if not drafted and any(body) and runs:
                            self.say(c, tokens=[{"text": "Th", "is_final": False}])
                            drafted = True
                        if quiet >= 16000 and drafted and runs:
                            drafted = False
                            words = re.findall(r"\S+", runs.pop(0))
                            pieces = [p for k, w in enumerate(words) for p in ((" " if k else "") + w[:2], w[2:])]
                            into = self.start.get("translation", {}).get("target_language")
                            self.say(c, tokens=[{"text": p, "is_final": True, "confidence": 0.9 - 0.1 * (k == 3), **({"translation_status": "original"} if into else {})} for k, p in enumerate(pieces) if p] +
                                     [{"text": "<end>", "is_final": True, "confidence": 1}], final_audio_proc_ms=self.sound // 32)
                            if into:
                                self.say(c, tokens=[{"text": f" {into}{n}", "is_final": n < 3, "translation_status": "translation"} for n in (1, 2, 3)])


class TheLiveEar(unittest.TestCase):
    def setUp(self):
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.wav, self.pause = (str(Path(folder.name) / f"{x}.wav") for x in "xy")
        silence, voice = [0] * 4800, [int(9000 * math.sin(i / 9)) for i in range(16000)]
        for path, sound in ((self.wav, silence + voice + silence), (self.pause, silence + voice + [0] * 11200 + voice + silence)):
            with wave.open(path, "wb") as w:
                w.setnchannels(1), w.setsampwidth(2), w.setframerate(16000)
                w.writeframes(array("h", sound).tobytes())

    def ask(self, url, *lines, key="pretend-test-key", more=(), names=None):
        env = {k: v for k, v in os.environ.items() if k not in ("SONIOX_API_KEY", "MADAD_NAMES")} | ({"SONIOX_API_KEY": key} if key else {}) | ({"MADAD_NAMES": names} if names else {})
        r = subprocess.run([sys.executable, str(HERE / "live_ear.py"), "--url", url, *more], input="".join(json.dumps(x) + "\n" for x in lines), text=True, capture_output=True, env=env, timeout=60)
        self.assertNotIn("pretend-test-key", r.stdout + r.stderr)
        return r.returncode, [json.loads(x) for x in r.stdout.splitlines()]

    def test_the_final_words_come_back_at_the_speed_of_speech(self):
        live = PretendLive("السعر 9000 ريال")
        code, (hello, got, bad) = self.ask(live.url, {"id": "7", "wav": self.wav, "lang": "ar", "names": []}, {"id": "8", "wav": "/no/such.wav", "lang": "ar"})
        self.assertEqual((code, hello["engine"], got["id"], got["text"]), (0, "soniox-live", "7", "السعر 9000 ريال"))
        self.assertEqual([w["conf"] for w in got["words"]], [0.9, 0.8, 0.9])                              # a word is as sure as its least sure piece
        self.assertGreaterEqual(got["took_ms"], 1600)                                                    # 1.6 s of sound cannot be heard faster
        self.assertTrue(500 <= got["ms"] < 1500 and got["first_ms"] < 600, got)
        self.assertEqual(got["cost_usd"], round(got["sound_ms"] * 0.12 / 3_600_000, 6))
        self.assertEqual((bad["id"], bad["error"]), ("8", "bad_sound"))
        self.assertEqual((live.start["audio_format"], live.start["language_hints"], "api_key" in live.start), ("pcm_s16le", ["ar", "en"], False))
        self.assertIn("Authorization: Bearer pretend-test-key", live.head)                                # the key goes with the connection only

    def test_a_pause_in_the_middle_does_not_end_the_clip(self):
        _, (_, got) = self.ask(PretendLive("السعر 9000 ريال.|شكرا جزيلا").url, {"id": "7", "wav": self.pause, "lang": "ar"})
        self.assertEqual(got["text"], "السعر 9000 ريال. شكرا جزيلا")
        self.assertTrue(500 <= got["ms"] < 1500 and got["took_ms"] >= 3500, got)

    def test_a_translation_stands_beside_the_words_and_never_among_them(self):
        live = PretendLive("السعر 9000 ريال.|شكرا جزيلا")
        _, (hello, got) = self.ask(live.url, {"id": "7", "wav": self.pause, "lang": "ar-en"}, more=("--into", "en"))
        self.assertEqual((got["text"], got["translation"]), ("السعر 9000 ريال. شكرا جزيلا", "en1 en2 en1 en2"))      # what is not settled yet is not kept
        self.assertEqual((hello["settings"]["into"], live.start["translation"]), ("en", {"type": "one_way", "target_language": "en"}))
        self.assertGreaterEqual(got["translated_ms"], got["ms"])
        _, (hello, same) = self.ask(live.url, {"id": "7", "wav": self.wav, "lang": "en"}, more=("--into", "en"))      # the listener's own language
        self.assertEqual(("translation" in live.start, "translation" in same), (False, False))
        _, (hello, _) = self.ask(PretendLive("x").url, {"id": "7", "wav": self.wav, "lang": "ar"})
        self.assertNotIn("into", hello["settings"])                                                                  # answers kept before stay good

    def test_what_was_said_in_the_listeners_language_stays_in_the_line(self):
        line = lambda *runs: live_ear.in_one_language([{"text": x, "translation_status": kind} for kind, text in runs for x in (text[:3], text[3:])] + [{"text": "<end>", "translation_status": "none"}])
        n, o, t = "none", "original", "translation"
        self.assertEqual(line((n, "Shipment today"), (o, " آئے گی،"), (t, " will arrive,"), (o, " اس سے پہلے نہیں۔"), (t, " not before.")), "Shipment today will arrive, not before.")
        self.assertEqual(line((n, "The remaining 39,000"), (o, " ريال ندفعها."), (t, " We'll pay the remaining 39,000 riyals.")), "We'll pay the remaining 39,000 riyals.")      # not twice
        self.assertEqual(line((o, "يوم"), (t, " On"), (n, " Thursday the 8th")), "On Thursday the 8th")                                                                       # nor lost at the end
        self.assertEqual(line((n, "We leave today.")), "")                                                                                                                # nothing had to be translated

    def test_the_names_of_the_call_go_along_as_the_app_tells_them(self):
        file, line = self.wav + ".names", {"id": "7", "wav": self.wav}
        Path(file).write_text(json.dumps({"names": [{"id": n, "kind": "person", "forms": f} for n, f in (("fahad", ["Fahad", "فهد", "فہد"]), ("hassan", ["Hassan", "حسن"]), ("kite", ["Desert Kite"]))]}), encoding="utf-8")
        live = PretendLive("x")
        for lang, terms in (("ar", ["فهد", "حسن", "Desert Kite"]), ("ur-en", ["فہد", "حسن", "Desert Kite"]), ("en", ["Fahad", "Hassan", "Desert Kite"])):
            with self.subTest(lang):
                _, (hello, _) = self.ask(live.url, {**line, "lang": lang}, more=("--names",), names=file)
                self.assertEqual(live.start["context"], {"terms": terms})
        self.assertRegex(hello["settings"]["names"], r"^3, [0-9a-f]{12}$")                                             # other names are another ear: no old answer counts for them
        self.ask(live.url, {**line, "lang": "ur"}, more=("--names", "--into", "ar"), names=file)
        self.assertEqual(live.start["context"], {"terms": ["فہد", "حسن", "Desert Kite"], "translation_terms": [{"source": s, "target": t} for s, t in (("فہد", "فهد"), ("حسن", "حسن"), ("Desert Kite", "Desert Kite"))]})
        _, (hello, _) = self.ask(live.url, {**line, "lang": "ar"}, names=file)                                         # only who asks for it
        self.assertEqual(("context" in live.start, "names" in hello["settings"]), (False, False))
        for nothing in (None, "/no/such.names"):
            self.assertEqual(self.ask(live.url, more=("--names",), names=nothing), (3, [{"ready": False, "error": "no_names"}]))

    def test_an_error_is_one_word_without_the_vendors_text(self):
        for status, word in ((401, "refused"), (402, "refused"), (429, "busy"), (503, "vendor_error")):
            with self.subTest(status):
                _, (_, got) = self.ask(PretendLive("x", status).url, {"id": "7", "wav": self.wav, "lang": "en"})
                self.assertEqual((got["error"], set(got)), (word, {"id", "error", "ms"}))
        s = socket.create_server(("127.0.0.1", 0))
        port = s.getsockname()[1]
        s.close()
        self.assertEqual(self.ask(f"ws://127.0.0.1:{port}/x", {"id": "7", "wav": self.wav, "lang": "en"})[1][1]["error"], "network")

    def test_no_key_no_start_and_a_key_goes_nowhere_else(self):
        self.assertEqual(self.ask(live_ear.VENDOR, key=None), (3, [{"ready": False, "error": "no_key"}]))
        self.assertEqual(self.ask("wss://example.com/x"), (2, [{"ready": False, "error": "bad_option"}]))


if __name__ == "__main__":
    if sys.argv[1:2] == ["pretend"]:
        sys.exit(pretend(sys.argv[2:]))
    unittest.main()
