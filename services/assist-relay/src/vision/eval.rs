//! The screen-help golden sets (plan CA-C2 and CA-C3): 10 "explain this page" cases and 20 coding tasks
//! (`eval/screen/*.json`), with synthetic pictures (`eval/screen/frames`, made by `tools/screen-frames.sh`). Each case is
//! replayed through a real relay session with `screen_help`, and its answer is linted (`lint.rs`) and its code checked
//! in the sandbox where cheap (`sandbox.rs`).
//!
//! In CI the models are mocked and every answer scripted: each case's reference must pass everything, and each bad
//! answer must fail exactly the problems it names (so the set, the relay's clean-up, the lint and the sandbox are
//! checked without a model). A live run asks the real models and reports what they answer.

use std::collections::{BTreeMap, BTreeSet};
use std::path::{Path, PathBuf};
use std::sync::Arc;
use std::time::Duration;

use base64::Engine as _;
use base64::engine::general_purpose::STANDARD;
use serde::Deserialize;
use serde_json::{Value, json};
use tokio::sync::mpsc;
use tokio::time::Instant;

use super::lint::{Expectation, Need, NextStep, Problem, lint};
use super::sandbox::{Checked, check};
use super::{Intent, ScreenAnswer, ScreenOf};
use crate::auth::{AUDIENCE, BudgetClaim, Claims};
use crate::config::{MockLatency, RelayConfig, Secret, Shared};
use crate::domain::{Channel, Mode, Plan, ProviderKind};
use crate::internal::NoReports;
use crate::pack::Pack;
use crate::protocol::{Brief, ClientMessage};
use crate::provider::{MockBehavior, MockProvider, MockStats, Providers};
use crate::server::AppState;
use crate::session::{Inbound, Outbound};
use crate::telemetry::Recorder;
use crate::time::unix_now;

/// Which golden set a case belongs to.
#[derive(Debug, Clone, Copy, PartialEq, Eq, PartialOrd, Ord, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Set {
    /// CA-C2: explain a page, a file or a repo on screen.
    Explain,
    /// CA-C3 and the answer side of CA-C4: new code, or a change to the code on screen.
    Coding,
}

#[derive(Debug, Clone, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct CaseTurn {
    pub channel: Channel,
    pub text: String,
    #[serde(default)]
    pub start_ms: Option<u64>,
}

#[derive(Debug, Clone, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct CaseFrame {
    /// Relative to the case's folder.
    pub file: String,
    pub source: String,
    #[serde(default)]
    pub screen_of: ScreenOf,
}

#[derive(Debug, Clone, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct CaseExpect {
    pub intent: Intent,
    #[serde(default)]
    pub code: Need,
    #[serde(default)]
    pub min_blocks: usize,
    #[serde(default)]
    pub language: Option<String>,
    #[serde(default)]
    pub next: NextStep,
}

/// The sandbox for a case's code: every block in a checkable language, SQL on these tables.
#[derive(Debug, Clone, Default, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct CaseSandbox {
    #[serde(default)]
    pub sql_setup: Option<String>,
}

#[derive(Debug, Clone, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct BadAnswer {
    pub answer: String,
    /// Exactly the problems it must show after the relay's clean-up (none: the relay fixes it).
    pub fails: Vec<Problem>,
    #[serde(default)]
    pub why: String,
}

#[derive(Debug, Clone, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct ScreenCase {
    pub id: String,
    pub title: String,
    pub set: Set,
    pub question: String,
    /// What the app sends (`auto` lets the relay decide).
    #[serde(default)]
    pub intent: Intent,
    #[serde(default)]
    pub brief: Option<Brief>,
    #[serde(default)]
    pub transcript: Vec<CaseTurn>,
    #[serde(default)]
    pub frame: Option<CaseFrame>,
    /// Every file name the picture shows (and the question or the call names): what an answer may use.
    #[serde(default)]
    pub visible_files: Vec<String>,
    pub expect: CaseExpect,
    #[serde(default)]
    pub sandbox: Option<CaseSandbox>,
    /// A model answer (the labelled shape) that passes everything.
    pub reference: String,
    #[serde(default)]
    pub bad: Vec<BadAnswer>,
}

