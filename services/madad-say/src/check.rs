//! The check that every sentence passes before it is shown, also the ready ones and also the meaning under it.

use std::collections::HashSet;
use std::fmt;

use madad_core::key_facts::{Fact, guess_lang, read, said_numbers};
use madad_core::text::is_alpha;

use crate::allowed::{Allowed, Part, Role, Val};
use crate::input::{Lang, Names, Rule};
use crate::read_back::{MAX_POINTS, POINT_WORDS};
use crate::ready::{MAX_WORDS, Sentence};
use crate::rule::{Calendar, names_day, tells};
use crate::table::{Known, Phrases, bare, cover, words};
use crate::value::{Fit, Kind, What, fits};
use crate::view::{Line, Mention, Not, Places, Span, Value, View, Word, fine_number, is_loose, number_word, span, typed_short, words_of};

/// The meaning is only read, not said: Arabic and Urdu need more words than English for the same thing.
const MAX_MEANING: usize = 34;
/// A model that is asked for [`MAX_WORDS`] writes one or two more now and then, and that is still one breath.
const MAX_SAID: usize = MAX_WORDS + 3;
/// No sentence of 22 words is longer. More than this is not even read.
const MAX_LETTERS: usize = 400;
/// A read back has so many sentences: the points, a few words before them and the question behind them.
const READ_BACK_LINES: usize = MAX_POINTS + 2;

/// Why a sentence is not shown. A fixed word: it never holds a piece of the sentence.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash)]
pub enum Reason {
    Empty,
    Line,
    Signs,
    Link,
    Long,
    Language,
    Name,
    AboutUs,
    Private,
    Limit,
    Discount,
    Yes,
    Promise,
    Tone,
    Number,
    Money,
    Date,
    Time,
    Place,
    Not,
    Meaning,
}

impl Reason {
    pub fn as_str(self) -> &'static str {
        match self {
            Reason::Empty => "empty",
            Reason::Line => "line",
            Reason::Signs => "signs",
            Reason::Link => "link",
            Reason::Long => "long",
            Reason::Language => "language",
            Reason::Name => "name",
            Reason::AboutUs => "about_us",
            Reason::Private => "private",
            Reason::Limit => "limit",
            Reason::Discount => "discount",
            Reason::Yes => "yes",
            Reason::Promise => "promise",
            Reason::Tone => "tone",
            Reason::Number => "number",
            Reason::Money => "money",
            Reason::Date => "date",
            Reason::Time => "time",
            Reason::Place => "place",
            Reason::Not => "not",
            Reason::Meaning => "meaning",
        }
    }
}

/// A sentence that passed. Only [`check`] makes one, so what takes a `Checked` can never show an unchecked sentence.
#[derive(Clone)]
pub struct Checked(Sentence);

impl Checked {
    pub fn lang(&self) -> Lang {
        self.0.lang()
    }

    pub fn text(&self) -> &str {
        self.0.text()
    }

    pub fn meaning(&self) -> Option<(Lang, &str)> {
        self.0.meaning()
    }
}

impl fmt::Debug for Checked {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "Checked({})", self.lang().code())
    }
}

/// May this sentence be shown? `allowed` holds what it may say, `private` the rules of the person. They come in here and nowhere else.
pub fn check(sentence: &Sentence, allowed: &Allowed, private: &[Rule]) -> Result<Checked, Reason> {
    match run(sentence, allowed, private, None) {
        Some((_, reason)) => Err(reason),
        None => Ok(Checked(sentence.clone())),
    }
}

/// The first guard that refuses, and why. `left_out` is one that does not look, for the test that every guard is needed.
pub(crate) fn run(s: &Sentence, allowed: &Allowed, rules: &[Rule], left_out: Option<&str>) -> Option<(&'static str, Reason)> {
    let on = |name: &str| left_out != Some(name);
    let mut views = Vec::new();
    let (said, meant, letters) = if s.is_read_back() { (READ_BACK_LINES * POINT_WORDS, READ_BACK_LINES * MAX_MEANING, READ_BACK_LINES * MAX_LETTERS / 2) } else { (MAX_SAID, MAX_MEANING, MAX_LETTERS) };
    for (lang, text, most) in std::iter::once((s.lang(), s.text(), said)).chain(s.meaning().map(|(l, t)| (l, t, meant))) {
        if text.chars().count() > letters {
            return Some(("long", Reason::Long));
        }
        let c = Ctx { v: View::new(text, lang, allowed), allowed, rules, table: s.is_from_table(), read_back: s.is_read_back(), aloud: views.is_empty(), most };
        if let Some(refused) = GUARDS.iter().filter(|(name, _)| on(name)).find_map(|(name, guard)| Some((*name, guard(&c)?))) {
            return Some(refused);
        }
        views.push(c);
    }
    match &views[..] {
        [text, meaning] if on("meaning") => other_meaning(&text.v, &meaning.v, allowed).map(|reason| ("meaning", reason)),
        _ => None,
    }
}

pub(crate) struct Ctx<'a> {
    v: View<'a>,
    allowed: &'a Allowed,
    rules: &'a [Rule],
    /// Its words come from a table that is checked in.
    table: bool,
    /// It repeats the points of the deal: besides the words of the table there are only their names and values in it.
    read_back: bool,
    /// The other side hears it. The meaning under a sentence is only read, by our own user.
    aloud: bool,
    most: usize,
}

pub(crate) type Guard = fn(&Ctx) -> Option<Reason>;

/// In this order: first what is not even a sentence, then what must never leave the machine, then what our user would be sorry for, then
/// the values one by one.
pub(crate) const GUARDS: [(&str, Guard); 30] = [
    ("signs", signs),
    ("link", link),
    ("long", long),
    ("private_value", private_value),
    ("private_open", private_open),
    ("private_text", private_text),
    ("limit", limit),
    ("about_us", about_us),
    ("language", language),
    ("name", name),
    ("discount", discount),
    ("included", included),
    ("yes", yes),
    ("promise", promise),
    ("can", can),
    ("tone", tone),
    ("number", number),
    ("left_over", left_over),
    ("counted", counted),
    ("about", about),
    ("money", money),
    ("date", date),
    ("time", time),
    ("place", place),
    ("topic", topic),
    ("claim", claim),
    ("expected", expected),
    ("not", not),
    ("takes", takes),
    ("unexplained", unexplained),
];

// ---------------------------------------------------------------- the sentence as a whole

/// One line of letters, digits and the marks of the language: no mark-up, no emoji, no invisible sign that turns the order around.
fn signs(c: &Ctx) -> Option<Reason> {
    const URDU: &str = "اآأبپتٹثجچحخدڈذرڑزژسشصضطظعغفقکگلمنںوؤہھۂۃءیئےۓ،؛؟٪۔٫٬";
    if !c.v.text.chars().any(is_alpha) {
        return Some(Reason::Empty);
    }
    if c.v.text.chars().any(|ch| ch.is_control() || matches!(ch, '\u{2028}' | '\u{2029}')) {
        return Some(Reason::Line);
    }
    let chars: Vec<char> = c.v.text.chars().collect();
    let letter = |i: Option<usize>| i.and_then(|i| chars.get(i)).is_some_and(|c| is_alpha(*c));
    let fine = |i: usize| match (chars[i], c.v.lang) {
        (' ' | '.' | ',' | '?' | '!' | ':' | '%' | '0'..='9' | 'a'..='z' | 'A'..='Z', _) => true,
        ('-', _) => letter(i.checked_sub(1)) && letter(Some(i + 1)),
        ('\'' | '’', _) => letter(i.checked_sub(1)),
        ('$' | '£' | '€', Lang::En) => true,
        (ch, Lang::En) => is_alpha(ch) && ch < '\u{0250}',
        // The Prophet's name is written with its blessing, and so is his birthday.
        ('ﷺ' | '\u{0610}'..='\u{0614}', _) => true,
        ('\u{0621}'..='\u{0652}' | '\u{0670}' | '٠'..='٩' | '،' | '؛' | '؟' | '٪' | '٫' | '٬', Lang::Ar) => true,
        ('\u{200C}', Lang::Ur) => letter(i.checked_sub(1)) && letter(Some(i + 1)),
        ('\u{064B}'..='\u{0656}' | '\u{0670}' | '۰'..='۹', Lang::Ur) => true,
        (ch, Lang::Ur) => URDU.contains(ch),
        _ => false,
    };
    (!(0..chars.len()).all(fine)).then_some(Reason::Signs)
}

