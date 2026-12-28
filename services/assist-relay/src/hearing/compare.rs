//! From what an engine heard of a clip to the answer for its line.
//!
//! The rules of comparing are not here: `madad_record::facts::with_ear2` knows them, for the relay and the apps alike. Here
//! is what only the relay knows: the clip holds a little of the lines beside this one, an engine may write in the wrong
//! letters, and which engine wrote the words live. No language model is asked: it would "improve" words that nobody said.

use std::future::ready;
use std::sync::Arc;
use std::sync::atomic::AtomicBool;
use std::time::Duration;

use futures_util::{Stream, StreamExt};
use madad_core::key_facts::{self, guess_lang, said_numbers, wrong_script};
use madad_core::listen_again::or_a_quarter_more;
use madad_core::names::NameList;
use madad_core::text::tokens;
use madad_engines::language::Language;
use madad_engines::{Heard, registry};
use madad_record::facts::{Ear2Words, with_ear2, with_late_ear2};
use madad_record::input::HeardWord;
use madad_record::output::SecondEar;
use madad_record::record::{Fact, Reading, Side, State};
use serde_json::{Value, json};
use tokio::time::Instant;

use super::again::{Wrote, a_quarter_more, place_in, stands_at};
use super::pause::EDGE_MS;
use super::row::{Question, Row};

/// Builds the tables of words, numbers and names, for all three languages. Each is built when it is first needed, and that was
/// the first line of the first call: it was over before its second ear was back. So the relay does it before it takes a call.
pub fn get_ready() {
    // An engine gets only names that are no number in any language, so each name is read in all of them.
    madad_engines::terms::holds_a_number("Khalid");
    for (lang, said) in [
        ("en", "We agreed on 5,000 riyals on Thursday, not on four."),
        ("ar", "اتفقنا على خمسة آلاف ريال يوم الخميس، وليس أربعة."),
        (
            "ur",
            "ہم نے جمعرات کو پانچ ہزار ریال پر اتفاق کیا، چار پر نہیں۔",
        ),
    ] {
        let job = SecondEar {
            line_id: String::new(),
            side: Side::Them,
            start_ms: 0,
            end_ms: 3_000,
            lang: Some(lang.to_owned()),
            heard: said.to_owned(),
            words: Vec::new(),
            facts: Vec::new(),
        };
        let ear2 = Ear2Words {
            text: said.to_owned(),
            lang: None,
            words: Vec::new(),
            ms: 0,
        };
        with_ear2(&job, &ear2, &NameList::new(&[]));
    }
}

/// Everything the engines hear between `start_ms` and `end_ms`, each with its moment. The end when nobody has anything more
/// to say; dropping it stops them. `own`: what ear 1 wrote there, empty while nobody knows it yet. `no_more`: [`Row::hear_until`].
pub fn heard(
    row: &Row,
    question: Question,
    clip_from_ms: u64,
    at_ms: (u64, u64),
    own: &str,
    no_more: Arc<AtomicBool>,
) -> impl Stream<Item = (Instant, Heard)> + Send + use<> {
    let language = Language::new(&question.language, false).code;
    // One whose words all belong to the lines beside this one has not heard it either.
    let own = own.to_owned();
    let is_answer = move |heard: &Heard| {
        let (text, _) = of_the_line(heard, clip_from_ms, at_ms, (&own, &language));
        is_heard(&text, &language)
    };
    row.hear_until(question, is_answer, no_more)
        .map(|heard| (Instant::now(), heard))
}

/// What the app's keeper takes for the line of `job`, for each answer of the engines, with what that engine wrote.
pub fn compared(
    heard: impl Stream<Item = (Instant, Heard)> + Send,
    job: SecondEar,
    clip_from_ms: u64,
    names: NameList,
) -> impl Stream<Item = (Value, Wrote)> + Send {
    let asked = Instant::now();
    heard.filter_map(move |(at, heard)| {
        // An answer that was there before the line was finished has kept nobody waiting.
        let after = at.saturating_duration_since(asked);
        ready(answer(&job, &heard, clip_from_ms, after, &names))
    })
}

