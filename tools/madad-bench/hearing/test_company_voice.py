"""The company's voice against a pretend server on this computer: no key, no internet, nothing is paid.
    python3 -m unittest test_company_voice   (from this folder)"""
import io
import json
import os
import re
import sys
import tempfile
import threading
import unittest
from contextlib import redirect_stderr, redirect_stdout
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

import numpy as np

HERE = Path(__file__).resolve().parent
sys.path[:0] = [str(HERE), str(HERE.parent), str(HERE.parent / "match")]
import company_voice as speak  # noqa: E402
import tapes  # noqa: E402
from degrade import load  # noqa: E402

ROWS = [{"id": f"R{i}", "lang": "ur", "talk": "ur-en", "text": f"meeting <b>number {i}</b> کل ہے۔", "facts": [["number", i, None]], "words": [str(i)]} for i in range(12)]


class Voice(BaseHTTPRequestHandler):
    def log_message(self, *_):
        pass

    def do_POST(self):
        s, body = self.server, self.rfile.read(int(self.headers["Content-Length"]))
        s.seen.append((self.path, dict(self.headers), json.loads(body)))
        t = np.arange(24000 * s.seconds) / 24000
        out = (8000 * np.sin(2 * np.pi * 440 * t)).astype("<i2").tobytes() if s.status == 200 else b'{"error": "the-key said meeting"}'
        self.send_response(s.status)
        self.send_header("Content-Length", str(len(out)))
        self.end_headers()
        self.wfile.write(out)


class Speak(unittest.TestCase):
    def setUp(self):
        self.t = tempfile.TemporaryDirectory()
        self.addCleanup(self.t.cleanup)
        self.dir = Path(self.t.name) / "spoken"
        self.server = ThreadingHTTPServer(("127.0.0.1", 0), Voice)
        self.server.seen, self.server.status, self.server.seconds = [], 200, 3
        threading.Thread(target=self.server.serve_forever, args=(0.01,), daemon=True).start()
        self.addCleanup(self.server.server_close)
        self.addCleanup(self.server.shutdown)
        os.environ["OPENAI_API_KEY"] = "the-key"
        self.addCleanup(os.environ.pop, "OPENAI_API_KEY")
        self.was, speak.rows = speak.rows, lambda rounds, talk, count: ROWS[:count]
        self.addCleanup(setattr, speak, "rows", self.was)

    def run_(self, *more: str) -> tuple[int, str]:
        out = io.StringIO()
        with redirect_stdout(out), redirect_stderr(out):
            code = speak.main(["say", str(self.dir), "--count", "12", "--url", f"http://127.0.0.1:{self.server.server_address[1]}", *more])
        return code, out.getvalue()

    def test_every_sentence_is_spoken_once_at_the_bench_s_rate(self):
        code, said = self.run_("--usd", "0.50")
        self.assertEqual((code, len(self.server.seen)), (0, 12), said)
        x = load(self.dir / "R0.wav")
        self.assertEqual(len(x), 48000)
        self.assertEqual(int(np.argmax(np.abs(np.fft.rfft(x)))) / 3, 440)              # not faster, not slower, not higher
        path, head, body = self.server.seen[0]
        self.assertEqual((path, head["Authorization"], body["model"], body["response_format"]), ("/v1/audio/speech", "Bearer the-key", speak.MODEL, "pcm"))
        self.assertIn("Pakistan", body["instructions"])
        self.assertEqual(sorted(b["input"] for _, _, b in self.server.seen), sorted(r["text"] for r in ROWS))
        self.assertGreater(len({b["voice"] for _, _, b in self.server.seen}), 3)
        self.run_("--usd", "0.50")
        self.assertEqual(len(self.server.seen), 12)                                   # paid once
        self.assertEqual([r["id"] for r in tapes.spoken_rows(self.dir)], [r["id"] for r in ROWS])

    def test_it_stops_before_the_money_is_gone(self):
        code, said = self.run_("--usd", str(3.5 * speak.price(ROWS[0]["text"])))
        self.assertEqual((code, len(self.server.seen)), (1, 3), said)
        self.assertEqual(self.run_("--plan")[0], 0)
        self.assertEqual(len(self.server.seen), 3)

    def test_a_refusal_shows_no_key_and_no_words_and_leaves_no_sound(self):
        self.server.status = 401
        code, said = self.run_("--usd", "0.50")
        self.assertEqual((code, len(self.server.seen), list(self.dir.glob("*.wav"))), (1, 1, []))
        self.assertNotIn("the-key", said)
        self.assertNotIn("meeting", said)

    def test_a_sound_that_nobody_could_understand_is_not_kept(self):
        self.server.seconds = 0
        code, _ = self.run_("--usd", "0.50")
        self.assertEqual((code, list(self.dir.glob("*.wav"))), (1, []))

    def test_the_page_has_ten_sounds_in_it_and_plays_nothing_by_itself(self):
        self.run_("--usd", "0.50")
        page = self.dir.parent / "page.html"
        self.assertEqual(speak.main(["page", str(self.dir), "--out", str(page)]), 0)
        text = page.read_text(encoding="utf-8")
        self.assertEqual((text.count("<audio"), text.count('preload="none"'), len(re.findall(r'src="data:audio/wav;base64,', text))), (10, 10, 10))
        self.assertNotRegex(text, r"autoplay|\.play\(|https?://")
        self.assertIn("&lt;b&gt;number", text)
        self.assertIn("computer", text)


if __name__ == "__main__":
    unittest.main()
