//! data/words.json: the words a translation must keep, and how they are found in a text.

use std::collections::{HashMap, HashSet};
use std::sync::LazyLock;

use madad_core::key_facts::{arabic_prefixes, said_numbers};
use madad_core::text::{Token, is_mark, tokens};
use serde_json::Value as J;

use crate::deeds::Deeds;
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
    /// The same, and enough for the first step too.
    Likely,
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

/// The "no" of an answer, and what stands around it.
struct Answer {
    no: HashSet<Vec<String>>,
    beside: HashSet<Vec<String>>,
    /// Without a pause between them: a word that answers, and one that a sentence begins with.
    fast: HashSet<String>,
    then: HashSet<String>,
    /// The words of the longest phrase of the two lists.
    longest: usize,
}

/// Whether a word is the "no" of an answer: "No, we can't pay that."
#[derive(Clone, Copy, PartialEq, Eq)]
pub(crate) enum Answers {
    Not,
    /// Nothing comes behind it that is a sentence of its own: "No." and "No, thanks."
    Alone,
    /// It is about something that was asked, and what is said comes behind it.
    Before,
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
    /// "If" and "because".
    pub reason: [Group; 2],
    /// "not" in the first step: word by word.
    wide: [Table; 4],
    /// English words that tell somebody to do something when a part of the sentence begins with them.
    pub start: HashSet<String>,
    question: [HashSet<String>; 4],
    /// Words the reader folds into another word: kept apart here.
    apart: [HashSet<String>; 4],
    ma: Ma,
    /// A yes of its own at the beginning of an answer: "Sure, let me look".
    first: [Table; 4],
    /// For the first step only: "works for us", "we'll confirm it" binds as "we agree" does.
    pub suits: [Table; 4],
    /// "بس" is "only" and "but": one of the two must be in the answer.
    pub just: [Table; 4],
    /// The same and the English "just", beside a number.
    so_many: [Table; 4],
    pub or_but: [Table; 4],
    /// What is dear when nobody said it: money, a signature. With the parts of words that are enough in the line.
    dear: Vec<(Group, [HashSet<String>; 4])>,
    joined: Joined,
    tied: [Option<Tied>; 4],
    answer: [Answer; 4],
    pub deeds: Deeds,
}

/// A "not" that only says "only" or "until" together with another word.
struct Tied {
    /// The group that the other text must have.
    means: String,
    with: Table,
    /// The other word stands behind the "not".
    is_behind: bool,
}

/// Arabic "ما" is "not" and also "what".
struct Ma {
    words: HashSet<String>,
    /// Those that can say "it is not" with a "هو" behind them: "مما هو" is "than it is".
    before_he: HashSet<String>,
    /// "ما هو" in two words, and in one.
    he: HashSet<String>,
    in_one: HashSet<String>,
    /// "هذا ما هو المبلغ" is "this is not the amount".
    this: HashSet<String>,
    /// What "ما هو" asks for when it stands in front of it.
    asked: HashSet<String>,
    /// Words for "what", "all", "how" in every language: a kind that stands in both texts says nothing about a "ما".
    kinds: Vec<[HashSet<String>; 4]>,
}

impl Ma {
    fn load(d: &J, one: impl Fn(&J, Lang) -> HashSet<String>) -> Self {
        let words = |name: &str| one(&d[name], Lang::Ar);
        let kinds = list_of(&d["kinds"]).map(|kind| LANGS.map(|lang| one(&kind[lang.tag()], lang))).collect();
        Self { words: words("ma"), before_he: words("before_he"), he: words("he"), in_one: words("in_one"), this: words("this"), asked: words("asked"), kinds }
    }

    fn is_behind_this(&self, toks: &[Token], i: usize) -> bool {
        i > 0 && self.this.contains(&toks[i - 1].word) && !is_pause(&toks[i].gap, false)
    }

    /// How many words "ما هو" or "ماهي" are here.
    fn len(&self, toks: &[Token], i: usize) -> Option<usize> {
        if self.in_one.contains(&toks[i].word) {
            return Some(1);
        }
        (self.before_he.contains(&toks[i].word) && toks.get(i + 1).is_some_and(|t| self.he.contains(&t.word))).then_some(2)
    }

