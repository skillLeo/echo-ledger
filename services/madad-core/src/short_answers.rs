//! Short answers that hold a yes word and a no word: "yeah, no", طبعًا لا and جی بالکل نہیں are a no, "no problem", ما في مشكلة and
//! کوئی مسئلہ نہیں are a yes, and "ok نہیں" nobody can know. `data/short_answers.json` has the sure ones; every other answer with both is
//! [`Short::Ask`]: a red mark, and never a yes. The server reads the same table with the same rules (`ShortAnswers.php`).

use std::collections::HashSet;
use std::ops::Range;
use std::sync::OnceLock;

use serde_json::Value as J;

use crate::data::{number_words, strings};
use crate::key_facts::{LANGS, guess_lang, language, read as facts};
use crate::text::{Token, tokens};

/// `data/short_answers.json`: the sure forms, and the answers that every reader is held to.
pub const SHORT_ANSWERS: &str = include_str!("../data/short_answers.json");

/// The longest form of the lists, in words.
const LONGEST: usize = 6;

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Short {
    Yes,
    No,
    /// It holds a yes and a no, and nobody can know which of them is meant.
    Ask,
    /// "Why not": a yes to a question ([`asks_for_yes`]), and behind anything else a question of its own.
    WhyNot,
    /// "Absolutely not an issue", جی بالکل نہیں آئیں گے: the sentence of the no goes on. Its yes word is no yes, and it is no sure no either.
    GoesOn,
}

/// What an answer says, and which words say it.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Said {
    pub value: Short,
    pub words: Range<usize>,
}

/// Forms by their folded words.
type Forms = HashSet<Vec<String>>;

struct Lists {
    beside: Forms,
    yes: Forms,
    no: Forms,
    /// A no also when its sentence goes on behind it.
    goes_on: Forms,
    why_not: Forms,
    /// Words of a yes, words of a no, and "no objection", "no worries", which are neither.
    yes_words: Forms,
    /// The yes words that count in a longer line too. The others are a yes only when the line is nothing else.
    sure_yes: Forms,
    no_words: Forms,
    neither: Forms,
    /// "I", "we": they begin a sentence of their own behind a no.
    speakers: HashSet<String>,
    /// A "no" that may stand inside a yes.
    inside: HashSet<String>,
    /// Without one of these a line has nothing that this reader has to look at.
    needed: HashSet<String>,
    /// "Is", "can", هل, کیا: how a question begins that a yes answers. "What", "when" and a کیا further on ask for something else.
    asks: HashSet<String>,
    asks_what: HashSet<String>,
}

fn table() -> &'static J {
    static TABLE: OnceLock<J> = OnceLock::new();
    TABLE.get_or_init(|| serde_json::from_str(SHORT_ANSWERS).expect("data/short_answers.json is valid JSON"))
}

/// The lists for one language, with the words of all others: one line often mixes them.
fn lists(lang: &str) -> &'static Lists {
    static ALL: OnceLock<[Lists; 4]> = OnceLock::new();
    let all = ALL.get_or_init(|| LANGS.map(Lists::new));
    let own = |lang: &str| LANGS.iter().position(|known| *known == lang);
    &all[own(lang).or_else(|| own("en")).unwrap_or(0)]
}

