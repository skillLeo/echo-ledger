//! The moment a line settles: grey words become white. This joins the other parts.
//!
//! - `shown`, `came_from`: the words the window shows now.
//! - `doubts`: facts and names that differ: a red line at once.
//! - `word`: one ordinary word that differs and that ear 1 was not sure of; nobody sees anything until the loop has
//!   failed.
//! - `quiet`: facts both ears agree on, but ear 1 was not sure: one more listen, nobody sees it.
//! - `clear`: facts that Madad, the voice and the memory may use now.
//!
//! Which ear's words are shown is a setting for each language, decided by the test bench; Arabic starts with ear 2.
//! No language model is used here, and none may be: it would "improve" words that nobody said.
//!
//! Exactly like Python, with one safe difference: a language without its own settings shows ear 1 (Python raises) and
//! has no small words, so every differing word it was unsure of gets the extra listen.

use std::collections::HashSet;

use crate::difflib::SequenceMatcher;
use crate::key_facts::{Doubt, Fact, compare_facts, read, sounds_like_another, wrong_script};
use crate::names::NameList;
use crate::text::{fold, slice, tokens, tokens_of};

/// Start values; the bench decides.
pub fn show_from_default(lang: &str) -> &'static str {
    if lang == "ar" { "ear2" } else { "ear1" }
}

/// Below this, ear 2 heard something else (noise, another person): do not show its words.
pub const TOO_DIFFERENT: f64 = 0.5;
/// Start value for ear 1's confidence. Every engine and language needs its own number.
pub const NOT_SURE: f64 = 0.80;

/// Words that never change the meaning enough for a red line. The list may grow.
fn small_words(lang: &str) -> &'static str {
    match lang {
        "ar" => "و في من إلى على عن مع هذا هذي هذه ذا اللي يعني طيب أنا إحنا نحن هو هي هم كان إن أن ثم بس كمان والله يا ال ب ل",
        "ur" => "اور میں سے کو کا کی کے پر یہ وہ ہے ہیں تھا تھی تو بھی جی اچھا مطلب نے ہم آپ ہی کہ یا پھر بس",
        "ur-Latn" => "aur mein main se ko ka ki ke par ye yeh wo woh hai hain tha thi to bhi ji acha matlab ne hum aap hi keh ya phir bas",
        "en" => "a an the and or of to in on at is are was be it this that i we you he she they so well okay ok yeah um uh just also then",
        _ => "",
    }
}

/// What the window does with a settled line.
#[derive(Clone, Debug, PartialEq)]
pub struct Settled {
    pub shown: String,
    pub came_from: &'static str,
    pub doubts: Vec<Doubt>,
    pub word: Option<Doubt>,
    pub quiet: Vec<Fact>,
    pub clear: Vec<Fact>,
    pub note: &'static str,
}

impl Settled {
    fn new(shown: String, came_from: &'static str) -> Self {
        Settled { shown, came_from, doubts: Vec::new(), word: None, quiet: Vec::new(), clear: Vec::new(), note: "" }
    }
}

/// 1.0 = the same words, 0.0 = nothing in common. Spelling forms and marks do not count.
pub fn alike(a: &str, b: &str, lang: &str) -> f64 {
    let x: Vec<String> = tokens(a, lang).into_iter().map(|t| t.word).collect();
    let y: Vec<String> = tokens(b, lang).into_iter().map(|t| t.word).collect();
    if x.is_empty() && y.is_empty() {
        return 1.0;
    }
    let mut row: Vec<usize> = (0..=y.len()).collect();
    for (i, p) in x.iter().enumerate() {
        let mut prev = row[0];
        row[0] = i + 1;
        for (j, q) in y.iter().enumerate() {
            let here = row[j + 1];
            row[j + 1] = (row[j + 1] + 1).min(row[j] + 1).min(prev + usize::from(p != q));
            prev = here;
        }
    }
    (1.0 - row[y.len()] as f64 / x.len().max(y.len()) as f64).max(0.0)
}

