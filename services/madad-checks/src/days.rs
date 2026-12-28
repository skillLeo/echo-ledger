//! Checks 4 and 8: that day is a day off, and words the other side may not know.
//!
//! Which day is meant and whether it is off, code decides with `madad-days`. The first look says only whether they really
//! mean it, and for which topic. Nothing here is a guess: a day with two readings, a country without a table and a day that
//! is perhaps off are all quiet.

use std::ops::Range;
use std::sync::OnceLock;

use madad_core::data::strings;
use madad_core::key_facts::which_day;
use madad_days::clock::{City, Local, There, cities, city, there};
use madad_days::date::Date;
use madad_days::days::{self as calendar, Answer as Work, State as Certain, Who};
use madad_days::prayer::{self, Prayer};
use madad_days::said::{self, Said, When};
use madad_days::{money, said::Found as Read};
use madad_record::record::{Fact, Names, Proof, Side, SideOf};
use serde_json::{Value, json};

use crate::card::{CityTime, Clock, Day, DayOff, Finding, Proofs, What};
use crate::checks::{Case, Found};
use crate::known::Known;
use crate::line::Seen;
use crate::look::{Act, Looked, Use};
use crate::pack::{Topic, TopicKind};
use crate::words::{Phrases, WRITINGS};

/// A better day farther away than this helps nobody.
const DAYS_AWAY: i32 = 14;
const DAY_MS: i64 = 86_400_000;
/// Where somebody can be when nobody knows where: the first and the last clock on earth, in minutes ahead of UTC.
const EARTH: (i32, i32) = (-12 * 60, 14 * 60);

/// Whether check 4 shows its cards. In 15 ordinary calls 16 of 17 were wrong (27 December 2026): a Saturday that was over, a habit, small
/// talk. The first look is still asked about the day: a rule of our user may need the answer. [`crate::Checks::with_days_off`] has the
/// cards whatever this says. Only a build with MADAD_ALL_ON shows them: the owner's own trial.
const SHOWS_DAYS_OFF: bool = matches!(option_env!("MADAD_ALL_ON"), Some(on) if !on.is_empty());

/// What the two checks remember in one call.
pub(crate) struct Days {
    /// The words of check 8 that had their card, each with its line.
    told: Vec<(String, String)>,
    pub(crate) shows_days_off: bool,
}

impl Default for Days {
    fn default() -> Self {
        Days { told: Vec::new(), shows_days_off: SHOWS_DAYS_OFF }
    }
}

// ---- where both sides are

/// One side of the call.
pub(crate) struct Place<'a> {
    pub(crate) country: Option<&'a str>,
    city: Option<&'static City>,
    /// Its day at that moment. The first and the last one it can be when only the country is known, or nothing.
    pub(crate) today: (Date, Date),
}

/// Both sides when a line was spoken.
pub(crate) struct Places<'a> {
    me: Place<'a>,
    them: Place<'a>,
    /// In UTC.
    moment: Local,
}

/// The day and the minute in UTC, and how many minutes this clock is ahead of it.
fn wall(text: &str, later_ms: i64) -> Option<(Local, i32)> {
    let day = Date::parse(text.get(..10)?)?;
    let (time, zone) = text.get(11..)?.split_at_checked(8)?;
    let number = |part: Option<&str>| part?.parse::<u8>().ok().map(i32::from);
    let mut parts = time.split(':');
    let seconds = (number(parts.next())? * 60 + number(parts.next())?) * 60 + number(parts.next())?;
    let ahead = match zone.trim_start_matches(|c: char| c == '.' || c.is_ascii_digit()) {
        "Z" => 0,
        zone => {
            let (hours, minutes) = zone.get(1..)?.split_once(':')?;
            (number(Some(hours))? * 60 + number(Some(minutes))?) * if zone.starts_with('-') { -1 } else { 1 }
        }
    };
    let ms = i64::from(seconds) * 1_000 - i64::from(ahead) * 60_000 + later_ms;
    let day = day.plus(i32::try_from(ms.div_euclid(DAY_MS)).ok()?);
    Some((Local { day, minute: i32::try_from(ms.rem_euclid(DAY_MS) / 60_000).ok()? }, ahead))
}

