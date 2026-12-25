//! The language of a clip, in the one form every driver reads.

/// A clip's language: a small-letter code without a country or a script, and whether English is mixed in.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Language {
    /// `ar`, `ur`, `en`, ...
    pub code: String,
    /// The speaker mixes English words in (never set for English itself).
    pub english_inside: bool,
}

impl Language {
    /// Reads `ar`, `ar-AE`, `ur-Latn` or `ar-mixed` (the core crate's name for Arabic with English inside).
    pub fn new(tag: &str, english_inside: bool) -> Self {
        let tag = tag.trim().to_ascii_lowercase().replace('_', "-");
        let (code, rest) = tag.split_once('-').unwrap_or((&tag, ""));
        Language { code: code.to_owned(), english_inside: (english_inside || rest == "mixed") && code != "en" }
    }

    /// The code, and `en` after it when English is mixed in: for engines that take every language they may expect.
    pub fn codes(&self) -> Vec<&str> {
        if self.english_inside { vec![&self.code, "en"] } else { vec![&self.code] }
    }

    /// The English name, for the judge's instruction. `None` for a code that is not in the list.
    pub fn name(&self) -> Option<&'static str> {
        NAMES.iter().find(|(code, _)| *code == self.code).map(|(_, name)| *name)
    }
}

const NAMES: &[(&str, &str)] = &[
    ("ar", "Arabic"),
    ("bn", "Bengali"),
    ("de", "German"),
    ("en", "English"),
    ("es", "Spanish"),
    ("fa", "Persian"),
    ("fil", "Filipino"),
    ("fr", "French"),
    ("gu", "Gujarati"),
    ("he", "Hebrew"),
    ("hi", "Hindi"),
    ("id", "Indonesian"),
    ("it", "Italian"),
    ("ja", "Japanese"),
    ("ko", "Korean"),
    ("ml", "Malayalam"),
    ("mr", "Marathi"),
    ("ms", "Malay"),
    ("ne", "Nepali"),
    ("nl", "Dutch"),
    ("pa", "Punjabi"),
    ("pl", "Polish"),
    ("pt", "Portuguese"),
    ("ru", "Russian"),
    ("sw", "Swahili"),
    ("ta", "Tamil"),
    ("te", "Telugu"),
    ("tr", "Turkish"),
    ("uk", "Ukrainian"),
    ("ur", "Urdu"),
    ("vi", "Vietnamese"),
    ("zh", "Chinese"),
];

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_country_or_a_script_is_left_out_and_mixed_means_english_inside() {
        assert_eq!(Language::new("ar", false).codes(), ["ar"]);
        assert_eq!(Language::new("ar-AE", false).codes(), ["ar"]);
        assert_eq!(Language::new("UR_Latn", true).codes(), ["ur", "en"]);
        assert_eq!(Language::new("ar-mixed", false).codes(), ["ar", "en"]);
        assert_eq!(Language::new("en-GB", true).codes(), ["en"], "English inside English is nothing new");
        assert_eq!(Language::new("ur", false).name(), Some("Urdu"));
        assert_eq!(Language::new("xx", false).name(), None);
    }
}
