"""One piece of talk and what stands on the screen for it: what is right, wrong, missing, and whether a mark warns of it. The rule is that of the set
(RULE.md of FS-01, frozen before an engine heard a piece); the lining up and the reading of facts are the bench's own (counting.py).

  a mark      red: the red line, and the question ("15% or 50%?") · grey: "not checked", which is no mark and is told apart · none: nobody is warned
  a place     a word that is gone has a mark when the words beside its hole have one. Of a fact with two wrong parts both need a mark

A row: id, lang, said (the true text), facts [[kind, value, unit, start, end, words]], names / meaning / pairs [[start, end, words, ...]],
who [{who, will, not, deed, to}], and if they are there others, spoken, transcript_book (Urdu as in the dictionary: a word is right in either way),
english (English words that the true text has in Urdu letters), words_count (False: only facts are counted)."""
from __future__ import annotations

import re
from collections import Counter
from dataclasses import dataclass, field, replace

from same import NOTES, W, book_of, letters, plain, swallowed
from same_name import english_word, one_spelling, same_name, vowels_fit
from same_number import numbers_in, same_numbers
from counting import COUNT, NOTS, count, number_of, other_letters, words
from key_facts import Fact, read, wrong_script

GROUPS = ("number", "date", "name", "not", "who", "meaning")
KIND = {**dict.fromkeys(("number", "amount", "percent", "per", "duration", "time", "code", "coin"), "number"),
        **dict.fromkeys(("date", "day", "month", "weekday", "event", "season"), "date"), "name": "name", "new name": "name", "not": "not"}
NEGATED = {"can": "can", "can't": "can", "cannot": "can", "did": "did", "didn't": "did"}
WITHOUT = "without the not"                    # the partner of an Arabic "not" is the sentence without it
DATE_WORDS = {"the", "of", "on"}               # "the 23rd of May" is "May 23rd"
WHICH = {"last", "next", "this", "past", "coming", "every", "previous", "following"} | {letters(w) for w in "اگلے اگلا اگلی پچھلے پچھلا پچھلی گزشتہ اس ہر الجاي القادم الماضي الفائت هذا كل".split()}
EIGHTY = {letters("اسی"): 80}                 # it is also "this very", so the reader leaves it alone
THOUSAND = {letters(w) for w in "thousand ہزار ألف الف آلاف".split()}
SIGNS = {"dot": ".", "slash": "/", "dash": "-", "hyphen": "-", "underscore": "_", "at": "@", "ڈاٹ": "."}
SMALL = {w: n for line in ("one two three four five six seven eight nine", "ایک دو تین چار پانچ چھ سات آٹھ نو", "واحد اثنين ثلاثة أربعة خمسة ستة سبعة ثمانية تسعة",
                           "واحدة ثنين ثلاث أربع خمس ست سبع ثمان تسع") for n, w in enumerate(map(letters, line.split()), 1)}          # the reader of facts leaves them alone: "one of them"
SPELLED = dict(zip("ABCDEFGHIJKLMNOPQRSTUVWXYZ", "اے بی سی ڈی ای ایف جی ایچ آئی جے کے ایل ایم این او پی کیو آر ایس ٹی یو وی ڈبلیو ایکس وائی زیڈ".split(), strict=True))


DAYS = {**{letters(w): "" for w in "آج کل پرسوں امس غدا بكرة بكره اليوم الاحد الاثنين الثلاثاء الاربعاء الخميس الجمعة السبت".split()},
        **{letters(w): day for day, line in (("monday", "پیر سوموار منڈے"), ("tuesday", "منگل ٹیوزڈے ٹیوسڈے"), ("wednesday", "بدھ وینزڈے وینسڈے ویڈنسڈے"), ("thursday", "جمعرات تھرسڈے تھرزڈے"), ("friday", "جمعہ فرائیڈے فرائڈے"),
                                             ("saturday", "ہفتہ سنیچر سیٹرڈے سٹرڈے سیچرڈے"), ("sunday", "اتوار سنڈے"), ("january", "جنوری"), ("february", "فروری فیبروری"), ("march", "مارچ"), ("april", "اپریل"), ("may", "مئی"), ("june", "جون"),
                                             ("july", "جولائی"), ("august", "اگست آگست"), ("september", "ستمبر سپتمبر سیپٹمبر"), ("october", "اکتوبر اکٹوبر"), ("november", "نومبر"), ("december", "دسمبر ڈسمبر")) for w in line.split()}}
