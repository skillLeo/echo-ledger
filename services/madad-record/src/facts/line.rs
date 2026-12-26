//! A finished line of ear 1: the words of the screen, where each word was in the recording, and the facts as the contract
//! writes them.

use madad_core::names::{NameList, Written};

use super::read::{Look, Piece, Span, changes, overlap, read, read_alone};
use super::say;
use super::text::{Text, units};
use super::translate::Spoken;
use super::{HeardLine, ears, value};
use crate::input::HeardWord;
use crate::record::{Ear, Fact, Place, Range, Reading, Shown, State};

/// The words of the screen: the ones that were heard, as [`ears::written`] writes them.
pub(super) struct Screen {
    written: Written,
    /// Where each character of them begins, in UTF-16 units; one more for the end.
    units: Vec<usize>,
}

impl Screen {
    pub fn new(written: Written) -> Self {
        Screen { units: units(&written.text), written }
    }

    /// `heard`: the ear whose words these are.
    pub fn shown(self, heard: &Text, from: Ear) -> Shown {
        let names = self.written.text != heard.raw;
        Shown { text: self.written.text, from, names, corrected: false, stable: None }
    }

    /// Where a place of what was heard stands on the screen.
    pub fn place(&self, (from, to): Span) -> Place {
        let ((from, to), last) = (self.written.place(from, to), self.units.len() - 1);
        [self.units[from.min(last)], self.units[to.min(last)]]
    }
}

/// The words of the facts that are written in their usual form. A name on a button stays as it was heard.
pub(super) fn usual(written: &Written, pieces: &[Piece]) -> Vec<(Span, String)> {
    let is_in_a_fact = |at: Span| pieces.iter().any(|piece| piece.kind != "name" && overlap(piece.at, at));
    changes(written).into_iter().filter(|(at, _)| is_in_a_fact(*at)).collect()
}

/// Where each word of ear 1 stands in its text and in the recording.
pub(super) struct Sounds {
    words: Vec<(Span, HeardWord)>,
    start_ms: u64,
    end_ms: u64,
    chars: usize,
}

impl Sounds {
    pub fn new(text: &Text, words: &[HeardWord], start_ms: u64, end_ms: u64) -> Self {
        let mut placed = Vec::with_capacity(words.len());
        // The words of the engine are those of the text that came in.
        let own = (text.read != text.raw).then(|| Text::new(text.raw, text.lang));
        let chars = &own.as_ref().unwrap_or(text).chars;
        let mut at = 0;
        for word in words {
            let letters: Vec<char> = word.text.trim().chars().collect();
            if letters.is_empty() {
                continue;
            }
            // The words come in order, so the next one is never far.
            let near = &chars[at..chars.len().min(at + letters.len() + 40)];
            if let Some(from) = near.windows(letters.len()).position(|w| w == letters) {
                let there = (at + from, at + from + letters.len());
                at = there.1;
                if let Some(there) = own.as_ref().map_or(Some(there), |own| text.span(own.place(there))) {
                    placed.push((there, word.clone()));
                }
            }
        }
        Sounds { words: placed, start_ms, end_ms, chars: text.chars.len().max(1) }
    }

    /// The sound of a place: from its words, otherwise its share of the line. Always a part of the line.
    pub fn of(&self, span: Span) -> [u64; 2] {
        let (first, last) = (self.start_ms, self.end_ms.max(self.start_ms + 1));
        let mut said = self.words.iter().filter(|(at, _)| overlap(*at, span)).filter_map(|(_, w)| w.start_ms.zip(w.end_ms));
        if let Some((mut from, mut to)) = said.next() {
            for (start, end) in said {
                (from, to) = (from.min(start), to.max(end));
            }
            let sound = [from.max(first), to.min(last)];
            if sound[0] < sound[1] {
                return sound;
            }
        }
        let share = |p: usize| first + ((last - first) as f64 * p.min(self.chars) as f64 / self.chars as f64) as u64;
        let from = share(span.0).min(last - 1);
        [from, share(span.1).clamp(from + 1, last)]
    }

    /// Whether ear 1 was not sure of a word at this place.
    pub fn unsure(&self, span: Span) -> bool {
        self.words.iter().any(|(at, w)| ears::sure(w) == Some(false) && overlap(*at, span))
    }

    /// Whether ear 1 said of every word at this place that it was sure. Without its confidence, or without the word, nobody knows.
    pub fn sure(&self, text: &Text, span: Span) -> bool {
        let said = |k: usize| self.words.iter().any(|(at, w)| at.0 <= k && k < at.1 && ears::sure(w) == Some(true));
        let mut letters = (span.0..span.1).filter(|k| text.chars.get(*k).is_some_and(|c| c.is_alphanumeric())).peekable();
        letters.peek().is_some() && letters.all(said)
    }
}

/// What one ear heard, for a button.
pub(super) fn reading(text: &Text, pieces: &[Piece], k: usize, ears: u32) -> Reading {
    let piece = &pieces[k];
    Reading { kind: None, value: piece.value.clone(), unit: piece.unit.clone(), text: say::button(text, pieces, k), ears }
}

