//! Screen help in a session (src/vision): one answer at a time, explicit only (the app's `screen_help`), its worst
//! case held from the budget until it is charged. The picture goes into the request and nowhere else: when the request
//! ends it is gone.
//!
//! Looks are counted in the session's ledger (src/registry.rs), so they outlive a reconnect, even after the grace
//! period: a look is a new picture that got an answer (the same picture again is a repeat, a failed answer gives its
//! look back), and the token's `screen_looks_left` counts down from that token's first arrival. Without the claim (a
//! server that doesn't count looks yet) no picture is taken. What the model read on screen (names only) is kept as a
//! short screen memory until the session ends.

use std::sync::Arc;
use std::sync::atomic::{AtomicU32, Ordering};
use std::time::Duration;

use tokio::sync::mpsc;
use tokio::task::JoinHandle;
use tokio::time::Instant;

use super::{Engine, Feed, Why, deeper_units, deliver, plain_error, retryable};
use crate::budget::{allowed_modes, bound_micros, cost_micros, micros_to_usd};
use crate::domain::{Channel, DeeperTier, Mode, Plan, ProviderKind};
use crate::internal::{Report, UsageRecord};
use crate::protocol::{EndStatus, ErrorMessage, Latency, ServerMessage, SuggestionEnd, SuggestionKind, SuggestionStart, UpgradeHint, UsageReport};
use crate::provider::{ImageInput, ProviderError, Usage};
use crate::telemetry::SessionEvent;
use crate::text::estimate_tokens;
use crate::time::{iso8601, ms, unix_now};
use crate::vision::{self, FrameInfo, Intent, RunEvent, SayDelta, SayStream, ScreenHelpRequest, ScreenOf, Trigger, VisionRun, image};

/// The session's screen help: the answer being written, and what was seen on screen.
#[derive(Debug, Default)]
pub(super) struct ScreenState {
    active: Option<ScreenActive>,
    last_at: Option<Instant>,
    /// What the model read on screen in this session (files, functions, pages), newest last.
    memory: Vec<String>,
    /// Refusals after words were shown, in this session (logged).
    refusals: u32,
}

/// The picture's numbers, for the log and the usage record.
#[derive(Debug, Clone, Copy)]
struct FrameSize {
    bytes: usize,
    width: u32,
    height: u32,
}

/// What the picture is to the look count.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
enum Look {
    /// No picture.
    None,
    /// A picture not sent just before: one look, counted when it gets an answer.
    New([u8; 32]),
    /// The same picture as the last look.
    Repeat,
}

impl Look {
    fn trigger(self) -> &'static str {
        match self {
            Look::None => "screen_text",
            Look::New(_) => "screen_look",
            Look::Repeat => "screen_repeat",
        }
    }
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
    look: Look,
    /// Without a picture: the question, the call, the brief and the screen memory, which a file name must come from.
    sources: Option<String>,
    screen_of: ScreenOf,
    /// The attempt whose sentences the card shows (`say_delta`), and whether any were sent.
    say_attempt: usize,
    said: bool,
    /// The look was counted (its first words reached the card, or its answer arrived).
    counted: bool,
    /// The model's words so far (all of them, not only those shown), in tokens about: charged with the input when the
    /// answer is stopped. Counted by the request's task.
    output_estimate: Arc<AtomicU32>,
    /// A screen Go deeper (counted as one Go deeper).
    deeper: bool,
    /// A model refused on the way (its words were replaced, or the next model answered).
    refused: bool,
    /// Its Go deeper units in tenths (Standard 10, Best 25), from the month's shared count once its words are shown.
    units: u32,
    /// The project files sent, to check the answer's edits against (in memory until the answer, never logged).
    project: Option<vision::ProjectData>,
}

/// Sends the session a failure when the task ends without its result (it panicked), with the request's estimate: it
/// may have been taken.
struct ScreenGuard {
    feed: mpsc::Sender<Feed>,
    id: Option<String>,
    model: String,
    provider: ProviderKind,
    input_estimate: u32,
}

