//! What is known of an engine before it is called: its facts from the vendor's pages ([`Info`]), and what the settings
//! may choose ([`Settings`]).

use std::fmt;
use std::sync::Arc;
use std::time::Duration;

use serde::Deserialize;

use crate::engine::Driver;
use crate::error::EngineError;
use crate::http::{Auth, Http};
use crate::judge::JudgeDriver;
use crate::price::Price;
use crate::privacy::{Privacy, Sound};
use crate::quota::Quota;
use crate::terms::TermRules;

/// The time limit of an engine when the settings name none.
pub const ENGINE_TIMEOUT: Duration = Duration::from_secs(4);
/// The same for a judge, which is asked twice at the same time.
pub const JUDGE_TIMEOUT: Duration = Duration::from_secs(5);

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Kind {
    /// Hears a clip and writes the words.
    Engine,
    /// Hears a clip and chooses between two readings.
    Judge,
}

/// One of a vendor's places. Keys are often good for one place only.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct Region {
    pub name: &'static str,
    /// `https://` and the host, without a path.
    pub base: &'static str,
}

/// How a driver is made.
#[derive(Clone, Copy)]
pub enum Build {
    /// Registered, but its driver is not written: it answers `NotBuilt`.
    NotBuilt,
    Engine(fn(Setup) -> Arc<dyn Driver>),
    Judge(fn(Setup) -> Arc<dyn JudgeDriver>),
}

impl fmt::Debug for Build {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str(if matches!(self, Build::NotBuilt) { "not built" } else { "built" })
    }
}

/// What a driver starts with.
#[derive(Debug)]
pub struct Setup {
    /// The vendor's host with the key on every request.
    pub http: Http,
    /// One of [`Info::models`].
    pub model: &'static str,
}

/// One engine, as its vendor describes it. Each driver's file holds one, with the pages it was read from.
#[derive(Debug, Clone, Copy)]
pub struct Info {
    pub id: &'static str,
    pub kind: Kind,
    pub vendor: &'static str,
    /// What the vendor does with a clip.
    pub privacy: Privacy,
    /// It trains its models on what it gets until our account has said no (or, with one vendor, pays). The engine is then
    /// not made before the settings say that this is done: [`Settings::opted_out`].
    pub trains_unless_opted_out: bool,
    pub quota: Quota,
    /// Those of [`Info::models`] that the vendor calls a preview: test sound only, whatever the row says otherwise.
    pub previews: &'static [&'static str],
    /// Whose model hears, in small letters. Engines of one family make the same mistakes; a second opinion comes from
    /// another one.
    pub family: &'static str,
    /// The models the settings may name, the usual one first. Never one that is closing.
    pub models: &'static [&'static str],
    /// The usual one first.
    pub regions: &'static [Region],
    /// The languages it hears, by code ([`crate::language::Language::code`]).
    pub languages: &'static [&'static str],
    /// What else shapes the answer, by the names on the vendor's page: the options the driver sends, and the form of the
    /// sound. `madad-clip` shows it, so that two runs of a test bench can be compared. It must say what the request
    /// says; empty until there is a driver.
    pub options: &'static [(&'static str, &'static str)],
    /// The environment variable `madad-clip` reads the key from; one for each vendor.
    pub key_env: &'static str,
    pub auth: Auth,
    pub terms: TermRules,
    /// The shortest and the longest clip it takes.
    pub min_ms: u64,
    pub max_ms: u64,
    /// The vendor keeps a copy that the driver deletes ([`crate::copies`]).
    pub keeps_copy: bool,
    pub price: Price,
    pub build: Build,
}

impl Info {
    pub fn is_built(&self) -> bool {
        !matches!(self.build, Build::NotBuilt)
    }

    fn is_preview(&self, settings: &Settings) -> bool {
        let model = settings.model.as_deref().or(self.models.first().copied());
        model.is_some_and(|model| self.previews.contains(&model))
    }

    /// Why no driver is made with these settings, if so.
    pub(crate) fn closed(&self, settings: &Settings) -> Option<EngineError> {
        if !self.is_built() {
            Some(EngineError::NotBuilt)
        } else if self.trains_unless_opted_out && !settings.opted_out {
            Some(EngineError::NotOptedOut)
        } else if settings.sound == Sound::Customers && (self.is_preview(settings) || !self.privacy.is_settled()) {
            Some(EngineError::NotForCustomers)
        } else {
            None
        }
    }
}

/// One engine's settings. An engine is off until the settings turn it on.
#[derive(Debug, Clone, Default, PartialEq, Eq, Deserialize)]
#[serde(default, deny_unknown_fields)]
pub struct Settings {
    pub enabled: bool,
    /// One of [`Info::models`]; the first one when left out.
    pub model: Option<String>,
    /// The name of one of [`Info::regions`]; the first one when left out.
    pub region: Option<String>,
    /// The time limit of one call; [`ENGINE_TIMEOUT`] or [`JUDGE_TIMEOUT`] when left out.
    pub timeout_ms: Option<u64>,
    /// Whose sound it gets. Customers' when left out: then the engine's row must be complete ([`crate::privacy`]).
    pub sound: Sound,
    /// Our account at the vendor has opted out of training, and somebody has checked it. Only for an engine whose row asks
    /// for it ([`Info::trains_unless_opted_out`]).
    pub opted_out: bool,
    /// How many relays call the vendor with this account, one when left out. Each keeps to its part of what the clips may
    /// use ([`crate::quota`]).
    pub relays: Option<u32>,
    /// The caller counts the calls to the vendor itself, with the limits of our own account. Then the ones of
    /// [`Info::quota`], which are those of a small plan, do not count too. A vendor that says it is busy is left alone all
    /// the same.
    pub counted: bool,
}

impl Settings {
    pub(crate) fn quota(&self, info: &Info) -> Quota {
        if self.counted { Quota::UNKNOWN } else { info.quota }
    }

    /// Turned on for test sound, everything else as usual.
    pub fn on() -> Self {
        Settings { enabled: true, sound: Sound::Test, ..Settings::default() }
    }

    pub(crate) fn time_limit(&self, kind: Kind) -> Duration {
        let usual = match kind {
            Kind::Engine => ENGINE_TIMEOUT,
            Kind::Judge => JUDGE_TIMEOUT,
        };
        self.timeout_ms.map_or(usual, Duration::from_millis)
    }
}
