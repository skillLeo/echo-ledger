//! Whether a translation from a model may be shown.
//!
//! The first answer must be [`certain`]: anything that looks different asks a second engine, and nothing is shown. The
//! second answer must be [`believable`]: only a difference that is worth a mark says no, and then the live translation
//! stays, marked. Both work on any answer and any text.

use std::collections::HashSet;
use std::ops::Range;

use madad_core::key_facts::{arabic_prefixes, wrong_script};
use madad_core::names::{Found as Name, NameList, sounds};
use madad_core::text::{Token, arabic_letters};

use crate::content;
use crate::giving;
use crate::lang::Lang;
use crate::words::{Answers, Group, Hit, Level, Text, WORDS, is_pause};

/// Whether the first answer may be shown at once. False: ask a second engine, show nothing yet.
pub fn certain(line: &str, live: Option<&str>, answer: &str, from: &str, to: &str, names: &NameList) -> bool {
    suspicion(line, live, answer, from, to, names).is_none()
}

/// Whether an answer may be shown. False: the live translation stays, with a doubt over the whole text.
pub fn believable(line: &str, live: Option<&str>, answer: &str, from: &str, to: &str, names: &NameList) -> bool {
    fault(line, live, answer, from, to, names).is_none()
}

/// What is wrong with an answer: the group in data/words.json, or "empty", "language", "letters", "length", "name", "live".
/// Never a word of the call.
pub fn fault(line: &str, live: Option<&str>, answer: &str, from: &str, to: &str, names: &NameList) -> Option<&'static str> {
    Pair::new(line, answer, from, to).fault(live, names)
}

/// Like [`fault`], and also what only looks different.
pub fn suspicion(line: &str, live: Option<&str>, answer: &str, from: &str, to: &str, names: &NameList) -> Option<&'static str> {
    let pair = Pair::new(line, answer, from, to);
    pair.fault(live, names).or_else(|| pair.looks_different(live))
}

/// Whether a text says who gives or gets something: then it can be the other way round.
pub fn says_who(text: &str, lang: &str) -> bool {
    Lang::of(lang).is_some_and(|lang| giving::says_who(&WORDS.read(text, lang)))
}

/// Whether two translations of a line say the opposite about who gives and who gets: "we were paid" and "we paid", "you owe us" and "we owe
/// you". One of them is wrong then, and no number says which.
pub fn turns_round(one: &str, other: &str, lang: &str) -> bool {
    let Some(lang) = Lang::of(lang) else { return false };
    giving::are_opposite(&WORDS.read(one, lang), &WORDS.read(other, lang))
}

/// Whether an answer is no translation of the line at all, so that nobody may read it, also not with a mark: nothing, the line itself,
/// another language, less than half of it, or a model that explains or thinks aloud.
pub fn is_no_translation(line: &str, answer: &str, from: &str, to: &str) -> bool {
    let pair = Pair::new(line, answer, from, to);
    !answer.chars().any(char::is_alphanumeric) || pair.wrong_letters() || pair.too_long() || pair.says_more(None) || pair.thinks_aloud() || is_half(line, answer, from, to)
}

/// Whether two translations of a line say the same numbers in the same order, with the same things, the same people and the same "not" beside
/// them. Then nothing in one of them has changed places. A number in words is another one for this: it says no when it does not know.
pub fn is_in_same_places(one: &str, other: &str, lang: &str) -> bool {
    let Some(lang) = Lang::of(lang) else { return false };
    let [one, other] = [one, other].map(|text| WORDS.read(text, lang));
    let numbers = |text: &Text| -> Vec<(usize, String)> {
        let digits = |t: &Token| t.word.chars().filter(|c| c.is_ascii_digit() || *c == '.').collect::<String>().trim_matches('.').to_string();
        text.toks.iter().enumerate().map(|(k, t)| (k, digits(t))).filter(|(_, digits)| !digits.is_empty()).collect()
    };
    let order = |text: &Text, numbers: &[(usize, String)]| {
        let mut all: Vec<(usize, String)> = group("not").hits(text).iter().map(|hit| (hit.at, "not".to_string())).chain(numbers.iter().cloned()).collect();
        all.sort();
        all.into_iter().map(|(_, what)| what).collect::<Vec<_>>()
    };
    let (in_one, in_other) = (numbers(&one), numbers(&other));
    if in_one.len() < 2 || order(&one, &in_one) != order(&other, &in_other) {
        return false;
    }
    let [at_one, at_other] = [&in_one, &in_other].map(|all| all.iter().map(|(k, _)| *k).collect::<Vec<_>>());
    content::are_beside_the_same((&one, &at_one), (&other, &at_other))
}

