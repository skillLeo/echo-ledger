//! One ear has only a day, and the other one the same day with a word that sounds like a month ("the 9th of Ogust", see
//! [`madad_core::months`]), or only one of the two has the month at all. Nobody knows then which of the two was said.

use madad_core::months::{day_alone, day_and_month, is_said_beside, strange};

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

fn date_of(new: &WithMonth) -> Option<(u8, u8)> {
    new.piece.core.as_ref().and_then(day_and_month)
}

fn has_day_alone(piece: &Piece, day: Option<u8>) -> bool {
    piece.core.as_ref().is_some_and(|core| day.is_some() && day_alone(core) == day)
}

/// Where one ear has only a day and the other one the same day with such a word, the second one becomes that date. The two differ then, and
/// the comparison asks. Both with the same strange month stay as they are. What counts is the day itself: the same month beside another day of
/// the line says nothing about it. Gives the words of each ear that a question writes in another way.
pub(super) fn second_reading((one, ones): (&Text, &mut [Piece]), (two, twos): (&Text, &mut [Piece])) -> [Vec<(Span, String)>; 2] {
    let (first, second) = (with_months(one, ones, two), with_months(two, twos, one));
    // Every place of this day in the line of one ear, in their order: whether the month was heard there.
    let places = |pieces: &[Piece], found: &[WithMonth], date: (u8, u8)| -> Vec<bool> {
        let of = |(k, piece): (usize, &Piece)| match piece.core.as_ref().and_then(day_and_month) {
            Some(whole) => (whole == date).then_some(true),
            None => has_day_alone(piece, Some(date.0)).then(|| found.iter().any(|new| new.k == k && date_of(new) == Some(date))),
        };
        pieces.iter().enumerate().filter_map(of).collect()
    };
    let is_new = |new: &WithMonth| {
        date_of(new).is_some_and(|date| {
            let (one, two) = (places(ones, &first, date), places(twos, &second, date));
            !one.is_empty() && !two.is_empty() && one != two && [&one, &two].iter().any(|places| places.contains(&false))
        })
    };
    let news = [first.iter().map(is_new).collect::<Vec<_>>(), second.iter().map(is_new).collect()];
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

/// Whether only one of two dates has a month, and the other ear has not written that month in its own way beside its day: "7 June" and "the 7th".
pub(super) fn is_in_one(one: (&Text, &Piece), two: (&Text, &Piece)) -> bool {
    let (month, day, other) = match (month_of(one.1), month_of(two.1)) {
        (Some(month), None) => (month, two, one.0),
        (None, Some(month)) => (month, one, two.0),
        _ => return false,
    };
    !is_said_beside(&day.0.read, day.0.lang, day.1.at, month, &other.read)
}

fn with_months(text: &Text, pieces: &[Piece], other: &Text) -> Vec<WithMonth> {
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
    strange(&text.read, text.lang, &other.read).into_iter().filter_map(of).collect()
}
