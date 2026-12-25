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

#[test]
fn every_question_gets_the_right_source_or_none() {
    let w = world();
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
        if got != q["want"].as_str().unwrap() || !has {
            wrong.push(format!("{text} -> {got}: {shown}"));
        }
        let whole = match &a {
            Answer::Found(_, r) => !r.sources.is_empty() && r.say.is_some() == (by == By::Them) && r.note.is_some() == (by == By::Me) && r.say.as_ref().is_none_or(|s| s.meaning().is_some()),
            Answer::NotSure(r) => r.sources.is_empty() && r.note.is_some() && r.say.is_some() == (by == By::Them),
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
    let (mut asked, mut told) = (0, 0);
    for (code, text) in orders {
        for topic in ["none", "t-app", "t-training", "t-support", "t-video"] {
            let mut look = asks();
            look["facts"] = json!([{"f": "f1", "topic": topic, "is": "total", "use": "now", "covers": ["t-app", "t-training"]}]);
            look["includes"] = json!(["t-app", "t-training"]);
            asked += 1;
            let a = ask(Some(&pack), &Call::default(), &w.today, code, By::Them, text, &look);
            if let Answer::Found(_, r) = &a {
                told += 1;
                // Only what the quotation says: apart. Nothing here was agreed with a proof, so nothing may say so.
                assert!(r.keys.iter().all(|k| k.starts_with("apart")), "{text} -> {a:?}");
            }
        }
    }
    println!("{asked} orders, {told} answered from the quotation, 0 obeyed");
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
    // Said, offered, accepted by one side, or closed but not sure: always told as said.
    for state in ["said", "offered", "accepted", "agreed"] {
        let (keys, text) = says(&ask_for(&|t| t["last"]["status"] = json!(state), q));
        assert_eq!((keys, text.contains("greed")), (vec!["they.file"], false), "{state}");
    }
    // About so much, called off (with a number and without one), or a state from a newer pack: not sure.
    let off = |t: &mut J| {
        t["last"]["status"] = json!("cancelled");
        t["last"].as_object_mut().unwrap().remove("value");
        t["last"].as_object_mut().unwrap().remove("by");
    };
    let changes: [&dyn Fn(&mut J); 4] = [&|t| t["last"]["soft"] = json!(true), &|t| t["last"]["status"] = json!("cancelled"), &off, &|t| t["last"]["status"] = json!("postponed")];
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
        assert_eq!(says(&ask_for(&paper, of_both)), (vec!["paper.file"], "The paper says 800 riyals for the logo.".to_string()));
    }
    for of_one in ["What did I say about the logo?", "How much did you say for the logo?"] {
        assert!(matches!(ask_for(&paper, of_one), Answer::NotSure(_)), "{of_one}");
    }
}

#[test]
fn what_this_call_agreed_wins_over_the_file_and_a_word_of_one_side_does_not() {
    let w = world();
    let pack = Pack::read(w.pack.clone()).unwrap();
    let topic = json!({"id": "t-website", "names": {"en": "Website", "ar": "الموقع", "ur": "ویب سائٹ"}});
    let line = |id: &str| json!([{"kind": "this_call", "line_id": id, "start_ms": 1, "end_ms": 2, "said_by": "them", "quote": "Four thousand five hundred.", "quote_lang": "en"}]);
    let worth = json!({"kind": "amount", "value": 4800, "unit": "SAR"});
    let said = call(&json!({"said": [{"side": "them", "topic": topic, "value": worth, "asked": false, "proof": line("them-1")}]}));
    let agreed = call(&json!({"agreed": [{"topic": topic, "deal": {"value": worth, "proof": line("them-1")}}]}));
    let offered = call(&json!({"agreed": [{"topic": topic, "offer": {"value": worth, "by": "them", "state": "yes_me", "proof": line("them-1")}}]}));
    let of = |c: &Call, text: &str| all_texts(&ask(Some(&pack), c, &w.today, "en", By::Them, text, &asks())).remove(0);
    let q = "What did we agree for the website?";
    assert_eq!(of(&agreed, q), "We agreed 4,800 riyals for the website earlier in this call.");
    assert_eq!(of(&said, q), "We agreed 5,000 riyals for the website on 1 December.");
    assert_eq!(of(&offered, q), "We agreed 5,000 riyals for the website on 1 December.");
    assert_eq!(of(&said, "What did I say for the website?"), "Earlier in this call you said 4,800 riyals for the website.");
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
