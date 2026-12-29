"""How the bench counts one line: what was said, what stands on the screen, where the red lines are.

Both texts are lined up once, and words and facts are counted in that one line-up. In it every fact is one word, whatever way it is written:
"fifteen percent", "15 percent" and "15%" are the same word. So one price gives one result, two prices that changed places are two wrong
prices, and a "not" that moved to another word is one that is lost and one that nobody said.

What becomes of a fact that was said:
  right        it stands there. "red": it still wears a red line, so it is right, but not usable yet
  marked       it does not stand there, and a red line stands at that place
  wrong        another value stands there and nobody is warned. A lost "not" is wrong too: the sentence now says the opposite
  part lost    the value is right, but its unit is gone ("9,000" for "9,000 riyals", "5" for "5 pm"), and nobody is warned
  lost         no value stands there, and nobody is warned
And what stands there though nobody said it:
  never said   without a red line. An added "not" turns the meaning round just like a lost one (with a red line: marked)

The facts that were said are known: we chose them, or a person wrote them down. The reader only finds what stands on the screen. It judges here
and is judged itself, so its mistakes must not count for or against the caption: when it reads the shown words wrong and the same words of the
true sentence wrong in the same way, the caption is right and the reader is not. Such a fact is right, but "not understood". So is an English one
that stands there in Arabic or Urdu letters in a spelling the reader does not know: a person who reads "ڈیسمبر 19" knows the day."""
from __future__ import annotations

import math
import re
import unicodedata
from dataclasses import dataclass, field, replace
from functools import lru_cache
from itertools import product

from common import key_facts
from new_sentences import NAMES
from key_facts import DATA, Fact, tokens

COUNT = {"amount", "percent", "number", "duration", "time", "date", "code"}
UNWARNED = ("wrong", "never said")                   # what a user takes for right and is not
GONE = ("lost", "part lost")
DANGEROUS = ("amount", "percent", "coin", "not")

# ---------------------------------------------------------------- words
# Letters that make no other word for a person who reads. Unlike in the rules, the two kinds of h and of y in Urdu stay apart: کہا (said), کھا (ate).
SAME = str.maketrans({"أ": "ا", "إ": "ا", "ٱ": "ا", "آ": "ا", "ى": "ي", "ی": "ي", "ئ": "ي", "ۓ": "يے", "ؤ": "و", "ة": "ه", "ۃ": "ه", "ہ": "ه", "ە": "ه", "ۀ": "ه", "ۂ": "ه", "ء": "", "ک": "ك",
                      "’": "'", "`": "'"})
MARKS = re.compile(f"[{key_facts.MARKS}]")
WHOLE = {"can't": "can not", "cannot": "can not", "won't": "will not", "let's": "let us", "okay": "ok", "colour": "color", "colours": "colors", "favour": "favor", "centre": "center", "cheque": "check",
         "programme": "program", "grey": "gray", "metre": "meter", "metres": "meters", "o'clock": "oclock"}
TAILS = {"n't": "not", "'re": "are", "'ve": "have", "'ll": "will", "'m": "am", "'d": "would", "'s": "is"}
BORDER = re.compile("(?<=[A-Za-z])(?=[\u0600-\u06ff])|(?<=[\u0600-\u06ff])(?=[A-Za-z])")


@dataclass
class Word:
    word: str
    start: int
    end: int


def letters(word: str) -> str:
    word = MARKS.sub("", unicodedata.normalize("NFKC", word)).translate(SAME)
    return "".join(str(unicodedata.digit(c)) if c.isdigit() else c for c in word).lower()


@lru_cache(maxsize=20_000)
def words(text: str, lang: str) -> tuple[Word, ...]:
    """The words of a text, each with its place. "can't" is two words, and so is what a half space parts in Urdu."""
    out = []
    for t in tokens(text.replace("\u200c", " "), lang):
        at = t.start
        for piece in BORDER.split(t.text):
            w = letters(piece)
            tail = next((x for x in TAILS if w.endswith(x) and len(w) > len(x)), "")
            for part in (WHOLE[w] if w in WHOLE else f"{w[:-len(tail)]} {TAILS[tail]}" if tail else w).split():
                out.append(Word(part, at, at + len(piece)))
            at += len(piece)
    return tuple(out)


NOTS = {part for table in DATA["meaning"]["negation"].values() for x in table for part in (WHOLE.get(letters(x), letters(x)).split()[-1:] or [""])} | {"not"}