impl Lists {
    fn new(lang: &str) -> Self {
        let (own, shared) = (table(), number_words());
        let meaning = &shared["meaning"];
        let not_in = strings(&shared["not_in"][lang]);
        let words = |phrase: &String| tokens(phrase, lang).into_iter().map(|token| token.word).collect::<Vec<_>>();
        let known = |list: &J| strings(list).into_iter().filter(|phrase| !not_in.contains(phrase)).collect::<Vec<_>>();
        // Nothing is left out here: لا is "bring" in Urdu, but an Arabic line that is called Urdu says no with it.
        let all = |lists: &J| LANGS.iter().flat_map(|lang| strings(&lists[*lang])).collect::<Vec<_>>();
        let beside: Forms = all(&own["beside"]).iter().map(words).filter(|words| !words.is_empty()).collect();
        let forms = |phrases: Vec<String>| -> Forms { phrases.iter().map(|phrase| without(&beside, &words(phrase))).filter(|words| !words.is_empty()).collect() };
        let singles = |phrases: Vec<String>| -> HashSet<String> { phrases.iter().filter_map(|phrase| words(phrase).into_iter().next()).collect() };
        let goes_on = forms(all(&own["forms"]["no_goes_on"]));
        let no: Forms = forms(all(&own["forms"]["no"])).union(&goes_on).cloned().collect();
        let no_words = forms([known(&meaning["answer"]["no"]), all(&own["words"]["no"])].concat());
        let inside = singles(strings(&own["inside"]["words"]));
        // A yes that holds none of them is found by the reader of the whole line, and so is a no without a yes.
        let (yes, why_not) = (forms(all(&own["forms"]["yes"])), forms(all(&own["forms"]["why_not"])));
        let is_without = |form: &&Vec<String>| !form.iter().any(|word| inside.contains(word));
        let first = [&yes, &no, &why_not, &no_words].into_iter().flatten().filter(is_without).filter_map(|form| form.first().cloned());
        let needed = first.chain(inside.iter().cloned()).collect();
        let asks = singles(strings(&meaning["answer_asks"]["words"]));
        // Not the words of all languages: the Arabic "who" is written like an Urdu "in".
        let what = [lang, "en"].iter().flat_map(|lang| strings(&meaning["answer_short"]["question"][*lang])).collect();
        Lists {
            sure_yes: forms(known(&meaning["answer"]["yes"])),
            yes_words: forms([known(&meaning["answer"]["yes"]), known(&meaning["answer_short"]["words"]), all(&own["words"]["yes"])].concat()),
            neither: forms([known(&meaning["answer"]["not a no"]), known(&meaning["answer_never_mind"]["words"])].concat()),
            speakers: singles(all(&own["goes_on"])),
            asks_what: singles(what),
            beside,
            yes,
            no,
            goes_on,
            why_not,
            no_words,
            inside,
            needed,
            asks,
        }
    }

    fn any(&self) -> [&Forms; 6] {
        [&self.yes, &self.no, &self.why_not, &self.yes_words, &self.no_words, &self.neither]
    }

    /// Whether these words hold a yes and whether they hold a no. `with_forms`: "absolutely not" is a no there, and its "absolutely" no yes.
    fn holds(&self, words: &[String], apart: &[bool], with_forms: bool) -> (bool, bool) {
        let is_in = |forms: &[&Forms], at: &Range<usize>| forms.iter().any(|forms| forms.contains(&words[at.clone()]));
        let has_no = |at: &Range<usize>| words[at.clone()].iter().any(|word| self.inside.contains(word));
        // "Yes. No. Objection." holds a no, and no "no objection".
        let is_one = |at: &Range<usize>| !apart[at.start + 1..at.end].contains(&true) || !has_no(at);
        let is_yes = |at: &Range<usize>| is_one(at) && (is_in(&[&self.yes_words, &self.why_not], at) || with_forms && is_in(&[&self.yes], at));
        // "Yeah no problem" is no "yeah no".
        let is_cut = |at: &Range<usize>| (at.start + 1..at.end).any(|from| (at.end + 1..=words.len().min(from + LONGEST)).any(|to| has_no(&(from..to)) && is_yes(&(from..to))));
        let is_no = |at: &Range<usize>| is_in(&[&self.no_words], at) || with_forms && is_in(&[&self.no], at) && !is_cut(at);
        let (mut has, mut at) = ((false, false), 0);
        while at < words.len() {
            let kinds = |at: &Range<usize>| [is_yes(at), is_no(at), is_one(at) && is_in(&[&self.neither], at)];
            let longest = (at + 1..=words.len().min(at + LONGEST)).rev().map(|to| (to, kinds(&(at..to)))).find(|(_, kinds)| kinds.contains(&true));
            let (to, [yes, no, _]) = longest.unwrap_or((at + 1, [false; 3]));
            has = (has.0 || yes, has.1 || no && !yes);
            at = to;
        }
        has
    }

