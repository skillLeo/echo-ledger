"""Tests of by_voice.py:  MADAD_STARTER=... python3 -m unittest test_by_voice   (from this folder)"""
import json
import tempfile
import unittest
from pathlib import Path
from unittest import mock

import by_voice
import common
import round_sound


class ByVoice(unittest.TestCase):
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
        self.rows = [{"id": f"N009-{t}-{i:03}", "lang": t.removeprefix("locked-")[:2], "talk": t, "text": "x", "hindi": "x", "facts": f} for i, (t, f) in enumerate([
            ("ur", [["number", 5, None]]), ("ur", [["number", 6, None], ["name", "omar", "listed"]]), ("ur-en", [["not", "not", None]]), ("locked-ur-en", []), ("ar", []), ("en", [])])]
        (self.work / "rounds").mkdir()
        (self.work / "rounds/009.jsonl").write_text("".join(json.dumps(r) + "\n" for r in self.rows), encoding="utf-8")
        folder = self.work / "sound/clean/round-009"
        folder.mkdir(parents=True)
        plan = round_sound.plan(self.rows, folder)
        (folder / "voices.json").write_text(json.dumps({j["id"]: [j["engine"], j["voice"]] for j in plan}), encoding="utf-8")
        self.plan = {j["id"]: j for j in plan}

    def test_a_line_that_was_read_from_hindi_letters_is_the_hindi_reader(self):
        for r in self.rows:
            with self.subTest(r["id"]):
                self.assertEqual(by_voice.who(r["id"]) == by_voice.HINDI, self.plan[r["id"]]["lang"] == "hi")

    def test_urdu_takes_turns_and_urdu_with_english_has_only_the_hindi_reader(self):
        self.assertEqual([by_voice.who(r["id"]) for r in self.rows], [by_voice.HINDI, by_voice.MATCHA, by_voice.HINDI, by_voice.HINDI, "supertonic", "supertonic"])

    def test_a_clip_with_a_second_sound_and_one_nobody_knows(self):
        self.assertEqual(by_voice.who("N009-ur-000+street"), by_voice.HINDI)
        self.assertEqual((by_voice.who("N009-ur-077"), by_voice.who("R12"), by_voice.who("N010-ur-000")), ("?", "?", "?"))

    def test_rounds_count_sentences_facts_and_names_apart(self):
        got = {(r["talk"], r["voice"]): (r["sentences"], r["facts"], r["names"]) for r in by_voice.rounds()}
        self.assertEqual(got, {("ur", by_voice.HINDI): (1, 1, 0), ("ur", by_voice.MATCHA): (1, 1, 1), ("ur-en", by_voice.HINDI): (1, 1, 0), ("locked-ur-en", by_voice.HINDI): (1, 0, 0)})

    def test_a_run_is_counted_for_each_voice_loses_no_open_line_and_never_counts_a_locked_one(self):
        rows = [{"clip": r["id"], "voice": r["talk"], "lang": r["lang"]} for r in self.rows]
        parts = by_voice.split(rows)
        self.assertEqual(sorted(r["clip"] for some in parts.values() for r in some), ["N009-ur-000", "N009-ur-001", "N009-ur-en-002"])
        self.assertEqual({k: len(v) for k, v in parts.items()}[("ur", by_voice.MATCHA)], 1)


if __name__ == "__main__":
    unittest.main()
