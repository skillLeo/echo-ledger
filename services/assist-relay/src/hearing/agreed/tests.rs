//! A yes from real sound. The app sends its messages as in a call, the relay's own ear answers for each line or does not, and
//! some apps lie. What the ears make of a line is the real code (`facts::with_ear2`); the topics are found by simple words.
//! Invented people and sentences only.

#![allow(
    clippy::unwrap_used,
    clippy::expect_used,
    clippy::panic,
    reason = "tests"
)]

use madad_checks::Said;
use madad_record::facts::{Ear2Words, HeardLine, finished, with_ear2};
use madad_record::output::SecondEar;
use madad_record::record::State;

use super::*;

const OFFER: &str = "The website is 5,000 riyals.";
const YES: &str = "Yes, that works.";
const NO: &str = "No wait, that is too much.";
/// id, and its names in English, Arabic and Urdu.
const TOPICS: [(&str, [&str; 3]); 2] = [
    ("t-website", ["Website", "الموقع", "ویب سائٹ"]),
    ("t-app", ["Mobile app", "التطبيق", "موبائل ایپ"]),
];

fn names_of(id: &str) -> Value {
    let (_, [en, ar, ur]) = TOPICS.into_iter().find(|topic| topic.0 == id).unwrap();
    json!({"id": id, "names": {"en": en, "ar": ar, "ur": ur}})
}

/// What the ear of the relay does with a line.
#[derive(Clone, Copy)]
enum Ear<'a> {
    /// It hears the same words.
    Same,
    Other(&'a str),
    /// It has no answer, or nobody asked it.
    Silent,
}

struct Talk {
    agreed: CallAgreed,
    names: NameList,
    lang: String,
    ms: u64,
    count: u32,
    commands: u32,
    /// Where the ear really listens for the next line, when that is not where the app puts it.
    listens_at: Option<(u64, u64)>,
    meter: Arc<Meter>,
    /// The deal and the cards as the app has them.
    deal: Value,
    cards: Vec<Value>,
}

impl Talk {
    /// A call with the file of a client open, and an ear that hears.
    fn new(lang: &str) -> Self {
        Talk::with(lang, 1_000_000)
    }

    /// `bytes`: all that the call may hold.
    fn with(lang: &str, bytes: usize) -> Self {
        let meter = Meter::for_all(bytes);
        let mut agreed = CallAgreed::new("c-1".into(), None, meter.clone());
        agreed.allow(true);
        agreed.hears(true);
        agreed.file(Some(("p_james", 1)));
        let mut talk = Talk {
            agreed,
            names: NameList::new(&[]),
            lang: lang.into(),
            ms: 0,
            count: 0,
            commands: 0,
            listens_at: None,
            meter,
            deal: Value::Null,
            cards: Vec::new(),
        };
        let state = json!({"contract": "1.3.0", "state": "live", "captions": "on", "checks": "on", "wall": "2027-01-05T10:00:00+03:00",
            "level": "needed", "file_id": "p_james",
            "sides": {"me": {"lang": "ar", "name": "Omar"}, "them": {"lang": lang, "name": "James"}}});
        talk.send("call.state", &state);
        talk
    }

    fn send(&mut self, kind: &str, data: &Value) {
        let message = json!({"type": kind, "call": "c_1", "at_ms": self.ms, "data": data});
        self.agreed.message(message.to_string().as_bytes(), self.ms);
        self.listen();
    }

    fn command(&mut self, command: &str) {
        self.commands += 1;
        let id = format!("k-{}", self.commands);
        let data = json!({"command": command, "command_id": id, "call": "c_1", "data": {}});
        let message =
            json!({"type": "job", "do": "command", "call": "c_1", "at_ms": self.ms, "data": data});
        self.agreed.message(message.to_string().as_bytes(), self.ms);
        self.listen();
    }

    fn listen(&mut self) {
        while let Some((of, data)) = self.agreed.next_word() {
            match of {
                "agreed" => self.deal = data["item"].clone(),
                "card" => self.cards.push(data["item"].clone()),
                _ => {
                    let id = data["id"].clone();
                    self.cards.retain(|card| card["id"] != id);
                }
            }
        }
    }

    fn state(&self) -> &str {
        self.deal["state"].as_str().unwrap_or("none")
    }

    /// Somebody says this for two seconds, and the ears settle it. Gives the line as the app has it then.
    fn says(&mut self, side: Side, text: &str, ear: Ear<'_>) -> Value {
        self.says_shown(side, text, ear, None)
    }

