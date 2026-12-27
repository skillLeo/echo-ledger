"""The calls of tapes.py and the tables of count.py, with invented sentences and tones in place of voices.
    MADAD_STARTER=... python3 -m unittest test_tables   (from this folder)"""
import json
import os
import sys
import tempfile
import unittest
from pathlib import Path

import numpy as np

HERE = Path(__file__).resolve().parent
WORK = tempfile.TemporaryDirectory()
os.environ["MADAD_BENCH_WORK"] = WORK.name                   # invented rounds, never the real ones
os.environ.pop("MADAD_NAMES", None)
sys.path[:0] = [str(HERE), str(HERE.parent), str(HERE.parent / "match")]
import tapes  # noqa: E402
import count  # noqa: E402
from degrade import load, save  # noqa: E402

SAID = [("en", f"We pay {n} dollars on Friday", [["amount", n, "USD"], ["weekday", 5, ""]], [f"{n} dollars", "Friday"]) for n in range(21, 61)]


def round_of(name: str) -> None:
    folder = Path(WORK.name) / "rounds"
    folder.mkdir(exist_ok=True)
    rows = [{"id": f"{name}-en-{i}", "lang": "en", "talk": "en", "text": t, "facts": f, "words": w} for i, (_, t, f, w) in enumerate(SAID)]
    rows += [{"id": f"locked-{name}-1", "lang": "en", "talk": "en", "text": "a locked sentence", "facts": [], "words": []}, {**rows[0], "id": f"{name}-en-again"}, {**rows[0], "id": f"{name}-en-no-voice", "text": "no voice for this one"}]
    (folder / f"{name}.jsonl").write_text("".join(json.dumps(r) + "\n" for r in rows), encoding="utf-8")
    sound = tapes.SOUND / f"clean/round-{name}/en"
    sound.mkdir(parents=True, exist_ok=True)
    for i, r in enumerate(rows[:-1]):
        t = np.arange(16000 + 160 * i) / 16000
        save(sound / f"{r['id']}.wav", np.concatenate([np.zeros(4000), 8000 * np.sin(2 * np.pi * (200 + 10 * i) * t), np.zeros(4000)]))


def answer(folder: Path, engine: str, call: dict, text) -> None:
    """What an engine would have kept, when it hears text(sentence)."""
    ends = [l["end_ms"] for l in call["lines"]]
    words = lambda l: [{"text": w, "start": l["start_ms"] + 10 * i, "end": l["start_ms"] + 10 * i + 5} for i, w in enumerate(text(l).split())]
    if engine == "soniox":
        said = [[e + 700, {"tokens": [{"text": " " + w["text"], "start_ms": w["start"], "end_ms": w["end"], "is_final": True} for w in words(l)]}] for l, e in zip(call["lines"], ends)]
    else:
        said = [[e + 900, {"type": "Turn", "turn_order": k, "end_of_turn": True, "words": words(l)}] for k, (l, e) in enumerate(zip(call["lines"], ends))]
    (folder / engine).mkdir(parents=True, exist_ok=True)
    (folder / engine / f"{call['call']}.json").write_text(json.dumps({"call": call["call"], "engine": engine, "model": "m", "choice": "", "usd": 0.01, "said": said}))


