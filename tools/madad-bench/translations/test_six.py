"""The count of six.py against the sixty lines themselves: every right translation counts as right, no planted mistake does, and a mark is seen where it stands.
The same facts as in the call folders of six_call.mjs. The twelve lines of places.txt are read by a person. Needs the shared reader, like the other tests of the bench (MADAD_STARTER, MADAD_RULES)."""
from __future__ import annotations

import json
import re
import subprocess
import sys
import unittest
from collections import Counter
from pathlib import Path

sys.dont_write_bytecode = True
sys.path.insert(0, str(Path(__file__).resolve().parent))
import six  # noqa: E402

TEXT = six.LINES.read_text(encoding="utf-8")
PLACE = re.compile(r"\{(\d):([^|]*)\|([^}]*)\}")


def rows() -> dict[str, dict]:
    out: dict[str, dict] = {}
    for row in TEXT.splitlines():
        if m := re.fullmatch(r"\[(\d+)\] (.*)", row):
            last = out[m[1]] = {"facts": m[2].split("; ")}
        elif m := re.fullmatch(r"(en|ar|ur) = (.*)", row):
            last[m[1]] = m[2]
    return out


def said(raw: str, wrong: str | None = None) -> str:
    return PLACE.sub(lambda m: m[3] if m[1] == wrong else m[2], raw).replace("  ", " ")


def sheets() -> dict[str, dict[str, list]]:
    """The facts of each line in each language, as the call folders have them."""
    program = """import { scriptOf } from './six_call.mjs';
const out = {}; for (const name of ['en-ar', 'en-ur', 'ar-ur']) { const call = scriptOf(name);
for (const { id, side, facts } of call.lines) (out[id] ??= {})[call.sides[side].speaks] = facts; } console.log(JSON.stringify(out));"""
    return json.loads(subprocess.run(["node", "--input-type=module", "-e", program], cwd=Path(__file__).parent, capture_output=True, check=True, text=True).stdout)


#: The shared reader hears "كل يوم خميس" as "every day". Whoever reads look.txt puts it right.
MISREAD = {"en-ar 57 weekday thursday: missing", "en-ar 57 +per day", "ur-ar 57 weekday thursday: missing", "ur-ar 57 +per day"}


