//! `--smoke-test --call-window --stands <seconds> --words <lines>`: how long a word needs from ear 1 to the screen, in the
//! real window, on this computer. Both sides of the made-up call speak numbered words for as long as the window stands,
//! with `lines` finished lines before them, and for each word three times are kept: when it was handed over, when the
//! message with it left the record, and when the page had painted it.
//!
//! Every word is handed over as one that is whole. The wait for the other half of a word is no matter of the window;
//! services/madad-record/tests/waits.rs measures it.

use std::collections::BTreeMap;
use std::sync::{Arc, Mutex, MutexGuard};
use std::time::{Duration, Instant, SystemTime, UNIX_EPOCH};

use madad_record::input::{End, Input, Live, Words};
use madad_record::output::Message;
use madad_record::record::Side;
use serde_json::{Value, json};

use super::stands;
use crate::overlay::call;
use crate::madad::door::Reader;

/// From a word's hand-over to the screen, for 95 of 100. With the 50 ms that a piece of sound is long our own part of the
/// way from the mouth to the screen stays at a tenth of a second.
pub const LIMIT_MS: u64 = 50;
/// Six words a second, both sides at the same time: nobody talks faster for long.
const WORD_EVERY: Duration = Duration::from_millis(333);
/// The other side's word comes so soon behind ours.
const BEHIND: Duration = Duration::from_millis(40);
const WORDS_IN_A_LINE: usize = 12;
/// So long the last words may take.
const LAST: Duration = Duration::from_millis(1500);
const LANGUAGES: [&str; 4] = ["en", "ar", "ur", "mixed"];

/// A numbered word is its script's first letter and the number, a letter for each digit.
const SCRIPTS: [(char, &str); 2] = [('z', "bcdfghjklm"), ('ض', "بتثجحخدذرز")];
const DIGITS: u32 = 5;

/// Word number `n` in the letters of a script (pure).
pub fn word(n: u32, script: usize) -> String {
    let (first, letters) = SCRIPTS[script];
    let digits = (0..DIGITS).rev().map(|place| (n / 10_u32.pow(place) % 10) as usize);
    std::iter::once(first).chain(digits.filter_map(|digit| letters.chars().nth(digit))).collect()
}

/// The numbers of the words in a text (pure).
pub fn numbers(text: &str) -> Vec<u32> {
    let mut found = Vec::new();
    let mut from = text;
    while let Some((at, letters)) = SCRIPTS.iter().filter_map(|(first, letters)| Some((from.find(*first)? + first.len_utf8(), letters))).min_by_key(|(at, _)| *at) {
        from = &from[at..];
        let digits: Option<Vec<usize>> = from.chars().take(DIGITS as usize).map(|letter| letters.chars().position(|digit| digit == letter)).collect();
        if let Some(digits) = digits.filter(|digits| digits.len() == DIGITS as usize) {
            found.push(digits.iter().fold(0, |n, digit| n * 10 + *digit as u32));
        }
    }
    found
}

/// The page keeps the time of the frame that shows a word for the first time. The window paints only within a frame, and a
/// message from there comes right behind that frame.
const WATCH: &str = r#"(() => {
  const letters = { "z": "bcdfghjklm", "ض": "بتثجحخدذرز" };
  const [seen, fresh, waiting, painted] = [new Set(), [], [], new MessageChannel()];
  painted.port1.onmessage = () => { const at = performance.timeOrigin + performance.now(); for (const n of waiting.shift()) fresh.push([n, at]); };
  const look = (changes) => {
    const lines = new Set();
    for (const { target, addedNodes } of changes) {
      const line = (target.nodeType === 1 ? target : target.parentElement)?.closest(".mdw-line");
      if (line) lines.add(line);
      else for (const node of addedNodes) if (node.nodeType === 1) for (const one of node.matches(".mdw-line") ? [node] : node.querySelectorAll(".mdw-line")) lines.add(one);
    }
    const now = [];
    for (const line of lines) for (const [, first, five] of line.textContent.matchAll(/([zض])([bcdfghjklmبتثجحخدذرز]{5})/g)) {
      const n = Number([...five].map((letter) => letters[first].indexOf(letter)).join(""));
      if (!seen.has(n)) { seen.add(n); now.push(n); }
    }
    if (now.length) { waiting.push(now); painted.port2.postMessage(0); }
  };
  new MutationObserver(look).observe(document.body, { subtree: true, childList: true, characterData: true });
  window.smokeWords = () => JSON.stringify(fresh.splice(0));
})(); "[]""#;
const PAINTED: &str = "window.smokeWords()";

