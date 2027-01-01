//! Deterministic mocked models: fixed answers streamed word by word at each model's latency from the settings, SKIP for
//! words that are not a question, and a cache that behaves like the providers' (a prefix written at a cache point is
//! read back by the next request with the same prefix). Nothing leaves the process.

use std::collections::hash_map::DefaultHasher;
use std::collections::{BTreeMap, HashSet, VecDeque};
use std::hash::{Hash, Hasher};
use std::sync::atomic::{AtomicU64, Ordering};
use std::sync::{Arc, Mutex};
use std::time::Duration;

use futures_util::future::BoxFuture;
use futures_util::{FutureExt, StreamExt, stream};

use super::{CompletionRequest, Provider, ProviderError, Purpose, StreamEvent, TokenStream, Usage};
use crate::config::{MockLatency, RelayConfig, caches_an_hour};
use crate::domain::ProviderKind;
use crate::text::{looks_like_question, normalize, words};

/// Prefixes shorter than this are not cached (the providers' minimum).
pub const MIN_CACHE_TOKENS: u32 = 512;
/// So many prefixes are remembered at once.
const MAX_CACHED: usize = 10_000;

/// Counts shared by every mock of a relay.
#[derive(Debug, Default)]
pub struct MockStats {
    pub requests: AtomicU64,
    pub completed: AtomicU64,
    /// Streams dropped before their end: the relay cancelled them.
    pub cancelled: AtomicU64,
    pub warmed: AtomicU64,
}

impl MockStats {
    pub fn get(counter: &AtomicU64) -> u64 {
        counter.load(Ordering::SeqCst)
    }
}

/// A scripted answer for the next request (tests).
#[derive(Debug, Clone)]
pub enum MockBehavior {
    /// Fail before the first token.
    Fail(ProviderError),
    /// Fail after this long, with no token sent (a model that gives up while a hedge is racing it).
    FailAfter(Duration, ProviderError),
    /// Never send a token, so the relay's first-token timeout fires.
    Stall,
    /// Stream this text instead of the usual answer.
    Reply(String),
    /// Stream this text, and stop there at the output limit.
    CutOff(String),
    /// Think for this long, then end without a word after so many output tokens.
    OnlyThinks(Duration, u32),
    /// The usual answer, starting this much later than the model's latency.
    Late(Duration),
    /// The usual answer's first this-many words, then a dropped connection.
    Break(usize),
    /// This text, word by word, then this error (a refusal at the end, as Claude's `stop_reason: "refusal"`).
    ReplyThenFail(String, ProviderError),
    /// The usual answer, complete, but no token counts (some providers send none).
    NoUsage,
    /// The stream panics when it is first read (a bug in a provider client).
    Panic,
    /// The usual answer's first this-many words, then the provider's server-side fallback hands over to this model (a
    /// refusal mark and the handoff), its next words, and then nothing more until the answer is cancelled.
    HandoffThenStall(usize, String),
    /// As `HandoffThenStall`, but the handed-over model writes the rest of the answer and the stream ends with the
    /// final counts for the whole of it, without each attempt's (no `Attempts`).
    HandoffThenDone(usize, String),
}

#[derive(Debug)]
pub struct MockProvider {
    kind: ProviderKind,
    latency: BTreeMap<String, MockLatency>,
    cache: Mutex<HashSet<(String, u64)>>,
    script: Mutex<VecDeque<MockBehavior>>,
    /// Behaviours for the next warm-ups (Fail and Stall), apart from the answers' script.
    warm_script: Mutex<VecDeque<MockBehavior>>,
    /// What it was asked, for a test that looks at it later. None: it keeps nothing.
    seen: Option<Mutex<Seen>>,
    stats: Arc<MockStats>,
}

