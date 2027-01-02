//! Settings: the relay file (models, modes, timing, limits; `config/relay.toml` is built in), the server's model
//! catalog once fetched (it replaces the file's models and mode map), and the environment (address, the `assist_relay`
//! secret, the server, which providers). Secrets are only ever read from the environment or the server, never printed.

use std::collections::BTreeMap;
use std::fmt;
use std::net::SocketAddr;
use std::path::{Path, PathBuf};
use std::sync::{Arc, RwLock};
use std::time::Duration;

use serde::Deserialize;
use thiserror::Error;

use crate::domain::{Mode, ProviderKind, Thinking};
use crate::hearing::ticket::{MAX_KEYS, PublicKey};
use crate::protocol::SuggestionKind;

/// The settings file built into the binary; `RELAY_CONFIG` replaces it with another file of the same shape.
pub const DEFAULT_CONFIG: &str = include_str!("../config/relay.toml");

#[derive(Debug, Error)]
pub enum ConfigError {
    #[error("the settings file could not be read: {0}")]
    Read(String),
    #[error("the settings file is not valid: {0}")]
    Parse(String),
    #[error("the settings are not usable: {0}")]
    Invalid(String),
    #[error("{name} is not set")]
    Missing { name: &'static str },
    #[error("{name} is not valid: {reason}")]
    BadValue { name: &'static str, reason: &'static str },
    /// The instruction-pack folder `RELAY_PACK_DIR` names is not usable: the folder, why, and the way back.
    #[error("RELAY_PACK_DIR {dir}: {reason}. Leave RELAY_PACK_DIR out to use the pack built into the relay ({built_in}).")]
    Pack { dir: String, reason: String, built_in: &'static str },
}

impl ConfigError {
    /// What is wrong, without the settings file's wording around it.
    pub fn detail(&self) -> String {
        match self {
            ConfigError::Read(detail) | ConfigError::Parse(detail) | ConfigError::Invalid(detail) => detail.clone(),
            other => other.to_string(),
        }
    }
}

#[derive(Debug, Clone, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct RelayConfig {
    pub speculative: SpeculativeConfig,
    pub context: ContextConfig,
    pub budget: BudgetConfig,
    pub session: SessionConfig,
    pub limits: Limits,
    pub modes: ModesConfig,
    pub upgrade: UpgradeConfig,
    #[serde(default)]
    pub practice: PracticeConfig,
    /// Prepared answers (pack 2.1): when a question matches one, and how long its draft may be on the card before the
    /// fitted answer comes as better_ready instead of replacing it.
    #[serde(default)]
    pub prepared: PreparedConfig,
    #[serde(default)]
    pub background: BackgroundConfig,
    #[serde(default)]
    pub thinking: ThinkingConfig,
    /// How many tokens each kind of live answer may write.
    #[serde(default)]
    pub answers: AnswersConfig,
    /// Screen help (src/vision): its models per plan, its limits.
    #[serde(default)]
    pub screen_help: crate::vision::ScreenHelpConfig,
    /// Which model each kind of request runs on (routes, not modes): the live answers and rewrites, and Go deeper.
    #[serde(default)]
    pub routes: RoutesConfig,
    /// The sound of captioned calls (src/hearing); off unless the file or the server's catalog says otherwise.
    #[serde(default)]
    pub calls: CallsConfig,
    /// Which engines hear a line of a captioned call again, by language (src/hearing/keys.rs).
    #[serde(default)]
    pub ears: crate::hearing::keys::EarsConfig,
    /// How a fact that two engines heard differently is listened to again (src/hearing/again.rs).
    #[serde(default)]
    pub again: crate::hearing::again::AgainConfig,
    /// Which models translate a line of a captioned call (src/hearing/translate.rs).
    #[serde(default)]
    pub translate: crate::hearing::translate::TranslateConfig,
    pub models: BTreeMap<String, ModelSpec>,
    /// The usage kinds the server takes (its catalog's `usage_kinds`); none from a server before 1.9.0-s, which knows
    /// only the kinds before it. Never in the file.
    #[serde(skip)]
    pub usage_kinds: Option<Vec<String>>,
}

/// The card's thinking levels, which older apps still send. Live answers never think (no extended thinking, no
/// reasoning): every level runs a model's plain `options`, so the card hears one expected wait for all three.
#[derive(Debug, Clone, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct ThinkingConfig {
    /// The estimate until the relay has measured enough answers of a model (`less`; `medium` and `more` are accepted
    /// from older settings files and not used).
    pub first_words_ms: FirstWordsEstimate,
    /// Answers of one model the median needs before it replaces the estimate.
    pub min_samples: usize,
    /// The latest answers the median is taken over.
    pub window: usize,
    /// Accepted from older settings files, never used: no level gets more time or more output.
    #[serde(default)]
    pub room: BTreeMap<Thinking, Room>,
}

/// The extra time and output a thinking level once got (older settings files only).
#[derive(Debug, Clone, Copy, Default, PartialEq, Eq, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct Room {
    pub first_token_ms: u64,
    pub output_tokens: u32,
}

#[derive(Debug, Clone, Copy, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct FirstWordsEstimate {
    pub less: u64,
    #[serde(default)]
    pub medium: u64,
    #[serde(default)]
    pub more: u64,
}

impl Default for ThinkingConfig {
    fn default() -> Self {
        ThinkingConfig { first_words_ms: FirstWordsEstimate { less: 800, medium: 0, more: 0 }, min_samples: 5, window: 50, room: BTreeMap::new() }
    }
}

/// The tokens the words of a live answer are given, by what was asked, and the `room` on top of them. Together they are its
/// `max_tokens`. The instructions keep an answer short, not this limit: what reaches it breaks off in the middle.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct AnswersConfig {
    /// An answer, help now, and the rewrites New answer, Professional tone, Simple English and Humanize.
    pub natural: u32,
    pub shorter: u32,
    /// More detail.
    pub detailed: u32,
    /// Go deeper.
    pub deeper: u32,
    /// Explain in Urdu (and in Roman Urdu or Arabic).
    pub translate: u32,
    /// Added when language help is on (its line in Urdu or Arabic script costs about a token a character).
    pub language_line: u32,
    /// Added when the answer is in Roman Urdu.
    pub roman_urdu: u32,
    /// Added when the answer is in Urdu or Arabic script (about a token a letter).
    #[serde(default = "default_urdu_script")]
    pub urdu_script: u32,
    /// On top of every cap, and of the relay's own calls', for a model that may think before its first word
    /// ([`RelayConfig::room`]).
    #[serde(default = "default_room")]
    pub room: u32,
}

fn default_urdu_script() -> u32 {
    150
}

fn default_room() -> u32 {
    1000
}

