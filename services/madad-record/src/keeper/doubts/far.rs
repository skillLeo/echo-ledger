//! A number far away from the last one for the same thing ([`facts::last_of_the_same`]). Both ears may have heard it wrong in the same way, and
//! nobody can hear more in its sound, so it is a question at once, with its own number first. Nothing is changed.

use std::borrow::Cow;

use super::*;
use crate::facts::SaidLine;

/// The lines before a line, the newest first, without the words of any question.
struct Before<'a>(Vec<(Cow<'a, Line>, String)>);

impl Before<'_> {
    fn last_of_the_same(&self, line: &Line, lang: &str, k: usize) -> Option<Reading> {
        let said: Vec<SaidLine> = self.0.iter().map(|(line, lang)| SaidLine { text: &line.shown.text, lang, facts: &line.facts }).collect();
        facts::last_of_the_same(SaidLine { text: &line.shown.text, lang, facts: &line.facts }, k, &said)
    }
}

/// Only what somebody said is a number for something, and only when nothing may turn it.
fn is_a_number(fact: &Fact) -> bool {
    matches!(fact.kind.as_str(), "amount" | "number" | "percent" | "duration") && is_said(fact)
}

impl Keeper {
    /// The lines as they are in the record now. So it does not matter which of two lines settles first.
    fn said_before(&self, i: usize) -> Before<'_> {
        let is_said = |entry: &&Entry| matches!(entry.phase, Phase::Final | Phase::Settled) && !entry.line.echo && !entry.is_unsure && is_used(&entry.line);
        let plain = |entry: &'_ Entry| match entry.asked.is_empty() {
            true => None,
            false => Some(Entry::plain_line(&entry.line, &entry.asked)),
        };
        let lines = self.lines[..i].iter().rev().filter(is_said).take(facts::LINES_BACK);
        Before(lines.map(|entry| (plain(entry).map_or(Cow::Borrowed(&entry.line), Cow::Owned), self.lang_of(&entry.line))).collect())
    }

    fn can_be_far(&self, i: usize, line: &Line) -> bool {
        is_used(line) && !line.echo && !self.lines[i].is_unsure
    }

    /// The numbers of a line that settles which are clear by themselves and far away: they are held in it, with nothing but what was heard, until
    /// [`Keeper::ask_far`]. The line may have the words of ear 2, and those have no doubt when it settles. The ids of them.
    pub(super) fn find_far(&mut self, i: usize, line: &mut Line, own: &mut [State]) -> Vec<String> {
        let is_clear = |(k, fact): &(usize, &Fact)| own[*k] == State::Clear && is_a_number(fact);
        let clear: Vec<usize> = line.facts.iter().enumerate().filter(is_clear).map(|(k, _)| k).collect();
        if clear.is_empty() || !self.can_be_far(i, line) {
            return Vec::new();
        }
        let (before, lang) = (self.said_before(i), self.lang_of(line));
        let far: Vec<(usize, Reading)> = clear.into_iter().filter_map(|k| Some((k, before.last_of_the_same(line, &lang, k)?))).collect();
        let mut ids = Vec::new();
        for (k, last) in far {
            self.lines[i].older.push((line.facts[k].id.clone(), last));
            own[k] = State::Held;
            ids.push(line.facts[k].id.clone());
        }
        ids
    }

    /// Nobody can hear more in a number that both ears heard alike, so each of them is a question as soon as its line is settled.
    pub(super) fn ask_far(&mut self, i: usize, ids: Vec<String>) {
        for id in ids {
            // More open numbers than a line may have: it is not checked, and that is a mark too.
            let Some(mut fact) = self.lines[i].fact(&id).filter(|fact| fact.state == State::Held).cloned() else { continue };
            fact.readings.extend(self.lines[i].older.iter().filter(|(of, _)| *of == id).map(|(_, last)| last.clone()));
            self.put(i, &Change::new(Fact { tries: Some(1), ..fact }, State::Checking, By::Ears), None);
            self.end_as_question(i, &id);
        }
    }

    /// Ends the check of a far number. It never goes back to "clear as before": that would look for a far number again, without an end.
    pub(super) fn end_as_question(&mut self, i: usize, id: &str) {
        let doubt = self.lines[i].work.as_mut().and_then(|work| work.doubts.iter_mut().find(|doubt| doubt.id == *id));
        if let Some(doubt) = doubt {
            doubt.before = State::Held;
        }
        self.end_try(i, id, false);
    }

    /// Line `i` says this reading of the question `id` in line `k`, and all the same it is no answer to it, because of a far number. Then only our
    /// user closes the question.
    pub(super) fn is_no_answer(&self, k: usize, id: &str, i: usize, reading: &Reading) -> bool {
        let entry = &self.lines[k];
        // The far number was decided already, and its other readings belong to another line. Whoever says one of them again speaks of that one: "And
        // the website is 5,000, as I said." The other end of its range waited for it, so that one may have been decided too.
        let is_decided = !entry.older.is_empty() && (entry.older.iter().all(|(of, _)| of != id) || entry.older.iter().any(|(of, older)| of == id && older.value == reading.value));
        // A line with a far number is sure long after it was said, every number of it. So it answers for nothing but itself.
        let is_late = !self.lines[i].older.is_empty();
        // It says one of the readings, and would have been the answer or not. So whatever comes behind it may be for another thing, and when one number
        // is held back the other one is too.
        let readings = entry.fact(id).map_or(&[][..], |question| &question.readings);
        let is_one_of_them = |fact: &Fact| readings.iter().any(|one| one.value == fact.value);
        let mut waiting = self.lines[k + 1..].iter().filter(|later| later.line.side == entry.line.side && !later.older.is_empty());
        is_decided || is_late || waiting.any(|later| later.line.facts.iter().any(is_one_of_them))
    }

    /// The same for one number that becomes clear later: by a late ear, by listening again, or because its other end is clear. Never what our user
    /// tapped or the one who said it said again. `line`: with this news in it. The line keeps its words and the order of its readings until the
    /// question stands there. Also every reading that is not the number that was found: a later line does not choose those.
    pub(super) fn far_later(&self, i: usize, line: &Line, asked: &[Asked], change: &Change) -> Option<(Change, Vec<Reading>)> {
        // It was clear already with this number, and looked at then.
        if self.lines[i].fact(&change.fact.id).is_some_and(|old| old.state == State::Clear && old.value == change.fact.value) {
            return None;
        }
        self.far_now(i, line, asked, change)
    }

    /// The question of a number that is clear in this line, when it is far away from the last one as the lines are now.
    fn far_now(&self, i: usize, line: &Line, asked: &[Asked], change: &Change) -> Option<(Change, Vec<Reading>)> {
        let id = &change.fact.id;
        let is_done = matches!(change.by, By::Tap | By::Answer) || self.lines[i].picked.contains(id);
        if change.fact.state != State::Clear || is_done || !is_a_number(&change.fact) || !self.can_be_far(i, line) {
            return None;
        }
        let before = self.lines[i].fact(id);
        let mut plain = Entry::plain_line(line, asked);
        let k = plain.facts.iter().position(|fact| fact.id == *id)?;
        let stands = standing(&plain, &plain.facts[k]).unwrap_or(0);
        let own = plain.facts[k].readings.get(stands)?.clone();
        plain.facts[k].readings = vec![own.clone()];
        let last = self.said_before(i).last_of_the_same(&plain, &self.lang_of(line), k)?;
        let mut readings = change.fact.readings.clone();
        if readings.iter().all(|one| one.value != last.value) {
            readings.push(last);
        }
        let others = readings.iter().filter(|one| one.value != own.value).cloned().collect();
        // The number whose words stand there, with the ears that heard that one.
        let shown = before.unwrap_or(&change.fact).clone();
        let ears = readings.iter().find(|one| one.value == shown.value).map(|one| one.ears).or(shown.ears);
        let fact = Fact { state: State::Checking, tries: Some(change.fact.tries.unwrap_or(1).max(1)), ears, readings, ..shown };
        Some((Change { fact, words: None, by: By::Ears, ..change.clone() }, others))
    }

    /// The far numbers that waited for this one, the other end of its range or its "a month", and would be clear with it. Whoever chose this one
    /// said nothing about them. Only in a line that was cut a tap counts for both (section 5).
    pub(super) fn far_beside(&self, i: usize, shape: &Shape, line: &Line, asked: &[Asked], change: &Change) -> Vec<(Change, Vec<Reading>)> {
        if self.lines[i].was_cut {
            return Vec::new();
        }
        let was_clear = |id: &str| shape.line.facts.iter().any(|old| old.id == id && old.state == State::Clear);
        let released = line.facts.iter().filter(|fact| fact.id != change.fact.id && fact.state == State::Clear && !was_clear(&fact.id));
        released.filter_map(|fact| self.far_now(i, line, asked, &Change::new(fact.clone(), State::Clear, By::Ears))).collect()
    }

    /// Asks about them first, and then this one waits for them. After its time only our user opens a doubt in a line (section 5), so an answer that
    /// comes then closes nothing: the question stays, and his tap asks for the other one.
    pub(super) fn ask_beside(&mut self, i: usize, later: Vec<(Change, Vec<Reading>)>, change: &Change, text: Option<(String, Translator)>) {
        let id = &change.fact.id;
        let wanted = self.lines[i].wanted.iter().find(|(fact, _)| fact == id).map(|(_, command)| command.clone());
        let command = change.command_id.clone().or(wanted);
        let by = if change.by == By::Tap || command.is_some() { By::User } else { By::Ears };
        let is_grey = later.iter().any(|(far, _)| self.lines[i].fact(&far.fact.id).is_some_and(|fact| fact.state == State::NotChecked));
        if is_grey && change.by == By::Answer && self.is_over(i) {
            self.lines[i].picked.retain(|one| one != id);
            return;
        }
        for (far, others) in later {
            self.lines[i].waiting.retain(|one| one.id != far.fact.id);
            self.ask_later(i, far, others, by, command.clone());
        }
        let shape = self.lines[i].shape();
        self.put_into(i, &shape, change, text);
    }

    /// No ear may open a doubt in this line any more (section 5).
    fn is_over(&self, i: usize) -> bool {
        self.now.steady_ms > self.ended(i) + limit::HELD
    }

    /// Asks about a far number that stands in its line already. `by`: our user when he tapped or listened again beside it, with his command. For the
    /// ears it is too late when the time of the line is over: what is grey stays grey then.
    fn ask_later(&mut self, i: usize, far: Change, others: Vec<Reading>, by: By, command: Option<String>) {
        let id = far.fact.id;
        let Some(fact) = self.lines[i].fact(&id).cloned() else { return };
        let is_open = matches!(fact.state, State::Held | State::Checking);
        let is_his = by == By::User && !is_open && self.is_over(i);
        if !is_open && ((!is_his && self.is_over(i)) || room_for_doubts(&self.lines[i].line) == 0) {
            return;
        }
        let (by, command_id) = if is_his { (By::User, command) } else { (By::Ears, None) };
        self.lines[i].older.extend(others.into_iter().map(|one| (id.clone(), one)));
        let fact = Fact { tries: far.fact.tries, readings: far.fact.readings, ..fact };
        self.put(i, &Change { command_id, ..Change::new(fact, State::Checking, by) }, None);
        self.end_as_question(i, &id);
    }

    /// The numbers of line `i` are sure now, and maybe others than before. So the ones that were said after it are looked at again: "500" was near
    /// to the 500 that one ear heard first, and is far away from the 5,000 that it was.
    pub(super) fn look_again_after(&mut self, i: usize) {
        for j in i + 1..self.lines.len() {
            if self.lines[j].phase != Phase::Settled || self.is_over(j) {
                continue;
            }
            let (line, asked) = (self.lines[j].line.clone(), self.lines[j].asked.clone());
            for fact in line.facts.iter().filter(|fact| fact.state == State::Clear) {
                if let Some((far, others)) = self.far_now(j, &line, &asked, &Change::new(fact.clone(), State::Clear, By::Ears)) {
                    self.ask_later(j, far, others, By::Ears, None);
                }
            }
        }
    }
}

