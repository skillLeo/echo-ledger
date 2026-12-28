"""The change from one engine to another in a running call, against pretend engines: no key, no internet, nothing is paid.
    python3 -m unittest test_change   (from this folder)"""
import io
import json
import os
import sys
import tempfile
import unittest
import wave
from array import array
from contextlib import redirect_stderr, redirect_stdout
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path[:0] = [str(HERE), str(HERE.parent / "match")]
import change  # noqa: E402
import live  # noqa: E402
from pretend import Pretend  # noqa: E402

ENGLISH, URDU, AS_HINDI = "please send the papers on Monday", "آپ کیسے ہیں میں ٹھیک ہوں", "आप कैसे हैं मैं ठीक हूँ"
LINES = [{"id": "a", "lang": "en", "start_ms": 500, "end_ms": 3500, "text": ENGLISH, "facts": [], "words": []}, {"id": "b", "lang": "ur", "start_ms": 5000, "end_ms": 8000, "text": URDU, "facts": [], "words": []},
         {"id": "c", "lang": "ur", "start_ms": 9500, "end_ms": 12500, "text": URDU, "facts": [], "words": [], "names": [["ٹھیک", "Theek"], ["Lahore"]]}]
CALL = {"call": "changes-00-clean-me", "kind": "changes", "talk": "ur-en", "sound": "clean", "ms": 14000, "lines": LINES}


