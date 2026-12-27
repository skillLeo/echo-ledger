//! What a question is about, read from its words. A question is understood as a whole or not at all: one word that no form explains can
//! make it another question, and then the answer is "I am not sure".

use std::collections::HashSet;

use madad_core::key_facts::{Fact, guess_lang, read};
use madad_core::text::arabic_letters;
use madad_say::Names;

use crate::forms::{self, Meaning, Sort, Span, Who};
use crate::input::{By, Named, Question};
use crate::table::{Word, forms as word_forms, plain, table, words_of};

pub(crate) enum About {
    /// No question that these facts can answer: an offer, small talk, a question about a limit. Nothing is shown, whatever is known.
    Nothing,
    /// A question that is not understood to its last word, or about something that is not known here. With the things it names, as in
    /// `Asked`: our user may read what is known about them.
    Unknown(Vec<Vec<usize>>),
    Asked(Asked),
}

/// A question that is one of the forms.
pub(crate) struct Asked {
    pub meaning: Meaning,
    /// Whose words, when the question says it.
    pub by: Option<By>,
    /// Each entry is one thing the question names, as places in the list of things: more than one when two things have the same name.
    pub named: Vec<Vec<usize>>,
    /// The thing whose price the first one may be part of.
    pub whole: Option<Vec<usize>>,
}

/// Something a question can be about, with everything people say for it.
#[derive(Clone)]
pub(crate) struct Thing {
    names: Vec<Name>,
}

#[derive(Clone)]
struct Name {
    words: Vec<String>,
    /// In Arabic it has to stand there with its "the": كم الموقع asks for the price of the website, and كم موقع for a number of them.
    the: bool,
}

impl Thing {
    pub fn new<'a>(names: &'a Names, words: impl Iterator<Item = &'a String>) -> Thing {
        let all = [&names.en, &names.ar, &names.ur].into_iter().flatten().chain(words);
        let name = |n: &String| {
            let words = words_of(n);
            let the = words.first().is_some_and(|w| has_the(&w.plain)) || (words.len() == 1 && names.ar.as_ref().is_some_and(|ar| ar == n));
            Name { words: words.iter().map(|w| without_the(&w.plain)).collect(), the }
        };
        Thing { names: all.map(name).filter(|n| !n.words.is_empty()).collect() }
    }

    /// Does this text name it?
    pub fn is_in(&self, text: &str) -> bool {
        !named(&words_of(text), &[self]).is_empty()
    }
}

/// Who the other side of this call is, by name.
#[derive(Clone)]
pub(crate) struct Contact {
    /// The words of each way to say it that nobody else in the file has, the longest first.
    names: Vec<Vec<String>>,
}

impl Contact {
    /// None when no name is marked, or more than one: nobody knows then who is in this call.
    pub fn of(all: &[Named]) -> Option<Contact> {
        let whole = |named: &Named| -> Vec<Vec<String>> {
            let names = [&named.names.en, &named.names.ar, &named.names.ur].into_iter().flatten();
            names.map(|name| words_of(name).into_iter().map(|w| w.plain).collect()).filter(|words: &Vec<String>| !words.is_empty()).collect()
        };
        let mut marked = all.iter().filter(|named| named.contact);
        let (Some(contact), None) = (marked.next(), marked.next()) else { return None };
        let others: Vec<Vec<String>> = all.iter().filter(|named| !named.contact).flat_map(whole).collect();
        let mut names = whole(contact);
        // "James" and "Mr Carter" for James Carter. A company has one name.
        if contact.kind == "person" {
            let parts: Vec<Vec<String>> = names.iter().filter(|name| name.len() > 1).flat_map(|name| [vec![name[0].clone()], vec![name[name.len() - 1].clone()]]).collect();
            names.extend(parts);
        }
        // James Carter and his colleague James Lee: "James" alone can be both.
        names.retain(|name| !others.iter().any(|other| other.windows(name.len()).any(|part| part == name)));
        names.sort_by_key(|name| std::cmp::Reverse(name.len()));
        (!names.is_empty()).then_some(Contact { names })
    }