impl ScreenCase {
    pub fn expectation(&self) -> Expectation {
        Expectation {
            intent: self.expect.intent,
            code: self.expect.code,
            min_blocks: self.expect.min_blocks,
            language: self.expect.language.clone(),
            next: self.expect.next.clone(),
            // What the picture shows, and what the question or the call names.
            allowed_files: self
                .visible_files
                .iter()
                .cloned()
                .chain(super::file_names(&self.question))
                .chain(self.transcript.iter().flat_map(|t| super::file_names(&t.text)))
                .collect(),
        }
    }
}

/// Every case in `dir` (`*.json`), by file name.
pub fn load_dir(dir: &Path) -> Result<Vec<ScreenCase>, String> {
    let mut paths: Vec<PathBuf> = std::fs::read_dir(dir)
        .map_err(|e| format!("{}: {e}", dir.display()))?
        .filter_map(|entry| entry.ok().map(|e| e.path()))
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

/// The set's own rules: unique ids, 10 explain cases and 20 coding tasks, every picture readable, every scenario
/// there (a change, new code without a picture, a next step to open, a scroll, a shared screen, the chatbot).
pub fn validate(cases: &[ScreenCase], dir: &Path) -> Vec<String> {
    let mut problems = Vec::new();
    let mut ids = BTreeSet::new();
    for case in cases {
        if !ids.insert(case.id.clone()) {
            problems.push(format!("{}: the id is used twice", case.id));
        }
        if let Some(frame) = &case.frame {
            match std::fs::read(dir.join(&frame.file)) {
                Ok(bytes) => {
                    let data = super::FrameData {
                        media_type: "image/png".into(),
                        data: STANDARD.encode(bytes),
                        width: None,
                        height: None,
                        source: frame.source.clone(),
                        screen_of: frame.screen_of,
                    };
                    if let Err(reason) = super::image::decode(&data, &super::ScreenHelpConfig::default()) {
                        problems.push(format!("{}: {}: {reason}", case.id, frame.file));
                    }
                }
                Err(e) => problems.push(format!("{}: {}: {e}", case.id, frame.file)),
            }
        }
        if case.expect.intent == Intent::Change && case.frame.is_none() {
            problems.push(format!("{}: a change needs a picture of the code", case.id));
        }
        for bad in &case.bad {
            if bad.why.trim().is_empty() {
                problems.push(format!("{}: a bad answer says why it is bad", case.id));
            }
        }
    }
    let count = |set: Set| cases.iter().filter(|c| c.set == set).count();
    if count(Set::Explain) != 10 {
        problems.push(format!("the explain set has {} cases, not 10", count(Set::Explain)));
    }
    if count(Set::Coding) != 20 {
        problems.push(format!("the coding set has {} tasks, not 20", count(Set::Coding)));
    }
    let any = |f: &dyn Fn(&ScreenCase) -> bool| cases.iter().any(f);
    let scenarios: [(&str, bool); 7] = [
        ("a change on screen", any(&|c| c.expect.intent == Intent::Change)),
        ("new code without a picture", any(&|c| c.expect.intent == Intent::Write && c.frame.is_none())),
        ("a next step to open", any(&|c| matches!(c.expect.next, NextStep::Open(_)))),
        ("a scroll", any(&|c| c.expect.next == NextStep::Scroll)),
        ("the other side's shared screen", any(&|c| c.frame.as_ref().is_some_and(|f| f.screen_of == ScreenOf::Other))),
        ("several files", any(&|c| c.expect.min_blocks >= 3)),
        ("a sandbox check", any(&|c| c.sandbox.is_some())),
    ];
    for (name, there) in scenarios {
        if !there {
            problems.push(format!("the set has no case for {name}"));
        }
    }
    problems
}

/// How a run talks to the models.
enum Models {
    Scripted(Arc<MockProvider>),
    Live,
}

impl std::fmt::Debug for Models {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.write_str(match self {
            Models::Scripted(_) => "Scripted",
            Models::Live => "Live",
        })
    }
}

