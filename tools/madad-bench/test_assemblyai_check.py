"""Tests of the AssemblyAI question with a pretend vendor on this computer: no key, no network, no sound."""
import contextlib
import io
import json
import os
import tempfile
import threading
import unittest
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from unittest import mock

import assemblyai_check as check


class Vendor(BaseHTTPRequestHandler):
    """Refuses the field for today's first model, and the next model writes every "um" unless it is told not to. With a transcript it deletes the
    sound it was made from, as the real one does."""
    seen, kept, sounds = [], {}, []

    def do(self):
        size = int(self.headers.get("Content-Length") or 0)
        body = self.rfile.read(size)
        i = self.path.rsplit("/", 1)[-1]
        if self.path == "/v2/upload":
            self.sounds.append(f"https://pretend.example/{len(self.seen)}")
            got = 200, {"upload_url": self.sounds[-1]}
        elif self.command == "POST":
            ask = json.loads(body)
            self.seen.append(ask)
            if "disfluencies" in ask and ask["speech_models"][0] == "universal-3-5-pro" and "language_code" in ask:
                got = 400, {"error": f"disfluencies is not supported for {self.headers['Authorization']}"}
            else:
                i = str(len(self.kept) + 1)
                self.kept[i] = ask
                got = 200, {"id": i, "status": "queued"}
        elif self.command == "GET" and self.kept[i]["audio_url"] not in self.sounds:
            got = 200, {"id": i, "status": "error", "error": "File not found"}
        elif self.command == "GET":
            um = self.kept[i]["speech_models"][0] == "assemblyai-stt-3-7" and "disfluencies" not in self.kept[i]
            got = 200, {"id": i, "status": "completed", "speech_model_used": self.kept[i]["speech_models"][0], "language_code": "en", "text": check.SAID if um else "The new price is 9,000 riyals. We don't deliver on Friday."}
        else:
            gone = self.kept.pop(i, None)
            self.sounds[:] = [x for x in self.sounds if not gone or x != gone["audio_url"]]
            got = 200, {"id": i} if gone else {}
        data = json.dumps(got[1]).encode()
        self.send_response(got[0])
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)
    do_GET = do_POST = do_DELETE = do

    def log_message(self, *a):
        pass


class Question(unittest.TestCase):
    def test_what_is_asked_and_what_is_told(self):
        server = ThreadingHTTPServer(("127.0.0.1", 0), Vendor)
        self.addCleanup(server.server_close)
        self.addCleanup(server.shutdown)
        threading.Thread(target=server.serve_forever, daemon=True).start()
        with tempfile.TemporaryDirectory() as d, mock.patch.dict(os.environ, {"ASSEMBLYAI_API_KEY": "k-secret-1"}), contextlib.redirect_stdout(io.StringIO()) as told:
            code = check.main(["--out", str(Path(d) / "a.json")], sound=lambda: b"RIFF", base=f"http://127.0.0.1:{server.server_port}", nap_s=0)
            kept = (Path(d) / "a.json").read_text(encoding="utf-8")
        self.assertEqual((code, len(Vendor.seen), Vendor.kept), (0, 6, {}), "six questions, and nothing stays at the vendor")
        self.assertEqual([a.get("disfluencies", "-") for a in Vendor.seen], ["-", False] * 3)
        self.assertEqual([("language_code" in a, "language_detection" in a) for a in Vendor.seen], [(True, False)] * 2 + [(False, True)] * 2 + [(True, False)] * 2)
        rows = json.loads(kept)
        self.assertEqual([r.get("filler words", "refused") for r in rows.values()], [0, "refused", 0, 0, 4, 0])
        self.assertEqual(rows["English, today's models, disfluencies: false"]["fields it names"], ["disfluencies"])
        self.assertTrue(all(r["price right"] and r["not is there"] for r in rows.values() if "price right" in r))
        self.assertNotIn("k-secret-1", kept + told.getvalue())
        self.assertNotIn("not supported", told.getvalue(), "the vendor's words stand only in the file")

    def test_no_key_no_question(self):
        with mock.patch.dict(os.environ, {"ASSEMBLYAI_API_KEY": ""}), self.assertRaises(SystemExit):
            check.main([])


if __name__ == "__main__":
    unittest.main()