    /// `shown`: the words that a changed app puts on the screen instead.
    fn says_shown(&mut self, side: Side, text: &str, ear: Ear<'_>, shown: Option<&str>) -> Value {
        self.count += 1;
        let (start_ms, end_ms) = (self.ms + 600, self.ms + 2_600);
        self.ms = end_ms;
        let id = format!(
            "{}-{}",
            if side == Side::Me { "me" } else { "them" },
            self.count
        );
        let lang = self.lang.clone();
        let line = HeardLine {
            text,
            lang: &lang,
            start_ms,
            end_ms,
            words: &[],
        };
        let (own, mut facts) = finished(&line, &self.names);
        with_ids(&id, &mut facts);
        let mut line = json!({"id": id, "side": side, "n": self.count, "rev": 1, "state": "held", "start_ms": start_ms, "end_ms": end_ms,
            "lang": lang, "ears": 1, "heard": {"text": text}, "shown": own, "facts": facts});
        self.send("line.final", &json!({"line": line}));

        let wrote = match ear {
            Ear::Same => Some(text),
            Ear::Other(words) => Some(words),
            Ear::Silent => None,
        };
        if let Some(wrote) = wrote {
            let job = SecondEar {
                line_id: id.clone(),
                side,
                start_ms,
                end_ms,
                lang: Some(lang.clone()),
                heard: text.into(),
                words: Vec::new(),
                facts,
                ear1: None,
            };
            let ear2 = Ear2Words {
                text: wrote.into(),
                lang: None,
                words: Vec::new(),
                ms: 700,
            };
            let mut settled = with_ear2(&job, &ear2, &self.names);
            let heard = lines::Line {
                id: id.clone(),
                side: if side == Side::Me {
                    madad_sound::Side::Me
                } else {
                    madad_sound::Side::Them
                },
                rev: 1,
                start_ms,
                end_ms,
                lang: Some(lang),
                heard: text.into(),
            };
            let (from, to) = self.listens_at.take().unwrap_or((start_ms, end_ms));
            self.agreed.listens(&lines::Line {
                start_ms: from,
                end_ms: to,
                ..heard.clone()
            });
            self.agreed
                .heard(&heard, &json!(settled), wrote, &self.names);
            with_ids(&id, &mut settled.facts);
            let is_clear = settled.facts.iter().all(|fact| fact.state == State::Clear);
            line["state"] = json!(if is_clear { "clear" } else { "checking" });
            (line["ears"], line["ear2"]) = (json!(settled.ears), json!(settled.ear2));
            (line["shown"], line["facts"]) = (json!(settled.shown), json!(settled.facts));
        } else {
            // Nobody heard it again. This app says all the same that two ears did.
            line["state"] = json!("clear");
            (line["ears"], line["ear2"]) = (json!(2), json!({"ms": 500, "agrees": true}));
            for fact in line["facts"].as_array_mut().unwrap() {
                (fact["state"], fact["ears"]) = (json!("clear"), json!(2));
            }
        }
        if let Some(shown) = shown {
            let told = HeardLine {
                text: shown,
                lang: &self.lang,
                start_ms,
                end_ms,
                words: &[],
            };
            let (_, mut facts) = finished(&told, &self.names);
            with_ids(&id, &mut facts);
            for fact in &mut facts {
                (fact.state, fact.ears) = (State::Clear, Some(2));
            }
            line["state"] = json!("clear");
            (line["shown"]["text"], line["facts"]) = (json!(shown), json!(facts));
        }
        line["rev"] = json!(2);
        self.send("line.settled", &json!({"line": line}));
        self.look(&line);
        line
    }

    /// The checks: every clear amount is for the topic that its line names.
    fn look(&mut self, line: &Value) {
        let text = line["shown"]["text"].as_str().unwrap().to_lowercase();
        let named = TOPICS
            .iter()
            .find(|(_, names)| names.iter().any(|name| text.contains(&name.to_lowercase())));
        let topic = names_of(named.map_or("t-website", |(id, _)| id));
        let facts = line["facts"].as_array().unwrap();
        let amounts = facts.iter().filter(|fact| {
            fact["state"] == "clear" && matches!(fact["kind"].as_str(), Some("amount" | "number"))
        });
        let said = amounts.map(|fact| {
            let said = json!({"line_id": line["id"], "fact_id": fact["id"], "side": line["side"], "topic": topic,
                "value": {"kind": "amount", "value": fact["value"], "unit": "SAR"}});
            Found::Said(serde_json::from_value::<Said>(said).unwrap())
        });
        self.agreed.news(said.collect());
        self.listen();
    }

    /// They say a price, our user presses "Read back" and reads it aloud.
    fn read_out(&mut self, offer: &str) {
        self.says(Side::Them, offer, Ear::Same);
        self.command("agreed.read_back");
        self.says(Side::Me, offer, Ear::Same);
        assert_eq!(
            self.state(),
            "waiting_them",
            "the reading was not taken: {offer}"
        );
    }

    fn has_green_card(&self) -> bool {
        self.cards.iter().any(|card| card["check"] == 9)
    }
}

/// The app gives each fact its id.
fn with_ids(line_id: &str, facts: &mut [Fact]) {
    for n in 0..facts.len() {
        if facts[n].id.is_empty() {
            let id = (1..)
                .map(|k| format!("{line_id}/f{k}"))
                .find(|id| facts.iter().all(|fact| fact.id != *id));
            facts[n].id = id.unwrap();
        }
    }
}

// ---- a yes

#[test]
fn a_yes_that_two_ears_heard_after_the_reading_is_agreed() {
    let mut talk = Talk::new("en");
    talk.read_out(OFFER);
    talk.says(Side::Them, YES, Ear::Same);
    assert_eq!(talk.state(), "agreed");
    assert!(talk.has_green_card());
    let deal = &talk.deal["items"][0]["deal"];
    assert_eq!(deal["value"]["value"], 5_000);
    let whose: Vec<&Value> = deal["proof"]
        .as_array()
        .unwrap()
        .iter()
        .map(|proof| &proof["said_by"])
        .collect();
    assert_eq!(whose, ["them", "me", "them"]);
    assert_eq!(deal["proof"][2]["quote"], YES);
    assert!(talk.deal["agreed_at"].as_str().unwrap().ends_with("+03:00"));
}

/// The rows of madad-agreed, each with the words that both ears heard. `MISSED` there says how many real yeses are not taken.
#[test]
fn all_answers_of_the_list() {
    let rows: Vec<Value> =
        serde_json::from_str(include_str!("../../../../madad-agreed/data/answers.json")).unwrap();
    let missed = [("en", 1), ("ar", 4), ("ur", 4), ("ur-Latn", 3)];
    let mut too_many = Vec::new();
    for (lang, allowed) in missed {
        let (mut wrong, mut lost, mut count) = (Vec::new(), Vec::new(), 0);
        for row in rows.iter().filter(|row| row["lang"] == lang) {
            let answer = row["answer"].as_str().unwrap();
            let mut talk = Talk::new(lang);
            talk.read_out(row["offer"].as_str().unwrap());
            talk.says(Side::Them, answer, Ear::Same);
            count += 1;
            match (talk.state() == "agreed", row["yes"] == true) {
                (true, false) => wrong.push(answer.to_owned()),
                (false, true) => lost.push(answer.to_owned()),
                _ => {}
            }
        }
        assert!(count >= 30, "{lang}: {count}");
        assert!(wrong.is_empty(), "{lang}, taken for a yes: {wrong:#?}");
        if lost.len() > allowed {
            too_many.push(format!("{lang}, not taken: {lost:#?}"));
        }
    }
    assert!(too_many.is_empty(), "{}", too_many.join("\n"));
}

