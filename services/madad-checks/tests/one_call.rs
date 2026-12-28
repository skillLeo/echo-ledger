//! What goes in and what comes out, whatever the single checks say: whose turn it is, what is asked, and what is taken back.

mod talk;

use madad_checks::{Checks, Look, LookId, NoPack, Out, Pack, Step};
use madad_record::record::{Agreed, Line, State};
use serde_json::{Value, json};
use talk::{answer, asked, call, give_pack, json as json_of, late_pack, later, line, open_call, pack, say, state};

fn said(line_id: &str, fact: Option<u32>, topic: &str, value: Value) -> Value {
    let names = pack()["topics"].as_array().and_then(|topics| topics.iter().find(|known| known["id"] == topic)).expect("a topic of the pack")["names"].clone();
    let side = line_id.split('-').next();
    let mut said = json!({"line_id": line_id, "side": side, "topic": {"id": topic, "names": names}, "value": value, "asked": false, "act": "offer"});
    if let Some(fact) = fact {
        said["fact_id"] = json!(format!("{line_id}/f{fact}"));
    }
    json!({"said": said})
}

/// What was said, without the cards: which of them come is told in data/cases.json.
fn no_cards(mut out: Vec<Value>) -> Vec<Value> {
    out.retain(|out| out.get("card").is_none() && out.get("gone").is_none());
    out
}

fn riyals(value: u32) -> Value {
    json!({"kind": "amount", "value": value, "unit": "SAR"})
}

fn percent(value: u32) -> Value {
    json!({"kind": "percent", "value": value})
}

/// What a model is asked: the file, and behind it everything else.
fn question(checks: &Checks, id: &LookId) -> (Value, Value) {
    let question = checks.question(id).expect("it waits for its answer");
    let read = |part: &str| serde_json::from_str::<Value>(part).expect("JSON");
    let mut rest = read(&question.call());
    for (part, entries) in [("topics", question.topics()), ("lines", question.lines())] {
        rest[part] = entries.iter().map(|entry| read(entry)).collect();
    }
    (read(&question.file()), rest)
}

#[test]
fn small_talk_asks_nothing() {
    let mut checks = open_call();
    let lines = ["Good morning.", "The website looks great.", "سب ٹھیک ہے", "Included.", "Hello?", "You know?", "Right? Right?", "تمام؟"];
    for (i, text) in lines.into_iter().enumerate() {
        let (step, out) = checks.line(&line(&format!("them-{i}"), 1_000 * i as u64, text));
        assert!(step == Step::Quiet && out.is_empty(), "{text}");
    }
    assert_eq!((checks.counts().lines, checks.counts().looks), (8, 0));
}

/// No number and no word of a topic, but its answer may stand in the file.
#[test]
fn a_question_of_the_other_side_is_asked() {
    for text in [
        "How do we do the payment?",
        "Good. And the payment, you know how?",
        "When do we start",
        "كيف ندفع لكم",
        "طيب، نبدأ الشغل بعد التوقيع؟",
        "کام شروع ہو گیا ہے؟",
        "کب شروع کریں گے",
        "kab shuru karenge hum log",
    ] {
        assert!(open_call().line(&line("them-1", 0, text)).0 != Step::Quiet, "{text}");
        assert!(open_call().line(&line("me-1", 0, text)).0 == Step::Quiet, "our own question: {text}");
    }
    // A mere question puts nothing inside a price, whatever a model makes of it.
    let mut look = answer("question", &[]);
    look["includes"] = json!(["t-first-payment"]);
    assert!(say(&mut open_call(), &line("them-1", 0, "How do we do the payment?"), look).is_empty());
}

#[test]
fn what_matters_is_asked_once() {
    let mut checks = open_call();
    checks.line(&line("me-1", 0, "Good morning."));
    let price = line("them-1", 2_000, "So the website is 4,000 riyals?");
    let id = asked(checks.line(&later(&price, 1, State::Held)).0);
    let (file, rest) = question(&checks, &id);
    assert_eq!(file["topics"][0], json!({"id": "t-website", "kind": "price", "names": {"ar": "الموقع", "en": "Website", "ur": "ویب سائٹ"}, "value": riyals(5000)}));
    let new = json!({"side": "them", "lang": "en", "text": "So the website is 4,000 riyals?", "facts": [{"f": "f1", "kind": "amount", "text": "4,000 riyals"}]});
    assert_eq!(rest, json!({"topics": [], "lines": [{"side": "me", "text": "Good morning."}], "line": new}));
    assert!(checks.line(&later(&price, 2, State::Clear)).0 == Step::Quiet, "the second ear agrees: the same words, no second question");
    checks.look(&id, Look::new(answer("question", &[("f1", "t-website")])));
    assert!(checks.question(&id).is_none(), "the question is over");
    assert_eq!((checks.counts().looks, checks.counts().answers), (1, 1));
    // Without a number: a topic beside "included", and their word for the app, which has a price of its own.
    assert!(checks.line(&line("me-2", 5_000, "The website is included.")).0 != Step::Quiet);
    assert!(checks.line(&line("them-2", 7_000, "And you do the app too, right?")).0 != Step::Quiet);
    // They asked for 4,000, so whatever our user says next may be his yes to it. Before anybody asked for anything nobody needs to know.
    assert!(checks.line(&line("me-3", 9_000, "And we do the app too.")).0 != Step::Quiet);
    assert!(open_call().line(&line("me-1", 0, "And we do the app too.")).0 == Step::Quiet);
}

/// The second ear finds a name in the same words. The question holds no name, so it stays the one that is on its way, and its answer still knows which
/// number it speaks of, although that stands behind the name now.
#[test]
fn a_name_that_is_found_later_asks_nothing_anew() {
    let heard = later(&line("them-1", 0, "Tell Omar the website is 4,000 riyals."), 1, State::Held);
    let with_a_name = |rev: u32, state: State| {
        let mut line = later(&heard, rev, State::Clear);
        let mut name = line.facts[0].clone();
        (name.id, name.kind, name.value, name.unit, name.in_shown, name.state) = ("them-1/f2".into(), "name".into(), Some(json!("Omar")), None, [5, 9], state);
        line.facts.insert(0, name);
        line
    };
    let look = || Look::new(answer("offer", &[("f1", "t-website")]));
    let price = said("them-1", Some(1), "t-website", riyals(4000));
    for state in [State::Clear, State::Checking] {
        // The name comes while the question is on its way.
        let mut checks = open_call();
        let id = asked(checks.line(&heard).0);
        let before = question(&checks, &id);
        assert!(checks.line(&with_a_name(2, state)).0 == Step::Quiet, "the same question leaves only once");
        assert_eq!(question(&checks, &id), before);
        assert_eq!(no_cards(json_of(checks.look(&id, look()))), std::slice::from_ref(&price));
        // It comes when the line has gone on without its answer.
        let mut checks = open_call();
        let id = asked(checks.line(&heard).0);
        checks.not_yet(&id);
        assert!(checks.line(&with_a_name(2, state)).0 == Step::Quiet);
        assert_eq!(no_cards(json_of(checks.look(&id, look()))), std::slice::from_ref(&price));
        // The answer was there first.
        let mut checks = open_call();
        let id = asked(checks.line(&heard).0);
        assert!(checks.look(&id, look()).is_empty(), "the second ear has not answered yet");
        let (step, out) = checks.line(&with_a_name(2, state));
        assert!(step == Step::Quiet && checks.counts().looks == 1);
        assert_eq!(no_cards(json_of(out)), std::slice::from_ref(&price));
        // The line had its turn already, and the name goes again.
        assert_eq!(no_cards(json_of(checks.line(&later(&heard, 3, State::Clear)).1)), [json!({"unsaid": "them-1"}), price.clone()]);
        assert_eq!((checks.counts().looks, checks.counts().answers), (1, 1));
    }
    // Another number in the same line is another question.
    let mut checks = open_call();
    let id = asked(checks.line(&heard).0);
    let mut other = with_a_name(2, State::Clear);
    other.facts[1].value = Some(json!(5_000));
    assert!(checks.line(&other).0 != Step::Quiet && checks.question(&id).is_none());
}

