//! EchoNova speech to text (Sada-ASR): registered, driver not written yet.
//!
//! Read on 25 Dec 2026: <https://echonova.ai/docs/reference/stt-transcribe-sync>. Arabic and English, no Urdu. The
//! vendor keeps the job until it is deleted. It takes no names: its word list rewrites the text after hearing. The
//! API has no field for a model; the name stands only in the vendor's benchmark.

use crate::http::Auth;
use crate::info::{Build, Info, Kind, Region};
use crate::price::{Price, Rate};
use crate::privacy::{Deletes, Keeps, Privacy};
use crate::quota::Quota;
use crate::terms::TermRules;

pub static INFO: Info = Info {
    id: "sada",
    kind: Kind::Engine,
    vendor: "EchoNova",
    // It trains on what it gets until that is switched off in the account.
    privacy: Privacy {
        keeps: Some(Keeps::UntilDeleted { then_days: 65 }),
        trains: Some(false),
        deletes: Some(Deletes::AfterUse),
        on_our_page: false,
    },
    trains_unless_opted_out: true,
    quota: Quota { a_minute: Some(100), ..Quota::UNKNOWN },
    previews: &[],
    family: "echonova",
    models: &["sada-asr"],
    regions: &[
        Region { name: "global", base: "https://api.echonova.ai" },
    ],
    languages: &["ar", "en"],
    options: &[],
    key_env: "ECHONOVA_API_KEY",
    auth: Auth { header: "authorization", prefix: "Bearer " },
    terms: TermRules::NONE,
    min_ms: 50,
    max_ms: 10 * 60 * 1000,
    keeps_copy: true,
    price: Price {
        rate: Rate::Sound { per_hour: 210_000, min_billed_ms: 600, terms_per_hour: 0, per_term: 0 },
        note: "100 credits a minute at 3.50 USD for 100000, at least 1 credit",
        page: "https://echonova.ai/pricing",
        read_on: "2026-12-25",
    },
    build: Build::NotBuilt,
};