impl Default for AnswersConfig {
    fn default() -> Self {
        AnswersConfig { natural: 120, shorter: 120, detailed: 350, deeper: 900, translate: 200, language_line: 80, roman_urdu: 60, urdu_script: default_urdu_script(), room: default_room() }
    }
}

/// Practice sessions: the relay asks the questions.
#[derive(Debug, Clone, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct PracticeConfig {
    /// Questions in one practice session (or the prepared questions, when there are more); then `practice_done`.
    pub questions: u32,
    pub max_output_tokens: u32,
    /// Practice feedback and "Say it in English": the most each answer may write.
    #[serde(default = "default_feedback_tokens")]
    pub feedback_max_output_tokens: u32,
}

fn default_feedback_tokens() -> u32 {
    400
}

impl Default for PracticeConfig {
    fn default() -> Self {
        PracticeConfig { questions: 8, max_output_tokens: 120, feedback_max_output_tokens: default_feedback_tokens() }
    }
}

/// Prepared answers (pack 2.1).
#[derive(Debug, Clone, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct PreparedConfig {
    /// The least `text::prepared_score` that shows a prepared answer (tuned on eval/prep).
    pub match_score: f64,
    /// A draft on the card this long or less, while Me is not speaking, is replaced by the fitted answer; longer, the
    /// fitted answer comes as better_ready (Me may be reading it).
    pub swap_ms: u64,
}

impl Default for PreparedConfig {
    fn default() -> Self {
        PreparedConfig { match_score: 0.6, swap_ms: 1500 }
    }
}

/// The facts ledger and the running summary, written by the relay in the background (never blocking a suggestion).
#[derive(Debug, Clone, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct BackgroundConfig {
    /// New facts from the latest final turns, after this many of them.
    pub facts_every_finals: u32,
    /// The running summary, at most this often, when the call moved on.
    pub summary_every_secs: u64,
    pub max_output_tokens: u32,
}

impl Default for BackgroundConfig {
    fn default() -> Self {
        BackgroundConfig { facts_every_finals: 3, summary_every_secs: 300, max_output_tokens: 400 }
    }
}

#[derive(Debug, Clone, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct SpeculativeConfig {
    pub min_silence_ms: u64,
    pub restart_window_ms: u64,
    /// The same question from the other side again within this many milliseconds keeps the answer on the card (no
    /// second answer).
    #[serde(default = "default_repeat_window_ms")]
    pub repeat_window_ms: u64,
}

fn default_repeat_window_ms() -> u64 {
    20_000
}

#[derive(Debug, Clone, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct ContextConfig {
    pub block_tokens: u32,
    pub recent_turns: usize,
    pub max_document_tokens: u32,
    /// The most transcript a session keeps in blocks (and so sends in one request); past it the oldest blocks go.
    #[serde(default = "default_max_transcript_tokens")]
    pub max_transcript_tokens: u32,
}

fn default_max_transcript_tokens() -> u32 {
    40_000
}

#[derive(Debug, Clone, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct BudgetConfig {
    pub reserve_suggestions: u32,
    pub expected_output_tokens: u32,
    pub upgrade_share: f64,
    /// How long a question the budget gate held may still start once budget frees up (milliseconds).
    #[serde(default = "default_hold_max_ms")]
    pub hold_max_ms: u64,
    /// When the month's live minutes run out during a call, Light answers go on until the call ends, for at most this
    /// many minutes.
    #[serde(default = "default_grace_minutes")]
    pub grace_minutes: u64,
    /// Live answers in a row that failed on every model before the time counts as an outage (not charged).
    #[serde(default = "default_outage_after_failures")]
    pub outage_after_failures: u32,
    /// The most uncharged time one outage gives back, and one session in all.
    #[serde(default = "default_uncharged_per_outage_secs")]
    pub uncharged_per_outage_secs: u64,
    #[serde(default = "default_uncharged_per_session_secs")]
    pub uncharged_per_session_secs: u64,
    /// A first-word timeout counts toward an outage only when the request's context is at most this many tokens.
    #[serde(default = "default_outage_timeout_max_tokens")]
    pub outage_timeout_max_tokens: u32,
    /// Answers without a word that the person doesn't pay for: so many in a session, and together at most so many US cents.
    /// The next one is charged as any answer.
    #[serde(default = "default_free_empty_answers")]
    pub free_empty_answers: u32,
    #[serde(default = "default_free_empty_cents")]
    pub free_empty_cents: u32,
}

fn default_free_empty_answers() -> u32 {
    5
}

fn default_free_empty_cents() -> u32 {
    10
}

fn default_grace_minutes() -> u64 {
    10
}

fn default_outage_after_failures() -> u32 {
    2
}

fn default_uncharged_per_outage_secs() -> u64 {
    600
}

fn default_uncharged_per_session_secs() -> u64 {
    1800
}

fn default_outage_timeout_max_tokens() -> u32 {
    30_000
}

impl BudgetConfig {
    pub fn hold_max(&self) -> Duration {
        Duration::from_millis(self.hold_max_ms)
    }
}

fn default_hold_max_ms() -> u64 {
    5_000
}

#[derive(Debug, Clone, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct SessionConfig {
    pub resume_grace_secs: u64,
    pub ping_interval_secs: u64,
    pub idle_timeout_secs: u64,
    pub warm_min_interval_secs: u64,
}

impl SessionConfig {
    pub fn resume_grace(&self) -> Duration {
        Duration::from_secs(self.resume_grace_secs)
    }
}

#[derive(Debug, Clone, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct Limits {
    pub max_message_bytes: usize,
    pub max_turn_chars: usize,
    pub max_field_chars: usize,
    pub max_documents: usize,
    pub max_document_chars: usize,
    pub max_facts: usize,
    pub messages_per_second: u32,
    pub burst: u32,
    /// Open WebSockets the relay holds at once (signed in or still waiting for `auth`); more get `503 relay_busy`.
    #[serde(default = "default_max_connections")]
    pub max_connections: usize,
    /// Of those, sockets opened without the header and still waiting for their `auth` message (at most 5 s each):
    /// more get `503 relay_busy`, so sockets that never sign in can't take the places signed-in apps need.
    #[serde(default = "default_max_awaiting_auth")]
    pub max_awaiting_auth: usize,
}

fn default_max_connections() -> usize {
    1000
}

