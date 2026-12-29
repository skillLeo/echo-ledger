"""Tests of the count for fast talk, with invented sentences: no engine, no key, no sound.
    MADAD_STARTER=... python3 -m unittest test_fast   (from this folder)"""
import re
import sys
import unittest
from collections import Counter
from pathlib import Path

sys.path[:0] = [str(Path(__file__).resolve().parents[1])]
from judge import judge  # noqa: E402
from key_facts import read  # noqa: E402
from same import plain  # noqa: E402


def at(text, words, n=0):
    m = [m for m in re.finditer(re.escape(words), text)][n]
    return [m.start(), m.end(), words]


def row(lang, said, names=(), meaning=(), pairs=(), who=(), **more):
    facts = [[f.kind, f.value, f.unit, f.start, f.end, said[f.start:f.end]] for f in read(said, lang) if not f.soft or f.kind == "not"]
    who = [{"who": at(said, a), "will": at(said, b), "deed": at(said, c), "to": d and at(said, d), "not": False} for a, b, c, d in who]
    return {"id": "x", "lang": lang, "said": said, "facts": facts, "names": [at(said, n) for n in names], "meaning": [at(said, m) for m in meaning],
            "pairs": [[*at(said, a), b] for a, b in pairs], "who": who, **more}


def wrong(r, heard, **more):
    return sorted((m.group, m.what, m.mark) for m in judge(r, heard, **more).mistakes)


EN = row("en", "I can't pay five thousand riyals before Monday but Steven will send you the file", ["Steven"], ["before"], [("can't", "can")], [("Steven", "will", "send", "you")])
AR = row("ar", "انا مب جاي الا بعد يومين والسعر خمسة عشر ريال", meaning=["بعد"], pairs=[("خمسة عشر", "خمسين")])
UR = row("ur", "میں نہیں جا سکتا اور قیمت پندرہ ہزار روپے ہے", meaning=["سکتا"])
ALL = {"number", "date", "name", "not", "who", "meaning"}