fn shift(at: Local, minutes: i32) -> Local {
    let all = at.minute + minutes;
    Local { day: at.day.plus(all.div_euclid(1_440)), minute: all.rem_euclid(1_440) }
}

impl<'a> Place<'a> {
    fn new(side: &'a SideOf, moment: Local, ahead: Option<i32>) -> Self {
        let country = side.country.as_deref();
        let city = side.city.as_deref().and_then(city).filter(|city| country.is_none_or(|country| city.country == country));
        let clocks = match (ahead, city) {
            (Some(ahead), _) => (ahead, ahead),
            (None, Some(city)) => (city.offset(moment), city.offset(moment)),
            (None, None) => {
                let of_country = || cities().iter().filter(|city| country == Some(city.country.as_str())).map(|city| city.offset(moment));
                of_country().min().zip(of_country().max()).unwrap_or(EARTH)
            }
        };
        Place { country, city, today: (shift(moment, clocks.0).day, shift(moment, clocks.1).day) }
    }

    /// `None`: there is no table for this country.
    fn work(&self, who: Who) -> Option<calendar::Side<'_>> {
        let country = self.country.filter(|country| calendar::covers(country).is_some())?;
        Some(calendar::Side { country, part: self.city.and_then(|city| city.part.as_deref()), who })
    }

    fn is_one_of(&self, list: &str) -> Option<bool> {
        let country = self.country?;
        Some(words().countries[list].as_array().is_some_and(|all| all.iter().any(|known| known == country)))
    }
}

impl<'a> Places<'a> {
    /// `None`: nobody knows what day it is.
    pub(crate) fn new(known: &'a Known, at_ms: u64) -> Option<Self> {
        let call = known.call()?;
        // No call lasts longer than a day.
        let later_ms = (i64::try_from(at_ms).ok()? - i64::try_from(known.wall_at_ms).ok()?).clamp(-DAY_MS, DAY_MS);
        let (moment, ahead) = wall(&call.wall, later_ms)?;
        Some(Places { me: Place::new(&call.sides.me, moment, Some(ahead)), them: Place::new(&call.sides.them, moment, None), moment })
    }

    pub(crate) fn of(&self, side: Side) -> &Place<'a> {
        if side == Side::Me { &self.me } else { &self.them }
    }

    /// Those with a table, our own side first. Without ours nothing is said: a card about their days alone would tell our user to
    /// work on a day off of his own.
    fn at_work(&self, who: Who) -> Vec<calendar::Side<'_>> {
        let Some(me) = self.me.work(who) else { return Vec::new() };
        std::iter::once(me).chain(self.them.work(who)).collect()
    }

    /// After today on both sides.
    fn is_ahead(&self, day: Date) -> bool {
        day > self.me.today.1 && day > self.them.today.1
    }
}

/// The side that does not work on this day, ours before theirs.
fn off_for<'s>(sides: &[calendar::Side<'s>], day: Date) -> Option<(calendar::Side<'s>, Work)> {
    sides.iter().map(|side| (*side, calendar::day_off(*side, day))).find(|(_, work)| work.is_off())
}

/// Both sides surely work on it, the whole day.
fn is_good(sides: &[calendar::Side<'_>], day: Date) -> bool {
    !sides.is_empty() && sides.iter().all(|side| calendar::day_off(*side, day) == Work::Open)
}

// ---- the words

#[derive(Clone, Copy, PartialEq, Eq)]
enum Word {
    DayIsOff,
    GodWilling,
}

struct Words {
    /// For lines in English, Arabic, Urdu and Urdu in Latin letters.
    of: [Phrases<Word>; 4],
    countries: Value,
}

fn words() -> &'static Words {
    static WORDS: OnceLock<Words> = OnceLock::new();
    WORDS.get_or_init(|| {
        let table: Value = serde_json::from_str(include_str!("../data/day_words.json")).unwrap_or_default();
        let of = WRITINGS.map(|lang| {
            let mut phrases = Phrases::default();
            for (list, word) in [("day_is_off", Word::DayIsOff), ("god_willing", Word::GodWilling)] {
                for writing in ["en", lang] {
                    strings(&table[list][writing]).iter().for_each(|phrase| phrases.put(phrase, lang, false, word));
                }
            }
            phrases
        });
        Words { of, countries: table["countries"].clone() }
    })
}

