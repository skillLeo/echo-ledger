//! What a call counts for the server's weekly table and for its money (docs/MADAD_API.md, `calls/numbers`): for each language,
//! engine and job how many facts it was asked, how many it heard right, how fast it was, and what it cost.
//!
//! There are only whole numbers here, and names from lists that stand in the code: the app's own name for a language or an
//! engine never goes on. So no word of a call can get into them.
//!
//! The relay sends every minute, and once more when a call ends. A part goes on with the same number until the server has
//! answered; the server counts each number once. What is counted meanwhile waits for the next part. So the server has booked
//! what a call cost a minute later, and the person's next ticket says what is left without it ([`super::money`]).

use std::collections::{BTreeMap, VecDeque};
use std::sync::Arc;
use std::time::Duration;

use futures_util::stream::{self, StreamExt};
use madad_core::compare::same;
use madad_engines::again::{Done, Place, State};
use madad_engines::info::Kind;
use madad_engines::language::Language;
use madad_engines::registry;
use serde::Serialize;
use tokio::time::{Instant, sleep, timeout, timeout_at};

use super::calls::Calls;
use super::money::Money;
use crate::internal::{InternalApi, InternalError};
use crate::time::unix_now;

pub const NUMBERS_PATH: &str = "/api/internal/madad/calls/numbers";

/// The server wants them at least every two minutes.
const SEND_EVERY: Duration = Duration::from_secs(60);
/// A call that ends lets go of its last questions first.
const LETS_GO: Duration = Duration::from_millis(500);
/// How long the relay waits for the last parts before it ends itself.
const LAST_WAIT: Duration = Duration::from_secs(4);
const AT_ONCE: usize = 8;
/// The most rows of one part, and the highest number of a part.
const MAX_ROWS: usize = 100;
const MAX_PART: u32 = 100_000;
/// A part's number is the time in steps of so many seconds. A relay that starts anew in the middle of a call, or takes one
/// over, so never uses a number twice; the server would take such a part for a repeat and book nothing. The numbers start
/// again after two days, and no call is that long.
const PART_SECS: i64 = 2;
const PART_TIMES: i64 = 99_000;
/// A fact counts as asked once its loop is over, or after this many seconds when it has none.
const LOOP_SECS: i64 = 15;

/// The languages of the server's table. `other` is every one that is not in it.
const LANGUAGES: [&str; 42] = [
    "ar", "ar-AE", "ar-SA", "ar-QA", "ar-KW", "ar-OM", "ar-BH", "ar-mixed", "ur", "ur-Latn",
    "ur-mixed", "en", "bn", "de", "es", "fa", "fil", "fr", "gu", "he", "hi", "id", "it", "ja",
    "ko", "ml", "mr", "ms", "ne", "nl", "pa", "pl", "pt", "ru", "sw", "ta", "te", "tr", "uk", "vi",
    "zh", OTHER,
];
const OTHER: &str = "other";
/// The live engine whose words are counted.
const LIVE: &str = "soniox-rt-v6";

/// The name of a language in the table: with its country or with the English inside it, when there is such a row.
pub fn row_of(language: &str, english_inside: bool) -> &'static str {
    let read = Language::new(language, english_inside);
    let mixed = read.english_inside.then(|| format!("{}-mixed", read.code));
    let whole = language.trim().replace('_', "-");
    let wanted = [mixed, Some(whole), Some(read.code)];
    let known = |wanted: String| {
        let is = |row: &&'static str| row.eq_ignore_ascii_case(&wanted);
        LANGUAGES.into_iter().find(is)
    };
    wanted
        .into_iter()
        .flatten()
        .find_map(known)
        .unwrap_or(OTHER)
}

/// The live engine's name in the table. The app says which one it was, or only whose; without a name it is ours.
pub(super) fn live(ear1: Option<&str>) -> Option<&'static str> {
    let is_ours = |name: &str| ["", "soniox", LIVE].iter().any(|ours| name.trim().eq_ignore_ascii_case(ours));
    ear1.is_none_or(is_ours).then_some(LIVE)
}