class APerfectEar(unittest.TestCase):
    """Whatever way it writes the same thing, nothing is wrong."""

    def test_the_same_words(self):
        for r in (EN, AR, UR):
            j = judge(r, r["said"])
            self.assertEqual((j.mistakes, [p[2] for p in j.pairs]), ([], ["right"] * len(r["pairs"])), r["lang"])
        self.assertEqual(judge(EN, EN["said"]).said, Counter({g: 1 for g in ALL}))

    def test_other_ways_to_write_it(self):
        for r, heard in (
                (EN, "I can not pay 5,000 riyals before Monday, but Stephen will send you the file."),
                (EN, "Um, I I can't pay 5 thousand riyals, before Monday. But Steven'll send you the the file"),
                (row("en", "yeah we're gonna organise the colour of the XML file 'cause it's okay"), "Yes, we are going to organize the color of the X M L file because it is OK."),
                (row("en", "so um it it's the twenty third of May"), "So it's May 23rd."),
                (AR, "أنا مو جاي إلا بعد يومين و السعر ١٥ ريال"), (AR, "انا موب جاي الا بعد يومين والسعر خمسطعش ريال"),
                (UR, "میں نہی جا سکتا اور قیمت 15,000 روپے ہے۔"), (UR, "میں نئی جا سکتا اور قیمت 15 ہزار روپے ہے"),
                (row("ur", "ہم میٹنگ کرکے آئیں گے"), "ہم meeting کر کے آئیں گے")):
            self.assertEqual(wrong(r, heard), [], heard)

    def test_urdu_as_it_was_spoken_and_as_in_the_dictionary(self):
        r = row("ur", "میرے کو وو کتاب چاہیے", transcript_book="مجھے وہ کتاب چاہیے")
        for heard in ("مجھے وہ کتاب چاہیے", "میرے کو وو کتاب چاہیے", "مجھے وو کتاب چاہیے"):
            self.assertEqual(wrong(r, heard), [], heard)
        self.assertEqual(wrong(row("ur", "مجھے وہ کتاب چاہیے"), "مجھے وو کتاب چاہیے"), [("other", "other", "none")], "only where the true text knows it")

    def test_a_place_in_the_spoken_text_is_found_beside_the_dictionary(self):
        r = row("ur", "میرے کو وو کتاب پندرہ ہزار روپے میں چاہیے", transcript_book="مجھے وہ کتاب پندرہ ہزار روپے میں چاہیے")
        self.assertEqual(wrong(r, "مجھے وہ کتاب 15,000 روپے میں چاہیے"), [])
        self.assertIn(("number", "wrong", "none"), wrong(r, "مجھے وہ کتاب 50,000 روپے میں چاہیے"))

    def test_a_small_number_in_digits_is_the_same_word(self):
        for lang, said, heard in (("en", "we need one or two of them", "we need 1 or 2 of them"), ("en", "will you two come to room one", "will you 2 come to room 1"), ("en", "a two dimensional picture", "a 2-dimensional picture"),
                                  ("ur", "ایک یا دو لوگ آئیں گے", "1 یا 2 لوگ آئیں گے"), ("ar", "نحتاج واحد او اثنين", "نحتاج 1 او 2")):
            self.assertEqual(wrong(row(lang, said), heard), [], heard)
        self.assertTrue(wrong(row("en", "we need one of them"), "we need 2 of them"))
        self.assertIn("number", {g for g, _, _ in wrong(row("en", "we need some of them"), "we need 2 of them")})

    def test_a_name_in_another_spelling_of_the_same_sound(self):
        r = row("en", "we use the NITE clock for the test", ["NITE"])
        for heard in ("we use the Night clock for the test", "we use the NITE clock for the test", "we use the Nightclock for the test"):
            self.assertEqual(wrong(r, heard), [], heard)
        self.assertIn(("name", "wrong", "none"), wrong(r, "we use the nice clock for the test"))
        self.assertIn(("name", "lost", "none"), wrong(r, "we use the clock for the test"))

    def test_small_words_of_listeners_and_broken_words(self):
        r = row("en", "we send the file on Friday", others=[["yeah", 1, 2], ["okay", 2, 3]], spoken="we {se-} send the file on Friday")
        self.assertEqual(wrong(r, "we se send yeah the file okay on Friday"), [])
        self.assertEqual(wrong(r, "we send yeah yeah the file on Friday"), [], "a stumble is one word")
        self.assertEqual(wrong(r, "we send the big file on Friday"), [("more", "more", "none")])


class EveryMistakeIsFound(unittest.TestCase):
    def test_each_kind_in_its_own_column(self):
        for heard, group in (
                ("I can't pay nine thousand riyals before Monday but Steven will send you the file", "number"),
                ("I can't pay five thousand riyals before Sunday but Steven will send you the file", "date"),
                ("I can't pay five thousand riyals before Monday but Martin will send you the file", "name"),
                ("I can pay five thousand riyals before Monday but Steven will send you the file", "not"),
                ("I can't pay five thousand riyals after Monday but Steven will send you the file", "meaning"),
                ("I can't pay five thousand riyals before Monday but Steven will send her the file", "who"),
                ("I can't pay five thousand riyals before Monday but Steven will not send you the file", "who"),
                ("I can't pay five thousand riyals before Monday but Steven will lend you the file", "who")):
            groups = {m.group for m in judge(EN, heard).mistakes} & ALL
            self.assertIn(group, groups, heard)
            self.assertLessEqual(groups, {group, "who"} if group in ("name", "not") else {group, "not"} if group == "who" else {group}, heard)

    def test_missing_added_and_other_words(self):
        r = row("en", "we send the file to the office")
        self.assertEqual(wrong(r, "we send file to the old house"), [("gone", "gone", "none"), ("more", "more", "none"), ("other", "other", "none")])
        self.assertEqual((judge(r, "").answered, judge(r, "um").answered, judge(r, "we").answered), (False, False, True))

    def test_the_pairs(self):
        for r, heard, how in ((EN, "I can pay five thousand", "swapped"), (EN, "I pay five thousand", "gone"), (EN, "I cannot pay", "right"),
                              (row("en", "we can do it", pairs=[("can", "can't")]), "we can't do it", "swapped"), (row("en", "we can do it", pairs=[("can", "can't")]), "we can do it", "right"),
                              (row("en", "page fifteen is good", pairs=[("fifteen", "fifty")]), "page 50 is good", "swapped"), (row("en", "page fifteen is good", pairs=[("fifteen", "fifty")]), "page 15 is good", "right"),
                              (row("en", "page fifteen is good", pairs=[("fifteen", "fifty")]), "page 16 is good", "other")):
            self.assertEqual(judge(r, heard).pairs[0][2], how, heard)

    def test_a_stumble_never_hides_a_number_a_not_or_a_name(self):
        for text in ("no no", "twenty twenty", "5 5", "نہیں نہیں", "لا لا"):
            self.assertEqual(plain(text, "en" if text.isascii() else "ur" if "ہ" in text else "ar").text, text)
        self.assertEqual(plain("Lee Lee came", "en", {"lee"}).text, "Lee Lee came")

    def test_captions_that_are_not_word_for_word_count_only_for_facts(self):
        j = judge({**EN, "words_count": False}, "I can't pay nine thousand riyals")
        self.assertEqual((j.words, {m.group for m in j.mistakes} & {"other", "gone", "more"}), (0, set()))
        self.assertIn("number", {m.group for m in j.mistakes})