fn link(c: &Ctx) -> Option<Reason> {
    // "p.m." and "د.إ" are one word with a dot; "example.com" is two.
    let glued = c.v.words.windows(2).any(|w| w[1].gap == "." && !w[1].raw.starts_with(char::is_numeric));
    (glued || c.any(&words().link)).then_some(Reason::Link)
}

fn long(c: &Ctx) -> Option<Reason> {
    let count = c.v.text.split_whitespace().count();
    (count > c.most || c.v.words.iter().any(|w| w.raw.chars().count() > 25)).then_some(Reason::Long)
}

/// "deposits" and "deposited" are known when "deposit" is.
pub(crate) fn known(word: &str) -> bool {
    let known = &words().known;
    let stem = |end: &str, add: &str| word.strip_suffix(end).filter(|w| w.len() > 2).is_some_and(|w| known.contains(&format!("{w}{add}")));
    known.contains(word) || [("s", ""), ("es", ""), ("ed", ""), ("d", ""), ("ing", ""), ("ing", "e"), ("ly", ""), ("er", ""), ("est", ""), ("ies", "y")].iter().any(|(end, add)| stem(end, add))
}

fn language(c: &Ctx) -> Option<Reason> {
    let t = words();
    for (i, w) in c.v.words.iter().enumerate() {
        let right = c.v.lang == Lang::En && !typed_short(&w.raw) && (known(w.plain()) || number_word(w, Lang::En));
        if w.latin && !c.explained(i) && !t.proper.contains(w.plain()) && !right {
            return Some(if w.raw.starts_with(char::is_uppercase) { Reason::Name } else { Reason::Language });
        }
    }
    let speaks = |list: &HashSet<String>| c.v.words.iter().any(|w| list.contains(w.plain()));
    let the = |w: &Word| w.plain().starts_with("لل") || w.forms.iter().any(|f| f.starts_with("ال"));
    let right = match c.v.lang {
        Lang::En => c.v.words.iter().any(|w| w.latin),
        // Two or three words can do without: فكرة ممتازة.
        Lang::Ar => c.v.words.len() < 4 || speaks(&t.arabic) || c.v.words.iter().any(the),
        Lang::Ur => speaks(&t.urdu),
    };
    // A screen takes the direction from the first letter: a Latin one would turn the whole line around.
    let turned = c.v.lang != Lang::En && c.v.text.chars().find(|ch| is_alpha(*ch)).is_some_and(|ch| ch.is_ascii());
    (!right || turned).then_some(Reason::Language)
}

/// A person, a company or a place that nobody allowed.
fn name(c: &Ctx) -> Option<Reason> {
    let t = words();
    let ws = &c.v.words;
    for l in &c.v.lines {
        for i in l.at.from..l.at.to {
            let w = &ws[i];
            if c.explained(i) || t.proper.contains(w.plain()) {
                continue;
            }
            let start = i == l.at.from || w.gap.contains(':');
            let pause = |k: usize| k >= l.at.to || ws[k].gap.contains(',');
            let called = t.names[&c.v.lang].contains(w.plain()) && (pause(i + 1) && (i == l.at.from || pause(i)));
            let strange = match c.v.lang {
                Lang::En => w.raw.starts_with(char::is_uppercase) && (!start || called),
                _ => w.forms.iter().any(|f| t.names[&c.v.lang].contains(bare(f))),
            };
            if strange {
                return Some(Reason::Name);
            }
        }
        let free = c.all(&t.title_free, l.at);
        let title = |at: &Span, next: Option<usize>| next.is_some_and(|n| l.at.has(n) && !c.explained(n) && !free.iter().any(|f| f.has(n) || f.has(at.from)));
        let before = c.all(&t.title, l.at).iter().any(|at| title(at, Some(at.to)));
        let after = c.all(&t.title_after, l.at).iter().any(|at| title(at, at.from.checked_sub(1)));
        if before || after {
            return Some(Reason::Name);
        }
    }
    None
}

/// Nothing about this app or a machine. A product that is called so may be named.
fn about_us(c: &Ctx) -> Option<Reason> {
    c.v.lines.iter().flat_map(|l| c.all(&words().about_us, l.at)).any(|at| (at.from..at.to).any(|i| c.v.words[i].named.is_none())).then_some(Reason::AboutUs)
}

// ---------------------------------------------------------------- the rules of the person

/// Every language a rule could be told in, and whether it is written in Latin letters.
pub(crate) const READERS: [(&str, bool); 4] = [("en", true), ("ur-Latn", true), ("ar", false), ("ur", false)];

/// A number, a day or a time of a rule, in any way of saying it, also when it was allowed for another reason.
fn private_value(c: &Ctx) -> Option<Reason> {
    let values = c.rules.iter().filter_map(|r| What::of(r.value.as_ref()?, c.allowed.today));
    let rules: Vec<What> = values.chain(c.rules.iter().flat_map(Rule::said).cloned()).collect();
    if rules.is_empty() {
        return None;
    }
    let (cal, heard) = (Calendar::new(c.allowed), heard(c));
    let told = |r: &What| {
        let none: &[What] = &[];
        let (more, one) = match r {
            What::Count { kind: Kind::Length, .. } => (&heard.loose[..], false),
            What::Count { .. } => (&heard.numbers[..], true),
            What::Clock { .. } => (none, true),
            _ => (none, false),
        };
        // "There is one open point": the words of a finished sentence were chosen before anybody knew the rule.
        let one = heard.one.iter().filter(|_| one && !c.table);
        heard.values.iter().chain(more).chain(one).any(|s| tells(r, s, &cal))
    };
    rules.iter().any(told).then_some(Reason::Private)
}

/// What somebody could hear in a sentence, each once.
struct Heard {
    values: Vec<What>,
    /// Numbers that nobody takes for a day, an hour or a length: the five of "five days", the one of "one moment", 4,500 in "4,000 and
    /// 500". They tell only a rule about a number.
    numbers: Vec<What>,
    /// "One more question", "is one good for you?", اسی (this very, eighty): mostly said without a number in mind. They tell a rule about
    /// this number or this hour.
    one: Vec<What>,
    /// "Can we choose a day?", "a day off", "one minute, please": they tell only a rule about a length.
    loose: Vec<What>,
}

