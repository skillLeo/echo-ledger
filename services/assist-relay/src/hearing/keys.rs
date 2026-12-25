//! The engines of this relay: made from relay.toml (`[ears]`: which engine for which language) and the companies' keys,
//! which the server gives (`GET /api/internal/madad/engine-keys`, docs/MADAD_API.md) and nobody else.
//!
//! The server names a company only when its key may be used for calls. So an engine is there exactly as long as the
//! server names its company: a missing answer changes nothing, a company missing in an answer is out at once. Keys stay in
//! memory and go into a header; nothing here can print one.

use std::collections::{BTreeMap, HashMap};
use std::fmt;
use std::sync::{Arc, Mutex, PoisonError, RwLock};
use std::time::Duration;

use madad_engines::info::Kind;
use madad_engines::{ClipEngine, Key, Settings, SetupError, Sound, registry};
use serde::Deserialize;

use super::row::{LONGEST_PATIENCE, Rests, Row, Seat};

/// The server's name for each company, and the one the engines have.
const COMPANIES: [(&str, &str); 8] = [
    ("soniox", "Soniox"),
    ("groq", "Groq"),
    ("elevenlabs", "ElevenLabs"),
    ("assemblyai", "AssemblyAI"),
    ("azure_mai", "Microsoft"),
    ("openai", "OpenAI"),
    ("echonova", "EchoNova"),
    ("munsit", "Munsit"),
];

/// relay.toml, `[ears]`.
#[derive(Debug, Clone, Default, Deserialize)]
#[serde(default, deny_unknown_fields)]
pub struct EarsConfig {
    /// Start at a short pause of the other side, before the live engine has finished the line ([`super::early`]).
    pub early: bool,
    /// Ids of engines by language, the best first: `ar`, `ar+en` (Arabic with English in it), `ur`, ... and `other`.
    pub row: HashMap<String, Vec<String>>,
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
    /// company learns from what it hears unless told otherwise stays closed.
    pub opted_out: bool,
}

