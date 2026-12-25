"""New sentences for a round, with their true facts. Nobody has seen them before, so no rule can have learned them by heart.

    python3 new_sentences.py 7 [--each 24] [--names] [--since 7]     writes rounds/007.jsonl in the work folder: ar, ur, en, ur+en and ar+en
    python3 new_sentences.py --show ar 10      prints some, for a native speaker to read

The frames stand in frames/, one file for each kind of talk, with the right translation beside them. The values come from a random generator that starts with the number of the
round, so the same number always gives the same sentences. The truth is known because we chose the value, not because a reader found it:
the words for numbers below are written here once more by hand, on purpose. If the shared tables have a mistake, it shows."""
from __future__ import annotations

import argparse
import json
import os
import random
import re
import sys
from collections import defaultdict, deque
from dataclasses import dataclass
from pathlib import Path

HERE = Path(__file__).resolve().parent
GROUPS = {"ar": "ar", "ur": "ur", "en": "en", "ur-en": "ur", "ar-en": "ar"}      # file of frames -> the language an engine is told
# Frames that nobody who builds the rules has ever seen, outside the repository. A round counts them on their own line: the difference between
# the open and the locked ones shows how much of the open number is only knowing the wording. Never show one of these sentences to a builder.
LOCKED = Path(os.environ["MADAD_LOCKED"]).expanduser() if os.environ.get("MADAD_LOCKED") else None
if LOCKED:
    LOCKED_GROUPS = {f"locked-{g}": lang for g, lang in GROUPS.items() if (LOCKED / f"{g}.txt").exists()}
else:
    LOCKED_GROUPS = {}
SLOT = re.compile(r"\{(?:(en):)?(\w+)\}|\[([^\]|/]+)(?:/([^\]|]+))?\|(\w+)(?::(\w+))?\]")

# ---------------------------------------------------------------- names
def _names() -> dict[str, dict]:
    """names.tsv: invented people, companies and places, how each language writes them, and whether the call has them on its list."""
    table = {}
    for line in (HERE / "names.tsv").read_text(encoding="utf-8").splitlines():
        if line and not line.startswith("#"):
            i, kind, listed, en, ar, ur, hi, more = line.split("\t")
            table[i] = {"kind": kind, "listed": listed == "yes", "en": en, "ar": ar, "ur": ur, "hi": hi, "more": [x for x in more.split("|") if x]}
    return table


NAMES = _names()


def names_list() -> list[dict]:
    """The names a user would give the call before it starts, in the form of the shared rules. Only some of them: nobody lists every name."""
    return [{"id": i, "kind": n["kind"], "forms": [n["en"], *dict.fromkeys([n["ar"], n["ur"]])]} for i, n in NAMES.items() if n["listed"]]


# ---------------------------------------------------------------- numbers
EN = "zero one two three four five six seven eight nine ten eleven twelve thirteen fourteen fifteen sixteen seventeen eighteen nineteen".split()
EN_TENS = "twenty thirty forty fifty sixty seventy eighty ninety".split()
UR = ("صفر ایک دو تین چار پانچ چھ سات آٹھ نو دس گیارہ بارہ تیرہ چودہ پندرہ سولہ سترہ اٹھارہ انیس بیس اکیس بائیس تئیس چوبیس پچیس چھبیس ستائیس اٹھائیس انتیس "
      "تیس اکتیس بتیس تینتیس چونتیس پینتیس چھتیس سینتیس اڑتیس انتالیس چالیس اکتالیس بیالیس تینتالیس چوالیس پینتالیس چھیالیس سینتالیس اڑتالیس انچاس "
      "پچاس اکاون باون ترپن چون پچپن چھپن ستاون اٹھاون انسٹھ ساٹھ اکسٹھ باسٹھ تریسٹھ چونسٹھ پینسٹھ چھیاسٹھ سڑسٹھ اڑسٹھ انہتر "
      "ستر اکہتر بہتر تہتر چوہتر پچھتر چھہتر ستتر اٹھہتر اناسی اسی اکیاسی بیاسی تراسی چوراسی پچاسی چھیاسی ستاسی اٹھاسی نواسی "
      "نوے اکانوے بانوے ترانوے چورانوے پچانوے چھیانوے ستانوے اٹھانوے ننانوے").split()
