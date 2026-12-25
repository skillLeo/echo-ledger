//! What can go wrong. No variant holds a text, so no error can carry a key, an address or a heard word.

use std::time::Duration;

use thiserror::Error;

/// Why there is no answer. The caller goes on to the next engine in the row; nothing here is tried again by itself.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Error)]
pub enum EngineError {
    #[error("this engine is switched off")]
    Off,
    #[error("this engine has no driver yet")]
    NotBuilt,
    /// The settings do not say that the opt-out is done ([`crate::Info::trains_unless_opted_out`]).
    #[error("this company trains on what it gets until the account has opted out")]
    NotOptedOut,
    /// Customers' sound, and one of the answers in [`crate::privacy::Privacy`] is missing.
    #[error("this engine is for test sound only")]
    NotForCustomers,
    #[error("this engine does not hear this language")]
    Unsupported,
    #[error("the question to the judge needs one ___ and two different readings")]
    BadAsk,
    #[error("the clip is shorter than this engine takes")]
    TooShort,
    /// The clip is longer than the engine takes, or the answer is larger than any real one.
    #[error("the clip or the answer is too large")]
    TooLarge,
    /// No key, or the vendor refused it (401, 403).
    #[error("the key is missing or was refused")]
    Auth,
    /// 429, with the wait the vendor asked for when it named one in seconds.
    #[error("the vendor is busy (429)")]
    RateLimited { retry_after: Option<Duration> },
    #[error("no answer in time")]
    Timeout,
    /// Any other status that is no success, a redirect too.
    #[error("the vendor answered {0}")]
    Refused(u16),
    #[error("the vendor's answer was not readable")]
    BadAnswer,
    #[error("the vendor could not be reached")]
    Network,
}

impl EngineError {
    /// One word for a log line or a count.
    pub fn name(self) -> &'static str {
        match self {
            EngineError::Off => "off",
            EngineError::NotBuilt => "not_built",
            EngineError::NotOptedOut => "not_opted_out",
            EngineError::NotForCustomers => "not_for_customers",
            EngineError::Unsupported => "unsupported",
            EngineError::BadAsk => "bad_ask",
            EngineError::TooShort => "too_short",
            EngineError::TooLarge => "too_large",
            EngineError::Auth => "auth",
            EngineError::RateLimited { .. } => "rate_limited",
            EngineError::Timeout => "timeout",
            EngineError::Refused(_) => "refused",
            EngineError::BadAnswer => "bad_answer",
            EngineError::Network => "network",
        }
    }
}

/// Why an engine cannot be set up: the settings name something that is not in the registry.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Error)]
pub enum SetupError {
    #[error("there is no engine with this id")]
    UnknownEngine,
    #[error("this id is a judge, not an engine")]
    IsJudge,
    #[error("this id is an engine, not a judge")]
    IsEngine,
    #[error("this engine does not offer this model")]
    UnknownModel,
    #[error("this engine has no such region")]
    UnknownRegion,
    #[error("the HTTPS client could not start")]
    Client,
}
