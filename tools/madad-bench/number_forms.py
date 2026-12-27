"""Every way to say a number, played with perfect ears: both ears wrote exactly what was said. No engine, no sound, no cost.

    python3 number_forms.py write <dump>          makes data/number_forms.json for the relay and the server, with the answers of this reader
    python3 number_forms.py play <dump> [page.md] plays it through the reader (<dump>: cargo build --release --example dump) and prints the page
    python3 number_forms.py show <dump> <form> [answer]     the lines of one form, for example: show dump en.time.words wrong

The table holds forms and no sentences. A form is one way to say one kind of number in one kind of talk; its values are made here, so the
right answer is known because this file made the number. The words for the numbers stand here once more by hand, on purpose: a mistake in the
lists of the reader shows. Arabic and Urdu are not yet checked by native speakers: this list goes to them first.

What a line can give:
  right     every number that was said is there and clear, and nothing else
  asks      something is not clear: a red line or a question, no wrong number is sure
  nothing   a number that was said is not there, or without its kind (11 for eleven o'clock), and nothing wrong is sure
  lost      one of the numbers is clear and another one is gone without a mark
  WRONG     a number that nobody said is clear: wrong and sure. The one that must go
"""
from __future__ import annotations

import json
import subprocess
import sys
from collections import Counter, OrderedDict
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
PLACES = [ROOT / "services/madad-core/data/number_forms.json", ROOT / "web/resources/madad/data/number_forms.json"]
ANSWERS = ("right", "asks", "nothing", "lost", "wrong")

# ---------------------------------------------------------------- the words
EN = "zero one two three four five six seven eight nine ten eleven twelve thirteen fourteen fifteen sixteen seventeen eighteen nineteen".split()
EN_TENS = "x ten twenty thirty forty fifty sixty seventy eighty ninety".split()
EN_TH = {1: "first", 2: "second", 3: "third", 4: "fourth", 5: "fifth", 6: "sixth", 7: "seventh", 8: "eighth", 9: "ninth", 10: "tenth", 11: "eleventh", 12: "twelfth",
         13: "thirteenth", 14: "fourteenth", 15: "fifteenth", 16: "sixteenth", 17: "seventeenth", 18: "eighteenth", 19: "nineteenth", 20: "twentieth", 30: "thirtieth"}
# English numbers as the engines write them in Urdu and in Arabic letters
UR_EN = ("زیرو ون ٹو تھری فور فائیو سکس سیون ایٹ نائن ٹین الیون ٹویلو تھرٹین فورٹین ففٹین سکسٹین سیونٹین ایٹین نائنٹین".split(), "x ٹین ٹوینٹی تھرٹی فورٹی ففٹی سکسٹی سیونٹی ایٹی نائنٹی".split(), "ہنڈرڈ", "تھاؤزنڈ")
AR_EN = ("زيرو ون تو ثري فور فايف سكس سفن ايت ناين تن اليفن تولف ثيرتين فورتين فيفتين سكستين سفنتين ايتين ناينتين".split(), "x تن توينتي ثيرتي فورتي فيفتي سكستي سفنتي ايتي ناينتي".split(), "هندرد", "ثاوزند")

UR = ("صفر ایک دو تین چار پانچ چھ سات آٹھ نو دس گیارہ بارہ تیرہ چودہ پندرہ سولہ سترہ اٹھارہ انیس بیس اکیس بائیس تیئیس چوبیس پچیس چھبیس ستائیس اٹھائیس انتیس تیس اکتیس بتیس "
      "تینتیس چونتیس پینتیس چھتیس سینتیس اڑتیس انتالیس چالیس اکتالیس بیالیس تینتالیس چوالیس پینتالیس چھیالیس سینتالیس اڑتالیس انچاس پچاس اکیاون باون ترپن چون پچپن چھپن ستاون اٹھاون انسٹھ "
      "ساٹھ اکسٹھ باسٹھ تریسٹھ چونسٹھ پینسٹھ چھیاسٹھ سڑسٹھ اڑسٹھ انہتر ستر اکہتر بہتر تہتر چوہتر پچہتر چھہتر ستتر اٹھہتر اناسی اسی اکیاسی بیاسی تراسی چوراسی پچاسی چھیاسی ستاسی اٹھاسی نواسی "
      "نوے اکانوے بانوے ترانوے چورانوے پچانوے چھیانوے ستانوے اٹھانوے ننانوے").split()
URL = ("sifar ek do teen char panch chay saat aath nau das gyara bara tera chauda pandra sola satra athara unnis bees ikkis bais teis chaubis pachees chabbis sattais athais untees tees "
       "ikattis battis taintees chauntis paintees chattis saintees artees untalis chalis iktalis bayalis tetalis chawalis paintalis chiyalis saintalis artalis unchas pachas ikyawan bawan "
       "tirpan chawan pachpan chappan sattawan athawan unsath saath iksath basath tirsath chausath painsath chiyasath sarsath arsath unhattar sattar ikhattar bahattar tihattar chauhattar "
       "pachattar chihattar satattar athattar unasi assi ikyasi bayasi tirasi chaurasi pachasi chiyasi satasi athasi nawasi nabbe ikanve banve tiranve chauranve pachanve chiyanve sattanve "
       "athanve ninyanve").split()

AR_ONE = "صفر واحد اثنين ثلاثة أربعة خمسة ستة سبعة ثمانية تسعة عشرة".split()          # counted alone, and before what is masculine
AR_HOUR = "x وحدة ثنتين ثلاث أربع خمس ست سبع ثمان تسع عشر احدعش اثنعش".split()          # as the Gulf says an hour, and before what is feminine
AR_TEEN = "احدعش اثنعش ثلاثطعش اربعطعش خمستعش ستعش سبعتعش ثمنتعش تسعتعش".split()       # 11 to 19 in the Gulf
AR_TEEN_BOOK = ["أحد عشر", "اثنا عشر", "ثلاثة عشر", "أربعة عشر", "خمسة عشر", "ستة عشر", "سبعة عشر", "ثمانية عشر", "تسعة عشر"]
AR_TENS = "x عشرة عشرين ثلاثين أربعين خمسين ستين سبعين ثمانين تسعين".split()
AR_100 = "x مية ميتين ثلاثمية أربعمية خمسمية ستمية سبعمية ثمانمية تسعمية".split()
AR_100_BOOK = "x مئة مئتين ثلاثمئة أربعمئة خمسمئة ستمئة سبعمئة ثمانمئة تسعمئة".split()
AR_TH = "x الأول الثاني الثالث الرابع الخامس السادس السابع الثامن التاسع العاشر".split()

MONTH = {"en": "x January February March April May June July August September October November December".split(),
         "ar": "x يناير فبراير مارس أبريل مايو يونيو يوليو أغسطس سبتمبر أكتوبر نوفمبر ديسمبر".split(),
         "ur": "x جنوری فروری مارچ اپریل مئی جون جولائی اگست ستمبر اکتوبر نومبر دسمبر".split(),
         "ur-Latn": "x January February March April May June July August September October November December".split()}


