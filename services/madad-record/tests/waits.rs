//! How long a word waits in the record of a call: from the engine's answer that has it to the message that shows it. Invented
//! lines, spoken in virtual time to an engine that answers in several rhythms, in pieces of words, with and without saying the
//! same again when nothing changed; nobody knows yet how the real one does it. Two numbers are kept apart:
//!
//! - **known**: from the answer that says that the word is whole (another word follows, a sentence ends with it, or it came a
//!   second time). From here on every moment is our own.
//! - **all**: from the first answer with all of its letters. In between stands the wait for the other half of a word, on
//!   purpose: only whole words appear.

#[path = "support/random.rs"]
#[allow(dead_code, reason = "each test file uses its own part of it")]
mod random;

use madad_record::{Keeper, Now, Out, Settings};
use random::Random;
use serde_json::{Value, json};

const START: u64 = 5_000_000;
/// So much later than the sound the engine writes it, and so much later still its translation.
const ENGINE_MS: u64 = 350;
const TRANSLATES_MS: u64 = 250;
/// So long after a word nothing about it changes any more.
const FIRM_MS: u64 = 900;
const PAUSE_MS: u64 = 700;
/// Between two answers of the engine.
const RHYTHMS: [u64; 5] = [60, 100, 120, 200, 240];
const ROUNDS: u64 = 1;
/// For 95 of 100 words our own part of the wait stays under a tenth of a second.
const KNOWN_MS: u64 = 100;
/// The wait for the other half of a word is no longer than this, and nothing comes on top of it (`HALF_MS` in keeper/row.rs).
const ALL_MS: u64 = 200;
/// Contract, section 6: so many `line.words` of one side in any second.
const MOST: usize = 10;

/// A word, and when the engine can write each piece of it.
struct Word {
    pieces: Vec<(String, u64)>,
}

impl Word {
    fn new(random: &mut Random, text: &str, from: &mut u64, long: (u64, u64)) -> Self {
        let letters: Vec<char> = text.chars().collect();
        let size = random.from(2, 4) as usize;
        let ms = random.from(long.0, long.1);
        let pieces = (1..=letters.len().div_ceil(size)).map(|n| {
            *from += ms;
            (letters[..letters.len().min(n * size)].iter().collect(), *from)
        });
        Word { pieces: pieces.collect() }
    }

    fn whole(&self) -> &str {
        &self.pieces.last().unwrap().0
    }

    /// As much of it as the engine has heard.
    fn at(&self, heard: u64) -> Option<&str> {
        self.pieces.iter().rev().find(|(_, at)| *at <= heard).map(|(text, _)| text.as_str())
    }

    /// A sentence ends with it, and it is no number that may go on.
    fn is_closed(text: &str) -> bool {
        let mut letters = text.chars().rev();
        letters.next().is_some_and(|last| ".?!,;:،؛؟۔…".contains(last)) && letters.next().is_some_and(char::is_alphabetic)
    }
}

/// How a row of a line grew: the engine's words by answer, and the readers' text by message.
#[derive(Default)]
struct Row {
    answers: Vec<(u64, Vec<String>)>,
    shown: Vec<(u64, String)>,
}

#[derive(Default)]
struct Waits {
    known: Vec<u64>,
    all: Vec<u64>,
    /// Words of which a part was shown first. How often, the engine's way of answering decides; it stands in the table.
    halves: usize,
    /// The most messages in any second.
    most: usize,
}

impl Waits {
    fn count(&mut self, words: &[Word], row: &Row) {
        for (i, word) in words.iter().map(Word::whole).enumerate() {
            let has = |answer: &(u64, Vec<String>)| answer.1.get(i).is_some_and(|said| said == word);
            let Some(first) = row.answers.iter().position(has) else { continue };
            let known = row.answers.iter().enumerate().skip(first).find(|(n, answer)| *n > first || answer.1.len() > i + 1 || Word::is_closed(word)).map(|(_, answer)| answer.0);
            let reads = |text: &str| text.split(' ').nth(i).map(str::to_string);
            let shown = row.shown.iter().find(|(_, text)| reads(text).is_some_and(|said| said == word)).unwrap_or_else(|| panic!("{word} never came: {:?}", row.shown.last())).0;
            self.all.push(shown - row.answers[first].0);
            self.known.extend(known.map(|known| shown.saturating_sub(known)));
            self.halves += usize::from(row.shown.iter().filter_map(|(_, text)| reads(text)).any(|said| said != word));
        }
    }

