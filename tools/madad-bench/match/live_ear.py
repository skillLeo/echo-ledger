"""A live engine as an ear of the bench (the lines are those at the top of ears.py). A clip goes out at the speed of speech, as in a call, and the
words that the engine calls final come back.

    SONIOX_API_KEY=... python3 live_ear.py [--model stt-rt-v6] [--into en] [--names] [--usd-an-hour 0.12] [--url ws://127.0.0.1:8795/transcribe-websocket]

    {"id": "7", "text": "...", "words": [{"text": "...", "conf": 0.9}], "ms": 640, "first_ms": 420, "cost_usd": 0.0001}
ms: from the last sound of the voice until the line is settled. first_ms: from its first sound until the first word can be read. Both are measured here.
--into: the engine translates while it hears, as in a call. Then "translation" is there too, and translated_ms: from the last sound until its last word is settled.
--names: the engine is told the names of the call before it hears a word, as the app tells them. They stand in the file $MADAD_NAMES of the round.
What was said in the listener's language already is not translated, but it belongs to the line: "Shipment today" + "will arrive, not before."

The start message is the one of the app: the language and English, the end of a line is found by the engine. After the clip comes silence, as in a
call, until the engine says that the line has ended. The key goes to Soniox, or to a pretend engine on this computer, and nowhere else."""
from __future__ import annotations

import argparse
import base64
import hashlib
import json
import os
import queue
import socket
import ssl
import struct
import sys
import threading
import time
import wave
from array import array
from pathlib import Path
from urllib.parse import urlsplit

VENDOR = "wss://stt-rt.soniox.com/transcribe-websocket"
RATE, STEP_MS = 16, 100              # samples in a millisecond; how much sound goes out at once
SILENCE_MS, WAIT_S = 4000, 15        # so long the end of the line may take; so long the last answer may take
EARLY_MS = 200                       # a last breath is louder than silence, and the engine may end the line before it
MARKS = ("<end>", "<fin>")


class Failed(Exception):
    """One word for the bench. Never a text of the vendor: it may hold the key or what was said."""