    /// "ما هو" in front of another word: with a word that says how something is it is "it is not ...", in front of "the
    /// price" or "سعركم" it is "what is ...". `None`: nothing stands behind it, or it is something else.
    fn he(&self, toks: &[Token], i: usize) -> Option<(usize, Level)> {
        let len = self.len(toks, i)?;
        let next = toks.get(i + len).filter(|t| !t.gap.contains(|c: char| !c.is_whitespace()))?;
        if self.is_behind_this(toks, i) {
            return Some((len, Level::Sure));
        }
        let whose = || ["كم", "ك", "ها", "ه", "هم", "نا", "ي"].iter().filter_map(|end| next.word.strip_suffix(*end)).any(|word| self.asked.contains(word));
        let asks = next.word.starts_with("ال") || self.asked.contains(&next.word) || whose();
        Some(if asks { (len, Level::Other) } else { (len + 1, Level::Sure) })
    }
}

/// The "zero" of a number that is said digit by digit is no "no": "five five zero zero", "zero point five", "one triple zero".
fn zeros_of_numbers(toks: &mut [Token]) {
    const BESIDE: [&str; 5] = ["zero", "oh", "point", "double", "triple"];
    let words: Vec<String> = toks.iter().map(|t| t.text.to_lowercase()).collect();
    let is_number = |word: &String| BESIDE.contains(&word.as_str()) || !said_numbers(word, Some("en")).is_empty();
    let beside = |k: Option<usize>| k.and_then(|k| words.get(k)).is_some_and(is_number);
    for k in (0..words.len()).filter(|k| words[*k] == "zero") {
        if beside(k.checked_sub(1)) || beside(Some(k + 1)) {
            toks[k].word = "=zero".to_string();
        }
    }
}

/// "As Hassan agrees, we start" gives a reason. "As you like" and "as soon as" do not, and behind other words an "as" says too many things.
fn as_of_a_reason(toks: &mut [Token]) {
    const NO_REASON: [&str; 13] = ["you", "soon", "long", "far", "much", "many", "well", "per", "for", "of", "if", "though", "always"];
    for k in 0..toks.len().saturating_sub(1) {
        let begins = k == 0 || is_pause(&toks[k].gap, false);
        if begins && toks[k].text.eq_ignore_ascii_case("as") && !NO_REASON.contains(&toks[k + 1].text.to_lowercase().as_str()) {
            toks[k].word = "because".to_string();
        }
    }
}

/// The lists of `deeds.waits` in data/words.json.
const WAITS: [(&str, Level); 6] =
    [("other", Level::Other), ("wish", Level::Sure), ("will", Level::Likely), ("if", Level::Maybe), ("that", Level::Weak), ("behind", Level::Near)];

