//! What our user types when they want something to say: "how do I tell them that the photos are late?" Nobody has checked those words,
//! and people write a number or a day in more ways than any reader knows: "4k5", "fri/sat", "chaar hazaar", "20.01.27". So while a rule
//! stands or a card about money is open, it is the other way around: every word has to be one that is known as plain.

use std::collections::{BTreeMap, HashSet};
use std::sync::OnceLock;

use madad_core::data::number_words;
use serde::Deserialize;
use serde_json::Value as J;

use crate::check::known;
use crate::input::{Card, Lang, Rule};
use crate::table::{TABLES, WORDS, bare, plain, words};
use crate::view::{Word, words_of};

/// `data/typed.json`
#[derive(Deserialize)]
struct Given {
    value: String,
    fine: String,
    little: BTreeMap<String, String>,
    plain: BTreeMap<String, String>,
    doubtful: BTreeMap<String, String>,
}

struct Lists {
    /// Every number, day, hour, unit and currency, in every language.
    value: HashSet<String>,
    /// They tell nothing, also when a rule has them.
    little: HashSet<String>,
    plain: HashSet<String>,
    /// Words that make a yes, praise or an offer, and their stems. Our user may type them, and they still explain nothing in a sentence.
    doubtful: HashSet<String>,
    /// One word that speaks of a limit or gives in: "discount", "flexib*". None of them is plain, in any form.
    giving: Vec<String>,
}

fn lists() -> &'static Lists {
    static LISTS: OnceLock<Lists> = OnceLock::new();
    LISTS.get_or_init(Lists::read)
}

impl Lists {
    fn read() -> Lists {
        let given: Given = serde_json::from_str(include_str!("../data/typed.json")).expect("data/typed.json is valid");
        let tables: J = serde_json::from_str(WORDS).expect("data/words.json is valid");
        let of = |text: &str| text.split_whitespace().map(plain).collect::<Vec<_>>();
        let all = |lists: &BTreeMap<String, String>| lists.values().flat_map(|text| of(text)).collect::<HashSet<_>>();
        // The words of the phrases, each for itself. Those that speak of a limit or give in are none of the plain ones.
        let phrases = |of: &dyn Fn(&str) -> bool| {
            let mut out = Vec::new();
            TABLES.iter().filter(|table| of(table)).for_each(|table| texts(&tables[*table], &mut out));
            let all = out.iter().flat_map(|text| text.split([' ', '|']));
            all.map(|word| word.trim_end_matches(['?', '*'])).filter(|word| !word.is_empty() && !word.starts_with(['#', '@', '_'])).map(plain).collect::<HashSet<_>>()
        };
        let fine: HashSet<String> = of(&given.fine).into_iter().collect();
        let mut value = values();
        value.extend(of(&given.value));
        for key in ["number", "number_exact"] {
            let mut out = Vec::new();
            texts(&tables[key], &mut out);
            value.extend(out.iter().flat_map(|text| of(text)));
        }
        value.retain(|word| !fine.contains(word));
        // للاثنين and هالشهر hold a value as well.
        let holds = |word: &String| value.contains(word) || ["ال", "لل", "هال", "بال", "وال"].iter().any(|start| word.strip_prefix(start).is_some_and(|rest| value.contains(rest)));
        let little = all(&given.little);
        let mut known = phrases(&|table| !["limit", "gives_in", "title", "title_after", "about_us", "link"].contains(&table));
        for key in ["counted", "generic", "in_order", "called", "acts", "for_fine", "small", "urdu", "arabic", "things"] {
            let mut out = Vec::new();
            texts(&tables[key], &mut out);
            known.extend(out.iter().flat_map(|text| of(text)));
        }
        known.extend(all(&given.plain));
        known.extend(little.iter().cloned());
        known.extend(fine);
        known.retain(|word| !holds(word));
        // A yes and praise of one word, and what is risky anyway. "Send" and "make" only offer something together with a price, and the
        // guards of a sentence look for that themselves.
        let mut alone = Vec::new();
        ["yes_first", "yes_alone", "praise_first", "praise_alone"].iter().for_each(|table| texts(&tables[*table], &mut alone));
        alone.retain(|phrase| !phrase.contains(' '));
        texts(&tables["risky"], &mut alone);
        let mut doubtful = all(&given.doubtful);
        doubtful.extend(alone.iter().flat_map(|text| text.split('|')).map(plain));
        doubtful.retain(|word| !little.contains(word));
        // "Offered" is "offer", but "willing" is not "will".
        let stems: Vec<String> = doubtful.iter().map(|word| stem(word).to_string()).filter(|word| !little.contains(word)).collect();
        doubtful.extend(stems);
        let mut giving = Vec::new();
        ["limit", "gives_in"].iter().for_each(|table| texts(&tables[*table], &mut giving));
        let giving = giving.iter().filter(|phrase| !phrase.contains(' ')).flat_map(|phrase| phrase.split('|')).map(|word| if word.ends_with('*') { format!("{}*", plain(word.trim_end_matches('*'))) } else { plain(word) }).collect();
        Lists { value, little, plain: known, doubtful, giving }
    }
}

