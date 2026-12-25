//! data/words.json: the words a translation must keep, and how they are found in a text.

use std::collections::{HashMap, HashSet};
use std::sync::LazyLock;

use madad_core::key_facts::arabic_prefixes;
use madad_core::text::{Token, is_mark, tokens};
use serde_json::Value as J;

use crate::lang::{LANGS, Lang};

/// What a found word is worth.
#[derive(Clone, Copy, Debug, PartialEq, Eq, PartialOrd, Ord)]
pub(crate) enum Level {
    /// These words together mean something else.
    Other,
    /// Something near it, only for `may_say`: "postponed" is not "cancelled", and no partner of it.
    Near,
    /// A partner only where something could be lost.
    Weak,
    /// A partner that asks for none itself.
    Maybe,
    /// Asks for its partner in the other text.
    Sure,
}

/// The longest known phrase that starts at a token.
pub(crate) struct Table {
    by_first: HashMap<String, Vec<(Vec<String>, Level)>>,
    /// The words of "not": a word that holds a "not" counts here, see [`Joined`].
    denies: bool,
}

/// A "not" that is one word with what it denies; all but `two` are Arabic.
struct Joined {
    /// Around it, as in Egypt: "متبعتوش". `look` only looks like that: "مندهش".
    start: Vec<String>,
    end: String,
    /// How many letters must be left between the two.
    left: usize,
    look: HashSet<String>,
    /// In front of it, as in fast speech: "موموافق". Only with the words of the list.
    before: Vec<(String, HashSet<String>)>,
    /// Of every language: a "not" and its neighbour that were written as one word, and the two of them. "مموافق" also says "agreed".
    two: [HashMap<String, [String; 2]>; LANGS.len()],
}

impl Joined {
    fn load(d: &J, two: [HashMap<String, [String; 2]>; LANGS.len()]) -> Self {
        let folded = |v: &J| list(v).flat_map(|w| tokens(w, Lang::Ar.tag())).map(|t| t.word).collect::<HashSet<String>>();
        let owned = |v: &J| list(v).map(str::to_string).collect::<Vec<_>>();
        let around = &d["around"];
        Self {
            start: owned(&around["start"]),
            end: around["end"].as_str().expect("joined.around.end").to_string(),
            left: around["left"].as_u64().expect("joined.around.left") as usize,
            look: folded(&around["words"]),
            before: list_of(&d["before"]).flat_map(|b| owned(&b["start"]).into_iter().map(|start| (start, folded(&b["then"])))).collect(),
            two,
        }
    }

    /// What is denied: "بعتو" in "متبعتوش". `None`: no such word.
    fn inner<'a>(&self, word: &'a str) -> Option<&'a str> {
        if self.look.contains(word) {
            return None;
        }
        let around = word.strip_suffix(self.end.as_str()).and_then(|word| self.start.iter().filter_map(|start| word.strip_prefix(start.as_str())).find(|rest| rest.chars().count() >= self.left));
        around.or_else(|| self.before.iter().find_map(|(start, then)| word.strip_prefix(start.as_str()).filter(|rest| then.contains(*rest))))
    }
}

pub(crate) struct Hit {
    pub at: usize,
    pub len: usize,
    pub level: Level,
}

pub(crate) struct Group {
    pub name: &'static str,
    pub never_added: bool,
    tables: [Table; 4],
}

pub(crate) struct Words {
    pub groups: Vec<Group>,
    /// Two and two: "before" and "after", "more" and "less".
    pub opposites: Vec<[Group; 2]>,
    /// "not" in the first step: word by word.
    wide: [Table; 4],
    /// English words that tell somebody to do something when a part of the sentence begins with them.
    pub start: HashSet<String>,
    question: [HashSet<String>; 4],
    /// Words the reader folds into another word: kept apart here.
    apart: [HashSet<String>; 4],
    /// Arabic "ما" is "not" and also "what".
    pub ma: HashSet<String>,
    pub ma_own: HashSet<String>,
    what: [HashSet<String>; 4],
    joined: Joined,
}

pub(crate) static WORDS: LazyLock<Words> = LazyLock::new(Words::load);

/// A text as the tables see it.
pub(crate) struct Text {
    pub lang: Lang,
    pub toks: Vec<Token>,
    /// For each token whether its sentence is a question: by its mark, or by its first word when there is none.
    pub asks: Vec<bool>,
    /// For each token whether its sentence ends with a question mark.
    pub marked: Vec<bool>,
}

fn list_of(v: &J) -> impl Iterator<Item = &J> {
    v.as_array().into_iter().flatten()
}