/// The first ordinary word that both ears heard differently and that ear 1 was not sure of. One for each line.
pub fn word_doubt(ear1: &str, ear2: &str, lang: &str, low: &HashSet<String>, taken: &[(i64, i64)]) -> Option<Doubt> {
    let (c1, c2): (Vec<char>, Vec<char>) = (ear1.chars().collect(), ear2.chars().collect());
    let (a_toks, b_toks) = (tokens_of(&c1, lang), tokens_of(&c2, lang));
    let small: HashSet<String> = small_words(lang).split_whitespace().map(|w| fold(w, lang)).collect();
    let wa: Vec<&str> = a_toks.iter().map(|t| t.word.as_str()).collect();
    let wb: Vec<&str> = b_toks.iter().map(|t| t.word.as_str()).collect();
    for (tag, a, b, c, d) in SequenceMatcher::new(&wa, &wb).get_opcodes() {
        if tag != "replace" || (b - a).max(d - c) > 2 {
            continue;
        }
        let (one, two) = (&a_toks[a..b], &b_toks[c..d]);
        let overlaps = one.iter().any(|t| taken.iter().any(|&(s, e)| (t.start as i64) < e && (t.end as i64) > s));
        if overlaps || !one.iter().any(|t| low.contains(&t.word) && !small.contains(&t.word)) {
            continue;
        }
        let x = one.iter().map(|t| t.word.as_str()).collect::<Vec<_>>().join(" ");
        let y = two.iter().map(|t| t.word.as_str()).collect::<Vec<_>>().join(" ");
        let (xc, yc): (Vec<char>, Vec<char>) = (x.chars().collect(), y.chars().collect());
        if SequenceMatcher::new(&xc, &yc).ratio() >= 0.8 {
            continue; // the same word with another ending or spelling
        }
        let (s1, e1) = (one[0].start, one[one.len() - 1].end);
        let (s2, e2) = (two[0].start, two[two.len() - 1].end);
        let mut f1 = Fact::new("word", x.as_str(), None);
        (f1.text, f1.start, f1.end) = (slice(&c1, s1, e1), s1 as i64, e1 as i64);
        let mut f2 = Fact::new("word", y.as_str(), None);
        (f2.text, f2.start, f2.end) = (slice(&c2, s2, e2), s2 as i64, e2 as i64);
        return Some(Doubt { kind: "word".into(), first: Some(f1), second: Some(f2), reason: "differs" });
    }
    None
}

/// `confidence`: ear 1's lowest score for a word, for example `[("سبعة", 0.61)]`. `ear2` is None when it was late or
/// failed.
pub fn settle(
    ear1: &str,
    ear2: Option<&str>,
    lang: &str,
    confidence: &[(String, f64)],
    show_from: Option<&str>,
    names: Option<&NameList>,
) -> Settled {
    let show_from = show_from.unwrap_or_else(|| show_from_default(lang));
    let low: HashSet<String> = confidence.iter().filter(|(_, c)| *c < NOT_SURE).map(|(w, _)| fold(w, lang)).collect();
    let unsure = |f: &Fact| tokens(&f.text, lang).iter().any(|t| low.contains(&t.word));
    let write = |text: &str| match names {
        Some(n) => n.write(text, lang),
        None => text.to_string(),
    };
    let bad1 = wrong_script(ear1, lang);
    let bad2 = ear2.is_some_and(|e| wrong_script(e, lang));
    let ear2 = match ear2 {
        Some(e) if !bad2 && !e.trim().is_empty() => e,
        _ => {
            let facts = read(ear1, Some(lang));
            let (quiet, clear): (Vec<Fact>, Vec<Fact>) = facts.iter().cloned().partition(|f| unsure(f) || sounds_like_another(f, lang));
            let clear = clear.into_iter().filter(|f| !quiet.contains(f)).collect();
            let note = if bad2 { "ear 2 wrote in the wrong letters" } else { "ear 2 did not answer" };
            return Settled { quiet, clear, note, ..Settled::new(write(ear1), "ear1") };
        }
    };
    if bad1 {
        return Settled { quiet: read(ear2, Some(lang)), note: "ear 1 wrote in the wrong letters", ..Settled::new(write(ear2), "ear2") };
    }
    let (a, b) = (read(ear1, Some(lang)), read(ear2, Some(lang)));
    let near = alike(ear1, ear2, lang);
    let mut doubts = compare_facts(&a, &b, false);
    if let Some(n) = names
        && near >= TOO_DIFFERENT
    {
        doubts.extend(n.compare(ear1, ear2, lang));
    }
    let mut taken: Vec<(i64, i64)> = a.iter().map(|f| (f.start, f.end)).collect();
    taken.extend(doubts.iter().filter_map(|d| d.first.as_ref().map(|f| (f.start, f.end))));
    let word = if !low.is_empty() && near >= TOO_DIFFERENT { word_doubt(ear1, ear2, lang, &low, &taken) } else { None };
    let mut source = if show_from == "ear2" && near >= TOO_DIFFERENT { "ear2" } else { "ear1" };
    if !doubts.is_empty() || word.is_some() {
        source = "ear1"; // keep ear 1's words on the screen until the loop has decided
    }
    let shown_facts = if source == "ear2" { &b } else { &a };
    let other: HashSet<u64> = doubts.iter().flat_map(|d| [d.first.as_ref(), d.second.as_ref()]).flatten().map(|f| f.uid).collect();
    let fine: Vec<Fact> = shown_facts.iter().filter(|f| !other.contains(&f.uid)).cloned().collect();
    let ear1_unsure: Vec<&Fact> = a.iter().filter(|f| unsure(f)).collect();
    let quiet: Vec<Fact> = fine.iter().filter(|f| ear1_unsure.iter().any(|g| f.kind == g.kind && f.value == g.value)).cloned().collect();
    let clear: Vec<Fact> = fine.iter().filter(|f| !quiet.contains(f)).cloned().collect();
    Settled {
        shown: write(if source == "ear2" { ear2 } else { ear1 }),
        came_from: source,
        doubts,
        word,
        quiet,
        clear,
        note: if near < TOO_DIFFERENT { "ear 2 heard something else" } else { "" },
    }
}
