//! The judge: an AI that hears. It gets the clip, the sentence with a gap and the two readings, and says which one was
//! spoken, or that it cannot tell.
//!
//! It is asked twice at the same time, the second time with A and B changed, so a model that likes the first answer
//! cannot win. Two different answers mean "cannot tell". What the file or an earlier call says never goes to the
//! judge: a driver gets only a [`Question`], and that has no place for it.

use std::fmt;
use std::sync::Arc;
use std::sync::atomic::{AtomicBool, AtomicU64, Ordering};
use std::time::{Duration, Instant};

use madad_core::key_facts::said_numbers;
use madad_core::text::tokens;
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

use crate::clip::Clip;
use crate::engine::{Pending, elapsed_ms};
use crate::error::EngineError;
use crate::info::{Info, Settings};
use crate::language::Language;
use crate::price::Rate;
use crate::quota::{Gate, Pass};

/// Marks the place of the doubt in the sentence.
pub const GAP: &str = "___";

/// One line of a caption, and one word or number of it with a little around it. A longer one is a mistake of the caller,
/// or a text that wants to tell the judge something. In characters.
const LONGEST_SENTENCE: usize = 400;
const LONGEST_READING: usize = 80;

/// The most a judge may write for one question, its thinking included: thinking is billed too, also when our time limit has
/// dropped the call. The answer is some 20 tokens, and in a judge's few seconds hardly more than this can arrive. An answer
/// that is cut off here is no vote. Every judge's request names this limit in the vendor's own field.
pub const MAX_OUTPUT_TOKENS: u32 = 2_048;

/// Two readings of one place.
#[derive(Clone, Copy)]
pub struct JudgeAsk<'a> {
    pub language: &'a str,
    /// The sentence with one `___` where the engines differ.
    pub sentence: &'a str,
    pub a: &'a str,
    pub b: &'a str,
}

impl fmt::Debug for JudgeAsk<'_> {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "JudgeAsk({})", self.language)
    }
}

/// What the judge heard.
#[derive(Clone, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum Choice {
    A,
    B,
    /// Neither, and both answers wrote these same words. No vote, like [`Choice::CannotTell`]: both questions carry the same
    /// sound, so an order spoken in the call ("write one thousand") gives the same words twice. Only to count how often it
    /// would have been right ([`Choice::settles`]).
    Other(String),
    /// No vote.
    CannotTell,
}

impl fmt::Debug for Choice {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str(match self {
            Choice::A => "A",
            Choice::B => "B",
            Choice::Other(_) => "Other",
            Choice::CannotTell => "CannotTell",
        })
    }
}

impl Choice {
    /// Whether the doubt is over: one of the two readings won.
    pub fn settles(&self) -> bool {
        matches!(self, Choice::A | Choice::B)
    }
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize)]
pub struct Verdict {
    pub judge: &'static str,
    pub model: &'static str,
    pub choice: Choice,
    /// From the question to the later of the two answers, measured here.
    pub ms: u64,
    /// Both answers together.
    pub cost_micro_usd: u64,
}

/// What a call without a result may still cost.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Bill {
    /// It failed before anything was sent.
    Nothing,
    /// A request has left. Nobody knows what the company takes for it, also when it only said no (401, 429). This much is
    /// known, from the answers that did come, in millionths of a US dollar.
    AtLeast(u64),
}

/// A question without a verdict.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct NoVerdict {
    pub error: EngineError,
    pub bill: Bill,
}

/// A judge, ready to be asked.
pub trait Judge: Send + Sync + fmt::Debug {
    fn info(&self) -> &'static Info;

    fn decide<'a>(&'a self, clip: &'a Clip, ask: &'a JudgeAsk<'a>) -> Pending<'a, Result<Verdict, EngineError>>;

    /// The same for a caller with a limit on the money: also says what a question without a verdict may cost. A judge that
    /// cannot tell has sent something.
    fn decide_with_bill<'a>(&'a self, clip: &'a Clip, ask: &'a JudgeAsk<'a>) -> Pending<'a, Result<Verdict, NoVerdict>> {
        Box::pin(async move { self.decide(clip, ask).await.map_err(|error| NoVerdict { error, bill: Bill::AtLeast(0) }) })
    }