/// Every text in a list or a table.
fn texts(from: &J, out: &mut Vec<String>) {
    match from {
        J::String(text) => out.push(text.clone()),
        J::Array(all) => all.iter().for_each(|one| texts(one, out)),
        J::Object(all) => all.values().for_each(|one| texts(one, out)),
        _ => {}
    }
}

/// The words of the shared reader that are a value or a part of one. A phrase of two words counts as it is said in one: per cent, percent.
fn values() -> HashSet<String> {
    let (all, mut out) = (number_words(), Vec::new());
    // A table names its words by its keys, a list has them inside.
    let mut take = |from: &J| match from {
        J::Object(table) => out.extend(table.keys().cloned()),
        other => texts(other, &mut out),
    };
    for lang in all["numbers"].as_object().into_iter().flat_map(|langs| langs.values()) {
        for key in ["dual_or_thing", "value", "hundred", "hundreds", "scale", "scale_after", "scale_plural", "scale_behind", "before_scale", "dual_scale", "joined_scale", "part_after", "prefix_part", "prefix_alone", "half", "quarter", "ordinal", "loan_ordinal", "times", "again", "vague"] {
            take(&lang[key]);
        }
    }
    for key in ["currency_dual", "duration_dual", "percent", "clock_named", "clock_hours", "am", "pm", "night"] {
        take(&all["units"][key]);
    }
    take(&all["when"]["first_day"]["always"]);
    for (part, keys) in [("units", &["currency", "small_money", "duration"][..]), ("when", &["weekday", "month", "day_word", "prayer", "per", "event"])] {
        keys.iter().for_each(|key| texts(&all[part][*key], &mut out));
    }
    out.iter().map(|word| plain(&word.split_whitespace().collect::<String>())).filter(|word| !word.is_empty()).collect()
}

/// While a rule stands or a card about money waits, a sentence and what our user typed may hold only words that are known.
fn is_strict(rules: &[Rule], cards: &[Card]) -> bool {
    !rules.is_empty() || cards.iter().any(|card| has_money(&J::Object(card.vars.clone())))
}

fn has_money(value: &J) -> bool {
    match value {
        J::Object(all) => all.get("kind").and_then(J::as_str).is_some_and(|kind| kind == "amount" || kind == "percent") || all.values().any(has_money),
        J::Array(all) => all.iter().any(has_money),
        _ => false,
    }
}

/// Is there anything in this text that could tell a value, a name, or a word of a rule or of an open card?
pub(crate) fn has_more_than_plain_words(text: &str, rules: &[Rule], cards: &[Card]) -> bool {
    if !is_strict(rules, cards) {
        return false;
    }
    let sign = |c: char| c.is_whitespace() || matches!(c, '.' | ',' | '?' | '!' | ':' | ';' | '\'' | '’' | '"' | '(' | ')' | '-' | '–' | '،' | '؛' | '؟' | '۔' | '\u{200C}' | '\u{064B}'..='\u{0655}' | '\u{0670}' | '\u{0640}');
    let letter = |c: char| c.is_ascii_alphabetic() || (c.is_alphabetic() && ('\u{0600}'..='\u{06FF}').contains(&c));
    if !text.chars().all(|c| sign(c) || letter(c)) {
        return true;
    }
    let (all, secret) = (words_of(text, Lang::Ar), secret_words(rules, cards));
    // "Fri day", "for ty"
    let joined = |pair: &[Word]| lists().value.contains(&format!("{}{}", pair[0].plain(), pair[1].plain()));
    all.iter().enumerate().any(|(i, word)| !is_plain(word, i == 0, &secret)) || all.windows(2).any(joined)
}

/// The words of this text that a sentence may say after our user, in every form.
pub(crate) fn plain_words(text: &str, rules: &[Rule], cards: &[Card]) -> HashSet<String> {
    let secret = secret_words(rules, cards);
    let all = words_of(text, Lang::Ar).into_iter().enumerate();
    all.filter(|(i, word)| is_plain(word, *i == 0, &secret) && !is_doubtful(word)).flat_map(|(_, word)| word.forms).map(|form| stem(&form).to_string()).collect()
}

