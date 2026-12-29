"""When two texts say the same: the ways of writing that count as one in the table of fast talk. What was said and what an ear wrote both go through
plain() before counting.py lines them up, so nobody is helped more than the others. Every letter keeps its old place: a red line stays where it
stood on the screen."""
from __future__ import annotations

import re
import unicodedata
import sys
from pathlib import Path

BENCH = Path(__file__).resolve().parents[1]
if str(BENCH) not in sys.path:
    sys.path.insert(0, str(BENCH))
from counting import NOTS, letters, number_of  # noqa: E402

W = "A-Za-z0-9\u0600-\u060b\u060d-\u061a\u0620-\u06d3\u06d5-\u06ff'’"
word = lambda x: re.compile(rf"(?<![{W}])(?:{x})(?![{W}])", re.I)                    # noqa: E731  whole words only

# Sounds that are no words. In the letters of three languages, never a word that means something ("آم" is a mango).
FILLERS = {"en": word(r"u+m+|u+h+m*|e+r+m*|a+h+|e+h+|h+m+|m+h+m+|m{2,}|m+-h*m+|uh-huh|huh|o+h+|(?:ha){2,}h?|ha(?:[ ,]+ha)+|(?:he){2,}h?"),
           "ur": word("ا+م{2,}|ہ+م{2,}|[اآ]+ہ+|[اآ]+ں|اوہ+|ہ{3,}|(?:ہا){2,}"), "ar": word("[اآأ]+م{2,}|ه+م{2,}|[اآأ]+ه+|ا{2,}|اوه+|ه{3,}|(?:ها){2,}")}
NOTES = re.compile(r"\[[^\]]*\]|\{[^}]*\}|<[^>]*>|\((?:laugh\w*|chuckl\w*|music|noise|inaudible|cross-?talk|sigh\w*|cough\w*|applause)\)", re.I)

ENGLISH = [(word(a), b) for a, b in {
    "gonna": "going to", "wanna": "want to", "gotta": "got to", "'cause|’cause|cause(?= (?:i|you|we|he|she|they|it|that|there|if|the)\\b)|cos|coz|cuz|'cos": "because",
    "'em|’em": "them", "kinda": "kind of", "sorta": "sort of", "lemme": "let me", "gimme": "give me", "dunno": "don't know", "alright": "all right", "yeah|yep|yea|yup": "yes", "mom": "mum",
    "gray": "grey", "center(s?)": "centre", "analog": "analogue", "catalog": "catalogue", "dialog": "dialogue", "license": "licence", "practise": "practice", "defense": "defence", "offense": "offence",
    "judgement": "judgment", "aging": "ageing", "tire(s?)": "tyre", "learnt": "learned", "spelt": "spelled", "burnt": "burned", "dreamt": "dreamed", "leant": "leaned", "per cent": "percent",
    "'kay|’kay": "ok", "shoulda": "should have", "coulda": "could have", "woulda": "would have", "outta": "out of", "lotsa": "lots of", "lotta": "lot of", "y'all|y’all|yall": "you all", "whatcha": "what are you",
    "'til|’til": "until", "fulfill": "fulfil", "skeptical": "sceptical", "artifact(s?)": "artefact", "cozy": "cosy", "plow": "plough", "aluminum": "aluminium", "jewelry": "jewellery", "donut(s?)": "doughnut",
    "dr": "doctor", "mr": "mister", "vs": "versus", "etc": "et cetera", "kms?|kilomet(?:re|er)": "kilometres", "cms?|centimet(?:re|er)": "centimetres", "kgs?|kilos?|kilogram": "kilograms", "tumors?": "tumour", "enroll": "enrol", "skillful": "skilful", "story": "storey", "mustache": "moustache", "pajamas": "pyjamas"}.items()]
ORDINALS = "first second third fourth fifth sixth seventh eighth ninth tenth eleventh twelfth thirteenth fourteenth fifteenth sixteenth seventeenth eighteenth nineteenth twentieth".split()
TENS = {"20": "twenties", "30": "thirties", "40": "forties", "50": "fifties", "60": "sixties", "70": "seventies", "80": "eighties", "90": "nineties"}
SMALL_WORDS = "one two three four five six seven eight nine".split()


def ordinal(m: re.Match) -> str | None:
    """3rd: third. 23rd: twenty third."""
    n = int(m[1])
    return ORDINALS[n - 1] if 1 <= n <= 20 else f"{'twenty' if n < 30 else 'thirty'} {ORDINALS[n % 10 - 1]}" if 20 < n < 40 and n % 10 else "thirtieth" if n == 30 else None


