"""Tests of layer 3 with an invented call: tones instead of voices, invented words and prices, a stand-in for the ear.
    MADAD_STARTER=... python3 -m unittest test_layer3   (from this folder)"""
import contextlib
import csv
import io
import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
import unittest
import zipfile
from datetime import date, timedelta
from pathlib import Path
from unittest import mock
from xml.etree import ElementTree

import numpy as np

import layer3
from common import STARTER, key_facts
from degrade import save
from layer3 import Row, Sheet, facts_of, numbers_in, read_sheet, said, speech, write_sheet

TALK = [("me", "السلام عليكم، نبا كاونتر خشب وسبعة رفوف", "7"), ("them", "الكاونتر بتسعة عشر ألف درهم", "19000 درهم"), ("me", "لا، ما نقدر ندفع أكثر من سبعة عشر ألف درهم", "17000 درهم"),
        ("them", "تمام، السعر الجديد سبعة عشر ألف درهم مب تسعة عشر ألف درهم", "17000 درهم، 19000 درهم"), ("them", "الدفعة الأولى خمسين بالمية", "50%"), ("me", "والموعد خمستعش أبريل", "15/4"),
        ("them", "الليتات مب داخلة في السعر", ""), ("them", "متفقين؟", ""), ("me", "نعم، بس التركيب عقب الساعة عشر", "10"), ("them", "أكيد، ما في مشكلة", "")]
SECRET = "Khalfan Quzbari"                    # stands in every place where a real name could slip in
EAR = """import json, sys, wave
says = json.load(open(sys.argv[1], encoding="utf-8"))
print(json.dumps({"ready": True, "engine": "stand-in", "family": "none", "langs": ["ar", "ur", "en"], "settings": {}}), flush=True)
for line in sys.stdin:
    q = json.loads(line)
    with wave.open(q["wav"]) as w:
        x = w.readframes(w.getnframes())
    top = max((abs(int.from_bytes(x[i:i + 2], "little", signed=True)) for i in range(0, len(x), 2)), default=0)
    print("Khalfan Quzbari heard", q["wav"], file=sys.stderr, flush=True)
    print(json.dumps({"id": q["id"], "text": says[str(round(top / 1000))], "ms": 400}, ensure_ascii=False), flush=True)
"""


def tones(talk, together=()):
    """Two sides, one second for every line with half a second and more between them. Line n is n thousand loud, so the stand-in knows it."""
    x, at = {"me": np.zeros(16 * 1700 * (len(talk) + 1)), "them": np.zeros(16 * 1700 * (len(talk) + 1))}, 500
    for n, (side, *_) in enumerate(talk, 1):
        begin = at - 1700 if n in together else at
        x[side][begin * 16: (begin + 1000) * 16] = 1000 * n * np.sign(np.sin(np.arange(16000) * 0.3))
        at = at if n in together else at + 1700
    return x["me"], x["them"]


class Folder(unittest.TestCase):
    def setUp(self):
        d = tempfile.TemporaryDirectory(prefix=SECRET.replace(" ", "-"))
        self.addCleanup(d.cleanup)
        self.root, self.work = Path(d.name) / SECRET / "vaultqq", Path(d.name) / SECRET / "work"
        self.work.mkdir(parents=True)
        (self.work / "ear.py").write_text(EAR, encoding="utf-8")
        work = mock.patch.object(layer3.ears, "WORK", self.work)
        work.start()
        self.addCleanup(work.stop)

    def ear(self, talk, name="a"):
        (self.work / f"{name}.json").write_text(json.dumps({str(n): t[1] for n, t in enumerate(talk, 1)}, ensure_ascii=False), encoding="utf-8")
        have = json.loads((self.work / "ears.json").read_text()) if (self.work / "ears.json").exists() else {}
        (self.work / "ears.json").write_text(json.dumps({**have, name: {"cmd": [sys.executable, str(self.work / "ear.py"), str(self.work / f"{name}.json")], "nominal_ms": 400}}))

    def run_(self, *args, invented=True):
        out = io.StringIO()
        with contextlib.redirect_stdout(out), contextlib.redirect_stderr(out):
            try:
                code = layer3.main([args[0], *(["--invented", "--root", str(self.root)] if invented else []), *map(str, args[1:])])
            except SystemExit as e:
                code = e.code
        return code, out.getvalue()

    def sound(self, talk=TALK, together=()):
        paths = [self.work / f"{SECRET} {s}.wav" for s in "ab"]
        for p, x in zip(paths, tones(talk, together)):
            save(p, x)
        return paths

    def take(self, code="CALL-AE-01", part="open", people="AR-AE-03,AR-AE-04", talk=TALK, together=(), more=()):
        got = self.run_("take", code, "--part", part, "--people", people, "--sound", *self.sound(talk, together), *more)
        self.assertEqual(got[0], 0, got[1])
        return self.root / part / code

    def bring(self, folder, rows, role="writer", lang="ar"):
        back = self.work / f"{SECRET} back.xlsx"
        write_sheet(back, folder.name, lang, json.loads((folder / "lines.json").read_text()), role, rows)
        return self.run_("sheet", folder.name, f"--{role}", back)

    def whole(self, code="CALL-AE-01", part="open", talk=TALK, people="AR-AE-03,AR-AE-04", writer=(), checker=(), together=(), lang="ar"):
        """Both sheets filled with what was said, except for these lines: {n: Row}."""
        folder = self.take(code, part, people, talk, together)
        right = {n: Row(layer3.SIDES[s], t, d) for n, (s, t, d) in enumerate(talk, 1)}
        first = {**right, **dict(writer)}
        self.bring(folder, first, lang=lang)
        self.bring(folder, {n: Row(r.who, r.words, r.numbers, r.cannot, r.checked or "x") for n, r in {**first, **dict(checker)}.items()}, "checker", lang)
        return folder

    def table(self, *args):
        out = self.work / "table"
        code, text = self.run_("count", "--ear1", "a", "--out", out, *args)
        self.assertIn(code, (0, 1), text)
        got = json.loads((out / "table.json").read_text(encoding="utf-8"))
        return {r["lang"]: r for r in got["by_condition"]}, {r["lang"]: r for r in got["locked"]}, text


