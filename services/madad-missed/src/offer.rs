//! Which lines can be told, and which of their sentences can stand alone.

use madad_core::names::NameList;
use madad_record::facts;
use madad_record::record::{Fact, Line, Place, State, TranslationState};
use madad_translate::{may_say, says};

use crate::text::{Span, Text, overlap};
use crate::{LETTERS, who};

/// Groups of words (`madad_translate`) for a sentence without the rest of its line. In the sentence itself: whoever binds
/// himself, takes something back or limits something is only shown with the whole line. `MAY`: also a word that only may
/// say so ("okay", "deal", "postponed", "but"). `SURELY`: the clear ones only.
const MAY_NOT_STAND: [&str; 4] = ["yes", "agreed", "cancelled", "only"];
const SURELY_NOT_STAND: [&str; 2] = ["if", "order"];
/// In the rest of the line, which would be left out: what changes the sentence ("except", "that depends", "withdrawn").
/// Of the others only the clear words: what else may be an "until" or an order ("to", "at", "say") is in every line.
const MAY_TURN: [&str; 4] = ["not", "if", "only", "cancelled"];
const SURELY_TURN: [&str; 4] = ["until", "order", "yes", "agreed"];

/// What is told without a model: a "no", a "not", and what somebody takes back ("we cancel the order").
const NEWS: [&str; 2] = ["not", "cancelled"];
const YES: [&str; 2] = ["yes", "agreed"];

/// Why code tells a line, the better reason first.
#[derive(Clone, Copy, PartialEq, Eq, PartialOrd, Ord)]
pub(crate) enum Clear {
    Value,
    No,
}

/// One line as our user reads it: his own words, and the translation of the others'.
pub(crate) struct Row {
    pub line_id: String,
    /// Of the text our user reads.
    lang: String,
    pub who: char,
    pub start_ms: u64,
    /// The whole line has a number: the first of `offers`.
    pub whole: bool,
    /// Its sentences, for the model.
    pub parts: Vec<Part>,
    /// What can be a point, in the order of the numbers.
    pub offers: Vec<Offer>,
}

pub(crate) struct Part {
    pub text: String,
    pub offered: bool,
}

pub(crate) struct Offer {
    pub text: String,
    /// A clear number, price, date or time stands in it. "Today" alone is none: it is in every small talk.
    has_value: bool,
}

impl Row {
    /// `None`: this line is not told.
    pub fn new(line: &Line) -> Option<Self> {
        let who = who(line.side)?;
        if line.echo || matches!(line.state, State::Moving | State::Held | State::Unknown) {
            return None;
        }
        let (mut text, places) = read_by_our_user(line)?;
        let mut clear = Vec::new();
        let mut values = Vec::new();
        for (fact, place) in line.facts.iter().zip(places) {
            // Never said: the words have no place for it any more.
            if fact.state == State::Clear && fact.value.as_ref().is_some_and(|value| value.is_null()) {
                continue;
            }
            if fact.state == State::Clear {
                let span = place.and_then(|place| text.span(place));
                if span.is_none() && turns(&fact.kind) {
                    return None; // somebody said "not", and what our user reads has no place for it
                }
                clear.extend(span);
                values.extend(span.filter(|_| is_value(&fact.kind) && !is_today(fact)));
                continue;
            }
            if turns(&fact.kind) {
                return None; // nobody knows whether it is a yes or a no
            }
            text.hide(text.span(place?)?);
        }
        for span in not_in_the_record(&text, &clear) {
            text.hide(span);
        }
        let offers = Offers { text: &text, near: &clear, values: &values };
        let sentences = text.sentences();
        let whole = offers.whole();
        // A line of one sentence has one number, also when it had to be cut.
        let twice = sentences.len() == 1 && whole.is_some();
        let alone: Vec<Option<Offer>> = sentences.iter().map(|span| if twice { None } else { offers.alone(*span) }).collect();
        let part = |(span, offer): (&Span, &Option<Offer>)| Part { text: text.shown(*span), offered: offer.is_some() };
        Some(Row {
            line_id: line.id.clone(),
            lang: text.lang.to_owned(),
            who,
            start_ms: line.start_ms,
            whole: whole.is_some() || (sentences.len() == 1 && alone[0].is_some()),
            parts: sentences.iter().zip(&alone).map(part).collect(),
            offers: whole.into_iter().chain(alone.into_iter().flatten()).collect(),
        })
    }

    /// The first of `offers` that holds something clear, and what.
    pub fn clearest(&self) -> Option<(Clear, usize)> {
        let value = self.offers.iter().position(|offer| offer.has_value).map(|at| (Clear::Value, at));
        value.or_else(|| self.offers.iter().position(|offer| self.says_no(offer)).map(|at| (Clear::No, at)))
    }

    /// The first of `offers` that refuses or takes something back: "cancelled", or a "not" and a sure word of agreeing with no sign
    /// between them. "It has no end yet", "We do not need it, okay?" and "No, we agree" are no such thing.
    pub fn refusal(&self) -> Option<usize> {
        let refuses = |offer: &Offer| {
            offer.text.split(['.', ',', ';', ':', '?', '!', '،', '؛', '؟', '۔']).any(|part| says(part, &self.lang).is_some_and(|said| said.contains(&"not") && said.contains(&"agreed")))
        };
        self.offers.iter().position(|offer| self.says(offer, &["cancelled"]) || refuses(offer))
    }

