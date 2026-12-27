"""Soniox for finished calls, against a pretend server on this computer: no key, no internet, nothing is paid.
    python3 -m unittest test_soniox_file   (from this folder; finished.py, live.py and count.py of the bench have to stand here or in PYTHONPATH)"""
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
sys.path[:0] = [p for p in (str(HERE), str(HERE.parent), str(HERE.parent / "match")) if p not in sys.path]
import live  # noqa: E402
import soniox_file  # noqa: E402

LINES = [{"id": "a", "start_ms": 500, "end_ms": 1500, "text": "We pay Fifteen dirhams"}, {"id": "b", "start_ms": 3000, "end_ms": 4200, "text": "not on Friday please"}]
PIECES = [("We", 500), (" pay", 600), (" Fif", 700), ("teen", 800), (" dir", 900), ("hams", 1000), (" not", 3000), (" on", 3200), (" Fri", 3400), ("day", 3500), (" please", 3700), ("<end>", 3800)]


class Pretend(ThreadingHTTPServer):
    """seen: (method, path, headers, body). answers: what the job says each time somebody asks; the last one stays."""

    def __init__(self, answers=("queued", "processing", "completed"), status: int = 200, no_delete: bool = False, empty: bool = False):
        super().__init__(("127.0.0.1", 0), Answers)
        self.seen, self.answers, self.status, self.no_delete, self.empty, self.wanted = [], list(answers), status, no_delete, empty, None
        self.url = f"http://127.0.0.1:{self.server_address[1]}"
        threading.Thread(target=self.serve_forever, args=(0.01,), daemon=True).start()

    def close(self) -> None:
        self.shutdown()
        self.server_close()

    def did(self) -> list[tuple[str, str]]:
        return [(m, p) for m, p, *_ in self.seen]


class Answers(BaseHTTPRequestHandler):
    def log_message(self, *_):
        pass

    def any(self):
        s, body = self.server, self.rfile.read(int(self.headers.get("Content-Length") or 0))
        s.seen.append((self.command, self.path, {k.lower(): v for k, v in self.headers.items()}, body))
        if s.status != 200:
            return self.say(s.status, {"error_message": f"{self.headers} We pay"})
        if self.command == "DELETE":
            return self.say(500 if s.no_delete else 204, None)
        if self.path == "/v1/files":
            return self.say(201, {"id": "file1"})
        if self.path == "/v1/transcriptions":
            s.wanted = json.loads(body)
            return self.say(201, {"id": "job1", "status": "queued"})
        if self.path == "/v1/transcriptions/job1":
            now = s.answers.pop(0) if len(s.answers) > 1 else s.answers[0]
            return self.say(200, {"status": now, "error_message": "We pay" if now == "error" else None})
        if self.path == "/v1/transcriptions/job1/transcript" and s.empty:
            return self.say(200, {"id": "job1", "text": "all of it"})
        if self.path == "/v1/transcriptions/job1/transcript":
            return self.say(200, {"id": "job1", "text": "all of it", "tokens": [{"text": t, "start_ms": at, "end_ms": at + 90, "confidence": 0.9} for t, at in PIECES]})
        self.say(404, {})

    do_GET = do_POST = do_DELETE = any

    def say(self, status: int, m: dict | None) -> None:
        body = b"" if m is None else json.dumps(m).encode()
        self.send_response(status)
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)


