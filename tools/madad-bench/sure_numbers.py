"""sure_numbers.py <dump of the base> <dump of the new state> <seed> <lines> [show]

The rule: the reader gives a value that stands nowhere in the line only for the exact spoken forms of the table (sawa, derh, dhai, saarhe, paune, "and a
half", "and a quarter", "less a quarter" as words beside a unit). Everywhere else both numbers stay as they stand, and the line asks. So this makes
lines in many shapes, plays them through two readers (`cargo build --example dump` in services/madad-core of each state), both ears alike, and prints
by shape:

1. sure now with a value that the base did not have, that does not stand in the line and is no exact form (`stands`, `exact`),
2. sure now with a value that the base asked,
3. a number that was sure in the base and is gone now, without a question and without a better value in its place.

Some groups are played whole each time, whatever the seed: 300 ordinary nouns behind every part and behind plain numbers, minutes before an hour in
every sentence, a stop or a second payment behind a length, two numbers side by side, and two ears that differ by a point. In them nothing may be
sure that the base did not have, only a question. For them a fourth list holds a part that is sure before a word that may own it, also where the base had it.

It ends with 0 only when the four lists are empty. A number word that the base cannot read at all would fill the first list with right values: such
words are played alone first, printed, and left out of the lines."""
from __future__ import annotations

import collections
import json
import random
import subprocess
import sys
from concurrent.futures import ThreadPoolExecutor

import number_forms as F
from nouns import NOUNS

LANGS = ("ar", "ur", "ur-Latn", "en")
FRONT = {
    "ar": ["", "السعر", "المجموع", "الإجمالي", "القيمة", "الفاتورة", "الباقي", "الرسوم", "الدفعة", "القسط", "المقدم", "السعر النهائي", "السعر اليوم", "السعر في", "ندفع", "أعطيك", "نفتح",
           "الدوام", "الساعة", "نفتح الساعة", "الموعد الساعة", "عندنا", "حضر", "وصل", "المدة", "الخصم", "غرفة", "يوم", "بكرة", "الاجتماع", "سعر الوحدة"],
    "ur": ["", "قیمت", "کل", "بقایا", "فیس", "کرایہ", "صبح", "شام", "دکان", "ہم", "وقت", "میٹنگ", "کمرہ", "مدت", "رعایت", "صبح کی", "ہمارے پاس"],
    "ur-Latn": ["", "qeemat", "kul", "baqaya", "fees", "subah", "shaam", "dukaan", "waqt", "meeting", "kamra", "muddat", "hamare paas"],
    "en": ["", "the price is", "the total is", "the fee is", "we are open", "we work", "it takes", "the meeting is", "come at", "the balance is", "we need", "room", "about", "they paid", "the discount is"],
}
NOT = {"ar": ["ما", "لا", "ولا", "لم", "مو", "ليس", "ما حضر أحد،", "ولا أحد", "ما دفع العميل حق الشقة اللي في الطابق الثالث"], "ur": ["نہیں", "کوئی نہیں،", "نہ"], "ur-Latn": ["nahi", "koi nahi,"], "en": ["not", "nobody,", "no more than", "never"]}
FROM = {"ar": ["من", "بين", "من الساعة", "من حوالي"], "ur": ["", "صبح", "تقریبا"], "ur-Latn": ["", "subah"], "en": ["from", "between", "about"]}
LINK = {
    "ar": ["إلى", "الى", "إلا", "الا", "ولا", "لـ", "و", "أو", "حتى", "ناقص", "على", "في", ""],
    "ur": ["سے", "تک", "اور", "یا", "کم", "میں سے", "نہیں", ""],
    "ur-Latn": ["se", "tak", "aur", "ya", "kam", ""],
    "en": ["to", "till", "less", "minus", "and", "or", "of", "by", "no", "point", "out of", "past", ""],
}
END = {
    "ar": ["", "درهم", "دراهم", "دينار", "فلس", "ريال", "دولار", "هللة", "ساعات", "دقيقة", "دقائق", "يوم", "أيام", "شهر", "أشهر", "سنة", "شخص", "موظفين", "مساء", "الصبح", "العصر", "بالمية", "ألف", "آلاف", "ألف درهم", "مية", "مليون", "كيلو"],
    "ur": ["", "روپے", "درہم", "ڈالر", "پیسے", "بجے", "بجے تک", "گھنٹے", "منٹ", "دن", "مہینے", "سال", "لوگ", "فیصد", "ہزار", "ہزار روپے", "لاکھ", "لاکھ روپے", "سو", "کروڑ", "کلو"],
    "ur-Latn": ["", "rupay", "dollar", "bajay", "ghantay", "minute", "din", "mahine", "log", "feesad", "hazar", "hazar rupay", "lakh", "lakh rupay", "sau"],
    "en": ["", "dollars", "cents", "dirhams", "rupees", "am", "pm", "o'clock", "hours", "minutes", "days", "months", "years", "people", "boxes", "percent", "thousand", "thousand dollars", "hundred", "million", "lakh", "kilos"],
}
TAIL = {"ar": ["", "", "تقريبا", "بس", "وشكرا", "، تمام؟", "مقدم", "لهم"], "ur": ["", "ہے", "ہیں", "چاہیے", "ٹھیک ہے", "ملے"], "ur-Latn": ["", "hai", "chahiye", "theek hai"], "en": ["", "", "please", "for now", ", okay?", "works for us", "each"]}
BETWEEN = {"ar": ["", "", "", "بس", "تقريبا", "كل", "حوالي"], "ur": ["", "", "", "تقریبا", "صرف"], "ur-Latn": ["", "", "", "sirf"], "en": ["", "", "", "about", "only", "maybe"]}
ODD = {"ar": ["جديد", "ريثة", "سلمان", "ثلاثميه", "خمستالاف", "تلتين", "مليونين"], "ur": ["سواتین", "ساڑھےتین", "پونےتین", "ڈھیڑ", "ڈیرھ", "سوادو", "نیا", "تینچار"], "ur-Latn": ["dirh", "dai", "sowa", "savaa", "sarhay", "naya"],
       "en": ["sawa", "saarhe", "derh", "dhai", "paune", "umpteen", "brand new"]}