/// The fact of the contract. The caller sets its places.
pub(super) fn fact(piece: &Piece, state: State, readings: Vec<Reading>, sound: [u64; 2]) -> Fact {
    Fact {
        id: String::new(),
        kind: piece.kind.clone(),
        value: piece.value.clone(),
        unit: piece.unit.clone(),
        per: piece.per.clone(),
        range: None,
        soft: piece.soft,
        two_meanings: piece.two_meanings.clone(),
        also: piece.also.clone(),
        name_id: piece.name_id.clone(),
        state,
        ears: Some(readings.first().map_or(1, |r| r.ears)),
        tries: Some(0),
        in_heard: None,
        in_shown: [0, 0],
        in_translation: None,
        missing: Vec::new(),
        sound: Some(sound),
        readings,
        question: None,
    }
}

/// The numbers that stand at a place of this text. `in_shown` counts from the start of the place.
pub(super) fn numbers_at(text: &Text, place: Span) -> Vec<Fact> {
    let (pieces, start) = (read(text, &NameList::new(&[])), text.place(place)[0]);
    let is_there = |piece: &Piece| value::counts(&piece.kind) && place.0 <= piece.at.0 && piece.at.1 <= place.1;
    let one = |(k, piece): (usize, &Piece)| Fact { in_shown: text.place(piece.at).map(|at| at - start), ..fact(piece, State::Clear, vec![reading(text, &pieces, k, 1)], [0, 1]) };
    pieces.iter().enumerate().filter(|(_, piece)| is_there(piece)).map(one).collect()
}

/// How the end of a range names the other one.
pub(super) fn end_of(with: &Fact, k: usize, end: crate::record::RangeEnd) -> Range {
    Range { with: if with.id.is_empty() { format!("#{k}") } else { with.id.clone() }, end }
}

/// Two facts that only count together: the ends of a range, and an amount with its "a month". When one is not clear, the
/// other one waits.
pub(super) fn wait_for_partners(facts: &mut [Fact]) {
    let open = |f: &Fact| f.state != State::Clear;
    for k in 0..facts.len() {
        let waits = match &facts[k].range {
            Some(range) => facts.iter().enumerate().any(|(n, f)| (f.id == range.with || format!("#{n}") == range.with) && open(f)),
            None => false,
        };
        let per = facts[k].kind == "amount"
            && facts[k].per.is_some()
            && facts.iter().any(|f| f.kind == "per" && f.value.as_ref().and_then(|v| v.as_str()) == facts[k].per.as_deref() && open(f))
            && !facts.iter().any(|f| f.kind == "per" && f.value.as_ref().and_then(|v| v.as_str()) == facts[k].per.as_deref() && !open(f));
        if (waits || per) && facts[k].state == State::Clear {
            facts[k].state = State::Held;
        }
    }
}

/// See [`super::finished_and_read`].
pub(super) fn finished(line: &HeardLine, names: &NameList) -> (Shown, Vec<Fact>, Spoken) {
    let mut text = Text::heard(line.text, line.lang, names);
    let Look { pieces, soft } = read_alone(&text, names);
    let written = ears::written(&text, None, Some(names));
    text.usual = usual(&written, &pieces);
    let screen = Screen::new(written);
    let sounds = Sounds::new(&text, line.words, line.start_ms, line.end_ms);
    let mut facts: Vec<Fact> = Vec::with_capacity(pieces.len());
    for (k, piece) in pieces.iter().enumerate() {
        let mut one = fact(piece, State::Held, vec![reading(&text, &pieces, k, 1)], sounds.of(piece.at));
        one.in_heard = Some(text.place(piece.at));
        one.in_shown = screen.place(piece.at);
        one.range = piece.range.map(|(other, end)| Range { with: format!("#{other}"), end });
        facts.push(one);
    }
    // Where a "not" was taken out of a word, or may be in one, these are not the facts of the words as they came in.
    let is_as_it_came = text.read == text.raw && text.maybe.is_empty();
    let shown = screen.shown(&text, Ear::Ear1);
    let spoken = if is_as_it_came { Spoken::known(line.text, line.lang, soft, pieces) } else { Spoken::new(line.text, line.lang) };
    (shown, facts, spoken)
}

/// See [`super::alone`].
pub(super) fn alone(line: &HeardLine, mut facts: Vec<Fact>) -> Vec<Fact> {
    let text = Text::new(line.text, line.lang);
    let sounds = Sounds::new(&text, line.words, line.start_ms, line.end_ms);
    let waits = ears::waits_alone(&text, line.words);
    for fact in facts.iter_mut().filter(|f| f.state == State::Held) {
        let Some(at) = fact.in_heard.and_then(|p| text.span(p)) else { continue };
        if sounds.sure(&text, at) && !waits.iter().any(|w| overlap(*w, at)) && enough_alone(fact, text.lang) {
            fact.state = State::Clear;
        }
    }
    wait_for_partners(&mut facts);
    facts
}

/// See [`super::sounds_like_no_other`].
pub(super) fn enough_alone(fact: &Fact, lang: &str) -> bool {
    let two_ears = matches!(fact.kind.as_str(), "not" | "yesno" | "name" | "word" | "date" | "time");
    !two_ears && value::whole(fact).is_some_and(|core| !ears::sounds_alike(&core, lang))
}
