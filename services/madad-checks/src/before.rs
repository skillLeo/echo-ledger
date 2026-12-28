//! What stands before a line in its question: what was said in this call until then, and what it changed.
//!
//! A model that has read the beginning of a question once reads it again for a twentieth of its price, as long as not a letter of it is other. So
//! this is a list that only grows at its end: every line stands there once, and behind it what holds from there on. What is known already is not
//! said again. When a line is heard anew, everything before it is still the same.

use std::collections::{BTreeMap, HashMap, HashSet};
use std::ops::Range;

use madad_record::record::{Side, Worth};
use serde::Serialize;

use crate::known::Known;
use crate::pack::{Topic, TopicKind};

/// So many lines a question holds, when there are so many. It may be up to `STEP` more: the oldest go together, because without them all that
/// stands behind them has to be read anew.
const LINES: usize = 40;
const STEP: usize = 40;
/// So much is kept of the steps before these: each counts as one, and every topic that came up or changed in it too. Then the `TOGETHER` oldest go,
/// and only what holds behind them stays: every topic once, with its value.
const ROOM: usize = 100;
const TOGETHER: usize = 4;

/// Each text is the JSON of one entry, the oldest first.
#[derive(Default)]
pub(crate) struct Before {
    /// What lines before the first one of `lines` have changed.
    pub topics: Vec<String>,
    pub lines: Vec<String>,
}

#[derive(Serialize)]
struct Entry<'a> {
    #[serde(skip_serializing_if = "Option::is_none")]
    side: Option<Side>,
    #[serde(skip_serializing_if = "Option::is_none")]
    text: Option<&'a str>,
    /// What holds from here on.
    #[serde(skip_serializing_if = "Vec::is_empty")]
    now: Vec<Holds<'a>>,
}

/// The value of a topic. One that came up in this call comes with its kind and its name the first time.
#[derive(Serialize)]
struct Holds<'a> {
    id: &'a str,
    #[serde(skip_serializing_if = "Option::is_none")]
    kind: Option<TopicKind>,
    #[serde(skip_serializing_if = "Option::is_none")]
    names: Option<&'a BTreeMap<String, String>>,
    #[serde(skip_serializing_if = "Option::is_none")]
    value: Option<&'a Worth>,
}

pub(crate) fn before(known: &Known, at: usize) -> Before {
    let lines = &known.lines[..at];
    let told: Vec<usize> = (0..at).filter(|line| lines[*line].may_be_asked()).collect();
    let steps = told.len().saturating_sub(LINES) / STEP;
    let begins = |step: usize| if step == 0 { 0 } else { told[step * STEP] };
    let mut story = Story::new(known, at);

    // The newest steps whose topics have room.
    let mut room = ROOM;
    let mut from = steps;
    while from > 0 {
        let news = story.topics_of(begins(from - 1)..begins(from)).iter().map(|topic| topic.id.as_str()).collect::<HashSet<_>>().len();
        let Some(left) = room.checked_sub(news + 1) else { break };
        (room, from) = (left, from - 1);
    }
    from = from.next_multiple_of(TOGETHER).min(steps);

    let mut before = Before::default();
    let put = |list: &mut Vec<String>, entry: Entry| {
        if entry.text.is_some() || !entry.now.is_empty() {
            list.push(serde_json::to_string(&entry).unwrap_or_default());
        }
    };
    let first = if from == 0 { story.at_first() } else { story.until(begins(from)) };
    put(&mut before.topics, Entry { side: None, text: None, now: first });
    for step in from..steps {
        let now = story.behind(begins(step)..begins(step + 1));
        put(&mut before.topics, Entry { side: None, text: None, now });
    }
    for (line, seen) in lines.iter().enumerate().skip(begins(steps)) {
        let (side, text) = if seen.may_be_asked() { (Some(seen.line.side), Some(seen.line.shown.text.as_str())) } else { (None, None) };
        put(&mut before.lines, Entry { side, text, now: story.behind(line..line + 1) });
    }
    // A topic of a later line: this one is asked about once more.
    put(&mut before.lines, Entry { side: None, text: None, now: story.of_later() });
    before
}