impl Drop for ScreenGuard {
    fn drop(&mut self) {
        if let Some(id) = self.id.take() {
            let spent = Usage { input_tokens: self.input_estimate, ..Usage::default() };
            let run = VisionRun {
                result: Err(ProviderError::Unavailable),
                abandoned: vec![(self.model.clone(), self.provider, spent)],
                empty: Vec::new(),
                first_token: None,
                truncated: false,
            };
            deliver(&self.feed, Feed::Screen { id, run });
        }
    }
}

fn plan_name(plan: Plan) -> &'static str {
    match plan {
        Plan::Free => "free",
        Plan::Pro => "pro",
        Plan::Ultra => "ultra",
    }
}

impl Engine {
    /// New pictures this session may still send: the plan's per-session looks and the token's month count, both
    /// counted from the ledger. `None`: the token carries no month count, so no picture is taken.
    fn looks_left(&self) -> Option<u32> {
        let config = self.config();
        let left = self.claims.screen_looks_left?;
        let by_token = left.saturating_sub(self.ledger.looks.saturating_sub(self.ledger.look_base));
        if self.counts_nothing() {
            // The super admin: the month's count is a large number, and no session cap.
            return Some(by_token);
        }
        let per_session = config.screen_help.looks_per_session.get(self.claims.plan).saturating_sub(self.ledger.looks);
        Some(by_token.min(per_session))
    }

    /// The Go deeper units the screen answer in flight holds until it counts (0 once counted, or with none running).
    pub(super) fn screen_units_held(&self) -> u32 {
        self.screen.active.as_ref().filter(|active| active.deeper && !active.counted).map_or(0, |active| active.units)
    }

    /// The models that may answer, best first: every plain look asks `models` (Claude Haiku 5.5), on every plan; a
    /// screen Go deeper asks `deeper_models` (Standard) or `best_models` (Best: the person chose mode `deep` or `max`).
    /// Anthropic vision models the token allows only. A Go deeper on a plan without one (Free) gets none; past the
    /// month's 90 % line, Light's (`light_models`); with `best_ok` false (only Standard's unit is left this month),
    /// never Best.
    fn screen_models(&self, deeper: bool, best_ok: bool) -> Vec<String> {
        let config = self.config();
        let screen = &config.screen_help;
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
        if !deeper {
            // Plain looks: Standard and Best on `models`, Light (the session runs Fast) on `light_models`.
            let light = self.effective.mode() == Some(Mode::Fast) || self.light_zone();
            let models = usable(if light { &screen.light_models } else { &screen.models });
            return if models.is_empty() { usable(&screen.light_models) } else { models };
        }
        if !self.tier_allowed(DeeperTier::Standard) {
            return Vec::new();
        }
        if self.light_zone() {
            return usable(&screen.light_models);
        }
        // Best: the person chose it (mode deep or max) and the plan has it.
        let best = best_ok && matches!(self.requested, Mode::Deep | Mode::Max) && self.tier_allowed(DeeperTier::Best);
        let models = usable(if best { &screen.best_models } else { &screen.deeper_models });
        // Best without Opus in the token: Standard's Go deeper.
        if models.is_empty() && best { usable(&screen.deeper_models) } else { models }
    }