/// `[calls]`: the recording app sends the sound of a captioned call to `/v1/call`, and a second engine hears finished
/// lines again (src/hearing). Every limit is there for the live answers beside it: above one, a call loses its checks and
/// goes on with its captions.
#[derive(Debug, Clone, PartialEq, Eq, Deserialize)]
#[serde(deny_unknown_fields, default)]
pub struct CallsConfig {
    /// Off, there is no address `/v1/call`, and `/healthz` does not name it.
    pub enabled: bool,
    /// The public keys that tickets are checked with, newest first, at most two. Empty, as everywhere but in tests: the
    /// relay asks the server for them.
    pub keys: Vec<PublicKey>,
    /// Calls at once, for everybody together: as many as have room for their sound and their lines at the same time. They
    /// never take a place of `limits.max_connections`.
    pub max_calls: usize,
    pub calls_per_user: usize,
    /// Sound one side of one call may send, on average and at once (what the app kept while its connection was away).
    pub side_bytes_per_second: u32,
    pub side_burst_bytes: u32,
    /// Everything one connection may send, sound and lines together. Past it the relay reads slower.
    pub read_bytes_per_second: u32,
    pub read_burst_bytes: u32,
    /// Sound held for one call: both sides and the clips cut from them.
    pub call_bytes: usize,
    /// The lines of one call that the checks look back at. Above it the oldest go.
    pub call_lines_bytes: usize,
    /// Sound and lines held for all calls together.
    pub all_calls_bytes: usize,
    /// How long the checks of a call pause when it went over a limit.
    pub pause_secs: u64,
    /// How long a call without a connection is kept.
    pub wait_secs: u64,
    /// How long the last sound is kept once the recording is paused or over: its last line still ends and is heard again.
    pub last_lines_secs: u64,
    /// Sound one call may have heard again in all, in seconds of clips. With a fifth left early starts end, with a tenth lines
    /// without a fact; after that its lines are "busy" and the app is told: a second engine costs money for each second, and the app
    /// says how many jobs there are.
    pub clip_secs_per_call: u64,
    /// Clips cut at the same time, for all calls together: cutting decodes sound, and must not take every processor.
    pub cuts_at_once: usize,
}

impl Default for CallsConfig {
    fn default() -> Self {
        CallsConfig {
            enabled: false,
            keys: Vec::new(),
            max_calls: 200,
            calls_per_user: 3,
            side_bytes_per_second: 25_000,
            side_burst_bytes: 50_000,
            read_bytes_per_second: 75_000,
            read_burst_bytes: 300_000,
            call_bytes: 4_000_000,
            call_lines_bytes: 15_000_000,
            all_calls_bytes: 530_000_000,
            pause_secs: 10,
            wait_secs: 120,
            last_lines_secs: 8,
            clip_secs_per_call: 28_800,
            cuts_at_once: 2,
        }
    }
}

impl CallsConfig {
    fn validate(&self) -> Result<(), &'static str> {
        let above_0 = [
            self.max_calls,
            self.calls_per_user,
            self.side_bytes_per_second as usize,
            self.read_bytes_per_second as usize,
            self.call_bytes,
            self.call_lines_bytes,
            self.cuts_at_once,
        ];
        if above_0.contains(&0) || self.pause_secs == 0 || self.clip_secs_per_call == 0 {
            return Err("calls: every limit must be above 0");
        }
        if self.keys.len() > MAX_KEYS || !self.keys.iter().all(PublicKey::is_valid) {
            return Err("calls.keys takes at most two keys, each with its kid, alg EdDSA and 32 public bytes in base64url");
        }
        if self.side_burst_bytes < self.side_bytes_per_second || self.read_burst_bytes < self.read_bytes_per_second {
            return Err("calls: a burst must be at least one second of its rate");
        }
        if self.all_calls_bytes < self.call_bytes.max(self.call_lines_bytes) {
            return Err("calls.all_calls_bytes must hold at least one call");
        }
        // Sound of a call nobody is connected to any more never stays longer than this.
        if self.wait_secs > 120 || self.last_lines_secs > 90 {
            return Err("calls.wait_secs is at most 120 and calls.last_lines_secs at most 90");
        }
        Ok(())
    }
}

fn default_max_awaiting_auth() -> usize {
    100
}

#[derive(Debug, Clone, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct ModesConfig {
    pub fast: ModePlan,
    pub balanced: ModePlan,
    pub deep: ModePlan,
    pub max: ModePlan,
}

impl ModesConfig {
    pub fn get(&self, mode: Mode) -> &ModePlan {
        match mode {
            Mode::Fast => &self.fast,
            Mode::Balanced => &self.balanced,
            Mode::Deep => &self.deep,
            Mode::Max => &self.max,
        }
    }

    pub fn get_mut(&mut self, mode: Mode) -> &mut ModePlan {
        match mode {
            Mode::Fast => &mut self.fast,
            Mode::Balanced => &mut self.balanced,
            Mode::Deep => &mut self.deep,
            Mode::Max => &mut self.max,
        }
    }
}

/// How much of the transcript a mode sends: the recent turns only, or the older blocks as well.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum TranscriptScope {
    Recent,
    Full,
}

#[derive(Debug, Clone, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct ModePlan {
    pub primary: String,
    #[serde(default)]
    pub fallback: Option<String>,
    #[serde(default)]
    pub upgrade: Option<String>,
    pub transcript: TranscriptScope,
    /// From the server's catalog and older settings files: live answers write within `[answers]` instead, whatever
    /// the mode.
    pub max_output_tokens: u32,
}

#[derive(Debug, Clone, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct UpgradeConfig {
    pub min_words: usize,
    pub phrases: Vec<String>,
    /// The automatic Balanced upgrade (a hard question also goes to the mode's upgrade model). Off by default: Go
    /// deeper is asked for instead. When on, its answer comes as `better_ready`, never replacing the card's text.
    #[serde(default)]
    pub automatic: bool,
}

/// One route: the model a kind of request runs on, its fallback, its pinned options and its longest answer.
#[derive(Debug, Clone, PartialEq, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct Route {
    pub model: String,
    #[serde(default)]
    pub fallback: Option<String>,
    /// On top of the model's own `options` (effort, thinking, `fallbacks`, `cache_ttl`), and pinned: no setting the app
    /// sends changes them, so the provider cache stays valid for the whole session.
    #[serde(default)]
    pub options: toml::Table,
    /// Go deeper: the most tokens it may write, within `[answers] deeper`. The answer route writes within each kind's
    /// own cap (`[answers]`); its value here is not used.
    pub max_output_tokens: u32,
    /// The longest wait for the first words; the model's own when absent.
    #[serde(default)]
    pub first_token_timeout_ms: Option<u64>,
    /// Stream the answer even from a model held until complete (`hold_until_complete`): its provider continues a
    /// refused answer on a fallback model in the same stream.
    #[serde(default)]
    pub stream: bool,
    /// Room for thinking on top of the visible answer (adaptive thinking counts toward `max_tokens`): the request asks
    /// for the visible cap plus this, and the budget holds both.
    #[serde(default)]
    pub thinking_tokens: u32,
}