pub(crate) fn ready() {
    words();
}

/// Where a word of this kind stands among these words of the line.
fn find(seen: &Seen, within: &Range<usize>, word: Word) -> Option<Range<usize>> {
    let lang = WRITINGS.iter().position(|known| *known == seen.lang).unwrap_or(0);
    let found = words().of[lang].find(&seen.words[within.clone()]);
    found.into_iter().find(|(_, is)| *is == word).map(|(at, _)| at.start + within.start..at.end + within.start)
}

// ---- the day a line names

/// One single day.
struct Named {
    day: Date,
    /// The words it was read from: the whole line, or one sentence.
    words: Range<usize>,
    /// The fact that says it best, as a place in `line.facts`.
    fact: Option<usize>,
}

/// The kinds that say a day, the most exact one first.
const DAYS: [&str; 5] = ["date", "day", "weekday", "event", "month"];

fn facts_in<'s>(seen: &'s Seen, words: &Range<usize>) -> impl Iterator<Item = (usize, &'s Fact, &'s Range<usize>)> {
    let words = words.clone();
    let all = seen.line.facts.iter().zip(&seen.places).enumerate().map(|(i, (fact, place))| (i, fact, place));
    all.filter(move |(_, _, place)| !place.is_empty() && words.start <= place.start && place.end <= words.end)
}

/// The letters from the first of these words to the last one, and where they begin.
fn text_of(seen: &Seen, words: &Range<usize>) -> Option<(String, usize)> {
    let from = seen.words.get(words.start)?.start;
    let to = seen.words.get(words.end.checked_sub(1)?)?.end;
    Some((seen.line.shown.text.chars().skip(from).take(to - from).collect(), from))
}

/// What these words say about a day. `None`: it is not the same on every day it can be where the speaker is.
pub(crate) fn said_days(seen: &Seen, words: &Range<usize>, speaker: &Place) -> Option<said::Answer> {
    let (text, from) = text_of(seen, words)?;
    let facts: Vec<Read> = facts_in(seen, words)
        .map(|(_, fact, place)| Read {
            kind: fact.kind.clone(),
            value: fact.value.clone().unwrap_or_default(),
            unit: fact.unit.clone(),
            text: text_of(seen, place).map(|(text, _)| text).unwrap_or_default(),
            start: seen.words[place.start].start - from,
            end: seen.words[place.end - 1].end - from,
            soft: fact.soft,
            // "Kal" has two meanings too, but there the verb says which one.
            doubtful: !fact.also.is_empty() || (!fact.two_meanings.is_empty() && fact.kind != "day"),
        })
        .collect();
    let line = Said { text: &text, lang: seen.lang, facts: &facts, which_day: which_day(&text, Some(seen.lang)) };
    let mut on = speaker.today.0;
    let answer = said::when(&line, on, speaker.country);
    while on < speaker.today.1 {
        on = on.plus(1);
        if said::when(&line, on, speaker.country) != answer {
            return None;
        }
    }
    Some(answer)
}

/// The one day these words mean. `None`: more than one, none, over, or a day that the moon may still move.
fn read(seen: &Seen, words: &Range<usize>, speaker: &Place) -> Option<Named> {
    let answer = said_days(seen, words, speaker)?;
    let When::Day(day) = answer.when else { return None };
    let fact = DAYS.iter().find_map(|kind| facts_in(seen, words).find(|(_, fact, _)| fact.kind == *kind)).map(|(i, ..)| i);
    (!answer.open && !answer.past && !answer.expected).then(|| Named { day, words: words.clone(), fact })
}

