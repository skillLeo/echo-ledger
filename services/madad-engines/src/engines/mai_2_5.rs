//! Microsoft MAI-Transcribe in Azure Speech: registered, driver not written yet.
//!
//! Read on 25 Dec 2026: <https://learn.microsoft.com/en-us/azure/ai-services/speech-service/mai-transcribe>. A
//! public preview. Nothing is kept. The hosts by region are the form of the REST reference; the MAI page shows only
//! a host with the resource's own name.

use crate::http::Auth;
use crate::info::{Build, Info, Kind, Region};
use crate::price::{Price, Rate};
use crate::terms::TermRules;

pub static INFO: Info = Info {
    id: "mai-2.5",
    kind: Kind::Engine,
    vendor: "Microsoft",
    family: "microsoft",
    models: &["MAI-Transcribe-2.5", "MAI-Transcribe-2"],
    regions: &[
        Region { name: "southeastasia", base: "https://southeastasia.api.cognitive.microsoft.com" },
        Region { name: "centralindia", base: "https://centralindia.api.cognitive.microsoft.com" },
        Region { name: "centralus", base: "https://centralus.api.cognitive.microsoft.com" },
        Region { name: "eastus", base: "https://eastus.api.cognitive.microsoft.com" },
        Region { name: "northeurope", base: "https://northeurope.api.cognitive.microsoft.com" },
        Region { name: "swedencentral", base: "https://swedencentral.api.cognitive.microsoft.com" },
        Region { name: "westeurope", base: "https://westeurope.api.cognitive.microsoft.com" },
        Region { name: "westus", base: "https://westus.api.cognitive.microsoft.com" },
        Region { name: "westus2", base: "https://westus2.api.cognitive.microsoft.com" },
    ],
    // The list of 2.5; MAI-Transcribe-2 does not hear cy, hr, jv, my and sr.
    languages: &[
        "af", "ar", "as", "az", "bg", "bn", "bs", "ca", "cs", "cy", "da", "de", "el", "en", "es", "et", "fa", "fi",
        "fil", "fr", "gl", "gu", "he", "hi", "hr", "hu", "hy", "id", "is", "it", "ja", "jv", "kk", "kn", "ko", "lt",
        "lv", "mk", "ml", "mr", "ms", "my", "nb", "ne", "nl", "or", "pa", "pl", "pt", "ro", "ru", "sk", "sl", "sr",
        "sv", "sw", "ta", "te", "th", "tr", "uk", "ur", "vi", "yue", "zh",
    ],
    options: &[],
    key_env: "AZURE_SPEECH_KEY",
    auth: Auth { header: "ocp-apim-subscription-key", prefix: "" },
    terms: TermRules::up_to(10),
    min_ms: 0,
    max_ms: 2 * 60 * 60 * 1000 - 1,
    keeps_copy: false,
    price: Price {
        rate: Rate::per_hour(100_000),
        note: "the preview's price; the price after it is not stated",
        page: "https://techcommunity.microsoft.com/blog/azure-ai-foundry-blog/mai-transcribe-2-5-1-on-multilingual-accuracy-and-speed-at-0-10-per-hour-of-audi/4578746",
        read_on: "2026-12-25",
    },
    build: Build::NotBuilt,
};