/// Every request so far, each list in the order they came. It only ever grows.
#[derive(Debug, Default)]
struct Seen {
    requests: Vec<(String, Purpose)>,
    options: Vec<toml::Table>,
    /// The output limits.
    outputs: Vec<u32>,
    /// The pictures: media type and base64 length.
    images: Vec<Option<(&'static str, usize)>>,
    /// The whole texts.
    contexts: Vec<String>,
    /// The model of every warm-up.
    warms: Vec<String>,
}

const DEFAULT_LATENCY: MockLatency = MockLatency { first_token_ms: 300, token_ms: 10 };

impl MockProvider {
    pub fn new(kind: ProviderKind, config: &RelayConfig, stats: Arc<MockStats>) -> Self {
        let latency = config.models.iter().filter(|(_, spec)| spec.provider == kind).map(|(id, spec)| (id.clone(), spec.mock)).collect();
        MockProvider {
            kind,
            latency,
            cache: Mutex::new(HashSet::new()),
            script: Mutex::new(VecDeque::new()),
            warm_script: Mutex::new(VecDeque::new()),
            seen: Some(Mutex::default()),
            stats,
        }
    }

    /// One that keeps nothing of what it is asked: a request's text is about 20 KB, and a relay that runs on mocked models
    /// answers for hours.
    pub fn forgetful(kind: ProviderKind, config: &RelayConfig, stats: Arc<MockStats>) -> Self {
        MockProvider { seen: None, ..Self::new(kind, config, stats) }
    }

    fn seen<T: Default>(&self, part: impl FnOnce(&Seen) -> T) -> T {
        self.seen.as_ref().and_then(|seen| seen.lock().ok().map(|seen| part(&seen))).unwrap_or_default()
    }

    /// Queues a behaviour for the next request to this provider.
    pub fn push(&self, behavior: MockBehavior) {
        if let Ok(mut script) = self.script.lock() {
            script.push_back(behavior);
        }
    }

    /// Queues a behaviour for the next warm-up (Fail or Stall; anything else warms as usual).
    pub fn push_warm(&self, behavior: MockBehavior) {
        if let Ok(mut script) = self.warm_script.lock() {
            script.push_back(behavior);
        }
    }

    /// Every request so far: the model and what it was for.
    pub fn requests(&self) -> Vec<(String, Purpose)> {
        self.seen(|seen| seen.requests.clone())
    }

    /// Every request's output limit so far, in order.
    pub fn outputs(&self) -> Vec<u32> {
        self.seen(|seen| seen.outputs.clone())
    }

    /// The model of every warm-up so far, in order.
    pub fn warms(&self) -> Vec<String> {
        self.seen(|seen| seen.warms.clone())
    }

    /// Every request's picture so far (media type and base64 length), in order.
    pub fn images(&self) -> Vec<Option<(&'static str, usize)>> {
        self.seen(|seen| seen.images.clone())
    }

    /// Every request's whole text so far, in order.
    pub fn contexts(&self) -> Vec<String> {
        self.seen(|seen| seen.contexts.clone())
    }

    /// Every request's options so far (effort, thinking), in order.
    pub fn options(&self) -> Vec<toml::Table> {
        self.seen(|seen| seen.options.clone())
    }

    fn latency_for(&self, model: &str) -> MockLatency {
        self.latency.get(model).copied().unwrap_or(DEFAULT_LATENCY)
    }