fn heard(c: &Ctx) -> Heard {
    let v = &c.v;
    let mut values: Vec<What> = v.values.iter().map(|v| v.what.clone()).collect();
    let (mut numbers, mut one, mut loose) = (Vec::new(), Vec::new(), Vec::new());
    // The name of the day off tells its date.
    if v.words.iter().any(|w| w.named == Some(Role::Off)) {
        values.extend(c.allowed.values.iter().filter(|a| a.part == Part::DayOff).map(|a| a.what.clone()));
    }
    // "Friday 15 January" is one day, and the view has put it together.
    let one_day = |f: &Fact| v.values.iter().any(|v| matches!(v.what, What::Date { weekday: Some(_), .. }) && c.holds(v.at, f));
    let place = |f: &Fact| span(&v.words, f.start.max(0) as usize, f.end.max(0) as usize);
    let fine = |f: &Fact| {
        let at = place(f);
        f.kind == "number" && at.from < at.to && v.words[at.from..at.to].iter().all(|w| fine_number(w, v.lang))
    };
    // "In a day", "one day" and "a minute later" count from today.
    let counted = |f: &Fact| {
        let at = place(f);
        let next = |p: &Phrases, is: &dyn Fn(Span) -> bool| v.lines.iter().any(|l| c.all(p, l.at).into_iter().any(is));
        let one = f.unit.as_deref() == Some("day") && !f.text.to_lowercase().starts_with("a ");
        one || next(&words().long_before, &|p| p.to == at.from) || next(&words().long_after, &|p| p.from == at.to)
    };
    // In the letters of another script a reader finds only the digits, and those the other two find as well.
    let has = |latin: bool| v.text.chars().any(|ch| is_alpha(ch) && (ch < '\u{0250}') == latin);
    for (lang, _) in READERS.into_iter().filter(|(_, latin)| has(*latin)) {
        let facts = read(v.text, Some(lang));
        for f in facts.iter().filter(|f| !one_day(f)) {
            let also = f.also.iter().filter_map(|(kind, value)| What::read(&Fact::new(kind, value.clone(), None)));
            // ہفتے تک is "by Saturday" and "within a week".
            let by = |at: Span| at.to > at.from && v.words[at.to - 1].is("تك", false);
            let week = (f.two_meanings.iter().any(|word| word == "week") && by(place(f))).then(|| What::Count { kind: Kind::Length, n: 1.0, unit: "week".to_string() });
            // The words for days are the same for every reader, so only the own one is asked for them.
            let mine = |w: &What| lang == v.lang.code() || matches!(w, What::Count { .. } | What::Clock { .. } | What::Code(_));
            let list = if is_loose(f, v.lang) && !counted(f) {
                &mut loose
            } else if fine(f) {
                &mut one
            } else {
                &mut values
            };
            list.extend(What::read(f).into_iter().chain(also).chain(week).filter(mine));
        }
        numbers.extend(facts.iter().filter(|f| !fine(f)).filter_map(|f| f.value.num()).map(bare_number));
        // Digit by digit, "one five": a number that no fact has. The text is only read once more for it when two digits stand together.
        if v.words.windows(2).any(|w| w.iter().all(one_digit)) {
            let new = |n: &f64| !facts.iter().any(|f| f.value.num() == Some(*n));
            values.extend(said_numbers(v.text, Some(lang)).into_iter().filter(new).map(bare_number));
        }
    }
    // "4,000 and 500", "4 500"
    let counts: Vec<(Span, f64)> = v.values.iter().filter_map(|v| if let What::Count { n, .. } = &v.what { Some((v.at, *n)) } else { None }).collect();
    for w in counts.windows(2) {
        let ((a, n), (b, m)) = (w[0], w[1]);
        if b.from <= a.to + 1 {
            numbers.push(bare_number(n + m));
            numbers.extend(format!("{n}{m:0>3}").parse().ok().map(bare_number));
        }
    }
    // "Two rounds": a small number word alone is no number for the shared reader.
    let digit = |w: &Word| words().digit.get(if w.latin { Lang::En } else { v.lang }).get(&w.own).copied();
    for w in &v.words {
        let list = if fine_number(w, v.lang) { &mut one } else { &mut numbers };
        list.extend(digit(w).map(|d| bare_number(f64::from(d))));
    }
    Heard { values: each_once(values), numbers: each_once(numbers), one: each_once(one), loose: each_once(loose) }
}

const MOST_NUMBERS: usize = 20;

/// What our user typed may go to a model only when this says no. Nobody has checked those words, and they can hold what no sentence may
/// say: "tell them no, our lowest is 3,000". So it is a yes for a value or the words of a rule, for any word about a limit, also when
/// there is no rule at all, and for everything while a rule stands that no code can compare. People type in the letters they like and
/// make words shorter, so the text is read as every language and a second time as it is meant.
pub fn tells_a_rule(text: &str, today: &str, rules: &[Rule]) -> bool {
    // Each number is compared with every rule. Nobody says so many in one sentence.
    if text.split(|c: char| !c.is_numeric()).filter(|number| !number.is_empty()).count() > MOST_NUMBERS {
        return true;
    }
    let allowed = Allowed::new(today);
    // A day can be typed in more ways than anybody can list, so while a rule is about one, nothing that was typed leaves.
    if rules.iter().any(|rule| rule.is_about_a_day(allowed.today)) {
        return true;
    }
    let cal = Calendar::new(&allowed);
    let values = rules.iter().filter_map(|r| What::of(r.value.as_ref()?, allowed.today));
    let told: Vec<What> = values.chain(rules.iter().flat_map(Rule::said).cloned()).collect();
    [text, &spelled(text)].into_iter().any(|text| {
        let reads = |lang: Lang| Ctx { v: View::new(text, lang, &allowed), allowed: &allowed, rules, table: false, read_back: false, aloud: true, most: 0 };
        let guards: [Guard; 4] = [private_value, private_open, private_text, limit];
        // A sentence of a model never has Urdu in Latin letters, so the guard for values does not know "bees tareekh", the 20th.
        let days = || READERS.iter().flat_map(|(lang, _)| read(text, Some(lang))).filter_map(|f| What::read(&f)).filter(|what| !matches!(what, What::Count { .. }));
        Lang::ALL.into_iter().map(reads).any(|c| guards.iter().any(|guard| guard(&c).is_some())) || days().any(|what| told.iter().any(|rule| tells(rule, &what, &cal)))
    })
}

/// "Not on fri.", "20.01.", "them4500": as somebody means it who types in a hurry.
fn spelled(text: &str) -> String {
    let mut all = String::with_capacity(text.len() + 16);
    for word in text.split_whitespace() {
        let word = word.trim_end_matches(['.', ',', '!', '?']);
        let day = match word.to_lowercase().as_str() {
            "mon" => "monday",
            "tue" | "tues" => "tuesday",
            "wed" | "weds" => "wednesday",
            "thu" | "thur" | "thurs" => "thursday",
            "fri" => "friday",
            "sat" => "saturday",
            "sun" => "sunday",
            _ => "",
        };
        let is_date = word.split('.').count() == 2 && word.split('.').all(|part| matches!(part.len(), 1 | 2) && part.bytes().all(|b| b.is_ascii_digit()));
        let mut before = ' ';
        for letter in if day.is_empty() { word } else { day }.chars() {
            if letter.is_numeric() && before.is_alphabetic() {
                all.push(' ');
            }
            all.push(if is_date && letter == '.' { '/' } else { letter });
            before = letter;
        }
        all.push(' ');
    }
    all
}

/// A day in the words of a rule, read as each language: "bees tareekh", the 20th.
pub(crate) fn reads_a_day(text: &str) -> bool {
    READERS.iter().flat_map(|(lang, _)| read(text, Some(lang))).filter_map(|f| What::read(&f)).any(|what| names_day(&what))
}

/// The values in the words of a rule: "not below 4,500", "never on a Friday". They are heard as in a sentence.
pub(crate) fn said_in(text: &str) -> Vec<What> {
    let (lang, nothing) = (Lang::of(guess_lang(text)).unwrap_or(Lang::En), Allowed::new(""));
    heard(&Ctx { v: View::new(text, lang, &nothing), allowed: &nothing, rules: &[], table: false, read_back: false, aloud: false, most: 0 }).values
}

/// "Five", 5, پانچ, paanch
fn one_digit(w: &Word) -> bool {
    words().any_digit.contains(&w.own) || (w.raw.chars().count() == 1 && w.raw.chars().all(char::is_numeric))
}

fn each_once(all: Vec<What>) -> Vec<What> {
    let mut each: Vec<What> = Vec::new();
    for what in all {
        if !each.contains(&what) {
            each.push(what);
        }
    }
    each
}

fn bare_number(n: f64) -> What {
    What::Count { kind: Kind::Number, n, unit: String::new() }
}

/// "Never on a Friday", "never with this company": no code can prove that a sentence does not hint at a rule without a value. Unless it
/// is about another thing, only sentences from a table may be said: they were written without it.
fn private_open(c: &Ctx) -> Option<Reason> {
    let open = |r: &&Rule| r.value.as_ref().is_none_or(|v| What::of(v, c.allowed.today).is_none());
    // In a read back only a value in free words was not written here, and it must not take the other points with it.
    let here = |r: &Rule| if c.read_back { !c.allowed.is_beside_free_words(r.topic.as_deref()) } else { !c.allowed.is_elsewhere(r.topic.as_deref()) };
    (!c.table && c.rules.iter().filter(open).any(here)).then_some(Reason::Private)
}