/// `[routes]`: answers, help now and every rewrite on one fast model; Go deeper on the plan's heavier model.
#[derive(Debug, Clone, PartialEq, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct RoutesConfig {
    pub answer: Route,
    /// Go deeper on Standard, and on Best (the person chose Best, and the plan and the token have it).
    pub deeper_standard: Route,
    pub deeper_best: Route,
    /// Ask the answer's fallback too when the model has sent nothing after this long, and keep whichever speaks first
    /// (0: never).
    pub hedge_after_ms: u64,
    /// Go deeper at most this often.
    pub deeper_gap_ms: u64,
    /// While connected and quiet, refresh the answer model's cached prefix after this long (its cache lives 5 minutes).
    pub idle_refresh_secs: u64,
    /// Once Go deeper was used, refresh its model's cached prefix after this long (its prefix is cached for an hour).
    pub deeper_refresh_secs: u64,
}

impl Default for RoutesConfig {
    fn default() -> Self {
        let deeper = |model: &str| Route {
            model: model.to_owned(),
            fallback: None,
            options: [
                ("effort".to_owned(), toml::Value::String("medium".into())),
                ("thinking".to_owned(), toml::Value::String("adaptive".into())),
                ("fallbacks".to_owned(), toml::Value::String("default".into())),
                ("cache_ttl".to_owned(), toml::Value::String("1h".into())),
            ]
            .into_iter()
            .collect(),
            max_output_tokens: 1500,
            first_token_timeout_ms: Some(6000),
            stream: true,
            thinking_tokens: 2048,
        };
        RoutesConfig {
            answer: Route {
                model: "claude-haiku-5-5".into(),
                fallback: Some("openai/gpt-oss-120b".into()),
                options: toml::Table::new(),
                max_output_tokens: 300,
                first_token_timeout_ms: None,
                stream: false,
                thinking_tokens: 0,
            },
            deeper_standard: deeper("claude-sonnet-5-5"),
            deeper_best: deeper("claude-opus-5-5"),
            hedge_after_ms: 1200,
            deeper_gap_ms: 5000,
            idle_refresh_secs: 270,
            deeper_refresh_secs: 3000,
        }
    }
}

/// Whether a request with these options asks the provider to keep its cache for an hour (`cache_ttl`), not five minutes.
pub fn caches_an_hour(options: &toml::Table) -> bool {
    options.get("cache_ttl").and_then(|v| v.as_str()) == Some("1h")
}

impl Route {
    /// The request options: the model's own, with the route's on top.
    pub fn options_with(&self, spec: &ModelSpec) -> toml::Table {
        let mut options = spec.options.clone();
        options.extend(self.options.iter().map(|(k, v)| (k.clone(), v.clone())));
        options
    }

    pub fn first_token_timeout(&self, spec: &ModelSpec) -> Duration {
        self.first_token_timeout_ms.map_or_else(|| spec.first_token_timeout(), Duration::from_millis)
    }
}

/// USD per million tokens. A token count times one of these is micro-dollars.
#[derive(Debug, Clone, Copy, PartialEq, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct Price {
    pub input: f64,
    pub cache_write: f64,
    pub cache_read: f64,
    pub output: f64,
}

/// The higher price card some models use for long requests.
#[derive(Debug, Clone, Copy, PartialEq, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct LongContextPrice {
    pub above_tokens: u32,
    pub input: f64,
    pub cache_write: f64,
    pub cache_read: f64,
    pub output: f64,
}

#[derive(Debug, Clone, Copy, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct MockLatency {
    pub first_token_ms: u64,
    pub token_ms: u64,
}

impl Default for MockLatency {
    fn default() -> Self {
        MockLatency { first_token_ms: 300, token_ms: 10 }
    }
}

#[derive(Debug, Clone, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct ModelSpec {
    pub provider: ProviderKind,
    #[serde(default = "enabled_by_default")]
    pub enabled: bool,
    #[serde(default = "default_first_token_timeout_ms")]
    pub first_token_timeout_ms: u64,
    pub price: Price,
    #[serde(default)]
    pub long_context: Option<LongContextPrice>,
    /// What it costs when it is asked in the company's fast way (`speed: "fast"`), whatever the length. The server's catalog leaves it out.
    #[serde(default)]
    pub fast: Option<Price>,
    /// Provider request options, passed on unchanged (effort, thinking): every live answer runs with these.
    #[serde(default)]
    pub options: toml::Table,
    /// Options for the thinking levels Medium and More, accepted from the server's catalog and never used: live
    /// answers never think.
    #[serde(default)]
    pub thinking: BTreeMap<Thinking, toml::Table>,
    #[serde(default)]
    pub mock: MockLatency,
    /// Show none of the answer until it is complete, so that a refusal at the end of the stream is never shown (models
    /// with safety classifiers). Costs the streaming: the first word comes with the last.
    #[serde(default)]
    pub hold_until_complete: bool,
}

fn enabled_by_default() -> bool {
    true
}

fn default_first_token_timeout_ms() -> u64 {
    3000
}

/// The part of `GET /api/internal/assist/providers` that replaces the file's models and mode map.
#[derive(Debug, Clone, Default, Deserialize)]
pub struct Catalog {
    /// Models of a provider this relay has no client for are left out (and logged), so a new provider in the server's
    /// list never makes the whole answer fail.
    #[serde(default, deserialize_with = "known_models")]
    pub models: Option<BTreeMap<String, ModelSpec>>,
    #[serde(default)]
    pub modes: Option<ModesConfig>,
    /// The usage kinds the server takes (since 1.9.0-s).
    #[serde(default)]
    pub usage_kinds: Option<Vec<String>>,
    /// The routes (answer, Go deeper); without them the relay's own stay.
    #[serde(default)]
    pub routes: Option<RoutesConfig>,
    /// Whether the relay takes the sound of captioned calls (`calls.enabled`): the server's switch, without a new
    /// relay. Anything but true or false is as if it were not there, so it can never cost the relay the rest.
    #[serde(default, deserialize_with = "switch")]
    pub calls: Option<bool>,
}

fn switch<'de, D: serde::Deserializer<'de>>(deserializer: D) -> Result<Option<bool>, D::Error> {
    Ok(serde_json::Value::deserialize(deserializer)?.as_bool())
}

/// A name from the server, shortened and limited to plain characters before it goes in a log line.
pub fn safe_name(name: &str) -> String {
    name.chars().filter(|c| c.is_ascii_alphanumeric() || matches!(c, '-' | '_' | '.' | '/' | ':')).take(64).collect()
}

