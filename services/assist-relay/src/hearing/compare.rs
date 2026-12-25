//! From what an engine heard of a clip to the answer for its line.
//!
//! The rules of comparing are not here: `madad_record::facts::with_ear2` knows them, for the relay and the apps alike. Here
//! is what only the relay knows: the clip holds a little of the lines beside this one, an engine may write in the wrong
//! letters, and which engine wrote the words live. No language model is asked: it would "improve" words that nobody said.

use std::future::ready;
use std::time::Duration;

use futures_util::{Stream, StreamExt};
use madad_core::key_facts::wrong_script;
use madad_core::names::NameList;
use madad_engines::language::Language;
use madad_engines::{Heard, registry};
use madad_record::facts::{Ear2Words, with_ear2};
use madad_record::input::{By, FactNews, HeardWord};
use madad_record::output::SecondEar;
use madad_record::record::{Fact, Line, State};
use serde_json::Value;
use tokio::time::Instant;

use super::row::{Question, Row};

/// Everything the engines hear between `start_ms` and `end_ms`, each with its moment. The end when nobody has anything more
/// to say; dropping it stops them.
pub fn heard(
    row: &Row,
    question: Question,
    clip_from_ms: u64,
    (start_ms, end_ms): (u64, u64),
) -> impl Stream<Item = (Instant, Heard)> + Send + use<> {
    let language = Language::new(&question.language, false).code;
    // One whose words all belong to the lines beside this one has not heard it either.
    let is_answer = move |heard: &Heard| {
        is_heard(
            &of_the_line(heard, clip_from_ms, start_ms, end_ms).0,
            &language,
        )
    };
    row.hear(question, is_answer)
        .map(|heard| (Instant::now(), heard))
}

/// What the app's keeper takes for the line of `job`, for each answer of the engines.
pub fn compared(
    heard: impl Stream<Item = (Instant, Heard)> + Send,
    job: SecondEar,
    clip_from_ms: u64,
    names: NameList,
) -> impl Stream<Item = Value> + Send {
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
) -> Option<Value> {
    let (text, words) = of_the_line(heard, clip_from_ms, job.start_ms, job.end_ms);
    if text.is_empty() {
        // Everything it heard belongs to the lines beside this one.
        return None;
    }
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
    Some(settled)
}

/// The line `line` has a doubt between two ears, `fact_id`. Until a part listens again (card MA-08) it stays open: this is the
/// news for the app's keeper, which then shows both readings ("15% or 50%?") and never one of them as settled.
pub fn stays_open(line: &Line, fact_id: &str) -> Option<Value> {
    let fact = line.facts.iter().find(|fact| fact.id == fact_id)?;
    let state = match fact.kind.as_str() {
        "word" => State::Unsure,
        _ => State::Ask,
    };
    serde_json::to_value(FactNews {
        line_id: line.id.clone(),
        made_from: line.shown.text.clone(),
        fact: Fact {
            state,
            ..fact.clone()
        },
        words: None,
        round: 1,
        by: By::ListenAgain,
    })
    .ok()
}

/// The words that belong to the line. The clip has up to 300 ms of what stands beside it: without this, the last price of the
/// line before would be a doubt in this one. An engine without word times gives all it heard.
fn of_the_line(
    heard: &Heard,
    from_ms: u64,
    start_ms: u64,
    end_ms: u64,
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
            20_400,
            23_800,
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
        let (text, kept) = of_the_line(&heard("nine Seven", &words), 20_100, 20_400, 23_800);
        assert_eq!((text.as_str(), kept.len()), ("nine Seven", 2));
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
            of_the_line(&heard("nine, I agree!", &words), 20_100, 20_400, 23_800).0,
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
            20_400,
            23_800,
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
            Box::pin(ready(Ok(self.1.clone())))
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
    async fn heard_by_two(first: Heard) -> Vec<Value> {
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
        };
        let job = job("I agree.", "en");
        let heard = super::heard(&row, question, 20_100, (job.start_ms, job.end_ms));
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
            assert_eq!(answers[0]["ear2"]["agrees"], true);
        }
    }

    #[tokio::test]
    async fn the_first_that_heard_the_line_is_enough() {
        let answers = heard_by_two(heard("I don't agree.", &[])).await;
        assert_eq!(answers.len(), 1);
        assert_eq!(answers[0]["ear2"]["agrees"], false);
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
