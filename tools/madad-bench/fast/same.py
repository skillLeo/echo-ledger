"""When two texts say the same: the ways of writing that count as one in the table of fast talk. What was said and what an ear wrote both go through
plain() before counting.py lines them up, so nobody is helped more than the others. Every letter keeps its old place: a red line stays where it
stood on the screen."""
from __future__ import annotations

import re
import sys
from pathlib import Path

BENCH = Path(__file__).resolve().parents[1]
if str(BENCH) not in sys.path:
    sys.path.insert(0, str(BENCH))
from counting import NOTS, letters, number_of  # noqa: E402

W = "A-Za-z0-9\u0600-\u060b\u060d-\u061a\u0620-\u06d3\u06d5-\u06ff'’"
word = lambda x: re.compile(rf"(?<![{W}])(?:{x})(?![{W}])", re.I)                    # noqa: E731  whole words only

# Sounds that are no words. In the letters of three languages, never a word that means something ("آم" is a mango).
FILLERS = {"en": word(r"u+m+|u+h+m*|e+r+m*|a+h+|e+h+|h+m+|m+h+m+|m{2,}|m+-h*m+|uh-huh|huh|o+h+"),
           "ur": word("ا+م{2,}|ہ+م{2,}|[اآ]+ہ+|[اآ]+ں|اوہ+"), "ar": word("[اآأ]+م{2,}|ه+م{2,}|[اآأ]+ه+|ا{2,}|اوه+")}
NOTES = re.compile(r"\[[^\]]*\]|\{[^}]*\}|<[^>]*>")

ENGLISH = [(word(a), b) for a, b in {
    "gonna": "going to", "wanna": "want to", "gotta": "got to", "'cause|’cause|cause(?= (?:i|you|we|he|she|they|it|that|there|if|the)\\b)|cos|coz|cuz|'cos": "because",
    "'em|’em": "them", "kinda": "kind of", "sorta": "sort of", "lemme": "let me", "gimme": "give me", "dunno": "don't know", "alright": "all right", "yeah|yep|yea|yup": "yes", "mom": "mum",
    "gray": "grey", "center(s?)": "centre", "analog": "analogue", "catalog": "catalogue", "dialog": "dialogue", "license": "licence", "practise": "practice", "defense": "defence", "offense": "offence",
    "judgement": "judgment", "aging": "ageing", "tire(s?)": "tyre", "learnt": "learned", "spelt": "spelled", "burnt": "burned", "dreamt": "dreamed", "leant": "leaned", "per cent": "percent"}.items()]
OUR = word(r"(col|fav|behavi|hon|hum|lab|neighb|flav|rum|harb|od|vap|sav|endeav|arm|glam)our(\w*)")
ISE = word(r"(\w{3,})(is|ys)(e|es|ed|ing|er|ers|ation|ations)")
DOUBLE = word(r"(travel|model|label|cancel|signal|level|total|fuel|channel|counsel|dial|equal|marshal|panel|pencil|program)l(ed|ing|er|ers)")
RE = word(r"(met|lit|theat|fib|kilomet|centimet|millimet|cent)er(s?)")

ARABIC = [(word(a), b) for a, b in {
    "ال[يى]|[إا]لل[يى]|يلل[يى]": "اللي", "هاذا": "هذا", "هاذي": "هذي", "هاذه": "هذه", "لاش": "ليش", "[إأا]يش": "ايش", "شوو+": "شو", "هالحين|هلحين": "الحين", "مهو|موب|مب|مُب|مُو": "مو", "مية|مائة|مئه|مايه|ميه": "مئة",
    "[اإأ]?حد[اع]+شر?|[اإأ]حد[ىي]? عشرة?": "احد عشر", "[اإأ]?[تطث]+ن[اع]+شر?|[اإأ]ثنت?[اي] عشرة?": "اثنا عشر", "[تثط]ل[ا]?[تثط]+[اع]*شر?|ثلاثة? عشرة?": "ثلاثة عشر",
    "[اأ]رب[عا]*[تط]+[اع]*شر?|[اأ]ربعة? عشرة?": "اربعة عشر", "خمس[تط]+[اع]*شر?|خمسة? عشرة?": "خمسة عشر", "س[تط]+[اع]+شر?|ستة? عشرة?": "ستة عشر", "سبع?[تط]+[اع]*شر?|سبعة? عشرة?": "سبعة عشر",
    "[تث]م[ا]?ن[ي]?[تط]+[اع]*شر?|ثمان[يى]?ة? عشرة?": "ثمانية عشر", "[تط]سع?[تط]+[اع]*شر?|تسعة? عشرة?": "تسعة عشر"}.items()]
URDU_NOT = word("نہی|نئیں|نئ|نہيں|نہین")
NEW = word("نئی")
STUMBLE = re.compile(rf"(?<![{W}])([{W}]+)(?:[\s,،\-]+\1(?![{W}]))+", re.I)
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


def once(lang: str, names: set[str]):
    """The same word two times in a row counts once, but never a "not", a number or a name."""
    def keep(m: re.Match) -> str | None:
        w = letters(m[1])
        return None if w in NOTS or w.endswith("n't") or w in names or number_of(w, lang) is not None or any(c.isdigit() for c in w) else m[1]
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
            out.update({letters(x): y for x, y in zip(a[i:j], b[k:l])})
        elif what == "replace" and j - i <= 3 and l - k <= 3:
            out[" ".join(letters(x) for x in a[i:j])] = " ".join(b[k:l])
    return out


def plain(text: str, lang: str, names: set[str] = frozenset(), book: dict[str, str] | None = None, means_not: bool = False) -> Text:
    """names: words that belong to a name in the truth. book: from book_of(). means_not: a "not" was said and no "new", so a نئی is a swallowed نہیں."""
    t = Text(text).change(NOTES, " ").change(FILLERS["en"], " ")
    if lang != "en":
        t.change(FILLERS[lang], " ")
    for what, new in ENGLISH:
        t.change(what, lambda m, new=new: new + (m[1] or "" if m.re.groups else ""))
    t.change(OUR, lambda m: f"{m[1]}or{m[2]}").change(DOUBLE, lambda m: m[1] + m[2]).change(RE, lambda m: f"{m[1]}re{m[2]}")
    t.change(ISE, lambda m: f"{m[1]}{m[2][0]}z{m[3]}")
    t.change(re.compile(r"(?<![A-Za-z.])(?:[A-Z][. ]\s?){2,}[A-Z](?![A-Za-z'’])"), lambda m: re.sub(r"[. ]", "", m[0]))                # X M L, X.M.L: XML
    if lang == "ar":
        for what, new in ARABIC:
            t.change(what, new)
    if lang == "ur":
        t.change(URDU_NOT, "نہیں")
        if means_not:
            t.change(NEW, "نہیں")
        if book:
            for said in sorted(book, key=len, reverse=True):
                n = said.count(" ") + 1
                t.change(re.compile(rf"(?<![{W}])[{W}]+(?:\s+[{W}]+){{{n - 1}}}(?![{W}])"), lambda m, said=said: book[said] if " ".join(letters(x) for x in m[0].split()) == said else None)
    return t.change(STUMBLE, once(lang, names)).change(SHORTER, "")
