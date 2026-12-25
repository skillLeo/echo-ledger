//! The words around a value: `data/words.json`, the table that reads finished calls, with what `data/live.json` changes for
//! a running one, and the yes of the shared number reader. One line often mixes languages, so every list is looked for in
//! all of them.

use std::collections::HashMap;
use std::ops::Range;
use std::sync::OnceLock;

use madad_core::data::{number_words, strings};
use madad_core::key_facts::{arabic_prefixes, guess_lang, language, read};
use madad_core::text::{Token, tokens};
use serde_json::Value;

const TABLE: &str = include_str!("../data/words.json");
const LIVE: &str = include_str!("../data/live.json");

#[derive(Clone, Copy, PartialEq, Eq, Hash)]
pub enum List {
    /// The yes itself: "yes", "no problem", "تمام".
    Yes,
    /// It sounds like a yes and is none: "got it", "yeah right".
    NeverYes,
    /// Nice words that finished calls take for a yes when nothing else is said: "great", "زبردست". Beside a yes they are fine.
    Praise,
    /// Words that may stand beside a yes: "that works for me".
    WithYes,
    Filler,
    /// "Okay?", "is that right?"
    Tags,
    /// A question wherever it stands: "هل", "or not".
    Asks,
    /// A question only at the begin of a sentence: "can you".
    AsksFirst,
    Hesitates,
    Maybe,
    /// "About", "or so".
    Roughly,
    /// "At least 5,000".
    LimitBefore,
    /// "5,000 or more".
    LimitAfter,
    Wished,
    But,
    Except,
    Condition,
    Rejected,
    TakeBack,
    /// "When can you start?", "send me the contract": what people say once they agree.
    ThenNext,
    /// "Yes, that's", "okay, we": somebody who goes on in a moment.
    Unfinished,
    Thanks,
    Included,
    NotIncluded,
    OwnPrice,
}

impl List {
    pub const ALL: [List; 25] = [
        List::Yes,
        List::NeverYes,
        List::Praise,
        List::WithYes,
        List::Filler,
        List::Tags,
        List::Asks,
        List::AsksFirst,
        List::Hesitates,
        List::Maybe,
        List::Roughly,
        List::LimitBefore,
        List::LimitAfter,
        List::Wished,
        List::But,
        List::Except,
        List::Condition,
        List::Rejected,
        List::TakeBack,
        List::ThenNext,
        List::Unfinished,
        List::Thanks,
        List::Included,
        List::NotIncluded,
        List::OwnPrice,
    ];

    fn keys(self) -> &'static [&'static str] {
        match self {
            List::Yes => &["yes_strong", "yes_weak"],
            List::NeverYes => &["never_yes"],
            List::Praise => &["yes_strong", "yes_weak"],
            List::WithYes => &["with_yes"],
            List::Filler => &["filler"],
            List::Tags => &["tags"],
            List::Asks => &["asks"],
            List::AsksFirst => &["asks_first"],
            List::Hesitates => &["hesitates"],
            List::Maybe => &["maybe"],
            List::Roughly => &["roughly"],
            List::LimitBefore => &["limit_before"],
            List::LimitAfter => &["limit_after"],
            List::Wished => &["wished"],
            List::But => &["but"],
            List::Except => &["except"],
            List::Condition => &["condition"],
            List::Rejected => &["rejected"],
            List::TakeBack => &["take_back"],
            List::ThenNext => &["then_next"],
            List::Unfinished => &["unfinished"],
            List::Thanks => &["thanks"],
            List::Included => &["included"],
            List::NotIncluded => &["not_included"],
            List::OwnPrice => &["own_price"],
        }
    }

    /// The phrases to look for in this language: its own, and those of the others but for the few that say something else in
    /// it (`not_in`). With each, whether Arabic letters may grow onto it.
    fn phrases(self, tables: &Tables, lang: &str) -> Vec<(String, bool)> {
        let mut out = Vec::new();
        let words = number_words();
        let yes = strings(&words["meaning"]["answer"]["yes"]);
        if self == List::Praise {
            for (key, writing) in self.keys().iter().flat_map(|key| LANGS.map(|w| (key, w))) {
                let left_out = strings(&tables.live["leave_out"][key][writing]).into_iter();
                out.extend(
                    left_out
                        .filter(|phrase| !yes.contains(phrase))
                        .map(|phrase| (phrase, writing == "ar")),
                );
            }
            return out;
        }
        if self == List::Yes {
            // The shared list of answers does not say which language a phrase is in.
            let not_in = strings(&words["not_in"][lang]);
            let yes = yes.into_iter();
            out.extend(
                yes.filter(|phrase| !not_in.contains(phrase))
                    .map(|phrase| (phrase, true)),
            );
        }
        let not_in = strings(&tables.calls["not_in"][lang]);
        for key in self.keys() {
            for writing in LANGS {
                let left_out = strings(&tables.live["leave_out"][key][writing]);
                let of_calls = strings(&tables.calls["lists"][key][writing]).into_iter();
                let phrases = of_calls
                    .filter(|phrase| !left_out.contains(phrase))
                    .chain(strings(&tables.live["add"][key][writing]))
                    .filter(|phrase| writing == lang || !not_in.contains(phrase));
                out.extend(phrases.map(|phrase| (phrase, writing == "ar")));
            }
        }
        out
    }
}

