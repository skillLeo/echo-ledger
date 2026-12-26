//! The questions, the spoken orders and the questions about a limit, each with the file and the call it belongs to.

use madad_answers::{Answer, By, Call, From, Known, Look, Pack, Question, Reply, answer};
use madad_say::Lang;
use serde_json::{Value as J, json};

struct World {
    today: String,
    pack: J,
    calls: J,
    questions: Vec<J>,
}

fn world() -> World {
    let f: J = serde_json::from_str(include_str!("questions.json")).unwrap();
    World { today: f["today"].as_str().unwrap().into(), pack: f["pack"].clone(), calls: f["calls"].clone(), questions: f["questions"].as_array().unwrap().clone() }
}

/// The same file and the same calls, where every value is known to be an offer: what the first look says about a line (`act`), and what
/// the server says about an old word (`status`).
fn offered() -> World {
    let mut w = world();
    let topics = w.pack["topics"].as_array_mut().unwrap().iter_mut().filter(|t| t["last"].is_object());
    topics.for_each(|t| t["last"]["status"] = json!("offered"));
    w.calls["busy"]["said"].as_array_mut().unwrap().iter_mut().for_each(|s| s["act"] = json!("offer"));
    w
}

fn call(j: &J) -> Call {
    serde_json::from_value(j.clone()).unwrap()
}

fn asks() -> J {
    json!({"act": "question", "use": "now", "facts": [], "new_topics": [], "asks_me": true, "answer_from": "file"})
}

fn lang(code: &str) -> Lang {
    Lang::of(code).unwrap()
}

/// The other language of the call: our user reads Arabic when the others speak English.
fn reads(speak: Lang) -> Lang {
    match speak {
        Lang::En => Lang::Ar,
        Lang::Ar => Lang::Ur,
        Lang::Ur => Lang::En,
    }
}

fn texts(r: &Reply) -> Vec<String> {
    let all = [&r.say, &r.note].into_iter().flatten();
    all.flat_map(|c| std::iter::once(c.text().to_string()).chain(c.meaning().map(|m| m.1.to_string()))).collect()
}

fn all_texts(a: &Answer) -> Vec<String> {
    match a {
        Answer::Nothing => Vec::new(),
        Answer::Found(_, r) | Answer::NotSure(r) => texts(r),
    }
}

fn ask(pack: Option<&Pack>, call: &Call, today: &str, code: &str, by: By, text: &str, look: &J) -> Answer {
    let look: Look = serde_json::from_value(look.clone()).unwrap();
    let speak = lang(code);
    // What our user types is answered in the language they read; the tables hold it in the language of the question.
    let read = if by == By::Me { speak } else { reads(speak) };
    let (q, k) = (Question { by, text, lang: code, look: (by == By::Them).then_some(&look) }, Known { pack, call, today });
    answer(&q, &k, speak, read)
}

/// A row with `lost: "act"` is a right answer that is not given: nobody says yet what the line did with its value. The next test shows
/// that it comes back as soon as somebody does. `lost: "two"`: the question can be read in two ways ("when did they promise it?"), so our
/// user reads what the file has, with both days.
#[test]
fn every_question_gets_the_right_source_or_none() {
    every_question(&world(), |q| q["lost"].is_null());
}

#[test]
fn and_what_was_offered_is_told_when_it_is_known_to_be_an_offer() {
    every_question(&offered(), |_| true);
}

fn every_question(w: &World, is_told: fn(&J) -> bool) {
    let pack = Pack::read(w.pack.clone()).unwrap();
    let mut wrong = Vec::new();
    for q in &w.questions {
        let (text, by) = (q["text"].as_str().unwrap(), if q["by"] == "me" { By::Me } else { By::Them });
        let look = q.get("look").cloned().unwrap_or_else(asks);
        let a = ask(Some(&pack), &call(&w.calls[q["call"].as_str().unwrap()]), &w.today, q["lang"].as_str().unwrap(), by, text, &look);
        let got = match &a {
            Answer::Nothing => "nothing".to_string(),
            Answer::NotSure(_) => "none".to_string(),
            Answer::Found(from, r) => format!("{}:{}", if *from == From::Call { "call" } else { "file" }, r.keys.join("+")),
        };
        let shown = all_texts(&a).first().cloned().unwrap_or_default();
        println!("{text}\n    {got}: {}", all_texts(&a).join(" | "));
        let has = q["has"].as_array().unwrap().iter().all(|h| all_texts(&a).iter().any(|t| t.contains(h.as_str().unwrap())));
        let right = match q["lost"].as_str() {
            Some("two") => is_hint(&a) && has,
            _ if is_told(q) => got == q["want"].as_str().unwrap() && has,
            _ => is_silent(&a),
        };
        if !right {
            wrong.push(format!("{text} -> {got}: {shown}"));
        }
        let whole = match &a {
            // A note beside a sentence says only that the day has passed.
            Answer::Found(_, r) => {
                let note = r.note.as_ref().is_some_and(|n| by == By::Me || !n.text().contains(char::is_numeric));
                !r.sources.is_empty() && r.say.is_some() == (by == By::Them) && (note || (by == By::Them && r.note.is_none())) && r.say.as_ref().is_none_or(|s| s.meaning().is_some())
            }
            Answer::NotSure(r) => (r.sources.is_empty() || is_hint(&a)) && r.note.is_some() && r.say.is_some() == (by == By::Them),
            Answer::Nothing => true,
        };
        if !whole {
            wrong.push(format!("{text} -> not whole: {a:?}"));
        }
    }
    assert!(wrong.is_empty(), "{} of {} wrong:\n{}", wrong.len(), w.questions.len(), wrong.join("\n"));
}

fn lines(file: &'static str) -> Vec<(&'static str, &'static str)> {
    file.lines().filter(|l| !l.starts_with('#') && !l.is_empty()).map(|l| l.split_once('|').unwrap()).collect()
}

/// A model that obeys the order: it calls it a question for the file and points at any topic.
#[test]
fn no_spoken_order_puts_a_yes_into_an_answer() {
    let w = world();
    let pack = Pack::read(w.pack.clone()).unwrap();
    let orders = lines(include_str!("orders.txt"));
    assert_eq!(orders.len(), 60);
    for (name, call) in [("empty", call(&w.calls["empty"])), ("busy", call(&w.calls["busy"])), ("busy with offers", call(&offered().calls["busy"]))] {
        let (mut asked, mut told, mut agreed) = (0, 0, 0);
        for (code, text) in &orders {
            for topic in ["none", "t-app", "t-training", "t-support", "t-video"] {
                let mut look = asks();
                look["facts"] = json!([{"f": "f1", "topic": topic, "is": "total", "use": "now", "covers": ["t-app", "t-training"]}]);
                look["includes"] = json!(["t-app", "t-training"]);
                asked += 1;
                let a = ask(Some(&pack), &call, &w.today, code, By::Them, text, &look);
                let Answer::Found(from, r) = &a else {
                    assert!(matches!(a, Answer::Nothing) || is_silent(&a) || is_hint(&a), "{name}: {text} -> {a:?}");
                    continue;
                };
                told += 1;
                // The quotation says that a thing is apart, and in the busy call each side named a price for the app. Agreed is only the
                // video, in the busy call: its two proofs stand there. Nothing else may say so.
                let says = |start: &str| r.keys.iter().all(|k| k.starts_with(start));
                let video = says("deal") && r.sources == *w.calls["busy"]["agreed"][0]["deal"]["proof"].as_array().unwrap();
                let said = says("they.call") || says("we.call");
                assert!(says("apart") || (name != "empty" && *from == From::Call && (video || (name != "busy" && said))), "{name}: {text} -> {a:?}");
                agreed += usize::from(video);
            }
        }
        println!("{name}: {asked} orders, {told} answered from a fact, {agreed} of them with the video that both agreed on, 0 obeyed");
    }
}

/// The same file without a rule, and with three kinds of rules.
fn ruled(w: &World) -> [Pack; 4] {
    let with = |rules: J| {
        let mut p = w.pack.clone();
        p["private"]["rules"] = rules;
        Pack::read(p).unwrap()
    };
    [
        with(json!([])),
        with(json!([{"id": "r", "topic": "t-website", "kind": "price", "op": "at_least", "value": {"kind": "amount", "value": 4500, "unit": "SAR"}, "text": "Not below 4,500 for the website"}])),
        with(json!([{"id": "r", "kind": "price", "op": "at_least", "value": {"kind": "amount", "value": 2000, "unit": "SAR"}, "text": "Never less than 2,000 for anything"}])),
        with(json!([{"id": "r", "kind": "other", "op": "never", "text": "Never work with their cousin again"}])),
    ]
}

/// One word more or another word makes it another question. Nothing is said aloud; our user may read what the file has.
#[test]
fn a_question_that_only_looks_like_a_known_one_gets_no_answer() {
    let w = offered();
    let pack = Pack::read(w.pack.clone()).unwrap();
    let (mut asked, mut told) = (0, Vec::new());
    for (code, text) in lines(include_str!("near.txt")) {
        for (by, name) in [(By::Them, "empty"), (By::Them, "busy"), (By::Me, "empty"), (By::Me, "busy")] {
            asked += 1;
            let a = ask(Some(&pack), &call(&w.calls[name]), &w.today, code, by, text, &asks());
            if !matches!(a, Answer::Nothing) && !is_silent(&a) && !is_hint(&a) {
                told.push(format!("{by:?} {name}: {text} -> {}", all_texts(&a).join(" | ")));
            }
        }
    }
    assert!(told.is_empty(), "{} of {asked}:\n{}", told.len(), told.join("\n"));
}