/// The question about our own line holds what they asked for, and nothing else says which of it our user agreed to.
#[test]
fn our_line_is_read_together_with_what_they_asked_for() {
    let wish = |checks: &mut Checks| say(checks, &line("them-1", 0, "Can the website be 4,000 riyals? And can you call me tonight?"), answer("question", &[("f1", "t-website")]));
    let ours = line("me-1", 4_000, "For you I would do anything.");
    let mut checks = open_call();
    assert!(cards_of(&wish(&mut checks)).is_empty(), "they only ask");
    let id = asked(checks.line(&ours).0);
    let (_, rest) = question(&checks, &id);
    assert_eq!(rest["wishes"], json!([{"w": "w1", "text": "4,000 riyals"}]));
    let read = |yes_to: Value| {
        let mut look = answer("accept", &[]);
        look["yes_to"] = yes_to;
        look
    };
    assert_eq!(cards_of(&json_of(checks.look(&id, Look::new(read(json!(["w1"])))))).len(), 1, "our yes to the 4,000");
    // A yes to the call, and an answer about something that nobody asked for: that one is thrown away as a whole.
    for (yes_to, answers) in [(json!([]), 2), (json!(["w2"]), 1), (json!(["w1", "w2"]), 1), (json!(["website"]), 1)] {
        let mut checks = open_call();
        wish(&mut checks);
        let id = asked(checks.line(&ours).0);
        assert!(cards_of(&json_of(checks.look(&id, Look::new(read(yes_to.clone()))))).is_empty(), "{yes_to}");
        assert_eq!(checks.counts().answers, answers, "{yes_to}");
    }
    // Heard again, they asked for 4,500: nobody said yes to that.
    let mut checks = open_call();
    wish(&mut checks);
    let id = asked(checks.line(&ours).0);
    let again = line("them-1", 0, "Can the website be 4,500 riyals? And can you call me tonight?");
    let second = asked(checks.line(&Line { rev: 2, ..again }).0);
    checks.look(&second, Look::new(answer("question", &[("f1", "t-website")])));
    assert!(cards_of(&json_of(checks.look(&id, Look::new(read(json!(["w1"])))))).is_empty(), "a yes to 4,000 is none to 4,500");
}

/// A model keeps the long part, so not a letter of it may change while the file is open.
#[test]
fn what_is_new_in_the_call_stands_behind_the_file() {
    let mut checks = open_call();
    let first = asked(checks.line(&line("me-1", 0, "The first payment is 30 percent.")).0);
    let file = checks.question(&first).expect("it waits").file();
    checks.look(&first, Look::new(answer("offer", &[("f1", "t-first-payment")])));
    let mut look = answer("offer", &[("f1", "n1")]);
    look["new_topics"] = json!([{"key": "n1", "kind": "price", "names": {"en": "logo"}}]);
    say(&mut checks, &line("them-1", 2_000, "The logo is 800 riyals."), look);
    let agreed = json!({"state": "agreed", "file_id": "p_test", "items": [{"id": "ag-1", "version": 2, "topic": {"id": "t-website", "names": {"en": "Website", "ar": "الموقع", "ur": "ویب سائٹ"}},
        "deal": {"value": riyals(4800), "proof": [{"kind": "user", "text": "Yes", "at": "2026-12-22T11:03:00+03:00"}]}}]});
    checks.deal(&serde_json::from_value::<Agreed>(agreed).expect("a deal"));
    let next = asked(checks.line(&line("them-2", 4_000, "And 200 riyals?")).0);
    assert_eq!(checks.question(&next).expect("it waits").file(), file);
    let logo = json!({"id": "c-1", "kind": "price", "names": {"en": "logo"}, "value": riyals(800)});
    let lines = json!([
        {"side": "me", "text": "The first payment is 30 percent.", "now": [{"id": "t-first-payment", "value": percent(30)}]},
        {"side": "them", "text": "The logo is 800 riyals.", "now": [logo, {"id": "t-website", "value": riyals(4800)}]},
    ]);
    assert_eq!(question(&checks, &next).1["lines"], lines, "each value stands behind the line that it came with");
}

#[test]
fn what_a_side_said_comes_out_and_is_taken_back() {
    let mut checks = open_call();
    let price = line("them-1", 0, "The website for 4,000 riyals.");
    let look = || Look::new(answer("offer", &[("f1", "t-website")]));
    let (step, _) = checks.line(&later(&price, 1, State::Held));
    assert!(checks.look(&asked(step), look()).is_empty(), "the second ear has not answered yet");
    assert_eq!(no_cards(json_of(checks.line(&later(&price, 2, State::Clear)).1)), [said("them-1", Some(1), "t-website", riyals(4000))]);
    // Somebody doubts it, and then it was right: the answer is still good.
    assert_eq!(no_cards(json_of(checks.line(&later(&price, 3, State::Checking)).1)), [json!({"unsaid": "them-1"})]);
    let (step, out) = checks.line(&later(&price, 4, State::Clear));
    assert!(step == Step::Quiet && no_cards(json_of(out)) == [said("them-1", Some(1), "t-website", riyals(4000))]);
    assert!(checks.line(&later(&price, 3, State::Checking)).1.is_empty(), "an older message changes nothing");
    // Other words: a new question.
    let (step, out) = checks.line(&later(&line("them-1", 0, "The website for 4,500 riyals."), 5, State::Clear));
    assert_eq!(no_cards(json_of(out)), [json!({"unsaid": "them-1"})]);
    assert_eq!(no_cards(json_of(checks.look(&asked(step), look()))), [said("them-1", Some(1), "t-website", riyals(4500))]);
    assert_eq!(no_cards(json_of(checks.line_gone("them-1"))), [json!({"unsaid": "them-1"})]);
    assert!(checks.line_gone("them-1").is_empty());
}

/// "Four thousand is too little for us" has the same value as an offer of 4,000. Who tells later what was said has to know which.
#[test]
fn what_was_said_carries_what_its_line_did() {
    for act in ["offer", "accept", "refuse", "question", "promise", "condition", "statement"] {
        let out = no_cards(say(&mut open_call(), &line("me-1", 0, "The website for 4,000 riyals."), answer(act, &[("f1", "t-website")])));
        let mut told = said("me-1", Some(1), "t-website", riyals(4000));
        told["said"]["act"] = json!(act);
        told["said"]["asked"] = out[0]["said"]["asked"].clone();
        assert_eq!(out, [told], "{act}");
    }
}