fn known_models<'de, D>(deserializer: D) -> Result<Option<BTreeMap<String, ModelSpec>>, D::Error>
where
    D: serde::Deserializer<'de>,
{
    use serde::de::Error;
    let Some(raw) = Option::<BTreeMap<String, serde_json::Value>>::deserialize(deserializer)? else {
        return Ok(None);
    };
    let mut models = BTreeMap::new();
    for (id, value) in raw {
        let provider = value.get("provider").cloned().unwrap_or_default();
        if serde_json::from_value::<ProviderKind>(provider.clone()).is_err() {
            tracing::warn!(
                event = "catalog_model_skipped",
                model = %safe_name(&id),
                provider = %safe_name(provider.as_str().unwrap_or_default())
            );
            continue;
        }
        models.insert(id, serde_json::from_value(value).map_err(D::Error::custom)?);
    }
    Ok(Some(models))
}

impl ModelSpec {
    /// The price card for a request of `prompt_tokens` input tokens.
    pub fn price_for(&self, prompt_tokens: u32) -> Price {
        match self.long_context {
            Some(long) if prompt_tokens > long.above_tokens => Price {
                input: long.input,
                cache_write: long.cache_write,
                cache_read: long.cache_read,
                output: long.output,
            },
            _ => self.price,
        }
    }

    pub fn first_token_timeout(&self) -> Duration {
        Duration::from_millis(self.first_token_timeout_ms)
    }
}

impl RelayConfig {
    /// The built-in settings. They are checked by the tests, so this cannot fail in a release.
    pub fn built_in() -> Self {
        Self::parse(DEFAULT_CONFIG).unwrap_or_else(|error| panic!("the built-in settings are broken: {error}"))
    }

    pub fn parse(text: &str) -> Result<Self, ConfigError> {
        let config: RelayConfig = toml::from_str(text).map_err(|error| ConfigError::Parse(error.message().to_owned()))?;
        config.validate()?;
        Ok(config)
    }

    pub fn load(path: Option<&PathBuf>) -> Result<Self, ConfigError> {
        match path {
            None => Self::parse(DEFAULT_CONFIG),
            Some(path) => {
                let text = std::fs::read_to_string(path).map_err(|error| ConfigError::Read(error.kind().to_string()))?;
                Self::parse(&text)
            }
        }
    }

    pub fn model(&self, id: &str) -> Option<&ModelSpec> {
        self.models.get(id)
    }

    /// The output tokens that a request to `spec` gets on top of its cap. Thinking counts toward a model's output limit, and
    /// Haiku 5.5 thinks for some questions although its thinking is off, gpt-oss for all of them. Only with `between_tools`
    /// (Sonnet 5.5) a request without tools is answered without thinking, so nothing is held back from the budget for it.
    pub fn room(&self, spec: &ModelSpec) -> u32 {
        let never_thinks = spec.options.get("thinking").and_then(toml::Value::as_str) == Some("between_tools");
        if never_thinks { 0 } else { self.answers.room }
    }

    /// The kind a suggestion's usage is billed as: its own, or `regenerate` for a rewrite of 1.9.0-s (`detailed`,
    /// `humanize`) or 1.9.0-t (`deeper`, `simpler`) a server that hasn't said it takes them would refuse, so it is
    /// still billed whatever the deploy order. Screen help is billed as `help_now` by a server that doesn't take
    /// `screen_help` yet. Practice feedback and "Say it in English" (1.9.0-t, pack 2.1) are billed as
    /// `practice_question` until the server takes them: practice usage stays in the practice allowance either way.
    pub fn usage_kind(&self, kind: SuggestionKind) -> SuggestionKind {
        let new = matches!(
            kind,
            SuggestionKind::Detailed | SuggestionKind::Humanize | SuggestionKind::Deeper | SuggestionKind::Simpler | SuggestionKind::ScreenHelp
        );
        let taken = self.usage_kinds.as_ref().is_some_and(|kinds| kinds.iter().any(|k| k == kind.as_str()));
        match kind {
            SuggestionKind::ScreenHelp if !taken => SuggestionKind::HelpNow,
            SuggestionKind::PracticeFeedback | SuggestionKind::PracticeEnglish if !taken => SuggestionKind::PracticeQuestion,
            _ if new && !taken => SuggestionKind::Regenerate,
            _ => kind,
        }
    }

    /// These settings with the server's models and mode map in place, checked like the file.
    pub fn with_catalog(&self, catalog: Catalog) -> Result<RelayConfig, ConfigError> {
        let mut next = self.clone();
        if let Some(models) = catalog.models {
            next.models = models;
        }
        if let Some(modes) = catalog.modes {
            next.modes = modes;
        }
        if let Some(routes) = catalog.routes {
            next.routes = routes;
        }
        next.usage_kinds = catalog.usage_kinds;
        if let Some(enabled) = catalog.calls {
            next.calls.enabled = enabled;
        }
        next.validate()?;
        Ok(next)
    }

    fn validate(&self) -> Result<(), ConfigError> {
        let invalid = |reason: String| Err(ConfigError::Invalid(reason));
        for (id, spec) in &self.models {
            let mut prices = vec![spec.price.input, spec.price.cache_write, spec.price.cache_read, spec.price.output];
            if let Some(long) = spec.long_context {
                prices.extend([long.input, long.cache_write, long.cache_read, long.output]);
            }
            if let Some(fast) = spec.fast {
                prices.extend([fast.input, fast.cache_write, fast.cache_read, fast.output]);
            }
            if prices.iter().any(|p| !p.is_finite() || *p < 0.0) {
                return invalid(format!("model {id} has a negative or missing price"));
            }
            if spec.first_token_timeout_ms == 0 {
                return invalid(format!("model {id} needs a first_token_timeout_ms above 0"));
            }
        }
        for mode in Mode::LADDER {
            let plan = self.modes.get(mode);
            let named = [Some(&plan.primary), plan.fallback.as_ref(), plan.upgrade.as_ref()];
            for id in named.into_iter().flatten() {
                match self.models.get(id) {
                    None => return invalid(format!("mode {} names the unknown model {id}", mode.as_str())),
                    Some(spec) if !spec.enabled => {
                        return invalid(format!("mode {} names the disabled model {id}", mode.as_str()));
                    }
                    Some(_) => {}
                }
            }
            if plan.max_output_tokens == 0 {
                return invalid(format!("mode {} needs max_output_tokens above 0", mode.as_str()));
            }
        }
        if self.speculative.min_silence_ms == 0 {
            return invalid("speculative.min_silence_ms must be above 0".to_owned());
        }
        if self.context.block_tokens < 200 || self.context.recent_turns == 0 {
            return invalid("context.block_tokens must be at least 200 and context.recent_turns at least 1".to_owned());
        }
        if self.budget.reserve_suggestions == 0 || self.budget.expected_output_tokens == 0 {
            return invalid("budget.reserve_suggestions and budget.expected_output_tokens must be above 0".to_owned());
        }
        if !(0.0..=1.0).contains(&self.budget.upgrade_share) {
            return invalid("budget.upgrade_share must be between 0 and 1".to_owned());
        }
        let limits = &self.limits;
        if [limits.max_message_bytes, limits.max_turn_chars, limits.max_field_chars, limits.max_documents, limits.max_document_chars]
            .contains(&0)
            || limits.messages_per_second == 0
            || limits.burst < limits.messages_per_second
        {
            return invalid("limits must be above 0, and burst at least messages_per_second".to_owned());
        }
        let answers = &self.answers;
        if [answers.natural, answers.shorter, answers.detailed, answers.deeper, answers.translate].contains(&0) {
            return invalid("answers: every cap must be above 0".to_owned());
        }
        if self.session.ping_interval_secs == 0 || self.session.idle_timeout_secs <= self.session.ping_interval_secs {
            return invalid("session.idle_timeout_secs must be longer than session.ping_interval_secs".to_owned());
        }
        self.ears.check().map_err(ConfigError::Invalid)?;
        self.again.check().map_err(ConfigError::Invalid)?;
        self.translate.check().map_err(ConfigError::Invalid)?;
        // Real calls come with a ticket of the server. One switch in a file must never open them to an engine for tests.
        if self.ears.sound == madad_engines::Sound::Test && self.calls.keys.is_empty() {
            return invalid("ears.sound = \"test\" is for a relay with test tickets only: name their keys in calls.keys".to_owned());
        }
        self.calls.validate().map_err(|reason| ConfigError::Invalid(reason.to_owned()))
    }
}