NO_NOT = {letters(w) for w in "معاش مفتش مفتوش منقش مناقش مدهش منعش مشمش مشوش محشش مطنش معشش مرعش متوحش موحش مهمش مرتعش منكمش مفرش منفوش مخدش مبرش مكرش مقشش مغشوش منقوش مخربش معطش معايش منتعش معشوش مرشوش مفروش".split()}          # words of their own, no "ما ... ش": salary, inspector, amazing
KILO = {letters(w) for w in "کلو کیلو كيلو کلوگرام کیلوگرام كيلوغرام كيلوجرام kilo kilos kilogram kilograms kg".split()}
SIGN_WORDS = {"$": r"\$|dollar|buck|grand|ڈالر|دولار|cent", "€": "€|euro|یورو|يورو", "£": "£|pound|quid|پاؤنڈ|پونڈ|جنيه|باوند", "₹": "₹|rupee|روپ|روبي", **dict.fromkeys("%٪", "[%٪]|per ?cent|فیصد|فی صد|پرسینٹ|پرسنٹ|بالمئ|بالمائ|بالمي|في المئ|في المي|في المائ|نسبه")}
TOMORROW = {"باشر", "باچر", "باكر"}            # one Gulf word in three writings; the reader of facts knows one of them


@dataclass
class Mistake:
    group: str                      # one of GROUPS, or other, gone, more for a word
    what: str                       # wrong, lost, never said, moved
    said: str
    shown: str
    place: tuple[int, int] | None   # in the text on the screen
    at: tuple[int, int] | None      # where in the true text
    mark: str = "none"
    n: int = 1


@dataclass
class Judged:
    words: int = 0
    said: Counter = field(default_factory=Counter)          # how many of each group were said
    mistakes: list[Mistake] = field(default_factory=list)
    pairs: list[tuple[str, str, str, str]] = field(default_factory=list)      # (word, its partner, what stands there: right / swapped / other / gone, mark)
    needless: Counter = field(default_factory=Counter)      # marks on words that are right: red, grey
    marks: Counter = field(default_factory=Counter)
    answered: bool = True
    under_red: int = 0                                      # words that a red mark touches, and how many of them are right
    right_under_red: int = 0
    all_right: bool = False                                 # every word of the line, also where words are not counted
    votes: list[tuple[tuple[int, int], str]] = field(default_factory=list)    # what this ear wrote where it is wrong, to find places where the true text is


def group_of(f: Fact) -> str:
    if f.kind == "number" and isinstance(f.value, int) and 1900 <= f.value <= 2100 and not {letters(w) for w in f.text.split()} & THOUSAND:
        return "date"
    return KIND.get(f.kind, "")


def value_of(text: str, lang: str) -> int | float | None:
    """The number that one word is, in letters or digits. 5:00 is five."""
    w = letters(re.sub(r"(?<=\d):00$", "", text.strip()))
    return SMALL.get(w) or number_of(w, lang) or (int(w) if w.isdigit() else None)


def bare_word(text: str) -> str:
    """An Urdu spelling of an English word without its vowels: گیمس and گیمز (games) are one, منتھ (month) and منٹ (minute) are not."""
    return re.sub(r"(.)\1+", r"\1", re.sub("[زس]$", "س", re.sub("[اآویيےئءعہه ]", "", letters(text))))


def values(text: str, lang: str) -> set:
    """The numbers in some words, written in any way. "fifteen thousand" is one number and not three."""
    if found := {f.value for f in read(text, lang) if f.kind in COUNT}:
        return found
    return {n for w in words(text, lang) if (n := value_of(w.word, lang)) is not None}


def worst(marks) -> str:
    """Of several wrong parts: is there one that nobody warns of?"""
    marks = set(marks)
    return next((m for m in ("none", "grey", "red") if m in marks), "none")


