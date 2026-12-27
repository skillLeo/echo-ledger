"""Plays the calls of tapes.py to one live engine at the speed of speech, and writes down what it heard and when.

    SONIOX_API_KEY=...      python3 live.py soniox        <calls> <answers> --usd 0.50
    ASSEMBLYAI_API_KEY=...  python3 live.py assemblyai    <calls> <answers> --usd 1.10       (also assemblyai-now, assemblyai-agent)
    OPENAI_API_KEY=...      python3 live.py openai        <calls> <answers> --usd 3.20       (also openai-whisper)
    AZURE_SPEECH_KEY=...    python3 live.py mai           <calls> <answers> --usd 1.70       with MAI_HOST=<name>.services.ai.azure.com and MAI_DEPLOYMENT
    ELEVENLABS_API_KEY=...  python3 live.py scribe-live   <calls> <answers> --usd 0.70
    MUNSIT_API_KEY=...      python3 live.py munsit        <calls> <answers> --usd 0.40 --talks ar,ar-en
    python3 live.py soniox <calls> <answers> --plan                                          asks nobody: how many calls, minutes and dollars are left

What is there already is not asked again, so a stopped run goes on with the same command. A run never begins a call that would cost more than --usd.
A key is read from the environment and goes to its engine only. An answer keeps everything the engine sent, so it can be counted again without paying.

For every sentence: text (only what the engine called final), first_ms (from its first sound until a first word of it can be read), settled_ms (from its
last sound until its last word is final). Engines that give no time for a word (OpenAI, Microsoft) want to be told where a sentence ends. They are told
half a second after its last sound, as our own finder of silence would do it, and never by the other engines' clock."""
from __future__ import annotations

import argparse
import base64
import contextlib
import json
import os
import queue
import re
import socket
import ssl
import sys
import threading
import time
import unicodedata
import wave
from array import array
from collections import Counter
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
from urllib.parse import parse_qsl, quote, urlencode, urlsplit

HERE = Path(__file__).resolve().parent
sys.path[:0] = [p for p in (str(HERE), str(HERE.parent / "match")) if p not in sys.path]
from live_ear import MARKS, Failed, Socket, word_for  # noqa: E402

STEP_MS, TOLD_MS, WAIT_S, CLOCK = 100, 500, 45, -1          # how much sound goes out at once; when a sentence is over; how long the last answer may take
NEAR_MS = 2500                                             # the time an engine gives to a word may be wrong by this much
MIXED = ("ur-en", "ar-en")
ENDS = tuple(".?!؟۔।")
NAMED = {"en": "English", "ar": "Arabic", "ur": "Urdu"}


def parse(query: str) -> dict[str, str]:
    return dict(parse_qsl(query))


AUTO = ["en", "ur", "ar"]      # what the server names to an engine when the customer's language is Auto (LanguageChoice.php, AUTO_DEFAULT)


def both(lang: str) -> list[str]:
    return [lang] if lang == "en" else [lang, "en"]


class Stream(Socket):
    """The bench's WebSocket. This one keeps what stands behind the "?" of an address, and two threads may send. An engine that has nothing to say in a long
    silence is no broken line: whoever listens waits on, and hear() alone decides after the end of the sound that the last answer does not come."""
    is_open = False

    def __init__(self, url: str, headers: dict[str, str]):
        u, self.lock = urlsplit(url), threading.Lock()
        try:
            self.s = socket.create_connection((u.hostname, u.port or (443 if u.scheme == "wss" else 80)), 15)
            if u.scheme == "wss":
                self.s = ssl.create_default_context().wrap_socket(self.s, server_hostname=u.hostname)
            path = (u.path or "/") + ("?" + u.query if u.query else "")
            lines = [f"GET {path} HTTP/1.1", f"Host: {u.netloc}", "Upgrade: websocket", "Connection: Upgrade", "Sec-WebSocket-Version: 13",
                     f"Sec-WebSocket-Key: {base64.b64encode(os.urandom(16)).decode()}", *(f"{k}: {v}" for k, v in headers.items())]
            self.s.sendall(("\r\n".join(lines) + "\r\n\r\n").encode())
            self.buffer = b""
            while b"\r\n\r\n" not in self.buffer:
                self.more()
        except OSError:
            raise Failed("network") from None
        head, self.buffer = self.buffer.split(b"\r\n\r\n", 1)
        status = head.split(b" ", 2)[1]
        if status != b"101":
            raise Failed(word_for(int(status)))
        self.s.settimeout(WAIT_S)
        self.is_open = True

    def more(self) -> None:
        while True:
            try:
                return super().more()
            except TimeoutError:
                if not self.is_open:
                    raise

    def send(self, data: bytes | str, kind: int | None = None) -> None:
        with self.lock:
            super().send(data, kind)