    /// Cache accounting: the longest prefix at a cache point seen before is read; up to the last cache point is
    /// written, for an hour when the request asks for it; the rest is plain input.
    fn account(&self, request: &CompletionRequest) -> Usage {
        let (model, context) = (request.model.as_str(), &request.context);
        let mut hasher = DefaultHasher::new();
        let mut tokens = 0u32;
        let mut points = Vec::new();
        for segment in &context.segments {
            segment.text.hash(&mut hasher);
            tokens += segment.tokens;
            if segment.cache_after && tokens >= MIN_CACHE_TOKENS {
                points.push((tokens, hasher.finish()));
            }
        }
        let Ok(mut cache) = self.cache.lock() else {
            return Usage { input_tokens: tokens, ..Usage::default() };
        };
        let hit = points.iter().filter(|(_, hash)| cache.contains(&(model.to_owned(), *hash))).map(|(t, _)| *t).max().unwrap_or(0);
        let last = points.last().map_or(0, |(t, _)| *t);
        // The providers forget a prefix after some minutes too.
        if cache.len() > MAX_CACHED {
            cache.clear();
        }
        for (_, hash) in points {
            cache.insert((model.to_owned(), hash));
        }
        let written = last.saturating_sub(hit);
        let hour = if caches_an_hour(&request.options) { written } else { 0 };
        Usage { input_tokens: tokens - hit - written, cached_input_tokens: hit, cache_write_tokens: written, cache_write_hour_tokens: hour, output_tokens: 0 }
    }
}

/// The mock's practice questions, in order.
pub const PRACTICE: [&str; 5] = [
    "Tell me about yourself and your current role?",
    "What is a project you are proud of, and what was your part in it?",
    "How do you handle a deadline you cannot meet?",
    "Why are you interested in this role?",
    "What would you do in your first month here?",
];

/// The mock's answer: SKIP for words that are not a question, otherwise a short answer in the natural style, its key
/// words marked.
pub fn mock_reply(purpose: Purpose, question: &str) -> String {
    let normalized = normalize(question);
    let topic = words(&normalized).into_iter().take(4).collect::<Vec<_>>().join(" ");
    let topic = if topic.is_empty() { "this".to_owned() } else { topic };
    match purpose {
        Purpose::Answer if !looks_like_question(question) => "SKIP".to_owned(),
        Purpose::Answer | Purpose::HelpNow => {
            format!("Yes, I can answer that about {topic}. I'd start with the ⟦main point⟧ and one ⟦example⟧ from my own work.")
        }
        Purpose::Regenerate => format!("Here is another way to answer {topic}. My ⟦last project⟧ taught me to ⟦plan early⟧."),
        Purpose::Shorter => "Yes, I can do that ⟦quickly⟧ and ⟦well⟧.".to_owned(),
        Purpose::Formal => "I would be glad to explain. I have worked on ⟦two similar projects⟧, both ⟦delivered on time⟧.".to_owned(),
        Purpose::Detailed => format!(
            "Yes, and here is why, about {topic}. I built the ⟦payments service⟧ in my last role. It ⟦shipped on time⟧, and I can walk you through it."
        ),
        Purpose::Deeper => format!(
            "Here is how it works, about {topic}. The ⟦scheduler⟧ runs timed jobs, and slow work goes to a ⟦queue⟧.\nCode:\n$schedule->job(new SendInvoices)->dailyAt('02:00');"
        ),
        Purpose::Simpler => "I can do this. I did it ⟦before⟧, ⟦many times⟧.".to_owned(),
        Purpose::Humanize => "I'd say two years, mostly on the ⟦payments⟧ side. I'm happy to walk you through ⟦one project⟧.".to_owned(),
        Purpose::Translate => "اردو: وہ آپ کے تجربے کے بارے میں پوچھ رہے ہیں۔\nSay: I have two years of experience.".to_owned(),
        Purpose::Warm => String::new(),
        // `question` is the question's number.
        Purpose::PracticeQuestion => {
            let index: usize = question.trim().parse().unwrap_or(1);
            PRACTICE[(index.max(1) - 1) % PRACTICE.len()].to_owned()
        }
        // `question` is Me's answer: feedback from its first words, as JSON, nothing invented.
        Purpose::PracticeFeedback => serde_json::json!({
            "good": "You answered the question directly.",
            "tip": "Add one result from your own work.",
            "better_answer": format!("I'd say this: {}", question.lines().last().unwrap_or("").trim()),
            "english_fix": null,
        })
        .to_string(),
        Purpose::PracticeEnglish => format!("In simple English: {}", question.lines().last().unwrap_or("").trim()),
        // `question` is the new lines of the call: each line with a number becomes a fact.
        Purpose::Facts => {
            let facts: Vec<String> =
                question.lines().filter(|line| line.chars().any(|c| c.is_ascii_digit())).map(|line| line.trim().to_owned()).collect();
            if facts.is_empty() { "NONE".to_owned() } else { facts.join("\n") }
        }
        Purpose::Summary => format!("The call so far: {} new lines, starting with {}.", question.lines().count(), topic),
        // Screen help's labelled shape (src/vision), naming nothing it could not have seen.
        Purpose::ScreenHelp => format!(
            "SAY: I can see the ⟦window⟧ you shared, so I'll keep this short. I'd start with ⟦{topic}⟧ and go from there.\nWHERE: NONE\nNEXT: NONE\nSEEN: NONE\nPLAN: NONE"
        ),
    }
}

/// Counts a stream as completed or cancelled when it is dropped.
struct CancelGuard {
    stats: Arc<MockStats>,
    finished: bool,
}

impl Drop for CancelGuard {
    fn drop(&mut self) {
        let counter = if self.finished { &self.stats.completed } else { &self.stats.cancelled };
        counter.fetch_add(1, Ordering::SeqCst);
    }
}

struct Streaming {
    /// The input side, sent at once as providers do at the start of a stream.
    early: Option<Usage>,
    chunks: VecDeque<String>,
    first: Duration,
    next: Duration,
    started: bool,
    cut: bool,
    usage: Option<Usage>,
    guard: CancelGuard,
}

impl Provider for MockProvider {
    fn kind(&self) -> ProviderKind {
        self.kind
    }

