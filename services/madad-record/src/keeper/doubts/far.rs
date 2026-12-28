//! A number that is ten times away from another one of this call ([`facts::is_ten_times_away`]). Both ears may have heard it wrong in the same way, and nobody
//! can hear more in its sound, so it is a question at once: "Did you say 5,000?". It offers no other number, changes nothing, and only our user's tap
//! ends it.

use super::*;
use crate::facts::{SaidLine, nothing_else};

/// Only what somebody said is a number.
fn is_a_number(fact: &Fact) -> bool {
    matches!(fact.kind.as_str(), "amount" | "number" | "percent" | "duration") && is_said(fact)
}

/// The readings of the question: what was heard for this number, and that nobody heard another one.
fn with_nothing_else(mut readings: Vec<Reading>) -> Vec<Reading> {
    if !readings.iter().any(|one| one.value.as_ref().is_some_and(serde_json::Value::is_null)) {
        readings.push(nothing_else());
    }
    readings
}

impl Keeper {
    /// Whether number `k` of this line is ten times away from another one that was said before in this call. The lines as they are in the record now,
    /// so it does not matter which of two lines settles first.
    /// `answers`: the questions that this line closes as soon as it is settled, with the number that they get. `own`: what its facts are by themselves.
    fn is_far(&self, i: usize, line: &Line, k: usize, answers: &[(usize, Fact)], own: &[State]) -> bool {
        let line = SaidLine { text: line.shown.text.as_str().into(), lang: self.lang_of(line), facts: line.facts.as_slice().into() };
        let older = |at: usize| {
            // A long call has thousands of lines, and nearly all of them end here.
            if !facts::may_be_ten_times_away(&line.facts[k], &self.lines[at].line.facts) {
                return None;
            }
            let mut old = self.said_line(at)?;
            for (_, answer) in answers.iter().filter(|(k, _)| *k == at) {
                old.facts.to_mut().iter_mut().filter(|fact| fact.id == answer.id).for_each(|fact| *fact = answer.clone());
            }
            Some(old)
        };
        let has_percent = |value: f64| {
            let says = |at: usize, fact: &Fact| facts::says_percent(fact, value, self.lines[at].picked.contains(&fact.id));
            let is_in = |at: usize| self.lines[at].line.facts.iter().any(|fact| says(at, fact)) && self.said_line(at).is_some();
            line.facts.iter().zip(own).any(|(fact, own)| says(i, &Fact { state: *own, ..fact.clone() })) || (0..i).any(is_in)
        };
        facts::is_ten_times_away(&line, k, i, &older, &has_percent)
    }

    /// "500 or 5,000?", and the same person says "5,000 riyals": that is the answer and no number beside an earlier 500.
    fn answers_of(&self, i: usize, line: &Line, own: &[State]) -> Vec<(usize, Fact)> {
        let settled: Vec<Fact> = line.facts.iter().zip(own).map(|(fact, own)| Fact { state: *own, ..fact.clone() }).collect();
        if line.cut || self.lines[i].is_unsure || settled.iter().any(is_line_open) {
            return Vec::new();
        }
        let clear: Vec<Fact> = settled.into_iter().filter(|fact| fact.state == State::Clear).collect();
        let answer = |(k, id): (usize, String)| {
            let reading = self.answer_to(k, &id, i, line, clear.clone())?;
            let place = self.lines[k].fact(&id)?.in_shown;
            Some((k, Fact { state: State::Clear, in_shown: place, ..with_reading(self.lines[k].fact(&id)?, reading)? }))
        };
        self.open_before(i, line).into_iter().filter_map(answer).collect()
    }