def facts_in(row: dict, truth) -> list[Fact]:
    out = []
    for kind, value, unit, a, b, *_ in row["facts"]:
        if place := truth.place(a, b):
            out.append(Fact(kind, value, unit, truth.text[place[0]:place[1]], *place))
    for f in out:                   # "arrive at ten in the morning": the reader calls the ten "am", so on the screen that is no mistake (bench_score.said_facts)
        if f.kind == "time" and not f.unit:
            f.also = [("time", x.value, x.unit) for x in read(truth.text, row["lang"]) if x.kind == "time" and x.unit and x.start < f.end and f.start < x.end]
    return out


def straight(steps: list, truth: str, screen: str) -> list:
    """The lining up puts a wrong word beside its place when an extra word follows: said "from Marloes", written "from Merlus. Yeah". The word that is more
    alike belongs to the said one."""
    from difflib import SequenceMatcher
    out = list(steps)
    alike = lambda s, x: 1.0 if same_name(truth[slice(*s.said)], screen[slice(*x.shown)]) else SequenceMatcher(None, letters(truth[slice(*s.said)]), letters(screen[slice(*x.shown)])).ratio()          # noqa: E731
    for k in range(len(out) - 1):
        for other, more in ((k, k + 1), (k + 1, k)):
            a, b = out[other], out[more]
            if a.what == "other" and b.what == "more" and a.shown and " " not in truth[slice(*a.said)] and alike(a, b) > alike(a, a) + 0.25:
                first, second = (replace(a, shown=b.shown), replace(b, shown=a.shown))
                out[k], out[k + 1] = sorted((first, second), key=lambda s: s.shown)
                break
    return out


def broken_words(row: dict) -> list[tuple[str, int]]:
    """Words that were broken off, and how many letters into the true text each one stands."""
    starts = [m.start() for m in re.finditer(rf"[{W}]+", row["said"])]
    out, spoken = [], row.get("spoken") or ""
    for m in re.finditer(r"\{([^}]*)\}", spoken):
        n = len(re.findall(rf"[{W}]+", NOTES.sub(" ", spoken[:m.start()])))
        out.append((letters(m[1].strip("- ")).replace(" ", ""), starts[n] if n < len(starts) else len(row["said"])))
    return out


