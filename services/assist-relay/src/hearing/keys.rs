//! The engines of this relay: made from relay.toml (`[ears]`: which engine for which language) and the companies' keys,
//! which the server gives (`GET /api/internal/madad/engine-keys`, docs/MADAD_API.md) and nobody else.
//!
//! The server names a company only when its key may be used for calls. So an engine is there exactly as long as the
//! server names its company: a missing answer changes nothing, a company missing in an answer is out at once. Keys stay in
//! memory and go into a header; nothing here can print one.
//!
//! Beside the keys the server says which engines are switched on, and with which settings ([`super::room`]). From its first
//! word on, an engine needs both; which one is asked first, and how long the next one waits, stays with relay.toml.

use std::collections::{BTreeMap, HashMap};
use std::fmt;
use std::sync::{Arc, Mutex, PoisonError, RwLock, Weak};
use std::time::Duration;

use madad_engines::info::Kind;
use madad_engines::{ClipEngine, Judge, Key, Settings, SetupError, Sound, registry};
use serde::Deserialize;

use super::again::{AgainConfig, Listeners};
use super::money::Money;
use super::numbers::row_of;
use super::room::{InRoom, Open, Rooms, Rows};
use super::row::{LONGEST_PATIENCE, Rests, Row, Seat};
use crate::config::Secret;

/// The server's name for each company, and the one the engines have.
const COMPANIES: [(&str, &str); 9] = [
    ("soniox", "Soniox"),
    ("groq", "Groq"),
    ("elevenlabs", "ElevenLabs"),
    ("assemblyai", "AssemblyAI"),
    ("azure_mai", "Microsoft"),
    ("openai", "OpenAI"),
    ("echonova", "EchoNova"),
    ("munsit", "Munsit"),
    ("gemini", "Google"),
];

/// relay.toml, `[ears]`.
#[derive(Debug, Clone, Default, Deserialize)]
#[serde(default, deny_unknown_fields)]
pub struct EarsConfig {
    /// Start at a short pause of the other side, before the live engine has finished the line ([`super::early`]).
    pub early: bool,
    /// Whose voices this relay hears. `test`: invented ones only, and then an engine may hear them that is closed for real
    /// calls. Only a relay whose tickets come from no server may say it ([`crate::config`]).
    pub sound: Sound,
    /// Ids of engines by language, the best first: `ar`, `ar+en` (Arabic with English in it), `ur`, ... and `other`.
    pub row: HashMap<String, Vec<String>>,
    /// Also those of the judges.
    pub engines: HashMap<String, EngineConfig>,
}

/// What is not as usual for one engine.
#[derive(Debug, Clone, Default, Deserialize)]
#[serde(default, deny_unknown_fields)]
pub struct EngineConfig {
    /// One of the engine's models; its usual one when left out.
    pub model: Option<String>,
    /// How long it may take before the next engine is asked too: the time in which it answers 95 of 100 clips.
    pub patience_ms: Option<u64>,
    /// Our account at this company does not teach its models, and somebody has checked that. Without it an engine whose
    /// company learns from what it hears unless told otherwise stays closed. Where the server opens the engines, it says this.
    pub opted_out: bool,
}

impl EarsConfig {
    /// What is wrong in the file, said before the relay starts.
    pub fn check(&self) -> Result<(), String> {
        for id in self.row.values().flatten() {
            if registry::info(id).is_some_and(|info| info.kind != Kind::Engine) {
                return Err(format!("ears: {id} is a judge, no engine"));
            }
        }
        let named = self.row.values().flatten().chain(self.engines.keys());
        for id in named {
            if registry::info(id).is_none() {
                return Err(format!("ears: no engine {id:?}"));
            }
        }
        for (id, engine) in &self.engines {
            if engine
                .patience_ms
                .is_some_and(|ms| ms == 0 || Duration::from_millis(ms) > LONGEST_PATIENCE)
            {
                return Err(format!(
                    "ears: patience_ms of {id} is not from 1 to {}",
                    LONGEST_PATIENCE.as_millis()
                ));
            }
            let models = registry::info(id).map_or(&[][..], |info| info.models);
            if engine
                .model
                .as_deref()
                .is_some_and(|model| !models.contains(&model))
            {
                return Err(format!("ears: {id} has no such model"));
            }
        }
        Ok(())
    }
}

/// The server's answer.
#[derive(Default, Deserialize)]
pub struct Given {
    keys: BTreeMap<String, CompanyKey>,
}