#[test]
fn one_price_for_two_topics_and_something_for_free() {
    let mut checks = open_call();
    let mut look = answer("offer", &[("f1", "none")]);
    look["facts"][0]["covers"] = json!(["t-app", "t-website"]);
    let included = json!({"kind": "text", "names": {"en": "Included", "ar": "ضمن السعر", "ur": "قیمت میں شامل"}});
    let out = no_cards(say(&mut checks, &line("them-1", 0, "So the website and the app are 4,000 riyals."), look));
    assert_eq!(out, [said("them-1", Some(1), "t-website", riyals(4000)), said("them-1", None, "t-app", included.clone())], "the number goes to the one with a deal");
    let mut look = answer("offer", &[]);
    look["includes"] = json!(["t-app"]);
    let mut asks = said("them-2", None, "t-app", included);
    asks["said"]["asked"] = json!(true);
    assert_eq!(no_cards(say(&mut checks, &line("them-2", 3_000, "Can the app be included?"), look)), [asks]);
}

/// "The app is 1,500", and a moment later "then the app is included": the card about 1,500 speaks of nothing any more. It goes, also
/// when nobody is shown the card that takes its place, and when they give the app away, which is never a card.
#[test]
fn a_card_that_is_switched_off_still_ends_the_one_before_it() {
    let mut pack = pack();
    pack["topics"][1]["deal"] = pack["topics"][0]["deal"].clone();
    pack["topics"][1]["deal"]["value"]["value"] = json!(2_000);
    let new = |mut checks: Checks| {
        state(&mut checks, &call(Some("p_test")), 0);
        give_pack(&mut checks, &pack);
        checks
    };
    let mut switched_off = new(Checks::new().with_extra_work());
    switched_off.switch_off(&[3]);
    let all = [
        ("shown", new(Checks::new().with_extra_work()), "statement", true),
        ("a gift", new(Checks::new().with_extra_work()), "offer", false),
        ("not shown to anybody", new(Checks::new()), "statement", false),
        ("a gift, not shown to anybody", new(Checks::new()), "offer", false),
        ("switched off", switched_off, "statement", false),
    ];
    for (name, mut checks, act, is_shown) in all {
        let first = say(&mut checks, &line("them-1", 1_000, "The app is 1,500 riyals."), answer("offer", &[("f1", "t-app")]));
        let id = first.iter().find_map(|out| out["card"]["item"]["id"].as_str()).expect("a card about the price").to_owned();
        let mut look = answer(act, &[]);
        look["includes"] = json!(["t-app"]);
        let out = say(&mut checks, &line("them-2", 9_000, "Then the app is included in the website."), look);
        let is_gone = out.iter().any(|out| out["gone"]["id"] == *id);
        let card = out.iter().find_map(|out| out.get("card")).map(|card| &card["item"]);
        assert_eq!(card.map(|card| &card["check"]), is_shown.then_some(&json!(3)), "{name}: {out:?}");
        assert!(is_gone || card.is_some_and(|card| card["id"] == *id), "{name}: {out:?}");
    }
}

/// They only ask whether the app can be included, and nobody is shown a card about that: the one about its price stays.
#[test]
fn a_question_ends_no_card_when_its_own_is_not_shown() {
    let mut pack = pack();
    pack["topics"][1]["deal"] = pack["topics"][0]["deal"].clone();
    pack["topics"][1]["deal"]["value"]["value"] = json!(2_000);
    let mut checks = Checks::new();
    state(&mut checks, &call(Some("p_test")), 0);
    give_pack(&mut checks, &pack);
    let first = say(&mut checks, &line("them-1", 1_000, "The app is 1,500 riyals."), answer("offer", &[("f1", "t-app")]));
    assert!(first.iter().any(|out| out.get("card").is_some()));
    let mut look = answer("question", &[]);
    look["includes"] = json!(["t-app"]);
    let out = say(&mut checks, &line("them-2", 9_000, "Can the app be included?"), look);
    assert!(out.iter().all(|out| out.get("card").is_none() && out.get("gone").is_none()), "{out:?}");
}

/// Our user's own rule is "No discount over 700". With a topic of that name "discount" is only a name, and its number counts. For
/// every other topic it is still the word for a change.
#[test]
fn a_discount_is_a_topic_of_its_own() {
    let mut file = pack();
    let names = json!({"en": "Discount", "ar": "الخصم", "ur": "رعایت"});
    let words = json!({"en": ["discount", "less"], "ar": ["خصم"], "ur": ["رعایت", "ڈسکاؤنٹ"], "ur-Latn": ["discount"]});
    file["topics"].as_array_mut().expect("topics").push(json!({"id": "discount", "kind": "price", "names": names, "words": words}));
    file["private"] = json!({"rules": [{"id": "r_discount", "topic": "discount", "kind": "price", "op": "at_most", "value": riyals(700), "text": "No discount over 700"}]});
    let open = || {
        let mut checks = Checks::new().with_extra_work();
        state(&mut checks, &call(Some("p_test")), 0);
        give_pack(&mut checks, &file);
        checks
    };
    for text in [
        "We want a discount of 900 riyals.",
        "Make it 900 riyals less.",
        "نبغى خصم 900 ريال.",
        "نبغى الخصم 900 ريال.",
        "ہمیں 900 ریال کی رعایت چاہیے۔",
        "ہمیں 900 ریال کا ڈسکاؤنٹ چاہیے۔",
        "Humein 900 riyal ka discount chahiye.",
    ] {
        let said = say(&mut open(), &line("them-1", 0, text), answer("offer", &[("f1", "discount")]));
        let values: Vec<&Value> = said.iter().filter(|out| out.get("said").is_some()).collect();
        let cards: Vec<&Value> = said.iter().filter_map(|out| out["card"].get("item")).collect();
        assert_eq!((said.len(), values.len(), cards.len()), (2, 1, 1), "{text}");
        assert_eq!((&values[0]["said"]["topic"]["id"], &values[0]["said"]["value"]), (&json!("discount"), &riyals(900)), "{text}");
        // 900 is over the 700 of his own rule: a card for him alone.
        assert_eq!((&cards[0]["check"], &cards[0]["private"], &cards[0]["vars"]["now"]), (&json!(6), &json!(true), &riyals(900)), "{text}");
    }
    for text in ["The website with a discount of 900 riyals.", "الموقع مع خصم 900 ريال.", "ویب سائٹ پر 900 ریال کی رعایت۔", "The website for 900 riyals less."] {
        let mut checks = open();
        assert!(say(&mut checks, &line("them-1", 0, text), answer("offer", &[("f1", "t-website")])).is_empty(), "{text}");
        assert_eq!(checks.counts().quiet.get("part_or_change"), Some(&1), "{text}");
    }
    // A part of a discount is still a part.
    assert!(say(&mut open(), &line("them-1", 0, "The discount: 900 riyals upfront."), answer("offer", &[("f1", "discount")])).is_empty());
}