struct Tables {
    calls: Value,
    live: Value,
}

/// A phrase as folded words, and whether Arabic letters may grow onto it.
type Phrase = (Vec<String>, bool);

/// Phrases by their first word.
type Phrases = HashMap<String, Vec<Phrase>>;

const LANGS: [&str; 4] = ["en", "ar", "ur", "ur-Latn"];

/// A language without its own lists is read like English.
fn folded(lang: &str) -> &'static HashMap<List, Phrases> {
    static ALL: OnceLock<[HashMap<List, Phrases>; 4]> = OnceLock::new();
    let all = ALL.get_or_init(|| {
        let read = |table: &str| serde_json::from_str(table).unwrap_or_default();
        let tables = Tables {
            calls: read(TABLE),
            live: read(LIVE),
        };
        LANGS.map(|lang| {
            let of = |list: List| {
                let mut out = Phrases::new();
                for (phrase, grows) in list.phrases(&tables, lang) {
                    let words: Vec<String> =
                        tokens(&phrase, lang).into_iter().map(|t| t.word).collect();
                    if let Some(first) = words.first() {
                        out.entry(first.clone()).or_default().push((words, grows));
                    }
                }
                out
            };
            List::ALL.into_iter().map(|list| (list, of(list))).collect()
        })
    });
    &all[LANGS.iter().position(|known| *known == lang).unwrap_or(0)]
}

/// The word itself, and in Arabic without the letters that grow onto it.
fn forms(word: &str, lang: &str) -> Vec<String> {
    let mut out = vec![word.to_string()];
    if lang == "ar" {
        out.extend(arabic_prefixes(word).into_iter().map(|(_, rest)| rest));
    }
    out
}

/// Reads every table now and not in the middle of a call.
pub fn load() {
    for lang in LANGS {
        folded(lang);
        read("", Some(lang));
    }
}

const ENDS: [char; 6] = ['.', '!', '?', '؟', '۔', '\n'];

/// What somebody said, word by word. Places are words, unless they say characters.
pub struct Said<'a> {
    pub text: &'a str,
    pub lang: &'a str,
    pub words: Vec<Token>,
}

pub struct Sentence {
    pub words: Range<usize>,
    pub chars: Range<usize>,
    /// It ends with a question mark.
    pub marked: bool,
}

impl<'a> Said<'a> {
    pub fn new(text: &'a str, lang: Option<&'a str>) -> Self {
        let lang = lang.map_or_else(|| guess_lang(text), language);
        Said {
            text,
            lang,
            words: tokens(text, lang),
        }
    }

