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
                                "isabel isobel", "michael micheal mikael", "matthew mathew", "graham graeme", "lewis louis", "قوقل جوجل غوغل google گوگل", "فيسبوك الفيسبوك facebook فیسبک", "يوتيوب اليوتيوب youtube یوٹیوب",
                                "whatsapp واتساب واتسآب واٹساپ واٹسایپ واٹسپ واتسپ", "pan پین", "james جیمز جيمس", "night nite")]
CLASS = {**dict.fromkeys(("ee", "ea", "ie", "ei", "ey", "i", "y", "iy", "ii"), "i"), "e": "e", "eo": "e", **dict.fromkeys(("a", "aa"), "a"), **dict.fromkeys(("ai", "ay", "ae"), "ai"),
         **dict.fromkeys(("o", "oa", "oe", "ow", "au", "aw"), "o"), **dict.fromkeys(("u", "oo", "ou", "ew", "ue", "eu", "uo"), "u")}
ALIKE = ({"e", "i"}, {"o", "u"})                # at the start only as single letters: Muhammad and Mohammed, but not Robin and Reuben
FREE = (*ALIKE, {"a", "e"}, {"e", "o"}, {"e", "ai"}, {"ia", "ya"}, {"a", "ia"})          # in the middle: Karen and Karin, Allan and Allen; but not Jamal and Jamil
LONG = {"aa", "ee", "oo", "ii", "ea"}
ARABIC = re.compile("[\u0600-\u06ff]")
WRITTEN = [("تش", "C"), ("چ", "C"), ("ش", "X"), ("خ", "K"), ("غ", "G"), ("گ", "g"), ("پ", "p"), ("ب", "b"), ("ج", "j"), ("ژ", "j"), ("ف", "f"), ("ڤ", "f"), ("ق", "k"), ("ك", "k"), ("ل", "l"), ("م", "m"), ("ن", "n"), ("ں", "n"),
           ("ر", "r"), ("ڑ", "r"), ("د", "d"), ("ڈ", "d"), *((x, "s") for x in "سصث"), *((x, "z") for x in "زذظض"), *((x, "t") for x in "تطٹ"), ("ح", "h"), ("ه", "h"), ("ھ", ""), ("ء", ""), ("ے", "i"), ("ي", "i"), ("ع", "*"), ("ا", "a"), ("و", "u")]


def parts(name: str, v: str = "f") -> tuple[list[str], list[str]]:
    """Consonants, and the vowels before, between and behind them. v: what a v in the middle is (Stephen has an f, Volvo a و)."""
    w = re.sub("[^a-zH]", "", name)                                # H: an h that is heard between two vowels (across)
    for a, b in (("chae", "ke"), ("sch", "sh"), ("mps", "ms"), ("(?<=[^aeiouy])y(?=[aeiou])", "i"), (r"^wr", "r"), (r"^kn", "n"), ("^wh", "w"), ("igh", "i"), ("tch", "C"), ("ch", "C"), ("sh", "X"), ("kh", "K"), ("ph", "f"), ("th", "t"), ("ck", "k"), ("dg", "j"), ("qu", "k"), ("q", "k"), ("x", "ks"),
                 ("c(?=[eiy])", "s"), ("c", "k"), (r"(?<=[aeiouy])h(?![aeiouy])", ""), (r"(?<=.)gh", "g"), (r"(?<=[^aeiouy])h", ""), (r"^v", "w"), ("v", v), (r"([^aeiouy])\1+", r"\1")):
        w = re.sub(a, b, w)
    if len(name) > 3:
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
    w = re.sub("(?<=[^او])[هة]$|(?<=وو)ه$", "ا", letters(name).replace(" ", ""))
    for a, b in WRITTEN:
        w = w.replace(letters(a) or a, b)
    return w                                                       # nothing is written two times for one sound: ممتاز is Mumtaz, and وو a w and a vowel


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
    consonants = ["h" if c == "H" else c for c in consonants]
    if "h" not in consonants:                                      # دہلی and Delhi: an h in the middle is seldom heard
        signs = signs[:1] + signs[1:].replace("h", "")
    if signs[:1] == "a":
        if not vowels[0]:
            return False                                           # احمد is not Hamid
        signs = "*" + signs[1:]                                    # the first ا carries any vowel: اسلم, اردو, انسٹاگرام
    if "ض" in other:
        signs = signs.replace("z", "d") if "d" in consonants else signs          # Riyadh
    if consonants[-1:] == ["s"] and signs.rstrip("aiu*")[-1:] == "z":
        consonants = [*consonants[:-1], "z"]                       # James, جیمز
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


