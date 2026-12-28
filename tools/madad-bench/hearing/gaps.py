"""Four questions that the table of count.py leaves open, small and cheap, for finished calls:

  years      years, long numbers and amounts over 100,000: 44 new sentences for each language. A year that is wrong by four is still a good word
  speakers   two and three voices in one call: as two channels, as the app sends a call, and mixed into one, as it sends a recording of a room
  names      sentences with names, once without and once with the list of names that a customer wrote down
  money      English prices in riyals and dirhams, once without and once with a list of these words, because an engine writes "reals". One sentence in three has
             another currency or none: the list must not put riyals there

    python3 gaps.py make <folder> [--what years,speakers,names,money]                        the calls, in <folder>/<what>
    python3 finished.py assemblyai-3.7 <folder>/years <folder>/years-heard --usd ..     asks for them, as for all other calls
    python3 gaps.py count <folder> [--out table.md]

How a call has to be asked for (channels, speakers, list) stands in the call. Computer voices only."""
from __future__ import annotations

import argparse
import json
import os
import random
import re
import sys
import unicodedata
import wave
from collections import Counter, defaultdict
from itertools import permutations
from pathlib import Path

import numpy as np

HERE = Path(__file__).resolve().parent
sys.path[:0] = [p for p in (str(HERE), str(HERE.parent), str(HERE.parent / "match")) if p not in sys.path]
import count  # noqa: E402
import new_sentences as spell  # noqa: E402
import tapes  # noqa: E402
from common import SOUND, WORK, finished, key_facts, sentences  # noqa: E402
from tape import spoken  # noqa: E402

LANGS = ("en", "ar", "ur")
YEARS = [1940, 1944, 1914, 1990, 1919, 1913, 1930, 1950, 1915, 1960, 1916, 1985, 1999, 1970, 2014, 2013, 2030, 2015, 2018, 2019, 2020, 2016, 2026, 2027]
AMOUNTS = [125_000, 340_000, 215_000, 780_000, 1_350_000, 2_400_000, 610_000, 118_000, 505_000, 4_750_000]
YEAR = {"en": ["My grandfather opened this shop in {}.", "The building is from {}, so the pipes are old.", "We signed our contract in {}.", "His passport says he was born in {}.", "The company is registered since {}.",
               "They closed the factory in {} and sold the land.", "The land paper is from {}, I have it here.", "Our father came here in {}.", "The car is from {}, very clean.", "The lease runs until the end of {}.",
               "That picture was taken in {}.", "The last audit was in {}."],
        "ar": ["جدي فتح هالمحل سنة {}.", "البناية من سنة {}، والمواسير قديمة.", "وقعنا العقد سنة {} مع نفس الشركة.", "جوازه يقول إنه مولود سنة {}.", "الشركة مسجلة من سنة {}.", "سكروا المصنع سنة {} وباعوا الأرض.",
               "ورقة الأرض من سنة {}، عندي هني.", "أبونا وصل هني سنة {}.", "السيارة من سنة {}، ونظيفة وايد.", "الإيجار لين نهاية سنة {}.", "هالصورة من سنة {}.", "آخر تدقيق كان سنة {}."],
        "ur": ["دادا نے یہ دکان {} میں کھولی تھی۔", "یہ عمارت {} کی ہے، اس لیے پائپ پرانے ہیں۔", "ہم نے معاہدہ {} میں کیا تھا۔", "پاسپورٹ پر اس کی پیدائش {} لکھی ہے۔", "کمپنی {} سے رجسٹرڈ ہے۔", "انہوں نے فیکٹری {} میں بند کی اور زمین بیچ دی۔",
               "زمین کا کاغذ {} کا ہے، میرے پاس ہے۔", "ہمارے والد {} میں یہاں آئے تھے۔", "گاڑی {} کی ہے، بالکل صاف۔", "کرایہ نامہ {} کے آخر تک ہے۔", "یہ تصویر {} کی ہے۔", "آخری آڈٹ {} میں ہوا تھا۔"]}