/// What an engine did.
#[derive(Debug, Clone, Copy, PartialEq, Eq, PartialOrd, Ord, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum Job {
    /// The words of the live engine.
    Ear1,
    Ear2,
    Again,
    Judge,
    /// A model reads a line for the checks ([`crate::checks::used::Kind`]).
    Checks,
    /// It writes what our user could say.
    Answers,
    /// It says what was said while our user did not listen.
    Missed,
    /// It translates a line ([`super::translate`]).
    Translation,
}

/// Whose row something counts in.
#[derive(Debug, Clone, Copy, PartialEq, Eq, PartialOrd, Ord, Serialize)]
pub struct Row {
    /// By [`row_of`].
    pub language: &'static str,
    /// The id of the engine or judge.
    pub engine: &'static str,
    pub job: Job,
}

/// How a question that left the relay ended.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub(super) enum End {
    /// After so many milliseconds.
    Answer(u64),
    /// Why not, by the engine's word for it.
    None(&'static str),
}

#[derive(Debug, Clone, Default, PartialEq, Eq, Serialize)]
struct Counts {
    asked: u64,
    right: u64,
    wrong: u64,
    tries: u64,
    no_timeout: u64,
    no_rate_limited: u64,
    no_auth: u64,
    no_refused: u64,
    no_network: u64,
    no_bad_answer: u64,
    no_cannot_tell: u64,
    no_other: u64,
    within_1200: u64,
    within_2500: u64,
    within_6000: u64,
    sound_ms: u64,
    cost_micro_usd: u64,
}

impl Counts {
    fn ended(&mut self, end: End) {
        let ms = match end {
            End::Answer(ms) => ms,
            End::None(why) => {
                let count = match why {
                    "timeout" => &mut self.no_timeout,
                    "rate_limited" => &mut self.no_rate_limited,
                    "auth" => &mut self.no_auth,
                    "refused" => &mut self.no_refused,
                    "network" => &mut self.no_network,
                    "bad_answer" => &mut self.no_bad_answer,
                    "cannot_tell" => &mut self.no_cannot_tell,
                    _ => &mut self.no_other,
                };
                *count += 1;
                return;
            }
        };
        self.within_1200 += u64::from(ms <= 1_200);
        self.within_2500 += u64::from(ms <= 2_500);
        self.within_6000 += u64::from(ms <= 6_000);
    }

    /// `None`: nobody can tell.
    fn asked(&mut self, right: Option<bool>) {
        self.asked += 1;
        self.right += u64::from(right == Some(true));
        self.wrong += u64::from(right == Some(false));
    }
}

/// One row as the server reads it.
#[derive(Debug, PartialEq, Eq, Serialize)]
struct Line {
    #[serde(flatten)]
    row: Row,
    #[serde(flatten)]
    counts: Counts,
}

impl Line {
    /// Its money, without what the server may not know: the language, and how well it was heard.
    fn only_money(&self) -> Line {
        Line {
            row: Row {
                language: OTHER,
                ..self.row
            },
            counts: Counts {
                tries: self.counts.tries,
                sound_ms: self.counts.sound_ms,
                cost_micro_usd: self.counts.cost_micro_usd,
                ..Counts::default()
            },
        }
    }
}

#[derive(Debug, Serialize)]
struct Body<'a> {
    call: &'a str,
    part: u32,
    rows: &'a [Line],
}

/// Rows that are on their way.
#[derive(Debug)]
struct Part {
    number: u32,
    rows: Vec<Line>,
}

