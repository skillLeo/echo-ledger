"""The engines for finished calls: the same calls as live.py plays, each sent whole, as a recording is sent after a call.

    ELEVENLABS_API_KEY=...  python3 finished.py scribe-v3 <calls> <answers> --usd 0.55 --talks ar,ar-en,ur,ur-en        (also scribe-v2)
    GROQ_API_KEY=...        python3 finished.py whisper   <calls> <answers> --usd 0.25 --talks ur,ur-en,en
    ASSEMBLYAI_API_KEY=...  python3 finished.py assemblyai-3.7 <calls> <answers> --usd 0.15 --talks en                (also assemblyai-3.5; assemblyai-2 for ar and ur)
    AZURE_SPEECH_KEY=...    python3 finished.py mai-2.5   <calls> <answers> --usd 1.80          with MAI_HOST=<name>.services.ai.azure.com

All options are those of live.py. Each engine is asked as the server of the app asks it (web/app/Stt/Drivers), one voice in one file, without a list of
names. The language is always named. AssemblyAI is asked in Europe only, and what it kept of a call is deleted when the answer is here."""
from __future__ import annotations

import contextlib
import json
import sys
import time
import uuid
from http.client import HTTPException
from pathlib import Path
from urllib.error import HTTPError, URLError
from urllib.request import Request, urlopen

HERE = Path(__file__).resolve().parent
if str(HERE) not in sys.path:
    sys.path.insert(0, str(HERE))
import live  # noqa: E402
from live import Failed, word_for  # noqa: E402

EVERY_S, PATIENCE_S = 3.0, 600                   # how often a slow answer is asked for, and how long


def send(method: str, url: str, headers: dict[str, str], body: bytes | None = None, seconds: int = 300) -> dict:
    """An error is one word. What the vendor wrote about it is never shown: it may hold the key or what was said."""
    try:
        with urlopen(Request(url, body, {"User-Agent": "live-hearing-test", **headers}, method=method), timeout=seconds) as a:
            return json.loads(a.read() or b"{}")
    except HTTPError as x:
        x.close()
        raise Failed(f"{word_for(x.code)} {x.code}") from None
    except (URLError, HTTPException, OSError):
        raise Failed("network") from None
    except ValueError:
        raise Failed("vendor_error") from None