/// Whether a sentence needs more than our user's own typing for this word.
pub(crate) fn is_doubtful(word: &Word) -> bool {
    word.forms.iter().any(|form| lists().doubtful.contains(form) || lists().doubtful.contains(stem(form)))
}

/// "Changed", "changes" and "changing" are "change".
pub(crate) fn stem(word: &str) -> &str {
    ["ing", "ed", "es", "s", "e"].iter().filter_map(|end| word.strip_suffix(end)).find(|rest| rest.len() > 2).unwrap_or(word)
}

fn is_plain(word: &Word, first: bool, secret: &[String]) -> bool {
    let lists = lists();
    if lists.little.contains(word.plain()) {
        return true;
    }
    let tells = |form: &str| lists.value.contains(form) || (word.latin && ["s", "es", "th", "ly"].iter().any(|end| form.strip_suffix(end).is_some_and(|rest| lists.value.contains(rest))));
    let is_known = |form: &str| lists.plain.contains(form) || (word.latin && known(form));
    // Only a word that is not known as it stands is looked at without what has grown onto it: وبالموقع, صبرهم.
    let own = |of: &dyn Fn(&str) -> bool| of(word.plain());
    let fine = if own(&tells) {
        false
    } else if own(&is_known) {
        true
    } else {
        let forms = || word.forms.iter().map(String::as_str).chain(word.forms.iter().filter(|_| !word.latin).flat_map(|form| without_end(form)));
        !forms().any(tells) && forms().any(is_known)
    };
    let names = |lang: Lang| word.forms.iter().any(|form| words().names[&lang].contains(bare(form)));
    let name = if word.latin { !first && word.raw.starts_with(char::is_uppercase) && names(Lang::En) } else { names(Lang::Ar) || names(Lang::Ur) };
    let gives = |form: &str| lists.giving.iter().any(|word| word.strip_suffix('*').map_or(form == word, |start| form.starts_with(start)) || (word.len() > 3 && stem(form) == stem(word)));
    fine && !name && !word.forms.iter().any(|form| gives(form)) && !word.forms.iter().any(|form| secret.iter().any(|other| is_near(form, other)))
}

/// Without "them", "our", "your" and the like behind an Arabic word.
fn without_end(word: &str) -> impl Iterator<Item = &str> {
    ["هم", "ها", "كم", "نا", "ني", "وا", "ون", "ين", "ات", "ك", "ه", "ي", "ت"].into_iter().filter_map(|end| word.strip_suffix(end)).filter(|rest| rest.chars().count() > 2)
}

/// What the rules and the open cards about money say, without the words that tell nothing.
fn secret_words(rules: &[Rule], cards: &[Card]) -> Vec<String> {
    let of_rules = rules.iter().flat_map(|rule| rule.words(Lang::Ar)).flatten().flat_map(|word| word.forms.clone());
    let mut named = Vec::new();
    for card in cards.iter().filter(|card| has_money(&J::Object(card.vars.clone()))) {
        named.extend(card.topic.iter().flat_map(|topic| topic.names.all()).map(str::to_string));
        card.vars.values().for_each(|var| names_in(var, &mut named));
    }
    let of_cards = named.iter().flat_map(|name| words_of(name, Lang::Ar)).flat_map(|word| word.forms);
    let mut out: Vec<String> = of_rules.chain(of_cards).filter(|word| !lists().little.contains(word)).collect();
    out.sort_unstable();
    out.dedup();
    out
}

/// The names in the values of a card, in every language.
fn names_in(value: &J, out: &mut Vec<String>) {
    match value {
        J::Object(all) => all.iter().for_each(|(key, value)| match value {
            J::String(name) if ["en", "ar", "ur"].contains(&key.as_str()) => out.push(name.clone()),
            other => names_in(other, out),
        }),
        J::Array(all) => all.iter().for_each(|value| names_in(value, out)),
        _ => {}
    }
}

/// The same word, one letter more, less or other, or the beginning of it.
fn is_near(a: &str, b: &str) -> bool {
    let (a, b): (Vec<char>, Vec<char>) = (a.chars().collect(), b.chars().collect());
    let (short, long) = if a.len() <= b.len() { (&a, &b) } else { (&b, &a) };
    if short.len() < 3 {
        return a == b;
    }
    let same = short.iter().zip(long.iter()).take_while(|(x, y)| x == y).count();
    let rest = |from: usize, list: &[char]| list[from.min(list.len())..].to_vec();
    match long.len() - short.len() {
        0 => rest(same + 1, short) == rest(same + 1, long),
        1 => rest(same, short) == rest(same + 1, long),
        _ => same == short.len() && same > 3,
    }
}