# English words in Arabic or Urdu letters: invoice, انوائس, إنفويس. Only what is written counts, so vowels and w are left out.
SOUNDS = {"ب": "b", "پ": "b", "ت": "t", "ٹ": "t", "ط": "t", "ث": "t", "ج": "j", "چ": "c", "ح": "h", "خ": "h", "د": "d", "ڈ": "d", "ض": "d", "ذ": "d", "ر": "r", "ڑ": "r", "ز": "s", "ظ": "s", "ژ": "s", "س": "s", "ص": "s",
          "ش": "x", "غ": "g", "گ": "g", "ف": "f", "ڤ": "f", "ق": "k", "ك": "k", "ل": "l", "م": "m", "ن": "n", "ں": "n", "ه": "h", "ھ": ""}
SPELL = [("tion", "xn"), ("dge", "j"), ("dg", "j"), ("ch", "c"), ("sh", "x"), ("ph", "f"), ("th", "t"), ("ck", "k"), ("qu", "k"), ("x", "ks"), ("ce", "s"), ("ci", "s"), ("cy", "s"), ("c", "k"), ("ge", "j"), ("gi", "j"), ("z", "s"),
         ("p", "b"), ("q", "k")]


def sound_of(word: str) -> set[str]:
    """The consonants of a word, in one set of signs for all letters. v is written with a w or with an f."""
    if re.search("[a-z]", word):
        w = word
        for a, b in SPELL:
            w = w.replace(a, b)
        w = re.sub("[^a-z]|[aeiouyw]", "", w)
        return {re.sub(r"(.)\1+", r"\1", w.replace("v", v)) for v in ("", "f")}
    return {re.sub(r"(.)\1+", r"\1", "".join(SOUNDS.get(c, "") for c in word))}


@lru_cache(maxsize=50_000)
def other_letters(said: str, shown: str) -> bool:
    """The same word, once in Latin and once in Arabic letters."""
    if not re.search("[a-z]", said) or re.search("[a-z0-9]", shown) or not re.search("[\u0600-\u06ff]", shown):
        return False
    return any(x == y and len(x) > 1 for x in sound_of(said) for y in sound_of(shown))


def frames(word: str) -> set[tuple]:
    """The consonants of a word, and whether it starts and ends with a vowel: fifty and ففٹی are the same, fit, فٹ and ففٹین are not. Stricter
    than sound_of, because here a wrong yes would hide a wrong price. "th" (0) is written تھ, ث or ت and never ٹ: منتھ is a month, منٹ a minute."""
    if word.isascii():
        w = re.sub("igh", "i", re.sub("^hour", "our", re.sub("^wednes", "wens", re.sub(r"(.)\1+", r"\1", word))))
        for x, y in [("th", "0"), *SPELL]:
            w = w.replace(x, y)
        start = None if word[0] == "y" else word[0] in "aeiou"
        return {(start, re.sub("[^a-z0]|[aeiouyw]", "", w.replace("v", v)), bool(re.search("(y|ee|[oaiw])$", word)) or not v and word.endswith("ve")) for v in ("", "f")}
    signs = [("0",) if c == "ث" else ("t", "0") if c in "تط" else (SOUNDS.get(c, ""),) for c in word.replace("تھ", "ث")]
    return {(None if word[0] == "ي" else word[0] in "اع", "".join(x), word[-1] in "ايےو") for x in product(*signs)}


# Words too short for that: their consonants alone would fit too much. Written out by hand, as people and engines write them.
SHORT = {w: {letters(x) for x in ways.split()} for w, ways in {
    "one": "ون", "two": "ٹو", "three": "تھری ثري تري", "four": "فور", "five": "فائیو فایو فايف فايڤ", "six": "سکس سيكس", "seven": "سیون سيفن سفن", "eight": "ایٹ إيت", "nine": "نائن ناين", "ten": "ٹین",
    "eleven": "الیون إليفن", "twelve": "ٹویلو تويلف", "eighteen": "ایٹین إيتين", "eighty": "ایٹی إيتي", "the": "دی دا ذا ذي", "of": "آف أوف"}.items()}


def table_words(x) -> set[str]:
    """All single words of a table, evened out."""
    if isinstance(x, str):
        return {letters(x)} if " " not in x else set()
    return set().union(*map(table_words, [*x, *x.values()] if isinstance(x, dict) else x)) if isinstance(x, (dict, list)) else set()


KNOWN = set().union(*(table_words(DATA[k]) for k in ("numbers", "units", "when")))          # words the reader knows: تین is three and never "ten", منٹ is a minute and never a month
ENGLISH_MONTHS = "january february march april may june july august september october november december".split()
MONTH_NAMES = {letters(w): ENGLISH_MONTHS[int(key) - 1] for key, names in DATA["when"]["month"].items() for w in names if not w.isascii() and " " not in w}
NUMBERS = {w for t in ("value", "hundred", "scale") for w in DATA["numbers"]["en"][t] if w.isascii() and w.isalpha()}