SCALE = {"ar": ["ألف", "مليون", "مية"], "ur": ["ہزار", "لاکھ", "کروڑ", "سو"], "ur-Latn": ["hazar", "lakh", "crore", "sau"], "en": ["thousand", "lakh", "million", "hundred", "crore"]}
# a half or a quarter in words behind a number: what it adds
PART = {"ar": [("ونص", .5), ("وربع", .25), ("إلا ربع", -.25), ("ونصف", .5)], "ur": [], "ur-Latn": [], "en": [("and a half", .5), ("and a quarter", .25)]}
BEFORE = {"ur": [("سوا", .25), ("ساڑھے", .5), ("پونے", -.25)], "ur-Latn": [("sawa", .25), ("saarhe", .5), ("paune", -.25)], "ar": [], "en": []}
SMALL = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 15, 17, 20, 21, 25, 30, 35, 40, 45, 48, 50, 60, 75, 90, 99]
BIG = [100, 120, 140, 150, 200, 250, 300, 500, 730, 750, 800, 1000, 1200, 1500, 2000, 2004, 3000, 3500, 5000, 7000, 10_000, 12_500, 20_000, 40_000, 48_000, 50_000, 75_000, 100_000, 150_000, 250_000, 300_000, 1_000_000, 2_000_000]
POINT = ["7.25", "7.50", "8.50", "10.25", "5.25", "7.30", "9.15", "1.5", "2.5", "3.75", "0.5", "1.500", "12.500", "48.000", "3.2", "10.5", "5.45"]
STOP = {"ar": ["،", ".", "؛", " .", "..."], "ur": ["،", "۔", ".", "...", " ۔"], "ur-Latn": [",", ".", "..."], "en": [",", ".", "...", ";", " ."]}


def words(n: int, lang: str) -> str:
    return {"ar": lambda: F.arabic(n, hour=n < 11 and random.random() < .4), "ur": lambda: F.urdu(n), "ur-Latn": lambda: F.urdu(n, F.URL), "en": lambda: F.english(n, None, random.choice(("", " and")))}[lang]()


# (language, word) that the base cannot read alone
UNREAD: set = set()


def spoken(lang: str, numbers: list) -> tuple:
    """A number and its words, only such as the base reads too."""
    while True:
        n = random.choice(numbers)
        said = words(n, lang)
        if not any((lang, w) in UNREAD for w in said.split()):
            return n, said


class Number:
    """How it is written, and its value: `n` is None where a part is said with it."""

    def __init__(self, text: str, way: str, n: float | None, exact: tuple = (), less: tuple = ()):
        self.text, self.way, self.n, self.exact, self.less = text, way, n, exact, less


