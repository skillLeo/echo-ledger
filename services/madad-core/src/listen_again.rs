//! The "listen again" loop for one doubt: a price, a date, a name, a yes or no, or any other
//! word.
//!
//! 1. One engine = one vote. If the same engine listens again, its new answer replaces its old one.
//! 2. A fact is clear when at least two different engines hear the same thing AND it leads: by 1 vote normally, by 2
//!    votes when the two readings sound alike (7 and 9, 15 and 50).
//! 3. At most 3 more listens and at most 6 seconds, each one different: ear 2 again with a longer clip, another engine
//!    family that is strong in this language, then a judge. Tries 1 and 2 start together; the judge only when needed.
//! 4. Clear: the red line goes away. If ear 1 was wrong, the word changes once, and never again.
//! 5. Not clear: both readings and one short question. Never guess.
//! 6. The price or date in the person's file is not a vote.
//! 7. Until the fact is clear, no translated voice, warning or suggestion may use it (`release`).
//! 8. A question closes by itself when the other person says one of the two readings again ([`Doubt::next_line`]) or
//!    the user taps the right one ([`Doubt::user_taps`]).
//! 9. Quiet check: both ears agree but ear 1 was not sure. One more engine listens and the user sees nothing, unless
//!    it hears something else.
//! 10. An ordinary word is checked the same way, but nobody sees it unless it is still open at the end ("Not heard
//!     clearly", no question). With `show_words` the red line comes at once, as for a price.
//! 11. Only here and not in Python, because the rules above count values and see no words: a number that somebody said with a half or a
//!     quarter word ([`said_with_a_part`]: sawa, derh, dhai, saarhe, paune, "and a half", "less a quarter") may be confirmed by votes and is
//!     never changed by them. And "subah" directly before a round number hides a "sawa" ([`or_a_quarter_more`]): that one is never clear.
//!     Who runs the loop asks both questions.
//!
//! An event machine with no network and no clock: it gets events and returns [`Action`]s, so the same cases
//! (`data/listen_again.json`) run against the Python reference, this crate and the phone. A vote is an `Option<Value>`;
//! `None` is a vote for "not there". Votes keep Python's dict order (a new vote from the same engine keeps its place),
//! [`Doubt::count`] keeps the order of first appearance with Python's equality (9000 and 9000.0 are one value), and the
//! sorts are stable, as in Python.
//!
//! Where Python would crash or never return, this port does the safe thing instead:
//! - a language that is not in [`SECOND_FAMILY`] (Python: `KeyError` when the doubt is made) has no second engine
//!   family: the plan is ear 2 with a longer clip (unless quiet) and the judge;
//! - [`Doubt::next_try`] with nothing left in the plan (Python: `IndexError`; only reachable by calling `start` again)
//!   starts nothing and returns no action;
//! - [`Doubt::winner`] with no votes at all (Python: `IndexError`; only when `votes` was emptied by hand) is `None`;
//! - [`play`] hears answers that arrive at the same step in Python's tuple order (time, engine, value, worked); where
//!   Python cannot compare two values (None, a number and a word: `TypeError`), the order is None, numbers, words.
//!   With `step_ms <= 0` Python loops for ever once nothing is left to hear; `play` then returns what was seen.
//!
//! Times are `i64` milliseconds. `now - born` saturates at the ends of `i64` (Python's ints have none), so comparisons
//! with [`LIMIT_MS`] stay exact. A NaN vote is outside the port: Python groups NaN votes by object identity.

use std::cmp::{Ordering, Reverse};
use std::collections::{BTreeSet, HashMap, HashSet};
use std::sync::OnceLock;

use crate::compare::{nearly, two_ears};
use crate::data::{number_words, strings};
use crate::difflib::SequenceMatcher;
use crate::key_facts::{Fact, Line, Mark, book, guess_lang, language, line, read, wrong_script};
use crate::text::{Token, fold, is_mark, slice, tokens};
use crate::value::{Value, num_str, py_mod};

/// At most this many more listens.
pub const MAX_TRIES: u32 = 3;

/// At most this many milliseconds from the doubt to the end of the loop.
pub const LIMIT_MS: i64 = 6000;

/// Second opinions per language, best guess first. Only engines that answer a short clip in one call are here; the
/// test bench decides the real order.
pub const SECOND_FAMILY: &[(&str, &[&str])] = &[
    ("ar", &["sada", "munsit", "scribe_v3"]),
    ("ar-mixed", &["munsit", "scribe_v3", "sada"]), // Arabic with English words inside
    ("ur", &["gpt_transcribe", "scribe_v3", "groq_whisper"]),
    ("ur-Latn", &["gpt_transcribe", "scribe_v3", "groq_whisper"]),
    ("en", &["gpt_transcribe", "scribe_v3", "groq_whisper"]),
];

/// The engines of [`SECOND_FAMILY`] for a language, `None` for a language that is not in it.
pub fn second_family(lang: &str) -> Option<&'static [&'static str]> {
    SECOND_FAMILY.iter().find(|(l, _)| *l == lang).map(|(_, family)| *family)
}

/// What the loop asks the app to do (Python's `Action`). `what` is Python's `do`, `data` holds its dict.
#[derive(Clone, Debug, PartialEq)]
pub struct Action {
    /// show_red, start_try, change_word, clear, ask, release or log.
    pub what: &'static str,
    pub data: Data,
}

impl Action {
    fn new(data: Data) -> Self {
        Action { what: data.what(), data }
    }

    /// Python's `Action.do`: show_red, start_try, change_word, clear, ask, release or log.
    pub fn what(&self) -> &'static str {
        self.what
    }
}

