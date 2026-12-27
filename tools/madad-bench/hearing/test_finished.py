"""The engines for finished calls against a pretend server on this computer: no key, no internet, nothing is paid.
    python3 -m unittest test_finished   (from this folder)"""
import io
import json
import os
import re
import sys
import tempfile
import threading
import unittest
import wave
from contextlib import redirect_stderr, redirect_stdout
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path[:0] = [str(HERE), str(HERE.parent / "match")]
import finished  # noqa: E402
import live  # noqa: E402

LINES = [{"id": "a", "start_ms": 500, "end_ms": 1500, "text": "We pay Fifteen dirhams"}, {"id": "b", "start_ms": 3000, "end_ms": 4200, "text": "not on Friday please"}]
SAID = [l["text"] for l in LINES]
WORDS = [(w, l["start_ms"] + 100 * i, l["start_ms"] + 100 * i + 90) for l in LINES for i, w in enumerate(l["text"].split())]


class Pretend(ThreadingHTTPServer):
    """Every finished engine at one address. seen: (method, path, headers, body)."""

    def __init__(self, status: int = 200, model: str = "", keeps: int = 0):
        super().__init__(("127.0.0.1", 0), Answers)
        self.seen, self.status, self.model, self.asked, self.keeps, self.deleted = [], status, model, 0, keeps, 0          # keeps: so many times it does not delete
        self.url = f"http://127.0.0.1:{self.server_address[1]}"
        threading.Thread(target=self.serve_forever, args=(0.01,), daemon=True).start()

    def close(self) -> None:
        self.shutdown()
        self.server_close()


class Answers(BaseHTTPRequestHandler):
    def log_message(self, *_):
        pass

    def any(self):
        s, body = self.server, self.rfile.read(int(self.headers.get("Content-Length") or 0))
        s.seen.append((self.command, self.path, {k.lower(): v for k, v in self.headers.items()}, body))
        path = self.path.split("?")[0]
        if s.status != 200:
            return self.say(s.status, {"error": f"{self.headers} We pay"})
        if path == "/v2/upload":
            return self.say(200, {"upload_url": "https://there/1"})
        if path == "/v2/transcript":
            s.wanted = json.loads(body)
            return self.say(200, {"id": "job1", "status": "queued"})
        if path == "/v2/transcript/job1" and self.command == "GET":
            s.asked += 1
            return self.say(200, {"status": "processing"} if s.asked < 2 else {"status": "completed", "speech_model_used": s.model or s.wanted["speech_models"][0], "text": "all of it", "words": [{"text": w, "start": a, "end": b} for w, a, b in WORDS]})
        if path == "/v2/transcript/job1":
            s.deleted += 1
            return self.say(500 if s.deleted <= s.keeps else 200, {})
        if path == "/v1/speech-to-text":
            return self.say(200, {"words": [x for w, a, b in WORDS for x in ({"text": w, "start": a / 1000, "end": b / 1000, "type": "word"}, {"text": " ", "start": b / 1000, "end": b / 1000, "type": "spacing"})]})
        if path == "/openai/v1/audio/transcriptions":
            return self.say(200, {"words": [{"word": w, "start": a / 1000, "end": b / 1000} for w, a, b in WORDS]})
        if path == "/speechtotext/transcriptions:transcribe":
            return self.say(200, {"phrases": [{"words": [{"text": w, "offsetMilliseconds": a, "durationMilliseconds": b - a} for w, a, b in WORDS]}]})
        self.say(404, {})

    do_GET = do_POST = do_DELETE = any

    def say(self, status: int, m: dict) -> None:
        body = json.dumps(m).encode()
        self.send_response(status)
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)


def fields(body: bytes) -> list[tuple[str, str]]:
    return [(k.decode(), v.decode()) for k, v in re.findall(rb'name="([^"]+)"\r\n\r\n(.*?)\r\n--', body, re.S)]


