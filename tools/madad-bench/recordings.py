"""Finished recordings: a vendor's old model beside its new one, on the same made-up recordings.

    python3 recordings.py make DIR [--round 4]                                   the recordings, out of a round's open sentences
    SONIOX_API_KEY=... python3 recordings.py ask DIR soniox-old soniox-new --usd 1
    python3 recordings.py count DIR soniox-old soniox-new                        old → new, for each kind of talk

make: two or three voices in one room, and who speaks when is known to the millisecond. In every second recording the language is not told (Auto).
ask: sends what the server sends (SonioxDriver::transcriptionBody and AssemblyAiDriver::submitFinal, one channel, speakers told apart), waits,
keeps the vendor's answer and deletes its copies. What was answered before is not asked again.
count: every word goes to the sentence it was said in. Words and key facts are counted as everywhere in the bench, and then fact by fact: what does
only the old model have right, and what only the new one? No red lines: a finished recording has none.

Exit code 1: a recording has no answer. 2: something is missing. 4: money."""
from __future__ import annotations

import argparse
import http.client
import itertools
import json
import math
import os
import random
import re
import sys
import time
import urllib.error
import urllib.request
import uuid
from bisect import bisect_left
from collections import Counter, defaultdict
from difflib import SequenceMatcher
from pathlib import Path

RATE, ONE_VOICE, NEAR = 16, 20, 4        # samples in a millisecond; most sentences of a voice in a recording; words that may change sides at a border
AUTO = ["en", "ur", "ar"]                # LanguageChoice::AUTO_DEFAULT
UNSURE = 0.5                             # the server underlines a word below this (UnsureMarkers)
OURS = "madad-bench"
SONIOX, ASSEMBLYAI = "https://api.soniox.com", "https://api.eu.assemblyai.com"
MODELS = {
    "soniox-old": ("soniox", "stt-async-v5"), "soniox-new": ("soniox", "stt-async-v6"),
    "assemblyai-old": ("assemblyai", ["universal-3-5-pro", "universal-2"]), "assemblyai-new": ("assemblyai", ["assemblyai-stt-3-7", "universal-2"]),
    # The server sends Urdu and Arabic to Universal-2 whatever stands on Settings. This one does not: is the new model better there too?
    "assemblyai-new-everywhere": ("assemblyai", ["assemblyai-stt-3-7", "universal-2"]),
}
KEYS = {"soniox": "SONIOX_API_KEY", "assemblyai": "ASSEMBLYAI_API_KEY"}
USD_AN_HOUR = {"soniox": 0.10, "assemblyai": 0.23}       # price pages of 25 Dec 2026, with speakers told apart


class Failed(Exception):
    """One word. The vendor's own words may quote what we sent."""


# ---------------------------------------------------------------- the recordings
def rooms(voices: dict[str, list[dict]]) -> list[list[tuple[str, list[dict]]]]:
    """Two people, then three, then two again, until every sentence has its place."""
    units = [(v, mine[i:i + ONE_VOICE]) for v, mine in sorted(voices.items(), key=lambda x: -len(x[1])) for i in range(0, len(mine), ONE_VOICE)]
    out = []
    while units:
        room = []
        for u in list(units):
            if len(room) < 2 + len(out) % 2 and u[0] not in {v for v, _ in room}:
                room.append(u)
                units.remove(u)
        out.append(room)
    return out