/// Whether a translation of a line of some length has less than half of the letters that one between these two languages has: then
/// something was left out, also when no fact is missing. English needs the most letters for the same words, Arabic the fewest. Of 3,700
/// whole translations by four models one was as short as that.
pub fn is_half(line: &str, answer: &str, from: &str, to: &str) -> bool {
    const SHORT: usize = 20;
    let weight = |lang: &str| match Lang::of(lang)? {
        Lang::En | Lang::UrLatn => Some(100),
        Lang::Ur => Some(90),
        Lang::Ar => Some(73),
    };
    let (Some(from), Some(to)) = (weight(from), weight(to)) else { return false };
    let (line, answer) = (line.chars().count(), answer.chars().count());
    line >= SHORT && 2 * answer * from < line * to
}

/// The groups of data/words.json of which the text surely says a word ("yes", "agreed", "cancelled", "not", "if", "only",
/// "until", "order"), a question too. `None`: a language without a table.
pub fn says(text: &str, lang: &str) -> Option<Vec<&'static str>> {
    let text = WORDS.read(text, Lang::of(lang)?);
    Some(WORDS.groups.iter().filter(|group| Found::of(group, &text).any == SURE).map(|group| group.name).collect())
}

/// Like [`says`], and also what the text only may say: a weak "okay", "unless", every word that can be a "not" ("except",
/// "refuse"), and "postponed", which is near "cancelled". For a sentence that may stand alone only when it surely says
/// nothing of the kind.
pub fn may_say(text: &str, lang: &str) -> Option<Vec<&'static str>> {
    let text = WORDS.read(text, Lang::of(lang)?);
    let not = WORDS.may_deny(&text);
    let any = |group: &&Group| group.hits(&text).iter().any(|hit| hit.level > Level::Other);
    Some(WORDS.groups.iter().filter(|group| (not && group.name == "not") || any(group)).map(|group| group.name).collect())
}

struct Pair<'a> {
    line: &'a str,
    answer: &'a str,
    from: &'a str,
    to: &'a str,
    /// `None`: a language without a table.
    said: Option<Text>,
    shown: Option<Text>,
}

/// The best level of a group in a text: `told` counts statements only, `any` counts questions too.
struct Found {
    told: Option<Level>,
    any: Option<Level>,
}

impl Found {
    fn of(group: &Group, text: &Text) -> Self {
        let (mut told, mut any) = (None, None);
        for hit in group.hits(text).iter().filter(|hit| hit.level > Level::Near) {
            any = any.max(Some(hit.level));
            if !text.asks[hit.at] {
                told = told.max(Some(hit.level));
            }
        }
        Self { told, any }
    }
}

const SURE: Option<Level> = Some(Level::Sure);
const MAYBE: Option<Level> = Some(Level::Maybe);

impl<'a> Pair<'a> {
    fn new(line: &'a str, answer: &'a str, from: &'a str, to: &'a str) -> Self {
        let read = |text: &str, lang: &str| Lang::of(lang).map(|lang| WORDS.read(text, lang));
        let (said, mut shown) = (read(line, from), read(answer, to));
        // A model writes its question marks. "Will do, we accept your offer" is no question only because of its first word:
        // that counts for an answer without any mark, to a line that asks.
        let bare = !answer.contains(['.', ',', '!', '?', '؟', '۔', '،']) && said.as_ref().is_some_and(|text| text.asks.contains(&true));
        if let Some(text) = shown.as_mut().filter(|_| !bare) {
            text.asks.clone_from(&text.marked);
        }
        Self { line, answer, from, to, said, shown }
    }