# ---------------------------------------------------------------- the engines
class Engine:
    """How one engine is spoken to. begin() is sent first, sound() makes a message of a piece of sound, told() says that a sentence is over, end() says
    that nothing more comes. read() takes one message and gives the words in it: (text, start_ms, end_ms, final). A word that carries no time gives the
    number of its sentence in place of start_ms and None as end_ms; when that is not known either, it gives CLOCK: the sentence that was spoken when the
    message came. over() is true for the engine's last message; one that has none is over when it has been quiet for so many seconds. pace: how long to wait for each second of sound before the next call goes out."""
    key, rate, usd, talks, wants_ends, quiet, pace = "", 16000, 0.0, None, False, 0, 0.0

    wanted: dict = {}                               # what a call asks for beside its words: gaps.py
    missed_ms = 0                                   # sound that was gone before the line was open: change.py

    def __init__(self, talk: str, choice: str = ""):
        self.talk, self.lang, self.choice = talk, talk.split("-")[0], choice

    def headers(self, key: str) -> dict[str, str]:
        return {"Authorization": f"Bearer {key}"}

    def begin(self) -> list[str]:
        return []

    def sound(self, piece: bytes) -> bytes | str:
        return piece

    def told(self, n: int) -> list[str]:
        return []

    def failed(self, m: dict) -> str:
        return ""

    def tidy(self, kept: list[list]) -> list[list]:
        return kept


class Soniox(Engine):
    """The start message of the app (live_ear.py): the language and English, only these two. No list of names: Soniox takes money for it again in every
    stream (US$4 for a million tokens), and this test is not about names. Its price is made of the time a stream is open, silence too (US$0.06 an hour), and
    of the text it writes (about US$0.06 for an hour of speech without a pause). choice: "server" asks as our server does for captions (SonioxDriver.php: the
    languages are only a hint, and the pause that ends a sentence is Soniox's own), "auto" the same for a customer whose language is Auto."""
    key, usd, url, model = "SONIOX_API_KEY", 0.12, "wss://stt-rt.soniox.com/transcribe-websocket", "stt-rt-v6"

    def begin(self) -> list[str]:
        if self.choice in ("server", "auto"):
            return [json.dumps({"model": self.model, "audio_format": "pcm_s16le", "sample_rate": 16000, "num_channels": 1, "enable_endpoint_detection": True,
                                "language_hints": AUTO if self.choice == "auto" else both(self.lang)})]
        return [json.dumps({"model": self.model, "audio_format": "pcm_s16le", "sample_rate": 16000, "num_channels": 1, "language_hints": both(self.lang), "language_hints_strict": True,
                            "enable_language_identification": True, "enable_endpoint_detection": True, "max_endpoint_delay_ms": 1000})]

    def end(self) -> list[str]:
        return [""]

    def failed(self, m: dict) -> str:
        return word_for(int(m["error_code"])) if m.get("error_code") else ""

    def read(self, m: dict) -> list[tuple]:
        """Pieces to words: a piece that begins with a space begins a word, and so does the first one behind the end of a sentence."""
        out, (new, at) = [], getattr(self, "last", (True, 0))
        for t in m.get("tokens", []):
            at = t.get("end_ms", at)                # a piece without a time stands where the last one ended
            if t["text"] in MARKS:
                new = True
            else:
                for k, piece in enumerate(t["text"].split(" ")):
                    new = new or k > 0
                    if piece:
                        out.append((" " * new + piece, t.get("start_ms", at), at, bool(t.get("is_final"))))
                        new = False
            if t.get("is_final"):
                self.last = (new, at)
        return out

    def over(self, m: dict) -> bool:
        return bool(m.get("finished"))