@lru_cache(maxsize=50_000)
def spelled(word: str, shown: str) -> bool:
    """Is it this English word in Arabic or Urdu letters? A plural may stand there without its s, hundred and thousand without their d or with a t."""
    if word in SHORT:
        return shown in SHORT[word]
    if shown == "ريلز" and word != "reels":                    # ریلز: whoever reads it reads reels, never riyals
        return False
    if shown in KNOWN or not re.fullmatch("[\u0600-\u06ff]+", shown):
        return False
    ways = [(word, 3 if word in NUMBERS else 2)] + [(word[:-1], 3)] * (word[-1] == "s") + [(word[:-1], 3), (word[:-1] + "t", 3)] * (word in NUMBERS and word[-1] == "d")
    return any(len(x) >= least and x == y and e == f and (a is None or b is None or a == b) for w, least in ways for a, x, e in frames(w) for b, y, f in frames(shown))


LOANS = {letters(w) for lang in ("ar", "ur") for t in ("english", "english_beside") for w in DATA["numbers"].get(lang, {}).get(t, ())}


@lru_cache(maxsize=50_000)
def english_number(shown: str) -> bool:
    """An English number word in Arabic or Urdu letters: ففٹی, سيفنتي."""
    return shown in LOANS or any(spelled(w, shown) for w in NUMBERS)


@lru_cache(maxsize=50_000)
def number_of(word: str, lang: str):
    got = key_facts.read(word, lang)
    return got[0].value if len(got) == 1 and got[0].kind == "number" else None


# ---------------------------------------------------------------- facts
CLOCK = {letters(w) for w in DATA["units"]["clock_after"] if " " not in w} | {"oclock"}
CLOCK_TIME = re.compile(r"(?<![\d.:])(\d{1,2})[.:](\d\d)(?![\d.:])")
MONEY = {frozenset(p) for p in DATA["units"]["same_currency"]}


ZERO = {"zero", "oh", "صفر", "زيرو"}


def same(said: Fact, shown: Fact) -> str:
    """"full": the shown fact says all that was said. "part": the value is right, but its unit, month, am or pm is gone. "": no."""
    if said.kind == "day" and shown.kind == "day":
        return "full" if said.value == shown.value or shown.value in said.two_meanings or said.value in shown.two_meanings else ""
    if said.kind not in COUNT or shown.kind not in COUNT:
        return "full" if (said.kind, str(said.value), said.unit) == (shown.kind, str(shown.value), shown.unit) else ""
    if "code" in (said.kind, shown.kind):
        return "" if str(said.value) != str(shown.value) else "part" if said.unit else "full"
    if said.kind == "date" and shown.kind == "date":
        x, y = str(said.value).split("-"), str(shown.value).split("-")
        return ("full" if x == y else "part" if len(y) < len(x) and x[: len(y)] == y else "") if said.unit == shown.unit else ""
    if said.kind == "time" and (m := CLOCK_TIME.search(shown.text)) and (int(m[1]) * 60 + int(m[2])) % 720 == said.value % 720:          # 9.30, 1.30 بجے
        return "full" if said.unit in (None, shown.unit) else "part"
    if said.kind == "time" and shown.kind == "time":
        near = {unit for kind, _, unit in said.also if kind == "time"} if not said.unit else set()          # see said_facts
        return "" if said.value % 720 != shown.value % 720 or shown.unit and shown.unit not in {said.unit} | near else "full" if shown.unit in {said.unit} | near else "part"
    if said.kind == "time" and shown.kind == "number" and isinstance(shown.value, (int, float)) and shown.value * 60 % 720 == said.value % 720:
        return "part" if said.unit or any(w.word in CLOCK for w in words(said.text, "en")) else "full"        # "before three": 3 is all that was said
    sort = lambda f: f.kind if f.kind in ("time", "date") else "number"
    readings = lambda f: {(sort(f), str(f.value))} | {(k if k in ("time", "date") else "number", str(v)) for k, v, *_ in f.also}
    if not readings(said) & readings(shown):
        return ""
    if "time" in (said.kind, shown.kind) or "date" in (said.kind, shown.kind):          # "3.30" is a number and a time
        return "full" if not said.unit or said.unit == shown.unit else "part"
    if said.kind == "percent" or shown.kind == "percent":
        return "full" if said.kind == shown.kind else "part" if shown.kind == "number" and not shown.unit else ""
    if said.unit == shown.unit or frozenset((said.unit, shown.unit)) in MONEY:
        return "full"
    return "part" if shown.unit is None else ""


