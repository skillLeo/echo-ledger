"""How many names does an engine write right when it is told them before the call, and does it then hear names nobody said?

    python3 one_model.py python3 names_heard.py hear  <out folder> [--rounds 003 004] [--other 001 002] [--most 60]
    python3 names_heard.py count <out folder> [--rounds ...] [--other ...]

hear: Whisper on this computer writes every clip of the rounds twice, without the names and with them as the words before the clip. The list is
what the server sends for a side: the names of names.tsv that are "on the list", in the letters of the language, and behind them other common
names that nobody says, up to --most. The clips of --other are ordinary talk without a
name, heard with the list only: whatever name of the list stands there was never said.
Answers are kept, so it can be stopped and started again. count: reads them and prints numbers only. Clips with frames no builder has seen
("locked") are left out.

An engine for the product takes its names another way (Soniox: `context.terms`), so this tells what a list does to an ear, not what Soniox will
write. For that, --answers of another engine can be counted as well: one JSON line for each clip, {"clip", "told", "text"}."""
from __future__ import annotations

import argparse
import json
import sys
from collections import Counter
from pathlib import Path

HERE = Path(__file__).resolve().parent
TOGETHER = 16
COLUMN = {"en": "en", "ar": "ar", "ur": "ur"}


def fillers(lang: str, but: set[str]) -> list[str]:
    """Common first names that the rounds never say, from the table of names that sound alike: the hardest list there is."""
    here = lambda w: any("\u0600" <= c <= "\u06ff" for c in w) == (lang != "en")
    rows = json.loads((HERE.parents[1] / "web/resources/madad/data/names.json").read_text(encoding="utf-8"))["never_the_same"]
    every = [next((w for w in one.split() if here(w)), None) for n in range(6) for row in rows for one in row[n: n + 1]]
    return [w for w in dict.fromkeys(every) if w and w not in but]


def told(lang: str, most: int) -> list[str]:
    """What an engine is told for this language, the likeliest first."""
    from counting import NAMES, bare
    listed = list(dict.fromkeys(n[COLUMN[lang]] for n in NAMES.values() if n["listed"]))
    said = {bare(x) for n in NAMES.values() for x in (n["en"], n["ar"], n["ur"], *n["more"])}
    return [*listed, *(w for w in fillers(lang, set(listed)) if bare(w) not in said)][:most]


def rows_of(rounds: list[str], names: bool) -> list[dict]:
    """The clips of these rounds: with names, or (other talk) those without one."""
    from common import sentences
    rows = [{**s, "round": r} for r in rounds for s in sentences(f"round-{r}")]
    rows = [s for s in rows if not str(s.get("talk", "")).startswith("locked")]
    return [s for s in rows if any(f[0] == "name" for f in s["facts"]) == names]


def wav_of(row: dict) -> Path:
    from common import SOUND
    return SOUND / "clean" / f"round-{row['round']}" / row.get("talk", row["lang"]) / f"{row['id']}.wav"


def kept(folder: Path) -> dict[tuple[str, bool], str]:
    p = folder / "answers.jsonl"
    lines = p.read_text(encoding="utf-8").splitlines() if p.exists() else []
    return {(a["clip"], a["told"]): a["text"] for a in map(json.loads, lines)}