#[cfg(test)]
mod tests {
    use madad_core::names::NameList;
    use serde_json::{Value, json};

    use crate::facts;
    use crate::keeper::testing::Call;
    use crate::output::{Job, SecondEar};

    /// In each language, and in a mixed talk: a price, the same price ten times smaller, and the thousand left out.
    const TALKS: [(&str, &str, &str); 7] = [
        ("en", "The website costs 5,000 riyals.", "So the website is 500 riyals."),
        ("en", "The price is 5 thousand riyals.", "Okay, 5 riyals then."),
        ("ar", "الموقع بخمسة آلاف ريال.", "تمام، الموقع خمسمية ريال."),
        ("ar", "السعر 16,000 ريال.", "طيب، 1,600 ريال."),
        ("ur", "ویب سائٹ 50 ہزار روپے کی ہے۔", "ٹھیک ہے، ویب سائٹ 5 ہزار روپے کی۔"),
        ("ur-Latn", "website ke 5000 riyal honge.", "theek hai, website ke 500 riyal."),
        ("ar", "الـ website بخمسة آلاف ريال.", "okay الـ website بخمسين ألف ريال."),
    ];

    fn end(call: &mut Call, at: u64, side: &str, lang: &str, text: &str) -> String {
        call.put(at, "end", json!({"side": side, "ear_line": at, "start_ms": at - 1_000, "end_ms": at - 100, "text": text, "lang": lang}));
        call.newest("line.final")["line"]["id"].as_str().expect("an id").to_string()
    }