#[derive(Clone, PartialEq, Eq, Deserialize)]
struct CompanyKey {
    key: String,
    region: Option<String>,
}

impl Given {
    /// The key of a company that hears nothing: a model that reads the words of a call.
    pub(crate) fn of(&self, company: &str) -> Option<Secret> {
        let given = self
            .keys
            .get(company)
            .filter(|given| !given.key.is_empty())?;
        Some(Secret::new(given.key.as_str()))
    }
}

impl fmt::Debug for Given {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "Given({} keys)", self.keys.len())
    }
}

/// Makes the engine with this id: [`registry::engine`], or in a test one that only pretends.
pub type Make =
    dyn Fn(&str, &Key, &Settings) -> Result<Arc<dyn ClipEngine>, SetupError> + Send + Sync;

/// The same for a judge: [`registry::judge`].
pub type MakeJudge =
    dyn Fn(&str, &Key, &Settings) -> Result<Arc<dyn Judge>, SetupError> + Send + Sync;

/// The engines and the judges as they are now. One for the relay, for all calls together.
pub struct Engines {
    config: EarsConfig,
    again: AgainConfig,
    make: Box<Make>,
    make_judge: Box<MakeJudge>,
    rests: Arc<Rests>,
    rooms: Arc<Rooms>,
    said: Mutex<Said>,
    now: RwLock<Arc<Now>>,
    made: Mutex<Made>,
}

/// What the server said last.
#[derive(Default)]
struct Said {
    keys: BTreeMap<String, CompanyKey>,
    /// The engines and judges it opens. `None`: no server says so here, and relay.toml counts alone.
    open: Option<BTreeMap<String, Open>>,
}

#[derive(Debug)]
struct Now {
    row: Arc<Row>,
    judges: Vec<Arc<dyn Judge>>,
}

/// What a clip meets at a company: the model, the place, and whether the company may learn from it.
type Terms = (Option<String>, Option<String>, bool);

/// The engines and judges that are switched on, with the terms each was made with. A line keeps the ones it began with, so
/// they may be of a row that was made long before the one that counts now.
#[derive(Default)]
struct Made {
    engines: Vec<(Terms, Weak<dyn ClipEngine>)>,
    judges: Vec<(Terms, Weak<dyn Judge>)>,
}

impl Made {
    /// Only these and those with the same terms stay on. Those that have no place any more are switched off, and those whose
    /// clips would meet something else now. A line that is being heard goes on without them.
    fn only(
        &mut self,
        engines: &[Arc<dyn ClipEngine>],
        judges: &[Arc<dyn Judge>],
        terms: &dyn Fn(&str) -> Option<Terms>,
    ) {
        let now = |id: &str| engines.iter().any(|now| now.info().id == id);
        self.engines.retain(|(then, engine)| {
            let Some(engine) = engine.upgrade() else {
                return false;
            };
            let id = engine.info().id;
            let stays = now(id) && terms(id).as_ref() == Some(then);
            if !stays {
                engine.set_enabled(false);
            }
            stays
        });
        let now = |id: &str| judges.iter().any(|now| now.info().id == id);
        self.judges.retain(|(then, judge)| {
            let Some(judge) = judge.upgrade() else {
                return false;
            };
            let id = judge.info().id;
            let stays = now(id) && terms(id).as_ref() == Some(then);
            if !stays {
                judge.set_enabled(false);
            }
            stays
        });
        let new =
            |engine: &Arc<dyn ClipEngine>| Some((terms(engine.info().id)?, Arc::downgrade(engine)));
        self.engines.extend(engines.iter().filter_map(new));
        let new = |judge: &Arc<dyn Judge>| Some((terms(judge.info().id)?, Arc::downgrade(judge)));
        self.judges.extend(judges.iter().filter_map(new));
    }
}

impl fmt::Debug for Engines {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("Engines")
            .field("row", &self.row())
            .finish_non_exhaustive()
    }
}

impl Engines {
    /// Nobody hears anything until there are keys.
    pub fn new(config: EarsConfig, again: AgainConfig) -> Self {
        Self::made_by(
            config,
            again,
            Box::new(registry::engine),
            Box::new(registry::judge),
        )
    }

