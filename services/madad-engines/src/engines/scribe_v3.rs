//! ElevenLabs Scribe v3: registered, driver not written yet.
//!
//! Read on 25 Dec 2026: <https://elevenlabs.io/docs/api-reference/speech-to-text/convert>. The vendor keeps the
//! transcript until it is deleted.

use crate::http::Auth;
use crate::info::{Build, Info, Kind, Region};
use crate::price::{Price, Rate};
use crate::terms::TermRules;

pub static INFO: Info = Info {
    id: "scribe-v3",
    kind: Kind::Engine,
    vendor: "ElevenLabs",
    family: "elevenlabs",
    models: &["scribe_v3"],
    regions: &[
        Region { name: "global", base: "https://api.elevenlabs.io" },
        Region { name: "us", base: "https://api.us.elevenlabs.io" },
        Region { name: "eu", base: "https://api.eu.residency.elevenlabs.io" },
        Region { name: "in", base: "https://api.in.residency.elevenlabs.io" },
        Region { name: "sg", base: "https://api.sg.residency.elevenlabs.io" },
    ],
    languages: &[
        "af", "am", "ar", "as", "ast", "az", "be", "bg", "bn", "bs", "ca", "ceb", "cs", "cy", "da", "de", "el",
        "en", "es", "et", "fa", "ff", "fi", "fil", "fr", "ga", "gl", "gu", "ha", "he", "hi", "hr", "hu", "hy", "id",
        "ig", "is", "it", "ja", "jv", "ka", "kea", "kk", "km", "kn", "ko", "ku", "ky", "lb", "lg", "ln", "lo", "lt",
        "luo", "lv", "mi", "mk", "ml", "mn", "mr", "ms", "mt", "my", "ne", "nl", "no", "nso", "ny", "oc", "or",
        "pa", "pl", "ps", "pt", "ro", "ru", "sd", "si", "sk", "sl", "sn", "so", "sr", "sv", "sw", "ta", "te", "tg",
        "th", "tr", "uk", "umb", "ur", "uz", "vi", "wo", "xh", "yue", "zh", "zu",
    ],
    options: &[],
    key_env: "ELEVENLABS_API_KEY",
    auth: Auth { header: "xi-api-key", prefix: "" },
    terms: TermRules::up_to(100),
    min_ms: 100,
    max_ms: 15 * 60 * 60 * 1000,
    keeps_copy: true,
    price: Price {
        rate: Rate::Sound { per_hour: 200_000, min_billed_ms: 0, terms_per_hour: 50_000, per_term: 0 },
        note: "with more than 100 names 20 s are billed at least; no more are ever sent",
        page: "https://elevenlabs.io/pricing/api",
        read_on: "2026-12-25",
    },
    build: Build::NotBuilt,
};