/// Whether these words are an answer in this language. No words, or words in the wrong letters (Urdu in Hindi ones), are
/// none: the next engine is asked.
fn is_heard(text: &str, language: &str) -> bool {
    !text.trim().is_empty() && !wrong_script(text, language)
}

/// Whether English stands inside a line that is written in other letters.
pub fn has_english_inside(text: &str) -> bool {
    let latin = |word: &str| word.chars().filter(char::is_ascii_alphabetic).count() > 1;
    !is_latin_text(text) && text.split_whitespace().any(latin)
}

/// Whether all its letters are those of English, French, Turkish, ...
pub fn is_latin_text(text: &str) -> bool {
    text.chars().all(|c| !c.is_alphabetic() || is_latin(c))
}

fn is_latin(c: char) -> bool {
    c.is_ascii() || ('\u{00c0}'..='\u{024f}').contains(&c)
}

/// Whose model wrote the words live. `ear1` is the app's name for it, such as `soniox-rt-v5`; without one it is Soniox.
pub fn family(ear1: Option<&str>) -> String {
    let Some(name) = ear1.map(str::trim).filter(|name| !name.is_empty()) else {
        return "soniox".to_owned();
    };
    let name = name.to_ascii_lowercase();
    let known = registry::ALL
        .iter()
        .find(|info| info.id == name || name.starts_with(info.family));
    match known {
        Some(info) => info.family.to_owned(),
        None => name
            .split(['-', '_', ' '])
            .next()
            .unwrap_or_default()
            .to_owned(),
    }
}

/// What the app's keeper takes for the line: `shown`, `ears`, `ear2` and `facts`. The line and its words stand beside it in
/// the message. `clip_from_ms`: where the clip begins in the recording. `after`: how long the line has waited for this.
fn answer(
    job: &SecondEar,
    heard: &Heard,
    clip_from_ms: u64,
    after: Duration,
    names: &NameList,
) -> Option<(Value, Wrote)> {
    let own = (job.heard.as_str(), job.lang.as_deref().unwrap_or_default());
    let (text, words) = of_the_line(heard, clip_from_ms, (job.start_ms, job.end_ms), own);
    if text.is_empty() {
        // Everything it heard belongs to the lines beside this one.
        return None;
    }
    let wrote = Wrote {
        family: family(Some(heard.engine)),
        text: text.clone(),
    };
    let ear2 = Ear2Words {
        text,
        lang: None,
        words,
        ms: after.as_millis().try_into().unwrap_or(u64::MAX),
    };
    let mut settled = serde_json::to_value(with_ear2(job, &ear2, names)).ok()?;
    let fields = settled.as_object_mut()?;
    fields.remove("line_id");
    fields.remove("made_from");
    Some((settled, wrote))
}