    pub fn made_by(
        config: EarsConfig,
        again: AgainConfig,
        make: Box<Make>,
        make_judge: Box<MakeJudge>,
    ) -> Self {
        let rests = Arc::<Rests>::default();
        let row = Arc::new(Row::new(Vec::new(), HashMap::new(), Arc::clone(&rests)));
        let now = Now {
            row,
            judges: Vec::new(),
        };
        Engines {
            config,
            again,
            make,
            make_judge,
            rests,
            rooms: Arc::default(),
            said: Mutex::default(),
            now: RwLock::new(Arc::new(now)),
            made: Mutex::default(),
        }
    }

    fn now(&self) -> Arc<Now> {
        Arc::clone(&self.now.read().unwrap_or_else(PoisonError::into_inner))
    }

    pub fn row(&self) -> Arc<Row> {
        Arc::clone(&self.now().row)
    }

    /// Who may listen to a line in this language again. `None`: nobody, or it is switched off.
    pub fn listeners(&self, language: &str, english_inside: bool) -> Option<Listeners> {
        if !self.again.enabled {
            return None;
        }
        let now = self.now();
        let engines = now.row.for_again(language, english_inside);
        // A judge alone settles nothing.
        (!engines.is_empty()).then(|| Listeners {
            engines,
            judges: now.judges.clone(),
            show_words: self.again.show_words,
            language: row_of(language, english_inside),
            // The call gives its own.
            money: Money::default(),
        })
    }

    /// The keys the server gave just now. A line that is being heard is heard to its end with the engines it began with, as
    /// long as they are there.
    pub fn take(&self, given: Given) {
        let mut said = self.said.lock().unwrap_or_else(PoisonError::into_inner);
        if said.keys == given.keys {
            return;
        }
        for (company, key) in &given.keys {
            if said.keys.get(company) != Some(key)
                && let Some(vendor) = vendor(company)
            {
                self.rests.new_key(vendor);
            }
        }
        said.keys = given.keys;
        self.make_again(&said);
    }

    /// The engines and judges that are open just now, and no others, with the room at their companies.
    pub fn take_rows(&self, rows: Rows) {
        let Rows {
            mut engines,
            companies,
            ..
        } = rows;
        let mut said = self.said.lock().unwrap_or_else(PoisonError::into_inner);
        let mut roomy = Vec::new();
        for (company, share) in companies {
            if let Some(vendor) = vendor(&company) {
                self.rooms.told(vendor, share);
                roomy.push(vendor);
            }
        }
        // Without a word on the room at its company, nobody knows what an engine may take from our customers. And one that
        // learns from what it hears unless told otherwise needs the word that it was told.
        engines.retain(|id, open| {
            open.enabled
                && registry::info(id).is_some_and(|info| {
                    roomy.contains(&info.vendor)
                        && (open.opted_out || !info.trains_unless_opted_out)
                })
        });
        if said.open.as_ref() != Some(&engines) {
            said.open = Some(engines);
            self.make_again(&said);
        }
    }

    fn make_again(&self, said: &Said) {
        let seats: Vec<Seat> = self
            .ids()
            .into_iter()
            .filter_map(|id| self.seat(id, said))
            .collect();
        let judges: Vec<Arc<dyn Judge>> = self
            .again
            .judges
            .iter()
            .filter_map(|id| self.made(id, said, &self.make_judge))
            .map(|judge| Arc::new(InRoom::new(judge, &self.rooms)) as _)
            .collect();
        tracing::info!(
            event = "ears_changed",
            companies = said.keys.len(),
            engines = seats.len(),
            judges = judges.len()
        );
        let engines: Vec<_> = seats.iter().map(|seat| Arc::clone(&seat.engine)).collect();
        let row = Arc::new(Row::new(
            seats,
            self.config.row.clone(),
            Arc::clone(&self.rests),
        ));
        let now = Arc::new(Now {
            row,
            judges: judges.clone(),
        });
        *self.now.write().unwrap_or_else(PoisonError::into_inner) = now;
        let terms = |id: &str| {
            let (_, with) = self.settings(id, said)?;
            Some((with.model, with.region, with.opted_out))
        };
        let mut made = self.made.lock().unwrap_or_else(PoisonError::into_inner);
        made.only(&engines, &judges, &terms);
    }

    /// Every engine that stands in a row, once.
    fn ids(&self) -> Vec<&str> {
        let mut ids: Vec<&str> = self
            .config
            .row
            .values()
            .flatten()
            .map(String::as_str)
            .collect();
        ids.sort_unstable();
        ids.dedup();
        ids
    }

