"""sure_numbers.py <dump of the base> <dump of the new state> <seed> <lines> [show]

The rule: the reader gives a value that stands nowhere in the line only where somebody said a half or a quarter in words beside a unit (sawa, derh,
dhai, saarhe, paune, "and a half", "and a quarter", "less a quarter"). Everywhere else both numbers stay as they stand, and the line asks. So this
makes lines of two numbers in many shapes, plays them through two readers (`cargo build --example dump` in services/madad-core of each state), both ears
alike, and prints by shape:

1. sure now with a value that the base did not have, and that is neither the half or quarter nor the number that somebody said in words,
2. sure now with a value that the base asked,
3. a number that was sure in the base and is gone now without any question.

The program ends with 1 when one of the three lists is not empty. Then somebody reads it, shape by shape."""
from __future__ import annotations

import collections
import json
import random
import subprocess
import sys
from concurrent.futures import ThreadPoolExecutor

import number_forms as F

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


def number(lang: str, big: float = .4):
    """(the words, how it is written, the values that are allowed: the number of the words, and what a half or a quarter in words makes of it)"""
    n = random.choice(BIG if random.random() < big else SMALL)
    way = random.choices(("digits", "commas", "point", "words", "part", "clock", "own digits"), (30, 12, 16, 24, 14, 3, 3))[0]
    if way == "commas":
        return f"{n:,}", way, ()
    if way == "point":
        return random.choice(POINT), way, ()
    if way == "clock":
        return f"{random.randint(1, 12)}:{random.choice(('00', '15', '30', '45'))}", way, ()
    if way == "own digits" and lang in ("ar", "ur"):
        return str(n).translate(str.maketrans("0123456789", "٠١٢٣٤٥٦٧٨٩" if lang == "ar" else "۰۱۲۳۴۵۶۷۸۹")), way, ()
    if way == "words":
        return words(n, lang), way, (n,)
    if way == "part" and (PART[lang] or BEFORE[lang]):
        said = str(n) if random.random() < .4 else words(n, lang)
        behind = random.random() < .5 if PART[lang] and BEFORE[lang] else bool(PART[lang])
        word, more = random.choice(PART[lang] if behind else BEFORE[lang])
        # of the number itself, of its last scale, and as an hour
        scales = [s for s in (1, 100, 1000, 100_000, 1_000_000, 10_000_000) if n % s == 0]
        return f"{said} {word}" if behind else f"{word} {said}", f"{'digits' if said[0].isdigit() else 'words'} {word}", tuple(n + more * s for s in scales)
    return str(n), "digits", ()


def join(*parts: str) -> str:
    text = " ".join(p for p in parts if p)
    for stop in ("،", ",", "۔", ";", "؛", "..."):
        text = text.replace(f" {stop}", stop)
    return text.replace("لـ ", "ل")


def cents(ok_a: tuple, a: str, b: str, ok_b: tuple) -> tuple:
    """Forty eight rupees and ninety nine paise: 48.99. The coin itself is said with its number, "a dollar and fifty cents" is not here."""
    big = ok_a or ((float(a.replace(",", "")),) if a.replace(",", "").replace(".", "", 1).isdigit() else ())
    small = ok_b or ((float(b),) if b.isdigit() else ())
    return tuple(x + y / size for x in big for y in small for size in (100, 1000) if x == int(x) and y == int(y) and y < size)


def pointed(a: str, ok_a: tuple, ok_b: tuple) -> tuple:
    """30 point forty eight is 30.48."""
    big = ok_a or ((float(a.replace(",", "")),) if a.replace(",", "").isdigit() else ())
    return tuple((x + y / 100) * scale for x in big for y in ok_b for scale in (1, 1000, 1e5, 1e6) if x == int(x) and 10 <= y < 100)