@dataclass
class Verdict:
    kind: str
    verdict: str
    said: Fact | None = None
    shown: Fact | None = None                # the fact that stands in its place
    place: tuple[int, int] | None = None     # where in the shown text, or where it should stand
    red: bool = False
    understood: bool = True
    text: str = ""                           # the shown words at that place


@dataclass
class Step:
    """What became of some words that belong together: one word, or all words of a fact."""
    what: str                                # right, other (something else stands there), gone, more (nobody said it)
    said: tuple[int, int] | None             # where in the truth
    shown: tuple[int, int] | None            # where in the shown text
    wrong: int = 0                           # so many wrong words. All steps together: Count.wrong_words


@dataclass
class Count:
    words: int = 0
    wrong_words: int = 0
    other_letters: int = 0                   # English words that were shown in Arabic or Urdu letters. They count as right
    facts: list[Verdict] = field(default_factory=list)
    steps: list[Step] = field(default_factory=list)


def bare(text: str) -> str:
    return re.sub(r"[\W_]+", "", letters(text))


SPELLINGS = {i: {bare(x) for x in (n["en"], n["ar"], n["ur"], *n["more"])} for i, n in NAMES.items()}
SPELLED: dict[str, list[str]] = {}               # the same the other way round: a spelling, and the names that are written like this
for _name, _ways in SPELLINGS.items():
    for _way in _ways:
        SPELLED.setdefault(_way, []).append(_name)


@lru_cache(maxsize=50_000)
def is_name(i: str, shown: tuple[str, ...]) -> bool:
    """Do these words write the name i? In any spelling people use for it (names.tsv), or, for an English one, in the other letters."""
    if "".join(shown) in SPELLINGS.get(i, ()):
        return True
    said = letters(NAMES[i]["en"]).split() if i in NAMES else []
    english = said and (NAMES[i]["kind"] == "company" or i in ("david", "michael"))
    return bool(english) and len(said) == len(shown) and all(spelled(a, b) for a, b in zip(said, shown))


def readers() -> list:
    """The rules under test, and beside them the reference: a fact on the screen counts as right when one of the two finds it there."""
    return [key_facts.read] + ([key_facts.reference] if hasattr(key_facts, "reference") else [])


# Words that belong to the way a value is written, and not to the value: the 9th of July, July 9; يوم 9 يوليو; الساعة 5; 3:30 بجے; ب500.
HELPERS = {"the", "th", "st", "nd", "rd", "of", "يوم", "الساعه", "ساعه", "ب", "ل", "و", "كو"} | CLOCK


def spans(facts: list[Fact], W: tuple[Word, ...]) -> list[tuple[Fact, int, int]]:
    """Each fact with the numbers of its words."""
    out = []
    for f in facts:
        inside = [i for i, w in enumerate(W) if w.start < f.end and f.start < w.end]
        if f.kind == "not":
            inside = [i for i in inside if W[i].word in NOTS][:1] or inside
        if inside:
            out.append((f, inside[0], inside[-1] + 1))
    return out


UNITS = {}
for _table in (DATA["units"]["currency"], DATA["units"]["duration"], {k: DATA["units"][k] for k in ("am", "pm", "percent")}):
    for _unit, _words in _table.items():
        UNITS.setdefault(_unit, set()).update(letters(w) for w in _words if " " not in w)
for _a, _b in DATA["units"]["same_currency"]:
    UNITS[_a], UNITS[_b] = UNITS[_a] | UNITS[_b], UNITS[_b] | UNITS[_a]


MONTHS = {letters(w) for table in DATA["when"]["month"].values() for w in table if " " not in w}


def as_read(g: Fact, shown: tuple[Word, ...], reference: list[Fact]) -> Fact:
    """The rules under test may know that 25,000 reals, reels or derhams are riyals and dirhams. Whoever reads the screen sees another word there, so
    the coin is lost for them. The more the rules forgive, the better the table would look, and the screen would be the same."""
    if g.kind not in ("amount", "duration") or not g.unit or any((g.kind, g.value, g.unit) == (x.kind, x.value, x.unit) for x in reference):
        return g
    ways = UNITS.get(g.unit, set())
    stands = any(w.word in ways or any(spelled(x, w.word) for x in ways if x.isascii() and x.isalpha()) for w in shown)
    return g if stands or not any(re.search(r"[^\W\d]", w.word) for w in shown) else replace(g, kind="number", unit=None)