/// Only the beginning of the line of `job` was heard by a second engine, up to `until_ms`, and nobody hears all of it: the numbers there that it
/// heard in another way, each with both readings. Everything else stays as ear 1 wrote it and was heard by nobody else, so nothing is surer
/// than before. `None`: it heard no other number.
pub fn of_the_part(job: &SecondEar, heard: &Heard, clip_from_ms: u64, until_ms: u64, names: &NameList) -> Option<Value> {
    let is_in = |word: &&HeardWord| word.end_ms.is_some_and(|end| end <= until_ms.saturating_add(EDGE_MS));
    let words: Vec<HeardWord> = job.words.iter().take_while(is_in).cloned().collect();
    // The last word of each ear may be cut in two, and the last number may go on: "four hundred", and then "and fifty".
    let mut to = 0;
    for word in &words {
        to += job.heard[to..].find(word.text.trim())? + word.text.trim().len();
    }
    let last = words.last()?.text.trim().len();
    let sure = job.heard[..to - last].trim_end().chars().count();
    let is_sure = |fact: &&Fact| is_a_number(&fact.kind) && fact.in_heard.is_some_and(|[_, end]| end <= sure);
    let facts: Vec<Fact> = job.facts.iter().filter(is_sure).cloned().collect();
    let part = SecondEar { end_ms: until_ms, heard: job.heard[..to].to_owned(), words, facts, ..job.clone() };
    let own = (part.heard.as_str(), job.lang.as_deref().unwrap_or_default());
    let (text, words) = of_the_line(heard, clip_from_ms, (job.start_ms, until_ms), own);
    let is_last = |reading: &Reading| text.trim_end_matches(|c: char| !c.is_alphanumeric()).ends_with(reading.text.trim());
    let ear2 = Ear2Words { text: text.clone(), lang: None, words, ms: 0 };
    let settled = with_late_ear2(&part, &ear2, names);
    let differs = |own: &Fact| {
        let found = settled.facts.iter().find(|fact| fact.id == own.id)?;
        let is_heard = found.readings.len() > 1 && found.readings.iter().all(|reading| reading.value.as_ref().is_some_and(|value| !value.is_null()));
        (is_heard && found.state == State::Checking && !found.readings[1..].iter().any(is_last)).then(|| found.readings.clone())
    };
    // "Subah" directly before the same number may be a "sawa".
    let lang = job.lang.as_deref().unwrap_or_else(|| guess_lang(&job.heard));
    let mornings = or_a_quarter_more(&text, lang);
    let behind_a_morning = |own: &Fact| {
        // The same number may stand there once more, without that word.
        let place = place_in(own, &part.heard, &text, lang);
        let is_same = |there: &key_facts::Fact| there.value.num().is_some() && there.value.num() == own.value.as_ref().and_then(Value::as_f64);
        let is_it = |(there, _): &&(key_facts::Fact, f64)| is_same(there) && place.is_none_or(|at| stands_at(there, at));
        let (there, more) = mornings.iter().find(is_it)?;
        Some(vec![own.readings.first()?.clone(), a_quarter_more(own, there, *more, lang)])
    };
    let mut is_any = false;
    let mut facts = job.facts.clone();
    for fact in &mut facts {
        fact.state = State::Held;
        let own = part.facts.iter().find(|own| own.id == fact.id);
        if let Some(readings) = own.and_then(|own| differs(own).or_else(|| behind_a_morning(own))) {
            is_any = true;
            (fact.state, fact.readings) = (State::Checking, readings);
        }
    }
    let shown = json!({"text": job.heard, "from": "ear1"});
    is_any.then(|| json!({"shown": shown, "ears": 1, "facts": facts}))
}

fn is_a_number(kind: &str) -> bool {
    matches!(kind, "amount" | "number" | "percent" | "duration" | "measure" | "time" | "date" | "code")
}

/// The words that belong to the line. The clip has up to 300 ms of what stands beside it: without this, the last price of the
/// line before would be a doubt in this one. An engine without word times gives all it heard. No engine's times are exact, and
/// a short "yes" can end before its line begins: what ear 1 wrote at the edge stays (`own`: its words of the line, and their language).
fn of_the_line(
    heard: &Heard,
    from_ms: u64,
    (start_ms, end_ms): (u64, u64),
    (own, lang): (&str, &str),
) -> (String, Vec<HeardWord>) {
    let at = |ms: u64| from_ms.saturating_add(ms);
    let before = heard
        .words
        .iter()
        .take_while(|word| at(word.end_ms) <= start_ms)
        .count();
    let after = heard.words[before..]
        .iter()
        .rev()
        .take_while(|word| at(word.start_ms) >= end_ms)
        .count();
    let mut own = plain(own.split_whitespace(), lang);
    let mut said = plain(heard.words.iter().map(|word| word.text.as_str()), lang);
    let before = before - too_many(&said[..heard.words.len() - after], before, &own, lang);
    // The same from the other end.
    said.reverse();
    own.reverse();
    let after = after - too_many(&said[..heard.words.len() - before], after, &own, lang);
    let kept = &heard.words[before..heard.words.len() - after];
    let words = kept
        .iter()
        .map(|word| HeardWord {
            text: word.text.clone(),
            start_ms: Some(at(word.start_ms)),
            end_ms: Some(at(word.end_ms)),
            conf: word.confidence,
        })
        .collect();
    if before == 0 && after == 0 {
        return (heard.text.trim().to_owned(), words);
    }
    (cut(heard, before, after), words)
}

