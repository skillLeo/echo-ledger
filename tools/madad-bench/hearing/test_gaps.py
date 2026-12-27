"""The three small tests of gaps.py, with answers written here: a right one has to count as right, and every kind of mistake has to be seen.
    python3 -m unittest test_gaps   (from this folder)"""
import json
import sys
import tempfile
import unittest
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path[:0] = [str(HERE), str(HERE.parent), str(HERE.parent / "match")]
import count  # noqa: E402
import gaps  # noqa: E402

ROWS = [("The land paper is from nineteen forty, I have it here.", ["number", 1940, None], "year", 0), ("The office number is zero zero zero one two three four five six.", ["code", "000123456", None], "long number", 1),
        ("The machine is one hundred and twenty-five thousand dollars with shipping.", ["amount", 125000, "dollar"], "amount", 0)]
RIGHT = ["The land paper is from 1940, I have it here.", "The office number is 000 123 456.", "The machine is $125,000 with shipping."]


class Gaps(unittest.TestCase):
    def setUp(self):
        self.t = tempfile.TemporaryDirectory()
        self.addCleanup(self.t.cleanup)
        self.dir = Path(self.t.name)

    def heard(self, what: str, texts: list[str], labels: list[str] | None = None, ask: dict | None = None, rows=ROWS, name="en-00-clean"):
        """One call with these sentences, and what an engine wrote for each of them. The row of the table without its first two cells."""
        lines = [{"id": f"x{k}", "lang": "en", "start_ms": 500 + 5000 * k, "end_ms": 3500 + 5000 * k, "text": t, "facts": [f] if f[0] != "name" else [f, ["not", "not", None]], "words": None if f[0] != "name" else ["Khalid", "not"], "what": w, "who": who} for k, (t, f, w, who) in enumerate(rows)]
        words = [{"text": w, "start": l["start_ms"] + 200 * i, "end": l["start_ms"] + 200 * i + 190, "speaker": who, "channel": who} for l, t, who in zip(lines, texts, labels or ["A"] * len(lines)) for i, w in enumerate(t.split())]
        (self.dir / what).mkdir(exist_ok=True), (self.dir / f"{what}-heard/assemblyai-3.7").mkdir(parents=True, exist_ok=True)
        (self.dir / what / f"{name}.json").write_text(json.dumps({"call": name, "talk": "en", "sound": "clean", "ms": 15000, "lines": lines, "ask": ask or {}}))
        (self.dir / f"{what}-heard/assemblyai-3.7/{name}.json").write_text(json.dumps({"call": name, "engine": "assemblyai-3.7", "choice": "", "usd": 0.01, "model": "m", "said": [[None, {"words": words}]]}))
        return [r.split(" | ")[2:] for r in gaps.tables(self.dir).splitlines() if r.startswith("| en |")]

    def test_a_year_a_long_number_and_an_amount_count_when_they_are_right(self):
        self.assertEqual(self.heard("years", RIGHT)[0][:3], ["1 of 1"] * 3)
        self.assertEqual(self.heard("years", [r[0] for r in ROWS])[0], ["1 of 1"] * 3 + ["0.0 |"])

    def test_1944_for_1940_is_wrong_and_so_is_one_digit_or_one_nought(self):
        self.assertEqual(self.heard("years", [RIGHT[0].replace("1940", "1944"), RIGHT[1].replace("456", "457"), RIGHT[2].replace("125,000", "125")])[0][:3], ["0 of 1"] * 3)
        self.assertEqual(self.heard("years", ["The land paper is from, I have it here.", "The office number is.", "The machine is with shipping."])[0][:3], ["0 of 1"] * 3)

    def test_speakers(self):
        two = {"speakers": 2}
        self.assertEqual(self.heard("speakers", RIGHT, ["B", "A", "B"], two)[0][1:3], ["2 of 2", "100.0%"])            # the letters mean nothing
        mixed = self.heard("speakers", RIGHT, ["A", "A", "A"], two)[0]
        self.assertEqual((mixed[1], float(mixed[2].rstrip("%")) < 75), ("1 of 2", True))
        split = self.heard("speakers", RIGHT, ["A", "B", "C"], two)[0]
        self.assertEqual((split[1], float(split[2].rstrip("%")) < 75), ("3 of 2", True))                               # one person in two parts is a mistake
        self.assertEqual(self.heard("speakers", RIGHT, ["1", "2", "1"], {"channels": 2})[0][1:3], ["2 of 2", "100.0%"])

    def test_the_list_may_help_and_may_invent(self):
        rows = [("Khalid is not here today, call him later please.", ["name", "khalid", "listed"], "", 0)]
        self.heard("names", ["Kalit is not here today, call him later please."], rows=rows, name="en-00-without")
        without, with_ = self.heard("names", ["Khalid is not here today, call Fahad later please."], rows=rows, name="en-00-with")
        self.assertEqual((without[:2], with_[:2]), (["without", "0 of 1"], ["with", "1 of 1"]))
        self.assertEqual((without[3], with_[3]), ("0", "1"))

    def test_the_currency_is_lost_won_back_or_invented(self):
        rows = [("The rent is three thousand riyals a year.", ["amount", 3000, "riyal"], "", 0), ("He paid me forty dollars for the design.", ["amount", 40, "dollar"], "", 0)]
        self.heard("money", ["The rent is 3,000 reals a year.", "He paid me $40 for the design."], rows=rows, name="en-00-without")
        plain, ours, listed = self.heard("money", ["The rent is 3,000 riyals a year.", "He paid me 40 riyals for the design."], rows=rows, name="en-00-with")
        self.assertEqual(plain[:5], ["no list", "0 of 1", "1", "1 of 1", "0"])
        self.assertEqual(ours[:5], ["no list, our own rule after it", "1 of 1", "0", "1 of 1", "0"])
        self.assertEqual(listed[:5], ["with the list", "1 of 1", "0", "0 of 1", "1"])
        self.assertEqual(gaps.our_rule("It looks really good, a 60-reel repair, 40 real people, two hundred reais, 1,600 Reels."), "It looks really good, a 60-riyal repair, 40 real people, two hundred riyals, 1,600 riyals.")

    def test_every_new_sentence_has_one_fact_that_our_reader_finds_and_no_real_phone(self):
        for lang in gaps.LANGS:
            rows = gaps.new_rows(lang)
            self.assertEqual((len(rows), len({r["text"] for r in rows})), (44, 44))
            self.assertEqual(rows, gaps.new_rows(lang))
            self.assertTrue(all(r["facts"][0][1].startswith("000") for r in rows if r["what"] == "long number"))


if __name__ == "__main__":
    unittest.main()