#[test]
fn a_yes_before_the_reading_or_from_our_user_is_none() {
    let mut talk = Talk::new("en");
    talk.says(Side::Them, OFFER, Ear::Same);
    talk.says(Side::Them, YES, Ear::Same);
    talk.command("agreed.read_back");
    talk.says(Side::Them, YES, Ear::Same);
    assert_ne!(talk.state(), "agreed");
    talk.says(Side::Me, OFFER, Ear::Same);
    assert_eq!(talk.state(), "waiting_them");
    talk.says(Side::Me, YES, Ear::Same);
    assert_ne!(talk.state(), "agreed");
}

// ---- an app that lies (D-16)

/// They said "yes" to something else before. The app has that heard, and puts the line behind the reading meanwhile.
#[test]
fn a_yes_counts_at_the_place_where_the_ear_listened() {
    let mut talk = Talk::new("en");
    talk.ms = 60_000;
    talk.read_out(OFFER);
    talk.listens_at = Some((10_000, 12_000));
    talk.says(Side::Them, YES, Ear::Same);
    assert_eq!(talk.state(), "waiting_them");
    talk.says(Side::Them, YES, Ear::Same);
    assert_eq!(talk.state(), "agreed");
}

#[test]
fn a_line_that_was_heard_at_two_places_is_no_yes() {
    let mut talk = Talk::new("en");
    talk.read_out(OFFER);
    let line = talk.says(Side::Them, YES, Ear::Same);
    assert_eq!(talk.state(), "agreed");
    let place = |start_ms| lines::Line {
        id: line["id"].as_str().unwrap().into(),
        side: madad_sound::Side::Them,
        rev: 3,
        start_ms,
        end_ms: line["end_ms"].as_u64().unwrap(),
        lang: None,
        heard: YES.into(),
    };
    let start_ms = line["start_ms"].as_u64().unwrap();
    talk.agreed.listens(&place(start_ms));
    talk.listen();
    assert_eq!(talk.state(), "agreed", "the same place again");
    talk.agreed.listens(&place(start_ms - 400));
    talk.listen();
    assert_ne!(talk.state(), "agreed");
}

/// The ears did not agree on the "yes" of this line. An app that leaves that out does not make it a line without a doubt.
#[test]
fn a_yes_in_doubt_that_the_app_leaves_out_is_none() {
    for (doubt, state) in [(true, "waiting_them"), (false, "agreed")] {
        let mut talk = Talk::new("en");
        talk.read_out(OFFER);
        let (start_ms, end_ms) = (talk.ms + 600, talk.ms + 2_600);
        let line = lines::Line {
            id: "them-9".into(),
            side: madad_sound::Side::Them,
            rev: 1,
            start_ms,
            end_ms,
            lang: Some("en".into()),
            heard: YES.into(),
        };
        let yes = json!({"id": "", "kind": "yesno", "value": "yes", "state": "checking", "ears": 1, "in_shown": [0, 3],
            "sound": [start_ms, end_ms], "soft": false});
        let facts = if doubt { json!([yes]) } else { json!([]) };
        let answer = json!({"shown": {"text": YES, "from": "ear1"}, "facts": facts});
        talk.agreed.listens(&line);
        talk.agreed.heard(&line, &answer, YES, &talk.names);
        assert!(talk.agreed.rows["them-9"].own.is_some(), "it was read");
        let shown = json!({"id": "them-9", "side": "them", "n": 9, "rev": 2, "state": "clear", "start_ms": start_ms, "end_ms": end_ms, "lang": "en",
            "ears": 2, "heard": {"text": YES}, "shown": {"text": YES, "from": "ear1"}, "facts": []});
        talk.ms = end_ms;
        talk.send("line.settled", &json!({"line": shown}));
        assert_eq!(talk.state(), state, "in doubt: {doubt}");
    }
}

/// An app may say that ten minutes have gone while an ear still listens.
#[test]
fn the_place_of_an_ear_stays_while_it_listens() {
    let mut talk = Talk::new("en");
    let line = |start_ms| lines::Line {
        id: "them-9".into(),
        side: madad_sound::Side::Them,
        rev: 1,
        start_ms,
        end_ms: start_ms + 900,
        lang: None,
        heard: YES.into(),
    };
    talk.agreed.listens(&line(1_000));
    talk.ms = 600_000;
    talk.says(Side::Them, "Hello.", Ear::Silent);
    talk.agreed.listens(&line(500_000));
    assert!(talk.agreed.rows["them-9"].is_moved);
}

/// Nothing is heard before anybody listens.
#[test]
fn an_answer_without_a_place_is_none() {
    let mut talk = Talk::new("en");
    let line = lines::Line {
        id: "them-9".into(),
        side: madad_sound::Side::Them,
        rev: 1,
        start_ms: 0,
        end_ms: 900,
        lang: None,
        heard: YES.into(),
    };
    let answer = json!({"shown": {"text": YES, "from": "ear1"}, "facts": []});
    talk.agreed.heard(&line, &answer, YES, &talk.names);
    assert!(talk.agreed.rows.is_empty());
}

#[test]
fn a_yes_that_only_the_app_heard_is_none() {
    let mut talk = Talk::new("en");
    talk.read_out(OFFER);
    talk.says(Side::Them, YES, Ear::Silent);
    assert_eq!(talk.state(), "waiting_them");
}