    /// An older line without the words of any question. `None`: nobody said a number there that counts.
    fn said_line(&self, at: usize) -> Option<SaidLine<'_>> {
        let entry = &self.lines[at];
        let is_said = matches!(entry.phase, Phase::Final | Phase::Settled) && !entry.line.echo && is_used(&entry.line);
        if !is_said || !entry.line.facts.iter().any(is_a_number) {
            return None;
        }
        let lang = self.lang_of(&entry.line);
        Some(if entry.asked.is_empty() {
            SaidLine { text: entry.line.shown.text.as_str().into(), lang, facts: entry.line.facts.as_slice().into() }
        } else {
            let plain = Entry::plain_line(&entry.line, &entry.asked);
            SaidLine { text: plain.shown.text.into(), lang, facts: plain.facts.into() }
        })
    }

    /// The numbers of a line that settles which are clear by themselves and ten times away: they are held in it, with nothing but what was heard,
    /// until [`Keeper::ask_far`]. The line may have the words of ear 2, and those have no doubt when it settles. The ids of them.
    pub(super) fn find_far(&mut self, i: usize, line: &Line, own: &mut [State]) -> Vec<String> {
        if !is_used(line) || line.echo {
            return Vec::new();
        }
        let answers = self.answers_of(i, line, own);
        let is_far = |k: &usize| own[*k] == State::Clear && is_a_number(&line.facts[*k]) && self.is_far(i, line, *k, &answers, own);
        let far: Vec<usize> = (0..line.facts.len()).filter(is_far).collect();
        let ids: Vec<String> = far.iter().map(|k| line.facts[*k].id.clone()).collect();
        for k in far {
            own[k] = State::Held;
        }
        ids.iter().for_each(|id| self.is_asked_now(i, id));
        ids
    }

    pub(super) fn is_asked_now(&mut self, i: usize, id: &str) {
        if !self.lines[i].far.iter().any(|one| one == id) {
            self.lines[i].far.push(id.to_string());
        }
    }

    /// Nobody can hear more in a number that both ears heard alike, so each of them is a question as soon as its line is settled.
    pub(super) fn ask_far(&mut self, i: usize, ids: Vec<String>) {
        for id in ids {
            // More open numbers than a line may have: it is not checked, and that is a mark too.
            let Some(fact) = self.lines[i].fact(&id).filter(|fact| fact.state == State::Held).cloned() else { continue };
            let readings = with_nothing_else(fact.readings.clone());
            self.put(i, &Change::new(Fact { tries: Some(1), readings, ..fact }, State::Checking, By::Ears), None);
            self.end_as_question(i, &id);
        }
    }

    /// Ends the check of such a number. It never goes back to "clear as before": that would look at it again, without an end.
    pub(super) fn end_as_question(&mut self, i: usize, id: &str) {
        let doubt = self.lines[i].work.as_mut().and_then(|work| work.doubts.iter_mut().find(|doubt| doubt.id == *id));
        if let Some(doubt) = doubt {
            doubt.before = State::Held;
        }
        self.end_try(i, id, false);
    }

    /// Line `i` answers no question of line `k` when a number of this side was asked in one of the two or between them. That number would have been
    /// the answer or not, and nobody knows it until our user taps. So what comes behind it may be for another thing, and only a tap ends the question.
    pub(super) fn is_no_answer(&self, k: usize, i: usize) -> bool {
        self.lines[k..=i].iter().any(|entry| entry.line.side == self.lines[i].line.side && !entry.far.is_empty())
    }

    /// The same for one number that becomes clear later: by a late ear, by listening again, by an answer. Never what our user tapped. `line`: with
    /// this news in it. The line keeps its words and the order of its readings until the question stands there.
    pub(super) fn far_later(&self, i: usize, line: &Line, asked: &[Asked], change: &Change) -> Option<Change> {
        // It was clear already with this number, and looked at then.
        if self.lines[i].fact(&change.fact.id).is_some_and(|old| old.state == State::Clear && old.value == change.fact.value) {
            return None;
        }
        self.far_now(i, line, asked, change)
    }

    /// The question of a number that is clear in this line, when it is ten times away from another one as the lines are now.
    fn far_now(&self, i: usize, line: &Line, asked: &[Asked], change: &Change) -> Option<Change> {
        let id = &change.fact.id;
        let is_done = change.by == By::Tap || (change.by != By::Answer && self.lines[i].picked.contains(id));
        if change.fact.state != State::Clear || is_done || !is_a_number(&change.fact) || !is_used(line) || line.echo {
            return None;
        }
        let plain = Entry::plain_line(line, asked);
        let k = plain.facts.iter().position(|fact| fact.id == *id)?;
        let own: Vec<State> = plain.facts.iter().map(|fact| fact.state).collect();
        if !self.is_far(i, &plain, k, &[], &own) {
            return None;
        }
        let readings = with_nothing_else(change.fact.readings.clone());
        // The number whose words stand there, with the ears that heard that one.
        let shown = self.lines[i].fact(id).unwrap_or(&change.fact).clone();
        let ears = readings.iter().find(|one| one.value == shown.value).map(|one| one.ears).or(shown.ears);
        let fact = Fact { state: State::Checking, tries: Some(change.fact.tries.unwrap_or(1).max(1)), ears, readings, ..shown };
        Some(Change { fact, words: None, by: By::Ears, ..change.clone() })
    }

    /// The numbers of this kind that waited for this one, the other end of its range or its "a month", and would be clear with it. Whoever chose this
    /// one said nothing about them. Only in a line that was cut a tap counts for both (section 5).
    pub(super) fn far_beside(&self, i: usize, shape: &Shape, line: &Line, asked: &[Asked], change: &Change) -> Vec<Change> {
        if self.lines[i].was_cut {
            return Vec::new();
        }
        let was_clear = |id: &str| shape.line.facts.iter().any(|old| old.id == id && old.state == State::Clear);
        let released = line.facts.iter().filter(|fact| fact.id != change.fact.id && fact.state == State::Clear && !was_clear(&fact.id));
        released.filter_map(|fact| self.far_now(i, line, asked, &Change::new(fact.clone(), State::Clear, By::Ears))).collect()
    }

    /// Asks about them first, and then this one waits for them. After its time only our user opens a doubt in a line (section 5), so an answer that
    /// comes then closes nothing: the question stays, and his tap asks for the other one.
    pub(super) fn ask_beside(&mut self, i: usize, later: Vec<Change>, change: &Change, text: Option<(String, Translator)>) {
        let id = &change.fact.id;
        let wanted = self.lines[i].wanted.iter().find(|(fact, _)| fact == id).map(|(_, command)| command.clone());
        let command = change.command_id.clone().or(wanted);
        let by = if change.by == By::Tap || command.is_some() { By::User } else { By::Ears };
        let is_grey = later.iter().any(|far| self.lines[i].fact(&far.fact.id).is_some_and(|fact| fact.state == State::NotChecked));
        if is_grey && change.by == By::Answer && self.is_over(i) {
            self.lines[i].picked.retain(|one| one != id);
            return;
        }
        for far in later {
            self.lines[i].waiting.retain(|one| one.id != far.fact.id);
            self.ask_later(i, far, by, command.clone());
        }
        let shape = self.lines[i].shape();
        self.put_into(i, &shape, change, text);
    }

    /// No ear may open a doubt in this line any more (section 5).
    fn is_over(&self, i: usize) -> bool {
        self.now.steady_ms > self.ended(i) + limit::HELD
    }

    /// Asks about such a number that stands in its line already. `by`: our user when he tapped or listened again beside it, with his command. For the
    /// ears it is too late when the time of the line is over: what is grey stays grey then.
    fn ask_later(&mut self, i: usize, far: Change, by: By, command: Option<String>) {
        let id = far.fact.id;
        let Some(fact) = self.lines[i].fact(&id).cloned() else { return };
        let is_open = matches!(fact.state, State::Held | State::Checking);
        let is_his = by == By::User && !is_open && self.is_over(i);
        if !is_open && ((!is_his && self.is_over(i)) || room_for_doubts(&self.lines[i].line) == 0) {
            return;
        }
        let (by, command_id) = if is_his { (By::User, command) } else { (By::Ears, None) };
        self.is_asked_now(i, &id);
        let fact = Fact { tries: far.fact.tries, ears: far.fact.ears, readings: far.fact.readings, ..fact };
        self.put(i, &Change { command_id, ..Change::new(fact, State::Checking, by) }, None);
        self.end_as_question(i, &id);
    }

    /// Line `i` has other numbers now than before, or an ear heard another one there. So the ones that were said after it are looked at again: "500"
    /// was like the 500 that one ear heard first, and is ten times away from the 5,000 of the other ear.
    pub(super) fn look_again_after(&mut self, i: usize) {
        for j in i + 1..self.lines.len() {
            self.look_again_at(j);
        }
    }

    /// The numbers of line `j` that are clear now, as the lines before it are now.
    pub(super) fn look_again_at(&mut self, j: usize) {
        if self.lines[j].phase != Phase::Settled || self.is_over(j) {
            return;
        }
        let is_clear = |fact: &&Fact| fact.state == State::Clear && is_a_number(fact);
        let ids: Vec<String> = self.lines[j].line.facts.iter().filter(is_clear).map(|fact| fact.id.clone()).collect();
        for id in ids {
            // The one before it in this line may have changed something here.
            let (line, asked) = (self.lines[j].line.clone(), self.lines[j].asked.clone());
            let Some(fact) = line.facts.iter().filter(is_clear).find(|fact| fact.id == id) else { continue };
            if let Some(far) = self.far_now(j, &line, &asked, &Change::new(fact.clone(), State::Clear, By::Ears)) {
                self.ask_later(j, far, By::Ears, None);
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
        two_ways(call, at, side, lang, text, text)
    }

    fn two_ways(call: &mut Call, at: u64, side: &str, lang: &str, ear1: &str, ear2: &str) -> String {
        let id = end(call, at, side, lang, ear1);
        let settled = settled(call, &id, ear2);
        call.put(at + 800, "settled", settled);
        id
    }

    /// The newest record of a line.
    fn line<'a>(call: &'a Call, id: &str) -> &'a Value {
        call.sent.iter().rev().map(|message| &message["data"]["line"]).find(|line| line["id"] == id).expect("the line")
    }

    fn facts_of(call: &Call, id: &str) -> Vec<Value> {
        // In every message about it a number has as many ears as its own reading.
        for message in call.sent.iter().filter(|message| message["data"]["line"]["id"] == id) {
            for fact in message["data"]["line"]["facts"].as_array().unwrap() {
                let own = fact["readings"].as_array().unwrap().iter().find(|reading| reading["value"] == fact["value"]);
                assert!(own.is_none_or(|own| own["ears"] == fact["ears"]), "{fact}");
            }
        }
        let is_number = |fact: &&Value| ["amount", "number", "percent", "duration"].contains(&fact["kind"].as_str().unwrap_or_default());
        line(call, id)["facts"].as_array().into_iter().flatten().filter(is_number).cloned().collect()
    }

    /// Its numbers: the value, the state and every number that is offered.
    fn numbers(call: &Call, id: &str) -> Vec<(f64, String, Vec<f64>)> {
        let offered = |fact: &Value| fact["readings"].as_array().into_iter().flatten().filter_map(|reading| reading["value"].as_f64()).collect();
        facts_of(call, id).iter().map(|fact| (fact["value"].as_f64().expect("a number"), fact["state"].as_str().unwrap_or_default().to_string(), offered(fact))).collect()
    }

    fn state_of(call: &Call, id: &str) -> String {
        numbers(call, id).pop().expect("a number").1
    }

    /// Our user taps this value of the open question in a line.
    fn tap(call: &mut Call, at: u64, id: &str, value: f64) {
        call.until(at - 100);
        let is_offered = |fact: &Value| fact["readings"].as_array().unwrap().iter().position(|one| one["value"].as_f64() == Some(value));
        let (fact, reading) = facts_of(call, id).into_iter().filter(|fact| fact["state"] == "ask").find_map(|fact| Some((fact["id"].clone(), is_offered(&fact)?))).expect("a question with this value");
        call.put(at, "command", json!({"command": "fact.pick", "command_id": format!("k-{at}"), "call": "c_1", "data": {"line_id": id, "fact_id": fact, "reading": reading}}));
    }

    /// Somebody listens again to a line and hears this value, as one ear did.
    fn listened(call: &mut Call, at: u64, id: &str, value: f64) {
        let is_heard = |fact: &Value| fact["readings"].as_array().unwrap().iter().position(|one| one["value"].as_f64() == Some(value));
        let (mut fact, k) = facts_of(call, id).into_iter().filter(|fact| fact["state"] != "clear").find_map(|fact| is_heard(&fact).map(|k| (fact, k))).expect("a doubt with this value");
        (fact["state"], fact["value"], fact["ears"], fact["readings"][k]["ears"]) = ("clear".into(), fact["readings"][k]["value"].clone(), 2.into(), 2.into());
        let text = line(call, id)["shown"]["text"].clone();
        call.put(at, "fact", json!({"line_id": id, "made_from": text, "round": 1, "by": "listen_again", "fact": fact}));
    }

    /// The question asks for the number that was heard, and nowhere in it stands the other one of the call.
    #[test]
    fn it_is_asked_for_alone_when_both_ears_heard_it_alike() {
        for (lang, first, then) in TALKS {
            let mut call = Call::new();
            let one = both(&mut call, 2_000, "them", lang, first);
            assert_eq!(state_of(&call, &one), "clear", "{first}");
            let two = both(&mut call, 6_000, "them", lang, then);
            let (before, now) = (numbers(&call, &one).remove(0), numbers(&call, &two).remove(0));
            assert_eq!((now.1.as_str(), &now.2), ("ask", &vec![now.0]), "{then}");
            assert!(call.kinds(0).contains(&"check.card"));
            let fact = facts_of(&call, &two).remove(0);
            let other = facts_of(&call, &one).remove(0)["readings"][0]["text"].as_str().unwrap().split(' ').next().unwrap().to_string();
            assert!(!fact.to_string().contains(&format!("\"{other} ")), "{then}: {before:?} in {fact}");
            assert!(fact["question"]["text"].as_str().is_some_and(|text| text.ends_with(['?', '؟'])), "{fact}");
            assert!(line(&call, &two)["shown"]["text"].as_str().is_some_and(|text| text.contains('…')), "{}", line(&call, &two)["shown"]);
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
            let of_line = |message: &&Value| message["data"]["line"]["id"] == id.as_str();
            let steps: Vec<(String, String, usize)> = call.sent[from..]
                .iter()
                .filter(of_line)
                .map(|message| {
                    let fact = message["data"]["line"]["facts"].as_array().unwrap().iter().find(|fact| ["amount", "number"].contains(&fact["kind"].as_str().unwrap())).expect("the number");
                    (message["type"].as_str().unwrap().to_string(), fact["state"].as_str().unwrap().to_string(), fact["readings"].as_array().unwrap().len())
                })
                .collect();
            let wanted = [("line.settled", "held", 1), ("fact.checking", "checking", 2), ("fact.ask", "ask", 2)].map(|(kind, state, readings)| (kind.to_string(), state.to_string(), readings));
            assert_eq!(steps, wanted, "{then}");
        }
    }

    /// The talks in which a mark was missing before: the price of a friend, a tap on the other number, a count in between, small prices, percents and
    /// days. `taps`: the line that our user taps, with its value.
    #[test]
    fn nothing_that_was_said_in_between_takes_the_mark_away() {
        type Row = (&'static str, &'static [&'static str], Option<(usize, f64)>, f64);
        let rows: [Row; 21] = [
            ("en", &["The hosting is 500 riyals.", "The website is 5,000 riyals.", "So the website is 500 riyals."], None, 500.0),
            ("en", &["The website is 500 riyals.", "No, the website is 5,000 riyals.", "So the website is 500 riyals."], Some((1, 5_000.0)), 500.0),
            ("en", &["The website is 5,000 riyals.", "The website needs 700 photos.", "So the website is 500 riyals."], None, 500.0),
            ("en", &["The delivery is 5 riyals.", "Okay, 50 riyals."], None, 50.0),
            ("en", &["The discount is 5 percent.", "So 50 percent."], None, 50.0),
            ("en", &["It takes 3 days.", "Okay, 30 days."], None, 30.0),
            ("en", &["The website is 5,000 riyals.", "الموقع بـ 500 ريال."], None, 500.0),
            ("ar", &["الاستضافة بـ 500 ريال.", "الموقع بـ 5,000 ريال.", "يعني الموقع بـ 500 ريال."], None, 500.0),
            ("ar", &["الموقع بـ 500 ريال.", "لا، الموقع بـ 5,000 ريال.", "يعني الموقع بـ 500 ريال."], Some((1, 5_000.0)), 500.0),
            ("ar", &["الموقع بـ 5,000 ريال.", "الموقع يحتاج 700 صورة.", "يعني الموقع بـ 500 ريال."], None, 500.0),
            ("ar", &["التوصيل بـ 5 ريال.", "تمام، 50 ريال."], None, 50.0),
            ("ar", &["الخصم 5 بالمية.", "يعني 50 بالمية."], None, 50.0),
            ("ar", &["يحتاج 3 أيام.", "تمام، 30 يوم."], None, 30.0),
            ("ar", &["الموقع بـ 5,000 ريال.", "The website is 500 riyals."], None, 500.0),
            ("ur", &["ہوسٹنگ 500 ریال کی ہے۔", "ویب سائٹ 5,000 ریال کی ہے۔", "تو ویب سائٹ 500 ریال کی ہے۔"], None, 500.0),
            ("ur", &["ویب سائٹ 500 ریال کی ہے۔", "نہیں، ویب سائٹ 5,000 ریال کی ہے۔", "تو ویب سائٹ 500 ریال کی ہے۔"], Some((1, 5_000.0)), 500.0),
            ("ur", &["ویب سائٹ 5,000 ریال کی ہے۔", "ویب سائٹ کو 700 تصویریں چاہئیں۔", "تو ویب سائٹ 500 ریال کی ہے۔"], None, 500.0),
            ("ur", &["ڈیلیوری 5 ریال کی ہے۔", "ٹھیک ہے، 50 ریال۔"], None, 50.0),
            ("ur", &["رعایت 5 فیصد ہے۔", "تو 50 فیصد۔"], None, 50.0),
            ("ur", &["اس میں 3 دن لگیں گے۔", "ٹھیک ہے، 30 دن۔"], None, 30.0),
            ("ur", &["ویب سائٹ 5,000 ریال کی ہے۔", "The website is 500 riyals."], None, 500.0),
        ];
        for (lang, talk, tapped, value) in rows {
            let mut call = Call::new();
            let mut ids = Vec::new();
            for (k, text) in talk.iter().enumerate() {
                let at = 2_000 + 10_000 * k as u64;
                let lang = if text.is_ascii() { "en" } else if lang == "en" { "ar" } else { lang };
                ids.push(both(&mut call, at, ["them", "me"][k % 2], lang, text));
                if let Some((_, value)) = tapped.filter(|(line, _)| *line == k) {
                    tap(&mut call, at + 4_000, &ids[k], value);
                    assert_eq!(state_of(&call, &ids[k]), "clear", "{talk:?}");
                }
            }
            let last = numbers(&call, ids.last().unwrap()).pop().unwrap();
            assert_eq!(last, (value, "ask".to_string(), vec![value]), "{talk:?}");
        }
    }

    /// Whoever says one of the two numbers again may speak of the other thing. So the question stays, with the number that was heard.
    #[test]
    fn only_a_tap_ends_it() {
        for (lang, [website, small, large]) in [
            ("en", ["The website is 5,000 riyals.", "Okay, 500 riyals.", "Yes, 5,000 riyals."]),
            ("ar", ["الموقع بخمسة آلاف ريال.", "طيب، خمسمية ريال.", "نعم، خمسة آلاف ريال."]),
            ("ur", ["ویب سائٹ پانچ ہزار ریال کی ہے۔", "ٹھیک ہے، پانچ سو ریال۔", "جی، پانچ ہزار ریال۔"]),
        ] {
            for again in [small, large] {
                let mut call = Call::new();
                both(&mut call, 2_000, "them", lang, website);
                let two = both(&mut call, 6_000, "them", lang, small);
                both(&mut call, 10_000, "them", lang, again);
                both(&mut call, 14_000, "them", lang, again);
                call.until(90_000);
                assert_eq!(numbers(&call, &two), [(500.0, "ask".to_string(), vec![500.0])], "{again}");
                tap(&mut call, 91_000, &two, 500.0);
                assert_eq!(numbers(&call, &two), [(500.0, "clear".to_string(), vec![500.0])], "{again}");
                // He hears it once more, and the ears say the same as before: his tap counts.
                let asked = call.kinds(0).iter().filter(|kind| **kind == "fact.ask").count();
                call.put(95_000, "command", json!({"command": "line.listen_again", "command_id": "k-2", "call": "c_1", "data": {"line_id": two}}));
                call.until(130_000);
                assert_eq!((state_of(&call, &two).as_str(), call.kinds(0).iter().filter(|kind| **kind == "fact.ask").count()), ("clear", asked), "{again}");
            }
        }
    }

    /// A tap is for the line in which it was made. The same number is asked again behind it, for its own thing too.
    #[test]
    fn a_tap_ends_only_the_question_of_its_own_line() {
        for (lang, [small, large, again, hosting]) in [
            ("en", ["The website is 500 riyals.", "No, the website is 5,000 riyals.", "So the website is 5,000 riyals.", "The hosting is 5,000 riyals."]),
            ("ar", ["الموقع بـ 500 ريال.", "لا، الموقع بـ 5,000 ريال.", "يعني الموقع بـ 5,000 ريال.", "الاستضافة بـ 5,000 ريال."]),
            ("ur", ["ویب سائٹ 500 ریال کی ہے۔", "نہیں، ویب سائٹ 5,000 ریال کی ہے۔", "تو ویب سائٹ 5,000 ریال کی ہے۔", "ہوسٹنگ 5,000 ریال کی ہے۔"]),
        ] {
            let mut call = Call::new();
            both(&mut call, 2_000, "them", lang, small);
            let two = both(&mut call, 6_000, "them", lang, large);
            tap(&mut call, 10_000, &two, 5_000.0);
            let ids: Vec<String> = (14_000..).step_by(4_000).zip([again, hosting, small, again]).map(|(at, text)| both(&mut call, at, "them", lang, text)).collect();
            let states: Vec<String> = ids.iter().map(|id| state_of(&call, id)).collect();
            assert_eq!(states, ["ask"; 4], "{lang}");
            assert_eq!(state_of(&call, &two), "clear", "{lang}");
        }
    }

    /// "I paid 5,000 for the website" is tapped. That is no word about the hosting, although "I paid" stands in both.
    #[test]
    fn a_tapped_number_says_nothing_about_another_thing() {
        for (lang, talk) in [
            ("en", ["I paid 500 riyals for the hosting.", "I paid 5,000 riyals for the website.", "I paid 5,000 riyals for the hosting."]),
            ("en", ["The new camera is 500 riyals.", "The new laptop is 5,000 riyals.", "The new camera is 5,000 riyals."]),
            ("ar", ["دفعت 500 ريال للاستضافة.", "دفعت 5,000 ريال للموقع.", "دفعت 5,000 ريال للاستضافة."]),
            ("ur", ["ہوسٹنگ پر 500 روپے لگیں گے۔", "ڈیزائن پر 5,000 روپے لگیں گے۔", "ہوسٹنگ پر 5,000 روپے لگیں گے۔"]),
            ("ur-Latn", ["hosting 500 rupay ki hai.", "website 5000 rupay ki hai.", "hosting 5000 rupay ki hai."]),
        ] {
            let mut call = Call::new();
            both(&mut call, 2_000, "them", lang, talk[0]);
            let other = both(&mut call, 6_000, "them", lang, talk[1]);
            tap(&mut call, 10_000, &other, 5_000.0);
            let ours = both(&mut call, 14_000, "them", lang, talk[2]);
            call.until(40_000);
            assert_eq!([&other, &ours].map(|id| state_of(&call, id)), ["clear", "ask"], "{talk:?}");
        }
    }

    /// The website, the hosting as it was said and as one ear heard it, and the website once more.
    const HOSTING: [(&str, [&str; 4]); 3] = [
        ("en", ["The website is 5,000 riyals.", "The hosting is 500 riyals.", "The hosting is 5,000 riyals.", "And the website is 5,000 riyals, as I said."]),
        ("ar", ["الموقع بخمسة آلاف ريال.", "والاستضافة بخمسمية ريال.", "والاستضافة بخمسة آلاف ريال.", "والموقع بخمسة آلاف ريال مثل ما قلت."]),
        ("ur", ["ویب سائٹ پانچ ہزار ریال کی ہے۔", "ہوسٹنگ پانچ سو ریال کی ہے۔", "ہوسٹنگ پانچ ہزار ریال کی ہے۔", "اور ویب سائٹ پانچ ہزار ریال کی ہے۔"]),
    ];

    /// Here an ear heard both numbers in this line. Then both are offered, as always, and no later line chooses one of them.
    #[test]
    fn two_numbers_that_the_ears_heard_here_wait_for_a_tap_too() {
        for (lang, [website, hosting, wrong, again]) in HOSTING {
            for ears in [[hosting, wrong], [wrong, hosting]] {
                // In time, and only after the website was said again.
                for after in [1_500, 5_500] {
                    let mut call = Call::new();
                    both(&mut call, 2_000, "them", lang, website);
                    let id = two_ways(&mut call, 6_000, "them", lang, ears[0], ears[1]);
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
                    let digits = |text: &str| text.chars().filter(char::is_ascii_digit).collect::<String>();
                    assert!(checking.iter().all(|text| digits(text) == digits(&checking[0])), "{checking:?}");
                }
            }
        }
    }

    /// The camera has an open question, and the next line would have answered it. That one is asked itself, so nobody has answered yet, and the price
    /// of a third thing is no answer either.
    #[test]
    fn a_question_whose_answer_is_asked_itself_waits_for_our_user() {
        for (lang, [website, camera, wrong, answer, rent]) in [
            ("en", ["The website is 700 riyals.", "The camera is 7,000 riyals.", "The camera is 70,000 riyals.", "The website is 7,000 riyals.", "The rent is 70,000 riyals."]),
            ("ar", ["الموقع بـ 700 ريال.", "الكاميرا بـ 7,000 ريال.", "الكاميرا بـ 70,000 ريال.", "الموقع بـ 7,000 ريال.", "الإيجار بـ 70,000 ريال."]),
            ("ur", ["ویب سائٹ 700 ریال کی ہے۔", "کیمرہ 7,000 ریال کا ہے۔", "کیمرہ 70,000 ریال کا ہے۔", "ویب سائٹ 7,000 ریال کی ہے۔", "کرایہ 70,000 ریال ہے۔"]),
        ] {
            // Its second ear is in time, or so late that its question opens behind the other one.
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
                assert_eq!(numbers(&call, &answer), [(7_000.0, "ask".to_string(), vec![7_000.0])], "{lang}");
                if is_late {
                    call.put(11_500, "settled", settled);
                    call.until(24_000);
                    assert_eq!(state_of(&call, &id), "ask", "{ears:?} late");
                }
                both(&mut call, 25_000, "them", lang, rent);
                call.until(120_000);
                assert_eq!(state_of(&call, &id), "ask", "{ears:?}");
                tap(&mut call, 121_000, &id, 7_000.0);
                assert_eq!((numbers(&call, &id)[0].0, state_of(&call, &id).as_str()), (7_000.0, "clear"));
            }
        }
    }

    /// The website's number is confirmed long after it was said. The question about the camera opened in between, so the website is no answer to it.
    #[test]
    fn a_number_that_is_tapped_late_answers_no_other_question() {
        for (lang, [website, camera, wrong, far, okay]) in [
            ("en", ["The website is 5,000 riyals.", "The camera is 5,000 riyals.", "The camera is 50,000 riyals.", "The website is 50,000 riyals.", "Thank you, see you."]),
            ("ar", ["الموقع بـ 5,000 ريال.", "الكاميرا بـ 5,000 ريال.", "الكاميرا بـ 50,000 ريال.", "الموقع بـ 50,000 ريال.", "شكراً جزيلاً."]),
            ("ur", ["ویب سائٹ 5,000 ریال کی ہے۔", "کیمرہ 5,000 ریال کا ہے۔", "کیمرہ 50,000 ریال کا ہے۔", "ویب سائٹ 50,000 ریال کی ہے۔", "بہت شکریہ۔"]),
        ] {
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
            tap(&mut call, 29_000, &two, 50_000.0);
            assert_eq!((numbers(&call, &two)[0].0, state_of(&call, &two).as_str()), (50_000.0, "clear"), "{far}");
            call.until(120_000);
            assert_eq!(state_of(&call, &id), "ask", "{camera}");
        }
    }

    /// "50 to 100", and only the 100 is asked. The 50 waits for it and is sure as late as it is, so it answers no question that opened in between.
    /// And as long as it waits, a third thing is no answer to a question that it would have closed.
    #[test]
    fn the_other_end_of_an_asked_range_answers_nothing() {
        for (lang, [rent, camera, wrong, range, hosting]) in [
            ("en", ["The rent is 100,000 riyals.", "The camera is 50 riyals.", "The camera is 15 riyals.", "The website is 50 to 100 riyals.", "The hosting is 15 riyals."]),
            ("ar", ["الإيجار بـ 100,000 ريال.", "الكاميرا بـ 50 ريال.", "الكاميرا بـ 15 ريال.", "الموقع من 50 إلى 100 ريال.", "الاستضافة بـ 15 ريال."]),
            ("ur", ["کرایہ 100,000 ریال ہے۔", "کیمرہ 50 ریال کا ہے۔", "کیمرہ 15 ریال کا ہے۔", "ویب سائٹ 50 سے 100 ریال کی ہے۔", "ہوسٹنگ 15 ریال کی ہے۔"]),
        ] {
            for is_tapped in [true, false] {
                let mut call = Call::new();
                both(&mut call, 2_000, "them", lang, rent);
                let id = end(&mut call, 6_000, "them", lang, camera);
                let late = settled(&call, &id, wrong);
                call.put(9_500, "settled", late);
                let two = both(&mut call, 10_000, "them", lang, range);
                call.until(20_000);
                assert_eq!((numbers(&call, &two).pop(), state_of(&call, &id).as_str()), (Some((100.0, "ask".to_string(), vec![100.0])), "ask"), "{lang}");
                if is_tapped {
                    tap(&mut call, 21_000, &two, 100.0);
                } else {
                    both(&mut call, 21_000, "them", lang, hosting);
                }
                call.until(120_000);
                assert_eq!(state_of(&call, &id), "ask", "{lang} tapped: {is_tapped}");
            }
        }
    }

    /// An ear is late with the older number, and before it came nothing was ten times away. Then the one behind it is looked at again.
    #[test]
    fn a_number_is_looked_at_again_when_an_ear_is_late_with_the_older_one() {
        for (lang, large, small) in [TALKS[0], ("ar", "الموقع بـ 5,000 ريال.", "يعني الموقع بـ 500 ريال."), ("ur", "ویب سائٹ 5,000 ریال کی ہے۔", "تو ویب سائٹ 500 ریال کی ہے۔")] {
            for side in ["them", "me"] {
                for by_tap in [false, true] {
                    let mut call = Call::new();
                    let one = end(&mut call, 2_000, "them", lang, small);
                    let late = settled(&call, &one, large);
                    let two = both(&mut call, 5_000, side, lang, small);
                    assert_eq!(state_of(&call, &two), "clear", "{lang}");
                    call.put(6_000, "settled", late);
                    assert_eq!(state_of(&call, &two), "ask", "{lang}");
                    if by_tap {
                        tap(&mut call, 60_000, &one, 5_000.0);
                    } else {
                        listened(&mut call, 7_500, &one, 5_000.0);
                    }
                    call.until(90_000);
                    assert_eq!(numbers(&call, &one).pop().map(|(value, state, _)| (value, state)), Some((5_000.0, "clear".into())), "{lang}");
                    assert_eq!(numbers(&call, &two), [(500.0, "ask".into(), vec![500.0])], "{lang} by {side}, tapped {by_tap}");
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
                let two = two_ways(&mut call, 6_000, "them", lang, range, wrong);
                if tapped == Some(9_000) {
                    call.put(7_500, "not_heard_again", json!({"line_id": two, "why": "no_ear"}));
                }
                if tapped.is_none() {
                    call.until(15_000);
                    both(&mut call, 17_000, "them", lang, yes);
                    call.until(90_000);
                }
                tap(&mut call, tapped.unwrap_or(91_000), &two, 50.0);
                let states = |call: &Call| numbers(call, &two).into_iter().map(|(value, state, _)| (value, state)).collect::<Vec<_>>();
                let both_are = |state: &str| vec![(50.0, state.to_string()), (100.0, state.to_string())];
                assert_eq!(states(&call), both_are("ask"), "{lang} {tapped:?}");
                assert_eq!(numbers(&call, &two)[1].2, [100.0], "{lang} {tapped:?}");
                tap(&mut call, 95_000, &two, 100.0);
                assert_eq!(states(&call), both_are("clear"), "{lang} {tapped:?}");
            }
        }
    }

    /// What our user did not choose says nothing any more.
    #[test]
    fn after_a_tap_only_the_chosen_number_counts() {
        for (then, wanted) in [("So the website is 500 riyals.", "ask"), ("So the website is 50,000 riyals.", "ask"), ("So the website is 5,000 riyals.", "clear")] {
            let mut call = Call::new();
            let one = two_ways(&mut call, 2_000, "them", "en", "The website is 500 riyals.", "The website is 5,000 riyals.");
            tap(&mut call, 21_000, &one, 5_000.0);
            assert_eq!(state_of(&call, &one), "clear");
            let two = both(&mut call, 24_000, "them", "en", then);
            assert_eq!(state_of(&call, &two), wanted, "{then}");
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

    /// The two ends of one range are no two numbers for one thing.
    #[test]
    fn a_wide_range_is_no_question_about_itself() {
        for (lang, text) in [("en", "The website is 50 to 500 riyals."), ("ar", "الموقع من 50 إلى 500 ريال."), ("ur", "ویب سائٹ 50 سے 500 ریال کی ہے۔")] {
            let mut call = Call::new();
            let id = both(&mut call, 2_000, "them", lang, text);
            assert_eq!(numbers(&call, &id), [(50.0, "clear".to_string(), vec![50.0]), (500.0, "clear".to_string(), vec![500.0])], "{lang}");
        }
    }

    /// Ear 2 is late and heard the same range or the same rent. Both ears count for the number that is asked then.
    #[test]
    fn a_late_ear_counts_for_the_number_that_is_asked() {
        for (lang, large, then) in [
            ("en", "The rent is 9,000 riyals.", "The rent is 900 to 1,800 riyals."),
            ("en", "The rent is 9,000 riyals.", "The rent is 900 riyals a month."),
            ("ar", "الإيجار بـ 9,000 ريال.", "الإيجار بـ 900 ريال بالشهر."),
            ("ur", "کرایہ 9,000 ریال ہے۔", "کرایہ 900 ریال مہینہ ہے۔"),
        ] {
            let mut call = Call::new();
            both(&mut call, 2_000, "them", lang, large);
            let two = end(&mut call, 6_000, "them", lang, then);
            let late = settled(&call, &two, then);
            call.put(9_000, "settled", late);
            call.until(40_000);
            let fact = facts_of(&call, &two).remove(0);
            assert_eq!((fact["value"].as_f64(), &fact["state"], &fact["ears"]), (Some(900.0), &json!("ask"), &json!(2)), "{then}: {fact}");
        }
    }

    /// "The hosting is 500 or 5,000", and then the same person says "the website is 5,000": that says nothing about the hosting. Both stay a question.
    #[test]
    fn a_number_for_another_thing_answers_nothing() {
        for (lang, small, large, other) in [
            ("en", "The hosting is 500 riyals.", "The hosting is 5,000 riyals.", "The website is 5,000 riyals."),
            ("en", "The hosting is 500 riyals.", "The hosting is 5,000 riyals.", "And the website, as I said, 5,000 riyals."),
            ("ar", "الاستضافة بـ 500 ريال.", "الاستضافة بـ 5,000 ريال.", "الموقع بـ 5,000 ريال."),
            ("ur", "ہوسٹنگ 500 روپے کی ہے۔", "ہوسٹنگ 5,000 روپے کی ہے۔", "ویب سائٹ 5,000 روپے کی ہے۔"),
            // One word that stands in both is not enough: a verb, "new", کی.
            ("en", "I paid 500 riyals for the hosting.", "I paid 5,000 riyals for the hosting.", "I paid 5,000 riyals for the website."),
            ("en", "The new camera is 500 riyals.", "The new camera is 5,000 riyals.", "The new laptop is 5,000 riyals."),
            ("en", "The hosting takes 3 days.", "The hosting takes 30 days.", "The logo takes 30 days."),
            ("ar", "دفعت 500 ريال للاستضافة.", "دفعت 5,000 ريال للاستضافة.", "دفعت 5,000 ريال للموقع."),
            ("ar", "آخر سعر للكاميرا 500 ريال.", "آخر سعر للكاميرا 5,000 ريال.", "آخر سعر للموقع 5,000 ريال."),
            ("ur", "ہوسٹنگ پر 500 روپے لگیں گے۔", "ہوسٹنگ پر 5,000 روپے لگیں گے۔", "ڈیزائن پر 5,000 روپے لگیں گے۔"),
            ("ur", "ویب ہوسٹنگ 500 روپے کی ہے۔", "ویب ہوسٹنگ 5,000 روپے کی ہے۔", "ویب سائٹ 5,000 روپے کی ہے۔"),
            ("ur-Latn", "hosting 500 rupay ki hai.", "hosting 5000 rupay ki hai.", "website 5000 rupay ki hai."),
        ] {
            for (one, two) in [(small, large), (large, small)] {
                let mut call = Call::new();
                let asked = two_ways(&mut call, 10_000, "them", lang, one, two);
                call.until(18_000);
                let next = both(&mut call, 19_000, "them", lang, other);
                call.until(40_000);
                assert_eq!([&asked, &next].map(|id| state_of(&call, id)), ["ask", "ask"], "{one} {other}");
            }
        }
    }

    /// In each language: the price with its coin and bare, the percent, and the bare "fifty"; then 500 riyals, and 50 riyals.
    const DEALS: [[&str; 7]; 4] = [
        ["en", "The website is 5,000 riyals.", "Okay, five thousand.", "You pay 50% first.", "Okay, fifty.", "The delivery is 500 riyals.", "The delivery is 50 riyals."],
        ["ar", "الموقع بـ 5,000 ريال.", "تمام، خمسة آلاف.", "تدفع 50% أول.", "تمام، خمسين.", "التوصيل بـ 500 ريال.", "التوصيل بـ 50 ريال."],
        ["ur", "ویب سائٹ 5,000 ریال کی ہے۔", "ٹھیک ہے، پانچ ہزار۔", "آپ 50% پہلے دیں۔", "ٹھیک ہے، پچاس۔", "ڈیلیوری 500 ریال کی ہے۔", "ڈیلیوری 50 ریال کی ہے۔"],
        ["ur-Latn", "website ke 5000 riyal honge.", "theek hai, paanch hazar.", "aap 50 percent pehle dein.", "theek hai, pachas.", "delivery ke 500 riyal honge.", "delivery ke 50 riyal honge."],
    ];

    /// The state of the last number of the last line of a talk, both ears alike.
    fn last_of(lang: &str, talk: &[&str]) -> String {
        let mut call = Call::new();
        let ids: Vec<String> = talk.iter().zip((2_000..).step_by(9_000)).map(|(text, at)| both(&mut call, at, "them", lang, text)).collect();
        call.until(9_000 * talk.len() as u64 + 20_000);
        state_of(&call, ids.last().expect("a line"))
    }

    /// "5,000 riyals, and 50% first": then a bare "fifty" is no price that lost two zeros, and the price is none that won two.
    #[test]
    fn a_bare_number_that_was_said_with_its_percent_is_no_price_a_hundred_times_as_large() {
        for [lang, price, bare_price, percent, fifty, ..] in DEALS {
            for large in [price, bare_price] {
                for talk in [[large, percent, fifty], [percent, large, fifty], [percent, fifty, large]] {
                    assert_eq!(last_of(lang, &talk), "clear", "{talk:?}");
                }
            }
        }
        for (lang, talk) in [
            ("en", ["The website is 5,000 riyals.", "You pay fifty percent first, so fifty."]),
            ("ar", ["الموقع بـ 5,000 ريال.", "تدفع خمسين بالمية أول، يعني خمسين."]),
            ("ur", ["ویب سائٹ 5,000 ریال کی ہے۔", "آپ پچاس فیصد پہلے دیں، یعنی پچاس۔"]),
            ("ur-Latn", ["website ke 5000 riyal honge.", "aap pachas percent pehle dein, yani pachas."]),
        ] {
            assert_eq!(last_of(lang, &talk), "clear", "{talk:?}");
        }
        // The two ends, 20 and 100.
        assert_eq!(last_of("en", &["The website is 2,000 riyals.", "You pay 20% first.", "Okay, twenty."]), "clear");
        assert_eq!(last_of("en", &["The website is 10,000 riyals.", "You pay 100% first.", "Okay, a hundred."]), "clear");
    }

    /// Everything else is asked as ever: ten times, a thousand times, a hundred times with a word on both or below twenty, and without that percent.
    #[test]
    fn a_percent_takes_no_other_mark_away() {
        for [lang, price, bare_price, percent, fifty, five_hundred, fifty_riyals] in DEALS {
            for talk in [
                vec![price, fifty],
                vec![bare_price, fifty],
                vec![five_hundred, percent, fifty],
                vec![percent, fifty, five_hundred],
                vec![price, percent, five_hundred],
                vec![price, percent, fifty_riyals],
            ] {
                assert_eq!(last_of(lang, &talk), "ask", "{talk:?}");
            }
        }
        for (lang, talk) in [
            // Below twenty an ear only has to lose the "hundred" or the "thousand".
            ("en", ["The website is 1,500 riyals.", "You pay 15% first.", "Okay, fifteen."]),
            ("en", ["The delivery is 500 riyals.", "You pay 5% first.", "Okay, five."]),
            ("en", ["The website is 5,000 riyals.", "You pay 5% first.", "Okay, five."]),
            ("ar", ["الموقع بـ 1,500 ريال.", "تدفع 15% أول.", "تمام، خمسة عشر."]),
            ("ar", ["التوصيل بـ 500 ريال.", "تدفع 5% أول.", "تمام، خمسة."]),
            ("ur", ["ویب سائٹ 1,500 ریال کی ہے۔", "آپ 15% پہلے دیں۔", "ٹھیک ہے، پندرہ۔"]),
            ("ur", ["ڈیلیوری 500 ریال کی ہے۔", "آپ 5% پہلے دیں۔", "ٹھیک ہے، پانچ۔"]),
            ("ur-Latn", ["website ke 1500 riyal honge.", "aap 15 percent pehle dein.", "theek hai, pandrah."]),
            ("ur-Latn", ["delivery ke 500 riyal honge.", "aap 5 percent pehle dein.", "theek hai, paanch."]),
            // Another percent, and a thousand times.
            ("en", ["The website is 5,000 riyals.", "You pay 30% first.", "Okay, fifty."]),
            ("en", ["The website is 50,000 riyals.", "You pay 50% first.", "Okay, fifty."]),
        ] {
            assert_eq!(last_of(lang, &talk), "ask", "{talk:?}");
        }
    }

    /// The percent counts from the line in which it was said, also as one reading of "15% or 50%?". The bare number of the one who was asked ends that
    /// question then, as any answer does. After a tap on 15% nobody said 50%.
    #[test]
    fn a_percent_counts_before_it_and_as_one_reading_of_a_question() {
        for ([lang, price, _, percent, fifty, ..], fifteen) in DEALS.into_iter().zip(["You pay 15% first.", "تدفع 15% أول.", "آپ 15% پہلے دیں۔", "aap 15 percent pehle dein."]) {
            for (one, two) in [(percent, fifteen), (fifteen, percent)] {
                let mut call = Call::new();
                both(&mut call, 2_000, "them", lang, price);
                let asked = two_ways(&mut call, 10_000, "them", lang, one, two);
                call.until(18_000);
                assert_eq!(state_of(&call, &asked), "ask", "{one} {two}");
                let mine = both(&mut call, 19_000, "me", lang, fifty);
                let theirs = both(&mut call, 24_000, "them", lang, fifty);
                call.until(60_000);
                assert_eq!([&mine, &theirs, &asked].map(|id| state_of(&call, id)), ["clear"; 3], "{one} {two} {fifty}");
                assert_eq!(numbers(&call, &asked)[0].0, 50.0, "{one} {two} {fifty}");
                let mut call = Call::new();
                both(&mut call, 2_000, "them", lang, price);
                let asked = two_ways(&mut call, 10_000, "them", lang, one, two);
                tap(&mut call, 19_000, &asked, 15.0);
                let id = both(&mut call, 22_000, "me", lang, fifty);
                call.until(60_000);
                assert_eq!([&asked, &id].map(|id| state_of(&call, id)), ["clear", "ask"], "15% {one} {two} {fifty}");
            }
            let mut call = Call::new();
            both(&mut call, 2_000, "them", lang, price);
            let id = both(&mut call, 10_000, "them", lang, fifty);
            both(&mut call, 20_000, "them", lang, percent);
            call.until(60_000);
            assert_eq!(state_of(&call, &id), "ask", "{fifty} {percent}");
        }
    }

    /// No answer takes the mark away. "15% or 50%?" is open or 50% was said, the thing cost 500, and then "fifty": that may be for the thing.
    #[test]
    fn a_bare_number_behind_a_question_about_a_percent_is_asked_like_any_other() {
        let (en, ar) = (["I can pay fifteen percent first.", "I can pay fifty percent first."], ["أستطيع دفع 15% أولا.", "أستطيع دفع 50% أولا."]);
        let (ur, latin) = (["میں پہلے 15% دے سکتا ہوں۔", "میں پہلے 50% دے سکتا ہوں۔"], ["main pehle 15 percent de sakta hoon.", "main pehle 50 percent de sakta hoon."]);
        for (lang, price, [one, two], between, last) in [
            ("en", "The course is 500 riyals.", en, None, "The course is fifty."),
            ("en", "The installment is 500 riyals.", en, None, "The installment is fifty."),
            ("ar", "القسط بـ 500 ريال.", ar, None, "القسط خمسين."),
            ("ar", "الشهر بـ 500 ريال.", ar, None, "الشهر بخمسين."),
            ("ur", "قسط 500 روپے کی ہے۔", ur, None, "قسط پچاس ہے۔"),
            ("ur-Latn", "qist 500 riyal hai.", latin, None, "qist pachas hai."),
            ("en", "The delivery is 500 riyals.", en, Some("So 50% first, and how much is the delivery?"), "Fifty."),
            ("ar", "التوصيل بـ 500 ريال.", ar, Some("50% أول، والتوصيل بكم؟"), "خمسين."),
            ("ur", "ڈیلیوری 500 روپے کی ہے۔", ur, Some("50% پہلے، اور ڈیلیوری کتنے کی؟"), "پچاس۔"),
            ("ur-Latn", "delivery ke 500 riyal honge.", latin, Some("50 percent pehle, aur delivery kitne ki?"), "pachas."),
            ("en", "The delivery is 500 riyals.", en, Some("Fifteen or fifty? And the delivery?"), "Fifty."),
            ("ar", "التوصيل بـ 500 ريال.", ar, Some("خمسة عشر أم خمسون؟ والتوصيل؟"), "خمسين."),
            ("ur", "ڈیلیوری 500 روپے کی ہے۔", ur, Some("پندرہ یا پچاس؟ اور ڈیلیوری؟"), "پچاس۔"),
            ("ur-Latn", "delivery ke 500 riyal honge.", latin, Some("pandrah ya pachas? aur delivery?"), "pachas."),
            ("en", "The delivery is 500 riyals.", en, None, "Fifty. For the delivery, right?"),
            ("ar", "التوصيل بـ 500 ريال.", ar, None, "خمسين. للتوصيل، صح؟"),
            ("ur", "ڈیلیوری 500 روپے کی ہے۔", ur, None, "پچاس۔ ڈیلیوری کے، ٹھیک؟"),
            ("ur-Latn", "delivery ke 500 riyal honge.", latin, None, "pachas. delivery ke, theek?"),
        ] {
            let mut call = Call::new();
            both(&mut call, 2_000, "them", lang, price);
            two_ways(&mut call, 10_000, "them", lang, one, two);
            call.until(18_000);
            if let Some(between) = between {
                both(&mut call, 19_000, "me", lang, between);
            }
            let id = both(&mut call, 26_000, "them", lang, last);
            call.until(80_000);
            assert_eq!(state_of(&call, &id), "ask", "{price} {between:?} {last}");
        }
    }

    /// An ordinary pair, "15 or 50", is answered as before (section 5 of the contract).
    #[test]
    fn an_ordinary_question_is_answered_as_before() {
        let mut call = Call::new();
        let asked = two_ways(&mut call, 10_000, "them", "en", "The hosting is 15 riyals.", "The hosting is 50 riyals.");
        call.until(18_000);
        both(&mut call, 19_000, "them", "en", "The website is 50 riyals.");
        call.until(40_000);
        assert_eq!(state_of(&call, &asked), "clear");
    }

    /// Not by the same words of the thing, by none at all, or by "yes": nobody knows for what it was said. Both stay red until our user taps.
    #[test]
    fn no_number_that_is_said_later_ends_a_question_about_ten_times() {
        for (lang, small, large, again) in [
            ("en", "The hosting is 500 riyals.", "The hosting is 5,000 riyals.", "Yes, the hosting is 5,000 riyals."),
            ("en", "The hosting is 500 riyals.", "The hosting is 5,000 riyals.", "No, 5,000 riyals."),
            ("en", "The hosting is 500 riyals.", "The hosting is 5,000 riyals.", "Yes, 5,000 riyals, sir."),
            ("en", "The hosting is 500 riyals.", "The hosting is 5,000 riyals.", "Okay, well, it is 5,000 riyals."),
            ("ar", "الاستضافة بـ 500 ريال.", "الاستضافة بـ 5,000 ريال.", "نعم، الاستضافة بـ 5,000 ريال."),
            ("ar", "الاستضافة بـ 500 ريال.", "الاستضافة بـ 5,000 ريال.", "لا، 5,000 ريال."),
            ("ar", "الاستضافة بـ 500 ريال.", "الاستضافة بـ 5,000 ريال.", "طيب، 5,000 ريال أكيد."),
            ("ur", "ہوسٹنگ 500 روپے کی ہے۔", "ہوسٹنگ 5,000 روپے کی ہے۔", "جی، ہوسٹنگ 5,000 روپے کی ہے۔"),
            ("ur", "ہوسٹنگ 500 روپے کی ہے۔", "ہوسٹنگ 5,000 روپے کی ہے۔", "نہیں، 5,000 روپے۔"),
            ("ur", "ہوسٹنگ 500 روپے کی ہے۔", "ہوسٹنگ 5,000 روپے کی ہے۔", "جی، 5,000 روپے بھائی۔"),
            ("en", "The website hosting is 300 riyals.", "The website hosting is 3,000 riyals.", "The website is 3,000 riyals."),
            ("ar", "استضافة الموقع بـ 300 ريال.", "استضافة الموقع بـ 3,000 ريال.", "الموقع بـ 3,000 ريال."),
            ("ur", "ویب سائٹ ہوسٹنگ 300 روپے کی ہے۔", "ویب سائٹ ہوسٹنگ 3,000 روپے کی ہے۔", "ویب سائٹ 3,000 روپے کی ہے۔"),
            ("en", "The visa takes 6 weeks.", "The visa takes 60 weeks.", "The course takes 60 weeks."),
            ("en", "The hosting is 300 riyals.", "The hosting is 3,000 riyals.", "Three thousand riyals."),
        ] {
            let mut call = Call::new();
            let asked = two_ways(&mut call, 10_000, "them", lang, small, large);
            call.until(18_000);
            let answer = both(&mut call, 19_000, "them", lang, again);
            call.until(40_000);
            assert_eq!([&asked, &answer].map(|id| state_of(&call, id)), ["ask", "ask"], "{again}");
            let value = numbers(&call, &answer)[0].0;
            tap(&mut call, 41_000, &asked, value);
            call.until(80_000);
            assert_eq!((numbers(&call, &asked)[0].0, [&asked, &answer].map(|id| state_of(&call, id))), (value, ["clear".to_string(), "ask".to_string()]), "{again}");
        }
    }

    /// The ears differ in the zeros and also in the money or the measure. No later number ends that either.
    #[test]
    fn another_coin_beside_other_zeros_waits_for_a_tap_too() {
        for (lang, one, two, again) in [
            ("en", "The rent is 500 riyals.", "The rent is 5,000 rupees.", "5,000 rupees."),
            ("en", "The rent is 500 riyals.", "The rent is 5,000 dollars.", "5,000 dollars."),
            ("en", "The rent is 5 percent.", "The rent is 50 riyals.", "50 riyals."),
            ("en", "It takes 2 weeks.", "It takes 20 days.", "20 days."),
            ("en", "It takes 3 days.", "It takes 30 weeks.", "30 weeks."),
            ("ar", "الإيجار 500 ريال.", "الإيجار 5,000 درهم.", "5,000 درهم."),
            ("ur", "کرایہ 500 ریال ہے۔", "کرایہ 5,000 روپے ہے۔", "5,000 روپے۔"),
        ] {
            for (one, two) in [(one, two), (two, one)] {
                let mut call = Call::new();
                let asked = two_ways(&mut call, 10_000, "them", lang, one, two);
                call.until(18_000);
                assert_eq!(state_of(&call, &asked), "ask", "{one} {two}");
                both(&mut call, 19_000, "them", lang, again);
                both(&mut call, 23_000, "them", lang, again);
                call.until(80_000);
                assert_eq!(state_of(&call, &asked), "ask", "{one} {two}, then {again}");
            }
        }
    }

    /// "500 or 5,000?", and the same person says 5,000 again: that is asked as well, with and without an older line that has the 500 too.
    #[test]
    fn who_says_one_of_the_two_again_is_asked_as_well() {
        for (lang, small, large, again) in [
            ("en", "The website is 500 riyals.", "The website is 5,000 riyals.", "5,000 riyals."),
            ("ar", "الموقع بـ 500 ريال.", "الموقع بـ 5,000 ريال.", "5,000 ريال."),
            ("ur", "ویب سائٹ 500 روپے کی ہے۔", "ویب سائٹ 5,000 روپے کی ہے۔", "5,000 روپے۔"),
        ] {
            for has_older in [false, true] {
                let mut call = Call::new();
                if has_older {
                    both(&mut call, 2_000, "me", lang, small);
                }
                let asked = two_ways(&mut call, 10_000, "them", lang, small, large);
                call.until(18_000);
                assert_eq!(state_of(&call, &asked), "ask", "{small}");
                let answer = both(&mut call, 19_000, "them", lang, again);
                call.until(40_000);
                assert_eq!([&asked, &answer].map(|id| state_of(&call, id)), ["ask", "ask"], "{again}, an older one {has_older}");
                assert_eq!(numbers(&call, &answer)[0].0, 5_000.0, "{again}");
            }
        }
    }

    #[test]
    fn both_sides_in_the_same_second_are_both_asked() {
        let mut call = Call::new();
        both(&mut call, 2_000, "them", "en", TALKS[0].1);
        let (mine, theirs) = (end(&mut call, 6_000, "me", "ar", "الموقع خمسمية ريال."), end(&mut call, 6_010, "them", "en", "The website is 500 riyals."));
        for id in [&theirs, &mine] {
            let text = line(&call, id)["heard"]["text"].as_str().unwrap().to_string();
            let settled = settled(&call, id, &text);
            call.put(7_000, "settled", settled);
        }
        call.until(20_000);
        assert_eq!([state_of(&call, &mine), state_of(&call, &theirs)], ["ask", "ask"]);
    }

    #[test]
    fn without_a_relay_nothing_new_is_sure() {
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
            both(&mut call, 2_000 + 3_600 * k, ["them", "me"][usize::from(k % 2 == 1)], "en", &if k % 3 == 0 { format!("This one is {} riyals.", 1_000 + 2 * k) } else { "Good, thank you.".to_string() });
        }
        let begun = std::time::Instant::now();
        let last = both(&mut call, 2_000 + 3_600 * 3_000, "them", "en", "The website is 900 riyals.");
        assert!(begun.elapsed().as_millis() < 500, "{:?}", begun.elapsed());
        assert_eq!(state_of(&call, &last), "clear");
    }
}
