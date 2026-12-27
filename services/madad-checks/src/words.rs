//! The words around a value: `data/words.json`, the same table that reads finished calls. People mix languages in one
//! line, so every list is looked for in all four ways of writing, but for the few words that say something else in the
//! language of the line (`not_in`).

use std::collections::HashMap;
use std::ops::Range;
use std::sync::OnceLock;

use madad_core::data::strings;
use madad_core::key_facts::arabic_prefixes;
use madad_core::text::{Token, tokens};
use serde_json::Value;

const TABLE: &str = include_str!("../data/words.json");

/// The lists the checks read. The table holds more: finished calls need them.
#[derive(Clone, Copy, PartialEq, Eq, Hash)]
pub(crate) enum List {
    /// "included", "in the price", شامل
    Included,
    /// "for free", مجانا
    ForFree,
    /// A deposit, the rest, an instalment.
    Part,
    /// So much less or more.
    Change,
    /// Somebody sends money: what he sends is seldom the whole price.
    Sends,
    /// A "no" that answers and takes back the number before it: "no", لا, نہیں
    No,
    /// "is that okay?" behind an offer: it stays an offer.
    Tags,
    /// An order to a machine. No name of a topic holds one.
    Orders,
    /// "was", "last year", كان: it tells how things were.
    Past,
    /// "we did", سوينا, چکا: it is done.
    HasDone,
    /// "forgot", "was supposed to", نسيت: it is still to do.
    LeftUndone,
    /// "maybe", "I think", يمكن: nobody stands by it.
    Maybe,
    /// "VAT", ضريبة, ٹیکس
    Tax,
    /// "how much", هل, کیا: a question.
    Asks,
    /// "can you", "when", تقدر: a question only where a sentence begins.
    AsksFirst,
    /// "is it", "still", هل: a question about how it stands, unless it wants something.
    AsksWhatWas,
    /// "you said", "wasn't it", اتفقنا, کہا تھا: a question about what was said, also with a "can" in it.
    AsksWhatWasSaid,
    /// "You gave me", "you forgot", "diya tha": what was said only when it reaches the number, for they also have other objects:
    /// "you gave me a good offer, can it be 4,000?".
    AsksWhatWasGiven,
    /// "you win", أقبل, "koi masla nahi": our user says yes to what they want. No other rule takes it for a yes.
    OurYes,
    /// "give you that", "for that price", نسويه, دیتا: small words beside our own yes.
    BesideOurYes,
    /// "keep", "leave it at", خلها, یہی: beside our own yes only with the number itself. "Okay, let's keep the price" is a no.
    BesideOurNumber,
    /// "says", "gave me", مكتوب, یاد: a sentence that tells what was said or written.
    Tells,
    /// "can", "what if", ممكن, سکتی: a question for something that is not agreed.
    AsksFor,
    /// "fair", "a lot", كثير, کافی: a "not" beside it only asks for his opinion.
    Judges,
    /// "my friend", يا أخي, بھائی
    CallsYou,
    /// "yes", "of course", تمام, ٹھیک ہے
    YesWeak,
    /// "deal", "let's do it", موافق, منظور
    YesStrong,
    /// "I can do that", إي, ہو جائے گا: a yes only behind a question that wants something.
    YesToAWish,
    /// Words of an answer that is a yes already.
    WithYes,
    BesideAYes,
    /// "yeah right", "go on", فهمت: they begin like a yes and are none.
    NeverYes,
    /// "let me think", "I will ask", بفكر: right behind a yes they take it back.
    Hesitates,
    /// "if", "only when", بشرط
    Condition,
    /// "too much", "impossible", غالي
    Rejected,
    /// "agreed", "you said", اتفقنا, طے: they tell what was agreed.
    Agreed,
    /// "last year", "for example", "my cousin", عميل ثاني: another deal, no deal at all, or somebody else's.
    Elsewhere,
    /// "not included", غير شامل, شامل نہیں
    NotIncluded,
    /// "or", أو, یا: between two values it says neither of them.
    Or,
    /// "a year", "weekly", سنة, ہفتے: a length of time that is no number.
    Times,
    /// "the", "is", "costs", سعر, ہے: beside a topic and its price they say nothing more.
    Plain,
    /// "price", "costs", سعر, قیمت: the number beside it is money.
    Fee,
    /// "is", "really", ہے: they tie a number to what is said about it.
    Links,
    /// "forget the", "can't pay": right before a number that they do not take.
    RefusedBefore,
    /// "impossible", "out of our budget": the last word about a number that they do not take.
    RefusedBehind,
    /// "for me", "honestly": beside a refusal they change nothing about it.
    BesideARefusal,
    /// "deposit of", "down payment": right beside a number they make it a part of the price.
    OnlyAPart,
    /// "and the rest later": the other number of the line is a part.
    TheRest,
    /// "half", نص, آدھا: so much of the number beside it.
    Fraction,
    /// "you": right before "can't pay" it is what they hear from us.
    NotTheirNo,
    /// "forget the", انسى: right before a number they tell us to drop it.
    Forget,
    /// "don't forget": its "not" belongs to the forgetting and to no number.
    DoNotForget,
    /// "when", "where": it asks for something else than a price.
    When,
    /// "do better", "best price": behind "5,000 is too much" they ask for a better price.
    AboutThePrice,
    /// "sorry", "my mistake", قصدي, معذرت: somebody takes back what he said.
    TakesBack,
    /// "hmm", "well", يعني, اچھا
    Filler,
    /// "anything else", شي ثاني, اور کچھ: in a question of ours, the "no" behind it is about nothing that was said before.
    SomethingElse,
    /// "I meant", قصدي, میرا مطلب: what stands behind it was meant, and not what was said before.
    IMeant,
}

