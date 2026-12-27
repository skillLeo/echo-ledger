//! What one line and its facts may be: pure rules on the record, no time and no messages. Everything here gives a line
//! that fits the contract, whatever came in.

use serde_json::Value;

use super::places::{at, fits, overlap, put, units, word_places};
use super::row::MOST_UNITS;
use crate::facts;
use crate::record::{Ear, Fact, Line, Place, RangeEnd, Reading, Side, Sound, State};

/// Section 4.3.
pub const KINDS: [&str; 17] = [
    "amount", "number", "percent", "duration", "time", "date", "weekday", "day", "month", "per", "prayer", "event", "code", "not", "name", "yesno", "word",
];

/// The state of a finished line: the worst of its facts (section 5). One that was cut is never clear, also without a fact.
pub fn state_of(line: &Line, settled: bool) -> State {
    let facts = &line.facts;
    let worst = [State::Ask, State::Checking, State::Unsure, State::NotChecked, State::Held].into_iter().find(|state| facts.iter().any(|fact| fact.state == *state));
    match worst {
        Some(state) => state,
        None if line.cut && settled => State::NotChecked,
        None if settled || !facts.is_empty() => State::Clear,
        None => State::Held,
    }
}

/// A lost "not", a yes and a name are never clear with one ear (section 5).
pub fn needs_two(kind: &str) -> bool {
    matches!(kind, "not" | "yesno" | "name")
}

/// While one of these is open in a line, nothing of the line is used (section 2, rule 5).
pub fn turns_the_line(kind: &str) -> bool {
    matches!(kind, "not" | "yesno")
}

/// Whether the fact is open and may turn the whole line round: it is a "not" or a yes itself, or one ear heard a "not" in its
/// place ("50% or not 50%?").
pub fn is_line_open(fact: &Fact) -> bool {
    let kinds = [fact.kind.as_str()].into_iter().chain(fact.readings.iter().filter_map(|reading| reading.kind.as_deref()));
    fact.state != State::Clear && kinds.into_iter().any(turns_the_line)
}

/// Whether news about a fact brings a "not" or a yes that its record, `old`, does not have, or says that nobody said the one it has: a new
/// reading, or more ears for another one than the value of a clear fact. A line for which such news cannot be kept is not as sure as it
/// looks. An open question that holds the reading already is as open as before.
pub fn may_turn(news: &Fact, old: Option<&Fact>) -> bool {
    let before = old.map(|old| kind_of_readings(old, &news.kind)).unwrap_or_default();
    let clear = old.filter(|old| old.state == State::Clear).and_then(reading_of);
    let is_turning = |fact: &Fact| turns_the_line(&fact.kind);
    let of_fact = is_turning(news) || old.is_some_and(is_turning);
    add_readings(news, &before, &news.readings).iter().enumerate().any(|(k, reading)| {
        let is_news = before.get(k).is_none_or(|known| clear.is_some_and(|clear| clear != k) && known.ears < reading.ears);
        is_news && (of_fact || reading.kind.as_deref().is_some_and(turns_the_line))
    })
}

/// Whether the fact has a value somebody said.
pub fn is_said(fact: &Fact) -> bool {
    fact.value.as_ref().is_some_and(|value| !value.is_null())
}

/// The fact with the value of one of its readings.
fn as_reading(fact: &Fact, reading: &Reading) -> Fact {
    // The person is the one of the fact's own value: another name is another person, or nobody knows whose it is.
    let name_id = fact.name_id.clone().filter(|_| reading.value == fact.value);
    let kind = reading.kind.clone().unwrap_or_else(|| fact.kind.clone());
    // What else its own words may mean, "at 9" an hour, is nothing that the words of another reading say: "9 August".
    let is_own = kind == fact.kind && reading.value == fact.value;
    let (also, two_meanings) = if is_own { (fact.also.clone(), fact.two_meanings.clone()) } else { Default::default() };
    Fact { kind, value: reading.value.clone(), unit: reading.unit.clone(), name_id, also, two_meanings, ..fact.clone() }
}

fn is_same_reading(fact: &Fact, a: &Reading, b: &Reading) -> bool {
    match (&a.value, &b.value) {
        (None, None) => a.text == b.text,
        (Some(_), Some(_)) => facts::same(&as_reading(fact, a), &as_reading(fact, b)),
        _ => false,
    }
}

/// Which of its readings the fact has now.
pub fn reading_of(fact: &Fact) -> Option<usize> {
    fact.readings.iter().position(|reading| match (&fact.value, &reading.value) {
        (None, None) => true,
        (Some(_), Some(_)) => facts::same(&as_reading(fact, reading), fact),
        _ => false,
    })
}