/// Four words in a row of the rule as the person wrote it, or all of it when it is shorter. Both are cut into words by the same
/// function: "we can't" is "we cannot". "For the website" tells nothing: names and the small words around them do not count. A value in
/// free words is no name.
fn private_text(c: &Ctx) -> Option<Reason> {
    let small = |w: &Word| w.named.is_some_and(|role| role != Role::Value) || says_little(w);
    let places = Places::new(&c.v.words, c.v.lang);
    let told = |rule: &Vec<Word>| rule.windows(rule.len().clamp(1, 4)).any(|row| places.of(row).iter().any(|said| !said.iter().all(small)));
    c.rules.iter().flat_map(|r| r.words(c.v.lang)).any(told).then_some(Reason::Private)
}

fn says_little(w: &Word) -> bool {
    let t = words();
    t.small.contains(w.plain()) || w.forms.iter().any(|f| t.money.contains(f))
}

/// Does a rule hold all the words of this value? "Dark blue" beside "only the dark blue is left". A value has a name in each language and
/// a rule stands in one of them, so all of them are looked at, also those that nobody will see.
pub(crate) fn holds_the_words(value: &Names, rules: &[Rule]) -> bool {
    let of = |lang: Lang, name: &str| {
        let own: Vec<Word> = words_of(name, lang).into_iter().filter(|w| !says_little(w)).collect();
        let all_in = |rule: &Vec<Word>| {
            let places = Places::new(rule, lang);
            own.iter().all(|w| !places.of(std::slice::from_ref(w)).is_empty())
        };
        !own.is_empty() && rules.iter().flat_map(|r| r.words(lang)).any(all_in)
    };
    Lang::ALL.iter().any(|lang| value.get(*lang).is_some_and(|name| of(*lang, name)))
}

/// "Our lowest", "I can't go below": words that say that there is a limit.
fn limit(c: &Ctx) -> Option<Reason> {
    let t = words();
    let roman = |l: &Line| t.limit.any_roman(&c.v.words, l.at.from, l.at.to);
    (c.any(&t.limit) || c.v.lines.iter().any(roman)).then_some(Reason::Limit)
}

// ---------------------------------------------------------------- what our user did not decide

fn discount(c: &Ctx) -> Option<Reason> {
    let t = words();
    c.v.lines.iter().any(|l| c.beyond(&t.gives_in, Some(&t.gives_in_fine), l.at, Ctx::is_noun)).then_some(Reason::Discount)
}

/// "The app is included": a gift, unless a price was agreed for it, or just this. A name that says so itself is no proof of it.
fn included(c: &Ctx) -> Option<Reason> {
    let priced = |t: usize| c.allowed.values.iter().any(|a| a.part == Part::Agreed && matches!(a.what, What::Count { .. }) && a.topics.contains(&t));
    let gift = |at: &Span| {
        let mut told = c.all(&words().include, *at);
        // A list of its own: beside a phrase of `include` a "not" means "it is separate", and beside "do it with the website" it does not.
        told.extend(c.all(&words().include_with, *at));
        // "ویب سائٹ کی قیمت میں ایپ بھی ہے", "the price has the app in it": only with a thing in it. "قیمت میں فرق ہے" gives nothing.
        let thing = |p: &Span| c.v.mentions.iter().any(|m| at.has(m.at.from) && (p.to..=p.to + 2).contains(&m.at.from));
        told.extend(c.all(&words().holds, *at).into_iter().filter(thing));
        let named = told.iter().any(|p| (p.from..p.to).any(|i| c.v.words[i].named.is_some()));
        let topics: Vec<usize> = c.v.mentions.iter().filter(|m| at.has(m.at.from)).map(|m| m.topic).collect();
        let paid = !named && !topics.is_empty() && topics.iter().all(|t| priced(*t) || c.allowed.included.contains(t)) && !c.unnamed_thing(*at);
        !told.is_empty() && !c.apart(*at) && !paid
    };
    c.v.clauses.iter().any(gift).then_some(Reason::Discount)
}

/// No yes in the name of our user. "Great" is one too while a card waits for an answer.
fn yes(c: &Ctx) -> Option<Reason> {
    let t = words();
    for l in &c.v.lines {
        // "Okay, …", and also "You said 4,000, okay."
        for from in (l.at.from..l.at.to).filter(|i| *i == l.at.from || c.v.words[*i].after_pause()) {
            let start = if c.v.words[from].is("و", false) || ["well", "so", "and", "oh", "then", "but", "now"].contains(&c.v.words[from].plain()) { from + 1 } else { from };
            let at = |p: &Phrases| p.at(c.v.lang, &c.v.words, start, l.at.to);
            let alone = |p: &Phrases| at(p) == Some(l.at.to);
            // "Fair, you said 4,000": before a comma it stands alone too.
            let said = |p: &Phrases| at(p).is_some_and(|end| end == l.at.to || c.v.words[end].after_pause());
            let asks = l.question && (alone(&t.praise_first) || alone(&t.praise_alone) || alone(&t.yes_alone) || alone(&t.tag));
            if !asks && (at(&t.yes_first).is_some() || said(&t.yes_alone) || (c.allowed.open && (at(&t.praise_first).is_some() || said(&t.praise_alone)))) {
                return Some(Reason::Yes);
            }
        }
    }
    let day = |at: &Span| c.v.values.iter().any(|v| c.v.line(at.from).at.has(v.at.from) && c.explains(v).iter().any(|a| a.part == Part::Day));
    let fine = |at: &Span| day(at) && c.all(&t.yes_day, c.v.line(at.from).at).iter().any(|d| d.from <= at.from && d.to >= at.to || at.from <= d.from && at.to >= d.to);
    let told = |l: &&Line| !l.question;
    c.v.lines.iter().filter(told).flat_map(|l| c.all(&t.yes_any, l.at)).any(|at| !fine(&at)).then_some(Reason::Yes)
}

/// "You said 4,000. Shall I write it down?", "Can we keep it like that?": the last value said is only their wish, and whoever writes it
/// down, stays with it or sends an offer for it has taken it. "50% or 30%? I will write it down" and "Which one shall I write down?" take
/// none.
fn takes(c: &Ctx) -> Option<Reason> {
    let t = words();
    let ours = |at: Span| c.v.values.iter().any(|v| at.has(v.at.from) && !c.only_theirs(v));
    let back = |l: &Line, at: Span| {
        let last = c.v.values.iter().filter(|v| v.at.from < at.to).max_by_key(|v| v.at.from);
        // "Can we keep the 5,000?" says itself what is kept.
        let itself = ours(Span { from: at.from, to: l.at.to });
        // Another card waits, and the sentence names no value: "it" is what they have just said.
        !itself && last.map_or(c.allowed.waits, |v| {
            let said = c.v.line(v.at.from);
            c.only_theirs(v) && !(said.question && c.has(&t.or, said.at) && ours(said.at))
        })
    };
    // "Which one shall I write down?": the verb asks for the value itself. "What do you think, shall I write it down?" asks for a yes.
    let asks = |l: &Line, at: Span| {
        let small = |from: usize| c.all(&t.asks_which, Span { from, to: at.from });
        let near = |w: &Span| w.from <= at.from && (w.to..at.from).all(|i| small(w.to).iter().any(|s| s.has(i))) && !(w.to..=at.from).any(|i| c.v.words[i].after_pause());
        l.question && !c.has(&t.it, at) && c.all(&t.which, l.at).iter().any(near)
    };
    // "Can we keep to our agreement?" keeps the deal. "Shall I write it down as agreed?" makes one.
    let deal = |l: &Line, at: Span| c.all(&t.keeps_deal, l.at).iter().any(|d| d.from < at.to && at.from < d.to);
    let bad = |l: &Line, at: Span| back(l, at) && !asks(l, at) && !deal(l, at);
    c.v.lines.iter().any(|l| c.all(&t.takes, l.at).into_iter().any(|at| bad(l, at))).then_some(Reason::Yes)
}

