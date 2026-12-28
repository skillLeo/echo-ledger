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

    /// The numbers of a line that settles which are clear by themselves and far away: they are held in it with both readings, until [`Keeper::ask_far`].
    /// The line may have the words of ear 2, and those have no doubt when it settles. The ids of them.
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
            self.lines[i].older.push((line.facts[k].id.clone(), last.clone()));
            line.facts[k].readings.push(last);
            own[k] = State::Held;
            ids.push(line.facts[k].id.clone());
        }
        ids
    }

    /// Nobody can hear more in a number that both ears heard alike, so each of them is a question as soon as its line is settled.
    pub(super) fn ask_far(&mut self, i: usize, ids: Vec<String>) {
        for id in ids {
            // More open numbers than a line may have: it is not checked, and that is a mark too.
            let Some(fact) = self.lines[i].fact(&id).filter(|fact| fact.state == State::Held).cloned() else { continue };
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

    /// The same for one number that becomes clear later: by a late ear, by listening again, or because its other end is clear. Never what our user
    /// tapped or the one who said it said again. `line`: with this news in it. Also the older number, when no ear heard it in this line.
    pub(super) fn far_later(&self, i: usize, line: &Line, asked: &[Asked], change: &Change) -> Option<(Change, Option<Reading>)> {
        let id = &change.fact.id;
        let is_done = matches!(change.by, By::Tap | By::Answer) || self.lines[i].picked.contains(id);
        if change.fact.state != State::Clear || is_done || !is_a_number(&change.fact) || !self.can_be_far(i, line) {
            return None;
        }
        // It was clear already with this number, and looked at then.
        if self.lines[i].fact(id).is_some_and(|old| old.state == State::Clear && old.value == change.fact.value) {
            return None;
        }
        let mut plain = Entry::plain_line(line, asked);
        let k = plain.facts.iter().position(|fact| fact.id == *id)?;
        let stands = standing(&plain, &plain.facts[k]).unwrap_or(0);
        let own = plain.facts[k].readings.get(stands)?.clone();
        plain.facts[k].readings = vec![own.clone()];
        let last = self.said_before(i).last_of_the_same(&plain, &self.lang_of(line), k)?;
        // What an ear heard in another way stays in the question.
        let was_heard = change.fact.readings.iter().any(|one| *one != own && one.value == last.value);
        let others = change.fact.readings.iter().filter(|one| **one != own && one.value != last.value).cloned();
        let readings: Vec<Reading> = std::iter::once(own.clone()).chain(std::iter::once(last.clone())).chain(others).collect();
        let fact = Fact { state: State::Checking, tries: Some(change.fact.tries.unwrap_or(1).max(1)), readings, ..change.fact.clone() };
        Some((Change { fact, by: By::Ears, ..change.clone() }, (!was_heard).then_some(last)))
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