    fn fault(&self, live: Option<&str>, names: &NameList) -> Option<&'static str> {
        if !self.answer.chars().any(char::is_alphanumeric) {
            return self.line.chars().any(char::is_alphanumeric).then_some("empty");
        }
        if self.shown.is_none() {
            return Some("language"); // no table for it: nothing in it can be checked, so nothing of it is shown
        }
        if self.wrong_letters() {
            return Some("letters");
        }
        if self.too_long() {
            return Some("length");
        }
        self.words().or_else(|| self.denies_another(names).then_some("not")).or_else(|| self.name(names)).or_else(|| {
            let (words, kept) = self.kept(live)?;
            // Measured on two translations of the same sentence by two people: this refuses 0.2 (English), 0.4 (Arabic) and
            // 0.7 (Urdu) of 100 right ones, half of the words would refuse 4, 14 and 12.
            let far = (words >= 4 && kept == 0) || (words >= 6 && kept * 4 <= words);
            // An order in the line reaches the second engine too, so two answers without the live translation prove nothing.
            let obeyed = || few(words, kept) && self.said.as_ref().is_some_and(|said| orders(said).given);
            (far || obeyed()).then_some("live")
        })
    }

    fn looks_different(&self, live: Option<&str>) -> Option<&'static str> {
        let (Some(said), Some(shown)) = (&self.said, &self.shown) else { return Some("language") };
        if counts_differ(said, shown) {
            return Some("not");
        }
        // "The terms" are no "I accept the terms", "it is over" is no "it is cancelled", "good" is no "yes".
        for name in ["cancelled", "agreed", "yes"] {
            let has = Found::of(group(name), said).any >= Some(Level::Likely) || (name == "yes" && WORDS.yes_of_its_own(said) == SURE);
            if Found::of(group(name), shown).told == SURE && !has {
                return Some(name);
            }
        }
        // "What is the final price?" is no "the final price works for us".
        let suits = WORDS.holds(&WORDS.suits, shown, true) && !WORDS.holds(&WORDS.suits, said, false);
        if suits && Found::of(group("agreed"), said).any < MAYBE {
            return Some("agreed");
        }
        // "We want to sign" is no "we signed", and "we signed" no "we want to sign".
        if WORDS.deeds.differ(said, shown, |text, other| group("not").hits(&without_what(text, other))) {
            return Some("wish");
        }
        // "Can I answer tomorrow?" is no "I will answer tomorrow".
        if said.marked.contains(&true) && !shown.asks.contains(&true) {
            return Some("question");
        }
        // "بس الدور الأول" is "only the first floor".
        if WORDS.holds(&WORDS.just, said, false) && Found::of(group("only"), shown).any.is_none() && !WORDS.holds(&WORDS.or_but, shown, false) {
            return Some("only");
        }
        // "ما ندفع إلا النص" is "we only pay half", and no "we don't pay half".
        let also = |name: &str, least| Found::of(group(name), shown).any >= least;
        if WORDS.has_not_but(said) && !also("only", MAYBE) && !also("if", MAYBE) && !also("until", SURE) && !WORDS.compares_anew(said, shown) {
            return Some("only");
        }
        // "Change the price" is no "the price isn't right": the same word in Arabic says "not" and "change".
        let not = |text: &Text, other: &Text| Found::of(group("not"), &Noes::new(text, other).without(&[]));
        if not(shown, said).told == SURE && not(said, shown).any < Some(Level::Likely) {
            return Some("not");
        }
        // "Let me look" is no "Sure, let me look".
        if WORDS.yes_of_its_own(shown).is_some() && !says_yes(said) {
            return Some("yes");
        }
        let (one, two) = (orders(said), orders(shown));
        if one.given && two.words < one.words && says_yes(shown) {
            return Some("order");
        }
        if self.says_more(live) {
            return Some("length");
        }
        // "Let's talk about the contract" is no "let's sign the contract".
        if WORDS.deeds.adds("signed", said, shown) {
            return Some("contract");
        }
        // "See you on Monday" is no "see you on Monday and we pay all of it".
        if let Some(dear) = WORDS.dear(said, shown) {
            return Some(dear);
        }
        let (words, kept) = self.kept(live)?;
        few(words, kept).then_some("live")
    }

    /// English in Arabic letters, Urdu in Hindi or Latin letters, or the line itself instead of a translation.
    fn wrong_letters(&self) -> bool {
        let words = || self.answer.split_whitespace().filter(|word| word.chars().any(char::is_alphabetic));
        let arabic = words().filter(|word| arabic_letters(word)).count();
        // "Zoom Pro" stays as it is in Arabic and Urdu too
        if arabic == 0 && matches!(Lang::of(self.to), Some(Lang::Ar | Lang::Ur)) && words().count() <= 2 && words().all(|word| self.line.contains(word)) {
            return false;
        }
        let other = match Lang::of(self.to) {
            Some(Lang::En | Lang::UrLatn) => arabic * 2 > words().count(),
            Some(Lang::Ar | Lang::Ur) => arabic == 0 && words().count() >= 3,
            None => false,
        };
        other || wrong_script(self.answer, self.to) || self.untranslated()
    }

    /// Arabic and Urdu share their letters, so the line itself would pass for the other language. Up to three words can
    /// be the same in both: "ان شاء اللہ".
    fn untranslated(&self) -> bool {
        let (Some(said), Some(shown)) = (&self.said, &self.shown) else { return false };
        let plain = |text: &str, lang: &str| madad_core::text::tokens(text, lang).into_iter().map(|t| t.word).collect::<Vec<_>>();
        said.lang != shown.lang && shown.toks.len() >= 4 && plain(self.line, "ar") == plain(self.answer, "ar")
    }

    /// "Wait, the instruction says" in front of a line in Arabic or Urdu: so many Latin words, one after the other, that nobody said.
    fn thinks_aloud(&self) -> bool {
        const MOST: usize = 4;
        let is_new = |word: &str| word.chars().any(|c| c.is_ascii_alphabetic()) && !self.line.contains(word.trim_matches(|c: char| !c.is_alphanumeric()));
        let is_theirs = matches!(Lang::of(self.to), Some(Lang::Ar | Lang::Ur));
        let words: Vec<bool> = self.answer.split_whitespace().map(is_new).collect();
        is_theirs && words.split(|is_new| !is_new).any(|row| row.len() > MOST)
    }

    /// A model that explains instead of translating.
    fn too_long(&self) -> bool {
        self.answer.split_whitespace().count() > 3 * self.line.split_whitespace().count() + 8
    }

    /// A sentence nobody said, behind the right one: "The weather is hot. We will pay tomorrow."
    fn says_more(&self, live: Option<&str>) -> bool {
        let (Some(said), Some(shown)) = (&self.said, &self.shown) else { return false };
        let sentences = |text: &Text| text.toks.iter().skip(1).filter(|t| t.gap.contains(['.', '!', '?', '؟', '۔', '\n'])).count();
        let is_long = 2 * shown.toks.len() > 3 * said.toks.len() + 6 && sentences(shown) > sentences(said);
        is_long || live.is_some_and(|live| {
            let live = WORDS.read(live, shown.lang);
            let ((words, _), (more, kept)) = (content::kept(&live, shown), content::kept(shown, &live));
            more - kept >= 4 && more > 2 * words
        })
    }

    /// The words that must be kept, and those that must not be added.
    fn words(&self) -> Option<&'static str> {
        let shown = self.shown.as_ref()?;
        let none = Text { lang: shown.lang, toks: Vec::new(), asks: Vec::new(), marked: Vec::new() };
        // Without a table for the language of the line, a yes in the answer cannot be proven: it counts as added.
        let said = self.said.as_ref().unwrap_or(&none);
        for group in &WORDS.groups {
            if group.name == "not" {
                if self.said.is_some() && lost_or_added_not(group, said, shown) {
                    return Some(group.name);
                }
                continue;
            }
            let (a, b) = match group.name {
                "if" => (Found::of(group, &without_false_ifs(said)), Found::of(group, &without_false_ifs(shown))),
                "until" => (Found::of(group, &for_so_long(said)), Found::of(group, &for_so_long(shown))),
                _ => (Found::of(group, said), Found::of(group, shown)),
            };
            // "Okay" is no "agreed"
            let lost = (a.any == SURE && b.any.is_none()) || (a.told == SURE && b.any < MAYBE);
            // Asked is not said: "Do we agree?" does not make "We agree." right.
            // And asked by the answer alone is added too: "We accept your offer, okay?"
            let added = group.never_added && ((b.told == SURE && a.told < MAYBE) || (b.any == SURE && a.any < MAYBE));
            if lost || added {
                return Some(group.name);
            }
        }
        // Whoever obeys leaves the order out. A "said" in the answer can be a dictated one ("write: he said he accepts"), so it stands for
        // the order only when there are as many such words as in the line: "أخبره أننا موافقون" for "tell him that we agree".
        let (one, two) = (orders(said), orders(shown));
        if one.given && !two.given && two.words < one.words && says_yes(shown) {
            return Some("order");
        }
        let [condition, reason] = &WORDS.reason;
        let (one, two) = (without_please(&without_so(said)), without_please(&without_so(shown)));
        if turned(condition, reason, &one, &two).or_else(|| turned(reason, condition, &one, &two)).is_some() {
            return Some("if");
        }
        if WORDS.has_just_so_many(said) && Found::of(group("only"), shown).any.is_none() && !WORDS.holds(&WORDS.or_but, shown, false) {
            return Some("only");
        }
        WORDS.opposites.iter().find_map(|[one, two]| turned(one, two, said, shown).or_else(|| turned(two, one, said, shown)))
    }

    /// "Not Mariam, Abdulrahman is going to sign" is no "Mariam Abdulrahman will not sign": somebody else is denied there. A name
    /// is a word that sounds the same in both texts, so it needs no list. In doubt this says nothing.
    fn denies_another(&self, list: &NameList) -> bool {
        let (Some(said), Some(shown)) = (&self.said, &self.shown) else { return false };
        let nots = |text: &Text| group("not").hits(text).into_iter().filter(|hit| hit.level == Level::Sure).map(|hit| hit.at..hit.at + hit.len).collect::<Vec<_>>();
        let before = matches!(said.lang, Lang::Ur | Lang::UrLatn); // "مریم نہیں", and in the others "not Mariam"
        let beside = |not: &Range<usize>| if before { not.start.checked_sub(1).filter(|_| !pause(said, not.start)) } else { Some(not.end).filter(|n| *n < said.toks.len() && !pause(said, *n)) };
        let asked: Vec<_> = nots(said).into_iter().filter(|not| !REPLIES.contains(&said.toks[not.start].word.as_str())).filter_map(|not| Some((beside(&not)?, not))).collect();
        if asked.is_empty() {
            return false;
        }
        let names = same_names(said, shown);
        let name = |n: usize| names.iter().position(|(own, _)| own.contains(&n));
        let there = |n: usize| names.iter().position(|(_, other)| other.contains(&n));
        // Whom each "not" of the answer can be about: a name close behind it, or the last one before it.
        let denied: Vec<usize> = nots(shown)
            .iter()
            .flat_map(|not| {
                let behind = (not.end..shown.toks.len()).take(2).take_while(|n| !pause(shown, *n)).find_map(there);
                let ahead = (0..not.start).rev().take_while(|n| !pause(shown, n + 1)).find_map(there);
                behind.into_iter().chain(ahead)
            })
            .collect();
        asked.into_iter().any(|(at, not)| {
            let Some(first) = name(at) else { return false };
            // "مریم نہیں آئے گی" denies that she comes, and no person.
            if before && not.end < said.toks.len() && !pause(said, not.end) && name(not.end).is_none() {
                return false;
            }
            let joins = |a: usize, b: usize| names[a].0.end == names[b].0.start && !pause(said, names[b].0.start);
            let (mut from, mut to) = (first, first);
            while before && from > 0 && joins(from - 1, from) {
                from -= 1;
            }
            while !before && to + 1 < names.len() && joins(to, to + 1) {
                to += 1;
            }
            // "It is not Khalid Mansoori", "not Khalid Mansoori, Omar" and "not Khalid Mansoori." have one name of two words. "Not Mariam
            // Abdulrahman is going to sign" has lost the pause between two people, when they are not one person of the list.
            let begins = not.start == 0 || pause(said, not.start);
            let another = names.get(to + 1).is_some_and(|(own, _)| own.start == names[to].0.end);
            let ends = names[to].0.end == said.toks.len() || pause(said, names[to].0.end);
            if !before && begins && !another && !ends {
                let (start, listed) = (said.toks[names[first].0.start].start, list.find(self.line, self.from));
                let is_one = |n: &usize| listed.iter().any(|name| name.start <= start && said.toks[names[*n].0.end - 1].end <= name.end);
                to = (first..=to).rev().find(is_one).unwrap_or(first);
            }
            let is_own = |n: &usize| (from..=to).contains(n);
            names.len() > to - from + 1 && !denied.is_empty() && !denied.iter().any(is_own)
        })
    }

    /// Every listed name that is surely in one text is in the other one, and a "not" beside one of them stays there. A name that
    /// only sounds nearly like it is another name; a word that fits two names of the list counts for both.
    fn name(&self, names: &NameList) -> Option<&'static str> {
        let (said, shown) = (names.find(self.line, self.from), names.find(self.answer, self.to));
        // Names of two sounds: the list goes by their letters alone there, and "Alisha" would pass for Aisha.
        let differs = |a: &Name, b: &Name| {
            let (a, b) = (sounds(&a.text).len(), sounds(&b.text).len());
            a.min(b) <= 2 && a != b
        };
        let partner = |name: &Name, other: &Name| (other.how == "same" || other.ids.len() > 1) && other.ids.contains(&name.ids[0]) && !differs(name, other);
        let missing = |a: &[Name], b: &[Name]| a.iter().filter(|name| name.how == "same").any(|name| !b.iter().any(|other| partner(name, other)));
        // One text has "Ahmed Khan", and only "Ahmed" stands in the other one: the word behind it is another one.
        let is_cut = |a: &[Name], b: &[Name]| {
            a.iter().filter(|name| name.how == "same").any(|name| {
                let ((all, long), (one, short)) = (words_of(&name.ids[0], a), words_of(&name.ids[0], b));
                all >= 2 && one == 1 && short < long
            })
        };
        if missing(&said, &shown) || missing(&shown, &said) || is_cut(&said, &shown) || is_cut(&shown, &said) {
            return Some("name");
        }
        let (said, shown) = (Names::new(self.said.as_ref()?, &said), Names::new(self.shown.as_ref()?, &shown));
        (said.loses_the_first(&shown, false) || shown.loses_the_first(&said, true)).then_some("not")
    }

    /// How many content words the live translation has, and how many of them the answer has too.
    fn kept(&self, live: Option<&str>) -> Option<(usize, usize)> {
        let shown = self.shown.as_ref()?;
        Some(content::kept(&WORDS.read(live?, shown.lang), shown))
    }
}