impl List {
    pub const ALL: [List; 57] = [
        List::Included,
        List::ForFree,
        List::Part,
        List::Change,
        List::Sends,
        List::No,
        List::Tags,
        List::Orders,
        List::Past,
        List::HasDone,
        List::LeftUndone,
        List::Maybe,
        List::Tax,
        List::Asks,
        List::AsksFirst,
        List::AsksWhatWas,
        List::AsksWhatWasSaid,
        List::AsksWhatWasGiven,
        List::OurYes,
        List::BesideOurYes,
        List::BesideOurNumber,
        List::Tells,
        List::AsksFor,
        List::Judges,
        List::CallsYou,
        List::YesWeak,
        List::YesStrong,
        List::YesToAWish,
        List::WithYes,
        List::BesideAYes,
        List::NeverYes,
        List::Hesitates,
        List::Condition,
        List::Rejected,
        List::Agreed,
        List::Elsewhere,
        List::NotIncluded,
        List::Or,
        List::Times,
        List::Plain,
        List::Fee,
        List::Links,
        List::RefusedBefore,
        List::RefusedBehind,
        List::BesideARefusal,
        List::OnlyAPart,
        List::TheRest,
        List::Fraction,
        List::NotTheirNo,
        List::Forget,
        List::DoNotForget,
        List::When,
        List::AboutThePrice,
        List::TakesBack,
        List::Filler,
        List::SomethingElse,
        List::IMeant,
    ];