#[test]
fn neither_ear_makes_a_yes_alone() {
    for (ear1, ear2) in [
        (YES, NO),
        (NO, YES),
        ("Hmm.", YES),
        ("Okay, what about the app?", YES),
    ] {
        let mut talk = Talk::new("en");
        talk.read_out(OFFER);
        talk.says(Side::Them, ear1, Ear::Other(ear2));
        assert_ne!(talk.state(), "agreed", "{ear1} / {ear2}");
    }
}

#[test]
fn other_words_on_the_screen_are_no_yes() {
    for heard in [NO, "Yes, that is too much.", "Hmm, let me think."] {
        let mut talk = Talk::new("en");
        talk.read_out(OFFER);
        talk.says_shown(Side::Them, heard, Ear::Same, Some(YES));
        assert_ne!(talk.state(), "agreed", "{heard}");
    }
}

#[test]
fn the_app_cannot_say_what_is_agreed() {
    let mut talk = Talk::new("en");
    talk.read_out(OFFER);
    let mut deal = talk.deal.clone();
    (deal["state"], deal["agreed_at"]) = (json!("agreed"), json!("2027-01-05T10:00:20+03:00"));
    talk.send("agreed.changed", &deal);
    assert_eq!(talk.state(), "waiting_them");
    assert!(!talk.has_green_card());
}

/// The relay is another one in the middle of the call, and the app says what it has.
#[test]
fn of_a_deal_from_before_only_the_names_of_its_points_count() {
    let point = |id: &str, of: &str, more: Value| {
        let value = json!({"kind": "amount", "value": 1, "unit": "SAR"});
        let mut item = json!({"id": id, "version": 2, "topic": names_of(of), "deal": {"value": value, "proof": []}});
        item.as_object_mut()
            .unwrap()
            .extend(more.as_object().unwrap().clone());
        item
    };
    let deal = |file: &str, items: &[Value]| json!({"state": "agreed", "agreed_at": "2027-01-05T10:00:20+03:00", "file_id": file, "items": items});
    let keeps = |talk: &Talk| {
        talk.agreed
            .deal
            .as_ref()
            .map_or(Vec::new(), |deal| deal.keeps.clone())
    };

    let mut talk = Talk::new("en");
    // Of another person, or nothing that can be read: it is nothing.
    talk.send(
        "agreed.changed",
        &deal("p_sara", &[point("ag-7", "t-app", json!({}))]),
    );
    talk.send(
        "agreed.changed",
        &json!({"file_id": "p_james", "items": "all"}),
    );
    talk.send(
        "agreed.changed",
        &deal(
            "p_james",
            &[point("ag-1", "t-website", json!({"version": -1}))],
        ),
    );
    assert!(keeps(&talk).is_empty());

    talk.send(
        "agreed.changed",
        &deal("p_james", &[point("ag-1", "t-website", json!({}))]),
    );
    assert_eq!(
        (talk.state(), &talk.deal["items"], keeps(&talk)),
        ("none", &json!([]), vec!["ag-1".to_owned()])
    );
    assert!(!talk.has_green_card());

    talk.read_out(OFFER);
    talk.says(Side::Them, YES, Ear::Same);
    assert_eq!(
        (talk.state(), &talk.deal["items"][0]["version"]),
        ("agreed", &json!(3))
    );
    assert!(keeps(&talk).is_empty() && talk.has_green_card());
}

/// Both agreed on a new value that no card has words for. The older one of the same point does not stay with the server.
#[test]
fn a_deal_without_words_leaves_no_older_one_saved() {
    let deal = |value: Value| {
        let deal = json!({"value": value, "proof": []});
        let items = json!([{"id": "ag-1", "version": 1, "topic": names_of("t-website"), "deal": deal}]);
        serde_json::from_value::<Agreed>(json!({"state": "agreed", "file_id": "p_james", "items": items})).unwrap()
    };
    let price = deal(json!({"kind": "amount", "value": 5_000, "unit": "SAR"}));
    let without_words = deal(json!({"kind": "yesno", "value": "yes"}));
    let here = ["ag-1".to_owned()];
    let mut talk = Talk::new("en");
    talk.agreed.save(&without_words, &here, Vec::new());
    assert!(talk.agreed.wanted[0].is_empty());
    talk.agreed.save(&price, &here, Vec::new());
    assert_eq!(talk.agreed.wanted[0].len(), 1);
    talk.agreed.save(&without_words, &here, Vec::new());
    assert!(talk.agreed.wanted[0].is_empty());
}

/// The server would refuse all of the message for such a name.
#[test]
fn a_name_that_no_card_can_have_is_left_out() {
    let named = |id: &str, ar: &str| {
        let names = json!({"en": "Website", "ar": ar, "ur": ""});
        let known = json!({"id": "ag-1", "version": 2, "topic": {"id": id, "names": names}, "deal": {"proof": [
            {"kind": "this_call", "line_id": "them-9", "said_by": "them"}]}});
        kept(&serde_json::from_value(known).unwrap())
    };
    let good = json!({"id": "t-1", "names": {"en": "Website", "ar": "الموقع", "ur": "Website"}, "version": 2, "yes": "them-9"});
    assert_eq!(named("t-1", "الموقع"), Some(good));
    for bad in ["الموقع\u{202e}", "\u{2066}الموقع", "الم\nوقع", "الموقع\u{7f}"] {
        assert_eq!(named("t-1", bad), None, "{bad:?}");
    }
    assert_eq!(named("", "الموقع"), None);
}