/// The data of an [`Action`]: the keys of Python's dict, in Python's order.
#[derive(Clone, Debug, PartialEq)]
pub enum Data {
    /// `show_red`: the red line under the word.
    ShowRed { line: String },
    /// `start_try`: listen again. `try_no` is Python's `try`; `choices` (the two readings) is set for the judge only.
    StartTry { line: String, try_no: u32, engine: String, clip: &'static str, choices: Option<Vec<Option<Value>>> },
    /// `change_word`: the caption's word changes, once.
    ChangeWord { line: String, from: Option<Value>, to: Option<Value> },
    /// `clear`: the fact is clear and the red line goes away.
    Clear { line: String, value: Option<Value> },
    /// `ask`: both readings and one short question.
    Ask { line: String, readings: Vec<Option<Value>> },
    /// `release`: the voice, warnings and suggestions may use the fact now.
    Release { line: String },
    /// `log`, for the Accuracy Lab: per engine whether it heard the shown value (`None` unless the state is clear).
    /// `settled_by` is the key Python's `settled_by()` adds last ("their answer", "the user"); `None` = no such key.
    Log { lang: String, state: &'static str, tries: u32, ms: i64, votes: Vec<(String, Option<bool>)>, settled_by: Option<String> },
}

impl Data {
    /// The Python name of the action.
    pub fn what(&self) -> &'static str {
        match self {
            Data::ShowRed { .. } => "show_red",
            Data::StartTry { .. } => "start_try",
            Data::ChangeWord { .. } => "change_word",
            Data::Clear { .. } => "clear",
            Data::Ask { .. } => "ask",
            Data::Release { .. } => "release",
            Data::Log { .. } => "log",
        }
    }
}

/// One step of the plan (Python's `{"engine": ..., "clip": ...}`).
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Step {
    pub engine: String,
    /// "longer" (1.5 s more on both sides) or "normal".
    pub clip: &'static str,
}

/// The keyword arguments of Python's `Doubt(...)`; all off by default.
#[derive(Clone, Debug, Default, PartialEq, Eq)]
pub struct Options {
    /// The two readings sound alike (7 and 9, 15 and 50): the winner must lead by 2.
    pub sounds_alike: bool,
    /// Ear 1 was not sure of the word: when both ears agree, one more engine listens quietly.
    pub not_sure: bool,
    /// Engines that may not be asked (down or too slow).
    pub off: Vec<String>,
    /// Not a key fact: never a question at the end.
    pub ordinary: bool,
    /// The setting doubt.words = show: an ordinary word gets its red line at once.
    pub show_words: bool,
}

/// One doubtful fact (Python's `Doubt`). The fields are Python's attributes.
#[derive(Clone, Debug)]
pub struct Doubt {
    pub line: String,
    pub lang: String,
    pub born: i64,
    /// What the caption shows now.
    pub shown: Option<Value>,
    /// One vote per engine, in Python's dict order.
    pub votes: Vec<(String, Option<Value>)>,
    pub need_lead: usize,
    pub ordinary: bool,
    /// No red line until the loop has failed.
    pub silent: bool,
    pub quiet: bool,
    pub need_votes: usize,
    pub red: bool,
    /// checking, clear, ask or unsure.
    pub state: &'static str,
    pub tries: u32,
    pub waiting: BTreeSet<String>,
    pub ear2: String,
    pub plan: Vec<Step>,
}

/// Python's `votes[engine] = value`: a new engine goes last, a known one keeps its place.
fn put_vote(votes: &mut Vec<(String, Option<Value>)>, engine: &str, value: Option<Value>) {
    match votes.iter_mut().find(|(e, _)| e == engine) {
        Some(slot) => slot.1 = value,
        None => votes.push((engine.to_string(), value)),
    }
}

/// Python's dict key equality for votes: `None` is one key, numbers compare numerically, words exactly.
fn same_key(a: &Option<Value>, b: &Option<Value>) -> bool {
    a.as_ref().map(Value::key) == b.as_ref().map(Value::key)
}

impl Doubt {
    /// Python's `Doubt(line, lang, ear1, ear2, now, ...)`. `ear1` and `ear2` are (engine, value).
    pub fn new(line: &str, lang: &str, ear1: (&str, Option<Value>), ear2: (&str, Option<Value>), now: i64, options: Options) -> Self {
        let (engine1, value1) = ear1;
        let (engine2, value2) = ear2;
        let quiet = options.not_sure && value1 == value2;
        let mut votes = Vec::new();
        put_vote(&mut votes, engine1, value1.clone());
        put_vote(&mut votes, engine2, value2);
        let used = |e: &str| e == engine1 || e == engine2 || options.off.iter().any(|o| o == e);
        let second = second_family(lang).unwrap_or(&[]).iter().find(|e| !used(e));
        let mut plan = Vec::new();
        if !quiet {
            plan.push(Step { engine: engine2.to_string(), clip: "longer" });
        }
        if let Some(second) = second {
            plan.push(Step { engine: second.to_string(), clip: "normal" });
        }
        plan.push(Step { engine: "judge".to_string(), clip: "longer" });
        Doubt {
            line: line.to_string(),
            lang: lang.to_string(),
            born: now,
            shown: value1,
            votes,
            need_lead: if options.sounds_alike { 2 } else { 1 },
            ordinary: options.ordinary,
            silent: options.ordinary && !options.show_words,
            quiet,
            need_votes: if quiet { 3 } else { 2 },
            red: false,
            state: "checking",
            tries: 0,
            waiting: BTreeSet::new(),
            ear2: engine2.to_string(),
            plan,
        }
    }

    fn elapsed(&self, now: i64) -> i64 {
        now.saturating_sub(self.born)
    }

    // ------------------------------------------------------------ events

    /// The doubt starts: both ears agree (no red line at all), a quiet check, or the red line and tries 1 and 2.
    pub fn start(&mut self, now: i64) -> Vec<Action> {
        if let Some(value) = self.winner() {
            return self.finish(value, now); // both ears agree: no red line at all
        }
        if self.quiet {
            return self.next_try(now);
        }
        let mut out = if self.silent { Vec::new() } else { self.show_red() };
        out.extend(self.next_try(now));
        if self.plan.len() > 1 && self.plan[0].engine != "judge" {
            out.extend(self.next_try(now)); // tries 1 and 2 go together
        }
        out
    }

    /// An engine answered. `ok = false` means it failed or could not tell: no vote.
    pub fn heard(&mut self, engine: &str, value: Option<Value>, now: i64, ok: bool) -> Vec<Action> {
        if self.state != "checking" {
            return Vec::new(); // late answers never move a settled word
        }
        self.waiting.remove(engine);
        if ok {
            put_vote(&mut self.votes, engine, value);
        }
        if let Some(win) = self.winner() {
            return self.finish(win, now);
        }
        let mut out = if self.count().len() > 1 && !self.silent { self.show_red() } else { Vec::new() };
        if !self.waiting.is_empty() {
            return out;
        }
        if !self.plan.is_empty() && self.tries < MAX_TRIES && self.elapsed(now) < LIMIT_MS {
            out.extend(self.next_try(now));
            return out;
        }
        out.extend(self.give_up(now));
        out
    }

    /// The red line, once.
    pub fn show_red(&mut self) -> Vec<Action> {
        if self.red {
            return Vec::new();
        }
        self.red = true;
        vec![Action::new(Data::ShowRed { line: self.line.clone() })]
    }

    /// After the question was asked: the numbers both ears heard in the other person's next line
    /// (`key_facts::said_numbers`). Settles only when exactly one of the two readings is among them.
    pub fn next_line(&mut self, numbers: &[f64], now: i64) -> Vec<Action> {
        let hits: Vec<Option<Value>> = self
            .readings()
            .into_iter()
            .filter(|v| matches!(v, Some(Value::Num(x)) if numbers.iter().any(|n| n == x)))
            .collect();
        if self.state == "ask" && hits.len() == 1 {
            let hit = hits.into_iter().next().flatten();
            return self.settled_by("their answer", hit, now);
        }
        Vec::new()
    }

    /// The user tapped a reading (while checking, asking or unsure).
    pub fn user_taps(&mut self, value: Option<Value>, now: i64) -> Vec<Action> {
        if matches!(self.state, "ask" | "checking" | "unsure") {
            return self.settled_by("the user", value, now);
        }
        Vec::new()
    }

    /// Finish with `value` and write `settled_by` on the last action, the log.
    pub fn settled_by(&mut self, who: &str, value: Option<Value>, now: i64) -> Vec<Action> {
        let mut out = self.finish(value, now);
        if let Some(Action { data: Data::Log { settled_by, .. }, .. }) = out.last_mut() {
            *settled_by = Some(who.to_string());
        }
        out
    }

    /// The clock: give up when the loop is still checking at [`LIMIT_MS`].
    pub fn tick(&mut self, now: i64) -> Vec<Action> {
        if self.state == "checking" && self.elapsed(now) >= LIMIT_MS {
            return self.give_up(now);
        }
        Vec::new()
    }

    // ------------------------------------------------------------ rules