    fn of(values: &mut [u64], percent: usize) -> u64 {
        values.sort_unstable();
        values[(values.len() * percent).div_ceil(100).max(1) - 1]
    }

    fn line(&mut self) -> (String, bool) {
        let [k50, k95] = [50, 95].map(|percent| Self::of(&mut self.known, percent));
        let [a50, a95] = [50, 95].map(|percent| Self::of(&mut self.all, percent));
        let line = format!("known {k50:3} {k95:3} | all {a50:3} {a95:3} | halves {:2} of 100 | {} a second | {} words", self.halves * 100 / self.all.len(), self.most, self.all.len());
        (line, k95 <= KNOWN_MS && a95 <= ALL_MS && self.most <= MOST)
    }
}

/// The lines of the invented calls in one language; `mixed`: two languages in every line, word by word.
fn lines(lang: &str) -> Vec<Vec<String>> {
    let table: Value = serde_json::from_str(include_str!("../data/story_lines.json")).unwrap();
    let of = |lang: &str| -> Vec<Vec<String>> {
        let rows = table["lines"].as_array().unwrap().iter().filter(|row| row["lang"] == lang);
        rows.map(|row| row["heard"].as_str().unwrap().split_whitespace().map(str::to_string).collect()).collect()
    };
    if lang != "mixed" {
        return of(lang);
    }
    of("ur").into_iter().zip(of("en")).map(|(ur, en)| ur.chunks(2).zip(en.chunks(2)).flat_map(|(ur, en)| [ur, en].concat()).collect()).collect()
}

#[derive(Clone, Copy)]
struct Engine {
    every_ms: u64,
    /// It says the same again when nothing changed.
    repeats: bool,
    /// It writes a word only when it has all of it.
    whole_words: bool,
}

