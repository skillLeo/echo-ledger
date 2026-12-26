//! From words to the facts of the contract, and from facts back to words. The app needs it when a line ends and when no
//! ear 2 answers; the relay needs the same after ear 2 has heard the line. Written once, so both always mean the same.
//! The rules of hearing themselves are `madad_core::{key_facts, names, settle}`.
//!
//! Pure functions: the same words always give the same facts. No text, whatever is in it, may make them panic.

use madad_core::key_facts::Fact as Core;
use madad_core::names::NameList;

use crate::input::{HeardWord, Settled};
use crate::output::SecondEar;
use crate::record::{Fact, Place, Question, Reading, Shown, Worth};

mod answer;
mod ears;
mod line;
mod read;
mod say;
mod settle;
mod text;
mod translate;
mod value;
mod words;

pub(crate) use translate::{Beside, Spoken};

/// A finished line as ear 1 gave it.
#[derive(Clone, Copy)]
pub struct HeardLine<'a> {
    pub text: &'a str,
    pub lang: &'a str,
    pub start_ms: u64,
    pub end_ms: u64,
    pub words: &'a [HeardWord],
}

/// What ear 2 heard in the sound of one line.
#[derive(Clone)]
pub struct Ear2Words {
    pub text: String,
    pub lang: Option<String>,
    /// Its words with their place in the recording, when the engine gives them.
    pub words: Vec<HeardWord>,
    /// How long it took after the end of the line.
    pub ms: u64,
}

/// The line against its translation.
#[derive(Clone, PartialEq)]
pub struct InTranslation {
    /// For each fact of the line, in the same order: where the translation says it. A "not" without a place is not missing:
    /// nobody looks for it here, services/madad-translate does.
    pub places: Vec<Option<Place>>,
    /// Where it says something else than fact number `k` (`Some(k)`), or something nobody said (`None`).
    pub doubt: Vec<(Option<usize>, Place)>,
    /// The words of the line that a second try must keep: what the first one left out or changed.
    pub keep: Vec<String>,
}

/// Where the facts of a line that is still spoken stand, in the order of the text: kind and place. They are painted grey
/// from their first moment, so a price never goes white, grey and white again.
pub fn moving(text: &str, lang: &str, names: &NameList) -> Vec<(String, Place)> {
    let text = text::Text::new(text, lang);
    read::places(&text, names).into_iter().map(|(kind, at)| (kind, text.place(at))).collect()
}

/// A line ear 1 has finished: the words to show (a name the way the user writes it) and its facts, all `held`, without
/// ids, in the order of the shown words.
pub fn finished(line: &HeardLine, names: &NameList) -> (Shown, Vec<Fact>) {
    let (shown, facts, _) = finished_and_read(line, names);
    (shown, facts)
}

/// The same with what was read of the line, so that nobody has to read it again for its translation.
pub(crate) fn finished_and_read(line: &HeardLine, names: &NameList) -> (Shown, Vec<Fact>, Spoken) {
    line::finished(line, names)
}

/// The facts of [`finished`] when no second ear answered in time: what one ear is enough for becomes `clear`, everything
/// else stays `held`. One ear is never enough for a word whose confidence is missing.
pub fn alone(line: &HeardLine, facts: Vec<Fact>) -> Vec<Fact> {
    line::alone(line, facts)
}

/// Whether one ear is enough for this fact, whatever its confidence: it sounds like no other value. Never for a "not", a yes, a
/// name, a word, a date or a time.
pub fn sounds_like_no_other(fact: &Fact, lang: &str) -> bool {
    line::enough_alone(fact, lang)
}

/// What ear 2's words mean for the line (`madad_core::settle`): the words to show, and each fact `clear`, `held` for the
/// quiet check, or `checking` with both readings. Ready to go back as `Input::Settled`.
pub fn with_ear2(job: &SecondEar, ear2: &Ear2Words, names: &NameList) -> Settled {
    settle::with_ear2(job, ear2, names, false)
}