/// The days of a line. The whole line first, because "Friday. The fifteenth." is one day. When it says more than one, sentence
/// by sentence, but only those that say a day all by themselves.
fn named(seen: &Seen, speaker: &Place) -> Vec<Named> {
    let whole = 0..seen.words.len();
    if facts_in(seen, &whole).all(|(_, fact, _)| !DAYS.contains(&fact.kind.as_str())) {
        return Vec::new();
    }
    if let Some(one) = read(seen, &whole, speaker) {
        return vec![one];
    }
    let is_whole = |fact: &Fact| fact.kind == "day" || (fact.kind == "date" && fact.value.as_ref().is_some_and(|value| !value["month"].is_null()));
    let sentences = seen.sentences.iter().map(|sentence| &sentence.words);
    sentences.filter(|words| facts_in(seen, words).any(|(_, fact, _)| is_whole(fact))).filter_map(|words| read(seen, words, speaker)).collect()
}

impl Named {
    /// The sentence with the day says itself that nobody works then, or that it does not suit.
    fn is_known_to_be_off(&self, seen: &Seen) -> bool {
        let place = self.fact.map(|fact| &seen.places[fact]);
        let sentence = place.and_then(|place| Some(seen.sentence_of(place.start)?.words.start..seen.sentence_of(place.end - 1)?.words.end));
        find(seen, &sentence.unwrap_or_else(|| self.words.clone()), Word::DayIsOff).is_some()
    }

    /// `None`: the first look was not asked or says that they do not mean it. Otherwise the topic it is for.
    fn meant_for<'k>(&self, seen: &Seen, known: &'k Known) -> Option<Option<&'k Topic>> {
        let answer = seen.answer()?;
        if matches!(answer.act, Act::SmallTalk | Act::Refuse) || answer.when != Use::Now {
            return None;
        }
        let place = |fact: usize| facts_in(seen, &self.words).any(|(i, known, _)| i == fact && DAYS.contains(&known.kind.as_str()));
        let mut topic = None;
        for pointed in answer.facts.iter().filter(|pointed| place(pointed.fact)) {
            if pointed.when != Use::Now {
                return None;
            }
            topic = topic.or(pointed.topic.as_deref().and_then(|id| known.topic(id)));
        }
        Some(topic)
    }
}

/// Money moves when the banks work.
fn who(topic: Option<&Topic>) -> Who {
    if topic.is_some_and(|topic| topic.kind == TopicKind::Payment) { Who::Bank } else { Who::Private }
}

// ---- the checks

impl Days {
    /// Another file is open: everything it remembers belongs to the old one.
    pub fn forget(&mut self) {
        self.told.clear();
    }

    /// Whether this line needs the first look because of a day in it. Only when that day is off on one side: most lines cost
    /// nothing. The look is given every number and every day of the line, and says for which topic each one is.
    pub fn asks(&self, known: &Known, seen: &Seen) -> bool {
        let Some(places) = Places::new(known, seen.line.start_ms).filter(|_| known.may_speak()) else { return false };
        let is_off = |day: Date| [Who::Private, Who::Bank].into_iter().any(|who| off_for(&places.at_work(who), day).is_some());
        named(seen, places.of(seen.line.side)).iter().any(|named| places.is_ahead(named.day) && is_off(named.day) && !named.is_known_to_be_off(seen))
    }

    pub fn check(&mut self, case: &Case) -> Found {
        let mut found = Found::default();
        self.told.retain(|(_, line_id)| *line_id != case.seen.line.id && case.known.line(line_id).is_some());
        if let Some(places) = Places::new(case.known, case.seen.line.start_ms) {
            day_off(case, &places, self.shows_days_off, &mut found);
            self.other_words(case, &places, &mut found);
        }
        found
    }

