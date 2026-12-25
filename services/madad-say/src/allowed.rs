//! What a sentence may say: the values, days and names of one card, each with its part in the deal, so that a right number at the
//! wrong place is still a wrong number.

use std::collections::HashSet;
use std::fmt;

use crate::date::Day;
use crate::input::{Card, Lang, Names, Rule, Topic, When, Worth};
use crate::read_back::Sort;
use crate::table::{bare, sentences};
use crate::typed::plain_words;
use crate::value::What;
use crate::view::{is_name, words_of};
use crate::write::{go_live, short_holiday};

/// What a value is in this deal, and so where it may stand.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Part {
    /// What both sides said yes to, and the date they planned for a promise.
    Agreed,
    /// The day on which they agreed.
    AgreedOn,
    /// The day on which the other side said it: "You said 4,000 on 3 December".
    SaidOn,
    /// What was said earlier in this call.
    Before,
    /// What they want now. It stands only as their words ("You said 4,000") or in a choice ("5,000 or 4,000?").
    Theirs,
    /// A price or a value of our own user.
    Ours,
    /// So much less than agreed.
    Less,
    /// So much more than agreed.
    More,
    /// A day that our user can offer.
    Day,
    /// A day off: it stands only beside words that say so, or as their words.
    DayOff,
    /// The time where our user is.
    MyClock,
    /// The time where the other side is.
    TheirClock,
    /// From an opened page or paper, for an answer, or a number said in clear words. Never as something that was agreed.
    Page,
}

#[derive(Clone, Copy, PartialEq, Eq)]
pub(crate) enum Role {
    /// Of a thing, a person, a company or a place.
    Name,
    /// A value in free words: "Dark blue". It may be said, and it is no name: its words can be those of a rule.
    Value,
    /// The name of a holiday.
    Off,
    MyPlace,
    TheirPlace,
}

pub(crate) struct Val {
    pub part: Part,
    pub what: What,
    pub per: Option<String>,
    /// What it was said for. Empty: not known.
    pub topics: Vec<usize>,
}

pub(crate) struct Name {
    /// Its words in every language, without the Arabic "the".
    pub words: Vec<Vec<String>>,
    /// Which of them is the Arabic name: its main word stands first.
    pub arabic: Option<usize>,
    pub topic: Option<usize>,
    pub role: Role,
}

/// The thing of a promise has no topic of its own in a card. This is the name it gets here, and it says nothing about what it is.
const PROMISE: &str = "what";

/// Everything one sentence may say. Make a new one for every card: a value that was right ten minutes ago can be replaced by now.
pub struct Allowed {
    pub(crate) today: Option<Day>,
    pub(crate) values: Vec<Val>,
    pub(crate) names: Vec<Name>,
    pub(crate) topics: Vec<String>,
    /// The topics of the deal, and those that are not part of it.
    pub(crate) agreed: Vec<usize>,
    pub(crate) apart: Vec<usize>,
    /// What both said is included in the price.
    pub(crate) included: Vec<usize>,
    /// The points of a read back whose value is said in free words.
    pub(crate) free: Vec<usize>,
    /// A card is open that waits for an answer: "Okay" would be a yes to it.
    pub(crate) open: bool,
    /// The one that waits is not what the sentence is about ([`Allowed::waits`]).
    pub(crate) waits: bool,
    /// There is a deal to speak of, and a day off.
    pub(crate) deal: bool,
    pub(crate) off: bool,
    /// The day off is not certain yet.
    pub(crate) expected: bool,
    /// Is what they want now less or more than what was agreed or said before?
    pub(crate) gap: Option<Part>,
    /// The plain words that our user typed for this sentence.
    pub(crate) typed: HashSet<String>,
}

impl fmt::Debug for Allowed {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "Allowed({} values, {} names)", self.values.len(), self.names.len())
    }
}

impl Allowed {
    /// `today` is the day of the call where our user is, `2026-12-25`, taken at the start of the call. When a call runs over midnight
    /// it stays that day: "tomorrow" is then refused rather than wrong.
    pub fn new(today: &str) -> Allowed {
        Allowed { today: Day::read(today), values: Vec::new(), names: Vec::new(), topics: Vec::new(), agreed: Vec::new(), apart: Vec::new(), included: Vec::new(), free: Vec::new(), open: false, waits: false, deal: false, off: false, expected: false, gap: None, typed: HashSet::new() }
    }