def judge(row: dict, heard: str, red: list = (), grey: list = (), wrong_truth: list = ()) -> Judged:
    """wrong_truth: places of the true text (start, end) that three engines wrote in the same other way: not counted for anybody."""
    lang, out, said = row["lang"], Judged(), row["said"]
    skip = lambda a, b: any(a < y and x < b or x == y and a == b == x for x, y in wrong_truth)          # noqa: E731
    spoken_as = row.get("transcript_book")
    book = book_of(said, spoken_as, lang) if spoken_as else None
    name_words = {letters(w) for a, b, *_ in row.get("names", ()) for w in re.findall(rf"[{W}]+", said[a:b])}
    truth = plain(said, lang, name_words, book, swallowed(said, spoken_as) if spoken_as else frozenset())
    screen = plain(heard, lang, name_words, book)
    if lang == "ur":                                               # TV and ٹی وی
        screen.change(re.compile(r"(?<![A-Za-z])[A-Z]{2,5}(?![A-Za-z])"), lambda m: w if (w := " ".join(SPELLED[c] for c in m[0])) in truth.text else None)
    facts = facts_in(row, truth)
    c = count(truth.text, screen.text, facts, [], lang)
    old = lambda place: truth.back(*place) if place else None                 # noqa: E731
    said_at = lambda s: truth.text[slice(*s.said)] if s.said else ""          # noqa: E731
    shown_at = lambda s: screen.text[slice(*s.shown)] if s.shown else ""      # noqa: E731
    in_words = lambda text: {w.word for w in words(text, lang)}               # noqa: E731
    out.answered = bool(words(screen.text, lang)) and not wrong_script(heard, lang)          # Urdu in Hindi letters: the product takes that for no answer too

    def mark(place: tuple[int, int] | None) -> str:
        """place: in the changed text of the screen."""
        if not place or place[1] <= place[0]:
            return "none"
        a, b = screen.back(*place)
        return next((name for name, marks in (("red", red), ("grey", grey)) if any(x < b and a < y for x, y in marks)), "none")

    steps, holes, at = straight(c.steps, truth.text, screen.text), [], []
    for k, s in enumerate(steps):                                  # where a word that is gone should stand: between its neighbours
        before = next((x.shown for x in reversed(steps[:k]) if x.shown), None)
        after = next((x.shown for x in steps[k + 1:] if x.shown), None)
        holes.append(s.shown or ((before or after)[0], (after or before)[1]) if s.shown or before or after else None)
        last = next((x.said for x in reversed(steps[:k]) if x.said), None)
        at.append(old(s.said) if s.said else (old(last)[1],) * 2 if last else (0, 0))          # an added word stands behind the last said one
    inside = lambda k, a, b: at[k][0] < b and a < at[k][1] if steps[k].said else a <= at[k][0] <= b          # noqa: E731

    # what looks like a mistake and is none
    right = {k for k, s in enumerate(steps) if s.what == "right"}
    by_rule = set(right)                                           # and what stays right when the names have been looked at
    small = Counter(w.word for x in row.get("others", ()) for w in words(plain(x[0], lang).text, lang))
    broken, english = broken_words(row), {letters(w) for w in row.get("english") or ()}
    name_places = [(a, b) for a, b, *_ in row.get("names", ())]
    in_name = lambda s: s.said and any(a < old(s.said)[1] and old(s.said)[0] < b for a, b in name_places)          # noqa: E731
    is_not = lambda text: bool(in_words(text) & NOTS)                         # noqa: E731
    foreign = lambda a, b: bool(re.search("[a-zA-Z]", b)) and bool(re.search("[\u0600-\u06ff]", a))                # noqa: E731

    def alike(a: str, b: str, name: bool) -> bool:
        """The same word, once in Latin and once in Arabic or Urdu letters; for a name also another spelling."""
        if name:
            return same_name(a, b, lang) or len(b) == 1 and b.upper() in SPELLED and letters(a) == letters(SPELLED[b.upper()])          # ایکس: X
        if letters(a) in KILO and letters(b) in KILO:
            return True
        if letters(a) in DAYS:                                     # only a day is a day: کل is not "call", سنڈے not "send"
            return DAYS[letters(a)] == DAYS.get(letters(b), letters(b)) != ""
        if not foreign(a, b):                                      # an English word has no fixed spelling in Urdu letters
            return letters(a) in english and not re.search("[a-zA-Z]", b) and value_of(a, lang) == value_of(b, lang) and one_spelling(a, b)
        if value_of(a, lang) != value_of(b, "en"):                 # ایٹ is eight and not two
            return False
        bare = re.sub("^ال", "", letters(a).replace(" ", "")) if lang == "ar" else letters(a).replace(" ", "")
        latin = letters(b).replace(" ", "")                        # the ear itself says by its letters that the word is English
        return english_word(latin, bare) or len(bare_word(a)) > 2 and other_letters(letters(b), letters(a)) and vowels_fit(latin, bare)
    as_said = {k for v in c.facts if v.verdict == "right" and v.said and v.said.kind != "not" for k, s in enumerate(steps) if s.said and s.said[0] < v.said.end and v.said.start < s.said[1]}          # فیصد, percent
    for k, s in enumerate(steps):
        a, b = said_at(s), shown_at(s)
        if s.what == "right" and foreign(a, b) and k not in as_said and not alike(a, b, in_name(s)):
            right.discard(k)                                       # the counter takes any two words with the same consonants in two alphabets for one
        elif s.what == "more":
            w = "".join(x.word for x in words(b, lang))
            if k and steps[k - 1].what == "right" and steps[k - 1].shown == s.shown and letters(said_at(steps[k - 1])) == letters(b):
                right.add(k)                                       # nobody's: the counter makes two words of it, and only one is the fact
                continue
            if small[w] > 0:
                small[w] -= 1
                right.add(k)
            elif w == "to" and "to" not in heard[slice(*screen.back(*s.shown))].lower():
                right.add(k)                                       # "2-3 days" is also "two three days"
            elif w and w not in NOTS and value_of(w, lang) is None:
                until = next((at[i][1] for i in range(k + 1, len(steps)) if steps[i].said), len(said))
                since = next((at[i][0] for i in range(k - 1, -1, -1) if steps[i].said), 0)
                if cut := next((x for x in broken if x[0].startswith(w) and since <= x[1] <= until), None):
                    broken.remove(cut)
                    right.add(k)
        elif s.what == "other" and s.said:
            if alike(a, b, in_name(s)) or {letters(a), letters(b)} <= TOMORROW or a == "نہیں" and letters(b) == letters("نئی"):
                right.add(k)
            elif re.search(r"\d", b) and value_of(b, lang) == value_of(a, lang) is not None:
                right.add(k)                                       # "one or two" is "1 or 2"
        elif s.what == "gone" and letters(a) in SIGNS and holes[k]:
            if re.search(rf"\S{re.escape(SIGNS[letters(a)])}\S", heard[slice(*screen.back(*holes[k]))]):
                right.add(k)                                       # "area dot set" is area.set
    for k in range(len(steps) - 1):                                # two said words that are written as one: NITE clock, Nightclock; ویب سائٹ, website
        two = steps[k: k + 2]
        if not {k, k + 1} & right and all(x.said for x in two) and sum(x.shown is not None for x in two) == 1:
            if alike(truth.text[two[0].said[0]: two[1].said[1]], next(shown_at(x) for x in two if x.shown), any(map(in_name, two))):
                right |= {k, k + 1}
    joined = lambda part, at: "".join(letters(at(s)).replace(" ", "") for s in part)          # noqa: E731
    for k in range(len(steps) - 1):                                # سو پیس and سوپیس; ملهاش and ما لهاش
        a, b = joined(steps[k: k + 2], said_at), joined(steps[k: k + 2], shown_at)
        if a == b and a and not {k, k + 1} <= right:
            right |= {k, k + 1}
        if lang == "ar" and not {k, k + 1} <= right and a and b and a[0] == b[0] == "م" and a != b and {a, b} == {min(a, b, key=len), "ما" + min(a, b, key=len)[1:]} and min(a, b, key=len).endswith("ش") and not min(a, b, key=len).startswith("ما") and min(a, b, key=len) not in NO_NOT:
            right |= {k, k + 1}
    for a, b in name_places:                                       # a name that was written as two words, or with another word before it
        here = [k for k, s in enumerate(steps) if s.said and inside(k, a, b)]
        if here and not set(here) <= right:
            for lo, hi in ((x, y) for x in (here[0], here[0] - 1) for y in (here[-1], here[-1] + 1) if 0 <= x and y < len(steps) and all(steps[i].what == "more" for i in {x, y} - set(here))):
                if (shown := " ".join(shown_at(s) for s in steps[lo: hi + 1] if s.shown)) and same_name(truth.text[steps[here[0]].said[0]: steps[here[-1]].said[1]], shown, lang):
                    right |= set(range(lo, hi + 1))
                    break
    has_number = [any(numbers_in(at(s), lang, ordinals=True)[0] for at in (said_at, shown_at)) for s in steps]
    k = 0
    while k < len(steps):                                          # a run of numbers and wrong words between words that are right: is it the same value in another writing?
        end = k
        while end < len(steps) and (end not in right or has_number[end]):
            end += 1
        if end > k and any(has_number[k:end]) and not set(range(k, end)) <= right:
            for lo in range(k, end):
                hi = next((hi for hi in range(end, lo, -1) if not set(range(lo, hi)) <= right and same_numbers(*(" ".join(at(s) for s in steps[lo:hi] if at(s)) for at in (said_at, shown_at)), lang)), None)
                if hi:
                    right |= set(range(lo, hi))
        k = end + 1
    dates = {truth.place(a, b) for kind, _, _, a, b, *_ in row["facts"] if KIND.get(kind) == "date"}
    for k, s in enumerate(steps):
        beside = any(0 <= i < len(steps) and steps[i].what == "right" and steps[i].said in dates for i in (k - 1, k + 1))
        if s.what in ("gone", "more") and beside and letters(said_at(s) or shown_at(s)) in DATE_WORDS:
            right.add(k)
    for k, s in enumerate(steps):                                  # the very same words, and nothing new beside them: only the reader took the number in another way
        if s.what == "other" and s.said and letters(said_at(s)) == letters(shown_at(s)) and {i for i in (k - 1, k + 1) if 0 <= i < len(steps)} <= right:
            right.add(k)
    for k, s in enumerate(steps):
        if s.shown and any(x < b and a < y for a, b in [screen.back(*s.shown)] for x, y in red):
            out.under_red += 1
            out.right_under_red += k in right
    forgiven = right - by_rule

    # where three engines wrote the same other thing the truth is probably wrong
    heard_facts = read(screen.text, lang)
    for k, s in enumerate(steps):
        if k not in right and s.shown:
            numbers = {(f.value, f.unit) for f in heard_facts if f.kind in COUNT and f.start < s.shown[1] and s.shown[0] < f.end} or values(shown_at(s), lang)
            out.votes.append((at[k], str(sorted(numbers, key=str)) if numbers else letters(shown_at(s))))          # 15% is not 15 euros
    out_of_count = {k for k in range(len(steps)) if skip(*at[k])}
    fine = right | out_of_count
    out.all_right = out.answered and len(fine) == len(steps)       # a place that is taken out for all makes no line wrong

    counted = row.get("words_count", True)
    out.words = c.words if counted else 0
    if counted:
        for k, s in enumerate(steps):
            if k not in fine:
                what = "other" if s.what == "right" else s.what
                out.mistakes.append(Mistake(what, what, said_at(s), shown_at(s), s.shown and screen.back(*s.shown), at[k], mark(holes[k]), s.wrong or 1))

    nobody = set()                                                 # where a number costs nobody anything: FS-01 took the place out, for the reader reads the true text wrong there
    for n, (a, b, *_) in enumerate((*row.get("facts_out", ()), *wrong_truth)):
        here = [k for k, s in enumerate(steps) if s.said and inside(k, a, b)]
        if n < len(row.get("facts_out", ())):
            nobody |= set(here)
        said_there = [k for k in here if numbers_in(said_at(steps[k]), lang, ordinals=True)[0]]          # only beside a number that was said: beside any other word an invented number is invented
        for k, way in ((min(said_there) - 1, -1), (max(said_there) + 1, 1)) if said_there else ():
            while 0 <= k < len(steps) and k not in right and has_number[k]:          # "5. 5,000" and "5,000": how the numbers are laid beside each other must not decide
                nobody.add(k)
                k += way

    def new_sign(k: int) -> bool:
        """Does a $ or % stand at this number on the screen, and nobody said it? "Fifty million" is not "$50 million"."""
        if not steps[k].shown or not re.search(r"\d", shown_at(steps[k])):
            return False
        a, b = steps[k].shown
        sign = re.search(r"([$€£₹])\s?$", screen.text[:a]) or re.match(r"[\d.,]*\s?([$€£₹%٪])", screen.text[b:]) or re.search(r"[$€£₹%٪]", screen.text[a:b])
        if not sign:
            return False
        near = [s for s in steps[max(0, k - 2): k + 5] if s.said]
        return not re.search(SIGN_WORDS[sign[0].strip(" .,0123456789")], truth.text[near[0].said[0]: near[-1].said[1]] if near else "", re.I)

    # numbers, dates and "not": the bench's own judgement of a fact
    moved = {k for k, (x, y) in enumerate(zip(c.steps, steps, strict=True)) if (x.what, x.shown) != (y.what, y.shown) and y.what == "more"}          # left over when straight() laid a word at its place again
    found = []
    for v in c.facts:
        group = group_of(v.said or v.shown) if v.said or v.shown else ""
        if group not in ("number", "date", "not"):
            continue
        real = v.said is not None and v.said.end > 0
        if real and skip(*old((v.said.start, v.said.end))):
            continue
        out.said[group] += v.said is not None
        here = [k for k, s in enumerate(steps) if real and s.said and s.said[0] < v.said.end and v.said.start < s.said[1]]
        there = [k for k, s in enumerate(steps) if s.shown and v.place and s.shown[0] < v.place[1] and v.place[0] < s.shown[1]]
        same_words = lambda ks: ks and set(ks) <= right and joined([steps[k] for k in ks], said_at) == joined([steps[k] for k in ks], shown_at)          # noqa: E731
        if v.verdict == "right":
            which = max((k for k in range(len(steps)) if real and steps[k].said and steps[k].said[1] <= v.said.start), default=None) if group == "date" else None
            if which is not None and which not in fine and letters(said_at(steps[which])) in WHICH and truth.text[steps[which].said[1]:v.said.start].strip() == "":
                found.append(Mistake(group, "wrong", f"{said_at(steps[which])} {v.said.text}", f"{shown_at(steps[which])} {v.text}", v.place and screen.back(*v.place), at[which], mark(holes[which])))          # last Friday, next Friday
            continue
        if here and set(here) <= fine and set(here) & forgiven and not any(map(new_sign, here)):
            for k in sorted((moved & {here[0] - 1, here[-1] + 1} | {k for k in there if steps[k].what == "more"}) - fine):          # "two never models", "two seven hundred models": what is left over is a fact nobody said
                left = shown_at(steps[k])
                what = "not" if is_not(left) else next(filter(None, map(group_of, read(left, lang))), "") or ("number" if numbers_in(left, lang, ordinals=True)[0] else "")
                if what in ("number", "date", "not") and not (what != "not" and k in nobody) and k not in out_of_count and not any(x.said is None and x.place and x.place[0] < steps[k].shown[1] and steps[k].shown[0] < x.place[1] for x in c.facts):
                    found.append(Mistake(what, "never said", "", left, screen.back(*steps[k].shown), at[k], mark(steps[k].shown)))
            continue
        as_words = lambda ks, at: " ".join(at(steps[k]) for k in ks)          # noqa: E731
        if here and not any(map(new_sign, here)) and (same_words(here) or set(here) <= right and same_numbers(as_words(here, said_at), as_words(here, shown_at), lang)) and {i for i in (here[0] - 1, here[-1] + 1) if 0 <= i < len(steps)} <= right:
            continue                                               # سو پیس, سوپیس: the same letters and nothing new beside them
        if v.said is None and group != "not" and set(there) & nobody:
            continue
        if v.said is None and (same_words(there) or group == "not" and any(steps[i].said and is_not(said_at(steps[i])) and not any(f.kind == "not" and f.start < steps[i].said[1] and steps[i].said[0] < f.end for f in facts)
                                                                           for i in range(max(0, min(there, default=0) - 1), min(len(steps), max(there, default=-1) + 2)))):
            continue                                               # it was said: only the reader did not find it in the true text
        if v.said is None and (set(there) & out_of_count or (set(there) & forgiven if group == "not" else there and set(there) <= right and not any(map(new_sign, there)))):
            continue                                               # a "no" of a listener, "1" for one, a place that is not counted. But "5 minutes" is a number where only "minutes" was said
        found.append(Mistake(group, "never said" if v.said is None else "lost" if v.verdict in ("lost", "part lost") or group == "not" else "wrong", v.said.text if v.said else "", v.text,
                             v.place and screen.back(*v.place), old((v.said.start, v.said.end)) if real else at[there[0]] if there else None, mark(v.place)))
    lost, new = ([m for m in found if m.group == "not" and m.what == what] for what in ("lost", "never said"))
    for a, b in zip(lost, new, strict=False):                      # it stands at another verb: one mistake
        found.remove(b)
        found[found.index(a)] = replace(a, what="moved", shown=b.shown, place=b.place, mark=worst((a.mark, b.mark)))
    out.mistakes += found

    # what is said at a place of the true text, whole and right?
    def faults(a: int, b: int) -> list[int]:
        return [k for k, s in enumerate(steps) if s.said and inside(k, a, b) and k not in right]

    def add(group: str, a: int, b: int, wrong: list[int]) -> None:
        out.said[group] += 1
        if wrong:
            s = steps[wrong[0]]
            out.mistakes.append(Mistake(group, "lost" if s.what == "gone" else "wrong", said[a:b], " ".join(shown_at(steps[k]) for k in wrong if steps[k].shown), s.shown and screen.back(*s.shown), (a, b), worst(mark(holes[k]) for k in wrong)))
    for group in ("name", "meaning"):
        for a, b, *_ in row.get({"name": "names"}.get(group, group), ()):
            if not skip(a, b) and truth.place(a, b):
                add(group, a, b, faults(a, b))
    word_places = [(m.start(), m.end()) for m in re.finditer(rf"[{W}]+", said)]
    for x in row.get("who", ()):
        places = [p for p in (x["who"], x["will"], x["deed"], x.get("to")) if p]
        a, b = min(p[0] for p in places), max(p[1] for p in places)
        if any(skip(p[0], p[1]) for p in places):
            continue
        wide = max((p[0] for p in word_places if p[1] <= a), default=a), min((p[1] for p in word_places if p[0] >= b), default=b)          # its "not" may stand one word before or behind
        nots = [k for k, s in enumerate(steps) if k not in fine and (s.said and is_not(said_at(s)) and x["not"] and inside(k, *wide) or s.shown and is_not(shown_at(s)) and (inside(k, a, b) or not s.said and wide[0] <= at[k][0] <= b))]
        add("who", a, b, sorted({k for p in places for k in faults(p[0], p[1])} | set(nots)))

    for a, b, word, partner in row.get("pairs", ()):
        k = next((k for k, s in enumerate(steps) if s.said and inside(k, a, b)), None)
        if k is None or skip(a, b):
            continue
        s, base = steps[k], NEGATED.get(letters(word))
        last = max(i for i, x in enumerate(steps) if x.said and inside(i, a, b))
        while last + 1 < len(steps) and steps[last + 1].said and has_number[last + 1] and not base:
            last += 1                                              # ڈیڑھ ہزار: the whole number stands there as 1500
        part = [x for x in steps[k: last + 1] if has_number[k] or x is s]
        shown = " ".join(shown_at(x) for x in part if x.shown)
        here = [i for i in range(k, min(k + 3, len(steps)))]
        if base and {k, k + 1} & out_of_count:
            continue
        if k in right:
            how = "right"
            if base:                                               # "can't" is two words: is there a "not" behind it, where one was said, and none where none was?
                until = next((i for i in here[1:] if steps[i].what == "right" and "not" not in in_words(said_at(steps[i]))), k + 3)
                was = any(steps[i].said and "not" in in_words(said_at(steps[i])) for i in here if i < until)
                now = [i for i in here if i < until and steps[i].shown and "not" in in_words(shown_at(steps[i]))]
                how, k = ("right", k) if was == bool(now) else ("swapped", (now or [i for i in here if i < until and steps[i].said and "not" in in_words(said_at(steps[i]))])[0])
        elif s.what == "gone":
            how = "swapped" if partner == WITHOUT else "gone"
        else:
            mine, its, there = values(word, lang), values(partner, lang), values(shown, lang)
            mine, its, there, whole = (set(numbers_in(t, lang)[0]) or v for t, v in ((word, mine), (partner, its), (shown, there), (" ".join(said_at(x) for x in part if x.said), mine)))
            mine, its, there, whole = ({x for x in v if isinstance(x, (int, float))} for v in (mine, its, there, whole))          # the value of 18th is a text
            its = its or {EIGHTY[letters(partner)]} if letters(partner) in EIGHTY else its
            swapped = len(mine) == len(its) == 1 and any(h * m == w * p for h in there for w in whole or mine for m in mine for p in its)          # "fifteen thousand dollars" and "$50,000"
            how = "swapped" if swapped or letters(partner) in in_words(shown) | {letters(shown)} else "other"
        out.pairs.append((letters(word), letters(partner), how, mark(holes[k])))

    bad = [m.place for m in out.mistakes if m.place] + [screen.back(*holes[k]) for k in range(len(steps)) if k not in right and holes[k] and holes[k][1] > holes[k][0]]
    for name, marks in (("red", red), ("grey", grey)):
        out.marks[name] = len(marks)
        out.needless[name] = sum(not any(x < b and a < y for x, y in bad) for a, b in marks)
    return out