/// What a call counted and the server does not know yet.
#[derive(Debug, Default)]
pub(super) struct Numbers {
    rows: BTreeMap<Row, Counts>,
    part: Option<Part>,
    /// Rows of a part the server refused: each goes alone now.
    alone: Vec<Line>,
    /// The number of the last part.
    last: u32,
    /// Facts of lines that were heard twice, each time with the second since which they wait for a loop.
    waiting: VecDeque<(i64, Row, u64)>,
    /// Which engine of a family was the second ear: the loop only knows the family.
    ears: BTreeMap<(&'static str, String), &'static str>,
}

impl Numbers {
    /// A clip or a question left, and this came of it.
    pub(super) fn tried(&mut self, row: Row, end: End, sound_ms: u64, cost_micro_usd: u64) {
        let counts = self.rows.entry(row).or_default();
        counts.tries += 1;
        counts.sound_ms += sound_ms;
        counts.cost_micro_usd += cost_micro_usd;
        counts.ended(end);
    }

    /// A second ear heard a line with so many facts in it. `ear1`: this is the first one, so the live engine counts too.
    pub(super) fn heard(
        &mut self,
        language: &'static str,
        ear1: Option<&'static str>,
        ear2: &'static str,
        facts: u64,
        now: i64,
    ) {
        if let Some(info) = registry::info(ear2) {
            self.ears.insert((language, info.family.to_owned()), ear2);
        }
        self.waited(now);
        let ears = [(ear1, Job::Ear1), (Some(ear2), Job::Ear2)];
        for (engine, job) in ears.into_iter().filter(|_| facts > 0) {
            let Some(engine) = engine else { continue };
            let row = Row {
                language,
                engine,
                job,
            };
            self.waiting.push_back((now, row, facts));
        }
    }

    /// A fact was listened to again. When it is clear now, everybody who heard it was right or wrong.
    pub(super) fn looped(&mut self, place: &Place, done: &Done) {
        let language = row_of(&place.language, place.english_inside);
        let news = &done.news;
        let is_clear = news.state == State::Clear;
        // Without other words ear 1's own stay.
        let clear = match news.words {
            None => place.ear1.fact.as_ref(),
            Some(_) => news.fact.as_ref(),
        };
        if let Some(engine) = live(None).filter(|_| place.ear1.family == "soniox") {
            let row = Row {
                language,
                engine,
                job: Job::Ear1,
            };
            self.told(row, is_clear.then_some(news.words.is_none()));
        }
        let second = place.ear2.as_ref().and_then(|ear| {
            let engine = self.ears.get(&(language, ear.family.clone()))?;
            Some((ear, *engine))
        });
        if let Some((ear, engine)) = second {
            let right = match (ear.fact.as_ref(), clear) {
                (Some(heard), Some(clear)) => same(heard, clear),
                (None, None) => true,
                _ => false,
            };
            let row = Row {
                language,
                engine,
                job: Job::Ear2,
            };
            self.told(row, is_clear.then_some(right));
        }
        // What cost nothing never left.
        for listen in done.counts.listens.iter().filter(|one| one.micro_usd > 0) {
            let is_judge =
                registry::info(listen.engine).is_some_and(|info| info.kind == Kind::Judge);
            let row = Row {
                language,
                engine: listen.engine,
                job: if is_judge { Job::Judge } else { Job::Again },
            };
            self.rows.entry(row).or_default().asked(listen.right);
        }
    }

    /// One of the facts that wait for a loop has had it. It counts as asked now: in one part no more may be right or wrong
    /// than were asked.
    fn told(&mut self, row: Row, right: Option<bool>) {
        let waits = self
            .waiting
            .iter_mut()
            .find(|(_, waits, facts)| *waits == row && *facts > 0);
        if let Some((_, _, facts)) = waits {
            *facts -= 1;
        }
        self.rows.entry(row).or_default().asked(right);
    }

