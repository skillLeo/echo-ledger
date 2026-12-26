//! While Anthropic takes no request of our account: its credit is used up, or a spend limit of the account is reached.
//! Every request would get the same refusal, so after one of them none is sent for [`PAUSE`]; then one tries again,
//! and the first answer ends it for every session. The fallback models of other companies answer meanwhile, and the
//! server is told once for each pause (the admin console says what to do). The server has the same rest for its own
//! requests (web/app/Services/Usage/AiRest.php).
//!
//! There is one for the whole relay: the live answers and the questions of the calls (`checks::used`, `hearing::translate`)
//! go to the same account, so what one of them hears counts for all.

use std::sync::{Arc, Mutex, PoisonError};
use std::time::Duration;

use tokio::time::Instant;

use super::ProviderError;
use crate::internal::{NoReports, Report, ReportSink};

pub const PAUSE: Duration = Duration::from_secs(300);
/// How long the one request that tries again keeps the others waiting, when it hears nothing (it was cancelled).
const TRY: Duration = Duration::from_secs(60);

/// Why the account gets no answers.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Refusal {
    /// The credit is used up, or the payment did not work.
    NoCredit,
    /// A spend limit is reached: the one set in the account, or the account's own.
    Limit,
}

impl Refusal {
    pub fn as_str(self) -> &'static str {
        match self {
            Refusal::NoCredit => "no_credit",
            Refusal::Limit => "limit",
        }
    }

    /// What an error answer says about the account (Anthropic's API reference, [Errors] and [Rate limits], checked
    /// 2026-12). An empty account and a reached limit of its own both come as a 400 `invalid_request_error`, like a
    /// mistake in the request, and are told apart by their words alone. `None` for every other error.
    pub fn of(status: u16, body: &[u8]) -> Option<Refusal> {
        let body = serde_json::from_slice::<serde_json::Value>(body).unwrap_or_default();
        let text = |at: &str| body.pointer(at).and_then(|value| value.as_str()).unwrap_or_default().to_lowercase();
        let message = text("/error/message");
        if status == 402 || text("/error/type") == "billing_error" || message.contains("credit balance is too low") {
            return Some(Refusal::NoCredit);
        }
        let own_limit = ["reached your specified api usage limits", "reached your specified workspace api usage limits"];
        let limit = (status == 400 && own_limit.iter().any(|words| message.contains(words)))
            || (status == 429 && text("/error/details/error_code") == "enforced_spend_limit_reached");
        limit.then_some(Refusal::Limit)
    }
}

#[derive(Debug, Clone, Copy)]
struct Resting {
    why: Refusal,
    refused_at: Instant,
    until: Instant,
    trying: bool,
}

#[derive(Debug, Clone)]
pub struct Rest {
    state: Arc<Mutex<Option<Resting>>>,
    reports: Arc<dyn ReportSink>,
}

/// One that tells nobody.
impl Default for Rest {
    fn default() -> Self {
        Rest::new(Arc::new(NoReports))
    }
}

impl Rest {
    pub fn new(reports: Arc<dyn ReportSink>) -> Self {
        Rest { state: Arc::default(), reports }
    }

    /// Whether the last thing that was heard of our account is a refusal. It stays so after the pause, until an answer
    /// comes: who reads it on a screen is not told every five minutes that everything is well.
    pub fn is_on(&self) -> bool {
        self.state.lock().unwrap_or_else(PoisonError::into_inner).is_some()
    }

    /// A request is about to be sent: when, for [`Rest::heard`], or why none is sent now.
    pub fn begin(&self) -> Result<Instant, ProviderError> {
        let now = Instant::now();
        let mut state = self.state.lock().unwrap_or_else(PoisonError::into_inner);
        match state.as_mut() {
            Some(resting) if now < resting.until => return Err(ProviderError::Resting(resting.why)),
            Some(resting) => {
                resting.until = now + TRY;
                resting.trying = true;
            }
            None => {}
        }
        Ok(now)
    }

