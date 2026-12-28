//! Who gives and who gets: "we were paid", "you owe us", "لنا عليكم", "آپ ہمیں دیں گے". Two translations of one line can say the opposite
//! about it with the same numbers and nearly the same words, and then one of them is wrong. The words are in data/giving.json.
//!
//! The two are held against each other person by person, in their order. Where one text has "we" and the other "you", it is only the same
//! when what they do is the other way round too: "you get 10% off" and "we give 10% off". Where nobody knows what they do, "we cover 30%", it
//! is not the same.

use std::collections::{HashMap, HashSet};
use std::sync::LazyLock;

use serde_json::Value as J;

use madad_core::text::Token;

use crate::lang::{LANGS, Lang};
use crate::words::Text;

#[derive(Clone, Copy, PartialEq, Eq, Debug)]
enum Side {
    Gives,
    Gets,
}

use Side::{Gets, Gives};

impl Side {
    fn other(self) -> Self {
        if self == Gives { Gets } else { Gives }
    }
}

/// One side of the call or a word for somebody else, and what it does.
#[derive(Clone, PartialEq, Eq, Debug)]
struct Party {
    at: usize,
    name: String,
    is_person: bool,
    side: Side,
}

type Lists = HashMap<String, HashSet<String>>;

static LISTS: LazyLock<[Lists; 4]> = LazyLock::new(|| {
    let d: J = serde_json::from_str(include_str!("../data/giving.json")).expect("data/giving.json");
    LANGS.map(|lang| {
        let fold = |words: &J| words.as_array().into_iter().flatten().filter_map(J::as_str).map(|w| madad_core::text::fold(w, lang.tag())).collect();
        d[lang.tag()].as_object().into_iter().flatten().map(|(name, words)| (name.clone(), fold(words))).collect()
    })
});

/// One side of the call where it stands in a text, and how: "ہم" and "ہمیں" are not the same place.
#[derive(Clone, PartialEq, Eq, Debug)]
struct Person {
    at: usize,
    name: &'static str,
    form: Form,
    side: Option<Side>,
}

#[derive(Clone, Copy, PartialEq, Eq, Debug)]
enum Form {
    Does,
    From,
    To,
    /// Whose it is, or behind an Arabic verb whom it is done to.
    Of,
    /// The Arabic end "نا": "وافقنا" is what we did, "رسومنا" is ours.
    DoesOrOf,
}

impl Form {
    fn is_like(self, other: Self) -> bool {
        let open = |one: Self, two: Self| one == Self::DoesOrOf && [Self::Does, Self::Of].contains(&two);
        self == other || open(self, other) || open(other, self)
    }
}

struct Reader<'a> {
    toks: &'a [Token],
    /// The words, without what is one piece with them behind a short stroke ("'ll"), and that.
    words: Vec<(&'a str, &'a str)>,
    lists: &'a Lists,
}

impl Reader<'_> {
    fn len(&self) -> usize {
        self.words.len()
    }

    fn side_of_the_call(&self, k: usize) -> Option<&'static str> {
        if self.is("us", k) || self.is("our", k) { Some("us") } else { (self.is("you", k) || self.is("yours", k)).then_some("you") }
    }

    fn is(&self, list: &str, k: usize) -> bool {
        self.words.get(k).is_some_and(|(word, _)| self.lists[list].contains(*word))
    }

    /// Whether one of these is a part of the word.
    fn has_part(&self, list: &str, word: &str) -> bool {
        self.lists[list].iter().any(|part| word.contains(part.as_str()))
    }

    fn is_number(&self, k: usize) -> bool {
        self.words.get(k).is_some_and(|(word, _)| word.contains(|c: char| c.is_ascii_digit()))
    }

    /// What the one who does it does.
    fn side(&self, k: usize) -> Option<Side> {
        if self.is("gives", k) { Some(Gives) } else { self.is("gets", k).then_some(Gets) }
    }

    fn party(&self, k: usize, side: Side) -> Option<Party> {
        let word = self.words.get(k).filter(|_| !self.is_number(k))?.0;
        let person = self.side_of_the_call(k).or_else(|| self.lists.get("they").is_some_and(|list| list.contains(word)).then_some("they"));
        Some(Party { at: k, name: person.unwrap_or(word).to_string(), is_person: person.is_some(), side })
    }
}

