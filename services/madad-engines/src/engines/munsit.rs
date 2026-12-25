//! Munsit, Arabic: registered, driver not written yet.
//!
//! Read on 25 Dec 2026: <https://docs.munsit.com/speech-to-text/transcribe>. Arabic only. The vendor keeps sound
//! and text, and its pages name no way to delete them over the API: ask the vendor before a real call goes there. A
//! key is good for one region only.

use crate::http::Auth;
use crate::info::{Build, Info, Kind, Region};
use crate::price::{Price, Rate};
use crate::privacy::Privacy;
use crate::quota::Quota;
use crate::terms::TermRules;

pub static INFO: Info = Info {
    id: "munsit",
    kind: Kind::Engine,
    vendor: "Munsit",
    // It names no time, and no page shows the call that deletes a clip.
    privacy: Privacy { trains: Some(false), ..Privacy::UNKNOWN },
    trains_unless_opted_out: false,
    quota: Quota::UNKNOWN,
    previews: &[],
    family: "munsit",
    models: &["munsit"],
    regions: &[
        Region { name: "ae", base: "https://ae.api.munsit.com" },
        Region { name: "sa", base: "https://sa.api.munsit.com" },
        Region { name: "global", base: "https://api.munsit.com" },
    ],
    languages: &["ar"],
    options: &[],
    key_env: "MUNSIT_API_KEY",
    auth: Auth { header: "x-api-key", prefix: "" },
    terms: TermRules { forbidden: ",،", ..TermRules::up_to(30) },
    min_ms: 0,
    max_ms: 3 * 60 * 60 * 1000,
    keeps_copy: false,
    price: Price {
        rate: Rate::per_hour(300_000),
        note: "",
        page: "https://docs.munsit.com/speech-to-text/transcribe",
        read_on: "2026-12-25",
    },
    build: Build::NotBuilt,
};
