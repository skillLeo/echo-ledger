//! How a line may stand on the screen, when its words are those that the relay gave out.
//!
//! The app writes a line in few ways: as the live engine wrote it, with the names of the call spelled right, or as the relay
//! settled it with a second ear. After that only the words of a fact change, and only into another of its readings: "fifteen
//! percent" becomes "fifty percent", or "15% or 50%?" while our user is asked. So each text is kept with the places of its
//! facts and all the words that may stand there. A line with any other words is not one that somebody heard.

use std::collections::HashSet;

use madad_core::key_facts::guess_lang;
use madad_core::names::NameList;
use madad_record::facts::{HeardLine, either, finished};
use madad_record::record::{Fact, Place, Reading};

/// The first two ways, and one for each second ear.
const MOST_TEXTS: usize = 6;
/// No line needs a tenth of these steps.
const MOST_STEPS: usize = 40_000;

/// The place of a fact in one text, and the words that may stand there instead.
struct Spot {
    id: String,
    in_heard: Option<Place>,
    at: Place,
    words: Vec<Vec<u16>>,
}

struct Text {
    /// Places count in these.
    units: Vec<u16>,
    spots: Vec<Spot>,
}

/// Every way to write one line.
pub(super) struct Written {
    lang: String,
    texts: Vec<Text>,
}

impl Written {
    /// `heard`: what the live engine wrote.
    pub fn new(heard: &str, lang: Option<&str>, names: &NameList) -> Self {
        let lang = lang.unwrap_or_else(|| guess_lang(heard)).to_owned();
        let line = HeardLine {
            text: heard,
            lang: &lang,
            start_ms: 0,
            end_ms: 1,
            words: &[],
        };
        let (shown, facts) = finished(&line, names);
        let as_heard = Text::new(heard, &facts, &lang, |fact| fact.in_heard);
        let with_names = Text::new(&shown.text, &facts, &lang, |fact| Some(fact.in_shown));
        Written {
            texts: vec![as_heard, with_names],
            lang,
        }
    }

    /// With a second ear it is written like this.
    pub fn settled(&mut self, shown: &str, facts: &[Fact]) {
        if self.texts.len() < MOST_TEXTS {
            let text = Text::new(shown, facts, &self.lang, |fact| Some(fact.in_shown));
            self.texts.push(text);
        }
        // The app may keep its own words and take only the facts. Then it writes these readings into them.
        for fact in facts {
            self.again(fact, None);
        }
    }

    /// Somebody listened again to this fact. `words`: what stands there from now on, when no reading says it.
    pub fn again(&mut self, fact: &Fact, words: Option<&str>) {
        let new = words_of(fact, &self.lang);
        let new: Vec<Vec<u16>> = new.into_iter().chain(words.map(units)).collect();
        for spot in self.texts.iter_mut().flat_map(|text| &mut text.spots) {
            let has_id = !fact.id.is_empty() && spot.id == fact.id;
            if has_id || fact.in_heard.is_some() && spot.in_heard == fact.in_heard {
                for words in &new {
                    if !spot.words.contains(words) {
                        spot.words.push(words.clone());
                    }
                }
            }
        }
    }

    /// Whether this is one of the ways. Spaces do not count: they go with words that nobody said.
    pub fn has(&self, shown: &str) -> bool {
        let shown = units(shown);
        self.texts.iter().any(|text| text.can_be(&shown))
    }
}

impl Text {
    fn new(text: &str, facts: &[Fact], lang: &str, place: impl Fn(&Fact) -> Option<Place>) -> Self {
        let spot = |fact: &Fact| {
            Some(Spot {
                id: fact.id.clone(),
                in_heard: fact.in_heard,
                at: place(fact)?,
                words: words_of(fact, lang),
            })
        };
        Text {
            units: units(text),
            spots: facts.iter().filter_map(spot).collect(),
        }
    }

    /// From the left: the next letter is the same, or here stands a fact with other words.
    fn can_be(&self, shown: &[u16]) -> bool {
        let mut next = vec![(0, 0)];
        let mut seen = HashSet::new();
        while let Some((own, there)) = next.pop() {
            let at = (behind_spaces(&self.units, own), behind_spaces(shown, there));
            if !seen.insert(at) {
                continue;
            }
            if seen.len() > MOST_STEPS {
                return false;
            }
            let (own, there) = at;
            if own == self.units.len() && there == shown.len() {
                return true;
            }
            for spot in &self.spots {
                let [from, to] = spot.at;
                if to > from && to <= self.units.len() && behind_spaces(&self.units, from) == own {
                    let ends = spot
                        .words
                        .iter()
                        .filter_map(|words| behind(shown, there, words));
                    next.extend(ends.map(|end| (to, end)));
                }
            }
            if let (Some(a), Some(b)) = (self.units.get(own), shown.get(there))
                && a == b
            {
                next.push((own + 1, there + 1));
            }
        }
        false
    }
}