/// "We pay", "we were paid", "you owe us", "5000 from Khalid to Omar".
fn english(r: &Reader) -> Vec<Party> {
    let is_the = |k: &usize| r.is("the", *k);
    let is_person = |k: usize| r.is("us", k) || r.is("you", k);
    // "Our company" is us.
    let of = |k: usize| if k > 0 && (r.is("our", k - 1) || r.is("yours", k - 1)) { k - 1 } else { k };
    let is_whose = |k: usize| r.is("our", k) || r.is("yours", k);
    let is_giving = (0..r.len()).any(|k| r.side(k).is_some());
    let soon = |k: usize, word: &str| (k + 1..(k + 5).min(r.len())).find(|at| r.words[*at].0 == word);
    // "I'll get you a quote", "we'll get it to you" and "I take 10% off" give something, "I'll get back to you" and "it takes 10 days" nothing.
    let what = |k: usize, side: Side| {
        if r.is("take", k) {
            return if soon(k, "off").is_some() { Some(Gives) } else { soon(k, "from").map(|_| Gets) };
        }
        let is_nothing = ["to", "back", "in"].iter().any(|word| r.words.get(k + 1).is_some_and(|(next, _)| next == word));
        if r.is("get", k) && !is_nothing && (is_person(k + 1) || soon(k, "to").is_some_and(|to| is_person(to + 1))) {
            return Some(Gives);
        }
        (!is_nothing || !r.is("get", k) && !r.is("return", k)).then_some(side)
    };
    let mut all = Vec::new();
    for k in 0..r.len() {
        // "Get paid" is one thing that is done.
        let is_helper = r.is("done_to", k) && r.side(k + 1) == Some(Gives) && !r.words[k + 1].0.ends_with("ing");
        if let Some(side) = r.side(k).filter(|_| !is_helper).and_then(|side| what(k, side)) {
            let is_done_to = |at: usize| r.is("done_to", at) || ["re", "m"].contains(&r.words[at].1);
            let is_between = |at: usize| r.is("between", at) || r.is("done_to", at) || r.words[at].0.ends_with("ly");
            let is_ing = r.words[k].0.ends_with("ing");
            let turned = !is_ing && (k > 0 && is_done_to(k - 1) || k > 1 && is_between(k - 1) && is_done_to(k - 2));
            let mut by = k;
            while by > 0 && is_between(by - 1) {
                by -= 1;
            }
            if by > 0 && !r.is("end", by - 1) {
                all.extend(r.party(of(by - 1), if turned { side.other() } else { side }));
            }
            // "Pay us", "pay the client 5000", "charge us". What is given is nobody: "get your 5000 back", "pay our invoice".
            let to = (k + 1..r.len()).find(|at| !is_the(at)).unwrap_or(k + 1);
            let is_for = |to: usize| side == Gives && (r.is_number(to + 1) || is_whose(to) && r.is_number(to + 2));
            let who = r.party(to, side.other()).filter(|who| who.is_person && !is_whose(to) || is_for(to));
            all.extend(who.filter(|_| !turned));
        }
        let side = match r.words[k].0 {
            "from" | "by" => Gives,
            "to" => Gets,
            _ => continue,
        };
        let to = (k + 1..r.len()).find(|at| !is_the(at)).unwrap_or(k + 1);
        if is_giving && r.side(to).is_none() {
            all.extend(r.party(of(to), side));
        }
    }
    all
}

/// An Arabic word without "and" and "then", which are one piece with it, and that without a letter of the future or of today in front.
fn arabic_word<'a>(r: &'a Reader, k: usize) -> (&'a str, &'a str) {
    let word = r.words[k].0;
    let bare = word.strip_prefix(['و', 'ف']).filter(|rest| rest.chars().count() >= 2).unwrap_or(word);
    let deed = |rest: &&str| rest.chars().count() >= 4 && rest.starts_with(['ن', 'ت', 'ا']);
    (bare, bare.strip_prefix(['س', 'ح', 'ب', 'ه']).filter(deed).unwrap_or(bare))
}