def last_scale(n: float) -> int:
    return next((s for s in (10_000_000, 1_000_000, 100_000, 1000) if n >= s and n % s == 0), 1)


def number(lang: str, big: float = .4, plain: bool = False) -> Number:
    numbers = BIG if random.random() < big else SMALL
    n = random.choice(numbers)
    way = random.choices(("digits", "commas", "point", "words", "part", "clock", "own digits"), (30, 12, 16, 24, 14, 3, 3))[0]
    if plain and way in ("point", "part", "clock"):
        way = "words"
    if way == "commas":
        return Number(f"{n:,}", way, n)
    if way == "point":
        said = random.choice(POINT)
        return Number(said, way, float(said))
    if way == "clock":
        hour, minutes = random.randint(1, 12), random.choice(("00", "15", "30", "45"))
        return Number(f"{hour}:{minutes}", way, None, (hour + int(minutes) / 60,))
    if way == "own digits" and lang in ("ar", "ur"):
        return Number(str(n).translate(str.maketrans("0123456789", "٠١٢٣٤٥٦٧٨٩" if lang == "ar" else "۰۱۲۳۴۵۶۷۸۹")), way, n)
    if way == "words":
        n, said = spoken(lang, numbers)
        return Number(said, way, n)
    if way == "part" and (PART[lang] or BEFORE[lang]):
        in_digits = random.random() < .4
        n, said = (n, str(n)) if in_digits else spoken(lang, numbers)
        behind = random.random() < .5 if PART[lang] and BEFORE[lang] else bool(PART[lang])
        word, more = random.choice(PART[lang] if behind else BEFORE[lang])
        way = f"{'digits' if in_digits else 'words'} {word}"
        # of the number itself, and of its last thousand, lakh or million, when that is said as a word
        values = tuple(n + more * s for s in ({1} if in_digits and behind else {1, last_scale(n)}))
        if more < 0 and behind:
            # خمسة إلا ربع and ألفين إلا ربع; nobody says مية ألف إلا ربع
            return Number(f"{said} {word}", way, None, (), (n + more * last_scale(n),) if n < 100 or n / last_scale(n) < 100 and not in_digits else ())
        return Number(f"{said} {word}" if behind else f"{word} {said}", way, None, values)
    return Number(str(n), "digits", n)


def join(*parts: str) -> str:
    text = " ".join(p for p in parts if p)
    for stop in ("،", ",", "۔", ";", "؛", "..."):
        text = text.replace(f" {stop}", stop)
    return text.replace("لـ ", "ل")


SIZES = {"مية": 100, "ألف": 1000, "آلاف": 1000, "مليون": 1_000_000, "سو": 100, "ہزار": 1000, "لاکھ": 100_000, "کروڑ": 10_000_000, "sau": 100, "hazar": 1000, "lakh": 100_000, "hundred": 100, "thousand": 1000, "million": 1_000_000}


def stands(one: Number, behind: str) -> tuple:
    """The values of a number as it stands: alone, and with the thousand that is said right behind it."""
    size = SIZES.get(behind.split()[0], 1) if behind else 1
    # 48.000 is 48,000 or 48
    dots = 1000 if one.way == "point" and len(one.text.split(".")[1]) == 3 else 1
    return tuple(v * s for v in ((one.n,) if one.n is not None else one.exact) for s in {1, size, dots})


def is_over(behind: str) -> bool:
    """Nothing that could own a quarter stands behind it."""
    return not behind or behind[0] in "،.؛"


def less(one: Number, behind: str) -> tuple:
    """Less a quarter: of a small number always, of a thousand with nothing behind it. أربعة إلا ربع مليون is of the million."""
    size = SIZES.get(behind.split()[0], 0) if behind else 0
    return tuple(v for v in one.less if v < 100 or is_over(behind)) + tuple(v * size for v in one.less if size and v < 100)


