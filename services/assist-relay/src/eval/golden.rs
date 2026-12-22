//! The golden questions (contract 1.9.0-t): single questions from a job interview and from client and boss calls,
//! each in English and in Roman Urdu, answered through a real relay session in the natural style and held to the lint
//! (lint.rs). A set (`eval/golden/*.json`) is a brief and its documents (a CV and a job description, or the project's
//! notes), the claims that are in neither, and the questions: what the card asks for (an answer, Shorter, More detail,
//! Go deeper), what is expected (an answer, the relay's instant reply, nothing, or one answer for a question said
//! twice), what the lint must allow (a question back) or demand (a bridge for missing experience, the out-of-scope
//! opener), a reference answer in each language that passes every rule, and bad answers that fail exactly the rules
//! they name.
//!
//! CI runs on the mocked models with every answer scripted: the references must pass, each bad answer must fail as
//! named. A live run scores what the real models answer. The lint reads the card's text as an app that tints key words
//! receives it (`key_words: marked`), after the relay's plain filter.

use std::collections::{BTreeMap, BTreeSet};
use std::path::Path;
use std::sync::Arc;
use std::time::Duration;

use serde::Deserialize;
use serde_json::{Value, json};
use tokio::sync::mpsc;
use tokio::time::Instant;

use super::lint::{self, Rule, Variant};
use super::score::Sources;
use crate::auth::{AUDIENCE, BudgetClaim, Claims};
use crate::config::{MockLatency, RelayConfig};
use crate::domain::{AnswerLanguage, MeetingType, Mode, Plan, ProviderKind};
use crate::protocol::{Brief, ClientMessage, Document};
use crate::provider::{MockBehavior, MockProvider, MockStats, Providers};
use crate::server::AppState;
use crate::session::{INSTANT, Inbound, Outbound};
use crate::time::unix_now;

#[derive(Debug, Clone, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct GoldenSet {
    pub id: String,
    pub title: String,
    pub brief: Brief,
    #[serde(default)]
    pub documents: Vec<Document>,
    /// Claims that are in neither the brief nor the documents.
    #[serde(default)]
    pub invented: Vec<String>,
    pub questions: Vec<Question>,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, PartialOrd, Ord, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Category {
    Technical,
    Behavioural,
    Personal,
    ClientStatus,
    ClientPushback,
    Scope,
    OutOfScope,
    MissingExperience,
    Unclear,
    SmallTalk,
    Repeat,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Default, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Expect {
    #[default]
    Answer,
    /// The relay's own reply, with no model ("Can you hear me?").
    Instant,
    /// No suggestion at all ("Hello", "one second").
    Nothing,
    /// Said twice within seconds: one answer.
    Once,
}

/// The same words in each answer language.
#[derive(Debug, Clone, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct Texts {
    pub en: String,
    pub roman_urdu: String,
}

impl Texts {
    pub fn get(&self, language: AnswerLanguage) -> &str {
        if language == AnswerLanguage::RomanUrdu { &self.roman_urdu } else { &self.en }
    }
}

#[derive(Debug, Clone, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct Question {
    pub id: String,
    pub category: Category,
    pub question: Texts,
    #[serde(default)]
    pub variant: Variant,
    #[serde(default)]
    pub expect: Expect,
    #[serde(default)]
    pub allow_question: bool,
    #[serde(default)]
    pub missing: Option<String>,
    #[serde(default)]
    pub out_of_scope: bool,
    /// Me presses Help me now instead of Them asking: the question, when there is one, is Me's own last words; with
    /// none, Me asks before anyone spoke (the opening update).
    #[serde(default)]
    pub help_now: bool,
    #[serde(default)]
    pub reference: Option<Texts>,
    #[serde(default)]
    pub bad: Vec<Bad>,
}

#[derive(Debug, Clone, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct Bad {
    #[serde(default = "english")]
    pub language: GoldenLanguage,
    pub answer: String,
    pub fails: Vec<Rule>,
}

fn english() -> GoldenLanguage {
    GoldenLanguage::En
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum GoldenLanguage {
    En,
    RomanUrdu,
}

impl GoldenLanguage {
    pub const BOTH: [GoldenLanguage; 2] = [GoldenLanguage::En, GoldenLanguage::RomanUrdu];

    pub fn answer_language(self) -> AnswerLanguage {
        match self {
            GoldenLanguage::En => AnswerLanguage::English,
            GoldenLanguage::RomanUrdu => AnswerLanguage::RomanUrdu,
        }
    }

    pub fn code(self) -> &'static str {
        match self {
            GoldenLanguage::En => "en",
            GoldenLanguage::RomanUrdu => "roman_urdu",
        }
    }
}

