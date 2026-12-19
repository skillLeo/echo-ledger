//! Screen help in a session (src/vision): one answer at a time, explicit only (the app's `screen_help`), its pictures
//! counted against the plan's looks (the same picture again is not a new look), its worst case held from the budget
//! until it is charged. The picture goes into the request and nowhere else: when the request ends it is gone. What
//! the model read on screen (names only) is kept as a short screen memory until the session ends.

use std::sync::Arc;
use std::time::Duration;

use tokio::sync::mpsc;
use tokio::task::JoinHandle;
use tokio::time::Instant;

use super::{Engine, Feed, Why, deliver, plain_error, retryable};
use crate::budget::{allowed_modes, bound_micros, cost_micros, micros_to_usd};
use crate::domain::{Channel, Mode, ProviderKind};
use crate::internal::{Report, UsageRecord};
use crate::protocol::{EndStatus, ErrorMessage, Latency, ServerMessage, SuggestionEnd, SuggestionKind, SuggestionStart, UsageReport};
use crate::provider::{ImageInput, ProviderError, Usage};
use crate::telemetry::SessionEvent;
use crate::time::{iso8601, ms, unix_now};
use crate::vision::{self, FrameInfo, Intent, ScreenHelpRequest, ScreenOf, Trigger, VisionRun, image};

/// The session's screen help: the answer being written, and the pictures sent.
#[derive(Debug, Default)]
pub(super) struct ScreenState {
    active: Option<ScreenActive>,
    /// Pictures sent to a model in this session.
    looks: u32,
    /// `looks` when the current token arrived: its `screen_looks_left` counts down from there.
    looks_at_token: u32,
    last_at: Option<Instant>,
    /// The last look's picture, as a hash: the same picture again is not counted as a new look.
    last_frame: Option<[u8; 32]>,
    /// What the model read on screen in this session (files, functions, pages), newest last.
    memory: Vec<String>,
}

impl ScreenState {
    /// A new token: its count of looks left starts now.
    pub(super) fn token_changed(&mut self) {
        self.looks_at_token = self.looks;
    }
}

/// The picture's numbers, for the log and the usage record.
#[derive(Debug, Clone, Copy)]
struct FrameSize {
    bytes: usize,
    width: u32,
    height: u32,
}

#[derive(Debug)]
struct ScreenActive {
    id: String,
    intent: Intent,
    mode: Mode,
    /// The model asked first.
    model: String,
    provider: ProviderKind,
    t0: Instant,
    requested_at: Instant,
    task: JoinHandle<()>,
    /// The request's input tokens, about (text and picture): what a cancelled request is charged.
    input_estimate: u32,
    frame: Option<FrameSize>,
    /// Without a picture: the question, the call, the brief and the screen memory, which a file name must come from.
    sources: Option<String>,
    screen_of: ScreenOf,
}

/// Sends the session a failure when the task ends without its result (it panicked).
struct ScreenGuard {
    feed: mpsc::Sender<Feed>,
    id: Option<String>,
}

impl Drop for ScreenGuard {
    fn drop(&mut self) {
        if let Some(id) = self.id.take() {
            let run = VisionRun { result: Err(ProviderError::Unavailable), abandoned: Vec::new(), first_token: None };
            deliver(&self.feed, Feed::Screen { id, run });
        }
    }
}

impl Engine {
    /// Pictures this session may still send: the plan's per-session looks, and the token's month count when it has one.
    fn looks_left(&self) -> Option<u32> {
        let config = self.config();
        let per_session = config.screen_help.looks_per_session.get(self.claims.plan).saturating_sub(self.screen.looks);
        let by_token = self.claims.screen_looks_left.map(|left| left.saturating_sub(self.screen.looks.saturating_sub(self.screen.looks_at_token)));
        Some(by_token.map_or(per_session, |left| left.min(per_session)))
    }

    /// The models that may answer, best first: Standard and Best ask `models`, Light (Fast) `light_models`.
    /// Anthropic vision models the token allows only.
    fn screen_models(&self, mode: Mode) -> Vec<String> {
        let config = self.config();
        let screen = &config.screen_help;
        let plan = &screen.models;
        let usable = |list: &[String]| -> Vec<String> {
            let mut models: Vec<String> = Vec::new();
            for model in list {
                let vision = config.model(model).is_some_and(|spec| spec.provider == ProviderKind::Anthropic);
                if vision && self.model_allowed(model) && !models.contains(model) {
                    models.push(model.clone());
                }
            }
            models
        };
        // A light session stays light; the other list only when its own has no model the token allows.
        let (first, second) = if mode == Mode::Fast { (&screen.light_models, plan) } else { (plan, &screen.light_models) };
        let models = usable(first);
        if models.is_empty() { usable(second) } else { models }
    }