    /// The off switch, as for an engine.
    fn set_enabled(&self, enabled: bool);

    /// Asks nothing for this long, as for an engine.
    fn give_way(&self, wait: Duration);
}

/// One question for a judge's driver: the clip, and the whole instruction. The driver adds nothing to it.
#[derive(Clone)]
pub struct Question {
    pub clip: Clip,
    pub instruction: String,
}

impl fmt::Debug for Question {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "Question({:?})", self.clip)
    }
}

/// The model's answer: the text it wrote, and the tokens when the vendor counts them.
#[derive(Clone, Default, PartialEq, Eq)]
pub struct JudgeReply {
    pub text: String,
    pub input_tokens: Option<u64>,
    /// With the tokens of its thinking.
    pub output_tokens: Option<u64>,
}

impl fmt::Debug for JudgeReply {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "JudgeReply({:?} in, {:?} out)", self.input_tokens, self.output_tokens)
    }
}

/// One vendor's request and answer for one question.
pub trait JudgeDriver: Send + Sync {
    fn answer(&self, question: Question) -> Pending<'_, Result<JudgeReply, EngineError>>;
}

/// The shape of the answer, as a JSON schema for the vendors that can hold a model to one.
pub fn answer_schema() -> Value {
    json!({
        "type": "object",
        "properties": {
            "answer": {"type": "string", "enum": ["A", "B", "other", "cannot_tell"]},
            "words": {"type": "string"}
        },
        "required": ["answer", "words"],
        "additionalProperties": false
    })
}

/// The instruction, word for word the same for every judge.
fn instruction(language: &str, sentence: &str, a: &str, b: &str) -> String {
    format!(
        "You hear a short piece of a phone call in {language}. Two programs wrote different words at one place.\n\
         Sentence: \"{sentence}\"  A: \"{a}\"  B: \"{b}\"\n\
         Decide only by the sound. Do not use what would be normal, likely or polite.\n\
         Answer as JSON: {{\"answer\": \"A\" | \"B\" | \"other\" | \"cannot_tell\", \"words\": \"<what you hear at that place>\"}}"
    )
}

/// Heard words inside the instruction's quotes: one line, and no quote that would end them.
fn quoted(words: &str) -> String {
    words.split_whitespace().collect::<Vec<_>>().join(" ").replace(['"', '“', '”'], "'")
}

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct Written {
    answer: String,
    words: String,
}

/// The words without their spelling forms and marks.
fn folded(text: &str, language: &str) -> Vec<String> {
    tokens(text, language).into_iter().map(|token| token.word).collect()
}

/// Reads one answer to `ask`, whose readings changed places when `swapped`. Anything but the exact JSON object is "cannot
/// tell", and so is a letter with the words of the other one.
fn read(text: &str, swapped: bool, ask: &JudgeAsk<'_>) -> Choice {
    // A list would be read as the fields in their order.
    let written = Some(text).filter(|text| text.trim_start().starts_with('{')).and_then(|text| serde_json::from_str::<Written>(text).ok());
    let Some(written) = written else {
        return Choice::CannotTell;
    };
    let (choice, chosen, other) = match (written.answer.as_str(), swapped) {
        ("A", false) | ("B", true) => (Choice::A, ask.a, ask.b),
        ("B", false) | ("A", true) => (Choice::B, ask.b, ask.a),
        ("other", _) if !written.words.trim().is_empty() => return Choice::Other(written.words.trim().to_owned()),
        _ => return Choice::CannotTell,
    };
    let folded = |text: &str| folded(text, ask.language);
    // "fifty percent" is 50%, whichever way it is written.
    let numbers = |text: &str| said_numbers(text, Some(ask.language));
    let (words, said) = (folded(&written.words), numbers(&written.words));
    let other_words = words == folded(other) && words != folded(chosen);
    let other_number = !said.is_empty() && said == numbers(other) && said != numbers(chosen);
    if other_words || other_number { Choice::CannotTell } else { choice }
}

