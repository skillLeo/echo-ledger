"""Tests of the count itself:  MADAD_STARTER=... python3 -m unittest test_counting   (from this folder)
First single lines that once were counted wrong. Then whole engines whose result is known before: a perfect one must get everything right, and
the terrible ones must never pass the gate."""
import json
import random
import subprocess
import sys
import unittest
from collections import Counter, defaultdict
from pathlib import Path

import bench_score
import counting
import new_sentences as ns
import round as one_round
from common import RULES
from counting import count

A = "right of the facts without a red line %"
B = "right on the screen, of all facts said %"


def line(lang, truth, facts, heard, red=()):
    """facts: (kind, value, unit, words). red: the words with a red line."""
    row = {"lang": lang, "truth": truth, "truth_facts": [list(f[:3]) for f in facts], "words": [f[3] for f in facts], "heard": heard, "marked": list(red)}
    c = bench_score.judge(row)
    return [(v.kind, v.verdict) for v in c.facts], c.wrong_words, c


FIVE = ("amount", 5000, "riyal", "five thousand riyals")
FIFTY = ("percent", 50, None, "fifty percent")
NOT = lambda w="can't": ("not", "not", None, w)


class WholeCall(unittest.TestCase):
    """The count of a call with voices (tools/madad-whole-call/words.py): the script says the words of each fact."""

    def verdicts(self, *rows):
        asked = "".join(json.dumps({"lang": lang, "truth": truth, "facts": facts, "heard": heard, "marked": []}) + "\n" for lang, truth, facts, heard in rows)
        words = Path(__file__).resolve().parents[1] / "madad-whole-call/words.py"
        done = subprocess.run([sys.executable, str(words)], input=asked, capture_output=True, text=True, check=True)
        return [json.loads(row)["facts"] for row in done.stdout.splitlines()]

    def test_a_no_is_looked_for_as_a_word_and_not_inside_another_one(self):
        no = lambda w: ["not", "not", None, w]  # noqa: E731
        right, wrong = [["not", "right"]], [["not", "wrong"]]
        said = "ماجد قال ما نقدر"
        self.assertEqual(self.verdicts(("ar", said, [no("ما")], said), ("ar", said, [no("ما")], "ماجد قال نقدر"), ("ar", "إلا والله لا أقدر", [no("لا")], "إلا والله لا أقدر")), [right, wrong, right])
        twice = "لا والله لا"
        self.assertEqual(self.verdicts(("ar", twice, [no("لا"), no("لا")], twice)), [right * 2])


class WhichWordWentWhere(unittest.TestCase):
    """Count.steps: what became of every word, for a table that tells missing, added and other words apart (fast/measure.py)."""

    def steps(self, lang, truth, facts, heard):
        c = line(lang, truth, facts, heard)[2]
        cut = lambda text, place: place and text[place[0]:place[1]]  # noqa: E731
        self.assertEqual(sum(s.wrong for s in c.steps), c.wrong_words)
        return [(s.what, cut(truth, s.said), cut(heard, s.shown), s.wrong) for s in c.steps]

    def test_missing_added_and_other_words(self):
        self.assertEqual(self.steps("en", "we can send it on Monday", [], "we send it all on Sunday"),
                         [("right", "we", "we", 0), ("gone", "can", None, 1), ("right", "send", "send", 0), ("right", "it", "it", 0), ("more", None, "all", 1), ("right", "on", "on", 0), ("other", "Monday", "Sunday", 1)])

    def test_a_fact_is_one_step_with_all_its_words(self):
        truth = "it costs five thousand riyals today"
        self.assertIn(("right", "five thousand riyals", "5,000 riyals", 0), self.steps("en", truth, [FIVE], "it costs 5,000 riyals today"))
        self.assertIn(("other", "five thousand riyals", "9,000 riyals", 1), self.steps("en", truth, [FIVE], "it costs 9,000 riyals today"))
        self.assertIn(("gone", "five thousand riyals", None, 1), self.steps("en", truth, [FIVE], "it costs today"))

    def test_nothing_heard_and_nothing_said(self):
        self.assertEqual([s[0] for s in self.steps("ur", "ہم کل آئیں گے", [], "")], ["gone"] * 4)
        self.assertEqual(self.steps("en", "", [], "thank you"), [("more", None, "thank", 1), ("more", None, "you", 1)])