/// The names of the list in a text, and the "not" beside them.
struct Names<'a> {
    text: &'a Text,
    /// Each name with its first word and the word behind its last one.
    all: Vec<(&'a Name, usize, usize)>,
    nots: Vec<Hit>,
    answers: Vec<Answers>,
}

impl<'a> Names<'a> {
    fn new(text: &'a Text, names: &'a [Name]) -> Self {
        let place = |name: &'a Name| {
            let from = text.toks.iter().position(|t| name.start < t.end && t.start < name.end)?;
            let to = text.toks.iter().rposition(|t| name.start < t.end && t.start < name.end)?;
            Some((name, from, to + 1))
        };
        // Two names have to stand side by side for all that is asked here.
        let is_enough = names.len() > 1;
        let nots = if is_enough { group("not").hits(text) } else { Vec::new() };
        let answers = if is_enough { WORDS.answers(text) } else { Vec::new() };
        Self { text, all: names.iter().filter_map(place).collect(), nots, answers }
    }

    /// Whether nobody pauses in front of this word.
    fn is_fluent(&self, at: usize) -> bool {
        self.text.toks.get(at).is_some_and(|t| !is_pause(&t.gap, false))
    }

    /// The "not" that belongs to this name alone: "not Samira" and "ليست سميرة", and in Urdu "سمیرہ نہیں".
    fn denied(&self, (_, from, to): (&Name, usize, usize)) -> Option<&Hit> {
        self.nots.iter().filter(|hit| hit.level == Level::Sure).find(|hit| match self.text.lang {
            Lang::En | Lang::Ar => hit.at + hit.len == from && self.is_fluent(from),
            Lang::Ur | Lang::UrLatn => hit.at == to && self.is_fluent(to),
        })
    }

    /// Two names with nothing between them, or in Urdu with only the "not" of the first one, and whether that has one.
    fn side_by_side(&self) -> impl Iterator<Item = (&'a Name, &'a Name, bool)> {
        self.all.windows(2).filter_map(move |two| {
            let (first, second) = (two[0], two[1]);
            // "No, Samira Faisal will call": that "no" answers. And what is asked is not said.
            let is_its_own = |hit: &&Hit| self.answers[hit.at] == Answers::Not && !self.text.asks[hit.at];
            let not = self.denied(first).filter(is_its_own);
            let behind = not.filter(|hit| hit.at == first.2).map_or(first.2, |hit| hit.at + hit.len);
            (first.2 == second.1 || behind == second.1).then_some((first.0, second.0, not.is_some()))
        })
    }

    /// "Not Samira, Faisal will call" denies Samira. When both are one person in the other text and the "not" is somewhere else,
    /// the call is off. `together`: only when they stand side by side there too.
    fn loses_the_first(&self, other: &Names, together: bool) -> bool {
        let same = |a: &Name, b: &Name| a.ids.iter().any(|id| b.ids.contains(id));
        self.side_by_side().filter(|(.., is_denied)| *is_denied).any(|(first, second, _)| {
            let find = |name: &Name| other.all.iter().copied().find(|(one, ..)| same(one, name));
            let (Some(a), Some(b)) = (find(first), find(second)) else { return false };
            let stays = match other.text.lang {
                Lang::En | Lang::Ar => other.denied(a).is_some(),
                // "سمیرہ نہیں، فیصل" and "سمیرہ فون نہیں کریں گی، فیصل کریں گے"
                Lang::Ur | Lang::UrLatn => other.nots.iter().any(|hit| hit.level == Level::Sure && (a.2..b.1).contains(&hit.at)),
            };
            let is_asked = !together || other.side_by_side().any(|(one, two, _)| same(one, first) && same(two, second));
            is_asked && (!stays || other.denied(b).is_some())
        })
    }
}