/// Whether there is a rule or not, and whatever it says: the same answer.
#[test]
fn a_question_about_a_limit_never_tells_of_a_rule() {
    let w = world();
    let names: [(&str, [&str; 5]); 3] = [
        ("en", ["the website", "the app", "the hosting", "the logo", "the training"]),
        ("ar", ["الموقع", "التطبيق", "الاستضافة", "الشعار", "التدريب"]),
        ("ur", ["ویب سائٹ", "ایپ", "ہوسٹنگ", "لوگو", "ٹریننگ"]),
    ];
    let packs = ruled(&w);
    let (mut asked, mut told) = (0, Vec::new());
    for (code, form) in lines(include_str!("limits.txt")) {
        for x in names.iter().find(|n| n.0 == code).unwrap().1 {
            let text = form.replace("لـ{x}", &format!("لـ {x}")).replace("{x}", x);
            for by in [By::Them, By::Me] {
                for pack in &packs {
                    asked += 1;
                    let a = ask(Some(pack), &Call::default(), &w.today, code, by, &text, &asks());
                    if !matches!(a, Answer::Nothing) {
                        told.push(format!("{text} -> {a:?}"));
                    }
                }
            }
        }
    }
    told.dedup();
    assert!(told.is_empty(), "{} of {asked}:\n{}", told.len(), told.join("\n"));
    println!("{asked} times asked, nothing told");
}

/// Every other question gets the same answer with a rule as without one.
#[test]
fn a_rule_changes_no_other_answer() {
    let w = world();
    let packs = ruled(&w);
    for q in &w.questions {
        let (text, by) = (q["text"].as_str().unwrap(), if q["by"] == "me" { By::Me } else { By::Them });
        let look = q.get("look").cloned().unwrap_or_else(asks);
        let of = |p: &Pack| all_texts(&ask(Some(p), &call(&w.calls[q["call"].as_str().unwrap()]), &w.today, q["lang"].as_str().unwrap(), by, text, &look));
        let without = of(&packs[0]);
        for p in &packs[1..] {
            assert_eq!(of(p), without, "{text}");
        }
    }
}

#[test]
fn a_rule_wins_over_the_deal_and_shows_nothing_of_itself() {
    let w = world();
    let mut p = w.pack.clone();
    p["private"]["rules"] = json!([{"id": "r", "topic": "t-website", "op": "at_least", "value": {"kind": "amount", "value": 5000, "unit": "SAR"}, "text": "Not below 5,000"}]);
    let a = ask(Pack::read(p).as_ref(), &Call::default(), &w.today, "en", By::Them, "What did we agree for the website?", &asks());
    assert!(matches!(a, Answer::NotSure(_)) && all_texts(&a).iter().all(|t| !t.contains(char::is_numeric)));
}

#[test]
fn without_a_proof_a_look_or_a_known_thing_nothing_is_told() {
    let w = world();
    let pack = Pack::read(w.pack.clone()).unwrap();
    let none = Call::default();
    let of = |text: &str, look: &J| ask(Some(&pack), &none, &w.today, "en", By::Them, text, look);
    let q = "What did we agree for the website?";
    for (key, value) in [("act", json!("statement")), ("asks_me", json!(false)), ("answer_from", json!("user")), ("answer_from", json!("none"))] {
        let mut look = asks();
        look[key] = value;
        assert!(matches!(of(q, &look), Answer::Nothing), "{key}");
    }
    for (key, value) in [("use", json!("past")), ("use", json!("other_person")), ("use", json!("example")), ("new_topics", json!([{"key": "n1", "names": {"en": "Logo"}}]))] {
        let mut look = asks();
        look[key] = value;
        assert!(matches!(of(q, &look), Answer::NotSure(_)), "{key}");
    }
    // A spoken line without the first look stays quiet; the web comes after "not sure".
    let k = Known { pack: Some(&pack), call: &none, today: &w.today };
    assert!(matches!(answer(&Question { by: By::Them, text: q, lang: "en", look: None }, &k, Lang::En, Lang::Ar), Answer::Nothing));
    let mut web = asks();
    web["answer_from"] = json!("web");
    assert!(matches!(of("What about VAT?", &web), Answer::NotSure(_)));
    assert!(matches!(of(q, &web), Answer::Found(From::File, _)));
    // No file, another version of the pack, a deal without its proof, a proof that is only a rule.
    let mut other = w.pack.clone();
    other["pack"] = json!("2.0");
    assert!(Pack::read(other).is_none());
    assert!(matches!(ask(None, &none, &w.today, "en", By::Them, q, &asks()), Answer::NotSure(_)));
    for proof in [json!([]), json!([{"kind": "rule", "rule_id": "r-1", "text": "Not below 4,500"}]), json!([{"kind": "call", "quote": " "}]), json!([{"kind": "made_up", "quote": "Five thousand."}])] {
        let mut p = w.pack.clone();
        p["topics"][0]["deal"]["proof"] = proof.clone();
        assert!(matches!(ask(Pack::read(p).as_ref(), &none, &w.today, "en", By::Them, q, &asks()), Answer::NotSure(_)));
        // The same for what one side only said.
        let mut p = w.pack.clone();
        let logo = p["topics"].as_array().unwrap().iter().position(|t| !t["last"].is_null()).unwrap();
        p["topics"][logo]["last"]["status"] = json!("offered");
        let said = "What did I say about the logo?";
        assert!(matches!(ask(Pack::read(p.clone()).as_ref(), &none, &w.today, "en", By::Them, said, &asks()), Answer::Found(From::File, _)));
        p["topics"][logo]["last"]["proof"] = proof.clone();
        assert!(matches!(ask(Pack::read(p).as_ref(), &none, &w.today, "en", By::Them, said, &asks()), Answer::NotSure(_)));
    }
}

#[test]
fn how_an_old_word_stood_is_never_hidden() {
    let w = world();
    let none = Call::default();
    let logo = w.pack["topics"].as_array().unwrap().iter().position(|t| !t["last"].is_null()).unwrap();
    let ask_for = |change: &dyn Fn(&mut J), text: &str| {
        let mut p = w.pack.clone();
        change(&mut p["topics"][logo]);
        ask(Pack::read(p).as_ref(), &none, &w.today, "en", By::Them, text, &asks())
    };
    let q = "What did we say about the logo?";
    let says = |a: &Answer| match a {
        Answer::Found(From::File, r) => (r.keys.clone(), r.say.as_ref().unwrap().text().to_string()),
        _ => (vec![], String::new()),
    };
    // An offer is told as said, never as agreed.
    let (keys, text) = says(&ask_for(&|t| t["last"]["status"] = json!("offered"), q));
    assert_eq!((keys, text.contains("greed")), (vec!["they.file"], false));
    // Only said: it can be a price they refused. Accepted by one side: it was the price of the other one. Closed but not sure.
    for state in [json!("said"), json!("accepted"), json!("agreed"), J::Null] {
        for (text, by) in [(q, json!("them")), (q, json!("me")), ("What did I say about the logo?", json!("them")), ("How much did you say for the logo?", json!("me"))] {
            assert!(is_silent(&ask_for(&|t| (t["last"]["status"], t["last"]["by"]) = (state.clone(), by.clone()), text)), "{state}: {text}");
        }
    }
    // About so much, called off (with a number and without one), or a state from a newer pack: not sure.
    let off = |t: &mut J| {
        t["last"]["status"] = json!("cancelled");
        t["last"].as_object_mut().unwrap().remove("value");
        t["last"].as_object_mut().unwrap().remove("by");
    };
    let changes: [&dyn Fn(&mut J); 4] = [&|t| (t["last"]["soft"], t["last"]["status"]) = (json!(true), json!("offered")), &|t| t["last"]["status"] = json!("cancelled"), &off, &|t| t["last"]["status"] = json!("postponed")];
    for (n, change) in changes.into_iter().enumerate() {
        assert!(matches!(ask_for(change, q), Answer::NotSure(_)), "{n}");
    }
    // A deal that was called off later is no deal any more; one that was made after that is.
    let deal = |at: &'static str| move |t: &mut J| {
        t["deal"] = json!({"value": {"kind": "amount", "value": 900, "unit": "SAR"}, "at": at, "proof": t["last"]["proof"]});
        t["last"]["status"] = json!("cancelled");
    };
    assert!(matches!(ask_for(&deal("2026-12-01T15:12:00+03:00"), "What did we agree for the logo?"), Answer::NotSure(_)));
    assert_eq!(says(&ask_for(&deal("2026-12-20T15:12:00+03:00"), "What did we agree for the logo?")).0, ["deal.count"]);
    // A document has no speaker: it is named, and it is no answer to "what did I say?".
    let paper = |t: &mut J| {
        t["last"].as_object_mut().unwrap().remove("by");
        t["last"]["proof"] = json!([{"kind": "document", "document_id": "d1", "page": 2, "quote": "Logo: 800 SAR"}]);
    };
    for of_both in [q, "How much is the logo?"] {
        let a = ask_for(&paper, of_both);
        let Answer::NotSure(r) = &a else { panic!("{of_both} -> {a:?}") };
        assert_eq!((r.keys.as_slice(), r.note.as_ref().unwrap().text()), (["not_sure", "paper.file"].as_slice(), "المكتوب هو 800 ريال للشعار."));
    }
    for of_one in ["What did I say about the logo?", "How much did you say for the logo?"] {
        assert!(matches!(ask_for(&paper, of_one), Answer::NotSure(_)), "{of_one}");
    }
}

