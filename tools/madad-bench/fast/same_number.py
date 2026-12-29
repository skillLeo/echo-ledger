"""The numbers in some words, however they are written: "three hundred and seventy five thousand point two one" is 375,000.21 and الف مليون is a thousand
millions. The app's reader takes many of these in pieces; here only the value counts, so an ear is not blamed for writing it whole."""
from __future__ import annotations

import re
from itertools import takewhile

import same  # noqa: F401  (it finds the bench)
from counting import letters, number_of

UNITS = {letters(w): n for line, first in (("واحد اثنان ثلاثه اربعه خمسه سته سبعه ثمانيه تسعه عشره", 1), ("واحده اثنين ثلاث اربع خمس ست سبع ثماني تسع عشر", 1), ("احدي اثنا", 1), ("احد اثني", 1), ("احد ثنين", 1),
                                           ("ایک دو تین چار پانچ چھ سات آٹھ نو دس", 1), ("one two three four five six seven eight nine ten", 1), ("zero", 0), ("صفر", 0), ("زیرو", 0)) for n, w in enumerate(line.split(), first)}
HALVES = {letters("ڈیڑھ"): 1.5, letters("ڈھائی"): 2.5, letters("اڑھائی"): 2.5}
HUNDRED = {letters(w) for w in "hundred سو ہنڈریڈ مئه مئة مائه مايه ميه مية".split()}
SCALES = {letters(w): n for n, line in ((1000, "thousand ہزار تھاؤزنڈ الف الفا الاف آلاف"), (100_000, "lakh لاکھ"), (1_000_000, "million ملین مليون ملايين مليونا"), (10_000_000, "crore کروڑ"), (1_000_000_000, "billion ارب مليار بليون")) for w in line.split()}
TWO = {letters(w): n for n, line in ((200, "مئتين مئتان ميتين مايتين"), (2000, "الفين الفان"), (2_000_000, "مليونين مليونان مليوني")) for w in line.split()}
POINT = {letters(w) for w in "point فاصله فصاله فاصل نقطه اعشاریہ پوائنٹ".split()}
PART = {letters("ساڑھے"): 0.5, letters("سوا"): 0.25, letters("پونے"): -0.25}
AND = {letters(w) for w in "and و اور".split()}
ORDINAL = {letters(w): n for line, first in (("اولي ثانيه ثالثه رابعه خامسه سادسه سابعه ثامنه تاسعه عاشره", 1), ("اول ثاني ثالث رابع خامس سادس سابع ثامن تاسع عاشر", 1),
                                             ("پہلی دوسری تیسری چوتھی پانچویں چھٹی ساتویں آٹھویں نویں دسویں", 1), ("پہلا دوسرا تیسرا چوتھا پانچواں چھٹا ساتواں آٹھواں نواں دسواں", 1), ("پہلے دوسرے تیسرے چوتھے", 1)) for n, w in enumerate(line.split(), first)}
WORD = re.compile(r"\d+(?:[,٬]\d{3})+(?:\.\d+)?|\d+(?:\.\d+)?|[^\W\d_]+(?:[\u064b-\u0652]+[^\W\d_]*)*")


def ordinal(w: str, lang: str) -> int | None:
    """العاشرة, بارہویں. Only against digits: "third" is not three."""
    w = letters(w)
    if w in ORDINAL:
        return ORDINAL[w]
    if lang == "ar" and w.startswith("ال"):
        return ORDINAL.get(w[2:])
    if lang == "ur" and (m := re.fullmatch(f"(.+?)({'|'.join(map(letters, ('ویں', 'واں', 'وی')))})", w)):
        n = number_of(m[1], lang) or number_of(m[1] + letters("ہ"), lang)
        return n if isinstance(n, int) else None
    return None