def unread(facts: list[tuple[Fact, int, int]], W: tuple[Word, ...], text: str, lang: str) -> list[tuple[Fact, int, int]]:
    """Dates that stand there, but that the reader takes apart: of "يوم 14th April" it reads the 14th and April, of "14th April" the date."""
    out = []
    for g, a, b in facts:
        if g.kind not in COUNT:
            continue
        a += W[a].word in HELPERS and b - a > 1
        after = next((i for i in range(b, min(b + 3, len(W))) if W[i].word not in HELPERS), None)
        before = next((i for i in range(a - 1, max(a - 4, -1), -1) if W[i].word not in HELPERS), None)
        for x, y in ((a, after + 1) if after is not None and W[after].word in MONTHS else (0, 0), (before, b) if before is not None and W[before].word in MONTHS else (0, 0)):
            if y:
                piece = text[W[x].start:W[y - 1].end]
                out += [(got[0], x, y) for read in readers() if len(got := read(piece, lang)) == 1 and got[0].kind == "date" and "-" in str(got[0].value)]
    return out


def with_helpers(facts: list[tuple[Fact, int, int]], W: tuple[Word, ...]) -> list[tuple[Fact, int, int]]:
    """The same facts, each also with and without the helper words at its ends."""
    out = []
    for f, a, b in facts:
        if f.kind == "not":
            out.append((f, a, b))
            continue
        lefts = [a] + ([a + 1] if b - a > 1 and W[a].word in HELPERS else []) + ([a - 1] if a and W[a - 1].word in HELPERS else [])
        rights = [b] + ([b - 1] if b - a > 1 and W[b - 1].word in HELPERS else []) + ([b + 1] if b < len(W) and W[b].word in HELPERS else [])
        out += [(f, x, y) for x in lefts for y in rights if x < y]
    return out


@lru_cache(maxsize=50_000)
def back(said: tuple[str, ...], shown: tuple[str, ...], lang: str) -> tuple[Fact, ...]:
    """What a person reads who sees the English words of a fact in Arabic or Urdu letters: "ڈیسمبر 19" is December 19, and "سیون ہنڈر ڈالر"
    is another price than six hundred dollars. Words that sound like none of them stay as they are."""
    out, x, found = [], 0, False
    while x < len(shown):
        for k in (2, 1):                         # سیٹر ڈے is one word: Saturday
            if k == 2 and letters(shown[x]) in KNOWN:  # سکسٹی ون is sixty one, never sixteen
                continue
            word = MONTH_NAMES.get(letters(shown[x])) if k == 1 else None
            word = word or next((w for w in (*said, *sorted(NUMBERS)) if x + k <= len(shown) and spelled(w, letters("".join(shown[x:x + k])))), None)
            if word:
                break
        found |= bool(word)
        out.append(word or shown[x])
        x += k if word else 1
    text = " ".join(out)
    facts = [got[0] for read in readers() if len(got := read(text, lang)) == 1] if found else []
    return tuple(sorted(facts, key=lambda g: (g.start, -g.end)))


def names_in(H: tuple[Word, ...]) -> list[tuple[int, int, str]]:
    """Every name of names.tsv that stands in a text, the longest first."""
    out = [(a, b, i) for a in range(len(H)) for b in range(a + 1, min(len(H), a + 3) + 1) for i in SPELLED.get("".join(w.word for w in H[a:b]), ())]
    return sorted(out, key=lambda x: x[0] - x[1])


WORD, RIGHT, PAIR = 10**9, 10**6, 10**3          # first as few wrong words as possible, then as many right facts, then a wrong price for a price


ONLY_SIGNS = re.compile(r"(?<!\S)[\u064b-\u065f\u0670\u06d6-\u06ed\u0610-\u061a\u0640]+(?!\S)")          # an engine once wrote a reading sign alone: no word, and the reader cannot take one without a letter