    fn stream(&self, request: CompletionRequest) -> TokenStream {
        self.stats.requests.fetch_add(1, Ordering::SeqCst);
        if let Some(Ok(mut seen)) = self.seen.as_ref().map(Mutex::lock) {
            seen.requests.push((request.model.clone(), request.purpose));
            seen.options.push(request.options.clone());
            seen.outputs.push(request.max_output_tokens);
            seen.contexts.push(request.context.text());
            seen.images.push(request.image.as_ref().map(|image| (image.media_type, image.base64.len())));
        }
        let latency = self.latency_for(&request.model);
        let behavior = self.script.lock().ok().and_then(|mut script| script.pop_front());
        let mut first = Duration::from_millis(latency.first_token_ms);
        let cut = matches!(behavior, Some(MockBehavior::CutOff(_)));
        let text = match behavior {
            Some(MockBehavior::Fail(error)) => {
                let delay = first / 4;
                return stream::once(async move {
                    tokio::time::sleep(delay).await;
                    Err(error)
                })
                .boxed();
            }
            Some(MockBehavior::FailAfter(delay, error)) => {
                return stream::once(async move {
                    tokio::time::sleep(delay).await;
                    Err(error)
                })
                .boxed();
            }
            Some(MockBehavior::OnlyThinks(time, output_tokens)) => {
                let usage = self.account(&request);
                // Counted as completed when the stream is dropped: it ends normally, only without a word.
                let guard = Arc::new(CancelGuard { stats: self.stats.clone(), finished: true });
                let events = [
                    (Duration::ZERO, StreamEvent::Usage(usage)),
                    (first, StreamEvent::Thinking),
                    (time, StreamEvent::Cut),
                    (Duration::ZERO, StreamEvent::Usage(Usage { output_tokens, ..usage })),
                ];
                return stream::iter(events)
                    .then(move |(wait, event)| {
                        let _held = guard.clone();
                        async move {
                            tokio::time::sleep(wait).await;
                            Ok(event)
                        }
                    })
                    .boxed();
            }
            Some(MockBehavior::Stall) => {
                let guard = CancelGuard { stats: self.stats.clone(), finished: false };
                return stream::once(async move {
                    let _guard = guard;
                    std::future::pending::<()>().await;
                    Err(ProviderError::Timeout)
                })
                .boxed();
            }
            Some(MockBehavior::Reply(text) | MockBehavior::CutOff(text)) => text,
            Some(MockBehavior::Late(extra)) => {
                first += extra;
                mock_reply(request.purpose, &request.question)
            }
            Some(MockBehavior::Break(words)) => {
                let next = Duration::from_millis(latency.token_ms);
                let chunks: Vec<String> =
                    mock_reply(request.purpose, &request.question).split_inclusive(char::is_whitespace).take(words).map(str::to_owned).collect();
                let guard = CancelGuard { stats: self.stats.clone(), finished: false };
                let texts = stream::iter(chunks.into_iter().enumerate()).then(move |(i, chunk)| async move {
                    tokio::time::sleep(if i == 0 { first } else { next }).await;
                    Ok(StreamEvent::Text(chunk))
                });
                let broken = stream::once(async move {
                    let _guard = guard;
                    Err(ProviderError::Unavailable)
                });
                return texts.chain(broken).boxed();
            }
            Some(MockBehavior::ReplyThenFail(text, error)) => {
                let next = Duration::from_millis(latency.token_ms);
                let chunks: Vec<String> = text.split_inclusive(char::is_whitespace).map(str::to_owned).collect();
                let guard = CancelGuard { stats: self.stats.clone(), finished: false };
                let texts = stream::iter(chunks.into_iter().enumerate()).then(move |(i, chunk)| async move {
                    tokio::time::sleep(if i == 0 { first } else { next }).await;
                    Ok(StreamEvent::Text(chunk))
                });
                let failed = stream::once(async move {
                    let _guard = guard;
                    Err(error)
                });
                return texts.chain(failed).boxed();
            }
            Some(behavior @ (MockBehavior::HandoffThenStall(..) | MockBehavior::HandoffThenDone(..))) => {
                let (words, to, done) = match behavior {
                    MockBehavior::HandoffThenStall(words, to) => (words, to, false),
                    MockBehavior::HandoffThenDone(words, to) => (words, to, true),
                    _ => unreachable!("matched above"),
                };
                let next = Duration::from_millis(latency.token_ms);
                let mut usage = self.account(&request);
                usage.output_tokens = 0;
                let chunks: Vec<String> = mock_reply(request.purpose, &request.question).split_inclusive(char::is_whitespace).map(str::to_owned).collect();
                let (before, after) = chunks.split_at(words.min(chunks.len()));
                let mut events = vec![StreamEvent::Usage(usage)];
                events.extend(before.iter().cloned().map(StreamEvent::Text));
                events.push(StreamEvent::Refusal("cyber".into()));
                events.push(StreamEvent::Handoff(to));
                if done {
                    events.extend(after.iter().cloned().map(StreamEvent::Text));
                    usage.output_tokens = u32::try_from(chunks.len()).unwrap_or(u32::MAX);
                    events.push(StreamEvent::Usage(usage));
                    // Counted as completed when the stream is dropped: it ends normally.
                    let guard = Arc::new(CancelGuard { stats: self.stats.clone(), finished: true });
                    return stream::iter(events.into_iter().enumerate())
                        .then(move |(i, event)| {
                            let _held = guard.clone();
                            let wait = match (&event, i) {
                                (StreamEvent::Text(_), 1) => first,
                                (StreamEvent::Text(_), _) => next,
                                _ => Duration::ZERO,
                            };
                            async move {
                                tokio::time::sleep(wait).await;
                                Ok(event)
                            }
                        })
                        .boxed();
                }
                events.extend(after.iter().take(3).cloned().map(StreamEvent::Text));
                let guard = CancelGuard { stats: self.stats.clone(), finished: false };
                let shown = stream::iter(events.into_iter().enumerate()).then(move |(i, event)| async move {
                    let wait = match (&event, i) {
                        (StreamEvent::Text(_), 1) => first,
                        (StreamEvent::Text(_), _) => next,
                        _ => Duration::ZERO,
                    };
                    tokio::time::sleep(wait).await;
                    Ok(event)
                });
                let stalled = stream::once(async move {
                    let _guard = guard;
                    std::future::pending::<()>().await;
                    Err(ProviderError::Timeout)
                });
                return shown.chain(stalled).boxed();
            }
            Some(MockBehavior::Panic) => {
                return stream::poll_fn(|_| -> std::task::Poll<Option<Result<StreamEvent, ProviderError>>> {
                    panic!("the mock provider panics, as asked")
                })
                .boxed();
            }
            Some(MockBehavior::NoUsage) => {
                let next = Duration::from_millis(latency.token_ms);
                let chunks: Vec<String> =
                    mock_reply(request.purpose, &request.question).split_inclusive(char::is_whitespace).map(str::to_owned).collect();
                // Counted as completed when the stream is dropped: it ends normally, only without counts.
                let guard = Arc::new(CancelGuard { stats: self.stats.clone(), finished: true });
                return stream::iter(chunks.into_iter().enumerate())
                    .then(move |(i, chunk)| {
                        let _held = guard.clone();
                        async move {
                            tokio::time::sleep(if i == 0 { first } else { next }).await;
                            Ok(StreamEvent::Text(chunk))
                        }
                    })
                    .boxed();
            }
            None => mock_reply(request.purpose, &request.question),
        };
        let chunks: VecDeque<String> = text.split_inclusive(char::is_whitespace).map(str::to_owned).collect();
        let mut usage = self.account(&request);
        usage.output_tokens = u32::try_from(chunks.len()).unwrap_or(u32::MAX);
        let early = Some(Usage { output_tokens: 0, ..usage });
        let state = Streaming {
            early,
            chunks,
            first,
            next: Duration::from_millis(latency.token_ms),
            started: false,
            cut,
            usage: Some(usage),
            guard: CancelGuard { stats: self.stats.clone(), finished: false },
        };
        stream::unfold(state, |mut state| async move {
            if let Some(early) = state.early.take() {
                return Some((Ok(StreamEvent::Usage(early)), state));
            }
            if let Some(chunk) = state.chunks.pop_front() {
                tokio::time::sleep(if state.started { state.next } else { state.first }).await;
                state.started = true;
                return Some((Ok(StreamEvent::Text(chunk)), state));
            }
            if std::mem::take(&mut state.cut) {
                return Some((Ok(StreamEvent::Cut), state));
            }
            let usage = state.usage.take()?;
            state.guard.finished = true;
            Some((Ok(StreamEvent::Usage(usage)), state))
        })
        .boxed()
    }