/// Each word without its marks and in one way of writing, to know it again.
fn plain<'w>(words: impl Iterator<Item = &'w str>, lang: &str) -> Vec<String> {
    words
        .map(|word| {
            tokens(word, lang)
                .into_iter()
                .map(|token| token.word)
                .collect::<Vec<_>>()
                .join(" ")
        })
        .collect()
}

/// How many of the first `cut` words of `said` are the line's own after all: they are the words `own` begins with, and after
/// them both go on alike. One word that was heard differently may stand between. A line before this one that ends with the
/// same word is no reason: then the line's own word stands behind it, or the whole number that it is a part of ("nine", and
/// then "9,000" for "nine thousand").
fn too_many(said: &[String], cut: usize, own: &[String], lang: &str) -> usize {
    let is_number = |word: &String| !said_numbers(word, Some(lang)).is_empty();
    let goes_on = |many: usize| {
        let (rest, own_rest) = (&said[cut..], &own[many..]);
        let same = |n: usize| {
            rest.get(n)
                .is_some_and(|word| own_rest.get(n) == Some(word))
        };
        match own_rest {
            [] => rest.first() != own.first(),
            _ if rest.is_empty() || same(0) => true,
            _ => same(1) && !(is_number(&own[many - 1]) && rest.first().is_some_and(is_number)),
        }
    };
    (1..=cut.min(own.len()))
        .rev()
        .find(|many| said[cut - many..cut] == own[..*many] && goes_on(*many))
        .unwrap_or(0)
}

/// The engine's own text without its first `before` and last `after` words: it has the marks and spaces that a list of words
/// may not have.
fn cut(heard: &Heard, before: usize, after: usize) -> String {
    let words = &heard.words;
    let mut from = 0;
    for word in &words[..before] {
        match heard.text[from..].find(word.text.trim()) {
            Some(at) => from += at + word.text.trim().len(),
            None => return joined(heard, before, after),
        }
    }
    let mut to = heard.text.len();
    for word in words[words.len() - after..].iter().rev() {
        match heard.text[from..to].rfind(word.text.trim()) {
            Some(at) => to = from + at,
            None => return joined(heard, before, after),
        }
    }
    // The mark that ended the word before is not this line's.
    let marks = |c: char| c.is_whitespace() || ".,;:!?،؛؟۔。、，".contains(c);
    heard.text[from..to]
        .trim_start_matches(marks)
        .trim_end()
        .to_owned()
}

fn joined(heard: &Heard, before: usize, after: usize) -> String {
    let words = &heard.words[before..heard.words.len() - after];
    words
        .iter()
        .map(|word| word.text.trim())
        .collect::<Vec<_>>()
        .join(" ")
}

#[cfg(test)]
#[allow(clippy::unwrap_used, reason = "tests")]
mod tests {
    use std::collections::HashMap;
    use std::sync::Arc;

    use madad_engines::engine::Pending;
    use madad_engines::{Ask, Clip, ClipEngine, EngineError, Info, Word};
    use serde_json::json;

    use super::super::money::Money;
    use super::super::row::Seat;
    use super::*;

    /// `words`: a word and its start and end in the clip.
    fn heard(text: &str, words: &[(&str, u64, u64)]) -> Heard {
        let word = |(text, start_ms, end_ms): &(&str, u64, u64)| Word {
            text: (*text).to_owned(),
            start_ms: *start_ms,
            end_ms: *end_ms,
            confidence: Some(0.9),
        };
        Heard {
            engine: "mai-2.5",
            model: "MAI-Transcribe-2",
            text: text.to_owned(),
            words: words.iter().map(word).collect(),
            confidence: None,
            ms: 600,
            billed_ms: 2_000,
            cost_micro_usd: 200,
            terms_dropped: 0,
        }
    }