def below_100(n: int, ones: list, tens: list, link: str = " ") -> str:
    return ones[n] if n < 20 else tens[n // 10] + (link + ones[n % 10] if n % 10 else "")


def english(n: int, words=None, and_: str = "") -> str:
    """nine thousand five hundred and twenty. `and_`: the word behind a hundred, " and"."""
    ones, tens, hundred, thousand = words or (EN, EN_TENS, "hundred", "thousand")
    if n >= 1_000_000 and not words:
        return english(n // 1_000_000) + " million" + (" " + english(n % 1_000_000, None, and_) if n % 1_000_000 else "")
    if n >= 1000:
        rest = n % 1000
        return english(n // 1000, words, and_) + f" {thousand}" + ((and_ if 0 < rest < 100 else "") + " " + english(rest, words, and_) if rest else "")
    if n >= 100:
        return f"{ones[n // 100]} {hundred}" + (f"{and_} " + below_100(n % 100, ones, tens) if n % 100 else "")
    return below_100(n, ones, tens)


def urdu(n: int, words=None) -> str:
    """ایک لاکھ پچیس ہزار پانچ سو دس"""
    w, names = (words, ["crore", "lakh", "hazar", "sau"]) if words else (UR, ["کروڑ", "لاکھ", "ہزار", "سو"])
    out = []
    for size, name in zip((10_000_000, 100_000, 1000, 100), names):
        if n >= size:
            out += [w[n // size], name]
            n %= size
    return " ".join(out + ([w[n]] if n or not out else []))


def arabic(n: int, book: bool = False, hour: bool = False) -> str:
    """خمسة آلاف وثلاثمية وخمسة وعشرين; `book`: as it is written, `hour`: the short form, before what is feminine."""
    teens, hundreds = (AR_TEEN_BOOK, AR_100_BOOK) if book else (AR_TEEN, AR_100)
    if n >= 1_000_000:
        m = n // 1_000_000
        head = "مليون" if m == 1 else "مليونين" if m == 2 else arabic(m, book) + (" ملايين" if m <= 10 else " مليون")
        return head + (" و" + arabic(n % 1_000_000, book) if n % 1_000_000 else "")
    if n >= 1000:
        k = n // 1000
        head = "ألف" if k == 1 else "ألفين" if k == 2 else arabic(k, book) + (" آلاف" if k <= 10 else " ألف")
        return head + (" و" + arabic(n % 1000, book) if n % 1000 else "")
    if n >= 100:
        return hundreds[n // 100] + (" و" + arabic(n % 100, book) if n % 100 else "")
    if n <= 10:
        return (AR_HOUR if hour else AR_ONE)[n]
    if n < 20:
        return teens[n - 11]
    return (AR_ONE[n % 10] + " و" if n % 10 else "") + AR_TENS[n // 10]


def commas(n) -> str:
    return f"{n:,}"


def lakh_commas(n: int) -> str:
    """1,50,000 as people in Pakistan write it."""
    head, tail = str(n)[:-3], str(n)[-3:]
    parts = []
    while len(head) > 2:
        parts.insert(0, head[-2:])
        head = head[:-2]
    return ",".join(([head] if head else []) + parts + [tail])


def other_digits(text: str, lang: str) -> str:
    return text.translate(str.maketrans("0123456789", "٠١٢٣٤٥٦٧٨٩" if lang == "ar" else "۰۱۲۳۴۵۶۷۸۹"))


# ---------------------------------------------------------------- the frames: {} is the place of the form
# Behind the text: the facts that the frame has of its own, before and behind the form. Every other word of a frame is no number.
FRAMES = {
    "en": {
        "price": [["The price is {}."], ["We can pay {} for it"], ["They want {}, and that is too much"], ["{} is fine for us"]],
        "count": [["We need {} for the shop."], ["They sent {}, and that is enough"]],
        "percent": [["The discount is {}."], ["We take {} off the price"]],
        "time_at": [["The meeting is at {}."], ["Can you come at {} please"], ["We open at {} on Monday", [], [["weekday", "monday", None]]]],
        "time": [["{} is fine for me"], ["The driver comes {} on Tuesday", [], [["weekday", "tuesday", None]]], ["Same time, {}"]],
        "date": [["We deliver on {}."], ["The last day is {}, and then we close"]],
        "length": [["It takes {}."], ["We need {} for the work"], ["{} is too long for us"]],
        "code": [["The code is {}."], ["My number is {}, please call me"]],
        "pay": [["We pay {}."], ["{}, that is our offer"]],
        "alone": [["{}"], ["Okay, {}."]],
    },
    "ar": {
        "price": [["السعر {}."], ["ندفع {} لهم"], ["يطلبون {}، وهذا كثير"], ["{} زين لنا"]],
        "count": [["نحتاج {} للمحل."], ["أرسلوا {}، وهذا يكفي"]],
        "percent": [["الخصم {}."], ["نعطيك خصم {} على السعر"]],
        "time_at": [["الاجتماع الساعة {}."], ["تعال الساعة {} لو سمحت"], ["نفتح الساعة {} يوم الاثنين", [], [["weekday", "monday", None]]]],
        "time": [["{} زين لي"], ["السواق يجي {} يوم الثلاثاء", [], [["weekday", "tuesday", None]]], ["نفس الوقت، {}"]],
        "date": [["نسلم {}."], ["آخر يوم {}، وبعدها نسكر"]],
        "length": [["الشغل ياخذ {}."], ["نحتاج {} للشغل"], ["{} طويل علينا"]],
        "code": [["الكود {}."], ["رقمي {}، كلمني"]],
        "pay": [["ندفع {}."], ["{}، هذا عرضنا"]],
        "alone": [["{}"], ["طيب، {}."]],
    },
    "ur": {
        "price": [["قیمت {} ہے۔"], ["ہم {} دیں گے"], ["وہ {} مانگ رہے ہیں، یہ زیادہ ہے"], ["{} ٹھیک ہے"]],
        "count": [["ہمیں {} چاہیے۔"], ["انہوں نے {} بھیجے، یہ کافی ہیں"]],
        "percent": [["ڈسکاؤنٹ {} ہے۔"], ["ہم قیمت پر {} کم کریں گے"]],
        "time_at": [["میٹنگ {} ہے۔"], ["آپ {} آ جائیں"], ["ہم پیر کو {} کھولتے ہیں", [["weekday", "monday", None]], []]],
        "time": [["{} میرے لیے ٹھیک ہے"], ["ڈرائیور منگل کو {} آئے گا", [["weekday", "tuesday", None]], []], ["وہی وقت، {}"]],
        "date": [["ہم {} کو دیں گے۔"], ["آخری دن {} ہے، پھر بند"]],
        "length": [["کام میں {} لگیں گے۔"], ["ہمیں {} چاہیے"], ["{} بہت زیادہ ہے"]],
        "code": [["کوڈ {} ہے۔"], ["میرا نمبر {} ہے، کال کریں"]],
        "pay": [["ہم {} دیں گے۔"], ["{}، یہ ہماری آفر ہے"]],
        "alone": [["{}"], ["ٹھیک ہے، {}۔"]],
    },
    "ur-Latn": {
        "price": [["qeemat {} hai."], ["hum {} denge"], ["woh {} maang rahe hain, yeh zyada hai"], ["{} theek hai"]],
        "count": [["humein {} chahiye."], ["unhon ne {} bheje, yeh kafi hain"]],
        "percent": [["discount {} hai."], ["hum qeemat par {} kam karenge"]],
        "time_at": [["meeting {} hai."], ["aap {} aa jayein"], ["hum Monday ko {} kholte hain", [["weekday", "monday", None]], []]],
        "time": [["{} mere liye theek hai"], ["driver Tuesday ko {} aayega", [["weekday", "tuesday", None]], []], ["wohi waqt, {}"]],
        "date": [["hum {} ko denge."], ["akhri din {} hai, phir band"]],
        "length": [["kaam mein {} lagenge."], ["humein {} chahiye"], ["{} bohat zyada hai"]],
        "code": [["code {} hai."], ["mera number {} hai, call karein"]],
        "pay": [["hum {} denge."], ["{}, yeh hamari offer hai"]],
        "alone": [["{}"], ["theek hai, {}."]],
    },
}
# Other everyday sentences for the same forms. The rules were made with those above, and in these ones "seven thirty works for me" was still 730.
MORE = {
    "en": {
        "price": [["She offered {} and left"], ["{} works for us"], ["We agreed on {} with Omar"], ["He still owes me {}"], ["Could you do {} instead?"], ["{}? That is too high"]],
        "count": [["There are {} in the van."], ["Please bring {} with you"], ["{} are missing"], ["{} came back broken"]],
        "percent": [["They keep {} of the profit"], ["Sales went up by {} again"], ["{} sounds fair"]],
        "time_at": [["I will be there at {} sharp"], ["At {} we start"], ["Call me at {} if you can"]],
        "time": [["{} works for me"], ["{} sounds good"], ["Let us say {} then"], ["How about {}?"], ["{} suits everybody"]],
        "date": [["We move in on {}"], ["On {} we close the shop"], ["The contract ends on {} for good"]],
        "length": [["It lasted {} in total"], ["After {} it was done"], ["He worked {} without a break", [], [["not", "not", None]]]],
        "code": [["Type {} and press enter"], ["Write down {} for me"]],
        "pay": [["They pay {} as agreed"], ["So it is {} then"]],
        "alone": [["Right, {} then"], ["{}?"]],
    },
    "ar": {
        "price": [["يبي {} زيادة"], ["وصلني {} منهم"], ["{} مناسب لي"], ["دفعوا {} للمعلم"], ["{}؟ هذا غالي"], ["باقي له {} عندي"]],
        "count": [["عندنا {} في المخزن"], ["جيب {} معك"], ["وصل {} مكسورة"]],
        "percent": [["ياخذون {} من الربح"], ["الضريبة {} عندنا"]],
        "time_at": [["بكون عندك الساعة {} بالضبط"], ["الساعة {} نبدأ الشغل"], ["اتصل فيني الساعة {} ضروري"]],
        "time": [["{} يناسبني"], ["خلينا نقول {} إذن"], ["شرايك {}؟"]],
        "date": [["ننتقل {} إن شاء الله"], ["{} نسكر المحل"], ["العقد ينتهي {} خلاص"]],
        "length": [["انتظرت {} برا"], ["بعد {} خلصنا"], ["اشتغل {} بدون راحة", [], [["not", "not", None]]]],
        "code": [["اكتب {} واضغط"], ["سجل عندك {} لو تكرمت"]],
        "pay": [["اتفقنا ندفع {} خلاص"], ["يعني {} مثل ما قلنا"]],
        "alone": [["يعني {} بس"], ["{}؟"]],
    },
    "ur": {
        "price": [["انہوں نے {} مانگے تھے"], ["میں نے {} دے دیے"], ["عمر کو {} چاہیے"], ["{}؟ یہ مہنگا ہے"], ["{} بہت ہیں"]],
        "count": [["گودام میں {} پڑے ہیں"], ["{} لے آئیں"], ["{} کم ہیں"]],
        "percent": [["وہ منافع کا {} لیتے ہیں"], ["ٹیکس {} لگے گا"]],
        "time_at": [["میں {} پہنچ جاؤں گا"], ["دکان {} بند ہوتی ہے"], ["{} شروع کریں گے"]],
        "time": [["{} چلے گا"], ["چلیں {} رکھتے ہیں"], ["{} کیسا رہے گا؟"]],
        "date": [["ہم {} کو منتقل ہوں گے"], ["{} کو دکان بند ہے"], ["معاہدہ {} کو ختم ہوگا"]],
        "length": [["میں نے {} انتظار کیا"], ["{} گزر گئے"], ["وہ {} کام کرتا رہا"]],
        "code": [["{} لکھ کر بھیجیں"], ["یہ {} نوٹ کر لیں"]],
        "pay": [["طے ہوا کہ ہم {} دیں گے"]],
        "alone": [["یعنی {}"], ["{}؟"]],
    },
    "ur-Latn": {
        "price": [["unhon ne {} maange the"], ["main ne {} de diye"], ["Omar ko {} chahiye"], ["{}? yeh mehnga hai"], ["{} bohat hain"]],
        "count": [["godaam mein {} pade hain"], ["{} le aayein"], ["{} kam hain"]],
        "percent": [["woh munafe ka {} lete hain"], ["tax {} lagega"]],
        "time_at": [["main {} pohanch jaunga"], ["dukaan {} band hoti hai"], ["{} shuru karenge"]],
        "time": [["{} chalega"], ["chalein {} rakhte hain"], ["{} kaisa rahega?"]],
        "date": [["hum {} ko shift honge"], ["{} ko dukaan band hai"], ["muahida {} ko khatam hoga"]],
        "length": [["main ne {} intezar kiya"], ["{} guzar gaye"], ["woh {} kaam karta raha"]],
        "code": [["{} likh kar bhejein"], ["yeh {} note kar lein"]],
        "pay": [["tay hua ke hum {} denge"]],
        "alone": [["yani {}"], ["{}?"]],
    },
}
for _lang, _kinds in MORE.items():
    for _kind, _frames in _kinds.items():
        FRAMES[_lang][_kind] += _frames

TALKS = OrderedDict([("en", "en"), ("ar", "ar"), ("ur", "ur"), ("ur-Latn", "ur-Latn"), ("ar-en", "ar"), ("ur-en", "ur")])     # kind of talk -> the language an engine is told
TALK_NAMES = {"en": "English", "ar": "Arabic", "ur": "Urdu", "ur-Latn": "Urdu in Latin letters", "ar-en": "Arabic with English", "ur-en": "Urdu with English"}

FORMS: list[dict] = []


def form(talk: str, kind: str, written: str, frame: str, said) -> None:
    """`said`: (words, facts) or (words, kind, value, unit). The name of the form is talk.kind.written."""
    rows = [[x[0], x[1]] if len(x) == 2 else [x[0], [[x[1], tidy(x[2]) if not isinstance(x[2], str) else x[2], x[3]]]] for x in said]
    name = f"{talk}.{kind}.{written}"
    assert name not in {f["id"] for f in FORMS}, name
    rows = [r for n, r in enumerate(rows) if r not in rows[:n]]
    assert len({r[0] for r in rows}) == len(rows), (name, [t for t, n in Counter(r[0] for r in rows).items() if n > 1])
    FORMS.append({"id": name, "talk": talk, "lang": TALKS[talk], "frame": frame, "said": rows})


def tidy(v):
    v = round(v, 4)
    return int(v) if v == int(v) else v


def coin(talk: str, n) -> tuple[str, str]:
    """The word for the money behind n, and what the reader calls it."""
    if talk == "ar":
        return ("دراهم" if n == int(n) and 3 <= n % 100 <= 10 else "درهم"), "dirham"
    if talk == "ur":
        return "روپے", "rupee"
    if talk == "ur-Latn":
        return "rupay", "rupee"
    return ("dirham" if n == 1 else "dirhams", "dirham") if talk == "ar-en" else ("rupees", "rupee") if talk == "ur-en" else ("dollar" if n == 1 else "dollars", "dollar")


def money(talk: str, values, words) -> list:
    out = []
    for n in values:
        name, unit = coin(talk, n)
        out.append((f"{words(n)} {name}", "amount", n, unit))
    return out


HUNDREDS = [100, 200, 300, 500, 700, 800, 900]
HUNDREDS_MORE = [101, 105, 110, 112, 115, 120, 125, 150, 155, 170, 199, 205, 250, 275, 312, 330, 350, 415, 450, 480, 550, 560, 612, 650, 707, 750, 777, 850, 880, 890, 915, 950, 999]
THOUSANDS = [1000, 2000, 3000, 5000, 7000, 8000, 9000, 10000, 11000, 12000, 15000, 16000, 17000, 18000, 20000, 25000, 33000, 48000, 50000, 60000, 70000, 80000, 90000, 99000, 100000, 150000, 250000, 700000]
THOUSANDS_MORE = [1100, 1200, 1500, 2500, 2050, 3750, 4500, 5250, 6050, 7500, 8800, 9999, 12500, 15600, 18250, 25500, 47300, 60150, 125000, 250500]
LAKHS = [100_000, 200_000, 300_000, 500_000, 900_000, 1_000_000, 1_200_000, 2_500_000, 7_000_000]
LAKHS_MORE = [125_000, 150_000, 175_000, 250_000, 350_000, 470_000, 750_000, 1_250_000, 1_525_000, 2_575_000]
HOURS = range(1, 13)

# ================================================================ English, alone and inside an Arabic or Urdu sentence
for talk in ("en", "ar-en", "ur-en"):
    own = TALKS[talk]
    c = lambda n, talk=talk: coin(talk, n)[0]
    unit = coin(talk, 2)[1]
    pct = "percent"

    form(talk, "ones and tens", "words", "price", money(talk, range(1, 100), english))
    form(talk, "ones and tens", "hyphen", "price", money(talk, [n for n in range(21, 100) if n % 10], lambda n: english(n).replace(" ", "-")))
    form(talk, "ones and tens", "digits", "price", money(talk, range(1, 100), str))
    form(talk, "hundreds", "words", "price", money(talk, HUNDREDS + HUNDREDS_MORE, english))
    form(talk, "hundreds", "words with and", "price", money(talk, HUNDREDS_MORE, lambda n: english(n, None, " and")))
    form(talk, "hundreds", "digits", "price", money(talk, HUNDREDS + HUNDREDS_MORE, str))
    form(talk, "hundreds", "digit and hundred", "price", money(talk, HUNDREDS, lambda n: f"{n // 100} hundred"))
    form(talk, "hundreds", "digit hundred rest", "price", money(talk, [120, 150, 250, 350, 450, 550, 750, 850], lambda n: f"{n // 100} hundred {n % 100}"))
    form(talk, "hundreds", "digit hundred and rest", "price", money(talk, [120, 150, 250, 350, 450, 550, 750, 850], lambda n: f"{n // 100} hundred and {n % 100}"))
    short = [n for a in range(1, 10) for n in (a * 100 + 20, a * 100 + 50, a * 100 + 80)] + [115, 215, 325, 345, 599, 675, 999, 995, 145]
    form(talk, "hundreds", "without hundred", "price", money(talk, short, lambda n: f"{EN[n // 100]} {english(n % 100)}"))
    form(talk, "hundreds", "without hundred, hyphen", "price", money(talk, [n for n in short if n % 10 == 0], lambda n: f"{EN[n // 100]}-{english(n % 100)}"))
    form(talk, "hundreds", "digit and word", "price", money(talk, [120, 150, 250, 350, 450, 550, 750, 850, 950], lambda n: f"{n // 100} {english(n % 100)}"))
    form(talk, "thousands", "hundreds of a thousand", "price", money(talk, [1100, 1200, 1300, 1500, 1800, 2200, 2500, 3500, 4500, 7500], lambda n: f"{english(n // 100)} hundred"))
    form(talk, "thousands", "hundreds of a thousand, digits", "price", money(talk, [1100, 1200, 1500, 1800, 2500], lambda n: f"{n // 100} hundred"))
    form(talk, "thousands", "hundreds of a thousand and rest", "price", money(talk, [1150, 1250, 1175, 2150, 3520], lambda n: f"{english(n // 100)} hundred {english(n % 100)}") + money(talk, [1150, 1250, 2150], lambda n: f"{english(n // 100)} hundred and {english(n % 100)}"))
    form(talk, "thousands", "two and two", "price", money(talk, [1120, 1150, 1250, 1350, 1550, 1599, 1699, 1750, 1850, 1950, 2250, 2450, 2550], lambda n: f"{english(n // 100)} {english(n % 100)}"))
    form(talk, "thousands", "words", "price", money(talk, THOUSANDS + THOUSANDS_MORE, english))
    form(talk, "thousands", "words with and", "price", money(talk, THOUSANDS_MORE, lambda n: english(n, None, " and")))
    form(talk, "thousands", "a thousand", "price", [(f"a thousand {c(2)}", "amount", 1000, unit), (f"a hundred {c(2)}", "amount", 100, unit), (f"a hundred and fifty {c(2)}", "amount", 150, unit), (f"a thousand and fifty {c(2)}", "amount", 1050, unit), (f"a hundred thousand {c(2)}", "amount", 100000, unit)])
    form(talk, "thousands", "digits", "price", money(talk, THOUSANDS + THOUSANDS_MORE, commas))
    form(talk, "thousands", "digits without comma", "price", money(talk, THOUSANDS + THOUSANDS_MORE, str))
    form(talk, "thousands", "digits and thousand", "price", money(talk, THOUSANDS, lambda n: f"{n // 1000} thousand"))
    form(talk, "thousands", "digits thousand digits", "price", money(talk, [n for n in THOUSANDS_MORE if n % 1000 >= 100], lambda n: f"{n // 1000} thousand {n % 1000}"))
    form(talk, "thousands", "digits thousand and digits", "price", money(talk, [n for n in THOUSANDS_MORE if n % 1000 >= 100], lambda n: f"{n // 1000} thousand and {n % 1000}"))
    form(talk, "thousands", "K", "price", money(talk, [n for n in THOUSANDS if n < 100000], lambda n: f"{n // 1000}K"))
    form(talk, "thousands", "point and thousand", "price", money(talk, [1500, 2500, 3500, 7500, 12500], lambda n: f"{n / 1000} thousand"))
    form(talk, "lakh and million", "lakh words", "price", money(talk, [n for n in LAKHS if n <= 7_000_000], lambda n: f"{english(n // 100000)} lakh"))
    form(talk, "lakh and million", "lakh digits", "price", money(talk, LAKHS, lambda n: f"{n // 100000} lakh"))
    form(talk, "lakh and million", "lakh point", "price", money(talk, [150_000, 250_000, 350_000, 750_000, 1_250_000], lambda n: f"{tidy(n / 100000)} lakh"))
    form(talk, "lakh and million", "lakh and thousand", "price", money(talk, LAKHS_MORE, lambda n: f"{english(n // 100000)} lakh {english(n % 100000)}"))
    form(talk, "lakh and million", "lakh commas", "price", money(talk, LAKHS + LAKHS_MORE, lakh_commas))
    form(talk, "lakh and million", "million words", "price", money(talk, [1_000_000, 2_000_000, 5_000_000, 12_000_000, 1_250_000, 2_500_000], english))
    form(talk, "lakh and million", "million digits", "price", money(talk, [1_000_000, 2_000_000, 1_500_000, 2_500_000, 12_000_000], lambda n: f"{tidy(n / 1e6)} million"))
    big = [("half a million", 500_000), ("a quarter of a million", 250_000), ("three quarters of a million", 750_000), ("one and a half million", 1_500_000), ("two and a half million", 2_500_000),
           ("a million and a half", 1_500_000), ("two million and a half", 2_500_000), ("one and a half thousand", 1500), ("two and a half thousand", 2500), ("half a thousand", 500), ("one and a half lakh", 150_000), ("two and a half lakh", 250_000),
           ("a lakh and a half", 150_000), ("half a lakh", 50_000)]
    form(talk, "and a half", "of a thousand", "price", [(f"{w} {c(2)}", "amount", v, unit) for w, v in big])
    halves = [1, 2, 3, 5, 6, 7, 8, 9, 10, 12, 15, 20, 25]
    parts = [("and a half", .5), ("and a quarter", .25)]
    form(talk, "and a half", "before the coin", "price", [(f"{english(n)} {w} {c(2)}", "amount", n + v, unit) for n in halves for w, v in parts])
    form(talk, "and a half", "before the coin, digits", "price", [(f"{n} {w} {c(2)}", "amount", n + v, unit) for n in halves for w, v in parts])
    form(talk, "and a half", "before the coin, no a", "price", [(f"{english(n)} and half {c(2)}", "amount", n + .5, unit) for n in halves])
    form(talk, "and a half", "behind the coin", "price", [(f"{english(n)} {c(n)} {w}", "amount", n + v, unit) for n in halves for w, v in parts])
    form(talk, "and a half", "behind the coin, digits", "price", [(f"{n} {c(n)} {w}", "amount", n + v, unit) for n in halves for w, v in parts])
    form(talk, "and a half", "behind the coin, no a", "price", [(f"{english(n)} {c(n)} and half", "amount", n + .5, unit) for n in halves[1:]])
    form(talk, "and a half", "behind a coin", "price", [(f"a {c(1).rstrip('s')} {w}", "amount", 1 + v, unit) for w, v in parts])
    form(talk, "and a half", "three quarters", "price", [(f"{english(n)} and three quarters {c(2)}", "amount", n + .75, unit) for n in (2, 5, 8)])
    form(talk, "and a half", "no coin", "price", [(f"{english(n)} {w}", "number", n + v, None) for n in halves for w, v in parts])
    form(talk, "and a half", "half a coin", "price", [(f"half a {c(1).rstrip('s')}", "amount", .5, unit), (f"a quarter {c(1).rstrip('s')}", "amount", .25, unit), (f"a quarter of a {c(1).rstrip('s')}", "amount", .25, unit), (f"three quarters of a {c(1).rstrip('s')}", "amount", .75, unit)])
    decimals = [1.5, 2.5, 3.75, 5.5, 8.5, 12.5, 2.25, 0.5, 10.75, 99.99]
    form(talk, "point", "digits", "price", money(talk, decimals, str))
    form(talk, "point", "words", "price", money(talk, decimals, lambda n: f"{english(int(n))} point {' '.join(EN[int(d)] for d in str(n).split('.')[1])}"))
    form(talk, "point", "words, two digits as one", "price", money(talk, [3.75, 10.25, 12.5, 99.99, 8.15], lambda n: f"{english(int(n))} point {english(round(n * 100) % 100)}"))
    form(talk, "point", "a fraction sign", "price", [(f"{w} {c(2)}", "amount", v, unit) for w, v in (("5½", 5.5), ("5 1/2", 5.5), ("8 1/2", 8.5), ("2¼", 2.25))])
    form(talk, "point", "digits and point", "price", money(talk, decimals, lambda n: f"{int(n)} point {str(n).split('.')[1]}"))
    form(talk, "point", "no coin", "price", [(str(n), "number", n, None) for n in decimals])
    form(talk, "no coin", "words", "price", [(english(n), "number", n, None) for n in [15, 40, 99, 150, 500, 850, 1500, 2500, 7000, 12500, 90000]])
    form(talk, "no coin", "digits", "price", [(commas(n), "number", n, None) for n in [15, 40, 99, 150, 500, 850, 1500, 2500, 7000, 12500, 90000]])
    form(talk, "no coin", "without hundred", "price", [(f"{EN[n // 100]} {english(n % 100)}", "number", n, None) for n in short if n % 100 >= 60 or n % 10 == 0])
    if talk == "en":
        form(talk, "small money", "and cents", "price", [(f"{english(n)} dollars and {english(m)} cents", "amount", n + m / 100, unit) for n, m in ((5, 50), (3, 25), (12, 75), (20, 99))])
        form(talk, "small money", "dollars fifty", "price", [(f"{english(n)} dollars {english(m)}", "amount", n + m / 100, unit) for n, m in ((5, 50), (3, 25), (12, 75), (20, 99))])
        form(talk, "small money", "digits", "price", [(f"{n} dollars {m} cents", "amount", n + m / 100, unit) for n, m in ((5, 50), (3, 25), (12, 75), (20, 99))])
    form(talk, "coin in front", "digits", "price", [(f"{w}{n}", "amount", v, u) for w, u in (("$", "USD"), ("AED ", "AED"), ("Rs. ", "PKR"), ("SAR ", "SAR")) for n, v in (("5", 5), ("250", 250), ("1,500", 1500), ("12.50", 12.5), ("25,000", 25000))])
    # percents
    pcts = [1, 2, 3, 5, 7, 8, 10, 12, 13, 15, 18, 20, 25, 30, 33, 40, 50, 60, 70, 75, 80, 90, 99, 100]
    form(talk, "percent", "words", "percent", [(f"{'a hundred' if n == 100 else english(n)} percent", "percent", n, None) for n in pcts])
    form(talk, "percent", "digits", "percent", [(f"{n}%", "percent", n, None) for n in pcts + [2.5, 7.5, 12.5]])
    form(talk, "percent", "digits and word", "percent", [(f"{n} percent", "percent", n, None) for n in pcts + [2.5, 7.5, 12.5]])
    form(talk, "percent", "and a half", "percent", [(f"{english(n)} and a half percent", "percent", n + .5, None) for n in (1, 2, 3, 5, 7, 12)] + [(f"{n} and a half percent", "percent", n + .5, None) for n in (2, 5, 7, 12)]
         + [("half a percent", "percent", .5, None), ("half percent", "percent", .5, None), ("a quarter percent", "percent", .25, None), ("two point five percent", "percent", 2.5, None)])
    form(talk, "percent", "behind percent", "percent", [(f"{w} percent and a half", "percent", n + .5, None) for n, w in ((5, "five"), (12, "twelve"), (7, "7"))])
    # times
    on = "time_at"
    pre = "at " if talk == "ur-en" else ""      # the frames of the other two say it
    form(talk, "time", "hour", on, [(f"{pre}{english(h)}", "time", h * 60, None) for h in HOURS])
    form(talk, "time", "hour, digits", on, [(f"{pre}{h}", "time", h * 60, None) for h in HOURS])
    form(talk, "time", "o'clock", "time", [(f"{english(h)} o'clock", "time", h * 60, None) for h in HOURS] + [(f"{h} o'clock", "time", h * 60, None) for h in HOURS])
    form(talk, "time", "am and pm", "time", [(f"{w} {p}", "time", h * 60, p) for h in HOURS for w in (english(h), str(h)) for p in ("am", "pm")])
    quarters = [15, 20, 30, 40, 45, 50, 10]
    form(talk, "time", "hour and minutes", on, [(f"{pre}{english(h)} {english(m)}", "time", h * 60 + m, None) for h in HOURS for m in (15, 30, 45)] + [(f"{pre}{english(h)} {english(m)}", "time", h * 60 + m, None) for h in (3, 7, 10) for m in (10, 20, 40, 50, 25, 35)])
    form(talk, "time", "hour and minutes, alone", "time", [(f"{english(h)} {english(m)}", "time", h * 60 + m, None) for h in HOURS for m in (15, 30, 45)])
    form(talk, "time", "hour and minutes, pm", "time", [(f"{english(h)} {english(m)} pm", "time", h * 60 + m, "pm") for h in HOURS for m in (15, 30, 45)])
    form(talk, "time", "hour and minutes, digit and word", "time", [(f"{h} {english(m)}", "time", h * 60 + m, None) for h in HOURS for m in (30, 45)])
    form(talk, "time", "hour and minutes, two digits", "time", [(f"{h} {m}", "time", h * 60 + m, None) for h in HOURS for m in (30, 45)])
    form(talk, "time", "oh five", on, [(f"{pre}{english(h)} oh five", "time", h * 60 + 5, None) for h in (2, 5, 9)])
    form(talk, "time", "colon", "time", [(f"{h}:{m:02}", "time", h * 60 + m, None) for h in HOURS for m in (0, 15, 30, 45)])
    form(talk, "time", "colon, pm", "time", [(f"{h}:{m:02} pm", "time", h * 60 + m, "pm") for h in HOURS for m in (0, 30)])
    form(talk, "time", "dot", on, [(f"{pre}{h}.{m}", "time", h * 60 + m, None) for h in HOURS for m in (15, 30, 45)])
    past = [("half past", 30), ("quarter past", 15), ("a quarter past", 15), ("quarter to", -15), ("a quarter to", -15), ("ten past", 10), ("ten to", -10), ("twenty past", 20), ("five past", 5), ("five to", -5), ("twenty to", -20), ("twenty five past", 25)]
    clock = lambda h, m: (h * 60 + m) if h * 60 + m > 0 else h * 60 + m + 720
    form(talk, "time", "half past", on, [(f"{pre}{w} {english(h)}", "time", clock(h, m), None) for w, m in past[:5] for h in HOURS] + [(f"{pre}{w} {english(h)}", "time", clock(h, m), None) for w, m in past[5:] for h in (3, 6, 8, 12)])
    form(talk, "time", "half past, alone", "time", [(f"{w} {english(h)}", "time", clock(h, m), None) for w, m in past[:5] for h in HOURS])
    form(talk, "time", "half past, digits", "time", [(f"{w} {h}", "time", clock(h, m), None) for w, m in past[:5] for h in HOURS])
    form(talk, "time", "half past, pm", "time", [(f"{w} {english(h)} pm", "time", clock(h, m), "pm") for w, m in past[:4] for h in (1, 3, 6, 8, 11)])
    form(talk, "time", "without its t", on, [(f"{pre}half pass {h}", "time", h * 60 + 30, None) for h in (5, 6, 8, 11)] + [(f"{pre}half pass {english(h)}", "time", h * 60 + 30, None) for h in (5, 6, 8, 11)])
    form(talk, "time", "in the evening", "time", [(f"{english(h)} in the {w}", "time", h * 60, p) for h in (7, 8, 10) for w, p in (("morning", "am"), ("evening", "pm"))] + [(f"{english(h)} thirty in the {w}", "time", h * 60 + 30, p) for h in (7, 8, 10) for w, p in (("morning", "am"), ("evening", "pm"))])
    form(talk, "range", "hours", "time", [(f"from {english(a)} to {english(b)} {p}", [["time", a * 60, None], ["time", b * 60, p]]) for a, b, p in ((9, 5, "pm"), (8, 6, "pm"), (10, 11, "am"), (2, 4, "pm"))] + [(f"from {a} to {b} {p}", [["time", a * 60, None], ["time", b * 60, p]]) for a, b, p in ((9, 5, "pm"), (8, 6, "pm"), (10, 11, "am"), (2, 4, "pm"))])
    form(talk, "range", "hours with a quarter", "time", [(f"from {english(a)} {w} {english(b)} {p}".strip(), [["time", a * 60, None], ["time", clock(b, m), p]]) for a, b, p in ((5, 7, "pm"), (9, 11, "am")) for w, m in (("to half past", 30), ("to quarter to", -15), ("to quarter past", 15))])
    form(talk, "range", "until", "time", [(f"until {w}", "time", v, p) for w, v, p in (("five pm", 300, "pm"), ("half past five", 330, None), ("6:30", 390, None), ("ten o'clock", 600, None))])
    # dates
    mon = MONTH["en"]
    days = [1, 2, 3, 4, 5, 8, 9, 10, 11, 12, 13, 15, 16, 20, 21, 22, 23, 25, 27, 30, 31]
    nth = lambda d: EN_TH.get(d) or f"{EN_TENS[d // 10]} {EN_TH[d % 10]}"
    st = lambda d: f"{d}{'th' if 10 < d < 14 else {1: 'st', 2: 'nd', 3: 'rd'}.get(d % 10, 'th')}"
    month = lambda i: 1 + (i * 5) % 12
    for written, words in (("fifth of May", lambda d, m: f"the {nth(d)} of {mon[m]}"), ("fifth of May, no the", lambda d, m: f"{nth(d)} of {mon[m]}"), ("fifth May", lambda d, m: f"{nth(d)} {mon[m]}"), ("May fifth", lambda d, m: f"{mon[m]} {nth(d)}"), ("May five", lambda d, m: f"{mon[m]} {english(d)}"),
                           ("five May", lambda d, m: f"{english(d)} {mon[m]}"), ("5 May", lambda d, m: f"{d} {mon[m]}"), ("May 5", lambda d, m: f"{mon[m]} {d}"), ("5th of May", lambda d, m: f"{st(d)} of {mon[m]}"), ("5th May", lambda d, m: f"{st(d)} {mon[m]}"), ("May 5th", lambda d, m: f"{mon[m]} {st(d)}")):
        form(talk, "date", written, "date", [(words(d, m), "date", f"{d}-{m}", None) for i, d in enumerate(days) for m in {month(i), 5 if i % 3 == 0 else 1}])
    form(talk, "date", "with its year", "date", [(f"{d} {mon[m]} 2027", "date", f"{d}-{m}", "2027") for d, m in ((5, 1), (12, 2), (20, 3), (30, 4), (15, 8))] + [(f"{mon[m]} {d}, 2027", "date", f"{d}-{m}", "2027") for d, m in ((5, 1), (12, 2), (20, 3), (30, 4), (15, 8))])
    form(talk, "date", "day alone", "date", [(f"the {st(d)}", "date", str(d), None) for d in days if d > 3] + [(f"the {nth(d)}", "date", str(d), None) for d in days if d > 3])
    # lengths
    lengths = [("minutes", "minute", (5, 10, 15, 20, 30, 45, 50)), ("hours", "hour", (2, 3, 8, 12, 24, 48)), ("days", "day", (2, 3, 5, 7, 10, 14, 15, 30, 60, 90)), ("weeks", "week", (2, 3, 4, 6, 8)), ("months", "month", (2, 3, 6, 9, 12, 18)), ("years", "year", (2, 3, 5, 10))]
    form(talk, "length", "words", "length", [(f"{english(n)} {w}", "duration", n, u) for w, u, ns in lengths for n in ns])
    form(talk, "length", "digits", "length", [(f"{n} {w}", "duration", n, u) for w, u, ns in lengths for n in ns])
    form(talk, "length", "one", "length", [(f"{a} {w}", "duration", 1, u) for a in ("one", "1") for w, u in (("hour", "hour"), ("day", "day"), ("week", "week"), ("month", "month"), ("year", "year"))])
    form(talk, "length", "and a half", "length", [(f"{english(n)} and a half {w}", "duration", n + .5, u) for w, u in (("hours", "hour"), ("months", "month"), ("years", "year"), ("days", "day")) for n in (1, 2, 3, 5)] + [(f"{n} and a half {w}", "duration", n + .5, u) for w, u in (("hours", "hour"), ("months", "month"), ("years", "year")) for n in (1, 2, 3, 5)]
         + [("an hour and a half", "duration", 1.5, "hour"), ("a year and a half", "duration", 1.5, "year"), ("a month and a half", "duration", 1.5, "month"), ("half an hour", "duration", .5, "hour"), ("half a day", "duration", .5, "day"), ("half a year", "duration", .5, "year"), ("a quarter of an hour", "duration", .25, "hour"), ("three quarters of an hour", "duration", .75, "hour"), ("quarter of an hour", "duration", .25, "hour")])
    form(talk, "length", "behind the word", "length", [(f"{english(n)} {w} and a half", "duration", n + .5, u) for w, u in (("hours", "hour"), ("months", "month"), ("years", "year")) for n in (2, 3, 5)] + [(f"{n} {w} and a half", "duration", n + .5, u) for w, u in (("hours", "hour"), ("years", "year")) for n in (2, 3, 5)])
    form(talk, "length", "hour and minutes", "length", [(f"{english(h)} {'hour' if h == 1 else 'hours'} and {english(m)} minutes", [["duration", h, "hour"], ["duration", m, "minute"]]) for h, m in ((1, 20), (2, 30), (3, 15))])
    # ranges
    pairs = [(5, 10), (10, 15), (2, 3), (3, 4), (20, 30), (30, 40), (15, 20), (7, 8), (12, 15)]
    form(talk, "range", "to, coin", "price", [(f"{english(a)} to {english(b)} {c(2)}", [["amount", a, unit], ["amount", b, unit]]) for a, b in pairs] + [(f"from {a} to {b} {c(2)}", [["amount", a, unit], ["amount", b, unit]]) for a, b in pairs])
    form(talk, "range", "between, coin", "price", [(f"between {english(a)} and {english(b)} {c(2)}", [["amount", a, unit], ["amount", b, unit]]) for a, b in pairs] + [(f"between {a} and {b} {c(2)}", [["amount", a, unit], ["amount", b, unit]]) for a, b in pairs])
    form(talk, "range", "to, thousand", "price", [(f"{english(a)} to {english(b)} thousand {c(2)}", [["amount", a * 1000, unit], ["amount", b * 1000, unit]]) for a, b in pairs] + [(f"{a} to {b} thousand {c(2)}", [["amount", a * 1000, unit], ["amount", b * 1000, unit]]) for a, b in pairs])
    form(talk, "range", "hyphen, thousand", "price", [(f"{a}-{b} thousand {c(2)}", [["amount", a * 1000, unit], ["amount", b * 1000, unit]]) for a, b in pairs] + [(f"{a}-{b}K {c(2)}", [["amount", a * 1000, unit], ["amount", b * 1000, unit]]) for a, b in pairs])
    form(talk, "range", "to, length", "length", [(f"{english(a)} to {english(b)} days", [["duration", a, "day"], ["duration", b, "day"]]) for a, b in pairs] + [(f"{a} to {b} days", [["duration", a, "day"], ["duration", b, "day"]]) for a, b in pairs])
    form(talk, "range", "hyphen, length", "length", [(f"{a}-{b} days", [["duration", a, "day"], ["duration", b, "day"]]) for a, b in pairs])
    form(talk, "range", "or, length", "length", [(f"{english(a)} or {english(b)} days", [["duration", a, "day"], ["duration", b, "day"]]) for a, b in pairs])
    form(talk, "range", "side by side, length", "length", [(f"{english(a)} {english(b)} days", [["duration", a, "day"], ["duration", b, "day"]]) for a, b in ((5, 10), (10, 15), (2, 3), (3, 4), (15, 20), (10, 12))])
    form(talk, "range", "to, percent", "percent", [(f"{english(a)} to {english(b)} percent", [["percent", a, None], ["percent", b, None]]) for a, b in pairs] + [(f"{a} to {b} percent", [["percent", a, None], ["percent", b, None]]) for a, b in pairs])
    # digit by digit
    codes = ["1234", "5507", "0133", "9042", "05512", "7788", "482913", "0551234567"]
    form(talk, "digit by digit", "words", "code", [(" ".join(EN[int(d)] for d in x), "code", x, None) for x in codes])
    form(talk, "digit by digit", "digits", "code", [(x, "code", x, None) for x in codes if x[0] == "0" or len(x) > 6])
    form(talk, "digit by digit", "to make it clear", "price", [(f"{EN[a]} {EN[b]} {c(2)}", "amount", a * 10 + b, unit) for a, b in ((5, 0), (1, 5), (6, 0), (9, 0), (3, 0))])
    # two numbers in one breath
    form(talk, "two numbers", "price and hour", "alone", [(f"{english(n)} {c(2)} at {english(h)}", [["amount", n, unit], ["time", h * 60, None]]) for n, h in ((500, 6), (150, 9), (2000, 10))] + [(f"at {english(h)}, {english(n)} {c(2)}", [["time", h * 60, None], ["amount", n, unit]]) for n, h in ((500, 6), (150, 9), (2000, 10))])
    form(talk, "two numbers", "number and half past", "alone", [(f"{english(n)} and half past {english(h)}", [["number", n, None], ["time", h * 60 + 30, None]]) for n, h in ((5000, 6), (500, 9), (20, 10), (2000, 4), (5, 6))])
    form(talk, "two numbers", "price and part", "pay", [(f"{commas(n)} {c(2)} and {w} of the amount upfront", [["amount", n, unit], ["percent", p, None]]) for n in (5000, 800, 12000) for w, p in (("half", 50), ("a quarter", 25), ("a third", 33.33))])
    form(talk, "two numbers", "people behind an hour", "alone", [(f"Come at half past {h}, {english(n)} people are waiting", [["time", h * 60 + 30, None], ["number", n, None]]) for h, n in ((6, 8), (9, 20))] + [(f"at half pass {h} people are waiting", "time", h * 60 + 30, None) for h in (6, 8)])
    # parts of a payment
    form(talk, "payment", "parts", "pay", [(t, [["percent", p, None] for p in ps]) for t, ps in (("half upfront", [50]), ("half of the amount upfront", [50]), ("half now and half on delivery", [50, 50]), ("half on signing and half on delivery", [50, 50]), ("a quarter upfront and the rest later", [25]), ("a third now and two thirds later", [33.33, 66.67]),
                                          ("half the price now", [50]), ("a quarter now and three quarters on delivery", [25, 75]))] + [("half now and half after a month", [["percent", 50, None], ["percent", 50, None], ["duration", 1, "month"]])])
    form(talk, "dozen and couple", "words", "count", [("two dozen boxes", "number", 24, None), ("a dozen boxes", "number", 12, None), ("half a dozen boxes", "number", 6, None), ("three dozen boxes", "number", 36, None)])
    form(talk, "count", "words", "count", [(f"{english(n)} boxes", "number", n, None) for n in (2, 3, 4, 5, 8, 10, 12, 15, 20, 50, 70, 100, 250)])
    form(talk, "count", "digits", "count", [(f"{n} boxes", "number", n, None) for n in (2, 3, 4, 5, 8, 10, 12, 15, 20, 50, 70, 100, 250)])
    form(talk, "below zero", "words", "percent", [("minus five percent", "percent", -5, None), ("minus 5%", "percent", -5, None), ("-5%", "percent", -5, None)])

# English numbers in Urdu and in Arabic letters, as the engines write them
for talk, words, (paid, unit), (half, quarter, past_, to_), cent, (at_, oclock), others in (
        ("ur-en", UR_EN, ("روپے", "rupee"), ("ہاف", "کوارٹر", "پاسٹ", "ٹو"), "پرسنٹ", ("", " بجے"), (" ٹو ", "منٹس", "ڈیز", "اینڈ")),
        ("ar-en", AR_EN, ("درهم", "dirham"), ("هاف", "كوارتر", "باست", "تو"), "برسنت", ("", None), (" تو ", "مينتس", "دايز", "آند"))):
    en = lambda n, words=words: english(n, words)
    link, minutes, daysw, and_ = others
    pay = lambda ns, f: [(f"{f(n)} {paid}", "amount", n, unit) for n in ns]
    form(talk, "ones and tens", "own letters", "price", pay(range(1, 100), en))
    form(talk, "hundreds", "own letters", "price", pay(HUNDREDS + HUNDREDS_MORE, en))
    form(talk, "hundreds", "own letters with and", "price", pay([n for n in HUNDREDS_MORE if n % 100], lambda n: english(n, words, f" {and_}")))
    form(talk, "hundreds", "own letters without hundred", "price", pay([150, 250, 350, 450, 550, 650, 750, 850, 950, 120, 180, 599], lambda n: f"{words[0][n // 100]} {en(n % 100)}"))
    form(talk, "thousands", "own letters", "price", pay(THOUSANDS + THOUSANDS_MORE, en))
    form(talk, "thousands", "own letters, two and two", "price", pay([1120, 1150, 1250, 1550, 1599, 1850, 2250], lambda n: f"{en(n // 100)} {en(n % 100)}"))
    form(talk, "thousands", "digits and own letters", "price", pay([n for n in THOUSANDS if n < 1e5], lambda n: f"{n // 1000} {words[3]}"))
    form(talk, "percent", "own letters", "percent", [(f"{en(n)} {cent}", "percent", n, None) for n in (5, 7, 10, 15, 20, 25, 30, 50, 70, 75, 90)])
    form(talk, "time", "own letters, half past", "time_at", [(f"{half} {past_} {en(h)}", "time", h * 60 + 30, None) for h in HOURS] + [(f"{quarter} {past_} {en(h)}", "time", h * 60 + 15, None) for h in HOURS])
    form(talk, "time", "own letters, quarter to", "time_at", [(f"{quarter} {to_} {en(h)}", "time", clock(h, -15), None) for h in HOURS])
    form(talk, "time", "own letters, digits", "time_at", [(f"{half} {past_} {h}", "time", h * 60 + 30, None) for h in HOURS])
    form(talk, "time", "own letters, pm", "time_at", [(f"{en(h)} {w}", "time", h * 60, p) for h in (3, 5, 7, 10) for w, p in ((("پی ایم", "pm"), ("اے ایم", "am")) if talk == "ur-en" else (("بي ام", "pm"), ("اي ام", "am")))])
    form(talk, "time", "own letters, hour and minutes", "time_at", [(f"{en(h)} {en(m)}{oclock or ''}", "time", h * 60 + m, None) for h in (3, 5, 7, 9, 10) for m in (15, 30, 45)])
    form(talk, "length", "own letters", "length", [(f"{en(n)} {w}", "duration", n, u) for n in (2, 3, 5, 10, 15, 20) for w, u in ((minutes, "minute"), (daysw, "day"))])
    form(talk, "digit by digit", "own letters", "code", [(" ".join(words[0][int(d)] for d in x), "code", x, None) for x in ("1234", "0133", "05512", "9042")])
    form(talk, "range", "own letters", "length", [(f"{en(a)}{link}{en(b)} {daysw}", [["duration", a, "day"], ["duration", b, "day"]]) for a, b in ((5, 10), (10, 15), (3, 4), (20, 30))])

# ================================================================ Urdu, in its letters and in Latin ones
W_UR = {
    "coin": ("روپے", "rupee"), "sau": "سو", "hazar": "ہزار", "lakh": "لاکھ", "crore": "کروڑ", "sawa": "سوا", "sarhe": "ساڑھے", "paune": "پونے", "derh": "ڈیڑھ", "dhai": "ڈھائی", "half": "آدھا", "half_f": "آدھی", "quarter": "چوتھائی", "paun": "پون",
    "pct": "فیصد", "baje": "بجے", "bajkar": "بج کر", "bajne": "بجنے میں", "minute": "منٹ", "hour": ("گھنٹہ", "گھنٹے"), "day": "دن", "week": ("ہفتہ", "ہفتے"), "month": ("مہینہ", "مہینے"), "year": "سال", "se": "سے", "ya": "یا", "aur": "اور", "tareekh": "تاریخ", "point": "اعشاریہ",
    "now": "ابھی", "later": "بعد میں", "delivery": "ڈیلیوری پر", "advance": "ایڈوانس", "boxes": "ڈبے", "subah": "صبح", "shaam": "شام", "raat": "رات", "dopahar": "دوپہر", "paisa": "پیسے", "ko": "کو", "one_day": "ایک دن", "tak": "تک", "between": "کے درمیان", "amount": "رقم", "paanchween": "ویں"}
W_URL = {
    "coin": ("rupay", "rupee"), "sau": "sau", "hazar": "hazar", "lakh": "lakh", "crore": "crore", "sawa": "sawa", "sarhe": "sarhe", "paune": "paune", "derh": "derh", "dhai": "dhai", "half": "aadha", "half_f": "aadhi", "quarter": "chothai", "paun": "paun",
    "pct": "feesad", "baje": "baje", "bajkar": "baj kar", "bajne": "bajne mein", "minute": "minute", "hour": ("ghanta", "ghante"), "day": "din", "week": ("hafta", "hafte"), "month": ("mahina", "mahine"), "year": "saal", "se": "se", "ya": "ya", "aur": "aur", "tareekh": "tareekh", "point": "point",
    "now": "abhi", "later": "baad mein", "delivery": "delivery par", "advance": "advance", "boxes": "dabbe", "subah": "subah", "shaam": "shaam", "raat": "raat", "dopahar": "dopahar", "paisa": "paise", "ko": "ko", "one_day": "ek din", "tak": "tak", "between": "ke darmiyan", "amount": "raqam", "paanchween": "ween"}
for talk, w, ones in (("ur", W_UR, UR), ("ur-Latn", W_URL, URL)):
    u = lambda n, ones=ones, talk=talk: urdu(n, ones if talk != "ur" else None)
    paid, unit = w["coin"]
    own = lambda t, talk=talk: other_digits(t, "ur")
    pay = lambda ns, f: [(f"{f(n)} {paid}", "amount", n, unit) for n in ns]
    form(talk, "ones and tens", "words", "price", pay(range(1, 100), u))
    form(talk, "ones and tens", "digits", "price", pay(range(1, 100), str))
    if talk == "ur":
        form(talk, "ones and tens", "own digits", "price", pay(range(1, 100, 7), lambda n: own(str(n))))
        form(talk, "thousands", "own digits", "price", pay(THOUSANDS + THOUSANDS_MORE, lambda n: own(commas(n))))
    form(talk, "hundreds", "words", "price", pay(HUNDREDS + HUNDREDS_MORE, u))
    form(talk, "hundreds", "digits", "price", pay(HUNDREDS + HUNDREDS_MORE, str))
    form(talk, "hundreds", "digit and hundred", "price", pay(HUNDREDS, lambda n: f"{n // 100} {w['sau']}"))
    form(talk, "hundreds", "digit hundred rest", "price", pay([120, 150, 250, 350, 450, 550, 750, 850], lambda n: f"{n // 100} {w['sau']} {n % 100}"))
    form(talk, "hundreds", "a hundred alone", "price", pay([100, 110, 150, 125], lambda n: (w["sau"] + (" " + ones[n % 100] if n % 100 else ""))))
    form(talk, "thousands", "words", "price", pay(THOUSANDS + THOUSANDS_MORE, u))
    form(talk, "thousands", "digits", "price", pay(THOUSANDS + THOUSANDS_MORE, commas))
    form(talk, "thousands", "digits without comma", "price", pay(THOUSANDS + THOUSANDS_MORE, str))
    form(talk, "thousands", "digits and thousand", "price", pay([n for n in THOUSANDS if n < 100000], lambda n: f"{n // 1000} {w['hazar']}"))
    form(talk, "thousands", "digits thousand digits", "price", pay([n for n in THOUSANDS_MORE if n % 1000 >= 100 and n < 100000], lambda n: f"{n // 1000} {w['hazar']} {n % 1000}"))
    form(talk, "thousands", "a thousand alone", "price", pay([1000, 1500, 1200, 1050], lambda n: (w["hazar"] + (" " + u(n % 1000) if n % 1000 else ""))))
    form(talk, "thousands", "hundreds of a thousand", "price", pay([1100, 1200, 1300, 1500, 1800, 2200, 2500, 3500, 7500], lambda n: f"{ones[n // 100]} {w['sau']}"))
    form(talk, "thousands", "hundreds of a thousand, digits", "price", pay([1100, 1200, 1500, 1800, 2500], lambda n: f"{n // 100} {w['sau']}"))
    form(talk, "thousands", "point and thousand", "price", pay([1500, 2500, 3500, 7500, 12500], lambda n: f"{n / 1000} {w['hazar']}"))
    form(talk, "lakh and million", "words", "price", pay(LAKHS + LAKHS_MORE + [10_000_000, 25_000_000, 12_500_000], u))
    form(talk, "lakh and million", "digits and lakh", "price", pay(LAKHS, lambda n: f"{n // 100000} {w['lakh']}"))
    form(talk, "lakh and million", "point and lakh", "price", pay([150_000, 250_000, 350_000, 750_000, 1_250_000], lambda n: f"{tidy(n / 100000)} {w['lakh']}"))
    form(talk, "lakh and million", "commas", "price", pay(LAKHS + LAKHS_MORE, lakh_commas))
    form(talk, "lakh and million", "digits lakh digits thousand", "price", pay([125_000, 150_000, 250_000, 470_000], lambda n: f"{n // 100000} {w['lakh']} {n % 100000 // 1000} {w['hazar']}"))
    form(talk, "lakh and million", "lakh alone", "price", pay([100_000, 150_000, 125_000], lambda n: w["lakh"] + (f" {u(n % 100000)}" if n % 100000 else "")))
    sized = [("sau", 100), ("hazar", 1000), ("lakh", 100_000), ("crore", 10_000_000)]
    form(talk, "and a half", "of a thousand", "price", [(f"{w[p]} {w[s]} {paid}", "amount", v * k, unit) for p, v in (("derh", 1.5), ("dhai", 2.5), ("sawa", 1.25)) for s, k in sized]
         + [(f"{w[p]} {ones[n]} {w[s]} {paid}", "amount", (n + v) * k, unit) for p, v in (("sarhe", .5), ("sawa", .25), ("paune", -.25)) for n in (2, 3, 4, 5, 7, 9, 12) for s, k in sized if not (p == "sarhe" and n < 3)])
    form(talk, "and a half", "of a thousand, digits", "price", [(f"{w[p]} {n} {w[s]} {paid}", "amount", (n + v) * k, unit) for p, v in (("sarhe", .5), ("sawa", .25), ("paune", -.25)) for n in (3, 5, 7, 12) for s, k in sized])
    form(talk, "and a half", "before the coin", "price", [(f"{w[p]} {paid}", "amount", v, unit) for p, v in (("derh", 1.5), ("dhai", 2.5))] + [(f"{w[p]} {ones[n]} {paid}", "amount", n + v, unit) for p, v in (("sarhe", .5), ("sawa", .25), ("paune", -.25)) for n in (3, 4, 5, 7, 8, 9, 10, 12)])
    form(talk, "and a half", "before the coin, digits", "price", [(f"{w[p]} {n} {paid}", "amount", n + v, unit) for p, v in (("sarhe", .5), ("sawa", .25), ("paune", -.25)) for n in (3, 5, 8, 10, 12)])
    form(talk, "and a half", "no coin", "price", [(f"{w[p]} {ones[n]} {w[s]}", "number", (n + v) * k, None) for p, v in (("sarhe", .5), ("sawa", .25), ("paune", -.25)) for n in (3, 5, 9) for s, k in sized[:3]])
    form(talk, "small money", "words", "price", [(f"{ones[n]} {paid} {ones[m]} {w['paisa']}", "amount", n + m / 100, unit) for n, m in ((5, 50), (3, 25), (12, 75))])
    decimals = [1.5, 2.5, 3.75, 5.5, 8.5, 12.5, 2.25]
    form(talk, "small money", "without its word", "price", [(f"{ones[n]} {paid} {ones[m]}", "amount", n + m / 100, unit) for n, m in ((5, 50), (3, 25), (12, 75))])
    form(talk, "point", "digits", "price", pay(decimals, str))
    form(talk, "point", "words", "price", pay(decimals, lambda n: f"{ones[int(n)]} {w['point']} {' '.join(ones[int(d)] for d in str(n).split('.')[1])}"))
    form(talk, "no coin", "words", "price", [(u(n), "number", n, None) for n in (15, 45, 99, 150, 500, 850, 1500, 2500, 7000, 12500, 90000)])
    form(talk, "no coin", "digits", "price", [(commas(n), "number", n, None) for n in (15, 45, 99, 150, 500, 850, 1500, 2500, 7000, 12500, 90000)])
    form(talk, "percent", "words", "percent", [(f"{ones[n] if n < 100 else w['sau']} {w['pct']}", "percent", n, None) for n in (1, 2, 3, 5, 7, 8, 10, 12, 13, 15, 18, 20, 25, 30, 33, 40, 50, 60, 70, 75, 80, 90, 99, 100)])
    form(talk, "percent", "digits", "percent", [(f"{n}%", "percent", n, None) for n in (5, 7, 10, 15, 50, 100, 2.5, 12.5)] + [(f"{n} {w['pct']}", "percent", n, None) for n in (5, 7, 10, 15, 50, 100, 2.5, 12.5)])
    form(talk, "percent", "and a half", "percent", [(f"{w[p]} {ones[n]} {w['pct']}", "percent", n + v, None) for p, v in (("sarhe", .5), ("sawa", .25), ("paune", -.25)) for n in (3, 7, 12)] + [(f"{w['derh']} {w['pct']}", "percent", 1.5, None), (f"{w['dhai']} {w['pct']}", "percent", 2.5, None), (f"{w['half']} {w['pct']}", "percent", .5, None)])
    form(talk, "time", "hour", "time_at", [(f"{ones[h]} {w['baje']}", "time", h * 60, None) for h in HOURS])
    form(talk, "time", "hour, digits", "time_at", [(f"{h} {w['baje']}", "time", h * 60, None) for h in HOURS])
    form(talk, "time", "half past", "time_at", [(f"{w[p]} {ones[h]} {w['baje']}", "time", clock(h, m), None) for p, m in (("sarhe", 30), ("sawa", 15), ("paune", -15)) for h in HOURS if not (p == "sarhe" and h < 3) and not (p in ("sawa", "paune") and h == 1)] + [(f"{w['derh']} {w['baje']}", "time", 90, None), (f"{w['dhai']} {w['baje']}", "time", 150, None), (f"{w['sawa']} {w['baje']}", "time", 75, None), (f"{w['paune']} {ones[1]} {w['baje']}", "time", 45, None)])
    form(talk, "time", "half past, digits", "time_at", [(f"{w[p]} {h} {w['baje']}", "time", clock(h, m), None) for p, m in (("sarhe", 30), ("sawa", 15), ("paune", -15)) for h in (3, 5, 8, 11)])
    form(talk, "time", "minutes past", "time_at", [(f"{ones[h]} {w['bajkar']} {ones[m]} {w['minute']}", "time", h * 60 + m, None) for h in (2, 5, 9) for m in (5, 10, 20)])
    form(talk, "time", "minutes to", "time_at", [(f"{ones[h]} {w['bajne']} {ones[m]} {w['minute']}", "time", h * 60 - m, None) for h in (2, 5, 9) for m in (5, 10, 20)])
    form(talk, "time", "part of the day", "time_at", [(f"{w[p]} {ones[h]} {w['baje']}", "time", h * 60, d) for p, h, d in (("subah", 9, "am"), ("subah", 7, "am"), ("shaam", 5, "pm"), ("shaam", 6, "pm"), ("raat", 9, "pm"), ("raat", 10, "pm"), ("dopahar", 2, "pm"), ("dopahar", 3, "pm"))] + [(f"{w[p]} {w['ko']} {ones[h]} {w['baje']}", "time", h * 60, d) for p, h, d in (("shaam", 5, "pm"), ("raat", 9, "pm"))]
         + [(f"{w['shaam']} {w['sarhe']} {ones[h]} {w['baje']}", "time", h * 60 + 30, "pm") for h in (5, 6)])
    form(talk, "time", "colon", "time_at", [(f"{h}:{m:02} {w['baje']}", "time", h * 60 + m, None) for h in (3, 7, 11) for m in (0, 15, 30, 45)] + [(f"{h}:{m:02}", "time", h * 60 + m, None) for h in (3, 7, 11) for m in (0, 15, 30, 45)])
    form(talk, "time", "dot", "time_at", [(f"{h}.{m} {w['baje']}", "time", h * 60 + m, None) for h in (3, 7, 11) for m in (15, 30, 45)])
    form(talk, "time", "hour and minutes, no word for hour", "time_at", [(f"{ones[h]} {ones[m]} {'پر' if talk == 'ur' else 'par'}", "time", h * 60 + m, None) for h in (3, 5, 7, 9) for m in (15, 30, 45)])
    form(talk, "time", "hour and minutes", "time_at", [(f"{ones[h]} {ones[m]} {w['baje']}", "time", h * 60 + m, None) for h in (3, 7, 9, 11) for m in (15, 30, 45)])
    mon = MONTH[talk]
    days = [1, 2, 3, 5, 9, 10, 12, 15, 20, 21, 25, 27, 30]
    form(talk, "date", "5 May, words", "date", [(f"{ones[d]} {mon[m]}", "date", f"{d}-{m}", None) for i, d in enumerate(days) for m in {month(i), 5, 6}])
    form(talk, "date", "5 May, digits", "date", [(f"{d} {mon[m]}", "date", f"{d}-{m}", None) for i, d in enumerate(days) for m in {month(i), 5, 6}])
    form(talk, "date", "day alone", "date", [(f"{ones[d]} {w['tareekh']}", "date", str(d), None) for d in days] + [(f"{d} {w['tareekh']}", "date", str(d), None) for d in days])
    lengths = [(w["minute"], "minute", (5, 10, 15, 20, 30, 45)), (w["hour"][1], "hour", (2, 3, 8, 12, 24)), (w["day"], "day", (2, 3, 5, 7, 10, 15, 30, 90)), (w["week"][1], "week", (2, 3, 6)), (w["month"][1], "month", (2, 3, 6, 9, 18)), (w["year"], "year", (2, 3, 5, 10))]
    form(talk, "length", "words", "length", [(f"{ones[n]} {x}", "duration", n, y) for x, y, ns in lengths for n in ns])
    form(talk, "length", "digits", "length", [(f"{n} {x}", "duration", n, y) for x, y, ns in lengths for n in ns])
    form(talk, "length", "one", "length", [(f"{ones[1]} {x}", "duration", 1, y) for x, y in ((w["hour"][0], "hour"), (w["day"], "day"), (w["week"][0], "week"), (w["month"][0], "month"), (w["year"], "year"))])
    form(talk, "length", "and a half", "length", [(f"{w[p]} {x}", "duration", v, y) for p, v in (("derh", 1.5), ("dhai", 2.5)) for x, y in ((w["hour"][1], "hour"), (w["month"][1], "month"), (w["year"], "year"))] + [(f"{w[p]} {ones[n]} {x}", "duration", n + v, y) for p, v in (("sarhe", .5), ("sawa", .25), ("paune", -.25)) for n in (3, 5) for x, y in ((w["hour"][1], "hour"), (w["month"][1], "month"), (w["year"], "year"))]
         + [(f"{w['half']} {w['hour'][0]}", "duration", .5, "hour"), (f"{w['paun']} {w['hour'][0]}", "duration", .75, "hour"), (f"{w['sawa']} {w['hour'][0]}", "duration", 1.25, "hour")])
    pairs = [(5, 10), (10, 15), (2, 3), (3, 4), (20, 25), (15, 20), (7, 8)]
    two = lambda a, b, kind, y: [[kind, a, y], [kind, b, y]]
    form(talk, "range", "side by side, length", "length", [(f"{ones[a]} {ones[b]} {w['day']}", two(a, b, "duration", "day")) for a, b in pairs])
    form(talk, "range", "to, length", "length", [(f"{ones[a]} {w['se']} {ones[b]} {w['day']}", two(a, b, "duration", "day")) for a, b in pairs] + [(f"{a} {w['se']} {b} {w['day']}", two(a, b, "duration", "day")) for a, b in pairs] + [(f"{a}-{b} {w['day']}", two(a, b, "duration", "day")) for a, b in pairs])
    form(talk, "range", "side by side, coin", "price", [(f"{ones[a]} {ones[b]} {paid}", two(a, b, "amount", unit)) for a, b in pairs])
    form(talk, "range", "to, coin", "price", [(f"{ones[a]} {w['se']} {ones[b]} {paid}", two(a, b, "amount", unit)) for a, b in pairs] + [(f"{a} {w['se']} {b} {paid}", two(a, b, "amount", unit)) for a, b in pairs])
    form(talk, "range", "thousand", "price", [(f"{ones[a]} {x}{ones[b]} {w['hazar']} {paid}", two(a * 1000, b * 1000, "amount", unit)) for a, b in pairs for x in ("", w["se"] + " ")])
    form(talk, "range", "percent", "percent", [(f"{ones[a]} {x}{ones[b]} {w['pct']}", two(a, b, "percent", None)) for a, b in pairs for x in ("", w["se"] + " ")])
    form(talk, "range", "hours", "time_at", [(f"{ones[a]} {w['se']} {ones[b]} {w['baje']}", two(a * 60, b * 60, "time", None)) for a, b in ((9, 5), (8, 6), (2, 4), (10, 11))] + [(f"{ones[a]} {w['baje']} {w['se']} {ones[b]} {w['baje']} {w['tak']}", two(a * 60, b * 60, "time", None)) for a, b in ((9, 5), (8, 6), (2, 4), (10, 11))])
    form(talk, "digit by digit", "words", "code", [(" ".join(ones[int(d)] for d in x), "code", x, None) for x in ("1234", "5507", "0133", "9042", "05512", "0345123456")])
    form(talk, "payment", "parts", "pay", [(f"{w['half']} {w['advance']}", "percent", 50, None), (f"{w['half']} {w['now']} {w['aur']} {w['half']} {w['delivery']}", two(50, 50, "percent", None)), (f"{w['half']} {w['now']} {w['half']} {w['later']}", two(50, 50, "percent", None)), (f"{w['half_f']} {w['amount']} {w['now']}", "percent", 50, None), (f"{ones[1]} {w['quarter']} {w['advance']}", "percent", 25, None)])
    form(talk, "two numbers", "price and hour", "alone", [(f"{u(n)} {paid} {ones[h]} {w['baje']}", [["amount", n, unit], ["time", h * 60, None]]) for n, h in ((500, 6), (150, 9), (2000, 10))] + [(f"{ones[h]} {w['baje']} {u(n)} {paid}", [["time", h * 60, None], ["amount", n, unit]]) for n, h in ((500, 6), (150, 9), (2000, 10))])
    form(talk, "count", "words", "count", [(f"{ones[n]} {w['boxes']}", "number", n, None) for n in (3, 4, 5, 8, 10, 12, 15, 20, 50, 75)])
    form(talk, "count", "digits", "count", [(f"{n} {w['boxes']}", "number", n, None) for n in (3, 4, 5, 8, 10, 12, 15, 20, 50, 75)])

# ================================================================ Arabic
talk, a = "ar", arabic
book = lambda n: arabic(n, book=True)
dirham = lambda ns, f: money("ar", ns, f)
form(talk, "ones and tens", "words", "price", dirham(range(3, 100), a))
form(talk, "ones and tens", "book words", "price", dirham(range(11, 20), book))
form(talk, "ones and tens", "one and two", "price", [("درهم واحد", "amount", 1, "dirham"), ("درهمين", "amount", 2, "dirham"), ("ريالين", "amount", 2, "riyal"), ("دينارين", "amount", 2, "dinar")])
form(talk, "ones and tens", "short eight", "price", [("ثمن دراهم", "amount", 8, "dirham"), ("ثمن ريالات", "amount", 8, "riyal"), ("ثمن مية درهم", "amount", 800, "dirham"), ("ثمن آلاف درهم", "amount", 8000, "dirham")])
form(talk, "ones and tens", "digits", "price", dirham(range(1, 100), str))
form(talk, "ones and tens", "own digits", "price", dirham(range(3, 100, 7), lambda n: other_digits(str(n), "ar")))
form(talk, "hundreds", "words", "price", dirham(HUNDREDS + HUNDREDS_MORE, a))
form(talk, "hundreds", "book words", "price", dirham(HUNDREDS + HUNDREDS_MORE, book))
form(talk, "hundreds", "two words", "price", dirham([300, 400, 500, 600, 700, 800, 900], lambda n: f"{AR_HOUR[n // 100]} مية"))
form(talk, "hundreds", "digits", "price", dirham(HUNDREDS + HUNDREDS_MORE, str))
form(talk, "thousands", "words", "price", dirham(THOUSANDS + THOUSANDS_MORE, a))
form(talk, "thousands", "book words", "price", dirham(THOUSANDS + THOUSANDS_MORE, book))
form(talk, "thousands", "short words", "price", dirham([3000, 4000, 5000, 6000, 7000, 9000, 10000], lambda n: f"{AR_HOUR[n // 1000]} آلاف"))
form(talk, "thousands", "digits", "price", dirham(THOUSANDS + THOUSANDS_MORE, commas))
form(talk, "thousands", "digits without comma", "price", dirham(THOUSANDS + THOUSANDS_MORE, str))
form(talk, "thousands", "own digits", "price", dirham(THOUSANDS + THOUSANDS_MORE, lambda n: other_digits(commas(n), "ar").replace(",", "٬")))
form(talk, "thousands", "digits and thousand", "price", dirham([n for n in THOUSANDS if n >= 3000], lambda n: f"{n // 1000} {'آلاف' if n <= 10000 else 'ألف'}"))
form(talk, "thousands", "digits thousand and digits", "price", dirham([n for n in THOUSANDS_MORE if n >= 3000 and n % 1000 >= 100], lambda n: f"{n // 1000} {'آلاف' if n < 11000 else 'ألف'} و{n % 1000}"))
form(talk, "hundreds", "digit and hundred", "price", dirham([300, 500, 700, 900], lambda n: f"{n // 100} مية"))
form(talk, "hundreds", "digit hundred and rest", "price", dirham([350, 450, 550, 750, 850], lambda n: f"{n // 100} مية و{n % 100}"))
form(talk, "thousands", "coin and hundreds", "price", [(f"{a(n)} {coin('ar', n)[0]} و{a(m)}", "amount", n + m, "dirham") for n, m in ((1000, 500), (2000, 300), (5000, 500), (12000, 800))])
form(talk, "thousands", "less a hundred", "price", [("ألف إلا مية درهم", "amount", 900, "dirham"), ("ألف إلا خمسين درهم", "amount", 950, "dirham"), ("ألفين إلا مية درهم", "amount", 1900, "dirham")])
form(talk, "lakh and million", "words", "price", dirham([1_000_000, 2_000_000, 3_000_000, 10_000_000, 12_000_000, 1_250_000, 2_500_000], a))
form(talk, "lakh and million", "digits and million", "price", dirham([3_000_000, 1_500_000, 2_500_000, 12_000_000], lambda n: f"{tidy(n / 1e6)} مليون"))
form(talk, "and a half", "of a thousand", "price", [(f"{w} درهم", "amount", v, "dirham") for w, v in (("ألف ونص", 1500), ("ألفين ونص", 2500), ("ألفين وربع", 2250), ("خمسة آلاف ونص", 5500), ("مليون ونص", 1_500_000), ("مليون وربع", 1_250_000), ("مليونين ونص", 2_500_000), ("ثلاثة ملايين ونص", 3_500_000), ("نص مليون", 500_000), ("ربع مليون", 250_000), ("نص ألف", 500), ("مليون ونصف", 1_500_000), ("عشرين ألف ونص", 20_500), ("مليون إلا ربع", 750_000))])
halves = [3, 4, 5, 6, 7, 8, 9, 10, 12, 15, 20]
parts = [("ونص", .5), ("وربع", .25), ("ونصف", .5), ("وثلث", 1 / 3)]
form(talk, "and a half", "before the coin", "price", [(f"{a(n)} {p} درهم", "amount", n + v, "dirham") for n in halves for p, v in parts[:3]])
form(talk, "and a half", "before the coin, digits", "price", [(f"{n} {p} درهم", "amount", n + v, "dirham") for n in halves for p, v in parts[:3]])
form(talk, "and a half", "behind the coin", "price", [(f"{a(n)} {coin('ar', n)[0]} {p}", "amount", n + v, "dirham") for n in halves for p, v in parts[:3]])
form(talk, "and a half", "behind the coin, digits", "price", [(f"{n} {coin('ar', n)[0]} {p}", "amount", n + v, "dirham") for n in halves for p, v in parts[:3]])
form(talk, "and a half", "behind the coin, and apart", "price", [(f"{n} {coin('ar', n)[0]} و {p[1:]}", "amount", n + v, "dirham") for n in halves for p, v in parts[:3]])
form(talk, "and a half", "one coin", "price", [(f"{x}{c} {p}", "amount", 1 + v, y) for x in ("", "ب") for c, y in (("درهم", "dirham"), ("ريال", "riyal"), ("دينار", "dinar"), ("دولار", "dollar")) for p, v in parts[:3]])
form(talk, "and a half", "one coin, two words", "price", [("بدينار كويتي ونص", "amount", 1.5, "KWD"), ("بريال سعودي ونص", "amount", 1.5, "SAR"), ("بدولار أمريكي ونص", "amount", 1.5, "USD"), ("بدرهم و نص", "amount", 1.5, "dirham")])
form(talk, "and a half", "two coins", "price", [(f"{c} {p}", "amount", 2 + v, y) for c, y in (("درهمين", "dirham"), ("ريالين", "riyal"), ("دينارين", "dinar")) for p, v in parts[:3]])
form(talk, "and a half", "less a quarter", "price", [(f"{a(n)} إلا ربع درهم", "amount", n - .25, "dirham") for n in (3, 5, 8, 10)] + [(f"{a(n)} {coin('ar', n)[0]} إلا ربع", "amount", n - .25, "dirham") for n in (3, 5, 8, 10)])
form(talk, "and a half", "half a coin", "price", [("نص درهم", "amount", .5, "dirham"), ("ربع دينار", "amount", .25, "dinar"), ("نص ريال", "amount", .5, "riyal")])
form(talk, "and a half", "short eight", "price", [("ثمن دولارات ونص", "amount", 8.5, "dollar"), ("ثمن دراهم ونص", "amount", 8.5, "dirham"), ("ثمن ونص درهم", "amount", 8.5, "dirham")])
form(talk, "and a half", "no coin", "price", [(f"{a(n)} {p}", "number", n + v, None) for n in halves for p, v in parts[:3]])
form(talk, "small money", "words", "price", [("خمسة دراهم وخمسين فلس", "amount", 5.5, "dirham"), ("ثلاثة دراهم وخمسة وعشرين فلس", "amount", 3.25, "dirham"), ("خمسة دنانير وخمسمية فلس", "amount", 5.5, "dinar"), ("ريالين وخمسين هللة", "amount", 2.5, "riyal"), ("5 دراهم و50 فلس", "amount", 5.5, "dirham")])
form(talk, "small money", "without its word", "price", [("خمسة دراهم وخمسين", "amount", 5.5, "dirham"), ("ثلاثة دراهم وخمسة وعشرين", "amount", 3.25, "dirham"), ("5 دراهم و50", "amount", 5.5, "dirham"), ("ريالين وخمسين", "amount", 2.5, "riyal")])
decimals = [1.5, 2.5, 3.75, 5.5, 8.5, 12.5, 2.25]
form(talk, "point", "digits", "price", dirham(decimals, str))
form(talk, "point", "words", "price", dirham([n for n in decimals if n > 2.9 or n < 1.6], lambda n: f"{a(int(n))} فاصلة {a(int(str(n).split('.')[1]))}"))
form(talk, "no coin", "words", "price", [(a(n), "number", n, None) for n in (15, 45, 99, 150, 500, 850, 1500, 2500, 7000, 12500, 90000)])
form(talk, "no coin", "digits", "price", [(commas(n), "number", n, None) for n in (15, 45, 99, 150, 500, 850, 1500, 2500, 7000, 12500, 90000)])
form(talk, "percent", "words", "percent", [(f"{a(n) if n > 1 else 'واحد'} {p}", "percent", n, None) for n in (1, 2, 3, 5, 7, 8, 10, 12, 13, 15, 18, 20, 25, 30, 33, 40, 50, 60, 70, 75, 80, 90, 99, 100) for p in (("بالمية", "في المية") if n != 100 else ("بالمية",))])
form(talk, "percent", "digits", "percent", [(f"{n}{p}", "percent", n, None) for n in (5, 7, 10, 15, 50, 100, 2.5, 12.5) for p in ("%", " بالمية", " في المئة")])
form(talk, "percent", "and a half", "percent", [(f"{a(n)} {p} بالمية", "percent", n + v, None) for n in (3, 5, 7, 12) for p, v in parts[:2]] + [(f"{a(n)} بالمية {p}", "percent", n + v, None) for n in (3, 5, 7, 12) for p, v in parts[:2]] + [("نص بالمية", "percent", .5, None)])
form(talk, "time", "hour", "time_at", [(AR_HOUR[h], "time", h * 60, None) for h in HOURS])
form(talk, "time", "hour, long form", "time_at", [(a(h), "time", h * 60, None) for h in HOURS if h > 2])
form(talk, "time", "hour, by its name", "time_at", [(w, "time", h * 60, None) for h, w in ((1, "الواحدة"), (2, "الثانية"), (3, "الثالثة"), (4, "الرابعة"), (5, "الخامسة"), (6, "السادسة"), (7, "السابعة"), (8, "الثامنة"), (9, "التاسعة"), (10, "العاشرة"), (11, "الحادية عشرة"), (12, "الثانية عشرة"))])
form(talk, "time", "hour, digits", "time_at", [(str(h), "time", h * 60, None) for h in HOURS] + [(other_digits(str(h), "ar"), "time", h * 60, None) for h in HOURS])
minutes = [("ونص", 30), ("وربع", 15), ("إلا ربع", -15), ("وثلث", 20), ("إلا ثلث", -20), ("وعشر", 10), ("وخمس", 5), ("إلا خمس", -5), ("إلا عشر", -10), ("ونص وخمس", 35), ("ونص إلا خمس", 25)]
form(talk, "time", "half past", "time_at", [(f"{AR_HOUR[h]} {p}", "time", clock(h, m), None) for p, m in minutes[:3] for h in HOURS] + [(f"{AR_HOUR[h]} {p}", "time", clock(h, m), None) for p, m in minutes[3:] for h in (3, 5, 9, 11)])
form(talk, "time", "half past, by its name", "time_at", [(f"{w} {p}", "time", clock(h, m), None) for h, w in ((3, "الثالثة"), (5, "الخامسة"), (8, "الثامنة"), (10, "العاشرة")) for p, m in (("والنصف", 30), ("والربع", 15), ("إلا ربعا", -15), ("إلا الربع", -15), ("والثلث", 20), ("وعشر دقائق", 10))])
form(talk, "time", "half past, digits", "time_at", [(f"{h} {p}", "time", clock(h, m), None) for p, m in minutes[:4] for h in (1, 3, 5, 8, 11, 12)])
form(talk, "time", "without the word hour", "alone", [(f"نجي {w} {AR_HOUR[h]}", "time", h * 60, None) for w in ("على", "قبل", "بعد") for h in (3, 5, 7, 9, 10)] + [(f"نجي {w} {AR_HOUR[h]} ونص", "time", h * 60 + 30, None) for w in ("على", "قبل", "بعد") for h in (3, 5, 7, 9, 10)])
form(talk, "time", "part of the day", "time_at", [(f"{AR_HOUR[h]} {w}", "time", h * 60, d) for h, w, d in ((9, "الصبح", "am"), (7, "الصبح", "am"), (5, "العصر", "pm"), (3, "العصر", "pm"), (8, "بالليل", "pm"), (10, "مساء", "pm"), (9, "صباحا", "am"))] + [(f"{AR_HOUR[h]} ونص {w}", "time", h * 60 + 30, d) for h, w, d in ((9, "الصبح", "am"), (5, "العصر", "pm"), (8, "بالليل", "pm"))])
form(talk, "time", "colon", "time_at", [(f"{h}:{m:02}", "time", h * 60 + m, None) for h in (3, 7, 11) for m in (0, 15, 30, 45)] + [(other_digits(f"{h}:{m:02}", "ar"), "time", h * 60 + m, None) for h in (3, 7, 11) for m in (0, 15, 30, 45)])
form(talk, "time", "dot", "time_at", [(f"{h}.{m}", "time", h * 60 + m, None) for h in (3, 7, 11) for m in (15, 30, 45)])
mon = MONTH["ar"]
days = [1, 2, 3, 5, 9, 10, 12, 15, 20, 21, 25, 27, 30]
form(talk, "date", "5 May, words", "date", [(f"{a(d)} {mon[m]}", "date", f"{d}-{m}", None) for i, d in enumerate(days) for m in {month(i), 5, 6}])
form(talk, "date", "5 May, digits", "date", [(f"{d} {mon[m]}", "date", f"{d}-{m}", None) for i, d in enumerate(days) for m in {month(i), 5, 6}])
form(talk, "date", "day 5 of May", "date", [(f"يوم {d} {mon[m]}", "date", f"{d}-{m}", None) for i, d in enumerate(days) for m in {month(i), 5}] + [(f"يوم {a(d)} {mon[m]}", "date", f"{d}-{m}", None) for i, d in enumerate(days) if d > 2 for m in {month(i), 5}])
form(talk, "date", "by its name", "date", [(f"{AR_TH[d]} من {mon[m]}", "date", f"{d}-{m}", None) for d in range(1, 11) for m in (month(d), 5)] + [(f"{w} من {mon[m]}", "date", f"{d}-{m}", None) for d, w in ((13, "الثالث عشر"), (15, "الخامس عشر"), (21, "الواحد والعشرين"), (25, "الخامس والعشرين"), (20, "العشرين")) for m in (1, 5)])
form(talk, "date", "day alone", "date", [(f"يوم {d}", "date", str(d), None) for d in days] + [(f"يوم {a(d)}", "date", str(d), None) for d in days if d > 2] + [(f"تاريخ {d}", "date", str(d), None) for d in days])
form(talk, "date", "month by its number", "date", [(f"يوم {a(d)} {a(m)}", "date", f"{d}-{m}", None) for d, m in ((5, 3), (15, 6), (20, 9))] + [(f"يوم {d} شهر {m}", "date", f"{d}-{m}", None) for d, m in ((5, 3), (15, 6), (20, 9))])
lengths = [("دقايق", "دقيقة", "minute", (5, 10, 15, 20, 30, 45)), ("ساعات", "ساعة", "hour", (3, 8, 12, 24)), ("أيام", "يوم", "day", (3, 5, 7, 10, 15, 30, 90)), ("أسابيع", "أسبوع", "week", (3, 6)), ("شهور", "شهر", "month", (3, 6, 9, 18)), ("سنوات", "سنة", "year", (3, 5, 10))]
form(talk, "length", "words", "length", [(f"{arabic(n, hour=n <= 10)} {many if n <= 10 else one}", "duration", n, y) for many, one, y, ns in lengths for n in ns])
form(talk, "length", "digits", "length", [(f"{n} {many if n <= 10 else one}", "duration", n, y) for many, one, y, ns in lengths for n in ns])
form(talk, "length", "two", "length", [(w, "duration", 2, y) for w, y in (("ساعتين", "hour"), ("يومين", "day"), ("أسبوعين", "week"), ("شهرين", "month"), ("سنتين", "year"), ("دقيقتين", "minute"))])
form(talk, "length", "and a half", "length", [(f"{one} {p}", "duration", 1 + v, y) for one, y in (("ساعة", "hour"), ("سنة", "year"), ("شهر", "month"), ("يوم", "day"), ("أسبوع", "week")) for p, v in parts[:3]] + [(f"{w} {p}", "duration", 2 + v, y) for w, y in (("ساعتين", "hour"), ("سنتين", "year"), ("شهرين", "month")) for p, v in parts[:2]]
     + [(f"{AR_HOUR[n]} {w} {p}", "duration", n + v, y) for n in (3, 5) for w, y in (("ساعات", "hour"), ("سنوات", "year"), ("شهور", "month")) for p, v in parts[:2]] + [(f"{AR_HOUR[n]} ونص {w}", "duration", n + .5, y) for n in (3, 5) for w, y in (("ساعات", "hour"), ("سنوات", "year"))] + [("نص ساعة", "duration", .5, "hour"), ("ربع ساعة", "duration", .25, "hour"), ("نص يوم", "duration", .5, "day"), ("ساعة إلا ربع", "duration", .75, "hour"), ("ثلث ساعة", "duration", 1 / 3, "hour")])
form(talk, "length", "and a half, digits", "length", [(f"{n} {w} {p}", "duration", n + v, y) for n in (3, 5) for w, y in (("ساعات", "hour"), ("سنوات", "year"), ("شهور", "month")) for p, v in parts[:2]] + [(f"{n} {w} و {p[1:]}", "duration", n + v, y) for n in (3, 5) for w, y in (("ساعات", "hour"), ("سنوات", "year")) for p, v in parts[:2]])
pairs = [(5, 10), (3, 4), (7, 8), (10, 15), (15, 20), (20, 30)]
two = lambda x, y, kind, u: [[kind, x, u], [kind, y, u]]
thing = lambda n: "أيام" if n <= 10 else "يوم"
form(talk, "range", "to, length", "length", [(f"من {arabic(x, hour=x <= 10)} إلى {arabic(y, hour=y <= 10)} {thing(y)}", two(x, y, "duration", "day")) for x, y in pairs] + [(f"من {x} إلى {y} {thing(y)}", two(x, y, "duration", "day")) for x, y in pairs] + [(f"{x}-{y} {thing(y)}", two(x, y, "duration", "day")) for x, y in pairs] + [(f"من {AR_HOUR[x]} ل{AR_HOUR[y]} {thing(y)}", two(x, y, "duration", "day")) for x, y in pairs[:3]])
form(talk, "range", "or, length", "length", [(f"{arabic(x, hour=x <= 10)} أو {arabic(y, hour=y <= 10)} {thing(y)}", two(x, y, "duration", "day")) for x, y in pairs])
form(talk, "range", "side by side, length", "length", [(f"{AR_HOUR[x]} {AR_HOUR[y]} أيام", two(x, y, "duration", "day")) for x, y in ((3, 4), (7, 8), (4, 5), (9, 10), (6, 7), (5, 6))])
form(talk, "range", "to, coin", "price", [(f"من {a(x)} إلى {a(y)} {coin('ar', y)[0]}", two(x, y, "amount", "dirham")) for x, y in pairs] + [(f"بين {a(x)} و{a(y)} {coin('ar', y)[0]}", two(x, y, "amount", "dirham")) for x, y in pairs] + [(f"بين {x} و{y} {coin('ar', y)[0]}", two(x, y, "amount", "dirham")) for x, y in pairs])
form(talk, "range", "thousand", "price", [(f"من {a(x)} إلى {a(y)} {'آلاف' if y <= 10 else 'ألف'} درهم", two(x * 1000, y * 1000, "amount", "dirham")) for x, y in pairs] + [(f"بين {a(x)} و{a(y)} {'آلاف' if y <= 10 else 'ألف'} درهم", two(x * 1000, y * 1000, "amount", "dirham")) for x, y in pairs])
form(talk, "range", "percent", "percent", [(f"من {a(x)} إلى {a(y)} بالمية", two(x, y, "percent", None)) for x, y in pairs] + [(f"{x} إلى {y} بالمية", two(x, y, "percent", None)) for x, y in pairs])
form(talk, "range", "hours", "alone", [(f"نفتح من {AR_HOUR[x]} {w}{AR_HOUR[y]}", two(x * 60, y * 60, "time", None)) for x, y in ((9, 5), (8, 6), (2, 4), (10, 12)) for w in ("إلى ", "ل", "لين ")] + [(f"نفتح من الساعة {x} إلى الساعة {y}", two(x * 60, y * 60, "time", None)) for x, y in ((9, 5), (8, 6), (2, 4))])
form(talk, "digit by digit", "words", "code", [(" ".join(AR_ONE[int(d)] for d in x), "code", x, None) for x in ("1234", "5507", "0133", "9042", "05512", "0551234567")])
both = [("نص مقدم ونص عند التسليم", [50, 50]), ("نص الحين ونص بعدين", [50, 50]), ("نص عند التوقيع ونص عند التسليم", [50, 50]), ("النص مقدم والنص عند التسليم", [50, 50]), ("ربع مقدم والباقي عند التسليم", [25]), ("ثلث مقدم وثلثين عند التسليم", [33.33, 66.67]), ("نص المبلغ مقدم", [50]), ("نصف المبلغ مقدما", [50]),
            ("نص المبلغ كاش ونص تحويل", [50, 50]), ("نص المبلغ عند الحجز ونص عند الوصول", [50, 50]), ("ربع المبلغ مقدم ونص عند التسليم وربع بعدين", [25, 50, 25])]
form(talk, "payment", "parts", "pay", [(t, [["percent", p, None] for p in ps]) for t, ps in both])
form(talk, "payment", "parts and a day", "pay", [("نص المبلغ اليوم ونص بكرة", [["percent", 50, None], ["day", "today", None], ["percent", 50, None], ["day", "tomorrow", None]]), ("ربع المبلغ اليوم ونص بكرة", [["percent", 25, None], ["day", "today", None], ["percent", 50, None], ["day", "tomorrow", None]])])
form(talk, "payment", "parts and a length", "pay", [("نص مقدم ونص بعد شهرين", [["percent", 50, None], ["percent", 50, None], ["duration", 2, "month"]]), ("نص بعد شهرين ونص عند التسليم", [["percent", 50, None], ["duration", 2, "month"], ["percent", 50, None]]), ("نص مقدم كاش ونص بعد أسبوعين", [["percent", 50, None], ["percent", 50, None], ["duration", 2, "week"]])])
form(talk, "payment", "half behind one month", "pay", [(f"{h} بعد {x} و{h} {z}", [["percent", p, None], ["percent", p, None]]) for h, p in (("نص", 50), ("ربع", 25)) for x in ("شهر", "أسبوع", "سنة") for z in ("عند التسليم", "بعدين")])
form(talk, "two numbers", "price and part", "pay", [(f"{n} درهم و{w} المبلغ مقدم", [["amount", v, "dirham"], ["percent", p, None]]) for n, v in (("5000", 5000), ("5,000", 5000), ("خمسة آلاف", 5000), ("800", 800)) for w, p in (("نصف", 50), ("نص", 50), ("ربع", 25))])
form(talk, "two numbers", "price and hour", "alone", [(f"{a(n)} درهم الساعة {AR_HOUR[h]}", [["amount", n, "dirham"], ["time", h * 60, None]]) for n, h in ((500, 6), (150, 9), (2000, 10))] + [(f"الساعة {AR_HOUR[h]}، {a(n)} درهم", [["time", h * 60, None], ["amount", n, "dirham"]]) for n, h in ((500, 6), (150, 9), (2000, 10))])
form(talk, "count", "words", "count", [(f"{arabic(n)} {'كراتين' if n <= 10 else 'كرتون'}", "number", n, None) for n in (3, 4, 5, 8, 10, 12, 15, 20, 50, 75)])
form(talk, "count", "digits", "count", [(f"{n} {'كراتين' if n <= 10 else 'كرتون'}", "number", n, None) for n in (3, 4, 5, 8, 10, 12, 15, 20, 50, 75)])
form(talk, "coin in front", "digits", "price", [(f"{w} {n}", "amount", v, u) for w, u in (("ريال", "riyal"), ("درهم", "dirham")) for n, v in (("500", 500), ("1,500", 1500), ("25,000", 25000))])

# ---------------------------------------------------------------- found on 28 December by reading other sentences, all kinds of talk
both_ends = lambda x, y, kind, u: [[kind, x, u], [kind, y, u]]
for talk in ("en", "ar-en", "ur-en"):
    c, u = coin(talk, 5)
    form(talk, "hundreds", "words and digits", "price", [(f"{EN[h]} hundred {n} {c}", "amount", h * 100 + n, u) for h, n in ((3, 50), (5, 20), (8, 75), (2, 15), (9, 99))])
    form(talk, "thousands", "words and digits", "price", [(f"{EN[h]} hundred {n} {c}", "amount", v, u) for h, n, v in ((2, "50,000", 250_000), (3, "20 thousand", 320_000), (1, "80,000", 180_000))])
    form(talk, "no coin", "ninety nine", "price", [(f"{EN[n]} ninety {EN[c]}", "number", n + .9 + c / 100, None) for n in (2, 4, 5, 7, 9) for c in (5, 9)])
    pre = "at " if talk == "ur-en" else ""
    form(talk, "time", "hour of the day and minutes", "time_at", [(f"{pre}{h} {m}", "time", v, None) for h, m, v in (("nineteen", "thirty", 1170), ("seventeen", "forty five", 1065), ("fourteen", "fifteen", 855), ("sixteen", "thirty", 990), ("twenty", "thirty", 1230))])
    form(talk, "time", "quarter of", "time_at", [(f"{pre}{a}quarter of {EN[h]}", "time", h * 60 - 15, None) for a in ("", "a ") for h in (3, 6, 8, 11)])
    form(talk, "length", "one or two", "length", [(f"{w} or two", both_ends(1, 2, "duration", y)) for w, y in (("an hour", "hour"), ("a day", "day"), ("a week", "week"), ("a month", "month"))])
    form(talk, "range", "with a comma", "price", [(f"{EN[x]}, {EN[y]} {w} {c}", both_ends(x * v, y * v, "amount", u)) for x, y in ((2, 3), (5, 6), (10, 15)) for w, v in (("hundred", 100), ("thousand", 1000)) if y < 10 or v == 1000])
    form(talk, "size and weight", "and a half", "count", [(f"{EN[n]} {w} and a half", "number", n + .5, None) for n in (2, 3, 5) for w in ("kilos", "metres", "tons", "boxes")])
    form(talk, "size and weight", "metres and centimetres", "count", [(f"{EN[n]} {w} {c}", "number", v, None) for n, w, c, v in ((2, "metres", "fifty", 2.5), (1, "metre", "eighty", 1.8), (3, "metres", "twenty", 3.2), (1, "meter", "seventy five", 1.75))])
    form(talk, "date", "third of the fifth", "date", [(f"the {EN_TH[d]} of the {EN_TH[m]}", "date", f"{d}-{m}", None) for d, m in ((3, 5), (4, 6), (10, 9))] + [(f"the {d} of the {m}", "date", v, None) for d, m, v in (("3rd", "5th", "3-5"), ("21st", "6th", "21-6"))])
talk = "ar"
form(talk, "hundreds", "words and digits", "price", [(f"{w} {n} درهم", "amount", v + n, "dirham") for w, v in (("ثلاثمية", 300), ("خمسمية", 500), ("ميتين", 200)) for n in (50, 25)])
form(talk, "length", "one or two", "length", [(f"{x} {y}", both_ends(1, 2, "duration", u)) for x, y, u in (("ساعة", "ساعتين", "hour"), ("يوم", "يومين", "day"), ("أسبوع", "أسبوعين", "week"), ("شهر", "شهرين", "month"), ("سنة", "سنتين", "year"))])
form(talk, "range", "one or two coins", "price", [(f"{x} {y}", both_ends(1, 2, "amount", u)) for x, y, u in (("درهم", "درهمين", "dirham"), ("ريال", "ريالين", "riyal"), ("دينار", "دينارين", "dinar"))])
form(talk, "range", "a hundred or two", "price", [(f"{x} {y} درهم", both_ends(v, 2 * v, "amount", "dirham")) for x, y, v in (("مية", "ميتين", 100), ("ألف", "ألفين", 1000))])
form(talk, "range", "with a comma", "price", [(f"{x}، {y} درهم", both_ends(v, w, "amount", "dirham")) for x, y, v, w in (("خمسة", "ستة آلاف", 5000, 6000), ("ثلاث", "أربع آلاف", 3000, 4000), ("عشرة", "خمستعش ألف", 10000, 15000))])
form(talk, "small money", "one coin and tens", "price", [(f"{x} {y}", "amount", 1 + v / 100, u) for x, u in (("درهم", "dirham"), ("ريال", "riyal"), ("بدرهم", "dirham"), ("بريال", "riyal")) for y, v in (("وخمسين", 50), ("وعشرين", 20), ("وخمسة وسبعين", 75))])
form(talk, "size and weight", "and a half", "count", [(f"{n} {w} ونص", "number", v + .5, None) for n, v in (("خمسة", 5), ("ثلاثة", 3), ("5", 5)) for w in ("كيلو", "متر", "طن")] + [(f"{w} ونص", "number", 1.5, None) for w in ("كيلو", "متر", "طن")])
form(talk, "size and weight", "metres and centimetres", "count", [(t, "number", v, None) for t, v in (("متر وثمانين", 1.8), ("متر وسبعين", 1.7), ("مترين وثلاثين", 2.3), ("كيلو وميتين", 1.2), ("كيلو وسبعمية", 1.7), ("طن وميتين", 1.2))])
form(talk, "two numbers", "how many for how much", "alone", [(f"{n} ب{w} درهم", [["number", v, None], ["amount", p, "dirham"]]) for n, v, w, p in (("ثلاثة", 3, "خمسين", 50), ("خمسة", 5, "مية", 100), ("عشرة", 10, "ميتين", 200), ("3", 3, "50", 50))])
form(talk, "payment", "three parts", "pay", [(t, [["percent", 33.33, None]] * 3 + more) for t, more in (("ثلث مقدم وثلث عند التوقيع وثلث عند التسليم", []), ("ثلث الحين وثلث بعد شهر وثلث عند التسليم", []),
     ("ثلث اليوم وثلث بكرة وثلث عند التسليم", [["day", "today", None], ["day", "tomorrow", None]]))])
for talk, sau, hazar, words, c in (("ur", "سو", "ہزار", UR, "روپے"), ("ur-Latn", "sau", "hazar", URL, "rupay")):
    comma = "،" if talk == "ur" else ","
    form(talk, "hundreds", "words and digits", "price", [(f"{words[h]} {sau} {n} {c}", "amount", h * 100 + n, "rupee") for h, n in ((3, 50), (5, 20), (8, 75), (2, 15))])
    form(talk, "hundreds", "the same for each", "price", [(f"{words[n]} {words[n]} {w} {c}", "amount", n * v, "rupee") for n in (2, 5, 3) for w, v in ((sau, 100), (hazar, 1000))])
    form(talk, "range", "with a comma", "price", [(f"{words[x]}{comma} {words[y]} {w} {c}", both_ends(x * v, y * v, "amount", "rupee")) for x, y in ((2, 3), (5, 6)) for w, v in ((sau, 100), (hazar, 1000))])
form("ur", "length", "one or two", "length", [(f"{x} {y}", both_ends(1, v, "duration", u)) for x, y, v, u in (("گھنٹہ", "دو گھنٹے", 2, "hour"), ("مہینہ", "دو مہینے", 2, "month"), ("ہفتہ", "دو ہفتے", 2, "week"), ("مہینہ", "ڈیڑھ مہینہ", 1.5, "month"), ("گھنٹہ", "ڈیڑھ گھنٹہ", 1.5, "hour"))])
form("ur-Latn", "length", "one or two", "length", [(f"{x} {y}", both_ends(1, v, "duration", u)) for x, y, v, u in (("ghanta", "do ghante", 2, "hour"), ("mahina", "do mahine", 2, "month"), ("hafta", "do hafte", 2, "week"), ("mahina", "dedh mahina", 1.5, "month"))])
form("ur-Latn", "two meanings", "saath, with", "alone", [(f"{w} ke saath {t}", facts) for w in ("aap", "un", "gaari") for t, facts in (("150 rupay", [["amount", 150, "rupee"]]), ("20 hazar rupay", [["amount", 20000, "rupee"]]), ("do sau rupay", [["amount", 200, "rupee"]]), ("5 log", [["number", 5, None]]))])

# ---------------------------------------------------------------- half, quarter, less a quarter, and what sounds like them, before hundred, thousand, lakh, million
talk = "ar"
big = [("ألف", 1000, 1), ("ألفين", 1000, 2), ("ثلاثة آلاف", 1000, 3), ("خمسة آلاف", 1000, 5), ("عشرين ألف", 1000, 20), ("مليون", 1_000_000, 1), ("مليونين", 1_000_000, 2), ("خمسة ملايين", 1_000_000, 5)]
form(talk, "and a half", "a thousand less a quarter", "price", [(f"{w} إلا ربع {c}", "amount", (n - .25) * s, u) for w, s, n in big for c, u in (("درهم", "dirham"), ("ريال", "riyal"), ("دولار", "dollar"))])
form(talk, "and a half", "a thousand less a quarter, no coin", "price", [(f"{w} إلا ربع", "number", (n - .25) * s, None) for w, s, n in big])
form(talk, "and a half", "a thousand in digits, and a part", "price", [(f"{w} {p} {c}", "amount", n + v * 1000, u) for w, n in (("3,000", 3000), ("3000", 3000), ("20,000", 20000), ("٣٠٠٠", 3000)) for p, v in (("ونص", .5), ("وربع", .25), ("إلا ربع", -.25)) for c, u in (("درهم", "dirham"), ("دولار", "dollar"))])
form(talk, "and a half", "a hundred and a part", "price", [(f"{w} {p} {c}", "amount", n + v * 100, u) for w, n in (("مية", 100), ("ميتين", 200), ("ثلاثمية", 300), ("300", 300)) for p, v in (("ونص", .5), ("وربع", .25), ("إلا ربع", -.25)) for c, u in (("درهم", "dirham"), ("ريال", "riyal"))])
the_unit = (("أدفع لك في الأسبوع {} ألف", 1000, "number", None), ("إيجار الأسبوع {} ألف ريال", 1000, "amount", "riyal"), ("في السنة {} ألف ريال", 1000, "amount", "riyal"), ("سعر الأسبوع {} ريال", 1, "amount", "riyal"))
form(talk, "two meanings", "the week, and twenty one", "alone", [(t.replace("{}", f"{one} و{AR_TENS[n // 10]}"), kind, n * by, u) for t, by, kind, u in the_unit for one in (("واحد",) if "الأسبوع" in t else ("وحدة", "واحدة")) for n in (21, 41)])
form(talk, "two meanings", "one year, and twenty days", "alone", [(t, [["duration", 1, one], ["duration", n, u]]) for t, one, n, u in (("سنة وحدة وعشرين يوم", "year", 20, "day"), ("سنة واحدة وثلاثين يوم", "year", 30, "day"), ("ساعة وحدة وعشرين دقيقة", "hour", 20, "minute"), ("أسبوع واحد وعشرين دقيقة", "week", 20, "minute"))])
form(talk, "two meanings", "each one, and twenty", "alone", [(t, [["amount", v, "riyal"], ["per", "day", None], ["number", 20, None]] if "ريال التوصيل" not in t else [["amount", v, "riyal"], ["amount", 20, "riyal"]]) for t, v in (("خمسين ريال في اليوم الواحد وعشرين للتوصيل", 50), ("ألفين ريال في اليوم الواحد وعشرين للسواق", 2000), ("خمسين ريال، الواحد وعشرين ريال التوصيل", 50))])
# "and a quarter" as engines write it: رُبع heard as أربعة, and "and a half" as .5
form(talk, "and a half", "a quarter heard as four", "price", [(f"{w} {c}", "amount", v, u) for w, v in (("204", 225), ("104", 125), ("2,004", 2250), ("2004", 2250), ("1,004", 1250), ("3,004", 3250), ("1,000,004", 1_250_000), ("3,000,004", 3_250_000), ("100.4", 125), ("5 ملايين و4", 5_250_000), ("200 و4", 225), ("5 ملايين و 4", 5_250_000), ("ميتين وأربع", 225)) for c, u in (("درهم", "dirham"), ("ريال", "riyal"), ("دولار", "dollar"))])
form(talk, "and a half", "a half written as .5", "price", [(f"{w} {c}", "amount", v, u) for w, v in (("1,000.5", 1500), ("1000.5", 1500), ("3,000.5", 3500), ("1,000,000.5", 1_500_000), ("2000 ونص", 2500), ("3,000 و5", 3500), ("1,000,000 و5", 1_500_000), ("3,005", 3500), ("100.5", 150), ("2,999.75", 2750)) for c, u in (("درهم", "dirham"), ("ريال", "riyal"))])
form(talk, "hundreds", "and four", "price", [(f"{w} درهم", "amount", v, "dirham") for w, v in (("مية وأربعة", 104), ("ميتين وأربعة", 204), ("ألفين وأربعة", 2004))])
form(talk, "small money", "in digits", "price", [(f"{w} درهم", "amount", v, "dirham") for w, v in (("100.50", 100.5), ("99.75", 99.75), ("150.5", 150.5), ("1,250.5", 1250.5), ("14", 14), ("1,504", 1504), ("154", 154))])
crore = lambda sau, hazar, lakh, crore: ((sau, 100), (hazar, 1000), (lakh, 100_000), (crore, 10_000_000))
for talk, scales, words, morning, siwa, quarter, c in (("ur", crore("سو", "ہزار", "لاکھ", "کروڑ"), UR, ("کل صبح", "آج صبح", "صبح"), ("ڈبے کے سوا", "اس کے سوا"), "سوا", "روپے"), ("ur-Latn", crore("sau", "hazar", "lakh", "crore"), URL, ("kal subah", "aaj subah", "subah"), ("dabbay ke siwa", "is ke siwa"), "sawa", "rupay")):
    many = [(f"{words[n]} {w}" if n > 1 else w, n, v) for w, v in scales for n in (1, 2, 3)]
    day = lambda m: [["day", "kal" if m == morning[0] else "today", None]] if " " in m else []
    form(talk, "two meanings", "subah, morning or a quarter more", "alone", [(f"{m} {t} {c}", day(m) + [["amount", n * v, "rupee"]]) for m in morning for t, n, v in many])
    form(talk, "two meanings", "subah, digits", "alone", [(f"{m} {n * v:,} {c}", day(m) + [["amount", n * v, "rupee"]]) for m in morning for t, n, v in many])
    form(talk, "two meanings", "apart from, or a quarter more", "alone", [(f"{m} {t} {c}", ([["not", "not", None]] if talk == "ur-Latn" else []) + [["amount", n * v, "rupee"]]) for m in siwa for t, n, v in many])
    form(talk, "and a quarter", "before every scale", "price", [(f"{quarter} {t} {c}", "amount", (n + .25) * v, "rupee") for t, n, v in many])
form("ur", "and a half", "other spellings", "price", [(f"{w} {t} روپے", "amount", v * by, "rupee") for w, v in (("ڈیڈھ", 1.5), ("ڈیرڑھ", 1.5), ("ڈھائ", 2.5), ("دھائی", 2.5), ("ڈائی", 2.5)) for t, by in crore("سو", "ہزار", "لاکھ", "کروڑ")])

# ---------------------------------------------------------------- one coin and its small money, two lengths, hours with a half, 400 without its alif
for talk in ("en", "ar-en", "ur-en"):
    coins = (("dollar", "dollar"), ("dirham", "dirham"), ("riyal", "riyal"))
    form(talk, "small money", "a coin and tens", "price", [(f"{one} {w} {t}", "amount", 1 + v / 100, u) for one in ("a", "one") for w, u in coins for t, v in (("fifty", 50), ("ninety nine", 99), ("twenty five", 25), ("ten", 10))])
    form(talk, "small money", "a coin and its cents", "price", [(f"{one} dollar and {t} cents", "amount", 1 + v / 100, "dollar") for one in ("a", "one") for t, v in (("fifty", 50), ("ten", 10), ("twenty five", 25), ("75", 75))])
    form(talk, "range", "hours, the first with a part", "time", [(f"from {a} and {p} {to} {b} {half}", [["time", h * 60 + m, None], ["time", k * 60, half]]) for a, b, h, k, half in ((5, 7, 5, 7, "pm"), (9, 11, 9, 11, "am"), ("five", "seven", 5, 7, "pm")) for p, m in (("a quarter", 15), ("quarter", 15), ("half", 30), ("a half", 30)) for to in ("to", "until", "till")])
    form(talk, "range", "hours, the second with a part", "time", [(f"from {a} {half} to {b} and {p}", [["time", h * 60, half], ["time", k * 60 + m, None]]) for a, b, h, k, half in ((5, 7, 5, 7, "pm"), (9, 11, 9, 11, "am")) for p, m in (("a quarter", 15), ("a half", 30))])
    form(talk, "thousands", "said twice", "price", [(f"{EN[n]} {EN[n]} thousand {coin(talk, 5)[0]}", "amount", n * 1000, coin(talk, 5)[1]) for n in (2, 5, 8)])
talk = "ar"
form(talk, "hundreds", "four hundred without its alif", "price", [(f"{w}{m} درهم", "amount", v + 400, "dirham") for w, v in (("", 0), ("ألف و", 1000), ("ألفين و", 2000), ("ثلاثة آلاف و", 3000), ("5 آلاف و", 5000)) for m in ("ربعمية", "ربعمئة", "ربعمائة", "أربعمية", "اربعمية")])
form(talk, "small money", "a coin and its fils", "price", [(t, "amount", v, u) for t, v, u in (("دينار وخمسمية فلس", 1.5, "dinar"), ("دينار ومية فلس", 1.1, "dinar"), ("دينار وميتين وخمسين فلس", 1.25, "dinar"), ("درهم وخمسين فلس", 1.5, "dirham"), ("بدرهم وخمسين فلس", 1.5, "dirham"), ("ريال وخمسة وسبعين هللة", 1.75, "riyal"), ("دولار و50 سنت", 1.5, "dollar"), ("دينار و 500 فلس", 1.5, "dinar"))])
one_and_more = (("سنة", "year", (("ستة أشهر", 6, "month"), ("شهرين", 2, "month"), ("عشرين يوم", 20, "day"), ("6 أشهر", 6, "month"))), ("شهر", "month", (("عشرة أيام", 10, "day"), ("أسبوعين", 2, "week"), ("15 يوم", 15, "day"))),
                ("أسبوع", "week", (("يومين", 2, "day"), ("ثلاثة أيام", 3, "day"))), ("يوم", "day", (("ثلاث ساعات", 3, "hour"), ("ساعتين", 2, "hour"))), ("ساعة", "hour", (("عشر دقائق", 10, "minute"), ("عشرين دقيقة", 20, "minute"), ("45 دقيقة", 45, "minute"))))
form(talk, "length", "one and a smaller one", "length", [(f"{x} و{y}", [["duration", 1, u], ["duration", n, v]]) for x, u, more in one_and_more for y, n, v in more])
form(talk, "length", "one, said, and a smaller one", "length", [(f"{x} {one} و{y}", [["duration", 1, u], ["duration", n, v]]) for x, u, one in (("سنة", "year", "واحدة"), ("سنة", "year", "وحدة"), ("شهر", "month", "واحد"), ("ساعة", "hour", "واحدة")) for y, n, v in {"year": (("ستة أشهر", 6, "month"),), "month": (("عشرة أيام", 10, "day"),), "hour": (("عشر دقائق", 10, "minute"),)}[u]])
form(talk, "length", "behind a word of time, one and a smaller one", "alone", [(f"{w} {x} و{y}", [["duration", 1, u], ["duration", n, v]]) for w in ("بعد", "خلال", "لمدة") for x, u, more in one_and_more for y, n, v in more[:1]])
form(talk, "range", "hours, the first with a part", "time", [(f"من {a} {p} {to} {b} {day}", [["time", h * 60 + m, None], ["time", k * 60, half]]) for a, b, h, k, day, half in (("خمسة", "سبعة", 5, 7, "مساء", "pm"), ("تسعة", "إحدعش", 9, 11, "الصبح", "am")) for p, m in (("ونص", 30), ("وربع", 15)) for to in ("إلى", "لين")])
form(talk, "payment", "a part, and an hour with a part", "pay", [(f"{h} {w}", [["percent", 50, None], ["time", 60 + m, None]]) for h in ("نص مقدم", "نص المبلغ الحين", "نص المبلغ كاش") for w, m in (("والتسليم الوحدة ونص", 30), ("ونلتقي الوحدة ونص", 30), ("والموعد الوحدة وربع", 15), ("والموعد الواحدة ونص", 30))])
form("ur", "length", "an hour and minutes", "length", [(f"گھنٹہ {t} منٹ", [["duration", 1, "hour"], ["duration", n, "minute"]]) for t, n in (("دس", 10), ("بیس", 20), ("پندرہ", 15), ("20", 20))])
form("ur-Latn", "length", "an hour and minutes", "length", [(f"ghanta {t} minute", [["duration", 1, "hour"], ["duration", n, "minute"]]) for t, n in (("das", 10), ("bees", 20), ("20", 20))])
for talk, morning, words, c in (("ur", ("آج صبح", "صبح"), (("ڈیڑھ لاکھ", 150_000), ("ساڑھے تین لاکھ", 350_000), ("ڈھائی سو", 250), ("ڈیڑھ ہزار", 1500), ("سوا لاکھ", 125_000)), "روپے"), ("ur-Latn", ("aaj subah", "subah"), (("dedh lakh", 150_000), ("saadhe teen lakh", 350_000), ("dhai sau", 250), ("sawa lakh", 125_000)), "rupay")):
    form(talk, "and a half", "behind subah", "alone", [(f"{m} {t} {c}", ([["day", "today", None]] if " " in m else []) + [["amount", v, "rupee"]]) for m in morning for t, v in words + tuple((f"{n:,}", n) for n in (125_000, 350_000, 150_000, 275_000))])

# ---------------------------------------------------------------- a whole number less, digits before مية, million in short, zeros said double
talk = "ar"
lesser = (("مليون إلا مية ألف", 900_000), ("مليون إلا ميتين ألف", 800_000), ("مليونين إلا خمسين ألف", 1_950_000), ("ألفين إلا ميتين", 1800), ("ثلاثة آلاف إلا ثلاثمية", 2700), ("5 آلاف إلا 200", 4800), ("5,000 إلا 100", 4900), ("مية ألف إلا خمسة آلاف", 95_000), ("مية إلا خمسة", 95))
form(talk, "thousands", "a whole number less", "price", [(f"{t} {c}", "amount", v, u) for t, v in lesser for c, u in (("درهم", "dirham"), ("ريال", "riyal"))])
form(talk, "thousands", "a whole number less, no coin", "price", [(t, "number", v, None) for t, v in lesser])
form(talk, "thousands", "less a small one", "price", [(t, "number", v, None) for t, v in (("مية ألف إلا خمسة", 95_000), ("خمسين ألف إلا ثلاثة", 47_000))])
form(talk, "hundreds", "digit and hundred behind a thousand", "price", [(f"{t} {j}{n} {m} درهم", "amount", v + n * 100, "dirham") for t, v in (("ألف", 1000), ("ألفين", 2000), ("2 ألف", 2000), ("ثلاثة آلاف", 3000)) for j in ("و", "و ") for n in (3, 5) for m in ("مية", "مئة")])
form(talk, "percent", "its word first", "pay", [(f"بالمية {t}", "percent", n, None) for t, n in (("خمسة", 5), ("عشرين", 20), ("30", 30))])
form(talk, "length", "two or more, less a smaller one", "length", [(t, [["duration", v, u], ["not", "not", None]]) for t, v, u in (("سنتين إلا شهر", 23, "month"), ("ثلاث سنوات إلا شهرين", 34, "month"), ("ساعتين إلا عشر دقائق", 110, "minute"))])
for talk in ("en", "ar-en", "ur-en"):
    form(talk, "million", "in short", "price", [(f"{n} {w} {c}", "amount", v, u) for n, v in (("1.2", 1_200_000), ("3", 3_000_000), ("2.5", 2_500_000)) for w in ("mil", "mill", "mln") for c, u in (("dollars", "dollar"), ("dirhams", "dirham"))])
    form(talk, "two meanings", "mil, a size and no million", "alone", [(t, "number", v, None) for t, v in (("take 5 mil of the syrup", 5), ("a 10 mil socket", 10), ("the 5 mill workers", 5))])
    form(talk, "million", "in short, no coin", "price", [(f"{n} mil", "number", v, None) for n, v in (("1.2", 1_200_000), ("3", 3_000_000), ("one point two", 1_200_000), ("five", 5_000_000))])
    form(talk, "million", "and the rest in short", "price", [(t, "number", v, None) for t, v in (("a million two", 1_200_000), ("two million five", 2_500_000), ("three million four hundred", 3_400_000))])
    form(talk, "small money", "a coin and a part", "price", [(f"a {w} and {p}", "amount", 1 + v, u) for w, u in (("dollar", "dollar"), ("dirham", "dirham")) for p, v in (("a quarter", .25), ("a half", .5), ("three quarters", .75))])
    form(talk, "small money", "a coin, and, tens", "price", [(f"{one} dollar and {t}", "amount", 1 + v / 100, "dollar") for one in ("a", "one") for t, v in (("fifty", 50), ("seventy five", 75), ("20", 20))])
    form(talk, "small money", "bucks", "price", [("a buck fifty", "amount", 1.5, "dollar"), ("two bucks fifty", "amount", 2.5, "dollar"), ("ten bucks", "amount", 10, "dollar"), ("fifty bucks", "amount", 50, "dollar")])
    form(talk, "small money", "a rate in two pieces", "alone", [(f"the {w} is at {t}", "number", v, None) for w in ("dollar", "euro") for t, v in (("three seventy five", 3.75), ("three sixty seven", 3.67), ("four twenty", 4.2))])
    form(talk, "small money", "a price for each, in two pieces", "price", [(f"{t} a {w}", [["number", v, None]] + ([["per", "piece", None]] if w == "piece" else [])) for w in ("piece", "kilo") for t, v in (("two fifty", 2.5), ("three fifty", 3.5), ("one seventy five", 1.75))])
    form(talk, "digits one by one", "double and triple", "alone", [(f"we need {t} boxes", "number", v, None) for t, v in (("three double zero", 300), ("three double five", 355), ("four double two", 422))])
    form(talk, "digits one by one", "triple", "alone", [(f"the number is {t}", "code", v, None) for t, v in (("two triple five", "2555"), ("one triple zero", "1000"))])
    form(talk, "thousands", "and some more", "price", [(f"{t} odd thousand {c}", "amount", v, u) for t, v in (("thirty", 30_000), ("fifty", 50_000), ("20", 20_000)) for c, u in (("dollars", "dollar"), ("dirhams", "dirham"))])
form("ur-Latn", "two meanings", "mil, got and no million", "alone", [(f"mujhe {t} mil gaye", "number", n, None) for t, n in (("5", 5), ("500", 500), ("5000", 5000))])

talk = "ar"
form(talk, "time", "minutes before the hour", "time_at", [(f"{h} إلا {m}", "time", clock(n, -v), None) for h, n in (("7", 7), ("10", 10), ("سبعة", 7), ("تسعة", 9)) for m, v in (("5", 5), ("10", 10), ("5 دقائق", 5), ("خمسة", 5), ("خمسة وعشرين دقيقة", 25))])
form(talk, "time", "minutes before the hour, no word for it", "alone", [(f"{w} {h} إلا {m}", "time", clock(n, -v), None) for w in ("نلتقي", "بوصل") for h, n in (("7", 7), ("8", 8), ("سبعة", 7), ("تسعة", 9)) for m, v in (("5", 5), ("5 دقائق", 5), ("خمسة", 5), ("خمس دقائق", 5), ("عشرة", 10))])
form(talk, "two meanings", "only, and nothing less", "alone", [(f"{w} {a} إلا {b}", [["not", "not", None], ["number", x, None], ["number", y, None]]) for w in ("ما دفع من", "ما وصلنا من", "لم يدفع من") for a, b, x, y in (("الخمسة آلاف", "ألفين", 5000, 2000), ("5000", "2000", 5000, 2000), ("10,000", "3,000", 10_000, 3000), ("مية ألف", "عشرين ألف", 100_000, 20_000))])
form(talk, "length", "one, less a smaller one", "length", [(t, [["not", "not", None], ["duration", v, u]]) for t, v, u in (("شهر إلا يومين", 28, "day"), ("ساعة إلا عشر دقائق", 50, "minute"), ("سنة إلا شهرين", 10, "month"))])
form(talk, "length", "the first or the last one, and a smaller one", "alone", [(f"{w} شهر و{t}", "duration", v, u) for w in ("أول", "آخر", "نفس") for t, v, u in (("عشرة أيام", 10, "day"), ("أسبوعين", 2, "week"))])
form(talk, "small money", "in its coin, and a part", "price", [(f"{c} {p}", "amount", 1 + v, u) for c, u in (("بدرهم", "dirham"), ("بريال", "riyal"), ("بدولار", "dollar")) for p, v in (("ونص", .5), ("وربع", .25))] + [("بدينار وخمسمية فلس", "amount", 1.5, "dinar"), ("بريال وخمسين هللة", "amount", 1.5, "riyal")])
form(talk, "range", "hours, the second with a part, in one word", "alone", [(f"من {a} {d} ل{b} {p}", [["time", h * 60, half], ["time", k * 60 + m, None]]) for a, d, b, h, k, half in (("تسعة", "الصبح", "خمسة", 9, 5, "am"), ("ثمانية", "الصبح", "أربعة", 8, 4, "am")) for p, m in (("ونص", 30), ("وربع", 15))])
form(talk, "thousands", "in two pieces, the ones first", "price", [(f"{o} و{t} درهم", "amount", (o + n) * by, "dirham") for o in (3, 5, 8) for t, n, by in (("40,000", 40, 1000), ("60,000", 60, 1000), ("40 ألف", 40, 1000), ("20", 20, 1))])
form(talk, "thousands", "in two pieces, the hundreds first", "price", [(f"{h} و{t} درهم", "amount", h * by + n, "dirham") for h in (100, 200) for t, n, by in (("3,000", 3000, 1000), ("50,000", 50_000, 1000), ("20 ألف", 20_000, 1000), ("40", 40, 1))] + [("100 و8 و40,000 درهم", "amount", 148_000, "dirham"), ("3 و100,000 درهم", "amount", 103_000, "dirham")])
form(talk, "thousands", "with its zeros apart", "price", [(f"{n}{g}000 درهم", "amount", n * 1000, "dirham") for n in (5, 48, 120) for g in (". ", " .", ", ")])
form(talk, "time", "digits, and the minutes in digits", "time_at", [(f"الساعة {h} و{m}{w}", "time", clock(h, m), None) for h in (5, 8, 11) for m, w in ((10, ""), (30, ""), (45, ""), (20, " دقيقة"))])
for talk, w in (("ur", (("سال", "year", (("چھ مہینے", 6, "month"),)), ("مہینہ", "month", (("دس دن", 10, "day"),)), ("گھنٹہ", "hour", (("دس منٹ", 10, "minute"),)))), ("ur-Latn", (("saal", "year", (("cheh mahine", 6, "month"),)), ("mahina", "month", (("das din", 10, "day"),))))):
    form(talk, "length", "one, and a smaller one", "length", [(f"{x} {'اور' if talk == 'ur' else 'aur'} {y}", [["duration", 1, u], ["duration", n, v]]) for x, u, more in w for y, n, v in more])
for talk, c, u in (("en", "dollars", "dollar"), ("ur", "روپے", "rupee")):
    form(talk, "thousands", "with its zeros apart", "price", [(f"{n}{g}000 {c}", "amount", n * 1000, u) for n in (5, 48, 120) for g in (". ", " .")])

# as engines write سوا, ڈیڑھ and ساڑھے
form("ur", "and a quarter", "as engines write it", "price", [(f"{w} {t} روپے", "amount", (n + .25) * v, "rupee") for w in ("صبح", "سوال", "سوات", "سوار", "سو") for t, n, v in (("ہزار", 1, 1000), ("لاکھ", 1, 100_000), ("کروڑ", 1, 10_000_000), ("دو سو", 2, 100), ("تین سو", 3, 100), ("تین ہزار", 3, 1000), ("تین لاکھ", 3, 100_000), ("تین کروڑ", 3, 10_000_000), ("دو ملین", 2, 1_000_000), ("ایک بلین", 1, 1_000_000_000)) if (w, t) != ("سو", "تین ہزار")])
form("ur", "and a quarter", "in one word", "price", [(f"{w}{c}", "amount", 125_000, "rupee") for w in ("سوالاکھ", "سوالاک") for c in (" روپے", " روپیہ")])
form("ur", "and a half", "as engines write it", "price", [("ڈیل ہزار روپے", "amount", 1500, "rupee"), ("سالے سات سو روپے", "amount", 750, "rupee"), ("سالہ سات لاکھ روپے", "amount", 750_000, "rupee"), ("سالے تین ہزار روپے", "amount", 3500, "rupee"), ("ساہے پانچ لاکھ روپے", "amount", 550_000, "rupee"), ("ساہے پانچ ہزار روپے", "amount", 5500, "rupee"), ("سالے دو ملین روپے", "amount", 2_500_000, "rupee")])

# ---------------------------------------------------------------- known mistakes: they stay, and why
KNOWN: dict[str, dict] = {}


# ---------------------------------------------------------------- play
def lines_of(table: dict):
    """(form, words, text, what the reader must find) for every form, value and frame."""
    for f in table["forms"]:
        for words, facts in f["said"]:
            for frame in table["frames"][f["lang"]][f["frame"]]:
                text, before, behind = (frame + [[], []])[:3]
                yield f, words, text.replace("{}", words), (facts, [*before, *behind])


def same(got: list, want: list) -> bool:
    close = got[1] == want[1] if isinstance(got[1], str) or isinstance(want[1], str) else abs(got[1] - want[1]) < 0.006
    return got[0] == want[0] and close and got[2] == want[2]


def without_its_kind(got: list, want: list) -> bool:
    """11 for eleven o'clock, 500 for 500 dollars, 21 for the twenty first: the right number, and nobody says what it is."""
    if got[0] == want[0]:
        return got[1] == want[1] and got[2] is None
    if got[0] != "number" or isinstance(got[1], str):
        return False
    said = want[1].split("-")[0] if want[0] == "date" else want[1]
    return str(said).isdigit() and int(said) == got[1] if isinstance(said, str) else abs(said - got[1] * (60 if want[0] == "time" else 1)) < 0.006


def judge(clear: list, asked: list, wanted: tuple) -> str:
    """`wanted`: what the form says, and what its frame says as well (a weekday). Lost is a part of it, the second half of a payment."""
    said, beside = wanted
    left, plain = [(own, list(w)) for own, facts in ((True, said), (False, beside)) for w in facts], 0
    for fits in (same, without_its_kind):
        for got in list(clear):
            if (hit := next((w for w in left if fits(got, w[1])), None)) is not None:
                left.remove(hit)
                clear = [x for x in clear if x is not got]
                plain += fits is without_its_kind
    if clear:
        return "wrong"
    if asked:
        return "asks"
    return "lost" if left and sum(own for own, _ in left) < len(said) else "nothing" if left or plain else "right"


def read(dump: str, rows: list) -> list:
    x = "".join(json.dumps({"op": "settle", "lang": f["lang"], "ear1": text, "ear2": text}, ensure_ascii=False) + "\n" for f, _, text, _ in rows)
    out = [json.loads(y)["out"] for y in subprocess.run([dump], input=x, capture_output=True, text=True, check=True).stdout.splitlines()]
    assert len(out) == len(rows)
    result = []
    for o in out:
        facts = [(f[0], (f[1] or f[2])[:3]) for f in o["facts"] if (f[1] or f[2])[0] != "yesno"]
        result.append(([f for state, f in facts if state == "clear"], [f for state, f in facts if state != "clear"]))
    return result


def table(dump: str | None = None) -> dict:
    about = ("Every way to say a number, in Arabic, Urdu, English and the two mixed kinds of talk, with its right answer. Made by tools/madad-bench/number_forms.py, never by hand. "
             "A form is written into each frame of its language ({}); both ears get the same right words. No form may be wrong and sure, unless it stands under known with its reason. "
             "`said`: the words and their facts; where a form has one kind of fact, it stands in `fact` and the words have only their value. `answers`: how many of its lines are "
             "right, ask, say nothing, lose a number, are wrong and sure. Arabic and Urdu still need a check by native speakers.")
    t = {"version": 1, "about": about, "frames": FRAMES, "known": KNOWN, "forms": FORMS}
    if dump:
        rows = list(lines_of(t))
        count = Counter((f["id"], judge(clear, asked, wanted)) for (f, _, _, wanted), (clear, asked) in zip(rows, read(dump, rows)))
        t["forms"] = [{**short(f), "answers": [count[f["id"], a] for a in ANSWERS]} for f in FORMS]
    return t


def short(f: dict) -> dict:
    kinds = {(facts[0][0], facts[0][2]) if len(facts) == 1 else None for _, facts in f["said"]}
    if len(kinds) > 1 or None in kinds:
        return f
    return {**{k: v for k, v in f.items() if k != "said"}, "fact": list(kinds.pop()), "said": [[words, facts[0][1]] for words, facts in f["said"]]}


def write(dump: str) -> None:
    t = table(dump)
    head = json.dumps({k: v for k, v in t.items() if k != "forms"}, ensure_ascii=False, indent=1)[:-2]
    body = ",\n".join("  " + json.dumps(f, ensure_ascii=False, separators=(",", ":")) for f in t["forms"])
    text = f"{head},\n \"forms\": [\n{body}\n ]\n}}\n"
    assert json.loads(text) == json.loads(json.dumps(t))
    for p in PLACES:
        p.write_text(text, encoding="utf-8")
    print(len(FORMS), "forms,", sum(len(f["said"]) for f in FORMS), "ways to say a number,", sum(sum(f["answers"]) for f in t["forms"]), "lines")


def play(dump: str, page: str | None) -> None:
    t = table()
    rows = list(lines_of(t))
    count: dict[str, Counter] = OrderedDict((f["id"], Counter()) for f in t["forms"])
    first: dict[str, dict] = {f["id"]: {} for f in t["forms"]}
    for (f, _, text, wanted), (clear, asked) in zip(rows, read(dump, rows)):
        answer = judge(clear, asked, wanted)
        count[f["id"]][answer] += 1
        first[f["id"]].setdefault(answer, (text, clear))
    say = []
    for talk, name in TALK_NAMES.items():
        mine = [(i, n) for i, n in count.items() if i.split(".")[0] == talk]
        total = sum((n for _, n in mine), Counter())
        say += [f"\n## {name}: {sum(total.values())} lines, " + ", ".join(f"{total[k]} {'WRONG AND SURE' if k == 'wrong' else k}" for k in ANSWERS), "", "| form | right | asks | nothing | lost | WRONG AND SURE | the first wrong or lost one |", "|---|---|---|---|---|---|---|"]
        for i, n in mine:
            bad = first[i].get("wrong") or first[i].get("lost")
            shown = f"{bad[0]} → {', '.join(' '.join(str(v) for v in x if v is not None) for x in bad[1])}" if bad else ""
            say.append(f"| {i.split('.', 1)[1].replace('.', ' · ')} | " + " | ".join(str(n[k] or "") for k in ANSWERS) + f" | {shown} |")
    text = "\n".join(say)
    if page:
        Path(page).write_text(text.strip() + "\n", encoding="utf-8")
        text = "\n".join(x for x in say if x.startswith("\n##") or x.startswith("| ") and any(x.split(" | ")[k].strip() for k in (4, 5)))
    print(text)


def show(dump: str, name: str, only: str | None) -> None:
    rows = [r for r in lines_of(table()) if r[0]["id"].startswith(name)]
    for (f, _, text, wanted), (clear, asked) in zip(rows, read(dump, rows)):
        answer = judge(clear, asked, wanted)
        if only in (None, answer):
            facts = lambda xs: ", ".join(" ".join(str(v) for v in x if v is not None) for x in xs) or "-"
            print(f"{answer:8} {text}   => clear: {facts(clear)}  asks: {facts(asked)}   [{facts([*wanted[0], *wanted[1]])}]")


if __name__ == "__main__":
    command, rest = (sys.argv[1] if len(sys.argv) > 1 else ""), sys.argv[2:]
    if command == "write":
        write(rest[0])
    elif command == "play":
        play(rest[0], rest[1] if len(rest) > 1 else None)
    elif command == "show":
        show(rest[0], rest[1], rest[2] if len(rest) > 2 else None)
    else:
        print(__doc__)
