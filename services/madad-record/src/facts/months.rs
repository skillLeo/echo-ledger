//! One ear has only a day, and the other one the same day with a word that sounds like a month ("the 9th of Ogust", see
//! [`madad_core::months`]), or only one of the two has the month at all. Nobody knows then which of the two was said.

use madad_core::months::{day_alone, day_and_month, is_near, sounds_like, strange};

use super::read::{Piece, Span, overlap};
use super::say;
use super::text::Text;

/// A day that would have a month: the number of its piece, and what that piece would be.
struct WithMonth {
    k: usize,
    piece: Piece,
    /// The word, and the name of the month in the language of the line: a question says that one.
    word: (Span, String),
}

fn month_of(piece: &Piece) -> Option<u8> {
    day_and_month(piece.core.as_ref()?).map(|(_, month)| month)
}

fn has_day_alone(piece: &Piece, day: Option<u8>) -> bool {
    piece.core.as_ref().is_some_and(|core| day.is_some() && day_alone(core) == day)
}

/// Where one ear has only a day and the other one the same day with such a word, the second one becomes that date. The two differ then, and
/// the comparison asks. Both with the same strange month stay as they are. Gives the words of each ear that a question writes in another way.
pub(super) fn second_reading((one, ones): (&Text, &mut [Piece]), (two, twos): (&Text, &mut [Piece])) -> [Vec<(Span, String)>; 2] {
    let (first, second) = (with_months(one, ones), with_months(two, twos));
    let is_new = |new: &WithMonth, others: &[Piece], strange: &[WithMonth]| {
        let found = new.piece.core.as_ref().and_then(day_and_month);
        let has_day = others.iter().any(|piece| has_day_alone(piece, found.map(|(day, _)| day)));
        let has_month = others.iter().chain(strange.iter().map(|other| &other.piece)).any(|piece| month_of(piece) == found.map(|(_, month)| month));
        has_day && !has_month
    };
    let news = [first.iter().map(|new| is_new(new, twos, &second)).collect::<Vec<_>>(), second.iter().map(|new| is_new(new, ones, &first)).collect()];
    let mut words = [Vec::new(), Vec::new()];
    for (((pieces, found), is_new), words) in [(ones, first), (twos, second)].into_iter().zip(news).zip(&mut words) {
        for new in found.into_iter().zip(is_new).filter(|(_, is_new)| *is_new).map(|(new, _)| new) {
            let old = &pieces[new.k];
            let covers = old.covers.iter().chain(&new.piece.covers).copied().collect();
            pieces[new.k] = Piece { range: old.range, covers, ..new.piece };
            words.push(new.word);
        }
    }
    words
}

/// Whether only one of two dates has a month, and the other ear has no word beside its day that sounds like that month: "7 June" and "the 7th".
pub(super) fn is_in_one(one: (&Text, &Piece), two: (&Text, &Piece)) -> bool {
    let (month, (text, day)) = match (month_of(one.1), month_of(two.1)) {
        (Some(month), None) => (month, two),
        (None, Some(month)) => (month, one),
        _ => return false,
    };
    let at = text.words_at(day.at);
    let is_it = |(n, word): (usize, &madad_core::text::Token)| is_near(n, at) && sounds_like(&text.slice((word.start, word.end)), month);
    !text.words.iter().enumerate().any(is_it)
}

fn with_months(text: &Text, pieces: &[Piece]) -> Vec<WithMonth> {
    let of = |one: madad_core::months::Strange| {
        // A name of the call and a word that is something else already are no month.
        if pieces.iter().any(|piece| overlap(piece.at, one.at)) {
            return None;
        }
        let day = day_and_month(&one.date).map(|(day, _)| day);
        let mut piece = Piece::of_core(one.date)?;
        piece.at = text.whole(piece.at);
        let k = pieces.iter().position(|old| overlap(old.at, piece.at) && has_day_alone(old, day))?;
        Some(WithMonth { k, piece, word: (one.at, say::month_name(one.month, text.lang)?) })
    };
    strange(&text.read, text.lang).into_iter().filter_map(of).collect()
}