HI = ("सिफ़र एक दो तीन चार पाँच छह सात आठ नौ दस ग्यारह बारह तेरह चौदह पंद्रह सोलह सत्रह अठारह उन्नीस बीस इक्कीस बाईस तेईस चौबीस पच्चीस छब्बीस सत्ताईस अट्ठाईस उनतीस "
      "तीस इकतीस बत्तीस तैंतीस चौंतीस पैंतीस छत्तीस सैंतीस अड़तीस उनतालीस चालीस इकतालीस बयालीस तैंतालीस चवालीस पैंतालीस छियालीस सैंतालीस अड़तालीस उनचास "
      "पचास इक्यावन बावन तिरपन चौवन पचपन छप्पन सत्तावन अट्ठावन उनसठ साठ इकसठ बासठ तिरसठ चौंसठ पैंसठ छियासठ सड़सठ अड़सठ उनहत्तर "
      "सत्तर इकहत्तर बहत्तर तिहत्तर चौहत्तर पचहत्तर छिहत्तर सतहत्तर अठहत्तर उनासी अस्सी इक्यासी बयासी तिरासी चौरासी पचासी छियासी सत्तासी अट्ठासी नवासी "
      "नव्वे इक्यानवे बानवे तिरानवे चौरानवे पचानवे छियानवे सत्तानवे अट्ठानवे निन्यानवे").split()
AR = "صفر واحد اثنين ثلاثة أربعة خمسة ستة سبعة ثمانية تسعة عشرة احدعش اثنعش ثلاثطعش أربعطعش خمسطعش ستطعش سبعطعش ثمنطعش تسعطعش".split()
AR_BOOK = {11: "احدى عشر", 12: "اثنا عشر", 13: "ثلاثة عشر", 14: "أربعة عشر", 15: "خمسة عشر", 16: "ستة عشر", 17: "سبعة عشر", 18: "ثمانية عشر", 19: "تسعة عشر"}
AR_TENS = "عشرين ثلاثين أربعين خمسين ستين سبعين ثمانين تسعين".split()
AR_HUNDREDS = " مية ميتين ثلاثمية أربعمية خمسمية ستمية سبعمية ثمانمية تسعمية".split(" ")
AR_HOURS = " وحدة ثنتين ثلاث أربع خمس ست سبع ثمان تسع عشر احدعش".split(" ")
assert len(UR) == len(HI) == 100 and len(AR) == len(EN) == 20