fn now_ms() -> f64 {
    SystemTime::now().duration_since(UNIX_EPOCH).unwrap_or_default().as_secs_f64() * 1000.0
}

fn lock<T>(of: &Mutex<T>) -> MutexGuard<'_, T> {
    of.lock().unwrap_or_else(|p| p.into_inner())
}

/// What left the record, as a window hears it.
#[derive(Default)]
struct Sent {
    words: Mutex<BTreeMap<u32, f64>>,
    finished: Mutex<u64>,
}

struct Listens(Arc<Sent>);

impl Reader for Listens {
    fn is_there(&self) -> bool {
        true
    }

    fn give(&self, message: &Message) -> bool {
        let at = now_ms();
        if message.kind == "line.final" {
            *lock(&self.0.finished) += 1;
        }
        if message.kind.starts_with("line.") {
            let mut words = lock(&self.0.words);
            for n in numbers(&message.json) {
                words.entry(n).or_insert(at);
            }
        }
        true
    }
}

/// One word on its way.
#[derive(Clone, Copy, Debug, PartialEq)]
struct Way {
    language: usize,
    /// A word of the live translation, and not of what was said.
    is_live: bool,
    given: f64,
}

/// A line that is being spoken.
struct Speaks {
    side: Side,
    ear_line: u64,
    start_ms: u64,
    language: usize,
    words: Vec<String>,
    live: Vec<String>,
}

impl Speaks {
    /// The language of the line for the record; two in one line count as the one it began with.
    fn lang(&self) -> Option<String> {
        Some(["en", "ar", "ur", "ur"][self.language].to_owned())
    }

    /// The script of its next word. The live translation stands in the other one.
    fn script(&self) -> usize {
        match self.language {
            0 => 0,
            3 => self.words.len() % 2,
            _ => 1,
        }
    }

    fn spoken(&self) -> Input {
        let live = Live { fixed: self.live.clone(), moving: Vec::new() };
        Input::Words(Words { side: self.side, ear_line: self.ear_line, start_ms: self.start_ms, until_ms: None, fixed: self.words.clone(), moving: Vec::new(), lang: self.lang(), dialect: None, speaker: None, translation: Some(live), ear1: None })
    }

    fn end(&self, end_ms: u64) -> Input {
        Input::End(End {
            side: self.side,
            ear_line: self.ear_line,
            start_ms: self.start_ms,
            end_ms,
            text: self.words.join(" "),
            words: Vec::new(),
            conf: None,
            lang: self.lang(),
            dialect: None,
            speaker: None,
            echo: false,
            cut: false,
            sound: None,
            translation: Some(self.live.join(" ")),
            ear1: None,
        })
    }
}

/// The value that `percent` of 100 do not pass (nearest rank); 0 for none (pure).
fn of_100(values: &[f64], percent: usize) -> u64 {
    let mut sorted = values.to_vec();
    sorted.sort_by(f64::total_cmp);
    sorted.get((sorted.len() * percent).div_ceil(100).max(1) - 1).map_or(0, |ms| ms.round().max(0.0) as u64)
}