/// Which reading stands in the text of a line, which has no open question in it.
pub fn standing(line: &Line, fact: &Fact) -> Option<usize> {
    let words = at(&line.shown.text, fact.in_shown)?;
    let by_words = fact.readings.iter().position(|reading| is_same_words(words, &reading.text));
    let is_ear1s = line.shown.from == Ear::Ear1 && !line.shown.corrected && fact.state != State::Clear;
    by_words.or(if is_ear1s { Some(0) } else { reading_of(fact) })
}

/// A fact that is not clear has the value whose words stand in the text (`k` of its readings): a value changes only together
/// with them. Where nothing stands, because one ear lost a "not", it keeps the "not".
pub fn as_it_stands(fact: Fact, k: Option<usize>) -> Fact {
    k.and_then(|k| with_reading(&fact, k)).filter(is_said).unwrap_or(fact)
}

/// Arabic writes "and", "with", "for" and "the" in one piece with the next word.
fn is_same_words(words: &str, wanted: &str) -> bool {
    let (words, wanted) = (words.to_lowercase(), wanted.to_lowercase());
    let is_start = |start: &str| {
        let start = start.strip_suffix('ـ').unwrap_or(start);
        let start = start.strip_prefix(['و', 'ف', 'ب', 'ل', 'ك']).unwrap_or(start);
        matches!(start, "" | "ال")
    };
    words == wanted || (!wanted.is_empty() && words.strip_suffix(wanted.as_str()).is_some_and(is_start))
}

/// Adds what was heard about a fact and is not in its record yet: how many ears each reading has now. Its value stays.
pub fn add_votes(fact: &mut Fact, other: &Fact) {
    fact.readings = add_readings(fact, &fact.readings, &kind_of_readings(other, &fact.kind));
    fact.ears = reading_of(fact).map(|k| fact.readings[k].ears).or(fact.ears);
}

/// Whether the fact says something else than ear 1 wrote (`changed` in `fact.clear`).
pub fn is_changed(fact: &Fact) -> bool {
    reading_of(fact) != Some(0)
}

/// The fact with one of its readings as its value.
pub fn with_reading(fact: &Fact, k: usize) -> Option<Fact> {
    let reading = fact.readings.get(k)?;
    reading.value.as_ref()?;
    let mut now = as_reading(fact, reading);
    now.ears = Some(reading.ears);
    if now.kind != fact.kind {
        // The kind of the fact is the one its readings are read by, so they all say their own kind from now on.
        for reading in &mut now.readings {
            let kind = reading.kind.take().unwrap_or_else(|| fact.kind.clone());
            reading.kind = (kind != now.kind).then_some(kind);
        }
        now.per = None;
        now.range = None;
        now.also = Vec::new();
    }
    Some(now)
}

/// Readings stay in the order they were heard and never go away (section 4.3): what is new comes behind them.
fn add_readings(fact: &Fact, old: &[Reading], news: &[Reading]) -> Vec<Reading> {
    // "The 14th" and "14 August" can be one day, and still only one of them says the month.
    let may_be_one = |one: &Reading, two: &Reading| facts::is_about_other(&fact.kind, old) || !facts::is_month_in_one(&fact.kind, one, two);
    let mut all = old.to_vec();
    for reading in news {
        match all.iter_mut().find(|one| is_same_reading(fact, one, reading) && may_be_one(one, reading)) {
            Some(one) => one.ears = one.ears.max(reading.ears),
            None => all.push(reading.clone()),
        }
    }
    all
}