    /// What these words answer, and whether they hold only one of the two: then the reader of the whole line knows it already.
    fn answer(&self, words: &[String], apart: &[bool]) -> Option<(Short, bool)> {
        let covered = |forms: &[&Forms]| reached(words, 0..words.len(), forms).last() == Some(&words.len());
        let (has_yes, has_no) = self.holds(words, apart, false);
        let (yes, no) = (covered(&[&self.yes, &self.yes_words]), covered(&[&self.no, &self.no_words]));
        match (yes, no) {
            (true, true) => Some((Short::Ask, false)),
            (_, true) => Some((Short::No, !has_yes && !covered(&[&self.no]))),
            (true, _) => Some((Short::Yes, !words.iter().any(|word| self.inside.contains(word)))),
            _ if covered(&[&self.why_not]) => Some((Short::WhyNot, false)),
            _ if covered(&[&self.yes, &self.yes_words, &self.why_not]) => Some((Short::Yes, false)),
            _ => match self.holds(words, apart, true) {
                (true, true) => Some((Short::Ask, false)),
                _ if has_yes && has_no => Some((Short::Ask, false)),
                // "Yes, no objection."
                (is_yes, _) => is_yes.then_some((Short::Yes, true)),
            },
        }
    }
}

impl Lists {
    /// Whether this yes is one only because words were left out or a pause was not looked at: "No, sir, problem" is no "no problem", and
    /// کیوں بھائی، نہیں no "why not". "No, no problem" holds one whose words stand together. `apart`: something stands before this word.
    fn is_torn(&self, value: Short, words: &[String], apart: &[bool], within: &Range<usize>) -> bool {
        if !matches!(value, Short::Yes | Short::WhyNot) {
            return false;
        }
        let has_no = |at: &Range<usize>| words[at.clone()].iter().any(|word| self.inside.contains(word));
        let is_form = |at: &Range<usize>| [&self.yes, &self.yes_words, &self.why_not].iter().any(|forms| forms.contains(&words[at.clone()]));
        let parts = within.clone().flat_map(|from| (from + 2..=within.end.min(from + LONGEST)).map(move |to| from..to));
        let (torn, together): (Vec<_>, Vec<_>) = parts.filter(|at| has_no(at) && is_form(at)).partition(|at| apart[at.start + 1..at.end].contains(&true));
        torn.iter().any(|one| !together.iter().any(|other| other.start >= one.start && other.end <= one.end))
    }
}

/// Whether a pause stands inside these words, which are a yes only together: "No. Problem is the price."
pub fn is_apart(toks: &[Token], lang: &str) -> bool {
    toks.iter().skip(1).any(|token| pause(&token.gap) != Pause::None) && toks.iter().any(|token| lists(language(lang)).inside.contains(&token.word))
}

/// The places among these words that rows of forms lead to, in their order, the first one too.
fn reached(words: &[String], within: Range<usize>, forms: &[&Forms]) -> Vec<usize> {
    let mut is_reached = vec![false; within.len() + 1];
    is_reached[0] = true;
    for at in 0..within.len() {
        if !is_reached[at] {
            continue;
        }
        let from = within.start + at;
        for many in 1..=LONGEST.min(within.end - from) {
            is_reached[at + many] |= forms.iter().any(|forms| forms.contains(&words[from..from + many]));
        }
    }
    (0..is_reached.len()).filter(|at| is_reached[*at]).map(|at| within.start + at).collect()
}

/// Which of these words are left without "sir", "well", يا أخي and صاحب.
fn kept(beside: &Forms, words: &[String]) -> Vec<usize> {
    let (mut out, mut at) = (Vec::new(), 0);
    while at < words.len() {
        let many = (1..=LONGEST.min(words.len() - at)).rev().find(|many| beside.contains(&words[at..at + many]));
        if many.is_none() {
            out.push(at);
        }
        at += many.unwrap_or(1);
    }
    out
}

fn without(beside: &Forms, words: &[String]) -> Vec<String> {
    kept(beside, words).into_iter().map(|at| words[at].clone()).collect()
}

/// How the words on both sides of these signs belong together.
#[derive(Clone, Copy, PartialEq, Eq, PartialOrd, Ord)]
enum Pause {
    None,
    Comma,
    Stop,
}

fn pause(gap: &str) -> Pause {
    if gap.contains(['.', '!', '?', '؟', '۔', ';', '؛', ':', '…', '\n']) {
        Pause::Stop
    } else if gap.contains([',', '،', '—', '–']) || gap.contains(" - ") {
        Pause::Comma
    } else {
        Pause::None
    }
}