/// The table: each language and each of its two rows, and everything together (pure). A mistake says which words never came.
fn table(given: &BTreeMap<u32, Way>, sent: &BTreeMap<u32, f64>, painted: &BTreeMap<u32, f64>) -> Result<Value, String> {
    let row = |has: &dyn Fn(&Way) -> bool| {
        let ways: Vec<[f64; 3]> = given.iter().filter(|(_, way)| has(way)).filter_map(|(n, way)| {
            let (sent, painted) = (sent.get(n)?, painted.get(n)?);
            Some([sent - way.given, painted - sent, painted - way.given])
        }).collect();
        let step = |k: usize| {
            let values: Vec<f64> = ways.iter().map(|way| way[k]).collect();
            json!([of_100(&values, 50), of_100(&values, 95)])
        };
        json!({ "words": ways.len(), "record": step(0), "window": step(1), "all": step(2) })
    };
    // Where both sides speak the reader's language there is no translation, and so no message with its words.
    let lost = |(n, way): &(&u32, &Way)| if way.is_live { sent.contains_key(n) && !painted.contains_key(n) } else { !painted.contains_key(n) };
    let never = given.iter().filter(lost).count();
    if never > 0 {
        return Err(format!("{never} of {} words never came to the screen", given.len()));
    }
    let mut all = json!({ "everything": row(&|_| true) });
    for (k, name) in LANGUAGES.iter().enumerate() {
        all[name] = row(&|way| way.language == k && !way.is_live);
        all[format!("{name}, translation")] = row(&|way| way.language == k && way.is_live);
    }
    Ok(all)
}

/// `lines` finished lines of the made-up call, one directly behind the other, as fast as the record takes them.
fn lines_before(sent: &Sent, lines: u64, slow: u32, tell: &dyn Fn(bool)) -> Result<(), String> {
    for n in 0..lines {
        let (spoken, end) = stands::line_at(n, n);
        stands::put(spoken);
        stands::put(end);
        let from = Instant::now();
        while n >= *lock(&sent.finished) + 100 {
            if from.elapsed() > Duration::from_secs(20) * slow {
                return Err(format!("the record has {} of {n} lines", lock(&sent.finished)));
            }
            tell(true);
            std::thread::sleep(Duration::from_millis(5));
        }
    }
    Ok(())
}

/// The same for a test that measures no words ([`stands::keep_standing`]).
pub fn stand_before(lines: u64, slow: u32, tell: &dyn Fn(bool)) -> Result<(), String> {
    let sent = Arc::new(Sent::default());
    crate::madad::made_up_reader("smoke-before", Box::new(Listens(sent.clone())));
    lines_before(&sent, lines, slow, tell)
}

/// Speaks for `long`, with `lines` finished lines before it, and says the table, one line of JSON behind "words ".
pub fn measure(app: &tauri::AppHandle, lines: u64, long: Duration, slow: u32, tell: &dyn Fn(bool)) -> Result<(), String> {
    stands::page_comes_and_goes(app, slow)?;
    let sent = Arc::new(Sent::default());
    crate::madad::made_up_reader("smoke-words", Box::new(Listens(sent.clone())));
    lines_before(&sent, lines, slow, tell)?;
    if stands::page_answers(app, WATCH) == Value::Null {
        return Err("the page does not answer".into());
    }
    let mut painted = BTreeMap::new();
    let mut given = BTreeMap::new();
    let mut speaks: [Option<Speaks>; 2] = [None, None];
    let (mut ear_line, mut number, mut told) = (lines, 0, Instant::now());
    let begin = Instant::now();
    // Every word has a number of its own: four in each turn.
    let turns = ((long.as_millis() / WORD_EVERY.as_millis()) as u32).min(10_u32.pow(DIGITS) / 4);
    for turn in 0..turns {
        for (k, side) in [Side::Me, Side::Them].into_iter().enumerate() {
            let due = WORD_EVERY * turn + BEHIND * k as u32;
            std::thread::sleep(due.saturating_sub(begin.elapsed()));
            let at_ms = stands::elapsed_ms();
            let line = speaks[k].get_or_insert_with(|| {
                ear_line += 1;
                Speaks { side, ear_line, start_ms: at_ms, language: (ear_line % 4) as usize, words: Vec::new(), live: Vec::new() }
            });
            let script = line.script();
            line.words.push(word(number, script));
            line.live.push(word(number + 1, 1 - script));
            let at = now_ms();
            stands::put(line.spoken());
            for (n, is_live) in [(number, false), (number + 1, true)] {
                given.insert(n, Way { language: line.language, is_live, given: at });
            }
            number += 2;
            if line.words.len() == WORDS_IN_A_LINE {
                // The next word of this side begins a line of its own.
                std::thread::sleep(Duration::from_millis(5));
                stands::put(line.end(stands::elapsed_ms()));
                speaks[k] = None;
            }
        }
        if told.elapsed() >= Duration::from_secs(1) {
            tell(true);
            take(app, &mut painted);
            told = Instant::now();
        }
    }
    std::thread::sleep(LAST * slow);
    take(app, &mut painted);
    let all = table(&given, &lock(&sent.words), &painted).inspect_err(|_| {
        super::say(&format!("the page says of itself {}", stands::page_itself(app)));
        super::say(&format!("the window stands {}", call::how_it_stands(app)));
    })?;
    super::say(&format!("words {}", json!({ "lines_before": lines, "limit": LIMIT_MS, "ms_50_and_95_of_100": all })));
    let whole = all["everything"]["all"][1].as_u64().unwrap_or(u64::MAX);
    if whole > LIMIT_MS * u64::from(slow) { Err(format!("a word needs {whole} ms from ear 1 to the screen for 95 of 100, {LIMIT_MS} are allowed")) } else { Ok(()) }
}