    /// Votes per value, in the order each value first appeared (the first vote's form is kept).
    pub fn count(&self) -> Vec<(Option<Value>, usize)> {
        let mut c: Vec<(Option<Value>, usize)> = Vec::new();
        for (_, v) in &self.votes {
            match c.iter_mut().find(|(k, _)| same_key(k, v)) {
                Some(slot) => slot.1 += 1,
                None => c.push((v.clone(), 1)),
            }
        }
        c
    }

    /// The counts, most votes first; a stable sort, like Python's `sorted`.
    fn ranked(&self) -> Vec<(Option<Value>, usize)> {
        let mut c = self.count();
        c.sort_by_key(|&(_, n)| Reverse(n));
        c
    }

    /// `Some(value)` when a value has won, else `None`; the value itself may be `None` ("not there").
    pub fn winner(&self) -> Option<Option<Value>> {
        let c = self.ranked();
        let (best, votes) = c.first()?;
        let rival = c.get(1).map_or(0, |&(_, n)| n);
        let lead = if rival > 0 { self.need_lead } else { 0 }; // nobody disagrees: two engines are enough
        (*votes >= self.need_votes && *votes >= rival + lead).then(|| best.clone())
    }

    /// Start the next step of the plan.
    pub fn next_try(&mut self, _now: i64) -> Vec<Action> {
        if self.plan.is_empty() {
            return Vec::new(); // Python: IndexError
        }
        let step = self.plan.remove(0);
        self.tries += 1;
        self.waiting.insert(step.engine.clone());
        let choices = (step.engine == "judge").then(|| self.readings());
        vec![Action::new(Data::StartTry { line: self.line.clone(), try_no: self.tries, engine: step.engine, clip: step.clip, choices })]
    }

    /// The two values with the most votes (ties in order of first appearance).
    pub fn readings(&self) -> Vec<Option<Value>> {
        self.ranked().into_iter().take(2).map(|(v, _)| v).collect()
    }

    /// The fact is clear: change the word if needed, clear, release, log.
    pub fn finish(&mut self, value: Option<Value>, now: i64) -> Vec<Action> {
        self.state = "clear";
        let mut out = Vec::new();
        if value != self.shown {
            out.push(Action::new(Data::ChangeWord { line: self.line.clone(), from: self.shown.clone(), to: value.clone() }));
        }
        self.shown = value.clone();
        out.push(Action::new(Data::Clear { line: self.line.clone(), value }));
        out.push(Action::new(Data::Release { line: self.line.clone() }));
        out.push(self.log(now));
        out
    }

    /// No more tries or no more time.
    pub fn give_up(&mut self, now: i64) -> Vec<Action> {
        if self.count().len() == 1 {
            // quiet check, the extra engine was down: nobody disagrees, so go on
            let shown = self.shown.clone();
            return self.finish(shown, now);
        }
        if self.ordinary {
            self.state = "unsure";
            let mut out = self.show_red();
            out.push(Action::new(Data::Release { line: self.line.clone() }));
            out.push(self.log(now));
            return out;
        }
        self.state = "ask";
        let ask = Action::new(Data::Ask { line: self.line.clone(), readings: self.readings() });
        vec![ask, self.log(now)]
    }

    /// For the Accuracy Lab: which engine was right, how often, how fast. No sound and no names inside.
    pub fn log(&self, now: i64) -> Action {
        let clear = self.state == "clear";
        let votes = self.votes.iter().map(|(e, v)| (e.clone(), clear.then(|| *v == self.shown))).collect();
        Action::new(Data::Log { lang: self.lang.clone(), state: self.state, tries: self.tries, ms: self.elapsed(now), votes, settled_by: None })
    }
}

// ---- a half and a quarter ----

/// The languages with lists of their own.
const LANGS: [&str; 4] = ["ar", "ur", "ur-Latn", "en"];
/// صبح, "morning". It sounds as سوا does, "a quarter more".
const MORNING: [&str; 5] = ["صبح", "subah", "subha", "subh", "sabah"];
/// A crore, a lakh, a thousand and a hundred: what سوا stands before when a number is written in digits.
const ROUND: [f64; 4] = [1e7, 1e5, 1e3, 1e2];

/// The words of a language that say a half or a quarter, and those that they are said of: hundred, ہزار, لاکھ, "million", with how much that is.
struct Parts {
    words: HashSet<String>,
    rounds: HashMap<String, f64>,
}

fn parts(lang: &str) -> Option<&'static Parts> {
    static ALL: OnceLock<Vec<(&str, Parts)>> = OnceLock::new();
    let all = ALL.get_or_init(|| LANGS.iter().map(|lang| (*lang, parts_of(lang))).collect());
    all.iter().find(|(one, _)| *one == lang).map(|(_, parts)| parts)
}

fn parts_of(lang: &str) -> Parts {
    let own = &number_words()["numbers"][lang];
    let keys = |name: &str, fits: &dyn Fn(f64) -> bool| -> Vec<String> {
        let table = own[name].as_object().into_iter().flatten();
        table.filter(|(_, v)| v.as_f64().is_some_and(fits)).map(|(word, _)| word.clone()).collect()
    };
    let is_part = |v: f64| py_mod(v, 1.0) != 0.0;
    let clock = &number_words()["when"]["clock_minutes"]["parts"];
    let words = [
        keys("prefix_part", &is_part),
        keys("part_after", &is_part),
        // ڈیڑھ and ڈھائی, also as engines write them
        keys("value", &is_part),
        keys("before_scale", &is_part),
        strings(&own["half"]),
        strings(&own["quarter"]),
        // the English words, also in other letters
        strings(&clock["half"]),
        strings(&clock["quarter"]),
    ];
    let mut rounds: HashMap<String, f64> = strings(&own["hundred"]).iter().map(|word| (fold(word, lang), 100.0)).collect();
    for table in ["scale", "scale_after"] {
        let table = own[table].as_object().into_iter().flatten();
        rounds.extend(table.filter_map(|(word, by)| Some((fold(word, lang), by.as_f64()?))));
    }
    if lang == "ur-Latn" {
        // "subah 3 million": in Latin letters people write the English word, and the list of Urdu has it in its own letters only. Not "thousand": in
        // "100 thousand" the quarter is one of a lakh.
        let english = number_words()["numbers"]["en"]["scale"].as_object().into_iter().flatten();
        rounds.extend(english.filter_map(|(word, by)| Some((fold(word, lang), by.as_f64().filter(|by| *by >= 1e6)?))));
    }
    Parts { words: words.iter().flatten().map(|word| fold(word, lang)).collect(), rounds }
}

