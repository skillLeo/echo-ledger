"""Is this the same name in another spelling, or another name? Stephen is Steven and سارہ is سارا, but Paul is not Bill and عامر is not عمر.

Two spellings are one name when the list of names knows both for one person's name (names.tsv), or when their sounds are the same: the same consonants in
the same order (p is not b, t is not d), a vowel at the same places, and the same first and last vowel. A vowel in the middle is free, nobody hears it
well: Karen, Karin. In Arabic and Urdu letters the long vowels are written, so they must be the same ones: حسن is not حسین. Once in these and once in
Latin letters: the written vowels must be there, a short one may stand anywhere."""
from __future__ import annotations

import re
from functools import lru_cache
from itertools import product

import same  # noqa: F401  (it finds the bench)
from counting import SPELLED, bare, letters

ONE = [set(x.split()) for x in ("geoff jeff", "sean shawn shaun", "ian iain", "leo lio", "catherine katherine katharine kathryn catharine", "john jon", "zoe zoey", "hugh hew", "stuart stewart",
                                "isabel isobel", "michael micheal mikael", "matthew mathew", "graham graeme", "lewis louis", "قوقل جوجل غوغل google گوگل", "فيسبوك الفيسبوك facebook فیسبک", "يوتيوب اليوتيوب youtube یوٹیوب")]
CLASS = {**dict.fromkeys(("ee", "ea", "ie", "ei", "ey", "i", "y", "iy", "ii"), "i"), "e": "e", "eo": "e", **dict.fromkeys(("a", "aa"), "a"), **dict.fromkeys(("ai", "ay", "ae"), "ai"),
         **dict.fromkeys(("o", "oa", "oe", "ow", "au", "aw"), "o"), **dict.fromkeys(("u", "oo", "ou", "ew", "ue", "eu", "uo"), "u")}
ALIKE = ({"e", "i"}, {"o", "u"})
LONG = {"aa", "ee", "oo", "ii", "ea"}
ARABIC = re.compile("[\u0600-\u06ff]")
WRITTEN = [("تش", "C"), ("چ", "C"), ("ش", "X"), ("خ", "K"), ("غ", "G"), ("گ", "g"), ("پ", "p"), ("ب", "b"), ("ج", "j"), ("ژ", "j"), ("ف", "f"), ("ڤ", "f"), ("ق", "k"), ("ك", "k"), ("ل", "l"), ("م", "m"), ("ن", "n"), ("ں", "n"),
           ("ر", "r"), ("ڑ", "r"), ("د", "d"), ("ڈ", "d"), *((x, "s") for x in "سصثزذظض"), *((x, "t") for x in "تطٹ"), ("ح", "h"), ("ه", "h"), ("ھ", ""), ("ء", ""), ("ے", "i"), ("ي", "i"), ("ع", "*"), ("ا", "a"), ("و", "u")]


def parts(name: str, v: str = "f") -> tuple[list[str], list[str]]:
    """Consonants, and the vowels before, between and behind them. v: what a v in the middle is (Stephen has an f, Volvo a و)."""
    w = re.sub("[^a-z]", "", name)
    for a, b in ((r"^wr", "r"), (r"^kn", "n"), ("^wh", "w"), ("igh", "i"), ("tch", "C"), ("ch", "C"), ("sh", "X"), ("kh", "K"), ("ph", "f"), ("th", "t"), ("ck", "k"), ("dg", "j"), ("qu", "k"), ("q", "k"), ("x", "ks"),
                 ("c(?=[eiy])", "s"), ("c", "k"), ("z", "s"), (r"(?<=[aeiouy])h(?![aeiouy])", ""), (r"(?<=.)gh", "g"), (r"(?<=[^aeiouy])h", ""), (r"^v", "w"), ("v", v), (r"([^aeiouy])\1+", r"\1")):
        w = re.sub(a, b, w)
    if len(w) > 3:
        w = re.sub("(?<=[^aeiouy])e$", "", w)
    if re.match("y[aeiou]", w):
        w = "J" + w[1:]
    consonants, vowels = [], [""]
    for k, bit in enumerate(re.split(r"((?:[aeiouy]|(?<=[aeo])w(?![aeiouy]))+)", w)):
        if k % 2:
            vowels[-1] = bit
        else:
            for c in bit:
                consonants.append(c)
                vowels.append("")
    return consonants, vowels