fn list(v: &J) -> impl Iterator<Item = &str> {
    list_of(v).filter_map(J::as_str)
}

fn bare(word: &str) -> String {
    word.chars().filter(|c| !is_mark(*c)).collect()
}

impl Table {
    fn new(rows: Vec<(Vec<String>, Level)>, denies: bool) -> Self {
        let mut by_first: HashMap<String, Vec<(Vec<String>, Level)>> = HashMap::new();
        for (key, level) in rows {
            let Some(first) = key.first() else { continue };
            let known = by_first.entry(first.clone()).or_default();
            if !known.iter().any(|(k, _)| *k == key) {
                known.push((key, level));
            }
        }
        for rows in by_first.values_mut() {
            rows.sort_by_key(|(key, _)| std::cmp::Reverse(key.len()));
        }
        Self { by_first, denies }
    }

    fn at(&self, toks: &[Token], i: usize, word: &str) -> Option<(usize, Level)> {
        self.by_first.get(word)?.iter().find_map(|(key, level)| {
            let fits = key.len() <= toks.len() - i && key[1..].iter().zip(&toks[i + 1..]).all(|(k, t)| *k == t.word);
            fits.then_some((key.len(), *level))
        })
    }

    /// Every phrase of the table in the text, from left to right.
    pub fn hits(&self, toks: &[Token], lang: Lang) -> Vec<Hit> {
        let (mut out, mut i) = (Vec::new(), 0);
        while i < toks.len() {
            let word = &toks[i].word;
            let found = self.at(toks, i, word).or_else(|| if lang == Lang::Ar { self.arabic(toks, i, word) } else { None }).or_else(|| self.of_two(toks, i, lang));
            match found {
                Some((len, level)) => {
                    out.push(Hit { at: i, len, level });
                    i += len;
                }
                None => i += 1,
            }
        }
        out
    }

    /// One of the two words that were written as one. The "not" itself stands as a whole in its own table.
    fn of_two(&self, toks: &[Token], i: usize, lang: Lang) -> Option<(usize, Level)> {
        let (word, two) = (toks[i].word.as_str(), &WORDS.joined.two[lang as usize]);
        let after_and = || arabic_prefixes(word).iter().filter(|(prefix, _)| matches!(*prefix, "و" | "ف")).find_map(|(_, rest)| two.get(rest.as_str()));
        let [first, then] = two.get(word).or_else(|| if lang == Lang::Ar { after_and() } else { None })?;
        // A longer phrase would need the word after `first`, and that is `then`.
        self.at(toks, i, first).filter(|(len, _)| *len == 1).or_else(|| self.at(toks, i, then))
    }

    /// The word without what is written together with it: "و", "ال", and a "not".
    fn arabic(&self, toks: &[Token], i: usize, word: &str) -> Option<(usize, Level)> {
        let rests = arabic_prefixes(word);
        let joined = &WORDS.joined;
        let and = |prefix: &str| matches!(prefix, "و" | "ف");
        let inner = joined.inner(word).or_else(|| rests.iter().filter(|(prefix, _)| and(prefix)).find_map(|(_, rest)| joined.inner(rest)));
        let known = |word: &str| self.by_first.contains_key(word);
        if self.denies && inner.is_some() && !known(word) && !rests.iter().any(|(_, rest)| known(rest)) {
            return Some((1, Level::Sure));
        }
        rests.iter().find_map(|(_, rest)| self.at(toks, i, rest)).or_else(|| self.at(toks, i, inner?))
    }
}

impl Group {
    pub fn hits(&self, text: &Text) -> Vec<Hit> {
        self.tables[text.lang as usize].hits(&text.toks, text.lang)
    }
}

/// The lists of `group` that a text of `lang` can hold: its own, and in Arabic and Urdu letters also the English words
/// people mix in, in Urdu also Roman Urdu.
fn lists(group: &J, lang: Lang) -> Vec<(&J, bool)> {
    let more: &[Lang] = match lang {
        Lang::Ar => &[Lang::En],
        Lang::Ur => &[Lang::En, Lang::UrLatn],
        _ => &[],
    };
    let mut out = vec![(&group[lang.tag()], false)];
    out.extend(more.iter().map(|other| (&group[other.tag()], true)));
    out
}

/// Every word of `first` with every word of `then`, and whether the two stand beside each other or are written as one word.
fn together(groups: &J) -> impl Iterator<Item = (&str, &str, bool)> {
    list_of(groups).flat_map(|group| list(&group["first"]).flat_map(move |first| list(&group["then"]).map(move |then| (first, then, group["apart"] == true))))
}