fn is_giving_arabic(r: &Reader, bare: &str) -> Option<Side> {
    let is = |list: &str| r.has_part(list, bare);
    if is("gets") || is("gets_begin") { Some(Gets) } else { is("gives").then_some(Gives) }
}

/// Who does it by the form of the word: "ندفع", "وافقتم", "ستدفعون", "سأدفع", and whose it is: "رسومنا". Many things begin like a deed
/// ("تركيب"), so of a "you" that is alone only the ones in the list count. "ادفع" may be "pay!", and "أرسل" is "I send" and "he sent".
fn arabic_doer(r: &Reader, k: usize) -> Option<(&'static str, Form)> {
    let (bare, rest) = arabic_word(r, k);
    let (is_giving, is_future) = (is_giving_arabic(r, bare).is_some(), rest != bare && bare.starts_with('س'));
    let letters = rest.chars().count();
    if letters < 4 || rest.starts_with("ال") || [bare, rest].iter().any(|word| r.lists["no_deed"].contains(*word)) {
        return None;
    }
    if rest.ends_with("نا") {
        return Some(("us", Form::DoesOrOf));
    }
    if rest.ends_with("تم") {
        return Some(("you", Form::Does));
    }
    if rest.ends_with("كم") && !is_giving && !is_future {
        return Some(("you", Form::Of));
    }
    let is_i = || is_future || r.toks[k].text.trim_start_matches(['و', 'ف']).starts_with('أ') && is_giving && !r.has_part("to_whom", rest);
    let is_many = || ["ون", "وا", "ين"].iter().any(|end| rest.ends_with(end));
    match rest.chars().next()? {
        'ن' => Some(("us", Form::Does)),
        'ت' if is_giving || is_future || is_many() || r.lists["you_verbs"].contains(rest) => Some(("you", Form::Does)),
        'ا' if is_i() => Some(("us", Form::Does)),
        _ => None,
    }
}

/// Who gives and who gets by the end of an Arabic word: "أعطيتك", "أعطيتني", "نعطيكم", "تعطوننا".
fn arabic_ends(word: &str) -> Option<(Option<&'static str>, &'static str)> {
    let (rest, to) = [("ونا", "us"), ("نا", "us"), ("ني", "us"), ("كم", "you"), ("ك", "you")].into_iter().find_map(|(end, to)| Some((word.strip_suffix(end)?, to)))?;
    let by = match rest.strip_prefix(['س', 'ح', 'ب']).unwrap_or(rest).chars().next()? {
        'ن' => Some("us"),
        'ت' => Some("you"),
        _ if to == "you" && (rest.ends_with('ت') || rest.ends_with("نا")) => Some("us"),
        _ if to == "us" && (rest.ends_with('ت') || rest.ends_with("تم")) => Some("you"),
        _ => None,
    };
    // "أعطينا" is "we gave".
    (word.ends_with("كم") || word.ends_with('ك') || word.ends_with("ني") || by.is_some()).then_some((by, to))
}

/// A person that is one piece with a small word: "لنا", "عليكم", "منك".
fn arabic_with(r: &Reader, list: &str, k: usize) -> Option<&'static str> {
    let bare = arabic_word(r, k).0;
    // "عليّ" is "on me" and "على" only "on".
    if list == "from" && r.is("on", k) && r.toks[k].text.trim_end_matches('\u{651}').ends_with('ي') {
        return Some("us");
    }
    let person = |rest: &str| ["us", "you"].into_iter().find(|name| r.lists[*name].contains(rest));
    r.lists[list].iter().find_map(|with| person(bare.strip_prefix(with.as_str())?))
}