    /// The facts that had no loop until `now` have none: nobody can tell who heard them right.
    fn waited(&mut self, now: i64) {
        let is_old = |waits: &(i64, Row, u64)| waits.0.saturating_add(LOOP_SECS) <= now;
        while self.waiting.front().is_some_and(is_old) {
            if let Some((_, row, facts @ 1..)) = self.waiting.pop_front() {
                self.rows.entry(row).or_default().asked += facts;
            }
        }
    }

    /// The part to send now, with its number. `None`: the server knows everything. `is_over`: no loop runs any more.
    pub(super) fn part(&mut self, call: &str, now: i64, is_over: bool) -> Option<(u32, Vec<u8>)> {
        self.waited(if is_over { i64::MAX } else { now });
        if self.part.is_none() && !(self.rows.is_empty() && self.alone.is_empty()) {
            let step = now.div_euclid(PART_SECS).rem_euclid(PART_TIMES) + 1;
            let step = u32::try_from(step).unwrap_or(1);
            self.last = step.max(self.last + 1).min(MAX_PART);
            let mut rows: Vec<Line> = self.alone.pop().into_iter().collect();
            let most = if rows.is_empty() { MAX_ROWS } else { 1 };
            while rows.len() < most
                && let Some((row, counts)) = self.rows.pop_first()
            {
                rows.push(Line { row, counts });
            }
            self.part = Some(Part {
                number: self.last,
                rows,
            });
        }
        let part = self.part.as_ref()?;
        let body = Body {
            call,
            part: part.number,
            rows: &part.rows,
        };
        Some((part.number, serde_json::to_vec(&body).ok()?))
    }

    /// The server does not take this part as it is. One row it cannot read must not take the money of the others with it:
    /// each goes alone the next time, and one that is refused alone goes once more as nothing but its money. The money that
    /// is lost for good is the answer.
    pub(super) fn refused(&mut self, number: u32) -> u64 {
        let Some(part) = self.part.take_if(|part| part.number == number) else {
            return 0;
        };
        let is_one = part.rows.len() == 1;
        let mut lost = 0;
        // The last one of `alone` leaves first.
        for line in part.rows.into_iter().rev() {
            if !is_one {
                self.alone.push(line);
                continue;
            }
            let cost = line.counts.cost_micro_usd;
            let bare = line.only_money();
            if cost > 0 && bare != line {
                self.alone.push(bare);
            } else {
                lost += cost;
            }
        }
        lost
    }

    /// The server has this part, or the call is gone there. What it cost, without its translations, and what those did.
    pub(super) fn answered(&mut self, number: u32) -> (u64, u64) {
        let part = self.part.take_if(|part| part.number == number);
        let cost = |of_translations: bool| {
            let rows = part.iter().flat_map(|part| &part.rows);
            rows.filter(|line| (line.row.job == Job::Translation) == of_translations).map(|line| line.counts.cost_micro_usd).sum()
        };
        (cost(false), cost(true))
    }
}

/// Where a part goes: to the server. In a test, to the test.
pub trait Takes: Sync {
    fn take(&self, body: Vec<u8>) -> impl Future<Output = Result<(), InternalError>> + Send;
}

impl Takes for InternalApi {
    fn take(&self, body: Vec<u8>) -> impl Future<Output = Result<(), InternalError>> + Send {
        self.post(NUMBERS_PATH, body)
    }
}

impl Calls {
    /// Sends the numbers of all calls to the server every minute, and those of a call that ends at once. Also while calls are
    /// switched off: what was spent before is still to be booked.
    pub fn send_numbers(self: &Arc<Self>, server: Arc<InternalApi>) {
        let calls = Arc::clone(self);
        let _ = self.server.set(Arc::clone(&server));
        tokio::spawn(async move {
            loop {
                let next = Instant::now() + SEND_EVERY;
                while Instant::now() < next
                    && timeout_at(next, calls.ended.notified()).await.is_ok()
                {
                    sleep(LETS_GO).await;
                    send(calls.parts(true), &*server).await;
                }
                calls.send_numbers_to(&*server).await;
            }
        });
    }