impl Words {
    fn load() -> Self {
        let d: J = serde_json::from_str(include_str!("../data/words.json")).expect("data/words.json");
        let apart = LANGS.map(|lang| list(&d["apart"][lang.tag()]).map(bare).collect::<HashSet<_>>());
        let keys = |words: &J, lang: Lang| -> Vec<Vec<String>> {
            list(words).map(|w| read(w, lang, &apart[lang as usize]).into_iter().map(|t| t.word).collect()).collect()
        };
        let table = |group: &J, lang: Lang, levels: &[(&str, Level)], single: bool, denies: bool| {
            let mut rows: Vec<(Vec<String>, Level)> = Vec::new();
            for (words, mixed) in lists(group, lang) {
                for (name, level) in levels {
                    for key in keys(&words[*name], lang) {
                        let latin = key.first().is_some_and(|w| w.is_ascii());
                        // Word by word, but "ما هو جاهز" (it is not ready) as a whole, because "ما هو" alone is "what is".
                        let longer = || rows.iter().any(|(other, level)| *level == Level::Other && key.len() > 2 && key[..2] == other[..]);
                        if (!mixed || latin) && (!single || *level == Level::Other || key.len() == 1 || longer()) {
                            rows.push((key, *level));
                        }
                    }
                }
            }
            if denies {
                let as_written = |(first, then, apart): (&str, &str, bool)| J::from(format!("{first}{}{then}", if apart { " " } else { "" }));
                rows.extend(keys(&together(&d["joined"]["together"][lang.tag()]).map(as_written).collect(), lang).into_iter().map(|key| (key, Level::Sure)));
            }
            Table::new(rows, denies)
        };
        let all = [("other", Level::Other), ("sure", Level::Sure), ("maybe", Level::Maybe), ("weak", Level::Weak), ("near", Level::Near)];
        let group = |name: &str, g: &J| Group {
            name: name.to_string().leak(),
            never_added: g["rule"].as_str().is_some_and(|rule| rule.contains("never added")),
            tables: LANGS.map(|lang| table(g, lang, &all, false, name == "not")),
        };
        let two = LANGS.map(|lang| {
            let word = |text: &str| read(text, lang, &apart[lang as usize]).into_iter().next().map(|token| token.word);
            let as_one = together(&d["joined"]["together"][lang.tag()]).filter(|(_, _, apart)| !apart);
            as_one.filter_map(|(first, then, _)| Some((word(&format!("{first}{then}"))?, [word(first)?, word(then)?]))).collect()
        });
        let one = |v: &J, lang: Lang| keys(v, lang).into_iter().flatten().collect::<HashSet<String>>();
        let groups = d["groups"].as_object().expect("groups");
        let opposites = d["opposites"].as_array().expect("opposites");
        let wide = [("other", Level::Other), ("skip", Level::Other), ("alone", Level::Other), ("sure", Level::Sure), ("wide", Level::Sure)];
        Self {
            groups: groups.iter().map(|(name, g)| group(name, g)).collect(),
            opposites: opposites
                .iter()
                .map(|p| {
                    let mut two = p.as_object().expect("a pair").iter().filter(|(name, _)| *name != "about").map(|(name, g)| group(name, g));
                    [two.next().expect("the first"), two.next().expect("the second")]
                })
                .collect(),
            wide: LANGS.map(|lang| table(&d["groups"]["not"], lang, &wide, true, true)),
            start: one(&d["groups"]["order"]["en"]["start"], Lang::En),
            question: LANGS.map(|lang| one(&d["question"][lang.tag()], lang)),
            ma: one(&d["what"]["ma"], Lang::Ar),
            ma_own: one(&d["what"]["own"], Lang::Ar),
            what: LANGS.map(|lang| one(&d["what"][lang.tag()], lang)),
            joined: Joined::load(&d["joined"], two),
            apart,
        }
    }

    pub fn read(&self, text: &str, lang: Lang) -> Text {
        let toks = read(text, lang, &self.apart[lang as usize]);
        let (asks, marked) = self.asks(text, lang, &toks);
        Text { lang, toks, asks, marked }
    }