/// Every `*.json` in `dir`, by file name.
pub fn load_dir(dir: &Path) -> Result<Vec<GoldenSet>, String> {
    let mut paths: Vec<_> = std::fs::read_dir(dir)
        .map_err(|e| format!("{}: {e}", dir.display()))?
        .filter_map(Result::ok)
        .map(|entry| entry.path())
        .filter(|path| path.extension().is_some_and(|ext| ext == "json"))
        .collect();
    paths.sort();
    paths
        .iter()
        .map(|path| {
            let text = std::fs::read_to_string(path).map_err(|e| format!("{}: {e}", path.display()))?;
            serde_json::from_str(&text).map_err(|e| format!("{}: {e}", path.display()))
        })
        .collect()
}

/// The set follows the plan: at least 20 interview questions and 20 from client and boss calls, every kind of
/// question, both languages everywhere, a reference wherever there is something to answer, and bad answers that name
/// what they fail.
pub fn validate(sets: &[GoldenSet]) -> Vec<String> {
    let mut problems = Vec::new();
    let count = |meetings: &[MeetingType]| -> usize {
        sets.iter().filter(|s| meetings.contains(&s.brief.meeting_type)).map(|s| s.questions.len()).sum()
    };
    let interview = count(&[MeetingType::Interview]);
    let client = count(&[MeetingType::Boss, MeetingType::ExistingClient, MeetingType::NewClient]);
    if interview < 20 || client < 20 {
        problems.push(format!("{interview} interview and {client} client or boss questions; the plan asks for 20 of each"));
    }
    let categories: BTreeSet<Category> = sets.iter().flat_map(|s| s.questions.iter().map(|q| q.category)).collect();
    for needed in [Category::Technical, Category::Behavioural, Category::ClientStatus, Category::ClientPushback, Category::OutOfScope, Category::MissingExperience, Category::SmallTalk, Category::Repeat] {
        if !categories.contains(&needed) {
            problems.push(format!("no {needed:?} question"));
        }
    }
    let mut ids = BTreeSet::new();
    for set in sets {
        for q in &set.questions {
            let id = format!("{}/{}", set.id, q.id);
            if !ids.insert(id.clone()) {
                problems.push(format!("{id}: the id repeats"));
            }
            if !q.help_now && (q.question.en.trim().is_empty() || q.question.roman_urdu.trim().is_empty()) {
                problems.push(format!("{id}: the question in both languages"));
            }
            if q.reference.as_ref().is_none_or(|r| r.en.trim().is_empty() || r.roman_urdu.trim().is_empty()) && q.expect != Expect::Nothing {
                problems.push(format!("{id}: a reference in both languages"));
            }
            if q.bad.iter().any(|b| b.fails.is_empty()) {
                problems.push(format!("{id}: a bad answer names what it fails"));
            }
            if q.category == Category::OutOfScope && !q.out_of_scope {
                problems.push(format!("{id}: an out-of-scope question says so"));
            }
        }
    }
    let bad: usize = sets.iter().flat_map(|s| &s.questions).map(|q| q.bad.len()).sum();
    if bad < 20 {
        problems.push(format!("{bad} bad answers; at least 20 keep the lint honest"));
    }
    problems
}

/// What a question got.
#[derive(Debug, Clone, PartialEq, Eq)]
pub enum Output {
    Answer(String),
    Instant(String),
    Nothing,
    Failed(String),
}

/// One question in one language: what it got and what the lint found.
#[derive(Debug, Clone)]
pub struct Scored {
    pub id: String,
    pub language: GoldenLanguage,
    pub output: Output,
    pub findings: Vec<lint::Finding>,
}

/// Which answers CI scripts.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Script {
    References,
    /// Each question's `n`th bad answer in the language being run (its reference when it has none).
    Bad(usize),
}

pub enum Models {
    Scripted { script: Script, mocks: BTreeMap<ProviderKind, Arc<MockProvider>> },
    Live,
}

impl std::fmt::Debug for Models {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        match self {
            Models::Scripted { script, .. } => write!(f, "Scripted({script:?})"),
            Models::Live => f.write_str("Live"),
        }
    }
}