def line(lang: str):
    """(text, its shape, allowed values)"""
    pick = random.choice
    kind = random.choices(("two", "cut", "odd", "cents", "three"), (62, 14, 10, 8, 6))[0]
    front = pick(FRONT[lang])
    no = pick(NOT[lang]) if random.random() < .16 else ""
    a, how_a, ok_a = number(lang)
    b, how_b, ok_b = number(lang)
    tail = pick(TAIL[lang])
    if kind == "odd":
        word, scale, end = pick(ODD[lang]), pick(SCALE[lang]), pick(END[lang][:6])
        return join(front, word, scale, end, tail), (kind, word, scale), ()
    if kind == "cut":
        stop, scale, end = pick(["", " ", *STOP[lang]]), pick(["000", "000", "500", *SCALE[lang]]), pick(END[lang][:6])
        n = pick(SMALL + [120, 200, 250])
        return join(front, f"{n}{stop} {scale}", end, tail), (kind, stop, "zeros" if scale == "000" else scale), ()
    if kind == "cents":
        coins = {"ar": [("دينار", "فلس"), ("درهم", "فلس"), ("ريال", "هللة")], "ur": [("روپے", "پیسے"), ("درہم", "فلس")], "ur-Latn": [("rupay", "paise")], "en": [("dollars", "cents"), ("a dollar", "cents"), ("dirhams", "fils"), ("pounds", "pence")]}[lang]
        big, small = pick(coins)
        has_one = big.startswith("a ") or random.random() < .3
        and_ = {"ar": "و", "ur": "اور ", "ur-Latn": "aur ", "en": "and "}[lang]
        return join(front, "" if has_one else a, big, and_ + b, pick([small, small, ""]), tail), (kind, "one" if has_one else how_a, big, how_b), (*ok_a, *ok_b, *cents(ok_a if not has_one else (), a, b, ok_b))
    head = pick(FROM[lang]) if random.random() < .55 else ""
    link, end, unit = pick(LINK[lang]), pick(END[lang]), pick(END[lang]) if random.random() < .3 else ""
    comma = pick(STOP[lang][:2]) if random.random() < .12 else ""
    glue = "" if link == "و" and lang == "ar" and random.random() < .7 else None
    second = link + b if glue == "" else join(link, pick(BETWEEN[lang]), b)
    third = join(pick(LINK[lang]), number(lang)[0]) if kind == "three" else ""
    text = join(*pick(((front, no), (no, front))), head, a, unit, comma, second, third, end, tail)
    return text, (kind, "not" if no else "", head and "from", how_a, link, how_b, "unit" if unit else ""), (*ok_a, *ok_b, *(pointed(a, ok_a, ok_b) if link == "point" else ()))


def play(dump: str, rows: list) -> list:
    text = "".join(json.dumps({"op": "settle", "lang": lang, "ear1": t, "ear2": t}, ensure_ascii=False) + "\n" for lang, t, *_ in rows)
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


def main() -> int:
    base, new, seed, count = sys.argv[1], sys.argv[2], int(sys.argv[3]), int(sys.argv[4])
    show = int(sys.argv[5]) if len(sys.argv) > 5 else 60
    random.seed(seed)
    rows = [(lang, *line(lang)) for lang in random.choices(LANGS, (5, 3, 1, 3), k=count)]
    rows = list({(lang, text): (lang, text, shape, ok) for lang, text, shape, ok in rows}.values())
    with ThreadPoolExecutor(2) as two:
        olds, news = two.map(lambda dump: play(dump, rows), (base, new))
    lists = {"sure now with a value of its own": {}, "sure now, a question in the base": {}, "gone without a question": {}}
    spoken = 0
    for (lang, text, shape, ok), old, now in zip(rows, olds, news):
        allowed = {str(F.tidy(v)) for v in ok} | {str(F.tidy(v * 60)) for v in ok}
        was, asked, sure = values(old, True), values(old, False), values(now, True)
        known = {v for _, v in was} | {v for _, v in asked}
        own = [k for k in sure if k[1] not in known and k not in was]
        spoken += sum(k[1] in allowed for k in own)
        said = any(k[1] in allowed for k in own)
        found = {"sure now with a value of its own": [k for k in own if k[1] not in allowed],
                 "sure now, a question in the base": [k for k in sure if k[1] in {v for _, v in asked} and k[1] not in {v for _, v in was} and k[1] not in allowed],
                 "gone without a question": [k for k in was if k[1] not in {v for _, v in values(now)}] if not said and all(f[0] == "clear" for f in now) else []}
        for name, what in found.items():
            if what:
                lists[name].setdefault((lang, *shape), []).append((text, sorted(v for _, v in was), sorted(v for _, v in sure)))
    print(f"{len(rows)} lines, {spoken} times a value that the base did not have and that somebody said in words")
    for name, shapes in lists.items():
        print(f"\n== {name}: {sum(map(len, shapes.values()))} lines, {len(shapes)} shapes")
        for shape, found in sorted(shapes.items(), key=lambda x: -len(x[1]))[:show]:
            text, was, sure = min(found, key=lambda x: len(x[0]))
            print(f"{len(found):5} {' · '.join(x or '-' for x in shape)} | {text} | base {', '.join(was) or '-'} | now {', '.join(sure) or '-'}")
    return int(any(lists.values()))


if __name__ == "__main__":
    sys.exit(main())