    pub(super) fn on_screen_help(&mut self, request: ScreenHelpRequest, at: Instant) {
        let config = self.config();
        let screen = config.screen_help.clone();
        if self.screen.last_at.is_some_and(|last| at.saturating_duration_since(last) < Duration::from_millis(screen.min_gap_ms)) {
            self.error(ErrorMessage::new("rate_limited", "One screen question at a time: try again in a moment.").retry());
            return;
        }
        let Some(mode) = self.effective.mode() else {
            let message = if self.assist_used_up {
                "Screen help is off: this plan's assist time is used up. Captions continue."
            } else if allowed_modes(&config, &self.claims).is_empty() {
                "Screen help is off: this plan has no live suggestions. Captions continue."
            } else {
                "Screen help is off: this session's budget is used up. Captions continue."
            };
            self.error(ErrorMessage::new("budget_exhausted", message));
            return;
        };
        if mode == Mode::Fast && request.trigger == Trigger::Auto && request.frame.is_some() {
            // Light sends a picture only when the person taps (plan CA-C6).
            self.error(ErrorMessage::new("frame_skipped", "On Light, tap Look at screen to send the screen."));
            return;
        }
        let frame = match request.frame.as_ref().map(|frame| image::decode(frame, &screen)) {
            Some(Err(reason)) => {
                self.error(ErrorMessage::new("frame_invalid", reason));
                return;
            }
            Some(Ok(frame)) => Some(frame),
            None => None,
        };
        let digest: Option<[u8; 32]> = frame.as_ref().map(|f| {
            use sha2::Digest as _;
            sha2::Sha256::digest(f.base64.as_bytes()).into()
        });
        let new_look = digest.is_some() && digest != self.screen.last_frame;
        if new_look && self.looks_left() == Some(0) {
            self.error(ErrorMessage::new(
                "screen_help_limit",
                "You've used the screen help looks this plan gives for now. Questions without the screen still work.",
            ));
            return;
        }
        // The question: the app's, or the line it names, or the other side's latest line.
        let named = request.turn_id.as_deref().and_then(|id| self.transcript.find(id));
        let (question, turn_id) = match request.question.as_deref().map(str::trim).filter(|q| !q.is_empty()) {
            Some(question) => (question.to_owned(), request.turn_id.clone()),
            None => match named.or_else(|| self.transcript.last_from(Channel::Other)) {
                Some(turn) => (turn.text.clone(), Some(turn.turn_id.clone())),
                None => (String::new(), None),
            },
        };
        if question.is_empty() && frame.is_none() {
            self.error(ErrorMessage::new("nothing_to_answer", "Ask a question, or send the screen."));
            return;
        }
        let models = self.screen_models(mode);
        if models.is_empty() {
            self.error(ErrorMessage::new("screen_help_unavailable", "Screen help isn't available on this plan."));
            return;
        }
        let intent = vision::classify(request.intent, &question, frame.is_some());
        let lines = vision::last_seconds(self.transcript.latest(), screen.transcript_secs, screen.recent_turns);
        let screen_of = request.frame.as_ref().map_or(ScreenOf::Me, |data| data.screen_of);
        let info = frame.as_ref().map(|f| FrameInfo {
            width: f.width,
            height: f.height,
            source: request.frame.as_ref().map(|data| data.source.clone()).unwrap_or_default(),
            screen_of,
        });
        let memory = self.screen.memory.clone();
        let sources = frame.is_none().then(|| vision::text_sources(&self.call, &lines, &question, &memory));
        let context = Arc::new(vision::context(&self.call, &lines, &memory, &question, intent, info.as_ref()));
        let max_output_tokens = screen.max_output_tokens.get(intent);
        // The budget gate: the worst case of every model that may bill (no cache, the largest picture, the longest
        // answer) must fit in what is free; without room for both, the cheaper model alone.
        let image_worst = if frame.is_some() { screen.image_tokens_max } else { 0 };
        let input_upper = context.upper_tokens().saturating_add(image_worst);
        let worst_of = |models: &[String]| -> u64 {
            models
                .iter()
                .map(|m| config.model(m).map_or(u64::MAX / 16, |spec| bound_micros(spec, input_upper, context.upper_cacheable_tokens(), max_output_tokens)))
                .fold(0u64, u64::saturating_add)
        };
        let free = self.remaining();
        let mut models = models;
        while !models.is_empty() && worst_of(&models) > free {
            models.remove(0);
        }
        if models.is_empty() {
            self.error(ErrorMessage::new("budget_exhausted", "Not enough budget is free for screen help right now. Try again in a moment.").retry());
            return;
        }
        // One answer about the screen at a time: a newer question takes its place.
        self.screen_stop(EndStatus::Superseded);
        let id = self.next_id();
        self.suggestions += 1;
        self.screen.last_at = Some(at);
        if new_look {
            self.screen.looks += 1;
        }
        if digest.is_some() {
            self.screen.last_frame = digest;
        }
        let model = models[0].clone();
        let provider = config.model(&model).map_or(ProviderKind::Anthropic, |spec| spec.provider);
        self.emit(ServerMessage::SuggestionStart(SuggestionStart {
            suggestion_id: id.clone(),
            turn_id,
            kind: SuggestionKind::ScreenHelp,
            mode,
            model: model.clone(),
            speculative: false,
            draft: false,
            replaces: None,
        }));
        self.reserved.insert(id.clone(), worst_of(&models));
        let image_tokens = frame.as_ref().map_or(0, |f| f.tokens(screen.image_tokens_max));
        let size = frame.as_ref().map(|f| FrameSize { bytes: f.bytes, width: f.width, height: f.height });
        let image = frame.map(|f| Arc::new(ImageInput { media_type: f.media_type, base64: f.base64 }));
        let input_estimate = context.tokens().saturating_add(image_tokens);
        let (providers, feed) = (self.deps.providers.clone(), self.feed_tx.clone());
        let task_id = id.clone();
        let task = tokio::spawn(async move {
            let mut guard = ScreenGuard { feed: feed.clone(), id: Some(task_id.clone()) };
            let run = vision::run(providers, config, models, context, image, image_tokens, question, max_output_tokens).await;
            guard.id = None;
            let _ = feed.send(Feed::Screen { id: task_id, run }).await;
        });
        self.screen.active = Some(ScreenActive {
            id,
            intent,
            mode,
            model,
            provider,
            t0: at,
            requested_at: Instant::now(),
            task,
            input_estimate,
            frame: size,
            sources,
            screen_of,
        });
    }