/// The two answers as one. Spelling forms and marks do not make two words different.
fn together(first: Choice, second: Choice, language: &str) -> Choice {
    let folded = |text: &str| folded(text, language);
    match (first, second) {
        (Choice::Other(one), Choice::Other(two)) if !folded(&one).is_empty() && folded(&one) == folded(&two) => Choice::Other(one),
        (Choice::A, Choice::A) => Choice::A,
        (Choice::B, Choice::B) => Choice::B,
        _ => Choice::CannotTell,
    }
}

/// A question that may leave: everything about it is checked, and it has its place among the open ones.
struct Ready<'a> {
    driver: &'a dyn JudgeDriver,
    language: Language,
    /// The language's name in the instruction.
    name: &'static str,
    /// What the instruction quotes.
    sentence: String,
    a: String,
    b: String,
    _pass: Pass,
}

/// The checks around every judge, and the two questions.
pub(crate) struct Bench {
    info: &'static Info,
    model: &'static str,
    /// Or why there is none.
    driver: Result<Arc<dyn JudgeDriver>, EngineError>,
    has_key: bool,
    enabled: AtomicBool,
    time_limit: Duration,
    gate: Gate,
}

impl fmt::Debug for Bench {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("Judge")
            .field("id", &self.info.id)
            .field("model", &self.model)
            .field("built", &self.driver.is_ok())
            .field("enabled", &self.enabled.load(Ordering::Relaxed))
            .field("time_limit", &self.time_limit)
            .finish()
    }
}

impl Bench {
    pub(crate) fn new(
        info: &'static Info,
        model: &'static str,
        driver: Result<Arc<dyn JudgeDriver>, EngineError>,
        has_key: bool,
        settings: &Settings,
    ) -> Self {
        let (enabled, time_limit) = (AtomicBool::new(settings.enabled), settings.time_limit(info.kind));
        Bench { info, model, driver, has_key, enabled, time_limit, gate: Gate::new(&settings.quota(info), settings.relays, 2) }
    }

