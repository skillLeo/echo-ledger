//! Where a long line is cut (docs/MADAD_CONTRACT.md 6, "A line is cut"): at a sentence end, a comma or a pause near 160
//! units (UTF-16); after 12 seconds at the next small pause; at the latest after 18 seconds; never inside a fact or a
//! name. Pure and without a clock: the words' own times say how long the line is, however late they came.
//!
//! Only words the engine will not change any more go into the cut line. Whether a price or a date goes on is seen only
//! in the words after it ("fifteen" - "thousand", "the fifteenth" - "of January"), so a cut waits for [`AHEAD`] more
//! settled words, unless a sentence ends there or a long pause says that it is over.
//!
//! Who cuts. **Soniox: we cut our own words.** It can be asked to end a line (`finalize`), but it then ends it at the
//! sound that came last, in the middle of a word or a price, and settles that sound with less of what follows to go by.
//! Its settled words never change, so cutting them here costs no accuracy and no message to it. **AssemblyAI: we cut our
//! own words** too, for the same reason: its `ForceEndpoint` ends the turn where the sound is now, and a turn's words
//! settle one by one (`word_is_final`) while it goes on. **ElevenLabs: nobody can cut before its text is committed**: an
//! uncommitted text may still change as a whole and carries no times. Its own silence rule commits it (`stream` forces
//! that after 2 s without text), and a committed text that is too long is cut here, by its length and marks alone.

use std::cell::LazyCell;

use madad_core::names::NameList;
use madad_core::{key_facts, text as shared};

use crate::protocol::{HeardWord, ends_a_sentence, is_title, letters, translated_letters, translates_all};

/// A line is cut near this many UTF-16 units: about two rows in the call window.
pub const NEAR_UNITS: usize = 160;
/// Near: not shorter than this, not longer than that. A sentence end may lie a little further away than a comma.
const NEAR_FROM: usize = 110;
const NEAR_TO: usize = 220;
/// After this long, at the next small pause.
pub const LONG_MS: u64 = 12_000;
/// No line is longer than this.
pub const LONGEST_MS: u64 = 18_000;
/// No line has more units than this, whatever is in it (the record takes no longer one).
pub const MOST_UNITS: usize = 2_000;
/// A pause of somebody who has finished a thought, and one between two words said with a breath.
const PAUSE_MS: u64 = 450;
const SMALL_PAUSE_MS: u64 = 120;
/// When a line must be cut and nothing in it says where, it keeps at least this much of its time.
const FORCED_FROM_MS: u64 = 8_000;
/// Settled words after a cut that show no fact goes on over it.
pub const AHEAD: usize = 3;

/// How well a line ends at one place, the better the higher.
#[derive(Clone, Copy, Debug, PartialEq, Eq, PartialOrd, Ord)]
enum Rest {
    /// Between two words of a sentence.
    None,
    SmallPause,
    Pause,
    Comma,
    Sentence,
}

/// What may happen between two words.
#[derive(Clone, Copy, Debug, PartialEq, Eq, PartialOrd, Ord)]
enum Hold {
    Free,
    /// Between two facts that belong together, or beside a "not": only when there is no other place.
    Rather,
    /// Inside a fact or a name.
    Never,
}

/// One place between two words: after `words` of them.
#[derive(Clone, Copy, Debug)]
struct Place {
    words: usize,
    units: usize,
    ms: Option<u64>,
    rest: Rest,
    /// What was said since shows that nothing before it goes on.
    clear: bool,
}