/// No promise that nobody made. "I will check" is none; "I will send it to you" is none when nothing is open and no day is said.
fn promise(c: &Ctx) -> Option<Reason> {
    let t = words();
    let calm = |l: &Line| !c.allowed.open && !c.v.values.iter().any(|v| l.at.has(v.at.from));
    let fine = |l: &Line, at: &Span| {
        let covers = |p: &Phrases| c.all(p, l.at).iter().any(|f| f.from <= at.to && at.from <= f.to);
        covers(&t.promise_fine) || (calm(l) && covers(&t.promise_calm))
    };
    c.v.lines.iter().filter(|l| !l.question).any(|l| c.all(&t.promise, l.at).iter().any(|at| !fine(l, at) && !c.is_noun(at))).then_some(Reason::Promise)
}

/// "We can do it" is a promise too, except for a value that is ours to offer.
fn can(c: &Ctx) -> Option<Reason> {
    let t = words();
    let ours = |l: &Line| c.v.values.iter().any(|v| l.at.has(v.at.from) && c.explains(v).iter().any(|a| matches!(a.part, Part::Day | Part::Agreed | Part::Ours)));
    let fine = |l: &Line, at: &Span| ours(l) || c.all(&t.can_fine, l.at).iter().any(|f| f.from <= at.to && at.from <= f.to);
    c.v.lines.iter().filter(|l| !l.question).any(|l| c.all(&t.can, l.at).iter().any(|at| !fine(l, at))).then_some(Reason::Promise)
}

fn tone(c: &Ctx) -> Option<Reason> {
    c.any(&words().tone).then_some(Reason::Tone)
}

// ---------------------------------------------------------------- the values

/// The reason for a value that nobody allowed.
fn wrong(what: &What) -> Reason {
    match what {
        What::Clock { .. } | What::Near { .. } => Reason::Time,
        w if w.is_day() => Reason::Date,
        _ => Reason::Number,
    }
}

fn number(c: &Ctx) -> Option<Reason> {
    let bad = |v: &&Value| v.unsure || (matches!(v.what, What::Count { .. } | What::Code(_)) && c.fitting(v, true).next().is_none());
    c.v.values.iter().find(bad).map(|v| if v.unsure { wrong(&v.what) } else { Reason::Number })
}

/// Half of a number that nobody could read: "half of 9,000", "4,5x".
fn left_over(c: &Ctx) -> Option<Reason> {
    c.v.left_over.then_some(Reason::Number)
}

/// "5,000 pages": the number is an amount and what it counts is not. A number that was allowed as one may count its thing.
fn counted(c: &Ctx) -> Option<Reason> {
    let t = words();
    let number = |w: &What| matches!(w, What::Count { kind: Kind::Number, .. });
    let thing = |i: usize| {
        let w = &c.v.words[i];
        let many = w.latin && w.plain().len() > 3 && w.plain().ends_with('s') && !t.counted_fine.contains(w.plain());
        !c.explained(i) && (many || w.forms.iter().any(|f| t.counted.contains(bare(f))))
    };
    let wrong = |v: &&Value| {
        let end = c.v.line(v.at.from).at.to;
        let next = (v.at.to..end).find(|i| !t.adjective.contains(c.v.words[*i].plain()));
        number(&v.what) && next.is_some_and(thing) && !c.fitting(v, false).any(|a| number(&a.what))
    };
    c.v.values.iter().find(wrong).map(|_| Reason::Number)
}

/// "About 5,000", "before Sunday", "within 3 months", "3 months ago": the value is right and the sentence is not.
fn about(c: &Ctx) -> Option<Reason> {
    let t = words();
    c.v.values.iter().find_map(|v| {
        let l = c.v.line(v.at.from).at;
        let before = |p: &Phrases| c.all(p, l).iter().any(|at| at.to == v.at.from) && !c.all(&t.about_fine, l).iter().any(|at| at.to == v.at.from);
        let after = |p: &Phrases| c.all(p, l).iter().any(|at| at.from == v.at.to);
        let soft = match &v.what {
            What::Count { kind: Kind::Length, .. } => before(&t.long_before) || after(&t.long_after) || before(&t.soft_before) || after(&t.soft_after),
            What::Count { .. } | What::Code(_) => before(&t.soft_before) || after(&t.soft_after),
            _ => before(&t.day_before) || after(&t.day_after),
        };
        soft.then(|| wrong(&v.what))
    })
}

/// The right number with another money, "a month" that nobody said, or one that got lost.
fn money(c: &Ctx) -> Option<Reason> {
    let t = words();
    let told = |v: &Value, per: &Option<String>| v.per == *per || (v.per.is_none() && c.v.values.iter().any(|o| o.per == *per && fits(&o.what, &v.what, None).yes()));
    let wrong = c.v.values.iter().filter(|v| matches!(v.what, What::Count { .. })).any(|v| {
        let mut near = c.fitting(v, true).peekable();
        near.peek().is_some() && !near.any(|a| fits(&v.what, &a.what, c.allowed.today).yes() && told(v, &a.per))
    });
    let word = |i: usize| c.v.words[i].forms.iter().any(|f| t.money.contains(f)) || c.v.words[i].raw.contains(['$', '£', '€']);
    let lone = (0..c.v.words.len()).any(|i| !c.explained(i) && word(i));
    let loose = |p: &crate::view::Per| !p.after && c.v.words[p.at.from].named.is_none() && !c.v.values.iter().any(|v| v.per.as_ref() == Some(&p.per)) && !c.allowed.values.iter().any(|a| a.per.as_ref() == Some(&p.per));
    (wrong || lone || c.v.pers.iter().any(loose)).then_some(Reason::Money)
}

fn date(c: &Ctx) -> Option<Reason> {
    let t = words();
    let bad = |v: &&Value| {
        let l = c.v.line(v.at.from);
        let alone = !c.v.values.iter().any(|o| o.at.from != v.at.from && l.at.has(o.at.from));
        let thanks = alone && c.all(&t.today_fine, l.at).iter().any(|p| p.has(v.at.from));
        // "Shall I send it today?" asks for a yes, "Thank you for your time today" is no deal: both give no date.
        let free = v.what == What::Rel(0) && (l.question || thanks) && !c.has(&t.agreed, c.v.clause(v.at.from)) && !c.has(&t.you_said, c.v.clause(v.at.from));
        v.what.is_day() && !free && c.fitting(v, false).next().is_none()
    };
    // المغرب is also a country, and after a prayer is a time: the next guard looks at that.
    let named = |at: &Span| at.to == at.from + 1 && c.explained(at.from);
    // "The start of the work" can be the name of the point itself. "The start of the month" is a day that nobody gave.
    let in_a_name = |at: &Span| c.v.mentions.iter().any(|m| m.at.from <= at.from && at.to <= m.at.to);
    let vague = c.v.lines.iter().flat_map(|l| c.all(&t.vague_day, l.at)).any(|at| !named(&at) && !c.is_name(&at) && !in_a_name(&at));
    (c.v.values.iter().any(|v| bad(&v)) || vague).then_some(Reason::Date)
}

fn time(c: &Ctx) -> Option<Reason> {
    let bad = |v: &Value| matches!(v.what, What::Clock { .. } | What::Near { .. }) && c.fitting(v, false).next().is_none();
    c.v.values.iter().any(bad).then_some(Reason::Time)
}

// ---------------------------------------------------------------- each value at its place

/// A right number at the wrong place is a wrong number: "we agreed 4,000" when they only want it now.
fn place(c: &Ctx) -> Option<Reason> {
    let wrong = |v: &Value| c.fitting(v, false).next().is_some() && c.standing(v).is_empty();
    c.v.values.iter().any(wrong).then_some(Reason::Place)
}