impl EarsConfig {
    /// What is wrong in the file, said before the relay starts.
    pub fn check(&self) -> Result<(), String> {
        let named = self.row.values().flatten().chain(self.engines.keys());
        for id in named {
            match registry::info(id) {
                None => return Err(format!("ears: no engine {id:?}")),
                Some(info) if info.kind != Kind::Engine => {
                    return Err(format!("ears: {id} is a judge, no engine"));
                }
                Some(_) => {}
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

impl fmt::Debug for Given {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "Given({} keys)", self.keys.len())
    }
}

/// Makes the engine with this id: [`registry::engine`], or in a test one that only pretends.
pub type Make =
    dyn Fn(&str, &Key, &Settings) -> Result<Arc<dyn ClipEngine>, SetupError> + Send + Sync;

/// The row as it is now. One for the relay, for all calls together.
pub struct Engines {
    config: EarsConfig,
    make: Box<Make>,
    rests: Arc<Rests>,
    keys: Mutex<BTreeMap<String, CompanyKey>>,
    row: RwLock<Arc<Row>>,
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
    pub fn new(config: EarsConfig) -> Self {
        Self::made_by(config, Box::new(registry::engine))
    }

    pub fn made_by(config: EarsConfig, make: Box<Make>) -> Self {
        let rests = Arc::<Rests>::default();
        let row = Arc::new(Row::new(Vec::new(), HashMap::new(), Arc::clone(&rests)));
        Engines {
            config,
            make,
            rests,
            keys: Mutex::default(),
            row: RwLock::new(row),
        }
    }

    pub fn row(&self) -> Arc<Row> {
        Arc::clone(&self.row.read().unwrap_or_else(PoisonError::into_inner))
    }

    /// The keys the server gave just now. A line that is being heard is heard to its end with the engines it began with.
    pub fn take(&self, given: Given) {
        let mut keys = self.keys.lock().unwrap_or_else(PoisonError::into_inner);
        if *keys == given.keys {
            return;
        }
        for (company, key) in &given.keys {
            if keys.get(company) != Some(key)
                && let Some(vendor) = vendor(company)
            {
                self.rests.new_key(vendor);
            }
        }
        let seats: Vec<Seat> = self
            .ids()
            .into_iter()
            .filter_map(|id| self.seat(id, &given.keys))
            .collect();
        tracing::info!(
            event = "ears_changed",
            companies = given.keys.len(),
            engines = seats.len()
        );
        let row = Arc::new(Row::new(
            seats,
            self.config.row.clone(),
            Arc::clone(&self.rests),
        ));
        *self.row.write().unwrap_or_else(PoisonError::into_inner) = row;
        *keys = given.keys;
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

    fn seat(&self, id: &str, keys: &BTreeMap<String, CompanyKey>) -> Option<Seat> {
        let info = registry::info(id)?;
        let (company, _) = COMPANIES
            .iter()
            .find(|(_, vendor)| *vendor == info.vendor)?;
        let given = keys.get(*company)?;
        let own = self.config.engines.get(id).cloned().unwrap_or_default();
        let settings = for_calls(own.model, given.region.clone(), own.opted_out);
        match (self.make)(id, &Key::new(&given.key), &settings) {
            Ok(engine) => Some(Seat {
                engine,
                patience: own
                    .patience_ms
                    .map_or(LONGEST_PATIENCE, Duration::from_millis),
            }),
            Err(error) => {
                // A place this engine does not have, for example. No setup error holds a key.
                tracing::warn!(event = "ear_left_out", engine = info.id, reason = %error);
                None
            }
        }
    }
}

/// Real calls: an engine whose company keeps or learns from a clip in a way nobody has settled yet then hears nothing,
/// whatever relay.toml says.
fn for_calls(model: Option<String>, region: Option<String>, opted_out: bool) -> Settings {
    Settings {
        enabled: true,
        model,
        region,
        sound: Sound::Customers,
        opted_out,
        ..Settings::default()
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

    fn anybody(engines: &Engines, language: &str) -> bool {
        engines.row().anybody(&Question {
            clip: Clip::new(vec![1_i16; 16_000]),
            language: language.to_owned(),
            english_inside: false,
            names: Vec::new(),
            not_family: None,
        })
    }

    #[test]
    fn an_engine_is_there_as_long_as_the_server_names_its_company() {
        let engines = Engines::new(ears());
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
        for opted_out in [false, true] {
            let settings = for_calls(None, None, opted_out);
            assert_eq!(
                (settings.enabled, settings.sound, settings.opted_out),
                (true, Sound::Customers, opted_out)
            );
        }
    }

    /// Munsit is closed for real calls (nobody has settled what it keeps). A key in Admin does not open it.
    #[tokio::test]
    async fn an_engine_that_is_closed_for_real_calls_hears_nothing_although_it_has_a_key() {
        use futures_util::StreamExt;
        let engines = Engines::new(ears());
        engines.take(given(r#"{"munsit": {"key": "marker-1", "region": "sa"}}"#));
        let question = Question {
            clip: Clip::new(vec![1_i16; 16_000]),
            language: "ar".to_owned(),
            english_inside: false,
            names: Vec::new(),
            not_family: None,
        };
        let heard: Vec<_> = engines.row().hear(question, |_| true).collect().await;
        assert!(heard.is_empty());
    }

    #[test]
    fn a_place_that_an_engine_does_not_have_leaves_it_out() {
        let engines = Engines::new(ears());
        engines.take(given(
            r#"{"munsit": {"key": "marker-1", "region": "the-moon"}}"#,
        ));
        assert!(!anybody(&engines, "ar"));
    }

    #[test]
    fn every_company_the_server_names_is_one_of_the_engines() {
        for (company, vendor) in COMPANIES {
            assert!(
                registry::ALL
                    .iter()
                    .any(|info| info.vendor == vendor && info.kind == Kind::Engine),
                "{company}"
            );
        }
        for info in registry::ALL
            .iter()
            .filter(|info| info.kind == Kind::Engine)
        {
            assert!(
                COMPANIES.iter().any(|(_, vendor)| *vendor == info.vendor),
                "{}",
                info.id
            );
        }
    }

    #[test]
    fn the_same_answer_again_changes_nothing() {
        let engines = Engines::new(ears());
        let answer = r#"{"openai": {"key": "marker-2"}}"#;
        engines.take(given(answer));
        let before = engines.row();
        engines.take(given(answer));
        assert!(Arc::ptr_eq(&before, &engines.row()));
    }

    #[test]
    fn no_key_is_ever_printed() {
        let engines = Engines::new(ears());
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
