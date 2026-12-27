"""The tool for FLEURS, on invented sentences and invented sounds: no download, no engine, no sound of a person."""
import io
import json
import struct
import sys
import tarfile
import tempfile
import unittest
from pathlib import Path

import numpy as np

HERE = Path(__file__).resolve().parent
if str(HERE) not in sys.path:
    sys.path.insert(0, str(HERE))
import fleurs  # noqa: E402
import fleurs_count  # noqa: E402
from degrade import active_power, load  # noqa: E402

WORDS = {"ar": ["كتاب", "طاولة", "نهر", "سوق", "معلم", "طقس", "سيارة", "شجرة", "حقل", "دكان"], "ur": ["کتاب", "میز", "دریا", "بازار", "استاد", "موسم", "گاڑی", "درخت", "کھیت", "دکان"], "en": ["book", "table", "river", "market", "teacher", "weather", "car", "tree", "field", "shop"]}


def wav(seconds: float, loud: float = 0.1, how: int = 3, bits: int = 32) -> bytes:
    x = (loud * np.sin(np.arange(int(seconds * 16000)) * 0.2)).astype("<f4").tobytes()
    head = struct.pack("<HHIIHHH", how, 1, 16000, 16000 * bits // 8, bits // 8, bits, 0)
    body = b"WAVE" + b"fmt " + struct.pack("<I", len(head)) + head + b"fact" + struct.pack("<II", 4, len(x) // 4) + b"data" + struct.pack("<I", len(x)) + x
    return b"RIFF" + struct.pack("<I", len(body)) + body


def folder_of(place: Path, lang: str, numbers: range, more: dict[int, str] | None = None, extra: list[tarfile.TarInfo] = ()) -> None:
    """A small FLEURS: every sentence once, 5 to 9 seconds long, some louder than others."""
    here = place / fleurs.CODES[lang]
    (here / "test").mkdir(parents=True)
    rows = []
    with tarfile.open(here / "test/test.tar.gz", "w:gz", compresslevel=1) as t:
        for m in extra:
            t.addfile(m)
        for n in numbers:
            text = (more or {}).get(n) or " ".join(WORDS[lang][int(d)] for d in f"{n:04}") + "."
            data, file = wav(5 + n % 5, 0.02 + 0.1 * (n % 3)), f"{n}000{list(fleurs.CODES).index(lang)}.wav"
            m = tarfile.TarInfo(f"test/{file}")
            m.size = len(data)
            t.addfile(m, io.BytesIO(data))
            rows.append("\t".join([str(n), file, text, text, "x", "1", "MALE" if lang == "en" and n % 2 else "FEMALE"]))
    (here / "test.tsv").write_text("\n".join(rows) + "\n", encoding="utf-8")


class Text(unittest.TestCase):
    def test_only_the_way_of_writing_changes(self):
        for before, after in {"رقبہ 19،500 ہے": "رقبہ 19,500 ہے", "15اگست 1940": "15 اگست 1940", "بنا کر7 وکٹیں": "بنا کر 7 وکٹیں", "7واں حصہ، 11ویں صدی": "7واں حصہ، 11ویں صدی", "1978ء میں": "1978 میں", "سن 1963 ء میں": "سن 1963 میں", "7ء5 فیصد": "7.5 فیصد",
                              "دو،  تین": "دو، تین", "في عام ٢ ٠ ١ ١، ثم ٥ أيام": "في عام ٢٠١١، ثم ٥ أيام", "in 1940, 300 men": "in 1940, 300 men", "عام\u200e بات": "عام بات", "حكومة ـ وكان ـ جديدة": "حكومة وكان جديدة", "5، 100 اور 200": "5، 100 اور 200"}.items():
            self.assertEqual(fleurs.even(before), after)

    def test_a_person_can_take_a_fact_away_and_put_one_in(self):
        self.assertEqual(fleurs.facts("وہ 36 رن اور 7 وکٹیں", "ur"), ([["number", 36, None], ["number", 7, None]], ["36", "7"]))
        self.assertEqual(fleurs.facts("وہ 36 رن اور 7 وکٹیں", "ur", ["36"], [["percent", 100, None, "وکٹیں"]]), ([["number", 7, None], ["percent", 100, None]], ["7", "وکٹیں"]))

    def test_a_name_that_does_not_stand_there_is_a_mistake_of_the_list(self):
        self.assertEqual(fleurs.names("لاہور میں", [["Lahore", "لاہور"]], "ur 1"), [["Lahore", "لاہور"]])
        with self.assertRaises(SystemExit):
            fleurs.names("کراچی میں", [["Lahore", "لاہور"]], "ur 1")
        self.assertEqual(fleurs.names("in Karachi", [["Lahore", "لاہور"]], "en 1"), [])


class Counting(unittest.TestCase):
    def test_a_name_stands_there_in_any_good_spelling(self):
        for text, ways, lang, stands in [("وہ لاہور گیا", ["Lahore", "لاہور"], "ur", True), ("he went to Lahore", ["Lahore", "لاہور"], "ur", True), ("وہ بریزنسکی تھا", ["بریزینسکی"], "ur", True), ("وہ کراچی گیا", ["Lahore", "لاہور"], "ur", False),
                                         ("یہ کام ہے", ["کومو"], "ur", False), ("في عراق", ["العراق"], "ar", True), ("", ["Lahore"], "en", False)]:
            self.assertEqual(fleurs_count.name_stands(text, ways, lang), stands, (text, ways))

    def test_another_word_of_the_sentence_is_never_the_name(self):
        truth = "یہ معرکہ امریکہ میں تھا"
        self.assertFalse(fleurs_count.name_stands("یہ معرکہ میں تھا", ["America", "امریکہ"], "ur", truth))
        self.assertTrue(fleurs_count.name_stands("یہ معرکہ امریکا میں تھا", ["America", "امریکہ", "امریکا"], "ur", truth))
        self.assertFalse(fleurs_count.name_stands("کینیڈی کے نوٹ", ["Canada", "کینیڈا"], "ur", "کینیڈا کے نوٹ"))

    def test_the_milder_count_takes_only_the_same_number_at_the_same_place(self):
        for truth, heard, want in (("وہ دو گھر ہیں", "وہ 2 گھر ہیں", "وہ دو گھر ہیں"), ("وہ گیارہواں مقام تھا۔", "وہ 11واں مقام تھا۔", "وہ گیارہواں مقام تھا۔"), ("یہ دوسری بات ہے", "یہ 2ری بات ہے", "یہ دوسری بات ہے"),
                                   ("وہ دو گھر ہیں", "وہ 3 گھر ہیں", "وہ 3 گھر ہیں"), ("وہ گھر ہیں دو", "وہ 2 گھر ہیں", "وہ 2 گھر ہیں"), ("وہ گھر ہیں", "وہ 2 گھر ہیں", "وہ 2 گھر ہیں")):
            self.assertEqual(fleurs_count.digits(truth, heard, "ur"), want)
        self.assertEqual(fleurs_count.digits("دو دن میں سو فیصدی", "2 دن میں 100 فیصدی", "ur", ["سو فیصدی"]), "دو دن میں 100 فیصدی")

    def test_the_clock_says_which_calls_were_heard_on_a_dead_line(self):
        begin, end = (fleurs_count.datetime.fromisoformat(f"2026-01-01T10:{m}:00") for m in ("15", "17"))
        for asked, ms, want in (("10:14:59", 180000, False), ("10:16:00", 180000, True), ("10:19:00", 180000, True), ("10:21:00", 180000, False)):
            self.assertEqual(fleurs_count.heard_then({"asked": f"2026-01-01T{asked}+0500", "said": [[ms, {}]]}, begin, end), want)

    def test_the_ruler_says_whose_voices_they_are(self):
        self.assertIn(fleurs.SOURCE, fleurs_count.WE_SAY)

    def test_names_are_counted_on_sentences_that_every_engine_heard(self):
        rows = {i: {"lang": "ur", "names": [["Lahore", "لاہور"]]} for i in "abc"}
        got = fleurs_count.names_table(rows, {"one": {"a": "لاہور", "b": "لاہور", "c": "لاہور"}, "two": {"a": "لاہور", "b": "کراچی"}})
        self.assertIn("| one | 2 right of 2 |", got)
        self.assertIn("| two | 1 right of 2 |", got)

    def test_hindi_letters_go_the_way_of_the_app(self):
        got = fleurs_count.in_urdu_letters(["नमस्ते", "سلام"])
        self.assertEqual(got[1], "سلام")
        self.assertFalse(fleurs_count.HINDI.search(got[0]))
        self.assertEqual(fleurs_count.in_urdu_letters(["سلام"]), ["سلام"])


class Sound(unittest.TestCase):
    def test_every_sentence_is_equally_loud_and_only_its_speech(self):
        quiet = np.zeros(16000)
        for loud in (0.01, 0.3):
            x = fleurs.as_loud(np.concatenate([quiet, fleurs.sound(wav(2, loud)), quiet]))
            self.assertAlmostEqual(active_power(x) ** 0.5, fleurs.LOUD, delta=20)
            self.assertAlmostEqual(len(x) / 16000, 2, delta=0.1)

    def test_another_kind_of_file_is_refused(self):
        for bad in (b"no sound", wav(1, how=1, bits=16), wav(1)[:40]):
            with self.assertRaises(ValueError):
                fleurs.sound(bad)


class Calls(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.tmp = tempfile.TemporaryDirectory()
        cls.addClassCleanup(cls.tmp.cleanup)
        place = Path(cls.tmp.name)
        link = tarfile.TarInfo("test/90001.wav")
        link.type, link.linkname = tarfile.SYMTYPE, "/etc/hosts"
        folder_of(place / "fleurs", "ur", range(1, 110), {7: "پارک کا رقبہ 19،500 کلومیٹر ہے", 8: "یہ جملہ نہیں چاہیے"}, [link])
        folder_of(place / "fleurs", "en", range(90, 260))
        folder_of(place / "fleurs", "ar", range(90, 150), {n: f"في عام {1900 + n} كان هناك كتاب" for n in range(120, 135)})
        cls.place, cls.about = place, {"leave": {"ur": {"8": "not wanted"}}, "names": {"ur": {"9": [["Book", "کتاب"]]}}}
        (place / "auto").mkdir()
        cls.calls = [c for kinds in (["ur", "ar"], ["en"], ["sides", "changes"]) for c in fleurs.auto(place / "fleurs", place / "auto", cls.about, ["test"], kinds, many=5, long_ms=40000)]

    def test_five_calls_of_each_kind_with_two_sides_on_one_clock(self):
        self.assertEqual(len(self.calls), 50)
        for a, b in zip(self.calls[::2], self.calls[1::2]):
            self.assertEqual((a["pair"], a["side"], b["side"], a["ms"]), (b["pair"], "me", "them", b["ms"]))
            all_ = sorted([*a["lines"], *b["lines"]], key=lambda l: l["start_ms"])
            self.assertTrue(all(x["end_ms"] < y["start_ms"] for x, y in zip(all_, all_[1:])), "nobody speaks while the other one does")
            self.assertEqual({p.name for p in (self.place / "auto").glob(f"{a['pair']}*")}, {f"{a['pair']}-{s}.{e}" for s in ("me", "them") for e in ("wav", "json")})
        self.assertEqual({c["pair"].split("-")[0]: sum(x["kind"] == c["kind"] and x["sound"] == "clean" for x in self.calls) for c in self.calls}, dict.fromkeys(fleurs.CALLS, 6))

    def test_the_sound_is_where_the_lines_say(self):
        c = next(c for c in self.calls if c["call"] == "sides-00-clean-me")
        x = load(self.place / "auto" / f"{c['call']}.wav")
        for l in c["lines"]:
            self.assertGreater(np.abs(x[l["start_ms"] * 16: l["end_ms"] * 16]).mean(), 500)
            self.assertEqual(np.abs(x[(l["end_ms"] + 10) * 16: (l["end_ms"] + 200) * 16]).max(), 0)
        self.assertEqual(json.loads((self.place / "auto" / f"{c['call']}.json").read_text(encoding="utf-8")), c)

    def test_a_sentence_is_said_once_and_its_twin_never_in_the_same_call(self):
        said = [l["id"] for c in self.calls for l in c["lines"]]
        self.assertEqual(len(said), len(set(said)))
        self.assertNotIn("F-ur-8", said)
        for pair in {c["pair"] for c in self.calls}:
            numbers = [l["id"].split("-")[2] for c in self.calls if c["pair"] == pair for l in c["lines"]]
            self.assertEqual(len(numbers), len(set(numbers)), pair)

    def test_one_side_is_always_a_woman_or_always_a_man(self):
        for c in self.calls:
            men = {l["lang"] == "en" and int(l["id"].split("-")[2]) % 2 == 1 for l in c["lines"]}
            self.assertEqual(len(men), 1, c["call"])
            self.assertEqual(men.pop(), (c["kind"], c["side"]) == ("en", "them") or c["kind"] == "sides" and c["talk"] == "en", c["call"])

    def test_arabic_numbers_are_spread_over_all_calls(self):
        for pair in (pairs := {c["pair"] for c in self.calls if c["kind"] == "ar"}):
            self.assertGreaterEqual(sum(len(l["facts"]) for c in self.calls if c["pair"] == pair for l in c["lines"]), 2, pair)
        self.assertEqual(len(pairs), 5)

    def test_the_languages_are_where_they_belong(self):
        langs = {c["call"]: [l["lang"] for l in c["lines"]] for c in self.calls}
        for call, all_ in langs.items():
            kind, n, _, side = call.split("-")
            if kind in ("ur", "ar", "en"):
                self.assertEqual(set(all_), {kind})
            elif kind == "sides":
                self.assertEqual(set(all_), {"en" if (int(n) < 3) == (side == "me") else "ur"})
            elif side == "them":
                self.assertEqual(set(all_), {"ur"})
            else:
                self.assertGreaterEqual(sum(a != b for a, b in zip(all_, all_[1:])), 3)
                self.assertEqual(all_[0], "en" if int(n) < 3 else "ur")
        for c in self.calls:
            self.assertEqual(c["talk"], "-".join(sorted({l["lang"] for l in c["lines"]}, reverse=True)))

    def test_every_second_change_comes_in_one_breath(self):
        for c in (c for c in self.calls if c["kind"] == "changes" and c["side"] == "me"):
            pauses = [b["start_ms"] - a["end_ms"] for a, b in zip(c["lines"], c["lines"][1:]) if a["lang"] != b["lang"]]
            for k, ms in enumerate(pauses):
                low, high = fleurs.BREATH_MS if k % 2 else fleurs.PAUSE_MS
                self.assertTrue(low <= ms <= high, (c["call"], k, ms))
            first = [l for l in c["lines"] if l["lang"] == c["lines"][0]["lang"]]
            change = next(l["start_ms"] for l in c["lines"] if l["lang"] != first[0]["lang"])
            self.assertGreaterEqual(change - c["lines"][0]["start_ms"], 20000)

    def test_the_sentences_for_tapes(self):
        (self.place / "spoken").mkdir()
        rows = fleurs.for_tapes(self.place / "fleurs", self.place / "spoken", "ur", ["test"], 20, self.about)
        self.assertEqual(len(rows), 20)
        by = {r["id"]: r for r in rows}
        self.assertEqual((by["F-ur-7"]["facts"], by["F-ur-7"]["words"]), ([["number", 19500, None]], ["19,500"]))          # a sentence with a fact is never left out
        self.assertEqual(by["F-ur-9"]["names"], [["Book", "کتاب"]])
        self.assertTrue(all((self.place / "spoken" / r["wav"]).exists() for r in rows))


if __name__ == "__main__":
    unittest.main()