/// After how many of `words` the line ends (none: it goes on). The first `settled` will not change any more; the rest is
/// the engine's guess, and nothing of it goes into the cut line. `closed`: the engine has ended the line, so what fits
/// one line stays one. `lang` is the line's language, `names` the names of the call. Asked again for what is left, it
/// cuts that too.
pub fn cut(words: &[HeardWord], settled: usize, closed: bool, lang: Option<&str>, names: Option<&NameList>) -> Option<usize> {
    let settled = settled.min(words.len());
    let text = |words: &[HeardWord]| words.iter().map(|word| units(&word.text) + 1).sum::<usize>().saturating_sub(1);
    let start = words.iter().find_map(|word| word.start_ms);
    let since = |at: Option<u64>| Some(at?.saturating_sub(start?));
    // Cheap first: most lines are short, and end by themselves.
    let (long, spoken) = (text(&words[..settled]), since(words[..settled].iter().rev().find_map(|word| word.end_ms)));
    let all = since(words.iter().rev().find_map(|word| word.end_ms));
    if long < NEAR_UNITS && spoken.is_none_or(|ms| ms < LONG_MS) && all.is_none_or(|ms| ms <= LONGEST_MS) {
        return None;
    }
    if closed && long <= NEAR_TO && all.is_none_or(|ms| ms <= LONGEST_MS) {
        return None;
    }
    let places = places(words, settled, closed);
    // The facts and names are looked for only once there is a place to end at: a line grows with every word.
    let holds = LazyCell::new(|| holds(words, lang, names));
    let ends = |place: &&Place| place.clear && holds[place.words] == Hold::Free;
    // Near 160 units: the best rest there is, and of two alike the nearer one.
    let near = places.iter().filter(|p| p.rest >= Rest::Pause && (NEAR_FROM..=NEAR_TO).contains(&p.units) && p.ms.is_none_or(|ms| ms <= LONGEST_MS)).filter(ends);
    if long >= NEAR_UNITS
        && let Some(place) = near.max_by_key(|p| (p.rest, std::cmp::Reverse(p.units.abs_diff(NEAR_UNITS))))
    {
        return Some(place.words);
    }
    // After 12 s: the next small pause.
    let after = |place: &&Place| place.ms.is_some_and(|ms| (LONG_MS..=LONGEST_MS).contains(&ms));
    if let Some(place) = places.iter().filter(after).filter(|p| p.rest >= Rest::SmallPause).find(ends) {
        return Some(place.words);
    }
    // 18 s are over (a word ends after them), or the line has all the units it may have: now.
    let late = all.is_some_and(|ms| ms > LONGEST_MS);
    let full = long > MOST_UNITS || (start.is_none() && long > NEAR_TO * 2);
    if !late && !full {
        return None;
    }
    let fits = |place: &&Place| place.ms.is_none_or(|ms| ms <= LONGEST_MS) && place.units <= MOST_UNITS;
    let enough = |place: &&Place| place.ms.is_none_or(|ms| ms >= FORCED_FROM_MS) && (start.is_some() || place.units >= NEAR_FROM);
    // The words that end before the limit are not all settled yet: a better place may still come among them.
    let waits = late && words[settled..].iter().any(|word| since(word.end_ms).is_some_and(|ms| ms <= LONGEST_MS));
    let best = |hold: Hold, clear: bool, long: bool| {
        let fit = places.iter().filter(fits).filter(|p| holds[p.words] <= hold && (p.clear || !clear) && (!long || enough(p)));
        fit.max_by_key(|p| (p.rest, p.words)).map(|p| p.words)
    };
    let found = best(Hold::Free, true, true).or_else(|| if waits { None } else { best(Hold::Free, false, true).or_else(|| best(Hold::Rather, false, true)).or_else(|| best(Hold::Rather, false, false)) });
    // Nothing but one fact, longer than a line may be: only the hard limit cuts that.
    found.or_else(|| if long > MOST_UNITS { places.iter().filter(|p| p.units <= MOST_UNITS).max_by_key(|p| p.words).map(|p| p.words) } else { None })
}

/// So many letters at the end of what was heard may still wait for their translation: about five seconds of speech.
const NOT_YET_TRANSLATED: f64 = 60.0;