    pub(super) fn on_screen_help(&mut self, request: ScreenHelpRequest, at: Instant) {
        let config = self.config();
        let screen = config.screen_help.clone();
        if self.screen.last_at.is_some_and(|last| at.saturating_duration_since(last) < Duration::from_millis(screen.min_gap_ms)) {
            self.error(ErrorMessage::new("rate_limited", "One screen question at a time: try again in a moment.").retry());
            return;
        }
        if !self.has_feature("screen_help") {
            self.feature_locked("screen_help");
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
        if request.trigger == Trigger::Auto && request.frame.is_some() {
            // One picture per press, on every plan.
            self.error(ErrorMessage::new("frame_skipped", "Tap Look at screen to send the screen."));
            return;
        }
        let project = request.project.clone().filter(|p| !p.files.is_empty());
        if project.is_some() && !self.has_feature("project_folder") {
            self.feature_locked("project_folder");
            return;
        }
        if project.as_ref().is_some_and(|p| !p.fits(&screen)) {
            self.error(ErrorMessage::new("project_too_large", "Too many project files: at most 8 files and 48 KB."));
            return;
        }
        // Project files always go deeper.
        let deeper = request.deeper || project.is_some();
        if deeper && !self.plan_has_deeper() {
            // Free has no Go deeper (CA-A10): the upgrade line's code; plain looks go on.
            self.emit(ServerMessage::UpgradeHint(UpgradeHint::tier("tier_locked", DeeperTier::Standard.as_str())));
            self.error(ErrorMessage::new("tier_locked", "Go deeper isn't in this plan. Plain looks still work."));
            return;
        }
        if deeper && self.in_grace() {
            // The grace after the month's live minutes is for Light answers only; plain looks go on.
            self.error(ErrorMessage::new("deeper_unavailable_in_grace", "Go deeper is off until your live minutes are topped up. Plain looks still work."));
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
        let look = match &frame {
            None => Look::None,
            Some(frame) => {
                use sha2::Digest as _;
                let digest: [u8; 32] = sha2::Sha256::digest(frame.base64.as_bytes()).into();
                if self.ledger.last_frame == Some(digest) { Look::Repeat } else { Look::New(digest) }
            }
        };
        if let Look::New(_) = look {
            match self.looks_left() {
                None => {
                    self.error(ErrorMessage::new(
                        "screen_help_unavailable",
                        "Screen help with the screen isn't switched on for this account yet. Questions without the screen still work.",
                    ));
                    return;
                }
                Some(0) => {
                    self.error(ErrorMessage::new(
                        "screen_help_limit",
                        "You've used the screen help looks this plan gives for now. Questions without the screen still work.",
                    ));
                    return;
                }
                Some(_) => {}
            }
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
        let mut models = self.screen_models(deeper, true);
        if models.is_empty() {
            self.error(ErrorMessage::new("screen_help_unavailable", "Screen help isn't available on this plan."));
            return;
        }
        // The tier a Go deeper's first model stands for: Best on `best_models`' first, Standard on `deeper_models`' first,
        // Light otherwise (a fallback model, or past the month's 90 % line), which counts no unit.
        let light = self.light_zone();
        let tier_of = |model: &str| {
            if !deeper || light {
                DeeperTier::Light
            } else if screen.best_models.first().is_some_and(|m| m == model) {
                DeeperTier::Best
            } else if screen.deeper_models.first().is_some_and(|m| m == model) {
                DeeperTier::Standard
            } else {
                DeeperTier::Light
            }
        };
        // The session's cap, shared with the card's Go deeper (one in flight holds its place); not for a Light one, nor
        // for the super admin.
        let capped = deeper && tier_of(&models[0]) != DeeperTier::Light && !self.counts_nothing();
        if capped && self.ledger.deepers.saturating_add(self.card_deepers_held()) >= *screen.deeper_per_session.get(self.claims.plan) {
            // Plain looks go on; this session's Go deeper is used up.
            self.error(ErrorMessage::new("deeper_used_up", "This session's Go deeper is used up. Plain looks still work."));
            return;
        }
        // The month's Go deeper, shared with the card's Go deeper (Standard 1 unit, Best 2.5): Best steps to Standard
        // when only Standard's unit is left; nothing left, refused at once. Plain looks go on.
        // The screen answer in flight is superseded below, which gives back its hold (if it hasn't counted yet).
        if let Some(left) = self.deeper_units_left().map(|left| left + i64::from(self.screen_units_held())) {
            if tier_of(&models[0]) == DeeperTier::Best && left < deeper_units(DeeperTier::Best) {
                let standard = self.screen_models(deeper, false);
                if !standard.is_empty() {
                    models = standard;
                }
            }
            if left < deeper_units(tier_of(&models[0])) {
                self.error(ErrorMessage::new("deeper_used_up", "This month's Go deeper is used up. Plain looks still work."));
                return;
            }
        }
        // One answer about the screen at a time: a newer question takes its place, and its hold is released first.
        self.screen_stop(EndStatus::Superseded);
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
        let mut known = memory.clone();
        known.extend(project.iter().flat_map(|p| p.files.iter().map(|f| f.path.clone())));
        let sources = frame.is_none().then(|| vision::text_sources(&self.call, &lines, &question, &known));
        let context = Arc::new(vision::context(&self.call, &lines, &memory, &question, intent, info.as_ref(), project.as_ref()));
        let max_output_tokens = screen.max_output_tokens.get(intent);
        // The budget gate: the worst case of every model that may bill (no cache, the largest picture, the longest
        // answer) must fit in what is free; without room for both, the cheaper model alone.
        let image_worst = if frame.is_some() { screen.image_tokens_max } else { 0 };
        let input_upper = context.upper_tokens().saturating_add(image_worst);
        let worst_of = |models: &[String]| -> u64 {
            models
                .iter()
                .map(|m| {
                    let longest = |spec| max_output_tokens.saturating_add(config.room(spec));
                    config.model(m).map_or(u64::MAX / 16, |spec| bound_micros(spec, input_upper, context.upper_cacheable_tokens(), false, longest(spec)))
                })
                .fold(0u64, u64::saturating_add)
        };
        let free = self.remaining();
        while !models.is_empty() && worst_of(&models) > free {
            models.remove(0);
        }
        if models.is_empty() {
            self.error(ErrorMessage::new("budget_exhausted", "Not enough budget is free for screen help right now. Try again in a moment.").retry());
            return;
        }
        let id = self.next_id();
        self.suggestions += 1;
        self.screen.last_at = Some(at);
        let model = models[0].clone();
        let units = u32::try_from(deeper_units(tier_of(&model))).unwrap_or(0);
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
        let stream_sources = sources.clone();
        let output_estimate = Arc::new(AtomicU32::new(0));
        let counted_output = output_estimate.clone();
        let task = tokio::spawn(async move {
            let mut guard = ScreenGuard { feed: feed.clone(), id: Some(task_id.clone()), model: models[0].clone(), provider, input_estimate };
            // The spoken part sentence by sentence, from models whose words may be shown before the end (a model held
            // until complete may still refuse at the end, and a refusal is never shown), unless the settings allow it.
            let mut say: Option<(usize, SayStream)> = None;
            let on_event = |event: RunEvent<'_>| {
                if let RunEvent::Text(_, _, piece) = event {
                    counted_output.fetch_add(estimate_tokens(piece), Ordering::Relaxed);
                }
                let (attempt, model, piece) = match event {
                    RunEvent::Text(attempt, model, piece) => (attempt, model, piece),
                    RunEvent::Failed(_, model, error) => {
                        if error == ProviderError::Declined {
                            let _ = feed.try_send(Feed::ScreenRefused { id: task_id.clone(), model: model.to_owned() });
                        }
                        return;
                    }
                };
                let held = config.model(model).is_some_and(|spec| spec.hold_until_complete);
                if held && !config.screen_help.stream_held_models {
                    return;
                }
                if say.as_ref().is_none_or(|(a, _)| *a != attempt) {
                    say = Some((attempt, SayStream::new(intent, stream_sources.clone())));
                }
                if let Some((_, stream)) = say.as_mut() {
                    for text in stream.push(piece) {
                        // Best effort: a full channel drops a sentence, which screen_answer brings anyway.
                        let _ = feed.try_send(Feed::ScreenSay { id: task_id.clone(), attempt, text });
                    }
                }
            };
            let run = vision::run(providers, config.clone(), models, context, image, image_tokens, question, max_output_tokens, on_event).await;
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
            look,
            sources,
            screen_of,
            say_attempt: 0,
            said: false,
            counted: false,
            output_estimate,
            deeper,
            refused: false,
            units,
            project,
        });
    }

    /// A finished sentence of the spoken part: on to the card.
    pub(super) fn on_screen_say(&mut self, id: &str, attempt: usize, text: String) {
        let Some(active) = self.screen.active.as_mut().filter(|active| active.id == id) else {
            return;
        };
        // Another model's answer: the card's sentences so far are gone.
        let reset = attempt != active.say_attempt && active.said;
        active.say_attempt = attempt;
        active.said = true;
        let suggestion_id = active.id.clone();
        // The first words of a new picture are on the card: that is a look, whatever happens next.
        self.count_look();
        self.emit(ServerMessage::SayDelta(SayDelta { suggestion_id, text, reset }));
    }

    /// Counts the active answer once its words reached the card: a new picture is one look, a Go deeper one Go deeper.
    fn count_look(&mut self) {
        let Some(active) = self.screen.active.as_mut() else { return };
        if active.counted {
            return;
        }
        active.counted = true;
        let (look, deeper, units) = (active.look, active.deeper, active.units);
        self.count(look, deeper, units);
    }

    /// One look (a new picture) and one Go deeper (and its units, from the month's shared count), in the ledger: they
    /// outlive reconnects and token switches.
    fn count(&mut self, look: Look, deeper: bool, units: u32) {
        if let Look::New(digest) = look {
            self.ledger.looks = self.ledger.looks.saturating_add(1);
            self.ledger.last_frame = Some(digest);
        }
        // A Light Go deeper (no unit) is not a counted one.
        let deeper = deeper && units > 0;
        if deeper {
            self.ledger.deepers = self.ledger.deepers.saturating_add(1);
            self.ledger.deeper_units = self.ledger.deeper_units.saturating_add(units);
        }
        if look != Look::None || deeper {
            self.save_ledger();
        }
    }

    /// A model refused after its words reached the card: they are replaced at once by a calm line (the fallback's
    /// words, if it answers, replace that in turn), and the refusal is counted in the log.
    pub(super) fn on_screen_refused(&mut self, id: &str, model: &str) {
        if let Some(active) = self.screen.active.as_mut().filter(|active| active.id == id) {
            active.refused = true;
        }
        let Some(active) = self.screen.active.as_mut().filter(|active| active.id == id && active.said) else {
            return;
        };
        // The calm line belongs to no attempt: the next model's first sentence resets it.
        active.say_attempt = usize::MAX;
        let suggestion_id = active.id.clone();
        self.screen.refusals += 1;
        self.emit(ServerMessage::SayDelta(SayDelta { suggestion_id: suggestion_id.clone(), text: vision::REFUSAL_LINE.to_owned(), reset: true }));
        self.deps.telemetry.event(&SessionEvent::ScreenRefused {
            session: self.session_id.clone(),
            suggestion: suggestion_id,
            model: model.to_owned(),
            refusals: self.screen.refusals,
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
        // Without a word: spent too, and on the person's bill once the session's free ones are used up.
        let mut billed = run.abandoned;
        for (model, provider, counted) in run.empty {
            let one = config.model(&model).map_or(0, |spec| cost_micros(spec, &counted));
            self.add_spend(one, &model);
            if !self.empty_answer(&model, counted, one) {
                cost = cost.saturating_add(one);
                usage = super::add_usage(usage, counted);
                billed.push((model, provider, counted));
            }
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
                // No answer: the look is not counted.
                let report = usage_report(usage, cost, true);
                let model = billed.last().map_or(active.model.clone(), |(model, _, _)| model.clone());
                if error == ProviderError::Declined && active.said {
                    // The look was counted when the first words were shown.
                    // The card shows the calm line already: it stays as the answer.
                    let body = vision::AnswerBody {
                        intent: active.intent,
                        say: vision::REFUSAL_LINE.to_owned(),
                        where_: None,
                        plan: Vec::new(),
                        code: Vec::new(),
                        open_next: None,
                        scroll_down: false,
                        estimate: None,
                        seen: None,
                        truncated: false,
                        edits: None,
                    };
                    let looks_left = self.looks_left();
                    self.emit(ServerMessage::ScreenAnswer(body.into_answer(active.id.clone(), looks_left)));
                    self.emit(ServerMessage::SuggestionEnd(SuggestionEnd {
                        suggestion_id: active.id.clone(),
                        status: EndStatus::Done,
                        model: model.clone(),
                        latency,
                        usage: report,
                        // Screen help's words come whole in `screen_answer`.
                        answer: None,
                    }));
                    self.record_screen(&active, &model, billed.len() > 1, "partial", Some(error.code()), latency, report);
                    self.evaluate_mode(Why::Spend);
                    return;
                }
                // The picture refused: only when there was one (a text request's 413 is the provider's).
                let code = if error == ProviderError::ImageRejected && active.frame.is_some() { "frame_invalid" } else { error.code() };
                let message = ErrorMessage::new(code, plain_error(error)).for_suggestion(&active.id);
                self.emit(ServerMessage::Error(if retryable(error) { message.retry() } else { message }));
                // Words already shown: the look stays counted, and the server counts it too.
                let outcome = if active.said { "partial" } else { "error" };
                self.record_screen(&active, &model, billed.len() > 1, outcome, Some(error.code()), latency, report);
                self.evaluate_mode(Why::Spend);
                return;
            }
        };
        let one = config.model(&outcome.model).map_or(0, |spec| cost_micros(spec, &outcome.usage));
        self.add_spend(one, &outcome.model);
        let report = usage_report(super::add_usage(usage, outcome.usage), cost.saturating_add(one), estimated || outcome.estimated);
        let mut parsed = vision::parse(&outcome.text);
        if run.truncated {
            // The card's line about it speaks of code, and `finish` would end a broken sentence with a full stop.
            parsed.say.push_str(crate::marks::broken_off(&parsed.say));
        }
        match vision::finish(parsed, active.intent, active.sources.as_deref(), active.screen_of, active.project.as_ref()) {
            Some(mut body) => {
                // An answer: a new picture is now one look, a Go deeper one Go deeper (if its first words didn't count them).
                if !active.counted {
                    self.count(active.look, active.deeper, active.units);
                }
                if let Some(seen) = body.seen.take() {
                    self.screen.memory.push(seen);
                    let excess = self.screen.memory.len().saturating_sub(vision::MEMORY_ENTRIES);
                    self.screen.memory.drain(..excess);
                }
                body.truncated = run.truncated;
                latency.end_of_turn_to_first_token_ms = Some(ms(now.saturating_duration_since(active.t0)));
                let looks_left = self.looks_left();
                self.emit(ServerMessage::ScreenAnswer(body.into_answer(active.id.clone(), looks_left)));
                self.emit(ServerMessage::SuggestionEnd(SuggestionEnd {
                    suggestion_id: active.id.clone(),
                    status: EndStatus::Done,
                    model: outcome.model.clone(),
                    latency,
                    usage: report,
                    answer: None,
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
    /// charges its estimate: the request may have been taken, and the words shown were written. Its look stays counted
    /// when words were shown (outcome `partial`), and is not counted otherwise.
    pub(super) fn screen_stop(&mut self, status: EndStatus) {
        let Some(active) = self.screen.active.take() else {
            return;
        };
        active.task.abort();
        self.reserved.remove(&active.id);
        self.retry_due = true;
        let output_tokens = active.output_estimate.load(Ordering::Relaxed);
        let usage = Usage { input_tokens: active.input_estimate, output_tokens, ..Usage::default() };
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
            answer: None,
        }));
        let outcome = match status {
            _ if active.said => "partial",
            EndStatus::Superseded => "superseded",
            _ => "cancelled",
        };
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
        // The server counts a month's looks from `screen_look` records with outcome `done`.
        let trigger = active.look.trigger();
        self.deps.reports.report(Report::Usage(UsageRecord {
            suggestion_id: active.id.clone(),
            session_id: self.session_id.clone(),
            model: model.to_owned(),
            provider,
            mode: active.mode,
            kind: config.usage_kind(SuggestionKind::ScreenHelp),
            trigger,
            route: if active.deeper { "screen_go_deeper" } else { "screen" },
            error,
            refusal: active.refused.then(|| crate::provider::anthropic::refusal_category(None)),
            // A counted Go deeper only: a Light one (no unit) is a plain answer for the month's count.
            deeper: active.deeper && active.units > 0,
            deeper_units: if active.deeper && active.counted { f64::from(active.units) / 10.0 } else { 0.0 },
            grace: self.in_grace(),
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
            plan: plan_name(self.claims.plan),
            intent: active.intent.as_str(),
            trigger,
            deeper: active.deeper,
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
