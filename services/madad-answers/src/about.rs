//! What a question is about, read from its words. When a word could mean another thing than the ones that are known, the answer is
//! "I am not sure": the price of the website is no answer for the hosting of the website.

use std::collections::HashSet;

use madad_core::key_facts::{guess_lang, read};
use madad_say::Names;

use crate::input::{By, Known, Question};
use crate::table::{Word, table, words_of};

#[derive(Clone, Copy, PartialEq, Eq)]
pub(crate) enum Wants {
    /// What was said or agreed about it.
    Value,
    /// Is it part of the price?
    Included,
}

pub(crate) enum About {
    /// No question that these facts can answer: an offer, small talk, a question about a limit. Nothing is shown, whatever is known.
    Nothing,
    /// A question about something that is not known here.
    Unknown,
    /// Each entry is one thing the question names, as places in the list of things: more than one when two things have the same name.
    Things { named: Vec<Vec<usize>>, asks: Asks },
    /// No thing is named: "what did we agree?" `hint` is the topic the first look pointed at.
    Open { hint: Option<String>, asks: Asks },
}

/// What a thing is asked for.
#[derive(Clone, Copy)]
pub(crate) struct Asks {
    pub wants: Wants,
    /// Whose words, when the question says it.
    pub by: Option<By>,
    pub kind: Kind,
}

/// The value has to fit the question: "when" is no question for a price.
#[derive(Clone, Copy, PartialEq, Eq)]
pub(crate) enum Kind {
    Any,
    Day,
    Length,
    Amount,
}

impl Kind {
    pub fn fits(self, value: Option<&str>) -> bool {
        match (self, value) {
            (Kind::Any, _) => true,
            (Kind::Day, Some(v)) => matches!(v, "date" | "weekday" | "month" | "time"),
            (Kind::Length, Some(v)) => v == "duration",
            (Kind::Amount, Some(v)) => matches!(v, "amount" | "percent" | "number"),
            // "How much is the app?" "It has its own price."
            (kind, None) => kind == Kind::Amount,
        }
    }
}

/// Something a question can be about, with everything people say for it.
#[derive(Clone)]
pub(crate) struct Thing {
    names: Vec<Vec<String>>,
}

impl Thing {
    pub fn new<'a>(names: &'a Names, words: impl Iterator<Item = &'a String>) -> Thing {
        let all = [&names.en, &names.ar, &names.ur].into_iter().flatten().chain(words);
        let split = |name: &String| words_of(name).into_iter().map(|w| w.forms[0].clone()).map(|w| longest_stem(&w)).collect::<Vec<_>>();
        Thing { names: all.map(split).filter(|w| !w.is_empty()).collect() }
    }
}

/// The word without the Arabic "the": الموقع is موقع.
fn longest_stem(word: &str) -> String {
    word.strip_prefix("ال").filter(|w| w.chars().count() > 1).unwrap_or(word).to_string()
}

fn languages(q: &Question) -> Vec<&'static str> {
    let code = if q.lang.is_empty() { guess_lang(q.text) } else { q.lang };
    match code.split(['-', '_']).next().unwrap_or_default() {
        "ar" => vec!["ar", "en"],
        "ur" => vec!["ur", "ur-Latn", "en"],
        _ => vec!["en"],
    }
}

pub(crate) fn about(q: &Question, k: &Known, things: &[&Thing]) -> About {
    let t = table();
    let langs = languages(q);
    let words = words_of(q.text);
    let all = t.find(&langs, &words);
    let found = |name: &str| all.get(name).map(Vec::as_slice).unwrap_or_default();
    // First of all, and the same for everybody: nothing may tell that there is a limit, or that there is none.
    if words.is_empty() || !found("limit").is_empty() {
        return About::Nothing;
    }
    let facts = read(q.text, Some(langs[0]));
    let is = |list: &str| !found(list).is_empty();
    if q.by == By::Them {
        let Some(look) = q.look else { return About::Nothing };
        if look.act != "question" || !look.asks_me || !["file", "web"].contains(&look.answer_from.as_str()) {
            return About::Nothing;
        }
        // "Can you do the app too?" and "is Friday okay?" wait for a decision of our user.
        let value = facts.iter().any(|f| matches!(f.kind.as_str(), "amount" | "percent" | "number" | "duration" | "date" | "weekday" | "time"));
        let asks = ["recall", "include", "tax", "how_much", "how_long", "when"].into_iter().any(is);
        if is("offer") || (value && !asks) {
            return About::Nothing;
        }
        if !matches!(look.time.as_str(), "" | "now") || !look.new_topics.is_empty() {
            return About::Unknown;
        }
    }
    // Another website, another year, somebody else: but "another time" only asks again.
    let again: Vec<usize> = found("recall").iter().flatten().copied().collect();
    if is("tax") || found("elsewhere").iter().any(|at| !at.iter().all(|i| again.contains(i))) {
        return About::Unknown;
    }
    let Ok(by) = who(q.by, is("i_said"), is("you_said"), is("they_said")) else { return About::Unknown };
    let kind = match () {
        _ if is("when_agreed") => Kind::Any,
        _ if is("how_long") => Kind::Length,
        _ if is("when") => Kind::Day,
        _ if is("how_much") => Kind::Amount,
        _ => Kind::Any,
    };
    let asks = Asks { wants: if is("include") { Wants::Included } else { Wants::Value }, by, kind };

    // One word that is not known can change everything: "who writes the text for the website", "how many samples of the logo", "the
    // hosting of the website". So every word has to be a thing, a value, a name, or one of those that change nothing.
    let named = named(&words, things);
    let mut known: Vec<bool> = words.iter().map(|w| t.is_in("fine", &langs, w) || facts.iter().any(|f| (w.start as i64) < f.end && f.start < w.end as i64)).collect();
    // "The client" is the person of this file when our user types it, and somebody else when the client says it.
    let client = if q.by == By::Me { "client" } else { "noise" };
    for list in ["include", "i_said", "you_said", "they_said", "recall", "follow", "noise", client, "when", "when_agreed", "how_long", "how_much"] {
        found(list).iter().flatten().for_each(|i| known[*i] = true);
    }
    let people: Vec<&Thing> = k.pack.iter().flat_map(|p| &p.people).collect();
    for (from, to, _) in named.iter().chain(&self::named(&words, &people)) {
        known[*from..*to].fill(true);
    }
    if !known.iter().all(|k| *k) {
        return About::Unknown;
    }
    if !named.is_empty() {
        return About::Things { named: named.into_iter().map(|n| n.2).collect(), asks };
    }
    let hint = q.look.map(|l| l.facts.iter().map(|f| f.topic.as_str()).filter(|t| *t != "none" && !t.is_empty()).collect::<Vec<_>>()).unwrap_or_default();
    About::Open { hint: hint.first().filter(|first| hint.iter().all(|t| t == *first)).map(|t| t.to_string()), asks }
}