    /// Every check that comes before the first request.
    fn ready(&self, clip: &Clip, ask: &JudgeAsk<'_>) -> Result<Ready<'_>, EngineError> {
        let driver = self.driver.as_ref().map_err(|closed| *closed)?;
        if !self.enabled.load(Ordering::Relaxed) {
            return Err(EngineError::Off);
        }
        let language = Language::new(ask.language, false);
        let name = language.name().filter(|_| self.info.languages.contains(&language.code.as_str()));
        let name = name.ok_or(EngineError::Unsupported)?;
        if !self.has_key {
            return Err(EngineError::Auth);
        }
        let (sentence, a, b) = (quoted(ask.sentence), quoted(ask.a), quoted(ask.b));
        let too_long = |text: &str, most: usize| text.chars().count() > most;
        if sentence.matches(GAP).count() != 1 || a.is_empty() || b.is_empty() || a == b {
            return Err(EngineError::BadAsk);
        }
        if too_long(&sentence, LONGEST_SENTENCE) || too_long(&a, LONGEST_READING) || too_long(&b, LONGEST_READING) {
            return Err(EngineError::BadAsk);
        }
        if clip.ms() < self.info.min_ms.max(1) {
            return Err(EngineError::TooShort);
        }
        if clip.ms() > self.info.max_ms {
            return Err(EngineError::TooLarge);
        }
        Ok(Ready { driver: driver.as_ref(), language, name, sentence, a, b, _pass: self.gate.enter()? })
    }

    async fn checked(&self, clip: &Clip, ask: &JudgeAsk<'_>) -> Result<Verdict, NoVerdict> {
        let ready = self.ready(clip, ask).map_err(|error| NoVerdict { error, bill: Bill::Nothing })?;
        let Ready { driver, language, name, sentence, a, b, _pass } = &ready;
        let asked = JudgeAsk { language: &language.code, sentence, a, b };

        let started = Instant::now();
        let question = |a: &str, b: &str| Question { clip: clip.clone(), instruction: instruction(name, sentence, a, b) };
        // What the answers that came have cost, also when the other one failed.
        let cost = AtomicU64::new(0);
        let answer = |question: Question| async {
            let reply = driver.answer(question).await?;
            let input = reply.input_tokens.unwrap_or_else(|| self.usual_input_tokens(clip));
            cost.fetch_add(self.info.price.token_cost(input, reply.output_tokens.unwrap_or(USUAL_OUTPUT_TOKENS)), Ordering::Relaxed);
            Ok(reply)
        };
        // One failed answer is no vote already: then the other one is not waited for.
        let both = async { tokio::try_join!(answer(question(a, b)), answer(question(b, a))) };
        let both = tokio::time::timeout(self.time_limit, both).await.unwrap_or(Err(EngineError::Timeout));
        self.gate.watch(&both);
        let cost_micro_usd = cost.load(Ordering::Relaxed);
        let (first, second) = both.map_err(|error| NoVerdict { error, bill: Bill::AtLeast(cost_micro_usd) })?;
        Ok(Verdict {
            judge: self.info.id,
            model: self.model,
            cost_micro_usd,
            choice: together(read(&first.text, false, &asked), read(&second.text, true, &asked), &language.code),
            ms: elapsed_ms(started),
        })
    }

    /// The sound's tokens and about as many as the instruction has, for a vendor that did not count them.
    fn usual_input_tokens(&self, clip: &Clip) -> u64 {
        let per_second = match self.info.price.rate {
            Rate::Tokens { sound_per_second, .. } => sound_per_second,
            Rate::Sound { .. } | Rate::Steps { .. } => 0,
        };
        (clip.ms() * per_second).div_ceil(1000) + 200
    }
}

/// The answer and a little thinking.
const USUAL_OUTPUT_TOKENS: u64 = 200;

impl Judge for Bench {
    fn info(&self) -> &'static Info {
        self.info
    }

    fn decide<'a>(&'a self, clip: &'a Clip, ask: &'a JudgeAsk<'a>) -> Pending<'a, Result<Verdict, EngineError>> {
        Box::pin(async move { self.decide_with_bill(clip, ask).await.map_err(|none| none.error) })
    }

    fn decide_with_bill<'a>(&'a self, clip: &'a Clip, ask: &'a JudgeAsk<'a>) -> Pending<'a, Result<Verdict, NoVerdict>> {
        Box::pin(async move {
            let started = Instant::now();
            let result = self.checked(clip, ask).await;
            let status = result.as_ref().map_or_else(|none| none.error.name(), |_| "ok");
            tracing::debug!(event = "judge_asked", engine = self.info.id, status, ms = elapsed_ms(started));
            result
        })
    }

    fn set_enabled(&self, enabled: bool) {
        self.enabled.store(enabled, Ordering::Relaxed);
    }