    /// The last ones, before the relay ends. What does not get through now is lost.
    pub async fn send_last_numbers(&self) {
        if let Some(server) = self.server.get() {
            sleep(LETS_GO).await;
            let _ = timeout(LAST_WAIT, async {
                self.send_numbers_to(&**server).await;
                // What was counted while a part was still on its way.
                self.send_numbers_to(&**server).await;
            })
            .await;
        }
    }

    /// Sends what the server does not know yet. A part that did not get through is sent again the next time.
    pub async fn send_numbers_to(&self, server: &impl Takes) {
        send(self.parts(false), server).await;
    }
}

async fn send(parts: Vec<(Money, u32, Vec<u8>)>, server: &impl Takes) {
    let sent = |(money, number, body): (Money, u32, Vec<u8>)| async move {
        match server.take(body).await {
            Ok(()) => money.booked(number, unix_now()),
            // The call is gone there, and its money is in nobody's month.
            Err(InternalError::Status(404)) => {
                let lost_micro_usd = money.gone(number);
                tracing::error!(event = "call_numbers_too_late", lost_micro_usd);
            }
            // This relay counts something the server does not know.
            Err(InternalError::Status(status @ (400 | 413 | 422))) => {
                let lost_micro_usd = money.refused(number);
                tracing::error!(event = "call_numbers_refused", status, lost_micro_usd);
            }
            Err(error) => tracing::warn!(event = "call_numbers_not_sent", reason = %error),
        }
    };
    stream::iter(parts).for_each_concurrent(AT_ONCE, sent).await;
}

#[cfg(test)]
#[allow(clippy::unwrap_used, reason = "tests")]
mod tests {
    use serde_json::Value;

    use super::*;

    const NOW: i64 = 1_798_190_000;
    const ROW: Row = Row {
        language: "en",
        engine: "mai-2.5",
        job: Job::Ear2,
    };

    fn part(numbers: &mut Numbers, now: i64, is_over: bool) -> Option<Value> {
        let (number, body) = numbers.part("c-1", now, is_over)?;
        let body: Value = serde_json::from_slice(&body).unwrap();
        assert_eq!(body["part"], number);
        Some(body)
    }

    #[test]
    fn a_language_has_its_own_row_and_an_unknown_one_never_goes_on() {
        for (language, english_inside, row) in [
            ("ar", false, "ar"),
            ("ar-AE", false, "ar-AE"),
            (" ar_ae ", false, "ar-AE"),
            ("ar-AE", true, "ar-mixed"),
            ("ar-mixed", false, "ar-mixed"),
            ("ar-EG", false, "ar"),
            ("ur", true, "ur-mixed"),
            ("ur-Latn", false, "ur-Latn"),
            ("en-US", true, "en"),
            ("bn", true, "bn"),
            ("th", false, "other"),
            ("Zarqa pays", false, "other"),
            ("", false, "other"),
        ] {
            assert_eq!(row_of(language, english_inside), row, "{language}");
        }
    }

    #[test]
    fn only_our_own_live_engine_has_a_row() {
        assert_eq!(live(None), Some("soniox-rt-v6"));
        assert_eq!(live(Some(" ")), Some("soniox-rt-v6"));
        assert_eq!(live(Some("Soniox-RT-v6")), Some("soniox-rt-v6"));
        assert_eq!(live(Some("soniox")), Some("soniox-rt-v6"), "as the apps say it");
        assert_eq!(live(Some("assemblyai")), None);
        assert_eq!(live(Some("assemblyai+soniox")), None, "nobody knows which of the two was right");
    }