/// "تدفعون", "دفعوا لنا", "لنا عليكم", "على العميل للمقاول".
fn arabic(r: &Reader) -> Vec<Party> {
    let mut all = Vec::new();
    for k in 0..r.len() {
        let party = |name: &str, is_person: bool, side: Side| Party { at: k, name: name.to_string(), is_person, side };
        let bare = arabic_word(r, k).0;
        // "The price for you" and "on you" is the same: nobody gives anything there.
        let is_price = (k.saturating_sub(4)..k).any(|at| r.is("price", at));
        if let Some(name) = arabic_with(r, "from", k) {
            all.extend((!is_price).then(|| party(name, true, Gives)));
        } else if let Some(name) = arabic_with(r, "to", k) {
            all.extend((!is_price).then(|| party(name, true, Gets)));
        } else if let Some(side) = is_giving_arabic(r, bare) {
            if let Some((by, to)) = arabic_ends(bare).filter(|_| r.has_part("to_whom", bare)) {
                all.push(party(to, true, Gets));
                all.extend(by.map(|by| party(by, true, Gives)));
                continue;
            }
            // "خالد دفع لعمر", "دفع خالد لعمر".
            for at in [k.checked_sub(1), Some(k + 1)].into_iter().flatten().filter(|at| !r.is_number(*at)) {
                let thing = r.words.get(at).map(|(word, _)| word.strip_prefix("ال").unwrap_or(word));
                all.extend(thing.map(|thing| party(thing, false, side)));
            }
            all.extend(arabic_doer(r, k).map(|(name, _)| party(name, true, side)));
        } else if let Some(thing) = bare.strip_prefix("لل").or(bare.strip_prefix('ل')).filter(|thing| thing.chars().count() >= 3) {
            all.push(party(thing, false, Gets));
        } else if r.lists["from"].contains(bare) || r.lists["to"].contains(bare) {
            let side = if r.lists["from"].contains(bare) { Gives } else { Gets };
            let thing = r.words.get(k + 1).filter(|_| !r.is_number(k + 1)).map(|(word, _)| word.strip_prefix("ال").unwrap_or(word));
            all.extend(thing.map(|thing| party(thing, false, side)));
        }
    }
    all
}

/// Where the part of an Urdu sentence begins in which this word stands.
fn urdu_part(r: &Reader, k: usize) -> usize {
    (1..=k).rev().find(|at| r.is("end", at - 1) || r.toks[*at].gap.contains(['،', '۔', '؟', ',', '.', '?'])).unwrap_or(0)
}

/// "میں" is "I" and "in": it is "I" at the beginning, before "نے", or with a verb that only "I" has: "دوں", "سکتا ہوں".
fn urdu_me(r: &Reader, k: usize) -> bool {
    let is_i_do = |at: usize| r.is("i_do", at) || r.is("am", at) && ["تا", "تی", "ہا", "ہی", "کا", "کی"].iter().any(|end| r.words[at - 1].0.ends_with(end));
    let is_first = || (urdu_part(r, k)..k).all(|at| r.is("opens", at));
    r.is("me", k) && (is_first() || r.is("by", k + 1) || (k + 1..r.len()).take_while(|at| urdu_part(r, *at) <= k).any(is_i_do))
}

/// "آپ ہمیں دیں گے", "آپ کو ہم دیں گے", "آپ پر ہمارے 5000 ریال ہیں", "خالد نے عمر کو دیے".
fn urdu(r: &Reader) -> Vec<Party> {
    let mut all = Vec::new();
    let is_somebody = |k: usize| r.side_of_the_call(k).is_some();
    let begins = |k: usize| urdu_me(r, k) || (r.is("us", k) || r.is("you", k)) && !["to", "from", "of"].iter().any(|list| r.is(list, k + 1));
    // The word behind somebody that says what they do. "کر دیں" is only "do it".
    let deed = |k: usize| (k + 1..r.len()).take_while(|at| !begins(*at)).find(|at| r.side(*at).is_some() && !r.is("helps", at - 1));
    let is_must = |at: usize| (r.is("must", at) || r.is("must", at + 1)) && !r.is("for", at + 1) && !r.is("for", at + 2);
    let is_to = |k: usize| r.is("to_us", k) || r.is("to_you", k) || r.is("to", k + 1);
    for k in 0..r.len() {
        // "آپ کو 5000 دینے ہیں" is "you have to give", and "آپ کو ہمیں 5000 دینے ہیں" too: the first one has to, when nobody else does it.
        let to = |k: usize| {
            let does_somebody = |at: usize| (urdu_part(r, at)..at).any(|k| begins(k) || r.is("by", k + 1));
            let is_first = !(urdu_part(r, k)..k).any(|at| is_to(at) && at + 1 != k);
            let gives = |at: usize| r.side(at) == Some(Gives) && is_must(at) && !does_somebody(at) && is_first;
            if deed(k).is_some_and(gives) { Gives } else { Gets }
        };
        for (list, name) in [("to_us", "us"), ("to_you", "you")] {
            all.extend(r.is(list, k).then(|| Party { at: k, name: name.to_string(), is_person: true, side: to(k) }));
        }
        let side = if r.is("to", k + 1) {
            Some(to(k))
        } else if r.is("from", k + 1) || r.is("of", k + 1) && r.is("from", k + 2) {
            // "آپ سے بات" is nothing that is given.
            (is_somebody(k) && (r.words[k + 1].0 != "سے" || deed(k).is_some_and(|at| r.side(at) == Some(Gets)))).then_some(Gives)
        } else if begins(k) || r.is("by", k + 1) {
            deed(k).and_then(|at| r.side(at))
        } else {
            None
        };
        if urdu_me(r, k) {
            all.extend(side.map(|side| Party { at: k, name: "us".to_string(), is_person: true, side }));
        } else {
            all.extend(side.and_then(|side| r.party(k, side)));
        }
    }
    all
}