fn asks(gap: &str) -> bool {
    gap.contains(['?', '؟'])
}

/// What the line answers, when it holds a yes and a no at the place of an answer. `None`: it holds only one of them there, or none. `tail`:
/// what stands behind the last word.
pub fn read(toks: &[Token], tail: &str, lang: &str) -> Option<Said> {
    let lists = lists(language(lang));
    if !toks.iter().any(|token| lists.needed.contains(&token.word)) {
        return None;
    }
    let all: Vec<String> = toks.iter().map(|token| token.word.clone()).collect();
    let kept = kept(&lists.beside, &all);
    let words: Vec<String> = kept.iter().map(|at| all[*at].clone()).collect();
    let count = words.len();
    // What stands before each word, also around the words that are left out, and behind the last one.
    let gap = |n: usize| {
        let from = if n == 0 { 0 } else { kept[n - 1] + 1 };
        let to = kept.get(n).map_or(toks.len(), |at| at + 1);
        let mut gap = toks[from..to].iter().map(|token| token.gap.as_str()).collect::<Vec<_>>().join(" ");
        if n == count {
            gap.push_str(tail);
        }
        gap
    };
    let gaps: Vec<String> = (0..=count).map(gap).collect();
    let pauses: Vec<Pause> = (0..=count)
        .map(|n| match pause(&gaps[n]) {
            _ if n == 0 || n == count => Pause::Stop,
            // "Yeah, no we can't": the no is an answer, and a sentence begins behind it.
            Pause::None if lists.speakers.contains(&words[n]) && lists.no_words.contains(&words[n - 1..n]) => Pause::Comma,
            pause => pause,
        })
        .collect();
    let of = |at: Range<usize>| kept[at.start]..kept[at.end - 1] + 1;
    if count == 0 {
        return None;
    }
    let apart: Vec<bool> = (0..count).map(|n| n > 0 && (pause(&gaps[n]) != Pause::None || kept[n] != kept[n - 1] + 1)).collect();
    let judged = |(value, is_plain): (Short, bool), at: &Range<usize>| if lists.is_torn(value, &words, &apart, at) { (Short::Ask, false) } else { (value, is_plain) };
    // Nothing but an answer: an engine writes a full stop where it likes, "Yeah. No."
    if !gaps[1..].iter().any(|gap| asks(gap)) && reached(&words, 0..count, &lists.any()).last() == Some(&count) {
        let said = lists.answer(&words, &apart).map(|said| judged(said, &(0..count)));
        return said.filter(|(_, is_plain)| !is_plain).map(|(value, _)| Said { value, words: of(0..count) });
    }
    let mut found: Vec<(Short, bool, Range<usize>)> = Vec::new();
    let mut from = 0;
    while from < count {
        let end = (from + 1..=count).find(|n| pauses[*n] == Pause::Stop).unwrap_or(count);
        if !asks(&gaps[end]) {
            found.extend(at_begin(lists, &words, &apart, &pauses, from..end).map(|(value, is_plain, at)| {
                let (value, is_plain) = judged((value, is_plain), &at);
                (value, is_plain, at)
            }));
            // "Okay, bring it, no no": a no further on is one when it stands there alone.
            let begins: Vec<usize> = (from + 1..end).filter(|n| pauses[*n] != Pause::None).chain([end]).collect();
            let no = |at: Range<usize>| {
                let is_no = reached(&words, at.clone(), &[&lists.no, &lists.no_words]).last() == Some(&at.end);
                let goes_on = || (at.start + 1..=at.end.min(at.start + LONGEST)).any(|to| lists.goes_on.contains(&words[at.start..to]));
                (is_no || goes_on()).then_some((if is_no { Short::No } else { Short::GoesOn }, true, at))
            };
            let behind = found.last().map_or(from, |(_, _, at)| at.end);
            found.extend(begins.windows(2).filter(|at| at[0] >= behind).filter_map(|at| no(at[0]..at[1])));
        }
        from = end;
    }
    // Each part of the line says what it says; a yes here and a no there are both.
    let says = |values: &[Short]| found.iter().any(|(value, ..)| values.contains(value));
    let is_both = says(&[Short::No, Short::GoesOn]) && says(&[Short::Yes, Short::WhyNot]);
    let first = |is: &dyn Fn(Short) -> bool| found.iter().find(|(value, is_plain, _)| !is_plain && is(*value));
    let any = |no: Short| found.iter().find(|(value, ..)| is_both && *value == no);
    let any_no = || any(Short::No).or_else(|| any(Short::GoesOn));
    let (value, is_plain, at) = first(&|value| value == Short::Ask).or_else(|| first(&|value| value != Short::GoesOn)).or_else(|| first(&|_| true)).or_else(any_no)?;
    let value = match value {
        // "Okay, thank you. No, that is all": two answers to two things, and the no counts. A yes behind it may take it back.
        Short::No if *is_plain && !found.iter().any(|(value, _, yes)| matches!(value, Short::Yes | Short::WhyNot) && yes.start >= at.end) => Short::No,
        _ if is_both => Short::Ask,
        // "Sure. I mean, why not."
        Short::WhyNot if says(&[Short::Yes]) => Short::Yes,
        value => *value,
    };
    Some(Said { value, words: of(at.clone()) })
}