    /// [`Text::asks`] and [`Text::marked`].
    fn asks(&self, text: &str, lang: Lang, toks: &[Token]) -> (Vec<bool>, Vec<bool>) {
        let chars: Vec<char> = text.chars().collect();
        let ends = |c: char| matches!(c, '.' | '!' | '?' | '؟' | '۔' | '\n');
        let (mut out, mut marked, mut i, mut at) = (Vec::with_capacity(toks.len()), Vec::with_capacity(toks.len()), 0, 0);
        while i < toks.len() {
            // the end of this sentence: a mark with a space or nothing behind it
            let end = loop {
                match chars.get(at) {
                    None => break at,
                    Some(c) if ends(*c) => {
                        let first = at;
                        while chars.get(at).is_some_and(|c| ends(*c)) {
                            at += 1;
                        }
                        if chars.get(at).is_none_or(|c| c.is_whitespace()) {
                            break first;
                        }
                    }
                    Some(_) => at += 1,
                }
            };
            let count = toks[i..].iter().take_while(|t| t.start < end).count();
            if count == 0 && at >= chars.len() {
                out.resize(toks.len(), false);
                marked.resize(toks.len(), false);
                break;
            }
            let first = toks.get(i).map(|t| &t.word);
            // "do not" and "will do" are no questions
            let next = if count > 1 { toks[i + 1].word.as_str() } else { "" };
            let mark = matches!(chars.get(end), Some('?' | '؟'));
            let by_word = |w: &String| count > 0 && self.question[lang as usize].contains(w) && next != "not" && (w.as_str(), next) != ("will", "do");
            out.extend(std::iter::repeat_n(mark || first.is_some_and(by_word), count));
            marked.extend(std::iter::repeat_n(mark, count));
            i += count;
        }
        (out, marked)
    }

    /// How many of the words "ما" in the Arabic text are a "what", told by the other text.
    pub fn whats(&self, arabic: &Text, other: &Text) -> usize {
        let there = other.toks.iter().filter(|t| self.what[other.lang as usize].contains(&t.word)).count();
        let own = arabic.toks.iter().filter(|t| self.ma_own.contains(&t.word)).count();
        there.saturating_sub(own)
    }

    /// Every "not" of a text for the first step, without question tags and without the "ما" that is a "what". "No, no"
    /// is one.
    pub fn noes(&self, text: &Text, other: &Text) -> usize {
        let mut toks = text.toks.clone();
        if text.lang == Lang::Ar {
            self.take_out(&mut toks, self.whats(text, other));
        }
        let hits = self.wide[text.lang as usize].hits(&toks, text.lang);
        let again = |at: usize| at > 0 && toks[at - 1].word == toks[at].word;
        hits.iter().filter(|h| h.level == Level::Sure && !again(h.at) && !(text.lang == Lang::En && is_tag(&toks, h.at))).count()
    }

    /// Whether a text alone has any word that can be a "not". Every "ما" counts: nothing tells that it is a "what".
    pub fn may_deny(&self, text: &Text) -> bool {
        self.wide[text.lang as usize].hits(&text.toks, text.lang).iter().any(|hit| hit.level == Level::Sure)
    }

    /// Takes the last `count` words "ما" out: the "not" of the Gulf stands in front of the verb, so in front of a "what".
    /// The "ما" of "ما هو جاهز" (it is not ready) stays.
    pub fn take_out(&self, toks: &mut [Token], count: usize) {
        if count == 0 {
            return;
        }
        let not = self.groups.iter().find(|group| group.name == "not").expect("the words of not");
        let hits = not.tables[Lang::Ar as usize].hits(toks, Lang::Ar);
        let stays: HashSet<usize> = hits.iter().filter(|hit| hit.len > 1 && hit.level == Level::Sure).map(|hit| hit.at).collect();
        for (_, t) in toks.iter_mut().enumerate().rev().filter(|(i, t)| self.ma.contains(&t.word) && !stays.contains(i)).take(count) {
            t.word = "=what".to_string();
        }
    }
}

/// The tokens that have letters or digits. A word of `apart` gets a form of its own.
fn read(text: &str, lang: Lang, apart: &HashSet<String>) -> Vec<Token> {
    let mut toks = tokens(text, lang.tag());
    toks.retain(|t| !t.word.is_empty());
    if !apart.is_empty() {
        for t in &mut toks {
            let bare = bare(&t.text);
            if apart.contains(&bare) {
                t.word = format!("={bare}");
            }
        }
    }
    toks
}

/// "..., isn't it?" at the end of a sentence says nothing about a "not".
fn is_tag(toks: &[Token], i: usize) -> bool {
    const PEOPLE: [&str; 8] = ["i", "you", "he", "she", "it", "we", "they", "there"];
    let word = &toks[i].word;
    let short_not = word.ends_with("n't") || word.ends_with("n’t") || word.ends_with("nt");
    let ends = match toks.get(i + 2) {
        Some(next) => next.gap.contains(['.', '?', '!']),
        None => true,
    };
    i > 1 && short_not && toks.get(i + 1).is_some_and(|t| PEOPLE.contains(&t.word.as_str())) && ends && toks[i].gap.contains(',')
}
