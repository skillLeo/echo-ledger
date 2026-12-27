#!/usr/bin/env python3
"""A customer whose language is Auto speaks Urdu. Way 1: Soniox hears everybody on Auto. Way 2: Universal hears first, as today, and Soniox takes over when
Urdu is noticed. This program does way 2, on the bench only, and counts both ways as the customer reads them.

    python3 change.py notice <calls> <answers>                       asks nobody: when would each rule have noticed Urdu, and where by mistake?
    SONIOX_API_KEY=... python3 change.py run <calls> <answers> --rule letters2 --keep turn --usd 0.30
    python3 change.py count <calls> <answers> --ways assemblyai-now-notice,soniox-auto,changed-letters2-turn --out <file>

A call here is one side of a call: our apps open one stream for each side. "run" needs what Universal said on Auto (live.py assemblyai-now --choice notice)
and takes it exactly as it came: at the millisecond when the rule notices Urdu, a real stream to Soniox is opened, with the languages of our server for Auto.
Until it is open the person speaks on. --keep says what is done with that sound:
  none     it is lost, and Universal's words stand until then
  <n>      the last n seconds are kept in memory and sent first, from the beginning of the word that is spoken there; from then on only Soniox's words count
  turn     the same, from the beginning of the sentence in which Urdu was noticed
Asking our server for a key is not in the bench: --server-ms is a guess for it, 1000 when nothing is said."""
import argparse
import json
import os
import re
import subprocess
import sys
import tempfile
import threading
import time
from collections import Counter
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
from statistics import median

HERE = Path(__file__).resolve().parent
sys.path[:0] = [str(HERE)]
import count  # noqa: E402
import live  # noqa: E402
from count import match  # noqa: E402

CONVERT = HERE.parents[2] / "desktop/src/lib/devanagari.ts"           # the app's own file: Hindi letters never stand on a customer's screen
HINDI, URDU = re.compile("[\u0900-\u097f]"), re.compile("[\u0679\u0688\u0691\u06ba\u06d2\u06d3\u06c1\u06be\u06af\u0686\u067e\u06a9\u06cc]")           # letters that Arabic does not have
MARKS = "\u0610-\u061a\u0640\u064b-\u065f\u0670\u06d6-\u06ed\u200b-\u200f\u202a-\u202e\u2066-\u2069\u061c"
UNSPOKEN = re.compile(f"(?<![^\\W\\d_])(?<![{MARKS}])[\u0621{MARKS}]+(?![^\\W\\d_])(?![{MARKS}])")      # the small sign that Urdu writes behind a year, or a mark without a letter. Nobody says it, and the
# ruler's older reader stops at it: left out of what was said and of what was heard
YEARS = re.compile(r"(?<!\w)\u0639\u0627\u0645(?:\u0627\u064b?|\u064b\u0627)(?!\w)")                    # "53 years" in good Arabic: the ruler knows this word only without its ending
BACK_MS, LONGEST_MS, AFTER_MS = 300, 30000, 3000


def many(m: dict, *kinds: re.Pattern) -> int:
    return sum(any(k.search(w["text"]) for k in kinds) for w in m.get("words", []) if w.get("text"))


def named(m: dict) -> bool:
    """The engine itself says it. Hindi is not offered in our apps, so Hindi is Urdu."""
    return m.get("language_code") in ("ur", "hi") and (m.get("language_confidence") or 0) >= 0.5


RULES = {"hindi1": lambda m: many(m, HINDI) >= 1, "hindi2": lambda m: many(m, HINDI) >= 2, "letters2": lambda m: many(m, HINDI, URDU) >= 2, "letters3": lambda m: many(m, HINDI, URDU) >= 3,
         "engine": named, "both": lambda m: named(m) or many(m, HINDI, URDU) >= 2}


def noticed(said: list[list], rule: str) -> tuple[int, list[dict]] | None:
    """When Urdu is noticed, and the words of the sentence so far."""
    for when, m in said:
        if m.get("type") == "Turn" and m.get("words") and RULES[rule](m):
            return when, m["words"]
    return None


