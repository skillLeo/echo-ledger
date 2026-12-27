//! Lakh and crore as a help next to the number: "2 lakh" is 200,000. The amount is read elsewhere, by the reader of key
//! facts; here it is only written the other way. When word and amount do not fit together, there is no help.

use std::sync::OnceLock;

use serde_json::Value;

const LAKH: u64 = 100_000;
const CRORE: u64 = 10_000_000;

#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub enum Unit {
    Lakh,
    Crore,
}

/// For a reader who does not count in lakh: "2 lakh riyal" and 200000 give `200,000`.
pub fn plain(said: &str, amount: u64) -> Option<String> {
    let mut words = said
        .split(|c: char| !c.is_alphabetic())
        .map(str::to_lowercase);
    let size = words.find_map(|w| scale().iter().find(|(s, _)| *s == w).map(|(_, n)| *n))?;
    // From half a lakh ("aadha lakh") up to 999 of them.
    (size / 2 <= amount && amount < size * 1000).then(|| grouped(amount))
}

/// For a reader who does: 250000 gives `2.5` lakh. None below one lakh and when two decimals are not enough.
pub fn in_lakh(amount: u64) -> Option<(String, Unit)> {
    let (size, unit) = match amount {
        CRORE.. => (CRORE, Unit::Crore),
        LAKH.. => (LAKH, Unit::Lakh),
        _ => return None,
    };
    let hundredths = amount / (size / 100);
    if !amount.is_multiple_of(size / 100) {
        return None;
    }
    let (whole, part) = (grouped(hundredths / 100), hundredths % 100);
    let text = match part {
        0 => whole,
        p if p % 10 == 0 => format!("{whole}.{}", p / 10),
        p => format!("{whole}.{p:02}"),
    };
    Some((text, unit))
}

/// 1234567 gives `1,234,567`.
pub fn grouped(amount: u64) -> String {
    let digits = amount.to_string();
    let mut out = String::new();
    for (i, c) in digits.chars().enumerate() {
        if i > 0 && (digits.len() - i).is_multiple_of(3) {
            out.push(',');
        }
        out.push(c);
    }
    out
}

/// The words for lakh and crore in Urdu, Roman Urdu and English, from the shared table of number words.
fn scale() -> &'static [(String, u64)] {
    static ALL: OnceLock<Vec<(String, u64)>> = OnceLock::new();
    ALL.get_or_init(|| {
        read(include_str!("../../madad-core/data/number_words.json"))
            .expect("madad-core/data/number_words.json has another form now")
    })
}

fn read(text: &str) -> Option<Vec<(String, u64)>> {
    let v: Value = serde_json::from_str(text).ok()?;
    let mut all = Vec::new();
    for language in ["ur", "ur-Latn", "en"] {
        let words = &v["numbers"][language];
        // "lack" and others that usually mean something else.
        let weak = words["weak"].as_array()?;
        for (word, size) in words["scale"].as_object()? {
            let size = size.as_u64()?;
            if (size == LAKH || size == CRORE) && !weak.iter().any(|w| w == word) {
                all.push((word.to_lowercase(), size));
            }
        }
    }
    (all.len() >= 10).then_some(all)
}