/// What one case's answer came to.
#[derive(Debug, Clone)]
pub struct CaseRun {
    pub answer: Option<ScreenAnswer>,
    pub model: String,
    /// From the request to the answer on the card.
    pub answer_ms: Option<f64>,
    pub cost_usd: f64,
    /// Lint and sandbox findings.
    pub problems: BTreeSet<Problem>,
    /// Why the sandbox failed, per block.
    pub notes: Vec<String>,
    /// What went wrong outside the answer (no answer, an error).
    pub error: Option<String>,
}

#[derive(Debug)]
pub struct ScreenRunner {
    state: AppState,
    models: Models,
    dir: PathBuf,
    pub plan: Plan,
    pub mode: Mode,
    /// Ask each case as a screen Go deeper.
    pub deeper: bool,
    pub wait: Duration,
}

fn state(config: &RelayConfig, providers: Providers) -> AppState {
    let secret: String =
        (0..4).map(|i| format!("{:016x}", std::hash::BuildHasher::hash_one(&std::collections::hash_map::RandomState::new(), i))).collect();
    crate::app_state(crate::Parts {
        config: Arc::new(Shared::new(config.clone())),
        pack: Pack::built_in(),
        providers,
        telemetry: Arc::new(Recorder::default()),
        reports: Arc::new(NoReports),
        secrets: vec![Secret::new(secret)],
        issuer: "echoledger".into(),
    })
}

impl ScreenRunner {
    /// CI: the mocked models, nearly instant, every answer scripted.
    pub fn scripted(dir: &Path) -> ScreenRunner {
        let mut config = RelayConfig::built_in();
        for spec in config.models.values_mut() {
            spec.mock = MockLatency { first_token_ms: 1, token_ms: 0 };
        }
        config.background.facts_every_finals = u32::MAX;
        config.background.summary_every_secs = u64::MAX / 4;
        config.screen_help.min_gap_ms = 0;
        let (providers, mocks) = Providers::mock(&config, Arc::new(MockStats::default()));
        ScreenRunner {
            state: state(&config, providers),
            models: Models::Scripted(mocks[&ProviderKind::Anthropic].clone()),
            dir: dir.to_owned(),
            plan: Plan::Ultra,
            mode: Mode::Balanced,
            deeper: false,
            wait: Duration::from_secs(10),
        }
    }

    /// The real providers (keys already in `providers`): `mode` Balanced is Standard, Fast is Light.
    pub fn live(mut config: RelayConfig, providers: Providers, dir: &Path, plan: Plan, mode: Mode) -> ScreenRunner {
        config.background.facts_every_finals = u32::MAX;
        config.background.summary_every_secs = u64::MAX / 4;
        config.screen_help.min_gap_ms = 0;
        ScreenRunner { state: state(&config, providers), models: Models::Live, dir: dir.to_owned(), plan, mode, deeper: false, wait: Duration::from_secs(90) }
    }

    fn claims(&self, case: &ScreenCase) -> Claims {
        let now = unix_now();
        let config = RelayConfig::built_in();
        Claims {
            iss: "echoledger".into(),
            aud: AUDIENCE.into(),
            sub: "screen-eval".into(),
            ws: None,
            sid: format!("screen-eval-{}-{now}-{}", case.id, std::process::id()),
            plan: self.plan,
            modes: Mode::LADDER.into_iter().filter(|m| self.plan.allows(*m)).collect(),
            models: config.models.keys().cloned().collect(),
            budget: BudgetClaim { seconds_left: 36_000, cents_left: 100_000, light_at_cents: None },
            practice: false,
            screen_looks_left: Some(1000),
            tiers: None,
            deeper_left: None,
            grace_left_secs: None,
            features: None,
            iat: now,
            exp: now + 900,
            jti: Some(format!("screen-eval-{}", case.id)),
            role: None,
        }
    }