/// Whether this is a number of hundreds or more that was said with a half or a quarter: سوا تین لاکھ, ڈیڑھ سو, ألف ونص, ثلاثة آلاف إلا ربع, "half a
/// million", and "2.5 million" or "1,000.5" as engines write it. The small word is quickly lost, and it is a lot of money: 250,000 or 100,000. Not a
/// time: "ساڑھے نو بجے" has its own rules. In Urdu 250,000 in digits is one as well: nobody has another word for it than ڈھائی لاکھ.
pub fn said_with_a_part(fact: &Fact, lang: &str) -> bool {
    let lang = language(lang);
    let (Some(value), Some(parts)) = (fact.value.num().filter(|_| is_counted(fact)), parts(lang)) else { return false };
    let words = tokens(&fact.text, lang);
    let is_round = |word: &str| parts.rounds.contains_key(word);
    // پونے سو is 75
    if value.abs() < 100.0 && !words.iter().any(|word| is_round(&word.word)) {
        return false;
    }
    let has_a_part = |round: f64| value > round && value < 100.0 * round && py_mod(value, round) != 0.0 && py_mod(value * 4.0, round) == 0.0;
    if lang.starts_with("ur") && ROUND.into_iter().find(|round| value >= *round).is_some_and(has_a_part) {
        return true;
    }
    let is_part = |word: &str| parts.words.contains(word) || word.strip_prefix('و').is_some_and(|word| parts.words.contains(word));
    // "2.5" before a million, and "1,000.5": nobody says the point
    let has_quarters = |word: &str| {
        let number = word.replace([',', '٬'], "").replace('٫', ".").parse::<f64>();
        number.is_ok_and(|number| py_mod(number, 1.0) != 0.0 && py_mod(number * 4.0, 1.0) == 0.0)
    };
    words.iter().enumerate().any(|(n, one)| {
        let is_before_round = || words.get(n + 1).is_some_and(|next| is_round(&next.word));
        is_part(&one.word) || has_quarters(&one.word) && (is_before_round() || value.floor() >= 100.0 && py_mod(value.floor(), 100.0) == 0.0)
    })
}

/// The numbers of a line that "subah" (morning) stands directly before, each with the other number it may be: صبح تین لاکھ is three lakh in the morning, or
/// سوا تین لاکھ, 325,000, and nobody can hear which. Not an hour ("subah nau baje"), not a number that has its half already, and not where another
/// word or a mark stands between them.
pub fn or_a_quarter_more(line: &str, lang: &str) -> Vec<(Fact, f64)> {
    let lang = language(lang);
    if !lang.starts_with("ur") {
        return Vec::new();
    }
    let words = tokens(line, lang);
    let is_morning = |word: &Token| MORNING.iter().any(|morning| fold(morning, lang) == word.word);
    // The word behind each morning, when nothing but a space stands between them.
    let behind: Vec<i64> = words
        .iter()
        .zip(words.iter().skip(1))
        .filter(|(word, next)| is_morning(word) && next.gap.chars().all(char::is_whitespace))
        .map(|(_, next)| next.start as i64)
        .collect();
    if behind.is_empty() {
        return Vec::new();
    }
    let more = |fact: &Fact| {
        let value = fact.value.num().filter(|_| is_counted(fact) && !said_with_a_part(fact, lang))?;
        let of_words = tokens(&fact.text, lang).iter().filter_map(|word| parts(lang)?.rounds.get(&word.word).copied()).collect::<Vec<_>>();
        // سوا تین ملین is a quarter of a million more. Nobody says it of two such words, دو ہزار پانچ سو.
        let round = match of_words[..] {
            [] => ROUND.into_iter().find(|round| value >= *round && py_mod(value, *round) == 0.0)?,
            [round] => round,
            _ => return None,
        };
        // Nor سوا سو ہزار: for a hundred thousand there is a bigger word
        (py_mod(value, round) == 0.0 && value < 100.0 * round).then_some(value + round / 4.0)
    };
    let of_a_morning = read(line, Some(lang)).into_iter().filter(|fact| behind.contains(&fact.start));
    of_a_morning.filter_map(|fact| Some((more(&fact)?, fact))).map(|(more, fact)| (fact, more)).collect()
}

/// What is counted, and no time, no day and no row of digits.
fn is_counted(fact: &Fact) -> bool {
    matches!(fact.kind.as_str(), "amount" | "number" | "percent" | "duration")
}

/// A pretend engine's answer for [`play`]: (delay in ms, value, worked).
pub type Answer = (i64, Option<Value>, bool);

/// An answer on its way to the doubt.
#[derive(Clone)]
struct Arrival {
    at: i64,
    engine: String,
    value: Option<Value>,
    ok: bool,
    id: u64,
}

/// Python's order of two values inside a tuple: equal values go on to the next field; None, numbers and words, which
/// Python cannot compare with each other, come in that order.
fn value_order(a: &Option<Value>, b: &Option<Value>) -> Ordering {
    if a == b {
        return Ordering::Equal;
    }
    match (a, b) {
        (Some(Value::Num(x)), Some(Value::Num(y))) => x.partial_cmp(y).unwrap_or_else(|| x.total_cmp(y)),
        (Some(Value::Str(x)), Some(Value::Str(y))) => x.cmp(y),
        _ => {
            let rank = |v: &Option<Value>| match v {
                None => 0,
                Some(Value::Num(_)) => 1,
                Some(Value::Str(_)) => 2,
            };
            rank(a).cmp(&rank(b))
        }
    }
}

/// Python's order of the inbox tuples `(time, engine, value, ok)`.
fn arrival_order(a: &Arrival, b: &Arrival) -> Ordering {
    a.at.cmp(&b.at).then_with(|| a.engine.cmp(&b.engine)).then_with(|| value_order(&a.value, &b.value)).then_with(|| a.ok.cmp(&b.ok))
}

/// The pretend engines and the clock of [`play`].
struct Bench<'a> {
    answers: &'a HashMap<String, Vec<Answer>>,
    t: i64,
    born: i64,
    inbox: Vec<Arrival>,
    seen: Vec<(i64, Action)>,
    used: HashMap<String, usize>,
    next_id: u64,
}

impl Bench<'_> {
    fn act(&mut self, actions: Vec<Action>) {
        for a in actions {
            let start = match &a.data {
                Data::StartTry { engine, .. } => Some(engine.clone()),
                _ => None,
            };
            self.seen.push((self.t.saturating_sub(self.born), a));
            if let Some(engine) = start {
                let used = self.used.get(&engine).copied().unwrap_or(0);
                let (delay, value, ok) = match self.answers.get(&engine) {
                    Some(list) if used < list.len() => list[used].clone(),
                    _ => (1_000_000_000, None, false),
                };
                self.used.insert(engine.clone(), used + 1);
                self.inbox.push(Arrival { at: self.t.saturating_add(delay), engine, value, ok, id: self.next_id });
                self.next_id += 1;
            }
        }
    }
}

/// Test helper (Python's `play`): plays a doubt with pretend engines. `answers[engine]` lists the engine's answers in
/// order of use; an engine with no answer left answers after 10^9 ms that it could not tell. Every `step_ms` (Python's
/// default is 50) the answers that have arrived are heard, then the clock ticks. Answers that come after the end are
/// heard too; they move nothing. Returns (ms since the doubt was born, action) for every action.
pub fn play(doubt: &mut Doubt, answers: &HashMap<String, Vec<Answer>>, step_ms: i64) -> Vec<(i64, Action)> {
    let mut bench = Bench {
        answers,
        t: doubt.born,
        born: doubt.born,
        inbox: Vec::new(),
        seen: Vec::new(),
        used: answers.keys().map(|e| (e.clone(), 0)).collect(),
        next_id: 0,
    };
    let first = doubt.start(bench.t);
    bench.act(first);
    while doubt.state == "checking" {
        let Some(t) = bench.t.checked_add(step_ms) else {
            return bench.seen; // past the end of the i64 clock
        };
        bench.t = t;
        let mut batch: Vec<Arrival> = bench.inbox.iter().filter(|x| x.at <= t).cloned().collect();
        batch.sort_by(arrival_order);
        let nothing_arrived = batch.is_empty();
        for item in batch {
            bench.inbox.retain(|x| x.id != item.id);
            let out = doubt.heard(&item.engine, item.value, t, item.ok);
            bench.act(out);
        }
        let out = doubt.tick(t);
        bench.act(out);
        if step_ms <= 0 && nothing_arrived {
            return bench.seen; // the clock never reaches the limit and nothing is left to hear: Python loops for ever
        }
    }
    let mut late = bench.inbox.clone();
    late.sort_by(arrival_order);
    for item in late {
        // answers that come after the end
        bench.t = bench.t.max(item.at);
        let out = doubt.heard(&item.engine, item.value, bench.t, item.ok);
        bench.act(out);
    }
    bench.seen
}