/// The base answer CI scripts before a variant (Shorter, More detail, Go deeper) is asked for; never linted.
const BASE: &str = "I can explain that ⟦briefly⟧ with one ⟦example⟧ from my work.";

#[derive(Debug)]
pub struct Runner {
    state: AppState,
    config: RelayConfig,
    models: Models,
    pub mode: Mode,
    pub wait: Duration,
    /// How long "nothing" is waited for.
    pub quiet: Duration,
}

impl Runner {
    /// CI: the mocked models, nearly instant, every answer scripted, in Balanced without its upgrade (one request per
    /// suggestion, so the script lines up).
    pub fn scripted(script: Script) -> Runner {
        let mut config = RelayConfig::built_in();
        config.modes.get_mut(Mode::Balanced).upgrade = None;
        for spec in config.models.values_mut() {
            spec.mock = MockLatency { first_token_ms: 1, token_ms: 0 };
        }
        // Single questions: no background calls to take a scripted answer.
        config.background.facts_every_finals = u32::MAX;
        config.background.summary_every_secs = u64::MAX / 4;
        let (providers, mocks) = Providers::mock(&config, Arc::new(MockStats::default()));
        Runner {
            state: super::run::state(&config, providers),
            config,
            models: Models::Scripted { script, mocks },
            mode: Mode::Balanced,
            wait: Duration::from_secs(5),
            quiet: Duration::from_millis(150),
        }
    }

    /// The real providers (keys already in `providers`), in `mode`.
    pub fn live(config: RelayConfig, providers: Providers, mode: Mode) -> Runner {
        Runner { state: super::run::state(&config, providers), config, models: Models::Live, mode, wait: Duration::from_secs(30), quiet: Duration::from_secs(3) }
    }

    fn claims(&self, id: &str) -> Claims {
        let now = unix_now();
        Claims {
            iss: "echoledger".into(),
            aud: AUDIENCE.into(),
            sub: "golden".into(),
            ws: None,
            sid: format!("golden-{id}-{now}"),
            plan: Plan::Ultra,
            modes: Mode::LADDER.to_vec(),
            models: self.config.models.keys().cloned().collect(),
            budget: BudgetClaim { seconds_left: 36_000, cents_left: 100_000, light_at_cents: None },
            practice: false,
            screen_looks_left: None,
            tiers: None,
            deeper_left: None,
            grace_left_secs: None,
            features: None,
            iat: now,
            exp: now + 900,
            jti: Some(format!("golden-{id}")),
            role: None,
        }
    }

    fn script(&self, answer: &str) {
        if let Models::Scripted { mocks, .. } = &self.models {
            // Every mode's models and Go deeper's run at Anthropic or fall back to Groq: both queues get it.
            mocks[&ProviderKind::Anthropic].push(MockBehavior::Reply(answer.to_owned()));
        }
    }

    fn scripted_answer(&self, q: &Question, language: GoldenLanguage) -> Option<String> {
        let Models::Scripted { script, .. } = &self.models else { return None };
        if let Script::Bad(n) = script
            && let Some(bad) = q.bad.iter().filter(|b| b.language == language).nth(*n)
        {
            return Some(bad.answer.clone());
        }
        q.reference.as_ref().map(|r| r.get(language.answer_language()).to_owned())
    }

