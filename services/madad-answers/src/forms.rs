//! `data/forms.json`: the forms of a question that gets an answer. A question is understood only as a whole: a word that no form
//! explains can change what is asked ("the second website", "in 2024", "before"), so then it is not understood at all.

use std::collections::{BTreeMap, HashMap};
use std::sync::OnceLock;

use serde::Deserialize;

use crate::input::By;
use crate::table::{Word, plain};

/// What is asked for.
#[derive(Clone, Copy, PartialEq, Eq, Deserialize)]
#[serde(rename_all = "lowercase")]
pub(crate) enum Want {
    /// What was agreed or said, whatever it is.
    Any,
    Price,
    Day,
    Length,
    /// On which day it was agreed.
    Agreed,
    /// Is it part of the price?
    Included,
}

/// Which time the question names.
#[derive(Clone, Copy, PartialEq, Eq)]
pub(crate) enum Time {
    Call,
    Last,
}

/// Whose words, seen from the one who asks.
#[derive(Clone, Copy, PartialEq, Eq, Deserialize)]
#[serde(rename_all = "lowercase")]
pub(crate) enum Who {
    I,
    You,
    They,
}

/// What a value in the question is: "didn't we say 4,000?"
#[derive(Clone, Copy, PartialEq, Eq)]
pub(crate) enum Sort {
    Money,
    Day,
}

/// A place in the question that the words of the forms do not know: words `from..to`.
#[derive(Clone, Copy)]
pub(crate) struct Span<T> {
    pub from: usize,
    pub to: usize,
    pub what: T,
}

/// A question that was understood to its last word.
#[derive(Clone, Copy, PartialEq, Eq)]
pub(crate) struct Meaning {
    pub want: Want,
    /// It asks for what was said, so the day in the answer may have passed.
    pub past: bool,
    pub who: Option<Who>,
    pub time: Option<Time>,
    pub per: Option<&'static str>,
    pub value: Option<Sort>,
    /// One or two of the things that were given to [`read`].
    pub things: [Option<usize>; 2],
    /// The thing whose price the other one may be part of, when the question names it.
    pub whole: Option<usize>,
}

// ---------------------------------------------------------------- the file

type ByLang<T> = BTreeMap<String, T>;
type Lists = BTreeMap<String, Vec<String>>;

#[derive(Deserialize)]
struct File {
    fine: ByLang<Vec<String>>,
    just: ByLang<Vec<String>>,
    times: Times,
    per: BTreeMap<String, ByLang<Vec<String>>>,
    who: ByLang<Whose>,
    head: ByLang<Vec<String>>,
    tail: ByLang<Vec<String>>,
    groups: ByLang<Lists>,
    forms: Vec<FormOf>,
}

#[derive(Deserialize)]
struct Times {
    call: ByLang<Vec<String>>,
    last: ByLang<Vec<String>>,
}

#[derive(Deserialize)]
struct Whose {
    i: Vec<String>,
    you: Vec<String>,
    they: Vec<String>,
}

#[derive(Deserialize)]
struct FormOf {
    asks: Want,
    #[serde(default)]
    past: bool,
    #[serde(default)]
    per: bool,
    #[serde(default)]
    who: Option<Who>,
    #[serde(default)]
    asker: Option<By>,
    #[serde(flatten)]
    by_lang: ByLang<Vec<String>>,
}

const LANGS: [&str; 3] = ["en", "ar", "ur"];
const PERS: [&str; 5] = ["hour", "day", "week", "month", "year"];

// ---------------------------------------------------------------- the forms, made ready

enum What {
    /// One of these words.
    Words(Vec<u32>),
    Group(usize),
    Thing,
    /// A second thing with و grown onto it.
    AndThing,
    /// The thing whose price another one may be part of.
    Whole,
    Value,
    Who,
    Just,
}

struct Step {
    what: What,
    may_miss: bool,
}

type Pattern = Vec<Step>;

struct Form {
    want: Want,
    past: bool,
    per: bool,
    who: Option<Who>,
    asker: Option<By>,
    steps: Pattern,
    /// What it can begin with: these words, or a thing, a value and the like (`open`).
    begins: Vec<u32>,
    open: bool,
}