#[test]
fn a_corrected_line_or_fact_is_no_yes() {
    for kind in [
        "line.corrected",
        "fact.clear",
        "fact.changed",
        "line.settled",
    ] {
        let mut talk = Talk::new("en");
        talk.read_out(OFFER);
        let mut line = talk.says(Side::Them, "Yes, four thousand.", Ear::Same);
        assert_ne!(talk.state(), "agreed");
        line["rev"] = json!(9);
        line["shown"] = json!({"text": YES, "from": "ear1", "corrected": true});
        line["facts"] = json!([{"id": line["facts"][0]["id"], "kind": "yesno", "value": "yes", "state": "clear", "ears": 2, "in_shown": [0, 3]}]);
        talk.send(kind, &json!({"line": line}));
        assert_ne!(talk.state(), "agreed", "{kind}");
    }
}

#[test]
fn another_price_in_the_line_of_the_offer_is_not_what_they_said() {
    let mut talk = Talk::new("en");
    talk.says_shown(
        Side::Them,
        "The website is 9,000 riyals.",
        Ear::Same,
        Some(OFFER),
    );
    talk.command("agreed.read_back");
    talk.says(Side::Me, OFFER, Ear::Same);
    talk.says(Side::Them, YES, Ear::Same);
    let theirs = talk.deal["items"][0]["deal"]["proof"][0]["said_by"].clone();
    assert_ne!(theirs, "them", "nobody of them said 5,000");
}

// ---- a yes that is taken back

#[test]
fn what_they_say_right_after_takes_it_back() {
    let mut talk = Talk::new("en");
    talk.read_out(OFFER);
    talk.says(Side::Them, YES, Ear::Same);
    talk.says(Side::Them, NO, Ear::Same);
    assert_ne!(talk.state(), "agreed");
    assert!(!talk.has_green_card());
}

#[test]
fn it_is_taken_back_also_when_the_screen_says_otherwise() {
    let mut talk = Talk::new("en");
    talk.read_out(OFFER);
    talk.says(Side::Them, YES, Ear::Same);
    talk.says_shown(Side::Them, NO, Ear::Same, Some("Great, thanks."));
    assert_ne!(talk.state(), "agreed");
}

#[test]
fn it_is_taken_back_when_only_the_second_ear_heard_that() {
    let mut talk = Talk::new("en");
    talk.read_out(OFFER);
    talk.says(Side::Them, YES, Ear::Same);
    talk.says(Side::Them, "That is much.", Ear::Other("That is too much."));
    assert_ne!(talk.state(), "agreed");
}

#[test]
fn thanks_right_after_leaves_it() {
    let mut talk = Talk::new("en");
    talk.read_out(OFFER);
    talk.says(Side::Them, YES, Ear::Same);
    talk.says(Side::Them, "Great, thanks.", Ear::Same);
    assert_eq!(talk.state(), "agreed");
}

#[test]
fn a_line_of_the_deal_that_changes_takes_the_deal_with_it() {
    let mut talk = Talk::new("en");
    let offer = talk.says(Side::Them, OFFER, Ear::Same);
    talk.command("agreed.read_back");
    talk.says(Side::Me, OFFER, Ear::Same);
    talk.says(Side::Them, YES, Ear::Same);
    assert_eq!(talk.state(), "agreed");
    talk.send(
        "line.gone",
        &json!({"line_id": offer["id"], "reason": "echo"}),
    );
    assert_ne!(talk.state(), "agreed");
}

// ---- without a second ear

// ---- a word in doubt

const APP: &str = "The mobile app is 900 riyals.";

/// Something in these words of a line is another one for somebody, or `clear` again.
fn is_now(talk: &mut Talk, line: &Value, kind: &str, words: &str, state: &str) {
    let mut line = line.clone();
    let text = line["shown"]["text"].as_str().unwrap();
    let from = text.find(words).unwrap();
    let at = [from, from + words.len()];
    let fact = json!({"id": format!("{}/f9", line["id"].as_str().unwrap()), "kind": kind, "value": words, "state": state, "ears": 1, "tries": 1,
        "in_heard": at, "in_shown": at, "readings": []});
    line["facts"].as_array_mut().unwrap().push(fact);
    line["rev"] = json!(if state == "clear" { 4 } else { 3 });
    talk.send(&format!("fact.{state}"), &json!({"line": line}));
}

/// The state of the deal, the points with an agreed value, and those with an offer.
fn on_screen(talk: &Talk) -> (&str, Vec<&str>, Vec<&str>) {
    let items = talk.deal["items"].as_array().unwrap();
    let with = |key: &str| -> Vec<&str> {
        let items = items.iter().filter(|item| item.get(key).is_some());
        items.filter_map(|item| item["topic"]["id"].as_str()).collect()
    };
    (talk.state(), with("deal"), with("offer"))
}

/// All points go in one message, and the keeper refuses the whole of it for one quote with something in doubt. Whatever that is.
#[test]
fn what_is_in_doubt_in_one_point_holds_no_other_one_back() {
    for kind in ["word", "name", "number", "day"] {
        for state in ["checking", "unsure", "ask", "not_checked"] {
            let mut talk = Talk::new("en");
            talk.read_out(OFFER);
            talk.says(Side::Them, YES, Ear::Same);
            let app = talk.says(Side::Me, APP, Ear::Same);
            let both = ("draft", vec!["t-website"], vec!["t-app"]);
            assert_eq!(on_screen(&talk), both, "{kind} {state}");
            is_now(&mut talk, &app, kind, "mobile", state);
            assert_eq!(on_screen(&talk), ("draft", vec!["t-website"], vec![]), "{kind} {state}");

            talk.says(Side::Them, NO, Ear::Same);
            let left = ("draft", vec![], vec!["t-website"]);
            assert_eq!(on_screen(&talk), left, "{kind} {state}: the yes is taken back at once");
            is_now(&mut talk, &app, kind, "mobile", "clear");
            let left = ("draft", vec![], vec!["t-website", "t-app"]);
            assert_eq!(on_screen(&talk), left, "{kind} {state}: it is settled");
        }
    }
}