/// What may stand in the place of a fact: each of its readings, nothing when nobody said it, or the question about them.
fn words_of(fact: &Fact, lang: &str) -> Vec<Vec<u16>> {
    let is_nothing =
        |reading: &Reading| reading.value.as_ref().is_some_and(|value| value.is_null());
    let reading = |reading: &Reading| {
        if is_nothing(reading) {
            Vec::new()
        } else {
            units(&reading.text)
        }
    };
    let question = either(&fact.kind, &fact.readings, lang);
    let readings = fact.readings.iter().map(reading);
    readings.chain(question.as_deref().map(units)).collect()
}

fn units(text: &str) -> Vec<u16> {
    text.encode_utf16().collect()
}

fn is_space(unit: u16) -> bool {
    char::from_u32(unit.into()).is_some_and(char::is_whitespace)
}

fn behind_spaces(units: &[u16], from: usize) -> usize {
    let rest = units.get(from..).unwrap_or_default();
    from + rest.iter().take_while(|unit| is_space(**unit)).count()
}

/// Where these words end, when they stand here.
fn behind(shown: &[u16], from: usize, words: &[u16]) -> Option<usize> {
    let mut at = from;
    for unit in words.iter().filter(|unit| !is_space(**unit)) {
        at = behind_spaces(shown, at);
        if shown.get(at) != Some(unit) {
            return None;
        }
        at += 1;
    }
    Some(at)
}

#[cfg(test)]
#[allow(clippy::unwrap_used, reason = "tests")]
mod tests {
    use madad_core::names::NameIn;
    use serde_json::json;

    use super::*;

    const HEARD: &str = "I can pay fifteen percent first, Jems.";

    fn names() -> NameList {
        NameList::new(&[NameIn {
            id: "n1".into(),
            kind: Some("person".into()),
            forms: vec!["James".into()],
        }])
    }

    fn written() -> Written {
        Written::new(HEARD, Some("en"), &names())
    }

    /// The percent of the line, once two ears did not hear the same.
    fn percent() -> Fact {
        serde_json::from_value(json!({
            "id": "them-1/f1", "kind": "percent", "value": 15, "state": "checking", "ears": 1,
            "in_heard": [10, 25], "in_shown": [10, 25],
            "readings": [{"value": 15, "text": "fifteen percent", "ears": 1}, {"value": 50, "text": "fifty percent", "ears": 1}],
        }))
        .unwrap()
    }

    #[test]
    fn a_line_as_the_live_engine_wrote_it_is_ours() {
        let line = written();
        assert!(line.has(HEARD));
        assert!(line.has("I can pay  fifteen percent first, Jems. "));
    }

    #[test]
    fn other_words_are_not() {
        let line = written();
        for text in [
            "",
            "I can pay fifteen percent first",
            "I can pay fifty percent first, Jems.",
            "I can not pay fifteen percent first, Jems.",
            "Great, thanks.",
        ] {
            assert!(!line.has(text), "{text}");
        }
    }

    #[test]
    fn a_fact_may_have_the_words_of_each_reading_and_of_the_question() {
        let mut line = written();
        line.again(&percent(), None);
        assert!(line.has("I can pay fifty percent first, Jems."));
        let asks = either("percent", &percent().readings, "en").unwrap();
        assert!(line.has(&format!("I can pay {asks} first, Jems.")));
        assert!(!line.has("I can pay sixty percent first, Jems."));
        assert!(!line.has("I can pay fifty percent first, Jems. Great."));
    }

    #[test]
    fn what_nobody_said_leaves_no_words() {
        let mut line = written();
        let mut fact = percent();
        fact.readings[1] =
            serde_json::from_value(json!({"value": null, "text": "…", "ears": 2})).unwrap();
        line.again(&fact, None);
        assert!(line.has("I can pay first, Jems."));
        assert!(!line.has("I can first, Jems."));
    }

    #[test]
    fn a_settled_line_is_ours_in_its_own_words() {
        let mut line = written();
        let mut fact = percent();
        fact.in_shown = [12, 25];
        line.settled(
            "We can pay fifty percent first, James.",
            &[Fact {
                in_shown: [11, 24],
                ..fact
            }],
        );
        assert!(line.has("We can pay fifty percent first, James."));
        assert!(line.has("We can pay fifteen percent first, James."));
        // The app was quicker than the ear: its own words, and only the fact is new.
        assert!(line.has("I can pay fifty percent first, Jems."));
        assert!(!line.has("We can pay fifty percent first, Jems and Sara."));
    }
}