def count(truth: str, heard: str, said: list[Fact], marked: list, lang: str, names: bool = False) -> Count:
    """said: the facts that were said, each with its place in the truth. names: the call has a names list, so a name of names.tsv that stands there
    and that nobody said is a mistake as well."""
    truth, heard = (ONLY_SIGNS.sub(lambda m: " " * len(m[0]), t) for t in (truth, heard))
    T, H = words(truth, lang), words(heard, lang)
    n, m = len(T), len(H)
    listed = sorted(spans(said, T), key=lambda s: s[1:])
    starts, taken = {}, set()
    for f, a, b in listed:
        if not taken & set(range(a, b)):
            starts[a] = (f, a, b)
            taken |= set(range(a, b))
    on_truth = [spans(read(truth, lang), T) for read in readers()]
    on_heard = [spans(read(heard, lang), H) for read in readers()]
    on_heard[0] = [(as_read(g, H[a:b], [x for x, _, _ in on_heard[-1]]), a, b) for g, a, b in on_heard[0]]
    G = [g for group in on_heard for g in group]
    ways = with_helpers(G + unread(G, H, heard, lang), H)
    by_start: dict[int, list] = {}
    for g in ways:
        by_start.setdefault(g[1], []).append(g)
    also = [u for group in on_truth for u in group if not taken & set(range(u[1], u[2]))]        # facts the reader finds in ordinary words
    also_at: dict[int, list] = {}
    for u in also:
        also_at.setdefault(u[1], []).append(u)
    content = lambda facts, a, b: [sorted((g.kind, str(g.value), str(g.unit)) for g, x, y in group if x < b and a < y) for group in facts]
    number_t, number_h = ([number_of(w.word, lang) for w in W] for W in (T, H))
    alike = lambda t, h: T[t].word == H[h].word or number_t[t] is not None and number_t[t] == number_h[h]
    glue = lambda W, a, b: "".join(w.word for w in W[a:b])
    shown = tuple(heard[w.start:w.end] for w in H)

    best: list[list] = [[None] * (m + 1) for _ in range(n + 1)]
    best[0][0] = (0, None)

    def go(i: int, j: int, cost: int, back: tuple) -> None:
        if best[i][j] is None or cost < best[i][j][0]:
            best[i][j] = (cost, back)

    for i in range(n + 1):
        for j in range(m + 1):
            if best[i][j] is None:
                continue
            c = best[i][j][0]
            if j < m:
                go(i, j + 1, c + WORD, (i, j, "more", None))
                for g, a, b in by_start.get(j, ()):               # a fact nobody said is one word too many, however it is written
                    go(i, b, c + WORD, (i, j, "more", None))
            if i == n:
                continue
            for k in (2, 3):                                          # ہوگی and ہو گی, email and e-mail: only the space differs
                if i + k <= n and j < m and not any(x in taken and starts.get(x, (Fact("", 0),))[0].kind != "not" for x in range(i, i + k)) and glue(T, i, i + k) == H[j].word:
                    go(i + k, j + 1, c, (i, j, "joined", None))
                if j + k <= m and i not in taken and T[i].word == glue(H, j, j + k):
                    go(i + 1, j + k, c, (i, j, "joined", None))
                if j + k <= m and i not in taken and other_letters(T[i].word, glue(H, j, j + k)):
                    go(i + 1, j + k, c, (i, j, "letters", None))
            if i not in starts:
                go(i + 1, j, c + WORD, (i, j, "gone", None))
                if j < m:
                    if alike(i, j):
                        go(i + 1, j + 1, c, (i, j, "word", None))
                    elif other_letters(T[i].word, H[j].word):
                        go(i + 1, j + 1, c, (i, j, "letters", None))
                    else:
                        go(i + 1, j + 1, c + WORD, (i, j, "other", None))
                    if T[i].word == "ال" and i + 1 < n and i + 1 not in taken and H[j].word.startswith("ال") and other_letters(T[i + 1].word, H[j].word[2:]):
                        go(i + 2, j + 1, c, (i, j, "letters", None))
                    for u, _, end in also_at.get(i, ()):
                        for g, _, b in by_start.get(j, ()):
                            if same(u, g) == "full":
                                go(end, b, c, (i, j, "word", None))
                continue
            f, _, end = starts[i]
            if f.kind == "name":                                      # another word at its place is a wrong name, whatever word it is
                for k in range(0, min(m - j, end - i + 2) + 1):
                    piece = tuple(w.word for w in H[j:j + k])
                    if k and is_name(f.value, piece):
                        go(end, j + k, c - RIGHT, (i, j, "fact", ("right", None)))
                    else:
                        if k == 1 and end < n and end not in taken and len(piece[0]) > len(T[end].word) > 1 and piece[0].endswith(T[end].word):     # خالدکو: only the space is gone
                            good = is_name(f.value, (piece[0].removesuffix(T[end].word),))
                            go(end + 1, j + 1, c - RIGHT if good else c + WORD + 1, (i, j, "fact", ("right" if good else "wrong", None)))
                        go(end, j + k, c + WORD * max(1, 1 + k - (end - i)) + k, (i, j, "fact", ("wrong" if k else "lost", None)))
                continue
            if f.kind == "not":
                go(end, j, c + WORD, (i, j, "fact", ("lost", None)))
                if j < m:
                    is_not = next((g for g, a, b in by_start.get(j, ()) if g.kind == "not"), None)
                    if is_not or T[i].word == H[j].word:
                        go(end, j + 1, c + (0 if T[i].word == H[j].word else WORD) - RIGHT, (i, j, "fact", ("right", is_not)))
                    else:
                        go(end, j + 1, c + WORD, (i, j, "fact", ("lost", None)))
                continue
            size = end - i
            english = tuple(w.word for w in T[i:end] if w.word.isascii() and w.word.isalpha()) if lang != "en" else ()
            if f.kind == "date" and lang != "en":                     # "نو اکٹوبر" and "جنوری 25", also when the day was said in Urdu
                english += tuple(m for m in ENGLISH_MONTHS if m not in english)
            for k in range(0, min(m - j, size + 5) + 1):
                e = j + k
                exact = [g for g, a, b in by_start.get(j, ()) if b == e] if k else []
                full = next((g for g in exact if same(f, g) == "full"), None)
                if full:
                    go(end, e, c - RIGHT, (i, j, "fact", ("right", full)))
                elif k and f.kind == "code" and "".join("0" if w.word in ZERO else w.word for w in H[j:e]) == str(f.value):          # "zero 4772"
                    go(end, e, c - RIGHT, (i, j, "fact", ("right", None)))
                elif k and glue(T, i, end) == glue(H, j, e) and (f.kind not in COUNT or content(on_truth, i, end) == content(on_heard, j, e)):
                    go(end, e, c - RIGHT, (i, j, "fact", ("right", None)))
                elif english and 0 < k <= size + 1 and (g := next((g for g in back(english, shown[j:e], lang) if same(f, g) == "full" and g.start == 0), None)):
                    go(end, e, c - RIGHT, (i, j, "fact", ("right", g)))
                elif part := next((g for g in exact if same(f, g) == "part"), None):
                    unit = UNITS.get(f.unit or f.kind, ())
                    if e < m and H[e].word in unit:                   # the unit stands beside it, only the reader did not take them together
                        go(end, e + 1, c - RIGHT, (i, j, "fact", ("right", part)))
                    go(end, e, c + WORD - 3 * PAIR, (i, j, "fact", ("part lost", part)))
                else:
                    inside = [g for g, a, b in sorted(ways, key=lambda w: w[1] - w[2]) if j <= a and b <= e and not g.soft and g.kind != "not"] if k else []
                    if english and 0 < k <= size + 1 and not inside:
                        inside = [g for g in back(english, shown[j:e], lang) if g.kind in COUNT]
                    if any(same(f, g) == "full" for g in inside):         # it stands there: the words around it are wrong, the value is not
                        continue
                    pair = next((g for g in inside if g.kind == f.kind), None) or next((g for g in inside if (g.kind in COUNT) == (f.kind in COUNT)), None) or (inside[0] if inside else None)
                    near = 0 if pair is None else 2 if pair.kind == f.kind else 1
                    what = "lost" if pair is None else "part lost" if same(f, pair) == "part" else "wrong"          # 15,000 reels: the number is right
                    go(end, e, c + WORD * (1 if k <= size or exact else 1 + k - size) - near * PAIR + k, (i, j, "fact", (what, pair)))

    out = Count(words=n - sum(b - a - 1 for f, a, b in starts.values() if f.kind != "not"))
    steps, i, j = [], n, m
    while (i, j) != (0, 0):
        cost, (a, b, what, more) = best[i][j]
        wrong = round((cost - best[a][b][0]) / WORD)
        out.wrong_words += wrong
        out.steps.append(Step("more" if a == i else "gone" if b == j else "other" if wrong else "right", (T[a].start, T[i - 1].end) if i > a else None, (H[b].start, H[j - 1].end) if j > b else None, wrong))
        out.other_letters += what == "letters"
        steps.append((what, a, i, b, j, more))
        i, j = a, b
    out.steps.reverse()
    said_words = {x for what, _, _, b, e, _ in steps if what in ("word", "joined", "letters") for x in range(b, e)}
    answers = {x for what, _, _, b, e, _ in steps if what == "fact" for x in range(b, e)}
    red_at = lambda a, b: any(x < b and a < y for x, y in marked)
    used: set[int] = set()                   # words of the screen that already have their result

    for what, a, i, b, j, more in reversed(steps):
        inside = [f for x, (f, _, _) in starts.items() if a <= x < i]
        if what == "joined":                 # ما نقدر as مانقدر: the "not" stands there
            out.facts += [Verdict("not", "right", f, None, (H[b].start, H[j - 1].end), red_at(H[b].start, H[j - 1].end), True, heard[H[b].start:H[j - 1].end]) for f in inside]
        if what != "fact":
            continue
        f, (result, g) = inside[0], more
        if f.kind in COUNT and j > b:                     # a number that touches it belongs to it: thirty | five thousand is another price
            for x, a2, b2 in G:
                if x.kind in COUNT and not x.soft and (b2 == b or a2 == j) and not set(range(a2, b2)) & (said_words | answers) and not heard[H[min(b2, j) - 1].end:H[max(a2, b)].start].strip(" -"):
                    result, g, b, j = "wrong" if result in ("right", "part lost") else result, g if result == "lost" or result == "wrong" else x, min(a2, b), max(b2, j)
        if f.kind in COUNT and result in ("right", "part lost"):
            # "eight dollars" is a piece of "سیکسٹی ایٹ ڈالرز" (68 dollars): the rules read a longer number here, or an English number word that nobody
            # said touches it, whether the rules know that word or not
            whole = next(((x, p, q) for x, p, q in on_heard[0] if x.kind in COUNT and not x.soft and p < j and b < q and (p < b or q > j) and not same(f, x)), None)
            goes_on = lambda k, gap: 0 <= k < m and k not in said_words | answers and (english_number(H[k].word) or number_of(H[k].word, lang) is not None) and not heard[H[gap].end:H[gap + 1].start].strip(" -")
            if whole:
                result, g, b, j = "wrong", whole[0], min(b, whole[1]), max(j, whole[2])
            elif goes_on(b - 1, b - 1) or goes_on(j, j - 1):
                result, b, j = "wrong", b - goes_on(b - 1, b - 1), j + goes_on(j, j - 1)
        used |= set(range(b, j))
        place = (H[b].start, H[j - 1].end) if j > b else (H[max(0, b - 1)].start, H[min(b, m - 1)].end) if m else None
        red, kind = bool(place and red_at(*place)), f.kind
        if result == "wrong" and g is not None and f.kind == g.kind == "amount" and g.value == f.value:
            kind = "coin"
        if result == "lost" and f.kind == "not":
            result = "wrong"
        if f.kind == "name" and not f.unit:
            kind = "new name"
        known = result != "right" or f.kind in ("not", "name") or any(same(f, x) == "full" and p < j and b < q and not (f.kind == x.kind == "time" and f.value % 720 != x.value % 720) for x, p, q in on_heard[0])
        out.facts.append(Verdict(kind, result if result == "right" else "marked" if red else result, f, g, place, red, known, heard[place[0]:place[1]] if place and j > b else ""))

    for k, group in enumerate(on_heard):
        for g, a, b in group:
            here = set(range(a, b))
            if g.soft or here & used or here <= said_words:
                continue
            used |= here
            place = (H[a].start, H[b - 1].end)
            out.facts.append(Verdict(g.kind, "marked" if red_at(*place) else "never said", None, g, place, red_at(*place), True, heard[place[0]:place[1]]))
    for a, b, i in names_in(H) if names else ():
        here = set(range(a, b))
        if not here & used and not here <= said_words:
            used |= here
            place = (H[a].start, H[b - 1].end)
            out.facts.append(Verdict("name" if NAMES[i]["listed"] else "new name", "marked" if red_at(*place) else "never said", None, None, place, red_at(*place), True, heard[place[0]:place[1]]))
    for f in said:                           # a fact without a place in the truth (the reader misreads the truth): it counts when it stands anywhere
        if not any(v.said is f for v in out.facts):
            v = next((v for v in out.facts if v.said is None and v.shown and same(f, v.shown) == "full"), None)
            if v:
                out.facts.remove(v)
            out.facts.append(Verdict(f.kind, "right" if v else "wrong" if f.kind == "not" else "lost", f, v and v.shown, v and v.place, bool(v and v.red), True, v.text if v else ""))
    changed_places(out, lang)
    return out


def changed_places(out: Count, lang: str) -> None:
    """"Not Ahmed, Khalid signs" as "Not Khalid, Ahmed signs": two neighbours changed places. Lined up, one of them stands right, the other one is gone
    and stands there once more as something nobody said. On the screen both are wrong."""
    is_it = lambda f, v: is_name(f.value, tuple(w.word for w in words(v.text, lang))) if f.kind == "name" else bool(v.shown) and same(f, v.shown) == "full"
    alike = lambda f, g: f.kind == g.kind == "name" or f.kind in COUNT and g.kind in COUNT
    for gone in [v for v in out.facts if v.said and v.verdict == "lost" and v.said.end]:
        for more in [v for v in out.facts if v.said is None and v.place and is_it(gone.said, v)]:
            stays = next((v for v in out.facts if v.said and v.verdict in ("right", "marked") and v.place and alike(gone.said, v.said)
                          and (gone.said.start < v.said.start) == (v.place[0] < more.place[0])), None)
            if stays:
                gone.verdict, gone.shown, gone.place, gone.red, gone.text = "marked" if more.red else "wrong", more.shown, more.place, more.red, more.text
                stays.verdict = "marked" if stays.red else "wrong"
                out.facts.remove(more)
                break
