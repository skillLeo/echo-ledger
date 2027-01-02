//! Every engine and judge by its id. One line for each here; everything else about it is in its own file.

use std::sync::Arc;

use crate::copies::Pace;
use crate::engine::{ClipEngine, FrontDoor};
use crate::engines::{
    assemblyai_sync, gpt_transcribe, groq_whisper, mai_2_5, munsit, munsit_en_ar, sada, scribe_v3, soniox_async_v6,
};
use crate::error::{EngineError, SetupError};
use crate::http::{Host, Http};
use crate::info::{Build, Info, Kind, Region, Settings, Setup};
use crate::judge::{Bench, Judge};
use crate::judges::{gemini_3_8_flash, gpt_6_3_astra};
use crate::key::Key;

/// The engines, then the judges.
pub static ALL: &[&Info] = &[
    &soniox_async_v6::INFO,
    &mai_2_5::INFO,
    &assemblyai_sync::INFO,
    &scribe_v3::INFO,
    &gpt_transcribe::INFO,
    &groq_whisper::INFO,
    &sada::INFO,
    &munsit::INFO,
    &munsit_en_ar::INFO,
    &gemini_3_8_flash::INFO,
    &gpt_6_3_astra::INFO,
];

pub fn info(id: &str) -> Option<&'static Info> {
    ALL.iter().find(|info| info.id == id).copied()
}

/// An engine by its id. One that is registered but not built is made too: it answers `NotBuilt` to every clip, so a
/// row of engines can name it already. The same for one these settings do not allow: `NotOptedOut`, `NotForCustomers`.
pub fn engine(id: &str, key: &Key, settings: &Settings) -> Result<Arc<dyn ClipEngine>, SetupError> {
    let info = info(id).ok_or(SetupError::UnknownEngine)?;
    Ok(Arc::new(clean_front_door(info, key, settings, None, Pace::USUAL)?))
}

/// A judge by its id.
pub fn judge(id: &str, key: &Key, settings: &Settings) -> Result<Arc<dyn Judge>, SetupError> {
    let info = info(id).ok_or(SetupError::UnknownEngine)?;
    Ok(Arc::new(bench(info, key, settings, None)?))
}

/// A front door that also looks for the copies an earlier run forgot.
pub(crate) fn clean_front_door(
    info: &'static Info,
    key: &Key,
    settings: &Settings,
    host: Option<Host>,
    pace: Pace,
) -> Result<FrontDoor, SetupError> {
    let mut door = front_door(info, key, settings, host)?;
    door.keep_clean(pace);
    Ok(door)
}

pub(crate) fn front_door(info: &'static Info, key: &Key, settings: &Settings, host: Option<Host>) -> Result<FrontDoor, SetupError> {
    if info.kind != Kind::Engine {
        return Err(SetupError::IsJudge);
    }
    let setup = setup(info, key, settings, host)?;
    let (http, model) = (setup.http.clone(), setup.model);
    let driver = match (info.closed(settings), info.build) {
        (None, Build::Engine(build)) => Ok(build(setup)),
        (closed, _) => Err(closed.unwrap_or(EngineError::NotBuilt)),
    };
    Ok(FrontDoor::new(info, model, driver, http, settings))
}

pub(crate) fn bench(info: &'static Info, key: &Key, settings: &Settings, host: Option<Host>) -> Result<Bench, SetupError> {
    if info.kind != Kind::Judge {
        return Err(SetupError::IsEngine);
    }
    let setup = setup(info, key, settings, host)?;
    let (has_key, model) = (setup.http.has_key(), setup.model);
    let driver = match (info.closed(settings), info.build) {
        (None, Build::Judge(build)) => Ok(build(setup)),
        (closed, _) => Err(closed.unwrap_or(EngineError::NotBuilt)),
    };
    Ok(Bench::new(info, model, driver, has_key, settings))
}

fn setup(info: &Info, key: &Key, settings: &Settings, host: Option<Host>) -> Result<Setup, SetupError> {
    let model = match &settings.model {
        Some(name) => info.models.iter().find(|model| *model == name),
        None => info.models.first(),
    };
    let region: Option<&Region> = match &settings.region {
        Some(name) => info.regions.iter().find(|region| region.name == name),
        None => info.regions.first(),
    };
    let region = region.ok_or(SetupError::UnknownRegion)?;
    let http = Http::new(host.unwrap_or(Host::Vendor(region.base)), info.auth, key)?;
    Ok(Setup { http, model: model.ok_or(SetupError::UnknownModel)? })
}

#[cfg(test)]
#[allow(clippy::unwrap_used)]
mod tests {
    use std::collections::{HashMap, HashSet};

    use super::*;
    use crate::price::Rate;
    use crate::privacy::{Deletes, Keeps, Sound};

