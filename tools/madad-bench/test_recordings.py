"""Tests of recordings.py: rooms whose speakers are known, two pretend vendors, and a new model whose mistakes are known. No key, no net."""
from __future__ import annotations

import contextlib
import io
import json
import os
import re
import tempfile
import threading
import unittest
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

import numpy as np

import recordings as r
from degrade import save    # it needs the rule files: a machine without them says so while this file is loaded, and runs none of it

SAID = [("The price is nine thousand riyals.", [["amount", 9000, "riyal"]], ["nine thousand riyals"]), ("We do not deliver on Friday.", [["not", "not", None], ["weekday", "friday", None]], ["not", "Friday"]),
        ("Call me at half past three.", [["time", 210, None]], ["half past three"]), ("The room is on the second floor.", [], [])]
WROTE = {"stt-async-v5": ["The price is 9,000 riyals.", "We do not deliver on Friday.", "Call me at half past three.", "The room is on the second floor."],
         "stt-async-v6": ["The price is nine thousand riyals.", "We do deliver on Friday.", "Call me at half past three.", "The room is on the second floor."]}
ROWS = [{"id": f"N009-en-{i:03}", "lang": "en", "talk": "en", "text": t, "facts": f, "words": w} for i in range(24) for t, f, w in [SAID[i % 4]]]


class Pretend(ThreadingHTTPServer):
    """Both vendors, as far as one recording needs them. What a model writes is known; a voice's label is the vendor's own."""

    def __init__(self, folder: Path, fail: int = 0):
        super().__init__(("127.0.0.1", 0), Answers)
        self.folder, self.fail, self.kept, self.bodies, self.log, self.n, self.cut = folder, fail, {}, [], [], 0, 0
        self.about = {f.read_bytes(): json.loads(f.with_suffix(".json").read_text(encoding="utf-8")) for f in folder.glob("*.wav")}
        threading.Thread(target=self.serve_forever, daemon=True).start()

    def words(self, about: dict, model: str) -> list[tuple]:
        voices = list(dict.fromkeys(x["speaker"] for x in about["lines"]))
        for x in about["lines"]:
            text = WROTE.get(model, WROTE["stt-async-v5"])[int(x["id"][-3:]) % 4].split()
            step = (x["end_ms"] - x["start_ms"]) / len(text)
            for k, w in enumerate(text):
                yield w, round(x["start_ms"] + k * step) + 120, round(x["start_ms"] + (k + 1) * step) + 120, 0.3 if w == "room" else 0.9, 7 - voices.index(x["speaker"]), x["lang"]