// ---------------------------------------------------------------- three ears, word by word

/// More words than any line has (as in [`crate::compare`]): an engine that says the same words again and again. Nothing is lined up.
const NO_LINE: usize = 1_000;

/// Below this share of ear 1's words an ear heard something else (noise, another person, the line beside this one). Then there are not
/// three ears for this line.
pub const SAME_LINE: f64 = 0.5;

/// Up to so many pairs, words that differ are weighed against each other to find the ones that look alike; above it they are taken in
/// their order.
const WEIGHED: usize = 2_500;

/// More letters than any word has. A text with such a word is no line, and nothing is lined up.
const NO_WORD: usize = 64;

/// More words than ear 1 loses at one place. What both others have there is a piece of another line, or something ear 1 did not hear at
/// all: none of it comes in.
const MOST_ADDED: usize = 2;

/// What three ears together say of one place of a line ([`word_by_word`]).
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Of3 {
    /// Ears 2 and 3 heard the same other word where ear 1 has this one: theirs stands from now on.
    Changed,
    /// Ears 2 and 3 heard the same word where ear 1 has none: it stands before this place from now on.
    Added,
    /// No two ears heard the same here: ear 1's word stays as it is, and nobody may count on it.
    Unsure,
}

/// One place of the first text that is not as sure as the rest.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Word3 {
    /// Characters of the first text, from and to. For [`Of3::Added`] an empty place: the new words belong before the character `at.0`.
    pub at: (usize, usize),
    pub what: Of3,
    /// The words for this place as ear 2 wrote them, for `Changed` and `Added`. Never a word that no ear heard.
    pub words: Option<String>,
    /// How many of the two other ears wrote a word opposite this place: 0 when only ear 1 heard anything here at all (people who speak
    /// freely say small words twice, and many engines leave that out).
    pub others: u8,
}

/// One place of a line for the vote: a word, or a whole number, date or "not" as the reader finds it, however it is written.
struct Unit {
    /// What is compared: the folded word, or the value of the number.
    key: String,
    /// Characters of its text.
    at: (usize, usize),
    /// A number, a date, a "not", a yes or no, a kept place: other rules own it, and the vote does not look at it.
    fact: bool,
    /// A word that can turn the meaning without being a fact (a unit, "before" and "after", a number that is no fact): never changed.
    kept: bool,
}

/// The characters of a fact in its text.
fn chars_of(fact: &Fact) -> (usize, usize) {
    (usize::try_from(fact.start).unwrap_or(0), usize::try_from(fact.end).unwrap_or(0))
}

/// The numbers, dates and "not" that the reader of another language finds in `text`. An engine may write a line, or some words of it, in
/// other letters than the call's, and a line of an Urdu call may stand in Latin letters: what is a fact there is a fact here too.
fn read_otherwise(text: &str, lang: &str) -> Vec<(usize, usize)> {
    let mut others = vec![guess_lang(text)];
    match lang {
        "ur" => others.push("ur-Latn"),
        "ur-Latn" => others.push("ur"),
        _ => {}
    }
    others.retain(|other| *other != lang);
    others.dedup();
    others.iter().flat_map(|other| line(text, other).every.iter().map(chars_of).collect::<Vec<_>>()).collect()
}

fn units(l: &Line, keep: &[(usize, usize)]) -> Vec<Unit> {
    let mut out: Vec<Unit> = Vec::new();
    for (i, t) in l.toks.iter().enumerate() {
        let over = |(from, to): (usize, usize)| from < t.end && t.start < to;
        let place = chars_of;
        if let Some(f) = l.every.iter().find(|f| over(place(f))) {
            if !out.last().is_some_and(|u| u.fact && u.at == place(f)) {
                out.push(Unit { key: format!("#{}", f.value.py_str()), at: place(f), fact: true, kept: true });
            }
            continue;
        }
        let own = keep.iter().any(|at| over(*at)) || l.answer.is_some_and(|(_, from, to)| over((from, to)));
        let number = l.loose.get(i).copied().flatten();
        let turns = l.marks.get(i).is_some_and(|mark| *mark != Mark::None);
        let key = number.map_or_else(|| t.word.clone(), |value| format!("#{}", num_str(value)));
        out.push(Unit { key, at: (t.start, t.end), fact: own, kept: own || turns || number.is_some() });
    }
    out
}

/// The cheapest way from the words `a` to the words `b`: pairs of places, `None` where one side has no word. A word against another one
/// costs a little less when the two look alike, so those stand opposite each other.
fn pairs_in(a: &[&str], b: &[&str]) -> Vec<(Option<usize>, Option<usize>)> {
    let (n, m) = (a.len(), b.len());
    if n.saturating_mul(m) > WEIGHED {
        return (0..n.max(m)).map(|k| ((k < n).then_some(k), (k < m).then_some(k))).collect();
    }
    let like = |x: &str, y: &str| {
        let (x, y): (Vec<char>, Vec<char>) = (x.chars().collect(), y.chars().collect());
        SequenceMatcher::new(&x, &y).ratio()
    };
    let other: Vec<Vec<f64>> = a.iter().map(|x| b.iter().map(|y| 1.0 - 0.4 * like(x, y)).collect()).collect();
    // cost[i][j]: the cheapest way from the first i words of `a` to the first j words of `b`.
    let mut cost: Vec<Vec<f64>> = vec![(0..=m).map(|j| j as f64).collect()];
    for (i, weights) in other.iter().enumerate() {
        let above = &cost[i];
        let mut row = vec![(i + 1) as f64];
        for (j, weight) in weights.iter().enumerate() {
            row.push((above[j] + weight).min(above[j + 1] + 1.0).min(row[j] + 1.0));
        }
        cost.push(row);
    }
    let is = |x: f64, y: f64| (x - y).abs() < 1e-9;
    let (mut i, mut j, mut out) = (n, m, Vec::new());
    while i > 0 || j > 0 {
        if i > 0 && j > 0 && is(cost[i][j], cost[i - 1][j - 1] + other[i - 1][j - 1]) {
            out.push((Some(i - 1), Some(j - 1)));
            (i, j) = (i - 1, j - 1);
        } else if i > 0 && is(cost[i][j], cost[i - 1][j] + 1.0) {
            out.push((Some(i - 1), None));
            i -= 1;
        } else {
            out.push((None, Some(j - 1)));
            j -= 1;
        }
    }
    out.reverse();
    out
}