OWNER = ["المبلغ", "القسط الأخير", "البضاعة", "ساعة", "يوم", "بالمية", "دينار", "ريال", "درهم", "الشقة", "للعميل", "", "", "، تمام؟", ". شكرا"]
ONE_LENGTH = {
    "en": (["a year", "a month", "a week", "a day", "an hour", "a dollar"], [("and a quarter", 1.25), ("and three quarters", 1.75), ("and a half", 1.5)],
           ["", ", okay?", "million dollars", "thousand people", "hundred boxes", "percent", "of the rest", "lakh rupees"]),
    "ar": (["سنة", "شهر", "أسبوع", "يوم", "ساعة", "درهم", "دينار"], [("وربع", 1.25), ("ونص", 1.5)], ["", "، تمام؟", "مليون درهم", "ألف شخص", "المبلغ", "بالمية"]),
}
PRICE_AND = {"ar": [("و", ["يوم", "يوم إجازة", "أيام", "شهر", "بالمية", "دقيقة"])], "ur": [("اور ", ["دن", "مہینے", "فیصد", "منٹ", "سال"])], "ur-Latn": [("aur ", ["din", "mahine", "feesad", "saal"])],
             "en": [("and ", ["days", "days notice", "months", "percent", "minutes", "years"])]}
TAKEN = ["one", "two", "three", "four", "five", "six", "seven", "eight", "nine"]


def owned(lang: str, front: str, tail: str) -> tuple:
    """A quarter that belongs to the next word, a length before a million, "between one and one fifty", a price with a length, 1.250 million."""
    pick = random.choice
    ways = [w for w in ("less", "length", "between", "price and", "point", "three quarter") if not (w == "less" and lang != "ar" or w == "length" and lang not in ONE_LENGTH or w in ("between", "three quarter") and lang != "en")]
    way = pick(ways)
    if way == "less":
        n, said = spoken(lang, [2, 5, 7, 12, 40, 1000, 2000, 3000, 5000, 7000, 10_000, 40_000, 100_000, 200_000, 1_000_000, 5_000_000, 100_000_000])
        (word, part), owner, size = pick([("ربع", .25), ("ثلث", 1 / 3), ("نص", .5)]), pick(OWNER), last_scale(n)
        # a third or a half less is said of a small number only
        fits = size == 1 or part == .25 and is_over(owner) and n / size < 100
        return join(front, said, "إلا", word, owner, tail if owner else ""), (way, word, owner), (n, *((n - part * size,) if fits else ()))
    if way == "length":
        units, parts, behind = ONE_LENGTH[lang]
        unit, (part, value), last = pick(units), pick(parts), pick(behind)
        # the million, and what is a part of it: the length is one, and the quarter a quarter of a million
        size = SIZES.get(last.split()[0], 0) if last else 0
        return join(front, unit, part, last, tail if last else ""), (way, part, last), ((1, (value - 1) * size) if size else (value,) if is_over(last) or last[0] == "," else (1, (value - 1) * 100))
    if way == "between":
        a, b, end = random.randint(1, 9), random.randint(1, 9), pick(["dollars", "thousand dollars", "", "thousand", "people", "days"])
        size = 1000 if "thousand" in end else 1
        second, value = pick([(TAKEN[b - 1], b), (f"{TAKEN[b - 1]} fifty", b * 100 + 50), (f"{TAKEN[b - 1]} hundred", b * 100), (str(b), b)])
        return join(front, "between", TAKEN[a - 1], "and", second, end, tail), (way, "fifty" if value % 100 == 50 else "plain" if value < 10 else "hundred", end), (value * size, *((a, a * size) if value < 10 else ()))
    if way == "price and":
        and_, units = pick(PRICE_AND[lang])
        big, small, unit = number(lang, 1, True), pick([2, 5, 7, 10, 20, 30, 45]), pick(units)
        said = str(small) if random.random() < .5 else spoken(lang, [small])[1]
        return join(front, big.text, and_ + said, unit, tail), (way, big.way, unit), (big.n, small)
    if way == "point":
        point, scale = pick(["1.250", "1.750", "2.500", "12.500", "1.25", "2.5"]), pick(SCALE[lang])
        return join(front, point, scale, pick(END[lang][:4]), tail), (way, point, scale), (float(point) * SIZES.get(scale, 1),)
    a, part = random.randint(1, 9), pick(["three quarter", "three quarters", "a quarter", "a half", "quarter"])
    value = {"t": .75, "a q": .25, "a h": .5, "q": .25}
    more = next(v for k, v in value.items() if part.startswith(k))
    return join(front, TAKEN[a - 1], "and", part, pick(["million", "thousand"]), pick(["dollars", "", "people"]), tail), (way, part), tuple((a + more) * s for s in (1000, 1_000_000))