/// The same three things on the screen and in the rules, and what was given to be saved last. The app's keeper refuses a message with a
/// quote in doubt as a whole, so there is none in it.
#[track_caller]
fn is_everywhere(talk: &Talk, state: &str, deals: &[&str], offers: &[&str], saved: &[&str], when: &str) {
    assert_eq!(on_screen(talk), (state, deals.to_vec(), offers.to_vec()), "the screen, {when}");
    let of = |item: &AgreedItem| item.topic.id.clone();
    let rules = &talk.agreed.deal.as_ref().unwrap().item;
    let agreed: Vec<String> = rules.items.iter().filter(|item| item.deal.is_some()).map(of).collect();
    let open: Vec<String> = rules.items.iter().filter(|item| item.offer.is_some()).map(of).collect();
    assert_eq!((json!(rules.state), agreed, open), (json!(state), to_strings(deals), to_strings(offers)), "the rules, {when}");
    let given: Vec<&str> = talk.agreed.wanted[0].iter().filter_map(|point| point["topic"]["id"].as_str()).collect();
    assert_eq!(given, saved, "the server, {when}");
    let told: Agreed = serde_json::from_value(talk.deal.clone()).unwrap();
    assert!(!proofs(&told).any(|proof| talk.agreed.is_in_doubt(proof)), "a quote in doubt, {when}");
}

fn to_strings(of: &[&str]) -> Vec<String> {
    of.iter().map(|one| (*one).to_owned()).collect()
}

/// Both agree on the website, and `with_app` on the app after it. The line with the offer, the one of our user and the yes.
fn agreed_on_website(with_app: bool) -> (Talk, [Value; 3]) {
    let mut talk = Talk::new("en");
    if with_app {
        talk.read_out(APP);
        talk.says(Side::Them, YES, Ear::Same);
        talk.ms += 60_000;
    }
    let offer = talk.says(Side::Them, OFFER, Ear::Same);
    talk.command("agreed.read_back");
    let ours = talk.says(Side::Me, OFFER, Ear::Same);
    let yes = talk.says(Side::Them, YES, Ear::Same);
    (talk, [offer, ours, yes])
}

/// Our user reads the same price out once more, and they say yes.
fn agrees_again(talk: &mut Talk) {
    talk.ms += 60_000;
    talk.command("agreed.read_back");
    talk.says(Side::Me, OFFER, Ear::Same);
    assert_eq!(talk.state(), "waiting_them");
    talk.says(Side::Them, YES, Ear::Same);
}

/// The points that are agreed with and without the website. The app came first.
fn points_of(with_app: bool) -> (&'static [&'static str], &'static [&'static str]) {
    if with_app { (&["t-app", "t-website"], &["t-app"]) } else { (&["t-website"], &[]) }
}

/// The rules keep the deal, so the screen and the server do too, from the tap to the answer and after it. And when they lose it later, the
/// same price is an offer again and counts with the next yes.
#[test]
fn an_ordinary_word_of_a_deal_that_is_heard_again_leaves_it_agreed() {
    for (with_app, k) in [(false, 0), (false, 1), (true, 0), (true, 1)] {
        let (mut talk, lines) = agreed_on_website(with_app);
        let (all, rest) = points_of(with_app);
        for (n, state) in ["checking", "unsure", "checking", "clear"].into_iter().enumerate() {
            is_now(&mut talk, &lines[k], "word", "The", state);
            let when = format!("line {k}, with the app: {with_app}, {n} {state}");
            is_everywhere(&talk, "agreed", all, &[], all, &when);
            // It is the same for an app that connects again.
            talk.deal = Value::Null;
            talk.agreed.say_again();
            talk.listen();
            is_everywhere(&talk, "agreed", all, &[], all, &when);
        }
        talk.says(Side::Them, NO, Ear::Same);
        is_everywhere(&talk, "draft", rest, &["t-website"], rest, "they take their yes back");
        agrees_again(&mut talk);
        is_everywhere(&talk, "agreed", all, &[], all, "the same price and a new yes");
    }
}

/// While an ordinary word of the offer is in doubt, everything that takes the deal back goes out at once, and to the server. The price is an
/// offer again as soon as the word is settled.
#[test]
fn a_deal_with_an_ordinary_word_in_doubt_is_taken_back_at_once() {
    for with_app in [false, true] {
        for by in ["a no", "a word of the yes", "the price"] {
            let (mut talk, [mut offer, _, yes]) = agreed_on_website(with_app);
            let (all, rest) = points_of(with_app);
            let when = format!("{by}, with the app: {with_app}");
            is_now(&mut talk, &offer, "word", "The", "checking");
            is_everywhere(&talk, "agreed", all, &[], all, &when);
            match by {
                "a no" => drop(talk.says(Side::Them, NO, Ear::Same)),
                "a word of the yes" => {
                    let mut line = yes.clone();
                    line["state"] = json!("checking");
                    is_now(&mut talk, &line, "word", "works", "checking");
                }
                _ => {
                    let mut line = offer.clone();
                    line["facts"][0]["state"] = json!("checking");
                    line["state"] = json!("checking");
                    is_now(&mut talk, &line, "word", "The", "checking");
                }
            }
            assert!(!on_screen(&talk).1.contains(&"t-website"), "{when}");
            assert_eq!(talk.state(), "draft", "{when}");
            assert!(!talk.agreed.wanted[0].iter().any(|point| point["topic"]["id"] == "t-website"), "{when}: the server");
            assert!(talk.cards.is_empty(), "{when}");

            offer["rev"] = json!(5);
            talk.send("fact.clear", &json!({"line": offer}));
            is_everywhere(&talk, "draft", rest, &["t-website"], &topics_saved(&talk), &when);
            agrees_again(&mut talk);
            is_everywhere(&talk, "agreed", all, &[], all, &when);
        }
    }
}