/// The topics and their values from line to line.
struct Story<'a> {
    known: &'a Known,
    at: usize,
    /// The topics of this call that came up in a line, and the deals that were made after it. `None`: before the first line.
    news: HashMap<Option<usize>, Vec<&'a Topic>>,
    /// The topics that were named so far, with the value that they had then.
    told: HashMap<&'a str, Option<&'a Worth>>,
    topics: HashMap<&'a str, &'a Topic>,
    of_call: HashSet<&'a str>,
}

impl<'a> Story<'a> {
    fn new(known: &'a Known, at: usize) -> Self {
        let mut news: HashMap<Option<usize>, Vec<&Topic>> = HashMap::new();
        for topic in known.topics_of_call() {
            news.entry(known.newest_at(topic.since_ms)).or_default().push(topic);
        }
        for (topic, after_ms) in known.agreed_here() {
            news.entry(known.newest_at(after_ms)).or_default().push(topic);
        }
        let topics = known.topics().map(|topic| (topic.id.as_str(), topic)).collect();
        Story { known, at, news, told: HashMap::new(), topics, of_call: known.topics_of_call().iter().map(|topic| topic.id.as_str()).collect() }
    }

    /// Those that came up in these lines, or that they say something about.
    fn topics_of(&self, lines: Range<usize>) -> Vec<&'a Topic> {
        let known = self.known;
        let mut topics = Vec::new();
        for line in lines {
            topics.extend(self.news.get(&Some(line)).into_iter().flatten());
            topics.extend(known.lines[line].said.iter().filter(|said| said.value.kind != "text").filter_map(|said| self.topics.get(said.topic.id.as_str())));
        }
        topics
    }

    /// What was agreed before the first line.
    fn at_first(&mut self) -> Vec<Holds<'a>> {
        let topics = self.news.get(&None).cloned().unwrap_or_default();
        self.holds(topics, 0)
    }

    /// What holds at line `at`, when nothing before it is told: the values of the file that have changed, and every topic that came up in this call. Its line
    /// is gone, so only here a model still reads that it exists: "the brand mark" half an hour later is the logo.
    fn until(&mut self, at: usize) -> Vec<Holds<'a>> {
        let known = self.known;
        let of_call = known.topics_of_call().iter().filter(|topic| known.newest_at(topic.since_ms).is_none_or(|line| line < at));
        // Hours of talk and hundreds of topics: the lines are gone through once and not for each of them.
        let said = known.all_said_before(at);
        let value = |topic: &'a Topic| known.deal(topic, at).map(|deal| &deal.value).or_else(|| said.get(topic.id.as_str()).copied()).or(topic.last.as_ref());
        self.those_that_changed(known.topics_of_file().iter().chain(of_call).map(|topic| (topic, value(topic))))
    }

    /// What these lines have changed, as it stands behind the last one of them.
    fn behind(&mut self, lines: Range<usize>) -> Vec<Holds<'a>> {
        let to = lines.end;
        self.holds(self.topics_of(lines), to)
    }

    fn of_later(&mut self) -> Vec<Holds<'a>> {
        let known = self.known;
        let later = known.topics_of_call().iter().filter(|topic| known.newest_at(topic.since_ms).is_some_and(|line| line >= self.at)).collect();
        self.holds(later, self.at)
    }

    /// Those of `topics` whose value before line `at` is not known yet.
    fn holds(&mut self, topics: Vec<&'a Topic>, at: usize) -> Vec<Holds<'a>> {
        let known = self.known;
        self.those_that_changed(topics.into_iter().map(|topic| (topic, known.value_now(topic, at))))
    }

    fn those_that_changed(&mut self, topics: impl Iterator<Item = (&'a Topic, Option<&'a Worth>)>) -> Vec<Holds<'a>> {
        let mut holds = Vec::new();
        for (topic, value) in topics {
            let is_new = self.of_call.contains(topic.id.as_str()) && !self.told.contains_key(topic.id.as_str());
            if is_new || self.told.get(topic.id.as_str()).copied().unwrap_or(topic.value_before()) != value {
                holds.push(Holds { id: &topic.id, kind: is_new.then_some(topic.kind), names: is_new.then_some(&topic.names_as_written), value });
                self.told.insert(&topic.id, value);
            }
        }
        holds
    }
}

