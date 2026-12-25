//! Whisper large v3 at Groq: registered, driver not written yet.
//!
//! Read on 25 Dec 2026: <https://console.groq.com/docs/speech-to-text>. Nothing is kept by default. Word times, but
//! no confidence for a word.

use crate::http::Auth;
use crate::info::{Build, Info, Kind, Region};
use crate::price::{Price, Rate};
use crate::privacy::{Deletes, Keeps, Privacy};
use crate::quota::Quota;
use crate::terms::TermRules;

pub static INFO: Info = Info {
    id: "groq-whisper",
    kind: Kind::Engine,
    vendor: "Groq",
    // Normally it keeps nothing; the days are for faults and abuse.
    privacy: Privacy { keeps: Some(Keeps::Days(30)), trains: Some(false), deletes: Some(Deletes::Nothing), on_our_page: true },
    trains_unless_opted_out: false,
    // The base plan's; the account's own page says what counts.
    quota: Quota { a_minute: Some(10), a_day: Some(100), ..Quota::UNKNOWN },
    previews: &[],
    family: "whisper",
    models: &["whisper-large-v3", "whisper-large-v3-turbo"],
    regions: &[
        Region { name: "global", base: "https://api.groq.com" },
    ],
    // The vendor names no list of languages; more codes follow when a test bench has heard them.
    languages: &["ar", "en", "ur"],
    options: &[],
    key_env: "GROQ_API_KEY",
    auth: Auth { header: "authorization", prefix: "Bearer " },
    terms: TermRules { max_chars: 400, ..TermRules::up_to(20) },
    min_ms: 10,
    max_ms: 13 * 60 * 1000,
    keeps_copy: false,
    price: Price {
        rate: Rate::Sound { per_hour: 111_000, min_billed_ms: 10_000, terms_per_hour: 0, per_term: 0 },
        note: "the price of large-v3; turbo costs 40000 an hour",
        page: "https://console.groq.com/docs/model/whisper-large-v3",
        read_on: "2026-12-25",
    },
    build: Build::NotBuilt,
};