SHORT = {"high": "هاي", "hi": "هاي", "way": "وے", "why": "واي", "you": "يو", "we": "وي", "who": "هو", "how": "هاو", "now": "ناو", "new": "نيو", "no": "نو", "know": "نو", "ok": "اوكے", "okay": "اوكے", "by": "باي", "bye": "باي", "buy": "باي", "my": "ماي", "i": "آي",
         "it": "اٹ", "wait": "ويٹ", "weight": "ويٹ", "to": "ٹو", "two": "ٹو", "too": "ٹو", "four": "فور", "for": "فار", "eight": "ايٹ", "over": "اوور", "that": "ديٹ", "the": "دي", "back": "بيك", "book": "بك", "bike": "بائيك"}


def vowels_fit(latin: str, other: str, short: bool = False) -> bool:
    """Message is میسج, but پلیز is not police and کوٹ not cut. A vowel that is written in Urdu letters must be one that can sound so, and an o or u at the
    start is written: only com- and con- leave it out."""
    b = re.sub("(?<=[aeiou])w|gh", "u", re.sub("e$", "", latin))
    a = plainest(other)
    if len(a) > 2 and a[0] == "ا" and b[:1] == "s":
        a = a[1:]                                                  # اسٹیشن
    if a[:1] == {"w": "و", "v": "و", "y": "ي"}.get(b[:1]):
        a, b = a[1:], b[1:]                                        # ویب: the و is no vowel
    first = re.match("[aeiouy]*", b)[0], re.match("[اوعي]*", a)[0]
    if bool(first[0]) != bool(first[1]) and latin[:1] not in "wy":
        return False
    head_b = re.match("[aeiouy]*([^aeiouy]+)([aeiouy]*)", b)
    many = len(re.sub(r"(.)\1", r"\1", re.sub("[cspt]h|ck", "x", head_b[1]))) if head_b else 0
    head_a = re.match(f"[اوعي]*([^اويع]{{1,{many or 1}}})([اوعي]*)", a)
    if not head_b or not head_a:
        return True
    heard, written = head_b[2], head_a[2]
    if latin[-1:] not in tuple("aeiouywhr") and a[-1:] in tuple("اوي"):
        return False                                               # send is not سنڈے
    if re.search("[aiou]$", latin) and a[-1:] not in tuple("اويهع"):
        return False                                               # Lana is not لائن
    if not written:
        return not re.match("[^aeiou]*a(ll|lk)$", latin) and not (re.match("o", heard) and not re.match("[^aeiou]*o[mn]|book|good|look|foot|cook|took|double|month", latin)) and not (short and re.match("ee|ea|ai|oa", heard))
    kind = written[0]
    fits = {"ي": "ieay", "و": "ou", "ا": "aoiuy"}[kind if kind != "ع" else "ا"]
    return bool(heard) and heard[0] in fits and not (short and kind == "و" and heard == "u" and not latin.endswith("e"))


def one_spelling(a: str, b: str) -> bool:
    """An English word two times in Urdu letters: سیلنڈر, سلنڈر and گیمس, گیمز (games). Not ٹیسٹ, ٹوسٹ (test, toast) and not منتھ, منٹ (month, minute)."""
    if {letters(a), letters(b)} in APART:
        return False
    a, b = plainest(a), plainest(b)
    if a == b:
        return True
    if a[:1] == b[:1] == "و":
        a, b = "ف" + a[1:], "ف" + b[1:]                            # والیٹ, والٹ: at the start it is a v or a w
    a, b = (re.sub("[زس]$", "س", re.sub("^ا(?=س[^اويع])", "", x)) for x in (a, b))          # گیمس, گیمز; اسپیکر, سپیکر
    once = lambda w: re.sub(r"(.)\1+", r"\1", w)                   # noqa: E731
    return any(same_frame(f(a), f(b)) for f in (str, once))


def same_frame(a: str, b: str) -> bool:
    """The same consonants, and no vowel between them that says another word."""
    bones = lambda w: re.sub("(?<!^)ه|[اويع]", "", w)               # noqa: E731
    slots = lambda w: re.split("[^اويع]", re.sub("(?<!^)ه", "", w))          # noqa: E731
    bare_a, bare_b, there, other = bones(a), bones(b), slots(a), slots(b)
    if len(bare_a) < 3 or bare_a != bare_b or len(there) != len(other) or bool(there[0]) != bool(other[0]) or bool(there[-1]) != bool(other[-1]):
        return False                                               # پرائس is not پروسیس, ایڈریس not ڈریس
    alike = lambda x, y: set(x) & set(y) or {x, y} == {"ا", "و"} and len(bare_a) > 3 or (not x or not y) and ("ا" not in x + y or len(bare_a) > 3)          # noqa: E731  (بلاک is not بلک)
    return all(x == y or alike(x, y) for x, y in zip(there, other, strict=True))


