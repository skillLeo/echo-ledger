//! Who gives and who gets: "we were paid", "you owe us", "لنا عليكم", "آپ ہمیں دیں گے". Two translations of one line can say the opposite
//! about it with the same numbers and nearly the same words, and then one of them is wrong. The words are in data/giving.json.

use std::collections::{HashMap, HashSet};
use std::sync::LazyLock;

use serde_json::Value as J;

use crate::content::whose;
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

struct Reader<'a> {
    /// The words, without what is one piece with them behind a short stroke ("'ll"), and that.
    words: Vec<(&'a str, &'a str)>,
    lists: &'a Lists,
}

impl Reader<'_> {
    fn is(&self, list: &str, k: usize) -> bool {
        self.words.get(k).is_some_and(|(word, _)| self.lists[list].contains(*word))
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
        let person = ["us", "you", "they"].into_iter().find(|name| self.lists.get(*name).is_some_and(|list| list.contains(word)));
        Some(Party { name: person.unwrap_or(word).to_string(), is_person: person.is_some(), side })
    }
}

/// "We pay", "we were paid", "you owe us", "5000 from Khalid to Omar".
fn english(r: &Reader) -> Vec<Party> {
    let is_the = |k: &usize| r.is("the", *k);
    let mut all = Vec::new();
    let is_giving = (0..r.words.len()).any(|k| r.side(k).is_some());
    // "Our company" is us.
    let of = |k: usize| if k > 0 && (r.is("our", k - 1) || r.is("yours", k - 1)) { k - 1 } else { k };
    for k in 0..r.words.len() {
        // "Get paid" is one thing that is done.
        let is_helper = r.is("done_to", k) && r.side(k + 1) == Some(Gives) && !r.words[k + 1].0.ends_with("ing");
        if let Some(side) = r.side(k).filter(|_| !is_helper) {
            let is_done_to = |at: usize| r.is("done_to", at) || ["re", "m"].contains(&r.words[at].1);
            let is_ing = r.words[k].0.ends_with("ing");
            let turned = !is_ing && (k > 0 && is_done_to(k - 1) || k > 1 && r.is("between", k - 1) && is_done_to(k - 2));
            let mut by = k;
            while by > 0 && (r.is("between", by - 1) || r.is("done_to", by - 1)) {
                by -= 1;
            }
            if by > 0 && !r.is("end", by - 1) {
                all.extend(r.party(of(by - 1), if turned { side.other() } else { side }));
            }
            // "Pay us", "pay the client 5000", "charge us". What is given is nobody.
            let to = (k + 1..r.words.len()).find(|at| !is_the(at)).unwrap_or(k + 1);
            let who = r.party(to, side.other()).filter(|who| who.is_person || side == Gives && r.is_number(to + 1));
            all.extend(who.filter(|_| !turned));
        }
        let side = match r.words[k].0 {
            "from" | "by" => Gives,
            "to" => Gets,
            _ => continue,
        };
        let to = (k + 1..r.words.len()).find(|at| !is_the(at)).unwrap_or(k + 1);
        if is_giving && r.side(to).is_none() {
            all.extend(r.party(of(to), side));
        }
    }
    all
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

/// "تدفعون", "دفعوا لنا", "لنا عليكم", "على العميل للمقاول".
fn arabic(r: &Reader) -> Vec<Party> {
    let mut all = Vec::new();
    for (k, (word, _)) in r.words.iter().enumerate() {
        let bare = word.strip_prefix(['و', 'ف']).filter(|rest| rest.chars().count() >= 2).unwrap_or(word);
        let person = |rest: &str| ["us", "you"].into_iter().find(|name| r.lists[*name].contains(rest));
        let with = |list: &str| r.lists[list].iter().find_map(|with| person(bare.strip_prefix(with.as_str())?));
        let has = |list: &str| r.lists[list].iter().any(|part| bare.contains(part.as_str()));
        let party = |name: &str, is_person: bool, side: Side| Party { name: name.to_string(), is_person, side };
        if let Some(name) = with("from") {
            all.push(party(name, true, Gives));
        } else if let Some(name) = with("to") {
            all.push(party(name, true, Gets));
        } else if has("gives") || has("gets") || has("gets_begin") {
            let side = if has("gives") { Gives } else { Gets };
            if let Some((by, to)) = arabic_ends(bare).filter(|_| r.lists["to_whom"].iter().any(|part| bare.contains(part.as_str()))) {
                all.push(party(to, true, Gets));
                all.extend(by.map(|by| party(by, true, Gives)));
                continue;
            }
            // "خالد دفع لعمر", "دفع خالد لعمر".
            for at in [k.checked_sub(1), Some(k + 1)].into_iter().flatten().filter(|at| !r.is_number(*at)) {
                let thing = r.words.get(at).map(|(word, _)| word.strip_prefix("ال").unwrap_or(word));
                all.extend(thing.map(|thing| party(thing, false, side)));
            }
            let name = whose(bare).and_then(|who| [("we", "us"), ("you", "you")].into_iter().find(|(name, _)| *name == who));
            all.extend(name.map(|(_, name)| party(name, true, side)));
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

/// "آپ ہمیں دیں گے", "آپ کو ہم دیں گے", "آپ پر ہمارے 5000 ریال ہیں", "خالد نے عمر کو دیے".
fn urdu(r: &Reader) -> Vec<Party> {
    let mut all = Vec::new();
    let is_somebody = |k: usize| r.is("us", k) || r.is("you", k);
    let begins = |k: usize| is_somebody(k) && !["to", "from", "of"].iter().any(|list| r.is(list, k + 1));
    // The word behind somebody that says what they do. "کر دیں" is only "do it".
    let deed = |k: usize| (k + 1..r.words.len()).take_while(|at| !begins(*at)).find(|at| r.side(*at).is_some() && !r.is("helps", at - 1));
    let is_must = |at: usize| (r.is("must", at) || r.is("must", at + 1)) && !r.is("for", at + 1) && !r.is("for", at + 2);
    let does_somebody = (0..r.words.len()).any(|k| begins(k) || r.is("by", k + 1));
    for k in 0..r.words.len() {
        // "آپ کو 5000 دینے ہیں" is "you have to give".
        let to = |k: usize| if !does_somebody && deed(k).is_some_and(|at| r.side(at) == Some(Gives) && is_must(at)) { Gives } else { Gets };
        for (list, name) in [("to_us", "us"), ("to_you", "you")] {
            all.extend(r.is(list, k).then(|| Party { name: name.to_string(), is_person: true, side: to(k) }));
        }
        let side = if r.is("to", k + 1) {
            Some(to(k))
        } else if r.is("from", k + 1) || r.is("of", k + 1) && r.is("from", k + 2) || is_somebody(k) && r.is("from", k + 1) {
            // "آپ سے بات" is nothing that is given.
            (is_somebody(k) && (r.words[k + 1].0 != "سے" || deed(k).is_some_and(|at| r.side(at) == Some(Gets)))).then_some(Gives)
        } else if begins(k) || r.is("by", k + 1) {
            deed(k).and_then(|at| r.side(at))
        } else {
            None
        };
        all.extend(side.and_then(|side| r.party(k, side)));
    }
    all
}

fn parties(text: &Text) -> Vec<Party> {
    let words = text.toks.iter().map(|t| t.word.split_once(['\'', '’']).unwrap_or((&t.word, ""))).collect();
    let reader = Reader { words, lists: &LISTS[text.lang as usize] };
    match text.lang {
        Lang::En => english(&reader),
        Lang::Ar => arabic(&reader),
        Lang::Ur => urdu(&reader),
        _ => Vec::new(),
    }
}

/// Whether a text says who gives or gets anything.
pub(crate) fn says_who(text: &Text) -> bool {
    !parties(text).is_empty()
}

/// Whether two translations of a line say the opposite about who gives and who gets: somebody who only gives in one of them only gets in
/// the other, or it is somebody else who gives. Of things and names both have to change: "the client pays the contractor".
pub(crate) fn are_opposite(one: &Text, other: &Text) -> bool {
    let (one, other) = (parties(one), parties(other));
    let sides = |all: &[Party], name: &str| all.iter().filter(|who| who.name == name).map(|who| who.side).collect::<Vec<_>>();
    let is_turned = |who: &&Party| {
        let there = sides(&other, &who.name);
        !there.is_empty() && !there.contains(&who.side) && sides(&one, &who.name).iter().all(|side| *side == who.side)
    };
    let turned: Vec<&Party> = one.iter().filter(is_turned).collect();
    let names: HashSet<&str> = turned.iter().map(|who| who.name.as_str()).collect();
    let is_somebody_else = |side: Side| {
        let of = |all: &[Party]| {
            let mut names: Vec<String> = all.iter().filter(|who| who.is_person && who.side == side).map(|who| who.name.clone()).collect();
            names.dedup();
            names
        };
        let (one, other) = (of(&one), of(&other));
        let shares = one.iter().any(|name| other.contains(name));
        !one.is_empty() && !other.is_empty() && (!shares || one.len() == other.len() && one != other)
    };
    turned.iter().any(|who| who.is_person) || names.len() > 1 || is_somebody_else(Gives) || is_somebody_else(Gets)
}