/// A fact from outside made safe for this line. `old` is the fact it is news about. Its places fit the texts, its value is
/// one of its readings and no reading of `old` is lost. `None`: nothing can be done with it.
pub fn mend(mut fact: Fact, old: Option<&Fact>, line: &Line, shown: &str, lang: &str) -> Option<Fact> {
    let heard = line.heard.as_ref().map_or("", |heard| heard.text.as_str());
    // Where its place takes the words beside it on the screen, it takes them in what was heard too: the places behind it count from there.
    let grew = |before: Place, now: Place| now[0] <= before[0] && before[1] <= now[1] && old.is_some_and(|old| old.in_shown != fact.in_shown);
    fact.in_heard = match (old.and_then(|old| old.in_heard), fact.in_heard) {
        (Some(before), Some(now)) if grew(before, now) => Some(now),
        (before, now) => before.or(now),
    };
    if !KINDS.contains(&fact.kind.as_str()) || !fits(shown, fact.in_shown) || !fits(heard, fact.in_heard?) {
        return None;
    }
    if let Some(old) = old {
        fact.id.clone_from(&old.id);
    }
    fact.in_translation = None;
    fact.question = None;

    let kind = fact.kind.clone();
    let spoken = at(heard, fact.in_heard?)?.to_string();
    for reading in &mut fact.readings {
        reading.ears = reading.ears.max(1);
        if reading.text.trim().is_empty() {
            reading.text.clone_from(&spoken);
        }
        if reading.kind.as_deref() == Some(kind.as_str()) {
            reading.kind = None;
        }
    }
    let mut before: Vec<Reading> = old.map(|old| kind_of_readings(old, &kind)).unwrap_or_default();
    if old.is_some_and(|old| has_month_now(&fact, old)) {
        before.clear();
    }
    let news = std::mem::take(&mut fact.readings);
    fact.readings = add_readings(&fact, &before, &news);
    // Its place may have taken the words beside it, "ما نقدر" for "ما". A reading that still says only its own word would lose them
    // as soon as the question stands there.
    if old.is_some_and(|old| old.in_shown != fact.in_shown) {
        for reading in &news {
            let is_it = |one: &Reading| is_same_reading(&fact, one, reading) && !facts::is_month_in_one(&fact.kind, one, reading);
            if let Some(k) = fact.readings.iter().position(is_it) {
                fact.readings[k].text.clone_from(&reading.text);
            }
        }
    }
    let mine = reading_of(&fact)?;
    fact.ears = Some(fact.readings[mine].ears);
    fact.tries = Some(fact.tries.unwrap_or(0).min(3).max(old.and_then(|old| old.tries).unwrap_or(0)));

    let (start, end) = (line.start_ms, line.end_ms.unwrap_or(line.start_ms + 1));
    let inside = |[from, to]: [u64; 2]| from < to && from >= start && to <= end;
    fact.sound = fact.sound.filter(|sound| inside(*sound)).or(old.and_then(|old| old.sound)).or(Some([start, end]));

    if fact.state == State::Clear && !may_be_clear(&fact, line, lang) {
        fact.state = State::Held;
    }
    Some(fact)
}

/// Ear 1 wrote "14th of Ogust", and the line had only the 14th of it. Now its own words are read as 14 August: what the line had is no
/// reading of anybody any more, and the fact takes the word of the month too.
pub fn has_month_now(fact: &Fact, old: &Fact) -> bool {
    // News of other ears are about the words that the fact has already. Only a new reading of ear 1's own line has more of them.
    let has_more = |(was, now): (Place, Place)| was != now && now[0] <= was[0] && was[1] <= now[1];
    let was = kind_of_readings(old, &fact.kind);
    old.in_heard.zip(fact.in_heard).is_some_and(has_more)
        && matches!((&was[..], fact.readings.first()), ([was], Some(now)) if facts::says_more_than(&fact.kind, now, was))
}

/// The readings of a fact, said for another kind of it.
fn kind_of_readings(fact: &Fact, kind: &str) -> Vec<Reading> {
    let mut readings = fact.readings.clone();
    if fact.kind != kind {
        for reading in &mut readings {
            let own = reading.kind.take().unwrap_or_else(|| fact.kind.clone());
            reading.kind = (own != kind).then_some(own);
        }
    }
    readings
}

/// Whether the line was hard to hear. Then two ears may well write the same wrong word, so what they agree on gets a quiet check
/// too. When nobody knows how it sounded, it counts as good.
pub fn has_bad_sound(line: &Line) -> bool {
    matches!(line.sound, Some(Sound::Quiet | Sound::Clipped | Sound::Gaps))
}

/// Whether hearing alone may settle it, without an answer or a tap (section 5): more ears heard it than anything else in its place,
/// and two of them, or one when it sounds like no other value and the line was good to hear.
pub fn may_be_clear(fact: &Fact, line: &Line, lang: &str) -> bool {
    let (ears, mine) = (fact.ears.unwrap_or(1), reading_of(fact));
    let is_most = fact.readings.iter().enumerate().all(|(k, other)| Some(k) == mine || other.ears < ears);
    fact.value.is_some() && is_most && (ears >= 2 || (!has_bad_sound(line) && facts::sounds_like_no_other(fact, lang)))
}

/// Whether it stays clear when our user asked again and nobody heard anything else. An answer or a tap may have settled it, but not
/// for a kind that always needs two ears.
pub fn may_stay_clear(fact: &Fact) -> bool {
    fact.value.is_some() && !(needs_two(&fact.kind) && fact.ears.unwrap_or(1) < 2)
}