    /// One case, with `script` as the model's answer in CI.
    pub async fn run_case(&self, case: &ScreenCase, script: Option<&str>) -> CaseRun {
        let mut run = CaseRun { answer: None, model: String::new(), answer_ms: None, cost_usd: 0.0, problems: BTreeSet::new(), notes: Vec::new(), error: None };
        let (out_tx, mut out) = mpsc::channel::<Outbound>(1024);
        let (inbound, in_rx) = mpsc::channel::<Inbound>(64);
        if self.state.registry.connect(self.claims(case), out_tx, in_rx).is_err() {
            run.error = Some("the session did not start".into());
            return run;
        }
        let mut seq = 0u64;
        let mut send = |message: Value| {
            seq += 1;
            let inbound = inbound.clone();
            let seq = seq;
            async move {
                match serde_json::from_value::<ClientMessage>(message) {
                    Ok(message) => inbound.send(Inbound { message, seq: Some(seq), received_at: Instant::now() }).await.is_ok(),
                    Err(_) => false,
                }
            }
        };
        let brief = case.brief.clone().unwrap_or_default();
        // Paused: the call's lines start no suggestion of their own, so the script is the screen answer's.
        send(json!({"type": "context_update",
            "brief": {"meeting_type": brief.meeting_type, "title": brief.title, "counterpart": brief.counterpart,
                      "company": brief.company, "goals": brief.goals, "done": brief.done, "not_done": brief.not_done,
                      "to_discuss": brief.to_discuss, "instructions": brief.instructions},
            "settings": {"mode": self.mode, "assist": "paused"}}))
        .await;
        for (i, turn) in case.transcript.iter().enumerate() {
            let channel = if turn.channel == Channel::Me { "me" } else { "other" };
            send(json!({"type": "turn_final", "turn_id": format!("t-{i}"), "channel": channel, "text": turn.text,
                        "start_ms": turn.start_ms.unwrap_or(1000 * (i as u64 + 1))}))
            .await;
        }
        let mut request = json!({"type": "screen_help", "question": case.question, "intent": case.intent, "deeper": self.deeper});
        if let Some(frame) = &case.frame {
            let bytes = match std::fs::read(self.dir.join(&frame.file)) {
                Ok(bytes) => bytes,
                Err(e) => {
                    run.error = Some(format!("{}: {e}", frame.file));
                    return run;
                }
            };
            let media_type = if frame.file.ends_with(".png") { "image/png" } else { "image/jpeg" };
            request["frame"] = json!({"media_type": media_type, "data": STANDARD.encode(bytes), "source": frame.source,
                                      "screen_of": frame.screen_of});
        }
        if let (Models::Scripted(mock), Some(script)) = (&self.models, script) {
            mock.push(MockBehavior::Reply(script.to_owned()));
        }
        send(request).await;
        let deadline = Instant::now() + self.wait;
        loop {
            let Ok(Some(message)) = tokio::time::timeout_at(deadline, out.recv()).await else {
                run.error.get_or_insert_with(|| "no answer in time".into());
                break;
            };
            let Outbound::Message(message) = message else { continue };
            let value = serde_json::to_value(&message).unwrap_or(Value::Null);
            match value["type"].as_str() {
                Some("screen_answer") => run.answer = serde_json::from_value(value).ok(),
                Some("suggestion_end") => {
                    run.model = value["model"].as_str().unwrap_or_default().to_owned();
                    run.answer_ms = value["latency"]["end_of_turn_to_first_token_ms"].as_f64();
                    run.cost_usd = value["usage"]["cost_usd"].as_f64().unwrap_or(0.0);
                    break;
                }
                Some("error") => {
                    run.error = Some(format!("{}: {}", value["code"].as_str().unwrap_or("?"), value["message"].as_str().unwrap_or("")));
                    if value["suggestion_id"].is_string() || value["in_reply_to"].is_u64() {
                        break;
                    }
                }
                _ => {}
            }
        }
        drop(send);
        match &run.answer {
            Some(answer) => {
                run.problems = lint(answer, &case.expectation());
                if let Some(sandbox) = &case.sandbox {
                    for (i, block) in answer.code.iter().enumerate() {
                        if let Checked::Failed(why) = check(&block.language, &block.code, sandbox.sql_setup.as_deref()) {
                            run.problems.insert(Problem::Sandbox);
                            run.notes.push(format!("block {} ({}): {why}", i + 1, block.language));
                        }
                    }
                }
            }
            None => {
                run.error.get_or_insert_with(|| "no screen_answer".into());
            }
        }
        run
    }
}