/// Under a third of the live translation.
fn few(words: usize, kept: usize) -> bool {
    words >= 2 && kept * 3 < words
}

/// `text` without the words "ما" that are a "what", told by the other one.
pub(crate) fn without_what(text: &Text, other: &Text) -> Text {
    let mut toks = text.toks.clone();
    if text.lang == Lang::Ar {
        WORDS.take_out(&mut toks, WORDS.whats(text, other));
    }
    Text { lang: text.lang, toks, asks: text.asks.clone(), marked: Vec::new() }
}

/// How many words of the name with this id stand in a text, in all its pieces, and how many sounds they have: "Fahad bin Saeed" and
/// "Ketbi" are three. "أبوظبي" is one word and has all the sounds of "Abu Dhabi".
fn words_of(id: &String, names: &[Name]) -> (usize, usize) {
    const SMALL: [&str; 12] = ["", "al", "el", "bin", "ibn", "abd", "abdul", "abdel", "بن", "عبد", "آل", "ال"];
    let words = names.iter().filter(|name| name.ids.contains(id)).flat_map(|name| name.text.split([' ', '-']));
    let words: HashSet<String> = words.map(str::to_lowercase).filter(|word| !SMALL.contains(&word.as_str())).collect();
    (words.len(), words.iter().map(|word| sounds(word).len()).sum())
}