    /// Where phrases of this list stand, the longest one at each place.
    pub fn hits(&self, list: List) -> Vec<Range<usize>> {
        let Some(phrases) = folded(self.lang).get(&list) else {
            return Vec::new();
        };
        let mut out = Vec::new();
        let mut i = 0;
        while i < self.words.len() {
            let mut best = 0;
            for (n, first) in forms(&self.words[i].word, self.lang).iter().enumerate() {
                for (phrase, grows) in phrases.get(first).into_iter().flatten() {
                    // Letters grow only onto an Arabic word.
                    if (n == 0 || *grows) && self.stands(phrase, i) {
                        best = best.max(phrase.len());
                    }
                }
            }
            if best > 0 {
                out.push(i..i + best);
            }
            i += best.max(1);
        }
        out
    }

    /// All words of a phrase but the first stand from word `i` on.
    fn stands(&self, phrase: &[String], i: usize) -> bool {
        self.words
            .get(i..i + phrase.len())
            .is_some_and(|words| words.iter().zip(phrase).skip(1).all(|(a, b)| a.word == *b))
    }

    /// These words ask something, also without a question mark. `before`: the words that may stand in front of a question,
    /// such as "okay, so".
    pub fn asks(&self, words: &Range<usize>, before: &Known) -> bool {
        let inside = |hit: &Range<usize>| words.start <= hit.start && hit.end <= words.end;
        let begins = |hit: &Range<usize>| {
            hit.start == words.start
                || before.all(hit.start - 1..hit.start)
                || self.words[hit.start]
                    .gap
                    .contains([',', '،', '؛', ';', ':', '.', '۔', '-', '–', '—'])
        };
        self.hits(List::Asks).iter().any(inside)
            || self
                .hits(List::AsksFirst)
                .iter()
                .any(|hit| inside(hit) && begins(hit))
    }

    /// One of these lists says no. "No problem" and "thanks a lot" do not, whatever words are in them. Neither does a phrase
    /// that begins inside one of the `names`: "the care plan is 500" has the words "plan is" and no doubt in it.
    pub fn speaks_against(&self, lists: &[List], names: &[Range<usize>]) -> bool {
        let kind: Vec<_> = [List::Yes, List::Thanks]
            .into_iter()
            .flat_map(|list| self.hits(list))
            .collect();
        let is_kind = |hit: &Range<usize>| {
            kind.iter()
                .any(|kind| kind.start <= hit.start && hit.end <= kind.end)
        };
        let is_name = |hit: &Range<usize>| {
            names
                .iter()
                .any(|name| name.start < hit.start && hit.start < name.end)
        };
        lists.iter().any(|list| {
            let mut hits = self.hits(*list).into_iter();
            hits.any(|hit| !is_kind(&hit) && !is_name(&hit))
        })
    }

    /// "Got it", "I'm with you": it is no yes, unless more words make it one: "I agree with you".
    pub fn sounds_like_yes(&self) -> bool {
        let with_yes = self.hits(List::WithYes);
        let is_more = |hit: &Range<usize>, with: &Range<usize>| {
            with.start <= hit.start && hit.end <= with.end && with.len() > hit.len()
        };
        self.hits(List::NeverYes)
            .iter()
            .any(|hit| !with_yes.iter().any(|with| is_more(hit, with)))
    }

    /// "About 5,000", "5,000 or so", and for a value that is no day also "at least 5,000" and "from 5,000". The `كذا` of
    /// "كذا تمام؟" is none of them.
    pub fn is_rough(&self, value: &Range<usize>, is_day: bool) -> bool {
        let tags = self.hits(List::Tags);
        let is_tag = |hit: &Range<usize>| {
            let holds = |tag: &Range<usize>| tag.start <= hit.start && hit.end < tag.end;
            tags.iter().any(holds)
        };
        let stands = |list: List, is_beside: &dyn Fn(&Range<usize>) -> bool| {
            self.hits(list)
                .iter()
                .any(|hit| is_beside(hit) && !is_tag(hit))
        };
        let before = |hit: &Range<usize>| hit.end == value.start;
        let after = |hit: &Range<usize>| {
            hit.start == value.end
                && !self.words[hit.start]
                    .gap
                    .contains(['.', '۔', '!', '?', '؟'])
        };
        stands(List::Roughly, &before)
            || stands(List::Roughly, &after)
            || (!is_day && (stands(List::LimitBefore, &before) || stands(List::LimitAfter, &after)))
    }