/// [`with_ear2`] for a line that has settled without its ear 2: the words of the line stay, and what ear 2 heard in another way
/// still opens a doubt, also on a fact that is clear.
pub fn with_late_ear2(job: &SecondEar, ear2: &Ear2Words, names: &NameList) -> Settled {
    settle::with_ear2(job, ear2, names, true)
}

/// The words of a value that was heard once more, as the screen writes them: a coin in its usual form ("715 riyals" for "715 reals"), and
/// a "not" as a word of its own (مو كراتشي for موكراتشي). `other`: how the line has this value.
pub fn as_shown(words: &str, other: &str, lang: &str, names: &NameList) -> String {
    let [words, other] = [words, other].map(|words| text::Text::heard(words, lang, names));
    ears::written(&words, Some(&other), None).text
}

/// Whether the words of a fact in this text are no value that anybody says ("8-1000 riyals", "3hirtwo"). Who hears them once more has
/// still not heard a value. "2000، و800 درهم" is one when the fact is 2,800: an ear wrote that number in one, so no button has these words.
pub fn nobody_says(text: &str, lang: &str, fact: &Fact) -> bool {
    let text = text::Text::new(text, lang);
    let Some(span) = text.span(fact.in_shown) else { return false };
    let found = read::read(&text, &NameList::new(&[]));
    let mut there = found.iter().filter(|piece| read::overlap(piece.at, span)).filter_map(|piece| piece.core.as_ref());
    let value = fact.value.as_ref().and_then(serde_json::Value::as_f64);
    let is_whole = |core: &Core| core.hundreds.as_ref().is_some_and(|p| p.or.is_never_clear() && Some(p.value) == value);
    let words = text.written(span);
    let is_in_one = || !fact.readings.iter().any(|reading| in_pieces(&fact.kind, reading) || reading.value == fact.value && reading.text == words);
    !(there.clone().any(is_whole) && is_in_one()) && there.any(|core| core.odd)
}

/// Whether a reading has the words of two numbers, "9 to 7,000 rupees", or a dinar that may be a thousandth, "750.000 دينار". Whoever hears
/// these words once more still does not know the price, so only a person can choose it.
pub fn in_pieces(kind: &str, reading: &Reading) -> bool {
    say::in_pieces(reading.kind.as_deref().unwrap_or(kind), reading)
}

/// The numbers in the words of this fact when they are two, "4,000 riyals and 500 riyals" or "200 and 50 dirhams": what somebody has said who
/// says that these are the words. Each has its own place, counted from the start of the fact. Empty for everything else, also for the two
/// ends of a range.
pub fn said_apart(text: &str, lang: &str, fact: &Fact) -> Vec<Fact> {
    let mine = fact.readings.iter().find(|reading| reading.value == fact.value && say::has_two_prices(&fact.kind, reading));
    let text = text::Text::new(text, lang);
    let Some(span) = mine.and_then(|_| text.span(fact.in_shown)) else { return Vec::new() };
    line::numbers_at(&text, span)
}

/// Whether one reading of a fact is a thousandth of another one, in dinars with no country: "750.000 دينار" is 750,000 or 750. No ear hears
/// which, so only a person can choose it.
pub fn or_a_thousandth(fact: &Fact) -> bool {
    let is_maybe = fact.kind == "amount" && fact.unit.as_deref().is_some_and(madad_core::key_facts::has_maybe_three_decimals);
    let values: Vec<f64> = fact.readings.iter().filter(|_| is_maybe).filter_map(|reading| reading.value.as_ref()?.as_f64()).collect();
    values.iter().any(|small| values.contains(&(small * 1000.0)) && *small != 0.0)
}

/// Whether two facts say the same: 9,000 and SAR 9,000 do. Never said (`null`) is only the same as never said, and two names
/// with one `ref` are one name.
pub fn same(a: &Fact, b: &Fact) -> bool {
    value::same(a, b)
}

