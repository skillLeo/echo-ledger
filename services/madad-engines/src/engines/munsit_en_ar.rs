//! Munsit, Arabic with English inside. The request, the answer, what the vendor keeps and what is not confirmed are the
//! same as in [`super::munsit`], and so is the driver.
//!
//! Read on 25 Dec 2026: <https://docs.munsit.com/speech-to-text/transcribe> ("Language" and "Custom vocabulary") and
//! <https://docs.munsit.com/openapi.json>. What is different with this model:
//!
//! - `language` is the language most of the clip is in; English inside Arabic is heard with every value. "A mostly
//!   Arabic call with some English terms is transcribed more accurately with `ar` than with `auto`", so Arabic with
//!   English inside is sent as `ar`. `en` on mostly Arabic sound "can come back partly or wholly in English". A value
//!   the vendor does not know is no error: it then takes `auto`.
//! - Of `hotwords` 20 words count, "counted across all entries", not 20 names; the vendor leaves out the rest.
//! - Word times are off unless `return_timestamps` asks for them.

use std::sync::Arc;

use super::munsit::{AUTH, COMMAS, Munsit, PRICE, REGIONS};
use crate::info::{Build, Info, Kind};
use crate::privacy::Privacy;
use crate::quota::Quota;
use crate::terms::TermRules;

pub static INFO: Info = Info {
    id: "munsit-en-ar",
    kind: Kind::Engine,
    vendor: "Munsit",
    // It names no time, and no page shows the call that deletes a clip.
    privacy: Privacy { trains: Some(false), ..Privacy::UNKNOWN },
    trains_unless_opted_out: false,
    quota: Quota::UNKNOWN,
    previews: &[],
    family: "munsit",
    models: &["munsit-en-ar"],
    regions: REGIONS,
    languages: &["ar", "en"],
    options: &[
        ("language", "the main language of the clip, ar also when English is mixed in"),
        ("return_timestamps", "true"),
        ("return_confidence", "true"),
        ("file", "audio/wav"),
    ],
    key_env: "MUNSIT_API_KEY",
    auth: AUTH,
    terms: TermRules { max_words: 20, forbidden: COMMAS, ..TermRules::up_to(20) },
    min_ms: 0,
    max_ms: 3 * 60 * 60 * 1000,
    keeps_copy: true,
    price: PRICE,
    build: Build::Engine(|setup| Arc::new(Munsit::new(setup, true))),
};