class TheWholeWay(Folder):
    def test_a_call_without_a_mistake(self):
        self.ear(TALK)
        self.whole()
        t = self.table()[0]["AE"]
        self.assertEqual((t["calls"], t["people"], t["lines in the calls"], t["lines that count"], t["words wrong"]), (1, 2, 10, 10, 0))
        numbers, nots, yes = (t[k] for k in ("prices, numbers, dates: right on the screen %", "“not”: right on the screen %", "yes, no, “yes, but”: right on the screen %"))
        self.assertEqual((numbers["good"], numbers["of"], nots["good"], nots["of"], yes["good"], yes["of"]), (8, 8, 5, 5, 4, 4))      # 7; 19,000; 17,000; 17,000 and 19,000; 50%; 15 April; 10 o'clock
        self.assertEqual((t["1 in 100"], t["numbers that count as the natives wrote them, the reader reads them differently"]), ("not proven (0 of 13)", 0))
        self.assertEqual([k for k in t if k.startswith("ear ")], ["ear 1 alone: right, of all facts said %"])           # nobody was the second ear
        self.assertEqual({k.split(": ")[0]: v["of"] for k, v in t.items() if k.startswith("of these, ")}, {"of these, price": 4, "of these, per cent": 1, "of these, number or code": 1, "of these, date or day": 1, "of these, time": 1})

    def test_three_wrong_words_in_the_sheet_are_three(self):
        self.ear(TALK)
        self.whole(writer={1: Row("A", "السلام عليكم، نبا كرسي خشب وسبعة رفوف", "7"), 7: Row("B", "الأبواب مب داخلة في البيت", "")})
        t = self.table()[0]["AE"]
        self.assertEqual((t["words wrong"], t["lines that count"], t["wrong"], t["never said"]), (3, 10, 0, 0))

    def test_a_disagreement_does_not_count_and_the_table_says_so(self):
        self.ear(TALK)
        self.whole(checker={5: Row("B", "الدفعة الأولى خمستعش بالمية", "15%")})
        t = self.table()[0]["AE"]
        self.assertEqual((t["lines that count"], t["does not count: the two natives do not say the same"], t["words wrong"]), (9, 1, 0))
        self.assertEqual(t["prices, numbers, dates: right on the screen %"]["of"], 7)
        code, text = self.run_("sheet", "CALL-AE-01")
        self.assertEqual((code, "the two natives do not say the same: 5\n" in text), (1, True))

    def test_the_ear_is_wrong_and_each_kind_shows_it(self):
        heard = list(TALK)
        heard[2] = ("me", "نقدر ندفع أكثر من سبعين ألف درهم")                  # no "no", no "not", another price
        heard[8] = ("me", "نعم التركيب عقب الساعة عشر")                          # the "but" is gone
        self.ear(heard)
        self.whole()
        t = self.table()[0]["AE"]
        self.assertEqual((t["prices, numbers, dates: wrong or never said, nobody warned"], t["“not”: wrong or never said, nobody warned"], t["yes, no, “yes, but”: another answer stands there, nobody warned"]), (1, 2, 1))
        self.assertEqual((t["yes, no, “yes, but”: right on the screen %"]["good"], t["yes, no, “yes, but”: right on the screen %"]["of"]), (2, 4))

    def test_two_ears_and_a_red_line(self):
        self.ear(TALK)
        self.ear([*TALK[:4], ("them", "الدفعة الأولى خمستعش بالمية"), *TALK[5:]], "b")
        self.whole()
        t = self.table("--ear2", "b")[0]["AE"]
        self.assertEqual((t["red lines"], t["right, still red"], t["prices, numbers, dates: right on the screen %"]["good"]), (1, 1, 8))
        self.assertEqual(t["ear 2 alone: right, of all facts said %"]["good"], 12)

    def test_open_and_locked_are_never_mixed(self):
        self.ear(TALK)
        self.whole()
        wrong = [*TALK[:4], ("them", "الدفعة الأولى خمسة بالمية", "5%"), *TALK[5:]]
        self.whole("CALL-AE-02", "locked", people="AR-AE-05,AR-AE-06", writer={5: Row("B", wrong[4][1], "5%")})
        opened, locked, text = self.table()
        self.assertEqual((opened["AE"]["calls"], opened["AE"]["wrong"], locked), (1, 0, {}))
        self.assertIn("Locked calls that stay closed: 1", text)
        self.assertFalse((self.root / "locked/CALL-AE-02/answers").exists())                 # not even heard
        opened, locked, text = self.table("--locked")
        self.assertEqual((opened["AE"]["wrong"], locked["AE"]["calls"], locked["AE"]["wrong"]), (0, 1, 1))
        self.assertLess(text.index("## Open calls"), text.index("## Locked calls"))

    def test_a_call_whose_file_and_folder_differ_is_locked(self):
        self.ear(TALK)
        meta = self.whole() / "meta.json"
        for value in (True, None, "no"):
            meta.write_text(json.dumps({**json.loads(meta.read_text()), "locked": value}))
            self.assertEqual(self.table()[0], {})

    def test_a_person_in_both_parts_is_said(self):
        self.ear(TALK)
        self.whole()
        self.whole("CALL-AE-02", "locked", people="AR-AE-04,AR-AE-05")
        self.assertIn("People who speak in open and in locked calls: 1.", self.table()[2])

    def test_every_kind_of_talk_has_its_own_table(self):
        urdu = [("me", "قیمت پچاس ہزار روپے ہے", "50000 روپے"), ("them", "جی ہاں، لیکن فہرست پیر تک", ""), ("them", "ٹائی شامل نہیں", "")]
        self.ear(urdu)
        self.whole("CALL-UR-01", talk=urdu, people="UR-01,UR-02", lang="ur")
        self.ear(urdu)
        self.whole("CALL-SA-01", talk=urdu[:1] * 2 + urdu[2:], people="AR-SA-01,AR-SA-02")
        opened, _, text = self.table()
        self.assertEqual((sorted(opened), opened["UR"]["words wrong"], opened["UR"]["yes, no, “yes, but”: right on the screen %"]["of"]), (["SA", "UR"], 0, 1))
        self.assertIn("| | Saudi | Urdu |", text)

    def test_both_at_once_and_a_side_without_sound(self):
        self.ear(TALK)
        folder = self.whole(together=(4, 7))
        self.assertEqual(self.table()[0]["AE"]["lines said while the other side spoke"], 4)
        (folder / "b.wav").unlink()
        t = self.table()[0]["AE"]
        self.assertEqual((t["lines that count"], t["does not count: the sound of its side is missing"]), (4, 6))

    def test_one_native_is_no_result(self):
        self.ear(TALK)
        folder = self.take()
        self.bring(folder, {n: Row(layer3.SIDES[s], t, d) for n, (s, t, d) in enumerate(TALK, 1)})
        opened, _, text = self.table()
        self.assertEqual(opened, {})
        self.assertIn("CALL-AE-01 does not count: not checked by the second native yet", text)
        opened, _, text = self.table("--one-native")
        self.assertEqual(opened["AE"]["lines that count"], 10)
        self.assertIn("Nobody has checked it", text)

    def test_the_same_again_is_the_same_and_asks_nobody(self):
        self.ear(TALK)
        self.whole()
        first = self.table()[0]
        (self.work / "a.json").write_text("{}")                  # a second question to the ear would break now
        self.assertEqual(self.table()[0], first)