/// The two sides of the call in the order in which a text names them, and what they do there.
fn persons(r: &Reader, lang: Lang, parties: &[Party]) -> Vec<Person> {
    let side = |at: usize| {
        let mut sides = parties.iter().filter(|who| who.at == at && who.is_person).map(|who| who.side);
        let first = sides.next()?;
        sides.all(|side| side == first).then_some(first)
    };
    let mut all: Vec<Person> = Vec::new();
    for at in 0..r.len() {
        let one = |(name, form): (&'static str, Form)| Person { at, name, form, side: side(at) };
        if lang == Lang::En {
            all.extend(r.side_of_the_call(at).map(|name| one((name, Form::Does))));
        } else if lang == Lang::Ur {
            let to = [("to_us", "us"), ("to_you", "you")].into_iter().find(|(list, _)| r.is(list, at)).map(|(_, name)| (name, Form::To));
            let is_of = || r.is("of", at + 1) || r.is("our", at) || r.is("yours", at);
            let form = if r.is("to", at + 1) { Form::To } else if r.is("from", at + 1) { Form::From } else if is_of() { Form::Of } else { Form::Does };
            all.extend(to.or_else(|| r.side_of_the_call(at).or(urdu_me(r, at).then_some("us")).map(|name| (name, form))).map(one));
        } else if let Some(found) = arabic_with(r, "from", at).map(|name| (name, Form::From)).or(arabic_with(r, "to", at).map(|name| (name, Form::To))) {
            all.push(one(found));
        } else {
            let (bare, rest) = arabic_word(r, at);
            let alone = [("we", "us"), ("you_do", "you")].into_iter().find(|(list, _)| r.lists[*list].contains(bare)).map(|(_, name)| (name, Form::Does));
            // "سنرسلكم", "ستعطوننا": both in one word.
            let is_deed = rest != bare && bare.starts_with('س') || r.has_part("to_whom", bare);
            if let Some((Some(by), to)) = arabic_ends(bare).filter(|_| is_deed) {
                let name = |name: &str| if name == "us" { "us" } else { "you" };
                all.push(Person { at, name: name(by), form: Form::Does, side: None });
                all.push(Person { at, name: name(to), form: Form::Of, side: None });
                continue;
            }
            let Some(found) = alone.or_else(|| arabic_doer(r, at)).map(one) else { continue };
            // "نحن ندفع" is one.
            let is_same = |last: &&mut Person| last.name == found.name && last.at + 1 == at && r.lists[if last.name == "us" { "we" } else { "you_do" }].contains(arabic_word(r, last.at).0);
            match all.last_mut().filter(is_same) {
                Some(last) => *last = found,
                None => all.push(found),
            }
        }
    }
    all
}

/// Whether somebody stands in the place of somebody else, or does the opposite. `None`: the two cannot be held against each other so.
fn is_another(one: (&Reader, &[Person]), other: (&Reader, &[Person]), lang: Lang) -> Option<bool> {
    let (in_one, in_other) = (one.1, other.1);
    if in_one.is_empty() || in_one.len() != in_other.len() || !in_one.iter().zip(in_other).all(|(a, b)| a.form.is_like(b.form)) {
        return None;
    }
    let is_known = |(a, b): (&Person, &Person)| a.side.is_some() && b.side.is_some();
    // In English the place alone says who does it: "when can you deliver to us" is "when can we have it from you", and "invoice" stands
    // between both.
    let count = |all: &[Person]| all.iter().filter(|who| who.name == "us").count();
    if lang == Lang::En && in_one.len() > 1 && count(in_one) == count(in_other) && !in_one.iter().zip(in_other).all(is_known) {
        let between = |r: &Reader, all: &[Person]| {
            let words = r.words[all[0].at + 1..all[1].at].iter().map(|(word, _)| word.to_string());
            words.filter(|word| word.chars().count() > 2 && !["between", "the", "together"].iter().any(|list| r.lists[*list].contains(word))).collect::<HashSet<_>>()
        };
        if in_one[0].name != in_other[0].name && between(one.0, in_one).is_disjoint(&between(other.0, in_other)) {
            return Some(false);
        }
    }
    let differs = |(a, b): (&Person, &Person)| {
        let is_opposite = a.side.is_some() && b.side.is_some() && a.side != b.side;
        (a.name != b.name) != is_opposite
    };
    Some(in_one.iter().zip(in_other).any(differs))
}

fn reader(text: &Text) -> Reader<'_> {
    let words = text.toks.iter().map(|t| t.word.split_once(['\'', '’']).unwrap_or((&t.word, ""))).collect();
    Reader { toks: &text.toks, words, lists: &LISTS[text.lang as usize] }
}