def hear(a) -> int:
    import mlx.core as mx
    from ear_whisper import Whisper, side_by_side
    from mlx_whisper.audio import N_FRAMES, N_SAMPLES, log_mel_spectrogram, pad_or_trim
    from mlx_whisper.decoding import DecodingOptions
    from mlx_whisper.tokenizer import get_tokenizer
    a.out.mkdir(parents=True, exist_ok=True)
    done, ear = kept(a.out), Whisper()
    ear.load()
    tk = get_tokenizer(True, num_languages=ear.model.num_languages, language="en", task="transcribe")
    room = ear.model.dims.n_text_ctx // 2 - 1          # the words before a clip: Whisper reads the last of them only

    def before(lang: str) -> list[int]:
        names = told(lang, a.most)
        while len(tokens := tk.encode(" " + ("، " if lang != "en" else ", ").join(reversed(names)) + ".")) > room:      # the likeliest stand last
            names.pop()
        print(f"{lang}: told {len(names)} names, {len(tokens)} pieces", file=sys.stderr, flush=True)
        return tokens
    prompts = {lang: before(lang) for lang in COLUMN}
    named, other = rows_of(a.rounds, True), rows_of(a.other, False)
    with (a.out / "answers.jsonl").open("a", encoding="utf-8") as out:
        for with_list in (True, False):
            for lang in COLUMN:
                left = [r for r in [*named, *(other if with_list else [])] if r["lang"] == lang and (r["id"], with_list) not in done and wav_of(r).exists()]
                for i in range(0, len(left), TOGETHER):
                    part = left[i: i + TOGETHER]
                    mels = [log_mel_spectrogram(ear.samples(wav_of(r)), n_mels=ear.model.dims.n_mels, padding=N_SAMPLES) for r in part]
                    sound = mx.stack([pad_or_trim(m[: min(N_FRAMES, m.shape[-2] - N_FRAMES)], N_FRAMES, axis=-2).astype(mx.float16) for m in mels])
                    options = DecodingOptions(language=lang, temperature=0.0, prompt=prompts[lang] if with_list else [], fp16=True)
                    for r, got in zip(part, side_by_side()(ear.model, options).run(ear.encoder(sound))):
                        out.write(json.dumps({"clip": r["id"], "told": with_list, "text": got.text.strip()}, ensure_ascii=False) + "\n")
                    out.flush()
                print(f"told {with_list} {lang}: {len(left)} clips", file=sys.stderr, flush=True)
    return 0


def judged(row: dict, text: str) -> list[tuple[str, str]]:
    """Each name of the line and each one that nobody said, as (name or new name, verdict)."""
    from bench_score import said_facts
    from counting import NAMES, count
    said = said_facts({"truth": row["text"], "lang": row["lang"], "truth_facts": row["facts"], "words": row.get("words") or None})
    kind = lambda v: v.kind if v.said is None else "name" if NAMES[v.said.value]["listed"] else "new name"
    return [(kind(v), v.verdict) for v in count(row["text"], text, said, [], row["lang"], True).facts if v.kind in ("name", "new name")]


def table(rows: list[dict], other: list[dict], answers: dict[tuple[str, bool], str], seconds) -> dict[bool, dict]:
    """For each way, told and not told: the names that were said, and those that nobody said in an hour of other talk."""
    out = {}
    for with_list in (False, True):
        c, hours, wrong = Counter(), 0.0, 0
        for r in rows:
            if (r["id"], not with_list) in answers and (r["id"], with_list) in answers:           # only clips that were heard both ways
                c.update((r["lang"], *v) for v in judged(r, answers[r["id"], with_list]))
        for r in other:
            if (r["id"], with_list) in answers:
                hours += seconds(r) / 3600
                wrong += sum(v == "never said" for _, v in judged(r, answers[r["id"], with_list]))
        out[with_list] = {"counts": c, "hours": hours, "never said": wrong}
    return out


def share(c: Counter, kind: str, lang: str | None = None) -> tuple[int, int]:
    here = {k: n for k, n in c.items() if k[1] == kind and k[2] != "never said" and lang in (None, k[0])}
    return sum(n for k, n in here.items() if k[2] == "right"), sum(here.values())


def seconds_of(row: dict) -> float:
    import wave
    with wave.open(str(wav_of(row))) as w:
        return w.getnframes() / w.getframerate()


def show(a) -> int:
    ways = table(rows_of(a.rounds, True), rows_of(a.other, False), kept(a.out), seconds_of)
    for with_list, way in ways.items():
        print("told the names" if with_list else "told nothing")
        for kind in ("name", "new name"):
            cells = [f"{lang or 'all'} {right} of {every}" + (f" ({100 * right / every:.1f} %)" if every else "") for lang in (None, *COLUMN) for right, every in [share(way["counts"], kind, lang)]]
            print(f"  {'on the list' if kind == 'name' else 'not on it'}: " + ", ".join(cells))
        print(f"  names nobody said: {sum(n for k, n in way['counts'].items() if k[2] == 'never said')} in these lines" + (f", {way['never said']} in {way['hours']:.2f} hours of other talk" if way["hours"] else ""))
    return 0


def main(argv: list[str] | None = None) -> int:
    p = argparse.ArgumentParser()
    p.add_argument("what", choices=["hear", "count"])
    p.add_argument("out", type=Path)
    p.add_argument("--rounds", nargs="+", default=["003", "004"])
    p.add_argument("--other", nargs="+", default=["001", "002"])
    p.add_argument("--most", type=int, default=100)
    a = p.parse_args(argv)
    return {"hear": hear, "count": show}[a.what](a)


if __name__ == "__main__":
    sys.exit(main())
