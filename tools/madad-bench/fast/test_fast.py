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

    def test_other_ways_to_write_the_same(self):
        for lang, said, heard in (
                ("en", "take the third one and the twenty first one", "take the 3rd one and the 21st one"), ("en", "it was O one", "it was 01"), ("en", "area dot set highlights", "area.set highlights"),
                ("en", "easy slash difficult", "easy/difficult"), ("en", "yeah yeah okay", "Yeah. Yeah, OK."), ("en", "we we want it", "We— we want it."), ("en", "it it was good", "It... it was good"),
                ("en", "I I I will pay", "I will pay."), ("en", "it has been good and he had better go", "It's been good and he'd better go"), ("en", "okay we should have gone out of town", "'Kay, we shoulda gone outta town"),
                ("en", "ten to fifteen minutes", "10-15 minutes"), ("en", "half of them", "1/2 of them"), ("en", "go to room five", "Go to room 5."), ("en", "that is funny", "(laughs) that is funny haha"),
                ("en", "it is coming", "It's comin'"), ("en", "it was one kilometre away", "It was 1 km away."), ("en", "in the nineteen eighties", "in the 1980s"), ("en", "a tumour and pyjamas", "a tumor and pajamas"), ("ar", "انا انا موجود", "أنا انا موجود ههههه"), ("en", "that is good", "ha ha that is good"), ("ur", "یہ پہلا دن تھا", "یہ 1st دن تھا"), ("en", "the M P three file", "the MP3 file"), ("en", "gonna gonna do it", "going to do it"), ("en", "that is number one", "That is No. 1."),
                ("ar", "ذهبت الى المدرسه", "ذهبت إلى المدرسة"), ("ur", "ہم کل کریں گے اور میں دوں گا", "ہم کل کرینگے اور میں دونگا"), ("ur", "آپ کو کیا چاہیے", "آپ کو کیا چاہیئے"), ("ur", "وہ ٹی وی دیکھتے ہیں", "وہ TV دیکھتے ہیں")):
            self.assertEqual(wrong(row(lang, said), heard), [], heard)
        r = row("ur", "یہ ویب سائٹ اور آئیڈیا اچھا ہے", english=["ویب", "سائٹ", "آئیڈیا"])
        self.assertEqual(wrong(r, "یہ website اور idea اچھا ہے"), [])
        for said, heard, english in (("یہ سیلنڈر ہے", "یہ سلنڈر ہے", ["سیلنڈر"]), ("یہ گیمس ہے", "یہ گیمز ہے", ["گیمس"]), ("یہ پرووائڈ ہے", "یہ پرووائیڈ ہے", ["پرووائڈ"])):
            self.assertEqual(wrong(row("ur", said, english=english), heard), [], heard)
            self.assertTrue(wrong(row("ur", said), heard), "an Urdu word has one spelling")
        for said, heard in (("گیمس", "کمیشن"), ("منتھ", "منٹ"), ("ڈن", "دن")):
            self.assertTrue(wrong(row("ur", f"یہ {said} ہے", english=[said]), f"یہ {heard} ہے"), heard)

    def test_tomorrow_in_three_gulf_writings(self):
        for heard in ("انا باكر بسافر", "انا باچر بسافر", "انا باشر بسافر"):
            self.assertEqual(wrong(row("ar", "انا باشر بسافر"), heard), [], heard)
        self.assertTrue(wrong(row("ar", "انا باشر بسافر"), "انا امس بسافر"))

    def test_a_wrong_number_in_urdu_letters_is_a_mistake(self):
        for said, heard, english in (("ہمیں ٹو کمرے چاہیے", "ہمیں ایٹ کمرے چاہیے", ["ٹو"]), ("ہمیں ایٹ لوگ ملے", "ہمیں two لوگ ملے", ["ایٹ"]), ("ہمیں فور کمرے چاہیے", "ہمیں over کمرے چاہیے", ["فور"])):
            self.assertIn("number", {g for g, _, _ in wrong(row("ur", said, english=english), heard)}, heard)

    def test_a_forgiven_spelling_never_hides_another_word(self):
        for said, heard in (("کال", "کل"), ("پلیز", "police"), ("فور", "free"), ("میل", "مال"), ("بس", "باس"), ("سیل", "سال"), ("لائن", "لانا"), ("ٹیسٹ", "ٹوسٹ"), ("کوٹ", "cut")):
            self.assertTrue(wrong(row("ur", f"مجھے {said} کرو", english=[said]), f"مجھے {heard} کرو"), heard)
        self.assertIn("date", {g for g, _, _ in wrong(row("ur", "مجھے کال کرو", english=["کال"]), "مجھے کل کرو")})
        self.assertTrue(wrong(row("ar", "قلت السلام عليكم"), "قلت Islam عليكم"))
        for said, heard in (("پلیز", "please"), ("کمپیوٹر", "computer"), ("ڈاکٹر", "doctor"), ("ٹیسٹ", "test"), ("کوٹ", "coat"), ("لائک", "like"), ("کمپنی", "company"), ("بک", "book"), ("سیکنڈ", "second"), ("اسٹیشن", "station"), ("فرینڈ", "friend"), ("پرابلم", "problem"), ("نمبر", "number"), ("موبائل", "mobile"), ("پیمنٹ", "payment"), ("ٹائم", "time"), ("مینیجر", "manager"), ("ہوٹل", "hotel"), ("ٹکٹ", "ticket")):
            self.assertEqual(wrong(row("ur", f"یہ {said} تھا"), f"یہ {heard} تھا"), [], heard)

    def test_a_not_with_an_ending_is_one_word(self):
        r = row("en", "nobody's done much work")
        r["facts"] = [["not", "not", None, 0, 6, "nobody"]]
        self.assertEqual(wrong(r, "Nobody's done much work."), [])
        self.assertIn("not", {g for g, _, _ in wrong(r, "Somebody's done much work.")})

    def test_a_number_put_before_a_unit_that_was_said(self):
        for lang, said, heard, group in (("en", "we have minutes left", "We have 5 minutes left.", "number"), ("en", "it costs dollars", "It costs 90 dollars.", "number"), ("ar", "بعد دقائق نبدأ", "بعد 10 دقائق نبدأ", "number"),
                                         ("ur", "منٹ لگیں گے", "15 منٹ لگیں گے", "number"), ("en", "we do it this week", "We do it next week.", "date")):
            self.assertIn(group, {g for g, _, _ in wrong(row(lang, said), heard)}, heard)

    def test_another_sign_beside_the_same_number(self):
        for said, heard in (("we need five of them", "We need $5 of them."), ("we need five of them", "We need 5% of them."), ("it is fifty million", "It is $50 million."), ("it is five euros", "It is $5.")):
            self.assertIn("number", {g for g, _, _ in wrong(row("en", said), heard)}, heard)
        self.assertIn("number", {g for g, _, _ in wrong(row("ur", "مجھے پانچ چاہیے"), "مجھے 5% چاہیے")})
        for said, heard in (("it is five dollars", "It is $5."), ("it is five percent", "It is 5%."), ("it is fifty million dollars", "It is $50 million."), ("it is five euros", "It is €5.")):
            self.assertEqual(wrong(row("en", said), heard), [], heard)

    def test_small_numbers_side_by_side_are_not_one_number(self):
        for lang, said, heard in (("ur", "دو تین دن لگیں گے", "23 دن لگیں گے"), ("en", "two three people came", "23 people came."), ("ar", "ثلاثة اربعة ايام", "34 ايام"), ("en", "two and five of them", "25 of them"),
                                  ("ur", "سوا سو روپے دیے", "100 روپے دیے"), ("ur", "پونے سو روپے دیے", "100 روپے دیے"), ("en", "it is one point zero five", "It is 1.5."), ("en", "it is one point five", "It is 1.05.")):
            self.assertIn("number", {g for g, _, _ in wrong(row(lang, said), heard)}, heard)
        for lang, said, heard in (("en", "in nineteen ninety", "In 1990."), ("en", "it is one point zero five", "It is 1.05."), ("en", "it is one point five", "It is 1.5."), ("en", "two four people came", "2-4 people came."), ("en", "in twenty twenty four", "In 2024."), ("ur", "سوا سو روپے دیے", "125 روپے دیے"), ("ur", "سوا لاکھ روپے دیے", "125,000 روپے دیے"), ("ur", "پونے دو سو روپے دیے", "175 روپے دیے"), ("en", "it was three fifty", "It was 350."), ("en", "at three fifteen", "At 3:15.")):
            self.assertEqual(wrong(row(lang, said), heard), [], heard)

    def test_a_not_is_no_part_of_another_word(self):
        for said, heard in (("ما عاش هنا", "معاش هنا"), ("معاش هنا", "ما عاش هنا"), ("ما فتش البيت", "مفتش البيت")):
            self.assertIn("not", {g for g, _, _ in wrong(row("ar", said), heard)}, heard)
        for heard in ("المساحة 500 كم2 تقريبا", "المساحة 500 كم² تقريبا"):
            self.assertEqual(wrong(row("ar", "المساحة خمسمئة كيلو متر مربع تقريبا"), heard), [], heard)
        for one, two in (("ملهاش", "ما لهاش"), ("مفيش", "ما فيش"), ("مكانش", "ما كانش"), ("معنديش", "ما عنديش"), ("مبعرفش", "ما بعرفش"), ("محصلكش", "ما حصلكش")):
            for said, heard in ((one, two), (two, one)):
                self.assertEqual(wrong(row("ar", f"هو {said} حل"), f"هو {heard} حل"), [], heard)
        self.assertTrue(wrong(row("ar", "ما اعيش هنا"), "ما عيش هنا"))
        for one, two in (("منعش", "ما نعش"), ("مدهش", "ما دهش"), ("مشمش", "ما شمش"), ("منقش", "ما نقش"), ("مغشوش", "ما غشوش"), ("منقوش", "ما نقوش"), ("مخربش", "ما خربش"), ("معطش", "ما عطش")):
            self.assertTrue(wrong(row("ar", f"هو {two} هنا"), f"هو {one} هنا"), one)

    def test_a_day_is_no_english_word(self):
        for said, heard in (("آج", "age"), ("جمعہ", "gym"), ("کل", "call"), ("پیر", "per"), ("بدھ", "bad"), ("پرسوں", "person")):
            self.assertIn("date", {g for g, _, _ in wrong(row("ur", f"وہ {said} آئے گا"), f"وہ {heard} آئے گا")}, heard)
        for said, heard in (("پچاس ڈالر دیے", "50 dollars دیے"), ("تیس جنوری کو", "30 January کو"), ("منگل کو آئے گا", "Tuesday کو آئے گا"), ("دس کلو دیں", "10 kilo دیں")):
            j = judge(row("ur", said), heard)
            self.assertEqual(([(m.group, m.what) for m in j.mistakes], j.all_right), ([], True), heard)

    def test_an_added_word_behind_a_small_number_is_judged_too(self):
        for lang, said, heard, group in (("en", "We have two models here", "We have two never models here", "not"), ("en", "we have two models here", "we have two seven hundred models here", "number"),
                                         ("en", "we saw three people here", "we saw three $50 people here", "number"), ("en", "we saw ten people here", "we saw ten not people here", "not"),
                                         ("en", "we saw three people here", "we saw three Monday people here", "date"), ("ur", "وہاں دو لوگ تھے", "وہاں دو نہیں لوگ تھے", "not"), ("ur", "وہاں دو لوگ تھے", "وہاں دو 50 لوگ تھے", "number")):
            for facts_only in (False, True):
                r = row(lang, said)
                r = {**r, "words_count": False} if facts_only else r
                self.assertEqual([(g, w) for g, w, _ in wrong(r, heard) if g != "more"], [(group, "never said")], heard)
        for said, heard in (("we have two models here", "we have 2 models here"), ("we have two models here", "we have two um models here"), ("we have two models here", "we have two new models here")):
            self.assertFalse({"number", "date", "not"} & {g for g, _, _ in wrong(row("en", said), heard)}, heard)

    def test_an_english_day_in_urdu_letters_is_only_that_day(self):
        for said, heard in (("سنڈے", "سینڈ"), ("سنڈے", "send"), ("سنڈے", "منڈے"), ("سنڈے", "Monday"), ("مارچ", "مرچ"), ("مئی", "مے")):
            self.assertTrue(wrong(row("ur", f"آپ {said} کو آؤ", english=[said]), f"آپ {heard} کو آؤ"), heard)
        for said, heard in (("سنڈے", "Sunday"), ("فرائیڈے", "فرائڈے"), ("فرائیڈے", "Friday"), ("مارچ", "March"), ("پیر", "Monday")):
            self.assertEqual(wrong(row("ur", f"آپ {said} کو آؤ", english=[said]), f"آپ {heard} کو آؤ"), [], heard)

    def test_other_english_words_in_urdu_letters_are_other_words(self):
        for a, b in (("پرائس", "پروسیس"), ("پرائس", "پیپرز"), ("ایڈریس", "ڈریس"), ("بلاک", "بلک"), ("اسٹور", "ہسٹری"), ("اکاؤنٹ", "کوانٹیٹی"), ("پرائس", "پرائز"), ("بلیک", "بلک"), ("کلر", "کلیئر"), ("ٹرین", "ٹرن"), ("ٹریک", "ٹرک"), ("پریس", "پرس"), ("ایکسپورٹ", "ایکسپرٹ"), ("فلور", "فلیور")):
            for said, heard in ((a, b), (b, a)):
                self.assertTrue(wrong(row("ur", f"یہ {said} ہے", english=[said]), f"یہ {heard} ہے"), (said, heard))
        for said, heard in (("چارجیز", "چارجز"), ("لیسٹ", "لسٹ"), ("گیمس", "گیمز"), ("ورکرس", "ورکرز"), ("ورائٹی", "ویرائٹی"), ("والیٹ", "والٹ"), ("سیلنڈر", "سلنڈر"), ("پیکیج", "پیکج"), ("ٹوئنٹی", "ٹونٹی"), ("انشورنس", "انشورانس"), ("اسٹارٹنگ", "سٹارٹنگ"), ("سپیکر", "اسپیکر"), ("کوانٹیٹی", "کوانٹٹی"), ("فائنانسنگ", "فائننسنگ")):
            self.assertEqual(wrong(row("ur", f"یہ {said} ہے", english=[said]), f"یہ {heard} ہے"), [], (said, heard))

    def test_a_number_written_at_a_place_that_does_not_count_costs_nobody_a_fact(self):
        said = "it is five hundred five thousand of them"
        a, b = 6, 32
        for heard in ("It is 5,000 of them.", "It is 5000 of them.", "It is 5. 5,000 of them.", "It is 505,000 of them.", "It is a 5 or 5000 of them."):
            r = row("en", said)
            self.assertTrue(heard.startswith("It is 505") or wrong(r, heard), heard)
            self.assertFalse({"number", "date"} & {g for g, _, _ in wrong({**r, "facts": [], "facts_out": [(a, b)]}, heard)}, heard)
            self.assertFalse({"number", "date"} & {g for g, _, _ in wrong(r, heard, wrong_truth=[(a, b)])}, heard)
        for said, heard, place in (("I would say that someone have to break it down", "I would say that someone 15 minutes have to break it down", (17, 24)), ("we ship nine boxes to the shop", "we ship nine foxes 15 minutes to the shop", (13, 18))):
            for how in ({"facts_out": [place]}, {}):               # the place is no number: a number beside it is as invented as anywhere
                self.assertIn("number", {g for g, _, _ in wrong({**row("en", said), **how}, heard, **({} if how else {"wrong_truth": [place]}))}, heard)
        r = {**row("en", "it is five hundred five thousand of them and more"), "facts": [], "facts_out": [(a, b)]}
        self.assertIn("number", {g for g, _, _ in wrong(r, "It is 5,000 of them and 12 more.")})          # another number at another place

    def test_a_place_that_does_not_count_does_not_make_a_line_wrong(self):
        r = row("en", "we ship nine boxes on Monday")
        self.assertFalse(judge(r, "we ship nine foxes on Monday").all_right)
        self.assertTrue(judge(r, "we ship nine foxes on Monday", wrong_truth=[(13, 18)]).all_right)
        self.assertFalse(judge(r, "we skip nine foxes on Monday", wrong_truth=[(13, 18)]).all_right)

    def test_more_spellings_of_the_same_word(self):
        for lang, said, heard in (("ar", "سافر الى سوريا وتركيا", "سافر إلى سورية وتركيه"), ("ur", "وہ موٹرس ہے", "وہ موٹرز ہے"), ("ur", "یہ ویرائٹی ہے", "یہ ورائٹی ہے"), ("ur", "یہ والیٹ ہے", "یہ والٹ ہے"), ("ur", "وہ وزٹ ہے", "وہ ویزٹ ہے"), ("ur", "یہ ویڈیو ہے", "یہ video ہے"),
                                  ("ur", "یہ ویزا ہے", "یہ visa ہے"), ("ur", "یہ ووٹ ہے", "یہ vote ہے"), ("ur", "یہ پروجیکٹ ہے", "یہ پراجیکٹ ہے"), ("ur", "پندرہ اگست کو", "15 August کو"), ("ur", "یہ پچیس فیصد ہے", "یہ 25 percent ہے")):
            english = [w for w in ("موٹرس", "ویرائٹی", "والیٹ", "وزٹ", "ویڈیو", "ویزا", "ووٹ", "پروجیکٹ") if w in said]
            self.assertEqual(wrong(row(lang, said, english=english), heard), [], heard)
        for said, heard in (("بل", "ball"), ("لائن", "Lana")):
            self.assertTrue(wrong(row("ur", f"یہ {said} ہے", english=[said]), f"یہ {heard} ہے"), heard)

    def test_a_number_said_digit_by_digit_is_the_same_in_digits(self):
        ur, en = "ریسیپٹ کا نمبر ہوگا ٹو سکس ٹو ون ریسیپٹ ہوگی", "the number is two six two one okay"
        for lang, said, heard in (("ur", ur, "ریسیپٹ کا نمبر ہوگا 2621 ریسیپٹ ہوگی"), ("ur", ur, "ریسیپٹ کا نمبر ہوگا 2,621، ریسیپٹ ہوگی"), ("ur", "نمبر ہے زیرو تھری ڈبل فائیو سیون", "نمبر ہے 03557"), ("en", en, "The number is 2,621, okay."),
                                  ("en", "call double five three now", "Call 553 now."), ("en", "it is oh seven nine one", "It is 0791."), ("en", "it is zero seven nine one", "It is 07 91."), ("ar", "الرقم خمسة خمسة تسعة واحد", "الرقم 5591")):
            self.assertEqual(wrong(row(lang, said), heard), [], heard)
        for lang, said, heard in (("ur", ur, "ریسیپٹ کا نمبر ہوگا 2631 ریسیپٹ ہوگی"), ("en", en, "The number is 2612, okay."), ("en", en, "The number is 621, okay.")):
            self.assertIn("number", {g for g, _, _ in wrong(row(lang, said), heard)}, heard)
        for lang, said, heard in (("ur", ur, "ریسیپٹ کا نمبر ہوگا 262 ریسیپٹ ہوگی"), ("en", "call double five three now", "Call 53 now.")):          # the reader does not know this "one" and this "double": lost words
            self.assertTrue(wrong(row(lang, said), heard), heard)

    def test_a_pair_against_a_number_whose_value_is_a_text(self):
        r = row("en", "the eighteen the next eighteen month plan", pairs=[("eighteen", "eighty")])
        for heard, how in (("The 18th, the next 18-month plan.", "other"), ("The 80, the next 18-month plan.", "swapped"), ("The 18, the next 18-month plan.", "right")):
            self.assertEqual([p[2] for p in judge(r, heard).pairs], [how], heard)

    def test_a_place_that_is_left_out_is_no_fact_for_an_ear(self):
        r = row("en", "we ship nine boxes")
        r["facts"] = []
        self.assertIn("number", {g for g, _, _ in wrong(r, "we ship five boxes")})          # without the list it is a number nobody said
        r["facts_out"] = [[8, 12, "nine"]]
        self.assertEqual(wrong(r, "we ship nine boxes"), [])
        self.assertEqual({g for g, _, _ in wrong(r, "we ship five boxes")}, {"other"})
        self.assertIn("number", {g for g, _, _ in wrong(r, "we ship nine boxes and 12 bags")})

    def test_a_letter_written_with_two_signs(self):
        one, two = "\u0622\u062c", "\u0627\u0653\u062c"           # today, in one sign and in two
        for said, shown in ((one, two), (two, one), (two, two)):
            r = row("ur", f"وہ {said} آئے گا")
            self.assertEqual([f[:2] for f in r["facts"]], [["day", "today"]], ascii(said))
            self.assertEqual(wrong(r, f"وہ {shown} آئے گا"), [])
            self.assertIn("date", {g for g, _, _ in wrong(r, "وہ کل آئے گا")})
        self.assertEqual(wrong(row("ur", "\u0627\u0653\u06c1 وہ آئے گا"), "وہ آئے گا"), [])          # a sigh in two signs is a sound too

    def test_a_small_number_said_twice_is_no_stumble(self):
        self.assertTrue(wrong(row("ur", "مجھے دو دو روپے دیں"), "مجھے دو روپے دیں"))

    def test_spelled_letters_and_two_numbers_with_a_line_between(self):
        for lang, said, heard in (("en", "it was on the B B C today", "It was on the BBC today."), ("ur", "دو چار دن لگیں گے", "2-4 دن لگیں گے"), ("ur", "وہ دس بارہ لوگ تھے", "وہ 10-12 لوگ تھے"), ("en", "they won three two yesterday", "They won 3-2 yesterday."), ("en", "two three days", "2-3 days"),
                                  ("en", "nought point five of it", "0.5 of it"), ("en", "he had been there", "He'd been there."), ("ar", "هو مسؤول عنها", "هو مسئول عنها")):
            self.assertEqual(wrong(row(lang, said), heard), [], heard)

    def test_another_short_english_word_is_another_word(self):
        for said, heard in (("بک", "بیک"), ("ہائی", "یہ"), ("وے", "وہ"), ("نیو", "نہ"), ("نیو", "no"), ("ویٹ", "it"), ("ویٹ", "that")):
            self.assertTrue(wrong(row("ur", f"یہ {said} ہے", english=[said]), f"یہ {heard} ہے"), heard)
        for said, heard in (("چیک", "check"), ("ہائی", "high"), ("وے", "way"), ("یو", "you"), ("ایکچولی", "actually"), ("ایجوکیشن", "education"), ("انشورنس", "insurance"), ("ایشو", "issue"), ("شیڈول", "schedule"), ("ڈاؤٹ", "doubt"), ("میسج", "message"), ("اوکے", "OK")):
            self.assertEqual(wrong(row("ur", f"یہ {said} تھا"), f"یہ {heard} تھا"), [], heard)          # also without the list of English words: the ear itself says it is English

    def test_an_added_not_belongs_to_who_does_what_without_a_who(self):
        for lang, said, who, heard in (("ur", "کل جا سکتے ہیں", ("جا", "سکتے", "جا", None), "کل نہیں جا سکتے ہیں"), ("ar", "بكرة راح ندفع", ("راح", "راح", "ندفع", None), "بكرة ما راح ندفع")):
            self.assertIn("who", {g for g, _, _ in wrong(row(lang, said, who=[who]), heard)}, heard)

    def test_a_number_in_any_writing(self):
        for lang, said, heard in (("ar", "المساحة ثلاث مئه وخمسه وسبعين الف فاصله واحد وعشرين كيلو", "المساحة 375,000.21 كيلو"), ("ar", "فيها الف مليون نجمه", "فيها 1,000,000,000 نجمة"), ("ar", "السنه اثنا عشر شهر", "السنة 12 شهرًا"),
                                  ("ar", "في المرتبه العاشره اليوم", "في المرتبة 10 اليوم"), ("ar", "كل ثلاثه فصاله ثمانيه مليون سنه", "كل 3.8 مليون سنة"), ("ar", "من عام الف وتسع مئه وتسعين الى اليوم", "من عام 1990 إلى اليوم"),
                                  ("ur", "یہ بارہویں قسط ہے", "یہ 12ویں قسط ہے"), ("ur", "کل سو پیس آئے", "کل سوپیس آئے"), ("ur", "ففٹی پرسینٹ آف ہے", "ففٹی پر سینٹ آف ہے")):
            self.assertEqual(wrong(row(lang, said), heard), [], heard)
        for lang, said, heard in (("ar", "المساحة ثلاث مئه وخمسه وسبعين الف كيلو", "المساحة 375 كيلو"), ("ar", "فيها مليوني نجمه", "فيها مليون نجمه"), ("ur", "یہ بارہویں قسط ہے", "یہ 13ویں قسط ہے"), ("en", "it was the third", "it was the three")):
            self.assertTrue(wrong(row(lang, said), heard), heard)

    def test_a_not_in_another_writing(self):
        for lang, said, heard in (("ar", "ملهاش علاقه بالموضوع", "ما لهاش علاقة بالموضوع"), ("ar", "الحمد لله محصلكش حاجه", "الحمد لله ما حصلكش حاجة"), ("ar", "والله ماقصرو معانا", "والله ما قصرو معانا"), ("ur", "شاید دکان پر ہی نہ ہوں", "شاید دکان پر ہی نہیں ہوں")):
            self.assertEqual([x for x in wrong(row(lang, said), heard) if x[0] == "not"], [], heard)
        for lang, said, heard in (("ar", "ليها علاقه بالموضوع", "ما لهاش علاقة بالموضوع"), ("ur", "شاید دکان پر ہی ہوں", "شاید دکان پر ہی نہیں ہوں")):
            self.assertIn(("not", "never said", "none"), wrong(row(lang, said), heard), heard)

    def test_a_name_in_two_words_and_in_foreign_letters(self):
        for lang, said, name, shown in (("ur", "ہم حیدرآباد سے آئے", "حیدرآباد", "ہیدر آباد"), ("ur", "مجھے واٹس اپ کر دیں", "واٹس اپ", "واٹس ایپ"), ("ur", "مجھے واٹس اپ کر دیں", "واٹس اپ", "واٹسپ"), ("ur", "ڈاکٹر عمار آئے", "عمار", "امار"), ("ur", "وہ معاذ ہے", "معاذ", "ماز"),
                                        ("ur", "یہ ایکس نائن ہے", "ایکس نائن", "X9"), ("ar", "زرنا الرايخستاغ اليوم", "الرايخستاغ", "الرايخستاج"), ("ar", "جزيره انتاركتيكا بارده", "انتاركتيكا", "أنتركتيكا"), ("ar", "الفلبين وتايلاند بعيده", "وتايلاند", "وثايلاند")):
            self.assertEqual(wrong(row(lang, said, [name]), said.replace(name, shown)), [], shown)
        for lang, said, name, shown in (("ur", "ہم حیدرآباد سے آئے", "حیدرآباد", "فیصل آباد"), ("ur", "وہ عمر ہے", "عمر", "عامر"), ("ar", "كلمت سلمان اليوم", "سلمان", "سليمان"), ("ar", "كلمت محمد اليوم", "محمد", "محمود"), ("ar", "كلمت غازي اليوم", "غازي", "جازي")):
            self.assertIn("name", {g for g, _, _ in wrong(row(lang, said, [name]), said.replace(name, shown))}, shown)

    def test_a_reading_sign_that_stands_alone_is_no_word(self):
        self.assertEqual(wrong(row("ar", "انا بروح بكرة"), "انا بروح \u06d8 بكرة"), [])

    def test_a_swallowed_not_counts_only_at_its_place(self):
        r = row("ur", "نئی گاڑی نئی چاہیے", transcript_book="نئی گاڑی نہیں چاہیے")
        for heard in ("نئی گاڑی نہیں چاہیے", "نئی گاڑی نئی چاہیے"):
            self.assertEqual(wrong(r, heard), [], heard)
        self.assertTrue(wrong(r, "نہیں گاڑی نہیں چاہیے"))
        self.assertIn(("not", "lost", "none"), wrong(row("ur", "نئی گاڑی نہیں چاہیے"), "نئی گاڑی چاہیے"))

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

    def test_the_same_words_are_the_same_number(self):
        r = row("ur", "میں چار ساڑھے چار سو روپے خرچ کرتا ہوں")
        r["facts"] = [["amount", 400, "rupee", 4, 7, "چار"], ["amount", 450, "rupee", 8, 25, "ساڑھے چار سو روپے"]]          # a person read it: four hundred to four hundred and fifty
        self.assertEqual(wrong(r, r["said"]), [])
        self.assertIn("number", {g for g, _, _ in wrong(r, "میں پانچ ساڑھے چار سو روپے خرچ کرتا ہوں")})
        self.assertIn("number", {g for g, _, _ in wrong(row("en", "we ship five boxes"), "we ship five hundred boxes")}, "the word is there and the number is another")

    def test_urdu_in_hindi_letters_is_no_answer_as_in_the_product(self):
        r = row("ur", "ہم کل جائیں گے")
        for heard, answered in (("हम कल जाएंगे", False), ("ہم کل जाएंगे", False), ("ہم کل جائیں گے", True), ("hum kal jayenge", True)):
            self.assertEqual(judge(r, heard).answered, answered, heard)
        self.assertFalse(judge(row("ar", "انا بروح بكرة"), "I will go tomorrow").answered)

    def test_an_added_not_is_a_mistake_in_every_form(self):
        for said, heard in (("you can do it", "you can't do it"), ("we do like it", "We don't like it."), ("it is ready", "It isn't ready."), ("they will pay", "they won't pay"), ("you should go", "you shouldn't go"),
                            ("you can do it", "you cannot do it"), ("you can do it", "you can not do it")):
            self.assertIn(("not", "never said", "none"), wrong(row("en", said), heard), heard)
        r = row("en", "you can do it", who=[("you", "can", "do", None)], pairs=[("can", "can't")])
        self.assertIn("who", {g for g, _, _ in wrong(r, "you can't do it")})
        self.assertEqual(judge(r, "you can't do it").pairs[0][2], "swapped")

    def test_a_not_at_another_verb_is_one_mistake(self):
        self.assertEqual([x for x in wrong(row("en", "I will not pay but I will come"), "I will pay but I will not come") if x[0] == "not"], [("not", "moved", "none")])

    def test_another_name_is_a_mistake(self):
        for lang, said, name, shown in (("en", "I saw Paul today", "Paul", "Bill"), ("en", "I saw Lisa today", "Lisa", "Lucy"), ("en", "I saw Boris today", "Boris", "Paris"), ("ur", "عمر آج آیا", "عمر", "عامر"), ("ar", "شفت حسن اليوم", "حسن", "حسين")):
            self.assertIn(("name", "wrong", "none"), wrong(row(lang, said, [name]), said.replace(name, shown)), shown)
        self.assertIn(("name", "wrong", "none"), wrong(row("ur", "سلیم آج آیا", ["سلیم"]), "Salma آج آیا"))

    def test_a_name_stays_at_its_place_when_an_extra_word_follows(self):
        r = row("en", "we got some from Marlow", ["Marlow"])
        heard = "we got some from Barlow. Indeed"
        self.assertEqual([(m.shown, m.mark) for m in judge(r, heard, red=[[17, 23]]).mistakes if m.group == "name"], [("Barlow", "red")])

    def test_a_broken_word_forgives_only_itself_and_only_there(self):
        r = row("en", "so the manager said that we pay him on Friday", spoken="so {n-} the manager said that we pay him on {f-} Friday")
        self.assertEqual(wrong(r, "so n the manager said that we pay him on f Friday"), [])
        self.assertIn(("not", "never said", "none"), wrong(r, "so the manager said that we pay him not on Friday"))
        self.assertIn(("number", "never said", "none"), wrong(r, "so the manager said that we pay him forty on Friday"))

    def test_the_not_of_who_does_what_may_stand_beside_it(self):
        for lang, said, who, heard in (("ur", "ہم کل نہیں جا سکتے ہیں", ("جا", "سکتے", "جا", None), "ہم کل جا سکتے ہیں"), ("ar", "انا ما اقدر ادفع اليوم", ("اقدر", "اقدر", "ادفع", None), "انا اقدر ادفع اليوم"), ("en", "can you pay today", ("you", "can", "pay", None), "can't you pay today")):
            r = row(lang, said, who=[who])
            r["who"][0]["not"] = lang != "en"
            self.assertIn("who", {g for g, _, _ in wrong(r, heard)}, heard)

    def test_another_friday(self):
        self.assertIn(("date", "wrong", "none"), wrong(row("en", "we met last Friday"), "we met next Friday"))
        self.assertEqual(wrong(row("en", "we met last Friday"), "we met last Friday"), [])

    def test_pairs_in_sentences_and_in_digits(self):
        for r, heard, how in ((row("en", "we did not pay", pairs=[("did", "didn't")]), "we did not pay", "right"), (row("en", "I can never remember it", pairs=[("can", "can't")]), "I can never remember it", "right"),
                              (row("en", "it costs fifteen thousand dollars", pairs=[("fifteen", "fifty")]), "it costs $50,000", "swapped"), (row("ur", "قیمت سترہ ہزار روپے ہے", pairs=[("سترہ", "ستر")]), "قیمت 70,000 روپے ہے", "swapped"),
                              (row("ar", "السعر خمسين ريال", pairs=[("خمسين", "خمسة عشر")]), "السعر 15 ريال", "swapped"), (row("ar", "السعر خمسة عشر ريال", pairs=[("خمسة عشر", "خمسين")]), "السعر 50 ريال", "swapped"),
                              (row("ar", "السعر خمسين ريال", pairs=[("خمسين", "خمسة عشر")]), "السعر خمسة عشر ريال", "swapped"), (row("ur", "قیمت ڈیڑھ ہزار روپے ہے", pairs=[("ڈیڑھ", "ڈھائی")]), "قیمت 2500 روپے ہے", "swapped"),
                              (row("ur", "یہاں اٹھارہ لوگ ہیں", pairs=[("اٹھارہ", "اسی")]), "یہاں 80 لوگ ہیں", "swapped"), (row("ar", "السعر خمسين ريال", pairs=[("خمسين", "خمسة عشر")]), "السعر خمسة ريال", "other")):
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

    def test_a_wide_mark_is_seen(self):
        j = judge(row("en", "we ship nine boxes on Monday"), "we ship five boxes on Monday", red=[[0, 28]])
        self.assertEqual((j.under_red, j.right_under_red), (6, 5))

    def test_one_mark_does_not_cover_a_second_mistake(self):
        r = row("en", "you will send the file", who=[("you", "will", "send", "the file")])
        for red, mark in (([[0, 4]], "none"), ([[10, 14]], "none"), ([[0, 4], [10, 14]], "red")):
            self.assertEqual([m.mark for m in judge(r, "they will lend the file", red=red).mistakes if m.group == "who"], [mark], red)

    def test_a_place_where_the_truth_is_wrong_counts_for_nobody(self):
        a, b, _ = at(EN["said"], "five thousand riyals")
        j = judge(EN, self.HEARD, wrong_truth=[(a, b)])
        self.assertEqual(([m for m in j.mistakes], j.said["number"]), ([], 0))


if __name__ == "__main__":
    unittest.main()