class AssemblyAI(Engine):
    """Only its servers in Europe: by its own page sound there trains no model, and a free account cannot switch that off anywhere else. A turn comes again and
    again, each time whole, until it ends; when an ended turn comes once more, the newer one counts. The settings are those of the app (AssemblyAiDriver.php:
    the quickest, a turn ends after 640 ms). One language is named to it; with English mixed in, nothing is named, as its page advises. choice: "one" names the
    language also then, "two" names it and English in every talk, "told" names it and says it once more in words, as its page advises when it slips into another, "accurate" takes its most careful setting in place of the app's."""
    quick = {"mode": "min_latency", "min_turn_silence": 320, "max_turn_silence": 640}
    key, usd, url, model = "ASSEMBLYAI_API_KEY", 0.30, "wss://streaming.eu.assemblyai.com/v3/ws", "assemblyai-stt-3-7-realtime"

    def headers(self, key: str) -> dict[str, str]:
        return {"Authorization": key}

    def codes(self) -> list[str]:
        return both(self.lang) if "two" in self.choice else [self.lang] if self.talk not in MIXED or self.choice in ("one", "told") else []

    def query(self) -> str:
        codes = self.codes()
        how = {"mode": "max_accuracy"} if "accurate" in self.choice else self.quick
        return urlencode({"speech_model": self.model, "encoding": "pcm_s16le", "sample_rate": 16000, **how, **({"language_codes": json.dumps(codes)} if codes else {}),
                          **({"prompt": f"Conversation in {NAMED[self.lang]}{' with English words' * (self.talk in MIXED)}."} if self.choice == "told" else {})}, quote_via=quote)

    def end(self) -> list[str]:
        return [json.dumps({"type": "Terminate"})]

    def failed(self, m: dict) -> str:
        if m.get("type") != "Error" and not m.get("error"):
            return ""
        return "busy" if "Too many" in str(m.get("error")) else "vendor_error"

    def read(self, m: dict) -> list[tuple]:
        if m.get("type") != "Turn":
            return []
        final = bool(m.get("end_of_turn"))
        return [(" " + w["text"], w["start"], w["end"], final) for w in m.get("words", []) if w.get("text")]

    def tidy(self, kept: list[list]) -> list[list]:
        last = {m["turn_order"]: i for i, (_, m) in enumerate(kept) if m.get("type") == "Turn" and m.get("end_of_turn")}
        return [[when, {**m, "end_of_turn": False}] if m.get("end_of_turn") and last[m["turn_order"]] != i else [when, m] for i, (when, m) in enumerate(kept)]

    def over(self, m: dict) -> bool:
        return m.get("type") == "Termination"


class AssemblyAINow(AssemblyAI):
    """What the captions of our customers use today. choice: "auto" names no language, as our server does when the customer's language is Auto. "notice" is the same, and it says
    with every sentence which language it heard: by its page that changes nothing in the text."""
    usd, model, quick = 0.45, "universal-3-6-pro", {"mode": "min_latency", "min_turn_silence": 80, "max_turn_silence": 640}

    def codes(self) -> list[str]:
        """A customer who chose Arabic or Urdu gets English with it, in every call (LanguageChoice.php)."""
        return [] if self.choice in ("auto", "notice") else both(self.lang)

    def query(self) -> str:
        return super().query() + "&language_detection=true" * (self.choice == "notice")


class AssemblyAIAgent(AssemblyAI):
    usd, model = 0.45, "assemblyai-stt-3-7-realtime-agent"


class OpenAI(Engine):
    key, usd, url, model, rate, wants_ends = "OPENAI_API_KEY", 1.02, "wss://api.openai.com/v1/realtime?intent=transcription", "gpt-live-transcribe", 24000, True
    EVENT = "conversation.item.input_audio_transcription."

    def __init__(self, talk: str, choice: str = ""):
        super().__init__(talk, choice)
        self.items, self.done = [], 0

    def languages(self) -> dict:
        return {"languages": both(self.lang) if self.talk in MIXED else [self.lang]}

    def begin(self) -> list[str]:
        return [json.dumps({"type": "session.update", "session": {"type": "transcription", "audio": {"input": {
            "format": {"type": "audio/pcm", "rate": self.rate}, "transcription": {"model": self.model, **self.languages()}, "turn_detection": None}}}})]

    def sound(self, piece: bytes) -> str:
        return json.dumps({"type": "input_audio_buffer.append", "audio": base64.b64encode(piece).decode()})

    def told(self, n: int) -> list[str]:
        self.items.append(None)
        return [json.dumps({"type": "input_audio_buffer.commit"})]

    def end(self) -> list[str]:
        return []

    def failed(self, m: dict) -> str:
        return "vendor_error" if m.get("type") in ("error", self.EVENT + "failed") else ""

    def which(self, m: dict) -> int:
        """The sentence of an item. Items come in the order in which the sentences were ended; an item that is not ended yet is the next one."""
        i = m.get("item_id")
        if i not in self.known:
            self.known[i] = len(self.known)
        return self.known[i]

    known: dict

    def read(self, m: dict) -> list[tuple]:
        self.known = getattr(self, "known", {})
        kind = m.get("type", "")
        if kind == "input_audio_buffer.committed" and m.get("item_id"):
            self.which(m)
        if kind == self.EVENT + "delta" and m.get("delta", "").strip():
            return [(m["delta"], self.which(m), None, False)]
        if kind == self.EVENT + "completed":
            self.done += 1
            return [(m.get("transcript", ""), self.which(m), None, True)]
        return []

    def over(self, m: dict) -> bool:
        return self.done >= self.total

    total = 10 ** 9


