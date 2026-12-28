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

use crate::data::{number_words, strings};
use crate::key_facts::{Fact, language, read};
use crate::text::{Token, fold, tokens};
use crate::value::{Value, py_mod};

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