class Lines(unittest.TestCase):
    def verdicts(self, *args, **more):
        return line(*args, **more)[0]

    def test_the_true_words_inside_another_number_do_not_save_it(self):
        for lang, truth, fact, heard in (
                ("en", "it costs five thousand riyals", FIVE, "it costs thirty-five thousand riyals"),
                ("en", "it costs fifteen thousand riyals", ("amount", 15000, "riyal", "fifteen thousand riyals"), "it costs one hundred fifteen thousand riyals"),
                ("en", "we pay fifty percent", FIFTY, "we pay one hundred fifty percent"),
                ("ur", "قیمت پانچ ہزار روپے ہے", ("amount", 5000, "rupee", "پانچ ہزار روپے"), "قیمت ایک لاکھ پانچ ہزار روپے ہے"),
                ("ar", "السعر خمسمية ألف ريال", ("amount", 500000, "riyal", "خمسمية ألف ريال"), "السعر مليون خمسمية ألف ريال")):
            self.assertEqual(self.verdicts(lang, truth, [fact], heard), [(fact[0], "wrong")], heard)

    def test_a_price_inside_a_longer_one_in_other_letters_is_wrong(self):
        dollars = lambda n, w: ("amount", n, "dollar", w)
        for lang, truth, fact, heard in (
                ("ur", "قیمت eight dollars ہے", dollars(8, "eight dollars"), "قیمت سیکسٹی ایٹ ڈالرز ہے"),                                    # 68
                ("ar", "السعر nine thousand three hundred dollars", dollars(9300, "nine thousand three hundred dollars"), "السعر سيفنتي ناين تاوزن ثري هندريد دولار"),      # 79,300
                ("ur", "قیمت ninety thousand dollars ہے", dollars(90000, "ninety thousand dollars"), "قیمت ہنڈرڈ نائنٹی تھاؤزنڈ ڈالرز ہے"),            # 190,000
                ("ur", "قیمت fifty روپے ہے", ("amount", 50, "rupee", "fifty روپے"), "قیمت نائن ففٹی روپے ہے"),                                 # 950
                ("ur", "قیمت پچاس روپے ہے", ("amount", 50, "rupee", "پچاس روپے"), "قیمت ون ففٹی روپے ہے")):                                    # 150
            self.assertEqual([v for _, v in self.verdicts(lang, truth, [fact], heard)], ["wrong"], heard)
        # the number before it was said, or is another fact: nothing is wrong
        self.assertEqual(self.verdicts("ur", "room three eight dollars", [("number", 3, None, "three"), dollars(8, "eight dollars")], "روم تھری ایٹ ڈالرز")[1], ("amount", "right"))
        self.assertEqual(self.verdicts("ur", "eight dollars, nine dollars", [dollars(8, "eight dollars"), dollars(9, "nine dollars")], "ایٹ ڈالرز، نائن ڈالرز"), [("amount", "right")] * 2)

    def test_one_not_cannot_stand_for_two(self):
        self.assertEqual(self.verdicts("en", "we can't come and we can't pay", [NOT(), NOT()], "we can't come and we can pay"), [("not", "right"), ("not", "wrong")])
        self.assertEqual(self.verdicts("ar", "ما نقدر نجي وما نقدر ندفع", [NOT("ما"), NOT("ما")], "ما نقدر نجي ونقدر ندفع"), [("not", "right"), ("not", "wrong")])

    def test_a_not_is_never_found_inside_another_word(self):
        """"ما" stands inside "تمام": when the ear lost the "not", that word must not save it."""
        for truth, heard, verdict in (("تمام، ما نقدر ندفع", "تمام، نقدر ندفع", "wrong"), ("تمام، وما نقدر ندفع", "تمام، ونقدر ندفع", "wrong"), ("تمام، وما نقدر ندفع", "تمام، وما نقدر ندفع", "right")):
            self.assertEqual(self.verdicts("ar", truth, [NOT("ما")], heard), [("not", verdict)], heard)
        said = bench_score.said_facts({"lang": "ar", "truth": "تمام، والسعر بخمسة آلاف ريال وما نقدر", "truth_facts": [["amount", 5000, "riyal"], ["not", "not", None]], "words": ["خمسة آلاف ريال", "ما"]})
        self.assertEqual([(f.start, f.end) for f in said], [(14, 28), (30, 32)])

    def test_two_neighbours_that_changed_places_are_two_mistakes(self):
        """Side by side, one of them would stand right and the other one would be gone: the line reads as the opposite of what was said."""
        usd, aed = ("amount", 5000, "dollar", "five thousand dollars"), ("amount", 700, "dirham", "seven hundred dirhams")
        truth = "the car is five thousand dollars, seven hundred dirhams is the transport"
        self.assertEqual(self.verdicts("en", truth, [usd, aed], "the car is 700 dirhams, 5,000 dollars is the transport"), [("amount", "wrong")] * 2)
        self.assertEqual(self.verdicts("en", truth, [usd, aed], "the car is 700 dirhams, 5,000 dollars is the transport", red=["700 dirhams"]), [("amount", "wrong"), ("amount", "marked")])
        self.assertEqual(self.verdicts("en", truth, [usd, aed], "the car is 5,000 dollars, 700 dirhams is the transport"), [("amount", "right")] * 2)
        self.assertEqual([v for _, v in self.verdicts("en", "it is five thousand dollars", [usd], "it is 5,000 dollars, 5,000 dollars")], ["right", "never said"])

    def test_a_morning_that_belongs_to_another_word_changes_no_time(self):
        """"We leave in the morning and arrive at ten": the reader gives the ten its "am", in the true sentence as well. Nobody invented it."""
        ten = lambda w: ("time", 600, None, w)
        for lang, truth, day, heard, verdict in (
                ("ar", "نمشي باجر الصبح ونوصل الساعة عشر", ("باجر", "الساعة عشر"), "نمشي باجر الصبح ونوصل الساعة عشر", "right"), ("ar", "نمشي باجر الصبح ونوصل الساعة عشر", ("باجر", "الساعة عشر"), "نمشي باجر الصبح ونوصل الساعة 10", "right"),
                ("en", "we leave tomorrow in the morning and arrive at ten o'clock", ("tomorrow", "ten o'clock"), "we leave tomorrow in the morning and arrive at 10 o'clock", "right"),
                ("en", "we leave tomorrow and arrive at ten o'clock", ("tomorrow", "ten o'clock"), "we leave tomorrow and arrive at 10 pm", "wrong"), ("ar", "نمشي باجر ونوصل الساعة عشر", ("باجر", "الساعة عشر"), "نمشي باجر ونوصل الساعة عشر الصبح", "wrong")):
            self.assertEqual(self.verdicts(lang, truth, [("day", "tomorrow", None, day[0]), ten(day[1])], heard), [("day", "right"), ("time", verdict)], heard)

    def test_two_prices_that_changed_places_are_two_wrong_prices(self):
        facts = [("amount", 500, "dollar", "500 dollars"), ("amount", 300, "dollar", "300 dollars")]
        self.assertEqual(self.verdicts("en", "500 dollars now and 300 dollars later", facts, "300 dollars now and 500 dollars later"), [("amount", "wrong"), ("amount", "wrong")])

    def test_a_not_that_moved_or_was_added_is_a_mistake(self):
        said = "the design is not included, the hosting is included"
        self.assertEqual(self.verdicts("en", said, [NOT("not")], "the design is included, the hosting is not included"), [("not", "wrong"), ("not", "never said")])
        self.assertEqual(self.verdicts("en", "we can deliver", [], "we can't deliver"), [("not", "never said")])
        self.assertEqual(self.verdicts("ur-en"[:2], "first payment دس فیصد ہوگی", [("percent", 10, None, "دس فیصد")], "first payment نہیں 10% ہوگی"), [("percent", "right"), ("not", "never said")])

    def test_every_way_of_writing_a_value_is_the_same_word(self):
        for lang, truth, fact, heard in (
                ("en", "fifteen percent off", ("percent", 15, None, "fifteen percent"), "15% off"),
                ("en", "it costs fifty dollars", ("amount", 50, "dollar", "fifty dollars"), "It costs $50."),
                ("en", "at ten o'clock", ("time", 600, None, "ten o'clock"), "at 10:00"),
                ("en", "half past three", ("time", 210, None, "half past three"), "3:30"),
                ("en", "the fifteenth of January", ("date", "15-1", None, "the fifteenth of January"), "January 15th"),
                ("ur", "ساڑھے تین بجے آئیں", ("time", 210, None, "ساڑھے تین بجے"), "3:30 بجے آئیں"),
                ("ar", "الرحلة يوم تسعة يوليو", ("date", "9-7", None, "تسعة يوليو"), "الرحلة يوم ٩ يوليو"),
                ("ar", "نخلصه بخمسة وأربعين ألف دينار", ("amount", 45000, "dinar", "خمسة وأربعين ألف دينار"), "نخلصه ب٤٥٠٠٠ دينار"),
                ("ar", "نرسله يوم fourth of May", ("date", "4-5", None, "fourth of May"), "نرسله يوم 4th May"),
                ("ar", "قبل ثلاث ونص", ("time", 210, None, "ثلاث ونص"), "قبل 3 ونص"),
                ("ar", "بعشرة بالمية", ("percent", 10, None, "عشرة بالمية"), "ب10%")):
            got, wrong, _ = line(lang, truth, [fact], heard)
            self.assertEqual((got, wrong), ([(fact[0], "right")], 0), heard)

    def test_two_facts_that_touch_stay_two(self):
        facts = [("amount", 3400, "riyal", "ثلاثة آلاف وأربعمية ريال"), ("date", "24-5", None, "أربعة وعشرين مايو")]
        self.assertEqual(self.verdicts("ar", "ندفع ثلاثة آلاف وأربعمية ريال يوم أربعة وعشرين مايو", facts, "ندفع 3400 ريال يوم ٢٤ مايو"), [("amount", "right"), ("date", "right")])

    def test_words_that_are_the_same_for_a_reader(self):
        for lang, truth, heard, wrong in (("en", "we cannot do it, it is late", "we can't do it, it's late", 0), ("ur", "ہو\u200cگیا", "ہو گیا", 0), ("ur", "ہو گیا", "ہوگیا", 0), ("ar", "إن شاء الله في المدينة", "ان شاء الله فى المدينه", 0),
                                          ("ur", "میرے پیسے تھے", "میری پیسے تھی", 2), ("ur", "اس نے کہا", "اس نے کھا", 1), ("en", "one more word", "one word", 1), ("en", "one word", "one more word", 1), ("en", "all of it", "", 3)):
            self.assertEqual(line(lang, truth, [], heard)[1], wrong, heard)

    def test_english_words_in_other_letters_are_right_and_counted(self):
        for lang, truth, heard in (("ur", "invoice بھیج دیں", "انوائس بھیج دیں"), ("ar", "أرسل ال budget اليوم", "أرسل البجت اليوم"), ("ur", "website اچھی ہے", "ویب سائٹ اچھی ہے")):
            _, wrong, c = line(lang, truth, [], heard)
            self.assertEqual((wrong, c.other_letters), (0, 1), heard)
        self.assertEqual(line("ur", "payment ہوگی", [], "نہیں ہوگی")[1], 1)

    def test_an_english_fact_in_other_letters_is_right_and_never_another_one(self):
        for lang, truth, fact, heard, want in (
                ("ur", "deadline December nineteenth ہے", ("date", "19-12", None, "December nineteenth"), "deadline ڈیسمبر 19 ہے", "right"),
                ("ur", "deadline December nineteenth ہے", ("date", "19-12", None, "December nineteenth"), "deadline ڈیسمبر 18 ہے", "wrong"),
                ("ur", "delivery Saturday تک", ("weekday", "saturday", None, "Saturday"), "delivery سیٹر ڈے تک", "right"),
                ("ur", "design میں eleven days لگیں گے", ("duration", 11, "day", "eleven days"), "design میں 11 ڈیز لگیں گے", "right"),
                ("ur", "ہم six hundred dollars دیں گے", ("amount", 600, "dollar", "six hundred dollars"), "ہم سکس ہنڈر ڈالر دیں گے", "right"),
                ("ur", "ہم six hundred dollars دیں گے", ("amount", 600, "dollar", "six hundred dollars"), "ہم سیون ہنڈر ڈالر دیں گے", "wrong"),
                ("ur", "ہم fifteen percent دیں گے", ("percent", 15, None, "fifteen percent"), "ہم ففٹی پرسنٹ دیں گے", "wrong"),
                ("ur", "ہم seventeen percent دیں گے", ("percent", 17, None, "seventeen percent"), "ہم سیونٹی پرسنٹ دیں گے", "wrong"),
                ("ur", "یہ ten dollars کا ہے", ("amount", 10, "dollar", "ten dollars"), "یہ تین ڈالر کا ہے", "wrong"),
                ("ur", "contract ten months کا ہے", ("duration", 10, "month", "ten months"), "contract دس منٹ کا ہے", "wrong"),
                ("ur", "contract ten months کا ہے", ("duration", 10, "month", "ten months"), "contract 10 منتھس کا ہے", "right"),
                ("ur", "contract ten months کا ہے", ("duration", 10, "month", "ten months"), "contract ٹین منٹس کا ہے", "wrong"),
                ("ur", "contract ten months کا ہے", ("duration", 10, "month", "ten months"), "contract ٹین منتھس کا ہے", "right"),
                ("ur", "یہ seventy-four thousand riyals کا ہے", ("amount", 74000, "riyal", "seventy-four thousand riyals"), "یہ سیونٹی فور تھاؤزن ریالز کا ہے", "right"),
                ("ur", "یہ seventy-four thousand riyals کا ہے", ("amount", 74000, "riyal", "seventy-four thousand riyals"), "یہ سیونٹی فائیو تھاؤزن ریالز کا ہے", "wrong"),
                ("ur", "یہ eighty-nine thousand riyals کا ہے", ("amount", 89000, "riyal", "eighty-nine thousand riyals"), "یہ نائن تاؤزنڈ ریالز کا ہے", "wrong"),
                ("ur", "testing January twenty-fifth کو ہوگی", ("date", "25-1", None, "January twenty-fifth"), "testing جنوری 25 کو ہوگی", "right"),
                ("ur", "testing January twenty-fifth کو ہوگی", ("date", "25-1", None, "January twenty-fifth"), "testing فروری 25 کو ہوگی", "wrong"),
                # the reference in Python does not know "eleventh" as a word, the shipped rules do
                *((("ur", "testing the eleventh of April کو ہوگی", ("date", "11-4", None, "the eleventh of April"), "testing دی الیونتھ آف اپریل کو ہوگی", "right"),) if RULES else ()),
                ("ur", "میٹنگ نو اکتوبر کو ہے", ("date", "9-10", None, "نو اکتوبر"), "میٹنگ نو اکٹوبر کو ہے", "right"),
                ("ur", "میٹنگ نو اکتوبر کو ہے", ("date", "9-10", None, "نو اکتوبر"), "میٹنگ دو اکٹوبر کو ہے", "wrong"),
                ("ar", "الموعد خمسة عشر يناير", ("date", "15-1", None, "خمسة عشر يناير"), "الموعد يناير 15", "right"),
                ("ur", "یہ fifty dollars کا ہے", ("amount", 50, "dollar", "fifty dollars"), "یہ ففٹی ڈالرز کا ہے", "right"),
                ("ur", "یہ fifty dollars کا ہے", ("amount", 50, "dollar", "fifty dollars"), "یہ فٹ ڈالرز کا ہے", "lost"),
                ("ur", "یہ thirty-two thousand riyals کا ہے", ("amount", 32000, "riyal", "thirty-two thousand riyals"), "یہ 32,000 ریل کا ہے", "part lost"),
                ("ar", "الـ deadline يوم Friday", ("weekday", "friday", None, "Friday"), "الـ deadline يوم فرايداي", "right"),
                ("ar", "الـ deadline يوم Friday", ("weekday", "friday", None, "Friday"), "الـ deadline يوم فرد", "lost"),
                ("ar", "نرسله يوم January fifteenth", ("date", "15-1", None, "January fifteenth"), "نرسله يوم جانواري 15", "right"),
                ("ar", "الـ total fifty thousand rupees", ("amount", 50000, "rupee", "fifty thousand rupees"), "الـ total 50,000 روبيز", "right"),
                ("ar", "الـ total fifty thousand rupees", ("amount", 50000, "rupee", "fifty thousand rupees"), "الـ total 15,000 روبيز", "wrong")):
            self.assertEqual(self.verdicts(lang, truth, [fact], heard), [(fact[0], want)], heard)

    def test_a_red_line_on_the_misheard_word_counts(self):
        nine = ("amount", 9000, "riyal", "nine thousand riyals")
        self.assertEqual(self.verdicts("en", "it is nine thousand riyals", [nine], "it is mine thousand riyals", red=["mine"]), [("amount", "marked")])
        self.assertEqual(self.verdicts("en", "it is nine thousand riyals", [nine], "it is mine thousand riyals"), [("amount", "wrong")])
        self.assertEqual(self.verdicts("ur", "پچھتر ہزار روپے", [("amount", 75000, "rupee", "پچھتر ہزار روپے")], "پچتر ہزار روپے", red=["پچتر"]), [("amount", "marked")])

    def test_a_red_line_somewhere_else_does_not_count(self):
        facts = [NOT("not"), ("duration", 5, "day", "5 days")]
        self.assertEqual(self.verdicts("en", "we can not deliver in 5 days", facts, "we can deliver in 5 days", red=["5 days"]), [("not", "wrong"), ("duration", "right")])
        self.assertEqual(self.verdicts("en", "we can not deliver in 5 days", facts, "we can deliver in 5 days", red=["can deliver"]), [("not", "marked"), ("duration", "right")])

    def test_one_price_gives_one_result(self):
        self.assertEqual(self.verdicts("ur", "چھیاسی ہزار روپے", [("amount", 86000, "rupee", "چھیاسی ہزار روپے")], "چھ آسی ہزار روپے"), [("amount", "wrong")])
        self.assertEqual(self.verdicts("en", "it costs five thousand riyals", [FIVE], "it costs five hundred thousand riyals"), [("amount", "wrong")])

    def test_a_lost_unit_is_not_right(self):
        for truth, fact, heard in (("it costs 9,000 riyals", ("amount", 9000, "riyal", "9,000 riyals"), "it costs 9,000"), ("it costs 9,000 riyals", ("amount", 9000, "riyal", "9,000 riyals"), "it costs 9,000 reels"),
                                   ("we need 3 weeks", ("duration", 3, "week", "3 weeks"), "we need 3"), ("at 5 pm", ("time", 300, "pm", "5 pm"), "at 5"), ("four o'clock", ("time", 240, None, "four o'clock"), "4")):
            self.assertEqual(self.verdicts("en", truth, [fact], heard), [(fact[0], "part lost")], heard)
        self.assertEqual(self.verdicts("en", "it costs 9,000 riyals", [("amount", 9000, "riyal", "9,000 riyals")], "it costs 9,000 dollars"), [("coin", "wrong")])

    def test_a_right_value_among_wrong_words_is_right(self):
        said = ("code", "07904", None, "zero seven nine zero four")
        for heard, verdict in (("الأمر مرحباً بكم في مرحلة 07904", "right"), ("الأمر مرحباً بكم في مرحلة 07905", "wrong"), ("الأمر مرحباً بكم في مرحلة", "lost")):
            self.assertEqual(line("ar", "الـ order number zero seven nine zero four.", [said], heard)[0], [("code", verdict)], heard)
        self.assertEqual(line("en", "We ordered five chairs.", [("number", 5, None, "five")], "We ordered 8-5 chairs.")[0], [("number", "wrong")])

    def test_two_words_that_are_numbers_are_never_glued_into_a_third(self):
        said = ("amount", 61000, "rupee", "sixty-one thousand rupees")
        for heard, verdict in (("سکسٹی ون تاؤزند روپیز", "right"), ("سکسٹین تاؤزند روپیز", "wrong"), ("سکسٹی ٹو تاؤزند روپیز", "wrong")):
            self.assertEqual(line("ur", "website کی price sixty-one thousand rupees ہوگی۔", [said], f"ویب سائٹ کی پرائز {heard} ہوگی")[0], [("amount", verdict)], heard)

    def test_a_coin_that_only_the_rules_understand_is_lost_for_the_reader(self):
        for coin, words, ways in (("riyal", "riyals", {"riyals": "right", "rials": "right", "SAR": "right", "reals": "part lost", "reels": "part lost", "riles": "part lost"}),
                                  ("dirham", "dirhams", {"dirhams": "right", "AED": "right", "derhams": "part lost", "Dohams": "part lost"})):
            for shown, verdict in ways.items():
                self.assertEqual(line("en", f"The total is 25,000 {words} with tax.", [("amount", 25000, coin, f"25,000 {words}")], f"The total is 25,000 {shown} with tax.")[0], [("amount", verdict)], shown)
        for shown, verdict in (("ریالز", "right"), ("رائیلز", "right"), ("ریال", "right"), ("ریلز", "part lost")):
            self.assertEqual(line("ur", "ہم eighty thousand riyals دیں گے۔", [("amount", 80000, "riyal", "eighty thousand riyals")], f"ہم 80,000 {shown} دیں گے")[0], [("amount", verdict)], shown)

    def test_a_time_with_a_point_is_a_time(self):
        self.assertEqual(line("ur", "ہم ڈیڑھ بجے ملتے ہیں۔", [("time", 90, None, "ڈیڑھ بجے")], "ہم 1.30 بجے ملتے ہیں")[0], [("time", "right")])
        self.assertEqual(line("en", "Call me at half past nine.", [("time", 570, None, "half past nine")], "Call me at 9.30.")[0], [("time", "right")])
        self.assertEqual(line("en", "Call me at half past nine.", [("time", 570, None, "half past nine")], "Call me at 9.13.")[0], [("time", "wrong")])

    def test_a_code_may_have_its_zero_as_a_word(self):
        """Whoever reads "zero 4772" writes down 04772. Without the zero, or with two digits in the other order, it is another number."""
        for lang, truth, words, ways in (("ur", "عدنان کا نمبر صفر چار سات سات دو ہے۔", "صفر چار سات سات دو", {"صفر 4772": "right", "0 4772": "right", "04772": "right", "صفر 4727": "wrong", "4772": "wrong"}),
                                         ("en", "The code is zero four seven seven two today.", "zero four seven seven two", {"zero 4772": "right", "oh 47 72": "right", "zero 4 772 2": "wrong", "4772": "wrong"})):
            for shown, verdict in ways.items():
                self.assertEqual(line(lang, truth, [("code", "04772", None, words)], truth.replace(words, shown))[0], [("code", verdict)], shown)

    def test_the_reader_is_not_the_captions_fault(self):
        """The reader does not know "ستر لوگ" as 70 people. It stands there as it was said, so the caption is right."""
        got, wrong, c = line("ur", "ستر لوگ ہیں", [("number", 70, None, "ستر")], "ستر لوگ ہیں")
        self.assertEqual((got, wrong), ([("number", "right")], 0))
        self.assertEqual(line("ur", "ستر لوگ ہیں", [("number", 70, None, "ستر")], "سترہ لوگ ہیں")[0], [("number", "wrong")])