class TalkWithoutALine(Folder):
    """The cut misses quiet talk. Only the natives, who hear the whole call, can say so: in the empty rows at the end of their sheets."""
    MISSED, NOT_IN = "somebody speaks and there is no line: places the natives wrote down", "is not in these numbers, and nobody has counted it"
    LEFT, NOBODY = "rows of the natives’ sheets that were left out: nobody can say where they belong", "calls in which nobody filled that in"

    def native(self, folder, role, missed=(), old=False, x_everywhere=False, labels=(), left=0):
        """What a native does: opens the sheet the program made, fills it in, saves it as a table and sends it back. old: a sheet from before these rows.
        labels: what stands in the first column of the rows they filled in, when they wrote over it. left: how many rows have no place in this call."""
        table = [r + [""] * (7 - len(r)) for r in layer3.excel_tables((folder / f"{role}.xlsx").read_bytes())[0]]
        head = next(i for i, r in enumerate(table) if r[4])
        lines, rest = [r for r in table[head + 1:] if r[0].isdigit()], [r for r in table[head + 1:] if not r[0].isdigit()]
        for r in lines:
            r[1:7] = [layer3.SIDES[TALK[int(r[0]) - 1][0]], r[2], *TALK[int(r[0]) - 1][1:], "", "x"]
        free = [r for r in rest if r[0] and len(r[0]) < 5 and not any(r[1:])]
        if not old:
            self.assertGreaterEqual(len(free), max(5, len(missed)), "no empty rows at the end of the sheet")
        for r, cells in zip(free, missed):
            r[1:1 + len(cells)] = cells
        for r, label in zip(free, labels):
            r[0] = label
        for r in free if x_everywhere else ():
            r[6] = "x"
        back = self.work / f"{SECRET} back.csv"
        with open(back, "w", encoding="utf-8-sig", newline="") as f:
            csv.writer(f).writerows([r[:6 + (role == "checker")] for r in table[:head + 1] + lines + ([] if old else rest)])
        code, text = self.run_("sheet", folder.name, f"--{role}", back)
        self.assertIn(f"{left} row{'s of it were' if left != 1 else ' of it was'} left out", text) if left else self.assertNotIn(" of it we", text) or self.assertNotIn(" of it was", text)
        return text

    def both(self, first=(), second=(), code="CALL-AE-01", people="AR-AE-03,AR-AE-04", **how):
        self.ear(TALK)
        folder = self.take(code, people=people)
        return folder, self.native(folder, "writer", first, **how), self.native(folder, "checker", second, **how)

    def test_what_both_natives_heard_without_a_line_is_counted_and_said(self):
        folder, first, second = self.both([("A", "1:05", "ما أبغي"), ("B", "٢:١٠", "سبعة آلاف درهم", "7000")], [("A+B", "3:40", "", "", "x")])
        self.assertIn("somebody speaks and there is no line: W1, W2\n", first)
        self.assertIn("somebody speaks and there is no line: C1, W1, W2\n", second)
        opened, _, text = self.table()
        self.assertEqual((opened["AE"].get(self.MISSED), opened["AE"]["lines that count"], opened["AE"]["words wrong"]), (3, 10, 0))
        self.assertIn(f"| {self.MISSED} | 3 |", text)
        self.assertIn("The natives wrote down 3 places where somebody speaks and there is no line", text.split("## Open calls")[0])
        self.assertNotIn(self.NOT_IN, text)
        self.assertEqual({w for w in ("أبغي", "سبعة", "7000", "1:05", "3:40") if w in first + second + text}, set())
        kept = read_sheet(folder / "words.checked.xlsx").extra
        self.assertEqual(kept, {"W1": Row("A", "ما أبغي", time="1:05"), "W2": Row("B", "سبعة آلاف درهم", "7000", time="٢:١٠"), "C1": Row("A+B", "", "", "x", time="3:40")})

    def test_when_nobody_filled_it_in_the_page_says_that_it_is_missing(self):
        for how in ({}, {"old": True}, {"x_everywhere": True}):                          # an x behind an empty row says nothing about the call
            folder, first, second = self.both(**how)
            self.assertIn("nobody has written down yet where somebody speaks and there is no line", first)
            opened, _, text = self.table()
            self.assertEqual((opened["AE"].get(self.MISSED), opened["AE"]["lines that count"]), ("nobody filled this in", 10), how)
            self.assertIn(self.NOT_IN, text.split("## Open calls")[0])
            shutil.rmtree(folder)

    def test_a_label_that_is_written_a_little_differently_is_the_same_label(self):
        said = [("A", f"{n}:05", "لا") for n in range(1, 7)]
        folder, first, _ = self.both(said, labels=("W 1", "w2.", "W-3", "W٤", "W5)", "W : 6"))
        self.assertEqual(list(read_sheet(folder / "words.xlsx").extra), [f"W{n}" for n in range(1, 7)])
        self.assertIn("somebody speaks and there is no line: W1, W2, W3, W4, W5, W6\n", first)
        self.assertEqual(self.table()[0]["AE"].get(self.MISSED), 6)
        for other in ("W", "WW1", "W1 2", "1W", "X1", "W12345"):
            self.assertEqual((filled := layer3.filled_rows([[other, "A", "1:05", "لا"]], {"line": 0, "who": 1, "time": 2, "words": 3})).extra | {"left": filled.unknown}, {"left": 1}, other)

    def test_talk_in_a_row_without_its_label_is_left_out_and_the_page_says_so(self):
        self.ear(TALK)
        folder = self.take()
        first = self.native(folder, "writer", [("A", "1:05", "ما أبغي"), ("B", "2:10", "سبعة آلاف درهم", "7000")], labels=("", "?"), left=2)
        second = self.native(folder, "checker")
        for text in (first, second):                                                         # the second native's sheet says nothing about it, the call still does
            self.assertIn("2 rows of the first native’s sheet were left out, because no label stands before them: somebody may speak there. Write W1, W2 … there and take the sheet in again", text)
            self.assertNotIn("nobody has written down yet", text)
        opened, _, text = self.table()
        head = text.split("## Open calls")[0]
        self.assertEqual((opened["AE"].get(self.LEFT), opened["AE"].get(self.MISSED), opened["AE"].get(self.NOBODY)), (2, "only in rows that were left out", None))
        self.assertIn("2 rows of the natives’ sheets were left out, because nobody can say where they belong. Each of them can be talk that these numbers do not know.", head)
        self.assertNotIn("nobody filled", text)
        self.assertNotIn("found none", text)
        self.assertEqual({w for w in ("أبغي", "سبعة", "7000", "1:05") if w in first + second + text}, set())
        self.native(folder, "writer", [("A", "1:05", "ما أبغي"), ("B", "2:10", "سبعة آلاف درهم", "7000")])       # the same sheet, with its labels
        self.native(folder, "checker")
        opened, _, text = self.table()
        self.assertEqual((opened["AE"].get(self.LEFT), opened["AE"].get(self.MISSED)), (None, 2))
        self.assertNotIn("left out", text)

    def test_a_dash_in_one_sheet_does_not_hide_a_row_that_was_left_out(self):
        self.ear(TALK)
        folder = self.take()
        self.native(folder, "writer", [("", "", "-")])
        self.native(folder, "checker", [("B", "3:40", "تمام")], labels=("",), left=1)
        opened, _, text = self.table()
        self.assertEqual((opened["AE"].get(self.LEFT), opened["AE"].get(self.MISSED)), (1, 0))
        self.assertIn("1 row of the natives’ sheets was left out, because nobody can say where it belongs. It can be talk that these numbers do not know.", text)
        self.assertNotIn("found none", text)
        self.assertNotIn("left out", self.table("--one-native")[2])                          # only the first sheet counts there

    def test_a_row_with_a_line_of_another_call_is_told_but_is_no_answer(self):
        self.ear(TALK)
        folder = self.take()
        first = self.native(folder, "writer", [("A", "1:05", "لا")], labels=("77",), left=1)
        self.native(folder, "checker")
        self.assertIn("nobody has written down yet where somebody speaks and there is no line", first)
        opened, _, text = self.table()
        self.assertEqual((opened["AE"].get(self.LEFT), opened["AE"].get(self.MISSED)), (1, "nobody filled this in"))
        self.assertIn("1 row of the natives’ sheets was left out", text)
        self.assertIn(self.NOT_IN, text)

    def test_a_dash_says_that_there_is_none(self):
        self.both([("", "", "-")])
        opened, _, text = self.table()
        self.assertEqual(opened["AE"].get(self.MISSED), 0)
        self.assertIn("found none", text)
        self.assertNotIn(self.NOT_IN, text)

    def test_what_one_native_takes_away_still_counts(self):
        folder, *_ = self.both([("A", "1:05", "لا")])
        sheet = read_sheet(folder / "words.checked.xlsx")
        write_sheet(folder / "words.checked.xlsx", folder.name, "ar", json.loads((folder / "lines.json").read_text()), "checker", sheet.rows, {"W1": Row("", "-")})
        self.assertEqual(self.table()[0]["AE"][self.MISSED], 1)

    def test_what_the_second_native_added_stays_when_the_first_sheet_comes_again(self):
        folder, *_ = self.both([("A", "1:05", "لا")], [("B", "3:40", "تمام")])
        self.native(folder, "writer", [("A", "1:05", "لا"), ("A", "2:20", "نعم")])                  # they did not agree, so both look again
        self.assertEqual(read_sheet(folder / "checker.xlsx").extra, {"C1": Row("B", "تمام", time="3:40"), "W1": Row("A", "لا", time="1:05"), "W2": Row("A", "نعم", time="2:20")})
        self.native(folder, "checker")
        self.assertEqual(self.table()[0]["AE"][self.MISSED], 3)

    def test_two_calls_and_only_one_was_looked_through(self):
        self.both([("A", "1:05", "لا")])
        self.both(code="CALL-AE-02")
        opened, _, text = self.table()
        self.assertEqual((opened["AE"].get(self.MISSED), opened["AE"].get("calls in which nobody filled that in")), (1, 1))
        self.assertIn("The natives wrote down 1 place where", text)
        self.assertIn("In 1 of 2 calls nobody", text)

    def test_when_the_empty_rows_are_all_full_it_is_said_and_there_are_new_ones(self):
        self.ear(TALK)
        folder = self.take()
        free = sum(bool(re.fullmatch("W[0-9]+", (r or [""])[0])) for r in layer3.excel_tables((folder / "writer.xlsx").read_bytes())[0])
        self.assertIn("there may be more", self.native(folder, "writer", [("A", f"{n}:00", "لا") for n in range(free)]))
        self.assertEqual((len(read_sheet(folder / "words.xlsx").extra), read_sheet(folder / "words.xlsx").free), (free, free))

    def test_the_rows_can_be_filled_in_a_sheet_that_is_locked(self):
        folder = self.take()
        with zipfile.ZipFile(folder / "writer.xlsx") as z:
            body, styles, texts = (z.read(f"xl/{n}.xml").decode() for n in ("worksheets/sheet1", "styles", "sharedStrings"))
        open_ = [x.find("{*}protection") is not None and x.find("{*}protection").get("locked") == "0" for x in ElementTree.fromstring(styles.split("?>")[1]).find("{*}cellXfs")]
        at = re.findall("<t[^>]*>([^<]*)</t>", texts).index("W1")
        row = next(r for r in re.findall("<row .*?</row>", body) if f"<v>{at}</v>" in r)
        self.assertEqual([open_[int(s)] for s in re.findall(r' s="(\d+)"', row)], [False, True, True, True, True, True])      # the label stays, everything else is theirs


