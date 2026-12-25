//! OpenAI gpt-transcribe: registered, driver not written yet.
//!
//! Read on 25 Dec 2026: <https://developers.openai.com/api/docs/guides/speech-to-text>. Nothing is kept. No word
//! times and no confidence for a word.

use crate::http::Auth;
use crate::info::{Build, Info, Kind, Region};
use crate::price::{Price, Rate};
use crate::privacy::{Deletes, Keeps, Privacy};
use crate::quota::Quota;
use crate::terms::TermRules;

pub static INFO: Info = Info {
    id: "gpt-transcribe",
    kind: Kind::Engine,
    vendor: "OpenAI",
    privacy: Privacy { keeps: Some(Keeps::Nothing), trains: Some(false), deletes: Some(Deletes::Nothing), on_our_page: false },
    trains_unless_opted_out: false,
    quota: Quota { a_minute: Some(5_000), ..Quota::UNKNOWN },
    previews: &[],
    family: "openai",
    models: &["gpt-transcribe"],
    regions: &[
        Region { name: "global", base: "https://api.openai.com" },
        Region { name: "us", base: "https://us.api.openai.com" },
        Region { name: "eu", base: "https://eu.api.openai.com" },
    ],
    // The vendor names no list of languages; more codes follow when a test bench has heard them.
    languages: &["ar", "en", "ur"],
    options: &[],
    key_env: "OPENAI_API_KEY",
    auth: Auth { header: "authorization", prefix: "Bearer " },
    terms: TermRules::up_to(50),
    min_ms: 0,
    max_ms: 13 * 60 * 1000,
    keeps_copy: false,
    price: Price {
        rate: Rate::per_hour(270_000),
        note: "",
        page: "https://developers.openai.com/api/docs/models/gpt-transcribe",
        read_on: "2026-12-25",
    },
    build: Build::NotBuilt,
};