class OpenAIWhisper(OpenAI):
    model, talks = "gpt-realtime-whisper", ("ur", "ur-en")

    def languages(self) -> dict:
        return {"language": self.lang}


class Mai(OpenAI):
    """Microsoft speaks OpenAI's language, but its answers carry no item before a sentence is ended: they are counted."""
    key, usd, rate, url = "AZURE_SPEECH_KEY", 0.54, 16000, "wss://{host}/mai/v1/realtime?intent=transcription"

    def headers(self, key: str) -> dict[str, str]:
        return {"api-key": key}

    @property
    def model(self) -> str:
        return os.environ.get("MAI_DEPLOYMENT", "MAI-Transcribe-2-Streaming")

    def languages(self) -> dict:
        return {} if self.talk in MIXED and self.choice != "one" else {"language": self.lang}

    def which(self, m: dict) -> int:
        return self.done if m["type"] != self.EVENT + "completed" else self.done - 1

    def read(self, m: dict) -> list[tuple]:
        if m.get("type") == self.EVENT + "intermediate" and m.get("intermediate", "").strip():
            return [(m["intermediate"], self.done, None, False)]
        return super().read(m)


class Munsit(Engine):
    """Arabic only. A turn ends after 800 ms of silence, as its page has it. choice: "two" is one setting for everybody who chose Arabic, with
    English or without: the model for both, and Arabic named as the main language. The model for Arabic alone left out letters in the middle of words."""
    key, usd, url, talks = "MUNSIT_API_KEY", 0.30, "wss://api.munsit.com/api/v1/listen", ("ar", "ar-en")

    def headers(self, key: str) -> dict[str, str]:
        return {"x-api-key": key}

    @property
    def model(self) -> str:
        return "munsit-en-ar" if self.talk == "ar-en" or self.choice == "two" else "munsit"

    def query(self) -> str:
        return urlencode({"encoding": "linear16", "sample_rate": 16000, "model": self.model, "interim_results": "true", **({"language": "ar"} if self.choice == "two" else {})})

    def end(self) -> list[str]:
        return [json.dumps({"type": "CloseStream"})]

    def failed(self, m: dict) -> str:
        return ("busy" if m.get("code") == 1008 else "vendor_error") if m.get("type") == "Error" and not m.get("recoverable") else ""

    def read(self, m: dict) -> list[tuple]:
        if m.get("type") != "Results":
            return []
        return [(" " + w["word"], round(w["start"] * 1000), round(w["end"] * 1000), bool(m.get("is_final"))) for w in m.get("words", [])]

    def over(self, m: dict) -> bool:
        return m.get("type") == "Metadata" and "audio_seconds_billed" in m


class ScribeLive(Engine):
    """ElevenLabs. The language is always named: left alone it wrote Urdu in Hindi letters. A sentence ends when it believes so, at the latest after one second
    of silence. choice: "two" also names English, "many" is its way for speakers who mix languages, each in its own letters."""
    key, usd, url, model, quiet = "ELEVENLABS_API_KEY", 0.22, "wss://api.elevenlabs.io/v1/speech-to-text/realtime", "scribe_v3_live", 4

    def headers(self, key: str) -> dict[str, str]:
        return {"xi-api-key": key}

    def query(self) -> str:
        more = {"multilang_mode": "true"} if "many" in self.choice else {"secondary_languages": "en"} if "two" in self.choice and self.lang != "en" else {}
        return urlencode({"model_id": self.model, "audio_format": "pcm_16000", "language_code": self.lang, "commit_strategy": "turn_prediction", "vad_silence_threshold_secs": "1.0", "include_timestamps": "true", **more})

    def sound(self, piece: bytes) -> str:
        return json.dumps({"message_type": "input_audio_chunk", "audio_base_64": base64.b64encode(piece).decode(), "commit": False, "sample_rate": 16000})

    def end(self) -> list[str]:
        return []

    def failed(self, m: dict) -> str:
        kind = m.get("message_type", "")
        return "" if not (kind.endswith("error") or kind in self.REFUSED) else "refused" if kind == "auth_error" else "busy" if kind in ("rate_limited", "queue_overflow", "resource_exhausted") else "vendor_error"

    REFUSED = ("quota_exceeded", "commit_throttled", "unaccepted_terms", "rate_limited", "queue_overflow", "resource_exhausted", "session_time_limit_exceeded", "chunk_size_exceeded", "insufficient_audio_activity", "invalid_request")

    def tidy(self, kept: list[list]) -> list[list]:
        """Its page does not say if a word's time counts from the beginning of the stream or of its line. When a line begins before the last one ended, it is the
        line, and then only the clock says which sentence it was."""
        starts = [(m["words"][0]["start"], m["words"][-1]["end"]) for _, m in kept if m.get("message_type") == "committed_transcript_with_timestamps" and m.get("words")]
        self.by_line = any(b[0] < a[1] - 0.5 for a, b in zip(starts, starts[1:]))
        return kept

    by_line = False

    def read(self, m: dict) -> list[tuple]:
        kind = m.get("message_type")
        if kind == "partial_transcript" and m.get("text", "").strip():
            return [(m["text"], CLOCK, None, False)]
        if kind != "committed_transcript_with_timestamps":
            return []
        if self.by_line or not m.get("words"):
            return [(" " + m.get("text", ""), CLOCK, None, True)]
        return [(" " + w["text"].strip(), round(w["start"] * 1000), round(w["end"] * 1000), True) for w in m["words"] if w.get("type") != "spacing" and w["text"].strip()]

    def over(self, m: dict) -> bool:
        return False