class WhereTheSoundMayGo(Folder):
    """An engine of a company gets the sound of the call. Whether it may, stands in the call's file, and it is asked before anything is sent."""
    def company(self, name, company=None, **more):
        self.ear(TALK, name)
        every = json.loads((self.work / "ears.json").read_text())
        every[name] = {"cmd": every[name]["cmd"], **({"company": company} if company else {}), **more}
        (self.work / "ears.json").write_text(json.dumps(every))

    def filled(self, code="CALL-AE-01", companies=None, part="open"):
        self.ear(TALK)
        folder = self.take(code, part, more=() if companies is None else ("--companies", companies))
        right = {n: Row(layer3.SIDES[s], t, d, "", "x") for n, (s, t, d) in enumerate(TALK, 1)}
        self.bring(folder, right)
        self.bring(folder, right, "checker")
        return folder

    def refused(self, *args):
        code, text = self.run_("count", *args)
        self.assertEqual((code, text.startswith("refused: "), "Nothing was sent" in text), (2, True, True), text)
        self.assertEqual([p for p in self.root.rglob("*") if p.name in ("answers", "logs", "rows.jsonl", ".between")], [])      # no engine was even started
        self.assertEqual({w for w in (*SECRET.split(), "vaultqq", "Soniox", "Microsoft") if w in text}, set())
        return text

    def test_nothing_given_is_this_computer_only(self):
        folder = self.filled()
        self.company("cloud", "Soniox")
        self.assertEqual(json.loads((folder / "meta.json").read_text()).get("may_go_to"), [])
        text = self.refused("--ear1", "cloud")
        self.assertIn("cloud", text)
        self.assertIn("CALL-AE-01", text)
        self.refused("--ear1", "a", "--ear2", "cloud")
        self.refused("--ear1", "a", "--ear2", "", "--others", "cloud")
        self.assertEqual(self.table()[0]["AE"]["lines that count"], 10)                      # the engine on this computer may

    def test_only_the_companies_that_the_permission_names(self):
        folder = self.filled(companies="soniox, Eleven Labs")
        self.assertEqual(json.loads((folder / "meta.json").read_text()).get("may_go_to"), ["soniox", "Eleven Labs"])
        self.company("other", "Microsoft")
        self.company("nameless")                                                             # nobody knows who gets the sound
        self.company("both", "Microsoft", nominal_ms=400)                                    # a company stays a company, also with an assumed time
        for name in ("other", "nameless", "both"):
            self.assertIn(name, self.refused("--ear1", "a", "--ear2", name))
        self.company("cloud", "Soniox")
        self.assertEqual(self.table("--ear2", "cloud")[0]["AE"]["lines that count"], 10)

    def test_an_engine_for_made_up_voices_gets_no_person_whatever_the_permission_says(self):
        self.filled(companies="EchoNova, Contoso")
        every = json.loads((self.work / "ears.json").read_text())
        (self.work / "ears.json").write_text(json.dumps({**every, "sada": {"company": "EchoNova"}, "mai-2.5": {"company": "Contoso"}, "mai-2": {"company": "Contoso"}}))
        meta = self.root / "open/CALL-AE-01/meta.json"
        meta.write_text(json.dumps({**json.loads(meta.read_text()), "invented": False}))    # a real call from here on
        count = lambda second: self.run_("count", "--ear1", "a", "--ear2", second, invented=False)
        with mock.patch.dict(os.environ, {"MADAD_CLIP": "/usr/bin/false"}), mock.patch("layer3.root_of", lambda _: self.root):
            for name in ("sada", "mai-2.5"):                                                 # one vendor keeps what it hears, the other model is a preview
                code, text = count(name)
                self.assertEqual((code, f"refused: {name} may hear made-up voices only" in text, "Nothing was sent" in text), (2, True, True), text)
                self.assertEqual([p for p in self.root.rglob("*") if p.name in ("answers", "logs", "rows.jsonl", ".between")], [])
            self.assertNotIn("made-up voices only", count("mai-2")[1])
            with mock.patch("ears.known", lambda: {"a": every["a"], "sada": {"cmd": ["/usr/bin/false"], "nominal_ms": 500}}):      # the list itself is asked, not only the entry
                self.assertIn("refused: sada may hear made-up voices only", count("sada")[1])

    def test_an_old_file_or_a_broken_field_is_this_computer_only(self):
        folder = self.filled(companies="Soniox")
        self.company("cloud", "Soniox")
        self.company("nameless")
        meta = json.loads((folder / "meta.json").read_text())
        meta.pop("may_go_to", None)
        for more in ({}, *({"may_go_to": x} for x in (None, "Soniox", {"Soniox": True}, True, ["Soniox", 1], [""], [["Soniox"]]))):
            (folder / "meta.json").write_text(json.dumps({**meta, **more}))
            self.refused("--ear1", "nameless" if more == {"may_go_to": [""]} else "cloud")
        self.assertEqual(self.table()[0]["AE"]["calls"], 1)

    def test_one_call_that_may_not_go_stops_all_before_the_first(self):
        self.filled(companies="Soniox")
        self.filled("CALL-AE-02")
        self.filled("CALL-AE-03", part="locked")
        self.company("cloud", "Soniox")
        text = self.refused("--ear1", "cloud")
        self.assertEqual([c in text for c in ("CALL-AE-01", "CALL-AE-02", "CALL-AE-03")], [False, True, False])                  # the locked one stays closed anyway
        self.assertIn("CALL-AE-03", self.refused("CALL-AE-01", "CALL-AE-03", "--ear1", "cloud", "--locked"))
        code, text = self.run_("count", "CALL-AE-01", "--ear1", "cloud")
        self.assertEqual((code, "| calls | 1 |" in text), (0, True), text)

    def test_what_is_no_name_of_a_company_is_refused_and_never_repeated(self):
        for wrong in ("/Users/x", "Soniox,,", "", " ", "x" * 60, "a@b.c", "Soniox;Microsoft"):
            code, text = self.run_("take", "CALL-AE-01", "--part", "open", "--people", "AR-AE-03,AR-AE-04", "--companies", wrong, "--sound", *self.sound())
            self.assertEqual((code, "--companies needs" in text, list(self.root.glob("*/*"))), (2, True, []), wrong)
        code, text = self.run_("take", "CALL-AE-01", "--part", "open", "--people", "AR-AE-03,AR-AE-04", "--companies", SECRET, "--sound", *self.sound())
        self.assertEqual((code, "the sound may go to 1 company" in text, "Khalfan" in text), (0, True, False), text)
        self.assertIn("the sound stays on this computer", self.run_("take", "CALL-AE-02", "--part", "open", "--people", "AR-AE-03,AR-AE-04", "--sound", *self.sound())[1])