/// Whether the place before or behind `units[k]` is a number, a date, a "not", another fact, or a word that is never changed. The word
/// beside it often says what the number means ("under 500", "5 tons", "last Monday"). `k` may lie outside.
fn beside_a_kept(units: &[Unit], k: usize) -> bool {
    let is_kept = |k: Option<usize>| k.and_then(|k| units.get(k)).is_some_and(|unit| unit.kept);
    is_kept(k.checked_sub(1)) || is_kept(k.checked_add(1))
}

/// Whether a letter, a digit or a loose accent touches this place of the text: then it is a piece of a word, as an engine leaves it that
/// writes an accent as a character of its own, and a whole word in its place would double the rest.
fn is_a_piece(chars: &[char], at: (usize, usize)) -> bool {
    let joins = |c: Option<&char>| c.is_some_and(|c| c.is_alphanumeric() || is_loose(*c));
    joins(at.0.checked_sub(1).and_then(|k| chars.get(k))) || joins(chars.get(at.1))
}

/// An accent or a vowel mark that stands as a character of its own.
fn is_loose(c: char) -> bool {
    is_mark(c) || matches!(c as u32, 0x0300..=0x036F | 0x1AB0..=0x1AFF | 0x1DC0..=0x1DFF | 0x20D0..=0x20FF | 0xFE20..=0xFE2F)
}

/// Whether the rules for two ears see a doubt, or want one more listen, between the line and the line after these words changed or came
/// in: a "not" inside a word ("paid", "unpaid"), a word that turns a price or who gives ("over" for "under", "sell" for "buy"), a number
/// or a date that the reader finds only in one of the two. Such a difference is theirs, and two ears that agree do not decide it here.
fn is_theirs(first: &str, words: &[Word3], lang: &str) -> bool {
    let two = two_ears(first, &after_three(first, words), lang);
    !(two.doubts.is_empty() && two.checks.is_empty())
}

/// Two words that say the opposite in one of our languages ("more" and "less", لیں and دیں).
fn are_opposites(x: &str, y: &str) -> bool {
    LANGS.iter().any(|lang| book(lang).opposite(x, y))
}

/// The languages in which the word of two other ears has shown that it makes fewer wrong words, counted on natural talk. In Urdu and
/// Arabic it changed as many right words as wrong ones (the other ears tidy up fast talk in the same way: they leave out an article, an
/// ending, a "wa", and put in small words), and in Urdu names came out wrong. There no word changes and none comes in.
const CHANGES: [&str; 1] = ["en"];

/// Two readings side by side: for every place of the first the place of the second opposite it, and before every place of the first
/// (and behind its last one) the places that only the second has there.
struct Beside3 {
    opposite: Vec<Option<usize>>,
    only: Vec<Vec<usize>>,
}

fn beside3(a: &[&str], b: &[&str]) -> Beside3 {
    let mut out = Beside3 { opposite: vec![None; a.len()], only: vec![Vec::new(); a.len() + 1] };
    for (tag, i1, i2, j1, j2) in SequenceMatcher::new(a, b).get_opcodes() {
        match tag {
            "equal" => (i1..i2).zip(j1..j2).for_each(|(i, j)| out.opposite[i] = Some(j)),
            "insert" => out.only[i1].extend(j1..j2),
            "replace" => {
                let mut gap = i1;
                for pair in pairs_in(&a[i1..i2], &b[j1..j2]) {
                    match pair {
                        (Some(i), j) => {
                            out.opposite[i1 + i] = j.map(|j| j1 + j);
                            gap = i1 + i + 1;
                        }
                        (None, Some(j)) => out.only[gap].push(j1 + j),
                        (None, None) => {}
                    }
                }
            }
            _ => {} // "delete": ear 1's words stand there with nothing opposite
        }
    }
    out
}