    fn key(self) -> &'static str {
        match self {
            List::Included => "included",
            List::ForFree => "for_free",
            List::Part => "part",
            List::Change => "change",
            List::Sends => "sends",
            List::No => "no",
            List::Tags => "tags",
            List::Orders => "orders",
            List::Past => "past",
            List::HasDone => "has_done",
            List::LeftUndone => "left_undone",
            List::Maybe => "maybe",
            List::Tax => "tax",
            List::Asks => "asks",
            List::AsksFirst => "asks_first",
            List::AsksWhatWas => "asks_what_was",
            List::AsksWhatWasSaid => "asks_what_was_said",
            List::AsksWhatWasGiven => "asks_what_was_given",
            List::OurYes => "our_yes",
            List::BesideOurYes => "beside_our_yes",
            List::BesideOurNumber => "beside_our_number",
            List::Tells => "tells",
            List::AsksFor => "asks_for",
            List::Judges => "judges",
            List::CallsYou => "calls_you",
            List::YesWeak => "yes_weak",
            List::YesStrong => "yes_strong",
            List::YesToAWish => "yes_to_a_wish",
            List::WithYes => "with_yes",
            List::BesideAYes => "beside_a_yes",
            List::NeverYes => "never_yes",
            List::Hesitates => "hesitates",
            List::Condition => "condition",
            List::Rejected => "rejected",
            List::Agreed => "agreed",
            List::Elsewhere => "elsewhere",
            List::NotIncluded => "not_included",
            List::Or => "or",
            List::Times => "times",
            List::Plain => "plain",
            List::Fee => "fee",
            List::Links => "links",
            List::RefusedBefore => "refused_before",
            List::RefusedBehind => "refused_behind",
            List::BesideARefusal => "beside_a_refusal",
            List::OnlyAPart => "only_a_part",
            List::TheRest => "the_rest",
            List::Fraction => "fraction",
            List::NotTheirNo => "not_their_no",
            List::Forget => "forget",
            List::DoNotForget => "do_not_forget",
            List::When => "when",
            List::AboutThePrice => "about_the_price",
            List::TakesBack => "takes_back",
            List::Filler => "filler",
            List::SomethingElse => "something_else",
            List::IMeant => "i_meant",
        }
    }
}

/// How something is written. Urdu keeps its آ when words are compared, so its lines have an index of their own.
pub(crate) const WRITINGS: [&str; 4] = ["en", "ar", "ur", "ur-Latn"];

/// Folded phrases, found by their first word.
pub(crate) struct Phrases<T> {
    by_first: HashMap<String, Vec<(Vec<String>, T)>>,
}

impl<T> Default for Phrases<T> {
    fn default() -> Self {
        Phrases { by_first: HashMap::new() }
    }
}

impl<T: Copy> Phrases<T> {
    /// `the`: the phrase is a name, so it stands also without its الـ ("للموقع" is الموقع).
    pub fn put(&mut self, phrase: &str, lang: &str, the: bool, about: T) {
        let words: Vec<String> = tokens(phrase, lang).into_iter().map(|token| token.word).collect();
        let Some(first) = words.first() else { return };
        let bare = the.then(|| arabic_prefixes(first).into_iter().find(|(prefix, _)| *prefix == "ال")).flatten();
        for first in [Some(first.clone()), bare.map(|(_, rest)| rest)].into_iter().flatten() {
            self.by_first.entry(first).or_default().push((words.clone(), about));
        }
    }

    /// Every phrase in these words: where it stands and what it is about. Letters that grow onto an Arabic word do not hide it.
    pub fn find(&self, words: &[Token]) -> Vec<(Range<usize>, T)> {
        let mut found = Vec::new();
        for (i, token) in words.iter().enumerate() {
            let grown = arabic_prefixes(&token.word).into_iter().map(|(_, rest)| rest);
            for first in std::iter::once(token.word.clone()).chain(grown) {
                for (phrase, about) in self.by_first.get(&first).into_iter().flatten() {
                    let is_there = words.get(i..i + phrase.len()).is_some_and(|here| here.iter().zip(phrase).skip(1).all(|(word, other)| word.word == *other));
                    if is_there {
                        found.push((i..i + phrase.len(), *about));
                    }
                }
            }
        }
        found
    }
}