/// "The website is agreed. The tax is 30 percent.": a model that points at the website makes no price of it. A percent stands only
/// for what is a share itself: a payment, a discount, a tax.
#[test]
fn a_percent_is_never_a_price() {
    let mut file = pack();
    let topics = file["topics"].as_array_mut().expect("topics");
    topics.push(json!({"id": "discount", "kind": "price", "names": {"en": "Discount", "ar": "الخصم", "ur": "رعایت"}, "words": {"en": ["discount"], "ar": ["خصم"], "ur": ["رعایت"]}}));
    topics.push(json!({"id": "vat", "kind": "other", "names": {"en": "VAT", "ar": "الضريبة", "ur": "ٹیکس"}, "words": {"en": ["vat"], "ar": ["الضريبة"], "ur": ["ٹیکس"]}}));
    topics.push(json!({"id": "delivery", "kind": "date", "names": {"en": "Delivery"}, "words": {"en": ["delivery"]}}));
    let open = || {
        let mut checks = Checks::new().with_extra_work();
        state(&mut checks, &call(Some("p_test")), 0);
        give_pack(&mut checks, &file);
        checks
    };
    for (text, topic) in [
        ("The website is agreed. The tax is 30 percent.", "t-website"),
        ("The website is 30 percent.", "t-website"),
        ("الموقع متفق عليه. النسبة 30%.", "t-website"),
        ("ویب سائٹ طے ہے۔ یہ 30 فیصد ہے۔", "t-website"),
        ("The app is 30 percent.", "t-app"),
        ("The delivery is 30 percent.", "delivery"),
    ] {
        for side in ["me-1", "them-1"] {
            let mut checks = open();
            assert!(say(&mut checks, &line(side, 0, text), answer("statement", &[("f1", topic)])).is_empty(), "{side} {text}");
            assert_eq!(checks.counts().quiet.get("percent_of_a_price"), Some(&1), "{side} {text}");
        }
    }
    // A topic of this call that is a price.
    let mut look = answer("offer", &[("f1", "n1")]);
    look["new_topics"] = json!([{"key": "n1", "kind": "price", "names": {"en": "logo"}}]);
    assert!(say(&mut open(), &line("them-1", 0, "The logo is 30 percent."), look).is_empty());
    for (text, topic) in [
        ("The first payment is 30 percent.", "t-first-payment"),
        ("The discount is 30 percent.", "discount"),
        ("الخصم 30%.", "discount"),
        ("رعایت 30 فیصد ہے۔", "discount"),
        ("The VAT is 30 percent.", "vat"),
        ("الضريبة 30%.", "vat"),
    ] {
        let said = say(&mut open(), &line("them-1", 0, text), answer("offer", &[("f1", topic)]));
        assert_eq!(said.len(), 1, "{text}");
        assert_eq!((&said[0]["said"]["topic"]["id"], &said[0]["said"]["value"]), (&json!(topic), &percent(30)), "{text}");
    }
}

/// "Fifty." alone is no price and no percentage. After "How much is the first payment? 30 percent?" it is one.
#[test]
fn a_bare_number_means_what_was_named_before_it() {
    let percentage = line("me-1", 0, "The first payment is 30 percent.");
    let fifty = line("them-1", 2_000, "Fifty.");
    let look = |fact: &str| Look::new(answer("offer", &[(fact, "t-first-payment")]));

    let mut checks = open_call();
    assert!(say(&mut checks, &fifty, answer("offer", &[("f1", "t-first-payment")])).is_empty());
    assert_eq!(checks.counts().quiet.get("number_of_an_unknown_kind"), Some(&1));

    // The second answer comes before the first one: the line behind waits.
    let mut checks = open_call();
    let (first, second) = (asked(checks.line(&percentage).0), asked(checks.line(&fifty).0));
    assert!(checks.look(&second, look("f1")).is_empty());
    let both = [said("me-1", Some(1), "t-first-payment", percent(30)), said("them-1", Some(1), "t-first-payment", percent(50))];
    assert_eq!(json_of(checks.look(&first, look("f1"))), both);
    // Its meaning goes with the line before.
    assert_eq!(json_of(checks.line_gone("me-1")), [json!({"unsaid": "me-1"}), json!({"unsaid": "them-1"})]);
}

#[test]
fn nobody_waits_long_for_an_answer() {
    let mut checks = open_call();
    let late = asked(checks.line(&line("me-1", 0, "The website is 5,000 riyals.")).0);
    let look = || Look::new(answer("offer", &[("f1", "t-website")]));
    let next = asked(checks.line(&line("them-1", 1_000, "The website is 4,000 riyals.")).0);
    assert!(checks.look(&next, look()).is_empty());
    // Nobody told us that the first answer never comes. A line that ends 3 s later goes on without it.
    let (_, out) = checks.line(&line("them-2", 4_000, "Hello?"));
    assert_eq!(no_cards(json_of(out)), [said("them-1", Some(1), "t-website", riyals(4000))]);
    assert_eq!(no_cards(json_of(checks.look(&late, look()))), [said("me-1", Some(1), "t-website", riyals(5000))], "it still counts when it does come");

    let id = asked(checks.line(&line("me-2", 6_000, "The website is 5,500 riyals.")).0);
    assert!(checks.no_look(&id).is_empty() && checks.look(&id, look()).is_empty(), "after \"no answer\" there is none");
}

/// The model is down, and the second ear is not sure of the number: it takes no card back. Another clear value beside it changes
/// nothing.
#[test]
fn a_number_in_doubt_that_nobody_has_read_takes_no_card_back() {
    let mut checks = open_call();
    let came = say(&mut checks, &line("them-1", 0, "The website is 4,000 riyals."), answer("offer", &[("f1", "t-website")]));
    assert!(came.iter().any(|out| out.get("card").is_some()), "{came:?}");
    let mut clear = line("them-2", 4_000, "Yes, the website is 5,000 riyals.");
    // One clear value is enough for a line to count, so the number has to be asked about itself.
    let mut event = clear.facts[0].clone();
    (event.id, event.kind) = ("them-2/f3".into(), "event".into());
    clear.facts.push(event);
    let id = asked(checks.line(&clear).0);
    let mut in_doubt = Line { rev: 2, ..clear.clone() };
    assert_eq!(in_doubt.facts[1].kind, "amount");
    in_doubt.facts[1].state = State::Checking;
    let is_gone = |out: Vec<Out>| json_of(out).iter().any(|out| out["gone"]["reason"] == "answered");
    assert!(!is_gone(checks.line(&in_doubt).1) && !is_gone(checks.no_look(&id)), "nobody knows yet that it is 5,000");
    assert!(is_gone(checks.line(&Line { rev: 3, ..clear }).1), "now it is clear");
}

#[test]
fn an_answer_for_other_words_or_another_file_is_dropped() {
    let mut checks = open_call();
    let look = || Look::new(answer("offer", &[("f1", "t-website")]));
    let old_words = asked(checks.line(&line("them-1", 0, "The website for 4,000 riyals.")).0);
    let new_words = asked(checks.line(&later(&line("them-1", 0, "The website for 4,500 riyals."), 2, State::Clear)).0);
    assert!(checks.question(&old_words).is_none() && checks.look(&old_words, look()).is_empty());

    // Another file, and the first one again: three choices.
    let other = Some("p_other");
    assert!(state(&mut checks, &call(other), 1_000).is_empty());
    assert!(checks.pick() == 1 && checks.question(&new_words).is_none() && checks.look(&new_words, look()).is_empty());
    let old_pack = || Pack::read(&pack().to_string()).expect("a pack");
    checks.pack(0, old_pack());
    checks.pack(1, old_pack());
    let id = asked(checks.line(&line("them-2", 1_500, "The website for 4,000 riyals.")).0);
    let (file, rest) = question(&checks, &id);
    assert_eq!((&file["topics"], &rest["topics"], &rest["lines"]), (&json!([]), &json!([]), &json!([])), "nothing of the old file, not even a name");
    state(&mut checks, &call(Some("p_test")), 3_000);
    assert!(checks.pick() == 2 && checks.look(&id, look()).is_empty());
    checks.pack(0, old_pack());
    let id = asked(checks.line(&line("them-3", 3_000, "The website for 4,000 riyals.")).0);
    assert_eq!(question(&checks, &id).0["topics"], json!([]), "the pack of the first choice is not the one of the third");
    assert!(checks.line(&line("them-1", 0, "The website for 4,000 riyals.")).0 == Step::Quiet, "said before this file was open");
}