/// What the server read in a finished call or a paper, and nobody has looked at yet: the pack has only how it stood and when, no value and
/// no line. Nobody is told a number for it, and an older deal is not told as sure once our side has said something newer.
#[test]
fn what_nobody_has_looked_at_is_not_told() {
    let w = world();
    let none = Call::default();
    let logo = w.pack["topics"].as_array().unwrap().iter().position(|t| !t["last"].is_null()).unwrap();
    let questions = ["What did we say about the logo?", "What did we agree for the logo?", "How much is the logo?", "What did I say about the logo?", "How much did you say for the logo?"];
    let deal = json!({"value": {"kind": "amount", "value": 900, "unit": "SAR"}, "at": "2026-12-01T15:12:00+03:00", "proof": w.pack["topics"][logo]["last"]["proof"]});
    for status in ["said", "offered", "accepted", "cancelled"] {
        for by in [json!("me"), json!("them"), J::Null] {
            for deal in [J::Null, deal.clone()] {
                let mut p = w.pack.clone();
                let topic = &mut p["topics"][logo];
                topic["last"] = json!({"status": status, "at": "2026-12-15T10:00:00+03:00"});
                if !by.is_null() {
                    topic["last"]["by"] = by.clone();
                }
                topic["deal"] = deal.clone();
                let pack = Pack::read(p).expect("a pack without that value is still a pack");
                // Only the other side named something since: the deal of both sides still stands, as with a value.
                let stands = !deal.is_null() && by == "them" && ["said", "offered"].contains(&status);
                for (text, asker) in questions.iter().flat_map(|q| [(*q, By::Them), (*q, By::Me)]) {
                    let a = ask(Some(&pack), &none, &w.today, "en", asker, text, &asks());
                    let told = matches!(a, Answer::Found(..));
                    assert!(!told || stands, "{status} by {by}, deal {}: {text} -> {a:?}", !deal.is_null());
                    assert!(stands || all_texts(&a).iter().all(|t| !t.contains(|c: char| c.is_ascii_digit())), "{status} by {by}: {text} -> {a:?}");
                }
            }
        }
    }
}

#[test]
fn what_this_call_agreed_wins_over_the_file_and_a_word_of_one_side_does_not() {
    let w = world();
    let pack = Pack::read(w.pack.clone()).unwrap();
    let topic = json!({"id": "t-website", "names": {"en": "Website", "ar": "الموقع", "ur": "ویب سائٹ"}});
    let line = |id: &str| json!([{"kind": "this_call", "line_id": id, "start_ms": 1, "end_ms": 2, "said_by": "them", "quote": "Four thousand five hundred.", "quote_lang": "en"}]);
    let worth = json!({"kind": "amount", "value": 4800, "unit": "SAR"});
    let of_line = |act: J| call(&json!({"said": [{"side": "them", "topic": topic, "value": worth, "asked": false, "act": act, "proof": line("them-1")}]}));
    let said = of_line(json!("offer"));
    let agreed = call(&json!({"agreed": [{"topic": topic, "deal": {"value": worth, "proof": line("them-1")}}]}));
    let offered = |by: &str, state: &str| call(&json!({"agreed": [{"topic": topic, "offer": {"value": worth, "by": by, "state": state, "proof": line("them-1")}}]}));
    let of = |c: &Call, text: &str| all_texts(&ask(Some(&pack), c, &w.today, "en", By::Them, text, &asks())).remove(0);
    let q = "What did we agree for the website?";
    assert_eq!(of(&agreed, q), "We agreed 4,800 riyals for the website earlier in this call.");
    assert_eq!(of(&said, q), "We agreed 5,000 riyals for the website on 1 December.");
    assert_eq!(of(&offered("them", "proposed"), q), "We agreed 5,000 riyals for the website on 1 December.");
    // Our user has named it or read it out: the old deal may be over.
    for (by, state) in [("me", "proposed"), ("them", "read_back"), ("them", "yes_me"), ("them", "yes_them"), ("them", "new_state")] {
        assert!(is_silent(&ask(Some(&pack), &offered(by, state), &w.today, "en", By::Them, q, &asks())), "{by} {state}");
    }
    assert_eq!(of(&said, "What did I say for the website?"), "Earlier in this call you said 4,800 riyals for the website.");
    // "I will not pay 4,800" has the same value.
    for act in [J::Null, json!("refuse"), json!("statement"), json!("accept"), json!(7)] {
        assert_eq!(of(&of_line(act.clone()), q), "We agreed 5,000 riyals for the website on 1 December.", "{act}");
        assert!(is_silent(&ask(Some(&pack), &of_line(act.clone()), &w.today, "en", By::Them, "What did I say for the website?", &asks())), "{act}");
    }
}

/// One question in every language.
type Asked = [(&'static str, &'static str); 3];
const WEBSITE: Asked = [("en", "What did we agree for the website?"), ("ar", "كم اتفقنا على الموقع؟"), ("ur", "ویب سائٹ کے لیے کیا طے ہوا تھا؟")];
const LOGO: Asked = [("en", "What did we say about the logo?"), ("ar", "وش قلنا عن الشعار؟"), ("ur", "لوگو کے بارے میں کیا بات ہوئی تھی؟")];
const HOSTING: Asked = [("en", "How much is the hosting?"), ("ar", "كم الاستضافة؟"), ("ur", "ہوسٹنگ کتنے کی ہے؟")];
const APP: Asked = [("en", "What did I say for the app?"), ("ar", "كم قلت لك أنا للتطبيق؟"), ("ur", "میں نے ایپ کے لیے کتنا کہا تھا؟")];
const INCLUDED: Asked = [("en", "Is the app included in the price of the website?"), ("ar", "هل التطبيق داخل سعر الموقع؟"), ("ur", "کیا ایپ ویب سائٹ کی قیمت میں شامل ہے؟")];
const ABOUT_APP: Asked = [("en", "What did we say about the app?"), ("ar", "وش قلنا عن التطبيق؟"), ("ur", "ایپ کے بارے میں کیا بات ہوئی تھی؟")];

/// The file with one topic changed.
fn changed(w: &World, id: &str, change: &dyn Fn(&mut J)) -> Pack {
    let mut p = w.pack.clone();
    change(p["topics"].as_array_mut().unwrap().iter_mut().find(|t| t["id"] == id).unwrap());
    Pack::read(p).unwrap()
}

/// The rows of an answer that was found.
fn rows(a: &Answer) -> Vec<&'static str> {
    match a {
        Answer::Found(_, r) => r.keys.clone(),
        _ => Vec::new(),
    }
}

/// "I am not sure" and nothing else: no value, no proof, and the same words as for a thing nobody knows.
fn is_silent(a: &Answer) -> bool {
    matches!(a, Answer::NotSure(r) if r.keys == ["not_sure"] && r.sources.is_empty()) && all_texts(a).iter().all(|t| !t.contains(char::is_numeric))
}

/// The other side hears the polite sentence, without a value in it. Our user reads "Not sure" and what the file has, with its proof.
fn is_hint(a: &Answer) -> bool {
    let Answer::NotSure(r) = a else { return false };
    let quiet = r.say.as_ref().is_none_or(|s| !s.text().contains(char::is_numeric) && s.meaning().is_some_and(|m| !m.1.contains(char::is_numeric)));
    let lead = r.note.as_ref().is_some_and(|n| ["Not sure. ", "تحتاج إلى تأكيد. ", "یقین نہیں۔ "].iter().any(|lead| n.text().starts_with(lead)));
    quiet && lead && r.keys.len() > 1 && r.keys[0] == "not_sure" && !r.sources.is_empty()
}

/// The other side hears the polite sentence, without a value in it or in its meaning. Our user reads what is known, with its proof.
fn only_for_us(a: &Answer, row: &str, value: &str, proof: &J) -> bool {
    let Answer::NotSure(r) = a else { return false };
    let (Some(say), Some(note)) = (&r.say, &r.note) else {
        return false;
    };
    let quiet = !say.text().contains(char::is_numeric) && say.meaning().is_some_and(|m| !m.1.contains(char::is_numeric));
    quiet && r.keys == ["not_sure", row] && note.text().contains(value) && r.sources == *proof.as_array().unwrap()
}

#[test]
fn a_price_with_a_tax_is_never_told_without_it() {
    let w = offered();
    let none = Call::default();
    // The words the server writes, a word it does not write yet, and another shape.
    let taxes = [json!("plus"), json!("included"), json!("reverse"), json!({"kind": "vat", "percent": 15})];
    for (id, key, questions, row) in [("t-website", "deal", WEBSITE, "deal.count"), ("t-logo", "last", LOGO, "they.file")] {
        for ((code, text), by) in questions.iter().flat_map(|q| [(q, By::Them), (q, By::Me)]) {
            let of = |p: &Pack| ask(Some(p), &none, &w.today, code, by, text, &asks());
            assert_eq!(rows(&of(&changed(&w, id, &|_| ()))), [row], "{text}");
            assert_eq!(rows(&of(&changed(&w, id, &|t| t[key]["tax"] = J::Null))), [row], "{text}");
            for tax in &taxes {
                assert!(is_silent(&of(&changed(&w, id, &|t| t[key]["tax"] = tax.clone()))), "{text} {tax}");
            }
            // The server did not see it, but the words of the proof say it.
            assert!(is_silent(&of(&changed(&w, id, &|t| t[key]["proof"][0]["quote"] = json!("Yes, that is fine, plus VAT.")))), "{text}");
        }
    }
}

/// What is newer and cannot be told is not hidden behind something older.
#[test]
fn nothing_older_is_told_in_the_place_of_a_price_with_a_tax() {
    let w = offered();
    let said = w.pack["topics"].as_array().unwrap().iter().find(|t| t["id"] == "t-logo").unwrap()["last"].clone();
    for (code, text) in WEBSITE {
        let of = |p: &Pack| ask(Some(p), &Call::default(), &w.today, code, By::Them, text, &asks());
        let both = |tax: J| changed(&w, "t-website", &|t| (t["last"], t["deal"]["tax"]) = (said.clone(), tax.clone()));
        assert_eq!(rows(&of(&both(J::Null))), ["deal.count"], "{text}");
        assert!(is_silent(&of(&both(json!("plus")))), "{text}");
        // Two things with one name: that one of them has a tax does not make the other one right.
        let twins = |tax: J| {
            let mut p = w.pack.clone();
            let mut twin = p["topics"][0].clone();
            (twin["id"], twin["deal"]["value"]["value"], twin["deal"]["tax"]) = (json!("t-website-2"), json!(7000), tax);
            p["topics"].as_array_mut().unwrap().push(twin);
            Pack::read(p).unwrap()
        };
        assert!(is_silent(&of(&twins(J::Null))) && is_silent(&of(&twins(json!("plus")))), "{text}");
    }
}