APART = [{letters(x) for x in pair.split("/")} for pair in "پرائس/پرائز بلیک/بلک کلر/کلیئر ٹرین/ٹرن ٹریک/ٹرک پریس/پرس ایکسپورٹ/ایکسپرٹ فلور/فلیور".split()]          # price and prize, black and bulk, train and turn
OWN_AL = {letters(x) for x in "المانيا الماني المانية المان البانيا الباني البانية الاسكا الياس الهام".split()}          # here ال is a part of the word: Germany, Albania


def plainest(word: str) -> str:
    """A short word in Urdu letters without hamza, one ی for all kinds of it."""
    return re.sub("[يےئ]+", "ي", re.sub("ء", "", letters(word).replace(" ", ""))).replace("آ", "ا")


SHORT = {k: plainest(v) for k, v in SHORT.items()}


def short_word(latin: str, other: str) -> bool:
    """Of a word with one or two consonants the vowels must fit too: نیو is new and not no, بک is book and not back."""
    there = plainest(other)
    if latin in SHORT:
        return there == SHORT[latin]
    return there not in SHORT.values() and vowels_fit(latin, other, short=True)


def english_word(latin: str, other: str) -> bool:
    """An English word, once in its own and once in Urdu or Arabic letters: message and میسج. The person wrote what they heard, so only the consonants say
    anything. Only for words that are known to be English."""
    w = re.sub("[^a-z]", "", latin)
    for a, b in (("sch(?=ed)", "sh"), ("tion|sion|cean", "shn"), ("sch", "sk"), ("ture", "chr"), ("ct(?=ual)", "kch"), ("d(?=u[ck]a)", "j"), ("ss?(?=ur(?:e|a))|ss(?=ue)", "sh"), ("bt$", "t"), ("^exa", "egza"), ("dge", "j"), ("mb$", "m"), ("wr", "r"), ("kn", "n")):
        w = re.sub(a, b, w)
    flat = lambda x: re.sub(r"(.)\1+", r"\1", x.replace("z", "s"))            # noqa: E731
    there = flat(re.sub("[aiuwJ*h]", "", sounds(other)))
    ways = {flat("".join(c for c in parts(x, "f")[0] if c not in "wJh")) for x in (w, re.sub("g(?=[eiy])", "j", w), re.sub("v", "w", w))}
    if len(there) > 2:
        return there in ways and vowels_fit(latin, other)
    return (there in ways and bool(there) or w in SHORT) and short_word(w, other)          # of a short word the vowels say which one it is


KNOWN = {letters(a): set(b.split()) for a, b in {"عمر": "omar umar omer umer amr", "عامر": "amir aamir amer aamer", "امیر": "amir ameer emir", "احمد": "ahmad ahmed", "حامد": "hamid hamed haamid", "حمید": "hameed hamid", "محمد": "mohammed muhammad mohamed mohammad muhammed",
         "محمود": "mahmoud mahmood mehmood", "اکرم": "akram", "کریم": "karim kareem", "کرم": "karam", "سعد": "saad sad", "سعید": "saeed said saied sayeed", "سید": "syed sayed sayyid sayyed", "حسن": "hassan hasan", "حسین": "hussain hussein husain hossein",
         "سلمان": "salman", "سلیمان": "suleiman sulaiman soliman", "جمال": "jamal gamal", "جمیل": "jamil jameel", "راشد": "rashid rashed raashid", "رشید": "rashid rasheed", "مصطفى": "mustafa mostafa mustapha", "موسى": "musa mousa moosa", "عيسى": "isa issa eisa",
         "ليلى": "layla leila laila", "منى": "mona muna", "هدى": "huda hoda", "سلمى": "salma", "يحيى": "yahya yahia", "باريس": "paris", "بوريس": "boris", "colin": "colin collin", "colleen": "colleen coleen", "brighton": "brighton", "breton": "breton",
         "عبداللہ": "abdullah abdallah abdulla abdalla", "القاهره": "cairo", "قاهره": "cairo"}.items()}          # one letter apart, and another person


def parts_latin(w: str) -> tuple[list[str], list[str]]:
    """Between two names in Latin letters z and s are one: Elizabeth, Elisabeth. A silent e at the end makes the vowel before it long: Kate is not Cat."""
    c, v = parts(w)
    if (m := re.search("(?<![aeiouy])([aiou])(?=[^aeiouywx]e$)", w)) and len(v) > 1 and not v[-1] and v[-2] == m[1]:
        v[-2] = {"a": "ai", "i": "ie_", "o": "oa", "u": "oo"}[m[1]]
    return ["s" if x == "z" else x for x in c], v