    /// The values, days and names of the card, each with its part. A private card gives nothing.
    pub fn card(mut self, c: &Card) -> Allowed {
        if c.is_private() {
            return self;
        }
        self.open |= (1..=5).contains(&c.check);
        self.deal |= matches!(c.check, 1 | 3 | 5);
        self.off |= c.check == 4;
        if let Some(t) = &c.topic {
            self.topic(t);
        }
        match c.check {
            1 => {
                let (agreed, now) = (self.topic_list(&c.agreed_topics()), self.topic_list(&c.now_topics()));
                self.apart.extend(now.iter().filter(|t| !agreed.contains(t)));
                self.agreed.extend(&agreed);
                self.worth(Part::Agreed, c.worth("agreed"), &agreed);
                if !c.said_by_us() {
                    self.worth(Part::Theirs, c.worth("now"), &now);
                }
                self.gap = gap(c.worth("agreed"), c.worth("now"));
                if let Some(part) = self.gap {
                    self.worth(part, c.worth("difference"), &[]);
                }
                if let Some(When::On(day)) = c.deal_when() {
                    self.add(Part::AgreedOn, What::day(day), None, &[]);
                }
            }
            2 => {
                let topic: Vec<usize> = self.topic_list(&c.topic.clone().into_iter().collect::<Vec<_>>());
                self.worth(Part::Before, c.worth("before"), &topic);
                self.worth(Part::Theirs, c.worth("now"), &topic);
                self.gap = gap(c.worth("before"), c.worth("now"));
            }
            3 => {
                let part: Vec<usize> = c.part().map(|t| self.topic(&t)).into_iter().collect();
                self.apart.extend(&part);
                self.worth(Part::Ours, c.worth("own_price"), &part);
            }
            4 => {
                self.expected |= c.expected();
                self.day(Part::DayOff, c.day("date"));
                self.day(Part::Day, c.day("better"));
                // The other days off of the week stay out: nobody knows which of the two sides does not work then.
                for (day, _) in c.week().into_iter().filter(|(_, off)| !off) {
                    self.day(Part::Day, Some(day));
                }
                self = self.country(c.text("country").unwrap_or_default());
                if let Some(n) = c.names("holiday") {
                    self.add_name(&n, None, Role::Off);
                    if let Some(short) = short_holiday(&n) {
                        self.add_name(short, None, Role::Off);
                    }
                }
            }
            5 => {
                let what: Vec<usize> = c.names("what").map(|names| self.topic(&Topic { id: PROMISE.to_string(), names })).into_iter().collect();
                self.agreed.extend(&what);
                if !what.is_empty() {
                    self.day_for(Part::Agreed, c.day("due"), &what);
                }
                self.day(Part::Day, c.day("new_due"));
                self.day_for(Part::Theirs, c.day("new_due"), &what);
            }
            8 => {
                for (side, part, role) in [("me", Part::MyClock, Role::MyPlace), ("them", Part::TheirClock, Role::TheirPlace)] {
                    if let Some((minutes, day, city)) = c.clock(side) {
                        self.add(part, What::clock(minutes), None, &[]);
                        self.day(Part::Day, day);
                        let city = city.map(str::to_string);
                        self.add_name(&Names { en: city.clone(), ar: city.clone(), ur: city }, None, role);
                    }
                }
                self.worth(Part::Page, c.worth("number"), &[]);
                self.worth(Part::Theirs, c.worth("number"), &[]);
            }
            _ => {}
        }
        self
    }

    /// One more clear value of this call, of the file or of an opened page.
    pub fn value(self, part: Part, v: &Worth) -> Allowed {
        self.value_for(part, v, &[])
    }

    /// The same, and what it was said for: "5,000 for the website" may then not become "5,000 for the app".
    pub fn value_for(mut self, part: Part, v: &Worth, topics: &[Topic]) -> Allowed {
        let topics = self.topic_list(topics);
        if part == Part::Agreed {
            self.agreed.extend(&topics);
            self.deal = true;
        }
        if let Some(names) = &v.names {
            self.add_name(names, None, Role::Value);
        }
        self.worth(part, Some(v.clone()), &topics);
        self
    }

    /// Something that is not part of the deal: "The app is separate" may be said of it.
    pub fn apart(mut self, t: &Topic) -> Allowed {
        let t = self.topic(t);
        self.apart.push(t);
        self
    }

    /// A card is open that this sentence is not about: "Great, thank you" would be a yes to it all the same.
    pub fn waits(mut self) -> Allowed {
        (self.open, self.waits) = (true, true);
        self
    }

    /// What our user typed for this sentence, when [`tells_a_rule`](crate::tells_a_rule) has said no with the same rules and cards. Its
    /// plain words need no explanation then. No value, no name, no yes and no word of a rule becomes allowed by it.
    pub fn typed(mut self, text: &str, rules: &[Rule], cards: &[Card]) -> Allowed {
        self.typed = plain_words(text, rules, cards);
        self
    }