# Other ways to write a number, a time or a short word. Small letters stand for themselves.
WAYS = [(re.compile(r"\b(\d{1,2})(?:st|nd|rd|th)\b", re.I), ordinal),
        (re.compile(r"(?<![\w'’])O (one|two|three|four|five|six|seven|eight|nine)\b"), lambda m: f"0{SMALL_WORDS.index(m[1]) + 1}"), (re.compile(r"\bO(\d)\b"), r"0\1"),       # a room, a version: O one, O1, 01
        (re.compile(r"\bNo\. ?(?=\d)|#(?=\d)"), "number "), (re.compile(r"(?<=[a-z])['’]s(?= (?:been|got|gone|had)\b)", re.I), " has"), (re.compile(r"(?<=[a-z])['’]d(?= (?:better|been)\b)", re.I), " had"),
        (re.compile(r"(?<![\w'’\"“])(\w{2,}in)['’](?!\w)"), r"\1g"), (re.compile(r"(?<=\d)(\s?)([ap])\.? ?m\b\.?", re.I), lambda m: f"{m[1]}{m[2].lower()}m"), (re.compile(r"\b([ap]) m\b", re.I), lambda m: f"{m[1].lower()}m"),
        (re.compile(r"(?<![\d.,/-])(\d{1,3})\s?[-–]\s?(\d{1,3})(?![\d/-])"), lambda m: f"{m[1]} to {m[2]}" if int(m[1]) < int(m[2]) else f"{m[1]} {m[2]}"),
        (re.compile(r"\b50/50\b"), "fifty fifty"), (re.compile(r"\b24/7\b"), "24 7"), (re.compile(r"(?<![\d/])(?<!\d )1/2(?![\d/])"), "half"), (re.compile(r"(?<![\d/])3/4(?![\d/])"), "three quarters"),
        (re.compile(r"(?<![\d/])2/3(?![\d/])"), "two thirds"), (re.compile(r"\b(19)?([2-9]0)['’]?s\b"), lambda m: ("nineteen " if m[1] else "") + TENS[m[2]]), (re.compile(r"\bnought\b", re.I), "zero"), (re.compile(r"\b([A-Z]{1,3})(\d)([A-Z]?)\b"), lambda m: f"{m[1]} {m[2]} {m[3]}".strip())]
OUR = word(r"(col|fav|behavi|hon|hum|lab|neighb|flav|rum|harb|od|vap|sav|endeav|arm|glam)our(\w*)")
ISE = word(r"(\w{3,})(is|ys)(e|es|ed|ing|er|ers|ation|ations)")
DOUBLE = word(r"(travel|model|label|cancel|signal|level|total|fuel|channel|counsel|dial|equal|marshal|panel|pencil|program)l(ed|ing|er|ers)")
RE = word(r"(met|lit|theat|fib|kilomet|centimet|millimet|cent)er(s?)")

ARABIC = [(word(a), b) for a, b in {
    "[اإأآ]ل[يى]|[إا]لل[يى]|يلل[يى]": "اللي", "مسئول(ه|ة|ين|يه|ية|)": "مسؤول", "شهرا": "شهر", **{f"{x}{y}[هة]": f"{x}{y}ا" for x in ("", "و", "ب", "ل") for y in ("سوري", "تركي")}, "يوما": "يوم", "عاما": "عام", "هاذا": "هذا", "هاذي": "هذي", "هاذه": "هذه", "لاش": "ليش", "[إأا]يش": "ايش", "شوو+": "شو", "هالحين|هلحين": "الحين", "مهو|موب|مب|مُب|مُو": "مو", "مية|مائة|مئه|مايه|ميه": "مئة",
    "[اإأ]?حد[اع]+شر?|[اإأ]حد[ىي]? عشرة?": "احد عشر", "[اإأ]?[تطث]+ن[اع]+شر?|[اإأ]ثنت?[اي] عشرة?": "اثنا عشر", "[تثط]ل[ا]?[تثط]+[اع]*شر?|ثلاثة? عشرة?": "ثلاثة عشر",
    "[اأ]رب[عا]*[تط]+[اع]*شر?|[اأ]ربعة? عشرة?": "اربعة عشر", "خمس[تط]+[اع]*شر?|خمسة? عشرة?": "خمسة عشر", "س[تط]+[اع]+شر?|ستة? عشرة?": "ستة عشر", "سبع?[تط]+[اع]*شر?|سبعة? عشرة?": "سبعة عشر",
    "[تث]م[ا]?ن[ي]?[تط]+[اع]*شر?|ثمان[يى]?ة? عشرة?": "ثمانية عشر", "[تط]سع?[تط]+[اع]*شر?|تسعة? عشرة?": "تسعة عشر"}.items()]