    /// The words of the question with "they" in the place of this name, in each way that the forms have for it. The name stands there once
    /// and as a word of its own: لجيمس is "to James".
    fn as_they(&self, words: &[Word], langs: &[&str], things: &[(usize, usize, Vec<usize>)]) -> Vec<Vec<Word>> {
        let is = |w: &Word, name: &String, last: bool| w.plain == *name || (last && w.plain.strip_suffix("'s") == Some(name));
        let at = |name: &Vec<String>, i: usize| {
            let n = name.len();
            words.len() >= i + n && name.iter().zip(&words[i..]).enumerate().all(|(k, (part, w))| is(w, part, k + 1 == n) && (k == 0 || !w.pause))
        };
        // "The Harbor Foods website" is a thing, also when Harbor Foods is the other side.
        let free = |i: usize, name: &Vec<String>| !things.iter().any(|thing| i < thing.1 && thing.0 < i + name.len());
        let Some((mut from, mut to)) = self.names.iter().find_map(|name| (0..words.len()).find(|i| at(name, *i) && free(*i, name)).map(|i| (i, i + name.len()))) else { return Vec::new() };
        let owns = words[to - 1].plain.ends_with("'s");
        // "Mr Carter", "James sahab"
        let found = table().find(langs, words);
        let titles = found.get("title").map(Vec::as_slice).unwrap_or_default();
        if from > 0 && !words[from].pause && titles.iter().any(|t| t == &[from - 1]) {
            from -= 1;
        }
        if to < words.len() && !words[to].pause && titles.iter().any(|t| t == &[to]) {
            to += 1;
        }
        let they: &[&str] = match (langs[0], owns) {
            ("ar", _) => &["العميل"],
            ("ur", _) => &["client"],
            // "James's offer", and "the price for James's website"
            (_, true) => &["their", "the"],
            _ => &["they"],
        };
        let whole = |they: &&str| {
            let one = |w: &Word| Word { plain: w.plain.clone(), forms: w.forms.clone(), ..*w };
            let stands_in = Word { plain: plain(they), forms: word_forms(&plain(they)), end: words[to - 1].end, ..words[from] };
            words[..from].iter().map(one).chain([stands_in]).chain(words[to..].iter().map(one)).collect()
        };
        they.iter().map(whole).collect()
    }
}

/// The word without the Arabic "the": الموقع is موقع.
fn without_the(word: &str) -> String {
    word.strip_prefix("ال").filter(|w| w.chars().count() > 1).unwrap_or(word).to_string()
}

/// الموقع, للموقع, بالموقع and والموقع
fn has_the(word: &str) -> bool {
    let of = |w: &str| ["ال", "لل", "بال", "كال"].iter().any(|the| w.strip_prefix(the).is_some_and(|rest| rest.chars().count() > 1));
    arabic_letters(word) && (of(word) || word.strip_prefix(['و', 'ف']).is_some_and(of))
}

fn languages(q: &Question) -> Vec<&'static str> {
    let code = if q.lang.is_empty() { guess_lang(q.text) } else { q.lang };
    match code.split(['-', '_']).next().unwrap_or_default() {
        "ar" => vec!["ar", "en"],
        "ur" => vec!["ur", "ur-Latn", "en"],
        _ => vec!["en"],
    }
}

pub(crate) fn about(q: &Question, things: &[&Thing], contact: Option<&Contact>) -> About {
    let langs = languages(q);
    let words = words_of(q.text);
    let all = table().find(&langs, &words);
    let is = |list: &str| all.get(list).is_some_and(|found| !found.is_empty());
    // First of all, and the same for everybody: nothing may tell that there is a limit, or that there is none.
    if words.is_empty() || is("limit") {
        return About::Nothing;
    }
    let facts = read(q.text, Some(langs[0]));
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
    }
    // The bare price is not what they ask for, and our user would read it as the answer.
    if is("tax") {
        return About::Unknown(Vec::new());
    }
    let named = named(&words, things);
    let look = q.look.filter(|_| q.by == By::Them);
    let unknown = || {
        // "Deal?" waits for a yes of our user. As a word of a question it does not: "what is our deal for the app?"
        if look.is_some() && is("closing") && !is("asking") {
            return About::Nothing;
        }
        let mut all: Vec<Vec<usize>> = Vec::new();
        for (_, _, thing) in &named {
            if !all.contains(thing) {
                all.push(thing.clone());
            }
        }
        // What the web can answer is not about what the file has.
        About::Unknown(if look.is_some_and(|l| l.answer_from == "web") { Vec::new() } else { all })
    };
    if look.is_some_and(|l| !matches!(l.time.as_str(), "" | "now") || !l.new_topics.is_empty()) {
        return unknown();
    }
    let asked = asked(q.by, &langs, &words, &named, &facts).or_else(|| {
        // Our user says "James", and the forms know "they". The other side can speak of somebody else with that name.
        let read = contact.filter(|_| q.by == By::Me)?.as_they(&words, &langs, &named);
        read.iter().find_map(|words| asked(q.by, &langs, words, &self::named(words, things), &facts))
    });
    asked.map_or_else(unknown, About::Asked)
}

/// The question, when all of its words fit one form.
fn asked(by: By, langs: &[&str], words: &[Word], named: &[(usize, usize, Vec<usize>)], facts: &[Fact]) -> Option<Asked> {
    let places: Vec<Span<usize>> = named.iter().enumerate().map(|(what, n)| Span { from: n.0, to: n.1, what }).collect();
    let meaning = forms::read(by, langs, words, &places, &values(words, facts))?;
    let things: Vec<Vec<usize>> = meaning.things.iter().flatten().map(|n| named[*n].2.clone()).collect();
    // The website and the site are one thing.
    let twice = things.len() == 2 && things[0] == things[1];
    (!things.is_empty() && !twice).then_some(Asked { by: who(by, meaning.who)?, meaning, whole: meaning.whole.map(|n| named[n].2.clone()), named: things })
}