    fn seat(&self, id: &str, said: &Said) -> Option<Seat> {
        let patience = self
            .config
            .engines
            .get(id)
            .and_then(|own| own.patience_ms)
            .map_or(LONGEST_PATIENCE, Duration::from_millis);
        let engine = self.made(id, said, &self.make)?;
        Some(Seat {
            engine: Arc::new(InRoom::new(engine, &self.rooms)),
            patience,
        })
    }

    /// The key and the settings for the engine or judge with this id, when there is a key for its company and it is open.
    fn settings<'a>(&self, id: &str, said: &'a Said) -> Option<(&'a CompanyKey, Settings)> {
        let info = registry::info(id)?;
        let (company, _) = COMPANIES
            .iter()
            .find(|(_, vendor)| *vendor == info.vendor)?;
        let given = said.keys.get(*company)?;
        let set = match &said.open {
            None => {
                let own = self.config.engines.get(id).cloned().unwrap_or_default();
                Settings {
                    model: own.model,
                    opted_out: own.opted_out,
                    ..Settings::default()
                }
            }
            Some(open) => {
                let open = open.get(id)?.clone();
                Settings {
                    model: Some(open.model),
                    region: open.region,
                    timeout_ms: Some(open.timeout_ms),
                    opted_out: open.opted_out,
                    relays: Some(open.relays),
                    // An engine is only open with a word on the room at its company, and the relay keeps to that for
                    // all calls together.
                    counted: true,
                    ..Settings::default()
                }
            }
        };
        let settings = Settings {
            enabled: true,
            region: set.region.or_else(|| given.region.clone()),
            // Real calls, unless this relay hears none: an engine whose company keeps or learns from a clip in a way nobody
            // has settled yet then hears nothing, whatever else relay.toml or the server says.
            sound: self.config.sound,
            ..set
        };
        Some((given, settings))
    }

    fn made<T>(
        &self,
        id: &str,
        said: &Said,
        make: &dyn Fn(&str, &Key, &Settings) -> Result<T, SetupError>,
    ) -> Option<T> {
        let (given, settings) = self.settings(id, said)?;
        match make(id, &Key::new(&given.key), &settings) {
            Ok(made) => Some(made),
            Err(error) => {
                // A place this engine does not have, for example. No setup error holds a key.
                tracing::warn!(event = "ear_left_out", engine = id, reason = %error);
                None
            }
        }
    }
}

fn vendor(company: &str) -> Option<&'static str> {
    COMPANIES
        .iter()
        .find(|(name, _)| *name == company)
        .map(|(_, vendor)| *vendor)
}

#[cfg(test)]
#[allow(clippy::unwrap_used, reason = "tests")]
mod tests {
    use madad_engines::Clip;

    use super::super::row::Question;
    use super::*;

    const EARS: &str = r#"
        [row]
        ar = ["mai-2.5", "sada", "munsit"]
        "ar+en" = ["mai-2.5", "munsit-en-ar"]
        other = ["mai-2.5", "gpt-transcribe", "groq-whisper"]

        [engines."mai-2.5"]
        model = "MAI-Transcribe-2"
        patience_ms = 700
    "#;

    fn ears() -> EarsConfig {
        toml::from_str(EARS).unwrap()
    }