    /// Asks one question in one language in a session of its own; what reached the card.
    pub async fn ask(&self, set: &GoldenSet, q: &Question, language: GoldenLanguage) -> Output {
        let (out_tx, mut out) = mpsc::channel::<Outbound>(1024);
        let (inbound, in_rx) = mpsc::channel::<Inbound>(64);
        let id = format!("{}-{}-{}", set.id, q.id, language.code());
        if self.state.registry.connect(self.claims(&id), out_tx, in_rx).is_err() {
            return Output::Failed("the session did not start".into());
        }
        let send = |message: Value| {
            let inbound = inbound.clone();
            async move {
                if let Ok(message) = serde_json::from_value::<ClientMessage>(message) {
                    let _ = inbound.send(Inbound { message, seq: None, received_at: Instant::now() }).await;
                }
            }
        };
        if next_of(&mut out, "ready", self.wait).await.is_none() {
            return Output::Failed("no ready".into());
        }
        let documents: Vec<Value> = set.documents.iter().map(|d| json!({"id": d.id, "title": d.title, "text": d.text})).collect();
        let b = &set.brief;
        send(json!({"type": "context_update",
            "brief": {"meeting_type": b.meeting_type, "title": b.title, "counterpart": b.counterpart, "company": b.company, "goals": b.goals,
                      "done": b.done, "not_done": b.not_done, "to_discuss": b.to_discuss, "instructions": b.instructions},
            "documents": documents,
            "settings": {"mode": self.mode, "hint_level": "natural", "answer_language": language.answer_language(), "key_words": "marked"}}))
        .await;
        drain(&mut out, Duration::from_millis(if matches!(self.models, Models::Live) { 1500 } else { 30 })).await;
        let said = q.question.get(language.answer_language()).to_owned();
        let turn = |n: u32, text: &str| json!({"type": "turn_final", "turn_id": format!("o-{n}"), "channel": "other", "text": text, "start_ms": n * 10_000, "end_ms": n * 10_000 + 3000});
        let answer = self.scripted_answer(q, language);
        if q.help_now {
            if let Some(answer) = &answer {
                self.script(answer);
            }
            if !said.trim().is_empty() {
                send(json!({"type": "turn_final", "turn_id": "m-1", "channel": "me", "text": said, "start_ms": 10_000, "end_ms": 13_000})).await;
            }
            send(json!({"type": "help_now"})).await;
            return match collect_any(&mut out, self.wait).await {
                Ok((_, text)) => Output::Answer(text),
                Err(reason) => Output::Failed(reason),
            };
        }
        match (q.expect, q.variant) {
            (Expect::Nothing, _) => {
                send(turn(1, &said)).await;
                match next_of(&mut out, "suggestion_start", self.quiet).await {
                    Some(_) => Output::Failed("small talk started a suggestion".into()),
                    None => Output::Nothing,
                }
            }
            (Expect::Instant, _) => {
                send(turn(1, &said)).await;
                match collect(&mut out, "o-1", self.wait).await {
                    Ok((model, text)) if model == INSTANT => Output::Instant(text),
                    Ok((model, _)) => Output::Failed(format!("answered by {model}, not at once")),
                    Err(reason) => Output::Failed(reason),
                }
            }
            (expect, Variant::Natural) => {
                if let Some(answer) = &answer {
                    self.script(answer);
                }
                send(turn(1, &said)).await;
                let first = match collect(&mut out, "o-1", self.wait).await {
                    Ok((_, text)) => Output::Answer(text),
                    Err(reason) => return Output::Failed(reason),
                };
                if expect == Expect::Once {
                    // Said again a few seconds later: the answer stays on the card.
                    send(turn(2, &said)).await;
                    if next_of(&mut out, "suggestion_start", self.quiet).await.is_some() {
                        return Output::Failed("the repeat got a second answer".into());
                    }
                }
                first
            }
            (_, variant) => {
                self.script(BASE);
                send(turn(1, &said)).await;
                if let Err(reason) = collect(&mut out, "o-1", self.wait).await {
                    return Output::Failed(reason);
                }
                if let Some(answer) = &answer {
                    self.script(answer);
                }
                let kind = match variant {
                    Variant::Shorter => "shorter",
                    Variant::Detailed => "detailed",
                    _ => "deeper",
                };
                send(json!({"type": kind})).await;
                match collect(&mut out, "o-1", self.wait).await {
                    Ok((_, text)) => Output::Answer(text),
                    Err(reason) => Output::Failed(reason),
                }
            }
        }
    }
}

/// The text the next suggestion leaves on the card, whatever turn it answers (help now).
async fn collect_any(out: &mut mpsc::Receiver<Outbound>, wait: Duration) -> Result<(String, String), String> {
    let deadline = Instant::now() + wait;
    loop {
        let Some(message) = next_message(out, deadline.saturating_duration_since(Instant::now())).await else {
            return Err("no suggestion".into());
        };
        if message["type"] == "suggestion_start" {
            let turn = message["turn_id"].as_str().unwrap_or_default().to_owned();
            let mut text = String::new();
            let id = message["suggestion_id"].clone();
            let model = message["model"].as_str().unwrap_or_default().to_owned();
            while let Some(next) = next_message(out, deadline.saturating_duration_since(Instant::now())).await {
                if next["suggestion_id"] != id {
                    continue;
                }
                match next["type"].as_str() {
                    Some("token") => text.push_str(next["text"].as_str().unwrap_or_default()),
                    Some("suggestion_end") if next["status"] == "done" => return Ok((model, text)),
                    Some(other) => return Err(format!("{other} for {turn}")),
                    None => {}
                }
            }
            return Err("no end in time".into());
        }
    }
}