/// Fetches what the page has painted since the last time.
fn take(app: &tauri::AppHandle, painted: &mut BTreeMap<u32, f64>) {
    for one in stands::page_answers(app, PAINTED).as_array().into_iter().flatten() {
        if let (Some(n), Some(at)) = (one[0].as_u64(), one[1].as_f64()) {
            painted.insert(n as u32, at);
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_word_has_its_number_in_both_scripts_and_is_found_in_a_text() {
        assert_eq!((word(0, 0), word(12_345, 0)), ("zbbbbb".into(), "zcdfgh".into()));
        for n in [0, 7, 99, 4_082, 99_999] {
            assert_eq!([word(n, 0), word(n, 1)].map(|word| numbers(&word)), [vec![n], vec![n]]);
        }
        assert_eq!(numbers(&format!("{{\"text\":\"{} {}. {}\"}}", word(5, 0), word(6, 1), word(7, 0))), [5, 6, 7]);
        assert_eq!(numbers("a zoo, the lazy zebra, ضبط الوقت"), Vec::<u32>::new());
        // The page reads the same letters.
        for (first, letters) in SCRIPTS {
            assert!(WATCH.contains(&format!("\"{first}\": \"{letters}\"")), "{letters}");
        }
        assert!(WATCH.contains(&format!("]{{{DIGITS}}})")));
    }

    #[test]
    fn a_line_grows_word_by_word_and_two_languages_take_turns() {
        let mut line = Speaks { side: Side::Them, ear_line: 1, start_ms: 0, language: 3, words: Vec::new(), live: Vec::new() };
        for n in 0..4 {
            let script = line.script();
            line.words.push(word(n, script));
        }
        assert_eq!(line.words, [word(0, 0), word(1, 1), word(2, 0), word(3, 1)]);
        let (Input::Words(spoken), Input::End(end)) = (line.spoken(), line.end(9)) else { panic!("a line is words and an end") };
        assert_eq!((spoken.fixed.join(" "), spoken.moving.len()), (end.text, 0));
    }

    #[test]
    fn the_table_has_each_step_and_says_when_a_word_never_came() {
        let way = |language, is_live| Way { language, is_live, given: 100.0 };
        let given = BTreeMap::from([(0, way(0, false)), (1, way(0, true)), (2, way(1, false)), (3, way(1, true))]);
        let sent = BTreeMap::from([(0, 101.0), (2, 103.0), (3, 103.0)]);
        let mut painted = BTreeMap::from([(0, 111.0), (2, 133.0), (3, 133.0)]);
        let all = table(&given, &sent, &painted).unwrap();
        assert_eq!(all["en"], json!({ "words": 1, "record": [1, 1], "window": [10, 10], "all": [11, 11] }));
        assert_eq!(all["en, translation"]["words"], 0, "nobody had to translate it");
        assert_eq!(all["everything"], json!({ "words": 3, "record": [3, 3], "window": [30, 30], "all": [33, 33] }));
        painted.remove(&3);
        assert_eq!(table(&given, &sent, &painted), Err("1 of 4 words never came to the screen".into()));
    }

    #[test]
    fn the_95th_of_a_hundred_is_the_nearest_one() {
        let values: Vec<f64> = (1..=100).map(f64::from).collect();
        assert_eq!([of_100(&values, 50), of_100(&values, 95), of_100(&[], 95), of_100(&[7.4], 50)], [50, 95, 0, 7]);
    }
}