    /// Our user takes another day of the week on the card. The same card with this day as the better one, or `None` when the day
    /// is off or none of the seven.
    pub fn day(&self, known: &Known, card: &DayOff, date: &str) -> Option<DayOff> {
        let now = known.lines.last().map_or(known.wall_at_ms, |seen| seen.end_ms().max(known.wall_at_ms));
        let day = card.days.iter().find(|day| day.date == date && !day.off)?;
        Places::new(known, now)?.is_ahead(Date::parse(&day.date)?).then(|| DayOff { better: Some(day.date.clone()), ..card.clone() })
    }
}

/// Check 4.
fn day_off(case: &Case, places: &Places, is_shown: bool, found: &mut Found) {
    let (seen, known) = (case.seen, case.known);
    let mut off = Vec::new();
    for named in named(seen, places.of(seen.line.side)).into_iter().filter(|named| places.is_ahead(named.day)) {
        let meant = named.meant_for(seen, known);
        let sides = places.at_work(who(meant.flatten()));
        if off_for(&sides, named.day).is_none() {
            // The good day was asked for only when something else in the line needed it. "Not now" counts, "not asked" does not.
            if is_good(&sides, named.day) && (meant.is_some() || seen.answer().is_none()) {
                answered(case, &named, meant.flatten(), found);
            } else if meant.is_some_and(|topic| topic.is_none_or(|topic| topic.kind != TopicKind::Payment)) && off_for(&places.at_work(Who::Bank), named.day).is_some() {
                found.kept_quiet.push("day_off_only_for_banks");
            }
        } else if named.is_known_to_be_off(seen) {
            found.kept_quiet.push("day_off_said_by_themselves");
        } else if let Some(topic) = meant {
            off.push((named, topic));
        } else if seen.answer().is_some() {
            found.kept_quiet.push("day_not_meant");
        }
    }
    // Two days off in one line: nobody knows here which one matters.
    let [(named, topic)] = off.as_slice() else { return };
    let Some(card) = card(&places.at_work(who(*topic)), named.day, places) else { return };
    if !is_shown {
        found.kept_quiet.push("day_off_is_switched_off");
        return;
    }
    let is_there = |date: &str| case.cards.iter().any(|open| open.line_id != seen.line.id && matches!(&open.finding.what, What::DayOff(card, _) if card.date == date));
    if is_there(&card.0.date) {
        found.kept_quiet.push("day_off_is_on_a_card");
        return;
    }
    let fact_id = named.fact.map(|fact| seen.line.facts[fact].id.clone());
    found.cards.push(Finding { topic: topic.map(Topic::label), fact_id, what: What::DayOff(card.0, card.1) });
}

/// Somebody named a day on which both sides work: the open card about the same thing has its answer.
fn answered(case: &Case, named: &Named, topic: Option<&Topic>, found: &mut Found) {
    for open in case.cards.iter().filter(|open| open.line_id != case.seen.line.id) {
        let What::DayOff(card, _) = &open.finding.what else { continue };
        let is_same_thing = open.finding.topic.as_ref().zip(topic).is_none_or(|(one, other)| one.id == other.id);
        // A line before the card answers nothing.
        let is_later = case.known.position(&open.line_id).is_some_and(|at| at < case.at);
        if is_same_thing && is_later && card.date != named.day.to_string() {
            found.answered.push(open.id.clone());
        }
    }
}

fn names(country: &str, day: &str) -> Option<Names> {
    let name = |lang: &str| calendar::name(country, day, lang).map(str::to_string);
    Some(Names { en: name("en")?, ar: name("ar")?, ur: name("ur")? })
}