class FinishedCalls(unittest.TestCase):
    def setUp(self):
        self.t, self.every = tempfile.TemporaryDirectory(), finished.EVERY_S
        finished.EVERY_S = 0.01
        self.calls, self.answers = Path(self.t.name) / "calls", Path(self.t.name) / "answers"
        self.calls.mkdir()
        for e in finished.ENGINES.values():
            os.environ[e.key] = "secret-key-of-the-test"

    def tearDown(self):
        finished.EVERY_S = self.every
        for e in finished.ENGINES.values():
            os.environ.pop(e.key, None)
        self.t.cleanup()

    def run_(self, engine: str, talk: str, server: Pretend) -> tuple[int, str, list[dict] | None]:
        call = {"call": f"{talk}-00-clean", "talk": talk, "sound": "clean", "ms": 6000, "lines": LINES}
        (self.calls / f"{call['call']}.json").write_text(json.dumps(call))
        with wave.open(str(self.calls / f"{call['call']}.wav"), "wb") as w:
            w.setnchannels(1), w.setsampwidth(2), w.setframerate(16000)
            w.writeframes(bytes(6000 * 32))
        out = io.StringIO()
        with redirect_stdout(out), redirect_stderr(out):
            code = live.main([engine, str(self.calls), str(self.answers), "--usd", "1", "--url", server.url], finished.ENGINES, finished.__doc__)
        self.assertNotIn("secret", out.getvalue())
        self.assertNotIn("We pay", out.getvalue())
        kept = self.answers / engine / f"{call['call']}.json"
        if not kept.exists():
            return code, out.getvalue(), None
        self.assertNotIn("secret", kept.read_text())
        return code, out.getvalue(), live.by_sentence(finished.ENGINES[engine](talk), json.loads(kept.read_text())["said"], LINES)

    def test_every_engine_gives_each_word_to_its_sentence_and_no_seconds(self):
        for engine in finished.ENGINES:
            with self.subTest(engine):
                server = Pretend()
                code, said, got = self.run_(engine, "en", server)
                self.assertEqual(code, 0, said)
                self.assertEqual([x["text"] for x in got], SAID)
                self.assertEqual({(x["first_ms"], x["settled_ms"]) for x in got}, {(None, None)})
                server.close()

    def test_the_language_is_always_named(self):
        for talk, lang in (("ur", "ur"), ("ar-en", "ar"), ("en", "en")):
            for engine, name in (("scribe-v3", "language_code"), ("scribe-v2", "language_code"), ("whisper", "language")):
                server = Pretend()
                self.run_(engine, talk, server)
                self.assertIn((name, lang), fields(server.seen[0][3]))
                server.close()
            server = Pretend()
            self.run_("assemblyai-3.7", talk, server)
            self.assertEqual(server.wanted.get("language_codes") or [server.wanted["language_code"]], live.both(lang))
            server.close()
            server = Pretend()
            self.run_("mai-2.5", talk, server)
            self.assertEqual(json.loads(dict(fields(server.seen[0][3]))["definition"])["locales"], [lang])
            server.close()

    def test_universal_2_gets_arabic_and_urdu_with_english_as_in_the_app(self):
        for talk, asked in (("ur", ["ur", "en"]), ("ar-en", ["ar", "en"])):
            server = Pretend()
            self.run_("assemblyai-2", talk, server)
            self.assertEqual((server.wanted["language_codes"], "language_code" in server.wanted, server.wanted["speech_models"]), (asked, False, ["universal-2"]))
            server.close()

    def test_each_engine_is_asked_for_its_own_model(self):
        for engine, model in (("scribe-v3", "scribe_v3"), ("scribe-v2", "scribe_v2")):
            server = Pretend()
            self.run_(engine, "ar", server)
            self.assertIn(("model_id", model), fields(server.seen[0][3]))
            server.close()
        for engine, model in (("assemblyai-3.7", "assemblyai-stt-3-7"), ("assemblyai-3.5", "universal-3-5-pro")):
            server = Pretend()
            self.run_(engine, "en", server)
            self.assertEqual(server.wanted["speech_models"], [model])
            server.close()

    def test_assemblyai_is_asked_in_europe_and_keeps_nothing(self):
        self.assertTrue(all(e.url == "https://api.eu.assemblyai.com" for n, e in finished.ENGINES.items() if n.startswith("assemblyai")))
        server = Pretend()
        self.run_("assemblyai-3.7", "en", server)
        self.assertEqual(server.seen[-1][:2], ("DELETE", "/v2/transcript/job1"))
        server.close()

    def test_a_paid_answer_is_kept_when_the_copy_there_cannot_be_deleted(self):
        for keeps, tries, warned in ((1, 2, False), (99, 3, True)):
            with self.subTest(keeps):
                server = Pretend(keeps=keeps)
                code, said, heard = self.run_("assemblyai-3.7", "en", server)
                self.assertEqual((code, [l["text"] for l in heard or []]), (0, SAID), said)
                self.assertEqual([m for m, p, *_ in server.seen if p == "/v2/upload"], ["POST"])                    # asked and paid once
                self.assertEqual((server.deleted, "still there: job1" in said), (tries, warned), said)
                (self.answers / "assemblyai-3.7" / "en-00-clean.json").unlink()
                server.close()

    def test_another_model_than_asked_is_no_answer(self):
        server = Pretend(model="universal-2")
        code, said, got = self.run_("assemblyai-3.7", "en", server)
        self.assertEqual((code, got), (1, None))
        self.assertIn("another_model", said)
        self.assertEqual(server.seen[-1][0], "DELETE")
        server.close()

    def test_the_free_plan_of_groq_is_never_asked_for_more_than_30_minutes_an_hour(self):
        self.assertGreaterEqual(live.before_the_next("whisper", finished.Whisper, {"ms": 120_000}), 240)
        self.assertEqual(live.before_the_next("scribe-v3", finished.ScribeV3, {"ms": 120_000}), 1.0)
        self.assertEqual(live.before_the_next("assemblyai", live.AssemblyAI, {"ms": 120_000}), 21.0)

    def test_a_refusal_is_one_word_and_leaves_no_answer(self):
        for engine in finished.ENGINES:
            server = Pretend(status=401)
            code, said, got = self.run_(engine, "en", server)
            self.assertEqual((code, got), (1, None))
            self.assertIn("refused 401", said)
            server.close()


if __name__ == "__main__":
    unittest.main()