/// Facts that may stand in one list: in the order of the text, and none on top of another.
pub fn in_order(mut facts: Vec<Fact>) -> Vec<Fact> {
    facts.sort_by_key(|fact| fact.in_shown);
    let mut end = 0;
    facts.retain(|fact| {
        let fits = fact.in_shown[0] >= end;
        if fits {
            end = fact.in_shown[1];
        }
        fits
    });
    facts
}

/// The facts this one waits for before it may be clear: the other end of its range, and the "every month" of an amount
/// (section 4.3).
pub fn waits_for<'a>(fact: &'a Fact, facts: &'a [Fact]) -> Vec<&'a Fact> {
    let mut waits: Vec<&Fact> = Vec::new();
    if let Some(range) = &fact.range {
        waits.extend(facts.iter().find(|other| other.id == range.with));
    }
    if let Some(per) = fact.per.as_deref().filter(|_| fact.kind == "amount") {
        let said: Vec<&Fact> = facts.iter().filter(|other| other.kind == "per" && other.value.as_ref().and_then(Value::as_str) == Some(per)).collect();
        if !said.iter().any(|other| other.state == State::Clear) {
            waits.extend(said);
        }
    }
    waits
}

/// How often an amount is paid is what the fact beside it says ("a month"), so that changes only together with this one: "a
/// year", or nobody said it. `before`: the same facts before the change.
pub fn follow_per(before: &[Fact], facts: &mut [Fact]) {
    let says = |fact: &Fact| fact.value.as_ref().and_then(Value::as_str).filter(|_| fact.kind == "per").map(str::to_string);
    for k in 0..facts.len() {
        let (Some(old), "amount", "amount") = (before.get(k), before[k].kind.as_str(), facts[k].kind.as_str()) else { continue };
        let far = |other: &Fact| other.in_shown[0].abs_diff(old.in_shown[1]).min(old.in_shown[0].abs_diff(other.in_shown[1]));
        let beside = before.iter().enumerate().filter(|(_, other)| old.per.is_some() && says(other) == old.per).min_by_key(|(_, other)| far(other));
        if let Some((j, _)) = beside {
            facts[k].per = says(&facts[j]);
        }
    }
}

/// Gives every fact the state it may be painted in beside the others. `own` is what each one would be by itself. One that
/// is clear by itself and waits for another is painted like the other: `held` while that one is open, `not_checked` when it
/// stayed open. A doubt that waits like this keeps its red line until then, and with two readings until it is a question itself.
/// What was called "not checked" does not go back to grey. Returns the facts that wait.
pub fn with_partners(facts: &mut [Fact], own: &[State]) -> Vec<String> {
    let before: Vec<State> = facts.iter().map(|fact| fact.state).collect();
    for (fact, state) in facts.iter_mut().zip(own) {
        fact.state = *state;
    }
    // One may wait for another that waits itself, so the news travels at most once through the list.
    for _ in 0..facts.len() {
        let states: Vec<State> = facts.iter().zip(own).map(|(fact, own)| if *own == State::Clear { beside(fact, facts) } else { *own }).collect();
        if facts.iter().map(|fact| fact.state).eq(states.iter().copied()) {
            break;
        }
        for (fact, state) in facts.iter_mut().zip(states) {
            fact.state = state;
        }
    }
    let mut waiting = Vec::new();
    for ((fact, own), before) in facts.iter_mut().zip(own).zip(before) {
        if *own == State::Clear && fact.state != State::Clear {
            waiting.push(fact.id.clone());
            let stays = match fact.state {
                State::Held => matches!(before, State::Checking | State::NotChecked),
                _ => before == State::Checking && fact.readings.len() > 1,
            };
            if stays {
                fact.state = before;
            }
        }
    }
    waiting
}

/// The state of a fact that is clear by itself.
fn beside(fact: &Fact, facts: &[Fact]) -> State {
    let mut state = State::Clear;
    for other in waits_for(fact, facts) {
        match other.state {
            State::Clear => {}
            State::Held | State::Checking => return State::Held,
            _ => state = State::NotChecked,
        }
    }
    state
}

/// The facts that change together with this one: what it waits for, and what waits for it.
pub fn partners(fact: &Fact, facts: &[Fact]) -> Vec<String> {
    let waits = |one: &Fact, other: &Fact| {
        one.range.as_ref().is_some_and(|range| range.with == other.id)
            || (one.kind == "amount" && other.kind == "per" && one.per.is_some() && one.per.as_deref() == other.value.as_ref().and_then(Value::as_str))
    };
    facts.iter().filter(|other| other.id != fact.id && (waits(fact, other) || waits(other, fact))).map(|other| other.id.clone()).collect()
}