#[cfg(test)]
mod tests {
    use madad_record::record::{CallState, Line};
    use serde_json::{Value, json};

    use super::*;
    use crate::checks::{Checks, Step};
    use crate::look::Look;
    use crate::pack::Pack;

    /// What every question said until 28 December 2026: all values that hold, and the last 40 lines.
    fn all_at_once(known: &Known, at: usize) -> (BTreeMap<String, Value>, Vec<Value>) {
        let of_file = known.topics_of_file().iter().map(|topic| (topic, topic.value_before()));
        let of_call = known.topics_of_call().iter().map(|topic| (topic, None));
        let changed = of_file.chain(of_call).filter_map(|(topic, before)| Some((topic, known.value_now(topic, at).filter(|now| Some(*now) != before)?)));
        let lines = known.lines[..at].iter().filter(|line| line.may_be_asked());
        let lines: Vec<Value> = lines.map(|line| json!({"side": line.line.side, "text": line.line.shown.text})).collect();
        (changed.map(|(topic, now)| (topic.id.clone(), json!(now))).collect(), lines[lines.len().saturating_sub(40)..].to_vec())
    }

    /// The same, read from the first entry to the last one: the last word about a topic counts.
    /// Every topic of the call is named in it.
    fn one_by_one(known: &Known, before: &Before) -> (BTreeMap<String, Value>, Vec<Value>) {
        let (mut values, mut lines, mut named) = (BTreeMap::new(), Vec::new(), HashSet::new());
        for entry in before.topics.iter().chain(&before.lines) {
            let entry: Value = serde_json::from_str(entry).expect("JSON");
            for now in entry["now"].as_array().into_iter().flatten() {
                let id = now["id"].as_str().expect("an id").to_owned();
                if known.topics_of_call().iter().any(|topic| topic.id == id) {
                    assert_eq!(named.insert(id.clone()), now.get("names").is_some(), "its name stands there once, the first time");
                }
                match now.get("value") {
                    Some(value) => values.insert(id, value.clone()),
                    None => values.remove(&id),
                };
            }
            if entry.get("text").is_some() {
                lines.push(json!({"side": entry["side"], "text": entry["text"]}));
            }
        }
        let forgotten: Vec<&str> = known.topics_of_call().iter().map(|topic| topic.id.as_str()).filter(|id| !named.contains(*id)).collect();
        assert!(forgotten.is_empty(), "{} of {} topics of the call are not in the question", forgotten.len(), known.topics_of_call().len());
        for topic in known.topics_of_file() {
            if values.get(&topic.id) == topic.value_before().map(|value| json!(value)).as_ref() {
                values.remove(&topic.id);
            }
        }
        (values, lines)
    }

    fn line(n: usize, side: &str, text: &str, price: &str) -> Line {
        let id = format!("{side}-{n}");
        let from = text.find(price).expect("the price stands in it");
        let value: u32 = price.trim_end_matches(" riyals").parse().expect("a number");
        let fact = json!({"id": format!("{id}/f1"), "kind": "amount", "text": price, "value": value, "unit": "SAR", "state": "clear", "in_shown": [from, from + price.len()]});
        let start_ms = 3_000 * n as u64;
        let line = json!({"id": id, "side": side, "n": n, "rev": 1, "state": "clear", "start_ms": start_ms, "end_ms": start_ms + 2_000, "lang": "en",
                          "ears": 2, "shown": {"text": text, "from": "ear1"}, "facts": [fact]});
        serde_json::from_value(line).expect("a line")
    }