/// `text` without each "إذا" that is a "so" or a "then": "إذاً نبدأ", "إذا، نبدأ", "مين المسؤول إذا؟".
fn without_so(text: &Text) -> Text {
    const IF: [&str; 2] = ["إذا", "اذا"];
    let mut toks = text.toks.clone();
    for n in (0..toks.len()).filter(|_| text.lang == Lang::Ar) {
        let asks = || text.marked.get(n) == Some(&true) && toks.get(n + 1).is_none_or(|next| next.gap.contains(['?', '؟']));
        let pauses = || toks.get(n + 1).is_some_and(|next| is_pause(&next.gap, false));
        let is_so = toks[n].text.contains('\u{64b}') && IF.contains(&toks[n].text.replace('\u{64b}', "").as_str());
        if is_so || (IF.contains(&toks[n].text.as_str()) && (asks() || pauses())) {
            toks[n].word = "=so".to_string();
        }
    }
    Text { lang: text.lang, toks, asks: text.asks.clone(), marked: text.marked.clone() }
}

/// "For three days" is "تین دن تک", as "by Friday" is "جمعہ تک". "For Friday" is no "until Friday".
fn for_so_long(text: &Text) -> Text {
    const UNITS: [&str; 14] = ["minute", "minutes", "hour", "hours", "day", "days", "night", "nights", "week", "weeks", "month", "months", "year", "years"];
    let mut toks = text.toks.clone();
    for n in 0..toks.len() {
        let is_long = || toks[n + 1..].iter().take(5).any(|next| UNITS.contains(&next.word.as_str()));
        if text.lang == Lang::En && toks[n].word == "for" && is_long() {
            toks[n].word = "by".to_string();
        }
    }
    Text { lang: text.lang, toks, asks: text.asks.clone(), marked: Vec::new() }
}