def numbers_in(text: str, lang: str, ordinals: bool = False) -> tuple[list[float], str]:
    """The values, and the letters of all other words."""
    found, rest, total, cur, have, scale, plus, before = [], [], 0, 0, False, 10**12, 0.0, ""
    tokens = WORD.findall(re.sub("[\u06f0-\u06f9\u0660-\u0669]", lambda m: str(int(m[0])), text))

    def flush() -> None:
        nonlocal total, cur, have, scale, plus
        if have:
            found.append(round(float(total + cur), 6))
        total, cur, have, scale, plus = 0, 0, False, 10**12, 0.0
    k = 0
    while k < len(tokens):
        t = tokens[k]
        w = letters(t)
        bare = w[1:] if lang == "ar" and len(w) > 2 and w[0] == "و" else w
        bare = bare[2:] if lang == "ar" and bare[:2] == "ال" and (bare[2:] in UNITS or bare[2:] in SCALES or bare[2:] in HUNDRED) else bare
        k += 1
        if t[0].isdigit():
            v = float(t.replace(",", "").replace("٬", ""))
            if have and not (cur == 0 and v < scale):
                flush()
            cur, have = cur + v, True
        elif bare in POINT and have and (digits := "".join(takewhile(bool, (x if x.isdigit() and len(x) == 1 else DIGITS.get(letters(x), "") for x in tokens[k: k + 6])))) and (lang != "ar" or digits[0] == "0" or len(digits) > 1):
            cur += float(f"0.{digits}")                            # one point zero five
            k += len(digits)
            if k < len(tokens) and letters(tokens[k]) not in SCALES:
                flush()
        elif bare in POINT and have and (tail := list(takewhile(lambda x: letters(x) not in SCALES, tokens[k: k + 3]))) and (part := numbers_in(" ".join(tail), lang)[0]):
            n = next(n for n in range(1, len(tail) + 1) if numbers_in(" ".join(tail[:n]), lang)[0] == part[:1])          # the words of the first number behind the point
            cur += float(f"0.{int(part[0])}")
            k += n
            if k < len(tokens) and letters(tokens[k]) not in SCALES:          # 3.8 million goes on
                flush()
        elif bare in PART:
            flush()
            plus = PART[bare]
        elif bare in SCALES or bare in TWO and TWO[bare] >= 1000 or number_of(bare, lang) in SCALES.values():
            if plus and not have:
                cur, plus = 1 + plus, 0.0
            v, two = (TWO[bare], True) if bare in TWO else (SCALES.get(bare) or number_of(bare, lang), False)
            if two:
                if have and scale <= v:
                    flush()
                total += v
            elif cur:
                total = total + cur * v if v < scale or not total else (total + cur) * v
            else:
                total = total * v if total else v
            cur, have, scale = 0, True, v
        elif bare in HUNDRED or bare in TWO:
            if plus and not have:                                  # سوا سو is 125, پونے سو 75
                cur, plus = 1 + plus, 0.0
            if bare in TWO:
                if cur:
                    flush()
                cur += 200
            elif 0 < cur < 100:
                cur *= 100
            else:
                if cur:
                    flush()
                cur += 100
            have = True
        elif (v := HALVES.get(bare) or UNITS.get(bare, number_of(bare, lang))) is not None and isinstance(v, (int, float)) and v < 100:
            low = cur % 100
            joins = not have or low == 0 or v < 10 and low >= 20 and low % 10 == 0 or lang == "ar" and 0 < low < 10 and (v >= 20 and v % 10 == 0 or v == 10 and bare != letters("عشره"))
            if not joins or v == 0 and have:
                flush()
            cur, have, plus = cur + v + plus, True, 0.0
        elif (v := number_of(bare, lang)) is not None:
            flush()
            cur, have = v, True
            flush()
        elif w in AND and have:
            pass
        elif ordinals and (v := ordinal(t, lang)) is not None:
            flush()
            found.append(float(v))
        elif lang == "ur" and before[:1].isdigit() and letters(t) in map(letters, ("ویں", "واں", "وی")):
            pass                                                   # 12ویں
        else:
            flush()
            rest.append(w)
        before = t
    flush()
    return found, "".join(rest)


DIGITS = {letters(w): str(n) for line in ("zero one two three four five six seven eight nine", "زیرو ون ٹو تھری فور فائیو سکس سیون ایٹ نائن", "صفر ایک دو تین چار پانچ چھ سات آٹھ نو",
                                             "صفر واحد اثنين ثلاثه اربعه خمسه سته سبعه ثمانيه تسعه") for n, w in enumerate(line.split())} | {"oh": "0", "o": "0", letters("او"): "0", letters("فائو"): "5"}
TIMES = {letters(w): n for w, n in (("double", 2), ("ڈبل", 2), ("triple", 3), ("ٹرپل", 3))}


def digit_by_digit(text: str) -> str | None:
    """"double five three" is 553. None: there is another word in it, or it is shorter than three digits."""
    out, times = "", 1
    for w in map(letters, WORD.findall(text)):
        if w in TIMES and times == 1:
            times = TIMES[w]
        elif w in DIGITS:
            out, times = out + times * DIGITS[w], 1
        else:
            return None
    return out if len(out) > 2 and times == 1 else None


def same_numbers(said: str, shown: str, lang: str) -> bool:
    """The same values in the same order, and every other word the same."""
    if (one := digit_by_digit(said)) and re.fullmatch(r"[\d,٬ .-]+", shown.strip()):
        return one == re.sub(r"\D", "", shown)
    if " to " not in said:
        shown = re.sub(r"(\d) to (?=\d)", r"\1 ", shown)          # 2-4 people, two four people
    if said.strip() and shown.strip() and re.search(r"\d", said + shown):
        a, b = (numbers_in(t, lang, ordinals=True) for t in (said, shown))
    else:
        a, b = (numbers_in(t, lang) for t in (said, shown))
    if not a[0] or a[1] != b[1]:
        return False
    if a[0] == b[0]:
        return True
    x, year = a[0], b[0][0] if len(b[0]) == 1 else 0               # nineteen ninety is 1990, three fifty is 350; but two three is not 23, and fifteen twenty (people) not 1520
    pair = lang == "en" and not set(map(letters, WORD.findall(said))) & AND and len(x) == 2 and all(v == int(v) and v < 100 for v in x) and x[1] >= 10
    return pair and (x[0] < 10 or 1100 <= year < 2100 and x[0] >= 17) and year == 100 * x[0] + x[1]