TWO_SIGNS = re.compile("[\u0600-\u06ff][\u0653-\u0655]")          # one letter written as a letter and its sign
SIGNS = re.compile("[\u064b-\u0652\u0670\u06d6-\u06ed\u0640]")          # vowel signs, reading signs of the Koran, the long line inside a word
URDU_NOT = word("نہی|نئیں|نئ|نہيں|نہین")
URDU = [(word(a), b) for a, b in {"بلکل": "بالکل", "پتہ": "پتا", "اسپتال": "ہسپتال", "کیلئے|کیلیے": "کے لیے", "اوکے": "ok"}.items()] + [
    (re.compile("یئے|ئیے"), "یے"), (re.compile(rf"(?<![{W}])([{W}]+[وی])ن(گ[اےی])(?![{W}])"), r"\1ں \2"), (re.compile(rf"(?<![{W}])([{W}]{{2,}}?ئ?)ی(گ[اےی])(?![{W}])"), r"\1ے \2")]          # دونگا, کرینگے, جائیگا
NEW = word("نئی")
STUMBLE = re.compile(rf"(?<![{W}])([{W}]+)(?:[\s,،\-–—.…]+\1(?![{W}]))+", re.I)
HAMZA_STUMBLE = re.compile(rf"(?<![{W}])([اأإآ])([{W}]+)[\s,،.…]+(?!\1)[اأإآ]\2(?![{W}])")          # انا أنا
SHORTER = re.compile(rf"(?<![{W}])([A-Za-z]+)[\s,\-]+(?=\1['’](?:m|re|ve|ll|d|s)(?![{W}]))", re.I)                  # "it, it's"


class Text:
    """A text and, for each of its letters, which part of the first text it stands for."""

    def __init__(self, text: str):
        self.text, self.of = text, [(i, i + 1) for i in range(len(text))]

    def change(self, what: re.Pattern, new) -> Text:
        """new: a text, or what makes one of a match; None leaves the match as it is."""
        out, of, last = [], [], 0
        for m in what.finditer(self.text):
            put = new(m) if callable(new) else new
            if put is None or put == m[0]:
                continue
            out += [self.text[last:m.start()], put]
            old = [x for x in self.of[m.start():m.end()]]
            of += self.of[last:m.start()] + [(old[0][0], old[-1][1])] * len(put)
            last = m.end()
        self.text, self.of = "".join([*out, self.text[last:]]), of + self.of[last:]
        return self

    def place(self, a: int, b: int) -> tuple[int, int] | None:
        """Where the letters a to b of the first text stand now. None: they are gone."""
        here = [i for i, (x, y) in enumerate(self.of) if x < b and a < y]
        return (here[0], here[-1] + 1) if here else None

    def back(self, a: int, b: int) -> tuple[int, int]:
        """The other way round."""
        return self.of[a][0], self.of[b - 1][1]


SMALL_NUMBERS = {letters(w) for w in "one two three four five six seven eight nine ایک دو تین چار پانچ چھ سات آٹھ نو دس واحد اثنين ثلاثه اربعه خمسه سته سبعه ثمانيه تسعه عشره".split()}          # the reader leaves some alone


def once(lang: str, names: set[str]):
    """The same word two times in a row counts once, but never a "not", a number or a name."""
    def keep(m: re.Match) -> str | None:
        w = letters(m[1])
        return None if w in NOTS or w in SMALL_NUMBERS or len(w) == 1 and m[1].isupper() and m[1] not in "IA" or w.endswith("n't") or w in names or number_of(w, lang) is not None or any(c.isdigit() for c in w) else m[1]
    return keep