class Answers(BaseHTTPRequestHandler):
    def log_message(self, *_):
        pass

    def give(self, status: int, body: dict):
        out = json.dumps(body).encode()
        self.send_response(status)
        self.send_header("Content-Length", str(len(out)))
        self.end_headers()
        if cut := self.server.cut and self.command == "GET" and self.path.endswith("/transcript"):
            self.server.cut -= 1
        self.wfile.write(out[:len(out) // 2] if cut else out)
        self.close_connection = True

    def do_POST(self):
        s, data = self.server, self.rfile.read(int(self.headers["Content-Length"]))
        s.log.append(("POST", self.path, self.headers["Authorization"]))
        s.n += 1
        i = f"id-{s.n}"
        if self.path in ("/v1/files", "/v2/upload"):
            s.kept[i] = next(about for sound, about in s.about.items() if sound in data)
            return self.give(200, {"id": i, "upload_url": f"sound://{i}"})
        body = json.loads(data)
        s.bodies.append(body)
        if s.fail:
            return self.give(s.fail, {"error": "the vendor quotes: The price is nine thousand"})
        s.kept[i] = (s.kept[(body.get("file_id") or body.get("audio_url")).removeprefix("sound://")], body.get("model") or body["speech_models"][0])
        self.give(200, {"id": i, "status": "queued"})

    def do_GET(self):
        s = self.server
        s.log.append(("GET", self.path, None))
        i = self.path.split("/")[3]
        about, model = s.kept[i]
        if self.path.endswith("/transcript"):
            return self.give(200, {"id": i, "tokens": [t for w, a, b, conf, who, lang in s.words(about, model)
                                                       for t in ({"text": " " + w[:2], "start_ms": a, "end_ms": a + 9, "confidence": 0.95, "speaker": str(who), "language": lang},
                                                                 {"text": w[2:], "start_ms": a + 9, "end_ms": b, "confidence": conf, "speaker": str(who), "language": lang})]})
        self.give(200, {"id": i, "status": "completed", "speech_model_used": model, "language_code": "en",
                        "words": [{"text": w, "start": a, "end": b, "confidence": conf, "speaker": "ABCDEFGH"[who]} for w, a, b, conf, who, _ in s.words(about, model)]})

    def do_DELETE(self):
        i = self.path.split("/")[3]
        self.server.log.append(("DELETE", self.path, None))
        self.server.kept.pop(i, None)
        self.give(200, {})


class Purse:
    spent = 0.0

    def check(self):
        pass

    def pay(self, usd):
        self.spent += usd


class Recordings(unittest.TestCase):
    def setUp(self):
        d = tempfile.TemporaryDirectory()
        self.addCleanup(d.cleanup)
        self.d = Path(d.name)
        voices = {v: [x for i, x in enumerate(ROWS) if i % 5 == k] for k, v in enumerate("abcde")}
        for n, people in enumerate(r.rooms(voices), 1):
            x, lines = r.one_room(f"en-{n}", people, lambda row: np.full(1200 * r.RATE, 900.0))
            save(self.d / f"en-{n}.wav", x)
            (self.d / f"en-{n}.json").write_text(json.dumps({"talk": "en", "told": "en" if n % 2 else None, "speakers": len(people), "ms": len(x) // r.RATE, "lines": lines}))
        for k in r.KEYS.values():
            os.environ[k] = "a-pretend-key"
            self.addCleanup(os.environ.pop, k, None)

    def ask(self, names, fail=0, cut=0):
        s, purse, out = Pretend(self.d, fail), Purse(), io.StringIO()
        s.cut = cut
        self.addCleanup(s.server_close)
        self.addCleanup(s.shutdown)
        with contextlib.redirect_stdout(out), contextlib.redirect_stderr(out):
            code = r.ask(self.d, names, 1, 0, dict.fromkeys(r.KEYS, f"http://127.0.0.1:{s.server_port}"), purse)
        self.assertNotIn("a-pretend-key", out.getvalue())
        return code, s, purse, out.getvalue()

    def test_a_room_has_every_sentence_once_and_nobody_talks_over_another(self):
        abouts = [json.loads(f.read_text()) for f in sorted(self.d.glob("*.json"))]
        self.assertEqual([x["speakers"] for x in abouts], [2, 3])
        self.assertEqual(sorted(y["id"] for x in abouts for y in x["lines"]), [x["id"] for x in ROWS])
        for x in abouts:
            self.assertTrue(all(b["start_ms"] - a["end_ms"] >= 250 for a, b in zip(x["lines"], x["lines"][1:])))
            self.assertEqual(len({y["speaker"] for y in x["lines"]}), x["speakers"])
        again = r.one_room("en-1", [("a", ROWS[:3]), ("b", ROWS[3:6])], lambda row: np.zeros(1600))
        self.assertEqual(again[1], r.one_room("en-1", [("a", ROWS[:3]), ("b", ROWS[3:6])], lambda row: np.zeros(1600))[1])

    def test_nothing_stays_at_the_vendor_and_nothing_is_asked_twice(self):
        code, s, purse, _ = self.ask(["soniox-old", "assemblyai-new"])
        self.assertEqual((code, {k: v for k, v in s.kept.items() if not isinstance(v, dict)}), (0, {}))
        self.assertEqual([p for m, p, _ in s.log if m == "DELETE" and "/v1/" in p][:2], ["/v1/transcriptions/id-2", "/v1/files/id-1"])   # the transcription before its file
        self.assertGreater(purse.spent, 0)
        code, s, purse, _ = self.ask(["soniox-old", "assemblyai-new"])
        self.assertEqual((code, s.log, purse.spent), (0, [], 0.0))

    def test_an_answer_that_breaks_off_is_asked_for_again_and_paid_once(self):
        code, s, purse, _ = self.ask(["soniox-old"], cut=2)
        self.assertEqual((code, len(list((self.d / "answers/soniox-old").glob("*.json"))), s.kept), (0, 2, {}))
        self.assertEqual(sum(m == "POST" and p == "/v1/transcriptions" for m, p, _ in s.log), 2)                # one for each recording
        code, s, purse, said = self.ask(["soniox-new"], cut=3)
        self.assertEqual((code, s.kept), (1, {}))
        self.assertIn("no answer: soniox-new, en-1: network", said)                                             # and the next recording is asked all the same
        self.assertTrue((self.d / "answers/soniox-new/en-2.json").exists())

    def test_the_requests_are_those_of_the_server(self):
        _, s, _, _ = self.ask(["soniox-new", "assemblyai-new"])
        told, auto = s.bodies[:2]
        self.assertEqual({k: v for k, v in told.items() if k != "file_id"}, {"model": "stt-async-v6", "client_reference_id": "madad-bench", "language_hints": ["en"], "language_hints_strict": True, "enable_speaker_diarization": True})
        self.assertEqual((auto["enable_language_identification"], auto["language_hints"], "language_hints_strict" in auto), (True, ["en", "ur", "ar"], False))
        told, auto = s.bodies[2:]
        self.assertEqual((told["language_code"], told["speakers_expected"], told["disfluencies"], told["speech_models"]), ("en", 2, False, ["assemblyai-stt-3-7", "universal-2"]))
        self.assertEqual((auto["language_detection"], auto["speaker_options"]), (True, {"min_speakers_expected": 3}))
        self.assertEqual(r.assemblyai_body(["assemblyai-stt-3-7"], "u", "ur", 2, False)["speech_models"], ["universal-2"])
        self.assertEqual(r.assemblyai_body(["assemblyai-stt-3-7"], "u", "ur", 2, True)["speech_models"], ["assemblyai-stt-3-7"])

    def test_a_refusal_is_one_word_and_the_sound_is_deleted(self):
        code, s, _, said = self.ask(["soniox-old"], fail=402)
        self.assertEqual(code, 1)
        self.assertIn("no answer: soniox-old, en-1: no credit", said)
        self.assertNotIn("nine thousand", said)
        self.assertEqual(s.kept, {})
        self.assertFalse((self.d / "answers").exists())
        os.environ.pop("SONIOX_API_KEY")
        self.assertEqual(self.ask(["soniox-old"])[0], 2)

    def test_the_table_finds_what_the_new_model_lost(self):
        self.ask(["soniox-old", "soniox-new"])
        page = r.count(self.d, "soniox-old", "soniox-new")
        row = lambda k: next(x for x in page.splitlines() if x.startswith(f"| {k}"))
        self.assertIn("2 of 2 recordings", page)
        self.assertRegex(row("key facts right"), r"\| 100\.0 .* → 75\.0 ")
        self.assertIn("6 of 12 → 0 of 12", row("numbers in digits"))                # 9,000 or nine thousand; half past three is nowhere a digit
        self.assertIn("2 of 2 → 2 of 2", row("as many speakers"))
        self.assertRegex(row("words at the right speaker"), r"\| 100")
        self.assertIn("120, 120 → 120, 120", row("a sentence begins too late"))
        self.assertIn("1 of 1 → 1 of 1", row("Auto finds the language"))
        self.assertIn("| en | 6 | 0 | NO (0.03) |", page)
        self.assertEqual(len(re.findall(r"- en, not: said “not”, new model", page)), 6)

    def test_words_at_a_border_go_to_their_sentence(self):
        lines = [{"text": "the price is nine", "lang": "en", "start_ms": 0, "end_ms": 1000}, {"text": "we meet on Friday", "lang": "en", "start_ms": 1300, "end_ms": 2300}]
        said = "the price is nine we meet on Friday".split()
        late = [{"text": w, "start": 330 + 330 * i, "end": 600 + 330 * i} for i, w in enumerate(said)]        # everything a third of a second too late
        self.assertEqual([[w["text"] for w in x] for x in r.sentence_of(late, lines)], [said[:4], said[4:]])
        self.assertEqual([len(x) for x in r.sentence_of([], lines)], [0, 0])

    def test_labels_and_chance(self):
        from collections import Counter
        self.assertEqual(r.right_voice(Counter({("a", "2"): 9, ("b", "1"): 8, ("b", "2"): 1})), 17)
        self.assertEqual(r.right_voice(Counter({("a", "1"): 5, ("b", "1"): 5})), 5)                            # one label for two people
        self.assertEqual((r.by_chance(0, 0), round(r.by_chance(0, 6), 3), r.by_chance(3, 3)), (1.0, 0.031, 1.0))


if __name__ == "__main__":
    unittest.main()