    /// The server takes a number it has seen for a repeat and books nothing: a relay that starts anew must not begin at 1.
    #[test]
    fn a_number_is_never_used_twice_in_a_call_also_after_a_restart() {
        let mut last = 0;
        for relay in 0..3 {
            let mut numbers = Numbers::default();
            for sent in 0..4 {
                let now = NOW + relay * 200 + sent;
                numbers.tried(ROW, End::Answer(1), 1, 1);
                let number = part(&mut numbers, now, false).unwrap()["part"].clone();
                let number = u32::try_from(number.as_u64().unwrap()).unwrap();
                assert!(number > last && number <= MAX_PART, "{number} after {last}");
                last = number;
                assert_eq!(numbers.answered(number), (1, 0));
            }
        }
        for now in [
            0,
            1,
            NOW,
            PART_SECS * PART_TIMES - 1,
            PART_SECS * PART_TIMES,
        ] {
            let mut numbers = Numbers::default();
            numbers.tried(ROW, End::Answer(1), 1, 1);
            let number = part(&mut numbers, now, false).unwrap()["part"].clone();
            assert!((1..=100_000).contains(&number.as_u64().unwrap()), "{now}");
        }
    }

    #[test]
    fn a_part_stays_the_same_until_it_is_answered_and_the_rest_waits() {
        let mut numbers = Numbers::default();
        assert_eq!(part(&mut numbers, NOW, true), None);
        numbers.tried(ROW, End::Answer(1_300), 2_500, 450);
        let first = part(&mut numbers, NOW, false).unwrap();
        numbers.tried(ROW, End::None("timeout"), 2_500, 450);
        assert_eq!(part(&mut numbers, NOW + 60, false).unwrap(), first);
        let row = &first["rows"][0];
        let counts = [
            "tries",
            "cost_micro_usd",
            "within_1200",
            "within_2500",
            "within_6000",
        ];
        // Each speed counts the faster ones too.
        assert_eq!(counts.map(|name| &row[name]), [1, 450, 0, 1, 1]);
        let number = u32::try_from(first["part"].as_u64().unwrap()).unwrap();
        assert_eq!(numbers.answered(number + 1), (0, 0), "another one's answer");
        assert_eq!(numbers.answered(number), (450, 0));
        assert_eq!(numbers.answered(number), (0, 0), "once");
        let second = part(&mut numbers, NOW + 60, false).unwrap();
        assert_eq!(second["rows"][0]["no_timeout"], 1);
        assert_eq!(second["rows"][0]["within_6000"], 0);
    }

    /// The translator may have money of its own, so what translations cost is said beside the rest.
    #[test]
    fn what_translations_cost_stands_beside_the_rest() {
        let mut numbers = Numbers::default();
        for (language, engine, job, cost) in [("en", "mai-2.5", Job::Ear2, 450), ("ur", "claude-sonnet-5-6", Job::Translation, 1_500), ("ar", "gpt-6-luna", Job::Translation, 50)] {
            numbers.tried(Row { language, engine, job }, End::Answer(1), 0, cost);
        }
        let (number, _) = numbers.part("c-1", NOW, true).unwrap();
        assert_eq!(numbers.answered(number), (450, 1_550));
        assert_eq!(numbers.answered(number), (0, 0), "once");
    }