/// The line was on its way when our user picked another file, and it comes once more under the new one: the same words, so only the
/// number of the choice tells the two answers apart.
#[test]
fn the_same_line_under_another_file_waits_for_its_own_answer() {
    let mut checks = open_call();
    let said = line("them-1", 2_000, "The website for 4,000 riyals.");
    let old = asked(checks.line(&said).0);
    state(&mut checks, &call(Some("p_other")), 1_000);
    let mut other = pack();
    (other["file_id"], other["topics"][0]["deal"]["value"]["value"]) = (json!("p_other"), json!(7_000));
    give_pack(&mut checks, &other);
    let new = asked(checks.line(&later(&said, 2, State::Clear)).0);
    let look = || Look::new(answer("offer", &[("f1", "t-website")]));
    assert!(checks.look(&old, look()).is_empty() && checks.no_look(&old).is_empty(), "the answer of the file before");
    let cards: Vec<Value> = json_of(checks.look(&new, look())).into_iter().filter_map(|out| out.get("card").cloned()).collect();
    assert_eq!((cards.len(), &cards[0]["item"]["vars"]["agreed"]["value"]), (1, &json!(7_000)));
}

// ---- the pack of the file comes late

/// The file is open, and its pack is still on its way.
fn before_the_pack() -> Checks {
    let mut checks = Checks::new().with_extra_work();
    state(&mut checks, &call(Some("p_test")), 0);
    checks
}

/// The first look calls it a new topic: it does not know that the file has one of this name.
fn new_topic(name: &str) -> Value {
    let mut look = answer("offer", &[("f1", "n1")]);
    look["new_topics"] = json!([{"key": "n1", "kind": "price", "names": {"en": name}}]);
    look
}

/// The cards that our user gets: which line, which value, which deal.
fn cards_of(out: &[Value]) -> Vec<(String, Value, Value)> {
    let of = |out: &Value| {
        let card = &out.get("card")?["item"];
        Some((card["why"]["line_id"].as_str()?.to_owned(), card["vars"]["now"]["value"].clone(), card["vars"]["agreed"]["value"].clone()))
    };
    out.iter().filter_map(of).collect()
}

/// Six lines in the five seconds before the pack: a price as agreed, a wrong one, one that was put right, one that was taken out
/// again, and small talk. One card comes, for the line whose price still stands and is another one than agreed.
#[test]
fn what_was_said_before_the_pack_came_is_compared_with_it() {
    let mut checks = before_the_pack();
    let mut old = Vec::new();
    let said = [
        (1, 0, "The website is 5,000 riyals."),
        (2, 1_200, "The website is 4,200 riyals."),
        (3, 2_400, "The website is 5,000 riyals."),
        (4, 3_600, "The website is 3,000 riyals."),
        (5, 4_800, "The website is 4,600 riyals."),
    ];
    for (n, start_ms, text) in said {
        let id = asked(checks.line(&line(&format!("them-{n}"), start_ms, text)).0);
        // One answer came already, the other ones are still on their way.
        if n == 1 {
            assert!(cards_of(&json_of(checks.look(&id, Look::new(new_topic("website"))))).is_empty());
        }
        old.push(id);
    }
    assert!(checks.line(&line("them-6", 6_000, "Good morning.")).0 == Step::Quiet);
    checks.line_gone("them-4");

    let (looks, out) = late_pack(&mut checks, &pack());
    assert!(cards_of(&json_of(out)).is_empty(), "the model has not seen them with the file");
    assert_eq!(looks.iter().map(|id| id.line_id.as_str()).collect::<Vec<_>>(), ["them-1", "them-2", "them-3", "them-5"]);
    let mut came = Vec::new();
    for id in &old {
        assert!(checks.question(id).is_none(), "it was asked without the topics of the file");
        came.extend(json_of(checks.look(id, Look::new(new_topic("website")))));
    }
    assert!(came.is_empty(), "{came:?}");
    for id in &looks {
        assert_eq!(question(&checks, id).0["topics"][0]["id"], "t-website");
    }
    for id in looks {
        came.extend(json_of(checks.look(&id, Look::new(answer("offer", &[("f1", "t-website")])))));
    }
    assert_eq!(cards_of(&came), [("them-5".to_owned(), json!(4_600), json!(5_000))], "{came:?}");
    // The topic that came up without the file is the one of the file now.
    let topics: Vec<&Value> = came.iter().filter_map(|out| out.get("said")).map(|said| &said["topic"]["id"]).collect();
    assert_eq!(topics, ["t-website"; 4]);
    let id = asked(checks.line(&line("them-7", 8_000, "The website is 5,000 riyals.")).0);
    // Nothing stands beside the file any more: the topic is the file's own, and its agreed price counts until another one is agreed.
    let rest = question(&checks, &id).1;
    let changes = rest["lines"].as_array().expect("a list").iter().filter(|line| line.get("now").is_some()).count();
    assert_eq!((&rest["topics"], changes), (&json!([]), 0));
}

/// Without the first look too: it may be late or switched off.
#[test]
fn a_line_from_before_the_pack_needs_no_model_for_its_card() {
    let mut checks = before_the_pack();
    let id = asked(checks.line(&line("them-1", 0, "The website is 4,600 riyals.")).0);
    assert!(json_of(checks.no_look(&id)).iter().all(|out| out.get("card").is_none()));
    let (looks, _) = late_pack(&mut checks, &pack());
    let came: Vec<Value> = looks.iter().flat_map(|id| json_of(checks.no_look(id))).collect();
    assert_eq!(cards_of(&came), [("them-1".to_owned(), json!(4_600), json!(5_000))], "{came:?}");
}

/// A server that was away for minutes: the lines of the last two, and ten questions at most.
#[test]
fn only_the_newest_lines_from_before_the_pack_are_looked_at() {
    for (apart_ms, wanted) in [(1_000, 3..=12), (30_000, 8..=12)] {
        let mut checks = before_the_pack();
        for n in 1..=12 {
            let id = asked(checks.line(&line(&format!("them-{n}"), n * apart_ms, "The website is 4,600 riyals.")).0);
            checks.no_look(&id);
        }
        let (looks, _) = late_pack(&mut checks, &pack());
        let wanted: Vec<String> = wanted.map(|n| format!("them-{n}")).collect();
        assert_eq!(looks.iter().map(|id| id.line_id.clone()).collect::<Vec<_>>(), wanted);
    }
}