    fn warm(&self, request: CompletionRequest) -> BoxFuture<'static, Result<Usage, ProviderError>> {
        self.stats.warmed.fetch_add(1, Ordering::SeqCst);
        if let Some(Ok(mut seen)) = self.seen.as_ref().map(Mutex::lock) {
            seen.warms.push(request.model.clone());
        }
        let mut usage = self.account(&request);
        // A warm-up sends the cached prefix and a one-line placeholder, and asks for no output.
        usage.input_tokens = 8;
        let delay = Duration::from_millis(self.latency_for(&request.model).first_token_ms / 2);
        let behavior = self.warm_script.lock().ok().and_then(|mut script| script.pop_front());
        async move {
            tokio::time::sleep(delay).await;
            match behavior {
                Some(MockBehavior::Fail(error)) => Err(error),
                Some(MockBehavior::Stall) => std::future::pending().await,
                _ => Ok(usage),
            }
        }
        .boxed()
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn statements_get_skip_and_questions_get_the_natural_style() {
        assert_eq!(mock_reply(Purpose::Answer, "We will email you tomorrow"), "SKIP");
        let answer = mock_reply(Purpose::Answer, "What is your notice period?");
        assert!(answer.split_whitespace().count() <= 45 && !answer.contains("**") && !answer.contains('\n'));
        assert_eq!(crate::marks::key_words(&answer).len(), 2);
        assert_eq!(mock_reply(Purpose::HelpNow, ""), mock_reply(Purpose::HelpNow, "this"));
    }
}