fn parties(text: &Text) -> Vec<Party> {
    match text.lang {
        Lang::En => english(&reader(text)),
        Lang::Ar => arabic(&reader(text)),
        Lang::Ur => urdu(&reader(text)),
        _ => Vec::new(),
    }
}

/// Whether a text says who gives or gets anything, or names a side of the call at all.
pub(crate) fn says_who(text: &Text) -> bool {
    let parties = parties(text);
    text.lang != Lang::UrLatn && (!parties.is_empty() || !persons(&reader(text), text.lang, &parties).is_empty())
}

/// Whether two translations of a line say the opposite about who gives and who gets. Where they name the same number of people in the same
/// way, person by person. Else when somebody who only gives in one of them only gets in the other, or somebody else gives. Of things and
/// names both have to change: "the client pays the contractor".
pub(crate) fn are_opposite(one: &Text, other: &Text) -> bool {
    if one.lang == Lang::UrLatn {
        return false;
    }
    let (in_one, in_other) = (parties(one), parties(other));
    let sides = |all: &[Party], name: &str| all.iter().filter(|who| who.name == name).map(|who| who.side).collect::<Vec<_>>();
    let is_turned = |who: &&Party| {
        let there = sides(&in_other, &who.name);
        !there.is_empty() && !there.contains(&who.side) && sides(&in_one, &who.name).iter().all(|side| *side == who.side)
    };
    let turned: Vec<&Party> = in_one.iter().filter(is_turned).collect();
    let things: HashSet<&str> = turned.iter().filter(|who| !who.is_person).map(|who| who.name.as_str()).collect();
    if things.len() > 1 {
        return true;
    }
    let (r, r_other) = (reader(one), reader(other));
    let (people, people_other) = (persons(&r, one.lang, &in_one), persons(&r_other, one.lang, &in_other));
    if let Some(is_another) = is_another((&r, &people), (&r_other, &people_other), one.lang) {
        return is_another;
    }
    let is_somebody_else = |side: Side| {
        let of = |all: &[Party]| {
            let mut names: Vec<String> = all.iter().filter(|who| who.is_person && who.side == side).map(|who| who.name.clone()).collect();
            names.dedup();
            names
        };
        let (one, other) = (of(&in_one), of(&in_other));
        let shares = one.iter().any(|name| other.contains(name));
        !one.is_empty() && !other.is_empty() && (!shares || one.len() == other.len() && one != other)
    };
    turned.iter().any(|who| who.is_person) || is_somebody_else(Gives) || is_somebody_else(Gets)
}