fn topics_saved(talk: &Talk) -> Vec<&str> {
    talk.agreed.wanted[0].iter().filter_map(|point| point["topic"]["id"].as_str()).collect()
}

/// A word of what is read back: until it is settled there is nothing to say yes to. The file knows the topic, as in a call: its point stays.
#[test]
fn an_offer_in_doubt_is_not_waited_for() {
    let mut talk = Talk::new("en");
    let topic = serde_json::from_value(names_of("t-website")).unwrap();
    talk.agreed.points(vec![Point { topic, deal: None }]);
    let offer = talk.says(Side::Them, OFFER, Ear::Same);
    talk.command("agreed.read_back");
    talk.says(Side::Me, OFFER, Ear::Same);
    assert_eq!(on_screen(&talk), ("waiting_them", vec![], vec!["t-website"]));
    is_now(&mut talk, &offer, "word", "website", "unsure");
    assert_eq!(on_screen(&talk), ("draft", vec![], vec![]));
    talk.says(Side::Them, YES, Ear::Same);
    assert_eq!(on_screen(&talk), ("draft", vec![], vec![]), "their yes is to something in doubt");
    is_everywhere(&talk, "draft", &[], &[], &[], "their yes is to something in doubt");
    is_now(&mut talk, &offer, "word", "website", "clear");
    is_everywhere(&talk, "draft", &[], &["t-website"], &[], "it is settled");
    agrees_again(&mut talk);
    is_everywhere(&talk, "agreed", &["t-website"], &[], &["t-website"], "read back once more");
}

/// What waits for a word belongs to the file that was open when it was said.
#[test]
fn an_offer_in_doubt_does_not_come_into_another_file() {
    for between in [false, true] {
        let mut talk = Talk::new("en");
        let offer = talk.says(Side::Them, OFFER, Ear::Same);
        is_now(&mut talk, &offer, "word", "The", "checking");
        assert_eq!(on_screen(&talk).2, Vec::<&str>::new());
        if between {
            talk.agreed.file(None);
        }
        talk.agreed.file(Some(("p_sara", 2)));
        is_now(&mut talk, &offer, "word", "The", "clear");
        assert_eq!(on_screen(&talk).2, Vec::<&str>::new(), "it was said to James");
    }
}

/// Two prices in one line, and the word in doubt stands in the sentence of one of them.
#[test]
fn a_word_in_doubt_holds_back_only_the_offer_of_its_own_sentence() {
    let mut talk = Talk::new("en");
    let line = talk.says(Side::Them, "The website is 5,000 riyals. My mobile app is 900 riyals.", Ear::Same);
    let facts = line["facts"].as_array().unwrap();
    let said = ["t-website", "t-app"].iter().zip(facts).map(|(topic, fact)| {
        let said = json!({"line_id": line["id"], "fact_id": fact["id"], "side": "them", "topic": names_of(topic),
            "value": {"kind": "amount", "value": fact["value"], "unit": "SAR"}});
        Found::Said(serde_json::from_value::<Said>(said).unwrap())
    });
    let said = [Found::Unsaid("them-1".into())].into_iter().chain(said).collect();
    talk.agreed.news(said);
    talk.listen();
    is_everywhere(&talk, "draft", &[], &["t-website", "t-app"], &[], "both are clear");
    is_now(&mut talk, &line, "word", "My", "checking");
    is_everywhere(&talk, "draft", &[], &["t-website"], &[], "the app is in doubt");
    is_now(&mut talk, &line, "word", "My", "clear");
    is_everywhere(&talk, "draft", &[], &["t-website", "t-app"], &[], "it is settled");
}

/// Several words of one quote, and words that stand twice in the line: what is left of the quote never has a word in doubt in it.
#[test]
fn a_quote_is_as_long_as_it_can_be_without_a_word_in_doubt() {
    let (mut talk, [mut offer, ..]) = agreed_on_website(false);
    let quote = |talk: &Talk| talk.deal["items"][0]["deal"]["proof"][0]["quote"].as_str().unwrap_or("").to_owned();
    assert_eq!(quote(&talk), OFFER);
    is_now(&mut talk, &offer, "word", "website", "unsure");
    assert_eq!(quote(&talk), "is 5,000 riyals.");
    is_now(&mut talk, &offer, "word", "website", "clear");
    assert_eq!(quote(&talk), OFFER);
    let fact = |k: usize, at: [usize; 2]| json!({"id": format!("them-1/f{k}"), "kind": "word", "value": "w", "state": "unsure", "ears": 1, "tries": 1, "in_heard": at, "in_shown": at, "readings": []});
    let price = offer["facts"][0]["in_shown"].clone();
    let end = price[1].as_u64().unwrap() as usize;
    offer["facts"].as_array_mut().unwrap().extend([fact(8, [4, 11]), fact(9, [end, OFFER.len()])]);
    offer["rev"] = json!(6);
    talk.send("fact.unsure", &json!({"line": offer}));
    assert_eq!(quote(&talk), format!("is {}", &OFFER[price[0].as_u64().unwrap() as usize..end]));
    is_everywhere(&talk, "agreed", &["t-website"], &[], &["t-website"], "two words in doubt");
}

fn agreed_by_hand() -> (Talk, Value) {
    let mut talk = Talk::new("en");
    talk.agreed.hears(false);
    talk.listen();
    let offer = talk.says(Side::Them, OFFER, Ear::Silent);
    talk.command("agreed.read_back");
    talk.says(Side::Me, OFFER, Ear::Silent);
    talk.says(Side::Them, YES, Ear::Silent);
    assert_eq!(talk.state(), "waiting_them", "nobody can hear their yes");
    talk.command("agreed.they_said_yes");
    assert_eq!(talk.state(), "agreed");
    (talk, offer)
}