def sentences(group, many, seed):
    r = random.Random(f"{seed} {group}")
    return ns.draw(group, many, r, set()), r


def row(s, heard, clip):
    words = []
    truth = s.text(pieces=words)
    return {"lang": s.lang, "clip": clip, "truth": truth, "truth_facts": s.facts, "words": words, "heard": heard, "marked": [], "ear1": heard}


def perfect(s, r):
    return s.text(ns.written, r=r)


def adds_a_not(s, r):
    """Puts one into every line, but never into the middle of a value."""
    pieces: list[str] = []
    text, closed, at = s.text(ns.written, r=r, pieces=pieces), set(), 0
    for x in pieces:
        at = text.index(x, at)
        closed |= set(range(at + 1, at + len(x)))
        at += len(x)
    i = next((i for i, c in enumerate(text) if c == " " and not {i, i + 1} & closed), 0)
    return f"{text[:i]} {({'en': 'not', 'ar': 'مو', 'ur': 'نہیں'})[s.lang]} {text[i:].strip()}"


def swaps_every_price(s, r):
    facts, by = [list(f) for f in s.facts], defaultdict(list)
    for i, f in enumerate(s.facts):
        by[f[0]].append(i)
    for kind, places in by.items():
        for a, b in zip(places, places[1:] + places[:1]) if kind not in ("not", "per") else ():
            fits = s.facts[a] != s.facts[b] and (s.facts[b][2] is None or s.facts[b][2] in ns.TIMES or s.facts[b][2] in ns.COIN[s.said_in[a]])
            facts[a] = s.facts[b] if fits else ns.other(s.facts[a], s.said_in[a], r)
    return s.text(ns.written, facts=facts, r=r)