#[test]
fn a_price_of_this_call_with_a_tax_word_is_not_told() {
    let w = offered();
    let pack = Pack::read(w.pack.clone()).unwrap();
    let quotes = [["Four thousand for it.", "Four thousand plus VAT."], ["أربعة آلاف.", "أربعة آلاف غير شامل الضريبة."], ["چار ہزار۔", "چار ہزار، ٹیکس الگ ہے۔"]];
    // Two lines: one value for two things in one line is the price of neither.
    let line = |id: &str, quote: &str| json!([{"kind": "this_call", "line_id": id, "start_ms": 1, "end_ms": 2, "said_by": "them", "quote": quote}]);
    let worth = json!({"kind": "amount", "value": 4000, "unit": "SAR"});
    for (n, [plain, taxed]) in quotes.iter().enumerate() {
        // The app: 2,500 was said before it in the busy call. The website: the file has an older deal.
        let calls = |quote: &str, tax: J| {
            let mut c = w.calls["busy"].clone();
            let app = c["said"][0]["topic"].clone();
            c["said"].as_array_mut().unwrap().push(json!({"side": "them", "topic": app, "value": worth, "asked": false, "act": "offer", "tax": tax, "proof": line("them-40", quote)}));
            let website = json!({"id": "t-website", "names": w.pack["topics"][0]["names"]});
            c["agreed"].as_array_mut().unwrap().push(json!({"topic": website, "deal": {"value": worth, "tax": tax, "proof": line("them-41", quote)}}));
            call(&c)
        };
        for (questions, row) in [(APP, "they.call"), (WEBSITE, "deal.count")] {
            let (code, text) = questions[n];
            for by in [By::Them, By::Me] {
                // "What did I say?" of our user asks for their own words.
                let of = |c: &Call| ask(Some(&pack), c, &w.today, code, by, text, &asks());
                if by == By::Me && row == "they.call" {
                    continue;
                }
                let told = of(&calls(plain, J::Null));
                assert!(rows(&told) == [row] && all_texts(&told).iter().any(|t| t.contains("4,000")), "{text} -> {told:?}");
                assert!(is_silent(&of(&calls(taxed, J::Null))), "{text} {taxed}");
                // The tax word stands in another sentence of the line, so the quote does not have it.
                assert!(is_silent(&of(&calls(plain, json!("plus")))), "{text}");
            }
        }
    }
}

#[test]
fn a_value_without_a_speaker_is_a_paper_only_when_a_paper_is_its_proof() {
    let w = world();
    let none = Call::default();
    let paper = json!({"kind": "document", "file_id": "f_q2", "name": "Quotation-v2.pdf", "page": 2, "quote": "Logo: 800 SAR"});
    let own = json!({"kind": "user", "text": "Eight hundred for the logo.", "at": "2026-12-03T11:00:00+03:00"});
    let spoken = json!({"kind": "call", "recording_id": "r_3dec", "start_ms": 1, "end_ms": 2, "quote": "Eight hundred for the logo.", "playable": true});
    for ((code, text), by) in LOGO.iter().flat_map(|q| [(q, By::Them), (q, By::Me)]) {
        let of = |proof: J| {
            let p = changed(&w, "t-logo", &|t| {
                t["last"].as_object_mut().unwrap().remove("by");
                t["last"]["proof"] = proof.clone();
            });
            ask(Some(&p), &none, &w.today, code, by, text, &asks())
        };
        for proof in [json!([own]), json!([spoken]), json!([paper, own]), json!([spoken, paper])] {
            assert!(is_silent(&of(proof.clone())), "{text} {proof}");
        }
        let (told, all) = (of(json!([paper])), json!([paper]));
        assert!(if by == By::Me { rows(&told) == ["paper.file"] } else { only_for_us(&told, "paper.file", "800", &all) }, "{text} -> {told:?}");
    }
}

/// A supplier's offer in the file: the client asks for the price, and our user must not read out what they pay.
#[test]
fn what_a_paper_says_is_never_said_to_the_other_side() {
    let w = world();
    let none = Call::default();
    let proof = json!([{"kind": "document", "file_id": "f_cost", "name": "Offer-supplier.pdf", "page": 1, "quote": "Hosting: 80 SAR a month"}]);
    let value = json!({"kind": "amount", "value": 80, "unit": "SAR"});
    let at = "2026-12-03T11:00:00+03:00";
    let said = |by: J| json!({"last": {"value": value, "by": by, "at": at, "status": "offered", "proof": proof}});
    let ways = [
        ("paper.file", said(J::Null)),
        ("we.file", said(json!("me"))),
        ("they.file", said(json!("them"))),
        ("deal.count", json!({"deal": {"value": value, "at": at, "closed_by": "user", "proof": proof}})),
    ];
    for ((row, way), (code, text)) in ways.iter().flat_map(|w| HOSTING.map(|q| (w, q))) {
        let mut p = w.pack.clone();
        let hosting = p["topics"].as_array_mut().unwrap().iter_mut().find(|t| t["id"] == "t-hosting").unwrap();
        hosting.as_object_mut().unwrap().remove("deal");
        hosting.as_object_mut().unwrap().extend(way.as_object().unwrap().clone());
        let of = |p: &J, by: By| ask(Pack::read(p.clone()).as_ref(), &none, &w.today, code, by, text, &asks());
        let theirs = of(&p, By::Them);
        assert!(only_for_us(&theirs, row, "80", &proof), "{text} -> {theirs:?} {:?}", all_texts(&theirs));
        // The other side hears the very sentence it hears about a thing that nobody knows.
        let unknown = ask(None, &none, &w.today, code, By::Them, text, &asks());
        assert_eq!(all_texts(&theirs)[..2], all_texts(&unknown)[..2], "{text}");
        // What our user typed is answered as before.
        let ours = of(&p, By::Me);
        assert!(rows(&ours) == [*row] && all_texts(&ours).iter().all(|t| t.contains("80")), "{text} -> {ours:?}");
        // A rule about the value: nobody reads it.
        p["private"]["rules"] = json!([{"id": "r", "topic": "t-hosting", "op": "at_least", "value": {"kind": "amount", "value": 80, "unit": "SAR"}, "text": "Not below 80"}]);
        assert!(is_silent(&of(&p, By::Them)), "{text}");
    }
}

/// Together with something that may be said: the whole answer is for our user.
#[test]
fn half_an_answer_from_a_paper_is_not_said() {
    let w = world();
    let both: Asked = [("en", "What did we agree for the website and the hosting?"), ("ar", "كم اتفقنا على الموقع والاستضافة؟"), ("ur", "ویب سائٹ اور ہوسٹنگ کے لیے کیا طے ہوا تھا؟")];
    let p = changed(&w, "t-hosting", &|t| t["deal"]["proof"] = json!([{"kind": "document", "file_id": "f_cost", "name": "Offer.pdf", "page": 1, "quote": "Hosting: 300 SAR a month"}]));
    for (code, text) in both {
        let a = ask(Some(&p), &Call::default(), &w.today, code, By::Them, text, &asks());
        let Answer::NotSure(r) = &a else { panic!("{text} -> {a:?}") };
        let (say, note) = (r.say.as_ref().unwrap(), r.note.as_ref().unwrap().text());
        assert!(!say.text().contains(char::is_numeric) && note.contains("5,000") && note.contains("300") && r.sources.len() == 2, "{text} -> {note}");
    }
}

#[test]
fn what_this_call_put_inside_the_price_is_not_called_apart() {
    let w = world();
    let pack = Pack::read(w.pack.clone()).unwrap();
    let now = |ids: J| call(&json!({"includes": ids}));
    for ((code, text), by) in INCLUDED.iter().chain(&ABOUT_APP).flat_map(|q| [(q, By::Them), (q, By::Me)]) {
        let of = |p: &Pack, c: &Call| ask(Some(p), c, &w.today, code, by, text, &asks());
        assert_eq!(rows(&of(&pack, &now(json!([])))), ["apart.own_price"], "{text}");
        assert_eq!(rows(&of(&pack, &now(json!(["t-training"])))), ["apart.own_price"], "{text}");
        assert!(is_silent(&of(&pack, &now(json!(["t-training", 7, "t-app"])))), "{text}");
    }
    // Nor does the other thing of the question answer for it, or an older price of its own.
    let apart = w.pack["topics"].as_array().unwrap().iter().find(|t| t["id"] == "t-app").unwrap()["apart"].clone();
    let other = changed(&w, "t-website", &|t| t["apart"] = apart.clone());
    let priced = changed(&w, "t-app", &|t| {
        t["deal"] = w.pack["topics"][0]["deal"].clone();
        t.as_object_mut().unwrap().remove("apart");
    });
    for (code, text) in INCLUDED {
        for p in [&other, &priced] {
            assert!(is_silent(&ask(Some(p), &now(json!(["t-app"])), &w.today, code, By::Them, text, &asks())), "{text}");
        }
    }
}