/// One side speaks all lines of a language: the waits of its words, and of the words of the live translation.
fn call(lang: &str, to: &str, engine: Engine, seed: u64) -> (Waits, Waits) {
    let mut random = Random::new(seed);
    let state = json!({"contract": "1.3.0", "state": "live", "captions": "on", "checks": "on", "wall": "2026-12-22T11:00:00+03:00", "level": "needed", "sides": {"me": {"lang": to}, "them": {"lang": lang}}});
    let (mut keeper, _) = Keeper::new("c_1", Now { steady_ms: START, rec_ms: 0 }, serde_json::from_value(state).unwrap(), Settings { hear_all_of_me: false });
    let (mut spoken, mut live) = (Waits::default(), Waits::default());
    let mut sent = Vec::new();
    let mut now = 500;
    for (n, (texts, others)) in lines(lang).iter().zip(lines(to).iter().cycle()).enumerate() {
        let start = now;
        let mut from = start;
        let mut words: Vec<Word> = texts.iter().map(|text| {
            from += *random.one_of(&[0, 0, 0, 20, 60, 150]);
            Word::new(&mut random, text, &mut from, (60, 130))
        }).collect();
        // Another line stands for the translation: how it reads does not matter here.
        let mut translated: Vec<Word> = (0..texts.len()).map(|i| {
            let mut from = words[i].pieces.last().unwrap().1 + TRANSLATES_MS;
            Word::new(&mut random, &others[i % others.len()], &mut from, (0, 40))
        }).collect();
        if engine.whole_words {
            for word in words.iter_mut().chain(&mut translated) {
                word.pieces.drain(..word.pieces.len() - 1);
            }
        }
        let last = words.iter().chain(&translated).map(|word| word.pieces.last().unwrap().1).max().unwrap();
        let mut rows = [Row::default(), Row::default()];
        let mut before = json!(null);
        let is_over = last + ENGINE_MS + PAUSE_MS;
        let mut give = |keeper: &mut Keeper, at: u64, input: Option<Value>, rows: &mut [Row; 2]| {
            let mut hand = |at: u64, outs: Vec<Out>| {
                for out in outs {
                    let Out::Send(message) = out else { continue };
                    let message: Value = serde_json::from_str(&message.json).unwrap();
                    let line = &message["data"]["line"];
                    if line["id"] != format!("them-{}", n + 1) {
                        continue;
                    }
                    sent.extend((message["type"] == "line.words").then_some(at));
                    for (row, text) in rows.iter_mut().zip([&line["shown"]["text"], &line["translation"]["text"]]) {
                        row.shown.push((at, text.as_str().unwrap_or_default().to_string()));
                    }
                }
            };
            while let Some(due) = keeper.next_ms().filter(|due| *due <= START + at) {
                hand(due - START, keeper.tick(Now { steady_ms: due, rec_ms: due - START }));
            }
            if let Some(input) = input {
                hand(at, keeper.take(Now { steady_ms: START + at, rec_ms: at }, serde_json::from_value(input).unwrap()));
            }
        };
        while now < is_over {
            now += engine.every_ms;
            let at = now + random.from(0, 15);
            let heard = at.saturating_sub(ENGINE_MS);
            let said = |words: &[Word]| -> Vec<String> { words.iter().map_while(|word| word.at(heard).map(str::to_string)).collect() };
            let firm = |words: &[Word], count: usize| words.iter().take(count.saturating_sub(1)).take_while(|word| word.pieces.last().unwrap().1 + FIRM_MS <= heard).count();
            let (own, other) = (said(&words), said(&translated));
            let [fixed, firm_other] = [firm(&words, own.len()), firm(&translated, other.len())];
            let words = json!({"side": "them", "ear_line": n + 1, "start_ms": start, "fixed": own[..fixed], "moving": own[fixed..], "lang": if lang == "mixed" { "ur" } else { lang },
                "translation": {"fixed": other[..firm_other], "moving": other[firm_other..]}});
            if own.is_empty() || (words == before && !engine.repeats) {
                continue;
            }
            before = words.clone();
            for (row, said) in rows.iter_mut().zip([own, other]) {
                row.answers.push((at, said));
            }
            give(&mut keeper, at, Some(json!({"in": "words", "data": words})), &mut rows);
        }
        now = is_over + 20;
        let whole = |words: &[Word]| words.iter().map(Word::whole).collect::<Vec<_>>().join(" ");
        let end = json!({"side": "them", "ear_line": n + 1, "start_ms": start, "end_ms": last, "text": whole(&words), "translation": whole(&translated)});
        give(&mut keeper, now, Some(json!({"in": "end", "data": end})), &mut rows);
        spoken.count(&words, &rows[0]);
        live.count(&translated, &rows[1]);
        now += 50;
    }
    let most = sent.iter().enumerate().map(|(i, from)| sent[i..].iter().take_while(|at| **at < from + 1000).count()).max().unwrap();
    (spoken.most, live.most) = (most, most);
    (spoken, live)
}

/// The table of one language, in the rhythms and ways of the engine.
fn table(lang: &str, to: &str) {
    let (mut table, mut slow) = (String::new(), 0);
    for every_ms in RHYTHMS {
        for (name, repeats, whole_words) in [("pieces", false, false), ("pieces, repeats", true, false), ("whole words", false, true)] {
            let (mut spoken, mut live) = (Waits::default(), Waits::default());
            for seed in 1..=ROUNDS {
                let (one, two) = call(lang, to, Engine { every_ms, repeats, whole_words }, seed);
                for (all, one) in [(&mut spoken, one), (&mut live, two)] {
                    all.known.extend(one.known);
                    all.all.extend(one.all);
                    all.halves += one.halves;
                    all.most = all.most.max(one.most);
                }
            }
            assert!(!whole_words || spoken.halves == 0, "{lang}: a half word of an engine that writes none");
            for (name, waits) in [(format!("{lang:5} {every_ms:3} {name:15}"), &mut spoken), (format!("{:25}", "      live translation"), &mut live)] {
                let (line, holds) = waits.line();
                slow += usize::from(!holds);
                table += &format!("{name} | {line}{}\n", if holds { "" } else { "   <- too long" });
            }
        }
    }
    println!("{table}");
    assert_eq!(slow, 0, "more than {KNOWN_MS} ms, {ALL_MS} ms or {MOST} a second:\n{table}");
}

#[test]
fn how_long_an_english_word_waits() {
    table("en", "ar");
}

#[test]
fn how_long_an_arabic_word_waits() {
    table("ar", "en");
}

#[test]
fn how_long_an_urdu_word_waits() {
    table("ur", "en");
}

#[test]
fn how_long_a_word_waits_when_two_languages_are_mixed() {
    table("mixed", "ar");
}