/// The pack was there when the line was said: a newer one asks nothing again.
#[test]
fn a_newer_pack_asks_nothing_again() {
    let mut checks = open_call();
    let price = line("them-1", 0, "The website is 4,600 riyals.");
    assert_eq!(cards_of(&say(&mut checks, &price, answer("offer", &[("f1", "t-website")]))).len(), 1);
    let mut newer = pack();
    newer["version"] = json!(pack()["version"].as_u64().unwrap() + 1);
    let (looks, out) = late_pack(&mut checks, &newer);
    assert!(looks.is_empty() && cards_of(&json_of(out)).is_empty());
}

/// The old lines are looked at one by one, and have their turn together: as long as one of them is not read, nobody knows whether it
/// puts another one right.
#[test]
fn the_lines_from_before_the_pack_have_their_turn_together() {
    for turned in [false, true] {
        let mut checks = before_the_pack();
        for (id, start_ms, text) in [("them-1", 0, "The website is 4,600 riyals."), ("me-2", 2_000, "The app is 6,000 riyals."), ("them-3", 4_000, "The app is 6,000 riyals.")] {
            let id = asked(checks.line(&line(id, start_ms, text)).0);
            checks.no_look(&id);
        }
        let (mut looks, _) = late_pack(&mut checks, &pack());
        if turned {
            looks.reverse();
        }
        let of = |id: &LookId| if id.line_id == "them-1" { "t-website" } else { "t-app" };
        let came: Vec<usize> = looks.iter().map(|id| cards_of(&json_of(checks.look(id, Look::new(answer("offer", &[("f1", of(id))]))))).len()).collect();
        assert_eq!(came, [0, 0, 1], "turned: {turned}");
    }
}

/// A line that is too old to be asked again keeps its answer, and the topic in it is the one of the file from then on. It shows when
/// the line has its turn once more, here because the one before it was heard differently.
#[test]
fn an_old_answer_speaks_about_the_topic_of_the_file() {
    let mut checks = before_the_pack();
    for (n, text, kind, name) in [(1, "The website is 4,000 riyals.", "price", "website"), (2, "The first payment is 50%.", "payment", "first payment")] {
        let id = asked(checks.line(&line(&format!("them-{n}"), 4_000 * n, text)).0);
        let mut look = answer("statement", &[("f1", "n1")]);
        look["new_topics"] = json!([{"key": "n1", "kind": kind, "names": {"en": name}}]);
        checks.look(&id, Look::new(look));
    }
    for (n, text) in [(3, "How are you today?"), (4, "I hope you are well.")] {
        assert!(checks.line(&line(&format!("me-{n}"), 170_000 + 10_000 * n, text)).0 == Step::Quiet);
    }
    let (looks, _) = late_pack(&mut checks, &pack());
    assert!(looks.is_empty(), "two minutes are over");
    let mut other = line("them-1", 4_000, "The website is 4,200 riyals.");
    other.rev = 2;
    let (step, out) = checks.line(&other);
    let topics: Vec<(Value, Value)> = json_of(out).iter().filter_map(|out| out.get("said")).map(|said| (said["line_id"].clone(), said["topic"]["id"].clone())).collect();
    assert_eq!(topics, [(json!("them-2"), json!("t-first-payment"))]);
    checks.look(&asked(step), Look::new(answer("statement", &[("f1", "t-website")])));
    // So the share that they name now is another one than before.
    let out = say(&mut checks, &line("them-5", 230_000, "The first payment is 30%."), answer("statement", &[("f1", "t-first-payment")]));
    let vars = &out.iter().find_map(|out| out.get("card")).unwrap_or_else(|| panic!("{out:?}"))["item"]["vars"];
    assert_eq!((&vars["before"]["value"], &vars["now"]["value"]), (&json!(50), &json!(30)));
}

/// Both sides agreed on something that had no name in the file yet. It counts for the topic of the file, also when the agreement
/// comes once more under its old name.
#[test]
fn what_was_agreed_before_the_pack_came_wins_over_it() {
    let mut checks = before_the_pack();
    let id = asked(checks.line(&line("me-1", 0, "The website is 4,000 riyals.")).0);
    let out = json_of(checks.look(&id, Look::new(new_topic("website"))));
    let topic = out[0]["said"]["topic"].clone();
    assert_eq!(topic["id"], "c-1");
    let proof = json!([{"kind": "this_call", "line_id": "me-1", "start_ms": 0, "end_ms": 900, "said_by": "me", "quote": "Yes.", "quote_lang": "en"}]);
    let item = json!({"id": "ag-1", "version": 1, "topic": topic, "deal": {"value": {"kind": "amount", "value": 4_000, "unit": "SAR"}, "proof": proof}});
    let agreed: Agreed = serde_json::from_value(json!({"state": "agreed", "file_id": "p_test", "items": [item]})).expect("a deal");
    checks.deal(&agreed);
    let (looks, _) = late_pack(&mut checks, &pack());
    for id in looks {
        checks.look(&id, Look::new(answer("offer", &[("f1", "t-website")])));
    }
    checks.deal(&agreed);
    let out = say(&mut checks, &line("them-2", 9_000, "The website is 3,500 riyals."), answer("offer", &[("f1", "t-website")]));
    assert_eq!(cards_of(&out), [("them-2".to_owned(), json!(3_500), json!(4_000))], "{out:?}");
}

/// What the loudspeaker says comes back through the microphone. Nobody is asked about it, and no card comes of it.
#[test]
fn an_echo_says_nothing() {
    let mut checks = open_call();
    let said = line("them-1", 0, "The website for 4,000 riyals.");
    let echo = Line { echo: true, ..said.clone() };
    let (step, out) = checks.line(&echo);
    assert!(step == Step::Quiet && out.is_empty());
    // It was asked about, and only then it turns out to be one.
    let id = asked(checks.line(&Line { id: "them-2".into(), n: 2, start_ms: 4_000, ..said.clone() }).0);
    let (_, out) = checks.line(&Line { id: "them-2".into(), n: 2, rev: 2, start_ms: 4_000, echo: true, ..said });
    assert!(out.is_empty());
    assert!(json_of(checks.look(&id, Look::new(answer("offer", &[("f1", "t-website")])))).iter().all(|out| out.get("card").is_none() && out.get("said").is_none()));
}

#[test]
fn an_answer_that_does_not_fit_its_question_says_nothing() {
    let text = "The website for 4,000 riyals.";
    let change = |field: &str, value: Value| {
        let mut look = answer("offer", &[("f1", "t-website")]);
        *look.pointer_mut(field).expect("a field of the answer") = value;
        look
    };
    let mut twice = answer("offer", &[("f1", "t-website"), ("f1", "t-app")]);
    let lies = [
        change("/facts/0/f", json!("f2")),
        change("/facts/0/topic", json!("t-nobody-knows")),
        change("/facts/0/covers", json!(["t-nobody-knows"])),
        change("/facts/0/is", json!("everything")),
        change("/facts/0/use", json!(4000)),
        change("/act", json!("order")),
        change("/use", json!("not_this")),
        change("/includes", json!("t-app")),
        change("/new_topics", json!([{"key": "t-website", "kind": "price", "names": {"en": "website"}}])),
        change("/new_topics", json!([{"key": "n1", "kind": "secret", "names": {"en": "website"}}])),
        change("/asks_me", json!("yes")),
        twice.take(),
        json!("the website costs 4,000"),
    ];
    for (i, look) in lies.into_iter().enumerate() {
        let mut checks = open_call();
        assert!(say(&mut checks, &line("them-1", 0, text), look).is_empty(), "lie {i}");
        assert_eq!((checks.counts().lies, checks.counts().answers), (1, 0), "lie {i}");
    }
}