/// How many words of a translation go with `said`, the words of a line up to a cut that `rest` follows. `ours`: what has
/// come of the translation since the cut before, each word with how many words of the stream's line had been heard by
/// then; `from` of those lie before `said`. `whole`: all of it has come. None: all there is so far, and more may come.
///
/// An engine doesn't say which words a translated word belongs to. What came before a later word was heard is `said`'s
/// for sure. A line that ends with its sentence takes the translation up to the end of that sentence; one that ends
/// inside a sentence takes its share by length, if it can up to a comma. What was answered once stays so.
pub fn translation_share(said: &[HeardWord], rest: &[HeardWord], ours: &[(&str, usize)], from: usize, whole: bool) -> Option<usize> {
    let text = |words: &[(&str, usize)]| words.iter().map(|(word, _)| *word).collect::<Vec<_>>().join(" ");
    let all = |words: &[HeardWord]| words.iter().map(|word| letters(&word.text)).sum::<usize>() as f64;
    let sure = ours.iter().take_while(|(_, heard)| *heard <= from + said.len()).count();
    let sentence = said.last().is_some_and(|word| ends_a_sentence(&word.text));
    let line = said.iter().map(|word| word.text.as_str()).collect::<Vec<_>>().join(" ");
    if sentence {
        let ends = |at: &usize| ends_a_sentence(ours[at - 1].0) && translates_all(&line, &text(&ours[..*at]));
        if let Some(at) = (sure.max(1)..=ours.len()).find(ends) {
            return Some(at);
        }
    }
    // The letters that have come up to each word.
    let come: Vec<f64> = ours.iter().scan(0, |sum, (word, _)| { *sum += letters(word); Some(*sum as f64) }).collect();
    let last = come.last().copied().unwrap_or(0.0);
    let (expected, upto) = if whole {
        (last * all(said) / (all(said) + all(rest)).max(1.0), ours.len())
    } else {
        let guess = translated_letters(&line, &text(ours));
        // Enough has come after it to see where it ends.
        let enough = guess * if sentence { 1.8 } else { 1.5 };
        let upto = come.iter().position(|sum| *sum >= enough)?;
        // What has come is the translation of all that was heard since the cut before, but for the last few seconds. That
        // says how long a translation of these words really is; the guess alone would be further off with each line.
        let (letters, heard) = (all(said), all(said) + all(rest));
        let by_length = |heard: f64| last * letters / heard.max(letters).max(1.0);
        (guess.clamp(by_length(heard), by_length(heard - NOT_YET_TRANSLATED)), upto)
    };
    let off = |at: usize| {
        let sum = if at == 0 { 0.0 } else { come[at - 1] };
        let rest = match at.checked_sub(1).map(|last| ours[last].0) {
            Some(word) if ends_a_sentence(word) => 0.25,
            Some(word) if ends_with_a_comma(word) => 0.15,
            _ => 0.0,
        };
        (sum - expected).abs() / expected.max(1.0) - rest
    };
    (sure.min(upto)..=upto).min_by(|a, b| off(*a).total_cmp(&off(*b)))
}

/// Every place a line of the settled words can end at. There is always a word after it, so that its pause is known.
fn places(words: &[HeardWord], settled: usize, closed: bool) -> Vec<Place> {
    let start = words.iter().find_map(|word| word.start_ms);
    let mut length = 0;
    let mut places = Vec::new();
    let mut ended = None;
    for (at, word) in words[..settled.min(words.len().saturating_sub(1))].iter().enumerate() {
        length += units(&word.text) + usize::from(at > 0);
        ended = word.end_ms.or(ended);
        let next = &words[at + 1];
        let pause = word.end_ms.zip(next.start_ms).map(|(end, start)| start.saturating_sub(end));
        let rest = if ends_a_sentence(&word.text) {
            Rest::Sentence
        } else if ends_with_a_comma(&word.text) {
            Rest::Comma
        } else {
            match pause {
                Some(ms) if ms >= PAUSE_MS => Rest::Pause,
                Some(ms) if ms >= SMALL_PAUSE_MS => Rest::SmallPause,
                _ => Rest::None,
            }
        };
        let place = at + 1;
        let clear = closed || rest == Rest::Sentence || pause.is_some_and(|ms| ms >= PAUSE_MS * 2) || settled >= place + AHEAD;
        places.push(Place { words: place, units: length, ms: ended.zip(start).map(|(end, start)| end.saturating_sub(start)), rest, clear });
    }
    places
}