def sounds(name: str) -> str:
    """Arabic and Urdu letters, one sign for each sound: small and large letters are consonants, a i u are the written vowels, * is ع."""
    w = re.sub("(?<=[^او])[هة]$", "ا", letters(name).replace(" ", ""))
    for a, b in WRITTEN:
        w = w.replace(letters(a) or a, b)
    return re.sub(r"([^ui])\1+", r"\1", w)                         # وو may be a w and a vowel


def fits(written: str, heard: str, end: bool) -> bool:
    """A vowel in Arabic letters and one in Latin letters."""
    if not written:
        return not heard if end else heard not in LONG
    if not heard:
        return written == "*" and not end
    last, kind = written[-1], CLASS.get(heard, CLASS.get(heard[-1]))
    return last == "*" or kind in {"a": ("a", "o", "e") if end else ("a", "o"), "i": ("i", "e", "ai"), "u": ("u", "o")}[last]


def across(latin: str, other: str) -> bool:
    """Once in Latin and once in Arabic or Urdu letters."""
    consonants, vowels = parts(re.sub("(?<=[aeiouy])h(?=[aeiouy])", "", latin) if len(latin) > 3 else latin, "w")
    signs = sounds(other)
    if "h" not in consonants:                                      # دہلی and Delhi: an h in the middle is seldom heard
        signs = signs[:1] + signs[1:].replace("h", "")
    if signs[:1] == "a":
        signs = "*" + signs[1:]                                    # the first ا carries any vowel: اسلم, اردو, انسٹاگرام
    if "b" in signs and "پ" not in other and "p" in consonants and "b" not in consonants and re.search("[ةيك]", other):
        signs = signs.replace("b", "p")                            # Arabic has no p
    both = [k for k, c in enumerate(signs) if c == "u" or c == "i" and (k == 0 or signs[k - 1] in "aiu*")]
    for as_consonant in product((False, True), repeat=min(len(both), 5)):
        s = list(signs)
        for k, yes in zip(both, as_consonant):
            if yes:
                s[k] = "w" if s[k] == "u" else "J"
        found, between = [], [""]
        for c in s:
            if c in "aiu*":
                between[-1] += c
            else:
                found.append(c)
                between.append("")
        if found == consonants and found and all(fits(x, y, k == len(between) - 1) for k, (x, y) in enumerate(zip(between, vowels, strict=True))):
            return True
    return False


def english_word(latin: str, other: str) -> bool:
    """An English word, once in its own and once in Urdu or Arabic letters: message and میسج. The person wrote what they heard, so only the consonants say
    anything. Only for words that are known to be English."""
    w = re.sub("[^a-z]", "", latin)
    for a, b in (("tion|sion", "Xn"), ("sch", "sk"), ("ture", "Cr"), ("dge", "j"), ("mb$", "m"), ("wr", "r"), ("kn", "n")):
        w = re.sub(a, b, w)
    there = re.sub("[aiuwJ*h]", "", sounds(other))
    ways = {"".join(c for c in parts(x, "f")[0] if c not in "wJh") for x in (w, re.sub("g(?=[eiy])", "j", w), re.sub("v", "w", w))}
    flat = lambda x: re.sub(r"(.)\1+", r"\1", x)                              # noqa: E731
    return flat(there) in map(flat, ways) and bool(there)


@lru_cache(maxsize=50_000)
def same_name(said: str, shown: str) -> bool:
    a, b = letters(said).replace(" ", ""), letters(shown).replace(" ", "")
    if not a or not b:
        return False
    if a == b or any({a, b} <= {letters(w) for w in x} for x in ONE):
        return True
    known = [set(SPELLED.get(bare(x), ())) for x in (a, b)]
    if known[0] and known[1]:
        return bool(known[0] & known[1])
    if ARABIC.search(a) and ARABIC.search(b):
        return sounds(a) == sounds(b)
    if ARABIC.search(a) or ARABIC.search(b):
        return across(b, a) if ARABIC.search(a) else across(a, b)
    (c1, v1), (c2, v2) = (parts("".join(re.sub("(?<=[a-z]{2}[^aeiouy])e$", "", w) for w in letters(x).split())) for x in (said, shown))
    if c1 != c2 or not c1 or [bool(x) for x in v1] != [bool(x) for x in v2]:
        return False
    first = next((k for k, x in enumerate(v1) if x), None)
    if first is None:
        return True
    x, y = (CLASS.get(v[first], v[first]) for v in (v1, v2))
    return (x == y or len(c1) >= 3 and any({x, y} <= pair for pair in ALIKE)) and CLASS.get(v1[-1], v1[-1]) == CLASS.get(v2[-1], v2[-1])