    /// Where this name stands as a whole: "the website", "للموقع".
    pub fn places(&self, name: &str) -> Vec<Range<usize>> {
        let name: Vec<String> = tokens(name, self.lang)
            .into_iter()
            .map(|t| t.word)
            .collect();
        let Some(first) = name
            .first()
            .filter(|_| name.iter().map(|w| w.chars().count()).sum::<usize>() >= 3)
        else {
            return Vec::new();
        };
        let first = forms(first, self.lang);
        let starts = |i: &usize| {
            forms(&self.words[*i].word, self.lang)
                .iter()
                .any(|form| first.contains(form))
        };
        (0..self.words.len())
            .filter(starts)
            .filter(|i| self.stands(&name, *i))
            .map(|i| i..i + name.len())
            .collect()
    }

    /// The words that these characters cover.
    pub fn words_at(&self, chars: Range<usize>) -> Range<usize> {
        let from = self.words.partition_point(|w| w.end <= chars.start);
        let to = self.words.partition_point(|w| w.start < chars.end);
        from..to.max(from)
    }

    pub fn sentences(&self) -> Vec<Sentence> {
        let chars: Vec<char> = self.text.chars().collect();
        let is_word = |i: usize| {
            self.words
                .get(self.words.partition_point(|w| w.end <= i))
                .is_some_and(|w| w.start <= i)
        };
        let mut out = Vec::new();
        let mut from = 0;
        while from < chars.len() {
            if chars[from].is_whitespace() {
                from += 1;
                continue;
            }
            let mut to = from;
            while to < chars.len() && (is_word(to) || !ENDS.contains(&chars[to])) {
                to += 1;
            }
            let end = to;
            while to < chars.len() && !is_word(to) && !chars[to].is_whitespace() {
                to += 1;
            }
            let words = self.words_at(from..to);
            if !words.is_empty() {
                out.push(Sentence {
                    words,
                    chars: from..to,
                    marked: chars[end..to].iter().any(|c| matches!(c, '?' | '؟')),
                });
            }
            from = to.max(from + 1);
        }
        out
    }
}

/// Which words are explained.
pub struct Known {
    words: Vec<bool>,
}

impl Known {
    pub fn new(said: &Said, lists: &[List]) -> Self {
        let mut known = Known {
            words: vec![false; said.words.len()],
        };
        for list in lists {
            known.add(said.hits(*list));
        }
        known
    }

    pub fn add(&mut self, places: impl IntoIterator<Item = Range<usize>>) {
        for place in places {
            if let Some(words) = self.words.get_mut(place) {
                words.fill(true);
            }
        }
    }

    pub fn all(&self, words: Range<usize>) -> bool {
        self.words
            .get(words)
            .is_some_and(|words| words.iter().all(|known| *known))
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn every_list_is_in_the_table() {
        for list in List::ALL {
            for lang in LANGS {
                assert!(
                    folded(lang)[&list].len() > 5,
                    "a list is missing or almost empty: {:?}",
                    list.keys()
                );
            }
        }
    }

    #[test]
    fn sentences_end_where_they_end() {
        let of = |text: &str| -> Vec<String> {
            let said = Said::new(text, Some("en"));
            said.sentences()
                .iter()
                .map(|s| {
                    text.chars()
                        .skip(s.chars.start)
                        .take(s.chars.len())
                        .collect()
                })
                .collect()
        };
        assert_eq!(
            of("Fifty. It is 5.000 at 9 a.m. today. Right?"),
            ["Fifty.", "It is 5.000 at 9 a.m. today.", "Right?"]
        );
        assert_eq!(of("  "), Vec::<String>::new());
        assert_eq!(of("...?!"), Vec::<String>::new());
        assert_eq!(of("٥٠٪۔ ٹھیک ہے؟"), ["٥٠٪۔", "ٹھیک ہے؟"]);
    }
}