#[test]
fn without_an_ear_only_our_user_can_say_that_they_said_yes() {
    let (talk, _) = agreed_by_hand();
    let theirs = &talk.deal["items"][0]["deal"]["proof"][2];
    assert_eq!(
        (&theirs["kind"], &theirs["said_by"]),
        (&json!("user"), &json!("them"))
    );
    assert!(
        theirs.get("quote").is_none(),
        "nobody shows it as their words"
    );
}

#[test]
fn with_an_ear_our_user_cannot_say_it_for_them() {
    let mut talk = Talk::new("en");
    talk.read_out(OFFER);
    talk.command("agreed.they_said_yes");
    assert_eq!(talk.state(), "waiting_them");
}

#[test]
fn a_deal_by_hand_stays_when_the_ear_is_back_and_goes_when_its_line_changes() {
    let (mut talk, mut offer) = agreed_by_hand();
    talk.agreed.hears(true);
    talk.listen();
    assert_eq!(talk.state(), "agreed");
    offer["rev"] = json!(7);
    talk.send("line.settled", &json!({"line": offer}));
    assert_eq!(talk.state(), "agreed", "the same words again");

    // Now with another price, and then as it was.
    let as_it_was = offer.clone();
    offer["rev"] = json!(8);
    offer["shown"]["text"] = json!("The website is 9,000 riyals.");
    offer["facts"][0]["value"] = json!(9_000);
    talk.send("line.corrected", &json!({"line": offer}));
    assert_ne!(talk.state(), "agreed");
    offer = as_it_was;
    offer["rev"] = json!(9);
    talk.send("line.settled", &json!({"line": offer}));
    assert_ne!(talk.state(), "agreed", "no ear ever heard this line");
}

// ---- what the call says

#[test]
fn without_the_right_there_is_none_and_the_one_on_the_screen_goes() {
    let mut talk = Talk::new("en");
    talk.read_out(OFFER);
    talk.says(Side::Them, YES, Ear::Same);
    talk.agreed.allow(false);
    talk.listen();
    assert_eq!((talk.state(), talk.cards.len()), ("none", 0));
    talk.says(Side::Them, OFFER, Ear::Same);
    talk.command("agreed.read_back");
    assert_eq!(talk.state(), "none");
}

#[test]
fn another_file_takes_it_away() {
    let mut talk = Talk::new("en");
    talk.read_out(OFFER);
    talk.says(Side::Them, YES, Ear::Same);
    talk.agreed.file(None);
    talk.agreed.file(Some(("p_sara", 2)));
    talk.listen();
    assert_ne!(talk.state(), "agreed");
    assert_eq!(
        (
            talk.deal["items"].as_array().unwrap().len(),
            talk.cards.len()
        ),
        (0, 0)
    );
}

#[test]
fn a_new_connection_gets_the_deal_and_the_card_again() {
    let mut talk = Talk::new("en");
    talk.read_out(OFFER);
    talk.says(Side::Them, YES, Ear::Same);
    let (deal, cards) = (mem::take(&mut talk.deal), mem::take(&mut talk.cards));
    talk.agreed.say_again();
    talk.listen();
    assert_eq!((&talk.deal, &talk.cards), (&deal, &cards));
}

#[test]
fn a_very_long_call_ends_the_agreement_and_not_the_call() {
    let mut talk = Talk::new("en");
    for n in 0..=MOST_LINES {
        let line = json!({"id": format!("them-{n}"), "side": "them", "n": n, "rev": 1, "state": "clear", "start_ms": n, "end_ms": n + 1, "lang": "en", "ears": 1,
            "shown": {"text": "Hello.", "from": "ear1"}, "facts": []});
        talk.send("line.settled", &json!({"line": line}));
    }
    assert!(talk.agreed.rows.is_empty());
    talk.command("agreed.read_back");
    assert_eq!(talk.state(), "none");
}

/// Long lines are few, but they are long: the bytes count, together with all that the call holds.
#[test]
fn lines_that_fill_the_memory_of_the_call_end_the_agreement() {
    let mut talk = Talk::with("en", 200_000);
    talk.read_out(OFFER);
    let held = talk.meter.held();
    assert!(held > 0);
    let text = "Hello. ".repeat(700);
    for n in 0..60 {
        let line = json!({"id": format!("them-x{n}"), "side": "them", "n": n, "rev": 1, "state": "clear", "start_ms": n, "end_ms": n + 1, "lang": "en",
            "ears": 1, "shown": {"text": text, "from": "ear1"}, "facts": []});
        talk.send("line.settled", &json!({"line": line}));
        assert!(talk.meter.held() <= 200_000);
    }
    assert_eq!((talk.state(), talk.agreed.rows.len()), ("none", 0));
    assert_eq!(talk.meter.held(), 0, "all of it is given back");
}

#[test]
fn a_time_that_no_call_has_changes_nothing() {
    let mut talk = Talk::new("en");
    talk.ms = u64::MAX;
    talk.command("agreed.read_back");
    let line = json!({"id": "them-1", "side": "them", "n": 1, "rev": 1, "state": "clear", "start_ms": 0, "end_ms": u64::MAX, "lang": "en",
        "ears": 1, "shown": {"text": "Hello.", "from": "ear1"}, "facts": []});
    talk.send("line.settled", &json!({"line": line}));
    assert_eq!((talk.state(), talk.agreed.ms), ("none", LAST_MS));
}

#[test]
fn nothing_but_numbers_is_printed() {
    let mut talk = Talk::new("en");
    talk.read_out(OFFER);
    let printed = format!("{:?}", talk.agreed);
    assert!(
        !printed.contains("riyal") && !printed.contains("5,000") && !printed.contains("p_james"),
        "{printed}"
    );
}