fn card(sides: &[calendar::Side<'_>], day: Date, places: &Places) -> Option<(DayOff, Proofs)> {
    let (side, work) = off_for(sides, day)?;
    let row = if let Work::Holiday(row) = work { Some(row) } else { None };
    let holiday = match row {
        Some(row) => Some(names(side.country, &row.day)?),
        None => None,
    };
    let (date, country) = (day.to_string(), side.country.to_string());
    let proof = Proof::Calendar { country: country.clone(), date: date.clone(), names: holiday.clone(), source: calendar::source(side, day)? };
    // The nearest one, and the earlier one when two are equally near.
    let mut near = (1..=DAYS_AWAY).flat_map(|away| [day.plus(-away), day.plus(away)]);
    let better = near.find(|day| places.is_ahead(*day) && is_good(sides, *day));
    let monday = day.plus(-(day.weekday() as i32));
    let week: Vec<Date> = (0..7).map(|away| monday.plus(away)).collect();
    let answers = |day: &Date| sides.iter().map(|side| calendar::day_off(*side, *day)).collect::<Vec<_>>();
    let days = week.iter().map(|day| Day { date: day.to_string(), off: answers(day).iter().any(|work| !matches!(work, Work::Open | Work::HalfDay)) });
    // At the end of a table nobody knows the whole week, and a day nobody knows is not a day off.
    let is_known = !week.iter().any(|day| answers(day).contains(&Work::NotKnown));
    let off = DayOff {
        reason: if row.is_some() { "holiday" } else { "weekend" },
        expected: row.is_some_and(|row| row.state == Certain::Expected),
        better: better.map(|day| day.to_string()),
        days: if is_known { days.collect() } else { Vec::new() },
        date,
        country,
        holiday,
    };
    Some((off, Proofs::new([proof])?))
}

// ---- check 8

/// The rule that lets an explanation wait until the first look has answered about its line.
pub(crate) const EXPLAINED_LATER: &str = "explained_later";

impl Days {
    /// Each word once in a call.
    fn other_words(&mut self, case: &Case, places: &Places, found: &mut Found) {
        let seen = case.seen;
        let whole = 0..seen.words.len();
        let mut tell = |days: &mut Days, word: &str, fact: Option<usize>, said: String, clock: Option<Clock>, number: Option<Value>| {
            if days.told.iter().any(|(known, _)| known == word) {
                found.kept_quiet.push("word_told_before");
                return;
            }
            // The app shows one card at a time. The answer about this very line may bring one that matters more.
            if matches!(seen.look, Looked::Slow) {
                found.kept_quiet.push(EXPLAINED_LATER);
                return;
            }
            days.told.push((word.into(), seen.line.id.clone()));
            let what = What::OtherWords { said, clock, number, proof: seen.quote(fact).and_then(|quote| Proofs::new([quote])) };
            found.cards.push(Finding { topic: None, fact_id: fact.map(|fact| seen.line.facts[fact].id.clone()), what });
        };
        let said = |place: &Range<usize>| text_of(seen, place).map(|(text, _)| text).unwrap_or_default();
        for (i, fact, place) in facts_in(seen, &whole) {
            if let Some((word, clock)) = prayer_clock(seen, fact, place, places) {
                tell(self, &word, Some(i), said(place), Some(clock), None);
            } else if let Some((word, number)) = plain_number(seen, fact, &said(place), places) {
                tell(self, word, Some(i), said(place), None, Some(number));
            }
        }
        // "Inshallah" is a yes without a day. With a day, a time or a length it is a promise like any other.
        const TIMES: [&str; 3] = ["time", "duration", "prayer"];
        let has_a_day = facts_in(seen, &whole).any(|(_, fact, _)| DAYS.contains(&fact.kind.as_str()) || TIMES.contains(&fact.kind.as_str()));
        if seen.line.side == Side::Them
            && !has_a_day
            && places.me.is_one_of("prayer") == Some(false)
            && let Some(at) = find(seen, &whole, Word::GodWilling)
        {
            tell(self, "god_willing", None, said(&at), None, None);
        }
    }
}

fn listener<'p, 'a>(seen: &Seen, places: &'p Places<'a>) -> &'p Place<'a> {
    places.of(if seen.line.side == Side::Me { Side::Them } else { Side::Me })
}

/// "After Maghrib" on the clock of both cities. A time zone is not a city: the sun sets in Karachi long after Lahore.
fn prayer_clock(seen: &Seen, fact: &Fact, place: &Range<usize>, places: &Places) -> Option<(String, Clock)> {
    let word = fact.value.as_ref().filter(|_| fact.kind == "prayer")?.as_str()?;
    let (speaker, listener) = (places.of(seen.line.side), listener(seen, places));
    let (here, away) = (speaker.city?, listener.city?);
    let sentence = &seen.sentence_of(place.start)?.words;
    let today = speaker.today.0;
    let has_a_day = facts_in(seen, sentence).any(|(_, fact, _)| DAYS.contains(&fact.kind.as_str()));
    let day = if has_a_day { read(seen, sentence, speaker)?.day } else { today };
    let at = prayer::about(here, day, Prayer::parse(word)?)?.one()?;
    // It is over today, so they mean another day, or none.
    if at <= shift(places.moment, here.offset(places.moment)) {
        return None;
    }
    let There::At(then) = there(here, at, away) else { return None };
    if then == at && listener.is_one_of("prayer")? {
        return None;
    }
    let show =
        |city: &City, at: Local, today: Date| CityTime { city: city.en.clone(), date: (at.day != today).then(|| at.day.to_string()), time: format!("{:02}:{:02}", at.minute / 60, at.minute % 60) };
    let (one, other) = (show(here, at, today), show(away, then, listener.today.0));
    let clock = if seen.line.side == Side::Me { Clock { me: one, them: other } } else { Clock { me: other, them: one } };
    Some((word.into(), clock))
}

/// "Two lakh" for somebody who does not count so.
fn plain_number(seen: &Seen, fact: &Fact, said: &str, places: &Places) -> Option<(&'static str, Value)> {
    let is_one = matches!(fact.kind.as_str(), "amount" | "number") && fact.range.is_none() && fact.also.is_empty();
    let amount = fact.value.as_ref().filter(|_| is_one)?.as_f64().filter(|amount| amount.fract() == 0.0 && (0.0..1e15).contains(amount))? as u64;
    money::plain(said, amount)?;
    let is_new = !listener(seen, places).is_one_of("lakh")?;
    is_new.then(|| (if amount < 10_000_000 { "lakh" } else { "crore" }, json!(amount)))
}

#[cfg(test)]
mod tests {
    use madad_core::key_facts::guess_lang;
    use madad_core::names::NameList;
    use madad_record::facts::{HeardLine, finished};

    use super::*;

    /// `asks` of every row: a line without a day off on one side costs nothing, also when a number in it asks for other reasons.
    #[test]
    fn only_a_day_off_asks_for_the_first_look() {
        let table: Value = serde_json::from_str(include_str!("../data/day_cases.json")).expect("data/day_cases.json is valid JSON");
        let mut wrong = Vec::new();
        for row in table["days"].as_array().expect("rows") {
            let side = |side: &str| {
                let mut of = row[side].clone();
                of["lang"] = json!("en");
                of
            };
            let checks = row["look"].get("checks").cloned().unwrap_or(json!("on"));
            let call = json!({"contract": "1.3.0", "state": "live", "captions": "on", "checks": checks, "wall": row["wall"], "level": "needed", "file_id": "p", "sides": {"me": side("me"), "them": side("them")}});
            let mut known = Known::default();
            known.take_state(&serde_json::from_value(call).expect("a state of the call"), 0);
            for text in row["say"].as_object().expect("lines").values().filter_map(Value::as_array).flatten().filter_map(Value::as_str) {
                let (shown, facts) = finished(&HeardLine { text, lang: guess_lang(text), start_ms: 0, end_ms: 900, words: &[] }, &NameList::new(&[]));
                let mut line = json!({"id": "x-1", "side": row["side"], "n": 1, "rev": 1, "state": "clear", "start_ms": 0, "end_ms": 900, "lang": guess_lang(text), "ears": 2});
                (line["shown"], line["facts"]) = (json!(shown), json!(facts));
                let seen = Seen::new(&serde_json::from_value(line).expect("a line"));
                if Days::default().asks(&known, &seen) != row["asks"].as_bool().expect("yes or no") {
                    wrong.push(format!("{} {text}", row["id"]));
                }
            }
        }
        assert!(wrong.is_empty(), "{} lines are wrong\n{}", wrong.len(), wrong.join("\n"));
    }
}