class NothingLeaksOut(Folder):
    def words(self):
        return {w for _, t, _ in TALK for w in t.split() if len(w) > 3} | set(SECRET.split()) | {"vaultqq", str(self.root), str(self.work), "/Users", "/var/", "/tmp", "/private"}

    def assert_silent(self, text):
        self.assertEqual({w for w in self.words() if w in text}, set())
        self.assertIsNone(re.search("[\u0600-\u06ff]", text), "a letter of a call")

    def outside(self, *args):
        """The program as somebody starts it, so that a traceback would show."""
        p = subprocess.run([sys.executable, str(Path(layer3.__file__)), args[0], "--invented", "--root", str(self.root), *map(str, args[1:])], capture_output=True, text=True,
                           env={**os.environ, "MADAD_STARTER": str(STARTER), "MADAD_BENCH_WORK": str(self.work)})
        return p.returncode, p.stdout + p.stderr

    def test_no_name_no_path_and_no_word_when_all_goes_well(self):
        self.ear(TALK)
        code, text = self.outside("take", "CALL-AE-01", "--part", "open", "--people", "AR-AE-03,AR-AE-04", "--sound", *self.sound())
        self.assertEqual(code, 0, text)
        folder = self.root / "open/CALL-AE-01"
        right = {n: Row(layer3.SIDES[s], t, d) for n, (s, t, d) in enumerate(TALK, 1)}
        text += self.bring(folder, {**right, 2: Row("B", SECRET, "19")})[1] + self.bring(folder, {n: Row(r.who, r.words, r.numbers, "", "x") for n, r in right.items()}, "checker")[1]
        for args in (("sheet", "CALL-AE-01"), ("count", "--ear1", "a", "--out", self.work / "out"), ("due",)):
            code, more = self.outside(*args)
            self.assertIn(code, (0, 1), more)
            text += more
        self.assertIn("| calls | 1 |", text)
        self.assert_silent(text + (self.work / "out/table.md").read_text(encoding="utf-8") + (self.work / "out/table.json").read_text(encoding="utf-8"))

    def test_no_name_no_path_and_no_word_when_things_break(self):
        self.ear(TALK)
        folder, bad = self.whole(), self.work / f"{SECRET}.xlsx"
        bad.write_bytes(b"PK\x03\x04" + TALK[1][1].encode())
        seen = ""
        for args in (("sheet", "CALL-AE-01", "--writer", bad), ("sheet", "CALL-AE-01", "--writer", self.work / "Khalfan"), ("sheet", SECRET), ("sheet", "CALL-AE-01", "--reader", bad), ("count", "--ear1", bad),
                     ("take", "CALL-AE-02", "--part", "open", "--people", f"{SECRET},AR-AE-01", "--sound", bad), ("take", "CALL-AE-02", "--part", "open", "--people", "AR-AE-01,AR-AE-02", "--sound", bad, bad),
                     ("take", "CALL-AE-02", "--part", SECRET, "--people", "AR-AE-01,AR-AE-02", "--sound", bad), ("due", "--on", SECRET), (SECRET,), ("count", SECRET, "--ear1", "a")):
            code, text = self.outside(*args)
            self.assertNotEqual(code, 0, args)
            self.assertNotIn("Traceback", text)
            seen += text
        for name, content in (("lines.json", TALK[1][1]), ("words.xlsx", TALK[1][1]), ("a.wav", TALK[1][1]), ("meta.json", json.dumps({"code": SECRET, "delete_on": SECRET, "locked": False}))):
            kept = (folder / name).read_bytes()
            (folder / name).write_text(content, encoding="utf-8")
            code, text = self.outside("count", "--ear1", "a")
            self.assertEqual((code, "CALL-AE-01 does not count" in text, "Traceback" in text), (1, True, False), text)
            seen += text + self.outside("due")[1]
            (folder / name).write_bytes(kept)
        (self.root / "open" / SECRET).mkdir()
        seen += self.outside("due")[1]
        (self.work / "ear.py").write_text(f"raise SystemExit('{SECRET}')")
        shutil.rmtree(folder / "answers", ignore_errors=True)
        seen += self.outside("count", "--ear1", "a")[1]
        self.assertIn("(a folder without a proper code)", seen)
        self.assert_silent(seen)

    def test_everything_of_a_call_stays_in_its_folder(self):
        """Answers, rows and logs of the engines hold words of the call. On the delete day one folder goes, and nothing may be left."""
        self.ear(TALK)
        outside = lambda: {p for p in self.work.rglob("*") if p.is_file()}
        folder, before = self.whole(), outside()
        self.table()
        self.assertEqual({p.name for p in outside() - before}, {"table.md", "table.json"})
        self.assertTrue(list((folder / "answers").rglob("*.json")) and (folder / "rows.jsonl").exists())
        self.assertIn(str(folder / ".between"), next((folder / "logs").iterdir()).read_text(encoding="utf-8"))     # the ear's sound was there, too
        self.assertFalse((folder / ".between").exists())

    def test_the_name_in_a_returned_file_is_not_kept(self):
        folder, back = self.take(), self.work / "back.xlsx"
        write_sheet(back, folder.name, "ar", json.loads((folder / "lines.json").read_text()), "writer", {1: Row("A", "تمام")})
        with zipfile.ZipFile(back, "a") as z:
            z.writestr("docProps/core.xml", f"<x>{SECRET}</x>")
        self.run_("sheet", folder.name, "--writer", back)
        with zipfile.ZipFile(folder / "words.xlsx") as z:
            self.assertNotIn(SECRET.encode(), b"".join(z.read(n) for n in z.namelist()))
        self.assertNotIn(SECRET, (folder / "meta.json").read_text())

    def test_people_only_on_the_encrypted_disk(self):
        with mock.patch.object(layer3, "VOLUME", self.work / "disk"):
            for args in (("due",), ("due", "--root", self.root), ("due", "--root", self.work / "disk")):
                self.assertEqual(self.run_(*args, invented=False)[0], 2)
            self.assertEqual(self.run_("due", "--invented", "--root", self.work / "disk/x", invented=False)[0], 2)
            self.assertEqual(self.run_("due", "--invented", invented=False)[0], 2)
        self.assertEqual(self.run_("due")[0], 0)