ENGINES = {"scribe-live": ScribeLive, "soniox": Soniox, "assemblyai": AssemblyAI, "assemblyai-now": AssemblyAINow, "assemblyai-agent": AssemblyAIAgent, "openai": OpenAI, "openai-whisper": OpenAIWhisper, "mai": Mai, "munsit": Munsit}
SLOWLY = {"assemblyai": 21.0, "assemblyai-now": 21.0, "assemblyai-agent": 21.0}      # seconds between two new streams: 3 a minute of the 5 that customers and tests share
AT_ONCE, USUAL = {"soniox": 3, "munsit": 2}, 4                                      # calls side by side


# ---------------------------------------------------------------- one call
def samples(wav: Path, rate: int) -> array:
    with wave.open(str(wav)) as w:
        if (w.getframerate(), w.getnchannels(), w.getsampwidth()) != (16000, 1, 2):
            raise Failed("bad_sound")
        x = array("h", w.readframes(w.getnframes()))
    if rate == 16000:
        return x
    import numpy as np
    y = np.asarray(x, dtype=float)                  # up to 24,000 in a second: nothing new can be heard, and nothing gets lost
    return array("h", np.clip(np.rint(np.interp(np.arange(len(y) * rate // 16000) * 16000 / rate, np.arange(len(y)), y)), -32768, 32767).astype("int16").tobytes())


def code_of(m: dict) -> str:
    """Only a code, never a text of the vendor: it may hold the key or what was said."""
    inner = m.get("error") if isinstance(m.get("error"), dict) else m
    code = str(inner.get("error_code") or inner.get("code") or inner.get("type") or "")
    return code if re.fullmatch(r"[A-Za-z0-9_.]{1,60}", code) else "a mistake without a code"


def hear(e: Engine, url: str, key: str, x: array, lines: list[dict], speed: float = 1.0, late: float | None = None, drop: bool = False) -> list[list]:
    """Everything the engine sent, each message with its millisecond on the clock of the call. speed: for tests only. late: the engine comes into a running
    call (change.py): so many milliseconds of x are spoken already when its line begins to open. They go out at once, or are lost with drop."""
    query, opening = getattr(e, "query", lambda: "")(), time.monotonic()
    line = Stream(url + ("?" + query if query else ""), e.headers(key))
    came, kept, e.total = queue.SimpleQueue(), [], len(lines)

    def listen() -> None:
        try:
            for m in line.messages():
                came.put((time.monotonic(), json.loads(m)))
        except (OSError, ValueError):
            pass
        came.put((time.monotonic(), None))
    listener = threading.Thread(target=listen, daemon=True)
    listener.start()
    ends = [l["end_ms"] + TOLD_MS for l in lines] if e.wants_ends else []

    def read(item: tuple) -> bool:
        when, m = item
        if m is None:
            raise Failed("network")
        if why := e.failed(m):
            print(f"the engine says: {code_of(m)}", file=sys.stderr)
            raise Failed(why)
        kept.append([round((when - begin) * 1000 * speed), m])
        e.read(m)                                   # counts what has ended
        return e.over(m)

    begin = time.monotonic()
    try:
        for m in e.begin():
            line.send(m)
        begin, sent, step, n = time.monotonic(), 0, STEP_MS * e.rate // 1000, 0
        if late is not None:
            begin, late = opening - late / 1000 / speed, late + (begin - opening) * 1000 * speed
            sent = round(late * e.rate / 1000) if drop else 0
            e.missed_ms = round(late) if drop else 0
        while sent < len(x):
            piece = x[sent: sent + step]
            sent += len(piece)
            while (wait := begin + sent / e.rate / speed - time.monotonic()) > 0:         # a piece goes out when it has been spoken to its end
                try:
                    read(came.get(timeout=wait))
                except queue.Empty:
                    break
            line.send(e.sound(piece.tobytes()))
            while n < len(ends) and sent * 1000 // e.rate >= ends[n]:
                for m in e.told(n):
                    line.send(m)
                n += 1
            while not came.empty():
                read(came.get())
        for m in e.end():
            line.send(m)
        over = e.over({})
        while not over:
            try:
                over = read(came.get(timeout=e.quiet / speed if e.quiet else WAIT_S))
            except queue.Empty:
                if not e.quiet:
                    raise
                over = True
    except queue.Empty:
        raise Failed("timeout") from None
    except OSError:
        raise Failed("network") from None
    finally:
        for m in [] if kept and e.over(kept[-1][1]) else e.end():        # an engine that bills by the time a stream is open is told that it is over, also after a mistake
            with contextlib.suppress(OSError):
                line.send(m)
        with contextlib.suppress(OSError):
            line.send(b"\x03\xe8", 8)
            listener.join(5)                        # until the engine has hung up: who closes at once may take back what was sent last
        line.s.close()
    return kept


SOUNDS = {c: s for s, letters in {"b": "bpبپबपभ", "f": "fvفڤफव", "t": "tتطٹثटठतथ", "d": "dدڈذضडढदध", "k": "kcqgjxكقغخجکگچकखगघचछजझ", "s": "szسشصزظژसशष", "m": "mمम", "n": "nنںणनञङ",
                                  "l": "lلल", "r": "rرڑर"}.items() for c in letters}


def bare(text: str) -> str:
    return "".join(c for c in unicodedata.normalize("NFKC", text).casefold() if c.isalnum())


def sound(text: str) -> str:
    """Only its consonants and its numbers, so that "flight" and الفلايت are nearly the same. It decides where a cut is, and never what is right."""
    return "".join(SOUNDS.get(c) or (str(unicodedata.digit(c)) if c.isdigit() else "") for c in unicodedata.normalize("NFKC", text).casefold())


def alphabets(text: str) -> dict[str, float]:
    """The share of each alphabet in a text."""
    n = Counter(unicodedata.name(c, "?").split()[0] for c in text if c.isalpha())
    return {k: v / n.total() for k, v in n.items()}


def beginnings(truth: str, heard: str) -> list[int]:
    """How many letters of both have no partner when truth is compared with the first 0, 1, 2 .. letters of heard."""
    import numpy as np
    n, letters = np.arange(len(heard) + 1), np.array([ord(c) for c in heard], dtype=np.int64)
    row = n.copy()
    for k, c in enumerate(truth, 1):
        best = np.concatenate(([k], np.minimum(row[1:] + 1, row[:-1] + 2 * (letters != ord(c)))))
        row = np.minimum.accumulate(best - n) + n
    return row.tolist()


def cuts(words: list[tuple[str, float, float]], lines: list[dict], borders: list[float]) -> list[int]:
    """The first word of each sentence but the first. words: (text, middle in ms, how far that may be wrong). By the clock the border is the middle of the
    pause, but some engines spread their words evenly over a turn and put a word of one sentence into the time of the next. So a word near the border goes to
    the other side when more than half of its letters fit there and not here; the end of a sentence that the engine wrote itself is a good place for a cut.
    Left-over words are not moved into a sentence that nobody heard. It only moves the cut: no word is left out or changed."""
    said, heard = alphabets(" ".join(l["text"] for l in lines)), alphabets(" ".join(w[0] for w in words))
    how = sound if any(abs(said.get(k, 0) - heard.get(k, 0)) > 0.05 for k in {*said, *heard}) else bare            # an English word may come back in Arabic letters
    texts, long = [how(w[0]) for w in words], [0]
    for t in texts:
        long.append(long[-1] + len(t))
    whole, ways = "".join(texts), []
    for b in borders:
        at = low = high = sum(1 for _, middle, _ in words if middle < b)
        while low and abs(words[low - 1][1] - b) <= words[low - 1][2]:
            low -= 1
        while high < len(words) and abs(words[high][1] - b) <= words[high][2]:
            high += 1
        ways.append({k: abs(long[k] - long[at]) + abs(k - at) / 1000 - 4 * bool(k and words[k - 1][0].rstrip().endswith(ENDS)) for k in range(low, high + 1)})
    best, back = {0: 0.0}, []                       # the cheapest way to every possible beginning of the next sentence
    for line, way in zip(lines, [*ways, {len(words): 0.0}]):
        truth, then, came = how(line["text"]), {}, {}
        for begin, paid in best.items():
            wrong = beginnings(truth, whole[long[begin]: long[max(way)]]) if max(way) >= begin else []
            for end, late in way.items():
                if end >= begin and (total := paid + late + wrong[long[end] - long[begin]]) < then.get(end, float("inf")):
                    then[end], came[end] = total, begin
        best = then
        back.append(came)
    end, out = len(words), []
    for came in reversed(back):
        end = came[end]
        out.append(end)
    return out[::-1][1:]


def by_sentence(e: Engine, kept: list[list], lines: list[dict]) -> list[dict]:
    """Which words belong to which sentence. A grey word goes by the clock, never to a sentence that has not begun; a final one as cuts() says."""
    borders = [(a["end_ms"] + b["start_ms"]) / 2 for a, b in zip(lines, lines[1:])]
    place = lambda at: sum(b <= at for b in borders)
    first, settled, said = [None] * len(lines), [None] * len(lines), []
    for when, m in e.tidy(kept):
        for text, start, end, final in e.read(m):
            if not text.strip():
                continue
            if start == CLOCK:                      # a final text comes about a second after its sentence, a grey one while it is spoken
                k = max((i for i, l in enumerate(lines) if l["start_ms"] <= when - 1000 * final), default=0)
                middle, slack = when - 1000 if final else when, 2 * NEAR_MS
            elif end is None:                       # the engine was told which sentence this is
                if (k := start) >= len(lines):
                    continue
                middle, slack = (lines[k]["start_ms"] + lines[k]["end_ms"]) / 2, 0
            else:
                middle, slack = (start + end) / 2, NEAR_MS
                k = place(middle)
            if not final:
                while k and when is not None and when < lines[k]["start_ms"]:
                    k -= 1
                first[k] = when if first[k] is None else first[k]
            for n, piece in enumerate(re.findall(r"\s*\S+", text) if final else ()):
                if said and not n and end is not None and not piece[0].isspace():          # the rest of a word
                    said[-1][0] += piece
                    said[-1][3] = when
                else:
                    said.append([piece, middle, slack, when])
    said.sort(key=lambda w: w[1])
    edges = [0, *cuts([(w[0], w[1], w[2]) for w in said], lines, borders), len(said)]
    out = []
    after = lambda when, ms: None if when is None else max(0, when - ms)          # an answer for a finished call has no seconds
    for k, l in enumerate(lines):
        mine = said[edges[k]: edges[k + 1]]
        if times := [w[3] for w in mine if w[3] is not None]:
            settled[k] = max(times)
            first[k] = min(times) if first[k] is None else min(first[k], min(times))
        out.append({"id": l["id"], "text": " ".join("".join(w[0] for w in mine).split()), "first_ms": after(first[k], l["start_ms"]), "settled_ms": after(settled[k], l["end_ms"])})
    return out


# ---------------------------------------------------------------- a run
def before_the_next(name: str, e: type[Engine], call: dict) -> float:
    """Seconds between the beginning of this call and of the next one."""
    return max(SLOWLY.get(name, 1.0), e.pace * call["ms"] / 1000)


def cost(e: type[Engine], call: dict) -> float:
    """The whole time a stream is open: the pauses, the silence at the end and 5 seconds for the beginning and the closing."""
    ask = call.get("ask", {})                       # two channels are two calls, and telling speakers apart costs a little more
    return (e.usd + 0.02 * ("speakers" in ask) + 0.05 * ("list" in ask)) * ask.get("channels", 1) * (call["ms"] + 5000) / 3_600_000


def main(argv: list[str] | None = None, engines: dict = ENGINES, about: str = "") -> int:
    ap = argparse.ArgumentParser(description=about or __doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("engine", choices=list(engines))
    ap.add_argument("calls", type=Path)
    ap.add_argument("answers", type=Path)
    ap.add_argument("--talks", type=lambda s: s.split(","))
    ap.add_argument("--choice", default="", choices=["", "one", "two", "many", "told", "accurate", "two-accurate", "server", "auto", "notice"], help="Soniox, AssemblyAI, ElevenLabs, Microsoft and Munsit: see their settings above")
    ap.add_argument("--each-talk", type=int, default=0, help="only the first so many calls of each kind of talk: four have the four sounds")
    ap.add_argument("--most", type=int, default=0, help="only so many calls, and then stop: the first look at the vendor's own count of the money")
    ap.add_argument("--streams", type=int, default=0, help="at most so many calls side by side, when somebody else needs the rest of the account; never more than usual")
    ap.add_argument("--speed", type=float, default=1.0, help="for a pretend engine only")
    ap.add_argument("--usd", type=float, default=0.0, help="what this run may cost at most")
    ap.add_argument("--plan", action="store_true", help="asks nobody")
    ap.add_argument("--url", help="a pretend engine on this computer")
    a = ap.parse_args(argv)
    kind = engines[a.engine]
    url = a.url or kind.url
    if a.speed != 1.0 and not a.url:
        ap.error("--speed: a real engine hears at the speed of speech")
    if a.url and urlsplit(a.url).hostname not in ("127.0.0.1", "localhost"):
        ap.error("--url: only an engine on this computer")
    if "{host}" in url and not a.plan and not a.url:
        host = os.environ.get("MAI_HOST", "")
        if not host.endswith(".services.ai.azure.com"):
            ap.error("MAI_HOST=<name>.services.ai.azure.com is missing")
        url = url.format(host=host)
    out = a.answers / (a.engine + (f"-{a.choice}" if a.choice else ""))
    calls = [json.loads(p.read_text(encoding="utf-8")) for p in sorted(a.calls.glob("*.json"))]
    calls = [c for c in calls if (not a.talks or c["talk"] in a.talks) and (not kind.talks or c["talk"] in kind.talks) and not (out / f"{c['call']}.json").exists()]
    if a.each_talk:
        calls = [c for c in calls if int(c["call"][len(c["talk"]) + 1:].split("-")[0]) < a.each_talk]
    calls = calls[:a.most] if a.most else calls
    print(f"{a.engine}: {len(calls)} calls to ask, {sum(c['ms'] for c in calls) / 60000:.1f} minutes, US${sum(cost(kind, c) for c in calls):.2f}", flush=True)
    if a.plan or not calls:
        return 0
    key = os.environ.get(kind.key, "").strip()
    if not key:
        ap.error(f"{kind.key} is not set")
    out.mkdir(parents=True, exist_ok=True)
    lock, state = threading.Lock(), {"next": 0.0, "aside": 0.0, "bad": 0}

    def one(call: dict) -> str:
        for go in range(2):
            with lock:                              # one new stream after the other, and never more money than was allowed
                if state["bad"] >= 3 or state["aside"] + cost(kind, call) > a.usd + 1e-9:
                    return "not asked"
                state["aside"] += cost(kind, call)
                wait = max(0.0, state["next"] - time.monotonic())
                state["next"] = time.monotonic() + wait + (0 if a.url else before_the_next(a.engine, kind, call))
            time.sleep(wait)
            e = kind(call["talk"], a.choice)
            e.wanted = call.get("ask", {})
            try:
                wav = a.calls / f"{call['call']}.wav"
                kept = e.ask(url, key, wav) if hasattr(e, "ask") else hear(e, url, key, samples(wav, e.rate), call["lines"], a.speed)
            except Failed as x:
                print(f"{call['call']}: {x}", flush=True)
                with lock:
                    state["bad"] += 1
                time.sleep(0 if a.url else 21)
                continue
            with lock:
                state["bad"] = 0
            answer = {"call": call["call"], "engine": a.engine, "model": e.model, "choice": a.choice, "asked": time.strftime("%Y-%m-%dT%H:%M:%S%z"), "usd": round(cost(kind, call), 6), "said": kept}
            tmp = out / f"{call['call']}.tmp"
            tmp.write_text(json.dumps(answer, ensure_ascii=False), encoding="utf-8")
            tmp.rename(out / f"{call['call']}.json")
            return "heard"
        return "failed"

    usual = AT_ONCE.get(a.engine, USUAL)
    with ThreadPoolExecutor(min(usual, a.streams or usual)) as pool:
        how = list(pool.map(one, calls))
    print(", ".join(f"{how.count(w)} {w}" for w in dict.fromkeys(how)) + f", at most US${state['aside']:.2f}", flush=True)
    return 0 if set(how) == {"heard"} else 1


if __name__ == "__main__":
    sys.exit(main())