def silent_e(name: str) -> bool:
    """An e at the end that one hears by the vowel or the consonant before it: Simone, Rose, Danielle. Not that of Anne or Clarke."""
    w = letters(name).split()[-1:]
    return bool(w and (re.search("[aiou][^aeiouywx]e$", w[0]) and len(w[0]) > 3 or re.search("[aeiou][^aeiou]+[aeiou]+([lnt])\\1e$", w[0])))


def silent(name: str) -> str:
    """The e at the end of each word of a joined name: Night Clock and NITE clock."""
    w = letters(name).split()
    return "".join([*(re.sub("(?<=[a-z]{2}[^aeiouy])e$", "", x) for x in w[:-1]), *w[-1:]])


def free(name: str, lang: str) -> str:
    """What two writings of one name may still differ in. Arabic: a foreign g is غ or ج, a foreign t is ت or ث, and in a long name an ا in the middle is
    often left out (أنتاركتيكا). و and ي stay, for محمود is not محمد and سلیمان is not سلمان. Urdu: nobody hears the ع of عمار or معاذ."""
    w = letters(name).replace(" ", "")
    if lang == "ar":
        long = len(re.sub("[*aiu]", "", sounds(w))) > 3
        s = sounds(w.replace("ث", "ت"))
        s = re.sub("[Gj]", "g", s) if len(re.sub("[*aiu]", "", s)) > 2 else s
        return re.sub("(?<=.)a(?=.)", "", s) if long else s
    if lang == "ur":
        s = re.sub(r"(?<=.)\*a", "a", sounds(w))
        return "a" + s if s.startswith("*a") else re.sub("^[*a](?=[^aiu*])", "~", s)
    return sounds(w)


@lru_cache(maxsize=50_000)
def same_name(said: str, shown: str, lang: str = "") -> bool:
    a, b = letters(said).replace(" ", ""), letters(shown).replace(" ", "")
    if not a or not b:
        return False
    if a == b or any({a, b} <= {letters(w) for w in x} for x in ONE):
        return True
    for x, y in ((a, b), (b, a)):
        if x in KNOWN and any(y in ways for ways in KNOWN.values()):
            return y in KNOWN[x]
    known = [set(SPELLED.get(bare(x), ())) for x in (a, b)]
    if known[0] and known[1]:
        return bool(known[0] & known[1])
    if ARABIC.search(a) and ARABIC.search(b):
        if lang != "ur" and a != b and not {a, b} & OWN_AL and re.sub("^ال(?=....)", "", a) == re.sub("^ال(?=....)", "", b):
            return True                                            # العراق, عراق
        if lang == "ar" and len(re.sub("[*aiu]", "", sounds(re.sub("^[وبفك]?ال(?=...)|^لل(?=...)", "", a)))) < 4:          # ثامر, سامر and تامر are three people: in Arabic each letter has its own sound
            return a == b or a.replace("غ", "ج") == b.replace("غ", "ج") and len(re.sub("[*aiu]", "", sounds(a))) == 3
        return sounds(a) == sounds(b) or free(a, lang) == free(b, lang)
    if ARABIC.search(a) or ARABIC.search(b):
        latin, other = (b, a) if ARABIC.search(a) else (a, b)
        return across(latin, other) or across(re.sub("(?<=[aeiouy])h(?=[aeiouy])", "H", latin), other)          # Shahid
    (c1, v1), (c2, v2) = (parts_latin(silent(x)) for x in (said, shown))
    first_letter = {silent(x)[:1] for x in (said, shown)}
    if first_letter == {"s", "z"} or silent_e(said) != silent_e(shown):
        return False                                               # Sara and Zara, Simon and Simone, Daniel and Danielle
    if c1 != c2 or not c1 or [bool(x) for x in v1] != [bool(x) for x in v2]:
        return False
    if any(x and y and (p := CLASS.get(x, x)) != (q := CLASS.get(y, y)) and not any({p, q} <= pair for pair in FREE) for x, y in zip(v1[1:-1], v2[1:-1])):
        return False
    first = next((k for k, x in enumerate(v1) if x), None)
    if first is None:
        return True
    if len(v1[first] + v2[first]) > 2 and {CLASS.get(v[first], v[first]) for v in (v1, v2)} == {"o", "u"}:
        return False
    x, y = (CLASS.get(v[first], v[first]) for v in (v1, v2))
    return (x == y or len(c1) >= 3 and any({x, y} <= pair for pair in ALIKE)) and CLASS.get(v1[-1], v1[-1]) == CLASS.get(v2[-1], v2[-1])