    fn job(heard: &str, lang: &str) -> SecondEar {
        serde_json::from_value(json!({
            "line_id": "them-2", "side": "them", "start_ms": 20_400, "end_ms": 23_800, "lang": lang, "heard": heard, "words": [], "facts": [],
        }))
        .unwrap()
    }

    fn answered(job: &SecondEar, heard: &Heard) -> Value {
        answer(
            job,
            heard,
            20_100,
            Duration::from_millis(700),
            &NameList::new(&[]),
        )
        .unwrap()
        .0
    }

    #[test]
    fn two_ears_that_heard_the_same_say_so_and_the_line_stands_beside_it() {
        let job = job("I can pay fifteen percent first.", "en");
        let answer = answered(&job, &heard("I can pay fifteen percent first.", &[]));
        assert_eq!(answer["ears"], 2);
        assert_eq!(
            answer["ear2"],
            json!({"ms": 700, "agrees": true}),
            "never what it heard"
        );
        assert_eq!(answer["facts"][0]["state"], "clear");
        assert!(answer.get("line_id").is_none() && answer.get("made_from").is_none());
    }

    #[test]
    fn a_price_that_two_ears_heard_differently_is_never_clear() {
        let job = job("I can pay fifteen percent first.", "en");
        let answer = answered(&job, &heard("I can pay fifty percent first.", &[]));
        assert_eq!(answer["ear2"]["agrees"], false);
        assert_eq!(answer["facts"][0]["state"], "checking");
        assert_eq!(answer["facts"][0]["readings"].as_array().unwrap().len(), 2);
    }

    #[test]
    fn the_words_of_the_lines_beside_it_are_left_out() {
        // The clip begins at 20.1 s, the line at 20.4 s and ends at 23.8 s: 300 ms and 3,700 ms in the clip.
        let words = [
            ("nine", 0, 280),
            ("I", 310, 400),
            ("agree", 420, 900),
            ("Seven", 3_720, 3_950),
        ];
        let (text, kept) = of_the_line(
            &heard("nine. I agree. Seven", &words),
            20_100,
            (20_400, 23_800),
            ("", "en"),
        );
        assert_eq!(text, "I agree.");
        assert_eq!(
            kept.iter().map(|word| word.start_ms).collect::<Vec<_>>(),
            [Some(20_410), Some(20_520)]
        );
        let job = job("I agree.", "en");
        assert_eq!(
            answered(&job, &heard("nine. I agree. Seven", &words))["ear2"]["agrees"],
            true
        );
    }

    #[test]
    fn a_word_that_reaches_into_the_line_stays() {
        let words = [("nine", 0, 301), ("Seven", 3_699, 3_950)];
        let (text, kept) = of_the_line(
            &heard("nine Seven", &words),
            20_100,
            (20_400, 23_800),
            ("", "en"),
        );
        assert_eq!((text.as_str(), kept.len()), ("nine Seven", 2));
    }

    #[test]
    fn a_short_word_at_the_edge_stays_when_the_engine_s_times_are_not_exact() {
        // The clip begins 300 ms before the line. "Yes" ends 14 ms before the line begins, and "first" begins 5 ms after its end.
        let yes = |lang: &str, own: &str, words: &[(&str, u64, u64)]| {
            let text: Vec<&str> = words.iter().map(|(word, ..)| *word).collect();
            answered(&job(own, lang), &heard(&text.join(" "), words))
        };
        let same = yes(
            "en",
            "Yes, fifteen percent first.",
            &[
                ("Yes,", 0, 286),
                ("fifteen", 290, 900),
                ("percent", 900, 3_600),
                ("first.", 3_705, 3_990),
            ],
        );
        assert_eq!(same["ear2"]["agrees"], true);
        let states = |answer: &Value| {
            let facts = answer["facts"].as_array().unwrap();
            facts
                .iter()
                .map(|fact| (fact["kind"].clone(), fact["state"].clone()))
                .collect::<Vec<_>>()
        };
        assert_eq!(
            states(&same),
            [
                (json!("yesno"), json!("clear")),
                (json!("percent"), json!("clear"))
            ]
        );
        // The number is in doubt, and the yes before it is not.
        let other = yes(
            "en",
            "Yes, fifteen percent first.",
            &[
                ("Yes,", 0, 286),
                ("fifty", 290, 900),
                ("percent", 900, 3_600),
                ("first.", 3_640, 3_990),
            ],
        );
        assert_eq!(
            states(&other),
            [
                (json!("yesno"), json!("clear")),
                (json!("percent"), json!("checking"))
            ]
        );
        // The whole line, and letters of many bytes with other marks.
        let nothing_else = yes("ar", "نعم.", &[("نعم،", 0, 280)]);
        assert_eq!(nothing_else["ear2"]["agrees"], true);
    }