LONG = {"en": ["My number is {}, call me in the evening.", "The account number is {}.", "The order number is {}, please write it down.", "The driver's number is {}.", "The office number is {}."],
        "ar": ["رقمي {}، دق علي المسا.", "رقم الحساب {}.", "رقم الطلب {}، اكتبه عندك.", "رقم السواق {}.", "رقم المكتب {}."],
        "ur": ["میرا نمبر {} ہے، شام کو فون کرنا۔", "اکاؤنٹ نمبر {} ہے۔", "آرڈر نمبر {} ہے، لکھ لو۔", "ڈرائیور کا نمبر {} ہے۔", "دفتر کا نمبر {} ہے۔"]}
AMOUNT = {"en": ["The flat costs {}.", "We transferred {} for this project.", "The bank wants {} as a guarantee.", "The machine is {} with shipping.", "They offered {} for the land."],
          "ar": ["الشقة سعرها {}.", "حولنا {} لهالمشروع.", "البنك يبي {} ضمان.", "المكينة سعرها {} مع الشحن.", "عرضوا {} للأرض."],
          "ur": ["فلیٹ کی قیمت {} ہے۔", "ہم نے اس پراجیکٹ کے لیے {} بھیجے ہیں۔", "بینک {} گارنٹی مانگ رہا ہے۔", "مشین شپنگ کے ساتھ {} کی ہے۔", "انہوں نے زمین کے {} لگائے ہیں۔"]}
VOICES = {"en": [("supertonic", v) for v in ("M1", "F1", "M2", "F2", "M3", "F3")] + [("piper", "en_GB-cori-medium")], "ar": [("supertonic", v) for v in ("M1", "F1", "M2", "F2", "M3", "F3")], "ur": [("matcha", "urdu-matcha-tts")]}


# ---------------------------------------------------------------- years and long numbers
def year_in_words(y: int, lang: str, r: random.Random) -> str:
    """As people say it: nineteen forty, twenty nineteen or two thousand nineteen, انیس سو چالیس."""
    if lang == "en":
        rest = spell.english(y % 100) if y % 100 else ""
        return f"{'nineteen' if y < 2000 else 'twenty'} {rest}".strip() if y < 2000 or r.random() < 0.5 else f"two thousand {rest}".strip()
    return spell.arabic(y, r) if lang == "ar" else f"{spell.UR[19]} سو {spell.UR[y - 1900]}" if y < 2000 else spell.urdu(y, r)[0]


def new_rows(lang: str) -> list[dict]:
    """Every sentence with the one fact in it. Our own reader must find exactly this fact in the words, or the sentence is no fair question.
    A long number begins with 000: nobody has such a phone."""
    r, out = random.Random(f"years {lang}"), []
    facts = [(YEAR[lang][k % 12], year_in_words(y, lang, r), ["number", y, None]) for k, y in enumerate(YEARS)]
    for k in range(10):
        digits = "000" + "".join(r.choice("123456789") for _ in range(6))
        words = " ".join((spell.EN if lang == "en" else spell.AR if lang == "ar" else spell.UR)[int(d)] for d in digits)
        facts.append((LONG[lang][k % 5], words, ["code", digits, None]))
    for k, n in enumerate(AMOUNTS):
        word, unit, _ = spell.MONEY[lang][k % len(spell.MONEY[lang])]
        number = spell.english(n) if lang == "en" else spell.arabic(n, r) if lang == "ar" else spell.urdu(n, r)[0]
        facts.append((AMOUNT[lang][k % 5], f"{number} {word}", ["amount", n, unit]))
    for k, (frame, words, fact) in enumerate(facts):
        text = frame.format(words)
        found = [[f.kind, f.value, f.unit] for f in key_facts.read(text, lang)]
        if [f[:2] for f in found] != [fact[:2]]:
            raise SystemExit(f"our reader finds {found} and not {fact} in: {text}")
        out.append({"id": f"Y-{lang}-{k:02}", "lang": lang, "talk": lang, "text": text, "facts": [fact], "words": [words], "what": {"number": "year", "code": "long number", "amount": "amount"}[fact[0]]})
    return out