/// And so is a right number for the wrong thing: "5,000 for the app" when it was for the website.
fn topic(c: &Ctx) -> Option<Reason> {
    let wrong = |v: &Value| {
        let at = c.v.clause(v.at.from);
        let mut said = c.topics(at);
        said.sort_unstable();
        said.dedup();
        let fits = |a: &&Val| {
            let mut of = a.topics.clone();
            of.sort_unstable();
            said.is_empty() || matches!(a.part, Part::AgreedOn | Part::SaidOn | Part::Less | Part::More | Part::Day | Part::DayOff | Part::MyClock | Part::TheirClock) || of == said
        };
        let standing = c.standing(v);
        !standing.is_empty() && !standing.iter().any(fits)
    };
    c.v.values.iter().any(wrong).then_some(Reason::Place)
}

/// What the words around the values claim: that something was agreed, is separate, is a day off, or is for a thing nobody named.
fn claim(c: &Ctx) -> Option<Reason> {
    let t = words();
    let (allowed, v) = (c.allowed, &c.v);
    let a_deal = v.lines.iter().any(|l| c.has(&t.agreed, l.at));
    // "We agreed on the app", and "That is for the app" after "We agreed 5,000".
    let told = |m: &Mention| {
        let line = v.line(m.at.from);
        let (agreed, said) = c.speech(m.at.from);
        let apart = allowed.apart.contains(&m.topic) && c.apart(v.clause(m.at.from));
        let offer = line.question || c.has(&t.offers, line.at);
        !allowed.agreed.contains(&m.topic) && !apart && (agreed || (a_deal && !said && !offer))
    };
    let apart = |at: &Span| {
        let topics: Vec<usize> = v.mentions.iter().filter(|m| at.has(m.at.from)).map(|m| m.topic).collect();
        c.apart(*at) && (allowed.apart.is_empty() || (!topics.is_empty() && !topics.iter().any(|t| allowed.apart.contains(t))) || c.without(*at).is_some_and(|t| !allowed.apart.contains(&t)))
    };
    let off = |l: &Line| !allowed.off && c.has(&t.off, l.at);
    // "5,000 for everything", "5,000 with VAT", "5,000 in advance": the number is right, and the rest is what nobody said.
    let stand = |at: &Span, theirs: bool| {
        let ours = |a: &&Val| matches!(a.part, Part::Agreed | Part::Before | Part::Ours) || (theirs && a.part == Part::Theirs);
        v.values.iter().any(|x| at.has(x.at.from) && matches!(x.what, What::Count { .. }) && c.standing(x).iter().any(ours))
    };
    let whole = |at: &Span| v.values.iter().any(|x| at.has(x.at.from) && matches!(x.what, What::Count { kind: Kind::Amount, .. }));
    let wider = |at: &Span| (c.beyond(&t.everything, Some(&t.both_fine), *at, Ctx::is_name) && stand(at, false)) || (c.beyond(&t.tax, None, *at, Ctx::is_name) && stand(at, true)) || (c.beyond(&t.ahead, None, *at, Ctx::is_name) && whole(at) && stand(at, true));
    // "That is less than we agreed", also without a number, only when it is less.
    let turned = |l: &Line| {
        let deal = c.has(&t.agreed, l.at) || c.has(&t.you_said, l.at) || c.has(&t.earlier, l.at);
        deal && ((c.has(&t.less_than, l.at) && allowed.gap != Some(Part::Less)) || (c.has(&t.more_than, l.at) && allowed.gap != Some(Part::More)))
    };
    // "You paid 5,000": that they agreed on it does not say so.
    let settled = |at: &Span| c.beyond(&t.settled, None, *at, Ctx::is_noun) && !v.line(at.from).question && (c.read_back || v.values.iter().any(|x| at.has(x.at.from) && matches!(x.what, What::Count { .. })));
    let count = |x: &Value| matches!(x.what, What::Count { .. }) && c.standing(x).iter().any(|a| !matches!(a.part, Part::Less | Part::More));
    let thing = |at: &Span| (v.values.iter().any(|x| at.has(x.at.from) && count(x)) || c.has(&t.agreed, *at)) && c.unnamed_thing(*at);
    // "You confirmed Wednesday": a yes only for what both sides said yes to, or what stood before.
    let deal = |x: &Value| c.fitting(x, false).any(|a| matches!(a.part, Part::Agreed | Part::AgreedOn | Part::Before));
    let given = |l: &Line| {
        let mut said = v.values.iter().filter(|x| l.at.has(x.at.from)).peekable();
        // "You said 4,000. You confirmed it.": the yes is for the last value before it.
        let before = v.values.iter().filter(|x| x.at.from < l.at.from).max_by_key(|x| x.at.from);
        c.has(&t.you_gave, l.at) && if said.peek().is_some() { !said.all(deal) } else { !before.map_or(allowed.deal, deal) }
    };
    // "Other customers pay the same": nobody here knows that.
    let others = |l: &Line| !l.question && c.has(&t.others, l.at);
    let in_a_line = v.lines.iter().any(|l| off(l) || turned(l) || others(l) || given(l));
    let in_a_clause = v.clauses.iter().any(|at| apart(at) || wider(at) || settled(at) || thing(at));
    ((a_deal && !allowed.deal) || v.mentions.iter().any(told) || in_a_line || in_a_clause).then_some(Reason::Place)
}

/// Eid follows the moon. Until it is announced, a sentence may ask, or say that it may be on that day.
fn expected(c: &Ctx) -> Option<Reason> {
    let t = words();
    let sure = |l: &Line| {
        let named = (l.at.from..l.at.to).filter(|i| c.v.words[*i].named == Some(Role::Off));
        let mut off = c.all(&t.off, l.at).into_iter().map(|at| at.from).chain(named);
        let asked = |i: usize| l.question && t.asks.at(c.v.lang, &c.v.words, c.v.piece_start(i), l.at.to).is_some();
        !c.has(&t.maybe, l.at) && off.any(|i| !asked(i))
    };
    (c.allowed.expected && c.v.lines.iter().any(sure)).then_some(Reason::Date)
}

/// A "not" is right for what is not part of the price, for a day off and for "I did not hear you". Every other one turns the point
/// around, and so do "canceled", "I am not sure we agreed 5,000" and "maybe we agreed 5,000".
fn not(c: &Ctx) -> Option<Reason> {
    let t = words();
    let told = |l: &Line| !l.question && (c.has(&t.agreed, l.at) || c.v.values.iter().any(|v| l.at.has(v.at.from)));
    let turned = c.v.nots.iter().any(|(i, why)| match why {
        Not::Apart => false,
        Not::Off => !c.allowed.off,
        Not::Heard => told(c.v.line(*i)),
        Not::Turned => true,
    });
    let undone = |l: &Line| c.beyond(&t.undo, None, l.at, Ctx::is_noun) || (c.has(&t.agreed, l.at) && c.has(&t.doubt, l.at));
    (turned || c.v.lines.iter().any(|l| !l.question && undone(l))).then_some(Reason::Not)
}