    #[test]
    fn a_line_before_that_ends_with_the_same_word_is_still_left_out() {
        for (line, words, kept) in [
            // "five" was said twice: once before the line, and once in it.
            (
                "Five hundred riyals.",
                &[
                    ("five", 0, 280),
                    ("nine", 310, 600),
                    ("hundred", 620, 900),
                    ("riyals", 920, 1_400),
                ][..],
                "nine hundred riyals",
            ),
            (
                "Five hundred.",
                &[("five", 0, 280), ("five", 310, 600), ("hundred", 620, 900)][..],
                "five hundred",
            ),
            ("Yes.", &[("yes", 0, 280), ("yes", 310, 600)][..], "yes"),
            // The number behind it is the whole one: the "nine" before is another line's price.
            (
                "Nine thousand riyals.",
                &[
                    ("nine", 0, 280),
                    ("9,000", 310, 900),
                    ("riyals", 920, 1_400),
                ][..],
                "9,000 riyals",
            ),
            // Behind the line the next one begins with the word this one ends with.
            (
                "I said fifty.",
                &[
                    ("I", 310, 400),
                    ("said", 420, 900),
                    ("fifteen", 920, 3_600),
                    ("fifty", 3_720, 3_950),
                ][..],
                "I said fifteen",
            ),
        ] {
            let text: Vec<&str> = words.iter().map(|(word, ..)| *word).collect();
            let heard = heard(&text.join(" "), words);
            let (text, _) = of_the_line(&heard, 20_100, (20_400, 23_800), (line, "en"));
            assert_eq!(text, kept, "{line}");
        }
    }

    #[test]
    fn only_words_of_the_lines_beside_it_are_no_answer() {
        let job = job("I agree.", "en");
        let others = heard("nine", &[("nine", 0, 280)]);
        assert!(answer(&job, &others, 20_100, Duration::ZERO, &NameList::new(&[])).is_none());
    }

    #[test]
    fn words_that_stand_differently_in_the_text_are_joined_from_the_list() {
        let words = [("9", 0, 280), ("I", 310, 400), ("agree", 420, 900)];
        assert_eq!(
            of_the_line(
                &heard("nine, I agree!", &words),
                20_100,
                (20_400, 23_800),
                ("", "en")
            )
            .0,
            "I agree"
        );
    }

    #[test]
    fn letters_of_many_bytes_are_cut_whole() {
        let words = [
            ("سبعة،", 0, 280),
            ("تسعة", 310, 900),
            ("آلاف", 920, 1_400),
            ("ریال", 3_710, 3_900),
        ];
        let (text, _) = of_the_line(
            &heard("سبعة، تسعة آلاف. ریال", &words),
            20_100,
            (20_400, 23_800),
            ("", "en"),
        );
        assert_eq!(text, "تسعة آلاف.");
    }

    #[test]
    fn no_words_and_the_wrong_letters_are_no_answer() {
        assert!(is_heard("نو ہزار روپے", "ur"));
        assert!(!is_heard("नौ हज़ार रुपये", "ur"));
        assert!(!is_heard("nine thousand", "ar"));
        assert!(!is_heard("  ", "en"));
    }