def line(lang: str) -> tuple:
    """(text, its shape, the values that may be sure)"""
    pick = random.choice
    kind = random.choices(("two", "cut", "odd", "cents", "three", "owned"), (56, 13, 9, 7, 6, 9))[0]
    front = pick(FRONT[lang])
    no = pick(NOT[lang]) if random.random() < .16 else ""
    tail = pick(TAIL[lang])
    if kind == "owned":
        text, shape, allowed = owned(lang, front, tail)
        return text, (kind, *shape), allowed
    a, b = number(lang), number(lang)
    if kind == "odd":
        word, scale, end = pick(ODD[lang]), pick(SCALE[lang]), pick(END[lang][:6])
        return join(front, word, scale, end, tail), (kind, word, scale), ()
    if kind == "cut":
        stop, scale, end = pick(["", " ", *STOP[lang]]), pick(["000", "000", "500", *SCALE[lang]]), pick(END[lang][:6])
        n = pick(SMALL + [120, 200, 250])
        return join(front, f"{n}{stop} {scale}", end, tail), (kind, stop, "zeros" if scale == "000" else scale), (n,)
    if kind == "cents":
        coins = {"ar": [("دينار", "فلس"), ("درهم", "فلس"), ("ريال", "هللة")], "ur": [("روپے", "پیسے"), ("درہم", "فلس")], "ur-Latn": [("rupay", "paise")], "en": [("dollars", "cents"), ("a dollar", "cents"), ("dirhams", "fils"), ("pounds", "pence")]}[lang]
        big, small = pick(coins)
        has_one = big.startswith("a ") or random.random() < .3
        and_ = {"ar": "و", "ur": "اور ", "ur-Latn": "aur ", "en": "and "}[lang]
        text = join(front, "" if has_one else a.text, big, and_ + b.text, pick([small, small, ""]), tail)
        # forty eight rupees and ninety nine paise: 48.99. "A dollar and fifty cents" asks
        coin = tuple(a.n + b.n / size for size in (100, 1000) if not has_one and a.n and b.n and a.n == int(a.n) and b.n == int(b.n) and b.n < size)
        return text, (kind, "one" if has_one else a.way, big, b.way), (*(() if has_one else stands(a, big)), *stands(b, ""), *less(b, join(text[text.index(b.text) + len(b.text):].strip())), *coin)
    head = pick(FROM[lang]) if random.random() < .55 else ""
    link, end, unit = pick(LINK[lang]), pick(END[lang]), pick(END[lang]) if random.random() < .3 else ""
    comma = pick(STOP[lang][:2]) if random.random() < .12 else ""
    between = pick(BETWEEN[lang])
    third = None
    if link == "point":
        # "thirty point forty eight": nobody says a unit, a comma or a half in the middle of it
        a, unit, comma, between = number(lang, 0, True), "", "", ""
        n, said = spoken(lang, [x for x in SMALL if x >= 10])
        b = Number(said, "words", n)
    elif kind == "three":
        third = number(lang)
    glue = link == "و" and lang == "ar" and random.random() < .7
    second = link + b.text if glue else join(link, between, b.text)
    links = [x for x in LINK[lang] if x != "point"]
    behind_b = join(pick(links), third.text) if third else ""
    text = join(*pick(((front, no), (no, front))), head, a.text, unit, comma, second, behind_b, end, tail)
    rest_a, rest_b = join(unit, comma, second), join(behind_b, end, tail)
    allowed = [*stands(a, unit or (b.text if not link else "")), *stands(b, behind_b or end), *less(a, comma or rest_a), *less(b, rest_b)]
    if third:
        allowed += [*stands(third, end), *less(third, join(end, tail))]
    if link == "point":
        allowed += [v * s for v in (a.n + b.n / 100, b.n / 100) for s in {1, SIZES.get(end.split()[0], 1) if end else 1}]
    last, near = (third, b) if third else (b, a)
    size = SIZES.get(end.split()[0], 1) if end else 1
    # "between two and three thousand", "two to three thousand": the first one has the thousand of the second one
    for x in (a, b):
        for v in stands(x, ""):
            for y in (b, third):
                if y is not None and y is not x:
                    own = [s for w in stands(y, "") for s in (1000, 100_000, 1_000_000, 10_000_000) if w >= s and w % s == 0] + [size]
                    allowed += [v * s for s in own if v < 1000 and s > 1]
    # المدة شهر ويومين: the bare unit in front of a smaller one is one, and a bare مية behind a time a hundred
    if unit in ("شهر", "سنة", "يوم") or front == "يوم":
        allowed.append(1)
    if a.way == "clock" and unit in SIZES:
        allowed.append(SIZES[unit])
    return text, (kind, "not" if no else "", head and "from", a.way, link, b.way, "unit" if unit else ""), tuple(allowed)