    /// `each`: the checks, before the answer about a line comes.
    fn talk(lines: usize, new_every: usize, mut each: impl FnMut(&Known, usize, &Before)) {
        let mut checks = Checks::new();
        let side = json!({"lang": "en"});
        let state = json!({"contract": "1.3.0", "state": "live", "captions": "on", "checks": "on", "wall": "2026-12-22T11:00:00+03:00", "level": "needed",
                           "sides": {"me": side, "them": side}, "file_id": "p_test"});
        checks.state(&serde_json::from_value::<CallState>(state).expect("a state"), 0);
        let topic = |id: &str, name: &str, last: u32| json!({"id": id, "kind": "price", "names": {"en": name, "ar": name, "ur": name}, "last": {"value": {"kind": "amount", "value": last, "unit": "SAR"}}});
        let pack = json!({"pack": "1.0.0", "file_id": "p_test", "topics": [topic("t-website", "Website", 5_000), topic("t-app", "App", 9_000)]});
        checks.pack(checks.pick(), Pack::read(&pack.to_string()).expect("a pack"));
        for n in 1..=lines {
            let word: String = n.to_string().bytes().map(|digit| char::from(b'a' + digit - b'0')).collect();
            let price = 1_000 + n * 7 % 90;
            let text = format!("The z{word} thing is {price} riyals.");
            let (step, _) = checks.line(&line(n, if n % 3 == 0 { "me" } else { "them" }, &text, &format!("{price} riyals")));
            let Step::Look(id) = step else { panic!("line {n} is asked about") };
            let known = checks.known();
            let at = known.position(&id.line_id).expect("it is there");
            each(known, at, &before(known, at));
            let (topic, new) = match n {
                _ if n % new_every == 0 => ("n1", json!([{"key": "n1", "kind": "price", "names": {"en": format!("z{word}")}}])),
                _ if n % 5 == 0 => ("t-website", json!([])),
                _ if n % 7 == 0 => ("t-app", json!([])),
                _ => ("none", json!([])),
            };
            let fact = json!({"f": "f1", "topic": topic, "is": "total", "use": "now", "stance": "fixed", "covers": []});
            checks.look(&id, Look::new(json!({"act": "statement", "use": "now", "facts": [fact], "new_topics": new})));
            assert_eq!(checks.counts().lies, 0, "line {n}");
        }
    }

    #[test]
    fn it_says_all_that_a_question_said_before() {
        talk(260, 4, |known, at, before| {
            let (values, lines) = all_at_once(known, at);
            let (now, all) = one_by_one(known, before);
            assert_eq!(now, values, "line {at}");
            assert!(all.ends_with(&lines) && all.len() < LINES + STEP, "line {at}: {} lines", all.len());
        });
    }

    /// Only every 40th line the oldest lines go, and then what stands before them is the same as well.
    #[test]
    fn it_only_grows_at_its_end() {
        let (mut last, mut anew) = (Before::default(), 0);
        talk(260, 4, |_, at, before| {
            assert!(before.topics.starts_with(&last.topics), "line {at}");
            if !before.lines.starts_with(&last.lines) {
                anew += 1;
            }
            last = Before { topics: before.topics.clone(), lines: before.lines.clone() };
        });
        assert_eq!(anew, 5);
    }

    /// Three hours of quick talk in which every second line brings a topic: all of them stay in the question with their newest value, and nothing else
    /// makes it longer.
    #[test]
    fn three_hours_do_not_make_it_longer() {
        // Without a new topic too, when they speak about the price of the website again and again.
        for new_every in [2, usize::MAX] {
            three_hours(new_every);
        }
    }

    fn three_hours(new_every: usize) {
        let (mut most, mut changes, mut last) = (0, 0, Vec::new());
        talk(2_500, new_every, |known, at, before| {
            // {"id":"c-1250","kind":"price","names":{"en":"zabcd"},"value":{"kind":"amount","value":1089,"unit":"SAR"}}, and a comma.
            let named = known.topics_of_call().len() * 108;
            most = most.max(before.topics.iter().chain(&before.lines).map(String::len).sum::<usize>().saturating_sub(named));
            changes += usize::from(!before.topics.starts_with(&last));
            last.clone_from(&before.topics);
            if at % 37 == 0 {
                assert_eq!(one_by_one(known, before).0, all_at_once(known, at).0, "line {at}");
            }
        });
        assert!(most < 30_000, "{most} letters beside the topics");
        assert!(changes <= 2_500 / STEP / TOGETHER, "the topics are read anew {changes} times");
    }
}