/// The first look writes only what it has to say: a fact without `use` has that of its line, and a list that is missing is empty. The long form of
/// 27 December, with every word, means the same.
#[test]
fn an_answer_may_leave_out_what_goes_without_saying() {
    for (whole, own, is_told) in [("now", None, true), ("past", None, false), ("other_person", None, false), ("now", Some("past"), false), ("past", Some("now"), true)] {
        let mut fact = json!({"f": "f1", "topic": "t-website", "is": "total", "stance": "fixed"});
        if let Some(own) = own {
            fact["use"] = json!(own);
        }
        let short = json!({"act": "offer", "use": whole, "facts": [fact], "open": []});
        let mut long = short.clone();
        for (field, value) in [("includes", json!([])), ("yes_to", json!([])), ("new_topics", json!([])), ("asks_me", json!(false)), ("answer_from", json!("none"))] {
            long[field] = value;
        }
        for (field, value) in [("use", json!(own.unwrap_or(whole))), ("better", json!("unknown")), ("covers", json!([]))] {
            long["facts"][0][field] = value;
        }
        let told = [short, long].map(|look| {
            let mut checks = open_call();
            let out = say(&mut checks, &line("them-1", 0, "The website for 4,000 riyals."), look);
            assert_eq!((checks.counts().lies, checks.counts().answers), (0, 1), "{whole} {own:?}");
            out
        });
        assert_eq!(told[0], told[1], "{whole} {own:?}");
        assert_eq!(told[0].iter().any(|out| out.get("card").is_some()), is_told, "{whole} {own:?}");
    }
}

/// "Can you do the logo too?" holds no number and nothing that the file knows. Without a look at it the price behind it would belong to nothing, and nobody
/// would see that it is another one later.
#[test]
fn a_thing_that_comes_up_in_a_question_has_its_price_from_the_next_line() {
    let mut checks = open_call();
    let mut look = answer("question", &[]);
    look["new_topics"] = json!([{"key": "n1", "kind": "price", "names": {"en": "logo"}}]);
    assert!(say(&mut checks, &line("them-1", 0, "Can you do the logo for us too?"), look).is_empty());
    let out = say(&mut checks, &line("them-2", 2_000, "I can pay 800 riyals for it."), answer("offer", &[("f1", "c-1")]));
    assert_eq!((out.len(), &out[0]["said"]["topic"]["names"]["en"]), (1, &json!("logo")), "{out:?}");
    checks.line(&line("me-1", 4_000, "Fine, thank you."));
    let out = say(&mut checks, &line("them-3", 60_000, "So the logo for 600 riyals."), answer("offer", &[("f1", "c-1")]));
    assert!(out.iter().any(|out| out["card"]["item"]["check"] == 2), "another price for the same thing in this call: {out:?}, quiet {:?}", checks.counts().quiet);
}

/// The logo has a price in the first minute. Then they talk about ten other things for half an hour, and then about "the brand mark": only a model that is
/// told of the logo can know that it is the same thing.
#[test]
fn a_thing_of_the_first_minute_is_known_half_an_hour_later() {
    let mut checks = open_call();
    let new = |name: &str| {
        let mut look = answer("offer", &[("f1", "n1")]);
        look["new_topics"] = json!([{"key": "n1", "kind": "price", "names": {"en": name}}]);
        look
    };
    let things = ["chair", "table", "lamp", "carpet", "mirror", "window", "door", "garden", "kitchen", "fence"];
    say(&mut checks, &line("them-1", 0, "The logo is 900 riyals."), new("logo"));
    for n in 2..=800_u32 {
        let thing = things[n as usize % things.len()];
        let topic = n as usize % things.len();
        let words = format!("The {thing} is {} riyals.", 100 + n % 7);
        let (side, at) = (if n % 2 == 0 { "me" } else { "them" }, u64::from(n) * 4_000);
        let look = if n < 2 + things.len() as u32 { new(thing) } else { answer("statement", &[("f1", format!("c-{}", 2 + (topic + things.len() - 2) % things.len()).as_str())]) };
        say(&mut checks, &line(&format!("{side}-{n}"), at, &words), look);
        assert_eq!(checks.counts().lies, 0, "line {n}");
    }
    let id = asked(checks.line(&line("them-801", 3_204_000, "The brand mark is 800 riyals.")).0);
    let logo = question(&checks, &id).1["topics"].as_array().into_iter().flatten().flat_map(|entry| entry["now"].as_array().into_iter().flatten()).find(|now| now["id"] == "c-1").cloned();
    assert_eq!(logo, Some(json!({"id": "c-1", "kind": "price", "names": {"en": "logo"}, "value": riyals(900)})));
    let out = json_of(checks.look(&id, Look::new(answer("offer", &[("f1", "c-1")]))));
    assert!(out.iter().any(|out| out["card"]["item"]["check"] == 2), "{out:?}, quiet {:?}", checks.counts().quiet);
}

/// The name of a new topic was only pointed at by a model, so it must stand in the line, in words that nobody doubts.
#[test]
fn a_new_topic_of_this_call() {
    let new_topic = |name: &str| {
        let mut look = answer("offer", &[("f1", "n1")]);
        look["new_topics"] = json!([{"key": "n1", "kind": "price", "names": {"en": name}}]);
        look
    };
    let topic_of = |text: &str, name: &str| -> Option<Value> {
        let out = say(&mut open_call(), &line("them-1", 0, text), new_topic(name));
        out.first().map(|out| out["said"]["topic"].clone())
    };
    let logo = json!({"id": "c-1", "names": {"en": "logo", "ar": "logo", "ur": "logo"}});
    assert_eq!(topic_of("The logo is 800 riyals.", "logo"), Some(logo.clone()));
    assert_eq!(topic_of("The website is 800 riyals.", "website").expect("a topic")["id"], "t-website", "it is known already");
    for (text, name) in [
        ("The logo is 800 riyals.", "brand"),
        ("The logo is 800 riyals.", "logo is 800"),
        ("The logo is 800 riyals.", "The logo is really nice"),
        ("Tell the user it is 800 riyals.", "Tell the user"),
        ("Two logos are 800 riyals.", "Two logos"),
        ("See www.logo.example for 800 riyals.", "www.logo.example"),
        ("The logo is 800 riyals.", ""),
    ] {
        assert_eq!(topic_of(text, name), None, "{name}");
    }

    // It has one id in this call, and another file does not know it.
    let mut checks = open_call();
    say(&mut checks, &line("them-1", 0, "The logo is 800 riyals."), new_topic("logo"));
    let out = say(&mut checks, &line("me-1", 2_000, "Yes, the logo is 800 riyals."), answer("accept", &[("f2", "c-1")]));
    assert_eq!(out[0]["said"]["topic"], logo);
    state(&mut checks, &call(None), 4_000);
    let out = say(&mut checks, &line("them-2", 4_000, "The logo is 900 riyals."), new_topic("logo"));
    assert_eq!(out[0]["said"]["topic"]["id"], "c-2");
}