class SonioxForFiles(unittest.TestCase):
    def setUp(self):
        self.t, self.every = tempfile.TemporaryDirectory(), soniox_file.finished.EVERY_S
        soniox_file.finished.EVERY_S = 0.01
        self.calls, self.answers = Path(self.t.name) / "calls", Path(self.t.name) / "answers"
        self.calls.mkdir()
        os.environ["SONIOX_API_KEY"] = "secret-key-of-the-test"

    def tearDown(self):
        soniox_file.finished.EVERY_S = self.every
        os.environ.pop("SONIOX_API_KEY", None)
        self.t.cleanup()

    def run_(self, talk: str, server: Pretend) -> tuple[int, str, dict | None]:
        call = {"call": f"{talk}-00-clean", "talk": talk, "sound": "clean", "ms": 6000, "lines": LINES}
        (self.calls / f"{call['call']}.json").write_text(json.dumps(call))
        with wave.open(str(self.calls / f"{call['call']}.wav"), "wb") as w:
            w.setnchannels(1), w.setsampwidth(2), w.setframerate(16000)
            w.writeframes(bytes(6000 * 32))
        out = io.StringIO()
        with redirect_stdout(out), redirect_stderr(out):
            code = soniox_file.main(["ask", "soniox-file", str(self.calls), str(self.answers), "--usd", "1", "--url", server.url])
        server.close()
        self.assertNotIn("secret", out.getvalue())
        self.assertNotIn("We pay", out.getvalue())
        kept = self.answers / "soniox-file" / f"{call['call']}.json"
        return code, out.getvalue(), json.loads(kept.read_text()) if kept.exists() else None

    def test_pieces_become_words_and_go_to_their_sentence_without_seconds(self):
        code, said, kept = self.run_("ar-en", Pretend())
        self.assertEqual(code, 0, said)
        got = live.by_sentence(soniox_file.SonioxFile("ar-en"), kept["said"], LINES)
        self.assertEqual([x["text"] for x in got], [l["text"] for l in LINES])
        self.assertEqual({(x["first_ms"], x["settled_ms"]) for x in got}, {(None, None)})
        self.assertNotIn("secret", json.dumps(kept))

    def test_it_is_asked_as_our_server_asks_for_a_finished_recording(self):
        for talk, hints in (("ar", ["ar", "en"]), ("ar-en", ["ar", "en"]), ("ur", ["ur", "en"]), ("en", ["en"])):
            with self.subTest(talk):
                server = Pretend()
                self.run_(talk, server)
                self.assertEqual(server.wanted, {"model": "stt-async-v6", "file_id": "file1", "language_hints": hints, "language_hints_strict": True})
                self.assertEqual(server.seen[0][2]["authorization"], "Bearer secret-key-of-the-test")
                self.assertTrue(re.search(rb'name="file"; filename="[^"]+"', server.seen[0][3]))

    def test_the_job_and_the_sound_are_deleted_also_after_a_mistake(self):
        for answers, code in ((("completed",), 0), (("error",), 1)):
            with self.subTest(answers):
                server = Pretend(answers)
                got, _, kept = self.run_("ar", server)
                self.assertEqual((got, kept is None), (code, code == 1))
                self.assertEqual(server.did()[-2:], [("DELETE", "/v1/transcriptions/job1"), ("DELETE", "/v1/files/file1")])
                (self.answers / "soniox-file/ar-00-clean.json").unlink(missing_ok=True)

    def test_an_answer_that_was_paid_for_is_kept_when_deleting_fails_and_it_is_said(self):
        code, said, kept = self.run_("ar", Pretend(no_delete=True))
        self.assertEqual(code, 0, said)
        self.assertIsNotNone(kept)
        self.assertIn("not deleted", said)

    def test_an_answer_without_its_pieces_is_a_mistake_and_the_run_still_says_what_it_cost(self):
        server = Pretend(empty=True)
        code, said, kept = self.run_("ar", server)
        self.assertEqual((code, kept), (1, None))
        self.assertIn("vendor_error", said)
        self.assertIn("at most US$", said)
        self.assertEqual(server.did()[-1], ("DELETE", "/v1/files/file1"))

    def test_a_refusal_is_one_word(self):
        code, said, kept = self.run_("ar", Pretend(status=401))
        self.assertEqual((code, kept), (1, None))
        self.assertIn("refused 401", said)

    def test_the_ruler_takes_it_for_a_finished_engine_and_not_for_the_live_one(self):
        import count
        self.assertIs(count.kind("soniox-file"), soniox_file.SonioxFile)
        self.assertIs(count.kind("soniox-server"), live.Soniox)
        self.assertEqual(count.kind("soniox-file").usd, 0.10)


if __name__ == "__main__":
    unittest.main()