/// The answer that this part of a line begins with: up to a pause, "yeah, no, we can't", or a no whose sentence goes on.
fn at_begin(lists: &Lists, words: &[String], apart: &[bool], pauses: &[Pause], part: Range<usize>) -> Option<(Short, bool, Range<usize>)> {
    let from = part.start;
    let places = reached(words, part.clone(), &lists.any());
    let mut end = *places.last()?;
    if end > from && end < part.end && pauses[end] == Pause::None {
        if lists.goes_on.contains(&words[from..end]) {
            // "جی بالکل، نہیں آئیں گے": the comma may be the engine's.
            let is_one = (from + 1..end).all(|n| pauses[n] == Pause::None);
            return Some((if is_one { Short::GoesOn } else { Short::Ask }, false, from..end));
        }
        // "Yeah, absolutely not going to work": the yes in front of it is none.
        let is_yes = |at: usize| lists.holds(&words[from..at], &apart[from..at], true).0;
        if places.iter().any(|at| *at > from && *at < end && lists.goes_on.contains(&words[*at..end]) && is_yes(*at)) {
            return Some((Short::Ask, false, from..end));
        }
        end = places.into_iter().rfind(|n| *n > from && pauses[*n] != Pause::None)?;
    }
    if end == from {
        return None;
    }
    // "We have no problem. The price is not fixed": alone it is a yes, before another sentence nobody knows.
    let is_sure = || reached(words, from..end, &[&lists.yes, &lists.sure_yes]).last() == Some(&end);
    lists.answer(&words[from..end], &apart[from..end]).map(|(value, is_plain)| (value, is_plain || (value == Short::Yes && !is_sure()), from..end))
}

/// [`read`] for a text.
pub fn of(text: &str, lang: Option<&str>) -> Option<Short> {
    let lang = lang.unwrap_or_else(|| guess_lang(text));
    let toks = tokens(text, language(lang));
    let tail: String = text.chars().skip(toks.last()?.end).collect();
    read(&toks, &tail, lang).map(|said| said.value)
}

/// Whether this line asks something that a yes answers: "why not" behind it is one. With a "not" in it nobody knows: "you are not coming?"
pub fn asks_for_yes(text: &str, lang: Option<&str>) -> bool {
    let lang = lang.unwrap_or_else(|| guess_lang(text));
    let lists = lists(language(lang));
    let words = without(&lists.beside, &tokens(text, language(lang)).into_iter().map(|token| token.word).collect::<Vec<_>>());
    let Some((first, rest)) = words.split_first() else { return false };
    let begins = lists.asks.contains(first);
    let asks_what = !begins && lists.asks_what.contains(first) || rest.iter().any(|word| lists.asks_what.contains(word));
    (begins || asks(text)) && !asks_what && !facts(text, Some(lang)).iter().any(|fact| fact.kind == "not")
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn no_form_is_longer_than_the_reader_looks() {
        for lang in LANGS {
            let lists = lists(lang);
            for form in lists.any().into_iter().chain([&lists.beside]).flatten() {
                assert!(form.len() <= LONGEST, "{lang}: {form:?}");
            }
        }
    }
}