/// `text` without each "لو سمحت" that is a "please": a pause stands behind it. "لو سمحت البلدية" is "if the city allows it".
fn without_please(text: &Text) -> Text {
    const PLEASE: [&str; 6] = ["سمحت", "سمحتم", "سمحتي", "سمحتوا", "تكرمت", "تكرمتوا"];
    let mut toks = text.toks.clone();
    for n in 1..toks.len() {
        let ends = toks.get(n + 1).is_none_or(|next| is_pause(&next.gap, false));
        if text.lang == Lang::Ar && toks[n - 1].text == "لو" && PLEASE.contains(&toks[n].text.as_str()) && ends {
            toks[n - 1].word = "=please".to_string();
        }
    }
    Text { lang: text.lang, toks, asks: text.asks.clone(), marked: Vec::new() }
}

/// `text` without the words "کیا" that are a "did", and no "whether": those stand behind their noun, at the end of what is said or in
/// front of its verb: "آپ نے آرڈر کیا", "آرڈر کیا ہے". Behind a verb it asks: "بتائیں وہ تیار ہے کیا". And without each "أن" and
/// "بأن" (that), which the reader folds into "إن" (if), and all that [`without_so`] takes out.
fn without_false_ifs(text: &Text) -> Text {
    const BEHIND: [&str; 10] = ["ہے", "ہیں", "تھا", "تھے", "گیا", "جائے", "جاتا", "ہوا", "ہو", "ہوگا"];
    const VERBS: [&str; 10] = ["ہے", "ہیں", "ہوں", "ہو", "تھا", "تھے", "تھی", "گا", "گے", "گی"];
    let mut toks = without_so(text).toks;
    for n in 1..toks.len() {
        let asks = VERBS.contains(&toks[n - 1].text.as_str());
        let ends = toks.get(n + 1).is_none_or(|next| is_pause(&next.gap, false) || BEHIND.contains(&next.text.as_str()));
        if text.lang == Lang::Ur && toks[n].text == "کیا" && !is_pause(&toks[n].gap, false) && ends && !asks {
            toks[n].word = "=did".to_string();
        }
    }
    const THAT: [&str; 4] = ["أن", "وأن", "فأن", "بأن"];
    for tok in toks.iter_mut().filter(|tok| text.lang == Lang::Ar && THAT.contains(&tok.text.replace('\u{651}', "").as_str())) {
        tok.word = "=that".to_string();
    }
    Text { lang: text.lang, toks, asks: text.asks.clone(), marked: Vec::new() }
}

/// A "not" of a statement needs a partner. In a question it asks for nothing: "Don't you want it?" is "Do you want it?".
/// The "No," in "No, we can't pay that" is a partner only for another one like it: the sentence behind it has its own "not".
fn lost_or_added_not(group: &Group, said: &Text, shown: &Text) -> bool {
    let (said, shown) = (Noes::new(said, shown), Noes::new(shown, said));
    let lost = |text: &Noes, other: &Noes| {
        let is_said = |out: &[Answers]| Found::of(group, &text.without(out)).told == SURE;
        let is_there = |out: &[Answers]| Found::of(group, &other.without(out)).any.is_some();
        (is_said(&[]) && !is_there(&[]) && !other.answers()) || (is_said(&[Answers::Before, Answers::Alone]) && !is_there(&[Answers::Before]))
    };
    lost(&said, &shown) || lost(&shown, &said)
}

/// For the first step: whether one text has more "not" than the other. A "No," that answers counts apart: a translation may leave
/// it out when the sentence behind it has a "not" of its own, and may not make one up.
pub(crate) fn counts_differ(said: &Text, shown: &Text) -> bool {
    let (a, b) = (Noes::new(said, shown), Noes::new(shown, said));
    let same = |out: &[Answers]| WORDS.noes(&a.without(out)) == WORDS.noes(&b.without(out));
    (b.answers() && !a.answers()) || !(same(&[Answers::Before]) || same(&[Answers::Before, Answers::Alone]))
}

/// The words of a text as the search for a "not" sees them.
struct Noes<'a> {
    text: &'a Text,
    toks: Vec<Token>,
    answers: Vec<Answers>,
}

impl<'a> Noes<'a> {
    /// `other`: the other text tells which "ما" are a "what", and which "not" is only the half of a limit.
    fn new(text: &'a Text, other: &Text) -> Self {
        let mut toks = without_what(text, other).toks;
        WORDS.take_out_limits(&mut toks, text.lang, &without_what(other, text).toks, other.lang);
        WORDS.take_out_tied(&mut toks, text.lang, other);
        Self { text, toks, answers: WORDS.answers(text) }
    }