/// A "ما" that is a "what".
const WHAT: &str = "=what";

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
            let he = |i: usize| if self.denies && lang == Lang::Ar { WORDS.ma.he(toks, i) } else { None };
            let found = he(i).or_else(|| self.at(toks, i, word)).or_else(|| if lang == Lang::Ar { self.arabic(toks, i, word) } else { None }).or_else(|| self.of_two(toks, i, lang));
            match found {
                // "هو ما" (it is what) ends where "ما هو راضي" (he is not happy) begins
                Some((len, Level::Other)) if len > 1 && he(i + len - 1).is_some_and(|(_, level)| level == Level::Sure) => i += len - 1,
                Some((len, level)) => {
                    out.push(Hit { at: i, len, level });
                    i += len;
                }
                None => i += 1,
            }
        }
        out
    }

    /// One of the two words that were written as one, also behind an "and". The "not" itself stands as a whole in its own table.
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
                        if (!mixed || latin) && (!single || *level == Level::Other || *name == "wide" || key.len() == 1) {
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
        let all = [("other", Level::Other), ("sure", Level::Sure), ("likely", Level::Likely), ("maybe", Level::Maybe), ("weak", Level::Weak), ("near", Level::Near)];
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
            reason: ["if", "because"].map(|name| group(name, &d["reason"][name])),
            wide: LANGS.map(|lang| table(&d["groups"]["not"], lang, &wide, true, true)),
            start: one(&d["groups"]["order"]["en"]["start"], Lang::En),
            question: LANGS.map(|lang| one(&d["question"][lang.tag()], lang)),
            first: LANGS.map(|lang| table(&d["groups"]["yes"], lang, &[("first", Level::Sure), ("first_okay", Level::Maybe)], false, false)),
            suits: LANGS.map(|lang| table(&d["groups"]["agreed"], lang, &[("suits", Level::Sure)], false, false)),
            just: LANGS.map(|lang| table(&d["groups"]["only"], lang, &[("just", Level::Sure)], false, false)),
            so_many: LANGS.map(|lang| table(&d["groups"]["only"], lang, &[("just", Level::Sure), ("so_many", Level::Sure)], false, false)),
            or_but: LANGS.map(|lang| table(&d["groups"]["only"], lang, &[("or_but", Level::Sure)], false, false)),
            dear: ["money", "contract"]
                .map(|name| (group(name, &d["dear"][name]), LANGS.map(|lang| one(&d["dear"][name][lang.tag()]["part"], lang))))
                .into(),
            ma: Ma::load(&d["what"], one),
            joined: Joined::load(&d["joined"], two),
            tied: LANGS.map(|lang| {
                let of = &d["tied"][lang.tag()];
                let with = table(&d["tied"], lang, &[("other", Level::Other), ("behind", Level::Sure), ("front", Level::Sure)], false, false);
                Some(Tied { means: of["means"].as_str()?.to_string(), with, is_behind: of["behind"].is_array() })
            }),
            deeds: Deeds::load(&d["deeds"], keys, |waits, lang| table(waits, lang, &WAITS, false, false)),
            answer: LANGS.map(|lang| {
                let of = |name: &str| lists(&d["answer"][name], lang).into_iter().flat_map(|(words, _)| keys(words, lang)).collect::<Vec<_>>();
                let (no, beside) = (of("no"), of("beside"));
                let longest = no.iter().chain(&beside).map(Vec::len).max().unwrap_or(0);
                let words = |name: &str| of(name).into_iter().flatten().collect();
                Answer { no: no.into_iter().collect(), beside: beside.into_iter().collect(), fast: words("fast"), then: words("then"), longest }
            }),
            apart,
        }
    }

    pub fn read(&self, text: &str, lang: Lang) -> Text {
        let mut toks = read(text, lang, &self.apart[lang as usize]);
        let (asks, marked) = self.asks(text, lang, &toks);
        if lang == Lang::Ar {
            self.what_is(&mut toks, &marked);
        }
        if lang == Lang::En {
            zeros_of_numbers(&mut toks);
            as_of_a_reason(&mut toks);
        }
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

    /// For each token whether it is the "no" of an answer. That one stands between two pauses, alone or with a "thanks" or a
    /// "sir" beside it. Behind other words it is a "not" like every other: "یہ ممکن نہیں، ..." (this is not possible, ...).
    pub fn answers(&self, text: &Text) -> Vec<Answers> {
        let (toks, lists) = (&text.toks, &self.answer[text.lang as usize]);
        let mut out = vec![Answers::Not; toks.len()];
        let mut waiting: Vec<usize> = Vec::new();
        let mut i = 0;
        while i < toks.len() {
            // the phrases at the beginning of this part of the text, up to the first word that is in no list
            let (mut noes, mut fast, mut at, mut is_over) = (Vec::new(), Vec::new(), i, false);
            while at < toks.len() && !is_over {
                let most = lists.longest.min(toks.len() - at);
                let inside = (1..most).find(|n| is_pause(&toks[at + n].gap, false)).unwrap_or(most);
                let known = (1..=inside).rev().find_map(|len| {
                    let words: Vec<String> = toks[at..at + len].iter().map(|t| t.word.clone()).collect();
                    if lists.no.contains(&words) { Some((len, true)) } else { lists.beside.contains(&words).then_some((len, false)) }
                });
                let Some((len, is_no)) = known else { break };
                if is_no {
                    noes.extend(at..at + len);
                    // "No way we can pay" is no "No, we can pay".
                    fast.extend((len == 1 && lists.fast.contains(&toks[at].word)).then_some(at));
                }
                at += len;
                is_over = toks.get(at).is_none_or(|next| is_pause(&next.gap, !noes.is_empty()));
            }
            if is_over {
                // nothing else stands in it
                waiting.extend(noes);
                i = at;
                continue;
            }
            // here a sentence is said, and it is what every "no" before it answers with
            let begins = lists.then.contains(short(&toks[at].word));
            for no in waiting.drain(..).chain(fast.into_iter().filter(|_| begins)) {
                out[no] = Answers::Before;
            }
            i = (at + 1..toks.len()).find(|n| is_pause(&toks[*n].gap, false)).unwrap_or(toks.len());
        }
        for no in waiting {
            out[no] = Answers::Alone;
        }
        out
    }

    /// How many of the words "ما" in the Arabic text are a "what": the other text has more words for "what" or "all" than
    /// this one has of the same kind.
    pub fn whats(&self, arabic: &Text, other: &Text) -> usize {
        let count = |text: &Text, kind: &[HashSet<String>; 4]| {
            let words = &kind[text.lang as usize];
            let joined = |t: &Token| text.lang == Lang::Ar && arabic_prefixes(&t.word).iter().any(|(_, rest)| words.contains(rest));
            text.toks.iter().filter(|t| words.contains(&t.word) || joined(t)).count()
        };
        let more: usize = self.ma.kinds.iter().map(|kind| count(other, kind).saturating_sub(count(arabic, kind))).sum();
        more.saturating_sub(arabic.toks.iter().filter(|t| t.word == WHAT).count())
    }

    /// "ما هي أوقات الدوام؟" is a "what", whatever stands behind it: at the beginning of a question, or before "the ... of
    /// the ...". "ما هو جاهز؟" and "العقد ما هو جاهز؟" stay a "not".
    fn what_is(&self, toks: &mut [Token], marked: &[bool]) {
        let has_the = |t: Option<&Token>| t.is_some_and(|t| t.word.starts_with("ال"));
        for i in (0..toks.len()).filter(|i| marked[*i]) {
            let Some(len) = self.ma.len(toks, i).filter(|_| !self.is_not(toks, i)) else { continue };
            let is_first = i == 0 || toks[i].gap.contains(|c: char| !c.is_whitespace());
            if is_first || has_the(toks.get(i + len + 1)) {
                toks[i].word = WHAT.to_string();
            }
        }
    }

    /// "ما هو جاهز": a phrase of the table that says "it is not ready".
    fn is_not(&self, toks: &[Token], i: usize) -> bool {
        let not = self.groups.iter().find(|group| group.name == "not").expect("the words of not");
        not.tables[Lang::Ar as usize].at(toks, i, &toks[i].word).is_some_and(|(len, level)| len > 1 && level == Level::Sure)
    }

    /// Whether a text has a word of this list, and (`told`) not only in a question.
    pub fn holds(&self, lists: &[Table; 4], text: &Text, told: bool) -> bool {
        lists[text.lang as usize].hits(&text.toks, text.lang).iter().any(|hit| !told || !text.asks[hit.at])
    }

    /// "بس ست غرف" is "only six rooms", and so is "ست غرف بس": right in front of a number (an "about" may stand between), or behind it at
    /// the end of what is said, and with no pause before it, the word is hardly a "but". "Just two minutes" is only a way to say "wait",
    /// "just two days ago" is a time, and "پانچ بجے کی بس" is a bus.
    pub fn has_just_so_many(&self, text: &Text) -> bool {
        const ABOUT: [&str; 12] = ["about", "around", "حوالي", "تقريبا", "تقريبًا", "نحو", "تقریباً", "تقریبا", "لگ", "بھگ", "قریب", "taqreeban"];
        const WAIT: [&str; 20] = [
            "second", "seconds", "minute", "minutes", "moment", "moments", "ثانية", "ثواني", "ثانيتين", "دقيقة", "دقايق", "دقائق", "دقيقتين", "لحظة",
            "سیکنڈ", "منٹ", "لمحے", "لمحہ", "lamha", "min",
        ];
        /// Nobody waits longer than so many of them.
        const LONGEST: f64 = 10.0;
        /// So many words may stand between the number and the "only" behind it: "خمسة آلاف ريال بس".
        const BEHIND: usize = 4;
        let toks = &text.toks;
        let numbers = |k: usize| said_numbers(&toks[k].text, Some(text.lang.tag()));
        let number = |k: usize| !numbers(k).is_empty();
        let joined = |k: usize| k < toks.len() && !is_pause(&toks[k].gap, false);
        let near = |k: usize, words: &[&str]| (k..toks.len().min(k + 3)).take_while(|n| *n == k || joined(*n)).any(|n| words.contains(&toks[n].text.to_lowercase().as_str()));
        let waits = |k: usize| near(k, &["ago"]) || (near(k, &WAIT) && numbers(k).iter().all(|number| *number <= LONGEST));
        // "بس ثلاثة ما وقعوا" is "but three did not sign". The English "just" is no "but".
        let is_only = |at: usize| text.lang == Lang::En || (at > 0 && joined(at));
        let is_bus = |at: usize| text.lang == Lang::Ur && ["کی", "والی", "کوئی", "ایک"].contains(&toks[at - 1].text.as_str());
        self.so_many[text.lang as usize].hits(toks, text.lang).iter().filter(|hit| is_only(hit.at)).any(|hit| {
            let (mut next, ends) = (hit.at + hit.len, !joined(hit.at + hit.len));
            while joined(next) && ABOUT.contains(&toks[next].text.to_lowercase().as_str()) {
                next += 1;
            }
            let before = || (hit.at.saturating_sub(BEHIND)..hit.at).rev().take_while(|k| *k + 1 == hit.at || joined(*k + 1)).find(|k| number(*k));
            (joined(next) && number(next) && !waits(next)) || (ends && hit.at > 0 && joined(hit.at) && !is_bus(hit.at) && before().is_some_and(|k| !waits(k)))
        })
    }

    /// Whether a text has a yes between two marks, or at one of its ends: "Sure, let me look at it", "God willing, sure".
    /// An "okay" there is worth less.
    pub fn yes_of_its_own(&self, text: &Text) -> Option<Level> {
        let first = self.first[text.lang as usize].hits(&text.toks, text.lang);
        let yes = self.groups.iter().find(|group| group.name == "yes").expect("the words of yes").hits(text);
        let mark = |at: usize| text.toks.get(at).is_none_or(|t| t.gap.contains(|c: char| !c.is_whitespace() && !c.is_alphanumeric()));
        // "..., right?" asks for a yes
        let begins = |at: usize| at == 0 || (mark(at) && !text.asks[at]) || yes.iter().any(|hit| hit.at + hit.len == at && hit.at == 0);
        first.iter().filter(|hit| begins(hit.at) && mark(hit.at + hit.len)).map(|hit| hit.level).max()
    }

    /// Money or a signature that only the answer speaks of. In the line a part of a word is enough: "أسعاركم", "هيدفع", "$5".
    pub fn dear(&self, said: &Text, shown: &Text) -> Option<&'static str> {
        let has = |(group, parts): &(Group, [HashSet<String>; 4])| {
            let hits = group.hits(said);
            // "حول" is "about", and "taxi" is no "tax".
            let is_other = |k: usize| hits.iter().any(|hit| hit.level == Level::Other && (hit.at..hit.at + hit.len).contains(&k));
            let part = |t: &Token| parts[said.lang as usize].iter().any(|part| has_part(&t.word, part, said.lang));
            hits.iter().any(|hit| hit.level > Level::Other)
                || said.toks.iter().enumerate().any(|(k, t)| (!is_other(k) && part(t)) || (group.name == "money" && speaks_of_money(t)))
        };
        let new = |group: &Group| group.hits(shown).iter().any(|hit| hit.level == Level::Sure);
        self.dear.iter().find(|dear| new(&dear.0) && !has(dear)).map(|(group, _)| group.name)
    }

    /// Each "not" that says something else together with another word: "ما نبدأ إلا بعد الدفعة" is "we only start after the payment", and
    /// "جب تک ادائیگی نہیں ہوتی" is "until the payment is made".
    fn tied_nots(&self, toks: &[Token], lang: Lang) -> Vec<std::ops::Range<usize>> {
        /// So many words may stand between the two.
        const BETWEEN: usize = 8;
        let Some(tied) = &self.tied[lang as usize] else { return Vec::new() };
        let with: Vec<Hit> = tied.with.hits(toks, lang).into_iter().filter(|hit| hit.level == Level::Sure).collect();
        if with.is_empty() {
            return Vec::new();
        }
        let nots: Vec<_> = self.wide[lang as usize].hits(toks, lang).into_iter().filter(|hit| hit.level == Level::Sure).map(|hit| hit.at..hit.at + hit.len).collect();
        let nearest = |word: Hit| {
            let away = |not: &std::ops::Range<usize>| match tied.is_behind {
                true => fluent(toks, not.end, word.at),
                false => fluent(toks, word.at + word.len, not.start),
            };
            nots.iter().filter_map(|not| Some((away(not).filter(|words| *words <= BETWEEN)?, not.clone()))).min_by_key(|(words, _)| *words)
        };
        with.into_iter().filter_map(|word| Some(nearest(word)?.1)).collect()
    }

    /// Where the other text says it in the other way, the "not" of [`Self::tied_nots`] is taken out of these words.
    pub fn take_out_tied(&self, toks: &mut [Token], lang: Lang, other: &Text) {
        let Some(tied) = &self.tied[lang as usize] else { return };
        let means = self.groups.iter().find(|group| group.name == tied.means).expect("a group of data/words.json");
        let says = means.hits(other).iter().map(|hit| hit.level).max();
        // "We have just one car" is what "ما عندنا إلا سيارة" says. "We don't start until then" keeps its "not", and so does the line.
        if says == Some(Level::Sure) || (tied.is_behind && says >= Some(Level::Maybe) && self.noes(other) == 0) {
            self.tied_nots(toks, lang).into_iter().flatten().for_each(|k| toks[k].word = "=tied".to_string());
        }
    }

    /// "ما ندفع إلا النص" is "we only pay half", and no "we don't pay half".
    pub fn has_not_but(&self, text: &Text) -> bool {
        text.lang == Lang::Ar && !self.tied_nots(&text.toks, text.lang).is_empty()
    }

    /// The "not" of a limit denies nothing: "not more than 5,000" is "5,000 at most", and so is "we won't pay more than 5,000". Where
    /// both texts have the same limits, it is taken out of these words. In every other text it stays a "not".
    pub fn take_out_limits(&self, toks: &mut [Token], lang: Lang, other: &[Token], other_lang: Lang) {
        for (limit, compared) in [("most", "more"), ("least", "less")] {
            let own = self.limits(limit, compared, toks, lang);
            if !own.is_empty() && own.len() == self.limits(limit, compared, other, other_lang).len() {
                own.into_iter().flatten().for_each(|k| toks[k].word = "=limit".to_string());
            }
        }
    }

    /// Each "at most" of a text ("at least" too): the words of its phrase, or those of the "not" that makes one of a "more than".
    fn limits(&self, limit: &str, compared: &str, toks: &[Token], lang: Lang) -> Vec<std::ops::Range<usize>> {
        /// So many words may stand between the two: "we won't pay them more than".
        const BETWEEN: usize = 4;
        let sure = |name: &str| {
            let group = self.opposites.iter().flatten().find(|group| group.name == name).expect("a side of a pair");
            group.tables[lang as usize].hits(toks, lang).into_iter().filter(|hit| hit.level == Level::Sure).map(|hit| hit.at..hit.at + hit.len)
        };
        let mut out: Vec<_> = sure(limit).collect();
        let more: Vec<_> = sure(compared).filter(|more| !out.iter().any(|known| known.start < more.end && more.start < known.end)).collect();
        if more.is_empty() {
            return out;
        }
        let mut nots: Vec<_> = self.wide[lang as usize].hits(toks, lang).into_iter().filter(|hit| hit.level == Level::Sure).map(|hit| hit.at..hit.at + hit.len).collect();
        for more in more {
            let away = |not: &std::ops::Range<usize>| match not.start < more.start {
                true => fluent(toks, not.end, more.start),
                // In Urdu the "not" stands behind it.
                false => matches!(lang, Lang::Ur | Lang::UrLatn).then(|| fluent(toks, more.end, not.start)).flatten(),
            };
            let nearest = (0..nots.len()).filter_map(|k| Some((away(&nots[k]).filter(|words| *words <= BETWEEN)?, k))).min();
            out.extend(nearest.map(|(_, k)| nots.remove(k)));
        }
        out
    }

    /// Whether the answer says "more", "less", "before" or another word that has an opposite, and the line does not.
    pub fn compares_anew(&self, said: &Text, shown: &Text) -> bool {
        self.opposites.iter().flatten().any(|side| !side.hits(shown).is_empty() && side.hits(said).is_empty())
    }

    /// Every "not" of a text for the first step, without question tags. "No, no" is one.
    pub fn noes(&self, text: &Text) -> usize {
        let toks = &text.toks;
        let hits = self.wide[text.lang as usize].hits(toks, text.lang);
        let again = |at: usize| at > 0 && toks[at - 1].word == toks[at].word;
        hits.iter().filter(|h| h.level == Level::Sure && !again(h.at) && !(text.lang == Lang::En && is_tag(toks, h.at))).count()
    }

    /// Whether a text alone has any word that can be a "not". Every "ما" counts: nothing tells that it is a "what".
    pub fn may_deny(&self, text: &Text) -> bool {
        self.wide[text.lang as usize].hits(&text.toks, text.lang).iter().any(|hit| hit.level == Level::Sure)
    }

    /// Takes the last `count` words "ما" out: the "not" of the Gulf stands in front of the verb, so in front of a "what".
    /// The "ما" of "ما هو جاهز" (it is not ready) stays; that of any other "ما هو" goes last.
    pub fn take_out(&self, toks: &mut [Token], count: usize) {
        if count == 0 {
            return;
        }
        let ma: Vec<usize> = (0..toks.len()).rev().filter(|i| self.ma.words.contains(&toks[*i].word) && !self.is_not(toks, *i) && !self.ma.is_behind_this(toks, *i)).collect();
        let (is_not, other): (Vec<usize>, Vec<usize>) = ma.into_iter().partition(|i| self.ma.he(toks, *i).is_some_and(|(_, level)| level == Level::Sure));
        for i in other.into_iter().chain(is_not).take(count) {
            toks[i].word = WHAT.to_string();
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

/// Whether somebody pauses between two words. A colon is one only behind an answer: "He said: no" is one sentence.
pub(crate) fn is_pause(gap: &str, is_answered: bool) -> bool {
    gap.contains([',', '،', '.', '۔', '!', '?', '؟', ';', '؛', '…', '–', '—', '\n']) || gap.contains(" - ") || (is_answered && gap.contains(':'))
}

/// How many words stand between two places, when nobody pauses there.
fn fluent(toks: &[Token], from: usize, to: usize) -> Option<usize> {
    (from <= to && (from..=to).all(|k| !is_pause(&toks[k].gap, false))).then(|| to - from)
}

/// "Paid" in "unpaid" and "prepaid", and not "rent" in "different". An Arabic word has letters in front of its root.
fn has_part(word: &str, part: &str, lang: Lang) -> bool {
    let begins = || ["", "un", "re", "pre", "non"].iter().any(|front| word.strip_prefix(front).is_some_and(|rest| rest.starts_with(part)));
    if lang == Lang::Ar { word.contains(part) } else { begins() }
}

impl Words {
    /// The words of the text that only speak of money: "riyals", "price", "cost".
    pub(crate) fn of_money(&self, text: &Text) -> HashSet<usize> {
        let hits = self.dear.iter().filter(|(group, _)| group.name == "money").flat_map(|(group, _)| group.hits(text));
        hits.flat_map(|hit| hit.at..hit.at + hit.len).collect()
    }
}

/// "$5", "50%" and "4,000": a word of money may stand beside it in the answer.
fn speaks_of_money(t: &Token) -> bool {
    let has_sign = [&t.gap, &t.text].iter().any(|text| text.contains(['$', '€', '£', '₹', '﷼', '%', '٪']));
    has_sign || t.word.chars().filter(char::is_ascii_digit).count() >= 3
}

/// "we" of "we're" and "we'll"; "can't" stays.
fn short(word: &str) -> &str {
    match word.split_once(['\'', '’']) {
        Some((first, "re" | "ll" | "ve" | "s" | "m" | "d")) if first != "let" => first,
        _ => word,
    }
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