def form(fields: list[tuple[str, str]], file: tuple[str, Path]) -> tuple[dict[str, str], bytes]:
    line = uuid.uuid4().hex
    parts = [f'--{line}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode() for k, v in fields]
    parts.append(f'--{line}\r\nContent-Disposition: form-data; name="{file[0]}"; filename="call.wav"\r\nContent-Type: audio/wav\r\n\r\n'.encode() + file[1].read_bytes() + b"\r\n")
    return {"Content-Type": f"multipart/form-data; boundary={line}"}, b"".join([*parts, f"--{line}--\r\n".encode()])


class Finished(live.Engine):
    """ask() sends one call and gives back [[None, answer]]: a finished call has no clock."""

    def over(self, m: dict) -> bool:
        return True

    def words(self, m: dict) -> list[tuple[str, float, float]]:
        return []

    def read(self, m: dict) -> list[tuple]:
        return [(" " + text.strip(), round(start), round(end), True) for text, start, end in self.words(m) if text.strip()]


class ScribeV3(Finished):
    key, usd, url, model = "ELEVENLABS_API_KEY", 0.20, "https://api.elevenlabs.io", "scribe_v3"

    def ask(self, url: str, key: str, wav: Path) -> list[list]:
        about, body = form([("model_id", self.model), ("language_code", self.lang), ("diarize", "false"), ("timestamps_granularity", "word"), ("tag_audio_events", "false")], ("file", wav))
        return [[None, send("POST", f"{url}/v1/speech-to-text", {"xi-api-key": key, **about}, body)]]

    def words(self, m: dict) -> list[tuple[str, float, float]]:
        return [(w["text"], w["start"] * 1000, w["end"] * 1000) for w in m.get("words", []) if w.get("type", "word") == "word"]


class ScribeV2(ScribeV3):
    """Today's engine for finished Arabic calls."""
    model = "scribe_v2"


class Whisper(Finished):
    """Today's first engine for finished calls in Urdu and English. The free plan takes 30 minutes of sound in an hour, 2 hours and 100 calls in a day."""
    key, usd, url, model, pace = "GROQ_API_KEY", 0.111, "https://api.groq.com", "whisper-large-v3", 2.05

    def ask(self, url: str, key: str, wav: Path) -> list[list]:
        about, body = form([("model", self.model), ("response_format", "verbose_json"), ("temperature", "0"), ("timestamp_granularities[]", "segment"), ("timestamp_granularities[]", "word"), ("language", self.lang)], ("file", wav))
        return [[None, send("POST", f"{url}/openai/v1/audio/transcriptions", {"Authorization": f"Bearer {key}", **about}, body)]]

    def words(self, m: dict) -> list[tuple[str, float, float]]:
        return [(w["word"], w["start"] * 1000, w["end"] * 1000) for w in m.get("words", [])]


class AssemblyAI37(Finished):
    key, usd, url, model = "ASSEMBLYAI_API_KEY", 0.21, "https://api.eu.assemblyai.com", "assemblyai-stt-3-7"

    def ask(self, url: str, key: str, wav: Path) -> list[list]:
        head = {"Authorization": key}
        there = send("POST", f"{url}/v2/upload", {**head, "Content-Type": "application/octet-stream"}, wav.read_bytes()).get("upload_url")
        if not there:
            raise Failed("vendor_error")
        body = {"audio_url": there, "speech_models": [self.model], **self.language(), "punctuate": True, "format_text": True, "disfluencies": False, **self.more()}
        job = send("POST", f"{url}/v2/transcript", {**head, "Content-Type": "application/json"}, json.dumps(body).encode())["id"]
        until = time.monotonic() + PATIENCE_S
        try:
            while (m := send("GET", f"{url}/v2/transcript/{job}", head)).get("status") not in ("completed", "error"):
                if time.monotonic() > until:
                    raise Failed("timeout")
                time.sleep(EVERY_S)
        finally:
            self.forget(f"{url}/v2/transcript/{job}", head, job)
        if m["status"] == "error":
            raise Failed("vendor_error")
        if m.get("speech_model_used", self.model) != self.model:
            raise Failed("another_model")            # it may quietly take another one, and then the table would be wrong
        return [[None, {k: m.get(k) for k in ("speech_model_used", "language_code", "audio_duration", "words")}]]

    def forget(self, url: str, head: dict[str, str], job: str) -> None:
        """Nothing of a call stays there. A copy that cannot be deleted does not cost the answer, which is paid, but its number is shown, so that somebody deletes it."""
        for go in range(3):
            with contextlib.suppress(Failed):
                send("DELETE", url, head)
                return
            time.sleep(EVERY_S)
        print(f"still there: {job}", file=sys.stderr)

    def more(self) -> dict:
        """Channels, speakers and the list of names, in the words of the app's server."""
        many = self.wanted.get("speakers", 0)
        return {**({"multichannel": True} if self.wanted.get("channels", 1) > 1 else {}), **({"keyterms_prompt": self.wanted["list"]} if self.wanted.get("list") else {}),
                **({"speaker_labels": True, **({"speakers_expected": 2} if many == 2 else {"speaker_options": {"min_speakers_expected": 3}})} if many else {})}

    def language(self) -> dict:
        """A customer who chose Arabic or Urdu gets English with it. choice: "one" names only the language."""
        return {"language_codes": live.both(self.lang)} if self.lang != "en" and "one" not in self.choice else {"language_code": self.lang}

    def words(self, m: dict) -> list[tuple[str, float, float]]:
        return [(w["text"], w["start"], w["end"]) for w in m.get("words") or []]


class AssemblyAI35(AssemblyAI37):
    """Universal-3.5 Pro: its maker switches it off on 1 March 2027."""
    model = "universal-3-5-pro"


class AssemblyAI2(AssemblyAI37):
    """What the server of the app asks this maker for today when a customer chose Arabic or Urdu: two languages, one of them English."""
    usd, model = 0.15, "universal-2"


class Mai25(Finished):
    key, usd, url, model = "AZURE_SPEECH_KEY", 0.54, "https://{host}", "MAI-Transcribe-2.5"

    def ask(self, url: str, key: str, wav: Path) -> list[list]:
        how = {"locales": [self.lang], "enhancedMode": {"enabled": True, "model": self.model, "timestamps": "word"}}
        about, body = form([("definition", json.dumps(how))], ("audio", wav))
        url = url.replace(".services.ai.azure.com", ".cognitiveservices.azure.com")          # the other address of the same resource
        return [[None, send("POST", f"{url}/speechtotext/transcriptions:transcribe?api-version=2025-10-15", {"Ocp-Apim-Subscription-Key": key, **about}, body)]]

    def words(self, m: dict) -> list[tuple[str, float, float]]:
        return [(w["text"], w["offsetMilliseconds"], w["offsetMilliseconds"] + w["durationMilliseconds"]) for p in m.get("phrases", []) for w in p.get("words", [])]


ENGINES = {"scribe-v3": ScribeV3, "scribe-v2": ScribeV2, "whisper": Whisper, "assemblyai-3.7": AssemblyAI37, "assemblyai-3.5": AssemblyAI35, "assemblyai-2": AssemblyAI2, "mai-2.5": Mai25}

if __name__ == "__main__":
    sys.exit(live.main(engines=ENGINES, about=__doc__))