PARTS = {"en": [("and a quarter", .25), ("and three quarters", .75), ("and a half", .5)], "ar": [("وربع", .25), ("ونص", .5), ("و نص", .5), ("إلا ربع", -.25)], "ur": [("اور چوتھائی", .25), ("اور آدھا", .5)]}
UNITS = {"en": [(f"a {u}", 1) for u in ("month", "year", "week", "day", "dollar", "dirham")] + [("an hour", 1), ("three months", 3), ("five dollars", 5)],
         "ar": [(u, 1) for u in ("شهر", "سنة", "أسبوع", "يوم", "ساعة", "درهم", "دينار", "بدرهم", "بدينار")] + [("ساعتين", 2), ("ثلاثة أشهر", 3), ("خمسة دراهم", 5)],
         "ur": [("ایک مہینہ", 1), ("ایک گھنٹہ", 1), ("دو سال", 2), ("a month", 1)]}
COUNTED = {"en": [("five thousand", 5000), ("three", 3), ("200", 200)], "ar": [("خمسة آلاف", 5000), ("ثلاثة", 3), ("200", 200)], "ur": [("پانچ ہزار", 5000), ("تین لاکھ", 300_000), ("200", 200)]}


def as_in_the_base() -> list:
    """(language, text, shape): what the base reads here is right, or it may only become a question."""
    rows = []
    heads = {"en": ["it is", "the meeting is", "we open", "he came", "the train leaves", "see you", "open from", "from", "between", "until", "by", "about", "about 40 boxes"], "ar": ["", "الدوام من", "نتقابل"], "ur": ["", "میٹنگ", "کل 50 ڈالر"]}
    hours = {"en": TAKEN + ["ten", "eleven", "twelve", "1", "2", "6", "9"], "ar": ["واحد", "ثلاثة", "خمسة", "4", "nine"], "ur": ["ایک", "دو", "پانچ", "4", "nine"]}
    tails = {"en": ["", "today", "please", "and we left", "until nine pm", "every day until five", "sharp until two", "all the way to 7 pm", "with a break until two"], "ar": ["", "حتى خمسة", "لين خمسة", "بعدين"], "ur": ["", "بتائیں پچاس", "تک"]}
    minutes = [m + u for m in ("ten", "five", "10", "5", "twenty", "25", "fifteen") for u in ("", " minutes")] + ["a quarter", "quarter"]
    for lang in heads:
        rows += [(lang, join(head, m, link, hour, tail), ("before the hour", m, link)) for head in heads[lang] for m in minutes for link in ("to", "till", "before") for hour in hours[lang] for tail in tails[lang]]
    pays = ["we pay half", "we pay the first half", "pay a third", "we pay three quarters", "they pay 40 percent"]
    lengths = ["after a month", "within a week", "after a year", "in an hour", "within a day", "after two months"]
    seconds = ["and a quarter", "and three quarters", "and a half", "and a third"]
    ends = ["after two months", "at signing", "at handover", "on delivery", "for the agent", "to the owner", "in March", "until the end", "at the start", "next week", "to nine", "later", ""]
    rows += [("en", join(pay, length + stop, second, end), ("a second payment", stop or "-", second)) for pay in pays for length in lengths for stop in ("", ",", ".", ";", "?", "،") for second in seconds for end in ends if stop or end]
    rows += [("en", join(said + stop, part, end), ("closed", said, stop)) for said in ("the lease is a year", "it takes a month", "it costs a dollar", "give him an hour", "it is five", "three thousand") for stop in (",", ".", "!", ";", "...") for part in ("and a quarter", "And a quarter", "and three quarters", "and a half") for end in ends + ["is mine"]]
    rows += [("ar", join(front, flat, part, scale, end), ("the flat and a part of a million", flat, part)) for front in ("حجزنا", "شفنا", "نحتاج", "بعنا", "") for flat in ("الوحدة", "السابعة", "الثالثة", "الشقة") for part in ("وربع", "ونص", "وثلث") for scale in ("مليون", "ألف", "مليار") for end in ("عربون", "درهم", "مقدم", "يوم", "")]
    rows += [("ar", join(unit + stop, part, end), ("closed", unit, stop)) for unit in ("المدة شهر", "سنة", "خمسة آلاف", "درهم", "ثلاثة أشهر", "ساعة") for stop in ("،", ".", "؛") for part in ("وربع", "ونص", "ونصف") for end in ("", "المبلغ", "للعميل", "بعدين")]
    first = ["ایک لاکھ", "دس ہزار", "تین لاکھ", "پانچ ہزار", "ہزار", "بیس ہزار", "20", "ڈھائی لاکھ سے", "سو"]
    odd = ["سوا لاکھ", "سوالاکھ", "سوالاک", "ڈھائ", "ڈیڈھ", "ڈیرڑھ", "ڈائی", "دھائی", "سوا ہزار", "سوا سو"]
    rows += [("ur", join(front, a, b, end), ("side by side", a, b)) for front in ("", "کرایہ", "صبح", "نہیں") for a in first for b in odd for end in ("", "روپے", "روپے لگیں گے", "دن", "گھنٹے میں", "ہزار", "مہنگا", "مہینے", "payment")]
    return rows


