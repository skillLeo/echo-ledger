//! Where it stands: the sentence of a line, and what our user confirmed by hand.

use std::ops::Range;

use madad_core::key_facts::guess_lang;
use madad_record::record::{Fact, Line, Proof, Side};

use crate::words::Said;

// ---- what our user confirmed by hand. Contract 1.3.0 has `said_by` for it; `Proof::User` of the call record does not yet, so
// its text says whose yes it is. When it has, only these two functions change.

const BY_HAND: [(Side, &str); 2] = [
    (Side::Me, "You read it aloud"),
    (Side::Them, "You heard the yes"),
];

/// `Side::Me`: our user read it aloud. `Side::Them`: our user heard their yes; no ear did.
pub fn by_hand(side: Side, wall: &str) -> Proof {
    let text = BY_HAND
        .iter()
        .find(|(whose, _)| *whose == side)
        .map_or("", |(_, text)| text);
    Proof::User {
        text: text.to_string(),
        at: wall.to_string(),
    }
}

/// Whose words or whose yes this proof is. For a proof of the kind `user` and `Side::Them` a reader shows "You heard the
/// yes" instead of a quote.
pub fn said_by(proof: &Proof) -> Option<Side> {
    match proof {
        Proof::ThisCall { said_by, .. } => Some(*said_by),
        Proof::Call(old) | Proof::VoiceNote(old) => Some(old.said_by),
        Proof::User { text, .. } => BY_HAND
            .iter()
            .find(|(_, known)| known == text)
            .map(|(side, _)| *side),
        _ => None,
    }
}

// ---- what stands in a line

/// The characters of a fact in `shown.text`.
pub fn place(line: &Line, fact: &Fact) -> Range<usize> {
    let mut units = 0;
    let (mut from, mut to) = (None, None);
    let mut count = 0;
    for c in line.shown.text.chars() {
        if units >= fact.in_shown[0] {
            from.get_or_insert(count);
        }
        if units >= fact.in_shown[1] {
            to.get_or_insert(count);
        }
        units += c.len_utf16();
        count += 1;
    }
    from.unwrap_or(count)..to.unwrap_or(count)
}

/// The sentence that holds these characters, word for word.
pub fn sentence(line: &Line, fact_id: Option<&str>, at: Range<usize>) -> Option<Proof> {
    let said = Said::new(&line.shown.text, line.lang.as_deref());
    let sentences = said.sentences();
    let holds = |k: &usize| {
        sentences[*k].chars.start < at.end.max(at.start + 1) && at.start < sentences[*k].chars.end
    };
    let first = (0..sentences.len()).find(holds)?;
    let last = (first..sentences.len()).take_while(holds).last()?;
    let chars = sentences[first].chars.start..sentences[last].chars.end;
    let is_whole = first == 0 && last + 1 == sentences.len();
    quote(
        line,
        fact_id,
        chars,
        if is_whole {
            None
        } else {
            Some((first == 0, last + 1 == sentences.len()))
        },
    )
}

/// Everything that was said in this line.
pub fn whole(line: &Line, fact_id: Option<&str>) -> Option<Proof> {
    let text = &line.shown.text;
    let from = text.chars().take_while(|c| c.is_whitespace()).count();
    quote(
        line,
        fact_id,
        from..from + text.trim().chars().count(),
        None,
    )
}

/// `open`: whether the quote begins and ends with the line. A line carries no times for its words, only for its facts. So
/// the times of a part reach from the fact before it to the fact behind it: they may play a little more, never less.
fn quote(
    line: &Line,
    fact_id: Option<&str>,
    chars: Range<usize>,
    open: Option<(bool, bool)>,
) -> Option<Proof> {
    let end = line.end_ms.filter(|end| *end > line.start_ms)?;
    let quote: String = line
        .shown
        .text
        .chars()
        .skip(chars.start)
        .take(chars.len())
        .collect();
    let (mut start_ms, mut end_ms) = (line.start_ms, end);
    if let Some((begins, ends)) = open {
        for (fact, sound) in line
            .facts
            .iter()
            .filter_map(|fact| Some((place(line, fact), fact.sound?)))
        {
            if !begins && fact.end <= chars.start {
                start_ms = start_ms.max(sound[1]);
            }
            if !ends && fact.start >= chars.end {
                end_ms = end_ms.min(sound[0]);
            }
        }
        if start_ms >= end_ms || end_ms > end {
            (start_ms, end_ms) = (line.start_ms, end);
        }
    }
    (!quote.is_empty()).then(|| Proof::ThisCall {
        line_id: line.id.clone(),
        fact_id: fact_id.map(str::to_string),
        start_ms,
        end_ms,
        said_by: line.side,
        quote_lang: line
            .lang
            .clone()
            .unwrap_or_else(|| guess_lang(&quote).to_string()),
        quote,
    })
}