class Take(Folder):
    def test_one_file_with_two_tracks(self):
        a, b = self.sound()
        both = self.work / "both.flac"
        subprocess.run(["ffmpeg", "-v", "error", "-i", str(a), "-i", str(b), "-filter_complex", "[0:a][1:a]amerge=inputs=2", str(both)], check=True)
        code, text = self.run_("take", "CALL-AE-01", "--part", "open", "--people", "AR-AE-03,AR-AE-04", "--sound", both)
        self.assertEqual((code, "4 lines of A and 6 lines of B" in text), (0, True), text)
        self.assertEqual([x["side"] for x in json.loads((self.root / "open/CALL-AE-01/lines.json").read_text())], [t[0] for t in TALK])
        code, text = self.run_("take", "CALL-AE-02", "--part", "open", "--people", "AR-AE-03,AR-AE-04", "--sound", a)
        self.assertEqual((code, "both people are on one track" in text), (2, True))

    def test_what_is_refused_leaves_nothing_behind(self):
        good, day = ("AR-AE-03,AR-AE-04", str(date.today() + timedelta(days=1))), date.today()
        for people, delete, sound in (("AR-AE-03", good[1], self.sound()), ("AR-AE-03,AR-AE-03", good[1], self.sound()), (good[0], "2028-01-01", self.sound()), (good[0], str(day), self.sound()), (good[0], "30.6.2027", self.sound()),
                                      (good[0], "2027-02-30", self.sound()), (good[0], good[1], [self.work / "none.wav"]), (good[0], good[1], [self.work / "ear.py"] * 2)):
            code, _ = self.run_("take", "CALL-AE-01", "--part", "open", "--people", people, "--delete-on", delete, "--sound", *sound)
            self.assertEqual((code, list(self.root.glob("*/*"))), (2, []), (people, delete))
        self.take(more=("--delete-on", good[1]))
        self.assertEqual(self.run_("take", "CALL-AE-01", "--part", "locked", "--people", good[0], "--sound", *self.sound())[0], 2)
        self.assertEqual(self.run_("take", "CALL-XX-01", "--part", "open", "--people", good[0], "--sound", *self.sound())[0], 2)

    def test_a_side_that_says_nothing_is_said(self):
        a, b = self.sound()
        save(b, np.zeros(16000))
        code, text = self.run_("take", "CALL-AE-01", "--part", "open", "--people", "AR-AE-03,AR-AE-04", "--sound", a, b)
        self.assertEqual((code, "B says nothing in the whole call" in text), (0, True))
        save(a, np.zeros(16000))
        self.assertEqual(self.run_("take", "CALL-AE-02", "--part", "open", "--people", "AR-AE-03,AR-AE-04", "--sound", a, b), (2, "refused: nobody speaks in this sound\n"))

    def test_the_lines_are_cut_at_the_pauses_also_in_noise(self):
        x, want, at = np.zeros(16 * 60_000), [], 1000
        for long, pause in ((900, 700), (2500, 300), (1200, 900), (400, 1500), (6000, 800)):
            x[at * 16: (at + long) * 16] = 4000 * np.sin(np.arange(long * 16) * 0.25)
            want.append([at, at + long])
            at += long + pause
        want[1:3] = [[want[1][0], want[2][1]]]                                      # 300 ms are no end of a line
        for noise in (0, 400, 1000):
            got = speech(x + np.random.default_rng(7).normal(0, noise, len(x)) if noise else x)
            self.assertEqual(len(got), len(want), got)
            self.assertLess(max(abs(p - q) for g, w in zip(got, want) for p, q in zip(g, w)), 120)
        long = speech(np.concatenate([np.zeros(16000), 4000 * np.sin(np.arange(16 * 40_000) * 0.25)]))
        self.assertGreater(len(long), 2)
        self.assertLessEqual(max(b - a for a, b in long), 15_100)
        self.assertEqual((speech(np.zeros(160_000)), speech(np.zeros(10))), ([], []))
        word = np.zeros(16 * 600_000)
        word[16 * 300_000: 16 * 300_400] = 3000
        self.assertEqual([(a // 1000, b // 1000) for a, b in speech(word)], [(299, 300)])           # one "yes" in ten minutes of silence


class Sheets(Folder):
    LINES = [{"n": 1, "side": "me", "start_ms": 0, "end_ms": 900}, {"n": 2, "side": "them", "start_ms": 65_000, "end_ms": 66_000}]

    def one(self, words, numbers="", words2=None, numbers2=None, lang="ar", **more):
        w = Row("A", words, numbers, more.get("cannot", ""))
        c = Row(more.get("who", "A"), words if words2 is None else words2, numbers if numbers2 is None else numbers2, more.get("cannot2", more.get("cannot", "")), more.get("checked", "x"))
        return said(self.LINES[0], Sheet({1: w}), Sheet({1: c}), lang)

    def test_what_is_written_is_read_again_from_right_to_left(self):
        for lang in ("ar", "ur"):
            for role in ("writer", "checker"):
                p, rows = self.work / "s.xlsx", {1: Row("A", 'قال: "ألف" & <خمسة>', "٥٠٠", "", "x" if role == "checker" else ""), 2: Row("A+B", "=1+1", "15/1", "x")}
                write_sheet(p, "CALL-AE-01", lang, self.LINES, role, rows)
                got = read_sheet(p)
                self.assertEqual((got.rows, got.unknown, got.double), (rows, 0, set()))
                with zipfile.ZipFile(p) as z:
                    self.assertIn('rightToLeft="1"', z.read("xl/worksheets/sheet1.xml").decode())
                    self.assertIn('readingOrder="2"', z.read("xl/styles.xml").decode())

    def csv(self, rows, encoding="utf-8-sig", between=",", head=("رقم السطر", "من يتكلم", "الوقت", "الكلام", "الأرقام", "لا أقدر أحدد")):
        p = self.work / "s.csv"
        p.write_bytes("".join(between.join(f'"{c}"' for c in r) + "\r\n" for r in [("الشرح",), head, *rows]).encode(encoding))
        return read_sheet(p)

    def test_other_table_programs_save_it_in_other_ways(self):
        want = {1: Row("A", "السعر، يعني، 15 ألف", "15,000"), 2: Row("B", "تمام")}
        rows = [("1", "A", "00:00", "السعر، يعني، 15 ألف", "15,000", ""), ("2.0", "B", "", "\u200fتمام\u200e ", "", ""), ("", "", "", "", "", "")]
        for encoding, between in (("utf-8-sig", ","), ("utf-8", ";"), ("utf-16", "\t"), ("cp1256", ",")):
            self.assertEqual(self.csv(rows, encoding, between).rows, want, encoding)
        swapped = self.csv([(r[3], r[5], r[0], r[4], r[1], r[2]) for r in rows], head=("The words", "I cannot tell", "Line", "Numbers in digits", "Who speaks", "Time"))
        self.assertEqual(swapped.rows, want)
        self.assertEqual(self.csv([("١", "A", "", "تمام", "", ""), ("۲", "B", "", "لا", "", "")]).rows, {1: Row("A", "تمام"), 2: Row("B", "لا")})

    def test_a_sheet_that_cannot_be_right_is_refused(self):
        with self.assertRaisesRegex(layer3.Refused, "lost a column: I cannot tell"):
            self.csv([], head=("Line", "Who speaks", "Time", "The words", "Numbers in digits"))
        with self.assertRaisesRegex(layer3.Refused, "no row with the names"):
            self.csv([], head=("1", "2", "3", "4", "5"))
        with self.assertRaisesRegex(layer3.Refused, "letters of this sheet were lost"):
            self.csv([("1", "A", "", "????? ????", "", "")] * 3)
        for raw in (b"", b"\xd0\xcf\x11\xe0\x00\x00", b"PK\x03\x04broken", os.urandom(300)):
            (self.work / "s.xlsx").write_bytes(raw)
            with self.assertRaises(layer3.Refused):
                read_sheet(self.work / "s.xlsx")

    def packed(self, parts, **how):
        with zipfile.ZipFile(self.work / "s.xlsx", "w", zipfile.ZIP_DEFLATED) as z:
            for n, x in parts.items():
                z.writestr(n, x, how.get(Path(n).stem))
        return self.work / "s.xlsx"

    def own(self, words):
        write_sheet(self.work / "s.xlsx", "CALL-AE-01", "ar", self.LINES, "writer", {1: Row("A", words), 2: Row("B", "تمام")})
        with zipfile.ZipFile(self.work / "s.xlsx") as z:
            return {n: z.read(n).decode() for n in z.namelist()}

    def test_a_doctype_is_refused_in_every_encoding(self):
        parts, strings = self.own("WORDS"), "xl/sharedStrings.xml"
        laughs = "".join(f'<!ENTITY {b} "{f"&{a};" * 10}">' for a, b in zip("abcdefgh", "bcdefghi"))
        for encoding in ("utf-8", "utf-8-sig", "utf-16", "utf-16-le", "utf-16-be"):
            write = lambda x: ("\ufeff" * encoding.endswith("e") + x.replace('encoding="UTF-8"', f'encoding="{encoding[:6].rstrip("-")}"')).encode(encoding)
            self.assertEqual(read_sheet(self.packed({**parts, strings: write(parts[strings].replace("WORDS", "كلام"))})).rows[1].words, "كلام", encoding)      # the encoding alone is no fault
            for doctype, words in (('<!DOCTYPE sst [<!ENTITY a "كلام">]>', "&a;"), ("<!DOCTYPE sst>", "كلام"), (f'<!DOCTYPE sst [<!ENTITY a "{"x" * 50}">{laughs}]>', "&i;")):
                with self.assertRaises(layer3.Refused, msg=(encoding, doctype[:40])):
                    read_sheet(self.packed({**parts, strings: write(parts[strings].replace("<sst ", doctype + "<sst ").replace("WORDS", words))}))
        for name in parts:                                           # in whichever part it stands
            if name.startswith("xl/"):
                with self.assertRaises(layer3.Refused, msg=name):
                    read_sheet(self.packed({**parts, name: parts[name].replace("?>\n", '?>\n<!DOCTYPE x [<!ENTITY a "b">]>').replace("UTF-8", "utf-16").encode("utf-16")}))

    def test_a_sheet_that_is_far_too_big_is_not_unpacked(self):
        parts, body = self.own("كلام"), "xl/worksheets/sheet1.xml"
        big = {**parts, body: parts[body].replace("<sheetData>", "<sheetData>" + " " * (layer3.PART_LIMIT + 1))}
        with self.assertRaisesRegex(layer3.Refused, "too big"):
            read_sheet(self.packed(big))
        self.assertLess((self.work / "s.xlsx").stat().st_size, 100_000)
        many = {**parts, body: parts[body].replace("<sheetData>", "<sheetData>" + " " * (layer3.PART_LIMIT // 2)), "xl/workbook.xml": re.sub("<sheet .*?/>", lambda m: m[0] * 7, parts["xl/workbook.xml"])}
        with self.assertRaisesRegex(layer3.Refused, "too big"):      # half as big as is allowed, but seven sheets name the same part
            read_sheet(self.packed(many))
        raw = bytearray(self.packed(parts).read_bytes())
        for m in list(re.finditer(rb"PK\x01\x02", raw)):               # the list of contents says every part is smaller than it is
            raw[m.start() + 24: m.start() + 28] = (10).to_bytes(4, "little")
        (self.work / "s.xlsx").write_bytes(raw)
        with self.assertRaisesRegex(layer3.Refused, "broken"):
            read_sheet(self.work / "s.xlsx")
        raw = bytearray(self.packed(parts).read_bytes())
        for m in list(re.finditer(rb"PK\x03\x04", raw)):               # the packed bytes themselves are damaged
            raw[m.start() + 60: m.start() + 90] = b"\xff" * 30
        (self.work / "s.xlsx").write_bytes(raw)
        with self.assertRaisesRegex(layer3.Refused, "broken"):
            read_sheet(self.work / "s.xlsx")

    def test_only_the_two_ways_of_packing_that_can_be_stopped(self):
        """BZIP2 and LZMA unpack a whole block before anybody can stop them. So they are refused before the part is opened, whatever size it says it has."""
        parts, opened, real = self.own("كلام"), [], zipfile.ZipFile.open
        for how in (zipfile.ZIP_STORED, zipfile.ZIP_DEFLATED):
            self.assertEqual(read_sheet(self.packed(parts, sheet1=how)).rows[1].words, "كلام")
        for how in (zipfile.ZIP_BZIP2, zipfile.ZIP_LZMA):
            for name in ("sharedStrings", "sheet1", "workbook", "styles"):
                raw = bytearray(self.packed({n: x + "<!-- -->" * 200_000 if name in n and "rels" not in n else x for n, x in parts.items()}, **{name: how}).read_bytes())
                for m in list(re.finditer(rb"PK\x01\x02", raw)):
                    if raw[m.start() + 10] == how:
                        raw[m.start() + 24: m.start() + 28] = (10).to_bytes(4, "little")
                (self.work / "s.xlsx").write_bytes(raw)
                opened.clear()
                with mock.patch.object(zipfile.ZipFile, "open", lambda z, n, *a, **k: opened.append(n) or real(z, n, *a, **k)), self.assertRaisesRegex(layer3.Refused, "broken", msg=(how, name)):
                    read_sheet(self.work / "s.xlsx")
                self.assertEqual([n for n in opened if name in n and "rels" not in n], [], (how, name))

    def test_the_shape_in_which_excel_and_libreoffice_save_it(self):
        """Written by hand after their files: neither of the two programs is on the computer where this was made."""
        main, rel, package, head = layer3.MAIN, layer3.REL, layer3.PACKAGE, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>\r\n'
        names = [layer3.COLUMNS[k][1] + "\n" + layer3.COLUMNS[k][0] for k in ("line", "who", "time", "words", "numbers", "cannot")]
        plain = "".join(f'<si><t xml:space="preserve">{x}</t></si>' for x in (*names, "1", "A", "00:00", "2", "B", "x"))
        link = lambda *to: head + f'<Relationships xmlns="{package}/relationships">' + "".join(f'<Relationship Id="rId{n}" Type="{rel}/{t}" Target="{f}"/>' for n, t, f in to) + "</Relationships>"
        cells = lambda r, style, *v: "".join(f'<c r="{c}{r}" s="{style}" t="s"><v>{x}</v></c>' for c, x in zip("ABCDEF", v) if x is not None)
        more = 'xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006" mc:Ignorable="x14ac xr" xmlns:x14ac="http://schemas.microsoft.com/office/spreadsheetml/2009/9/ac" xmlns:xr="http://schemas.microsoft.com/office/spreadsheetml/2014/revision"'
        excel = {
            "xl/workbook.xml": head + f'<workbook xmlns="{main}" xmlns:r="{rel}" {more}><fileVersion appName="xl" lastEdited="7" lowestEdited="7" rupBuild="26026"/><workbookPr defaultThemeVersion="166925"/><bookViews><workbookView xWindow="0" yWindow="0" windowWidth="28800" windowHeight="12210"/></bookViews>'
            '<sheets><sheet name="CALL-AE-01" sheetId="1" r:id="rId1"/></sheets><calcPr calcId="191029"/></workbook>',
            "xl/_rels/workbook.xml.rels": link((3, "styles", "styles.xml"), (2, "theme", "theme/theme1.xml"), (1, "worksheet", "worksheets/sheet1.xml"), (4, "sharedStrings", "sharedStrings.xml")),
            "xl/styles.xml": head + f'<styleSheet xmlns="{main}" {more}><fonts count="1" x14ac:knownFonts="1"><font><sz val="11"/></font></fonts><cellStyleXfs count="1"><xf numFmtId="0"/></cellStyleXfs><cellXfs count="3"><xf numFmtId="0" xfId="0"/><xf numFmtId="49" xfId="0" applyNumberFormat="1"/><xf numFmtId="9" xfId="0" applyNumberFormat="1"/></cellXfs></styleSheet>',
            "xl/sharedStrings.xml": head + f'<sst xmlns="{main}" count="16" uniqueCount="14">{plain}<si><r><rPr><b/><sz val="12"/><rFont val="Arial"/></rPr><t xml:space="preserve">الدفعة </t></r><r><rPr><sz val="12"/></rPr><t>الأولى</t></r><phoneticPr fontId="1"/></si></sst>',
            "xl/worksheets/sheet1.xml": head + f'<worksheet xmlns="{main}" xmlns:r="{rel}" {more} xr:uid="{{00000000-0001-0000-0000-000000000000}}"><dimension ref="A1:F3"/><sheetViews><sheetView rightToLeft="1" tabSelected="1" workbookViewId="0"/></sheetViews><sheetFormatPr defaultRowHeight="15" x14ac:dyDescent="0.25"/><sheetData>'
            f'<row r="1" spans="1:6" ht="36" customHeight="1" x14ac:dyDescent="0.25">{cells(1, 1, 0, 1, 2, 3, 4, 5)}</row><row r="2" spans="1:6" x14ac:dyDescent="0.25">{cells(2, 1, 6, 7, 8, 12)}<c r="E2" s="2"><v>0.3</v></c><c r="F2" s="1"/></row>'
            f'<row r="3" spans="1:6" x14ac:dyDescent="0.25"><c r="A3"><v>2</v></c>{cells(3, 1, None, 10, None, None, None, 11)}</row></sheetData><pageMargins left="0.7" right="0.7" top="0.75" bottom="0.75" header="0.3" footer="0.3"/></worksheet>'}
        row = 'customFormat="false" ht="12.8" hidden="false" customHeight="false" outlineLevel="0" collapsed="false"'
        libre = {
            "xl/_rels/workbook.xml.rels": link((1, "theme", "theme/theme1.xml"), (2, "styles", "styles.xml"), (3, "worksheet", "worksheets/sheet1.xml"), (4, "sharedStrings", "sharedStrings.xml")),
            "xl/workbook.xml": head + f'<workbook xmlns="{main}" xmlns:r="{rel}"><fileVersion appName="Calc"/><workbookPr backupFile="false" showObjects="all" date1904="false"/><workbookProtection/><bookViews><workbookView showHorizontalScroll="true" tabRatio="500" firstSheet="0" activeTab="0"/></bookViews>'
            '<sheets><sheet name="CALL-AE-01" sheetId="1" state="visible" r:id="rId3"/></sheets><calcPr iterateCount="100" refMode="A1" iterate="false" iterateDelta="0.001"/></workbook>',
            "xl/styles.xml": head + f'<styleSheet xmlns="{main}"><numFmts count="3"><numFmt numFmtId="164" formatCode="General"/><numFmt numFmtId="165" formatCode="@"/><numFmt numFmtId="166" formatCode="0%"/></numFmts><cellStyleXfs count="1"><xf numFmtId="164"/></cellStyleXfs><cellXfs count="3"><xf numFmtId="164" xfId="0"/><xf numFmtId="165" xfId="0"/><xf numFmtId="166" xfId="0"/></cellXfs></styleSheet>',
            "xl/sharedStrings.xml": head + f'<sst xmlns="{main}" count="16" uniqueCount="13">{plain}<si><t xml:space="preserve">الدفعة الأولى</t></si></sst>',
            "xl/worksheets/sheet1.xml": head + f'<worksheet xmlns="{main}" xmlns:r="{rel}" xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006"><sheetPr filterMode="false"><pageSetUpPr fitToPage="true"/></sheetPr><dimension ref="A1:F3"/><sheetViews><sheetView showFormulas="false" rightToLeft="true" workbookViewId="0"/></sheetViews>'
            f'<sheetData><row r="1" {row}>{cells(1, 1, 0, 1, 2, 3, 4, 5)}</row><row r="2" {row}>{cells(2, 1, 6, 7, 8, 12)}<c r="E2" s="2" t="n"><v>0.3</v></c><c r="F2" s="1"/></row><row r="3" {row}><c r="A3" s="0" t="n"><v>2</v></c>{cells(3, 1, None, 10, None, None, None, 11)}</row></sheetData></worksheet>'}
        for name, parts in (("Excel", excel), ("LibreOffice", libre)):
            self.assertEqual(read_sheet(self.packed(parts)), Sheet({1: Row("A", "الدفعة الأولى", "30%"), 2: Row("B", "", "", "x")}), name)

    def test_what_excel_makes_of_numbers_is_undone(self):
        day = (date(2027, 4, 15) - date(1899, 12, 30)).days
        for value, form, want in (("0.3", "0%", "30%"), ("0.125", "0.0%", "12.5%"), ("0.145833333333333", "h:mm", "3:30"), (str(day), "d/m/yyyy", "15/4"), (str(day), '[$-409]d "of" mmm', "15/4"), ("15000", "#,##0", "15000"), ("7.5", "General", "7.5"),
                                  ("157500", "", "157500"), ("0.3", '0.0 "day %"', "0.3")):
            self.assertEqual(layer3.as_typed(value, form, date(1899, 12, 30)), want)
        p = self.work / "s.xlsx"
        write_sheet(p, "CALL-AE-01", "ar", self.LINES, "writer", {1: Row("A", "ثلاثين بالمية", "FILL"), 2: Row("B", "تمام")})
        with zipfile.ZipFile(p) as z:
            parts = {n: z.read(n).decode() for n in z.namelist()}
        fill = re.findall("<t[^>]*>([^<]*)</t>", parts["xl/sharedStrings.xml"]).index("FILL")
        body, styles = parts["xl/worksheets/sheet1.xml"], parts["xl/styles.xml"]
        parts["xl/worksheets/sheet1.xml"] = re.sub(rf'(<c r="E\d+") s="\d+" t="s"><v>{fill}</v>', r'\1 s="9"><v>0.3</v>', body)
        parts["xl/styles.xml"] = styles.replace("</cellXfs>", '<xf numFmtId="9" fontId="0" fillId="0" borderId="0" xfId="0"/></cellXfs>')
        with zipfile.ZipFile(p, "w") as z:
            for n, x in parts.items():
                z.writestr(n, x)
        self.assertEqual(read_sheet(p).rows[1].numbers, "30%")

    def test_the_numbers_column_in_all_ways_of_writing(self):
        value = lambda cell, lang="ar": [(f.kind, f.value) for f in numbers_in(cell, lang)]
        for cell in ("15000 درهم", "١٥٠٠٠ درهم", "۱۵۰۰۰ درهم", "15,000 درهم", "١٥٬٠٠٠ درهم", "خمستعش ألف درهم"):
            self.assertEqual(value(cell), [("amount", 15000)], cell)
        self.assertEqual(value("15000، 30%"), [("number", 15000), ("percent", 30)])
        self.assertEqual(value("٪30"), [("percent", 30)])
        self.assertEqual(value("15/4، 3:30، 7٫5 دينار"), [("date", "15-4"), ("time", 210), ("amount", 7.5)])
        self.assertEqual(value("1,57,500 روپے", "ur"), [("amount", 157500)])
        self.assertEqual((value("ڈیڑھ لاکھ", "ur"), value(""), value("-"), value("كلام")), ([("number", 150000)], [], [], []))

    def test_words_and_digits_are_laid_together(self):
        for words, digits_, lang in (("الاجتماع الساعة ثلاث ونص", "3:30", "ar"), ("الاجتماع الساعة ثلاث ونص", "3.5", "ar"), ("الموعد خمستعش أبريل", "15", "ar"), ("الموعد خمستعش أبريل", "15/4/2027", "ar"), ("بعد أسبوعين", "2", "ar"),
                                     ("15 جنوری 2027", "15، 1، 2027", "ur"), ("ڈیڑھ لاکھ روپے", "150000", "ur"), ("رقمي صفر خمسة خمسة واحد اثنين", "05512", "ar")):
            got = facts_of(words, digits_, lang)
            self.assertEqual((got.by_hand, got.not_in_digits, got.facts), (0, 0, [[f.kind, f.value, f.unit] for f in key_facts.read(words, lang)]), words)

    def test_what_a_person_wrote_wins_over_the_reader(self):
        text = "تمام ما ندفع هالكثر ألف درهم"
        got = facts_of(text, "18000", "ar")
        self.assertEqual((got.by_hand, [f[:2] for f in got.facts if f[0] != "not"]), (1, [["number", 18000]] if not [f for f in key_facts.read(text, "ar") if f.kind == "amount"] else [["amount", 18000]]))
        self.assertIsNone(got.words)                                 # "ما" also stands in "تمام"
        got = facts_of("السعر كذا", "18000 درهم، 30%", "ar")
        self.assertEqual((got.facts, got.words, got.by_hand), ([["amount", 18000, "dirham"], ["percent", 30, None]], ["", ""], 2))
        self.assertEqual(facts_of("السعر تسعة آلاف درهم", "", "ar").not_in_digits, 1)

    def test_when_two_natives_say_the_same(self):
        for a, b, lang in (("الدفعة الأولى خمسين بالمية", "الدفعه الاولى 50%", "ar"), ("نرسل الـ invoice", "نرسل الـ إنفويس", "ar"), ("تمام.", "تمام", "ar"), ("۵۰ ہزار روپے", "پچاس ہزار روپے", "ur")):
            self.assertEqual(self.one(a, "", b, lang=lang).why, "", (a, b))
        for more in (dict(words2="السعر تسعين ألف"), dict(words2="السعر مب سبعين ألف"), dict(numbers2="90000"), dict(cannot2="x"), dict(who="A+B"), dict(words2="")):
            self.assertEqual(self.one("السعر سبعين ألف", "70000", **more).why, "settle", more)
        self.assertEqual(self.one("السعر سبعين ألف", "", numbers2="70000").why, "")

    def test_lines_that_do_not_count(self):
        self.assertEqual([self.one("", cannot="x").why, self.one("كلام", cannot="نعم").why, self.one("").why, self.one("كلام", checked="").why, self.one("15000", "السعر خمستعش ألف درهم").why], ["cannot", "cannot", "empty", "unchecked", "swapped"])
        self.assertEqual([self.one("كلام", cannot=c).why for c in ("لا", "-", "0", "FALSE", "نہیں")], [""] * 5)
        nothing = self.one("-")
        self.assertEqual((nothing.why, nothing.text, nothing.facts), ("", "", []))
        row = Row("B", "كلام", "", "", "x")
        self.assertEqual(said(self.LINES[0], Sheet({1: row}), Sheet({1: row}), "ar").why, "voice")
        self.assertEqual(said(self.LINES[0], Sheet({1: row}, {1}), Sheet({1: row}), "ar").why, "double")
        self.assertEqual(said(self.LINES[0], Sheet({1: row}), Sheet(), "ar").why, "missing")
        for who, side in (("أ", "me"), ("a", "me"), ("ب", "them"), ("", "them")):
            self.assertEqual(layer3.one_opinion(Row(who, "كلام"), side), ("words", "كلام"))

    def test_a_sheet_of_another_call_or_with_a_line_twice_is_not_taken(self):
        folder = self.take()
        p = self.work / "s.xlsx"
        write_sheet(p, folder.name, "ar", self.LINES, "checker")
        self.assertEqual(self.run_("sheet", folder.name, "--checker", p), (2, "refused: the first native's sheet comes first: --writer\n"))
        write_sheet(p, "CALL-AE-09", "ar", [{**self.LINES[0], "n": 99}], "writer")
        self.assertEqual(self.run_("sheet", folder.name, "--writer", p)[0], 2)
        write_sheet(p, folder.name, "ar", self.LINES[:1] * 2, "writer")
        self.assertEqual(self.run_("sheet", folder.name, "--writer", p)[0], 1)                  # twice the same is no contradiction
        body = self.csv([("1", "A", "", "تمام", "", ""), ("1", "A", "", "لا", "", "")])
        self.assertEqual(body.double, {1})
        self.assertEqual(self.run_("sheet", folder.name, "--writer", self.work / "s.csv"), (2, "refused: these lines stand twice in the sheet: 1. Nothing was taken in\n"))


class Due(Folder):
    def test_past_today_missing_and_no_day(self):
        today = date(2027, 5, 10)
        for code, value in (("CALL-AE-01", "2027-05-01"), ("CALL-SA-01", "2027-05-10"), ("CALL-QA-01", None), ("CALL-KW-01", "soon"), ("CALL-OM-01", "2027-02-30"), ("CALL-UR-01", "٢٠٢٧-٠٦-٠١"), ("AR-SA-07", "2027-12-31"), ("UR-12", "2028-01-01"),
                            ("CALL-UR-02", 20271231)):
            folder = self.root / ("locked" if code == "UR-12" else "open") / code
            folder.mkdir(parents=True)
            (folder / "meta.json").write_text(json.dumps({"code": SECRET, **({} if value is None else {"delete_on": value})}), encoding="utf-8")
        (self.root / "open/CALL-AE-05").mkdir()
        code, text = self.run_("due", "--on", today)
        self.assertEqual(code, 1)
        self.assertEqual(text.splitlines(), [
            "2027-05-10: 10 calls and voices, 8 need somebody now", "  NO DAY         CALL-AE-05: its file is gone or broken", "  NO DAY         CALL-KW-01: what stands there as its delete day is no day",
            "  NO DAY         CALL-OM-01: what stands there as its delete day is no day", "  NO DAY         CALL-QA-01: no delete day stands in its file", "  NO DAY         CALL-UR-02: what stands there as its delete day is no day",
            "  OVERDUE        CALL-AE-01: since 2027-05-01, 9 days", "  DELETE TODAY   CALL-SA-01", "  TOO LATE A DAY UR-12: 2028-01-01, and the permission ends on 2027-12-31", "  later: 2, the next on 2027-06-01"])

    def test_nothing_is_due(self):
        self.take()
        self.assertEqual(self.run_("due"), (0, f"{date.today()}: 1 calls and voices, 0 need somebody now\n  later: 1, the next on 2027-12-31\n"))

    def test_sound_beside_the_calls_is_named_too(self):
        folder = self.take()
        (folder.parent / ".DS_Store").write_text("")
        self.assertEqual(self.run_("due")[0], 0)
        (folder.parent / ".CALL-AE-02.part").mkdir()                                           # the computer went off in the middle of "take"
        (folder.parent / f"{SECRET}.m4a").write_text("")
        code, text = self.run_("due")
        self.assertEqual((code, "  2 things lie beside the calls" in text, SECRET in text), (1, True, False))

    def test_a_call_past_its_day_or_without_one_is_not_heard(self):
        self.ear(TALK)
        meta = self.whole() / "meta.json"
        for value, what in ((str(date.today() - timedelta(days=1)), "its delete day is over"), (None, "it has no day on which it is deleted"), ("soon", "it has no day on which it is deleted")):
            meta.write_text(json.dumps({**json.loads(meta.read_text()), "delete_on": value}))
            opened, _, text = self.table()
            self.assertEqual((opened, f"CALL-AE-01 does not count: {what}" in text), ({}, True))
        meta.write_text(json.dumps({**json.loads(meta.read_text()), "delete_on": str(date.today())}))
        self.assertEqual(self.table()[0]["AE"]["calls"], 1)                                     # the permission holds until the end of the day


if __name__ == "__main__":
    unittest.main()