/// A value the whole relay reads and the provider refresh may replace (the settings once the server's catalog is in).
#[derive(Debug)]
pub struct Shared<T>(RwLock<Arc<T>>);

impl<T> Shared<T> {
    pub fn new(value: T) -> Self {
        Shared(RwLock::new(Arc::new(value)))
    }

    pub fn get(&self) -> Arc<T> {
        self.0.read().map_or_else(|poisoned| poisoned.into_inner().clone(), |guard| guard.clone())
    }

    pub fn set(&self, value: T) {
        let value = Arc::new(value);
        match self.0.write() {
            Ok(mut guard) => *guard = value,
            Err(poisoned) => *poisoned.into_inner() = value,
        }
    }
}

/// Which model providers answer: the real ones (live), or deterministic mocks for development, tests and load tests.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum ProviderMode {
    Live,
    Mock,
}

/// A secret value: kept as bytes, never shown by `Debug` or `Display`.
#[derive(Clone)]
pub struct Secret(Vec<u8>);

impl Secret {
    pub fn new(bytes: impl Into<Vec<u8>>) -> Self {
        Secret(bytes.into())
    }

    pub fn expose(&self) -> &[u8] {
        &self.0
    }
}

impl fmt::Debug for Secret {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str("Secret(<redacted>)")
    }
}

/// The `assist_relay` secret needs at least this many bytes.
pub const MIN_SECRET_BYTES: usize = 32;

/// Everything the relay reads from its environment.
#[derive(Debug, Clone)]
pub struct Settings {
    pub bind: SocketAddr,
    pub config_path: Option<PathBuf>,
    /// A pack folder instead of the built-in copy.
    pub pack_dir: Option<PathBuf>,
    pub providers: ProviderMode,
    /// The `assist_relay` secret from Admin -> API Credentials: it signs the assist tokens and the relay's requests
    /// to the server. The current one first, then the previous one while a rotation is under way (tokens only).
    pub secrets: Vec<Secret>,
    pub token_issuer: String,
    /// The server for the internal API (`https://console.example`). Absent in development: the relay then runs on its
    /// own settings and reports nothing.
    pub server_url: Option<String>,
    pub log: String,
}

impl Settings {
    /// The environment; the secrets may come from systemd's credentials instead (`LoadCredentialEncrypted=`), so
    /// they are neither in the environment nor in a plain file.
    pub fn from_env() -> Result<Self, ConfigError> {
        let credentials = std::env::var_os("CREDENTIALS_DIRECTORY").map(PathBuf::from);
        Self::from_lookup(|name| std::env::var(name).ok().or_else(|| credential(credentials.as_deref(), name)))
    }

    /// Reads the settings through `lookup` (the environment in the binary, a map in the tests).
    pub fn from_lookup(lookup: impl Fn(&str) -> Option<String>) -> Result<Self, ConfigError> {
        let bind = match lookup("RELAY_BIND") {
            None => SocketAddr::from(([127, 0, 0, 1], 8787)),
            Some(value) => value.parse().map_err(|_| ConfigError::BadValue {
                name: "RELAY_BIND",
                reason: "use an address and port such as 127.0.0.1:8787",
            })?,
        };
        let providers = match lookup("RELAY_PROVIDERS").as_deref() {
            None | Some("live") => ProviderMode::Live,
            Some("mock") => ProviderMode::Mock,
            Some(_) => return Err(ConfigError::BadValue { name: "RELAY_PROVIDERS", reason: "use live or mock" }),
        };
        let secret = |name: &'static str| -> Result<Option<Secret>, ConfigError> {
            match lookup(name) {
                None => Ok(None),
                Some(value) if value.len() < MIN_SECRET_BYTES => {
                    Err(ConfigError::BadValue { name, reason: "use at least 32 characters (openssl rand -base64 48)" })
                }
                Some(value) => Ok(Some(Secret::new(value.into_bytes()))),
            }
        };
        let current = secret("RELAY_SECRET")?.ok_or(ConfigError::Missing { name: "RELAY_SECRET" })?;
        let mut secrets = vec![current];
        secrets.extend(secret("RELAY_SECRET_PREVIOUS")?);
        let server_url = match lookup("RELAY_SERVER_URL") {
            None => None,
            Some(url) => {
                let url = url.trim().trim_end_matches('/').to_owned();
                let local = ["http://127.0.0.1", "http://localhost", "http://[::1]"].iter().any(|p| url.starts_with(p));
                if !url.starts_with("https://") && !local {
                    return Err(ConfigError::BadValue { name: "RELAY_SERVER_URL", reason: "use https:// (http:// only for this machine)" });
                }
                Some(url)
            }
        };
        // `RELAY_PACK_DIR=` with nothing after it (an environment file's line left empty) is a mistake, not the
        // built-in pack: the relay says so instead of looking for a pack in its working folder.
        let pack_dir = match lookup("RELAY_PACK_DIR") {
            None => None,
            Some(dir) if dir.trim().is_empty() => {
                return Err(ConfigError::BadValue {
                    name: "RELAY_PACK_DIR",
                    reason: "it is set but empty; delete the line to use the pack built into the relay, or name a pack folder",
                });
            }
            Some(dir) => Some(PathBuf::from(dir)),
        };
        Ok(Settings {
            bind,
            config_path: lookup("RELAY_CONFIG").map(PathBuf::from),
            pack_dir,
            providers,
            secrets,
            token_issuer: lookup("RELAY_TOKEN_ISSUER").unwrap_or_else(|| "echoledger".to_owned()),
            server_url,
            log: lookup("RELAY_LOG").unwrap_or_else(|| "info".to_owned()),
        })
    }
}