/// Every range names both of its ends. One whose other end is not there is an ordinary number. "4 to 5 thousand a month"
/// says it of both.
pub fn close_ranges(facts: &mut [Fact]) {
    struct End {
        id: String,
        of: Option<(String, RangeEnd)>,
        per: Option<String>,
    }
    let ends: Vec<End> = facts
        .iter()
        .map(|fact| End { id: fact.id.clone(), of: fact.range.as_ref().map(|range| (range.with.clone(), range.end)), per: fact.per.clone().filter(|_| fact.kind == "amount") })
        .collect();
    for fact in facts {
        let other = fact.range.as_ref().and_then(|range| {
            ends.iter().find(|other| other.id == range.with && other.id != fact.id && other.of.as_ref().is_some_and(|(with, end)| *with == fact.id && *end != range.end))
        });
        match other {
            None => fact.range = None,
            Some(other) if fact.kind == "amount" && fact.per.is_none() => fact.per.clone_from(&other.per),
            Some(_) => {}
        }
    }
}

/// Which of the old facts each new one is: they stand on the same words. No old one is used twice.
pub fn matching(old: &[(String, Place)], new: &[Place]) -> Vec<Option<String>> {
    let mut free: Vec<&(String, Place)> = old.iter().collect();
    new.iter()
        .map(|place| {
            let k = free.iter().position(|(_, one)| one == place).or_else(|| free.iter().position(|(_, one)| overlap(*one, *place)))?;
            Some(free.remove(k).0.clone())
        })
        .collect()
}

/// Other words at the place of one fact, and every fact at its new place. Without words the old ones go, and the fact stands
/// on a word beside them that no other fact has. `None`: it cannot be done, for example because nothing would be left.
pub fn put_words(line: &mut Line, fact_id: &str, words: &str) -> Option<()> {
    let k = line.facts.iter().position(|fact| fact.id == fact_id)?;
    let (text, place, edit) = put(&line.shown.text, line.facts[k].in_shown, words)?;
    if units(&text) > MOST_UNITS {
        return None;
    }
    let mut places: Vec<Place> = Vec::with_capacity(line.facts.len());
    for (i, fact) in line.facts.iter().enumerate() {
        places.push(if i == k { place } else { edit.moved(fact.in_shown)? });
    }
    if words.trim().is_empty() {
        let is_free = |place: &Place| places.iter().enumerate().all(|(i, other)| i == k || !overlap(*other, *place));
        let after_before = |place: &Place| places.iter().enumerate().all(|(i, other)| i == k || (i < k) == (other[0] < place[0]));
        let beside = word_places(&text).into_iter().filter(|word| word[0].abs_diff(place[0]) <= units(&text));
        places[k] = beside.filter(|word| is_free(word) && after_before(word)).min_by_key(|word| word[0].abs_diff(place[0]))?;
    }
    line.shown.text = text;
    for (fact, place) in line.facts.iter_mut().zip(places) {
        fact.in_shown = place;
    }
    Some(())
}

/// Writes in which texts the value of each fact does not stand (`missing`, section 4.3). The translation is looked at when
/// it is written.
pub fn note_missing(line: &mut Line) {
    let is_nothing = |reading: Option<&Reading>| reading.is_some_and(|reading| reading.value.as_ref().is_some_and(Value::is_null));
    for k in 0..line.facts.len() {
        let fact = &line.facts[k];
        let shown = standing(line, fact).filter(|_| fact.state != State::Ask).and_then(|k| fact.readings.get(k));
        let texts = [("heard", is_nothing(fact.readings.first())), ("shown", is_nothing(shown)), ("translation", fact.missing.iter().any(|text| text == "translation"))];
        let is_said = is_said(fact);
        line.facts[k].missing = texts.into_iter().filter(|(_, is_missing)| is_said && *is_missing).map(|(text, _)| text.to_string()).collect();
    }
}

/// Captions only (section 4.1).
pub fn is_used(line: &Line) -> bool {
    line.side != Side::Both
}

/// `s1`, `s2`: how the engines count the voices of one side.
pub fn is_speaker(name: &str) -> bool {
    name.strip_prefix('s').is_some_and(|number| !number.is_empty() && !number.starts_with('0') && number.bytes().all(|byte| byte.is_ascii_digit()))
}

/// `ar`, `en-GB`, `ur-Latn`.
pub fn is_lang(lang: &str) -> bool {
    let mut parts = lang.split('-');
    let first = parts.next().is_some_and(|part| (2..=3).contains(&part.len()) && part.bytes().all(|byte| byte.is_ascii_lowercase()));
    first && parts.all(|part| (1..=8).contains(&part.len()) && part.bytes().all(|byte| byte.is_ascii_alphanumeric()))
}