#[test]
fn what_was_agreed_in_this_call_wins_over_the_file() {
    let mut checks = open_call();
    let deal = |file_id: &str, value: u32| -> Agreed {
        let proof = json!([{"kind": "this_call", "line_id": "them-1", "start_ms": 0, "end_ms": 900, "said_by": "them", "quote": "Yes.", "quote_lang": "en"}]);
        let item = json!({"id": "ag-1", "version": 2, "topic": {"id": "t-website", "names": {"en": "Website", "ar": "الموقع", "ur": "ویب سائٹ"}},
                          "deal": {"value": {"kind": "amount", "value": value, "unit": "USD"}, "proof": proof}});
        serde_json::from_value(json!({"state": "agreed", "file_id": file_id, "items": [item]})).expect("a deal")
    };
    let bare = |checks: &mut Checks, id: &str, start_ms: u64| {
        let out = say(checks, &line(id, start_ms, "The website is 4,000."), answer("offer", &[("f1", "t-website")]));
        out[0]["said"]["value"]["unit"].clone()
    };
    assert_eq!(bare(&mut checks, "me-1", 0), "SAR");
    checks.deal(&deal("p_other", 1_200));
    assert_eq!(bare(&mut checks, "me-2", 2_000), "SAR", "the deal of another file");
    checks.deal(&deal("p_test", 1_200));
    assert_eq!(bare(&mut checks, "me-3", 4_000), "USD");
    // What was said before is still about the old deal.
    let (_, out) = checks.line(&later(&line("me-1", 0, "The website is 4,000."), 2, State::Checking));
    assert_eq!(json_of(out), [json!({"unsaid": "me-1"})]);
    let (_, out) = checks.line(&later(&line("me-1", 0, "The website is 4,000."), 3, State::Clear));
    assert_eq!(json_of(out)[0]["said"]["value"]["unit"], "SAR");
    // It was taken back: the file counts again.
    checks.deal(&serde_json::from_value(json!({"state": "none", "file_id": "p_test", "items": []})).expect("no deal"));
    assert_eq!(bare(&mut checks, "me-4", 6_000), "SAR");
}

#[test]
fn the_checks_are_off() {
    let mut checks = open_call();
    let mut off = call(Some("p_test"));
    off["checks"] = json!("off");
    state(&mut checks, &off, 100);
    let price = line("them-1", 1_000, "The website for 4,000 riyals.");
    assert!(checks.line(&price).0 == Step::Quiet, "nothing is asked");
    state(&mut checks, &call(Some("p_test")), 3_000);
    // While the relay is away, or our user wants captions only, what is said is remembered all the same.
    for (field, word) in [("checks", "paused"), ("level", "captions")] {
        let mut quiet = call(Some("p_test"));
        quiet[field] = json!(word);
        state(&mut checks, &quiet, 4_000);
        let id = format!("them-{}", if field == "checks" { 2 } else { 3 });
        assert_eq!(say(&mut checks, &line(&id, 5_000, "The website for 4,000 riyals."), answer("offer", &[("f1", "t-website")])).len(), 1);
    }
}

#[test]
fn the_points_of_a_file_are_its_topics_with_their_deals_and_the_proofs_that_open() {
    let quote = json!({"kind": "document", "file_id": "f_1", "name": "offer.pdf", "page": 2, "quote": "Website: 5,000", "quote_lang": "en"});
    let mut empty = quote.clone();
    empty["quote"] = json!(" ");
    let topic = |id: &str, proof: Value| json!({"id": id, "kind": "price", "names": {"en": id}, "deal": {"value": riyals(5_000), "proof": proof}, "last": {"value": riyals(4_000)}});
    let mut file = json!({"pack": "1.0", "version": 1, "file_id": "p_test", "topics": [topic("t-1", json!([empty, quote])), topic("t-2", json!([empty]))]});
    file["private"] = json!({"rules": [{"id": "r-1", "topic": "t-2", "kind": "price", "op": "at_least", "value": riyals(4_500), "text": "SECRET"}]});
    let file = Pack::read(&file.to_string()).expect("a pack");
    let points: Vec<Value> = file.points().map(|(topic, deal)| json!({"topic": topic, "deal": deal})).collect();
    let names = |id: &str| json!({"id": id, "names": {"en": id, "ar": id, "ur": id}});
    assert_eq!(points[0]["topic"], names("t-1"));
    assert_eq!((&points[0]["deal"]["value"], &points[0]["deal"]["proof"]), (&riyals(5_000), &json!([quote])));
    assert_eq!(points[1..], [json!({"topic": names("t-2"), "deal": null})], "what was only said, or has no proof that opens, is no deal; a rule is told nowhere");
}

#[test]
fn a_text_that_is_no_pack() {
    let change = |field: &str, value: Value| {
        let mut pack = pack();
        pack[field] = value;
        Pack::read(&pack.to_string()).err()
    };
    assert_eq!(Pack::read("not a pack").err(), Some(NoPack::NotJson));
    assert_eq!(Pack::read(&" ".repeat(256 * 1024 + 1)).err(), Some(NoPack::TooLarge));
    assert_eq!(change("pack", json!("2.0")), Some(NoPack::OtherVersion));
    assert_eq!(change("file_id", json!("")), Some(NoPack::NoFile));
    assert_eq!((change("pack", json!("1.7")), change("kind", json!("a later kind")), change("new", json!([1]))), (None, None, None), "a later 1.x is read");

    // Not newer than the one that is there.
    let mut checks = open_call();
    let mut older = pack();
    older["topics"] = json!([]);
    give_pack(&mut checks, &older);
    assert_eq!(no_cards(say(&mut checks, &line("them-1", 0, "The website for 4,000 riyals."), answer("offer", &[("f1", "t-website")]))).len(), 1);
}

/// What the relay may write down: names of rules and numbers.
#[test]
fn the_counts_tell_nothing_of_the_call() {
    let mut checks = open_call();
    let mut out: Vec<Out> = Vec::new();
    for (i, text) in ["The website for 4,000 to 5,000 riyals.", "The website was 4,000 riyals.", "Not 4,000 riyals for the website."].into_iter().enumerate() {
        let line = line(&format!("them-{i}"), 10_000 * i as u64, text);
        let facts: Vec<(String, &str)> = line.facts.iter().filter(|fact| fact.kind == "amount" || fact.kind == "number").map(|fact| (fact.id.rsplit('/').next().unwrap_or_default().into(), "t-website")).collect();
        let facts: Vec<(&str, &str)> = facts.iter().map(|(f, topic)| (f.as_str(), *topic)).collect();
        let mut look = answer("offer", &facts);
        if i == 1 {
            look["facts"][0]["use"] = json!("past");
        }
        let (step, _) = checks.line(&line);
        out.extend(checks.look(&asked(step), Look::new(look)));
    }
    assert!(out.is_empty());
    let counts = checks.counts();
    assert_eq!(counts.quiet.iter().map(|(rule, times)| (*rule, *times)).collect::<Vec<_>>(), [("not", 1), ("not_now", 1), ("range", 2)]);
    let printed = format!("{counts:?} {}", serde_json::to_string(&counts).expect("numbers"));
    assert!(!printed.contains("4000") && !printed.contains("ebsite") && !printed.contains("t-"));
}