/// Three ears on the same line, lined up word by word: what two of them heard wins, and a word that only one heard is unsure.
///
/// `first` is the line as it stands (ear 1). `second` and `third` are what two engines of two other companies heard in its sound, each
/// without the words of the lines beside it. The answer names only the places that change or are unsure, in the order of the line:
/// - ear 1's word stays and is sure when another ear heard the same word, or the same word in another spelling ([`nearly`]);
/// - where ears 2 and 3 heard the same other word, that one stands (`Changed`), and a word that both heard and ear 1 lost is `Added`:
///   in the languages of [`CHANGES`] only, in the others such a place is `Unsure`;
/// - where no two ears heard the same, ear 1's word stays and is `Unsure`.
///
/// Nothing is ever written that no ear heard, and one call gives a place one answer, so no word changes twice.
///
/// Counted on natural talk: the changed words make fewer wrong words. A mark on every `Unsure` place does not pay: people who speak
/// freely say small words twice, the other ears leave them out, and three marks of four then stand on words that were right. So the
/// unsure places are told for whoever counts them, and nobody should show a mark for them alone.
///
/// What it never touches, because other rules own it and a difference there is always a doubt: every number, date, time, price and "not"
/// that the reader finds in one of the three texts (also a weak one, "one thing", and also in the letters of another language than the
/// call's, [`read_otherwise`]), a yes or no, and every place of `keep` (the names of our user's list in each of the three texts, and
/// whatever else the caller holds as a fact). So two ears that are wrong in the same way ("fifty" for "fifteen") change no number here.
///
/// What it never changes and only calls `Unsure`:
/// - a word that can turn the meaning without being a fact (a unit, "before" and "after", a number that is no fact), unless all three
///   ears heard it, and the word beside a place where only some ears heard such a word;
/// - the word beside a number, a date or a "not", in any of the three texts ("under 500", "5 tons", "last Monday");
/// - a word against its opposite ("more" and "less"), and a word where the rules for two ears see a doubt between the two readings
///   ([`is_theirs`]: "unpaid" for "paid", "sell" for "buy");
/// - a piece of a word ([`is_a_piece`]).
///
/// No word comes in before the first or behind the last word of the line (there the words of the lines beside it may stand), beside a
/// number, a date or a "not", out of words that hold one or a word that is never changed, more than [`MOST_ADDED`] at one place, or when
/// ear 1 has the word itself at a place where the others have it not (they may only have another order). And when the line after all
/// changes would say another number, date or "not" than before, nothing changes.
///
/// No vote at all, an empty answer, when there are not three ears for this line: one of them wrote nothing, or in the wrong letters, or
/// has less than half of ear 1's words ([`SAME_LINE`]), or one of the texts is longer than any line or has a word longer than any word.
pub fn word_by_word(first: &str, second: &str, third: &str, lang: &str, keep: [&[(usize, usize)]; 3]) -> Vec<Word3> {
    let lang = language(lang);
    if wrong_script(second, lang) || wrong_script(third, lang) {
        return Vec::new();
    }
    let (la, lb, lc) = (line(first, lang), line(second, lang), line(third, lang));
    if [&la, &lb, &lc].iter().any(|l| l.toks.len() > NO_LINE || l.toks.iter().any(|t| t.end.saturating_sub(t.start) > NO_WORD)) {
        return Vec::new();
    }
    let held = |text: &str, keep: &[(usize, usize)]| [keep, read_otherwise(text, lang).as_slice()].concat();
    let (a, b, c) = (units(&la, &held(first, keep[0])), units(&lb, &held(second, keep[1])), units(&lc, &held(third, keep[2])));
    if a.is_empty() || b.is_empty() || c.is_empty() {
        return Vec::new();
    }
    fn keys(units: &[Unit]) -> Vec<&str> {
        units.iter().map(|unit| unit.key.as_str()).collect()
    }
    let (ka, kb, kc) = (keys(&a), keys(&b), keys(&c));
    let (with_b, with_c) = (beside3(&ka, &kb), beside3(&ka, &kc));
    let share = |with: &Beside3, other: &[Unit]| {
        let same = a.iter().zip(&with.opposite).filter(|(unit, there)| there.is_some_and(|j| other[j].key == unit.key)).count();
        same as f64 / a.len() as f64
    };
    if share(&with_b, &b) < SAME_LINE || share(&with_c, &c) < SAME_LINE {
        return Vec::new();
    }
    // The word of ear 1 that wears the doubt of a gap: the one behind it, or the one before it. None between two facts.
    let beside_gap = |g: usize| {
        let near = [Some(g), g.checked_sub(1)].into_iter().flatten().find(|k| a.get(*k).is_some_and(|unit| !unit.fact))?;
        let others = u8::from(with_b.opposite[near].is_some()) + u8::from(with_c.opposite[near].is_some());
        Some((a[near].at, others))
    };
    let changes = CHANGES.contains(&lang);
    // Ear 1 has this word itself, at a place where ear 2 has not the same word opposite it: for ear 2 it only stands somewhere else.
    let has_moved = |key: &str| a.iter().zip(&with_b.opposite).any(|(unit, there)| unit.key == key && !there.is_some_and(|j| b[j].key == key));
    let mut unsure: Vec<((usize, usize), u8)> = Vec::new();
    let mut found: Vec<Word3> = Vec::new();
    for g in 0..=a.len() {
        let (only_b, only_c) = (&with_b.only[g], &with_c.only[g]);
        let (xb, xc): (Vec<&str>, Vec<&str>) = (only_b.iter().map(|j| kb[*j]).collect(), only_c.iter().map(|j| kc[*j]).collect());
        let two = beside3(&xb, &xc);
        let gap = a.get(g).map_or_else(|| a[a.len() - 1].at.1, |unit| unit.at.0);
        let mut added: Vec<String> = Vec::new();
        let mut in_both = vec![false; xc.len()];
        // What stands beside a number, a date or a "not" is often an ear's way to write it ("of the year"): no word comes in there. And
        // words that the others have here together with a number or a "not" are one thing: none of them comes in alone.
        let at_a_kept = [g.checked_sub(1), Some(g)].into_iter().flatten().any(|k| a.get(k).is_some_and(|unit| unit.kept));
        let with_a_kept = only_b.iter().any(|j| b[*j].kept) || only_c.iter().any(|j| c[*j].kept);
        // Before the first and behind the last word stand the words of the lines beside this one, when a cut was not exact.
        let at_an_edge = g == 0 || g == a.len();
        for (p, q) in two.opposite.iter().enumerate() {
            let heard = &b[only_b[p]];
            let also = q.filter(|q| xc[*q] == xb[p]).map(|q| {
                in_both[q] = true;
                only_c[q]
            });
            match also.map(|k| &c[k]) {
                Some(also) if heard.fact || also.fact => {} // the doubts of the other rules say it
                Some(also) if heard.kept || also.kept => unsure.extend(beside_gap(g)),
                Some(_) if !changes || at_an_edge || at_a_kept || with_a_kept => {}
                Some(_) if beside_a_kept(&b, only_b[p]) || also.is_some_and(|k| beside_a_kept(&c, k)) => {}
                // The others may have ear 1's own words in another order: then nothing is missing here.
                Some(_) if has_moved(&heard.key) => unsure.extend(beside_gap(g)),
                Some(_) => added.push(slice(&lb.chars, heard.at.0, heard.at.1)),
                None if !heard.fact && heard.kept => unsure.extend(beside_gap(g)),
                None => {}
            }
        }
        for (q, _) in in_both.iter().enumerate().filter(|(_, both)| !**both) {
            let heard = &c[only_c[q]];
            if !heard.fact && heard.kept {
                unsure.extend(beside_gap(g));
            }
        }
        if !added.is_empty() {
            let word = Word3 { at: (gap, gap), what: Of3::Added, words: Some(added.join(" ")), others: 2 };
            if added.len() > MOST_ADDED || is_theirs(first, std::slice::from_ref(&word), lang) {
                unsure.extend(beside_gap(g));
            } else {
                found.push(word);
            }
        }
        let Some(own) = a.get(g) else { break };
        let (at_b, at_c) = (with_b.opposite[g], with_c.opposite[g]);
        let (in_b, in_c) = (at_b.map(|j| &b[j]), at_c.map(|j| &c[j]));
        if own.fact || in_b.is_some_and(|unit| unit.fact) || in_c.is_some_and(|unit| unit.fact) {
            continue;
        }
        let others = u8::from(in_b.is_some()) + u8::from(in_c.is_some());
        let same = |other: Option<&Unit>| other.is_some_and(|unit| unit.key == own.key);
        let spelled = |other: Option<&Unit>| other.is_some_and(|unit| nearly(&unit.key, &own.key));
        if own.kept || in_b.is_some_and(|unit| unit.kept) || in_c.is_some_and(|unit| unit.kept) {
            if !(same(in_b) && same(in_c)) {
                unsure.push((own.at, others));
            }
        } else if !(same(in_b) || same(in_c)) {
            // no other ear heard this very word
            let theirs = in_b.zip(in_c).filter(|(x, y)| changes && x.key == y.key);
            if let Some((theirs, _)) = theirs {
                let word = Word3 { at: own.at, what: Of3::Changed, words: Some(slice(&lb.chars, theirs.at.0, theirs.at.1)), others: 2 };
                let at_a_kept = beside_a_kept(&a, g) || at_b.is_some_and(|j| beside_a_kept(&b, j)) || at_c.is_some_and(|j| beside_a_kept(&c, j));
                let turned = are_opposites(&own.key, &theirs.key) || is_theirs(first, std::slice::from_ref(&word), lang);
                if at_a_kept || turned || is_a_piece(&la.chars, own.at) {
                    unsure.push((own.at, others));
                } else {
                    found.push(word);
                }
            } else if !(spelled(in_b) || spelled(in_c)) {
                unsure.push((own.at, others));
            }
        }
    }
    // A place that is unsure does not change as well: in doubt the word of ear 1 stays.
    found.retain(|word| word.what == Of3::Added || !unsure.iter().any(|(at, _)| *at == word.at));
    // Each change alone left the numbers, the dates and every "not" of the line as they were. All of them together must do so too, or
    // nothing changes.
    found.sort_by_key(|word| (word.at.0, word.what != Of3::Added, word.at.1));
    if found.len() > 1 && is_theirs(first, &found, lang) {
        unsure.extend(found.drain(..).filter(|word| word.what == Of3::Changed).map(|word| (word.at, word.others)));
    }
    unsure.sort_unstable();
    unsure.dedup_by_key(|(at, _)| *at);
    found.extend(unsure.into_iter().map(|(at, others)| Word3 { at, what: Of3::Unsure, words: None, others }));
    found.sort_by_key(|word| (word.at.0, word.what != Of3::Added, word.at.1));
    found
}

