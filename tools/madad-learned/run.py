"""Does a corrected name come out right in the next call, with the real first ear?

    SONIOX_API_KEY=... python3 run.py --out FOLDER [--url ws://127.0.0.1:PORT/transcribe-websocket]
    python3 run.py --out FOLDER --clips        only makes the clips; costs nothing

The twelve names and words are those of web/tests/Feature/Madad/fixtures/thirty_corrections.json. A voice of this Mac says the sentence of the
next call, with the right name, into a file and never through the speakers. The engine hears each clip two times: once as before the correction,
without a name, and once as after it, with the names the server sends it then (SttManager::keytermsFor). A name counts as right only when it is
written exactly as the person typed it. Each language stands alone. A number that nobody said would be counted too: there is none in any sentence.

At most 24 clips of 12 seconds are heard: 5 minutes of a stream, US$0.01 at US$0.12 an hour. It stops by itself at US$0.50.
Needs a Mac (say, afconvert). The Urdu lines are said by a Hindi voice, because the Mac has no Urdu one. The Arabic and Urdu lines are not yet
checked by native speakers. All names are invented."""
from __future__ import annotations

import argparse
import json
import os
import re
import subprocess
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
SHEET = HERE.parent.parent / "web/tests/Feature/Madad/fixtures/thirty_corrections.json"
EAR = HERE.parent / "madad-bench/match/live_ear.py"
VOICES = {"en": "Samantha", "ar": "Majed", "ur": "Lekha"}
MOST_USD = 0.50
# The same Urdu words in the letters the Hindi voice reads.
SPOKEN = {
    "N08": "क्या ज़ोहेब दफ़्तर आए थे?",
    "N09": "कल गुलनाज़ काग़ज़ भेजेंगी।",
    "N10": "क्या प्लास्टर हो गया?",
    "N12": "क्या ब्लू काइट ने जवाब दिया?",
}


def plain(text: str) -> str:
    """Small letters, without signs, one space between words."""
    return " ".join(re.sub(r"[^\w\s]", " ", text.lower()).split())


def is_right(name: str, text: str) -> bool:
    return f" {plain(name)} " in f" {plain(text)} "


def clip(case: dict, folder: Path) -> Path:
    wav = folder / f"{case['id']}.wav"
    if not wav.exists():
        said = folder / f"{case['id']}.aiff"
        subprocess.run(["say", "-v", VOICES[case["lang"][:2]], "-o", str(said), SPOKEN.get(case["id"], case["next_right"])], check=True)
        subprocess.run(["afconvert", "-f", "WAVE", "-d", "LEI16@16000", "-c", "1", str(said), str(wav)], check=True)
        said.unlink()
    return wav


def hear(cases: list[dict], folder: Path, names: list[str], url: str | None) -> dict[str, dict]:
    listed = folder / "names.json"
    listed.write_text(json.dumps({"names": [{"id": f"n-k{n}", "kind": "product", "forms": [name]} for n, name in enumerate(names)]}, ensure_ascii=False), encoding="utf-8")
    asked = "".join(json.dumps({"id": c["id"], "lang": c["lang"][:2], "wav": str(clip(c, folder))}) + "\n" for c in cases)
    more = [*(["--names"] if names else []), *(["--url", url] if url else [])]
    out = subprocess.run([sys.executable, str(EAR), *more], input=asked, capture_output=True, text=True, env={**os.environ, "MADAD_NAMES": str(listed)}, check=False)
    lines = [json.loads(line) for line in out.stdout.splitlines() if line.strip()]
    if not lines or not lines[0].get("ready"):
        sys.exit(f"The ear did not start: {lines[0].get('error') if lines else 'no answer'}")
    return {line["id"]: line for line in lines[1:]}


def main(argv: list[str] | None = None) -> int:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--out", required=True, type=Path, help="a folder for the clips and the result")
    ap.add_argument("--clips", action="store_true", help="only make the clips")
    ap.add_argument("--url", help="a pretend engine on this computer")
    a = ap.parse_args(argv)
    a.out.mkdir(parents=True, exist_ok=True)
    cases = json.loads(SHEET.read_text(encoding="utf-8"))["names"]
    if a.clips:
        print(len([clip(c, a.out) for c in cases]), "clips")
        return 0
    before = hear(cases, a.out, [], a.url)
    usd = sum(x.get("cost_usd", 0) for x in before.values())
    if usd * 2 > MOST_USD:
        sys.exit(f"Stopped: US${usd:.4f} for the first round.")
    # A word that is no name is only corrected in the text: no engine hears of it.
    after = hear(cases, a.out, [c["right"] for c in cases if c["listens"]], a.url)
    usd += sum(x.get("cost_usd", 0) for x in after.values())
    rows = [{"id": c["id"], "lang": c["lang"], "what": c["what"], "listens": c["listens"],
             **{when: None if "error" in x[c["id"]] else is_right(c["right"], x[c["id"]]["text"]) for when, x in (("before", before), ("after", after))},
             "numbers": sum(bool(re.search(r"\d", x[c["id"]].get("text", ""))) for x in (before, after))} for c in cases]
    (a.out / "result.json").write_text(json.dumps({"rows": rows, "before": before, "after": after, "usd": round(usd, 5)}, ensure_ascii=False, indent=1), encoding="utf-8")
    word = {True: "right", False: "wrong", None: "no answer"}
    for r in rows:
        print(f"{r['id']} {r['lang']:<6}{r['what']:<9} before {word[r['before']]:<10} after {word[r['after']]:<10}{'' if r['listens'] else ' (only the text is corrected)'}")
    for lang in dict.fromkeys(r["lang"] for r in rows):
        mine = [r for r in rows if r["lang"] == lang]
        print(f"{lang}: before {sum(r['before'] is True for r in mine)} of {len(mine)}, after {sum(r['after'] is True for r in mine)} of {len(mine)}")
    print(f"numbers that nobody said: {sum(r['numbers'] for r in rows)} · US${usd:.4f}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