class Changed(live.Engine):
    """Words of two engines one after the other, already on the clock of the call."""
    key, model, usd = "NOBODY_IS_ASKED", "universal-3-6-pro, then stt-rt-v6", 0.45

    def read(self, m: dict) -> list[tuple]:
        return [tuple(w) for w in m["words"]]


live.ENGINES["changed"] = Changed


def words(e: live.Engine, said: list[list], shift: int = 0) -> list[list]:
    return [[when + shift, {"words": [[text, start + shift, end + shift, final] for text, start, end, final in e.read(m)]}] for when, m in e.tidy(said)]


def first_urdu(call: dict) -> int | None:
    return next((l["start_ms"] for l in call["lines"] if l["lang"] == "ur"), None)


# ---------------------------------------------------------------- the change
def change(call: dict, before: dict, rule: str, keep: str, x, ask, server_ms: int = 1000) -> dict:
    """What both engines said together. ask(engine, sound, late, drop) opens the real stream."""
    first = words(live.ENGINES[before["engine"]](call["talk"], before["choice"]), before["said"])
    if not (at := noticed(before["said"], rule)):
        return {"said": first, "change": None, "usd": 0.0}
    when, sentence = at
    began, back = sentence[0]["start"], when if keep in ("none", "turn") else when - int(keep) * 1000
    start = when if keep == "none" else max(0, when - LONGEST_MS, began - BACK_MS if keep == "turn" else next((w["start"] for w in sentence if w["start"] < back < w["end"]), back))
    e = live.Soniox(call["talk"], "auto")
    said = ask(e, x[start * e.rate // 1000:], when - start + server_ms, keep == "none")
    heard_from = start + e.missed_ms                # e is asked before it is read: read() counts what has ended
    second = [[t + start, {"words": [[w, a + heard_from, b + heard_from, f] for w, a, b, f in e2]}] for t, e2 in ((t, m) for t, m in fresh(call, said))]
    kept = [[t, {"words": [w for w in m["words"] if (w[1] + w[2]) / 2 < heard_from]}] for t, m in first]
    new = next((t for t, m in second if m["words"]), None)
    return {"said": [[t, m] for t, m in kept if m["words"]] + second, "usd": live.Soniox.usd * (call["ms"] - start + 5000) / 3_600_000,
            "change": {"noticed": when, "sentence": began, "heard_from": heard_from, "first_new_word": new, "last_old_word": max((t for t, m in kept if m["words"] and t <= (new or t)), default=None)}}


def fresh(call: dict, said: list[list]) -> list[tuple]:
    e = live.Soniox(call["talk"], "auto")
    return [(t, e.read(m)) for t, m in said]


def run(a) -> int:
    out = a.answers / f"changed-{a.rule}-{a.keep}"
    calls = [c for c in calls_of(a.calls) if (a.answers / a.from_ / f"{c['call']}.json").exists() and not (out / f"{c['call']}.json").exists()]
    before = {c["call"]: json.loads((a.answers / a.from_ / f"{c['call']}.json").read_text(encoding="utf-8")) for c in calls}
    price = lambda c: live.Soniox.usd * (c["ms"] + 5000) / 3_600_000 if noticed(before[c["call"]]["said"], a.rule) else 0.0
    most = sum(price(c) for c in calls)
    print(f"{out.name}: {len(calls)} sides, Urdu is noticed in {sum(price(c) > 0 for c in calls)}, at most US${most:.2f}", flush=True)
    if a.plan or not calls:
        return 0
    if most > a.usd + 1e-9:
        print("that is more than --usd: nobody is asked")
        return 2
    key = os.environ.get("SONIOX_API_KEY", "").strip()
    if not key:
        print("SONIOX_API_KEY is not set")
        return 2
    out.mkdir(parents=True, exist_ok=True)
    lock, state = threading.Lock(), {"aside": 0.0}

    def one(c: dict) -> str:
        ask = lambda e, x, late, drop: live.hear(e, a.url or e.url, key, x, [], a.speed, late, drop)
        for go in range(2):
            with lock:                              # a broken try is paid too, so the second one needs its own money
                if state["aside"] + price(c) > a.usd + 1e-9:
                    return "not asked"
                state["aside"] += price(c)
            try:
                got = change(c, before[c["call"]], a.rule, a.keep, live.samples(a.calls / f"{c['call']}.wav", 16000), ask, a.server_ms)
            except live.Failed as why:
                print(f"{c['call']}: {why}", flush=True)
                time.sleep(0 if a.url else 21)
                continue
            tmp = out / f"{c['call']}.tmp"
            tmp.write_text(json.dumps({"call": c["call"], "engine": "changed", "model": Changed.model, "choice": f"{a.rule}-{a.keep}", "asked": time.strftime("%Y-%m-%dT%H:%M:%S%z"), **got}, ensure_ascii=False), encoding="utf-8")
            tmp.rename(out / f"{c['call']}.json")
            return "heard"
        return "failed"
    with ThreadPoolExecutor(a.streams) as pool:
        how = list(pool.map(one, calls))
    print(", ".join(f"{how.count(w)} {w}" for w in dict.fromkeys(how)) + f", at most US${state['aside']:.4f}", flush=True)
    return 0 if set(how) == {"heard"} else 1


# ---------------------------------------------------------------- the numbers
def calls_of(folder: Path) -> list[dict]:
    return [json.loads(p.read_text(encoding="utf-8")) for p in sorted(folder.glob("*.json"))]


def notice(a) -> int:
    calls = {c["call"]: c for c in calls_of(a.calls)}
    said = {p.stem: json.loads(p.read_text(encoding="utf-8"))["said"] for p in sorted((a.answers / a.from_).glob("*.json")) if p.stem in calls}
    rows = ["| rule | noticed, of sides with Urdu | seconds after the first Urdu word, middle / slowest | noticed too early | a change by mistake, of sides without Urdu |", "|---|---|---|---|---|"]
    for rule in RULES:
        late, early, wrong, n = [], 0, 0, Counter()
        for c, s in said.items():
            begin, at = first_urdu(calls[c]), noticed(s, rule)
            n[begin is not None] += 1
            if begin is None:
                wrong += at is not None
            elif at and at[0] < begin:
                early += 1
            elif at:
                late.append((at[0] - begin) / 1000)
        rows.append(f"| {rule} | {len(late) + early} of {n[True]} | {f'{median(late):.1f} / {max(late):.1f}' if late else '–'} | {early} | {wrong} of {n[False]} |")
    print("\n".join(rows))
    return 0


def on_the_screen(texts: list[str]) -> list[str]:
    """Through the app's own conversion, by node."""
    if not any(HINDI.search(t) for t in texts):
        return texts
    with tempfile.TemporaryDirectory() as t:
        (Path(t) / "in.json").write_text(json.dumps(texts), encoding="utf-8")
        (Path(t) / "go.mts").write_text(f"import {{ readFileSync, writeFileSync }} from 'node:fs';\nimport {{ devanagariToUrdu }} from {json.dumps(str(CONVERT))};\n"
                                        "const [a, b] = process.argv.slice(2);\nwriteFileSync(b, JSON.stringify(JSON.parse(readFileSync(a, 'utf8')).map(devanagariToUrdu)));\n", encoding="utf-8")
        subprocess.run(["node", "--no-warnings", str(Path(t) / "go.mts"), str(Path(t) / "in.json"), str(Path(t) / "out.json")], check=True)
        return json.loads((Path(t) / "out.json").read_text(encoding="utf-8"))


def plain(text: str) -> str:
    """For the ruler, the same for what was said and for what was heard."""
    return YEARS.sub("\u0639\u0627\u0645", UNSPOKEN.sub("", text))


FREE, END = r"(?<![\d.,:])", r"(?![\d.,:]*\d|%)"
PARTS = [(re.compile(FREE + r"(\d{1,3})\.\s(000\b|\u0623\u0644\u0641)"), lambda m: m[1] + (",000" if m[2] == "000" else " " + m[2])),
         (re.compile(FREE + r"([1-9]) \u0648([2-9]0)(,000)?" + END), lambda m: sum_of(m[1], m[2], m[3])),
         (re.compile(FREE + r"([1-9]00) \u0648([1-9]\d?)(,000)?" + END), lambda m: sum_of(m[1], m[2], m[3])),
         (re.compile(FREE + r"(\d{1,3},000)[\u060c!]? \u0648([1-9]\d{1,2})" + END), lambda m: sum_of(m[1], m[2], None)),
         (re.compile(FREE + r"(\d{1,3}),000 \u0648\u0646\u0635\b"), lambda m: f"{m[1]},500")]


def sum_of(a: str, b: str, thousand: str | None) -> str:
    n = (int(a.replace(",", "")) + int(b)) * (1000 if thousand else 1)
    return f"{n:,}" if n >= 1000 else str(n)


def joined(text: str) -> str:
    """What our own code could do behind Soniox: an Arabic number that stands there in parts, as it is spoken. "5 and 70,000" is 75,000, "2,000 and 800" is 2,800. Nobody listens again,
    so two numbers that only stand side by side could become one. No app does this today."""
    for find, put in PARTS:
        text = find.sub(put, text)
    return text


# How a text writes 1 to 12, also as "first" or "in third place". A set of sentences names only its big numbers as facts, so "2 children" for "two children" would be a number that nobody said.
SMALL = {"en": "one first|two second|three third|four fourth|five fifth|six sixth|seven seventh|eight eighth|nine ninth|ten tenth|eleven eleventh|twelve twelfth",
         "ur": "ایک پہلا پہلی پہلے اول|دو دوسرا دوسری دوسرے دونوں دوم|تین تیسرا تیسری تیسرے تینوں سوم|چار چوتھا چوتھی چوتھے چاروں چہارم|پانچ پانچواں پانچویں پنجم|چھ چھہ چھٹا چھٹی چھٹے|سات ساتواں ساتویں|"
               "آٹھ آٹھواں آٹھویں|نو نواں نویں|دس دسواں دسویں|گیارہ گیارہواں گیارہویں|بارہ بارہواں بارہویں",
         "ar": "واحد واحدة أحد إحدى الأول الأولى أول|اثنان اثنين اثنتان اثنتين الثاني الثانية|ثلاث ثلاثة الثالث الثالثة|أربع أربعة الرابع الرابعة|خمس خمسة الخامس الخامسة|ست ستة السادس السادسة|سبع سبعة السابع السابعة|"
               "ثمان ثماني ثمانية الثامن الثامنة|تسع تسعة التاسع التاسعة|عشر عشرة العاشر العاشرة|الحادي|"}


def small(text: str, lang: str) -> set[int]:
    """The numbers from 1 to 12 that stand in a text as words."""
    there = set(re.findall(r"[^\W\d_]+", text.lower()))
    if lang == "ar":                                # "and three", "with the third": Arabic writes them in one word
        there |= {re.sub(r"^[وف]?[بلك]?(?:ال)?", "", w) for w in there} | {re.sub(r"^[وف]?[بلك]?", "", w) for w in there}
    return {n for n, forms in enumerate(SMALL.get(lang, "").split("|"), 1) if there & set(forms.split())}


def gone_and_twice(truth: str, heard: str) -> tuple[int, int]:
    """Words of the truth that have no partner at all, and words too many. Another word in its place is neither."""
    a, b = ([w for w in map(live.bare, t.split()) if w] for t in (truth, heard))
    row = [(k, 0, k) for k in range(len(b) + 1)]
    for i, w in enumerate(a, 1):
        new = [(i, i, 0)]
        for k, v in enumerate(b, 1):
            (c1, g1, t1), (c2, g2, t2), (c3, g3, t3) = row[k - 1], row[k], new[k - 1]
            new.append(min((c1 + (w != v), g1, t1), (c2 + 1, g2 + 1, t2), (c3 + 1, g3, t3 + 1)))
        row = new
    return row[-1][1], row[-1][2]


def paid(x: dict, ms: int) -> float:
    """US$ for this side. With a change the first engine is paid until its line is closed: when the new one has its first word, or at the end."""
    if x["engine"] != "changed":
        return live.ENGINES[x["engine"]].usd * ms / 3_600_000
    ch = x["change"]
    until = ms if ch is None else min(ms, ch["first_new_word"] or ms)
    return live.AssemblyAINow.usd * until / 3_600_000 + (live.Soniox.usd * (ms - min(ch["sentence"], ch["heard_from"])) / 3_600_000 if ch else 0)


JOIN = "+join"
CALM_MS = 2600


def behind(said: list[list]) -> int:
    """The most milliseconds that a message with new words came behind its last word. On a calm line both engines need one or two seconds. When the internet stands still, everything comes late at once."""
    worst = top = 0
    for t, m in said:
        last = max([w["end"] for w in m.get("words", []) if isinstance(w, dict)] + [k.get("end_ms", 0) for k in m.get("tokens", [])] + [0])
        if last > top:
            worst, top = max(worst, t - last), last
    return worst


def table(calls: Path, answers: Path, ways: list[str], today: str) -> str:
    rules, known, heard = match.Rules(), {c["call"]: c for c in calls_of(calls)}, {}
    raw = {w: {p.stem: json.loads(p.read_text(encoding="utf-8")) for p in sorted((answers / w.removesuffix(JOIN)).glob("*.json")) if p.stem in known} for w in ways}
    everywhere = sorted(set.intersection(*(set(r) for r in raw.values())))
    for w in ways:
        for c in everywhere:
            x = raw[w][c]
            heard[w, c] = live.by_sentence(live.ENGINES[x["engine"]](known[c]["talk"], x["choice"]), x["said"], known[c]["lines"])
    disturbed = {c for w in ways for c in everywhere if behind(raw[w][c]["said"]) > CALM_MS}
    every = [l for k in heard for l in heard[k]]
    for l, text in zip(every, on_the_screen([l["text"] for l in every]), strict=True):
        l["text"] = text
    for (w, c), lines in heard.items():
        for said, l in zip(known[c]["lines"], lines, strict=True):
            l["text"] = joined(l["text"]) if w.endswith(JOIN) and said["lang"] == "ar" else l["text"]
    kind = lambda c: known[c].get("kind", known[c]["talk"])
    out = [f"{len(everywhere)} sides of calls, {sum(known[c]['ms'] for c in everywhere) / 60000:.0f} minutes. Hindi letters are counted as the app shows them, in Urdu letters. A number from 1 to 12 in digits is no mistake where the text has it as a word. "
           f"The seconds are without {len(disturbed)} sides in which the internet line stood still for a moment.", "",
           "| call | spoken | way | wrong words in 100 | wrong numbers | numbers gone | names wrong or gone | first word s, middle / 95 of 100 | US$ an hour, both sides |", "|---|---|---|---|---|---|---|---|---|"]
    for k in dict.fromkeys(map(kind, everywhere)):
        mine = [c for c in everywhere if kind(c) == k]
        usd = {w: 2 * sum(paid(raw[w][c], known[c]["ms"]) for c in mine) / sum(known[c]["ms"] for c in mine) * 3_600_000 for w in ways}
        for lang in ("en", "ur", "ar"):
            for w in ways:
                n, seconds = Counter(), []
                for c in mine:
                    for l, h in zip(known[c]["lines"], heard[w, c], strict=True):
                        if l["lang"] != lang:
                            continue
                        j = rules.judge({"clip": l["id"], "lang": lang, "truth": plain(l["text"]), "truth_facts": l["facts"], "words": l["words"] and [plain(t) for t in l["words"]], "heard": plain(h["text"]), "marked": [], "names": True})
                        numbers = [f for f in j.facts if f.kind not in ("name", "new name", "not") and not (f.verdict == "never said" and f.shown is not None and f.shown.value in small(l["text"], lang))]
                        n.update(words=j.words, wrong=j.wrong_words, numbers=sum(f.said is not None for f in numbers), silent=sum(f.verdict in count.SILENT for f in numbers), gone=sum(f.verdict in count.GONE for f in numbers))
                        text = live.bare(h["text"])
                        n.update(names=len(l.get("names", [])), lost=sum(not any(live.bare(s) in text for s in name) for name in l.get("names", [])))
                        seconds += [h["first_ms"] / 1000] if h["first_ms"] is not None and c not in disturbed else []
                if n["words"]:
                    s = sorted(seconds)
                    first = f"{median(s):.1f} / {s[min(len(s) - 1, int(0.95 * len(s)))]:.1f}" if s else "– / –"          # no calm side: nothing is known, and 0.0 would be the best of all
                    out.append(f"| {k} | {lang} | {w} | {100 * n['wrong'] / n['words']:.1f} ({n['wrong']} of {n['words']}) | {n['silent']} of {n['numbers']} | {n['gone']} | {n['lost']} of {n['names']} | {first} | {usd[w]:.2f} |")
    for w in ways:
        if not w.startswith("changed-"):
            continue
        rows, wait, quiet, wrong, missed = [], [], [], [], []
        for c in everywhere:
            ch, begin = raw[w][c]["change"], first_urdu(known[c])
            if ch is None:
                missed += [c] * (begin is not None)
                continue
            if begin is None:
                wrong.append(c)
                continue
            wait.append((ch["noticed"] - begin) / 1000)
            if ch["first_new_word"] is not None:
                quiet.append((ch["first_new_word"] - (ch["last_old_word"] if ch["last_old_word"] is not None else ch["noticed"])) / 1000)
            for i, l in enumerate(known[c]["lines"]):
                if l["end_ms"] > min(ch["sentence"], ch["heard_from"]) and l["start_ms"] < max(ch["noticed"], ch["heard_from"]) + AFTER_MS:
                    rows.append((l, heard[w, c][i], heard[today, c][i]))
        lost = [gone_and_twice(l["text"], a["text"]) for l, a, _ in rows]
        usual = [gone_and_twice(l["text"], b["text"]) for l, _, b in rows]
        out += ["", f"**{w}**: changed in {len(wait)} sides with Urdu, never noticed in {len(missed)}, changed by mistake in {len(wrong)}.",
                f"Noticed {median(wait):.1f} s after the first Urdu word (slowest {max(wait):.1f} s). Nothing new on the screen for {median(quiet):.1f} s (longest {max(quiet):.1f} s)." if wait and quiet else "",
                f"In the {len(rows)} sentences around the change, {sum(len(l['text'].split()) for l, *_ in rows)} words: {sum(g for g, _ in lost)} words gone and {sum(t for _, t in lost)} too many. {today} alone in the same sentences: {sum(g for g, _ in usual)} and {sum(t for _, t in usual)}."]
    return "\n".join(out) + "\n"


def main(argv: list[str] | None = None) -> int:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("what", choices=["notice", "run", "count"])
    ap.add_argument("calls", type=Path)
    ap.add_argument("answers", type=Path)
    ap.add_argument("--from", dest="from_", default="assemblyai-now-notice", help="the answers of the engine that hears first")
    ap.add_argument("--rule", choices=list(RULES), default="letters2")
    ap.add_argument("--keep", default="turn", type=lambda s: s if s in ("none", "turn") or s.isdigit() else ap.error("--keep: none, turn or seconds"))
    ap.add_argument("--server-ms", type=int, default=1000)
    ap.add_argument("--streams", type=int, default=2)
    ap.add_argument("--usd", type=float, default=0.0)
    ap.add_argument("--plan", action="store_true", help="asks nobody")
    ap.add_argument("--url", help="a pretend engine on this computer")
    ap.add_argument("--speed", type=float, default=1.0, help="for a pretend engine only")
    ap.add_argument("--ways", type=lambda s: s.split(","), help="count: folders of answers. With +join behind a name, Arabic numbers in parts are joined first")
    ap.add_argument("--beside", default="soniox-auto", help="count: the way without a change that the sentences around the change are compared with")
    ap.add_argument("--out", type=Path)
    a = ap.parse_args(argv)
    if a.url and not a.url.startswith("ws://127.0.0.1:"):
        ap.error("--url: only an engine on this computer")
    if a.speed != 1.0 and not a.url:
        ap.error("--speed: a real engine hears at the speed of speech")
    if a.what == "count":
        if not a.ways or a.beside not in a.ways:
            ap.error(f"count needs --ways, and {a.beside} in it")
        text = table(a.calls, a.answers, a.ways, a.beside)
        a.out.write_text(text, encoding="utf-8") if a.out else print(text)
        return 0
    return notice(a) if a.what == "notice" else run(a)


if __name__ == "__main__":
    sys.exit(main())