/// The line after [`word_by_word`]: `first` with every changed and added word in its place. The unsure places are not in it: they
/// keep ear 1's words.
pub fn after_three(first: &str, words: &[Word3]) -> String {
    let chars: Vec<char> = first.chars().collect();
    let (mut out, mut at) = (String::new(), 0);
    for word in words.iter().filter(|word| word.what != Of3::Unsure) {
        let Some(new) = word.words.as_deref() else { continue };
        if word.at.0 < at || word.at.1 > chars.len() {
            continue;
        }
        out.push_str(&slice(&chars, at, word.at.0));
        // An added word stands free: behind the last word of the line it has its space before it, anywhere else behind it.
        let is_glued = |c: Option<&char>, is_part: fn(&char) -> bool| word.what == Of3::Added && c.is_some_and(is_part);
        if is_glued(word.at.0.checked_sub(1).and_then(|k| chars.get(k)), |c| !c.is_whitespace()) {
            out.push(' ');
        }
        out.push_str(new);
        if is_glued(chars.get(word.at.0), |c| c.is_alphanumeric()) {
            out.push(' ');
        }
        at = word.at.1;
    }
    out.push_str(&slice(&chars, at, chars.len()));
    out
}

#[cfg(test)]
mod tests {
    use super::*;

    /// The last number of a line.
    fn number(line: &str, lang: &str) -> Fact {
        read(line, Some(lang)).into_iter().rfind(is_counted).unwrap_or_else(|| panic!("no number in {line}"))
    }

    #[test]
    fn a_number_with_a_half_or_a_quarter_word_is_known_however_an_engine_writes_it() {
        for (lang, line) in [
            ("ur", "قیمت سوا سو روپے ہے"),
            ("ur", "قیمت ڈیڑھ ہزار روپے ہے"),
            ("ur", "قیمت ڈھائی لاکھ روپے ہے"),
            ("ur", "قیمت ساڑھے تین کروڑ روپے ہے"),
            ("ur", "قیمت پونے دو لاکھ روپے ہے"),
            ("ur", "قیمت پونے سو روپے ہے"),
            ("ar", "السعر مية إلا ربع درهم"),
            ("ur", "قیمت سوا 100 روپے ہے"),
            ("ur", "قیمت ساڑھے 700 روپے ہے"),
            ("ur", "قیمت 2.5 لاکھ روپے ہے"),
            ("ur", "قیمت 250,000 روپے ہے"),
            ("ur", "قیمت 350 روپے ہے"),
            ("ur-PK", "قیمت ڈھائی لاکھ روپے ہے"),
            ("ur-Latn", "qeemat sawa teen lakh rupay hai"),
            ("ur-Latn", "qeemat dhai hazaar rupay hai"),
            ("ar", "السعر ألف ونص درهم"),
            ("ar", "السعر ثلاثة آلاف وربع درهم"),
            ("ar", "السعر 3000 ونص درهم"),
            ("ar", "السعر 1,000.5 درهم"),
            ("ar", "السعر نص مليون درهم"),
            ("en", "It is one and a half thousand dollars"),
            ("en", "It is half a million dollars"),
            ("en", "It is 2.5 million dollars"),
            ("en", "It is three and a quarter million dollars"),
        ] {
            let fact = number(line, lang);
            assert!(said_with_a_part(&fact, lang), "{line}: {fact:?}");
        }
    }

    #[test]
    fn other_numbers_times_and_small_prices_are_not_meant() {
        for (lang, line) in [
            ("ur", "قیمت تین لاکھ روپے ہے"),
            ("ur", "قیمت 340,000 روپے ہے"),
            ("ur", "قیمت ڈھائی روپے ہے"),
            ("ar", "السعر ثلاثة آلاف درهم"),
            ("ar", "السعر 12.50 درهم"),
            ("en", "It is 1,250.50 dollars"),
            ("en", "It is 2.4 million dollars"),
            ("en", "It is 99.5 dollars"),
        ] {
            let fact = number(line, lang);
            assert!(!said_with_a_part(&fact, lang), "{line}: {fact:?}");
        }
        for (lang, line) in [("ur", "میں ساڑھے نو بجے آؤں گا"), ("en", "Come at half past nine."), ("ar", "نجي الساعة تسعة ونص")] {
            for fact in read(line, Some(lang)) {
                assert!(!said_with_a_part(&fact, lang), "{line}: {fact:?}");
            }
        }
    }

    #[test]
    fn a_morning_right_before_a_round_number_may_be_a_quarter_more() {
        for (lang, line, more) in [
            ("ur", "کیا آپ صبح تین لاکھ روپے دیں گے؟", 325_000.0),
            ("ur", "گاڑی کی قیمت صبح لاکھ روپے ہے۔", 125_000.0),
            ("ur", "کل صبح دو سو روپے ملے تھے۔", 225.0),
            ("ur", "آج صبح ہزار روپے لیے تھے۔", 1_250.0),
            ("ur", "آج صبح کروڑ روپے کا سودا ہوا ہے۔", 12_500_000.0),
            ("ur", "کیا آپ صبح 300,000 روپے دیں گے؟", 325_000.0),
            ("ur", "کیا آپ صبح 3 لاکھ روپے دیں گے؟", 325_000.0),
            ("ur-Latn", "Aap kal subah teen lakh rupay dein ge", 325_000.0),
            ("ur", "صبح ہزار لوگ آئے", 1_250.0),
            // a quarter of what was said, not of a lakh
            ("ur", "کیا آپ صبح تین ملین روپے دیں گے؟", 3_250_000.0),
            ("ur", "کیا آپ صبح 3 ملین روپے دیں گے؟", 3_250_000.0),
            ("ur", "کیا آپ صبح تیس لاکھ روپے دیں گے؟", 3_025_000.0),
            ("ur-Latn", "Aap subh teen lakh rupay dein ge", 325_000.0),
            // the English words, as people write them in Latin letters
            ("ur-Latn", "Aap subah 3 million rupay dein ge", 3_250_000.0),
            ("ur-Latn", "Aap subah do million rupay dein ge", 2_250_000.0),
            ("ur-Latn", "Aap subah 1 billion rupay dein ge", 1_250_000_000.0),
            ("ur-Latn", "Aap subah 50 thousand rupay dein ge", 50_250.0),
            ("ur-Latn", "Aap subah 100 thousand rupay dein ge", 125_000.0),
        ] {
            let found = or_a_quarter_more(line, lang);
            assert_eq!(found.iter().map(|(_, more)| *more).collect::<Vec<_>>(), [more], "{line}: {found:?}");
        }
        for (lang, line) in [
            ("ur", "کل صبح، تین لاکھ روپے ملے تھے۔"),
            ("ur", "صبح آپ کو تین لاکھ روپے ملے تھے۔"),
            ("ur", "کل صبح ساڑھے تین لاکھ روپے ملے تھے۔"),
            ("ur", "کل صبح 350,000 روپے ملے تھے۔"),
            // "sawa" stands with one of these words, and nobody says it of two
            ("ur", "کل صبح دو ہزار پانچ سو روپے ملے تھے۔"),
            ("ur", "کل صبح پانچ لوگ آئے تھے۔"),
            ("ur", "کل صبح 1,234 روپے ملے تھے۔"),
            ("ar", "الصبح ثلاثة آلاف درهم"),
            ("en", "This morning 3000 dollars came"),
            ("ur", "میں صبح نو بجے آؤں گا"),
            ("ur", "صبح 9 بجے"),
            ("ur", "کل صبح"),
        ] {
            assert_eq!(or_a_quarter_more(line, lang), [], "{line}");
        }
    }
}