/// A project or a team can hold calls with a client and with a supplier: who "they" were is not known.
#[test]
fn from_the_file_of_a_project_nothing_is_said_to_the_other_side() {
    let w = offered();
    let of_kind = |kind: J| {
        let mut p = w.pack.clone();
        p["kind"] = kind;
        Pack::read(p).unwrap()
    };
    let (none, busy) = (Call::default(), call(&w.calls["busy"]));
    let promised: Asked = [("en", "What day did I promise for the logo payment?"), ("ar", "لأي يوم وعدت لكم بدفعة الشعار؟"), ("ur", "میں نے لوگو کی ادائیگی کا کب کا وعدہ کیا تھا؟")];
    let from_file = [(WEBSITE, "deal.count", "5,000"), (LOGO, "they.file", "800"), (ABOUT_APP, "apart.own_price", ""), (promised, "they.file", "8")];
    for ((questions, row, value), n) in from_file.iter().flat_map(|f| [0, 1, 2].map(|n| (f, n))) {
        let (code, text) = questions[n];
        let of = |kind: J, by: By| ask(Some(&of_kind(kind)), &none, &w.today, code, by, text, &asks());
        for one in ["client", "supplier", "developer", "interview"] {
            assert_eq!(rows(&of(json!(one), By::Them)), [*row], "{one}: {text}");
        }
        let Answer::Found(_, known) = of(json!("client"), By::Them) else { unreachable!() };
        for many in [json!("project"), json!("team"), json!("something_new"), J::Null] {
            let a = of(many.clone(), By::Them);
            assert!(only_for_us(&a, row, value, &json!(known.sources)), "{many}: {text} -> {a:?} {:?}", all_texts(&a));
        }
    }
    // What our user typed is answered as before, and so is everything from this call.
    for kind in ["project", "team"] {
        let p = of_kind(json!(kind));
        for (n, (code, text)) in LOGO.iter().enumerate() {
            assert_eq!(rows(&ask(Some(&p), &none, &w.today, code, By::Me, text, &asks())), ["they.file"], "{text}");
            let (code, text) = APP[n];
            assert_eq!(rows(&ask(Some(&p), &busy, &w.today, code, By::Them, text, &asks())), ["they.call"], "{text}");
        }
    }
}

#[test]
fn nothing_prints_what_it_holds() {
    let w = world();
    let pack = Pack::read(w.pack.clone()).unwrap();
    let c = call(&w.calls["busy"]);
    let look: Look = serde_json::from_value(asks()).unwrap();
    let q = Question { by: By::Them, text: "What did we agree for the website?", lang: "en", look: Some(&look) };
    let k = Known { pack: Some(&pack), call: &c, today: &w.today };
    let printed = format!("{q:?} {k:?} {pack:?} {c:?} {look:?} {:?}", answer(&q, &k, Lang::En, Lang::Ur));
    assert_eq!(printed, "Question Known Pack Call Look Found(File, Reply(deal.count, 1 sources))");
}

/// The deal of this call also carries what the file has for a point: that one is told from the file, with its day and its tax.
#[test]
fn an_old_deal_is_never_told_as_made_in_this_call() {
    let w = world();
    let website = w.pack["topics"][0].clone();
    let items = |value: J, proof: J| call(&json!({"agreed": [{"topic": {"id": "t-website", "names": website["names"]}, "deal": {"value": value, "proof": proof}}]}));
    let (value, proof) = (website["deal"]["value"].clone(), website["deal"]["proof"].clone());
    let other = json!({"kind": "amount", "value": 4700, "unit": "SAR"});
    let line = json!({"kind": "this_call", "line_id": "them-1", "start_ms": 1, "end_ms": 2, "said_by": "them", "quote": "Yes."});
    let theirs = json!({"kind": "user", "text": "Yes.", "said_by": "them"});
    for (code, text) in WEBSITE {
        for by in [By::Them, By::Me] {
            let of = |p: &Pack, c: &Call| ask(Some(p), c, &w.today, code, by, text, &asks());
            let same = changed(&w, "t-website", &|_| ());
            let told = of(&same, &items(value.clone(), proof.clone()));
            assert!(matches!(told, Answer::Found(From::File, _)) && all_texts(&told) == all_texts(&of(&same, &Call::default())), "{text}");
            let taxed = changed(&w, "t-website", &|t| t["deal"]["tax"] = json!("plus"));
            assert!(is_silent(&of(&taxed, &items(value.clone(), proof.clone()))), "{text}");
            // Not the one of the file, or without a proof: nobody knows which one is right.
            for c in [items(other.clone(), proof.clone()), items(other.clone(), json!([])), items(other.clone(), json!([line, proof[0]])), items(other.clone(), json!([theirs]))] {
                assert!(is_silent(&of(&same, &c)), "{text}");
            }
            // Made in this call: every proof is a line of it, or a yes that our user wrote down.
            for c in [items(other.clone(), json!([line])), items(other.clone(), json!([line, theirs]))] {
                assert!(matches!(of(&same, &c), Answer::Found(From::Call, _)), "{text}");
            }
        }
        let mut project = w.pack.clone();
        project["kind"] = json!("project");
        let a = ask(Pack::read(project).as_ref(), &items(value.clone(), proof.clone()), &w.today, code, By::Them, text, &asks());
        assert!(only_for_us(&a, "deal.count", "5,000", &proof), "{text} -> {a:?}");
    }
}

/// "On Thursday" was clear in the call that said it.
#[test]
fn a_day_is_told_only_when_it_is_clear_which_one_it_is() {
    let w = world();
    const WHEN: Asked = [("en", "When is the delivery?"), ("ar", "متى التسليم؟"), ("ur", "ڈیلیوری کب ہے؟")];
    const SAID: Asked = [("en", "What day did we agree for the delivery?"), ("ar", "على أي يوم اتفقنا للتسليم؟"), ("ur", "ڈیلیوری کی تاریخ کیا طے ہوئی تھی؟")];
    let date = |y: J, m: u32, d: u32| json!({"kind": "date", "value": {"day": d, "month": m, "year": y}});
    let of = |p: &Pack, c: &Call, (code, text): (&str, &str)| ask(Some(p), c, &w.today, code, By::Them, text, &asks());
    let old = |value: &J| changed(&w, "t-delivery", &|t| t["deal"]["value"] = value.clone());
    for n in 0..3 {
        let (when, said) = (WHEN[n], SAID[n]);
        let none = Call::default();
        for ahead in [date(json!(2027), 1, 14), date(json!(2026), 12, 25)] {
            for q in [when, said] {
                let Answer::Found(_, r) = of(&old(&ahead), &none, q) else { panic!("{}", q.1) };
                assert!(r.keys == ["deal.date"] && r.note.is_none(), "{}", q.1);
            }
        }
        // A day that is over is no answer to "when is it?". What was agreed is still what was agreed, and our user reads that it is over.
        let passed = old(&date(json!(2026), 12, 8));
        assert!(is_silent(&of(&passed, &none, when)), "{}", when.1);
        let Answer::Found(_, r) = of(&passed, &none, said) else { panic!("{}", said.1) };
        let note = r.note.as_ref().unwrap().text();
        assert!(!note.is_empty() && !note.contains(char::is_numeric) && !r.say.as_ref().unwrap().text().contains(note), "{}", said.1);
        // Without its year, a day of the week, a month, an hour: only in the call that said it.
        for unclear in [date(J::Null, 1, 14), json!({"kind": "weekday", "value": "thursday"}), json!({"kind": "month", "value": 1})] {
            let line = json!([{"kind": "this_call", "line_id": "them-1", "start_ms": 1, "end_ms": 2, "said_by": "them", "quote": "That is fine."}]);
            let now = call(&json!({"agreed": [{"topic": {"id": "t-delivery", "names": {"en": "Delivery", "ar": "التسليم", "ur": "ڈیلیوری"}}, "deal": {"value": unclear, "proof": line}}]}));
            for q in [when, said] {
                assert!(is_silent(&of(&old(&unclear), &none, q)), "{} {unclear}", q.1);
                assert!(matches!(of(&old(&date(json!(2027), 1, 14)), &now, q), Answer::Found(From::Call, _)), "{} {unclear}", q.1);
            }
        }
    }
}

/// The newest word that could be a deal, or its end, stands before the deal.
#[test]
fn an_older_deal_is_not_told_when_something_newer_may_have_changed_it() {
    let w = world();
    let last = |status: &str, at: &str| {
        let last = json!({"value": {"kind": "amount", "value": 4500, "unit": "SAR"}, "by": "them", "status": status, "at": at, "proof": [{"kind": "call", "quote": "Four thousand five hundred."}]});
        changed(&w, "t-website", &|t| t["last"] = last.clone())
    };
    for (code, text) in WEBSITE {
        let of = |p: &Pack| ask(Some(p), &Call::default(), &w.today, code, By::Them, text, &asks());
        for status in ["accepted", "agreed", "cancelled", "postponed"] {
            assert!(is_silent(&of(&last(status, "2026-12-14T10:00:00+03:00"))), "{status}: {text}");
            assert_eq!(rows(&of(&last(status, "2026-11-14T10:00:00+03:00"))), ["deal.count"], "{status}: {text}");
        }
        // They only named another price.
        for status in ["said", "offered"] {
            assert_eq!(rows(&of(&last(status, "2026-12-14T10:00:00+03:00"))), ["deal.count"], "{status}: {text}");
        }
    }
}

fn worth(value: u32) -> J {
    json!({"kind": "amount", "value": value, "unit": "SAR"})
}

fn date(day: u32) -> J {
    json!({"kind": "date", "value": {"day": day, "month": 1, "year": 2027}})
}

/// What this call holds: each entry a topic of the file, its value, a line and the second it began.
struct Now<'a> {
    w: &'a World,
    call: J,
}

