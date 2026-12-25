"""Shared paths and loaders for the layer-1 bench. Reads the starter (never changes it)."""
from __future__ import annotations

import json
import os
import re
import sys
from contextlib import contextmanager
from pathlib import Path

sys.dont_write_bytecode = True
BENCH = Path(__file__).resolve().parent
# The shared rules and tables (key_facts.py, score.py, data/, reading/). Set MADAD_STARTER to their folder.
STARTER = Path(os.environ.get("MADAD_STARTER", "")).expanduser()
if not (STARTER / "key_facts.py").exists():
    sys.exit("set MADAD_STARTER to the folder that holds key_facts.py, score.py, data/ and reading/")
# Everything generated (sound, runs, logs) lives outside the repository: sound never goes into git.
WORK = Path(os.environ.get("MADAD_BENCH_WORK", "~/madad-bench")).expanduser()
SOUND = WORK / "sound"
RUNS = WORK / "runs"
sys.path.insert(0, str(STARTER))

import key_facts  # noqa: E402  (starter)

RULES = os.environ.get("MADAD_RULES", "")      # a program from rules.py: the rules as the app ships them, not the Python reference
if RULES:
    import rules  # noqa: E402
    shipped = rules.take_over(RULES)
# The names list of the call, {"names": [{"id", "kind", "forms"}]}: only people, companies and places a user would write down before a call.
CALL_NAMES = None
if os.environ.get("MADAD_NAMES"):
    from names import NameList  # noqa: E402  (starter)
    CALL_NAMES = rules.Names(shipped) if RULES else NameList(json.loads(Path(os.environ["MADAD_NAMES"]).read_text(encoding="utf-8"))["names"])

LANGS = ("ar", "ur", "en")
# Voices that are heard on clean sound only. eSpeak's Urdu says the right phonemes, but Whisper gets about 100 of 100 words wrong with it (19
# with the Urdu Matcha voice). It keeps its own row in every table, so nobody can say it was hidden, and it is left out where sounds are compared:
# six more sounds of it would cost hours and tell nothing.
CLEAN_ONLY = {("espeak", "ur+m3"), ("espeak", "ur+f2")}


def facts_of(text: str, lang: str) -> list[list]:
    """The reader's facts in the shared table's shape [kind, value, unit]."""
    return [[f.kind, f.value, f.unit] for f in key_facts.read(text, lang)]


def hard(facts: list[list]) -> list[list]:
    """Key facts that count for the gate (the hand tables mark none as soft; kept for clarity)."""
    return [f for f in facts if f]


def sentences(which: str = "layer1") -> list[dict]:
    """Every layer-1 sentence: the reading lists (facts from data/key_facts.json, written by hand) and the sound-alike pairs.
    round-007: the new sentences of round 7 (new_sentences.py)."""
    if which != "layer1":
        return [json.loads(line) for line in (WORK / f"rounds/{which.removeprefix('round-')}.jsonl").read_text(encoding="utf-8").splitlines()]
    table = {c["id"]: c for c in json.loads((STARTER / "data/key_facts.json").read_text(encoding="utf-8"))["read"]}
    out = []
    for lang in LANGS:
        for line in (STARTER / f"reading/{lang}.txt").read_text(encoding="utf-8").splitlines():
            m = re.match(r"^(R\d+)\t(.+)$", line)
            if not m:
                continue
            sid, text = m.group(1), m.group(2).strip()
            case = table[sid]
            assert case["text"].strip() == text and case["lang"] == lang, sid
            out.append({"id": sid, "lang": lang, "set": "reading", "text": text, "facts": case["facts"]})
    for line in (BENCH / "pairs.tsv").read_text(encoding="utf-8").splitlines():
        if not line.startswith("P-"):
            continue
        sid, lang, text, facts = line.split("\t")
        out.append({"id": sid, "lang": lang, "set": "pairs", "text": text, "facts": json.loads(facts)})
    return out


@contextmanager
def finished(dst: Path):
    """Gives a temporary path beside dst and renames it only when the work succeeded: a stopped run never leaves half a clip,
    which the next run would take for a finished one."""
    dst.parent.mkdir(parents=True, exist_ok=True)
    tmp = dst.with_name(f".{dst.stem}.{os.getpid()}.part{dst.suffix}")
    try:
        yield tmp
        os.replace(tmp, dst)
    finally:
        tmp.unlink(missing_ok=True)
