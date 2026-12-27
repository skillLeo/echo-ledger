"""Soniox for finished calls, beside the engines of finished.py: a call is sent whole, as a recording is sent after a call.

    SONIOX_API_KEY=... python3 soniox_file.py ask soniox-file <calls> <answers> --usd 0.08 --talks ar          every engine and every option of finished.py
    python3 soniox_file.py fleurs <calls> <answers> --rows <rows.jsonl> --today whisper                        the count of fleurs_count.py
    python3 soniox_file.py ruler <calls> <answers> --today whisper                                             the count of count.py

It is asked as our server asks for a finished recording (web/app/Stt/Drivers/SonioxDriver.php): the languages of the choice, and only these. One side of a
call is one file, so no speakers are told apart. No list of names. What Soniox kept of a call is deleted when the answer is here.
The two counting programs stay as they are: they only learn that there is one more engine."""
from __future__ import annotations

import json
import sys
import time
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path[:0] = [p for p in (str(HERE), str(HERE.parent), str(HERE.parent / "match")) if p not in sys.path]
import finished  # noqa: E402
import live  # noqa: E402
from finished import Finished, form, send  # noqa: E402
from live import Failed  # noqa: E402


class SonioxFile(Finished):
    """US$0.10 for an hour of sound (soniox.com/pricing, read on 28 December 2026). It writes pieces of words: one that begins with a space begins a word."""
    key, usd, url, model = "SONIOX_API_KEY", 0.10, "https://api.soniox.com", "stt-async-v6"

    def ask(self, url: str, key: str, wav: Path) -> list[list]:
        head, made = {"Authorization": f"Bearer {key}"}, []
        try:
            about, sound = form([], ("file", wav))
            file = send("POST", f"{url}/v1/files", {**head, **about}, sound).get("id")
            if not file:
                raise Failed("vendor_error")
            made.append(f"files/{file}")
            how = {"model": self.model, "file_id": file, "language_hints": live.both(self.lang), "language_hints_strict": True}
            job = send("POST", f"{url}/v1/transcriptions", {**head, "Content-Type": "application/json"}, json.dumps(how).encode()).get("id")
            if not job:
                raise Failed("vendor_error")
            made.append(f"transcriptions/{job}")
            until = time.monotonic() + finished.PATIENCE_S
            while (now := send("GET", f"{url}/v1/{made[-1]}", head).get("status")) not in ("completed", "error"):
                if time.monotonic() > until:
                    raise Failed("timeout")
                time.sleep(finished.EVERY_S)
            if now == "error":
                raise Failed("vendor_error")
            pieces = send("GET", f"{url}/v1/{made[-1]}/transcript", head).get("tokens")
            if not isinstance(pieces, list):
                raise Failed("vendor_error")
            return [[None, {"tokens": pieces}]]
        finally:
            for thing in reversed(made):             # an answer that is paid for is not thrown away because the cleaning failed
                try:
                    send("DELETE", f"{url}/v1/{thing}", head)
                except Failed as x:
                    print(f"{wav.stem}: {thing.split('/')[0]} not deleted at Soniox: {x}", flush=True)

    def words(self, m: dict) -> list[tuple[str, float, float]]:
        out = []
        for t in m.get("tokens", []):
            if not t["text"] or t["text"] in live.MARKS:
                continue
            if out and not t["text"][0].isspace():
                out[-1] = (out[-1][0] + t["text"], out[-1][1], max(out[-1][2], t["end_ms"]))
            else:
                out.append((t["text"], t["start_ms"], t["end_ms"]))
        return out


finished.ENGINES["soniox-file"] = SonioxFile         # before count.py is read: it makes its own list of engines


def main(argv: list[str] | None = None) -> int:
    do, *rest = (sys.argv[1:] if argv is None else argv) or [""]
    if do == "ask":
        return live.main(rest, finished.ENGINES, __doc__)
    if do == "fleurs":
        import fleurs_count
        return fleurs_count.main(rest)
    if do == "ruler":
        import count
        return count.main(rest)
    print(__doc__)
    return 2


if __name__ == "__main__":
    sys.exit(main())