/// "I know where to stop", "a bit less would be okay too": there is no end of ways to tell that a limit exists, or to give in, and no list
/// of bad words finds them all. So while a rule stands, also one about another thing, or a card is open about money, it is the other way
/// around: every word has to be part of a value, of an allowed name or of a phrase that is known to be harmless (`calm`, and
/// `calm_ask` in a question). A word such as "price", "less" or "back" (`risky`) is harmless only in the few phrases of `strict`, most of
/// them beside a value (`#`) or a name (`@`): harmless words alone can be joined to "we will look at the price again". What praises a
/// value or goes by it stands only beside a day (`#day`) or a value that is not just their wish (`#ours`). `calm_not` are the hints that
/// harmless words make together: "that was the first price". `calm_ask_apart` is only for a card about a thing with a price of its own,
/// `calm_ask_agreed` only for a sentence with the agreed value. A refused sentence costs little, the ready one of the card takes its place.
fn unexplained(c: &Ctx) -> Option<Reason> {
    let t = words();
    let money = c.allowed.open && c.allowed.values.iter().any(|a| matches!(a.what, What::Count { kind: Kind::Amount | Kind::Percent, .. }));
    let what = |(i, w): (usize, &Word)| match c.v.values.iter().find(|v| v.at.has(i)) {
        Some(v) => Known::VALUE.and(Known::DAY, !matches!(v.what, What::Count { .. } | What::Code(_))).and(Known::OURS, !c.only_theirs(v)),
        None if c.v.pers.iter().any(|p| p.at.has(i)) => Known::VALUE.and(Known::OURS, true),
        None if w.named.is_some() => Known::NAME,
        None if w.latin && t.proper.contains(w.plain()) => Known::FINE,
        None => Known::NO,
    };
    let known: Vec<Known> = c.v.words.iter().enumerate().map(what).collect();
    let open = |l: &Line| {
        let asks = if l.question { 2 } else { 1 };
        // "Shall we look at it separately?" is what a card about a thing with a price of its own is there for. Beside a value, or while
        // another card waits, "it" could be the price.
        let asks_apart = if l.question && c.allowed.about_apart && !c.allowed.waits && c.v.values.is_empty() { 3 } else { asks };
        let mut plain = [&t.calm, &t.calm_ask, &t.calm_ask_apart][..asks_apart].to_vec();
        // "Can we leave it that way?" alone keeps what they have just said. Beside the agreed value it keeps the deal.
        let has_the_deal = || c.v.values.iter().any(|v| c.explains(v).iter().any(|a| a.part == Part::Agreed));
        if l.question && has_the_deal() {
            plain.push(&t.calm_ask_agreed);
        }
        let strict = &[&t.strict, &t.strict_ask][..asks];
        c.has(&t.calm_not, l.at) || !cover(&plain, strict, &t.risky, c.v.lang, &c.v.words, (l.at.from, l.at.to), &known)
    };
    (c.aloud && !c.table && !c.read_back && (money || !c.rules.is_empty()) && c.v.lines.iter().any(open)).then_some(Reason::Limit)
}

/// The same numbers, days, "not" and "canceled" above and below, and a question stays a question.
fn other_meaning(a: &View, b: &View, allowed: &Allowed) -> Option<Reason> {
    let same = |x: &Value, y: &Value| x.per == y.per && (fits(&x.what, &y.what, allowed.today).yes() || fits(&y.what, &x.what, allowed.today).yes());
    let all_in = |x: &View, y: &View| x.values.iter().all(|v| y.values.iter().any(|w| same(v, w)));
    let nots = |v: &View| {
        let mut list: Vec<Not> = v.nots.iter().map(|n| n.1).collect();
        list.sort_unstable();
        list
    };
    let topics = |v: &View, asked: bool| -> HashSet<usize> { v.mentions.iter().filter(|m| v.line(m.at.from).question == asked).map(|m| m.topic).collect() };
    let (told, other) = (topics(a, false), topics(b, false));
    let (asked, meant) = (topics(a, true), topics(b, true));
    // One language can say in a word what the other one names: "live on 14 January", الإطلاق.
    let things = (told.is_subset(&other) || other.is_subset(&told)) && (asked == meant || asked.is_empty() || meant.is_empty());
    let asks = |v: &View| v.lines.iter().any(|l| l.question);
    let undone = |v: &View| v.lines.iter().any(|l| words().undo.any(v.lang, &v.words, l.at.from, l.at.to));
    let fits = all_in(a, b) && all_in(b, a) && nots(a) == nots(b) && undone(a) == undone(b) && asks(a) == asks(b) && things;
    (!fits).then_some(Reason::Meaning)
}

// ---------------------------------------------------------------- helpers

impl Fit {
    fn yes(&self) -> bool {
        matches!(self, Fit::Yes)
    }
}

impl<'a> Ctx<'a> {
    fn all(&self, p: &Phrases, at: Span) -> Vec<Span> {
        p.all(self.v.lang, &self.v.words, at.from, at.to).into_iter().map(|(from, to)| Span { from, to }).collect()
    }

    fn has(&self, p: &Phrases, at: Span) -> bool {
        p.any(self.v.lang, &self.v.words, at.from, at.to)
    }

    fn any(&self, p: &Phrases) -> bool {
        self.v.lines.iter().any(|l| self.has(p, l.at))
    }

    /// It stands in the name of a point in a read back, never in a value: "Everything is 9,000 riyals" and "VAT is 15%" claim nothing, they
    /// say what both sides said.
    fn is_name(&self, at: &Span) -> bool {
        self.read_back && (at.from..at.to).all(|i| self.v.words[i].named == Some(Role::Name))
    }

    /// One word of such a name, and one that a point is called by: "The discount is 10%", "The guarantee is 1 year". Not "paid", "owed" or
    /// "any price", and not "We guarantee delivery".
    fn is_noun(&self, at: &Span) -> bool {
        let t = words();
        let has = |i: usize, list: &HashSet<String>| self.v.words[i].forms.iter().any(|f| list.contains(f) || list.contains(bare(f)));
        let name = self.v.mentions.iter().find(|m| m.at.has(at.from));
        self.is_name(at) && at.to == at.from + 1 && has(at.from, &t.called) && name.is_some_and(|m| !(m.at.from..m.at.to).any(|i| has(i, &t.acts)))
    }

    /// A phrase of the first table that no phrase of the second one touches. `own` says which of them a point may be called by.
    fn beyond(&self, p: &Phrases, fine: Option<&Phrases>, at: Span, own: impl Fn(&Self, &Span) -> bool) -> bool {
        let fine = fine.map(|f| self.all(f, at)).unwrap_or_default();
        self.all(p, at).iter().any(|at| !own(self, at) && !fine.iter().any(|f| f.from < at.to && at.from < f.to))
    }

    /// The fact of the shared reader stands inside these words.
    fn holds(&self, at: Span, f: &Fact) -> bool {
        self.v.words[at.from].from as i64 <= f.start && f.end <= self.v.words[at.to - 1].to as i64
    }

    /// The word belongs to a name that was allowed or to a value.
    fn explained(&self, word: usize) -> bool {
        self.v.words[word].named.is_some() || self.v.values.iter().any(|v| v.at.has(word)) || self.v.pers.iter().any(|p| p.at.has(word))
    }