/// What each place between two words is inside of (index: the words before it).
fn holds(words: &[HeardWord], lang: Option<&str>, names: Option<&NameList>) -> Vec<Hold> {
    let text = words.iter().map(|word| word.text.as_str()).collect::<Vec<_>>().join(" ");
    // Where each word begins in the text, in characters.
    let mut begins = Vec::with_capacity(words.len());
    let mut at = 0;
    for word in words {
        begins.push(at);
        at += word.text.chars().count() + 1;
    }
    let word_at = |place: usize| begins.partition_point(|begin| *begin <= place).saturating_sub(1);
    let mut spans: Vec<(usize, usize, bool)> = Vec::new();
    let mut months: Vec<(usize, usize)> = Vec::new();
    // A day said with its month: the reader takes both for one date, without the "the" before it.
    let mut dates: Vec<usize> = Vec::new();
    let lang = lang.unwrap_or_else(|| key_facts::guess_lang(&text));
    for fact in key_facts::read(&text, Some(lang)) {
        if let (Ok(from), Ok(to)) = (usize::try_from(fact.start), usize::try_from(fact.end))
            && from < to
        {
            let (first, last) = (word_at(from), word_at(to - 1));
            spans.push((first, last, fact.kind == "not"));
            if fact.kind == "month" {
                months.push((first, last));
            } else if fact.kind == "date" && last > first {
                dates.push(first);
            }
        }
    }
    for name in names.map(|names| names.find(&text, lang)).unwrap_or_default() {
        if name.start < name.end {
            spans.push((word_at(name.start), word_at(name.end - 1), false));
        }
    }
    spans.extend(written_names(words));
    // A long number said digit by digit: one number, however the reader takes it.
    spans.extend(runs(words, |word| word.text.chars().any(char::is_numeric) && !word.text.chars().any(char::is_alphabetic)));
    spans.sort_unstable();
    let mut holds = vec![Hold::Free; words.len() + 1];
    let mut hold = |place: usize, how: Hold| {
        if let Some(now) = holds.get_mut(place) {
            *now = (*now).max(how);
        }
    };
    for &(first, last, not) in &spans {
        (first + 1..=last).for_each(|place| hold(place, Hold::Never));
        // "The fifteenth of January": the reader leaves the article out.
        if !not && first > 0 && words[first - 1].text.eq_ignore_ascii_case("the") {
            hold(first, Hold::Never);
        }
        // "We can not": the word that turns the sentence round stays with what it turns round.
        if not {
            hold(first, Hold::Rather);
            hold(last + 1, Hold::Rather);
        }
    }
    // "4 to 5 thousand", "on Friday at three": facts with at most one word between them belong together, unless a
    // sentence ends there.
    for two in spans.windows(2) {
        let ((_, last, _), (next, ..)) = (two[0], two[1]);
        if next > last && next - last <= 2 {
            (last + 1..=next).filter(|place| !ends_a_sentence(&words[place - 1].text)).for_each(|place| hold(place, Hold::Rather));
        }
    }
    // What the reader takes for less than it is: a day said in words before its month or after it ("the fifteenth of
    // January", "الخامس عشر من يناير"), and an hour said in words after "الساعة" ("الساعة الثالثة إلا ربع").
    let hours = words.iter().enumerate().filter(|(_, word)| word.text.trim_start_matches('و') == "الساعة").map(|(at, _)| (at + 1, at + 3));
    let days = months.iter().map(|&(first, last)| (first.saturating_sub(2).max(1), last + 1));
    let dates = dates.iter().map(|&first| (first.max(1), first.max(1)));
    for (from, to) in days.chain(dates).chain(hours).map(|(from, to)| (from, to.min(words.len()))) {
        let open = |place: &usize| !ends_a_sentence(&words[place - 1].text) && !ends_with_a_comma(&words[place - 1].text);
        (from..=to).filter(open).for_each(|place| hold(place, Hold::Never));
    }
    // A title belongs to the name after it.
    for (at, word) in words.iter().enumerate().filter(|(_, word)| is_title(&word.text)) {
        if at + 1 < words.len() && word.text.ends_with('.') {
            hold(at + 1, Hold::Never);
        }
    }
    holds
}

/// Names nobody has in a list: two or more words in a row with a capital letter, inside a sentence (languages written in
/// Latin letters).
fn written_names(words: &[HeardWord]) -> Vec<(usize, usize, bool)> {
    let capital = |word: &HeardWord| {
        let mut letters = word.text.trim_start_matches(|c: char| !c.is_alphanumeric()).chars();
        letters.next().is_some_and(char::is_uppercase) && letters.next().is_some_and(char::is_lowercase)
    };
    runs(words, capital)
}

/// The runs of two words or more that all are `like`, none of them going on over a sentence end or a comma.
fn runs(words: &[HeardWord], like: impl Fn(&HeardWord) -> bool) -> Vec<(usize, usize, bool)> {
    let mut runs = Vec::new();
    let mut first = None;
    for (at, word) in words.iter().enumerate() {
        if !like(word) {
            first = None;
            continue;
        }
        let from = *first.get_or_insert(at);
        let over = ends_a_sentence(&word.text) || ends_with_a_comma(&word.text) || words.get(at + 1).is_none_or(|next| !like(next));
        if over {
            if at > from {
                runs.push((from, at, false));
            }
            first = None;
        }
    }
    runs
}

fn units(text: &str) -> usize {
    text.encode_utf16().count()
}

fn ends_with_a_comma(word: &str) -> bool {
    shared::strip(word).ends_with([',', ';', ':', '\u{60c}', '\u{61b}'])
}