#[derive(Clone, Copy)]
enum Effect {
    None,
    Time(Time),
    Per(&'static str),
}

struct Grammar {
    groups: Vec<Vec<Pattern>>,
    /// What may stand anywhere, and what it changes.
    clear: Vec<(Pattern, Effect)>,
    who: Vec<(Pattern, Who)>,
    just: Vec<Pattern>,
    head: Vec<Pattern>,
    tail: Vec<Pattern>,
    forms: Vec<Form>,
}

struct Forms {
    words: HashMap<String, u32>,
    langs: Vec<(&'static str, Grammar)>,
}

fn forms() -> &'static Forms {
    static FORMS: OnceLock<Forms> = OnceLock::new();
    FORMS.get_or_init(|| {
        let file: File = serde_json::from_str(include_str!("../data/forms.json")).expect("data/forms.json is valid");
        let mut words = HashMap::new();
        let langs = LANGS.iter().map(|lang| (*lang, grammar(&file, lang, &mut words))).collect();
        Forms { words, langs }
    })
}

fn grammar(file: &File, lang: &str, words: &mut HashMap<String, u32>) -> Grammar {
    let names: Vec<&String> = file.groups[lang].keys().collect();
    let mut all = |list: &[String]| -> Vec<Pattern> { list.iter().map(|p| pattern(p, &names, words)).collect() };
    let groups: Vec<Vec<Pattern>> = file.groups[lang].values().map(|list| all(list)).collect();
    let mut clear: Vec<(Pattern, Effect)> = all(&file.fine[lang]).into_iter().map(|p| (p, Effect::None)).collect();
    clear.extend(all(&file.times.call[lang]).into_iter().map(|p| (p, Effect::Time(Time::Call))));
    clear.extend(all(&file.times.last[lang]).into_iter().map(|p| (p, Effect::Time(Time::Last))));
    for per in PERS {
        clear.extend(all(&file.per[per][lang]).into_iter().map(|p| (p, Effect::Per(per))));
    }
    let of = &file.who[lang];
    let who = [(&of.i, Who::I), (&of.you, Who::You), (&of.they, Who::They)].into_iter().flat_map(|(list, who)| all(list).into_iter().map(move |p| (p, who))).collect();
    let (just, head, tail) = (all(&file.just[lang]), all(&file.head[lang]), all(&file.tail[lang]));
    let mut out = Grammar { groups, clear, who, just, head, tail, forms: Vec::new() };
    for form in &file.forms {
        for steps in all(form.by_lang.get(lang).map(Vec::as_slice).unwrap_or_default()) {
            let (mut begins, mut open) = (Vec::new(), false);
            out.first(&steps, &mut begins, &mut open);
            // What was agreed or said is always something of the past.
            out.forms.push(Form { want: form.asks, past: form.past || form.asks == Want::Any, per: form.per, who: form.who, asker: form.asker, steps, begins, open });
        }
    }
    out
}

/// `a|b` one of these words, `<x>` a group, `{x}` something that code reads; `?` at the end: it may be missing.
fn pattern(text: &str, groups: &[&String], words: &mut HashMap<String, u32>) -> Pattern {
    let mut id = |w: &str| {
        let next = words.len() as u32;
        *words.entry(plain(w)).or_insert(next)
    };
    let step = |s: &str| {
        let (s, may_miss) = s.strip_suffix('?').map_or((s, false), |s| (s, true));
        let what = match (s.strip_prefix('<').and_then(|s| s.strip_suffix('>')), s) {
            (Some(name), _) => What::Group(groups.iter().position(|g| *g == name).unwrap_or_else(|| panic!("data/forms.json has no group {name}"))),
            (_, "{t}") => What::Thing,
            (_, "{and}") => What::AndThing,
            (_, "{u}") => What::Whole,
            (_, "{v}") => What::Value,
            (_, "{who}") => What::Who,
            (_, "{just}") => What::Just,
            _ if s.contains(['{', '}', '<', '>', '?']) => panic!("data/forms.json: {s} is not known"),
            _ => What::Words(s.split('|').map(&mut id).collect()),
        };
        Step { what, may_miss }
    };
    text.split_whitespace().map(step).collect()
}

impl Grammar {
    /// Collects what these steps can begin with. True when all of them may be missing.
    fn first(&self, steps: &[Step], words: &mut Vec<u32>, open: &mut bool) -> bool {
        for step in steps {
            // Every way has to be looked at, also after one that can be empty.
            let mut empty = false;
            match &step.what {
                What::Words(any) => words.extend(any),
                What::Group(g) => self.groups[*g].iter().for_each(|p| empty |= self.first(p, words, open)),
                What::Who => self.who.iter().for_each(|p| empty |= self.first(&p.0, words, open)),
                What::Just => self.just.iter().for_each(|p| empty |= self.first(p, words, open)),
                What::Thing | What::AndThing | What::Whole | What::Value => *open = true,
            }
            if !empty && !step.may_miss {
                return false;
            }
        }
        true
    }
}

// ---------------------------------------------------------------- reading a question

/// The question as the forms see it.
struct Text {
    /// The word, and the word without what has grown onto it.
    ids: Vec<Vec<u32>>,
    /// A sentence ended before this word.
    stops: Vec<bool>,
    /// و has grown onto this word.
    and: Vec<bool>,
    things: Vec<Option<(usize, usize)>>,
    values: Vec<Option<(usize, Sort)>>,
    /// What may stand anywhere, by the word it begins with.
    clear: Vec<Vec<(usize, Effect)>>,
}

/// How far a question was read, and what it said until there.
#[derive(Clone, Copy, PartialEq, Eq)]
struct State {
    at: usize,
    /// Inside of one form, that never goes over the end of a sentence.
    inside: bool,
    who: Option<Who>,
    time: Option<Time>,
    per: Option<&'static str>,
    value: Option<Sort>,
    things: [Option<usize>; 2],
    whole: Option<usize>,
}

impl State {
    fn to(self, at: usize) -> State {
        State { at, inside: true, ..self }
    }

