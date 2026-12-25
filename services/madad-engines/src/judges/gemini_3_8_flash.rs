//! Google Gemini 3.8 Flash: registered, driver not written yet.
//!
//! Read on 25 Dec 2026: <https://aistudio.google.com/docs/models/gemini-3.8-flash>. Paid projects only: Google may
//! use what a free one sends. Google keeps questions and answers for 55 days to look for abuse.

use crate::http::Auth;
use crate::info::{Build, Info, Kind, Region};
use crate::price::{Price, Rate};
use crate::terms::TermRules;

pub static INFO: Info = Info {
    id: "gemini-3.8-flash",
    kind: Kind::Judge,
    vendor: "Google",
    family: "google",
    models: &["gemini-3.8-flash"],
    regions: &[
        Region { name: "global", base: "https://generativelanguage.googleapis.com" },
    ],
    // The vendor names no list of languages; more codes follow when a test bench has heard them.
    languages: &["ar", "en", "ur"],
    options: &[],
    key_env: "GEMINI_API_KEY",
    auth: Auth { header: "x-goog-api-key", prefix: "" },
    terms: TermRules::NONE,
    min_ms: 0,
    max_ms: 8 * 60 * 1000,
    keeps_copy: false,
    price: Price {
        rate: Rate::Tokens { input_per_million: 1_500_000, output_per_million: 7_500_000, sound_per_second: 32 },
        note: "the price from 1 Jan 2027; half of it until then",
        page: "https://aistudio.google.com/docs/pricing",
        read_on: "2026-12-25",
    },
    build: Build::NotBuilt,
};