def timed(text: str, a: int, b: int) -> list[dict]:
    ws = text.split()
    return [{"text": w, "start": a + (b - a) * i // len(ws), "end": a + (b - a) * (i + 1) // len(ws)} for i, w in enumerate(ws)]


def turn(n: int, text: str, a: int, b: int, end: bool = True, **more) -> dict:
    return {"type": "Turn", "turn_order": n, "end_of_turn": end, "words": timed(text, a, b), **more}


UNIVERSAL = [[1200, turn(0, "please", 500, 1000, False)], [4100, turn(0, ENGLISH, 500, 3500)], [6200, turn(1, "आप कैसे", 5000, 6000, False)], [8600, turn(1, AS_HINDI, 5000, 8000)], [13100, turn(2, AS_HINDI, 9500, 12500)]]
BEFORE = {"engine": "assemblyai-now", "choice": "notice", "said": UNIVERSAL}


def soniox(lines: list[dict], shift: int, open_ms: int) -> list[list]:
    """What Soniox would say to the sound from shift on: every word half a second after it was spoken, never before its line was open."""
    out = []
    for l in lines:
        for w in timed(l["text"], l["start_ms"], l["end_ms"]):
            if w["start"] >= shift:
                out.append([max(w["end"] + 500, open_ms) - shift, {"tokens": [{"text": " " + w["text"], "start_ms": w["start"] - shift, "end_ms": w["end"] - shift, "is_final": True}]}])
    return out


class Change(unittest.TestCase):
    def test_every_rule_notices_what_it_should_and_nothing_else(self):
        at = lambda text, **more: [r for r in change.RULES if change.noticed([[1000, turn(0, text, 0, 900, **more)]], r)]
        self.assertEqual(at(ENGLISH), [])
        self.assertEqual(at(ENGLISH, language_code="en", language_confidence=0.99), [])
        self.assertEqual(at("السلام عليكم كيف الحال"), [])                                      # Arabic is not Urdu
        self.assertEqual(at("the आप papers"), ["hindi1"])
        self.assertEqual(at("the آپ papers"), [])
        self.assertEqual(at(AS_HINDI), ["hindi1", "hindi2", "letters2", "letters3", "both"])
        self.assertEqual(at(URDU), ["letters2", "letters3", "both"])
        self.assertEqual(at("aap kaise hain", language_code="hi", language_confidence=0.8), ["engine", "both"])
        self.assertEqual(at("aap kaise hain", language_code="hi", language_confidence=0.3), [])
        when, sentence = change.noticed(UNIVERSAL, "letters2")
        self.assertEqual((when, sentence[0]["start"]), (6200, 5000))

    def go(self, keep: str) -> tuple[dict, list[dict], dict]:
        seen = {}

        def ask(e, x, late, drop):
            start = 14000 - len(x) // 16
            e.missed_ms = late + 100 if drop else 0
            seen.update(start=start, late=late, drop=drop, languages=json.loads(e.begin()[0])["language_hints"])
            heard_from = start + e.missed_ms
            return [[t + e.missed_ms, m] for t, m in soniox(LINES, heard_from, start + late + 100)]
        got = change.change(CALL, BEFORE, "letters2", keep, array("h", [0] * (14000 * 16)), ask)
        return got, live.by_sentence(change.Changed("ur-en"), got["said"], LINES), seen

    def test_with_the_sentence_kept_no_word_is_lost_and_none_comes_twice(self):
        got, said, seen = self.go("turn")
        self.assertEqual(seen, {"start": 4700, "late": 2500, "drop": False, "languages": ["en", "ur", "ar"]})
        self.assertEqual([x["text"] for x in said], [ENGLISH, URDU, URDU])
        self.assertEqual((got["change"]["noticed"], got["change"]["heard_from"]), (6200, 4700))
        self.assertGreaterEqual(got["change"]["first_new_word"], 7200)                         # nobody can hear it before its line is open

    def test_a_few_seconds_can_be_kept(self):
        _, said, seen = self.go("1")
        self.assertEqual((seen["start"], seen["late"]), (5000, 2200))                           # 5200 is in the middle of a word: the cut goes in front of it
        self.assertEqual([x["text"] for x in said], [ENGLISH, URDU, URDU])
        _, said, seen = self.go("0")
        self.assertEqual((seen["start"], seen["late"]), (6200, 1000))
        self.assertEqual(sum(change.HINDI.search(w) is not None for w in said[1]["text"].split()), 2)          # two words of the first engine stay
        self.assertEqual(said[2]["text"], URDU)

    def test_without_kept_sound_words_are_lost(self):
        got, said, seen = self.go("none")
        self.assertTrue(seen["drop"])
        self.assertEqual(got["change"]["heard_from"], 6200 + 1000 + 100)
        self.assertEqual(said[2]["text"], URDU)
        self.assertEqual(sum(change.HINDI.search(w) is not None for w in said[1]["text"].split()), 5)          # until then Universal's words stand
        self.assertEqual(len(said[1]["text"].split()), 6)

    def test_nobody_is_asked_when_no_urdu_is_noticed(self):
        got = change.change(CALL, {**BEFORE, "said": UNIVERSAL[:2]}, "letters2", "turn", array("h"), None)
        self.assertEqual((got["change"], got["usd"]), (None, 0.0))
        self.assertEqual(live.by_sentence(change.Changed("ur-en"), got["said"], LINES)[0]["text"], ENGLISH)

    def test_old_sound_goes_out_at_once_or_is_dropped(self):
        for drop, all_ms in ((False, 6000), (True, 3000)):
            server, e = Pretend("soniox", [{"text": "one two three four", "start_ms": 100, "end_ms": 2800}]), live.Soniox("ur", "auto")
            said = live.hear(e, server.url, "k", array("h", [0] * (6000 * 16)), [], 10.0, 3000, drop)
            self.assertAlmostEqual(server.seen[0]["ms"], all_ms, delta=400)
            first = next(t for t, m in said if e.read(m))
            self.assertGreaterEqual(first, 3000)                                               # on the clock of the call: after the line was open
            self.assertLess(first, 6000 if drop else 4500)
            self.assertEqual(e.missed_ms > 0, drop)
            server.close()

    def test_words_that_are_gone_and_words_too_many(self):
        self.assertEqual(change.gone_and_twice("one two three four", "one two three four"), (0, 0))
        self.assertEqual(change.gone_and_twice("one two three four", "One, three four"), (1, 0))
        self.assertEqual(change.gone_and_twice("one two three four", "one two two three four"), (0, 1))
        self.assertEqual(change.gone_and_twice("one two three four", "one too three four"), (0, 0))              # another word is neither
        self.assertEqual(change.gone_and_twice("one two", ""), (2, 0))

    def test_hindi_letters_are_shown_as_the_app_shows_them(self):
        self.assertEqual(change.on_the_screen(["आप", "hello"]), ["آپ", "hello"])

    def test_the_urdu_sign_behind_a_year_is_no_mistake(self):
        for heard, plain in (("1966\u0621 \u0633\u06d2", "1966 \u0633\u06d2"), ("\u06f1\u06f9\u06f6\u06f6 \u0621 \u0645\u06cc\u06ba", "\u06f1\u06f9\u06f6\u06f6  \u0645\u06cc\u06ba"), ("1966\u200c \u0633\u06d2", "1966 \u0633\u06d2"), ("\u0621", "")):
            self.assertEqual(change.UNSPOKEN.sub("", heard), plain)
        for word in ("\u0645\u0627\u0621", "\u0634\u064a\u0621\u064c", "\u0621\u0627\u0645", "\u0645\u064f\u0651\u062f", "\u0634\u064a\u0651\u0621"):
            self.assertEqual(change.UNSPOKEN.sub("", word), word)                               # inside a word it is a letter

    def test_years_in_good_arabic_are_no_mistake(self):
        for years in ("\u0639\u0627\u0645", "\u0639\u0627\u0645\u0627", "\u0639\u0627\u0645\u0627\u064b", "\u0639\u0627\u0645\u064b\u0627"):
            self.assertEqual(change.plain(f"53 {years} \u0640 1966\u0621."), "53 \u0639\u0627\u0645  1966.")
        self.assertEqual(change.plain("\u0627\u0644\u0639\u0627\u0645\u0644 \u0639\u0627\u0645\u0644\u0627"), "\u0627\u0644\u0639\u0627\u0645\u0644 \u0639\u0627\u0645\u0644\u0627")          # another word that begins the same

    def test_arabic_numbers_in_parts_are_joined(self):
        w, half, alf = "\u0648", "\u0648\u0646\u0635", "\u0623\u0644\u0641"
        for parts, one in ((f"5 {w}70,000", "75,000"), (f"3 {w}90", "93"), (f"\u0628\u06403 {w}30", "\u0628\u064033"), (f"400 {w}50", "450"), (f"300 {w}20,000", "320,000"), (f"2,000 {w}800", "2,800"), (f"3,000\u060c {w}600", "3,600"),
                           (f"14,000 {half}", "14,500"), ("48. 000", "48,000"), (f"175. {alf}", f"175 {alf}")):
            self.assertEqual(change.joined(parts), one)
        for other in (f"5 \u0631\u064a\u0627\u0644 {w}70", f"70 {w}5", f"12 {w}30", f"5 {w}70%", f"3:05 {w}20", f"1.5 {w}20", f"400 {w}500", f"2,000 {w}3,000", f"5 {w}75", f"20 {w}30,000", "5 70", "2025. 000"):
            self.assertEqual(change.joined(other), other)

    def test_a_line_that_stood_still_is_noticed(self):
        said = lambda late: [[1500, {"words": [{"start": 0, "end": 1000}]}], [2000 + late, {"words": [{"start": 0, "end": 1000}, {"start": 1000, "end": 2000}]}], [9000, {"words": [{"start": 0, "end": 1000}]}]]
        self.assertEqual((change.behind(said(700)), change.behind(said(20000))), (700, 20000))
        self.assertEqual(change.behind([[1800, {"tokens": [{"text": "a", "end_ms": 900}]}], [9000, {"tokens": []}]]), 900)

    def test_a_small_number_in_digits_was_said(self):
        self.assertEqual(change.small("Two of the first six ships", "en"), {1, 2, 6})
        self.assertEqual(change.small("مردوں میں گیارہواں مقام، اور دو بچے", "ur"), {2, 11})
        self.assertEqual(change.small("في المركز الثالث", "ar"), {3})
        self.assertEqual(change.small("وثلاثة أيام وبالثانية", "ar"), {2, 3})
        self.assertEqual(change.small("والولد في البيت", "ar"), set())
        self.assertEqual(change.small("everyone in 1908", "en"), set())

    def test_every_try_is_paid_so_every_try_is_counted(self):
        price = live.Soniox.usd * (CALL["ms"] + 5000) / 3_600_000
        for tries, usd in ((1, price * 1.5), (2, price * 2.5)):
            with self.subTest(tries), tempfile.TemporaryDirectory() as t:
                calls, answers = Path(t) / "calls", Path(t) / "answers"
                calls.mkdir(), (answers / "assemblyai-now-notice").mkdir(parents=True)
                (calls / f"{CALL['call']}.json").write_text(json.dumps(CALL))
                (answers / "assemblyai-now-notice" / f"{CALL['call']}.json").write_text(json.dumps(BEFORE))
                with wave.open(str(calls / f"{CALL['call']}.wav"), "wb") as w:
                    w.setnchannels(1), w.setsampwidth(2), w.setframerate(16000)
                    w.writeframes(array("h", [0] * (CALL["ms"] * 16)).tobytes())
                server, out, os.environ["SONIOX_API_KEY"] = Pretend("soniox", LINES, dies_after_ms=1000), io.StringIO(), "secret-key-of-the-test"
                try:
                    with redirect_stdout(out), redirect_stderr(out):
                        self.assertEqual(change.main(["run", str(calls), str(answers), "--url", server.url, "--speed", "10", "--usd", str(usd)]), 1)
                finally:
                    os.environ.pop("SONIOX_API_KEY")
                    server.close()
                self.assertEqual(len(server.seen), tries, out.getvalue())
                self.assertIn(f"at most US${price * tries:.4f}", out.getvalue().splitlines()[-1])

    def test_no_calm_side_means_no_seconds_and_not_zero_seconds(self):
        with tempfile.TemporaryDirectory() as t:
            calls, answers = Path(t) / "calls", Path(t) / "answers"
            calls.mkdir(), (answers / "soniox-auto").mkdir(parents=True)
            (calls / f"{CALL['call']}.json").write_text(json.dumps(CALL))
            late = [[when + 9000, m] for when, m in soniox(LINES, 0, 0)]
            (answers / "soniox-auto" / f"{CALL['call']}.json").write_text(json.dumps({"call": CALL["call"], "engine": "soniox", "choice": "auto", "said": late}))
            text = change.table(calls, answers, ["soniox-auto"], "soniox-auto")
            self.assertIn("without 1 sides", text)
            self.assertIn("| – / – | 0.24 |", text)
            self.assertNotIn("0.0 / 0.0", text)

    def test_a_whole_run_and_its_table(self):
        with tempfile.TemporaryDirectory() as t:
            calls, answers = Path(t) / "calls", Path(t) / "answers"
            calls.mkdir()
            english = {**CALL, "call": "en-00-clean-me", "kind": "en", "talk": "en", "lines": LINES[:1], "ms": 5000}
            for c in (CALL, english):
                (calls / f"{c['call']}.json").write_text(json.dumps(c))
                with wave.open(str(calls / f"{c['call']}.wav"), "wb") as w:
                    w.setnchannels(1), w.setsampwidth(2), w.setframerate(16000)
                    w.writeframes(array("h", [0] * (c["ms"] * 16)).tobytes())
                for folder, said in (("assemblyai-now-notice", UNIVERSAL if c is CALL else UNIVERSAL[:2]), ("soniox-auto", soniox(c["lines"], 0, 0))):
                    (answers / folder).mkdir(parents=True, exist_ok=True)
                    engine, choice = folder.rsplit("-", 1)
                    (answers / folder / f"{c['call']}.json").write_text(json.dumps({"call": c["call"], "engine": engine, "choice": choice, "said": said}))
            server = Pretend("soniox", [{**l, "start_ms": l["start_ms"] - 4700, "end_ms": l["end_ms"] - 4700} for l in LINES[1:]])
            out, os.environ["SONIOX_API_KEY"] = io.StringIO(), "secret-key-of-the-test"
            try:
                with redirect_stdout(out), redirect_stderr(out):
                    self.assertEqual(change.main(["run", str(calls), str(answers), "--url", server.url, "--speed", "10", "--usd", "0.0001"]), 2)
                    self.assertEqual(server.seen, [])                                          # more than was allowed: nobody is asked
                    self.assertEqual(change.main(["run", str(calls), str(answers), "--url", server.url, "--speed", "10", "--usd", "0.1"]), 0)
                    self.assertEqual(change.main(["notice", str(calls), str(answers)]), 0)
                    self.assertEqual(change.main(["count", str(calls), str(answers), "--ways", "assemblyai-now-notice,soniox-auto,soniox-auto+join,changed-letters2-turn"]), 0)
            finally:
                os.environ.pop("SONIOX_API_KEY")
                server.close()
            text = out.getvalue()
            self.assertNotIn("secret-key", text)
            self.assertEqual(len(server.seen), 1)                                              # the English call costs nothing
            self.assertIn("| letters2 | 1 of 1 | 1.2 / 1.2 | 0 | 0 of 1 |", text)
            self.assertIn("| changes | ur | changed-letters2-turn | 0.0 (0 of 12) | 0 of 0 | 0 | 1 of 2 |", text)
            price = {tuple(r.split(" | ")[1:3]) + (r.split(" ")[1],): float(r.split(" | ")[-1].strip(" |")) for r in text.splitlines() if r.startswith(("| changes |", "| en |"))}
            self.assertEqual([price["en", w, k] for w in ("assemblyai-now-notice", "soniox-auto") for k in ("en", "changes")], [0.9, 0.9, 0.24, 0.24])          # two streams for a call
            self.assertEqual(price["en", "changed-letters2-turn", "en"], 0.9)                    # no change, so the whole call at the first engine
            self.assertTrue(0.24 < price["en", "changed-letters2-turn", "changes"] < 0.9, price)
            self.assertIn("changed in 1 sides with Urdu, never noticed in 0, changed by mistake in 0", text)
            self.assertIn("0 words gone and 0 too many. soniox-auto alone in the same sentences: 0 and 0.", text)


if __name__ == "__main__":
    unittest.main()
