"""One question to AssemblyAI with a real key: does a request for a recording take `disfluencies: false`, and what does it do to "um" and "uh"?

    el-secret --env ASSEMBLYAI_API_KEY=<name of the test key> -- python3 assemblyai_check.py [--out answers.json]

Six short requests with the fields the server sends today (AssemblyAiDriver::submitFinal, one channel): English and Auto with today's models, English
with the model that follows them, each without and with the field. The sound is a computer voice of this Mac, about six seconds, so all six cost
less than one US cent. Every transcript is deleted at the vendor right after it was read. The key is never printed. What the vendor writes when it
refuses stands only in the file: it can quote what we sent."""
from __future__ import annotations

import argparse
import json
import os
import re
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.request
from pathlib import Path

SAID = "Um, the new price is, uh, nine thousand riyals. Um, we do not, uh, deliver on Friday."
TODAY, NEXT = ["universal-3-5-pro", "universal-2"], ["assemblyai-stt-3-7"]
FILLER = re.compile(r"\b(?:u+h*m+|u+h+|e+r+m*|h+m+)\b", re.I)


def jobs(auto: list[str]) -> list[tuple[str, dict]]:
    english, any_language = {"language_code": "en"}, {"language_detection": True, "language_detection_options": {"expected_languages": auto, "fallback_language": "auto"}}
    out = []
    for name, models, language in (("English, today's models", TODAY, english), ("Auto, today's models", TODAY, any_language), ("English, the next model", NEXT, english)):
        for more, field in (("without the field", {}), ("disfluencies: false", {"disfluencies": False})):
            out.append((f"{name}, {more}", {"speech_models": models, "multichannel": False, "punctuate": True, "format_text": True, **language, **field}))
    return out


def computer_voice() -> bytes:
    with tempfile.TemporaryDirectory() as d:
        wav = Path(d) / "said.wav"
        subprocess.run(["say", "-o", str(wav), "--data-format=LEI16@16000", SAID], check=True)
        return wav.read_bytes()


class Vendor:
    def __init__(self, key: str, base: str):
        self.key, self.base = key, base

    def ask(self, method: str, path: str, body=None) -> tuple[int, dict]:
        raw = isinstance(body, bytes)
        r = urllib.request.Request(self.base + path, method=method, data=body if raw or body is None else json.dumps(body).encode(),
                                   headers={"Authorization": self.key, "Content-Type": "application/octet-stream" if raw else "application/json"})
        try:
            with urllib.request.urlopen(r, timeout=60) as got:
                status, text = got.status, got.read().decode("utf-8", "replace")
        except urllib.error.HTTPError as e:
            status, text = e.code, e.read().decode("utf-8", "replace")
        try:
            return status, json.loads(text.replace(self.key, "***"))
        except ValueError:
            return status, {"error": text.replace(self.key, "***")[:500]}


def one(v: Vendor, url: str, body: dict, wait_s: float, nap_s: float) -> dict:
    t = time.monotonic()
    status, got = v.ask("POST", "/v2/transcript", {"audio_url": url, **body})
    out = {"status": status}
    if status != 200 or not got.get("id"):
        said = json.dumps(got)
        return {**out, "result": "refused", "fields it names": [k for k in body if re.search(rf"\b{k}\b", said)], "vendor's words": got}
    i, path = got["id"], f"/v2/transcript/{got['id']}"
    while got.get("status") not in ("completed", "error") and time.monotonic() - t < wait_s:
        time.sleep(nap_s)
        _, got = v.ask("GET", path)
    text = got.get("text") or ""
    out |= {"result": got.get("status") or "no answer", "model": got.get("speech_model_used") or got.get("speech_model"), "language": got.get("language_code"), "filler words": len(FILLER.findall(text)),
            "price right": bool(re.search(r"\b9,?000\b|nine thousand", text, re.I)), "not is there": bool(re.search(r"\bnot\b|n't\b", text, re.I)), "seconds": round(time.monotonic() - t, 1), "text": text}
    if out["result"] == "error":
        out["vendor's words"] = got.get("error")
    out["deleted at the vendor"] = v.ask("DELETE", path)[0] == 200
    return out


def main(argv: list[str] | None = None, sound=computer_voice, base: str = "https://api.eu.assemblyai.com", nap_s: float = 2) -> int:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--auto", default="en,ar,ur", help="the languages Auto may pick")
    ap.add_argument("--out", type=Path, help="everything, also the vendor's words when it refuses")
    a = ap.parse_args(argv)
    if not (key := os.environ.get("ASSEMBLYAI_API_KEY", "").strip()):
        sys.exit("no key: el-secret --env ASSEMBLYAI_API_KEY=<name of the test key> -- python3 assemblyai_check.py")
    v = Vendor(key, base)
    clip, rows = sound(), {}
    for name, body in jobs(a.auto.split(",")):               # each its own upload: the vendor deletes the sound together with its transcript
        status, got = v.ask("POST", "/v2/upload", clip)
        if status != 200 or not got.get("upload_url"):
            print(f"the sound was not taken: {status}")
            return 1
        rows[name] = one(v, got["upload_url"], body, 180, nap_s)
    if a.out:
        a.out.write_text(json.dumps(rows, ensure_ascii=False, indent=1), encoding="utf-8")
    print(f"said: {len(FILLER.findall(SAID))} filler words, 9,000 riyals, one “not”\n| request | answer | model | filler words | price | not | deleted |\n|---|---|---|---|---|---|---|")
    for name, r in rows.items():
        yes = lambda k: "" if k not in r else "yes" if r[k] else "NO"
        print(f"| {name} | {r['status']} {r['result']}{' (names ' + ', '.join(r['fields it names']) + ')' if r.get('fields it names') else ''} | {r.get('model') or ''} | {r.get('filler words', '')} | {yes('price right')} | {yes('not is there')} | {yes('deleted at the vendor')} |")
    return 0 if all(r.get("deleted at the vendor", True) for r in rows.values()) else 1


if __name__ == "__main__":
    sys.exit(main())