def give_voices(rows: list[dict], folder: Path) -> None:
    """Spoken as the rounds are, one voice after the other, on one processor."""
    import round_sound
    os.environ.setdefault("MADAD_VOICE_THREADS", "1")
    known, jobs = json.loads((WORK / "voices.json").read_text(encoding="utf-8")), defaultdict(list)
    for k, r in enumerate(rows):
        r["wav"] = str(folder / f"{r['id']}.wav")
        engine, voice = VOICES[r["lang"]][k % len(VOICES[r["lang"]])]
        if engine not in known:                      # Piper is a program of its own
            engine, voice = VOICES[r["lang"]][0]
        if not Path(r["wav"]).exists():
            jobs[engine].append({"id": r["id"], "engine": engine, "voice": voice, "lang": r["lang"], "text": r["text"], "out": r["wav"], "whole": True})
    for engine, some in jobs.items():
        round_sound.speak(known[engine]["cmd"], some)
    if bad := {r["id"]: w for r in rows if (w := round_sound.wrong(Path(r["wav"])))}:
        raise SystemExit(f"no good sound: {bad}")


def years(folder: Path) -> list[dict]:
    voices, calls = folder.parent / "voices", []
    voices.mkdir(parents=True, exist_ok=True)
    for lang in LANGS:
        rows, dice = new_rows(lang), random.Random(f"order {lang}")
        give_voices(rows, voices)
        dice.shuffle(rows)
        for k, sound in enumerate(("clean", "phone")):
            x, lines = tapes.one_call(rows[k * 22: (k + 1) * 22], rows, sound, dice)
            for l, r in zip(lines, rows[k * 22: (k + 1) * 22]):
                l["what"] = r["what"]
            calls.append(keep(folder, f"{lang}-{k:02}-{sound}", lang, sound, [x], lines, {}))
    return calls