def whole_groups() -> list:
    """(language, text or the texts of two ears, shape, the values that may be sure, the values that may never be)"""
    rows = []
    for lang, nouns in NOUNS.items():
        for noun in dict.fromkeys(nouns):
            for unit, n in UNITS[lang]:
                for part, more in PARTS[lang]:
                    rows.append((lang, f"{unit} {part} {noun}", ("noun", unit, part), (n, abs(more), abs(more) * 100), (n + more,)))
            for said, n in COUNTED[lang]:
                rows.append((lang, f"{said} {noun}", ("noun", said, "plain"), (n, n * 1000, n * 100_000), ()))
                rows.append((lang, f"{said} {noun} {dict(en='for us', ar='عندنا', ur='کے')[lang]}", ("noun", said, "in a line"), (n, n * 1000, n * 100_000), ()))
    for head in ("from", "between", "we are open from", "I am free between"):
        for a, minutes in (("ten", 10), ("10", 10), ("five", 5), ("twenty", 20)):
            for b, hour in (("nine", 9), ("eight", 8), ("six", 6), ("4", 4), ("three", 3)):
                for middle in ("", "o'clock", "in the morning", "am"):
                    for end in ("until five pm", "till 5", "to seven pm", "and seven pm", "and seven", "through five", "up to 5 pm"):
                        rows.append(("en", join(head, a, "to", b, middle, end), ("end", a, middle, end), (hour - minutes / 60, 5, 7, 17, 19), ()))
    rows += [(lang, text, shape, (), ()) for lang, text, shape in as_in_the_base()]
    for x, y in ((33, 33), (99, 48), (75, 35), (24, 75), (7, 30), (12, 50), (4, 99), (20, 25)):
        long, short = f"{F.english(x)} point {F.english(y)}", f"{F.english(x)} {F.english(y)}"
        for front in ("", "it is"):
            for unit in ("percent", "months", "days", "hours", "minutes", "years", "dollars", "people", "kilos", "boxes", ""):
                for one, two in ((long, short), (f"{x}.{y}", f"{x}{y}"), (f"{x}.{y}", f"{x}{y:02},000"[:-4]), (long, f"{x}{y}"), (f"{x}.{y}", short)):
                    for ears in ((one, two), (two, one)):
                        rows.append(("en", tuple(join(front, ear, unit) for ear in ears), ("a point", unit), (), (x + y / 100, x * 100 + y)))
    return rows


def play(dump: str, rows: list) -> list:
    ears = lambda t: t if isinstance(t, tuple) else (t, t)
    text = "".join(json.dumps({"op": "settle", "lang": lang, "ear1": ears(t)[0], "ear2": ears(t)[1]}, ensure_ascii=False) + "\n" for lang, t, *_ in rows)
    out = subprocess.run([dump], input=text, capture_output=True, text=True, check=True).stdout.splitlines()
    return [json.loads(x)["out"]["facts"] for x in out]


def values(facts: list, sure: bool | None = None) -> collections.Counter:
    """Every number of the line, an hour as its minutes. `sure`: only those that are, or are not, clear."""
    out = collections.Counter()
    for state, one, two, *_ in facts:
        for f in [one] if sure else [one, two]:
            if f and f[0] in ("amount", "number", "percent", "duration", "time", "size", "code") and (sure is None or (state == "clear") == sure):
                out[f[0] if f[0] == "time" else "", str(f[1])] += 1
    return out