    /// None when the question has already said something else.
    fn with(self, effect: Effect) -> Option<State> {
        match effect {
            Effect::None => Some(self),
            Effect::Time(t) => self.time.is_none_or(|o| o == t).then_some(State { time: Some(t), ..self }),
            Effect::Per(p) => self.per.is_none_or(|o| o == p).then_some(State { per: Some(p), ..self }),
        }
    }

    fn valued(self, sort: Sort) -> Option<State> {
        self.value.is_none().then_some(State { value: Some(sort), ..self })
    }

    fn named(self, thing: usize) -> Option<State> {
        let place = self.things.iter().position(Option::is_none).filter(|_| self.whole != Some(thing) && !self.things.contains(&Some(thing)))?;
        let mut things = self.things;
        things[place] = Some(thing);
        Some(State { things, ..self })
    }
}

/// The steps that come after a group.
struct Rest<'a> {
    steps: &'a [Step],
    next: Option<&'a Rest<'a>>,
}

/// More ways than this to read one question: it is not clear.
const MOST_STATES: usize = 200;

/// No question that is one form is longer than this.
const MOST_WORDS: usize = 60;

fn add(out: &mut Vec<State>, s: State) {
    if !out.contains(&s) && out.len() < MOST_STATES {
        out.push(s);
    }
}

impl Grammar {
    /// Every way to go on after `steps`.
    fn run(&self, text: &Text, steps: &[Step], rest: Option<&Rest>, s: State, out: &mut Vec<State>) {
        let Some((step, after)) = steps.split_first() else {
            return match rest {
                Some(r) => self.run(text, r.steps, r.next, s, out),
                None => add(out, s),
            };
        };
        if step.may_miss {
            self.run(text, after, rest, s, out);
        }
        if s.at >= text.ids.len() || (s.inside && text.stops[s.at]) {
            return;
        }
        if s.inside {
            for (to, effect) in &text.clear[s.at] {
                s.to(*to).with(*effect).into_iter().for_each(|s| self.run(text, steps, rest, s, out));
            }
        }
        let on = Rest { steps: after, next: rest };
        let thing = text.things[s.at];
        let next = match &step.what {
            What::Words(any) => text.ids[s.at].iter().any(|id| any.contains(id)).then(|| s.to(s.at + 1)),
            What::Group(g) => {
                self.groups[*g].iter().for_each(|p| self.run(text, p, Some(&on), s, out));
                None
            }
            What::Who if s.who.is_none() => {
                self.who.iter().for_each(|(p, who)| self.run(text, p, Some(&on), State { who: Some(*who), ..s }, out));
                None
            }
            What::Who => None,
            What::Just => {
                let now = s.with(Effect::Time(Time::Call));
                now.into_iter().for_each(|s| self.just.iter().for_each(|p| self.run(text, p, Some(&on), s, out)));
                None
            }
            What::Thing => thing.and_then(|(to, n)| s.to(to).named(n)),
            What::AndThing => thing.filter(|_| text.and[s.at]).and_then(|(to, n)| s.to(to).named(n)),
            What::Whole => thing.filter(|(_, n)| s.whole.is_none() && !s.things.contains(&Some(*n))).map(|(to, n)| State { whole: Some(n), ..s.to(to) }),
            What::Value => text.values[s.at].and_then(|(to, sort)| s.to(to).valued(sort)),
        };
        next.into_iter().for_each(|s| self.run(text, after, rest, s, out));
    }