class Marks(unittest.TestCase):
    HEARD = "I can't pay nine thousand riyals before Monday but Steven will send you the file"

    def places(self, *words):
        return [at(self.HEARD, w)[:2] for w in words]

    def test_a_mark_counts_only_where_it_stands(self):
        number = lambda **marks: [m.mark for m in judge(EN, self.HEARD, **marks).mistakes if m.group == "number"]
        self.assertEqual(number(), ["none"])
        self.assertEqual(number(red=self.places("nine thousand riyals")), ["red"])
        self.assertEqual(number(grey=self.places("nine thousand")), ["grey"])
        self.assertEqual(number(red=self.places("Monday")), ["none"], "a red line on another word warns nobody")
        self.assertEqual(number(red=self.places("nine"), grey=self.places("nine thousand riyals")), ["red"])

    def test_a_mark_stays_at_its_place_behind_words_that_are_written_in_another_way(self):
        heard = "Um, I'm gonna, um, pay nine thousand riyals"
        r = row("en", "I'm going to pay five thousand riyals")
        a, b, _ = at(heard, "nine thousand riyals")
        self.assertEqual({(m.group, m.mark, heard[m.place[0]:m.place[1]]) for m in judge(r, heard, red=[[a, b]]).mistakes if m.group == "number"}, {("number", "red", "nine thousand riyals")})
        a, b, _ = at(heard, "gonna")
        self.assertEqual([m.mark for m in judge(r, heard, red=[[a, b]]).mistakes if m.group == "number"], ["none"])

    def test_a_lost_word_has_the_mark_of_its_neighbours(self):
        heard = "I pay five thousand riyals before Monday but Steven will send you the file"
        lost = lambda **marks: {m.mark for m in judge(EN, heard, **marks).mistakes if m.group == "not"}
        self.assertEqual((lost(), lost(red=[at(heard, "I pay")[:2]]), lost(red=[at(heard, "file")[:2]])), ({"none"}, {"red"}, {"none"}))

    def test_a_mark_on_right_words_is_needless(self):
        j = judge(EN, self.HEARD, red=self.places("nine thousand riyals", "Monday"), grey=self.places("Steven"))
        self.assertEqual((j.marks, j.needless), (Counter(red=2, grey=1), Counter(red=1, grey=1)))

    def test_a_place_where_the_truth_is_wrong_counts_for_nobody(self):
        a, b, _ = at(EN["said"], "five thousand riyals")
        j = judge(EN, self.HEARD, wrong_truth=[(a, b)])
        self.assertEqual(([m for m in j.mistakes], j.said["number"]), ([], 0))


if __name__ == "__main__":
    unittest.main()