fn names(problems: &BTreeSet<Problem>) -> String {
    if problems.is_empty() { "none".into() } else { problems.iter().map(|p| p.as_str()).collect::<Vec<_>>().join(", ") }
}

/// CI: the set is valid, each reference passes, each bad answer fails exactly as named. The problems found.
pub async fn ci_check(dir: &Path) -> Result<(usize, usize, Vec<String>), String> {
    let cases = load_dir(dir)?;
    let mut problems = validate(&cases, dir);
    let runner = ScreenRunner::scripted(dir);
    let mut bad_answers = 0;
    for case in &cases {
        let reference = runner.run_case(case, Some(&case.reference)).await;
        if let Some(error) = &reference.error {
            problems.push(format!("{}: the reference: {error}", case.id));
        } else if !reference.problems.is_empty() {
            problems.push(format!("{}: the reference fails: {} {}", case.id, names(&reference.problems), reference.notes.join("; ")));
        }
        for (i, bad) in case.bad.iter().enumerate() {
            bad_answers += 1;
            let run = runner.run_case(case, Some(&bad.answer)).await;
            let expected: BTreeSet<Problem> = bad.fails.iter().copied().collect();
            if run.error.is_some() || run.problems != expected {
                problems.push(format!(
                    "{}: bad answer {} should fail {} but fails {}{}",
                    case.id,
                    i + 1,
                    names(&expected),
                    names(&run.problems),
                    run.error.map(|e| format!(" ({e})")).unwrap_or_default()
                ));
            }
        }
    }
    Ok((cases.len(), bad_answers, problems))
}

/// A live run's report (markdown): per case, the model, the time to the answer, the cost and the problems; then each
/// set's pass rate, the median time and the mean cost per look.
pub fn report(cases: &[ScreenCase], runs: &[CaseRun]) -> (String, bool) {
    let mut text = String::from("| Case | Set | Model | Answer (s) | Cost (USD) | Problems |\n|---|---|---|---|---|---|\n");
    let mut by_set: BTreeMap<Set, (usize, usize)> = BTreeMap::new();
    let mut times = Vec::new();
    let mut costs = Vec::new();
    for (case, run) in cases.iter().zip(runs) {
        let passed = run.error.is_none() && run.problems.is_empty();
        let entry = by_set.entry(case.set).or_default();
        entry.1 += 1;
        if passed {
            entry.0 += 1;
        }
        if let Some(ms) = run.answer_ms {
            times.push(ms);
        }
        if case.frame.is_some() {
            costs.push(run.cost_usd);
        }
        let problems = match &run.error {
            Some(error) => format!("error: {error}"),
            None => format!("{}{}", names(&run.problems), if run.notes.is_empty() { String::new() } else { format!(" ({})", run.notes.join("; ")) }),
        };
        text.push_str(&format!(
            "| {} | {:?} | {} | {} | {:.4} | {} |\n",
            case.id,
            case.set,
            run.model,
            run.answer_ms.map_or("-".into(), |ms| format!("{:.1}", ms / 1000.0)),
            run.cost_usd,
            problems
        ));
    }
    times.sort_by(f64::total_cmp);
    let median = times.get(times.len() / 2).copied();
    let mean_cost = if costs.is_empty() { 0.0 } else { costs.iter().sum::<f64>() / costs.len() as f64 };
    text.push_str("\n| Set | Passed |\n|---|---|\n");
    let mut all_pass = true;
    for (set, (passed, total)) in &by_set {
        all_pass &= passed == total;
        text.push_str(&format!("| {set:?} | {passed} of {total} |\n"));
    }
    text.push_str(&format!(
        "\nMedian time to the answer: {}. Mean cost of one look: {mean_cost:.4} USD.\n",
        median.map_or("-".into(), |ms| format!("{:.1} s", ms / 1000.0))
    ));
    (text, all_pass)
}