class Calls(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        round_of("901")
        cls.t = tempfile.TemporaryDirectory()
        cls.folder = Path(cls.t.name) / "calls"
        cls.folder.mkdir()
        cls.noise = tapes.with_noise
        tapes.with_noise = lambda name, x, seed: x + 100          # the real noise lies outside of the repository
        cls.calls = tapes.make(cls.folder, ["901"], ["en"], 10)

    @classmethod
    def tearDownClass(cls):
        tapes.with_noise = cls.noise
        cls.t.cleanup()

    def test_every_open_sentence_is_said_once_and_no_locked_one(self):
        said = [l["text"] for c in self.calls for l in c["lines"]]
        self.assertEqual(sorted(said), sorted(t for _, t, _, _ in SAID))
        self.assertFalse([l for c in self.calls for l in c["lines"] if "locked" in l["id"]])

    def test_only_one_voice_when_it_is_asked_for(self):
        about = tapes.SOUND / "clean/round-901/voices.json"
        about.write_text(json.dumps({f"901-en-{i}": ["matcha" if i % 2 else "supertonic", "x"] for i in range(len(SAID))}), encoding="utf-8")
        self.addCleanup(about.unlink)
        self.assertEqual([r["id"] for r in tapes.open_rows(["901"], "en", "matcha")], [f"901-en-{i}" for i in range(1, len(SAID), 2)])
        self.assertEqual(len(tapes.open_rows(["901"], "en")), len(SAID))

    def test_sentences_of_another_voice_make_calls_too(self):
        with tempfile.TemporaryDirectory() as t:
            spoken, sound = Path(t) / "spoken", tapes.SOUND / "clean/round-901/en"
            spoken.mkdir()
            rows = [{"id": f"P{i}", "lang": "ur", "talk": "ur-en", "text": f"meeting {i}", "facts": [], "words": [], "wav": f"P{i}.wav"} for i in range(5)]
            (spoken / "rows.jsonl").write_text("".join(json.dumps(r) + "\n" for r in rows), encoding="utf-8")
            for i in range(4):                                    # the fifth has no sound yet
                (spoken / f"P{i}.wav").write_bytes((sound / f"901-en-{i}.wav").read_bytes())
            made = tapes.make(Path(t), ["901"], ["ur-en"], 2, ("clean",), from_=spoken)
            self.assertEqual(sorted(l["id"] for c in made for l in c["lines"]), ["P0", "P1", "P2", "P3"])
            self.assertEqual({c["talk"] for c in made}, {"ur-en"})

    def test_the_sounds_take_turns(self):
        self.assertEqual([c["sound"] for c in self.calls], ["clean", "phone", "street", "overlap"])

    def test_a_sentence_stands_where_the_call_says(self):
        c = self.calls[0]
        x = load(self.folder / f"{c['call']}.wav")
        for l in c["lines"]:
            self.assertGreater(abs(x[l["start_ms"] * 16 + 400: l["end_ms"] * 16 - 400]).max(), 4000)
        for a, b in zip(c["lines"], c["lines"][1:]):
            self.assertEqual(abs(x[a["end_ms"] * 16 + 800: b["start_ms"] * 16 - 800]).max(), 0)
            self.assertGreaterEqual(b["start_ms"] - a["end_ms"], 1300)

    def test_the_second_voice_comes_later_and_ends_with_the_sentence(self):
        x, y = np.concatenate([np.full(16000, 1000.0)]), np.full(32000, 1000.0)
        both = tapes.two_at_once(x, y)
        self.assertEqual(len(both), len(x))
        self.assertTrue((both[:4000] == 1000).all() and (both[4000:] > 1400).all())

    def test_the_same_command_makes_the_same_calls(self):
        with tempfile.TemporaryDirectory() as t:
            again = tapes.make(Path(t), ["901"], ["en"], 10)
            self.assertEqual(again, self.calls)
            for c in again:
                self.assertEqual((Path(t) / f"{c['call']}.wav").read_bytes(), (self.folder / f"{c['call']}.wav").read_bytes())


class Tables(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        round_of("902")
        cls.t = tempfile.TemporaryDirectory()
        cls.calls, cls.answers = Path(cls.t.name) / "calls", Path(cls.t.name) / "answers"
        cls.calls.mkdir()
        cls.made = tapes.make(cls.calls, ["902"], ["en"], 20, ("clean",))
        n = {l["id"]: i for c in cls.made for i, l in enumerate(c["lines"])}
        cls.wrong = lambda l: l["text"].replace("dollars", "euros") if n[l["id"]] % 4 == 0 else l["text"]          # every fourth price in the wrong money
        for c in cls.made:
            answer(cls.answers, "soniox", c, cls.wrong)
            answer(cls.answers, "assemblyai", c, lambda l: l["text"])
        cls.rules = count.match.Rules()
        cls.known, cls.heard = count.load(cls.calls, cls.answers, None)

    @classmethod
    def tearDownClass(cls):
        cls.t.cleanup()

    def rows(self, engine: str) -> list[dict]:
        return [r for c in sorted(self.heard[engine]) for r in count.rows_of(self.known[c], self.heard[engine][c])]

    def test_a_perfect_engine_has_no_mistake(self):
        s = count.alone(self.rules, self.rows("assemblyai"))
        self.assertEqual((s["words wrong %"]["%"], s["letters wrong %"], s["silent other"], s["gone other"], s["said other"], s["empty"]), (0, 0, 0, 0, 80, 0))
        long = sorted(l["end_ms"] - l["start_ms"] + 900 for c in self.made for l in c["lines"])          # it says nothing until 900 ms after a sentence
        self.assertEqual((s["first"], s["settled"]), ([long[19], long[37]], [900, 900]))

    def test_a_wrong_price_is_a_wrong_fact_and_a_wrong_word(self):
        s = count.alone(self.rules, self.rows("soniox"))
        self.assertEqual((s["silent other"], s["silent name"]), (10, 0))
        self.assertGreater(s["words wrong %"]["%"], 0)
        self.assertEqual(s["letters wrong %"], 0)                 # the wrong price is counted once, as a fact

    def test_a_number_in_words_is_no_wrong_letter(self):
        row = {"clip": "x", "lang": "en", "truth": "We pay fifteen dollars", "truth_facts": [["amount", 15, "USD"]], "words": ["fifteen dollars"], "heard": "We pay $15", "marked": [], "names": True}
        self.assertEqual(count.letters(row, self.rules.judge(row).facts)[0], 0)
        other = {**row, "heard": "We play $15"}
        self.assertEqual(count.letters(other, self.rules.judge(other).facts), (1, 5))
        gone = {**row, "heard": "We pay"}
        self.assertEqual(count.letters(gone, self.rules.judge(gone).facts), (0, 5))

    def test_the_table_says_switch_only_for_the_better_one(self):
        self.assertIn("**assemblyai in place of soniox: SWITCH.**", count.table(self.rules, "en", self.known, self.heard, ["soniox"]))
        self.assertIn("**soniox in place of assemblyai: STAY.**", count.table(self.rules, "en", self.known, self.heard, ["assemblyai"]))

    def test_the_table_prints_no_sentence(self):
        text = count.table(self.rules, "en", self.known, self.heard, ["soniox"])
        self.assertNotIn("We pay", text)
        self.assertIn("We pay", count.look(self.rules, self.known, self.heard, 2))

    def test_a_second_ear_shows_the_wrong_prices_of_the_first(self):
        p = count.together(self.rules, self.rows("soniox"), self.rows("assemblyai"), ("soniox", "assemblyai"))
        self.assertEqual((p["before"], p["shown"]), (10, 10))
        same = count.together(self.rules, self.rows("assemblyai"), self.rows("assemblyai"), ("assemblyai", "soniox"))
        self.assertEqual((same["before"], same.get("after", 0), same.get("needless", 0), same["said"]), (0, 0, 0, 80))

    def test_engines_are_compared_only_on_calls_that_all_of_them_heard(self):
        half = {"soniox": self.heard["soniox"], "assemblyai": dict(list(self.heard["assemblyai"].items())[:1])}
        self.assertIn("1 calls, 20 sentences", count.table(self.rules, "en", self.known, half, ["soniox"]))


def tearDownModule():
    WORK.cleanup()


if __name__ == "__main__":
    unittest.main()