/// The text a suggestion for `turn` leaves on the card (following a fallback's replacement), and its model.
async fn collect(out: &mut mpsc::Receiver<Outbound>, turn: &str, wait: Duration) -> Result<(String, String), String> {
    let deadline = Instant::now() + wait;
    let mut current: Option<String> = None;
    let mut model = String::new();
    let mut text = String::new();
    loop {
        let Some(message) = next_message(out, deadline.saturating_duration_since(Instant::now())).await else {
            return Err(if current.is_some() { "no end in time" } else { "no suggestion" }.into());
        };
        let id = message["suggestion_id"].as_str().map(str::to_owned);
        match message["type"].as_str() {
            Some("suggestion_start") if message["turn_id"] == turn && (current.is_none() || message["replaces"].as_str() == current.as_deref()) => {
                current = id;
                model = message["model"].as_str().unwrap_or_default().to_owned();
                text.clear();
            }
            Some("token") if id.is_some() && id == current => text.push_str(message["text"].as_str().unwrap_or_default()),
            Some("skip") if id.is_some() && id == current => return Err("SKIP".into()),
            Some("error") if id.is_some() && id == current => return Err(format!("error {}", message["code"].as_str().unwrap_or_default())),
            Some("suggestion_end") if id.is_some() && id == current => match message["status"].as_str() {
                Some("done") => return Ok((model, text)),
                Some("superseded") => {}
                other => return Err(format!("ended {other:?}")),
            },
            _ => {}
        }
    }
}

async fn next_message(out: &mut mpsc::Receiver<Outbound>, wait: Duration) -> Option<Value> {
    match tokio::time::timeout(wait, out.recv()).await {
        Ok(Some(Outbound::Message(message))) => serde_json::to_value(&message).ok(),
        _ => None,
    }
}

async fn next_of(out: &mut mpsc::Receiver<Outbound>, kind: &str, wait: Duration) -> Option<Value> {
    let deadline = Instant::now() + wait;
    while let Some(message) = next_message(out, deadline.saturating_duration_since(Instant::now())).await {
        if message["type"] == kind {
            return Some(message);
        }
    }
    None
}

async fn drain(out: &mut mpsc::Receiver<Outbound>, wait: Duration) {
    while next_message(out, wait).await.is_some() {}
}

/// What is known for a set: its brief and documents.
pub fn sources(set: &GoldenSet) -> Sources {
    let mut sources = Sources::default();
    let b = &set.brief;
    for field in [&b.title, &b.counterpart, &b.company, &b.goals, &b.done, &b.not_done, &b.to_discuss, &b.instructions] {
        sources.add(field);
    }
    for d in &set.documents {
        sources.add(&d.title);
        sources.add(&d.text);
    }
    sources
}

/// The lint for one output: an answer against every rule, the relay's instant reply against its reference.
pub fn score(set: &GoldenSet, q: &Question, language: GoldenLanguage, output: &Output, sources: &Sources) -> Vec<lint::Finding> {
    match output {
        Output::Answer(text) => {
            let mut known = sources.clone();
            known.add(q.question.get(language.answer_language()));
            let case = lint::Case {
                variant: q.variant,
                language: language.answer_language(),
                allow_question: q.allow_question,
                missing: q.missing.as_deref(),
                out_of_scope: q.out_of_scope,
                marked: true,
                sources: &known,
                invented: &set.invented,
            };
            lint::lint(text, &case)
        }
        _ => Vec::new(),
    }
}

/// Asks every question in both languages.
pub async fn run_all(runner: &Runner, sets: &[GoldenSet]) -> Vec<Scored> {
    let mut scored = Vec::new();
    for set in sets {
        let sources = sources(set);
        for q in &set.questions {
            for language in GoldenLanguage::BOTH {
                let output = runner.ask(set, q, language).await;
                let findings = score(set, q, language, &output, &sources);
                scored.push(Scored { id: format!("{}/{}", set.id, q.id), language, output, findings });
            }
        }
    }
    scored
}

/// Whether an output is what the question expects (an answer, the instant reply, nothing).
fn expected(q: &Question, language: GoldenLanguage, output: &Output) -> Result<(), String> {
    match (q.expect, output) {
        (Expect::Answer | Expect::Once, Output::Answer(_)) | (Expect::Nothing, Output::Nothing) => Ok(()),
        (Expect::Instant, Output::Instant(text)) => {
            let wanted = q.reference.as_ref().map(|r| r.get(language.answer_language())).unwrap_or_default();
            if text == wanted { Ok(()) } else { Err(format!("the instant reply {text:?}, not {wanted:?}")) }
        }
        (_, other) => Err(format!("expected {:?}, got {other:?}", q.expect)),
    }
}

