"""Tests of say_again.py, with a pretend company:  MADAD_STARTER=... python3 -m unittest test_say_again   (from this folder)"""
import contextlib
import io
import json
import tempfile
import threading
import unittest
import wave
from http.server import BaseHTTPRequestHandler, HTTPServer
from pathlib import Path
from unittest import mock

import by_voice
import common
import say_again


def sound(seconds=1.0):
    out = io.BytesIO()
    with wave.open(out, "wb") as w:
        w.setparams((1, 2, 24000, 0, "NONE", ""))
        w.writeframes(b"\x01\x02" * int(24000 * seconds))
    return out.getvalue()


class Company(BaseHTTPRequestHandler):
    asked, answers = [], []

    def do_POST(self):
        Company.asked.append((self.headers, self.rfile.read(int(self.headers["Content-Length"])).decode()))
        code, body = Company.answers.pop(0) if Company.answers else (200, sound())
        self.send_response(code)
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def log_message(self, *_):
        pass


class SayAgain(unittest.TestCase):
    def setUp(self):
        t = tempfile.TemporaryDirectory()
        self.addCleanup(t.cleanup)
        self.work = Path(t.name)
        for name, value in (("WORK", self.work), ("SOUND", self.work / "sound")):
            p = mock.patch.object(common, name, value)
            p.start()
            self.addCleanup(p.stop)
        by_voice.voices.cache_clear()
        self.addCleanup(by_voice.voices.cache_clear)
        rows = [("ur", "a", [["name", "omar", "listed"]]), ("ur", "b", [["not", "not", None]]), ("ur-en", "c & <d>", [["date", "1-5", None]]), ("ur", "e", [["amount", 5, "rupee"]]),
                ("ur-en", "f", [["amount", 6, "rupee"], ["not", "not", None]]), ("locked-ur", "secret", [["amount", 7, "rupee"]]), ("en", "g", [["amount", 8, "rupee"]]), ("ur", "h", [])]
        rows = [{"id": f"N007-{t}-{i:03}", "set": "round-007", "lang": t.removeprefix("locked-")[:2], "talk": t, "text": x, "facts": f} for i, (t, x, f) in enumerate(rows)]
        (self.work / "rounds").mkdir()
        (self.work / "rounds/007.jsonl").write_text("".join(json.dumps(r) + "\n" for r in rows), encoding="utf-8")
        (self.work / "rounds/007.names").write_text('{"names": []}', encoding="utf-8")
        old = self.work / "sound/clean/round-007"
        old.mkdir(parents=True)
        (old / "voices.json").write_text(json.dumps({r["id"]: ["matcha" if r["text"] == "e" else "supertonic", "x"] for r in rows}), encoding="utf-8")
        Company.asked, Company.answers = [], []
        self.server = HTTPServer(("127.0.0.1", 0), Company)
        threading.Thread(target=self.server.serve_forever, daemon=True).start()
        self.addCleanup(self.server.server_close)
        self.addCleanup(self.server.shutdown)
        self.base = f"http://127.0.0.1:{self.server.server_port}"

    def speak(self, usd=1.0):
        said = io.StringIO()
        with contextlib.redirect_stdout(said):
            code = say_again.speak([107], self.base, "k", usd, 60000, nap=0.01)
        return code, said.getvalue()

    def test_what_matters_most_comes_first_and_the_hindi_reader_before_the_other_voice(self):
        self.assertEqual([r["text"] for r in say_again.make(7, False)], ["f", "e", "c & <d>", "b", "a", "h"])

    def test_locked_sentences_only_when_asked_for(self):
        self.assertNotIn("secret", [r["text"] for r in say_again.make(7, False)])
        self.assertIn("secret", [r["text"] for r in say_again.make(7, True)])

    def test_a_round_of_its_own_with_the_names_and_the_old_one_stays(self):
        before = (self.work / "rounds/007.jsonl").read_bytes()
        say_again.make(7, False)
        rows = [json.loads(x) for x in (self.work / "rounds/107.jsonl").read_text(encoding="utf-8").splitlines()]
        self.assertTrue(all(r["id"].startswith("N107-") and r["set"] == "round-107" for r in rows))
        self.assertTrue((self.work / "rounds/107.names").exists())
        self.assertEqual(before, (self.work / "rounds/007.jsonl").read_bytes())

    def test_both_voices_from_pakistan_and_who_spoke_is_written_down(self):
        say_again.make(7, False)
        self.assertEqual(self.speak()[0], 0)
        self.assertEqual([next(v for v in say_again.VOICES if v in text) for _, text in Company.asked], [*say_again.VOICES] * 3)
        self.assertIn("c &amp; &lt;d&gt;", Company.asked[2][1])
        self.assertEqual({by_voice.who(r["id"]) for r in map(json.loads, (self.work / "rounds/107.jsonl").read_text().splitlines())}, {by_voice.PAKISTAN})

    def test_the_format_is_one_that_the_company_lists_and_the_bench_gets_16_khz(self):
        listed = {f"riff-{khz}-16bit-mono-pcm" for khz in ("8khz", "22050hz", "24khz", "44100hz", "48khz")}         # its page "rest-text-to-speech", 27 December 2026
        say_again.make(7, False)
        self.speak()
        for headers, _ in Company.asked:
            self.assertIn(headers["X-Microsoft-OutputFormat"], listed)
            self.assertEqual((headers["Content-Type"], headers["Ocp-Apim-Subscription-Key"], bool(headers["User-Agent"])), ("application/ssml+xml", "k", True))
        files = list((self.work / "sound/clean/round-107").rglob("*.wav"))
        self.assertEqual(len(files), 6)
        for f in files:
            with wave.open(str(f)) as w:
                self.assertEqual((w.getframerate(), w.getnchannels(), w.getsampwidth()), (16000, 1, 2))
                self.assertAlmostEqual(w.getnframes() / 16000, 1.0, delta=0.05)

    def test_nothing_is_said_twice(self):
        say_again.make(7, False)
        self.speak()
        self.speak()
        self.assertEqual(len(Company.asked), 6)

    def test_the_money_stops_it_before_it_asks(self):
        say_again.make(7, False)
        code, said = self.speak(usd=say_again.USD * 2)
        self.assertEqual((code, len(Company.asked)), (4, 2))
        self.assertIn("4 left", said)

    def test_too_fast_waits_and_asks_again_and_a_refused_key_stops(self):
        say_again.make(7, False)
        Company.answers = [(429, b""), (503, b"")]
        self.assertEqual(self.speak()[0], 0)
        self.assertEqual(len(Company.asked), 8)
        for f in (self.work / "sound/clean/round-107").rglob("*.wav"):
            f.unlink()
        Company.answers = [(401, b"the words we sent")]
        with self.assertRaises(SystemExit) as e:
            self.speak()
        self.assertNotIn("words we sent", str(e.exception))

    def test_what_is_no_sound_is_not_kept(self):
        say_again.make(7, False)
        for bad in (b"not a wav", sound(0.1)):
            Company.answers = [(200, bad)]
            with self.assertRaises(SystemExit):
                self.speak()
        self.assertEqual(list((self.work / "sound/clean/round-107").rglob("*.wav")), [])

    def test_the_old_rounds_cannot_be_written_over(self):
        for args in (["speak", "7", "--plan"], ["make", "107"]):
            with self.assertRaises(SystemExit), contextlib.redirect_stderr(io.StringIO()):
                say_again.main(args)


if __name__ == "__main__":
    unittest.main()
