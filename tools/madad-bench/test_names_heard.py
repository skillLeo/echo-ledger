"""Tests of names_heard.py: what an ear is told, and the counting. No engine, no sound.
    MADAD_STARTER=... python3 -m unittest test_names_heard   (from this folder)"""
import unittest

import names_heard as nh
from counting import NAMES, bare

LINE = {"id": "A", "lang": "ar", "text": "اسأل خالد مو حسين.", "facts": [["name", "khalid", "listed"], ["not", "not", None], ["name", "hussain", None]], "words": ["خالد", "مو", "حسين"]}
TALK = {"id": "B", "lang": "ar", "text": "الخط كان ضعيف شوي.", "facts": [], "words": []}


class Told(unittest.TestCase):
    def test_the_names_of_the_list_come_first_and_the_rest_is_never_said(self):
        for lang, column in nh.COLUMN.items():
            names = nh.told(lang, 100)
            listed = list(dict.fromkeys(n[column] for n in NAMES.values() if n["listed"]))
            self.assertEqual(names[:len(listed)], listed)
            self.assertEqual((len(names), len(set(names))), (100, 100))
            spoken = {bare(x) for n in NAMES.values() for x in (n["en"], n["ar"], n["ur"], *n["more"])}
            self.assertEqual({bare(n) for n in names[len(listed):]} & spoken, set())

    def test_never_more_than_asked_for(self):
        self.assertEqual(len(nh.told("ar", 7)), 7)


class Counted(unittest.TestCase):
    def ways(self, without, with_list, talk=("الخط كان ضعيف شوي.", "الخط كان ضعيف شوي.")):
        answers = {("A", False): without, ("A", True): with_list, ("B", False): talk[0], ("B", True): talk[1]}
        return nh.table([LINE], [TALK], answers, lambda row: 1800)

    def test_a_name_on_the_list_and_one_that_is_not(self):
        ways = self.ways("اسأل خلود مو حسين.", "اسأل خالد مو حسن.")
        self.assertEqual((nh.share(ways[False]["counts"], "name"), nh.share(ways[False]["counts"], "new name")), ((0, 1), (1, 1)))
        self.assertEqual((nh.share(ways[True]["counts"], "name"), nh.share(ways[True]["counts"], "new name")), ((1, 1), (0, 1)))
        self.assertEqual(nh.share(ways[True]["counts"], "name", "ur"), (0, 0))

    def test_a_name_nobody_said_in_other_talk(self):
        ways = self.ways(LINE["text"], LINE["text"], (TALK["text"], "الخط كان خالد شوي."))
        self.assertEqual([(w["never said"], w["hours"]) for w in ways.values()], [(0, 0.5), (1, 0.5)])

    def test_a_clip_that_was_heard_one_way_only_does_not_count(self):
        ways = nh.table([LINE], [], {("A", True): LINE["text"]}, lambda row: 0)
        self.assertEqual(nh.share(ways[True]["counts"], "name"), (0, 0))


if __name__ == "__main__":
    unittest.main()