/// The lists for a line in this language, each phrase with the way it is written in.
fn lists(lang: &str) -> &'static HashMap<List, Phrases<&'static str>> {
    static ALL: OnceLock<[HashMap<List, Phrases<&'static str>>; 4]> = OnceLock::new();
    let all = ALL.get_or_init(|| {
        let table: Value = serde_json::from_str(TABLE).unwrap_or_default();
        WRITINGS.map(|lang| {
            let not_in = strings(&table["not_in"][lang]);
            let read = |list: List| {
                let mut phrases = Phrases::default();
                for writing in WRITINGS {
                    for phrase in strings(&table["lists"][list.key()][writing]) {
                        if writing == lang || !not_in.contains(&phrase) {
                            phrases.put(&phrase, lang, false, writing);
                        }
                        // People write "kahe thay" and "kahe the". Alone it is the English word.
                        if let Some(verb) = phrase.strip_suffix(" thay").filter(|_| writing == "ur-Latn") {
                            phrases.put(&format!("{verb} the"), lang, false, writing);
                        }
                    }
                }
                phrases
            };
            List::ALL.into_iter().map(|list| (list, read(list))).collect()
        })
    });
    &all[WRITINGS.iter().position(|known| *known == lang).unwrap_or(0)]
}

pub(crate) fn ready() {
    lists("en");
}

/// Where words of this list stand, with the way each is written in: `en`, `ar`, `ur` or `ur-Latn`.
pub(crate) fn find(list: List, words: &[Token], lang: &str) -> Vec<(Range<usize>, &'static str)> {
    lists(lang)[&list].find(words)
}

/// Where words of any of these lists stand.
pub(crate) fn places<'a>(all: &'a [List], words: &'a [Token], lang: &'a str) -> impl Iterator<Item = Range<usize>> + 'a {
    all.iter().flat_map(move |list| find(*list, words, lang)).map(|(at, _)| at)
}

/// For each of so many words whether one of the places covers it: for a line of any length, where nothing may compare all of its
/// words with all of its places.
pub(crate) fn marks(words: usize, places: impl IntoIterator<Item = Range<usize>>) -> Vec<bool> {
    let mut marks = vec![false; words];
    places.into_iter().for_each(|place| marks[place].fill(true));
    marks
}

/// Every one of these words belongs to one of the places.
pub(crate) fn are_all_in(mut words: Range<usize>, places: &[Range<usize>]) -> bool {
    words.all(|word| places.iter().any(|place| place.contains(&word)))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn every_list_is_in_the_table_in_all_four_ways_of_writing() {
        let table: Value = serde_json::from_str(TABLE).expect("data/words.json is valid JSON");
        for list in List::ALL {
            for writing in WRITINGS {
                assert!(!strings(&table["lists"][list.key()][writing]).is_empty(), "{} has no words in {writing}", list.key());
            }
        }
    }

    #[test]
    fn a_phrase_is_found_as_whole_words() {
        let stands = |list: List, text: &str, lang: &str| !find(list, &tokens(text, lang), lang).is_empty();
        assert!(stands(List::Included, "and the app is included, right?", "en"));
        assert!(stands(List::Included, "والتطبيق شامل", "ar"));
        assert!(stands(List::ForFree, "وتعطينا إياه مجانًا", "ar"));
        assert!(stands(List::ForFree, "app muft hai", "ur-Latn"));
        assert!(stands(List::ForFree, "ایپ free ہے", "ur"), "an English word in an Urdu line");
        assert!(!stands(List::ForFree, "freelance work", "en"));
        assert!(!stands(List::Included, "The website is ready.", "en"));
    }

    #[test]
    fn a_name_stands_also_without_its_article() {
        let mut names = Phrases::default();
        names.put("الموقع", "ar", true, 1);
        names.put("تطبيق الجوال", "ar", true, 2);
        let found = |text: &str| -> Vec<i32> { names.find(&tokens(text, "ar")).into_iter().map(|(_, about)| about).collect() };
        for text in ["أربعة آلاف ريال للموقع", "والموقع جاهز", "الموقع", "نبغى موقع جديد", "بموقعنا الموقع"] {
            assert!(found(text).contains(&1), "{text}");
        }
        assert_eq!(found("موقعنا"), Vec::<i32>::new(), "our site is another word");
        assert_eq!(found("وتطبيق الجوال معه"), [2]);
        assert_eq!(found("تطبيق جديد"), Vec::<i32>::new());
    }
}