/// The same for two values of a card or of the deal.
pub fn same_worth(a: &Worth, b: &Worth) -> bool {
    value::same_worth(a, b)
}

/// Whether these words say all of the fact's value: "715 riyals", and not only 715. A name, a code and a "not" have none that can
/// be read, so any words will do.
pub fn says_all(words: &str, lang: &str, fact: &Fact) -> bool {
    let Some(value) = fact.value.as_ref().filter(|_| !matches!(fact.kind.as_str(), "name" | "code" | "word" | "not")) else { return true };
    let wanted = Worth { kind: fact.kind.clone(), value: Some(value.clone()), unit: fact.unit.clone(), per: None, names: None };
    values(words, lang).iter().any(|said| said.kind == wanted.kind && said.unit == wanted.unit && same_worth(said, &wanted))
}

/// Every value that a text says, in its order.
pub fn values(text: &str, lang: &str) -> Vec<Worth> {
    let found = read::read(&text::Text::new(text, lang), &NameList::new(&[]));
    found.into_iter().filter_map(|piece| Some(Worth { kind: piece.kind, value: Some(piece.value?), unit: piece.unit, per: piece.per, names: None })).collect()
}

/// Compares every fact of the line with its translation, except the kind `not`.
pub fn translated(shown: &str, facts: &[Fact], from: &str, translation: &str, to: &str, names: &NameList) -> InTranslation {
    Beside::new(shown, from, translation, to, names, []).translated(facts, names)
}

/// Whether [`translated`] sees no difference between two facts: it looks at their value and their words, and at the readings of an open
/// question. Who heard it, how often and how sure it is changes nothing.
pub(crate) fn is_same_to_translate(a: &Fact, b: &Fact) -> bool {
    translate::is_same(a, b)
}

/// The translation with the new value in the place of the old one, only when that is certain to be right: the old value (or
/// the "15% or 50%?" of an open question) stands at `at` in digits, and the new one is of the same kind and unit. Everything
/// else needs a new translation: `None`.
pub fn swapped(translation: &str, at: Place, old: &Fact, new: &Fact, lang: &str) -> Option<String> {
    translate::swapped(translation, at, old, new, lang)
}

/// Whether a translation is sure to be right, whoever wrote it, so that nobody else has to be asked (services/madad-translate).
pub fn certain(line: &str, live: Option<&str>, answer: &str, from: &str, to: &str, names: &NameList) -> bool {
    madad_translate::certain(line, live, answer, from, to, names)
}

/// Whether a translation can be true when nobody else can be asked: it neither adds nor drops a "not", a yes, an agreement or
/// a cancelling, and it says about the same as `live`, ear 1's own translation, when somebody else wrote it.
pub fn believable(line: &str, live: Option<&str>, answer: &str, from: &str, to: &str, names: &NameList) -> bool {
    madad_translate::believable(line, live, answer, from, to, names)
}

/// Which of the readings of an open question the line says: the only one that is in it, otherwise none. None too when one of the
/// readings is that nothing was said there.
pub fn answers(open: &Fact, line: &str, lang: &str, facts: &[Fact], names: &NameList) -> Option<usize> {
    answer::answers(open, line, lang, facts, names)
}

/// "15% or 50%?" in the line that both were heard in: its own words are always allowed there, whatever letters they have. `None`:
/// there is only one reading.
pub fn both(kind: &str, readings: &[Reading], lang: &str) -> Option<String> {
    say::both(kind, readings, lang)
}

/// "15% or 50%?" in the language of the text. `None`: this kind cannot be written from its value in that language.
pub fn either(kind: &str, readings: &[Reading], lang: &str) -> Option<String> {
    say::either(kind, readings, lang)
}

/// The short question our user can ask, in the language of the one who said it, with its meaning in our user's.
pub fn question(kind: &str, readings: &[Reading], lang: &str, mine: &str) -> Option<Question> {
    say::question(kind, readings, lang, mine)
}