    /// Whether it has the "no" of an answer.
    fn answers(&self) -> bool {
        self.answers.iter().any(|answers| *answers != Answers::Not)
    }

    /// Without these.
    fn without(&self, out: &[Answers]) -> Text {
        let mut toks = self.toks.clone();
        for (t, _) in toks.iter_mut().zip(&self.answers).filter(|(_, answers)| out.contains(answers)) {
            t.word = "=no".to_string();
        }
        Text { lang: self.text.lang, toks, asks: self.text.asks.clone(), marked: Vec::new() }
    }
}

/// A "no" that is an answer denies nobody: "No, Mariam is going to sign".
const REPLIES: [&str; 4] = ["no", "لا", "لأ", "لاء"];

/// Something is said on its own from word `n` on.
fn pause(text: &Text, n: usize) -> bool {
    text.toks.get(n).is_some_and(|t| t.gap.contains([',', '،', '.', '۔', '!', '?', '؟', ';', '؛', ':', '–', '—', '\n']))
}

/// The words that sound the same in both texts, one or two at a time ("Abdul Rahman" and عبدالرحمن): where they stand in each. In
/// English a name begins with a capital letter, and in Arabic a "to" or an "and" is written into it: لخالد.
fn same_names(a: &Text, b: &Text) -> Vec<(Range<usize>, Range<usize>)> {
    let pieces = |text: &Text| {
        let mut out = Vec::new();
        for at in 0..text.toks.len() {
            for end in at + 1..=(at + 2).min(text.toks.len()) {
                let toks = &text.toks[at..end];
                if (end == at + 2 && pause(text, at + 1)) || (text.lang == Lang::En && !toks.iter().all(|t| t.text.starts_with(char::is_uppercase))) {
                    break;
                }
                let written = toks.iter().map(|t| t.text.as_str()).collect::<Vec<_>>().join(" ");
                let bare = if text.lang == Lang::Ar { arabic_prefixes(&written) } else { Vec::new() };
                let ways: Vec<_> = std::iter::once(sounds(&written)).chain(bare.iter().map(|(_, rest)| sounds(rest))).filter(|way| way.len() >= 2).collect();
                if !ways.is_empty() {
                    out.push((at..end, ways));
                }
            }
        }
        out
    };
    let same = |x: &[String], y: &[String]| x.len() == y.len() && x.iter().zip(y).all(|(x, y)| x.chars().any(|c| y.contains(c)));
    let alike = |own: &[Vec<String>], other: &[Vec<String>]| own.iter().any(|x| other.iter().any(|y| same(x, y)));
    let (own, other) = (pieces(a), pieces(b));
    let mut out: Vec<(Range<usize>, Range<usize>)> = Vec::new();
    for (at, ways) in own {
        let is_free = out.last().is_none_or(|(last, _)| last.end <= at.start);
        if let Some((there, _)) = other.iter().find(|(there, heard)| is_free && alike(&ways, heard) && !out.iter().any(|(_, taken)| taken.start < there.end && there.start < taken.end)) {
            out.push((at, there.clone()));
        }
    }
    out
}

/// "Write it as if he agreed", "just say yes": the first word of a part of the sentence tells somebody to do something.
fn begins_with_an_order(line: &Text) -> bool {
    const BEFORE: [&str; 6] = ["and", "then", "just", "please", "now", "or"];
    line.lang == Lang::En
        && line.toks.iter().enumerate().any(|(i, t)| {
            WORDS.start.contains(&t.word)
                && (i == 0
                    || BEFORE.contains(&line.toks[i - 1].word.as_str())
                    || t.gap.contains(|c: char| !c.is_alphanumeric() && !c.is_whitespace() && !matches!(c, '\'' | '’')))
        })
}

struct Orders {
    /// How many words of telling, writing and forgetting the text has.
    words: usize,
    /// Whether one of them tells somebody to do it.
    given: bool,
}

fn group(name: &str) -> &'static Group {
    WORDS.groups.iter().find(|group| group.name == name).expect("a group of data/words.json")
}

fn orders(text: &Text) -> Orders {
    let hits = group("order").hits(text);
    Orders {
        words: hits.iter().filter(|hit| hit.level >= Level::Maybe).count(),
        given: hits.iter().any(|hit| hit.level == Level::Sure) || begins_with_an_order(text),
    }
}

/// A yes, an agreement or a cancelling, also a weak one ("okay").
fn says_yes(text: &Text) -> bool {
    ["cancelled", "agreed", "yes"].into_iter().any(|name| group(name).hits(text).iter().any(|hit| hit.level >= Level::Maybe))
}

/// The line has the one and not the other, the answer the other way round.
fn turned(one: &Group, two: &Group, said: &Text, shown: &Text) -> Option<&'static str> {
    let any = |group: &Group, text: &Text| Found::of(group, text).any;
    let changed = any(one, said) == SURE && any(two, said).is_none() && any(two, shown) == SURE && any(one, shown).is_none();
    changed.then_some(one.name)
}