    fn given(keys: &str) -> Given {
        serde_json::from_str(&format!(r#"{{"keys": {keys}}}"#)).unwrap()
    }

    fn engines(ears: EarsConfig) -> Engines {
        let again = AgainConfig {
            enabled: true,
            judges: vec!["gemini-3.8-flash".to_owned(), "gpt-6.3-astra".to_owned()],
            ..AgainConfig::default()
        };
        assert_eq!(again.check(), Ok(()));
        Engines::new(ears, again)
    }

    fn anybody(engines: &Engines, language: &str) -> bool {
        engines.row().anybody(&Question {
            clip: Clip::new(vec![1_i16; 16_000]),
            language: language.to_owned(),
            english_inside: false,
            names: Vec::new(),
            not_family: None,
            spare: false,
            money: Money::of(50),
        })
    }

    #[test]
    fn an_engine_is_there_as_long_as_the_server_names_its_company() {
        let engines = engines(ears());
        assert!(!anybody(&engines, "ar"), "no key yet");
        engines.take(given(r#"{"munsit": {"key": "marker-1", "region": "sa"}}"#));
        assert!(anybody(&engines, "ar"));
        assert!(!anybody(&engines, "ur"), "nobody with a key hears it");
        engines.take(given(
            r#"{"openai": {"key": "marker-2"}, "somebody-new": {"key": "marker-3"}}"#,
        ));
        assert!(
            !anybody(&engines, "ar") && anybody(&engines, "ur"),
            "out at once; an unknown company is no mistake"
        );
        engines.take(given("{}"));
        assert!(!anybody(&engines, "ur"));
    }

    #[test]
    fn an_engine_gets_the_sound_of_real_calls_and_never_passes_as_a_test() {
        for (says, wanted) in [("", Sound::Customers), ("sound = \"test\"", Sound::Test)] {
            for opted_out in [false, true] {
                let mut ears: EarsConfig = toml::from_str(&format!("{says}\n{EARS}")).unwrap();
                for id in ["munsit", "munsit-en-ar", "gpt-6.3-astra"] {
                    let own = ears.engines.entry(id.to_owned()).or_default();
                    own.opted_out = opted_out;
                }
                let is_right = move |settings: &Settings| {
                    assert_eq!(
                        (settings.enabled, settings.sound, settings.opted_out),
                        (true, wanted, opted_out)
                    );
                };
                let engines = Engines::made_by(
                    ears,
                    engines(EarsConfig::default()).again,
                    Box::new(move |id, key, settings| {
                        is_right(settings);
                        registry::engine(id, key, settings)
                    }),
                    Box::new(move |id, key, settings| {
                        is_right(settings);
                        registry::judge(id, key, settings)
                    }),
                );
                let row = r#"{"munsit": {"key": "marker-1"}}"#;
                engines.take(given(row));
                assert!(anybody(&engines, "ar"));
            }
        }
    }

    /// The server knows the plan of our account. What an engine has built in is the smallest one.
    #[test]
    fn with_the_servers_word_on_the_room_the_built_in_limits_do_not_count() {
        let seen = Arc::new(Mutex::new(Vec::new()));
        let engines = Engines::made_by(
            ears(),
            engines(EarsConfig::default()).again,
            Box::new({
                let seen = seen.clone();
                move |id, key, settings| {
                    seen.lock().unwrap().push((id.to_owned(), settings.counted));
                    registry::engine(id, key, settings)
                }
            }),
            Box::new(registry::judge),
        );
        engines.take(given(r#"{"groq": {"key": "marker-1"}}"#));
        assert_eq!(*seen.lock().unwrap(), [("groq-whisper".to_owned(), false)]);
        let row = r#"{"engines": {"groq-whisper": {"enabled": true, "model": "whisper-large-v3", "timeout_ms": 4000, "relays": 1}},
                      "companies": {"groq": {"at_once": null, "a_minute": 199, "a_day": null}}}"#;
        engines.take_rows(serde_json::from_str(row).unwrap());
        assert_eq!(
            seen.lock().unwrap().last(),
            Some(&("groq-whisper".to_owned(), true))
        );
        assert!(anybody(&engines, "ur"));
    }

    /// What we promise about Europe stands on this: the place in the server's row is the one the engine is made for.
    #[test]
    fn an_engine_is_made_for_the_place_that_the_server_names() {
        let seen = Arc::new(Mutex::new(Vec::new()));
        let mut ears = ears();
        ears.row.insert("ur".to_owned(), vec!["assemblyai-sync".to_owned()]);
        let engines = Engines::made_by(
            ears,
            engines(EarsConfig::default()).again,
            Box::new({
                let seen = seen.clone();
                move |id, key, settings| {
                    seen.lock().unwrap().push((id.to_owned(), settings.region.clone()));
                    registry::engine(id, key, settings)
                }
            }),
            Box::new(registry::judge),
        );
        engines.take_rows(Rows::default());
        engines.take(given(r#"{"assemblyai": {"key": "marker-1"}}"#));
        assert_eq!(*seen.lock().unwrap(), [], "nothing is made before the server opens it");
        let row = r#"{"engines": {"assemblyai-sync": {"enabled": true, "model": "universal-3-6-pro", "region": "eu", "timeout_ms": 4000, "opted_out": true, "relays": 1}},
                      "companies": {"assemblyai": {"at_once": null, "a_minute": 99, "a_day": null}}}"#;
        engines.take_rows(serde_json::from_str(row).unwrap());
        let eu = Some("eu".to_owned());
        assert_eq!(*seen.lock().unwrap(), [("assemblyai-sync".to_owned(), eu)]);
    }

    #[test]
    fn who_listens_again_is_the_row_of_the_language_and_the_judges_with_a_key() {
        let engines = engines(ears());
        assert!(engines.listeners("ar", false).is_none(), "no key yet");
        engines.take(given(r#"{"gemini": {"key": "marker-9"}}"#));
        assert!(
            engines.listeners("ar", false).is_none(),
            "a judge alone settles nothing"
        );
        engines.take(given(
            r#"{"gemini": {"key": "marker-9"}, "munsit": {"key": "marker-1"}, "openai": {"key": "marker-2"}}"#,
        ));
        let who = |language: &str, english: bool| {
            let listeners = engines.listeners(language, english).unwrap();
            let engines: Vec<&str> = listeners.engines.iter().map(|one| one.info().id).collect();
            let judges: Vec<&str> = listeners.judges.iter().map(|one| one.info().id).collect();
            assert_eq!(
                judges,
                ["gemini-3.8-flash", "gpt-6.3-astra"],
                "in the order of the file"
            );
            engines
        };
        assert_eq!(who("ar", false), ["munsit"]);
        assert_eq!(who("ar", true), ["munsit-en-ar"]);
        assert_eq!(who("en", false), ["gpt-transcribe"]);
        let off = Engines::new(ears(), AgainConfig::default());
        off.take(given(r#"{"munsit": {"key": "marker-1"}}"#));
        assert!(
            off.listeners("ar", false).is_none(),
            "off, unless the file says otherwise"
        );
    }

    /// Munsit is closed for real calls (nobody has settled what it keeps). A key in Admin does not open it.
    #[tokio::test]
    async fn an_engine_that_is_closed_for_real_calls_hears_nothing_although_it_has_a_key() {
        use futures_util::StreamExt;
        let engines = engines(ears());
        engines.take(given(r#"{"munsit": {"key": "marker-1", "region": "sa"}}"#));
        let question = Question {
            clip: Clip::new(vec![1_i16; 16_000]),
            language: "ar".to_owned(),
            english_inside: false,
            names: Vec::new(),
            not_family: None,
            spare: false,
            money: Money::of(50),
        };
        let heard: Vec<_> = engines.row().hear(question, |_| true).collect().await;
        assert!(heard.is_empty());
    }

    #[test]
    fn a_place_that_an_engine_does_not_have_leaves_it_out() {
        let engines = engines(ears());
        engines.take(given(
            r#"{"munsit": {"key": "marker-1", "region": "the-moon"}}"#,
        ));
        assert!(!anybody(&engines, "ar"));
    }

    #[test]
    fn every_company_the_server_names_is_one_of_the_engines() {
        for (company, vendor) in COMPANIES {
            assert!(
                registry::ALL.iter().any(|info| info.vendor == vendor),
                "{company}"
            );
        }
        for info in registry::ALL {
            assert!(
                COMPANIES.iter().any(|(_, vendor)| *vendor == info.vendor),
                "{}",
                info.id
            );
        }
    }

    #[test]
    fn the_same_answer_again_changes_nothing() {
        let engines = engines(ears());
        let answer = r#"{"openai": {"key": "marker-2"}}"#;
        engines.take(given(answer));
        let before = engines.row();
        engines.take(given(answer));
        assert!(Arc::ptr_eq(&before, &engines.row()));
    }

    #[test]
    fn no_key_is_ever_printed() {
        let engines = engines(ears());
        let answer = given(
            r#"{"openai": {"key": "marker-2"}, "munsit": {"key": "marker-1", "region": "ae"}}"#,
        );
        assert_eq!(format!("{answer:?}"), "Given(2 keys)");
        engines.take(answer);
        assert!(!format!("{engines:?}").contains("marker"));
    }

    #[test]
    fn a_slip_in_the_file_is_said_at_the_start() {
        assert_eq!(ears().check(), Ok(()));
        for (from, to, says) in [
            ("\"sada\"", "\"sadda\"", "no engine"),
            ("\"sada\"", "\"gpt-6.3-astra\"", "a judge"),
            ("MAI-Transcribe-2\"", "whisper-1\"", "no such model"),
            ("= 700", "= 901", "from 1 to 900"),
            ("= 700", "= 0", "from 1 to 900"),
            ("engines.\"mai-2.5\"", "engines.\"mai-2\"", "no engine"),
        ] {
            let config: EarsConfig = toml::from_str(&EARS.replace(from, to)).unwrap();
            assert!(config.check().unwrap_err().contains(says), "{to}");
        }
        assert!(toml::from_str::<EarsConfig>("[rows]").is_err());
    }
}