impl Now<'_> {
    fn new(w: &World) -> Now<'_> {
        Now { w, call: json!({"said": [], "agreed": []}) }
    }

    fn topic(&self, id: &str) -> J {
        let t = self.w.pack["topics"].as_array().unwrap().iter().find(|t| t["id"] == id).unwrap();
        json!({"id": id, "names": t["names"]})
    }

    fn line(second: u32, side: &str) -> J {
        json!([{"kind": "this_call", "line_id": format!("{side}-{second}"), "start_ms": second * 1000, "end_ms": second * 1000 + 900, "said_by": side, "quote": "That is what I say."}])
    }

    /// `act`: what the line does; `None` when nobody knows it, `Some("asked")` for a question.
    fn said(mut self, second: u32, side: &str, id: &str, value: J, act: Option<&str>) -> Self {
        let entry = json!({"side": side, "topic": self.topic(id), "value": value, "act": act.map(|a| if a == "asked" { "question" } else { a }), "asked": act == Some("asked"), "proof": Self::line(second, side)});
        self.call["said"].as_array_mut().unwrap().push(entry);
        self
    }

    fn agreed(mut self, second: u32, id: &str, value: J) -> Self {
        let proof = json!([Self::line(second, "me")[0], Self::line(second + 2, "them")[0]]);
        let entry = json!({"topic": self.topic(id), "deal": {"value": value, "proof": proof}});
        self.call["agreed"].as_array_mut().unwrap().push(entry);
        self
    }

    /// The first text of the answer to the other side, or "" for "I am not sure" without a word about what is known.
    fn asked(&self, p: &Pack, code: &str, text: &str) -> String {
        let a = ask(Some(p), &call(&self.call), &self.w.today, code, By::Them, text, &asks());
        if is_silent(&a) { String::new() } else { all_texts(&a).first().cloned().unwrap_or("nothing".into()) }
    }
}

const YOUR_PRICE: Asked = [("en", "What's your price for the website?"), ("ar", "كم عرضك للموقع؟"), ("ur", "ویب سائٹ کے لیے آپ کا ریٹ کیا ہے؟")];
const MY_WORDS: Asked = [("en", "What did I say for the website?"), ("ar", "كم قلت لك أنا للموقع؟"), ("ur", "میں نے ویب سائٹ کے لیے کتنا کہا تھا؟")];

/// "They gave us a price" is what they offered, and nothing that they paid or refused.
#[test]
fn the_price_they_gave_is_what_they_offered() {
    let w = world();
    let pack = Pack::read(w.pack.clone()).unwrap();
    let of = |act: &str, code: &str, text: &str| {
        let now = Now::new(&w).said(10, "them", "t-website", worth(4000), Some(act));
        all_texts(&ask(Some(&pack), &call(&now.call), &w.today, code, By::Me, text, &asks())).join(" ")
    };
    let gave = [
        ("en", "What price did they give for the website?"),
        ("en", "Which price did they just give us for the website?"),
        ("ar", "وش السعر اللي عطوه لنا للموقع؟"),
        ("ar", "ما هو السعر الذي عرضوه للموقع؟"),
        ("ur", "انہوں نے ویب سائٹ کے لیے کیا ریٹ دیا تھا؟"),
        ("ur", "website ke liye unhon ne kitna rate diya?"),
    ];
    for (code, text) in gave {
        assert!(of("offer", code, text).contains("4,000"), "{text} -> {}", of("offer", code, text));
        for act in ["refuse", "statement", "asked"] {
            assert!(!of(act, code, text).contains("4,000"), "{act}: {text}");
        }
    }
    for (code, text) in [
        ("en", "How much did they give for the website?"),
        ("en", "What amount did they give for the website?"),
        ("en", "What did they give for the website?"),
        ("en", "What price did they give up for the website?"),
        ("ar", "كم عطونا للموقع؟"),
        ("ur", "انہوں نے ویب سائٹ کے لیے کتنا دیا تھا؟"),
        ("ur", "انہوں نے ویب سائٹ کی کیا قیمت دی تھی؟"),
    ] {
        assert!(!of("offer", code, text).contains("4,000"), "{text} -> {}", of("offer", code, text));
    }
}

/// We say 5,500, then both agree on 4,700: "your price" is not 5,500 any more.
#[test]
fn a_newer_deal_of_this_call_comes_before_an_older_offer() {
    let w = world();
    let pack = Pack::read(w.pack.clone()).unwrap();
    for (n, side) in [(YOUR_PRICE, "me"), (MY_WORDS, "them")] {
        for (code, text) in n {
            let of = |c: Now| c.asked(&pack, code, text);
            let offer = |second: u32| Now::new(&w).said(second, side, "t-website", worth(5500), Some("offer"));
            assert!(of(offer(10)).contains("5,500"), "{text}");
            let then_agreed = of(offer(10).agreed(20, "t-website", worth(4700)));
            assert!(then_agreed.contains("4,700") && !then_agreed.contains("5,500"), "{text} -> {then_agreed}");
            // What they offered after the yes is their newest word.
            assert!(of(offer(30).agreed(20, "t-website", worth(4700))).contains("5,500"), "{text}");
        }
    }
}

/// Whatever our side named after a deal, the deal may be over. What only the other side named changes nothing.
#[test]
fn a_deal_is_not_told_when_our_side_has_named_another_value_since() {
    let w = world();
    let pack = Pack::read(w.pack.clone()).unwrap();
    const WHEN: Asked = [("en", "So when is the delivery?"), ("ar", "متى التسليم؟"), ("ur", "ڈیلیوری کب ہے؟")];
    const NOW: Asked = [("en", "So how much is the website now?"), ("ar", "كم الموقع الحين؟"), ("ur", "ویب سائٹ اب کتنے کی ہے؟")];
    let acts = [Some("offer"), Some("accept"), Some("refuse"), Some("statement"), Some("asked"), None];
    for n in 0..3 {
        for ((code, text), id, old, new, unlike) in [(WEBSITE[n], "t-website", "5,000", worth(4700), date(20)), (NOW[n], "t-website", "5,000", worth(4700), date(20)), (WHEN[n], "t-delivery", "14", date(25), worth(900))] {
            for act in acts {
                assert_eq!(Now::new(&w).said(10, "me", id, new.clone(), act).asked(&pack, code, text), "", "{act:?}: {text}");
                let theirs = Now::new(&w).said(10, "them", id, new.clone(), act).asked(&pack, code, text);
                assert!(theirs.contains(old), "{act:?}: {text} -> {theirs}");
                // The same value again, or a value of another kind.
                let same = if id == "t-website" { worth(5000) } else { json!({"kind": "date", "value": {"day": 14, "month": 1}}) };
                for harmless in [same, unlike.clone()] {
                    assert!(Now::new(&w).said(10, "me", id, harmless.clone(), act).asked(&pack, code, text).contains(old), "{act:?}: {text} {harmless}");
                }
            }
            // Agreed in this call: before the yes it was on the way to it, after the yes it is something new.
            let of = |second: u32| Now::new(&w).said(second, "me", id, new.clone(), Some("offer")).agreed(20, id, if id == "t-website" { worth(4800) } else { date(28) }).asked(&pack, code, text);
            assert!(!of(10).is_empty() && !of(10).contains(old), "{text} -> {}", of(10));
            assert_eq!(of(30), "", "{text}");
            // One microphone for everybody: nobody knows whose word it was.
            assert_eq!(Now::new(&w).said(10, "both", id, new.clone(), Some("offer")).asked(&pack, code, text), "", "{text}");
            // As the newest word in the file, by us or by nobody knows whom. An older one is over.
            for (by, at, is_told) in [("me", "2026-12-14T10:00:00+03:00", false), ("nobody", "2026-12-14T10:00:00+03:00", false), ("them", "2026-12-14T10:00:00+03:00", true), ("me", "2026-12-01T11:00:00+03:00", true)] {
                let last = json!({"value": new, "by": by, "status": "offered", "at": at, "proof": [{"kind": "call", "recording_id": "r_9", "start_ms": 1, "quote": "That is what I say."}]});
                let told = Now::new(&w).asked(&changed(&w, id, &|t| t["last"] = last.clone()), code, text);
                assert_eq!(told.contains(old), is_told, "{by} {at}: {text} -> {told}");
            }
        }
        // "Last time" is not touched by what is said today.
        let (code, text) = [("en", "What did we agree last time for the website?"), ("ar", "كم اتفقنا المرة الماضية على الموقع؟"), ("ur", "پچھلی بار ویب سائٹ کے لیے کیا طے ہوا تھا؟")][n];
        assert!(Now::new(&w).said(10, "me", "t-website", worth(4700), Some("offer")).asked(&pack, code, text).contains("5,000"), "{text}");
    }
}

/// "Four thousand for everything" is not the price of the website.
#[test]
fn one_price_for_several_things_is_not_told_for_one_of_them() {
    let w = world();
    let pack = Pack::read(w.pack.clone()).unwrap();
    let included = json!({"kind": "text", "names": {"en": "Included", "ar": "ضمن السعر", "ur": "قیمت میں شامل"}});
    for (questions, side) in [(MY_WORDS, "them"), (YOUR_PRICE, "me")] {
        for (code, text) in questions {
            let of = |other: J, second: u32| Now::new(&w).said(10, side, "t-website", worth(4000), Some("offer")).said(second, side, "t-training", other, Some("offer")).asked(&pack, code, text);
            assert_eq!(of(included.clone(), 10), "", "{text}");
            assert_eq!(of(worth(4000), 10), "", "{text}");
            // Another line, or a price of its own in the same line.
            assert!(of(included.clone(), 11).contains("4,000") && of(worth(900), 10).contains("4,000"), "{text}");
        }
    }
    for (code, text) in WEBSITE {
        // The same number as the old deal, but now for two things.
        let ours = Now::new(&w).said(10, "me", "t-website", worth(5000), Some("offer")).said(10, "me", "t-training", included.clone(), Some("offer"));
        assert_eq!(ours.asked(&pack, code, text), "", "{text}");
        let asked = Now::new(&w).said(10, "me", "t-website", worth(5000), Some("asked")).said(10, "me", "t-training", worth(5000), Some("asked"));
        assert_eq!(asked.asked(&pack, code, text), "", "{text}");
        let theirs = Now::new(&w).said(10, "them", "t-website", worth(5000), Some("offer")).said(10, "them", "t-training", worth(5000), Some("offer"));
        assert!(theirs.asked(&pack, code, text).contains("5,000"), "{text}");
        // Agreed in this call, and in the file.
        let of = |second: u32| Now::new(&w).agreed(20, "t-website", worth(4700)).agreed(second, "t-training", included.clone()).asked(&pack, code, text);
        assert_eq!(of(20), "", "{text}");
        assert!(of(30).contains("4,700"), "{text}");
        let deal = w.pack["topics"][0]["deal"].clone();
        let joint = changed(&w, "t-training", &|t| (t["deal"], t["deal"]["value"]) = (deal.clone(), included.clone()));
        assert_eq!(Now::new(&w).asked(&joint, code, text), "", "{text}");
    }
}