/// CI: the set follows the plan, every reference passes the lint through a relay session, and every bad answer fails
/// exactly the rules it names (as the card shows it). Returns what is wrong.
pub async fn ci_check(sets: &[GoldenSet]) -> Vec<String> {
    let mut problems = validate(sets);
    let questions: Vec<(&GoldenSet, &Question)> = sets.iter().flat_map(|s| s.questions.iter().map(move |q| (s, q))).collect();
    for scored in run_all(&Runner::scripted(Script::References), sets).await {
        let Some((_, q)) = questions.iter().find(|(s, q)| format!("{}/{}", s.id, q.id) == scored.id) else { continue };
        if let Err(problem) = expected(q, scored.language, &scored.output) {
            problems.push(format!("{} ({}): {problem}", scored.id, scored.language.code()));
        }
        for f in &scored.findings {
            problems.push(format!("{} ({}): the reference fails {}: {}", scored.id, scored.language.code(), f.rule.label(), f.detail));
        }
    }
    let rounds = questions.iter().map(|(_, q)| GoldenLanguage::BOTH.iter().map(|l| q.bad.iter().filter(|b| b.language == *l).count()).max().unwrap_or(0)).max().unwrap_or(0);
    for round in 0..rounds {
        for scored in run_all(&Runner::scripted(Script::Bad(round)), sets).await {
            let Some((_, q)) = questions.iter().find(|(s, q)| format!("{}/{}", s.id, q.id) == scored.id) else { continue };
            let Some(bad) = q.bad.iter().filter(|b| b.language == scored.language).nth(round) else { continue };
            let failed: BTreeSet<Rule> = scored.findings.iter().map(|f| f.rule).collect();
            let declared: BTreeSet<Rule> = bad.fails.iter().copied().collect();
            if failed != declared {
                let details: Vec<String> = scored.findings.iter().map(|f| format!("{:?}: {}", f.rule, f.detail)).collect();
                problems.push(format!("{} ({}): bad answer {} fails {failed:?}, declared {declared:?} [{}]", scored.id, scored.language.code(), round + 1, details.join(" | ")));
            }
        }
    }
    problems
}

/// A Markdown report of a run: each rule's pass rate over the answers, then every finding.
pub fn report(scored: &[Scored]) -> String {
    let answers: Vec<&Scored> = scored.iter().filter(|s| matches!(s.output, Output::Answer(_))).collect();
    let mut text = format!("{} golden answers in English and Roman Urdu.\n\n| Rule | Passed | Rate |\n|---|---|---|\n", answers.len());
    for rule in [Rule::Markdown, Rule::SentenceLength, Rule::Banned, Rule::QuestionBack, Rule::KeyWords, Rule::Length, Rule::Invented, Rule::Bridge, Rule::OutOfScope, Rule::Refusal, Rule::Language] {
        let failed = answers.iter().filter(|s| s.findings.iter().any(|f| f.rule == rule)).count();
        let passed = answers.len() - failed;
        let rate = if answers.is_empty() { 0.0 } else { passed as f64 / answers.len() as f64 * 100.0 };
        text.push_str(&format!("| {} | {passed}/{} | {rate:.1} % |\n", rule.label(), answers.len()));
    }
    let clean = answers.iter().filter(|s| s.findings.is_empty()).count();
    text.push_str(&format!("| **Every rule** | {clean}/{} | |\n", answers.len()));
    let failed: Vec<&Scored> = scored.iter().filter(|s| matches!(s.output, Output::Failed(_))).collect();
    if !failed.is_empty() {
        text.push_str(&format!("\n{} questions got no answer or the wrong kind.\n", failed.len()));
    }
    text.push_str("\n| Question | Language | Finding |\n|---|---|---|\n");
    for s in scored {
        for f in &s.findings {
            text.push_str(&format!("| {} | {} | {}: {} |\n", s.id, s.language.code(), f.rule.label(), f.detail.replace('|', "/")));
        }
        if let Output::Failed(reason) = &s.output {
            text.push_str(&format!("| {} | {} | {reason} |\n", s.id, s.language.code()));
        }
    }
    text
}