def english(n: int) -> str:
    if n < 20:
        return EN[n]
    if n < 100:
        return EN_TENS[n // 10 - 2] + ("-" + EN[n % 10] if n % 10 else "")
    if n < 1000:
        return f"{EN[n // 100]} hundred" + (f" and {english(n % 100)}" if n % 100 else "")
    top, name = (1_000_000, "million") if n >= 1_000_000 else (1000, "thousand")
    rest = n % top
    return f"{english(n // top)} {name}" + (f" {'and ' if rest < 100 else ''}{english(rest)}" if rest else "")


def indian(n: int, words: list[str], names: tuple[str, str, str]) -> str:
    """Urdu, and the same number in Devanagari."""
    out = []
    for size, name in ((100_000, names[2]), (1000, names[1]), (100, names[0])):
        if n >= size:
            out += [words[n // size], name]
            n %= size
    return " ".join(out + ([words[n]] if n else []))


def arabic(n: int, r: random.Random | None = None) -> str:
    if n < 20:
        return AR_BOOK[n] if n > 10 and r and r.random() < 0.3 else AR[n]
    if n < 100:
        return (f"{AR[n % 10]} و" if n % 10 else "") + AR_TENS[n // 10 - 2]
    if n < 1000:
        return AR_HUNDREDS[n // 100] + (f" و{arabic(n % 100, r)}" if n % 100 else "")
    top, one, two, many = (1_000_000, "مليون", "مليونين", "ملايين") if n >= 1_000_000 else (1000, "ألف", "ألفين", "آلاف")
    k, rest = n // top, n % top
    head = one if k == 1 else two if k == 2 else f"{arabic(k, r)} {many if k <= 10 else one}"
    return head + (f" و{arabic(rest, r)}" if rest else "")


UR_NAMES, HI_NAMES = ("سو", "ہزار", "لاکھ"), ("सौ", "हज़ार", "लाख")


def urdu(n: int, r: random.Random) -> tuple[str, str]:
    """As people say it: one and a half hundred, two and a half thousand, three and a half lakh."""
    for size, u, h in ((100_000, "لاکھ", "लाख"), (1000, "ہزار", "हज़ार"), (100, "سو", "सौ")):
        if n % size == size // 2 and size < n < 100 * size and r.random() < 0.7:
            k = n // size
            if k <= 2:
                return (f"{'ڈیڑھ' if k == 1 else 'ڈھائی'} {u}", f"{'डेढ़' if k == 1 else 'ढाई'} {h}")
            if size > 100:
                return f"ساڑھے {UR[k]} {u}", f"साढ़े {HI[k]} {h}"
    return indian(n, UR, UR_NAMES), indian(n, HI, HI_NAMES)


# ---------------------------------------------------------------- values
MONEY = {"en": [("riyals", "riyal", 5), ("dirhams", "dirham", 3), ("dollars", "dollar", 3), ("rupees", "rupee", 2), ("pounds", "pound", 1)],
         "ar": [("ريال", "riyal", 6), ("درهم", "dirham", 4), ("دينار", "dinar", 2), ("دولار", "dollar", 2)],
         "ur": [("روپے", "rupee", 7), ("ریال", "riyal", 3), ("درہم", "dirham", 2), ("ڈالر", "dollar", 2)]}
COIN = {"en": {**{u: w for w, u, _ in MONEY["en"]}, "dinar": "dinars"}, **{lang: {u: w for w, u, _ in MONEY[lang]} for lang in ("ar", "ur")},
        "hi": {"rupee": "रुपये", "riyal": "रियाल", "dirham": "दिरहम", "dollar": "डॉलर"}}
SIGN = {"riyal": ["SAR"], "dirham": ["AED"], "dollar": ["$", "USD"], "pound": ["£"], "rupee": ["Rs.", "Rs", "PKR"], "dinar": ["KWD"]}
MONTHS = {"en": "January February March April May June July August September October November December".split(),
          "ar": "يناير فبراير مارس أبريل مايو يونيو يوليو أغسطس سبتمبر أكتوبر نوفمبر ديسمبر".split(),
          "ur": "جنوری فروری مارچ اپریل مئی جون جولائی اگست ستمبر اکتوبر نومبر دسمبر".split(),
          "hi": "जनवरी फ़रवरी मार्च अप्रैल मई जून जुलाई अगस्त सितंबर अक्टूबर नवंबर दिसंबर".split()}
DAYS = "monday tuesday wednesday thursday friday saturday sunday".split()
WEEK = {"en": "Monday Tuesday Wednesday Thursday Friday Saturday Sunday".split(), "ar": "الاثنين الثلاثاء الأربعاء الخميس الجمعة السبت الأحد".split(),
        "ur": "پیر منگل بدھ جمعرات جمعے ہفتے اتوار".split(), "hi": "पीर मंगल बुध जुमेरात जुमे हफ़्ते इतवार".split()}
NEAR = {"en": {"today": ["today"], "tomorrow": ["tomorrow"], "day after tomorrow": ["the day after tomorrow"]},
        "ar": {"today": ["اليوم"], "tomorrow": ["باجر", "بكرة"], "day after tomorrow": ["عقب باجر", "بعد بكرة"]},
        "ur": {"today": ["آج"], "kal": ["کل"], "parson": ["پرسوں"]}, "hi": {"today": "आज", "kal": "कल", "parson": "परसों"}}       # kal is tomorrow and yesterday
TIMES = {"day": (2, 30), "week": (2, 8), "month": (2, 18), "year": (2, 6)}
LONG = {"ur": {"day": "دن", "week": "ہفتے", "month": "مہینے", "year": "سال"}, "hi": {"day": "दिन", "week": "हफ़्ते", "month": "महीने", "year": "साल"},
        "ar": {"day": ("يوم", "يومين", "أيام"), "week": ("أسبوع", "أسبوعين", "أسابيع"), "month": ("شهر", "شهرين", "شهور"), "year": ("سنة", "سنتين", "سنوات")}}
PERCENTS = [5, 10, 12, 13, 14, 15, 16, 17, 18, 19, 20, 25, 30, 35, 40, 45, 50, 60, 70, 75, 80, 90]
EN_DAY = {1: "first", 2: "second", 3: "third", 5: "fifth", 8: "eighth", 9: "ninth", 12: "twelfth"}
OWN_DIGITS = {"ar": str.maketrans("0123456789", "٠١٢٣٤٥٦٧٨٩"), "ur": str.maketrans("0123456789", "۰۱۲۳۴۵۶۷۸۹"), "en": {}}


def en_ordinal(n: int) -> str:
    if n in EN_DAY:
        return EN_DAY[n]
    if n < 20:
        return EN[n] + "th"
    return EN_TENS[n // 10 - 2][:-1] + "ieth" if n % 10 == 0 else f"{EN_TENS[n // 10 - 2]}-{en_ordinal(n % 10)}"


def price(lang: str, r: random.Random) -> int:
    kind = r.random()
    if kind < 0.2:
        return 50 * r.randint(3, 19)
    if kind < 0.45:
        return 100 * r.choice([n for n in range(11, 100) if n % 10])
    if kind < 0.9 or lang == "ar" and kind < 0.94:
        return 1000 * r.randint(2, 99)
    return r.choice([150_000, 250_000, 350_000, 450_000, 200_000, 700_000]) if lang == "ur" else r.choice([120_000, 250_000, 300_000, 1_000_000, 2_000_000])


def pick(kind: str, lang: str, r: random.Random) -> list:
    """A new value, as a fact [kind, value, unit]."""
    if kind == "amount":
        return ["amount", price(lang, r), r.choices(MONEY[lang], [m[2] for m in MONEY[lang]])[0][1]]
    if kind == "duration":
        unit = r.choice(list(TIMES))
        return ["duration", r.randint(*TIMES[unit]), unit]
    if kind in ("person", "company", "place"):
        i = r.choice([i for i, n in NAMES.items() if n["kind"] == kind])
        return ["name", i, "listed" if NAMES[i]["listed"] else None]
    return [kind, {"number": lambda: r.randint(11, 98), "percent": lambda: r.choice(PERCENTS), "weekday": lambda: r.choice(DAYS),
                   "date": lambda: f"{r.randint(2, 28)}-{r.randint(1, 12)}", "time": lambda: r.randint(1, 10) * 60 + r.choice([0, 0, 15, 30, 30, 45]),
                   "day": lambda: r.choice(list(NEAR[lang])), "month": lambda: str(r.randint(1, 12)),
                   "code": lambda: "0" + "".join(str(r.randint(0, 9)) for _ in range(4))}[kind](), None]


def say(fact: list, lang: str, r: random.Random) -> tuple[str, str]:
    """The value in words, as people say it, and for Urdu the same words in Devanagari."""
    kind, v, unit = fact
    if kind == "name":
        return NAMES[v][lang], NAMES[v]["hi"] if lang == "ur" else ""
    if kind in ("amount", "number"):
        words, hindi = {"en": lambda: (english(v), ""), "ar": lambda: (arabic(v, r), ""), "ur": lambda: urdu(v, r)}[lang]()
        return (words, hindi) if kind == "number" else (f"{words} {COIN[lang][unit]}", f"{hindi} {COIN['hi'].get(unit, '')}" if hindi else "")
    if kind == "percent":
        return {"en": lambda: (f"{english(v)} percent", ""), "ar": lambda: (f"{arabic(v, r)} {r.choice(['بالمية', 'في المية'])}", ""), "ur": lambda: (f"{UR[v]} فیصد", f"{HI[v]} फ़ीसद")}[lang]()
    if kind == "duration":
        if lang == "en":
            return f"{english(v)} {unit}s", ""
        if lang == "ur":
            return f"{UR[v]} {LONG['ur'][unit]}", f"{HI[v]} {LONG['hi'][unit]}"
        one, two, many = LONG["ar"][unit]
        return two if v == 2 else f"{(AR[v] if unit != 'year' else AR_HOURS[v]) if v <= 10 else arabic(v, r)} {many if v <= 10 else one}", ""
    if kind == "day":
        v = {"kal": "tomorrow", "parson": "day after tomorrow"}.get(v, v) if lang == "en" else v
        return r.choice(NEAR[lang][v]), NEAR["hi"][v] if lang == "ur" else ""
    if kind == "month":                 # in the Gulf a month is often a number: "month nine"
        k = int(v)
        return f"شهر {AR[k]}" if lang == "ar" and r.random() < 0.4 else MONTHS[lang][k - 1], MONTHS["hi"][k - 1] if lang == "ur" else ""
    if kind == "weekday":
        k = DAYS.index(v)
        return WEEK[lang][k], WEEK["hi"][k] if lang == "ur" else ""
    if kind == "date":
        day, month = map(int, v.split("-"))
        if lang == "en":
            return r.choice([f"the {en_ordinal(day)} of {MONTHS['en'][month - 1]}", f"{MONTHS['en'][month - 1]} {en_ordinal(day)}"]), ""
        return (f"{UR[day]} {MONTHS['ur'][month - 1]}", f"{HI[day]} {MONTHS['hi'][month - 1]}") if lang == "ur" else (f"{arabic(day, r)} {MONTHS['ar'][month - 1]}", "")
    if kind == "time":
        h, part = divmod(v, 60)
        if lang == "en":
            return {0: f"{EN[h]} o'clock", 15: f"quarter past {EN[h]}", 30: f"half past {EN[h]}", 45: f"quarter to {EN[h + 1]}"}[part], ""
        if lang == "ar":
            return {0: AR_HOURS[h], 15: f"{AR_HOURS[h]} وربع", 30: f"{AR_HOURS[h]} ونص", 45: f"{AR_HOURS[h + 1]} إلا ربع"}[part], ""
        if part == 30 and h <= 2:
            return ("ڈیڑھ بجے", "डेढ़ बजे") if h == 1 else ("ڈھائی بجے", "ढाई बजे")
        if part == 15 and h == 1:
            return "سوا بجے", "सवा बजे"
        front, k = {0: ("", ""), 15: ("سوا ", "सवा "), 30: ("ساڑھے ", "साढ़े "), 45: ("پونے ", "पौने ")}[part], h + 1 if part == 45 else h
        return f"{front[0]}{UR[k]} بجے", f"{front[1]}{HI[k]} बजे"
    if kind == "code":
        return " ".join({"en": EN, "ar": AR, "ur": UR}[lang][int(d)] for d in v), " ".join(HI[int(d)] for d in v)
    raise ValueError(kind)


def written(fact: list, lang: str, r: random.Random) -> str:
    """The same value as speech engines write it down: mostly in digits, each time another way of writing."""
    kind, v, unit = fact
    if kind == "name":
        same = [x for x in (NAMES[v][lang], *NAMES[v]["more"]) if x.isascii() == (lang == "en")]
        return r.choice(same)
    own = lambda text: text.translate(OWN_DIGITS[lang])
    plain = lambda n: r.choice([f"{n:,}", str(n)]) if n < 1_000_000 else f"{n:,}"
    if kind == "amount":
        coin, k = COIN[lang][unit], v // 1000
        if lang == "en":
            ways = [f"{plain(v)} {coin}", f"{v:,} {coin}", *(f"{s}{'' if s in '$£' else ' '}{v:,}" for s in SIGN[unit])]
            return r.choice(ways + ([f"{v // 1_000_000} million {coin}"] if v % 1_000_000 == 0 else []) + ([f"{k}k {coin}"] if v % 1000 == 0 and k < 100 else []))
        if lang == "ar":
            ways = [f"{plain(v)} {coin}", f"{v:,} {coin}", own(str(v)) + f" {coin}", own(f"{v:,}".replace(",", "٬")) + f" {coin}"]
            thousand = f"{k} آلاف {coin}" if k <= 10 else f"{k} ألف {coin}"
            return r.choice(ways + ([thousand, own(thousand)] if v % 1000 == 0 and 3 <= k < 1000 else []))
        ways = [f"{plain(v)} {coin}", f"{v:,} {coin}", own(str(v)) + f" {coin}", own(f"{v:,}") + f" {coin}"]
        if v % 1000 == 0 and k < 100:
            ways += [f"{k} ہزار {coin}", own(str(k)) + f" ہزار {coin}"]
        if v % 1000 == 500 and 3 <= k < 100:
            ways += [f"ساڑھے {k} ہزار {coin}"]
        if v >= 100_000:
            ways += [f"{v / 100_000:g} لاکھ {coin}", f"{v // 100_000},{v % 100_000 // 1000:02},{v % 1000:03} {coin}"]
        return r.choice(ways)
    if kind == "number":
        return r.choice([str(v), str(v), own(str(v))])
    if kind == "percent":
        return r.choice({"en": [f"{v}%", f"{v}%", f"{v} percent", f"{v} per cent"], "ar": [f"{v}%", own(str(v)) + "٪", f"{v} بالمية", f"{v} في المية", f"{v} بالمئة", f"{v} في المئة"],
                         "ur": [f"{v}%", f"{v} فیصد", own(str(v)) + "٪", own(str(v)) + " فیصد"]}[lang])
    if kind == "duration":
        if lang == "ar":
            one, two, many = LONG["ar"][unit]
            return two if v == 2 else r.choice([str, lambda n: own(str(n))])(v) + f" {many if v <= 10 else one}"
        return f"{v} {unit}s" if lang == "en" else f"{r.choice([str(v), own(str(v))])} {LONG['ur'][unit]}"
    if kind == "date":
        day, month = map(int, v.split("-"))
        name = MONTHS[lang][month - 1]
        if lang != "en":
            return f"{r.choice([str(day), own(str(day))])} {name}"
        th = f"{day}{'th' if 10 < day < 20 else {1: 'st', 2: 'nd', 3: 'rd'}.get(day % 10, 'th')}"
        return r.choice([f"{name} {th}", f"{name} {day}", f"the {th} of {name}", f"{day} {name}", f"{th} {name}"])
    if kind == "time":
        h, part = divmod(v, 60)
        clock = f"{h}:{part:02}"
        if lang == "en":
            return r.choice([clock, clock, {0: f"{h} o'clock", 15: f"quarter past {h}", 30: f"half past {h}", 45: f"quarter to {h + 1}"}[part]])
        if lang == "ar":
            return r.choice([clock, own(clock), {0: str(h), 15: f"{h} وربع", 30: f"{h} ونص", 45: f"{h + 1} إلا ربع"}[part]])
        half = {0: f"{h} بجے", 15: f"سوا {h} بجے", 30: f"ساڑھے {h} بجے", 45: f"پونے {h + 1} بجے"}[part]
        return r.choice([f"{clock} بجے", own(clock) + " بجے", *([half] if h > 2 else [])])
    if kind == "code":
        return r.choice([v, v, " ".join(v), "-".join(v), own(v)])
    if kind == "month":
        return MONTHS[lang][int(v) - 1]
    return say(fact, lang, r)[0]


def swapped(n: int) -> list[int]:
    """The numbers people and engines hear in its place: fifteen and fifty."""
    return [n % 10 * 10] if 13 <= n <= 19 else [n // 10 + 10] if n % 10 == 0 and 30 <= n <= 90 else []


def other(fact: list, lang: str, r: random.Random) -> list:
    """A wrong value in its place, of the kind that costs money: fifty for fifteen, a nought more, another coin, the day after."""
    kind, v, unit = fact
    if kind == "name":
        i = r.choice([i for i, n in NAMES.items() if n["kind"] == NAMES[v]["kind"] and i != v])
        return [kind, i, "listed" if NAMES[i]["listed"] else None]
    if kind == "amount":
        size = 1000 if v % 1000 == 0 else 100 if v % 100 == 0 else 10
        ways = [[kind, n * size, unit] for n in swapped(v // size)] * 3 + [[kind, v * 10, unit], [kind, v + size, unit], [kind, v, r.choice([u for _, u, _ in MONEY[lang] if u != unit])]]
        return r.choice(ways + ([[kind, v // 10, unit]] if v % 100 == 0 else []))
    if kind in ("percent", "number"):
        return [kind, r.choice(swapped(v) * 3 + [v + 1, v + 10, v - 1]), None]
    if kind == "duration":
        return r.choice([[kind, v + 1, unit], [kind, v, r.choice([u for u in TIMES if u != unit])]])
    if kind == "weekday":
        return [kind, r.choice([d for d in DAYS if d != v]), None]
    if kind == "day":
        return [kind, r.choice([d for d in NEAR[lang] if d != v]), None]
    if kind == "month":
        return [kind, r.choice([m for m in map(str, range(1, 13)) if m != v]), None]
    if kind == "date":
        day, month = map(int, v.split("-"))
        return [kind, r.choice([f"{day + 1}-{month}", f"{day}-{month % 12 + 1}", *(f"{n}-{month}" for n in swapped(day) if n <= 28)]), None]
    if kind == "time":
        return [kind, r.choice([t for t in (v + 15, v + 30, v + 60, v - 15, v - 60) if 60 <= t < 660]), None]
    at = r.randrange(1, len(v))
    return [kind, v[:at] + str((int(v[at]) + r.randint(1, 9)) % 10) + v[at + 1:], None]


# ---------------------------------------------------------------- sentences
@dataclass
class Sentence:
    own: str                    # the frame in its own language
    hindi: str                  # the same in Devanagari, if it is Urdu
    english: str                # its translation
    lang: str
    facts: list                 # every fact in the order of the own text
    said_in: list               # and the language it is said in

    def text(self, how=say, column: str = "own", facts: list | None = None, lost: bool = False, r: random.Random | None = None, pieces: list | None = None) -> str:
        """One of its texts. facts: other values in their places. lost: without its "not". pieces: collects the words of every fact."""
        frame, r, left = getattr(self, column), r or random.Random(self.own + json.dumps(self.facts)), defaultdict(deque)
        for m, f, lang in zip(SLOT.finditer(self.own), facts or self.facts, self.said_in):
            left[m[2]].append((f, lang))

        def put(m) -> str:
            if not m[2]:
                if pieces is not None:
                    pieces.append(m[3])
                return m[3] if not (lost and m[5] == "not") else m[4] or ""
            fact, lang = left[m[2]].popleft()
            if column == "english":
                lang = "en"
            got = how(fact, lang, r)
            got = got if isinstance(got, str) else got[1] if column == "hindi" and lang != "en" else got[0]
            if pieces is not None:
                pieces.append(got)
            return got
        return re.sub(r"\s+", " ", SLOT.sub(put, frame)).replace(" .", ".").strip()


def frames(group: str, names: bool = False, since: int = 0, until: float = float("inf")) -> tuple[list, list]:
    """(own words, Devanagari, English) for the sentences with facts, and the ordinary ones. names: only the frames that hold a name.
    since: only the wording that is new since this round ("# round 4"); until: none that waits for a later one. The locked frames are always all of them."""
    parts, now, age, since = ([], []), 0, 0, 0 if group in LOCKED_GROUPS else since
    path = LOCKED / f"{group.removeprefix('locked-')}.txt" if group in LOCKED_GROUPS else HERE / f"frames/{group}.txt"
    for line in path.read_text(encoding="utf-8").splitlines():
        if line.startswith("# ordinary"):
            now, age = 1, 0
        elif mark := re.match(r"# round (\d+)", line):
            age = int(mark[1])
        elif line.strip() and not line.startswith("#") and since <= age <= until:
            own, *more = line.split(" | ")
            hindi = next((x for x in more if re.search("[\u0900-\u097f]", x)), "")
            parts[now].append((own.strip(), hindi.strip(), next((x.strip() for x in more if x is not hindi), "")))
    return ([f for f in parts[0] if re.search(r"\{(en:)?(name|company|place)", f[0])], parts[1]) if names else parts


def new(frame: tuple[str, str, str], lang: str, r: random.Random) -> Sentence:
    """{amount2}: a price in another coin than the one before it. When two such prices change places, no number is wrong and no coin is missing.
    {name2} and {place2}: another one than the one before it, for the same reason."""
    facts, said_in = [], []
    for m in SLOT.finditer(frame[0]):
        said_in.append(m[1] or lang)
        if m[2] == "amount2":
            one = next(f for f in reversed(facts) if f[0] == "amount")
            facts.append(next(f for f in iter(lambda: pick("amount", said_in[-1], r), None) if f[1] != one[1] and f[2] != one[2]))
        elif m[2] and (kind := {"name": "person", "company": "company", "place": "place"}.get(m[2].rstrip("2"))):
            facts.append(next(f for f in iter(lambda: pick(kind, said_in[-1], r), None) if f not in facts))
        elif m[2]:                          # "Thursday, no, sorry, Thursday" is no correction
            facts.append(next(f for f in iter(lambda: pick(m[2], said_in[-1], r), None) if f not in facts))
        else:
            facts.append([m[5], m[6] or "not", None])
    return Sentence(*frame, lang, facts, said_in)


def draw(group: str, n: int, r: random.Random, seen: set[str], names: bool = False, since: int = 0, until: float = float("inf")) -> list[Sentence]:
    """n new sentences with facts. Every frame comes once before one comes twice. A sentence that was there before never comes again: a frame
    without a value ("The price does not include tax.") gives one sentence and no more."""
    out, pool, idle = [], [], 0
    while len(out) < n:
        if not pool:
            pool = r.sample(every := frames(group, names, since, until)[0], len(every))
            idle += 1
            if idle > n + 1 or not every:
                raise SystemExit(f"{group}: the frames give no {n} new sentences")
        frame = pool.pop()
        for _ in range(50):
            s = new(frame, {**GROUPS, **LOCKED_GROUPS}[group], r)
            if (text := s.text()) not in seen:
                seen.add(text)
                out.append(s)
                break
    return out


def make(group: str, n: int, r: random.Random, seen: set[str], ordinary: float = 0.5, names: bool = False, since: int = 0, until: float = float("inf")) -> list[dict]:
    """n sentences with facts as rows for the bench, and beside them half as many ordinary ones. n = 0: every frame once."""
    lang, (every, plain) = {**GROUPS, **LOCKED_GROUPS}[group], frames(group, names, since, until)
    n = n or len(every)
    more = [Sentence(*frame, lang, [], []) for frame in r.sample(plain, min(len(plain), round(n * ordinary)))]
    mix = group.removeprefix("locked-")
    rows = []
    for s in draw(group, n, r, seen, names, since, until) + more:
        words: list[str] = []               # the words of every fact, in the order of the facts
        rows.append({"lang": s.lang, "talk": group, "names": True, "text": s.text(pieces=words), "facts": s.facts, "words": words, **({"hindi": s.text(column="hindi")} if s.hindi else {}),
                     **({"english": s.text(column="english")} if s.english else {}), **({"mix": mix.replace("-", "+")} if "-" in mix else {})})
    r.shuffle(rows)
    return rows


def write(number: int, each: int, folder: Path, names: bool = False, since: int = 0) -> Path:
    folder.mkdir(parents=True, exist_ok=True)
    out, r = folder / f"{number:03}.jsonl", random.Random(f"round {number}")
    seen = {json.loads(line)["text"] for p in folder.glob("[0-9]*.jsonl") if p.stem < out.stem for line in p.read_text(encoding="utf-8").splitlines()}
    rows = [{"id": f"N{number:03}-{group}-{k:03}", "set": f"round-{number:03}", **row} for group in (*GROUPS, *LOCKED_GROUPS)
            for k, row in enumerate(make(group, each if group in GROUPS else 0, r, seen, 0.2 if names else 0.5, names, since, number), 1)]
    out.write_text("".join(json.dumps(row, ensure_ascii=False) + "\n" for row in rows), encoding="utf-8")
    return out


if __name__ == "__main__":
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("number", type=int, nargs="?")
    ap.add_argument("--each", type=int, default=24)
    ap.add_argument("--names", action="store_true", help="only sentences that hold a name")
    ap.add_argument("--since", type=int, default=0, metavar="ROUND", help="only wording that is new since this round")
    ap.add_argument("--show", nargs=2, metavar=("GROUP", "N"))
    a = ap.parse_args()
    if a.show:
        for s in draw(a.show[0], int(a.show[1]), random.Random(), set(), a.names, a.since):
            print("\n".join(x for x in (s.text(), s.text(column="hindi") if s.hindi else "", s.text(written, r=random.Random()), s.text(column="english") if s.english else "", json.dumps(s.facts, ensure_ascii=False), "") if x) + "\n")
    elif a.number is None:
        sys.exit("which round? python3 new_sentences.py 1")
    else:
        from common import WORK
        p = write(a.number, a.each, WORK / "rounds", a.names, a.since)
        print(f"{p}: {sum(1 for _ in open(p, encoding='utf-8'))} sentences")
