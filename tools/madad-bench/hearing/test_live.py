"""The live programs against pretend engines on this computer: no key, no internet, nothing is paid.
    python3 -m unittest test_live   (from this folder)"""
import io
import json
import os
import sys
import tempfile
import time
import unittest
import wave
from array import array
from contextlib import redirect_stderr, redirect_stdout
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path[:0] = [str(HERE), str(HERE.parent / "match")]
import live  # noqa: E402
from pretend import Pretend  # noqa: E402

LINES = [{"id": "a", "start_ms": 500, "end_ms": 1500, "text": "We pay Fifteen dirhams"}, {"id": "b", "start_ms": 3000, "end_ms": 4200, "text": "not on Friday please"}, {"id": "c", "start_ms": 5700, "end_ms": 6500, "text": "thank you"}]
SAID = [l["text"] for l in LINES]
MS, FAST, FASTER = 9000, 8.0, 60.0             # the seconds are looked at only where the sound is slow enough to be exact
KIND = {"soniox": "soniox", "assemblyai": "assemblyai", "assemblyai-now": "assemblyai", "assemblyai-agent": "assemblyai", "openai": "openai", "openai-whisper": "openai", "mai": "mai", "munsit": "munsit", "scribe-live": "scribe"}


class Live(unittest.TestCase):
    def setUp(self):
        self.t = tempfile.TemporaryDirectory()
        self.calls, self.answers = Path(self.t.name) / "calls", Path(self.t.name) / "answers"
        self.calls.mkdir()
        for e in live.ENGINES.values():
            os.environ[e.key] = "secret-key-of-the-test"

    def tearDown(self):
        for e in live.ENGINES.values():
            os.environ.pop(e.key, None)
        self.t.cleanup()

    def call(self, talk: str = "ar", name: str = "") -> dict:
        c = {"call": name or f"{talk}-00-clean", "talk": talk, "sound": "clean", "ms": MS, "lines": LINES}
        (self.calls / f"{c['call']}.json").write_text(json.dumps(c))
        with wave.open(str(self.calls / f"{c['call']}.wav"), "wb") as w:
            w.setnchannels(1), w.setsampwidth(2), w.setframerate(16000)
            w.writeframes(array("h", [0] * (MS * 16)).tobytes())
        return c

    def run_(self, engine: str, server: Pretend | None = None, *more: str, usd: str = "1", speed: float = FASTER) -> tuple[int, str]:
        out = io.StringIO()
        with redirect_stdout(out), redirect_stderr(out):
            code = live.main([engine, str(self.calls), str(self.answers), "--usd", usd, *(["--url", server.url, "--speed", str(speed)] if server else []), *more])
        self.assertNotIn("secret-key", out.getvalue())
        return code, out.getvalue()

    def heard(self, engine: str, call: dict, folder: str = "") -> list[dict]:
        a = json.loads((self.answers / (folder or engine) / f"{call['call']}.json").read_text())
        self.assertNotIn("secret-key", json.dumps(a))
        return live.by_sentence(live.ENGINES[engine](call["talk"], a["choice"]), a["said"], call["lines"])

    def test_every_engine_gives_each_word_to_its_sentence(self):
        for engine, kind in KIND.items():
            with self.subTest(engine):
                server, call = Pretend(kind, LINES), self.call("ur" if engine == "openai-whisper" else "ar")
                code, said = self.run_(engine, server, speed=FAST)
                self.assertEqual(code, 0, said)
                got = self.heard(engine, call)
                self.assertEqual([x["text"] for x in got], SAID)
                for x in got:
                    self.assertTrue(0 <= x["first_ms"] < 2500, x)
                    self.assertTrue(200 <= x["settled_ms"] < 3500, x)
                server.close()
                for p in self.calls.iterdir():
                    p.unlink()

    def test_the_key_goes_in_the_header_and_never_in_the_address(self):
        header = {"soniox": ("authorization", "Bearer secret-key-of-the-test"), "assemblyai": ("authorization", "secret-key-of-the-test"), "openai": ("authorization", "Bearer secret-key-of-the-test"), "mai": ("api-key", "secret-key-of-the-test"),
                  "munsit": ("x-api-key", "secret-key-of-the-test")}
        self.call()
        for engine, (name, value) in header.items():
            server = Pretend(KIND[engine], LINES)
            self.run_(engine, server)
            self.assertEqual(server.seen[0]["headers"][name], value)
            self.assertNotIn("secret", json.dumps([server.seen[0]["query"], server.seen[0]["texts"]]))
            server.close()

    def test_assemblyai_is_asked_in_europe_with_the_settings_of_the_app(self):
        for e in ("assemblyai", "assemblyai-now", "assemblyai-agent"):
            self.assertTrue(live.ENGINES[e].url.startswith("wss://streaming.eu.assemblyai.com/"))
        ask = lambda e, talk, choice="": live.parse(live.ENGINES[e](talk, choice).query())
        self.assertEqual(ask("assemblyai-now", "ur"), {"speech_model": "universal-3-6-pro", "encoding": "pcm_s16le", "sample_rate": "16000", "mode": "min_latency", "min_turn_silence": "80", "max_turn_silence": "640", "language_codes": '["ur", "en"]'})
        self.assertEqual(ask("assemblyai-now", "en")["language_codes"], '["en"]')
        self.assertEqual((ask("assemblyai", "ar")["language_codes"], ask("assemblyai", "ar")["min_turn_silence"]), ('["ar"]', "320"))
        self.assertNotIn("language_codes", ask("assemblyai", "ar-en"))
        self.assertEqual(ask("assemblyai", "ar-en", "two")["language_codes"], '["ar", "en"]')
        self.assertEqual(ask("assemblyai", "ar", "accurate"), {"speech_model": "assemblyai-stt-3-7-realtime", "encoding": "pcm_s16le", "sample_rate": "16000", "mode": "max_accuracy", "language_codes": '["ar"]'})

    def test_elevenlabs_always_gets_the_language(self):
        for talk, choice, more in (("ur", "", {}), ("ur-en", "two", {"secondary_languages": "en"}), ("ar-en", "many", {"multilang_mode": "true"}), ("en", "two", {})):
            asked = live.parse(live.ScribeLive(talk, choice).query())
            self.assertEqual((asked["model_id"], asked["language_code"], asked["include_timestamps"]), ("scribe_v3_live", talk.split("-")[0], "true"))
            self.assertEqual({k: v for k, v in asked.items() if k in ("secondary_languages", "multilang_mode")}, more)

    def test_munsit_can_hear_all_arabic_with_one_setting(self):
        ask = lambda talk, choice="": {k: v for k, v in live.parse(live.Munsit(talk, choice).query()).items() if k in ("model", "language")}
        self.assertEqual(ask("ar"), {"model": "munsit"})
        self.assertEqual(ask("ar-en"), {"model": "munsit-en-ar"})
        for talk in ("ar", "ar-en"):
            self.assertEqual(ask(talk, "two"), {"model": "munsit-en-ar", "language": "ar"})

    def test_elevenlabs_times_may_count_from_the_line(self):
        call, server = self.call(), Pretend("scribe_by_line", LINES)
        self.assertEqual(self.run_("scribe-live", server, speed=FAST)[0], 0)
        self.assertEqual([x["text"] for x in self.heard("scribe-live", call)], SAID)
        server.close()

    def test_elevenlabs_says_no_in_its_own_words(self):
        e = live.ScribeLive("en")
        self.assertEqual([e.failed({"message_type": k}) for k in ("auth_error", "quota_exceeded", "rate_limited", "transcriber_error", "partial_transcript", "session_started")], ["refused", "vendor_error", "busy", "vendor_error", "", ""])

    def test_soniox_is_asked_as_in_the_app_and_without_a_list_of_names(self):
        server = Pretend("soniox", LINES)
        self.call("ur-en")
        self.run_("soniox", server)
        first = server.seen[0]["texts"][0]
        self.assertEqual((first["model"], first["language_hints"], first["language_hints_strict"], first["max_endpoint_delay_ms"]), ("stt-rt-v6", ["ur", "en"], True, 1000))
        self.assertNotIn("context", first)
        self.assertEqual(server.seen[0]["texts"][-1], "")
        server.close()

    def test_a_customer_on_auto_is_heard_as_our_server_asks(self):
        first = {c: json.loads(live.Soniox("ur", c).begin()[0]) for c in ("server", "auto")}
        self.assertEqual({k: v for k, v in first["server"].items() if k != "language_hints"}, {"model": "stt-rt-v6", "audio_format": "pcm_s16le", "sample_rate": 16000, "num_channels": 1, "enable_endpoint_detection": True})
        self.assertEqual((first["server"]["language_hints"], first["auto"]["language_hints"]), (["ur", "en"], ["en", "ur", "ar"]))
        asked = [live.parse(live.AssemblyAINow("ur", c).query()) for c in ("", "auto")]
        self.assertEqual(asked[0].pop("language_codes"), '["ur", "en"]')
        self.assertEqual(asked[0], asked[1])

    def test_openai_gets_its_own_rate_and_is_told_where_a_sentence_ends(self):
        server = Pretend("openai", LINES)
        self.call("ar-en")
        self.run_("openai", server)
        texts = server.seen[0]["texts"]
        self.assertEqual(texts[0]["session"]["audio"]["input"], {"format": {"type": "audio/pcm", "rate": 24000}, "transcription": {"model": "gpt-live-transcribe", "languages": ["ar", "en"]}, "turn_detection": None})
        self.assertEqual(sum(t["type"] == "input_audio_buffer.commit" for t in texts), len(LINES))
        self.assertAlmostEqual(server.seen[0]["ms"], MS, delta=20)
        server.close()

    def test_every_stream_is_closed_also_after_a_mistake(self):
        self.call()
        good = Pretend("assemblyai", LINES)
        self.run_("assemblyai", good)
        self.assertEqual((good.seen[0]["texts"], good.seen[0]["closed"]), ([{"type": "Terminate"}], True))
        good.close()
        bad = Pretend("assemblyai", LINES)
        plain, bad.assemblyai = bad.assemblyai, None

        def wrong(say, about):
            talk = plain(say, about)
            next(talk)
            while True:
                got = yield
                talk.send(got)
                if about["ms"] > 2000 and not about.get("told"):
                    about["told"] = True
                    say({"type": "Error", "error_code": 3005, "error": "secret-key-of-the-test heard: We pay"})
        bad.assemblyai = wrong
        code, said = self.run_("assemblyai", bad, "--talks", "ar", "--choice", "one")
        self.assertEqual(code, 1)
        self.assertIn("3005", said)
        self.assertNotIn("We pay", said)
        self.assertTrue(all(x["texts"][-1] == {"type": "Terminate"} and x["closed"] for x in bad.seen), bad.seen)
        bad.close()

    def test_a_run_never_costs_more_than_allowed_and_goes_on_later(self):
        calls = [self.call("ar", f"ar-{n:02}-clean") for n in range(3)]
        one = live.cost(live.Soniox, calls[0])
        self.assertAlmostEqual(one, 0.12 * 14 / 3600)             # nine seconds and five for the beginning and the closing
        server = Pretend("soniox", LINES)
        code, said = self.run_("soniox", server, usd=str(one * 2.5))
        self.assertEqual((code, len(server.seen), len(list((self.answers / "soniox").glob("*.json")))), (1, 2, 2), said)
        code, said = self.run_("soniox", server, usd=str(one))
        self.assertEqual((code, len(server.seen)), (0, 3), said)
        code, said = self.run_("soniox", server)
        self.assertEqual((code, len(server.seen)), (0, 3))
        self.assertIn("0 calls", said)
        server.close()

    def test_the_plan_asks_nobody_and_most_stops_after_the_first_ones(self):
        for n in range(3):
            self.call("ar", f"ar-{n:02}-clean")
        server = Pretend("soniox", LINES)
        code, said = self.run_("soniox", server, "--plan")
        self.assertEqual((code, server.seen), (0, []))
        self.assertIn("3 calls", said)
        self.run_("soniox", server, "--most", "1")
        self.assertEqual(len(server.seen), 1)
        server.close()

    def test_a_refused_key_stops_the_run_and_leaves_no_answer(self):
        for n in range(6):
            self.call("ar", f"ar-{n:02}-clean")
        server = Pretend("soniox", LINES, refuse=401)
        code, said = self.run_("soniox", server)
        self.assertEqual(code, 1)
        self.assertIn("refused", said)
        self.assertLessEqual(len(server.seen), 5)                 # three in a row, and those that were on their way
        self.assertEqual(list((self.answers / "soniox").iterdir()), [])
        server.close()

    def test_a_broken_line_leaves_no_answer(self):
        self.call()
        server = Pretend("soniox", LINES, dies_after_ms=3000)
        code, said = self.run_("soniox", server)
        self.assertEqual((code, list((self.answers / "soniox").iterdir())), (1, []), said)
        server.close()

    def test_a_long_silence_in_a_call_is_no_broken_line(self):
        far = [LINES[0], {"id": "z", "start_ms": 21000, "end_ms": 22000, "text": "until Monday"}]
        x, was = array("h", [0] * (24000 * 16)), live.WAIT_S
        live.WAIT_S = 0.5                                         # nothing is said for two seconds of this test, four times as long
        try:
            for engine in ("assemblyai-now", "soniox"):
                with self.subTest(engine):
                    server, e = Pretend(KIND[engine], far), live.ENGINES[engine]("ar")
                    said = live.hear(e, server.url, "secret-key-of-the-test", x, far, 10.0)
                    self.assertEqual([l["text"] for l in live.by_sentence(live.ENGINES[engine]("ar"), said, far)], [l["text"] for l in far])
                    server.close()
        finally:
            live.WAIT_S = was

    def test_an_engine_that_never_ends_is_given_up(self):
        class Mute(Pretend):
            def soniox(self, say, about):
                while True:
                    yield
        server, was = Mute("soniox", LINES), live.WAIT_S
        live.WAIT_S = 0.5
        try:
            begin = time.monotonic()
            with self.assertRaises(live.Failed) as why:
                live.hear(live.Soniox("ar"), server.url, "secret-key-of-the-test", array("h", [0] * (MS * 16)), LINES, FASTER)
            self.assertEqual((str(why.exception), time.monotonic() - begin < 5), ("timeout", True))
        finally:
            live.WAIT_S = was
            server.close()

    def test_only_a_pretend_engine_may_have_another_address_or_speed(self):
        self.call()
        for more in (["--url", "wss://example.com/"], ["--speed", "4"]):
            with self.assertRaises(SystemExit):
                self.run_("soniox", None, *more)

    def test_new_streams_of_assemblyai_come_three_a_minute_and_at_most_six_at_once(self):
        for e in ("assemblyai", "assemblyai-now", "assemblyai-agent"):
            self.assertGreaterEqual(live.SLOWLY[e], 20)
            self.assertLessEqual(live.AT_ONCE.get(e, live.USUAL), 6)

    def test_a_run_opens_no_more_streams_at_once_than_it_may(self):
        """Another test may need the rest of what the account allows."""
        now, most, was = [0], [0], live.hear

        def hear(*_):
            now[0] += 1
            most[0] = max(most[0], now[0])
            time.sleep(0.05)
            now[0] -= 1
            return []
        live.hear = hear
        self.addCleanup(setattr, live, "hear", was)
        for k in range(6):
            self.call(name=f"ar-{k:02}-clean")
        for more, expected in ((["--streams", "2"], 2), ([], live.AT_ONCE["soniox"]), (["--streams", "9"], live.AT_ONCE["soniox"])):
            most[0] = 0
            code, said = self.run_("soniox", type("S", (), {"url": "ws://127.0.0.1:1"}), *more)
            self.assertEqual((code, most[0]), (0, expected), said)
            for p in (self.answers / "soniox").iterdir():
                p.unlink()

    def test_a_word_is_never_glued_to_the_one_before_the_end_of_a_line(self):
        e = live.Soniox("en")
        t = lambda text, a, b, final=True: {"text": text, "start_ms": a, "end_ms": b, "is_final": final}
        kept = [[2000, {"tokens": [t("Pay", 500, 700), t(" fif", 700, 900), t("teen", 900, 1100), {"text": "<end>", "is_final": True}]}], [4000, {"tokens": [t("Not", 1200, 1300), t(" now", 1300, 1400)]}]]
        self.assertEqual(live.by_sentence(e, kept, LINES[:1])[0]["text"], "Pay fifteen Not now")

    def test_words_carry_their_place_and_an_unfinished_one_is_not_counted(self):
        kept = [[900, {"type": "Turn", "turn_order": 0, "end_of_turn": False, "words": [{"text": "We", "start": 500, "end": 700}]}], [9000, {"type": "Termination"}]]
        got = live.by_sentence(live.AssemblyAI("en"), kept, LINES)
        self.assertEqual((got[0]["text"], got[0]["first_ms"], got[0]["settled_ms"], got[1]["first_ms"]), ("", 400, None, None))

    CUT = [{"id": "a", "start_ms": 500, "end_ms": 2600, "text": "We leave tomorrow and arrive at half past ten."}, {"id": "b", "start_ms": 4400, "end_ms": 6500, "text": "After fifteen months the rent goes up."},
           {"id": "c", "start_ms": 8000, "end_ms": 9000, "text": "He never paid."}]

    def cut(self, *turns):
        """turns: (arrives, [(word, start, end)]). What each sentence gets, and when it was settled."""
        kept = [[at, {"type": "Turn", "turn_order": k, "end_of_turn": True, "words": [{"text": w, "start": a, "end": b} for w, a, b in words]}] for k, (at, words) in enumerate(turns)]
        return live.by_sentence(live.AssemblyAI("en"), kept, self.CUT)

    @staticmethod
    def even(text, start, end):
        """AssemblyAI spreads the words of a turn evenly over it, whatever pause was in it."""
        step = (end - start) / len(text.split())
        return [(w, round(start + k * step), round(start + (k + 1) * step)) for k, w in enumerate(text.split())]

    def test_a_word_goes_to_the_sentence_it_fits_and_not_to_the_neighbour(self):
        got = self.cut((9900, self.even("We leave tomorrow and arrive at half past 10. After 15 months the rent goes up. He", 500, 7300)), (11000, self.even("never paid.", 8000, 9000)))
        self.assertEqual([g["text"] for g in got], ["We leave tomorrow and arrive at half past 10.", "After 15 months the rent goes up.", "He never paid."])
        got = self.cut((3300, self.even("We leave tomorrow and arrive at half past ten.", 500, 2600)), (7100, self.even("After 15 months the rent goes up.", 3300, 6500)), (9900, self.even("He never paid.", 8000, 9000)))
        self.assertEqual([(g["text"], g["settled_ms"]) for g in got], [("We leave tomorrow and arrive at half past ten.", 700), ("After 15 months the rent goes up.", 600), ("He never paid.", 900)])

    def test_the_same_word_in_other_letters_still_fits(self):
        """An English word in an Arabic sentence comes back in Arabic letters, and Urdu may come back in Hindi ones: the sound decides where the cut is."""
        lines = [{**l, "text": t} for l, t in zip(self.CUT, ("بعد ستة أسابيع الـ rent يزيد forty percent.", "الـ flight توصل the eighth of May الساعة خمس.", "ڈاکٹر نے اتوار کو بلایا ہے۔"))]
        said = ["بعد ستة أسابيع الرينت يزيد 40%.", "الفلايت توصل 8 مايو الساعة 5.", "डॉक्टर ने इतवार को बुलाया है।"]
        kept = [[9900, {"type": "Turn", "turn_order": 0, "end_of_turn": True, "words": [{"text": w, "start": a, "end": b} for w, a, b in self.even(" ".join(said), 500, 9000)]}]]
        self.assertEqual([g["text"] for g in live.by_sentence(live.AssemblyAI("ar-en"), kept, lines)], said)

    def test_the_cut_hides_no_mistake(self):
        """Every word stays on the screen, in its order, also one that nobody said, and a sentence that was not heard gets nothing of the next one's."""
        got = self.cut((3300, self.even("We leave tomorrow and arrive at half past two. Really.", 500, 2600)), (9900, self.even("He never paid.", 8000, 9000)))
        self.assertEqual([g["text"] for g in got], ["We leave tomorrow and arrive at half past two. Really.", "", "He never paid."])
        got = self.cut((9900, self.even("He never paid.", 500, 1500)))
        self.assertEqual([g["text"] for g in got], ["He never paid.", "", ""])         # far from its place it is not looked for

    def test_a_first_word_is_never_there_before_its_sentence(self):
        grey = [[2500, {"type": "Turn", "turn_order": 0, "end_of_turn": False, "words": [{"text": "ten", "start": 3700, "end": 3900}]}], [5000, {"type": "Turn", "turn_order": 1, "end_of_turn": False, "words": [{"text": "After", "start": 4400, "end": 4600}]}]]
        got = live.by_sentence(live.AssemblyAI("en"), grey, self.CUT)
        self.assertEqual([g["first_ms"] for g in got], [2000, 600, None])


if __name__ == "__main__":
    unittest.main()