def book_of(spoken: str, book: str, lang: str) -> dict[str, str]:
    """Urdu has the talk written down in two ways: as it was said, and as in the dictionary. Which word of the first is which of the second."""
    from difflib import SequenceMatcher
    a, b = ([w for w in re.findall(rf"[{W}]+", t)] for t in (spoken, book))
    out: dict[str, str] = {}
    near = lambda x, y: SequenceMatcher(None, letters(x), letters(y)).ratio() >= 0.5              # noqa: E731
    for what, i, j, k, l in SequenceMatcher(None, [letters(x) for x in a], [letters(x) for x in b], autojunk=False).get_opcodes():
        while what == "replace" and j - i != l - k and j - i > 1 and l - k > 1 and (near(a[j - 1], b[l - 1]) or near(a[i], b[k])):          # one word for two beside others
            if near(a[j - 1], b[l - 1]):
                j, l = j - 1, l - 1
                out[letters(a[j])] = b[l]
            else:
                out[letters(a[i])] = b[k]
                i, k = i + 1, k + 1
        if what == "replace" and j - i == l - k:
            out.update({letters(x): y for x, y in zip(a[i:j], b[k:l]) if not NEW.fullmatch(x)})          # نئی is "new" or a "not": only its place tells (swallowed)
        elif what == "replace" and j - i <= 3 and l - k <= 3:
            out[" ".join(letters(x) for x in a[i:j])] = " ".join(b[k:l])
    return out


def swallowed(spoken: str, book: str) -> set[int]:
    """Where a نئی of the spoken text is a "not" in the dictionary form."""
    from difflib import SequenceMatcher
    a, b = ([(m.start(), m[0]) for m in re.finditer(rf"[{W}]+", t)] for t in (spoken, book))
    out = set()
    for what, i, j, k, l in SequenceMatcher(None, [letters(x) for _, x in a], [letters(x) for _, x in b], autojunk=False).get_opcodes():
        if what == "replace" and j - i == l - k:
            out |= {at for (at, x), (_, y) in zip(a[i:j], b[k:l]) if NEW.fullmatch(x) and letters(y) in NOTS}
    return out


def plain(text: str, lang: str, names: set[str] = frozenset(), book: dict[str, str] | None = None, nots: set[int] = frozenset()) -> Text:
    """names: words that belong to a name in the truth. book: from book_of(). nots: from swallowed()."""
    t = Text(text)
    if nots:
        t.change(NEW, lambda m: "نہیں" if m.start() in nots else None)
    t.change(TWO_SIGNS, lambda m: unicodedata.normalize("NFC", m[0]))
    t.change(SIGNS, "").change(NOTES, " ").change(FILLERS["en"], " ").change(STUMBLE, once(lang, names))
    if lang != "en":
        t.change(re.compile(r"\b(\d{1,2})(?:st|nd|rd|th)\b"), lambda m: m[1]).change(FILLERS[lang], " ").change(HAMZA_STUMBLE, lambda m: m[1] + m[2])
    if lang != "en":                                               # 2-4 دن: nobody says "to"
        t.change(re.compile(r"(?<=\d)\s?[-–]\s?(?=\d)"), " ")
    for what, new in ENGLISH:
        t.change(what, lambda m, new=new: new + (m[1] or "" if m.re.groups else ""))
    t.change(OUR, lambda m: f"{m[1]}or{m[2]}").change(DOUBLE, lambda m: m[1] + m[2]).change(RE, lambda m: f"{m[1]}re{m[2]}")
    t.change(ISE, lambda m: f"{m[1]}{m[2][0]}z{m[3]}")
    t.change(re.compile(r"(?<![A-Za-z.])(?:[A-Z][. ]\s?){2,}[A-Z](?![A-Za-z'’])"), lambda m: re.sub(r"[. ]", "", m[0]) if len(set(m[0]) - set(" .")) > 1 else None)                # X M L, X.M.L: XML, but not I I I
    for what, new in WAYS:
        t.change(what, (lambda m, new=new: m.expand(new)) if isinstance(new, str) else new)
    if lang == "ar":
        t.change(re.compile(r"(?<=\d)\s?كم\s?[2²٢](?!\d)"), " كيلو متر مربع")          # the 2 is no number, it is the square
        for what, new in ARABIC:
            t.change(what, new)
    if lang == "ur":
        t.change(URDU_NOT, "نہیں")
        for what, new in URDU:
            t.change(what, lambda m, new=new: m.expand(new))
        if book:
            for said in sorted(book, key=len, reverse=True):
                n = said.count(" ") + 1
                t.change(re.compile(rf"(?<![{W}])[{W}]+(?:\s+[{W}]+){{{n - 1}}}(?![{W}])"), lambda m, said=said: book[said] if " ".join(letters(x) for x in m[0].split()) == said else None)
    return t.change(STUMBLE, once(lang, names)).change(SHORTER, "")