    /// What the request sent at `asked` heard first: an answer, or its error.
    pub fn heard(&self, asked: Instant, error: Option<ProviderError>) {
        let now = Instant::now();
        let mut state = self.state.lock().unwrap_or_else(PoisonError::into_inner);
        match error {
            // An answer: the account works again, unless a request sent after this one was refused.
            None => {
                if state.is_some_and(|resting| resting.refused_at < asked) {
                    *state = None;
                    tracing::info!(event = "provider_answers_again");
                }
            }
            Some(ProviderError::Resting(why)) => {
                let known = state.is_some_and(|resting| now < resting.until && !resting.trying);
                *state = Some(Resting { why, refused_at: now, until: now + PAUSE, trying: false });
                drop(state);
                // The sessions that were refused at the same moment say it together, once.
                if !known {
                    tracing::warn!(event = "provider_refuses_account", why = why.as_str(), pause_secs = PAUSE.as_secs());
                    self.reports.report(Report::Refused(why));
                }
            }
            // It failed for another reason: the next request tries.
            Some(_) => {
                if let Some(resting) = state.as_mut().filter(|resting| resting.trying) {
                    resting.until = now;
                    resting.trying = false;
                }
            }
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::internal::ReportRecorder;

    fn rest() -> (Rest, Arc<ReportRecorder>) {
        let reports = Arc::new(ReportRecorder::default());
        (Rest::new(reports.clone()), reports)
    }

    const EMPTY: Option<ProviderError> = Some(ProviderError::Resting(Refusal::NoCredit));

    #[tokio::test(start_paused = true)]
    async fn one_request_is_sent_then_none_for_the_pause_then_one_until_an_answer_comes() {
        let (rest, reports) = rest();
        let (first, second) = (rest.begin().unwrap(), rest.begin().unwrap());
        rest.heard(first, EMPTY);
        rest.heard(second, EMPTY);
        assert_eq!(rest.begin(), Err(ProviderError::Resting(Refusal::NoCredit)));
        assert_eq!(reports.reports().len(), 1, "two sessions refused at the same moment are told once");

        tokio::time::advance(PAUSE).await;
        assert!(rest.is_on(), "nobody has heard an answer yet");
        let again = rest.begin().unwrap();
        assert!(rest.begin().is_err(), "the others wait for what the first one hears");
        rest.heard(again, EMPTY);
        assert!(rest.begin().is_err());
        assert_eq!(reports.reports().len(), 2, "once for each pause");

        tokio::time::advance(PAUSE).await;
        let again = rest.begin().unwrap();
        rest.heard(again, None);
        assert!(!rest.is_on() && rest.begin().is_ok() && rest.begin().is_ok());
    }

    #[tokio::test(start_paused = true)]
    async fn a_late_answer_does_not_end_it_and_a_try_that_heard_nothing_does_not_hold_it() {
        let (rest, _) = rest();
        let early = rest.begin().unwrap();
        tokio::time::advance(Duration::from_secs(1)).await;
        let late = rest.begin().unwrap();
        rest.heard(late, EMPTY);
        rest.heard(early, None);
        assert!(rest.begin().is_err(), "it was asked before the account was empty");

        tokio::time::advance(PAUSE).await;
        let busy = rest.begin().unwrap();
        rest.heard(busy, Some(ProviderError::Unavailable));
        assert!(rest.begin().is_ok(), "busy says nothing about the account: the next one tries");
        // Cancelled before it heard anything.
        tokio::time::advance(TRY).await;
        assert!(rest.begin().is_ok());
    }

    #[test]
    fn it_knows_each_refusal_of_the_account_from_a_mistake_in_the_request() {
        let body = |kind: &str, message: &str, code: &str| {
            serde_json::json!({"type": "error", "error": {"type": kind, "message": message, "details": {"error_code": code}}}).to_string().into_bytes()
        };
        let empty = "Your credit balance is too low to access the Anthropic API. Please go to Plans & Billing to upgrade or purchase credits.";
        assert_eq!(Refusal::of(400, &body("invalid_request_error", empty, "")), Some(Refusal::NoCredit));
        assert_eq!(Refusal::of(402, b""), Some(Refusal::NoCredit));
        assert_eq!(Refusal::of(400, &body("invalid_request_error", "You have reached your specified API usage limits. You will regain access on 2027-02-01.", "")), Some(Refusal::Limit));
        assert_eq!(Refusal::of(400, &body("invalid_request_error", "You have reached your specified workspace API usage limits.", "")), Some(Refusal::Limit));
        assert_eq!(Refusal::of(429, &body("rate_limit_error", "x", "enforced_spend_limit_reached")), Some(Refusal::Limit));
        assert_eq!(Refusal::of(429, &body("rate_limit_error", "Too many requests", "")), None);
        assert_eq!(Refusal::of(400, &body("invalid_request_error", "messages.0: the image is too large", "")), None);
        assert_eq!(Refusal::of(500, b"not json"), None);
    }
}