class Engines(unittest.TestCase):
    def numbers(self, engine, group, many=60, seed="engines"):
        some, r = sentences(group, many, seed)
        return bench_score.numbers([row(s, engine(s, r), str(i)) for i, s in enumerate(some)])

    def test_a_word_of_signs_alone_is_no_word(self):
        truth, sign = "انا بروح يوم الاثنين", "انا بروح \u06d8 \u064b يوم الاثنين"
        a, b = (counting.count(truth, heard, counting.key_facts.read(truth, "ar"), [], "ar") for heard in (truth, sign))
        self.assertEqual((a.wrong_words, b.wrong_words), (0, 0))
        self.assertEqual([f.verdict for f in a.facts], [f.verdict for f in b.facts])

    def test_a_perfect_engine_gets_everything_right(self):
        """Written in digits, with $ or SAR, 3:30 or half past three, January 15th or the 15th of January."""
        for group in ns.GROUPS:
            for engine in (perfect, lambda s, r: s.text()):
                got = self.numbers(engine, group)
                self.assertEqual((got[A]["%"], got[B]["%"], got["words right %"]["%"], got["wrong"], got["never said"], got["lost"], got["part lost"]), (100.0, 100.0, 100.0, 0, 0, 0, 0), group)
                self.assertTrue(got["1 in 100"].startswith("not proven"), "60 sentences prove nothing")
        self.assertEqual(self.numbers(perfect, "en", 240)["1 in 100"], "inside 1 in 100")

    def test_the_terrible_engines_never_pass(self):
        for group in ns.GROUPS:
            got = self.numbers(adds_a_not, group)
            self.assertGreaterEqual(got["wrong price or not, no red line"], 55, group)
            self.assertTrue(got["1 in 100"].startswith("outside"), group)
            got = self.numbers(swaps_every_price, group)
            self.assertLess(got[A]["%"], 25, group)
            self.assertTrue(got["1 in 100"].startswith("outside"), group)
            got = self.numbers(lambda s, r: "", group)
            self.assertEqual((got[B]["%"], got["words right %"]["%"]), (0.0, 0.0), group)
            self.assertFalse(got["1 in 100"].startswith("inside"), group)
        got = self.numbers(lambda s, r: s.text(ns.written, lost=True, r=r), "ar")
        self.assertEqual(got["wrong"], sum(f[0] == "not" for s in sentences("ar", 60, "engines")[0] for f in s.facts))

    def test_the_kinds_of_fact_add_up_to_the_whole_table(self):
        some, r = sentences("ur-en", 60, "engines")
        for engine in (perfect, adds_a_not, swaps_every_price, lambda s, r: ""):
            rows = [{**row(s, engine(s, r), str(i)), "marked": s.text(ns.written, r=r).split()[:3] if i % 3 == 0 else []} for i, s in enumerate(some)]
            whole, kinds = bench_score.numbers(rows), bench_score.by_kind(rows)
            add = lambda k: sum(x[k] for x in kinds.values())
            self.assertEqual((add("said"), add("right"), add("wrong"), add("gone"), add("with a red line")), (whole["key facts said"], whole["right"], whole["wrong"] + whole["never said"], whole["lost"] + whole["part lost"], whole["with a red line"]))
            self.assertEqual(add("on the screen"), whole[B]["good"])
            self.assertLessEqual(set(kinds), set(bench_score.KINDS), "every kind has its place")
            self.assertGreaterEqual(len(kinds), 6)

    def test_two_prices_in_two_coins_have_a_line_of_their_own(self):
        """When the two change places, every number and every coin is still there. Not one of these lines is right then."""
        for group, lang in ns.GROUPS.items():
            r, two = random.Random(f"coins {group}"), [f for f in ns.frames(group)[0] if "amount2" in f[0]]
            some = [s for s in (ns.new(f, lang, r) for f in two * 3) if all(f[2] in ns.COIN[x] for f in s.facts for x in s.said_in)]
            self.assertGreater(len(some), 5, group)
            for s in some:
                self.assertEqual(len({f[1] for f in s.facts} | {f[2] for f in s.facts}), 4, s.facts)
            lines = lambda engine: [{**row(s, engine(s), str(i)), "voice": group} for i, s in enumerate(some)]
            right, changed = lines(lambda s: s.text(ns.written, r=r)), lines(lambda s: s.text(ns.written, facts=s.facts[::-1], r=r))
            half = lines(lambda s: s.text(ns.written, facts=[s.facts[0], ns.other(s.facts[1], s.said_in[1], r)], r=r))
            got = one_round.two_coins(right + [{**x, "voice": "changed"} for x in changed] + [{**x, "voice": "second one wrong"} for x in half] + [{**x, "voice": "one price", "truth_facts": x["truth_facts"][:1]} for x in right])
            self.assertEqual({k: (v["good"], v["of"]) for k, v in got.items()}, {group: (len(some), len(some)), "changed": (0, len(some)), "second one wrong": (0, len(some))})


if __name__ == "__main__":
    unittest.main()