    /// What the relay sends when ear 2 heard this.
    fn settled(call: &Call, id: &str, ear2: &str) -> Value {
        let job: SecondEar = call.jobs.iter().rev().find_map(|job| if let Job::SecondEar(job) = job { (job.line_id == id).then(|| job.clone()) } else { None }).expect("ear 2 is asked");
        let ear2 = facts::Ear2Words { text: ear2.into(), lang: None, words: Vec::new(), ms: 700 };
        serde_json::to_value(facts::with_ear2(&job, &ear2, &NameList::new(&[]))).expect("the line")
    }

    /// A line that both ears heard alike. Its id.
    fn both(call: &mut Call, at: u64, side: &str, lang: &str, text: &str) -> String {
        let id = end(call, at, side, lang, text);
        let settled = settled(call, &id, text);
        call.put(at + 800, "settled", settled);
        id
    }

    /// The newest record of a line.
    fn line<'a>(call: &'a Call, id: &str) -> &'a Value {
        call.sent.iter().rev().map(|message| &message["data"]["line"]).find(|line| line["id"] == id).expect("the line")
    }

    /// Its numbers: the value, the state and all of the readings.
    fn numbers(call: &Call, id: &str) -> Vec<(f64, String, Vec<f64>)> {
        let is_number = |fact: &&Value| ["amount", "number"].contains(&fact["kind"].as_str().unwrap_or_default());
        let value = |of: &Value| of["value"].as_f64().expect("a number");
        let facts = line(call, id)["facts"].as_array().into_iter().flatten().filter(is_number);
        facts.map(|fact| (value(fact), fact["state"].as_str().unwrap_or_default().to_string(), fact["readings"].as_array().into_iter().flatten().map(value).collect())).collect()
    }

    fn state_of(call: &Call, id: &str) -> String {
        numbers(call, id).pop().expect("a number").1
    }

    #[test]
    fn a_far_number_is_asked_in_each_language_when_both_ears_heard_it_alike() {
        for (lang, first, then) in TALKS {
            let mut call = Call::new();
            let one = both(&mut call, 2_000, "them", lang, first);
            assert_eq!(state_of(&call, &one), "clear", "{first}");
            let two = both(&mut call, 6_000, "them", lang, then);
            let (before, now) = (numbers(&call, &one).remove(0), numbers(&call, &two).remove(0));
            assert_eq!((now.1.as_str(), &now.2), ("ask", &vec![now.0, before.0]), "{then}: its own number first, then the older one");
            assert!(call.kinds(0).contains(&"check.card"));
            // The question has both, with their coin once, and the first line stays as it was.
            let shown = line(&call, &two)["shown"]["text"].as_str().unwrap_or_default().to_string();
            for reading in line(&call, &two)["facts"][0]["readings"].as_array().unwrap() {
                let words = reading["text"].as_str().unwrap();
                assert!(shown.contains(words.rsplit_once(' ').map_or(words, |(number, _)| number)), "{words} in {shown}");
            }
            assert_eq!(state_of(&call, &one), "clear");
        }
    }

    /// The words may be those of ear 2: its line settles without a doubt in it, and nobody sees the number as a sure one.
    #[test]
    fn it_is_held_then_checked_then_asked_and_never_sure() {
        for (lang, first, then) in TALKS {
            let mut call = Call::new();
            both(&mut call, 2_000, "them", lang, first);
            let id = end(&mut call, 6_000, "them", lang, then);
            let from = call.sent.len();
            let mut settled = settled(&call, &id, then);
            settled["shown"]["from"] = "ear2".into();
            call.put(6_800, "settled", settled);
            assert_eq!(line(&call, &id)["shown"]["from"], "ear2", "{then}");
            let states: Vec<(String, String)> = call.sent[from..]
                .iter()
                .filter(|message| message["data"]["line"]["id"] == id.as_str())
                .map(|message| (message["type"].as_str().unwrap_or_default().to_string(), message["data"]["line"]["facts"].as_array().cloned().unwrap_or_default()))
                .map(|(kind, facts)| (kind, facts.iter().filter(|fact| fact["kind"] != "yesno").map(Value::to_string).collect::<String>()))
                .map(|(kind, facts)| (kind, ["held", "checking", "ask", "clear"].into_iter().filter(|state| facts.contains(&format!("\"state\":\"{state}\""))).collect::<Vec<_>>().join(" ")))
                .collect();
            let wanted = [("line.settled", "held"), ("fact.checking", "checking"), ("fact.ask", "ask")].map(|(kind, state)| (kind.to_string(), state.to_string()));
            assert_eq!(states, wanted, "{then}");
            // What nobody heard in this line comes with the doubt, never before it (contract, section 6).
            let readings = |kind: &str| {
                let message = call.sent[from..].iter().find(|message| message["type"] == kind).unwrap_or_else(|| panic!("no {kind}"));
                let facts = message["data"]["line"]["facts"].as_array().unwrap();
                facts.iter().filter(|fact| ["held", "checking"].contains(&fact["state"].as_str().unwrap())).map(|fact| fact["readings"].as_array().unwrap().len()).max()
            };
            assert_eq!((readings("line.settled"), readings("fact.checking")), (Some(1), Some(2)), "{then}");
        }
    }

    #[test]
    fn a_tap_or_an_answer_ends_it_and_it_is_not_asked_again() {
        for reading in [0, 1] {
            let mut call = Call::new();
            both(&mut call, 2_000, "them", "en", TALKS[0].1);
            let two = both(&mut call, 6_000, "them", "en", TALKS[0].2);
            let fact = line(&call, &two)["facts"].as_array().unwrap().iter().find(|fact| fact["state"] == "ask").unwrap()["id"].clone();
            call.put(8_000, "command", json!({"command": "fact.pick", "command_id": "k-1", "call": "c_1", "data": {"line_id": two, "fact_id": fact, "reading": reading}}));
            let value = [500.0, 5_000.0][reading];
            assert_eq!(numbers(&call, &two)[0].0, value);
            assert_eq!(state_of(&call, &two), "clear");
            // He hears it once more, and the ears say the same as before: his tap counts.
            let asked = call.kinds(0).iter().filter(|kind| **kind == "fact.ask").count();
            call.put(9_000, "command", json!({"command": "line.listen_again", "command_id": "k-2", "call": "c_1", "data": {"line_id": two}}));
            call.until(40_000);
            assert_eq!((state_of(&call, &two).as_str(), call.kinds(0).iter().filter(|kind| **kind == "fact.ask").count()), ("clear", asked));
        }
        // The one who said it says it again: that is the answer, and the new line is not far from it.
        let mut call = Call::new();
        both(&mut call, 2_000, "them", "en", TALKS[0].1);
        let two = both(&mut call, 6_000, "them", "en", TALKS[0].2);
        let three = both(&mut call, 10_000, "them", "en", "Yes, 500 riyals.");
        call.until(12_000);
        assert_eq!((state_of(&call, &two).as_str(), state_of(&call, &three).as_str()), ("clear", "clear"));
    }

    /// The older number belongs to another line. Whoever says it again speaks of that one, and the new number may be right.
    #[test]
    fn only_a_tap_chooses_the_older_number() {
        for (lang, talk) in [
            ("en", ["The website is 5,000 riyals.", "Okay, 500 riyals.", "And the website is 5,000 riyals, as I said."]),
            ("en", ["The website is 5,000 riyals.", "So the website is 500 riyals.", "Yes, 5,000 riyals."]),
            ("ar", ["الموقع بخمسة آلاف ريال.", "طيب، خمسمية ريال.", "والموقع بخمسة آلاف ريال مثل ما قلت."]),
            ("ur", ["ویب سائٹ پانچ ہزار ریال کی ہے۔", "ٹھیک ہے، پانچ سو ریال۔", "اور ویب سائٹ پانچ ہزار ریال کی ہے۔"]),
        ] {
            let mut call = Call::new();
            let ids: Vec<String> = (2_000..).step_by(4_000).zip(talk).map(|(at, text)| both(&mut call, at, "them", lang, text)).collect();
            assert_eq!(numbers(&call, &ids[1]), [(500.0, "ask".to_string(), vec![500.0, 5_000.0])], "{talk:?}");
            call.until(60_000);
            assert_ne!(numbers(&call, &ids[1])[0].1, "clear", "{talk:?}");
            assert_eq!(numbers(&call, &ids[1])[0].0, 500.0, "{talk:?}");
        }
    }

    /// Somebody listens again to a line and hears this value, as one ear did.
    fn listened(call: &mut Call, at: u64, id: &str, value: f64) {
        let mut fact = line(call, id)["facts"].as_array().unwrap().iter().find(|fact| fact["state"] != "clear" && fact["readings"].to_string().contains(&format!("\"value\":{value}"))).expect("a doubt").clone();
        let k = fact["readings"].as_array().unwrap().iter().position(|one| one["value"].as_f64() == Some(value)).expect("an ear heard it");
        (fact["state"], fact["value"], fact["ears"], fact["readings"][k]["ears"]) = ("clear".into(), fact["readings"][k]["value"].clone(), 2.into(), 2.into());
        let text = line(call, id)["shown"]["text"].clone();
        call.put(at, "fact", json!({"line_id": id, "made_from": text, "round": 1, "by": "listen_again", "fact": fact}));
    }

    /// The website, the hosting as it was said and as one ear heard it, and the website once more.
    const HOSTING: [(&str, [&str; 4]); 3] = [
        ("en", ["The website is 5,000 riyals.", "The hosting is 500 riyals.", "The hosting is 5,000 riyals.", "And the website is 5,000 riyals, as I said."]),
        ("ar", ["الموقع بخمسة آلاف ريال.", "والاستضافة بخمسمية ريال.", "والاستضافة بخمسة آلاف ريال.", "والموقع بخمسة آلاف ريال مثل ما قلت."]),
        ("ur", ["ویب سائٹ پانچ ہزار ریال کی ہے۔", "ہوسٹنگ پانچ سو ریال کی ہے۔", "ہوسٹنگ پانچ ہزار ریال کی ہے۔", "اور ویب سائٹ پانچ ہزار ریال کی ہے۔"]),
    ];

    /// One ear heard the older number in this line too, and whoever listened again heard the new one. That was decided, so the older number is as
    /// far from being an answer as if nobody had heard it here.
    #[test]
    fn a_number_that_was_decided_is_not_turned_by_the_line_of_the_older_one() {
        for (lang, [website, hosting, wrong, again]) in HOSTING {
            for ears in [[hosting, wrong], [wrong, hosting]] {
                // In time, and only after the website was said again.
                for after in [1_500, 5_500] {
                    let mut call = Call::new();
                    both(&mut call, 2_000, "them", lang, website);
                    let id = end(&mut call, 6_000, "them", lang, ears[0]);
                    let settled = settled(&call, &id, ears[1]);
                    call.put(6_800, "settled", settled);
                    let came = if ears[0] == hosting { vec![500.0, 5_000.0] } else { vec![5_000.0, 500.0] };
                    if after < 4_000 {
                        listened(&mut call, 6_000 + after, &id, 500.0);
                        assert_eq!(numbers(&call, &id), [(came[0], "ask".to_string(), came.clone())], "{ears:?}");
                    }
                    both(&mut call, 10_000, "them", lang, again);
                    if after > 4_000 {
                        listened(&mut call, 6_000 + after, &id, 500.0);
                    }
                    both(&mut call, 14_000, "them", lang, again);
                    call.until(90_000);
                    assert_eq!(numbers(&call, &id), [(came[0], "ask".to_string(), came)], "{ears:?} {after} ms later");
                    // Until the question stands there, the line has the words of ear 1.
                    let words = |message: &Value| message["data"]["line"]["shown"]["text"].as_str().unwrap_or_default().to_string();
                    let checking: Vec<String> = call.sent.iter().filter(|message| message["type"] == "fact.checking" && message["data"]["line"]["id"] == id.as_str()).map(words).collect();
                    let heard = line(&call, &id)["heard"]["text"].as_str().unwrap().to_string();
                    let digits = |text: &str| text.chars().filter(char::is_ascii_digit).collect::<String>();
                    assert!(checking.iter().all(|text| digits(text) == digits(&checking[0])), "{heard}: {checking:?}");
                }
            }
        }
    }

    /// The camera has an open question, and the next line would have answered it. That one is far away itself, so nobody has answered yet, and the
    /// price of a third thing is no answer either.
    #[test]
    fn a_question_whose_answer_is_a_question_itself_waits_for_our_user() {
        for (lang, [website, camera, wrong, answer, rent]) in [
            ("en", ["The website is 700 riyals.", "The camera is 7,000 riyals.", "The camera is 70,000 riyals.", "The website is 7,000 riyals.", "The rent is 70,000 riyals."]),
            ("ar", ["الموقع بـ 700 ريال.", "الكاميرا بـ 7,000 ريال.", "الكاميرا بـ 70,000 ريال.", "الموقع بـ 7,000 ريال.", "الإيجار بـ 70,000 ريال."]),
            ("ur", ["ویب سائٹ 700 ریال کی ہے۔", "کیمرہ 7,000 ریال کا ہے۔", "کیمرہ 70,000 ریال کا ہے۔", "ویب سائٹ 7,000 ریال کی ہے۔", "کرایہ 70,000 ریال ہے۔"]),
        ] {
            // Its second ear is in time, or so late that its question opens behind the far one.
            for (ears, is_late) in [([camera, wrong], false), ([wrong, camera], false), ([camera, wrong], true), ([wrong, camera], true)] {
                let mut call = Call::new();
                both(&mut call, 2_000, "them", lang, website);
                let id = end(&mut call, 6_000, "them", lang, ears[0]);
                let settled = settled(&call, &id, ears[1]);
                if !is_late {
                    call.put(6_800, "settled", settled.clone());
                    call.until(20_000);
                    assert_eq!(state_of(&call, &id), "ask", "{ears:?}");
                }
                let answer = both(&mut call, if is_late { 10_000 } else { 21_000 }, "them", lang, answer);
                assert_eq!(numbers(&call, &answer).pop().map(|(value, state, _)| (value, state)), Some((7_000.0, "ask".to_string())), "{lang}");
                if is_late {
                    call.put(11_500, "settled", settled);
                    call.until(24_000);
                    assert_eq!(state_of(&call, &id), "ask", "{ears:?} late");
                }
                both(&mut call, 25_000, "them", lang, rent);
                call.until(120_000);
                assert_eq!(state_of(&call, &id), "ask", "{ears:?}");
                // A tap still ends it.
                let asked = line(&call, &id)["facts"].as_array().unwrap().iter().find(|fact| fact["state"] == "ask").unwrap().clone();
                let reading = asked["readings"].as_array().unwrap().iter().position(|one| one["value"].as_f64() == Some(7_000.0)).unwrap();
                call.put(121_000, "command", json!({"command": "fact.pick", "command_id": "k-1", "call": "c_1", "data": {"line_id": id, "fact_id": asked["id"], "reading": reading}}));
                assert_eq!((numbers(&call, &id)[0].0, state_of(&call, &id).as_str()), (7_000.0, "clear"));
            }
        }
    }

    /// The hosting has an open question. The next line says its wrong number and waits for its second ear, and the line behind that one says the right
    /// number and is a far question. The late ear answers nothing then.
    #[test]
    fn a_late_line_before_the_far_one_is_no_answer_either() {
        for (lang, [website, hosting, wrong, camera, rent]) in [
            ("en", ["The website is 700 riyals.", "The hosting is 7,000 riyals.", "The hosting is 70,000 riyals.", "The camera is 70,000 riyals.", "The website is 7,000 riyals."]),
            ("ar", ["الموقع بـ 700 ريال.", "الاستضافة بـ 7,000 ريال.", "الاستضافة بـ 70,000 ريال.", "الكاميرا بـ 70,000 ريال.", "الموقع بـ 7,000 ريال."]),
            ("ur", ["ویب سائٹ 700 ریال کی ہے۔", "ہوسٹنگ 7,000 ریال کی ہے۔", "ہوسٹنگ 70,000 ریال کی ہے۔", "کیمرہ 70,000 ریال کا ہے۔", "ویب سائٹ 7,000 ریال کی ہے۔"]),
        ] {
            let mut call = Call::new();
            both(&mut call, 2_000, "them", lang, website);
            let id = end(&mut call, 6_000, "them", lang, hosting);
            let two_ways = settled(&call, &id, wrong);
            call.put(6_800, "settled", two_ways);
            call.until(20_000);
            let three = end(&mut call, 21_000, "them", lang, camera);
            let late = settled(&call, &three, camera);
            let four = both(&mut call, 23_000, "them", lang, rent);
            assert_eq!((state_of(&call, &id).as_str(), state_of(&call, &four).as_str()), ("ask", "ask"), "{lang}");
            call.put(25_500, "settled", late);
            call.until(120_000);
            assert_eq!(state_of(&call, &id), "ask", "{lang}");
        }
    }

    /// "50 to 100": whoever listened again heard both, and the 100 is far away from the last price. The 50 waited for it and is a question with it, and
    /// 500 for another thing chooses nothing.
    #[test]
    fn the_other_end_of_a_far_range_is_not_turned_either() {
        for (lang, [website, range, wrong, camera]) in [
            ("en", ["The website is 1,000 riyals.", "The website is 50 to 100 riyals.", "The website is 500 to 100 riyals.", "The camera is 500 riyals."]),
            ("ar", ["الموقع بـ 1,000 ريال.", "الموقع من 50 إلى 100 ريال.", "الموقع من 500 إلى 100 ريال.", "الكاميرا بـ 500 ريال."]),
            ("ur", ["ویب سائٹ 1,000 ریال کی ہے۔", "ویب سائٹ 50 سے 100 ریال کی ہے۔", "ویب سائٹ 500 سے 100 ریال کی ہے۔", "کیمرہ 500 ریال کا ہے۔"]),
        ] {
            let mut call = Call::new();
            both(&mut call, 2_000, "them", lang, website);
            let id = end(&mut call, 6_000, "them", lang, range);
            let two_ways = settled(&call, &id, wrong);
            call.put(6_800, "settled", two_ways);
            listened(&mut call, 7_500, &id, 50.0);
            listened(&mut call, 7_600, &id, 100.0);
            call.until(15_000);
            both(&mut call, 16_000, "them", lang, camera);
            call.until(120_000);
            let ends = numbers(&call, &id);
            assert_eq!(ends.iter().map(|end| (end.0, end.1.as_str())).collect::<Vec<_>>(), [(50.0, "ask"), (100.0, "ask")], "{lang}: {ends:?}");
        }
    }

    /// The website's far number is confirmed long after it was said. The question about the camera opened in between, so the website is no answer to it.
    #[test]
    fn a_far_number_that_is_clear_at_last_answers_no_other_question() {
        for (lang, [website, camera, wrong, far, okay]) in [
            ("en", ["The website is 5,000 riyals.", "The camera is 5,000 riyals.", "The camera is 50,000 riyals.", "The website is 50,000 riyals.", "Thank you, see you."]),
            ("ar", ["الموقع بـ 5,000 ريال.", "الكاميرا بـ 5,000 ريال.", "الكاميرا بـ 50,000 ريال.", "الموقع بـ 50,000 ريال.", "شكراً جزيلاً."]),
            ("ur", ["ویب سائٹ 5,000 ریال کی ہے۔", "کیمرہ 5,000 ریال کا ہے۔", "کیمرہ 50,000 ریال کا ہے۔", "ویب سائٹ 50,000 ریال کی ہے۔", "بہت شکریہ۔"]),
        ] {
            for is_tapped in [false, true] {
                let mut call = Call::new();
                both(&mut call, 2_000, "them", lang, website);
                let id = end(&mut call, 6_000, "them", lang, camera);
                let settled = settled(&call, &id, wrong);
                let two = both(&mut call, 10_000, "them", lang, far);
                assert_eq!(state_of(&call, &two), "ask", "{far}");
                call.put(11_500, "settled", settled);
                call.until(20_000);
                assert_eq!(state_of(&call, &id), "ask", "{camera}");
                both(&mut call, 21_000, "them", lang, okay);
                both(&mut call, 25_000, "them", lang, okay);
                if is_tapped {
                    let fact = line(&call, &two)["facts"].as_array().unwrap().iter().find(|fact| fact["state"] == "ask").unwrap()["id"].clone();
                    call.put(29_000, "command", json!({"command": "fact.pick", "command_id": "k-1", "call": "c_1", "data": {"line_id": two, "fact_id": fact, "reading": 0}}));
                } else {
                    both(&mut call, 29_000, "them", lang, far);
                }
                assert_eq!((numbers(&call, &two)[0].0, state_of(&call, &two).as_str()), (50_000.0, "clear"), "{far}");
                call.until(120_000);
                assert_eq!(state_of(&call, &id), "ask", "{camera} tapped: {is_tapped}");
            }
        }
    }

    /// "50 to 100", and only the 100 is far away. The 50 waits for it and is sure as late as it is, so it answers no question that opened in between.
    /// And as long as it waits, a third thing is no answer to a question that it would have closed.
    #[test]
    fn the_other_end_of_a_far_range_answers_nothing() {
        for (lang, [rent, camera, wrong, range, hosting]) in [
            ("en", ["The rent is 100,000 riyals.", "The camera is 500 riyals.", "The camera is 50 riyals.", "The website is 50 to 100 riyals.", "The hosting is 500 riyals."]),
            ("ar", ["الإيجار بـ 100,000 ريال.", "الكاميرا بـ 500 ريال.", "الكاميرا بـ 50 ريال.", "الموقع من 50 إلى 100 ريال.", "الاستضافة بـ 500 ريال."]),
            ("ur", ["کرایہ 100,000 ریال ہے۔", "کیمرہ 500 ریال کا ہے۔", "کیمرہ 50 ریال کا ہے۔", "ویب سائٹ 50 سے 100 ریال کی ہے۔", "ہوسٹنگ 500 ریال کی ہے۔"]),
        ] {
            for is_tapped in [true, false] {
                let mut call = Call::new();
                both(&mut call, 2_000, "them", lang, rent);
                let id = end(&mut call, 6_000, "them", lang, camera);
                let late = settled(&call, &id, wrong);
                call.put(9_500, "settled", late);
                let two = both(&mut call, 10_000, "them", lang, range);
                call.until(20_000);
                let asked = line(&call, &two)["facts"].as_array().unwrap().iter().find(|fact| fact["state"] == "ask").expect("a far end").clone();
                assert_eq!((asked["value"].as_f64(), state_of(&call, &id).as_str()), (Some(100.0), "ask"), "{lang}");
                if is_tapped {
                    call.put(21_000, "command", json!({"command": "fact.pick", "command_id": "k-1", "call": "c_1", "data": {"line_id": two, "fact_id": asked["id"], "reading": 0}}));
                } else {
                    both(&mut call, 21_000, "them", lang, hosting);
                }
                call.until(120_000);
                assert_eq!(state_of(&call, &id), "ask", "{lang} tapped: {is_tapped}");
            }
        }
    }

    /// The website is 300 or 3,000. The far line asks about 3,000 for the hosting. Whichever of the two numbers comes behind it, it may be for the one
    /// or for the other: no line lets one of them through after another one was held back.
    #[test]
    fn behind_a_far_line_neither_number_closes_the_question() {
        for (lang, [mine, website, wrong, far, right, hosting]) in [
            ("en", ["The hosting is 300 riyals.", "The website is 300 riyals.", "The website is 3,000 riyals.", "Did you say 3,000 riyals for the hosting?", "Okay, 300 riyals.", "The hosting is 3,000 riyals."]),
            ("ar", ["الاستضافة بـ 300 ريال.", "الموقع بـ 300 ريال.", "الموقع بـ 3,000 ريال.", "قلت 3,000 ريال حق الاستضافة؟", "تمام، 300 ريال.", "الاستضافة بـ 3,000 ريال."]),
            ("ur", ["ہوسٹنگ 300 ریال کی ہے۔", "ویب سائٹ 300 ریال کی ہے۔", "ویب سائٹ 3,000 ریال کی ہے۔", "کیا آپ نے ہوسٹنگ کے 3,000 ریال کہا؟", "ٹھیک ہے، 300 ریال۔", "ہوسٹنگ 3,000 ریال کی ہے۔"]),
        ] {
            let mut call = Call::new();
            let id = end(&mut call, 6_000, "them", lang, website);
            let two_ways = settled(&call, &id, wrong);
            call.put(6_800, "settled", two_ways);
            call.until(15_000);
            assert_eq!(state_of(&call, &id), "ask", "{lang}");
            both(&mut call, 17_000, "me", lang, mine);
            let three = both(&mut call, 21_000, "them", lang, far);
            assert_eq!(state_of(&call, &three), "ask", "{lang}");
            both(&mut call, 25_000, "them", lang, right);
            both(&mut call, 29_000, "them", lang, hosting);
            call.until(120_000);
            assert_eq!(state_of(&call, &id), "ask", "{lang}");
        }
    }

    /// 5,000, then 500 with a question, 5,000 and 500 once more. The open question is no proof for the second 500, and no answer to the first.
    #[test]
    fn a_number_that_goes_back_and_forth_stays_a_question() {
        for (lang, large, small) in [
            ("en", "The website is 5,000 riyals.", "So the website is 500 riyals."),
            ("ar", "الموقع بخمسة آلاف ريال.", "يعني الموقع بخمسمية ريال."),
            ("ur", "ویب سائٹ پانچ ہزار ریال کی ہے۔", "تو ویب سائٹ پانچ سو ریال کی ہے۔"),
        ] {
            let mut call = Call::new();
            let ids: Vec<String> = (2_000..).step_by(4_000).zip([large, small, large, small]).map(|(at, text)| both(&mut call, at, "them", lang, text)).collect();
            call.until(60_000);
            let states: Vec<String> = ids.iter().map(|id| state_of(&call, id)).collect();
            assert_eq!(states, ["clear", "ask", "clear", "ask"], "{lang}");
        }
    }

    /// What our user did not choose says nothing any more: neither that the number was said before, nor that it is the last one.
    #[test]
    fn after_a_tap_only_the_chosen_number_counts() {
        for (then, wanted) in [("So the website is 500 riyals.", [500.0, 5_000.0]), ("So the website is 50,000 riyals.", [50_000.0, 5_000.0])] {
            let mut call = Call::new();
            let one = end(&mut call, 2_000, "them", "en", "The website is 500 riyals.");
            let settled = settled(&call, &one, "The website is 5,000 riyals.");
            call.put(2_800, "settled", settled);
            call.until(20_000);
            let asked = line(&call, &one)["facts"].as_array().unwrap().iter().find(|fact| fact["state"] == "ask").expect("a question").clone();
            let reading = asked["readings"].as_array().unwrap().iter().position(|reading| reading["value"].as_f64() == Some(5_000.0)).unwrap();
            call.put(21_000, "command", json!({"command": "fact.pick", "command_id": "k-1", "call": "c_1", "data": {"line_id": one, "fact_id": asked["id"], "reading": reading}}));
            assert_eq!(numbers(&call, &one)[0].1, "clear");
            let two = both(&mut call, 24_000, "them", "en", then);
            assert_eq!(numbers(&call, &two), [(wanted[0], "ask".to_string(), wanted.to_vec())], "{then}");
        }
    }

    /// A number is clear although an ear heard the other one, that other one becomes the last number later, and then our user wants to hear it
    /// again. "Clear as before" is no answer to a far number: it would be looked at again, without an end.
    #[test]
    fn a_clear_number_that_becomes_far_and_is_heard_again_ends_as_a_question() {
        let mut call = Call::new();
        let two_ways = |call: &mut Call, at: u64, side: &str, one: &str, other: &str| {
            let id = end(call, at, side, "en", one);
            let settled = settled(call, &id, other);
            call.put(at + 800, "settled", settled);
            id
        };
        let open = |call: &Call, id: &str| line(call, id)["facts"].as_array().unwrap().iter().find(|fact| ["ask", "checking"].contains(&fact["state"].as_str().unwrap())).cloned();
        let one = two_ways(&mut call, 2_000, "them", "The website is 500 riyals.", "The website is 5,000 riyals.");
        call.until(20_000);
        let two = two_ways(&mut call, 24_000, "me", "So the website is 500 riyals.", "So the website is 5,000 riyals.");
        // Whoever listens again hears 500 too.
        let mut fact = open(&call, &two).expect("a doubt");
        (fact["state"], fact["ears"], fact["readings"][0]["ears"]) = ("clear".into(), 2.into(), 2.into());
        let text = line(&call, &two)["shown"]["text"].clone();
        call.put(26_000, "fact", json!({"line_id": two, "made_from": text, "round": 1, "by": "listen_again", "fact": fact}));
        assert_eq!(numbers(&call, &two), [(500.0, "clear".to_string(), vec![500.0, 5_000.0])]);
        // Our user says that the first line was 5,000.
        let asked = open(&call, &one).expect("a question");
        call.put(28_000, "command", json!({"command": "fact.pick", "command_id": "k-1", "call": "c_1", "data": {"line_id": one, "fact_id": asked["id"], "reading": 1}}));
        assert_eq!(numbers(&call, &one)[0].0, 5_000.0);
        let place = line(&call, &two)["facts"].as_array().unwrap().iter().find(|fact| fact["kind"] == "amount").unwrap()["in_shown"].clone();
        call.put(30_000, "command", json!({"command": "line.listen_again", "command_id": "k-2", "call": "c_1", "data": {"line_id": two, "at": place}}));
        call.until(90_000);
        assert_eq!(numbers(&call, &two), [(500.0, "ask".to_string(), vec![500.0, 5_000.0])]);
    }

    /// A tap puts the older number into this line, so it stands in the language of this line.
    #[test]
    fn the_older_number_is_written_in_the_language_of_the_line() {
        let mut call = Call::new();
        both(&mut call, 2_000, "them", "en", "The website is 5,000 riyals.");
        let two = both(&mut call, 6_000, "me", "ar", "تمام، خمسمية ريال.");
        let facts = line(&call, &two)["facts"].as_array().unwrap();
        let price = facts.iter().find(|fact| fact["state"] == "ask").expect("a question");
        let texts: Vec<String> = price["readings"].as_array().unwrap().iter().map(|one| one["text"].as_str().unwrap().to_string()).collect();
        assert!(texts.len() == 2 && !texts[1].contains("riyal"), "{texts:?}");
    }

    #[test]
    fn the_same_number_again_and_a_number_that_is_meant_so_get_no_mark() {
        for talk in [
            ["The website costs 5,000 riyals.", "Okay, 5,000 riyals.", "The website is 5,000 riyals."],
            ["The website costs 5,000 riyals.", "You pay 10 percent first.", "So that is 500 riyals first."],
            ["A box is 50 riyals.", "We need 10 boxes.", "So the boxes are 500 riyals."],
        ] {
            let mut call = Call::new();
            let sides = ["them", "me", "them"];
            let ids: Vec<String> = talk.iter().enumerate().map(|(k, text)| both(&mut call, 2_000 + 4_000 * k as u64, sides[k], "en", text)).collect();
            assert!(ids.iter().all(|id| numbers(&call, id).iter().all(|number| number.1 == "clear")), "{talk:?}");
        }
    }

    /// Ear 2 answers for the first line only after the second one is settled, and for a line that waited too long.
    #[test]
    fn the_order_in_which_lines_settle_changes_nothing() {
        let mut call = Call::new();
        let one = end(&mut call, 2_000, "them", "en", TALKS[0].1);
        let late = settled(&call, &one, TALKS[0].1);
        let two = both(&mut call, 2_500, "them", "en", TALKS[0].2);
        assert_eq!(state_of(&call, &two), "ask");
        call.put(3_400, "settled", late);
        assert_eq!((state_of(&call, &one).as_str(), state_of(&call, &two).as_str()), ("clear", "ask"));

        // One end of a range waits for the other one, and comes in with it.
        for text in [TALKS[0].2, "So the website is 500 to 600 riyals."] {
            for late_by in [3_000, 8_000] {
                let mut call = Call::new();
                both(&mut call, 2_000, "them", "en", TALKS[0].1);
                let two = end(&mut call, 6_000, "them", "en", text);
                let late = settled(&call, &two, text);
                call.put(6_000 + late_by, "settled", late);
                call.until(40_000);
                assert!(numbers(&call, &two).iter().all(|number| number.1 != "clear"), "{text} {late_by} ms late: {:?}", numbers(&call, &two));
            }
        }
    }

    /// The older number was heard wrong at first, and so it was near to the one behind it. When it is put right, that one is looked at again.
    #[test]
    fn a_number_is_looked_at_again_when_the_older_one_is_put_right() {
        for (lang, large, small) in [TALKS[0], ("ar", "الموقع بـ 5,000 ريال.", "يعني الموقع بـ 500 ريال."), ("ur", "ویب سائٹ 5,000 ریال کی ہے۔", "تو ویب سائٹ 500 ریال کی ہے۔")] {
            for side in ["them", "me"] {
                for by_tap in [false, true] {
                    let mut call = Call::new();
                    let one = end(&mut call, 2_000, "them", lang, small);
                    let late = settled(&call, &one, large);
                    let two = both(&mut call, 5_000, side, lang, small);
                    assert_eq!(state_of(&call, &two), "clear", "{lang}");
                    call.put(6_000, "settled", late);
                    if by_tap {
                        call.until(9_500);
                        let fact = line(&call, &one)["facts"].as_array().unwrap().iter().find(|fact| fact["readings"].as_array().is_some_and(|readings| readings.len() > 1)).expect("a doubt").clone();
                        let reading = fact["readings"].as_array().unwrap().iter().position(|one| one["value"].as_f64() == Some(5_000.0)).expect("an ear heard it");
                        call.put(9_600, "command", json!({"command": "fact.pick", "command_id": "k-1", "call": "c_1", "data": {"line_id": one, "fact_id": fact["id"], "reading": reading}}));
                    } else {
                        listened(&mut call, 7_500, &one, 5_000.0);
                    }
                    call.until(60_000);
                    assert_eq!(numbers(&call, &one).pop().map(|(value, state, _)| (value, state)), Some((5_000.0, "clear".into())), "{lang}");
                    assert_eq!(numbers(&call, &two), [(500.0, "ask".into(), vec![500.0, 5_000.0])], "{lang} by {side}, tapped {by_tap}");
                }
            }
        }
    }

    /// He taps the end of a range that has a doubt, or the one who said it says that end again. Nobody has said anything about the other end.
    #[test]
    fn the_other_end_of_a_range_is_not_sure_by_a_tap_on_this_one() {
        for (lang, [website, range, wrong, yes]) in [
            ("en", ["The website is 1,000 riyals.", "The website is 50 riyals to 100 riyals.", "The website is 500 riyals to 100 riyals.", "Yes, 50 riyals."]),
            ("ar", ["الموقع بـ 1,000 ريال.", "الموقع من 50 إلى 100 ريال.", "الموقع من 500 إلى 100 ريال.", "نعم، 50 ريال."]),
            ("ur", ["ویب سائٹ 1,000 ریال کی ہے۔", "ویب سائٹ 50 سے 100 ریال کی ہے۔", "ویب سائٹ 500 سے 100 ریال کی ہے۔", "جی، 50 ریال۔"]),
        ] {
            // The tap comes in time for a question, because nobody can hear the line again, and long after it.
            for tapped in [Some(9_000), Some(30_000), None] {
                let mut call = Call::new();
                both(&mut call, 2_000, "them", lang, website);
                let two = end(&mut call, 6_000, "them", lang, range);
                let two_ways = settled(&call, &two, wrong);
                call.put(6_800, "settled", two_ways);
                if tapped == Some(9_000) {
                    call.put(7_500, "not_heard_again", json!({"line_id": two, "why": "no_ear"}));
                }
                let tap = |call: &mut Call, at: u64, k: usize| {
                    call.until(at - 100);
                    let fact = line(call, &two)["facts"][k]["id"].clone();
                    call.put(at, "command", json!({"command": "fact.pick", "command_id": format!("k-{k}"), "call": "c_1", "data": {"line_id": two, "fact_id": fact, "reading": 0}}));
                };
                if let Some(at) = tapped {
                    tap(&mut call, at, 0);
                } else {
                    call.until(15_000);
                    both(&mut call, 17_000, "them", lang, yes);
                }
                call.until(90_000);
                let states = |call: &Call| numbers(call, &two).into_iter().map(|(value, state, _)| (value, state)).collect::<Vec<_>>();
                let both_are = |state: &str| vec![(50.0, state.to_string()), (100.0, state.to_string())];
                if tapped.is_none() {
                    // After its time nobody but our user opens a doubt in a line. So the answer closes nothing, and his tap asks.
                    assert_eq!(states(&call), [(50.0, "ask".into()), (100.0, "not_checked".into())], "{lang}");
                    tap(&mut call, 91_000, 0);
                }
                assert_eq!(states(&call), both_are("ask"), "{lang} {tapped:?}");
                assert_eq!(numbers(&call, &two)[1].2, [100.0, 1_000.0], "{lang} {tapped:?}");
                tap(&mut call, 95_000, 1);
                assert_eq!(states(&call), both_are("clear"), "{lang} {tapped:?}");
            }
        }
    }

    #[test]
    fn both_sides_in_the_same_second_have_one_question() {
        let mut call = Call::new();
        both(&mut call, 2_000, "them", "en", TALKS[0].1);
        let (mine, theirs) = (end(&mut call, 6_000, "me", "ar", "الموقع خمسمية ريال."), end(&mut call, 6_010, "them", "en", "The website is 500 riyals."));
        for id in [&theirs, &mine] {
            let text = line(&call, id)["heard"]["text"].as_str().unwrap().to_string();
            let settled = settled(&call, id, &text);
            call.put(7_000, "settled", settled);
        }
        call.until(20_000);
        let states = [state_of(&call, &mine), state_of(&call, &theirs)];
        assert_eq!(states.iter().filter(|state| *state == "ask").count(), 1, "{states:?}");
    }

    #[test]
    fn without_a_relay_or_in_a_cut_line_nothing_new_is_sure() {
        let mut call = Call::new();
        both(&mut call, 2_000, "them", "en", TALKS[0].1);
        call.put(4_000, "relay", json!("away"));
        let two = end(&mut call, 6_000, "them", "en", TALKS[0].2);
        call.until(40_000);
        assert_ne!(state_of(&call, &two), "clear");
    }

    #[test]
    fn a_call_of_three_hours_costs_no_more_than_a_short_one() {
        let mut call = Call::new();
        for k in 0..3_000_u64 {
            both(&mut call, 2_000 + 3_600 * k, ["them", "me"][usize::from(k % 2 == 1)], "en", &format!("Item {} is {} riyals.", k + 1, 1_000 + 7 * k));
        }
        let begun = std::time::Instant::now();
        let last = both(&mut call, 2_000 + 3_600 * 3_000, "them", "en", "The website is 500 riyals.");
        assert!(begun.elapsed().as_millis() < 500, "{:?}", begun.elapsed());
        assert_eq!(state_of(&call, &last), "clear");
    }
}
