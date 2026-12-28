"""Live engines that hear nothing: a server on this computer that speaks like the real ones, for the tests. It is told what to say and when: words of
the truth, spread over the time of their sentence. No key, no internet, no money."""
from __future__ import annotations

import base64
import hashlib
import json
import socket
import struct
import threading
from urllib.parse import parse_qs, urlsplit


class Pretend:
    """kind: soniox, assemblyai, openai, mai, munsit or scribe (scribe_by_line: its times count from the beginning of a line). lines: [{text, start_ms, end_ms}], what will be "heard" on the clock of the sound that came in."""

    def __init__(self, kind: str, lines: list[dict], refuse: int = 0, dies_after_ms: int = 0):
        self.kind, self.refuse, self.dies = kind, refuse, dies_after_ms
        self.words = [(w, l["start_ms"] + (l["end_ms"] - l["start_ms"]) * i // len(ws), l["start_ms"] + (l["end_ms"] - l["start_ms"]) * (i + 1) // len(ws), k)
                      for k, l in enumerate(lines) for ws in [l["text"].split()] for i, w in enumerate(ws)]
        self.seen: list[dict] = []                  # what each stream asked for: path, query, headers, texts, how it was closed
        self.server = socket.create_server(("127.0.0.1", 0))
        self.url = f"ws://127.0.0.1:{self.server.getsockname()[1]}/live"
        threading.Thread(target=self.serve, daemon=True).start()

    def close(self) -> None:
        self.server.close()

    def serve(self) -> None:
        while True:
            try:
                s, _ = self.server.accept()
            except OSError:
                return
            threading.Thread(target=self.one, args=(s,), daemon=True).start()

    # ------------------------------------------------------------ the wire
    def one(self, s: socket.socket) -> None:
        head = b""
        while b"\r\n\r\n" not in head:
            head += s.recv(4096)
        head, self_rest = head.split(b"\r\n\r\n", 1)
        lines = head.decode().split("\r\n")
        target = urlsplit(lines[0].split(" ")[1])
        about = {"path": target.path, "query": {k: v[0] for k, v in parse_qs(target.query).items()}, "headers": {k.lower(): v for k, v in (x.split(": ", 1) for x in lines[1:])}, "texts": [], "ms": 0, "closed": False}
        self.seen.append(about)
        if self.refuse:
            s.sendall(f"HTTP/1.1 {self.refuse} No\r\n\r\n".encode())
            return s.close()
        accept = base64.b64encode(hashlib.sha1((about["headers"]["sec-websocket-key"] + "258EAFA5-E914-47DA-95CA-C5AB0DC85B11").encode()).digest()).decode()
        s.sendall(f"HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: {accept}\r\n\r\n".encode())
        box = [self_rest]

        def take(n: int) -> bytes:
            while len(box[0]) < n:
                more = s.recv(65536)
                if not more:
                    raise OSError
                box[0] += more
            out, box[0] = box[0][:n], box[0][n:]
            return out

        def say(m: dict) -> None:
            body = json.dumps(m, ensure_ascii=False).encode()
            s.sendall(b"\x81" + (bytes([len(body)]) if len(body) < 126 else b"\x7e" + struct.pack(">H", len(body)) if len(body) < 65536 else b"\x7f" + struct.pack(">Q", len(body))) + body)
        talk = getattr(self, self.kind)(say, about)
        next(talk)
        try:
            while True:
                first, second = take(2)
                n = second & 127
                n = struct.unpack(">H", take(2))[0] if n == 126 else struct.unpack(">Q", take(8))[0] if n == 127 else n
                mask = take(4)
                body = bytes(b ^ mask[i % 4] for i, b in enumerate(take(n))) if n < 64 or first & 15 == 1 else take(n)      # the sound itself is not looked at
                if first & 15 == 8:
                    about["closed"] = True
                    break
                if first & 15 == 1:
                    about["texts"].append(json.loads(body) if body[:1] == b"{" else body.decode())
                talk.send(body.decode() if first & 15 == 1 else len(body))
                if self.dies and about["ms"] >= self.dies:
                    break
        except (OSError, StopIteration):
            pass
        s.close()

    # ------------------------------------------------------------ the engines
    def so_far(self, since: int, now: int) -> list[tuple]:
        return [w for w in self.words if since <= w[1] and w[2] <= now]

    def soniox(self, say, about):
        given = 0
        got = yield
        while True:
            got = yield
            if got == "":
                say({"tokens": [{"text": " " * (i > 0) + w, "start_ms": a, "end_ms": b, "is_final": True} for i, (w, a, b, _) in enumerate(self.so_far(given, 10 ** 9))]})
                say({"tokens": [], "finished": True})
                continue
            about["ms"] += got // 32
            done = {w[3] for w in self.words} - {w[3] for w in self.words if w[2] + 500 > about["ms"]}
            final = [w for w in self.so_far(given, about["ms"]) if w[3] in done]
            grey = [w for w in self.so_far(given, about["ms"]) if w[3] not in done]
            piece = lambda w, fin: [{"text": " " + w[0][:2], "start_ms": w[1], "end_ms": w[1] + 10, "is_final": fin}] + ([{"text": w[0][2:], "start_ms": w[1] + 10, "end_ms": w[2], "is_final": fin}] if w[0][2:] else [])
            if final or grey:
                say({"tokens": [t for w in final for t in piece(w, True)] + ([{"text": "<end>", "is_final": True}] if final else []) + [t for w in grey for t in piece(w, False)]})
            given = max([given, *(w[1] + 1 for w in final)])

    def assemblyai(self, say, about):
        say({"type": "Begin", "id": "0", "expires_at": 0})
        turn = lambda k, words, end: say({"type": "Turn", "turn_order": k, "end_of_turn": end, "transcript": " ".join(w[0] for w in words), "words": [{"text": w[0], "start": w[1], "end": w[2], "confidence": 1, "word_is_final": end} for w in words]})
        ended = set()
        while True:
            got = yield
            if isinstance(got, str):
                if json.loads(got)["type"] == "Terminate":
                    say({"type": "Termination", "audio_duration_seconds": about["ms"] // 1000, "session_duration_seconds": about["ms"] // 1000})
                continue
            about["ms"] += got // 32
            for k in sorted({w[3] for w in self.words} - ended):
                words = [w for w in self.words if w[3] == k]
                now = [w for w in words if w[2] <= about["ms"]]
                if now:
                    turn(k, now, False)
                if words[-1][2] + 640 <= about["ms"]:
                    turn(k, [(w[0].lower(), *w[1:]) for w in words], True)      # an ended turn may come twice: the newer one counts
                    turn(k, words, True)
                    ended.add(k)

    def openai(self, say, about, mai: bool = False):
        event, n, given = "conversation.item.input_audio_transcription.", 0, 0
        while True:
            got = json.loads((yield))
            if got["type"] == "session.update":
                rate = got["session"]["audio"]["input"]["format"]["rate"]
            elif got["type"] == "input_audio_buffer.append":
                about["ms"] += len(base64.b64decode(got["audio"])) * 1000 // rate // 2
                new = self.so_far(given, about["ms"])
                if new and mai:
                    say({"type": event + "intermediate", "item_id": "x", "intermediate": " ".join(w[0] for w in new)})
                elif new:
                    say({"type": event + "delta", "item_id": f"i{n}", "delta": " ".join(w[0] for w in new)})
            else:
                words = self.so_far(given, about["ms"])
                say({"type": "input_audio_buffer.committed", **({} if mai else {"item_id": f"i{n}"})})
                say({"type": event + "completed", "item_id": "x" if mai else f"i{n}", "transcript": " ".join(w[0] for w in words)})
                given, n = about["ms"], n + 1

    def mai(self, say, about):
        return self.openai(say, about, True)

    def scribe(self, say, about, by_line: bool = False):
        say({"message_type": "session_started", "session_id": "0", "config": {}})
        ended = set()
        while True:
            got = json.loads((yield))
            about["ms"] += len(base64.b64decode(got["audio_base_64"])) // 32
            for k in sorted({w[3] for w in self.words} - ended):
                words = [w for w in self.words if w[3] == k]
                now = [w for w in words if w[2] <= about["ms"]]
                text, zero = " ".join(w[0] for w in words), words[0][1] if by_line else 0
                if words[-1][2] + 1000 <= about["ms"]:
                    say({"message_type": "committed_transcript", "text": text})
                    timed = [x for w in words for x in ({"text": w[0], "start": (w[1] - zero) / 1000, "end": (w[2] - zero) / 1000, "type": "word"}, {"text": " ", "start": (w[2] - zero) / 1000, "end": (w[2] - zero) / 1000, "type": "spacing"})]
                    say({"message_type": "committed_transcript_with_timestamps", "text": text, "words": timed})
                    ended.add(k)
                elif now:
                    say({"message_type": "partial_transcript", "text": " ".join(w[0] for w in now)})

    def scribe_by_line(self, say, about):
        return self.scribe(say, about, True)

    def munsit(self, say, about):
        given = 0
        while True:
            got = yield
            if isinstance(got, str):
                say({"type": "Metadata", "audio_seconds_billed": about["ms"] / 1000})
                continue
            about["ms"] += got // 32
            for k in sorted({w[3] for w in self.words}):
                words = [w for w in self.words if w[3] == k and w[1] >= given]
                if words and words[-1][2] + 800 <= about["ms"]:
                    say({"type": "Results", "is_final": True, "speech_final": True, "words": [{"word": w[0], "start": w[1] / 1000, "end": w[2] / 1000, "confidence": 1} for w in words]})
                    given = words[-1][1] + 1
                elif now := [w for w in words if w[2] <= about["ms"]]:
                    say({"type": "Results", "is_final": False, "words": [{"word": w[0], "start": w[1] / 1000, "end": w[2] / 1000, "confidence": 1} for w in now]})