/// Whose words are asked for. An error: those of somebody who is not in this call.
fn who(asks: By, i: bool, you: bool, they: bool) -> Result<Option<By>, ()> {
    match (asks, i, you, they) {
        (_, true, true, _) | (_, false, false, false) => Ok(None),
        (asks, true, _, _) => Ok(Some(asks)),
        // Our user asks this program, not the other side.
        (By::Me, _, true, false) => Ok(None),
        (By::Me, _, _, true) => Ok(Some(By::Them)),
        (By::Them, _, true, _) => Ok(Some(By::Me)),
        (By::Them, _, _, true) => Err(()),
    }
}

/// Where things are named, the longest name first: "mobile app" is not "app". Several things with the same name stay together.
fn named(words: &[Word], things: &[&Thing]) -> Vec<(usize, usize, Vec<usize>)> {
    // Most things are not in the question: their first word tells it at once.
    let here: HashSet<&str> = words.iter().flat_map(|w| &w.forms).flat_map(|f| [Some(f.as_str()), f.strip_suffix('s').filter(|_| f.is_ascii())]).flatten().collect();
    let is = |w: &Word, name: &str| w.forms.iter().any(|f| f == name || (f.is_ascii() && f.strip_suffix('s') == Some(name)));
    let at = |name: &[String], i: usize| words.len() >= i + name.len() && name.iter().zip(&words[i..]).enumerate().all(|(n, (part, w))| is(w, part) && (n == 0 || !w.pause));
    let mut all: Vec<(usize, usize, Vec<usize>)> = Vec::new();
    for (n, thing) in things.iter().enumerate() {
        for name in thing.names.iter().filter(|n| here.contains(n[0].as_str())) {
            for i in (0..words.len()).filter(|i| at(name, *i)) {
                let span = (i, i + name.len());
                match all.iter_mut().find(|a| (a.0, a.1) == span) {
                    Some(a) if !a.2.contains(&n) => a.2.push(n),
                    Some(_) => {}
                    None => all.push((span.0, span.1, vec![n])),
                }
            }
        }
    }
    all.sort_by_key(|a| (a.0 as isize - a.1 as isize, a.0));
    let mut out: Vec<(usize, usize, Vec<usize>)> = Vec::new();
    for a in all {
        if out.iter().all(|o| a.1 <= o.0 || o.1 <= a.0) && !out.iter().any(|o| o.2 == a.2) {
            out.push(a);
        } else if let Some(same) = out.iter_mut().find(|o| o.2 == a.2 && a.1 <= o.0) {
            // Named twice: once is enough.
            *same = (same.0, same.1, a.2);
        }
    }
    out.sort_by_key(|o| o.0);
    out
}

#[cfg(test)]
mod tests {
    use super::*;

    fn thing(names: &[&str]) -> Thing {
        Thing::new(&Names::default(), names.iter().map(|n| n.to_string()).collect::<Vec<_>>().iter())
    }

    #[test]
    fn the_longest_name_wins_and_the_same_name_stays_together() {
        let things = [thing(&["app"]), thing(&["mobile app"]), thing(&["app"])];
        let things: Vec<&Thing> = things.iter().collect();
        let of = |text: &str| named(&words_of(text), &things).into_iter().map(|n| n.2).collect::<Vec<_>>();
        assert_eq!(of("what about the mobile app?"), [vec![1]]);
        assert_eq!(of("the app"), [vec![0, 2]]);
        assert_eq!(of("the apps and the mobile app"), [vec![0, 2], vec![1]]);
        assert!(of("apple").is_empty());
    }

    #[test]
    fn whose_words_are_asked_for() {
        assert_eq!(who(By::Them, true, false, false), Ok(Some(By::Them)));
        assert_eq!(who(By::Them, false, true, false), Ok(Some(By::Me)));
        assert_eq!(who(By::Them, false, false, true), Err(()));
        assert_eq!(who(By::Me, false, false, true), Ok(Some(By::Them)));
        assert_eq!(who(By::Me, false, true, false), Ok(None));
        assert_eq!(who(By::Me, true, true, false), Ok(None));
    }
}