    /// One point of the deal, for the sentence that repeats it.
    pub(crate) fn point(mut self, topic: &Topic, value: &Worth, sort: Sort) -> Allowed {
        let t = self.topic(topic);
        self.deal = true;
        match sort {
            Sort::NotIncluded | Sort::OwnPrice => self.apart.push(t),
            Sort::Included => self.included.push(t),
            Sort::Words => {
                value.names.iter().for_each(|n| self.add_name(n, None, Role::Value));
                self.free.push(t);
            }
            Sort::Value => self.worth(Part::Agreed, Some(value.clone()), &[t]),
        }
        if !self.apart.contains(&t) {
            self.agreed.push(t);
        }
        self
    }

    /// The name of a person, a company, a place or a product.
    pub fn name(mut self, n: &Names) -> Allowed {
        self.add_name(n, None, Role::Name);
        self
    }

    /// A country by its code: `SA`.
    pub fn country(mut self, code: &str) -> Allowed {
        if let Some(c) = sentences().country.get(code) {
            let en = c.en.strip_prefix("the ").unwrap_or(&c.en).to_string();
            self.add_name(&Names { en: Some(en), ar: Some(c.ar.clone()), ur: Some(c.ur.clone()) }, None, Role::Name);
        }
        self
    }

    /// Is a rule with this topic about another thing than the sentence? Only when both topics are really known, and differ.
    pub(crate) fn is_elsewhere(&self, topic: Option<&str>) -> bool {
        differs(topic, self.topics.iter())
    }

    /// The same for a read back: is it about none of the points whose value is said in free words?
    pub(crate) fn is_beside_free_words(&self, topic: Option<&str>) -> bool {
        self.free.is_empty() || differs(topic, self.free.iter().map(|t| &self.topics[*t]))
    }

    fn add(&mut self, part: Part, what: What, per: Option<String>, topics: &[usize]) {
        self.values.push(Val { part, what, per, topics: topics.to_vec() });
    }

    fn worth(&mut self, part: Part, w: Option<Worth>, topics: &[usize]) {
        if let Some(w) = w
            && let Some(what) = What::of(&w, self.today)
        {
            self.add(part, what, w.per, topics);
        }
    }

    fn day(&mut self, part: Part, day: Option<Day>) {
        self.day_for(part, day, &[]);
    }

    fn day_for(&mut self, part: Part, day: Option<Day>, topics: &[usize]) {
        if let Some(d) = day {
            self.add(part, What::day(d), None, topics);
        }
    }

    fn topic_list(&mut self, list: &[Topic]) -> Vec<usize> {
        list.iter().map(|t| self.topic(t)).collect()
    }

    fn topic(&mut self, t: &Topic) -> usize {
        if let Some(i) = self.topics.iter().position(|id| *id == t.id) {
            return i;
        }
        self.topics.push(t.id.clone());
        let i = self.topics.len() - 1;
        self.add_name(&t.names, Some(i), Role::Name);
        i
    }

    fn add_name(&mut self, n: &Names, topic: Option<usize>, role: Role) {
        let read = |n: &Option<String>| n.as_deref().map(str::trim).filter(|n| is_name(n, role == Role::Off)).map(name_words);
        let arabic = read(&n.ar);
        let mut words: Vec<Vec<String>> = [read(&n.en), n.en.as_deref().map(str::trim).and_then(go_live).map(name_words), read(&n.ur)].into_iter().flatten().collect();
        let place = arabic.as_ref().map(|_| words.len());
        words.extend(arabic);
        if !words.is_empty() {
            self.names.push(Name { words, arabic: place, topic, role });
        }
    }
}

fn differs<'a>(topic: Option<&str>, mut from: impl ExactSizeIterator<Item = &'a String>) -> bool {
    let known = |id: &str| !id.trim().is_empty() && id != PROMISE;
    topic.is_some_and(|t| known(t) && from.len() > 0 && from.all(|id| known(id) && id != t))
}

/// Less or more, when both are numbers of the same kind.
fn gap(before: Option<Worth>, now: Option<Worth>) -> Option<Part> {
    let (before, now) = (before?, now?);
    let same = before.kind == now.kind && before.unit == now.unit && before.per == now.per;
    let by = now.value.as_f64()? - before.value.as_f64()?;
    (same && by != 0.0).then_some(if by < 0.0 { Part::Less } else { Part::More })
}

/// The words of a name in the form they have in a sentence: "New Year's Day" is new, year and day.
fn name_words(name: &str) -> Vec<String> {
    words_of(name, Lang::Ar).iter().map(|w| bare(w.plain()).to_string()).collect()
}