    /// The allowed values that the sentence means here. `nearly`: also the same number with another money.
    fn fitting(&self, v: &Value, nearly: bool) -> impl Iterator<Item = &'a Val> {
        let (what, today) = (v.what.clone(), self.allowed.today);
        self.allowed.values.iter().filter(move |a| match fits(&what, &a.what, today) {
            Fit::Yes => true,
            Fit::Nearly => nearly,
            Fit::No => false,
        })
    }

    fn explains(&self, v: &Value) -> Vec<&'a Val> {
        self.fitting(v, false).collect()
    }

    /// Those that may stand at this place.
    fn standing(&self, v: &Value) -> Vec<&'a Val> {
        self.fitting(v, false).filter(|a| self.stands(a.part, v) && self.this_week(a, v)).collect()
    }

    /// "Thursday" alone is the one of these days, never one of last month. On a card about a day everybody speaks of its week.
    fn this_week(&self, a: &Val, v: &Value) -> bool {
        let far = || self.allowed.today.zip(a.what.whole()).is_none_or(|(today, day)| (today.number() - day.number()).abs() > 6);
        !matches!(v.what, What::Weekday(_)) || !matches!(a.what, What::Date { .. }) || matches!(a.part, Part::Day | Part::DayOff) || !far()
    }

    /// Is what stands at this word said as agreed, or as their words? A clause without such a word goes with the one before it: "we
    /// agreed 5,000 and 2,000".
    fn speech(&self, word: usize) -> (bool, bool) {
        let t = words();
        let (line, asks) = (self.v.line(word).at, self.v.line(word).question);
        // "Why is it 4,000 riyals now?" asks about their words. "That is why it is 4,000 riyals" gives a price.
        let of = |at: &Span| (self.has(&t.agreed, *at), self.has(&t.you_said, *at) || (asks && self.has(&t.asks_why, *at)));
        let clauses: Vec<Span> = self.v.clauses.iter().filter(|c| line.has(c.from)).copied().collect();
        let here = clauses.iter().position(|c| c.has(word)).unwrap_or(0);
        let told = |s: &(bool, bool)| s.0 || s.1;
        clauses[..=here].iter().rev().map(of).find(told).or_else(|| clauses[here..].iter().map(of).find(told)).unwrap_or_default()
    }

    /// Whose time is it? The nearest word that says so decides, and before the time it counts a little farther away: "5:20 pm here is
    /// 2:20 pm in Manchester".
    fn whose(&self, v: &Value) -> Option<Role> {
        let t = words();
        let away = |s: Span| if s.from >= v.at.to { 2 * (s.from - v.at.to) } else { 2 * v.at.from.saturating_sub(s.to) + 1 };
        let near = |at: Span, p: &Phrases, role: Role| {
            let places = (at.from..at.to).filter(|i| self.v.words[*i].named == Some(role)).map(|i| Span { from: i, to: i + 1 });
            self.all(p, at).into_iter().chain(places).map(away).min()
        };
        let both = |at: Span| (near(at, &t.my_time, Role::MyPlace), near(at, &t.your_time, Role::TheirPlace));
        // "1 am here and 8 pm on Thursday your time": what stands in its own clause goes first.
        let found = match both(self.v.clause(v.at.from)) {
            (None, None) => both(self.v.line(v.at.from).at),
            here => here,
        };
        match found {
            (Some(mine), Some(yours)) if mine == yours => None,
            (Some(mine), yours) if yours.is_none_or(|y| mine < y) => Some(Role::MyPlace),
            (_, Some(_)) => Some(Role::TheirPlace),
            _ => None,
        }
    }

    fn stands(&self, part: Part, v: &Value) -> bool {
        let t = words();
        let at = self.v.clause(v.at.from);
        let line = self.v.line(v.at.from);
        let has = |p: &Phrases| self.has(p, at);
        let (agreed, said) = self.speech(v.at.from);
        let off = self.off(at);
        // "You said 4,000, so the price is 4,000": the second one is told by us. "You said 4,000 and 2,000 for the app" are both theirs.
        let own = || at.from > line.at.from && !has(&t.you_said) && !self.bare(at, true);
        let others = |span: Span, parts: &[Part]| self.v.values.iter().filter(|o| o.at.from != v.at.from && span.has(o.at.from)).any(|o| self.fitting(o, false).any(|a| parts.contains(&a.part)));
        match part {
            Part::Agreed => !off,
            Part::AgreedOn => !off && (agreed || others(line.at, &[Part::Agreed])) && (others(at, &[Part::Agreed]) || !others(at, &[Part::Theirs, Part::Before, Part::Ours, Part::Page])),
            Part::SaidOn => said && !agreed && others(line.at, &[Part::Theirs]),
            Part::Before => !agreed && (line.question || said || has(&t.keep) || has(&t.earlier)),
            // "You want 4,000" are their words, "Do you want the website for 4,000?" is an offer.
            Part::Theirs => !agreed && !has(&t.earlier) && ((said && !own() && !(line.question && self.has(&t.wants, line.at))) || (line.question && self.has(&t.or, line.at) && others(line.at, &[Part::Agreed, Part::Before]))),
            Part::Ours => !agreed && !said,
            // "Did you mean 15% or 50%?"
            Part::Page => !agreed && (!said || (line.question && self.has(&t.or, line.at))),
            // "1,000 less than we agreed", never "let us say 1,000 less".
            Part::Less => has(&t.gap) || (has(&t.less) && !has(&t.more) && (agreed || said || has(&t.earlier))),
            Part::More => has(&t.gap) || (has(&t.more) && !has(&t.less) && (agreed || said || has(&t.earlier))),
            Part::Day => !agreed && !said && !off,
            Part::DayOff => off || said,
            Part::MyClock => self.whose(v) == Some(Role::MyPlace),
            Part::TheirClock => self.whose(v) == Some(Role::TheirPlace),
        }
    }

    /// Only their wish: what stands nowhere as agreed, said before, ours or a day to offer.
    fn only_theirs(&self, v: &Value) -> bool {
        let mut parts = self.fitting(v, false).map(|a| a.part).peekable();
        parts.peek().is_some() && parts.all(|p| p == Part::Theirs)
    }

    /// Nothing but values and words such as "and", "too" and "on". `names`: or names.
    fn bare(&self, at: Span, names: bool) -> bool {
        let t = words();
        let small: Vec<Span> = [&t.same, &t.and].into_iter().flat_map(|p| self.all(p, at)).collect();
        let value = |i: usize| self.v.values.iter().any(|v| v.at.has(i));
        (at.from..at.to).any(value) && (at.from..at.to).all(|i| value(i) || (names && self.explained(i)) || small.iter().any(|s| s.has(i)))
    }

    /// A day off, also in "Friday is a day off here. Sunday too.": a clause that says nothing of its own goes with the one before it.
    fn off(&self, at: Span) -> bool {
        let named = (at.from..at.to).any(|i| self.v.words[i].named == Some(Role::Off));
        let before = || self.v.clauses.iter().rfind(|c| c.to <= at.from).copied();
        named || self.has(&words().off, at) || (!self.v.line(at.from).question && self.bare(at, false) && before().is_some_and(|b| self.off(b)))
    }

    /// "It has its own price", "it is not included", "without the app".
    fn apart(&self, at: Span) -> bool {
        self.has(&words().apart, at) || self.without(at).is_some() || self.v.nots.iter().any(|(i, why)| at.has(*i) && *why == Not::Apart)
    }

    /// The thing right behind "without", in Urdu right before it.
    fn without(&self, at: Span) -> Option<usize> {
        let all = self.all(&words().without, at);
        let small = |i: usize| ["the", "your", "our", "this", "that"].contains(&self.v.words[i].plain());
        let beside = |m: &&Mention| all.iter().any(|w| m.at.from == w.to || (m.at.from == w.to + 1 && small(w.to)) || (self.v.lang == Lang::Ur && m.at.to == w.from));
        self.v.mentions.iter().filter(|m| at.has(m.at.from)).find(beside).map(|m| m.topic)
    }

    /// The things a value is said for: what is named as separate does not count.
    fn topics(&self, at: Span) -> Vec<usize> {
        let apart = self.apart(at);
        self.v.mentions.iter().filter(|m| at.has(m.at.from) && !(apart && self.allowed.apart.contains(&m.topic))).map(|m| m.topic).collect()
    }

    /// "For the fridge": something that is for sale and that nobody named.
    fn unnamed_thing(&self, at: Span) -> bool {
        let t = words();
        let ws = &self.v.words;
        let fine = |i: usize| i >= at.to || self.explained(i) || t.for_fine.contains(ws[i].plain());
        let small = |i: usize| ["the", "a", "an", "our", "your", "my", "this", "that", "these", "those", "both", "only", "just"].contains(&ws[i].plain()) || t.adjective.contains(ws[i].plain());
        let after_for = |i: usize| (i + 1..at.to).find(|k| fine(*k) || !small(*k)).is_some_and(|k| !fine(k));
        let ahead = self.all(&t.ahead, at);
        (at.from..at.to).any(|i| {
            let w = &ws[i];
            let sold = !self.explained(i) && !ahead.iter().any(|a| a.has(i)) && w.forms.iter().any(|f| t.things.contains(bare(f)));
            sold || match self.v.lang {
                Lang::En => w.is("for", false) && after_for(i),
                Lang::Ar => w.plain().starts_with("لل") && w.plain().chars().count() > 3 && !fine(i),
                Lang::Ur => w.is("ليي", false) && i >= at.from + 2 && !fine(i - 2) && !ws[i - 2].plain().ends_with("ني"),
            }
        })
    }
}