def one_room(name: str, people: list[tuple[str, list[dict]]], clip) -> tuple:
    import numpy as np
    dice, left = random.Random(name), {v: list(rows) for v, rows in people}
    parts, lines, at, last = [np.zeros(500 * RATE)], [], 500, None
    while any(left.values()):
        others = [v for v, rows in left.items() if rows and v != last]
        voice = dice.choices(others, [len(left[v]) for v in others])[0] if others else last
        for _ in range(min(len(left[voice]), dice.choice((1, 1, 2, 3)))):
            row = left[voice].pop(0)
            x = clip(row)
            lines.append({**{k: row[k] for k in ("id", "lang", "text", "facts", "words")}, "names": row.get("names", False), "speaker": voice, "start_ms": at, "end_ms": at + len(x) // RATE})
            pause = dice.randint(250, 600) if voice == last else dice.randint(300, 1000)
            parts += [x, np.zeros(pause * RATE)]
            at, last = at + len(x) // RATE + pause, voice
    return np.concatenate(parts), lines


def make(folder: Path, number: int) -> None:
    from common import SOUND, WORK
    from degrade import save
    from tape import spoken
    rows = [json.loads(x) for x in (WORK / f"rounds/{number:03}.jsonl").read_text(encoding="utf-8").splitlines()]
    sound = SOUND / f"clean/round-{number:03}"
    voice_of = json.loads((sound / "voices.json").read_text(encoding="utf-8"))
    folder.mkdir(parents=True, exist_ok=True)
    talks = defaultdict(lambda: defaultdict(list))
    for r in rows:
        if not r["talk"].startswith("locked"):
            talks[r["talk"]][" ".join(voice_of[r["id"]])].append(r)
    for talk, voices in talks.items():
        for n, people in enumerate(rooms(voices), 1):
            name = f"{talk}-{n}"
            x, lines = one_room(name, people, lambda row: spoken(sound / talk / f"{row['id']}.wav"))
            save(folder / f"{name}.wav", x)
            (folder / f"{name}.json").write_text(json.dumps({"talk": talk, "told": talk.split("-")[0] if n % 2 else None, "speakers": len(people), "ms": len(x) // RATE, "lines": lines},
                                                             ensure_ascii=False, indent=1), encoding="utf-8")
            print(f"{name}: {len(lines)} sentences, {len(people)} voices, {len(x) / RATE / 60000:.1f} minutes, {'the language is told' if n % 2 else 'Auto'}")


# ---------------------------------------------------------------- the vendors
class Vendor:
    def __init__(self, base: str, head: dict[str, str]):
        self.base, self.head = base, head

    def ask(self, method: str, path: str, body=None, kind: str = "application/json", missing_is_fine: bool = False) -> dict:
        data = body if isinstance(body, bytes) or body is None else json.dumps(body).encode()
        r = urllib.request.Request(self.base + path, method=method, data=data, headers={**self.head, "Content-Type": kind})
        for more in (True, True, False) if method == "GET" else (False,):          # only a question that changes nothing is asked again
            try:
                with urllib.request.urlopen(r, timeout=300) as got:
                    return json.loads(got.read() or b"{}")
            except urllib.error.HTTPError as e:
                if missing_is_fine and e.code == 404:
                    return {}
                raise Failed({429: "busy", 402: "no credit", 401: "key refused"}.get(e.code, f"refused, {e.code}")) from None
            except (OSError, ValueError, http.client.HTTPException):                # an answer that breaks off is the last of these
                if not more:
                    raise Failed("network") from None

    def until(self, path: str, wait_s: float, nap_s: float) -> dict:
        end = time.monotonic() + wait_s
        while time.monotonic() < end:
            got = self.ask("GET", path)
            if got.get("status") == "completed":
                return got
            if got.get("status") in ("error", "failed"):
                raise Failed("the vendor gave up")
            time.sleep(nap_s)
        raise Failed("too late")


def soniox_body(model: str, file: str, told: str | None) -> dict:
    language = {"language_hints": list(dict.fromkeys((told, "en"))), "language_hints_strict": True} if told else {"enable_language_identification": True, "language_hints": AUTO}
    return {"model": model, "file_id": file, "client_reference_id": OURS, **language, "enable_speaker_diarization": True}


def assemblyai_body(models: list[str], url: str, told: str | None, speakers: int, everywhere: bool) -> dict:
    out = {"audio_url": url, "speech_models": models, "multichannel": False, "punctuate": True, "format_text": True, "disfluencies": False, "speaker_labels": True,
           **({"speakers_expected": 2} if speakers == 2 else {"speaker_options": {"min_speakers_expected": 3}})}
    if told in ("ar", "ur"):
        return {**out, "language_codes": [told, "en"], **({} if everywhere else {"speech_models": ["universal-2"]})}
    return {**out, "language_code": told} if told else {**out, "language_detection": True, "language_detection_options": {"expected_languages": AUTO, "fallback_language": "auto"}}


def words_of_tokens(tokens: list[dict]) -> list[dict]:
    """As SonioxDriver::words: a piece that starts with a space begins a word, and a word is as sure as its least sure piece."""
    out = []
    for t in tokens:
        text = t.get("text") or ""
        if text in ("", "<end>") or t.get("translation_status") == "translation":
            continue
        if not out or text[0].isspace():
            out.append({"text": text.strip(), "start": t.get("start_ms", 0), "end": t.get("end_ms", 0), "conf": t.get("confidence"), "speaker": str(t.get("speaker") or "")})
        else:
            w = out[-1]
            w |= {"text": w["text"] + text, "end": max(w["end"], t.get("end_ms", 0)), "conf": min((x for x in (w["conf"], t.get("confidence")) if x is not None), default=None)}
    return [w for w in out if w["text"]]


def soniox(key: str, model: str, wav: bytes, about: dict, nap_s: float, base: str = SONIOX) -> dict:
    v, border, file, job = Vendor(base, {"Authorization": f"Bearer {key}"}), uuid.uuid4().hex, None, None
    form = b"".join((f'--{border}\r\nContent-Disposition: form-data; name="client_reference_id"\r\n\r\n{OURS}\r\n--{border}\r\nContent-Disposition: form-data; name="file"; filename="recording"\r\n'
                     f"Content-Type: audio/wav\r\n\r\n".encode(), wav, f"\r\n--{border}--\r\n".encode()))
    try:
        file = v.ask("POST", "/v1/files", form, f"multipart/form-data; boundary={border}")["id"]
        job = v.ask("POST", "/v1/transcriptions", soniox_body(model, file, about["told"]))["id"]
        v.until(f"/v1/transcriptions/{job}", 900, nap_s)
        got = v.ask("GET", f"/v1/transcriptions/{job}/transcript")
    finally:                             # the transcription first: its file has to stay until it is done
        for path in ([f"/v1/transcriptions/{job}"] if job else []) + ([f"/v1/files/{file}"] if file else []):
            v.ask("DELETE", path, missing_is_fine=True)
    tokens = got.get("tokens") or []
    langs = Counter(t.get("language") for t in tokens if t.get("language"))
    return {"words": words_of_tokens(tokens), "model": model, "language": langs.most_common(1)[0][0] if langs else about["told"]}


def assemblyai(key: str, models: list[str], wav: bytes, about: dict, nap_s: float, base: str = ASSEMBLYAI, everywhere: bool = False) -> dict:
    v, job = Vendor(base, {"Authorization": key}), None
    url = v.ask("POST", "/v2/upload", wav, "application/octet-stream")["upload_url"]
    try:
        job = v.ask("POST", "/v2/transcript", assemblyai_body(models, url, about["told"], about["speakers"], everywhere))["id"]
        got = v.until(f"/v2/transcript/{job}", 900, nap_s)
    finally:
        if job:
            v.ask("DELETE", f"/v2/transcript/{job}", missing_is_fine=True)
    return {"words": [{"text": w["text"], "start": w["start"], "end": w["end"], "conf": w.get("confidence"), "speaker": str(w.get("speaker") or "")} for w in got.get("words") or []],
            "model": got.get("speech_model_used") or got.get("speech_model"), "language": got.get("language_code")}


def ask(folder: Path, names: list[str], usd: float, nap_s: float = 2, bases: dict[str, str] | None = None, purse=None) -> int:
    from ears import MoneyOver, Purse
    purse, failed = purse or Purse(usd), []
    for name in names:
        vendor, model = MODELS[name]
        key = os.environ.get(KEYS[vendor], "").strip()
        if not key:
            print(f"{name}: no key in {KEYS[vendor]}", file=sys.stderr)
            return 2
        for file in sorted(folder.glob("*.wav")):
            out = folder / "answers" / name / f"{file.stem}.json"
            if out.exists():
                continue
            about = json.loads(file.with_suffix(".json").read_text(encoding="utf-8"))
            try:
                purse.check()
            except MoneyOver as e:
                print(e, file=sys.stderr)
                return 4
            begin, more = time.monotonic(), {"base": bases[vendor]} if bases else {}
            if name.endswith("everywhere"):
                more["everywhere"] = True
            purse.pay(about["ms"] / 3_600_000 * USD_AN_HOUR[vendor])            # also when it fails: the vendor may bill it
            try:
                got = {"soniox": soniox, "assemblyai": assemblyai}[vendor](key, model, file.read_bytes(), about, nap_s, **more)
            except (Failed, KeyError) as e:
                failed.append(f"{name}, {file.stem}: {e if isinstance(e, Failed) else 'an answer without its id'}")
                continue
            out.parent.mkdir(parents=True, exist_ok=True)
            out.write_text(json.dumps({**got, "seconds": round(time.monotonic() - begin, 1)}, ensure_ascii=False), encoding="utf-8")
    print(f"US${purse.spent:.2f}" + "".join(f"\nno answer: {x}" for x in failed))
    return 1 if failed else 0


# ---------------------------------------------------------------- counting
def sentence_of(words: list[dict], lines: list[dict]) -> list[list[dict]]:
    """The words of each sentence: by their time first; at every border a few words may change sides, when the text says so."""
    from counting import words as read
    words = sorted(words, key=lambda w: w["start"])
    at = []
    for w in words:
        mid = (w["start"] + w["end"]) / 2
        near = min(range(len(lines)), key=lambda i: max(lines[i]["start_ms"] - mid, mid - lines[i]["end_ms"], 0))
        at.append(max(near, at[-1] if at else 0))
    said = [[w.word for w in read(x["text"], x["lang"])] for x in lines]
    heard = [[y.word for y in read(w["text"], lines[i]["lang"])] for w, i in zip(words, at)]
    like = lambda i, a, b: SequenceMatcher(None, said[i], [y for w in heard[a:b] for y in w], autojunk=False).ratio()
    cuts = [bisect_left(at, i) for i in range(len(lines))] + [len(words)]
    for i in range(1, len(lines)):
        some = range(max(cuts[i - 1], cuts[i] - NEAR), min(cuts[i + 1], cuts[i] + NEAR) + 1)
        cuts[i] = max(some, key=lambda c: (round(like(i - 1, cuts[i - 1], c) + like(i, c, cuts[i + 1]), 6), -abs(c - cuts[i])))
    return [words[a:b] for a, b in zip(cuts, cuts[1:])]


def right_voice(pairs: Counter) -> int:
    """Words that stand at the right speaker, with the labels given out as well as they can be."""
    said, found = sorted({a for a, _ in pairs}), sorted({b for _, b in pairs}, key=lambda b: -sum(n for (_, x), n in pairs.items() if x == b))[:6]
    found += [None] * (len(said) - len(found))
    return max(sum(pairs[a, b] for a, b in zip(said, some)) for some in itertools.permutations(found, len(said)))


def look(folder: Path, name: str, model: str) -> dict:
    """One recording as one model wrote it."""
    import bench_score
    from counting import COUNT
    about, got = (json.loads((folder / f).read_text(encoding="utf-8")) for f in (f"{name}.json", f"answers/{model}/{name}.json"))
    out = {"talk": about["talk"], "facts": {}, "words": 0, "wrong words": 0, "never said": 0, "speakers right": len({w["speaker"] for w in got["words"]}) == about["speakers"],
           "auto": None if about["told"] else got["language"] == about["talk"].split("-")[0], "off": [], "unsure": sum(w["conf"] is not None and w["conf"] < UNSURE for w in got["words"]),
           "shown": len(got["words"]), "digits": Counter(), "seconds a minute": got["seconds"] / (about["ms"] / 60000)}
    pairs = Counter()
    for line, mine in zip(about["lines"], sentence_of(got["words"], about["lines"])):
        c = bench_score.judge({"lang": line["lang"], "truth": line["text"], "truth_facts": line["facts"], "words": line["words"], "names": line["names"], "heard": " ".join(w["text"] for w in mine)})
        out["words"] += c.words
        out["wrong words"] += c.wrong_words
        k = 0
        for v in c.facts:
            if v.said is None:
                out["never said"] += 1
                continue
            out["facts"][f"{line['id']}/{k}"] = {"kind": v.kind, "verdict": v.verdict, "said": v.said.text, "shown": v.text or "nothing"}
            k += 1
            if v.verdict == "right" and v.said.kind in COUNT:
                out["digits"][bool(re.search(r"\d", v.text or ""))] += 1
        if mine:
            out["off"].append(mine[0]["start"] - line["start_ms"])
        pairs.update((line["speaker"], w["speaker"]) for w in mine)
    return {**out, "right voice": right_voice(pairs) if pairs else 0}


def by_chance(a: int, b: int) -> float:
    """How often would two equal models differ at least this much?"""
    n, k = a + b, min(a, b)
    return min(1.0, 2 * sum(math.comb(n, i) for i in range(k + 1)) / 2 ** n) if n else 1.0


def count(folder: Path, old: str, new: str) -> str:
    from bench_score import share, text
    names = [f.stem for f in sorted(folder.glob("*.wav")) if all((folder / "answers" / m / f"{f.stem}.json").exists() for m in (old, new))]
    seen = {m: [look(folder, n, m) for n in names] for m in (old, new)}
    talks = list(dict.fromkeys(x["talk"] for x in seen[old]))
    page = [f"# {old} → {new}", "", f"{len(names)} of {len(list(folder.glob('*.wav')))} recordings have both answers. Computer voices, several in one room: no claim for people.", ""]
    middle = lambda xs, at=0.5: sorted(xs)[min(len(xs) - 1, int(len(xs) * at))] if xs else None
    total = lambda rows, k: sum(x[k] for x in rows)
    rows_of = {t: [[x for x in seen[m] if x["talk"] == t] for m in (old, new)] for t in talks}
    facts = lambda rows: [f for x in rows for f in x["facts"].values()]
    measures = {
        "key facts right": lambda r: text(share(sum(f["verdict"] == "right" for f in facts(r)), len(facts(r)))),
        "wrong / gone / never said": lambda r: f"{sum(f['verdict'] == 'wrong' for f in facts(r))} / {sum('lost' in f['verdict'] for f in facts(r))} / {total(r, 'never said')}",
        "words right": lambda r: text(share(max(0, total(r, "words") - total(r, "wrong words")), total(r, "words"))),
        "numbers in digits": lambda r: f"{sum(x['digits'][True] for x in r)} of {sum(sum(x['digits'].values()) for x in r)}",
        "as many speakers as there are": lambda r: f"{total(r, 'speakers right')} of {len(r)}",
        "words at the right speaker": lambda r: text(share(total(r, "right voice"), total(r, "shown"))),
        "Auto finds the language": lambda r: f"{sum(x['auto'] is True for x in r)} of {sum(x['auto'] is not None for x in r)}",
        "a sentence begins too late, ms (middle, 95 of 100)": lambda r: f"{middle([y for x in r for y in x['off']])}, {middle([y for x in r for y in x['off']], .95)}",
        "words the server would underline": lambda r: text(share(total(r, "unsure"), total(r, "shown"))),
        "seconds for a minute of sound": lambda r: f"{middle([x['seconds a minute'] for x in r]):.1f}",
    }
    page += ["| |" + "".join(f" {t} |" for t in talks), "|---|" + "---|" * len(talks)]
    page += [f"| {k} |" + "".join(f" {how(rows_of[t][0])} → {how(rows_of[t][1])} |" for t in talks) for k, how in measures.items()]
    page += ["", "## Fact by fact", "", "| | only the old one has it right | only the new one | could be chance |", "|---|---|---|---|"]
    lists = []
    for t in talks:
        a, b = ({k: f for x in rows for k, f in x["facts"].items()} for rows in rows_of[t])
        lost, won = ([k for k in a if (a[k]["verdict"] == "right", b[k]["verdict"] == "right") == way] for way in ((True, False), (False, True)))
        p = by_chance(len(lost), len(won))
        page.append(f"| {t} | {len(lost)} | {len(won)} | {'yes' if p > 0.05 else 'NO'} ({p:.2f}) |")
        lists += [f"- {t}, {f['kind']}: said “{f['said']}”, {'new' if k in lost else 'old'} model: “{f['shown']}” ({f['verdict']})" for ks, x in ((lost, b), (won, a)) for k in ks for f in [x[k]]]
    return "\n".join([*page, "", "## What only one of them has right", "", *(lists or ["nothing"])]) + "\n"


def main(argv: list[str] | None = None) -> int:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("do", choices=["make", "ask", "count"])
    ap.add_argument("dir", type=lambda s: Path(s).expanduser())
    ap.add_argument("models", nargs="*", help=", ".join(MODELS))
    ap.add_argument("--round", type=int, default=4, help="whose sentences")
    ap.add_argument("--usd", type=float, help="what this run may cost at most")
    a = ap.parse_args(argv)
    if other := set(a.models) - set(MODELS):
        ap.error(f"{', '.join(sorted(other))}? There are: {', '.join(MODELS)}")
    if a.do == "make":
        make(a.dir, a.round)
        return 0
    if a.do == "ask":
        if a.usd is None or not a.models:
            ap.error("ask needs the models and --usd")
        return ask(a.dir, a.models, a.usd)
    if len(a.models) != 2:
        ap.error("count needs two models: the old one, then the new one")
    page = count(a.dir, *a.models)
    (a.dir / f"{a.models[0]}-{a.models[1]}.md").write_text(page, encoding="utf-8")
    print(page)
    return 0


if __name__ == "__main__":
    sys.exit(main())