    /// The answer arrived (or every model failed).
    pub(super) fn on_screen_result(&mut self, id: &str, run: VisionRun) {
        let Some(active) = self.screen.active.take_if(|active| active.id == id) else {
            // Cancelled or superseded already, and charged then.
            return;
        };
        self.reserved.remove(id);
        self.retry_due = true;
        let config = self.config();
        let (mut usage, mut cost, mut estimated) = (Usage::default(), 0u64, false);
        for (model, _, spent) in &run.abandoned {
            let one = config.model(model).map_or(0, |spec| cost_micros(spec, spent));
            self.add_spend(one, model);
            cost = cost.saturating_add(one);
            usage = super::add_usage(usage, *spent);
            estimated = true;
        }
        let now = Instant::now();
        let mut latency = Latency {
            end_of_turn_to_request_ms: ms(active.requested_at.saturating_duration_since(active.t0)),
            request_to_first_token_ms: run.first_token.map(ms),
            end_of_turn_to_first_token_ms: None,
            relay_overhead_ms: None,
            total_ms: ms(now.saturating_duration_since(active.t0)),
        };
        let outcome = match run.result {
            Ok(outcome) => outcome,
            Err(error) => {
                let report = usage_report(usage, cost, true);
                let model = run.abandoned.last().map_or(active.model.clone(), |(model, _, _)| model.clone());
                let message = ErrorMessage::new(error.code(), plain_error(error)).for_suggestion(&active.id);
                self.emit(ServerMessage::Error(if retryable(error) { message.retry() } else { message }));
                self.record_screen(&active, &model, run.abandoned.len() > 1, "error", Some(error.code()), latency, report);
                self.evaluate_mode(Why::Spend);
                return;
            }
        };
        let one = config.model(&outcome.model).map_or(0, |spec| cost_micros(spec, &outcome.usage));
        self.add_spend(one, &outcome.model);
        let report = usage_report(super::add_usage(usage, outcome.usage), cost.saturating_add(one), estimated || outcome.estimated);
        match vision::finish(vision::parse(&outcome.text), active.intent, active.sources.as_deref(), active.screen_of) {
            Some(mut body) => {
                if let Some(seen) = body.seen.take() {
                    self.screen.memory.push(seen);
                    let excess = self.screen.memory.len().saturating_sub(vision::MEMORY_ENTRIES);
                    self.screen.memory.drain(..excess);
                }
                latency.end_of_turn_to_first_token_ms = Some(ms(now.saturating_duration_since(active.t0)));
                let looks_left = self.looks_left();
                self.emit(ServerMessage::ScreenAnswer(body.into_answer(active.id.clone(), looks_left)));
                self.emit(ServerMessage::SuggestionEnd(SuggestionEnd {
                    suggestion_id: active.id.clone(),
                    status: EndStatus::Done,
                    model: outcome.model.clone(),
                    latency,
                    usage: report,
                }));
                self.record_screen(&active, &outcome.model, outcome.fallback_used, "done", None, latency, report);
            }
            None => {
                let error = ProviderError::Protocol;
                let message = ErrorMessage::new(error.code(), plain_error(error)).for_suggestion(&active.id).retry();
                self.emit(ServerMessage::Error(message));
                self.record_screen(&active, &outcome.model, outcome.fallback_used, "error", Some("empty_answer"), latency, report);
            }
        }
        self.evaluate_mode(Why::Spend);
    }

