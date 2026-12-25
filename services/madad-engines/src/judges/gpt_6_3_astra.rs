//! OpenAI GPT-6.3 Astra: registered, driver not written yet.
//!
//! Read on 25 Dec 2026: <https://developers.openai.com/api/docs/guides/audio-understanding.md>. OpenAI keeps an
//! answer for 30 days unless the request says `store: false`, and its abuse logs for up to 30 days either way.

use crate::http::Auth;
use crate::info::{Build, Info, Kind, Region};
use crate::price::{Price, Rate};
use crate::privacy::{Deletes, Keeps, Privacy};
use crate::quota::Quota;
use crate::terms::TermRules;

pub static INFO: Info = Info {
    id: "gpt-6.3-astra",
    kind: Kind::Judge,
    vendor: "OpenAI",
    privacy: Privacy { keeps: Some(Keeps::Days(30)), trains: Some(false), deletes: Some(Deletes::Nothing), on_our_page: false },
    trains_unless_opted_out: false,
    quota: Quota { a_minute: Some(5_000), ..Quota::UNKNOWN },
    previews: &[],
    family: "openai",
    models: &["gpt-6.3-astra"],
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
    terms: TermRules::NONE,
    min_ms: 0,
    max_ms: 15 * 60 * 1000,
    keeps_copy: false,
    price: Price {
        rate: Rate::Tokens { input_per_million: 8_000_000, output_per_million: 40_000_000, sound_per_second: 20 },
        note: "",
        page: "https://developers.openai.com/api/docs/models/gpt-6.3-astra",
        read_on: "2026-12-25",
    },
    build: Build::NotBuilt,
};