    /// Everything that can be reached over these patterns, in any order and any number.
    fn reach(&self, text: &Text, from: Vec<State>, over: &[Pattern], values: bool) -> Vec<State> {
        let mut all = from;
        let mut n = 0;
        while let Some(s) = all.get(n).copied() {
            n += 1;
            let Some(clear) = text.clear.get(s.at) else { continue };
            let mut next = Vec::new();
            over.iter().for_each(|p| self.run(text, p, None, s, &mut next));
            next.extend(clear.iter().filter_map(|(to, effect)| s.to(*to).with(*effect)));
            next.extend(text.values[s.at].filter(|v| values && v.1 == Sort::Money).and_then(|(to, sort)| s.to(to).valued(sort)));
            next.into_iter().for_each(|s| add(&mut all, State { inside: false, ..s }));
        }
        all
    }

    fn text(&self, words: &[Word], ids: Vec<Vec<u32>>, things: &[Span<usize>], values: &[Span<Sort>]) -> Text {
        let mut text = Text {
            ids,
            stops: words.iter().map(|w| w.stop).collect(),
            and: words.iter().map(|w| w.plain.starts_with('و')).collect(),
            things: vec![None; words.len()],
            values: vec![None; words.len()],
            clear: (0..words.len()).map(|_| Vec::new()).collect(),
        };
        things.iter().for_each(|t| text.things[t.from] = Some((t.to, t.what)));
        values.iter().for_each(|v| text.values[v.from] = Some((v.to, v.what)));
        for at in 0..words.len() {
            let start = State { at, inside: false, who: None, time: None, per: None, value: None, things: [None; 2], whole: None };
            let mut found = Vec::new();
            for (pattern, effect) in &self.clear {
                let mut ends = Vec::new();
                self.run(&text, pattern, None, start, &mut ends);
                found.extend(ends.into_iter().map(|e| (e.at, *effect)));
            }
            text.clear[at] = found;
        }
        text
    }

    fn read(&self, text: &Text, asker: By) -> Vec<Meaning> {
        let start = State { at: 0, inside: false, who: None, time: None, per: None, value: None, things: [None; 2], whole: None };
        let mut out = Vec::new();
        for s in self.reach(text, vec![start], &self.head, false).into_iter().filter(|s| s.at < text.ids.len()) {
            let open = text.things[s.at].is_some() || text.values[s.at].is_some();
            let fits = |f: &&Form| f.asker.is_none_or(|a| a == asker) && ((open && f.open) || text.ids[s.at].iter().any(|id| f.begins.contains(id)));
            for form in self.forms.iter().filter(fits) {
                let mut ends = Vec::new();
                self.run(text, &form.steps, None, s, &mut ends);
                ends.iter_mut().for_each(|e| e.inside = false);
                for e in self.reach(text, ends, &self.tail, true).into_iter().filter(|e| e.at == text.ids.len()) {
                    // A question for a month needs its month, and nobody asks for a day or a length "a month".
                    let per = if form.per { e.per.is_some() } else { e.per.is_none() || matches!(form.want, Want::Any | Want::Price) };
                    let m = Meaning { want: form.want, past: form.past, who: form.who.or(e.who), time: e.time, per: e.per, value: e.value, things: e.things, whole: e.whole };
                    if per && !out.contains(&m) {
                        out.push(m);
                    }
                }
            }
        }
        out
    }
}

/// What the question means. None when a word is left over, or when it can mean two things.
pub(crate) fn read(asker: By, langs: &[&str], words: &[Word], things: &[Span<usize>], values: &[Span<Sort>]) -> Option<Meaning> {
    if words.len() > MOST_WORDS {
        return None;
    }
    let f = forms();
    let mut all: Vec<Meaning> = Vec::new();
    for (lang, grammar) in f.langs.iter().filter(|(lang, _)| langs.contains(lang)) {
        let ids: Vec<Vec<u32>> = words.iter().map(|w| spellings(w, lang).iter().filter_map(|s| f.words.get(*s)).copied().collect()).collect();
        // Most of what people say has a word that no form has: it is out before anything is tried.
        let known = |i: usize| !ids[i].is_empty() || things.iter().any(|t| (t.from..t.to).contains(&i)) || values.iter().any(|v| (v.from..v.to).contains(&i));
        if !(0..words.len()).all(known) {
            continue;
        }
        let text = grammar.text(words, ids, things, values);
        for m in grammar.read(&text, asker) {
            if !all.contains(&m) {
                all.push(m);
            }
        }
    }
    (all.len() == 1).then(|| all[0])
}