    #[test]
    fn every_row_is_complete() {
        let mut ids = HashSet::new();
        let mut key_env = HashMap::new();
        for info in ALL {
            let id = info.id;
            assert!(ids.insert(id), "{id} is there twice");
            assert!(!info.models.is_empty() && !info.languages.is_empty(), "{id}");
            assert!(info.previews.iter().all(|model| info.models[1..].contains(model)), "{id}: a preview is there, and never the usual one");
            assert!(!info.family.is_empty() && info.family == info.family.to_ascii_lowercase(), "{id}");
            assert_eq!(info.is_built(), !info.options.is_empty(), "{id}: a driver's options, and only a driver's");
            assert!(info.min_ms < info.max_ms, "{id}");
            for region in info.regions {
                let host = region.base.strip_prefix("https://").unwrap_or_default();
                assert!(!host.is_empty() && !host.contains(['/', ':', '@', '?']), "{id}: {}", region.base);
            }
            assert!(!info.regions.is_empty(), "{id}");
            assert_eq!(*key_env.entry(info.vendor).or_insert(info.key_env), info.key_env, "{id}: one key name for a vendor");
            assert_eq!(info.auth.header, info.auth.header.to_ascii_lowercase(), "{id}");
            assert!(info.price.page.starts_with("https://"), "{id}");
            assert_eq!(info.price.read_on.len(), 10, "{id}: a day as 2026-12-25");
            let keeps_copy = info.privacy.deletes.map(|deletes| deletes != Deletes::Nothing);
            assert!(keeps_copy.is_none_or(|keeps| keeps == info.keeps_copy), "{id}: what is kept until it is deleted, the driver deletes");
            assert!(info.keeps_copy || !matches!(info.privacy.keeps, Some(Keeps::UntilDeleted { .. })), "{id}");
            assert!(info.terms.max_terms <= 100, "{id}: long lists make engines hear names nobody said");
            assert_eq!(matches!(info.price.rate, Rate::Tokens { .. }), info.kind == Kind::Judge, "{id}");
            if info.kind == Kind::Engine && info.is_built() {
                let lists = info.privacy.deletes == Some(Deletes::AfterUseAndForgotten);
                let door = front_door(info, &Key::new("k"), &Settings { opted_out: true, ..Settings::on() }, None).unwrap();
                assert_eq!(door.lists_copies(), lists, "{id}: the row says whether forgotten copies are found");
            }
            match info.build {
                Build::NotBuilt => {}
                Build::Engine(_) => assert_eq!(info.kind, Kind::Engine, "{id}"),
                Build::Judge(_) => assert_eq!(info.kind, Kind::Judge, "{id}"),
            }
        }
        assert_eq!(ALL.iter().filter(|info| info.kind == Kind::Judge).count(), 2);
    }

    #[test]
    fn no_model_that_is_closing_can_be_chosen() {
        const CLOSING: [&str; 9] = [
            "whisper-1", "gpt-4o-transcribe", "gpt-4o-mini-transcribe", "gpt-4o-transcribe-diarize", "stt-async-v5", "stt-rt-v5",
            "gemini-4-argon", "universal-3-5-pro", "universal-3-pro",
        ];
        for info in ALL {
            assert!(info.models.iter().all(|model| !CLOSING.contains(model)), "{}", info.id);
        }
    }

    #[test]
    fn settings_choose_only_what_is_registered() {
        let key = Key::new("k");
        let engine = |id: &str, settings: &Settings| super::engine(id, &key, settings).err();
        assert_eq!(engine("assemblyai-sync", &Settings::on()), None);
        assert_eq!(engine("whisper", &Settings::on()), Some(SetupError::UnknownEngine));
        assert_eq!(engine("gpt-6.3-astra", &Settings::on()), Some(SetupError::IsJudge));
        assert_eq!(judge("sada", &key, &Settings::on()).err(), Some(SetupError::IsEngine));
        let with = |model: &str, region: &str| Settings {
            model: (!model.is_empty()).then(|| model.to_owned()),
            region: (!region.is_empty()).then(|| region.to_owned()),
            ..Settings::on()
        };
        assert_eq!(engine("mai-2.5", &with("MAI-Transcribe-2.5", "westeurope")), None);
        assert_eq!(engine("mai-2.5", &with("whisper-1", "")), Some(SetupError::UnknownModel));
        assert_eq!(engine("mai-2.5", &with("", "https://elsewhere.example")), Some(SetupError::UnknownRegion));
    }

    /// The privacy page says that AssemblyAI hears our sound in Europe. The website names the place to the call server
    /// (App\Services\Madad\Engines::give); a tool that names none is asked in Europe too. These are the addresses that are really asked.
    #[test]
    fn assemblyai_is_asked_in_europe_unless_somebody_names_another_place() {
        let info = info("assemblyai-sync").unwrap();
        let asked = |region: Option<&str>| {
            let settings = Settings { region: region.map(str::to_owned), ..Settings::on() };
            let http = setup(info, &Key::new("k"), &settings, None).unwrap().http;
            http.post("/v1/transcribe").build().unwrap().url().to_string()
        };
        assert_eq!(asked(Some("eu")), "https://sync.eu.assemblyai.com/v1/transcribe");
        assert_eq!(asked(None), "https://sync.eu.assemblyai.com/v1/transcribe");
        assert_eq!(asked(Some("us")), "https://sync.us.assemblyai.com/v1/transcribe");
    }

    #[test]
    fn an_engine_is_off_until_the_settings_turn_it_on() {
        let settings: Settings = serde_json::from_str("{}").unwrap();
        assert!(!settings.enabled);
        assert_eq!((settings.sound, settings.opted_out), (Sound::Customers, false), "the strict ones, when nobody says");
        let settings = r#"{"enabled": true, "region": "eu", "timeout_ms": 1500, "sound": "test", "opted_out": true}"#;
        let settings: Settings = serde_json::from_str(settings).unwrap();
        assert_eq!((settings.sound, settings.opted_out), (Sound::Test, true));
        assert_eq!(settings.time_limit(Kind::Engine).as_millis(), 1500);
        assert_eq!(Settings::on().time_limit(Kind::Engine).as_millis(), 4000);
        assert_eq!(Settings::on().time_limit(Kind::Judge).as_millis(), 5000);
        assert!(serde_json::from_str::<Settings>(r#"{"enable": true}"#).is_err(), "a misspelled name is refused");
    }
}