/// The systemd credential that stands in for a secret missing from the environment.
const CREDENTIALS: [(&str, &str); 2] = [("RELAY_SECRET", "relay_secret"), ("RELAY_SECRET_PREVIOUS", "relay_secret_previous")];

/// A secret from systemd's credentials folder: `relay_secret` for `RELAY_SECRET`, `relay_secret_previous` for
/// `RELAY_SECRET_PREVIOUS`. Nothing else is read from there.
fn credential(dir: Option<&Path>, name: &str) -> Option<String> {
    let file = CREDENTIALS.iter().find(|(variable, _)| *variable == name)?.1;
    let text = std::fs::read_to_string(dir?.join(file)).ok()?;
    Some(text.trim_end_matches(['\r', '\n']).to_owned())
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::collections::HashMap;

    #[test]
    fn secrets_can_come_from_systemd_credentials_and_nothing_else_does() {
        let dir = std::env::temp_dir().join(format!("assist-relay-credentials-{}", std::process::id()));
        std::fs::create_dir_all(&dir).unwrap();
        let secret = "k".repeat(40);
        std::fs::write(dir.join("relay_secret"), format!("{secret}\n")).unwrap();
        std::fs::write(dir.join("relay_bind"), "0.0.0.0:1").unwrap();
        assert_eq!(credential(Some(&dir), "RELAY_SECRET").as_deref(), Some(secret.as_str()), "the newline is dropped");
        assert_eq!(credential(Some(&dir), "RELAY_SECRET_PREVIOUS"), None, "no file, no secret");
        assert_eq!(credential(Some(&dir), "RELAY_BIND"), None, "only the secrets");
        assert_eq!(credential(None, "RELAY_SECRET"), None);
        std::fs::remove_dir_all(&dir).unwrap();
    }

    #[test]
    fn the_built_in_settings_are_valid_and_map_the_plan_modes() {
        let config = RelayConfig::parse(DEFAULT_CONFIG).expect("valid");
        assert_eq!(config.modes.fast.primary, "claude-haiku-5-5");
        assert_eq!(config.modes.fast.fallback.as_deref(), Some("openai/gpt-oss-120b"));
        assert_eq!(config.model("openai/gpt-oss-120b").map(|m| m.provider), Some(ProviderKind::Groq));
        assert_eq!(config.modes.balanced.primary, "claude-haiku-5-5");
        assert_eq!(config.modes.balanced.upgrade.as_deref(), Some("claude-sonnet-5-5"));
        assert_eq!(config.modes.deep.primary, "claude-sonnet-5-5");
        assert_eq!(config.modes.max.primary, "claude-opus-5-5");
        assert_eq!(config.speculative.min_silence_ms, 128);
        assert_eq!(config.speculative.restart_window_ms, 700);
        assert_eq!(config.context.block_tokens, 1500);
    }

    #[test]
    fn only_a_relay_with_test_tickets_of_its_own_may_hear_test_sound() {
        let test = DEFAULT_CONFIG.replacen("sound = \"customers\"", "sound = \"test\"", 1);
        assert_ne!(test, DEFAULT_CONFIG);
        assert!(matches!(RelayConfig::parse(&test), Err(ConfigError::Invalid(_))), "its tickets would come from the server");
        let key = "keys = [{ kid = \"test\", alg = \"EdDSA\", public = \"11qYAYKxCrfVS_7TyWQHOg7hcvPapiMlrwIaaPcHURo\" }]";
        let own = test.replacen("[calls]\n", &format!("[calls]\n{key}\n"), 1);
        assert_ne!(own, test);
        assert!(RelayConfig::parse(&own).is_ok());
        assert_eq!(RelayConfig::parse(DEFAULT_CONFIG).unwrap().ears.sound, madad_engines::Sound::Customers);
    }

    #[test]
    fn a_mode_naming_an_unknown_or_disabled_model_is_refused() {
        let unknown = DEFAULT_CONFIG.replacen("primary = \"claude-opus-5-5\"", "primary = \"claude-nothing\"", 1);
        assert!(matches!(RelayConfig::parse(&unknown), Err(ConfigError::Invalid(_))));
        let disabled = DEFAULT_CONFIG.replacen("primary = \"claude-opus-5-5\"", "primary = \"gpt-6-luna\"", 1);
        assert!(matches!(RelayConfig::parse(&disabled), Err(ConfigError::Invalid(_))));
    }

    #[test]
    fn unknown_keys_are_refused() {
        let typo = DEFAULT_CONFIG.replacen("min_silence_ms = 128", "min_silence = 128", 1);
        assert!(matches!(RelayConfig::parse(&typo), Err(ConfigError::Parse(_))));
    }

    #[test]
    fn the_long_context_price_starts_above_its_threshold() {
        let config = RelayConfig::built_in();
        let haiku = config.model("claude-haiku-5-5").unwrap();
        assert_eq!(haiku.price_for(100_000).input, 0.10);
        assert_eq!(haiku.price_for(100_001).input, 0.50);
    }

    fn env(pairs: &[(&str, &str)]) -> impl Fn(&str) -> Option<String> {
        let map: HashMap<String, String> = pairs.iter().map(|(k, v)| ((*k).to_owned(), (*v).to_owned())).collect();
        move |name| map.get(name).cloned()
    }

    #[test]
    fn the_environment_needs_a_long_secret_and_never_shows_it() {
        assert!(matches!(Settings::from_lookup(env(&[])), Err(ConfigError::Missing { .. })));
        assert!(matches!(Settings::from_lookup(env(&[("RELAY_SECRET", "short")])), Err(ConfigError::BadValue { .. })));
        let secret = "s".repeat(40);
        let settings = Settings::from_lookup(env(&[("RELAY_SECRET", &secret), ("RELAY_PROVIDERS", "mock")])).unwrap();
        assert_eq!(settings.providers, ProviderMode::Mock);
        assert_eq!(settings.bind.to_string(), "127.0.0.1:8787");
        assert_eq!(settings.server_url, None);
        assert!(!format!("{settings:?}").contains(&secret));
    }

    #[test]
    fn an_empty_pack_folder_setting_is_refused_with_its_name_and_the_way_back() {
        let secret = "s".repeat(40);
        let with = |dir: &str| Settings::from_lookup(env(&[("RELAY_SECRET", &secret), ("RELAY_PACK_DIR", dir)]));
        for empty in ["", "  "] {
            let error = with(empty).unwrap_err();
            assert!(matches!(error, ConfigError::BadValue { name: "RELAY_PACK_DIR", .. }), "{error}");
            assert_eq!(
                error.to_string(),
                "RELAY_PACK_DIR is not valid: it is set but empty; delete the line to use the pack built into the relay, or name a pack folder"
            );
        }
        assert_eq!(with("/etc/assist-relay/pack").unwrap().pack_dir, Some(PathBuf::from("/etc/assist-relay/pack")));
        assert_eq!(Settings::from_lookup(env(&[("RELAY_SECRET", &secret)])).unwrap().pack_dir, None);
    }

    #[test]
    fn a_previous_secret_is_kept_for_rotations() {
        let current = "c".repeat(40);
        let previous = "p".repeat(40);
        let settings = Settings::from_lookup(env(&[("RELAY_SECRET", &current), ("RELAY_SECRET_PREVIOUS", &previous)])).unwrap();
        assert_eq!(settings.secrets.len(), 2);
        assert_eq!(settings.secrets[1].expose(), previous.as_bytes());
    }

    #[test]
    fn the_server_url_must_be_https_unless_it_is_this_machine() {
        let secret = "s".repeat(40);
        let with = |url: &str| Settings::from_lookup(env(&[("RELAY_SECRET", &secret), ("RELAY_SERVER_URL", url)]));
        assert_eq!(with("https://console.example/").unwrap().server_url.as_deref(), Some("https://console.example"));
        assert!(with("http://127.0.0.1:8000").is_ok());
        assert!(matches!(with("http://console.example"), Err(ConfigError::BadValue { .. })));
    }

    #[test]
    fn the_servers_catalog_replaces_models_and_modes_after_the_same_checks() {
        let config = RelayConfig::built_in();
        let catalog: Catalog = serde_json::from_str(
            r#"{"modes":{"fast":{"primary":"claude-sonnet-5-5","transcript":"recent","max_output_tokens":200},
                         "balanced":{"primary":"claude-haiku-5-5","transcript":"full","max_output_tokens":300},
                         "deep":{"primary":"claude-sonnet-5-5","transcript":"full","max_output_tokens":400},
                         "max":{"primary":"claude-opus-5-5","transcript":"full","max_output_tokens":500}}}"#,
        )
        .unwrap();
        let next = config.with_catalog(catalog).unwrap();
        assert_eq!(next.modes.fast.primary, "claude-sonnet-5-5");
        assert_eq!(next.models.len(), config.models.len());
        let broken: Catalog = serde_json::from_str(r#"{"models":{}}"#).unwrap();
        assert!(config.with_catalog(broken).is_err(), "modes would name missing models");
    }

    #[test]
    fn captioned_calls_are_off_until_the_server_switches_them_on_and_an_odd_switch_changes_nothing() {
        let config = RelayConfig::built_in();
        assert!(!config.calls.enabled);
        assert_eq!(config.calls, CallsConfig::default(), "relay.toml says what the code says");
        // A settings file from before the section still starts the relay, with calls off.
        let start = DEFAULT_CONFIG.find("\n[calls]").unwrap();
        let end = start + 1 + DEFAULT_CONFIG[start + 1..].find("\n[").unwrap();
        let older = RelayConfig::parse(&[&DEFAULT_CONFIG[..start], &DEFAULT_CONFIG[end..]].concat()).unwrap();
        assert!(!older.calls.enabled);

        let with = |catalog: &str| config.with_catalog(serde_json::from_str(catalog).unwrap()).unwrap().calls.enabled;
        assert!(with(r#"{"calls":true}"#));
        for off in [r#"{"calls":false}"#, "{}", r#"{"calls":null}"#, r#"{"calls":"yes"}"#, r#"{"calls":{"enabled":true}}"#] {
            assert!(!with(off), "{off}");
        }
    }

    #[test]
    fn a_limit_of_captioned_calls_that_protects_nothing_is_refused() {
        let with = |from: &str, to: &str| {
            assert!(DEFAULT_CONFIG.contains(from), "{from}");
            RelayConfig::parse(&DEFAULT_CONFIG.replacen(from, to, 1))
        };
        assert!(with("calls_per_user = 3", "calls_per_user = 0").is_err());
        assert!(with("side_burst_bytes = 50000", "side_burst_bytes = 100").is_err());
        assert!(with("all_calls_bytes = 530000000", "all_calls_bytes = 14000000").is_err());
        assert!(with("wait_secs = 120", "wait_secs = 121").is_err());
        assert!(with("wait_secs = 120", "wait_secs = 60").is_ok());
    }

    /// The live answers have their memory whatever the calls do: with every session at its most, every call open, and sound
    /// and lines at their ceiling, the relay stays under 80 % of what its service may use.
    #[test]
    fn the_ceiling_for_calls_leaves_the_live_answers_their_memory() {
        let unit = std::fs::read_to_string(Path::new(env!("CARGO_MANIFEST_DIR")).join("../../deploy/relay/assist-relay.service")).unwrap();
        let gigabytes: usize = unit.lines().find_map(|line| line.strip_prefix("MemoryMax=")?.strip_suffix('G')?.parse().ok()).expect("MemoryMax in G");
        let config = RelayConfig::built_in();
        let sessions = config.limits.max_connections * 1024 * 1024;
        // With a margin over what tests/hearing_load.rs shows: 1.2 in memory for a counted byte, and 40 KiB for a call
        // without any. The lines it still hears again are not counted, so they are here at their most.
        let one = 40 * 1024 + crate::hearing::lines::MAX_LINES_BYTES;
        let calls = config.calls.all_calls_bytes / 10 * 12 + config.calls.max_calls * one;
        let most = (gigabytes << 30) / 10 * 8;
        assert!(sessions + calls <= most, "{} MB of {} MB", (sessions + calls) / 1_000_000, most / 1_000_000);
    }

    /// With every call that has a place, no call of an honest app loses its checks because of the others: each has room for 90
    /// seconds of both sides, one clip and the lines it always keeps, and the last tenth stays free.
    #[test]
    fn every_call_that_has_a_place_has_room() {
        let calls = RelayConfig::built_in().calls;
        // 48 kbit/s for each side, and what every piece takes beside its sound.
        let (sound, clip) = (90 * 2 * 6_300, 150_000);
        let all = calls.max_calls * (sound + clip + crate::hearing::FEW_LINES);
        assert!(all <= calls.all_calls_bytes / 10 * 9, "{} MB of {} MB", all / 1_000_000, calls.all_calls_bytes / 1_000_000);
    }
}