    /// Stops the answer being written (`cancel` with its id or none, a newer question, the connection going), and
    /// charges its estimate: the request may have been taken.
    pub(super) fn screen_stop(&mut self, status: EndStatus) {
        let Some(active) = self.screen.active.take() else {
            return;
        };
        active.task.abort();
        self.reserved.remove(&active.id);
        self.retry_due = true;
        let usage = Usage { input_tokens: active.input_estimate, ..Usage::default() };
        let cost = self.config().model(&active.model).map_or(0, |spec| cost_micros(spec, &usage));
        self.add_spend(cost, &active.model);
        let report = usage_report(usage, cost, true);
        let latency = Latency { total_ms: ms(active.t0.elapsed()), ..Latency::default() };
        self.emit(ServerMessage::SuggestionEnd(SuggestionEnd {
            suggestion_id: active.id.clone(),
            status,
            model: active.model.clone(),
            latency,
            usage: report,
        }));
        let outcome = if status == EndStatus::Superseded { "superseded" } else { "cancelled" };
        let model = active.model.clone();
        self.record_screen(&active, &model, false, outcome, None, latency, report);
    }

    /// `cancel`: the screen answer too, when it is the one named (or none is named).
    pub(super) fn screen_cancel(&mut self, suggestion_id: Option<&str>) {
        if self.screen.active.as_ref().is_some_and(|active| suggestion_id.is_none_or(|id| id == active.id)) {
            self.screen_stop(EndStatus::Cancelled);
        }
    }

    /// The usage record for the server and the log line: numbers only.
    #[allow(clippy::too_many_arguments)]
    fn record_screen(
        &self,
        active: &ScreenActive,
        model: &str,
        fallback: bool,
        outcome: &'static str,
        error: Option<&'static str>,
        latency: Latency,
        usage: UsageReport,
    ) {
        let config = self.config();
        let provider = config.model(model).map_or(active.provider, |spec| spec.provider);
        self.deps.reports.report(Report::Usage(UsageRecord {
            suggestion_id: active.id.clone(),
            session_id: self.session_id.clone(),
            model: model.to_owned(),
            provider,
            mode: active.mode,
            kind: config.usage_kind(SuggestionKind::ScreenHelp),
            // A look (a picture went to the model) or a question without one: the server counts the looks.
            trigger: if active.frame.is_some() { "screen_look" } else { "screen_text" },
            outcome,
            fallback,
            tokens: UsageRecord::tokens_of(&usage),
            cost_usd: usage.cost_usd,
            estimated: usage.estimated,
            latency,
            at: iso8601(unix_now()),
        }));
        let size = active.frame.unwrap_or(FrameSize { bytes: 0, width: 0, height: 0 });
        self.deps.telemetry.event(&SessionEvent::ScreenHelp {
            session: self.session_id.clone(),
            suggestion: active.id.clone(),
            plan: match self.claims.plan {
                crate::domain::Plan::Free => "free",
                crate::domain::Plan::Pro => "pro",
                crate::domain::Plan::Ultra => "ultra",
            },
            intent: active.intent.as_str(),
            model: model.to_owned(),
            frame_bytes: size.bytes,
            width: size.width,
            height: size.height,
            cost_micros: (usage.cost_usd * 1_000_000.0).round() as u64,
            outcome,
            error,
        });
    }
}

fn usage_report(usage: Usage, cost: u64, estimated: bool) -> UsageReport {
    UsageReport {
        input_tokens: usage.input_tokens,
        cached_input_tokens: usage.cached_input_tokens,
        cache_write_tokens: usage.cache_write_tokens,
        output_tokens: usage.output_tokens,
        cost_usd: micros_to_usd(cost),
        estimated,
    }
}