/// Whose words are asked for. None: those of somebody who is not in this call, or of this program.
fn who(asks: By, who: Option<Who>) -> Option<Option<By>> {
    match (asks, who) {
        (_, None) => Some(None),
        (asks, Some(Who::I)) => Some(Some(asks)),
        (By::Them, Some(Who::You)) => Some(Some(By::Me)),
        (By::Me, Some(Who::They)) => Some(Some(By::Them)),
        (By::Me, Some(Who::You)) | (By::Them, Some(Who::They)) => None,
    }
}

/// The values in the question: "didn't we say 4,000?" A small number counts something ("3 logos"), and 2024 is a year: those are words
/// that no form explains.
fn values(words: &[Word], facts: &[Fact]) -> Vec<Span<Sort>> {
    let mut out: Vec<Span<Sort>> = Vec::new();
    for f in facts {
        let what = match f.kind.as_str() {
            "amount" | "percent" => Sort::Money,
            "number" if f.unit.is_none() && f.value.num().is_some_and(|n| n >= 100.0 && !(1900.0..=2100.0).contains(&n)) => Sort::Money,
            "date" | "weekday" | "month" => Sort::Day,
            _ => continue,
        };
        let inside = |w: &Word| (w.start as i64) < f.end && f.start < w.end as i64;
        let Some(from) = words.iter().position(inside) else { continue };
        let to = from + words[from..].iter().take_while(|w| inside(w)).count();
        match out.iter_mut().find(|o| o.from == from) {
            Some(o) if o.to < to => *o = Span { from, to, what },
            Some(_) => {}
            None => out.push(Span { from, to, what }),
        }
    }
    out
}

/// Where things are named, the longest name first: "mobile app" is not "app". Several things with the same name stay together.
fn named(words: &[Word], things: &[&Thing]) -> Vec<(usize, usize, Vec<usize>)> {
    // Most things are not in the question: their first word tells it at once.
    let here: HashSet<&str> = words.iter().flat_map(|w| &w.forms).map(String::as_str).collect();
    let is = |w: &Word, name: &str| w.forms.iter().any(|f| f == name);
    let at = |name: &Name, i: usize| {
        let n = name.words.len();
        words.len() >= i + n && (!name.the || has_the(&words[i].plain)) && name.words.iter().zip(&words[i..]).enumerate().all(|(n, (part, w))| is(w, part) && (n == 0 || !w.pause))
    };
    let mut all: Vec<(usize, usize, Vec<usize>)> = Vec::new();
    for (n, thing) in things.iter().enumerate() {
        for name in thing.names.iter().filter(|n| here.contains(n.words[0].as_str())) {
            for i in (0..words.len()).filter(|i| at(name, *i)) {
                let span = (i, i + name.words.len());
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
        if out.iter().all(|o| a.1 <= o.0 || o.1 <= a.0) {
            out.push(a);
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

    fn of(things: &[Thing], text: &str) -> Vec<Vec<usize>> {
        named(&words_of(text), &things.iter().collect::<Vec<_>>()).into_iter().map(|n| n.2).collect()
    }

    #[test]
    fn the_longest_name_wins_and_the_same_name_stays_together() {
        let things = [thing(&["app"]), thing(&["mobile app"]), thing(&["app"])];
        assert_eq!(of(&things, "what about the mobile app?"), [vec![1]]);
        assert_eq!(of(&things, "the app"), [vec![0, 2]]);
        assert_eq!(of(&things, "the app and the mobile app"), [vec![0, 2], vec![1]]);
        assert!(of(&things, "apple").is_empty());
    }

    #[test]
    fn many_of_a_thing_are_not_the_thing() {
        assert!(of(&[thing(&["logo"])], "how many logos").is_empty());
        let site = [thing(&["الموقع"])];
        for one in ["كم الموقع؟", "للموقع", "والموقع", "بالموقع", "وللموقع"] {
            assert_eq!(of(&site, one), [vec![0]], "{one}");
        }
        assert!(of(&site, "كم موقع").is_empty());
        // A name that has its "the" in the second word.
        assert_eq!(of(&[thing(&["دفعة الشعار"])], "متى دفعة الشعار؟"), [vec![0]]);
    }

    #[test]
    fn a_small_number_and_a_year_are_no_values() {
        let of = |text: &str| values(&words_of(text), &read(text, Some("en"))).len();
        assert_eq!((of("4,000 for the website"), of("50 percent"), of("300 riyals"), of("15 January")), (1, 1, 1, 1));
        assert_eq!((of("3 logos"), of("the website in 2024"), of("two websites")), (0, 0, 0));
    }

    #[test]
    fn whose_words_are_asked_for() {
        assert_eq!(who(By::Them, Some(Who::I)), Some(Some(By::Them)));
        assert_eq!(who(By::Them, Some(Who::You)), Some(Some(By::Me)));
        assert_eq!(who(By::Them, Some(Who::They)), None);
        assert_eq!(who(By::Me, Some(Who::They)), Some(Some(By::Them)));
        assert_eq!(who(By::Me, Some(Who::You)), None);
        assert_eq!(who(By::Me, None), Some(None));
    }
}