class Socket:
    """A WebSocket with what is needed here, so that nothing has to be installed."""

    def __init__(self, url: str, headers: dict[str, str]):
        u = urlsplit(url)
        try:
            self.s = socket.create_connection((u.hostname, u.port or (443 if u.scheme == "wss" else 80)), 10)
            if u.scheme == "wss":
                self.s = ssl.create_default_context().wrap_socket(self.s, server_hostname=u.hostname)
            lines = [f"GET {u.path} HTTP/1.1", f"Host: {u.netloc}", "Upgrade: websocket", "Connection: Upgrade", "Sec-WebSocket-Version: 13",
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
        self.s.settimeout(WAIT_S + SILENCE_MS / 1000)

    def more(self) -> None:
        piece = self.s.recv(65536)
        if not piece:
            raise OSError("closed")
        self.buffer += piece

    def take(self, n: int) -> bytes:
        while len(self.buffer) < n:
            self.more()
        out, self.buffer = self.buffer[:n], self.buffer[n:]
        return out

    def send(self, data: bytes | str, kind: int | None = None) -> None:
        body = data.encode() if isinstance(data, str) else data
        n, mask = len(body), os.urandom(4)
        size = bytes([128 | n]) if n < 126 else bytes([128 | 126]) + struct.pack(">H", n) if n < 65536 else bytes([128 | 127]) + struct.pack(">Q", n)
        hidden = (int.from_bytes(body, "big") ^ int.from_bytes((mask * (n // 4 + 1))[:n], "big")).to_bytes(n, "big")
        self.s.sendall(bytes([128 | (kind or (1 if isinstance(data, str) else 2))]) + size + mask + hidden)

    def messages(self):
        """Every whole message until the other side closes."""
        whole = b""
        while True:
            first, second = self.take(2)
            n = second & 127
            n = struct.unpack(">H", self.take(2))[0] if n == 126 else struct.unpack(">Q", self.take(8))[0] if n == 127 else n
            body, kind = self.take(n), first & 15
            if kind == 8:
                return
            if kind == 9:
                self.send(body, 10)
            if kind in (0, 1, 2):
                whole += body
                if first & 128:
                    yield whole
                    whole = b""


def word_for(status: int) -> str:
    return "busy" if status == 429 else "refused" if 400 <= status < 500 else "vendor_error"


def voice(sound: array) -> tuple[int, int]:
    """Where the voice begins and ends, in milliseconds: what is louder than 2 of 100 of the loudest sample."""
    loud = max(map(abs, sound), default=0) * 0.02
    at = [i for i, x in enumerate(sound) if abs(x) > loud]
    return (at[0] // RATE, at[-1] // RATE) if at else (0, len(sound) // RATE)


def words_of(tokens: list[dict]) -> tuple[str, list[dict]]:
    """Pieces to words: a piece that begins with a space begins a word. A word is as sure as its least sure piece."""
    out = []
    for t in tokens:
        for k, piece in enumerate(t["text"].split(" ")):
            if k or not out:
                out.append({"text": "", "conf": 1.0})
            if piece:
                out[-1] = {"text": out[-1]["text"] + piece, "conf": min(out[-1]["conf"], t.get("confidence", 1.0))}
    words = [w for w in out if w["text"]]
    return " ".join(w["text"] for w in words), words


def in_one_language(pieces: list[dict]) -> str:
    """A line as the listener reads it: the translated pieces, and between them those that were in the listener's language. Often the engine says such a
    piece once more in its translation ("The remaining 39,000", "We'll pay the remaining 39,000 riyals"); then the translation is enough."""
    runs = []
    for t in pieces:
        kind = t.get("translation_status")
        if kind == "original" or t["text"] in MARKS:
            continue
        if not runs or runs[-1][0] != kind:
            runs.append([kind, []])
        runs[-1][1].append(t)
    if not any(kind == "translation" for kind, _ in runs):
        return ""
    texts = [(kind, words_of(run)[0]) for kind, run in runs]
    key = lambda text: {w.strip(".,;:!?،؛؟۔").lower() for w in text.split()}
    translated = [key(text) if kind == "translation" else set() for kind, text in texts]
    return " ".join(text for k, (kind, text) in enumerate(texts) if text and (kind == "translation" or not key(text) <= set().union(*translated[k:])))


def told(names: list[dict], lang: str, into: str = "") -> dict:
    """Each name in the letters of the language that is spoken, and how the listener writes it. The forms of a name: English, Arabic, Urdu where it differs."""
    form = lambda n, x: n["forms"][{"en": 0, "ar": min(1, len(n["forms"]) - 1), "ur": -1}[x]]
    pairs = [(form(n, lang), form(n, into)) if into else (form(n, lang), "") for n in names]
    more = {"translation_terms": [{"source": s, "target": t} for s, t in pairs]} if into else {}
    return {"context": {"terms": [s for s, _ in pairs], **more}} if pairs else {}


def hear(url: str, key: str, model: str, sound: array, lang: str, into: str = "", names: list[dict] | None = None) -> dict:
    started = time.monotonic()
    line = Socket(url, {"Authorization": f"Bearer {key}"})
    came, final, other = queue.SimpleQueue(), [], []

    def listen() -> None:
        try:
            for m in line.messages():
                came.put((time.monotonic(), json.loads(m)))
            came.put((time.monotonic(), {"closed": True}))
        except (OSError, ValueError):
            came.put((time.monotonic(), {"closed": True}))
    threading.Thread(target=listen, daemon=True).start()
    at, sent, (from_, to) = {"first": None, "end": None, "translated": None}, 0, voice(sound)

    def read(m: tuple) -> bool:
        """True when the engine has said its last. A pause in the middle ends a sentence too: the line is settled at the first end after its last word."""
        when, x = m
        if x.get("error_code"):
            raise Failed(word_for(int(x["error_code"])))
        if x.get("closed"):
            raise Failed("network")
        if any(t.get("translation_status") == "translation" and t.get("is_final") for t in x.get("tokens", [])):
            at["translated"] = when
        other.extend(t for t in x.get("tokens", []) if t.get("is_final"))
        tokens = [t for t in x.get("tokens", []) if t.get("translation_status") != "translation"]
        if at["first"] is None and any(t["text"].strip() and t["text"] not in MARKS for t in tokens):
            at["first"] = when
        final.extend({"text": " "} if t["text"] in MARKS else t for t in tokens if t.get("is_final"))
        if at["end"] is None and any(t.get("is_final") and t["text"] in MARKS for t in tokens) and min(sent // RATE, x.get("final_audio_proc_ms", sent // RATE)) >= to - EARLY_MS:
            at["end"] = when
        return bool(x.get("finished"))

    try:
        line.send(json.dumps({"model": model, "audio_format": "pcm_s16le", "sample_rate": 16000, "num_channels": 1, "language_hints": [lang] if lang == "en" else [lang, "en"], "language_hints_strict": True,
                              "enable_language_identification": True, "enable_endpoint_detection": True, "max_endpoint_delay_ms": 1000, **told(names or [], lang, into), **({"translation": {"type": "one_way", "target_language": into}} if into else {})}))
        begin, step = time.monotonic(), STEP_MS * RATE
        while sent < len(sound) or at["end"] is None and sent < len(sound) + SILENCE_MS * RATE:
            piece = sound[sent: sent + step]
            sent += step
            while (wait := begin + sent / RATE / 1000 - time.monotonic()) > 0:         # a piece can go out only when it has been spoken to its end
                try:
                    read(came.get(timeout=wait))
                except queue.Empty:
                    break
            line.send((piece + array("h", bytes(2 * (step - len(piece))))).tobytes())
            while not came.empty():
                read(came.get())
        line.send("")
        over = False
        while not over:
            over = read(came.get(timeout=WAIT_S))
    except queue.Empty:
        raise Failed("timeout") from None
    except OSError:
        raise Failed("network") from None
    finally:
        line.s.close()
    text, words = words_of(final)
    after = lambda when, ms: None if when is None else max(0, round((when - begin) * 1000) - ms)
    return {"text": text, "words": words, "ms": after(at["end"] or time.monotonic(), to), "first_ms": after(at["first"], from_), "sound_ms": sent // RATE, "took_ms": round((time.monotonic() - started) * 1000), **({"translation": in_one_language(other), "translated_ms": after(at["translated"], to)} if into else {})}


def main(argv: list[str] | None = None) -> int:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--model", default="stt-rt-v6")
    ap.add_argument("--into", default="", choices=["", "en", "ar", "ur"], help="the language of the listener: the engine translates too")
    ap.add_argument("--names", action="store_true", help="tell the engine the names of the call: the file $MADAD_NAMES")
    ap.add_argument("--url", default=VENDOR, help="a pretend engine on this computer in place of the vendor")
    ap.add_argument("--usd-an-hour", type=float, default=0.12, help="the vendor's price for an hour of a stream")
    a = ap.parse_args(argv)
    say = lambda x: print(json.dumps(x, ensure_ascii=False), flush=True)
    key = os.environ.get("SONIOX_API_KEY", "").strip()
    if a.url != VENDOR and urlsplit(a.url).hostname not in ("127.0.0.1", "localhost"):
        say({"ready": False, "error": "bad_option"})
        return 2
    if not key:
        say({"ready": False, "error": "no_key"})
        return 3
    try:
        names = json.loads(Path(os.environ["MADAD_NAMES"]).read_text(encoding="utf-8"))["names"] if a.names else []
    except (KeyError, OSError, ValueError):
        say({"ready": False, "error": "no_names"})
        return 3
    which = {"names": f"{len(names)}, {hashlib.sha256(json.dumps(names, sort_keys=True).encode()).hexdigest()[:12]}"} if a.names else {}
    say({"ready": True, "engine": "soniox-live", "family": "soniox", "langs": ["ar", "ur", "en"], "settings": {"model": a.model, **which, **({"into": a.into, "said in it already": "kept"} if a.into else {}), "language_hints": "the language and en", "language_hints_strict": True, "max_endpoint_delay_ms": 1000,
                                                                                                           "speed": "as spoken"}})
    for text in sys.stdin:
        if not text.strip():
            continue
        x, begin = json.loads(text), time.monotonic()
        try:
            try:
                with wave.open(x["wav"]) as w:
                    if (w.getframerate(), w.getnchannels(), w.getsampwidth()) != (16000, 1, 2):
                        raise Failed("bad_sound")
                    sound = array("h", w.readframes(w.getnframes()))
            except (OSError, EOFError, wave.Error):
                raise Failed("bad_sound") from None
            lang = x["lang"].split("-")[0]
            got = hear(a.url, key, a.model, sound, lang, a.into if a.into != lang else "", names)
            say({"id": x["id"], **got, "cost_usd": round(got["sound_ms"] * a.usd_an_hour / 3_600_000, 6)})
        except Failed as e:
            say({"id": x["id"], "error": str(e), "ms": round((time.monotonic() - begin) * 1000)})
    return 0


if __name__ == "__main__":
    sys.exit(main())
