//! The moment a line settles: grey words become white. This joins the other parts.
//!
//! - `shown`, `came_from`: the words the window shows now.
//! - `doubts`: facts and names that differ: a red line at once.
//! - `word`: one word that differs: an ordinary one that ear 1 was not sure of, or one that can change the meaning and is
//!   no fact ("before" and "after"); nobody sees anything until the loop has failed.
//! - `quiet`: facts both ears agree on, but ear 1 was not sure, or only one ear heard the unit or "a month": one more
//!   listen, nobody sees it. One may lie inside `word`: then one listen is enough for both. A fact that only one ear has
//!   is never clear.
//! - `clear`: facts that Madad, the voice and the memory may use now.
//!
//! Which ear's words are shown is a setting for each language, decided by the test bench; Arabic starts with ear 2.
//! No language model is used here, and none may be: it would "improve" words that nobody said.
//!
//! With one ear only, every fact that sounds like another one waits, and every "not", date and time. When ear 2 answers after the line has
//! settled, call [`settle`] again with `show_from` "ear1": the words stay, a fact that differs still opens a doubt.
//!
//! Exactly like Python, with one safe difference: a language without its own settings shows ear 1 (Python raises) and
//! has no small words, so every differing word it was unsure of gets the extra listen.

use std::collections::HashSet;

use crate::compare::{self, Doubt, TOO_DIFFERENT, nearly, sounds_like_another, two_ears};
use crate::difflib::SequenceMatcher;
use crate::key_facts::{Fact, language, read, wrong_script};
use crate::names::NameList;
use crate::text::{fold, slice, strip, tokens, tokens_of};
use crate::value::Value;

/// Start values; the bench decides.
pub fn show_from_default(lang: &str) -> &'static str {
    if language(lang) == "ar" { "ear2" } else { "ear1" }
}

/// Start value for ear 1's confidence. Every engine and language needs its own number.
pub const NOT_SURE: f64 = 0.80;

/// Words that never change the meaning enough for a red line. The list may grow.
fn small_words(lang: &str) -> &'static str {
    match language(lang) {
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
    compare::lines_alike(a, b, lang)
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
        if nearly(&x, &y) {
            continue; // the same word with another ending or spelling
        }
        let (s1, e1) = (one[0].start, one[one.len() - 1].end);
        let (s2, e2) = (two[0].start, two[two.len() - 1].end);
        let mut f1 = Fact::new("word", x.as_str(), None);
        (f1.text, f1.start, f1.end) = (slice(&c1, s1, e1), s1 as i64, e1 as i64);
        let mut f2 = Fact::new("word", y.as_str(), None);
        (f2.text, f2.start, f2.end) = (slice(&c2, s2, e2), s2 as i64, e2 as i64);
        return Some(Doubt::new("word", Some(f1), Some(f2)));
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
    let lang = language(lang);
    let show_from = show_from.unwrap_or_else(|| show_from_default(lang));
    // an engine may give a word with its comma: "سبعة،"
    let low: HashSet<String> = confidence.iter().filter(|(_, c)| *c < NOT_SURE).flat_map(|(w, _)| tokens(w, lang)).map(|t| t.word).collect();
    let unsure = |f: &Fact| tokens(&f.text, lang).iter().any(|t| low.contains(&t.word));
    let write = |text: &str| match names {
        Some(n) => n.write(text, lang),
        None => text.to_string(),
    };
    let bad1 = wrong_script(ear1, lang);
    let bad2 = ear2.is_some_and(|e| wrong_script(e, lang));
    let ear2 = match ear2 {
        Some(e) if !bad2 && !strip(e).is_empty() => e,
        _ => {
            let facts = read(ear1, Some(lang));
            let two_ears = |f: &Fact| matches!(f.kind.as_str(), "not" | "date" | "time");
            let waits = |f: &Fact| unsure(f) || two_ears(f) || f.bare || unread(f) || sounds_like_another(f, lang);
            let (quiet, clear): (Vec<Fact>, Vec<Fact>) = facts.iter().cloned().partition(waits);
            let clear = clear.into_iter().filter(|f| !quiet.contains(f)).collect();
            let note = if bad2 { "ear 2 wrote in the wrong letters" } else { "ear 2 did not answer" };
            return Settled { quiet, clear, note, ..Settled::new(write(ear1), "ear1") };
        }
    };
    if bad1 {
        return Settled { quiet: read(ear2, Some(lang)), note: "ear 1 wrote in the wrong letters", ..Settled::new(write(ear2), "ear2") };
    }
    let lined = two_ears(ear1, ear2, lang);
    let (a, b, near, mut doubts) = (lined.first, lined.second, lined.alike, lined.doubts);
    if let Some(n) = names
        && near >= TOO_DIFFERENT
    {
        doubts.extend(n.compare(ear1, ear2, lang));
    }
    let mut taken: Vec<(i64, i64)> = a.iter().map(|f| (f.start, f.end)).collect();
    taken.extend(doubts.iter().filter_map(|d| d.first.as_ref().map(|f| (f.start, f.end))));
    let ordinary = || if low.is_empty() || near < TOO_DIFFERENT { None } else { word_doubt(ear1, ear2, lang, &low, &taken) };
    let word = lined.check.filter(|d| !doubts.iter().any(|x| x.place == d.place)).or_else(ordinary);
    let mut source = if show_from == "ear2" && near >= TOO_DIFFERENT { "ear2" } else { "ear1" };
    if !doubts.is_empty() || word.is_some() {
        source = "ear1"; // keep ear 1's words on the screen until the loop has decided
    }
    let shown_facts = if source == "ear2" { &b } else { &a };
    let other: HashSet<u64> = doubts.iter().flat_map(|d| [d.first.as_ref(), d.second.as_ref()]).flatten().map(|f| f.uid).collect();
    let fine: Vec<Fact> = shown_facts.iter().filter(|f| !other.contains(&f.uid)).cloned().collect();
    // what the other ear heard for a fact that is shown
    let partner = |f: &Fact| {
        let uid = lined.pairs.iter().find_map(|(x, y)| if *x == f.uid { Some(*y) } else if *y == f.uid { Some(*x) } else { None })?;
        a.iter().chain(&b).find(|g| g.uid == uid)
    };
    let waits = |f: &Fact| {
        let g = partner(f);
        let ear1 = if source == "ear1" { Some(f) } else { g };
        ear1.is_some_and(unsure) || unread(f) || g.is_none_or(|g| g.unit.is_some() != f.unit.is_some())
    };
    let quiet: Vec<Fact> = fine.iter().filter(|f| waits(f)).cloned().collect();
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

/// A number that was heard but that nobody can read ("سیوون تھاؤزنڈ"): never clear.
fn unread(f: &Fact) -> bool {
    matches!(f.kind.as_str(), "amount" | "number") && matches!(f.value, Value::Str(_))
}