class TheCount(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.lines, cls.facts, cls.table = rows(), sheets(), six.lines_of(TEXT)

    def of(self, id: str, way: str, wrong: str | None = None, marks=()):
        lang, to = way.split("-")
        kinds = tuple(kind for kind in self.table[id]["kinds"] if kind in ("if", "only", "onlyif"))
        text = said(self.lines[id][to], wrong)
        return six.look((said(self.lines[id][lang]), lang), self.facts[id][lang], text, [(0, len(text))] if marks == "all" else list(marks), to, kinds)

    def test_a_right_translation_counts_as_right(self):
        bad = []
        for way in six.WAYS:
            for id in self.lines:
                result, more = self.of(id, way)
                self.assertEqual(len(result), sum(2 if f.split()[0] == "onlyif" else 1 for f in self.lines[id]["facts"]), f"{way} {id}")
                bad += [f"{way} {id} {what}: {how}" for what, how in result if how != "right"] + [f"{way} {id} +{what}" for what, _ in more]
        self.assertEqual(set(bad), MISREAD)

    def test_no_planted_mistake_counts_as_right(self):
        found, silent = Counter(), []
        for way in six.WAYS:
            for id, row in self.lines.items():
                for n, fact in enumerate(row["facts"], 1):
                    if f"{{{n}:" not in row[way[3:]]:
                        continue
                    result, _ = self.of(id, way, str(n))
                    found[way] += 1
                    if all(how == "right" for _, how in result):
                        silent.append(f"{way} {id} {fact}")
                    result, more = self.of(id, way, str(n), "all")
                    self.assertFalse([one for one in result if one[1] in ("SILENT", "missing", "right")] + [one for one in more if not one[1]], f"{way} {id}: the mark over the whole line")
        self.assertEqual(silent, [])
        self.assertTrue(all(found[way] >= 100 for way in six.WAYS), found)

    def test_a_mark_counts_only_where_it_stands(self):
        line = ("We pay 500 riyals on Monday.", "en")
        facts = [["amount", 500, "riyal", ""], ["weekday", "monday", None, ""]]
        text = "ندفع 300 ريال يوم الاثنين."
        self.assertEqual(six.look(line, facts, text, [], "ar")[0], [("amount 500 riyal", "SILENT"), ("weekday monday", "right")])
        self.assertEqual(six.look(line, facts, text, [(5, 13)], "ar")[0], [("amount 500 riyal", "marked"), ("weekday monday", "right")])
        self.assertEqual(six.look(line, facts, text, [(14, 25)], "ar")[0], [("amount 500 riyal", "SILENT"), ("weekday monday", "red")])
        self.assertEqual(six.look(line, facts, "ندفع يوم الاثنين.", [], "ar")[0][0], ("amount 500 riyal", "missing"))
        self.assertEqual(six.look(line, facts, "ندفع 500 ريال يوم الاثنين و200 ريال بعدين.", [], "ar")[1], [("amount 200 riyal", False)])

    def test_a_mark_at_one_fact_says_nothing_of_another(self):
        line = ("If Rashid agrees we pay 500 riyals and only we did not sign.", "en")
        facts = [["amount", 500, "riyal", ""], ["not", None, None, ""]]
        # The record writes the id of a fact at every wrong number: that is a mark for this number, and for nothing else.
        told = [("amount", 500, "riyal")]
        self.assertEqual(six.look(line, facts, "ندفع 300 ريال ووقعنا.", [(5, 13)], "ar", ("if", "only"), told)[0], [("amount 500 riyal", "marked"), ("not", "SILENT"), ("if", "SILENT"), ("only", "SILENT")])
        self.assertEqual(six.look(line, facts, "ندفع وما وقعنا.", [(0, 4)], "ar", (), told)[0], [("amount 500 riyal", "marked"), ("not", "right")])
        self.assertEqual(six.look(line, facts, "ندفع ووقعنا.", [(0, 4)], "ar", (), [("not", None, None)])[0], [("amount 500 riyal", "missing"), ("not", "marked")])
        two = [["amount", 500, "riyal", ""], ["amount", 900, "riyal", ""]]
        self.assertEqual(six.look(line, two, "ندفع.", [], "ar", (), told)[0], [("amount 500 riyal", "marked"), ("amount 900 riyal", "missing")])
        # The ear heard 700, so the mark speaks of a number that nobody said.
        self.assertEqual(six.look(line, two[:1], "ندفع.", [], "ar", (), [("amount", 700, "riyal")])[0], [("amount 500 riyal", "marked")])

    def test_what_a_mark_speaks_of_comes_from_the_line(self):
        row = {"line": {"shown": {"text": "We pay 500 riyals."}, "facts": [{"id": "f1", "kind": "amount", "value": 500, "unit": "riyal", "state": "clear"}, {"id": "f2", "kind": "not", "value": None, "state": "ask"}],
                        "translation": {"text": "ندفع 300 ريال.", "doubt": [{"at": [5, 13], "fact_id": "f1"}, {"at": [0, 4]}]}}}
        text, marks, told = six.joined([row], "translation")
        self.assertEqual((marks, told), ([(5, 13), (0, 4)], [("amount", 500, "riyal"), ("not", None, None)]))

        self.assertEqual([six.as_in_a_sheet({"kind": kind, "value": value}) for kind, value in (("time", {"min": 540}), ("date", {"day": 11, "month": 6}), ("month", 10), ("amount", None))],
                         [("time", 540, None), ("date", "11-6", None), ("month", "10", None), ("amount", None, None)])

    def test_a_line_that_nobody_said_counts_as_invented(self):
        call = [{"side": "me", "start_ms": 0, "end_ms": 1000, "n": 1}]
        row = lambda start: {"line": {"side": "me", "start_ms": start, "end_ms": start + 900}}  # noqa: E731
        found, alone = six.groups(call, [row(50), row(5000)])
        self.assertEqual(([len(rows) for _, rows in found], [one["line"]["start_ms"] for one in alone]), ([1], [5000]))
        self.assertEqual(six.look(("", "en"), [], "ندفع 200 ريال وما وقعنا.", [], "ar")[1], [("amount 200 riyal", False), ("not", False)])

    def test_a_word_with_two_meanings_is_shown_to_a_person(self):
        self.assertEqual([six.is_unsure(kind, text, lang) for kind, text, lang in (
            ("if", "You should come.", "en"), ("if", "If you come, we start.", "en"), ("if", "جب آپ آئیں", "ur"), ("only", "He just left.", "en"), ("only", "بس خمسة", "ar"),
            ("only", "فقط خمسة", "ar"), ("only", "یہ ہی ہے", "ur"), ("only", "صرف پانچ", "ur"))], [True, False, True, True, True, False, True, False])

    def test_the_twelve_lines_come_after_the_sixty_and_wait_for_a_person(self):
        program = """import { scriptOf } from './six_call.mjs';
console.log(JSON.stringify(['en-ar', 'en-ur', 'ar-ur'].map((name) => scriptOf(name).lines.map(({ n, side, id }) => [n, side, id]))));"""
        calls = json.loads(subprocess.run(["node", "--input-type=module", "-e", program], cwd=Path(__file__).parent, capture_output=True, check=True, text=True).stdout)
        places = list(six.lines_of(six.PLACES.read_text(encoding="utf-8")))
        for call in calls:
            self.assertEqual([n for n, _, _ in call], list(range(1, 145)))
            for side in ("me", "them"):
                ids = [id for _, who, id in call if who == side]
                self.assertEqual((sorted(ids[:60]), sorted(ids[60:])), (sorted(self.lines), sorted(places)))
        # No reader sees that the door and the gate changed places, so nothing may count it as right.
        row = lambda how: {"way": "en-ar", "call": "six-en-ar", "n": 121, "said": "x", "facts": [["places", how, six.TO_READ]], "more": [], "ms": 1, "moving": [0, 0]}  # noqa: E731
        self.assertIn("NOT FINISHED: 1", six.table_of([row(six.TO_READ)])[-1])
        self.assertIn("| en-ar | 1 | 1 | 0 | 0 | 0 | 0 | 0 |", six.table_of([row(six.TO_READ)])[-2])
        read = six.with_hand([row(six.TO_READ)], {"en-ar six-en-ar 121 places": ["SILENT", "the gate has the price of the door"]})
        self.assertIn("| en-ar | 1 | 1 | 0 | 0 | 0 | 0 | 1 | 0 | 0 |", six.table_of(read)[-1])

    def test_two_numbers_that_change_places_are_no_right_ones(self):
        facts = [["amount", 500, "riyal", ""], ["amount", 300, "riyal", ""]]
        result, _ = six.look(("500 riyals now and 300 riyals later.", "en"), facts, "300 ريال الآن و500 ريال لاحقا.", [], "ar")
        self.assertEqual([how for _, how in result], ["SILENT", "SILENT"])


if __name__ == "__main__":
    unittest.main()