    /// What the server cannot read in one row takes neither the other rows nor the row's money with it.
    #[test]
    fn a_refused_part_comes_again_row_by_row_and_at_last_as_money() {
        let mut numbers = Numbers::default();
        let judge = Row {
            job: Job::Judge,
            engine: "gemini-3.8-flash",
            ..ROW
        };
        numbers.tried(ROW, End::Answer(900), 2_500, 450);
        numbers.tried(judge, End::None("timeout"), 3_000, 34_150);
        let number = |part: &Value| u32::try_from(part["part"].as_u64().unwrap()).unwrap();
        let seen = |part: &Value| -> Vec<(String, u64, u64)> {
            let rows = part["rows"].as_array().unwrap().iter();
            rows.map(|row| {
                let count = |name: &str| row[name].as_u64().unwrap();
                let language = row["language"].as_str().unwrap().to_owned();
                (language, count("cost_micro_usd"), count("no_timeout"))
            })
            .collect()
        };
        let both = part(&mut numbers, NOW, false).unwrap();
        assert_eq!(seen(&both).len(), 2);
        assert_eq!(
            numbers.refused(number(&both) + 1),
            0,
            "another one's answer"
        );
        assert_eq!(part(&mut numbers, NOW + 60, false).unwrap(), both);
        assert_eq!(numbers.refused(number(&both)), 0, "nothing is lost yet");

        let one = part(&mut numbers, NOW + 60, true).unwrap();
        assert_eq!(seen(&one), [("en".to_owned(), 34_150, 1)]);
        assert!(number(&one) > number(&both), "a new number");
        assert_eq!(numbers.refused(number(&one)), 0);
        let bare = part(&mut numbers, NOW + 120, true).unwrap();
        assert_eq!(seen(&bare), [("other".to_owned(), 34_150, 0)]);
        assert_eq!(numbers.refused(number(&bare)), 34_150, "said aloud");

        let other = part(&mut numbers, NOW + 180, true).unwrap();
        assert_eq!(seen(&other), [("en".to_owned(), 450, 0)]);
        assert_eq!(numbers.answered(number(&other)), (450, 0));
        assert_eq!(part(&mut numbers, NOW + 240, true), None);
    }

    #[test]
    fn a_part_has_no_more_rows_than_the_server_takes() {
        let mut numbers = Numbers::default();
        for language in LANGUAGES {
            for job in [Job::Ear2, Job::Again, Job::Judge] {
                let row = Row {
                    language,
                    engine: "mai-2.5",
                    job,
                };
                numbers.tried(row, End::Answer(1), 1, 1);
            }
        }
        let mut sizes = Vec::new();
        while let Some(part) = part(&mut numbers, NOW, true) {
            sizes.push(part["rows"].as_array().unwrap().len());
            let number = u32::try_from(part["part"].as_u64().unwrap()).unwrap();
            assert_eq!(numbers.answered(number), (sizes[sizes.len() - 1] as u64, 0));
        }
        assert_eq!(sizes, [100, 26]);
    }

    /// The server takes no part that has more facts right or wrong than asked. So a fact counts as asked when its loop is
    /// over, or when it can have none any more.
    #[test]
    fn a_fact_is_asked_when_everything_about_it_is_known() {
        let mut numbers = Numbers::default();
        numbers.heard("en", Some("soniox-rt-v6"), "mai-2.5", 3, NOW);
        numbers.heard("en", None, "gpt-transcribe", 0, NOW);
        assert_eq!(part(&mut numbers, NOW + LOOP_SECS - 1, false), None);
        numbers.told(ROW, Some(true));
        let counts = |part: &Value| -> Vec<(String, u64, u64)> {
            let rows = part["rows"].as_array().unwrap().iter();
            rows.map(|row| {
                let count = |name: &str| row[name].as_u64().unwrap();
                let job = row["job"].as_str().unwrap().to_owned();
                (job, count("asked"), count("right"))
            })
            .collect()
        };
        let first = part(&mut numbers, NOW + 1, false).unwrap();
        assert_eq!(counts(&first), [("ear2".to_owned(), 1, 1)]);
        numbers.answered(u32::try_from(first["part"].as_u64().unwrap()).unwrap());

        let mut ended = Numbers::default();
        ended.heard("en", Some("soniox-rt-v6"), "mai-2.5", 3, NOW);
        for (numbers, now, is_over, ear2) in [
            (&mut numbers, NOW + LOOP_SECS, false, 2),
            (&mut ended, NOW + 1, true, 3),
        ] {
            let rest = part(numbers, now, is_over).unwrap();
            let mut counts = counts(&rest);
            counts.sort_unstable();
            assert_eq!(
                counts,
                [("ear1".to_owned(), 3, 0), ("ear2".to_owned(), ear2, 0)]
            );
        }
    }
}