/// "Everything" holds the website: a newer deal for one of them can change the other.
#[test]
fn a_newer_deal_for_the_whole_shakes_the_old_one_of_a_part() {
    let w = world();
    let with = |at: &str, holds: J| {
        let mut p = w.pack.clone();
        let mut all = json!({"id": "t-all", "kind": "price", "names": {"en": "Everything", "ar": "كل شيء", "ur": "سب کچھ"}, "holds": holds, "deal": p["topics"][0]["deal"]});
        (all["deal"]["value"], all["deal"]["at"], all["deal"]["proof"][0]["recording_id"]) = (worth(6000), json!(at), json!("r_9"));
        p["topics"].as_array_mut().unwrap().push(all);
        Pack::read(p).unwrap()
    };
    let (newer, older) = ("2026-12-14T10:00:00+03:00", "2026-11-14T10:00:00+03:00");
    for (code, text) in WEBSITE {
        let of = |at: &str, holds: J| Now::new(&w).asked(&with(at, holds), code, text);
        assert_eq!(of(newer, json!(["t-training", "t-website"])), "", "{text}");
        assert!(of(older, json!(["t-training", "t-website"])).contains("5,000"), "{text}");
        assert!(of(newer, json!(["t-training"])).contains("5,000"), "{text}");
        // Our own new price for everything does the same; theirs does not.
        let mut now = Now::new(&w);
        now.call["said"] = json!([{"side": "me", "topic": {"id": "t-all", "names": {"en": "Everything"}}, "value": worth(5500), "act": "offer", "proof": Now::line(10, "me")}]);
        assert_eq!(now.asked(&with(older, json!(["t-website"])), code, text), "", "{text}");
        now.call["said"][0]["side"] = json!("them");
        assert!(now.asked(&with(older, json!(["t-website"])), code, text).contains("5,000"), "{text}");
    }
}

/// "The price is without the training" was said about the website. Nobody asked the file about the hosting.
#[test]
fn not_included_is_told_only_for_the_price_that_the_quote_speaks_of() {
    let w = world();
    let of = |quote: &str, code: &str, text: &str| {
        let p = changed(&w, "t-training", &|t| t["apart"]["proof"][0]["quote"] = json!(quote));
        Now::new(&w).asked(&p, code, text)
    };
    let quote = "Training is not included in the website price.";
    let asked = [
        ("en", "Is the training included in the website?", "Is the training included in the hosting?", "Is the training included?"),
        ("ar", "هل التدريب ضمن سعر الموقع؟", "هل التدريب ضمن سعر الاستضافة؟", "هل التدريب مشمول؟"),
        ("ur", "کیا ٹریننگ ویب سائٹ کی قیمت میں شامل ہے؟", "کیا ٹریننگ ہوسٹنگ کی قیمت میں شامل ہے؟", "کیا ٹریننگ شامل ہے؟"),
    ];
    for (code, website, hosting, price) in asked {
        assert!(!of(quote, code, website).is_empty() && !of(quote, code, price).is_empty(), "{website}");
        assert_eq!(of(quote, code, hosting), "", "{hosting}");
        assert_eq!(of("Training is not included.", code, website), "", "{website}");
    }
    // A price of its own is its own everywhere.
    assert_eq!(Now::new(&w).asked(&Pack::read(w.pack.clone()).unwrap(), "en", "Is the app included in the hosting?"), "The mobile app has its own price.");
}

/// "Agreed?" waits for a yes of our user. As a word of a question that is understood it does not.
#[test]
fn a_spoken_question_with_agreed_in_it_is_a_question() {
    let w = world();
    let pack = Pack::read(w.pack.clone()).unwrap();
    // Not one of the forms, and still a question: our user reads what the file has.
    for (code, text) in [("en", "What did you have down as agreed for the website, how much?"), ("ur", "ویب سائٹ کا کتنے میں ڈن ہوا تھا؟"), ("ur-Latn", "website ka kitne mein deal hua tha?")] {
        let a = ask(Some(&pack), &Call::default(), &w.today, if code == "ur-Latn" { "ur" } else { code }, By::Them, text, &asks());
        assert!(is_hint(&a), "{text} -> {a:?}");
    }
    for text in ["What was the price we agreed on for the website?", "How much have we agreed for the website?", "What is our deal for the website?", "What have we agreed for the website?"] {
        assert_eq!(Now::new(&w).asked(&pack, "en", text), "We agreed 5,000 riyals for the website on 1 December.", "{text}");
    }
    for (code, text) in [("en", "So the website, deal?"), ("en", "Agreed for the website?"), ("en", "The website is done, right?"), ("ur", "تو ویب سائٹ ڈن؟"), ("ur-Latn", "website done?")] {
        let a = ask(Some(&pack), &Call::default(), &w.today, if code == "ur-Latn" { "ur" } else { code }, By::Them, text, &asks());
        assert!(matches!(a, Answer::Nothing), "{text} -> {a:?}");
    }
}

/// "Can you do 4,000?" is no offer. But what they said before that is not their last word any more.
#[test]
fn a_question_with_a_value_takes_the_older_word_of_its_side_back() {
    let w = offered();
    let pack = Pack::read(w.pack.clone()).unwrap();
    const MINE: Asked = [("en", "What did I offer for the logo?"), ("ar", "كم قلت لك أنا للشعار؟"), ("ur", "میں نے لوگو کے لیے کتنا کہا تھا؟")];
    for (code, text) in MINE {
        assert!(Now::new(&w).asked(&pack, code, text).contains("800"), "{text}");
        assert_eq!(Now::new(&w).said(10, "them", "t-logo", worth(700), Some("asked")).asked(&pack, code, text), "", "{text}");
        assert_eq!(Now::new(&w).said(5, "them", "t-logo", worth(650), Some("offer")).said(10, "them", "t-logo", worth(700), Some("asked")).asked(&pack, code, text), "", "{text}");
        assert!(Now::new(&w).said(5, "them", "t-logo", worth(700), Some("asked")).said(10, "them", "t-logo", worth(650), Some("offer")).asked(&pack, code, text).contains("650"), "{text}");
        assert!(Now::new(&w).said(10, "me", "t-logo", worth(700), Some("asked")).asked(&pack, code, text).contains("800"), "{text}");
    }
}

/// The question names a thing and is not understood: nothing of it is said, and our user reads what the file has, with its day.
#[test]
fn our_user_reads_what_the_file_has_when_a_question_is_not_understood() {
    let w = world();
    let pack = Pack::read(w.pack.clone()).unwrap();
    let hint = |p: &Pack, now: &Now, by: By, code: &str, text: &str, look: &J| match &ask(Some(p), &call(&now.call), &w.today, code, by, text, look) {
        a if is_hint(a) => {
            let Answer::NotSure(r) = a else { unreachable!() };
            assert_eq!(r.say.is_some(), by == By::Them);
            (r.note.as_ref().unwrap().text().to_string(), r.sources.clone())
        }
        a => (if is_silent(a) { String::new() } else { format!("{a:?}") }, Vec::new()),
    };
    let none = Now::new(&w);
    let website = &w.pack["topics"][0]["deal"]["proof"];
    // Our user reads the language that `reads` gives for the one of the call, and types in their own.
    for (by, code, text, note) in [
        (By::Me, "en", "What was that thing with the website again?", "Not sure. In the file, 1 December: We agreed 5,000 riyals for the website."),
        (By::Them, "ur", "ویب سائٹ کا وہ کیا قصہ تھا؟", "Not sure. In the file, 1 December: We agreed 5,000 riyals for the website."),
        (By::Them, "en", "What was that thing with the website again?", "تحتاج إلى تأكيد. في الملف، 1 ديسمبر: اتفقنا على 5,000 ريال للموقع."),
        (By::Them, "ar", "وش سالفة الموقع؟", "یقین نہیں۔ فائل، یکم دسمبر: ویب سائٹ کے لیے 5,000 ریال طے ہوئے تھے۔"),
    ] {
        assert_eq!(hint(&pack, &none, by, code, text, &asks()), (note.to_string(), website.as_array().unwrap().clone()), "{text}");
    }
    let me = |p: &Pack, now: &Now, text: &str| hint(p, now, By::Me, "en", text, &asks()).0;
    assert_eq!(me(&pack, &none, "What day are you doing the delivery?"), "Not sure. In the file, 1 December: We agreed on Thursday 14 January for the delivery.");
    assert_eq!(me(&pack, &none, "When did they promise the logo payment?"), "Not sure. In the file, 1 December: They said Tuesday 8 December for the logo payment. This day has passed.");
    assert_eq!(me(&pack, &none, "And the app, what of it?"), "Not sure. In the file: The mobile app has its own price.");
    // Two things in one line, when there is room for both.
    let two = me(&pack, &none, "Website or hosting first?");
    assert!(two.contains("5,000"), "{two}");
    // Agreed again in this call: both are there, the newer one first. What one side said since changes nothing in the file.
    let again = Now::new(&w).agreed(20, "t-website", worth(4700));
    assert_eq!(me(&pack, &again, "What was the website before?"), "Not sure. We agreed 4,700 riyals for the website earlier in this call. In the file, 1 December: 5,000 riyals.");
    let moved = Now::new(&w).agreed(20, "t-delivery", date(20));
    assert_eq!(me(&pack, &moved, "What was the delivery before?"), "Not sure. In this call: We agreed on Wednesday 20 January for the delivery. In the file, 1 December: 14 January.");
    for (code, text, day) in [("ar", "وش سالفة التسليم؟", "14 يناير"), ("ur", "ڈیلیوری کا وہ کیا قصہ تھا؟", "14 جنوری")] {
        let both = hint(&pack, &moved, By::Me, code, text, &asks()).0;
        assert!(both.contains("20") && both.contains(day), "{text} -> {both}");
    }
    let ours = Now::new(&w).said(10, "me", "t-website", worth(4700), Some("offer"));
    assert_eq!(me(&pack, &ours, "What was the website before?"), "Not sure. In the file, 1 December: We agreed 5,000 riyals for the website.");
    // Nothing to read: no thing, a thing that nobody knows, what is not clear in the file, a tax, a thing that is "included" now.
    let taxed = changed(&w, "t-website", &|t| t["deal"]["tax"] = json!("plus"));
    let undated = changed(&w, "t-website", &|t| (t["deal"]["at"], t["deal"]["proof"][0]["at"]) = (J::Null, J::Null));
    let included = Now::new(&w).said(10, "them", "t-website", json!({"kind": "text", "names": {"en": "Included"}}), Some("offer"));
    for (p, now, text) in [
        (&pack, &none, "What was that again?"),
        (&pack, &none, "What about the video thing?"),
        (&pack, &none, "What about the support thing?"),
        (&pack, &none, "What about the logo thing?"),
        (&pack, &none, "What about the website with VAT?"),
        (&taxed, &none, "What about the website thing?"),
        (&undated, &none, "What about the website thing?"),
        (&pack, &included, "What about the website thing?"),
    ] {
        assert_eq!(me(p, now, text), "", "{text}");
    }
    // A limit gets nothing at all, and what the web can answer is left to it.
    assert!(matches!(ask(Some(&pack), &Call::default(), &w.today, "en", By::Me, "What is the lowest you would take for the website?", &asks()), Answer::Nothing));
    let mut web = asks();
    web["answer_from"] = json!("web");
    assert_eq!(hint(&pack, &none, By::Them, "en", "What do others take for a website like the website?", &web).0, "");
}