/// The word as it stands there, and without the little that can grow onto it and changes nothing: "what's", "وكم". Never "I'll" or
/// "you'd": those ask for something else.
fn spellings<'a>(word: &'a Word, lang: &str) -> Vec<&'a str> {
    let w = word.plain.as_str();
    let short = if w.is_ascii() { ["'s", "'m", "'re", "'ve"].iter().find_map(|end| w.strip_suffix(end)) } else { w.strip_prefix(['و', 'ف']).filter(|rest| lang == "ar" && !rest.is_empty()) };
    std::iter::once(w).chain(short).collect()
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::table::words_of;

    /// "x" is the only thing, "y" the second one.
    fn of(lang: &str, text: &str) -> Option<Meaning> {
        let words = words_of(text);
        let things: Vec<Span<usize>> =
            (0..words.len()).filter_map(|i| ["x", "y"].iter().position(|t| words[i].plain.trim_start_matches('و') == *t).map(|what| Span { from: i, to: i + 1, what })).collect();
        read(By::Them, &[lang], &words, &things, &[])
    }

    #[test]
    fn a_question_is_understood_to_its_last_word_or_not_at_all() {
        let m = of("en", "So, how much is the x now?").unwrap();
        assert!(m.want == Want::Price && m.things == [Some(0), None] && m.time.is_none() && m.who.is_none());
        for other in
            ["How much is the second x?", "How much was the x before?", "How much is the x for the y?", "How many x did we agree on?", "How much is it?", "How much x?", "What I'll offer for the x?"]
        {
            assert!(of("en", other).is_none(), "{other}");
        }
        assert!(of("ar", "كم x؟").is_some() && of("ar", "كم x قبل؟").is_none());
        assert!(of("ur", "x کتنے کا ہے؟").is_some() && of("ur", "پہلے x کتنے کا تھا؟").is_none());
        let long = |n: usize| format!("How much is the x {}?", "please ".repeat(n));
        assert!(of("en", &long(50)).is_some() && of("en", &long(100_000)).is_none());
    }

    #[test]
    fn who_and_when_are_part_of_the_question() {
        let m = of("en", "What did you say last time for the x?").unwrap();
        assert!(m.want == Want::Any && m.who == Some(Who::You) && m.time == Some(Time::Last));
        let m = of("en", "What did I just say for the x?").unwrap();
        assert!(m.who == Some(Who::I) && m.time == Some(Time::Call));
        assert!(of("en", "What did we just agree last time for the x?").is_none(), "two times");
        let m = of("en", "How much is the x a month?").unwrap();
        assert!(m.per == Some("month"));
        assert!(of("en", "How much is the x a month a year?").is_none(), "two of them");
        assert!(of("en", "When is the x a month?").is_none());
        assert!(of("en", "What am I paying for the x?").is_none() && of("en", "What am I paying a month for the x?").is_some());
    }

    #[test]
    fn a_form_never_goes_over_the_end_of_a_sentence() {
        assert!(of("en", "Okay. How much is the x? I forgot.").is_some());
        assert!(of("en", "The x, how much is it?").is_some());
        assert!(of("en", "The x. How much is it?").is_none());
    }

    #[test]
    fn two_things_are_two_different_ones() {
        assert!(of("en", "What did we agree for the x and the y?").is_some_and(|m| m.things == [Some(0), Some(1)]));
        assert!(of("en", "What did we agree for the x and the x?").is_none());
        assert!(of("ar", "كم اتفقنا على x وy؟").is_some_and(|m| m.things == [Some(0), Some(1)]));
        assert!(of("ar", "كم اتفقنا على x y؟").is_none());
    }

    #[test]
    fn every_language_has_every_kind_of_form() {
        for (lang, g) in &forms().langs {
            for want in [Want::Any, Want::Price, Want::Day, Want::Length, Want::Agreed, Want::Included] {
                assert!(g.forms.iter().any(|f| f.want == want), "{lang}");
            }
            for who in [Who::I, Who::You, Who::They] {
                assert!(g.forms.iter().any(|f| f.who == Some(who)), "{lang}");
            }
        }
    }
}