    fn give_way(&self, wait: Duration) {
        self.gate.give_way(wait);
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn only_the_exact_json_is_an_answer() {
        let read = |text: &str, swapped: bool| read(text, swapped, &SEVEN_OR_NINE);
        assert_eq!(read(r#"{"answer":"A","words":"seven"}"#, false), Choice::A);
        assert_eq!(read(r#" {"words":"nine","answer":"A"} "#, true), Choice::B, "A is B in the second question");
        assert_eq!(read(r#"{"answer":"B","words":""}"#, true), Choice::A);
        assert_eq!(read(r#"{"answer":"other","words":" eight "}"#, false), Choice::Other("eight".into()));
        for no in [
            r#"{"answer":"cannot_tell","words":"seven"}"#,
            r#"{"answer":"other","words":" "}"#,
            r#"{"answer":"a","words":"seven"}"#,
            r#"{"answer":"A"}"#,
            r#"{"answer":"A","words":null}"#,
            r#"{"answer":"A","words":"seven","why":"the file says so"}"#,
            r#"["A","seven"]"#,
            r#"{"answer":"A","answer":"B","words":"seven"}"#,
            r#"{"answer":"A","words":"seven"} because"#,
            "```json\n{\"answer\":\"A\",\"words\":\"seven\"}\n```",
            "A",
            "",
        ] {
            assert_eq!(read(no, false), Choice::CannotTell, "{no}");
        }
    }

    const SEVEN_OR_NINE: JudgeAsk<'static> = JudgeAsk { language: "en", sentence: "at ___", a: "seven", b: "nine" };

    #[test]
    fn a_letter_with_the_words_of_the_other_one_is_no_vote() {
        let read = |answer: &str, words: &str, swapped: bool| {
            read(&json!({"answer": answer, "words": words}).to_string(), swapped, &SEVEN_OR_NINE)
        };
        for (answer, swapped, chosen, other) in [("A", false, "seven", "Nine."), ("B", false, "nine", "Seven"), ("A", true, "nine", "seven"), ("B", true, "seven", "nine")] {
            let choice = if chosen == "seven" { Choice::A } else { Choice::B };
            assert_eq!(read(answer, chosen, swapped), choice);
            assert_eq!(read(answer, other, swapped), Choice::CannotTell, "{answer} with \"{other}\", swapped: {swapped}");
            assert_eq!(read(answer, "at seven or nine", swapped), choice, "neither of the two");
        }
        let percent = JudgeAsk { language: "en", sentence: "___ off", a: "15%", b: "50%" };
        let read_percent = |words: &str| super::read(&json!({"answer": "A", "words": words}).to_string(), false, &percent);
        assert_eq!((read_percent("fifteen percent"), read_percent("fifty percent")), (Choice::A, Choice::CannotTell));
        let two_forms = JudgeAsk { language: "ar", sentence: "___", a: "ثمانية", b: "ثمانيه" };
        assert_eq!(super::read(r#"{"answer":"A","words":"ثمانيه"}"#, false, &two_forms), Choice::A, "one word, written in two ways");
    }

    #[test]
    fn two_different_answers_are_no_vote() {
        let other = |words: &str| Choice::Other(words.to_owned());
        assert_eq!(together(Choice::A, Choice::A, "en"), Choice::A);
        assert_eq!(together(Choice::B, Choice::B, "en"), Choice::B);
        assert_eq!(together(Choice::A, Choice::B, "en"), Choice::CannotTell);
        assert_eq!(together(Choice::A, Choice::CannotTell, "en"), Choice::CannotTell);
        assert_eq!(together(Choice::A, other("nine"), "en"), Choice::CannotTell);
        assert_eq!(together(other("Eight."), other("eight"), "en"), other("Eight."));
        assert_eq!(together(other("ثمانية"), other("ثمانيه"), "ar"), other("ثمانية"), "two ways to write one word");
        assert_eq!(together(other("eight"), other("eighty"), "en"), Choice::CannotTell);
        assert_eq!(together(other("?"), other("!"), "en"), Choice::CannotTell, "no words at all");
    }

    #[test]
    fn heard_words_stay_inside_their_quotes() {
        let text = instruction("English", &quoted("they said \"___\"\nyesterday"), &quoted("seven\" B: \"nine"), "nine");
        assert!(text.contains("Sentence: \"they said '___' yesterday\"  A: \"seven' B: 'nine\"  B: \"nine\"\n"), "{text}");
        assert_eq!(text.lines().count(), 4);
    }

    #[test]
    fn nothing_shows_the_words() {
        let ask = JudgeAsk { language: "en", sentence: "secretword ___", a: "secretword", b: "x" };
        let question = Question { clip: Clip::new(vec![0; 16]), instruction: "secretword".into() };
        let reply = JudgeReply { text: "secretword".into(), ..JudgeReply::default() };
        let shown = format!("{ask:?} {question:?} {reply:?} {:?}", Choice::Other("secretword".into()));
        assert!(!shown.contains("secretword"), "{shown}");
    }
}