def find_unread(base: str) -> None:
    """The number words of the lines that the base does not read as their number."""
    rows = []
    for lang in LANGS:
        for n in SMALL:
            for _ in range(4):
                rows.append((lang, words(n, lang), n))
    rows = list(dict.fromkeys(rows))
    # beside a unit, so that a word such as "one" is no weak one
    unit = {"ar": "درهم", "ur": "روپے", "ur-Latn": "rupay", "en": "dollars"}
    for (lang, said, n), facts in zip(rows, play(base, [(lang, f"{said} {unit[lang]}") for lang, said, _ in rows])):
        if " " not in said and str(n) not in {v for _, v in values(facts)}:
            UNREAD.add((lang, said))


def main() -> int:
    base, new, seed, count = sys.argv[1], sys.argv[2], int(sys.argv[3]), int(sys.argv[4])
    show = int(sys.argv[5]) if len(sys.argv) > 5 else 60
    random.seed(seed)
    find_unread(base)
    print("left out, the base cannot read them:", ", ".join(f"{word} ({lang})" for lang, word in sorted(UNREAD)) or "-")
    rows = [(lang, *line(lang), ()) for lang in random.choices(LANGS, (5, 3, 1, 3), k=count)] + whole_groups()
    rows = list({(row[0], row[1]): row for row in rows}.values())
    with ThreadPoolExecutor(2) as two:
        olds, news = two.map(lambda dump: play(dump, rows), (base, new))
    lists = {"sure now with a value of its own": {}, "sure now, a question in the base": {}, "gone without a question": {}, "a part sure before a word that may own it": {}}
    better = 0
    for (lang, text, shape, ok, never), old, now in zip(rows, olds, news):
        # as an hour, a number is its minutes
        plain, hours = {str(F.tidy(round(v, 6))) for v in ok}, {str(F.tidy(round(v * 60, 4))) for v in ok}
        was, asked, sure, all_now = values(old, True), values(old, False), values(now, True), values(now)
        known = {v for _, v in was} | {v for _, v in asked}
        may = lambda k: k[1] in (hours if k[0] else plain) or near(k[1], hours if k[0] else plain)
        own = [k for k in sure if k[1] not in known]
        right = [k for k in own if may(k)]
        better += len(right)
        # seven and a half, as an hour, is 450 minutes
        stay = {v for _, v in all_now} | {str(F.tidy(float(v) / 60)) for kind, v in all_now if kind}
        gone = [k for k in was if k[1] not in stay and not may(k)]
        lost = [k for k in was if k[1] not in stay and may(k)]
        quiet = all(f[0] == "clear" for f in now)
        found = {"sure now with a value of its own": [k for k in own if not may(k)],
                 "sure now, a question in the base": [k for k in sure if k[1] in {v for _, v in asked} and k[1] not in {v for _, v in was} and not may(k)],
                 # a right number may not go; a wrong one may, when a right one came for it
                 "gone without a question": (lost if len(lost) > len(right) else []) + (gone if not right else []) if quiet else []}
        # two ears that differ may stay as sure as they were in the base: "it is 33.33 people" and "3333" is old
        found["a part sure before a word that may own it"] = [k for k in sure if near(k[1], {str(F.tidy(float(v))) for v in never}, .001) and not (isinstance(text, tuple) and k in was)]
        text = " / ".join(text) if isinstance(text, tuple) else text
        for name, what in found.items():
            if what:
                lists[name].setdefault((lang, *shape), []).append((text, sorted(v for _, v in was), sorted(v for _, v in sure)))
    print(f"{len(rows)} lines, {better} times a value that the base did not have and that stands in the line or is an exact form")
    for name, shapes in lists.items():
        print(f"\n== {name}: {sum(map(len, shapes.values()))} lines, {len(shapes)} shapes")
        for shape, found in sorted(shapes.items(), key=lambda x: -len(x[1]))[:show]:
            text, was, sure = min(found, key=lambda x: len(x[0]))
            print(f"{len(found):5} {' · '.join(x or '-' for x in shape)} | {text} | base {', '.join(was) or '-'} | now {', '.join(sure) or '-'}")
    return int(any(lists.values()))


def near(value: str, allowed: set, by: float = .06) -> bool:
    """The reader writes a third with two or four digits behind the point."""
    try:
        return any(abs(float(value) - float(x)) < by for x in allowed if "." in x or by < .01)
    except ValueError:
        return False


if __name__ == "__main__":
    sys.exit(main())
