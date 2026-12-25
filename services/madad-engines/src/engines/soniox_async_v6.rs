//! Soniox, clips as files: registered, driver not written yet.
//!
//! Read on 25 Dec 2026: <https://docs.soniox.com/api-reference/stt/transcriptions/create_transcription>. The vendor
//! keeps the file and the transcription for 30 days until both are deleted.

use crate::http::Auth;
use crate::info::{Build, Info, Kind, Region};
use crate::price::{Price, Rate};
use crate::privacy::{Deletes, Keeps, Privacy};
use crate::quota::Quota;
use crate::terms::TermRules;

pub static INFO: Info = Info {
    id: "soniox-async-v6",
    kind: Kind::Engine,
    vendor: "Soniox",
    privacy: Privacy {
        keeps: Some(Keeps::UntilDeleted { then_days: 0 }),
        trains: Some(false),
        deletes: Some(Deletes::AfterUse),
        on_our_page: true,
    },
    trains_unless_opted_out: false,
    quota: Quota { at_once: Some(100), ..Quota::UNKNOWN },
    previews: &[],
    family: "soniox",
    models: &["stt-async-v6"],
    regions: &[
        Region { name: "us", base: "https://api.soniox.com" },
        Region { name: "eu", base: "https://api.eu.soniox.com" },
        Region { name: "jp", base: "https://api.jp.soniox.com" },
        Region { name: "in", base: "https://api.in.soniox.com" },
    ],
    languages: &[
        "af", "ar", "az", "be", "bg", "bn", "bs", "ca", "cs", "cy", "da", "de", "el", "en", "es", "et", "eu", "fa",
        "fi", "fr", "gl", "gu", "he", "hi", "hr", "hu", "id", "is", "it", "ja", "kk", "kn", "ko", "lt", "lv", "mk",
        "ml", "mr", "ms", "nl", "no", "pa", "pl", "pt", "ro", "ru", "sk", "sl", "sq", "sr", "su", "sv", "sw", "ta",
        "te", "th", "tl", "tr", "uk", "ur", "uz", "vi", "zh",
    ],
    options: &[],
    key_env: "SONIOX_API_KEY",
    auth: Auth { header: "authorization", prefix: "Bearer " },
    terms: TermRules { max_chars: 8_000, ..TermRules::up_to(100) },
    min_ms: 0,
    max_ms: 300 * 60 * 1000,
    keeps_copy: true,
    price: Price {
        rate: Rate::Sound { per_hour: 100_000, min_billed_ms: 0, terms_per_hour: 0, per_term: 14 },
        note: "about 4 tokens for each name, at the price of text input",
        page: "https://soniox.com/pricing",
        read_on: "2026-12-25",
    },
    build: Build::NotBuilt,
};