    /// An engine that hears the same words in every clip.
    #[derive(Debug)]
    struct Says(&'static str, Heard);

    impl ClipEngine for Says {
        fn info(&self) -> &'static Info {
            registry::info(self.0).unwrap()
        }

        fn hear<'a>(
            &'a self,
            _: &'a Clip,
            _: &'a Ask<'a>,
        ) -> Pending<'a, Result<Heard, EngineError>> {
            Box::pin(ready(Ok(Heard {
                engine: self.0,
                ..self.1.clone()
            })))
        }

        fn set_enabled(&self, _: bool) {}

        fn copies_gone(&self, _: Duration) -> Pending<'_, bool> {
            Box::pin(ready(true))
        }

        fn copies_left(&self) -> u64 {
            0
        }

        fn give_way(&self, _: Duration) {}
    }

    /// What reaches the app when the first engine of the row hears `first` and the next one "I agree.".
    async fn heard_by_two(first: Heard) -> Vec<(Value, Wrote)> {
        let seat = |id, heard| Seat {
            engine: Arc::new(Says(id, heard)) as Arc<dyn ClipEngine>,
            patience: Duration::from_millis(900),
        };
        let seats = vec![
            seat("mai-2.5", first),
            seat("gpt-transcribe", heard("I agree.", &[])),
        ];
        let order = HashMap::from([(
            "other".to_owned(),
            vec!["mai-2.5".to_owned(), "gpt-transcribe".to_owned()],
        )]);
        let row = Row::new(seats, order, Arc::default());
        let question = Question {
            clip: Clip::new(vec![1_i16; 16_000]),
            language: "en".to_owned(),
            english_inside: false,
            names: Vec::new(),
            not_family: None,
            spare: false,
            money: Money::of(50),
        };
        let job = job("I agree.", "en");
        let heard = super::heard(
            &row,
            question,
            20_100,
            (job.start_ms, job.end_ms),
            &job.heard,
            Arc::default(),
        );
        compared(heard, job, 20_100, NameList::new(&[]))
            .collect()
            .await
    }

    #[tokio::test]
    async fn one_that_heard_only_the_lines_beside_it_makes_room_for_the_next() {
        for first in [
            heard("nine", &[("nine", 0, 280)]),
            heard("", &[]),
            heard("नौ", &[]),
        ] {
            let answers = heard_by_two(first).await;
            assert_eq!(answers.len(), 1);
            assert_eq!(answers[0].0["ear2"]["agrees"], true);
            assert_eq!(answers[0].1.family, "openai", "who wrote it is known");
        }
    }

    #[tokio::test]
    async fn the_first_that_heard_the_line_is_enough() {
        let answers = heard_by_two(heard("I don't agree.", &[])).await;
        assert_eq!(answers.len(), 1);
        assert_eq!(answers[0].0["ear2"]["agrees"], false);
        assert_eq!(
            (answers[0].1.family.as_str(), answers[0].1.text.as_str()),
            ("microsoft", "I don't agree.")
        );
    }

    #[test]
    fn english_inside_a_line_is_seen_by_its_letters() {
        assert!(has_english_inside("نرسل الـ invoice بكرة"));
        assert!(!has_english_inside("نرسل الفاتورة بكرة"));
        assert!(!has_english_inside("We send the invoice tomorrow"));
        assert!(
            !has_english_inside("Größe und Maß"),
            "German is written in Latin letters"
        );
        assert!(!has_english_inside("الخطة B"), "one letter is no word");
    }

    #[test]
    fn the_engine_that_wrote_the_words_live_has_a_family() {
        for (ear1, wanted) in [
            (None, "soniox"),
            (Some(" "), "soniox"),
            (Some("soniox-rt-v5"), "soniox"),
            (Some("mai-2.5"), "microsoft"),
            (Some("scribe-v3"), "elevenlabs"),
            (Some("assemblyai-streaming"), "assemblyai"),
            (Some("Deepgram nova"), "deepgram"),
        ] {
            assert_eq!(family(ear1), wanted);
        }
    }
}