# ---------------------------------------------------------------- the sound of a call
def keep(folder: Path, name: str, talk: str, sound: str, channels: list[np.ndarray], lines: list[dict], ask: dict) -> dict:
    """One or two channels in one file, and beside it what was said, by whom, and how it is to be asked for."""
    folder.mkdir(parents=True, exist_ok=True)
    if sound == "phone":
        channels = [through_the_phone(x, folder) for x in channels]
    n = max(map(len, channels))
    x = np.stack([np.pad(c, (0, n - len(c))) for c in channels], axis=1)
    with finished(folder / f"{name}.wav") as tmp, wave.open(str(tmp), "wb") as w:
        w.setnchannels(len(channels)), w.setsampwidth(2), w.setframerate(16000)
        w.writeframes(np.clip(x, -32768, 32767).astype("<i2").tobytes())
    call = {"call": name, "talk": talk, "sound": sound, "ms": n // tapes.RATE, "lines": lines, "ask": ask}
    (folder / f"{name}.json").write_text(json.dumps(call, ensure_ascii=False, indent=1), encoding="utf-8")
    return call


def through_the_phone(x: np.ndarray, folder: Path) -> np.ndarray:
    before, after = folder / "before.wav", folder / "after.wav"
    tapes.save(before, x)
    tapes.phone(before, after)
    y = tapes.load(after)
    before.unlink(), after.unlink()
    return y.astype(float)


# ---------------------------------------------------------------- speakers
def by_voice(lang: str) -> dict[str, list[dict]]:
    """Open sentences of rounds 5 and 6 that already have a sound, by the voice that says them."""
    out = defaultdict(list)
    for name in ("005", "006"):
        who = json.loads((SOUND / f"clean/round-{name}/voices.json").read_text(encoding="utf-8"))
        for r in tapes.open_rows([name], lang):
            engine, voice = who.get(r["id"], ("", ""))
            if engine == "supertonic":
                out[voice].append(r)
    return out


def talk_of(voices: list[str], rows: dict[str, list[dict]], turns: int, dice: random.Random) -> tuple[list[np.ndarray], list[dict]]:
    """They speak in turns, each one or two sentences, with a third of a second to a second between them. One track for each of them."""
    order, tracks, lines, at, last = [], [[] for _ in voices], [], 600, -1
    while len(order) < turns:
        last = dice.choice([i for i in range(len(voices)) if i != last])
        order += [last] * dice.choice((1, 1, 2))
    used = Counter()
    for who in order[:turns]:
        r = rows[voices[who]][used[who]]
        used[who] += 1
        x = spoken(Path(r["wav"]))
        tracks[who].append((at, x))
        lines.append({"id": r["id"], "lang": r["lang"], "start_ms": at, "end_ms": at + len(x) // tapes.RATE, "text": r["text"], "facts": r["facts"], "words": r.get("words"), "who": who})
        at += len(x) // tapes.RATE + dice.randint(350, 1000)
    out = []
    for some in tracks:
        y = np.zeros((at + 1500) * tapes.RATE)
        for start, x in some:
            y[start * tapes.RATE: start * tapes.RATE + len(x)] += x
        out.append(y)
    return out, lines


def speakers(folder: Path) -> list[dict]:
    calls = []
    for lang in LANGS:
        rows, dice = by_voice(lang), random.Random(f"speakers {lang}")
        free = [v for v in ("M1", "F1", "M2", "F2", "M3", "F3", "M4", "F4", "M5", "F5") if len(rows.get(v, [])) >= 12]
        man, woman = [v for v in free if v[0] == "M"], [v for v in free if v[0] == "F"]
        pair, lines = talk_of([man[0], woman[0]], rows, 20, dice)
        calls.append(keep(folder, f"{lang}-00-channels", lang, "phone", pair, lines, {"channels": 2}))
        calls.append(keep(folder, f"{lang}-01-two", lang, "clean", [sum(pair)], lines, {"speakers": 2}))
        pair, lines = talk_of([man[1], man[2]], rows, 20, dice)
        calls.append(keep(folder, f"{lang}-02-two-alike", lang, "clean", [sum(pair)], lines, {"speakers": 2}))
        three, lines = talk_of([man[0], woman[1], man[1]], rows, 24, dice)
        calls.append(keep(folder, f"{lang}-03-three", lang, "clean", [sum(three)], lines, {"speakers": 3}))
    return calls


# ---------------------------------------------------------------- the list of names
def the_list(lang: str) -> list[str]:
    """What a customer wrote down before the call: every name of the round's list, in the letters of the call and in English ones."""
    names = json.loads((WORK / "rounds/006.names").read_text(encoding="utf-8"))["names"]
    latin = lambda s: all("LATIN" in unicodedata.name(c, "") for c in s if c.isalpha())
    return list(dict.fromkeys(f for n in names for f in n["forms"] if latin(f) or lang != "en"))


def names(folder: Path) -> list[dict]:
    calls = []
    for lang in LANGS:
        dice = random.Random(f"names {lang}")
        rows = [r for r in tapes.open_rows(["005", "006"], lang) if any(f[0] == "name" for f in r["facts"])]
        dice.shuffle(rows)
        for k, sound in enumerate(("clean", "phone")):
            some = rows[k * 22: (k + 1) * 22]
            x, lines = tapes.one_call(some, rows, sound, dice)
            for way, ask in (("without", {}), ("with", {"list": the_list(lang)})):
                calls.append(keep(folder, f"{lang}-{k:02}-{way}", lang, sound, [x], lines, ask))
    return calls


# ---------------------------------------------------------------- riyals
GULF = ("riyal", "dirham", "dinar")
MONEY = [w for c in GULF for w in (c, c + "s")]
REALS = re.compile(r"((?:\d|hundred|thousand|million|ty|teen|ten|eleven|twelve|one|two|three|four|five|six|seven|eight|nine) )(?:reals|reels|reais|reales|riles)\b|(\d-)(?:real|reel|rile)\b", re.I)


def in_the_gulf(facts: list) -> bool:
    return any(f[0] in ("amount", "coin") and f[2] in GULF for f in facts)


def money(folder: Path) -> list[dict]:
    rows, dice, calls = tapes.open_rows(["002", "003", "004"], "en"), random.Random("money"), []
    dice.shuffle(rows)
    trap = [r for r in rows if re.search(r"\b(real|reel|dinner)", r["text"], re.I)]
    other = trap + [r for r in rows if not in_the_gulf(r["facts"]) and r not in trap]
    some = [r for r in rows if in_the_gulf(r["facts"])][:88] + other[:44]
    dice.shuffle(some)
    for k, sound in enumerate(("clean", "phone", "street", "overlap", "clean", "phone")):
        x, lines = tapes.one_call(some[k * 22: (k + 1) * 22], some, sound, dice)
        x = tapes.with_noise("street", x, f"money-{k}") if sound == "street" else x
        for way, ask in (("without", {}), ("with", {"list": MONEY})):
            calls.append(keep(folder, f"en-{k:02}-{way}", "en", sound, [x], lines, ask))
    return calls


def our_rule(text: str) -> str:
    """What our own code could do after the engine, without a list: behind a number, "reals" is meant to be riyals. Wrong for a customer from Brazil, and for
    somebody who sells reels."""
    return REALS.sub(lambda m: f"{m[1]}riyals" if m[1] else f"{m[2]}riyal", text)


# ---------------------------------------------------------------- the count
def right(rules, row: dict, fact: list) -> bool:
    """Does the number stand there? Written with spaces or dashes it is still the same long number."""
    if fact[0] == "code" and fact[1] in re.sub(r"\D", "", re.sub(r"(?<=\d)[\s-]+(?=\d)", "", unicodedata.normalize("NFKC", "".join(str(unicodedata.digit(c)) if c.isdigit() else c for c in row["heard"])))):
        return True
    return any(v.said is not None and v.said.value == fact[1] and v.verdict == "right" for v in rules.judge(row).facts)


def who_said_it(call: dict, words: list[tuple[int, str]]) -> dict:
    """words: (middle in ms, label). Every label is one person: the best way to give the labels to the people counts. A label too many is always wrong."""
    borders = [(a["end_ms"] + b["start_ms"]) // 2 for a, b in zip(call["lines"], call["lines"][1:])] + [10 ** 9]
    pairs = Counter((label, call["lines"][next(k for k, b in enumerate(borders) if at < b)]["who"]) for at, label in words)
    labels, people = sorted({l for l, _ in pairs}), sorted({l["who"] for l in call["lines"]})
    seats = people + [None] * max(0, len(labels) - len(people))
    best = max((sum(pairs[l, p] for l, p in zip(labels, way)) for way in permutations(seats, len(labels))), default=0)
    return {"found": len(labels), "people": len(people), "right": best, "words": sum(pairs.values())}


def tables(folder: Path) -> str:
    rules, out = count.match.Rules(), []
    for what in ("years", "speakers", "names", "money"):
        if not (folder / f"{what}-heard").is_dir():
            continue
        known, heard = count.load(folder / what, folder / f"{what}-heard", None)
        out += [f"## {what}", ""]
        if what == "years":
            out += ["| language | engine | years right | long numbers right | amounts over 100,000 right | wrong words in 100 |", "|---|---|---|---|---|---|"]
        elif what == "speakers":
            out += ["| language | engine | call | speakers found | words with the right speaker | wrong words in 100 |", "|---|---|---|---|---|---|"]
        elif what == "money":
            out += ["| language | engine | how | prices in riyals and dirhams right | the number is right, the currency is lost | other prices right | riyals or dirhams that nobody said | other wrong facts | wrong words in 100 |", "|---|---|---|---|---|---|---|---|---|"]
        else:
            out += ["| language | engine | list | names on it right | other names right | names that nobody said | other wrong facts | wrong words in 100 |", "|---|---|---|---|---|---|---|---|"]
        for lang in LANGS:
            for e in heard:
                mine = {c: x for c, x in heard[e].items() if known[c]["talk"] == lang}
                wrong = lambda rows: round(100 * sum(rules.judge(r).wrong_words for r in rows) / max(1, sum(rules.judge(r).words for r in rows)), 1)
                if what == "years" and mine:
                    n, rows = Counter(), []
                    for c, x in mine.items():
                        for l, r in zip(known[c]["lines"], count.rows_of(known[c], x)):
                            n[l["what"]] += 1
                            n[l["what"], "right"] += right(rules, r, l["facts"][0])
                            rows.append(r)
                    out.append(f"| {lang} | {e} | " + " | ".join(f"{n[k, 'right']} of {n[k]}" for k in ("year", "long number", "amount")) + f" | {wrong(rows)} |")
                elif what == "speakers":
                    for c in sorted(mine):
                        a = json.loads((folder / f"{what}-heard" / e / f"{c}.json").read_text(encoding="utf-8"))["said"][0][1]
                        s = who_said_it(known[c], [((w["start"] + w["end"]) // 2, str(w.get("channel") if known[c]["ask"].get("channels") else w.get("speaker"))) for w in a.get("words") or []])
                        out.append(f"| {lang} | {e} | {c.split('-', 2)[2]} | {s['found']} of {s['people']} | {100 * s['right'] / max(1, s['words']):.1f}% | {wrong(count.rows_of(known[c], mine[c]))} |")
                elif what == "money" and mine:
                    for way, name, mend in (("without", "no list", str), ("without", "no list, our own rule after it", our_rule), ("with", "with the list", str)):
                        rows = [{**r, "heard": mend(r["heard"])} for c in sorted(mine) if c.endswith(f"-{way}") for r in count.rows_of(known[c], mine[c])]
                        facts = [v for r in rows for v in rules.judge(r).facts]
                        price = [v for v in facts if v.said is not None and v.kind in ("amount", "coin")]
                        gulf, rest = [v for v in price if v.said.unit in GULF], [v for v in price if v.said.unit not in GULF]
                        invented = sum(bool(re.search(r"riyal|dirham|dinar|\b(?:SAR|AED|QAR|OMR|BHD|KWD)\b", r["heard"], re.I)) and not in_the_gulf(r["truth_facts"]) for r in rows)
                        if rows:
                            out.append(f"| {lang} | {e} | {name} | {sum(v.verdict == 'right' for v in gulf)} of {len(gulf)} | {sum(v.verdict == 'part lost' for v in gulf)} | {sum(v.verdict == 'right' for v in rest)} of {len(rest)} | {invented} | "
                                       f"{sum(v.verdict in count.SILENT for v in facts if v not in gulf)} | {wrong(rows)} |")
                elif what == "names":
                    for way in ("without", "with"):
                        rows = [r for c in sorted(mine) if c.endswith(f"-{way}") for r in count.rows_of(known[c], mine[c])]
                        facts = [v for r in rows for v in rules.judge(r).facts]
                        share = lambda kind: f"{sum(v.kind == kind and v.verdict == 'right' for v in facts)} of {sum(v.kind == kind and v.said is not None for v in facts)}"
                        if rows:
                            out.append(f"| {lang} | {e} | {way} | {share('name')} | {share('new name')} | {sum(v.kind in count.NAMES and v.verdict == 'never said' for v in facts)} | {sum(v.kind not in count.NAMES and v.verdict in count.SILENT for v in facts)} | {wrong(rows)} |")
        out.append("")
    return "\n".join(["Finished calls, computer voices only: not yet checked with real people.", "", *out])


def main(argv: list[str] | None = None) -> int:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("do", choices=["make", "count"])
    ap.add_argument("folder", type=Path)
    ap.add_argument("--what", type=lambda s: s.split(","), default=["years", "speakers", "names"])
    ap.add_argument("--out", type=Path)
    a = ap.parse_args(argv)
    if a.do == "make":
        for what in a.what:
            calls = {"years": years, "speakers": speakers, "names": names, "money": money}[what](a.folder / what)
            print(f"{what}: {len(calls)} calls, {sum(c['ms'] for c in calls) / 60000:.1f} minutes")
        return 0
    text = tables(a.folder)
    if a.out:
        a.out.write_text(text, encoding="utf-8")
    print(text)
    return 0


if __name__ == "__main__":
    sys.exit(main())