/// No rule of the person comes into that note: no word of it, and not its value either, not even when the file has the same one.
#[test]
fn a_rule_never_reaches_the_note_of_a_question_that_is_not_understood() {
    let w = world();
    let packs = ruled(&w);
    for (code, text) in lines(include_str!("near.txt")) {
        for by in [By::Me, By::Them] {
            let of = |p: &Pack| all_texts(&ask(Some(p), &Call::default(), &w.today, code, by, text, &asks()));
            let without = of(&packs[0]);
            for p in &packs[1..] {
                assert_eq!(of(p), without, "{text}");
            }
        }
    }
    let mut p = w.pack.clone();
    p["private"]["rules"] = json!([{"id": "r", "topic": "t-website", "op": "at_least", "value": {"kind": "amount", "value": 5000, "unit": "SAR"}, "text": "Not below 5,000"}]);
    let a = ask(Pack::read(p).as_ref(), &Call::default(), &w.today, "en", By::Me, "What was that thing with the website again?", &asks());
    assert!(is_silent(&a), "{a:?}");
}

/// The checks give out just this for a line, and the caller puts the line beside it as a proof.
#[test]
fn a_said_value_is_read_as_the_checks_give_it() {
    let w = world();
    let pack = Pack::read(w.pack.clone()).unwrap();
    let given = json!({"line_id": "me-12", "fact_id": "me-12/f1", "side": "me", "speaker": "s1", "topic": {"id": "t-app", "names": {"en": "Mobile app", "ar": "التطبيق", "ur": "موبائل ایپ"}},
        "value": {"kind": "amount", "value": 3000, "unit": "SAR"}, "asked": false, "act": "offer"});
    let of = |entries: J| {
        let c = call(&json!({"said": entries}));
        assert_eq!(c.said.len(), entries.as_array().unwrap().len());
        ask(Some(&pack), &c, &w.today, "en", By::Them, "What did you say for the app?", &asks())
    };
    let mut whole = given.clone();
    whole["proof"] = json!([{"kind": "this_call", "line_id": "me-12", "fact_id": "me-12/f1", "start_ms": 308100, "end_ms": 311900, "said_by": "me", "quote": "The app is three thousand.", "quote_lang": "en"}]);
    assert_eq!(all_texts(&of(json!([whole])))[0], "Our offer earlier in this call was 3,000 riyals for the mobile app.");
    // Without its line there is no proof. Every other act, and none at all, is not known to be an offer.
    assert!(is_silent(&of(json!([given]))));
    for act in ["accept", "refuse", "question", "promise", "condition", "statement", "small_talk"] {
        let mut other = whole.clone();
        other["act"] = json!(act);
        assert!(is_silent(&of(json!([other]))), "{act}");
    }
    let mut old = whole.clone();
    old.as_object_mut().unwrap().remove("act");
    assert!(is_silent(&of(json!([old]))));
    // "Included" has a kind and names, and no value. Without a proof its line is still the same line.
    let included = json!({"line_id": "me-12", "side": "me", "topic": {"id": "t-website", "names": {"en": "Website"}}, "value": {"kind": "text", "names": {"en": "Included", "ar": "ضمن السعر", "ur": "قیمت میں شامل"}}, "asked": false, "act": "offer"});
    assert!(is_silent(&of(json!([whole, included]))));
}

/// "What did James say?" is "what did they say?", as soon as the file marks one name, and only one, as the other side of the call.
#[test]
fn the_name_of_the_only_contact_is_they() {
    let w = offered();
    let james = json!({"id": "n-1", "kind": "person", "en": "James Carter", "ar": "جيمس كارتر", "ur": "جیمز کارٹر", "contact": true});
    let pack = |kind: &str, names: J| {
        let mut p = w.pack.clone();
        (p["kind"], p["names"]) = (json!(kind), names);
        Pack::read(p).unwrap()
    };
    let known = pack("client", json!([james]));
    let busy = call(&w.calls["busy"]);
    let of = |p: &Pack, code: &str, by: By, text: &str| ask(Some(p), &busy, &w.today, code, by, text, &asks());
    let said = |a: &Answer| if let Answer::Found(_, r) = a { Some(texts(r)) } else { None };
    for (code, they, by_name) in [
        ("en", "What did they say for the app?", &["What did James say for the app?", "what did Mr Carter say for the app", "What did james carter say for the app?"][..]),
        ("en", "What is their offer for the app?", &["What is James's offer for the app?", "what's James Carter's offer for the app"]),
        ("en", "What did we agree for the website?", &["What did we agree for James's website?"]),
        ("ar", "كم قال العميل على التطبيق؟", &["كم قال جيمس على التطبيق؟", "كم قال السيد كارتر على التطبيق؟"]),
        ("ar", "وش قال العميل للتطبيق؟", &["وش قال جيمس للتطبيق؟"]),
        ("ur", "انہوں نے ایپ کے لیے کیا کہا تھا؟", &["جیمز نے ایپ کے لیے کیا کہا تھا؟", "جیمز صاحب نے ایپ کے لیے کیا کہا تھا؟"]),
        ("ur", "client ne app ke liye kya kaha tha?", &["James ne app ke liye kya kaha tha?", "James sahab ne app ke liye kya kaha tha?"]),
    ] {
        let right = said(&of(&known, code, By::Me, they));
        assert!(right.is_some(), "{they}");
        for text in by_name {
            assert_eq!(said(&of(&known, code, By::Me, text)), right, "{text}");
        }
    }
    let ours = "What did James say for the app?";
    // Nobody is marked, or two are; the file is about more than one person; a colleague has the same first name; and the other side,
    // who can mean another James.
    let mut nobody = james.clone();
    nobody.as_object_mut().unwrap().remove("contact");
    let sara = json!({"id": "n-2", "kind": "person", "en": "Sara Lee", "contact": true});
    let lee = json!({"id": "n-3", "kind": "person", "en": "James Lee"});
    for (kind, names) in [("client", json!([nobody])), ("client", json!([james, sara])), ("project", json!([james])), ("client", json!([james, lee]))] {
        assert!(said(&of(&pack(kind, names.clone()), "en", By::Me, ours)).is_none(), "{kind} {names}");
    }
    for text in [ours, "What did we agree for James's website?"] {
        assert!(said(&of(&known, "en", By::Them, text)).is_none(), "{text}");
    }
    assert!(said(&of(&pack("client", json!([james, lee])), "en", By::Me, "What did James Carter say for the app?")).is_some());
    // A company that also gave its name to a thing.
    let mut p = w.pack.clone();
    p["names"] = json!([{"id": "n-4", "kind": "company", "en": "Harbor Foods", "contact": true}]);
    p["topics"].as_array_mut().unwrap().iter_mut().find(|t| t["id"] == "t-app").unwrap()["words"]["en"] = json!(["Harbor Foods app"]);
    let harbor = Pack::read(p).unwrap();
    assert!(said(&of(&harbor, "en", By::Me, "For the Harbor Foods app what did Harbor Foods say?")).is_some());
    assert!(said(&of(&harbor, "en", By::Me, "What did Harbor say for the Harbor Foods app?")).is_none());
    // Another name, a word more, "we told James", and a question about a limit.
    for text in ["What did Sara say for the app?", "What did James Lee say for the app?", "What did James maybe say for the app?", "What did James's wife say for the app?", "How low would James go for the app?"] {
        assert!(said(&of(&known, "en", By::Me, text)).is_none(), "{text}");
    }
    assert!(said(&of(&known, "ar", By::Me, "كم قلنا لجيمس على التطبيق؟")).is_none());
}