    /// Whether something clear stands in this one: a value, a no, or a yes.
    pub fn is_clear(&self, offer: usize) -> bool {
        self.offers.get(offer).is_some_and(|offer| offer.has_value || self.says(offer, &NEWS) || self.says(offer, &YES))
    }

    /// A line whose "not" is in doubt is no row at all, so this one is clear.
    fn says_no(&self, offer: &Offer) -> bool {
        self.says(offer, &NEWS)
    }

    fn says(&self, offer: &Offer, groups: &[&str]) -> bool {
        says(&offer.text, &self.lang).is_some_and(|said| said.iter().any(|group| groups.contains(group)))
    }
}

struct Offers<'a> {
    text: &'a Text<'a>,
    near: &'a [Span],
    values: &'a [Span],
}

impl Offers<'_> {
    fn offer(&self, span: Span, text: String) -> Offer {
        let has_value = self.values.iter().any(|value| span.0 <= value.0 && value.1 <= span.1 && !self.text.is_hidden(*value));
        Offer { text, has_value }
    }

    /// The line as it stands: nothing is taken away, so nothing can be turned round.
    fn whole(&self) -> Option<Offer> {
        let text = self.text.shown(self.text.all());
        (self.text.has_words(self.text.all()) && text.chars().count() <= LETTERS).then(|| self.offer(self.text.all(), text))
    }

    /// A sentence without the rest of its line, cut when it is too long.
    fn alone(&self, span: Span) -> Option<Offer> {
        if !self.text.has_words(span) {
            return None;
        }
        let shown = self.text.shown(span);
        let (span, shown) = if shown.chars().count() <= LETTERS {
            (span, shown)
        } else {
            let cut = self.text.cut(span, LETTERS - 2, self.near)?;
            let shown = self.text.shown(cut);
            (cut, format!("{}…", shown.trim_end_matches(['،', ',', ':', '…', ' '])))
        };
        let (from, to) = self.text.all();
        let rest = format!("{} . {}", self.text.shown((from, span.0)), self.text.shown((span.1, to)));
        // A language without a list: nobody can say what is lost, so only whole lines of it are shown.
        let has = |text: &str, may: &[&str], surely: &[&str]| {
            let (weak, clear) = (may_say(text, self.text.lang)?, says(text, self.text.lang)?);
            Some(weak.iter().any(|group| may.contains(group)) || clear.iter().any(|group| surely.contains(group)))
        };
        let whole_line_only = has(&shown, &MAY_NOT_STAND, &SURELY_NOT_STAND)? || has(&rest, &MAY_TURN, &SURELY_TURN)?;
        (!whole_line_only).then(|| self.offer(span, shown))
    }
}

/// The text our user reads, and where each fact stands in it. `None` when it cannot be trusted as a whole.
fn read_by_our_user(line: &Line) -> Option<(Text<'_>, Vec<Option<Place>>)> {
    let own = || {
        let lang = line.lang.as_deref().unwrap_or_default();
        Some((Text::new(&line.shown.text, lang), line.facts.iter().map(|fact| Some(fact.in_shown)).collect()))
    };
    let Some(translation) = line.translation.as_ref().filter(|_| who(line.side) == Some('B')) else { return own() };
    if translation.state != TranslationState::Settled {
        return None;
    }
    if translation.text.is_empty() {
        return own(); // it was said in our user's language
    }
    let mut text = Text::new(&translation.text, &translation.lang);
    for doubt in &translation.doubt {
        // Without a fact nobody said it at all.
        let fact = line.facts.iter().find(|fact| Some(&fact.id) == doubt.fact_id.as_ref())?;
        if turns(&fact.kind) {
            return None;
        }
        text.hide(text.span(doubt.at)?);
    }
    Some((text, line.facts.iter().map(|fact: &Fact| fact.in_translation).collect()))
}

/// Numbers, dates and times in the text that no clear fact of the line stands for: nobody has checked them.
fn not_in_the_record(text: &Text, clear: &[Span]) -> Vec<Span> {
    let found = facts::moving(&text.raw(), text.lang, &NameList::new(&[]));
    let read = found.into_iter().filter(|(kind, _)| is_value(kind)).filter_map(|(_, place)| text.span(place));
    let digits = text.words.iter().filter(|word| word.text.chars().any(char::is_numeric)).map(|word| (word.start, word.end));
    read.chain(digits).filter(|span| !clear.iter().any(|fact| overlap(*fact, *span)) && !text.is_hidden(*span)).collect()
}

/// A fact whose doubt turns the whole line round.
fn turns(kind: &str) -> bool {
    matches!(kind, "not" | "yesno")
}

fn is_today(fact: &Fact) -> bool {
    fact.kind == "day" && fact.value.as_ref().is_some_and(|value| value == "today")
}

fn is_value(kind: &str) -> bool {
    !turns(kind) && !matches!(kind, "name" | "word")
}
