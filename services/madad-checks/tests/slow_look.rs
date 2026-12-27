//! The answer of the first look comes when its line has gone on without it: what it may still add, and what it may not.

mod talk;

use madad_checks::{Checks, Look, LookId, Out, Step, Tap};
use madad_record::record::State;
use serde_json::{Value, json};
use talk::{answer, asked, call, give_pack, json as sent, later, line, open_call, pack, say, state};

const LESS: &str = "The website is 4,000 riyals.";

/// A line whose answer is not there after 1.2 seconds, and what comes then.
fn slow(checks: &mut Checks, id: &str, start_ms: u64, text: &str) -> (LookId, Vec<Value>) {
    let (step, out) = checks.line(&line(id, start_ms, text));
    assert!(out.is_empty(), "nothing comes before the answer");
    let look = asked(step);
    let out = sent(checks.not_yet(&look));
    assert!(checks.question(&look).is_some(), "it still waits for its answer");
    (look, out)
}

fn comes(checks: &mut Checks, id: &LookId, look: Value) -> Vec<Value> {
    sent(checks.look(id, Look::new(look)))
}

/// Without what was only said: the cards, and those that go.
fn cards(out: &[Value]) -> Vec<String> {
    let id = |of: &Value| of["id"].as_str().expect("an id").to_owned();
    let card = |one: &Value| one.get("card").map(|card| format!("card {}", id(&card["item"])));
    let gone = |one: &Value| one.get("gone").map(|gone| format!("gone {}", id(gone)));
    out.iter().filter_map(|one| card(one).or_else(|| gone(one))).collect()
}

fn website(act: &str) -> Value {
    answer(act, &[("f1", "t-website")])
}

/// Of two lines the first look sees what no code can: "and that is my last price" is about the website too.
const NO_NAME: &str = "I can only pay 4,000 riyals for it.";

#[test]
fn a_late_answer_brings_the_card_that_only_it_can_see() {
    let mut checks = open_call();
    let (id, out) = slow(&mut checks, "them-1", 1_000, NO_NAME);
    assert_eq!(cards(&out), [""; 0]);
    assert_eq!(cards(&comes(&mut checks, &id, website("offer"))), ["card card-them-1-1"]);
    assert!(checks.question(&id).is_none());
    assert_eq!(cards(&comes(&mut checks, &id, website("offer"))), [""; 0], "an answer counts once");
    assert_eq!((checks.counts().looks, checks.counts().answers), (1, 1));
}

#[test]
fn the_card_that_is_there_already_does_not_come_twice() {
    let mut checks = open_call();
    let (id, out) = slow(&mut checks, "them-1", 1_000, LESS);
    assert_eq!(cards(&out), ["card card-them-1-1"], "the way without a model has it at 1.2 seconds");
    checks.shown("card-them-1-1");
    assert_eq!(cards(&comes(&mut checks, &id, website("offer"))), [""; 0]);
}

#[test]
fn a_card_that_our_user_has_closed_does_not_come_back() {
    for tap in [Tap::Close, Tap::NotImportant, Tap::Wrong] {
        let mut checks = open_call();
        let (id, _) = slow(&mut checks, "them-1", 1_000, LESS);
        checks.shown("card-them-1-1");
        checks.tap("card-them-1-1", tap);
        assert_eq!(cards(&comes(&mut checks, &id, website("offer"))), [""; 0]);

        // Nor as another one about the same number: only the model sees that it is under our user's own limit too.
        let mut checks = with_a_rule();
        let (id, _) = slow(&mut checks, "them-1", 1_000, LESS);
        checks.shown("card-them-1-1");
        checks.tap("card-them-1-1", tap);
        assert_eq!(cards(&comes(&mut checks, &id, website("offer"))), [""; 0]);
    }
}

fn with_a_rule() -> Checks {
    let mut pack = pack();
    pack["private"] = json!({"rules": [{"id": "r-1", "topic": "t-website", "kind": "price", "op": "at_least", "value": {"kind": "amount", "value": 4500, "unit": "SAR"}, "text": "Not below 4,500 for the website"}]});
    let mut checks = Checks::new().with_extra_work();
    state(&mut checks, &call(Some("p_test")), 0);
    talk::give_pack(&mut checks, &pack);
    checks
}

/// While the card is open, what the model adds stands on the same card.
#[test]
fn the_rest_comes_on_the_card_that_is_open() {
    let mut checks = with_a_rule();
    let (id, out) = slow(&mut checks, "them-1", 1_000, LESS);
    assert_eq!((cards(&out), &out[0]["card"]["item"]["check"]), (vec!["card card-them-1-1".to_owned()], &json!(1)));
    checks.shown("card-them-1-1");
    let out = comes(&mut checks, &id, website("offer"));
    let card = out.iter().find_map(|one| one.get("card")).expect("the same card, with the limit on it");
    assert_eq!((cards(&out), &card["item"]["check"]), (vec!["card card-them-1-1".to_owned()], &json!(6)));
}

/// They have named another day meanwhile. That line said nothing for a topic, and still it answers.
#[test]
fn a_day_off_that_is_no_plan_any_more_has_no_card() {
    let open_call = || {
        let mut checks = Checks::with_days_off();
        state(&mut checks, &call(Some("p_test")), 0);
        talk::give_pack(&mut checks, &pack());
        checks
    };
    let friday = "Can we do it on Friday the 15th of January?";
    let mut checks = open_call();
    let (id, _) = slow(&mut checks, "them-1", 1_000, friday);
    assert_eq!(cards(&comes(&mut checks, &id, answer("question", &[]))), ["card card-them-1-1"], "a day off in Riyadh");

    let mut checks = open_call();
    let (id, _) = slow(&mut checks, "them-1", 1_000, friday);
    say(&mut checks, &line("me-1", 3_000, "Thursday the 14th of January is better."), answer("statement", &[]));
    assert_eq!(cards(&comes(&mut checks, &id, answer("question", &[]))), [""; 0]);
}

#[test]
fn the_answer_knows_better_than_the_way_without_it() {
    let mut checks = open_call();
    let (id, _) = slow(&mut checks, "them-1", 1_000, LESS);
    let mut other = website("statement");
    other["use"] = json!("other_person");
    other["facts"][0]["use"] = json!("other_person");
    assert_eq!(cards(&comes(&mut checks, &id, other)), ["gone card-them-1-1"], "it was the price of somebody else");
}

#[test]
fn an_answer_that_does_not_fit_leaves_the_plain_card() {
    let mut checks = open_call();
    let (id, _) = slow(&mut checks, "them-1", 1_000, LESS);
    assert_eq!(cards(&comes(&mut checks, &id, answer("offer", &[("f9", "t-website")]))), [""; 0]);
    assert_eq!(checks.counts().lies, 1);
    assert_eq!(cards(&sent(checks.no_look(&id))), [""; 0], "and it is over");
    // Also when its line is checked again: a newer file has the same deal.
    let mut newer = pack();
    newer["version"] = json!(2);
    assert_eq!(cards(&sent(talk::give_pack(&mut checks, &newer))), [""; 0]);
}

/// Two lines about one price, and the answer about the second one is there first.
#[test]
fn answers_in_the_wrong_order_show_only_the_newest_price() {
    for (newest, at_once) in [("Sorry, 4,500 riyals.", vec!["card card-them-2-1"]), ("Sorry, 5,000 riyals as agreed.", vec![])] {
        let mut checks = open_call();
        let (first, _) = slow(&mut checks, "them-1", 1_000, NO_NAME);
        let (second, _) = slow(&mut checks, "them-2", 3_000, newest);
        assert_eq!(cards(&comes(&mut checks, &second, website("offer"))), at_once);
        let out = comes(&mut checks, &first, website("offer"));
        assert_eq!(cards(&out), [""; 0], "{newest}: the older price is no news any more");
        assert!(out.iter().any(|one| one["said"]["line_id"] == "them-1"), "but it was said: {out:?}");
    }
}

/// The usual order: the older line is understood while the newer one still waits. Nobody knows yet what its number is about, so the
/// older price stays away, and for good when the second answer never comes.
#[test]
fn an_older_price_waits_until_the_newer_number_is_understood() {
    for (newest, at_last) in [("Sorry, 4,500 riyals.", vec!["card card-them-2-1"]), ("Sorry, 5,000 riyals as agreed.", vec![])] {
        for rule in [false, true] {
            let begin = || {
                let mut checks = if rule { with_a_rule() } else { open_call() };
                let (first, _) = slow(&mut checks, "them-1", 1_000, NO_NAME);
                let (second, _) = slow(&mut checks, "them-2", 3_000, newest);
                assert_eq!(cards(&comes(&mut checks, &first, website("offer"))), [""; 0], "{newest}: he has corrected himself");
                (checks, second)
            };
            let (mut checks, second) = begin();
            assert_eq!(cards(&comes(&mut checks, &second, website("offer"))), at_last);

            let (mut checks, second) = begin();
            assert_eq!(cards(&sent(checks.no_look(&second))), [""; 0], "{newest}: the second answer never comes");
            assert_eq!(cards(&sent(checks.line(&line("me-1", 9_000, "Let me write that down.")).1)), [""; 0]);

            let (mut checks, second) = begin();
            assert_eq!(cards(&comes(&mut checks, &second, answer("offer", &[("f9", "t-website")]))), [""; 0], "{newest}: it does not fit");
        }
    }
}

#[test]
fn of_three_quick_prices_only_the_last_has_a_card() {
    let mut checks = open_call();
    let lines = [("them-1", 1_000, NO_NAME), ("them-2", 2_500, "Sorry, 4,500 riyals."), ("them-3", 4_000, "No, 4,200 riyals.")];
    let looks = lines.map(|(id, at, text)| slow(&mut checks, id, at, text).0);
    assert_eq!(cards(&comes(&mut checks, &looks[0], website("offer"))), [""; 0]);
    assert_eq!(cards(&comes(&mut checks, &looks[1], website("offer"))), [""; 0]);
    assert_eq!(cards(&comes(&mut checks, &looks[2], answer("offer", &[("f2", "t-website")]))), ["card card-them-3-1"], "\"no\" is its first fact");
}

/// The newer number was about something else, or its line is gone: then the older price is the newest one.
#[test]
fn the_older_price_comes_when_the_newer_number_was_something_else() {
    let begin = || {
        let mut checks = open_call();
        let (first, _) = slow(&mut checks, "them-1", 1_000, NO_NAME);
        let (second, _) = slow(&mut checks, "them-2", 3_000, "My brother pays 4,500 riyals.");
        assert_eq!(cards(&comes(&mut checks, &first, website("offer"))), [""; 0]);
        (checks, second)
    };
    let (mut checks, second) = begin();
    let mut other = website("statement");
    (other["use"], other["facts"][0]["use"]) = (json!("other_person"), json!("other_person"));
    assert_eq!(cards(&comes(&mut checks, &second, other)), ["card card-them-1-1"]);
    assert_eq!(cards(&sent(checks.line(&line("me-1", 9_000, "Let me write that down.")).1)), [""; 0], "once");

    let (mut checks, _) = begin();
    assert_eq!(cards(&sent(checks.line_gone("them-2"))), ["card card-them-1-1"]);

    // A number that can be no price holds nothing up.
    let mut checks = open_call();
    let (first, _) = slow(&mut checks, "them-1", 1_000, NO_NAME);
    slow(&mut checks, "them-2", 3_000, "It takes three weeks.");
    assert_eq!(cards(&comes(&mut checks, &first, website("offer"))), ["card card-them-1-1"]);
}

/// The card had its answer before the model did: nothing about that number comes any more, also not that it was under our user's
/// own limit.
#[test]
fn a_card_that_has_its_answer_does_not_come_back() {
    for (rule, answered) in [(false, "Sorry, the website is 5,000 riyals."), (true, "Sorry, the website is 5,000 riyals."), (false, "Sorry, 5,000 riyals."), (true, "Sorry, 5,000 riyals.")] {
        let mut checks = if rule { with_a_rule() } else { open_call() };
        let (first, out) = slow(&mut checks, "them-1", 1_000, LESS);
        assert_eq!(cards(&out), ["card card-them-1-1"]);
        let (second, out) = slow(&mut checks, "them-2", 3_000, answered);
        assert_eq!(cards(&out), ["gone card-them-1-1"]);
        assert_eq!(cards(&comes(&mut checks, &first, website("offer"))), [""; 0], "{answered} with a rule: {rule}");
        assert_eq!(cards(&comes(&mut checks, &second, website("accept"))), [""; 0]);
    }
}

/// Both said yes to that price while the model was still reading the line: it is the deal now, and no news under our user's limit.
#[test]
fn a_price_that_both_have_agreed_on_does_not_come_back() {
    let mut checks = with_a_rule();
    let (first, out) = slow(&mut checks, "them-1", 1_000, LESS);
    assert_eq!(cards(&out), ["card card-them-1-1"]);
    checks.line(&line("me-1", 3_000, "Okay."));
    let topic = json!({"id": "t-website", "names": {"en": "Website", "ar": "الموقع", "ur": "ویب سائٹ"}});
    let deal = json!({"value": {"kind": "amount", "value": 4000, "unit": "SAR"}, "proof": [{"kind": "user", "text": "Okay.", "at": "2026-12-22T11:00:03+03:00"}]});
    let agreed = json!({"state": "agreed", "file_id": "p_test", "items": [{"id": "ag-1", "version": 2, "topic": topic, "deal": deal}]});
    assert_eq!(cards(&sent(checks.deal(&serde_json::from_value(agreed).expect("what is agreed")))), ["gone card-them-1-1"]);
    assert_eq!(cards(&comes(&mut checks, &first, website("offer"))), [""; 0]);
}

/// "No" is its first fact.
const OURS: &str = "No, the website is 5,000 riyals.";

/// Our own side has put it right meanwhile.
#[test]
fn whoever_says_something_newer_about_it_keeps_the_card_away() {
    let mut checks = open_call();
    let (first, _) = slow(&mut checks, "them-1", 1_000, NO_NAME);
    say(&mut checks, &line("me-1", 3_000, OURS), answer("refuse", &[("f2", "t-website")]));
    assert_eq!(cards(&comes(&mut checks, &first, website("offer"))), [""; 0]);

    // Also when nobody has understood that line yet: it names the topic and a number.
    let mut checks = open_call();
    let (first, _) = slow(&mut checks, "them-1", 1_000, NO_NAME);
    slow(&mut checks, "me-1", 3_000, OURS);
    assert_eq!(cards(&comes(&mut checks, &first, website("offer"))), [""; 0]);

    // About something else it changes nothing.
    let mut checks = open_call();
    let (first, _) = slow(&mut checks, "them-1", 1_000, NO_NAME);
    say(&mut checks, &line("me-1", 3_000, "The first payment is 30 percent."), answer("statement", &[("f1", "t-first-payment")]));
    assert_eq!(cards(&comes(&mut checks, &first, website("offer"))), ["card card-them-1-1"]);
}

/// An answer may take five seconds. What they have taken back, put right or heard our answer to by then is no news any more, whether that
/// line has been read or nobody reads it.
#[test]
fn what_is_settled_before_the_answer_comes_has_no_card() {
    let settled = [
        ("taken back", "them-2", "Forget what I said, we stay with the 5,000 riyals.", "f1", "accept"),
        ("taken back", "them-2", "No, not 4,000 riyals, leave the website as agreed.", "f2", "refuse"),
        ("put right", "them-2", "Sorry, 5,000 riyals for the website.", "f1", "statement"),
        ("answered", "me-1", OURS, "f2", "refuse"),
        ("taken back without a number", "them-2", "Okay okay, leave it as we agreed.", "", "accept"),
        ("taken back without a number", "them-2", "Forget it.", "", "refuse"),
        ("taken back without a number", "them-2", "Sorry, I meant the app.", "", "statement"),
        ("taken back without a number", "them-2", "خلاص انسى الموضوع.", "", "refuse"),
        ("taken back in words that no list knows", "them-2", "No no, we stay with what is in the contract.", "", "refuse"),
        ("taken back in words that no list knows", "them-2", "لا لا، نمشي على اللي في العقد.", "", "refuse"),
        ("taken back in words that no list knows", "them-2", "نہیں نہیں، جو کاغذ پر ہے وہی چلے گا۔", "", "refuse"),
        ("back to the old price", "them-2", "Alright, then we keep the old price.", "", "accept"),
        ("back to the old price", "them-2", "طيب، نمشي على السعر القديم.", "", "accept"),
        ("back to the old price", "them-2", "ٹھیک ہے، پرانی قیمت ہی رکھیں۔", "", "accept"),
        ("taken back without a number", "them-2", "معذرت، میرا مطلب ایپ تھا۔", "", "statement"),
    ];
    for (what, id, text, fact, act) in settled {
        for is_read in [true, false] {
            let mut checks = open_call();
            let (first, _) = slow(&mut checks, "them-1", 1_000, NO_NAME);
            let (step, mut out) = checks.line(&line(id, 3_000, text));
            if let Step::Look(second) = step {
                out.extend(if is_read { checks.look(&second, Look::new(if fact.is_empty() { answer(act, &[]) } else { answer(act, &[(fact, "t-website")]) })) } else { checks.no_look(&second) });
            }
            let mut came = cards(&sent(out));
            came.extend(cards(&comes(&mut checks, &first, website("offer"))));
            assert_eq!(came, [""; 0], "{what}, read: {is_read}: {text}");
        }
    }
}

/// They take it back, our user only says "okay" to that, and then the answer about the first line comes. An "okay" is one to the newest thing.
#[test]
fn our_okay_to_a_step_back_brings_nothing() {
    let talks: [&[(&str, &str)]; 7] = [
        &[("them-2", "Forget it."), ("me-1", "Okay.")],
        &[("them-2", "Sorry, I meant the app."), ("me-1", "Okay.")],
        &[("them-2", "Alright, then we keep the old price."), ("me-1", "Okay.")],
        &[("them-2", "خلاص انسى الموضوع."), ("me-1", "تمام.")],
        &[("me-1", "The website stays at 5,000 riyals."), ("them-2", "Okay, fine."), ("me-2", "Okay.")],
        &[("them-2", "Sorry, I meant the app."), ("me-1", "Okay, 4,000.")],
        &[("them-2", "معذرت، میرا مطلب ایپ تھا۔"), ("me-1", "Okay, 4,000 riyals.")],
    ];
    for talk in talks {
        for (theirs, act) in [(NO_NAME, "offer"), ("Can you do 4,000 riyals for the website?", "question")] {
            let mut checks = open_call();
            let (first, _) = slow(&mut checks, "them-1", 1_000, theirs);
            for (n, (id, text)) in talk.iter().enumerate() {
                if let Step::Look(asked) = checks.line(&line(id, 3_000 + n as u64 * 1_000, text)).0 {
                    checks.no_look(&asked);
                }
            }
            assert_eq!(cards(&comes(&mut checks, &first, website(act))), [""; 0], "{theirs} {talk:?}");
        }
    }
}

/// When the answer about their first line comes: at once, after 1.2 seconds, or only behind our own line.
#[derive(Clone, Copy, Debug)]
enum Comes {
    AtOnce,
    Slowly,
    Last,
}

/// They ask for a price, say something else, and our user answers. `yes_to`: what the first look says that our line agrees to. `None`: nobody reads
/// it. The answer: the cards that came.
fn wish_and_answer(comes_when: Comes, between: &str, ours: &str, yes_to: Option<&[&str]>) -> Vec<String> {
    let mut checks = open_call();
    let mut out = Vec::new();
    let first = asked(checks.line(&line("them-1", 1_000, "Can you do 4,000 riyals for the website?")).0);
    if !matches!(comes_when, Comes::AtOnce) {
        out.extend(checks.not_yet(&first));
    }
    if !matches!(comes_when, Comes::Last) {
        out.extend(checks.look(&first, Look::new(website("question"))));
    }
    let (step, more) = checks.line(&line("them-2", 3_000, between));
    out.extend(more);
    if let Step::Look(asked) = step {
        out.extend(checks.look(&asked, Look::new(answer("statement", &[]))));
    }
    let (step, more) = checks.line(&line("me-1", 5_000, ours));
    out.extend(more);
    if let Step::Look(asked) = step {
        out.extend(match yes_to {
            Some(yes_to) => {
                let mut yes = answer("accept", &[]);
                yes["yes_to"] = json!(yes_to);
                checks.look(&asked, Look::new(yes))
            }
            None => checks.no_look(&asked),
        });
    }
    if matches!(comes_when, Comes::Last) {
        out.extend(checks.look(&first, Look::new(website("question"))));
    }
    cards(&sent(out))
}

const ORDERS: [Comes; 3] = [Comes::AtOnce, Comes::Slowly, Comes::Last];

/// "Sorry, I meant the app." · "Okay, 4,000.": our yes is one to the app, whoever has read it and whenever the answers come.
#[test]
fn our_yes_to_another_thing_brings_no_card() {
    let another = [
        "Sorry, I meant the app.",
        "No, I mean for the app.",
        "Sorry, I meant the logo.",
        "That was the app price.",
        "I need it for the app.",
        "معذرة، أقصد التطبيق.",
        "معذرت، میرا مطلب ایپ تھا۔",
        "Main app ki baat kar raha tha.",
    ];
    for theirs in another {
        for order in ORDERS {
            for ours in ["Okay, 4,000.", "Okay."] {
                assert_eq!(wish_and_answer(order, theirs, ours, Some(&["w1"])), [""; 0], "{order:?}: {theirs} {ours}");
            }
        }
    }
    // He names the thing himself.
    for order in ORDERS {
        let ours = "Okay, 4,000 for the website.";
        assert_eq!(wish_and_answer(order, "I need it for the app too.", ours, Some(&["w1"])), ["card card-them-1-1"], "{order:?}");
    }
}

/// They step back, and nobody has read our "okay" as a yes to the price: it is one to the newest thing.
#[test]
fn a_yes_that_nobody_has_read_is_none_behind_a_step_back() {
    for theirs in ["Forget it.", "Sorry, I meant the app.", "No, I mean for the app.", "Alright, then we keep the old price.", "خلاص انسى الموضوع.", "معذرت، میرا مطلب ایپ تھا۔"] {
        for order in ORDERS {
            for (ours, yes_to) in [("Okay.", None), ("Okay.", Some(&[][..])), ("Okay, 4,000.", None), ("Okay, 4,000.", Some(&[][..]))] {
                assert_eq!(wish_and_answer(order, theirs, ours, yes_to), [""; 0], "{order:?}: {theirs} {ours} {yes_to:?}");
            }
        }
    }
}

/// The first look has read our yes, and it has seen their line too. "Forget it then" is a step in the haggling that our user has ended, and a bad
/// line, a number of weeks or "I told him already" say nothing about the price at all.
#[test]
fn a_yes_that_was_read_stands_behind_their_haggling() {
    let haggling = [
        "Behind the building. I told him already.",
        "Forget it then.",
        "No no, my friend, please.",
        "Sorry, the line is bad.",
        "Sorry, my friend, please.",
        "We need the website in 3 weeks.",
        "The website has 5 pages.",
        "انسى الموضوع يا رجل.",
        "خلاص انسى الموضوع.",
        "معذرة، ما سمعتك.",
        "معاف کیجیے، آواز نہیں آ رہی۔",
    ];
    for theirs in haggling {
        for order in ORDERS {
            assert_eq!(wish_and_answer(order, theirs, "Okay, 4,000.", Some(&["w1"])), ["card card-them-1-1"], "{order:?}: {theirs}");
            // Behind a number of theirs a plain "okay" is one to that, and nobody is asked about it.
            let comes_in = !theirs.contains(char::is_numeric);
            assert_eq!(!wish_and_answer(order, theirs, "Okay.", Some(&["w1"])).is_empty(), comes_in, "{order:?}: {theirs} Okay.");
        }
    }
}

/// "The twenty-first, it's a Thursday." · "Thursday suits me": the weekday is the same day, and another weekday is none.
#[test]
fn our_yes_may_name_the_weekday_of_their_day() {
    for (day, comes_in) in [("Thursday", true), ("Friday", false)] {
        let mut file = pack();
        let proof = file["topics"][0]["deal"]["proof"].clone();
        file["topics"].as_array_mut().expect("topics").push(json!({"id": "t-launch", "kind": "date", "names": {"en": "Launch"}, "words": {"en": ["launch"]},
            "deal": {"value": {"kind": "date", "value": {"day": 15, "month": 1, "year": 2027}}, "proof": proof}}));
        let mut checks = Checks::new();
        state(&mut checks, &call(Some("p_test")), 0);
        give_pack(&mut checks, &file);
        let mut wish = answer("question", &[("f1", "t-launch")]);
        wish["facts"][0]["stance"] = json!("wish");
        assert_eq!(cards(&say(&mut checks, &line("them-1", 1_000, "Could the launch be on 21 January 2027? It's a Thursday."), wish)), [""; 0]);
        let ours = line("me-1", 4_000, &format!("My team likes {day}, tell him to get some sleep."));
        let f = ours.facts.iter().position(|fact| fact.kind == "weekday").map(|at| format!("f{}", at + 1)).expect("a weekday");
        let mut yes = answer("accept", &[(&f, "t-launch")]);
        yes["yes_to"] = json!(["w1"]);
        let came = cards(&say(&mut checks, &ours, yes));
        assert_eq!(came.len(), usize::from(comes_in), "{day}: {came:?}");
    }
}

/// "One lakh" is a word to explain, and a price that our user never wanted to take. The app shows the first card and lets the second wait, so the
/// explanation waits for the answer about its own line. Without an answer it comes all the same, and never twice.
#[test]
fn an_explanation_waits_for_the_answer_about_its_line() {
    let mut file = pack();
    file["topics"][0]["deal"]["value"]["value"] = json!(200_000);
    file["private"] = json!({"rules": [{"id": "r_low", "topic": "t-website", "kind": "price", "op": "at_least", "value": {"kind": "amount", "value": 150_000, "unit": "SAR"}, "text": "Never under 150,000"}]});
    let checks_of = |out: &[Value]| -> Vec<u64> { out.iter().filter_map(|one| one["card"]["item"]["check"].as_u64()).collect() };
    let mut wish = website("question");
    wish["facts"][0]["stance"] = json!("wish");
    let ends: [(&str, Option<Value>, &[u64]); 3] = [("answered", Some(wish), &[6, 8]), ("no answer", None, &[8]), ("an answer that does not fit", Some(answer("offer", &[("f9", "t-website")])), &[8])];
    for (name, look, wanted) in ends {
        let mut checks = Checks::new();
        state(&mut checks, &call(Some("p_test")), 0);
        give_pack(&mut checks, &file);
        let (id, out) = slow(&mut checks, "them-1", 1_000, "Could you do the website for one lakh riyals?");
        assert_eq!(checks_of(&out), [0; 0], "{name}");
        let out = match look {
            Some(look) => comes(&mut checks, &id, look),
            None => sent(checks.no_look(&id)),
        };
        assert_eq!(checks_of(&out), wanted, "{name}: {:?}, {} lies", checks.counts().quiet, checks.counts().lies);
        let (id, out) = slow(&mut checks, "them-2", 9_000, "One lakh riyals for the website, think about it.");
        assert_eq!(checks_of(&out), [0; 0], "{name}");
        assert!(!checks_of(&sent(checks.no_look(&id))).contains(&8), "{name}");
    }
}

/// "With 4,000? No." and a moment later "4,000 it is, because it's you": what our user said before the yes is older than the yes, however
/// late the answers come. What anybody says about it behind the yes is newer.
#[test]
fn our_yes_counts_behind_our_own_no() {
    let after = [
        ("", true),
        ("Wonderful, the office will be happy.", true),
        ("No, let's stay with the 5,000 riyals for the website.", false),
    ];
    for (behind, comes_in) in after {
        let mut checks = open_call();
        let mut turn = |id: &str, at: u64, text: &str, look: Value| {
            let (step, mut out) = checks.line(&line(id, at, text));
            if let Step::Look(asked) = step {
                out.extend(checks.not_yet(&asked));
                out.extend(checks.look(&asked, Look::new(look)));
            }
            cards(&sent(out))
        };
        let mut wish = website("question");
        wish["facts"][0]["stance"] = json!("wish");
        assert_eq!(turn("them-1", 1_000, "Could you do the website for 4,000 riyals?", wish), [""; 0]);
        let mut no = website("refuse");
        no["facts"][0]["stance"] = json!("against");
        assert_eq!(turn("me-1", 4_000, "With 4,000? No, my costs are never that low.", no), [""; 0]);
        assert_eq!(turn("them-2", 8_000, "Please, help me a little.", answer("question", &[])), [""; 0]);
        let mut yes = answer("accept", &[("f2", "t-website")]);
        yes["facts"][0]["stance"] = json!("gives");
        yes["yes_to"] = json!(["w1"]);
        if behind.is_empty() || comes_in {
            assert_eq!(turn("me-2", 12_000, "You never stop, do you. 4,000 it is, because it's you.", yes), ["card card-them-1-1"], "{behind}");
            assert_eq!(turn("them-3", 16_000, behind, answer("small_talk", &[])), [""; 0], "{behind}");
            continue;
        }
        // They go back before anybody has read our yes.
        let (ours, _) = slow(&mut checks, "me-2", 12_000, "You never stop, do you. 4,000 it is, because it's you.");
        let (step, _) = checks.line(&line("them-3", 13_500, behind));
        if let Step::Look(asked) = step {
            checks.look(&asked, Look::new(answer("refuse", &[("f1", "t-website")])));
        }
        assert_eq!(cards(&comes(&mut checks, &ours, yes)), [""; 0], "{behind}");
    }
}

/// Our user asks for something else, and they say no to that: it takes no price back. A no to a question about the price does.
#[test]
fn a_no_to_another_question_takes_no_price_back() {
    let talks = [
        ("Anything else?", "No, that is all.", true),
        ("هل في شي ثاني؟", "لا، شكرا.", true),
        ("اور کچھ؟", "نہیں، بس اتنا ہی۔", true),
        ("Let me tell you something else.", "No, wait.", false),
        ("هل عندك أسئلة ثانية؟", "لا.", true),
        ("Are you sure?", "No, I have to think about it.", false),
        ("Really?", "No.", false),
        ("متأكد من هالكلام؟", "لا.", false),
        ("Anything else?", "No, and leave it as we agreed.", false),
        ("So 4,000 riyals for the website?", "No, that is not what I said.", false),
        ("Is that for the website?", "No, for something else.", false),
        ("Let me write that down.", "No, wait.", false),
    ];
    for (ours, theirs, comes_in) in talks {
        for is_read in [true, false] {
            let mut checks = open_call();
            let (first, _) = slow(&mut checks, "them-1", 1_000, NO_NAME);
            for (id, at, text, act) in [("me-1", 3_000, ours, "question"), ("them-2", 4_500, theirs, "refuse")] {
                if let Step::Look(asked) = checks.line(&line(id, at, text)).0 {
                    if is_read { checks.look(&asked, Look::new(answer(act, &[]))) } else { checks.no_look(&asked) };
                }
            }
            assert_eq!(!cards(&comes(&mut checks, &first, website("offer"))).is_empty(), comes_in, "read: {is_read}: {ours} {theirs}");
        }
    }
}

/// They wish without a question mark, and nobody has read that line yet when our user answers. What the number is stands in the question about
/// that answer all the same, and whichever answer comes first, the card comes with the second one.
#[test]
fn our_yes_finds_a_wish_that_nobody_has_read_yet() {
    for ours_first in [true, false] {
        let mut checks = open_call();
        let (first, _) = slow(&mut checks, "them-1", 1_000, "The website, make it 4,000 riyals for me.");
        let second = asked(checks.line(&line("me-1", 3_000, "I can never refuse you anything, you know that.")).0);
        let mut wish = website("offer");
        wish["facts"][0]["stance"] = json!("wish");
        let mut yes = answer("accept", &[]);
        yes["yes_to"] = json!(["w1"]);
        let mut both = [(&first, wish), (&second, yes)];
        if ours_first {
            both.reverse();
        }
        let [(one, its), (other, others)] = both;
        assert_eq!(cards(&sent(checks.look(one, Look::new(its)))), [""; 0], "ours first: {ours_first}");
        assert_eq!(cards(&sent(checks.look(other, Look::new(others)))), ["card card-them-1-1"], "ours first: {ours_first}");
    }
}

/// A card that is open stays open when somebody says something about it, late answer or not.
#[test]
fn an_open_card_stays_when_our_side_answers_before_the_model() {
    let mut checks = open_call();
    let (first, _) = slow(&mut checks, "them-1", 1_000, LESS);
    say(&mut checks, &line("me-1", 3_000, OURS), answer("refuse", &[("f2", "t-website")]));
    assert_eq!(cards(&comes(&mut checks, &first, website("offer"))), [""; 0]);
    checks.tap("card-them-1-1", Tap::Close);
}

#[test]
fn a_line_that_goes_or_changes_takes_its_answer_with_it() {
    let begin = || {
        let mut checks = open_call();
        let (id, _) = slow(&mut checks, "them-1", 1_000, NO_NAME);
        (checks, id)
    };
    let (mut checks, id) = begin();
    checks.line_gone("them-1");
    assert!(checks.question(&id).is_none() && cards(&comes(&mut checks, &id, website("offer"))).is_empty(), "gone");

    let (mut checks, id) = begin();
    let mut other = line("them-1", 1_000, "I can only pay 4,900 riyals for it.");
    other.rev = 2;
    let new = asked(checks.line(&other).0);
    assert!(checks.question(&id).is_none() && cards(&comes(&mut checks, &id, website("offer"))).is_empty(), "other words");
    assert!(checks.question(&new).is_some(), "the new words have a question of their own");

    let (mut checks, id) = begin();
    let mut other = call(Some("p_other"));
    other["wall"] = json!("2026-12-22T11:01:00+03:00");
    state(&mut checks, &other, 4_000);
    assert!(checks.question(&id).is_none() && cards(&comes(&mut checks, &id, website("offer"))).is_empty(), "another file");

    // A number that is in doubt again gives no card, and the answer is there when it is clear.
    let (mut checks, id) = begin();
    let said = line("them-1", 1_000, NO_NAME);
    checks.line(&later(&said, 2, State::Checking));
    assert_eq!(cards(&comes(&mut checks, &id, website("offer"))), [""; 0]);
    assert_eq!(cards(&sent(checks.line(&later(&said, 3, State::Clear)).1)), ["card card-them-1-1"]);
}

/// The lines behind a slow one do not wait for it, and when it is understood they are compared with it, as in the right order.
#[test]
fn a_slow_answer_ends_as_if_it_had_come_in_time() {
    let logo = |act: &str| {
        let mut look = answer(act, &[("f1", "n1")]);
        look["new_topics"] = json!([{"key": "n1", "kind": "price", "names": {"en": "logo"}}]);
        look
    };
    // So far apart that the second price is no slip of the tongue.
    let between = |checks: &mut Checks| {
        for (id, at) in [("me-1", 3_000), ("me-2", 5_000), ("me-3", 7_000)] {
            assert!(sent(checks.line(&line(id, at, "Let me write that down.")).1).is_empty());
        }
    };
    let mut in_time = open_call();
    say(&mut in_time, &line("them-1", 1_000, "The logo is 950 riyals."), logo("statement"));
    between(&mut in_time);
    let right = cards(&say(&mut in_time, &line("them-2", 9_000, "The logo is 800 riyals."), logo("statement")));
    assert_eq!(right, ["card card-them-2-1"]);

    let mut checks = open_call();
    let (first, _) = slow(&mut checks, "them-1", 1_000, "The logo is 950 riyals.");
    between(&mut checks);
    assert_eq!(cards(&say(&mut checks, &line("them-2", 9_000, "The logo is 800 riyals."), logo("statement"))), [""; 0]);
    assert_eq!(cards(&comes(&mut checks, &first, logo("statement"))), right);
}

/// The file comes while a line of before is still being looked at: that question is over, and the new one may be slow too.
#[test]
fn a_file_that_comes_late_asks_anew() {
    let mut checks = Checks::new().with_extra_work();
    state(&mut checks, &call(Some("p_test")), 0);
    let (old, _) = slow(&mut checks, "them-1", 1_000, NO_NAME);
    assert!(checks.file_part().is_none());
    let (looks, _) = talk::late_pack(&mut checks, &pack());
    assert!(checks.question(&old).is_none() && cards(&comes(&mut checks, &old, website("offer"))).is_empty());
    let file = checks.file_part().expect("the file");
    assert_eq!(checks.question(&looks[0]).expect("it waits").file(), file, "word for word what a question begins with");
    let _: Vec<Out> = checks.not_yet(&looks[0]);
    assert_eq!(cards(&comes(&mut checks, &looks[0], website("offer"))), ["card card-them-1-1"]);
}

/// A look at the first line that comes at once, or 1.2 seconds later than its line may wait.
fn first(checks: &mut Checks, text: &str, in_time: bool) -> Option<LookId> {
    if in_time {
        say(checks, &line("them-1", 1_000, text), website("offer"));
        return None;
    }
    Some(slow(checks, "them-1", 1_000, text).0)
}

/// What nobody may see any more: a card that says 4,000.
fn old_price(out: &[Value]) -> bool {
    out.iter().filter_map(|one| one.get("card")).any(|card| card["item"]["line_id"] == "them-1" || card.to_string().contains("4000"))
}

/// Every way in which a price is put right, and what is on the screen at the end: never the 4,000. A rule keeps some of these numbers
/// from having a card of their own, and then there is none.
#[test]
fn an_older_price_goes_whatever_the_newer_number_is() {
    let ways = [("Sorry, 4,500 riyals.", 1), ("Sorry, around 4,500 riyals.", 0), ("Sorry, 4,500 to 4,600 riyals.", 0), ("Sorry, 4,000 to 4,600 riyals.", 0), ("Sorry, not 4,000 riyals.", 0), ("Sorry, 4,500 dollars.", 0)];
    for (newest, cards_of_it) in ways {
        for (text, rule, in_time) in [(NO_NAME, false, false), (NO_NAME, true, false), (NO_NAME, false, true), (NO_NAME, true, true), (LESS, false, false), (LESS, true, false), (LESS, false, true), (LESS, true, true)] {
            let what = format!("{text} {newest} rule: {rule}, in time: {in_time}");
            let begin = || {
                let mut checks = if rule { with_a_rule() } else { open_call() };
                let one = first(&mut checks, text, in_time);
                for id in ["card-them-1-1", "card-them-1-own-1"] {
                    checks.shown(id);
                }
                let two = asked(checks.line(&line("them-2", 3_000, newest)).0);
                let out = sent(checks.not_yet(&two));
                assert!(!old_price(&out), "{what}: {out:?}");
                (checks, one, two)
            };
            let nothing_old = |checks: &mut Checks, out: &[Value]| {
                assert!(!old_price(out), "{what}: {out:?}");
                // Whoever closes all that is open closes no 4,000: a tap on its card finds none.
                let later = sent(checks.line(&line("me-1", 9_000, "Let me write that down.")).1);
                assert!(cards(&later).is_empty(), "{what}: {later:?}");
            };
            // The usual order.
            let (mut checks, one, two) = begin();
            if let Some(one) = &one {
                let out = comes(&mut checks, one, website("offer"));
                assert!(cards(&out).is_empty(), "{what}: {out:?}");
            }
            let out = comes(&mut checks, &two, answer("offer", &[(number_of(newest), "t-website")]));
            assert_eq!(cards(&out).iter().filter(|one| one.starts_with("card")).count(), cards_of_it, "{what}: {out:?}");
            nothing_old(&mut checks, &out);
            // The newer line is understood first.
            let (mut checks, one, two) = begin();
            comes(&mut checks, &two, answer("offer", &[(number_of(newest), "t-website")]));
            if let Some(one) = &one {
                let out = comes(&mut checks, one, website("offer"));
                nothing_old(&mut checks, &out);
            }
            // Nobody ever understands it.
            let (mut checks, one, two) = begin();
            let out = sent(checks.no_look(&two));
            nothing_old(&mut checks, &out);
            if let Some(one) = &one {
                let out = comes(&mut checks, one, website("offer"));
                nothing_old(&mut checks, &out);
            }
        }
    }
}

/// The "not" is a fact of its own.
fn number_of(text: &str) -> &'static str {
    if text.contains("not") { "f2" } else { "f1" }
}

/// They only refuse or ask for the agreed price: what they want is still the 4,000, and the card stays, with our user's own limit on it.
#[test]
fn a_no_to_the_agreed_price_leaves_the_card() {
    for (then, act) in [("5,000 riyals for the website is too much.", "refuse"), ("5,000 riyals for the website?", "question"), ("Can it be 3,500 riyals?", "question")] {
        for rule in [false, true] {
            let mut checks = if rule { with_a_rule() } else { open_call() };
            say(&mut checks, &line("them-1", 1_000, LESS), website("offer"));
            checks.shown("card-them-1-1");
            let (second, out) = slow(&mut checks, "them-2", 3_000, then);
            assert_eq!(cards(&out), [""; 0], "{then} rule: {rule}");
            let out = comes(&mut checks, &second, website(act));
            if rule && then.contains("3,500") {
                // Less than our user's limit, also when it is only asked for: that card is about the newest number.
                let card = &out.iter().find_map(|one| one.get("card")).expect("the card of the limit")["item"];
                assert_eq!((cards(&out).len(), &card["check"], &card["vars"]["now"]["value"]), (1, &json!(6), &json!(3_500)));
            } else {
                assert_eq!(cards(&out), [""; 0], "{then} rule: {rule}");
            }
        }
    }
}

/// The very same number again is no newer one. Nobody reads the second line, and the card comes.
#[test]
fn the_same_price_again_holds_nothing_up() {
    let mut checks = open_call();
    let (one, _) = slow(&mut checks, "them-1", 1_000, NO_NAME);
    let (two, _) = slow(&mut checks, "them-2", 3_000, "4,000 riyals.");
    assert_eq!(cards(&comes(&mut checks, &one, website("offer"))), ["card card-them-1-1"]);
    assert_eq!(cards(&sent(checks.no_look(&two))), [""; 0]);
}

/// A card that is open goes for a number that nobody has read, and is there again when that number was about something else.
#[test]
fn an_open_card_comes_back_when_the_number_was_something_else() {
    let mut checks = open_call();
    say(&mut checks, &line("them-1", 1_000, LESS), website("offer"));
    checks.shown("card-them-1-1");
    let two = asked(checks.line(&line("them-2", 3_000, "My brother pays 4,500 riyals.")).0);
    assert_eq!(cards(&sent(checks.not_yet(&two))), ["gone card-them-1-1"]);
    let mut other = website("statement");
    (other["use"], other["facts"][0]["use"]) = (json!("other_person"), json!("other_person"));
    assert_eq!(cards(&comes(&mut checks, &two, other)), ["card card-them-1-1"]);
}

/// Our user has said the agreed price in between, and then their correction is understood: the old price is gone all the same.
#[test]
fn a_correction_that_is_late_takes_the_old_card_with_it() {
    for ours in ["The website is 5,000 riyals.", "We agreed 5,000 riyals."] {
        let mut checks = open_call();
        say(&mut checks, &line("them-1", 1_000, LESS), website("offer"));
        checks.shown("card-them-1-1");
        let (two, out) = slow(&mut checks, "them-2", 3_000, "Sorry, 4,500 riyals.");
        assert_eq!(cards(&out), ["gone card-them-1-1"], "{ours}");
        say(&mut checks, &line("me-1", 5_000, ours), website("statement"));
        assert!(!old_price(&comes(&mut checks, &two, website("offer"))), "{ours}");
    }
}

/// The agreed price again, and nobody has read it: no card about our user's limit comes with the old price.
#[test]
fn the_agreed_price_again_brings_no_card_of_the_limit() {
    for then in ["Sorry, 5,000 riyals.", "Yes, you are right, five thousand.", "Yes. Five thousand for the website.", "Sorry, 5,000."] {
        for in_time in [false, true] {
            let mut checks = with_a_rule();
            first(&mut checks, LESS, in_time);
            checks.shown("card-them-1-1");
            let (two, out) = slow(&mut checks, "them-2", 3_000, then);
            assert_eq!(cards(&out), ["gone card-them-1-1"], "{then} in time: {in_time}");
            assert_eq!(cards(&sent(checks.no_look(&two))), [""; 0], "{then} in time: {in_time}");
        }
    }
}

/// The number stands beside the name of another thing, so the open card stays. The late answer knows better: it is about this price.
#[test]
fn an_open_card_goes_when_the_late_answer_gives_it_the_number() {
    for (then, number) in [("With the mobile app it is around 4,500 riyals.", "f1"), ("With the mobile app it is 4,000 to 4,600 riyals.", "f1")] {
        let mut checks = open_call();
        say(&mut checks, &line("them-1", 1_000, LESS), website("offer"));
        checks.shown("card-them-1-1");
        let (two, out) = slow(&mut checks, "them-2", 3_000, then);
        assert_eq!(cards(&out), [""; 0], "{then}");
        assert_eq!(cards(&comes(&mut checks, &two, answer("offer", &[(number, "t-website")]))), ["gone card-them-1-1"], "{then}");
    }
}

/// "Twelve people" is no newer price of 4,000: a number so far away takes nothing off the screen, also when nobody ever reads it.
#[test]
fn a_number_far_away_leaves_the_card() {
    for then in ["We are 12 people here.", "It has 40 pages and 6 pictures."] {
        let mut checks = open_call();
        say(&mut checks, &line("them-1", 1_000, LESS), website("offer"));
        checks.shown("card-them-1-1");
        let (step, out) = checks.line(&line("them-2", 3_000, then));
        assert_eq!(cards(&sent(out)), [""; 0], "{then}");
        if let Step::Look(id) = step {
            assert_eq!(cards(&sent(checks.not_yet(&id))), [""; 0], "{then}");
            assert_eq!(cards(&sent(checks.no_look(&id))), [""; 0], "{then}");
        }
    }
}

/// The card about 4,000 is on the screen.
fn on_the_screen(rule: bool) -> Checks {
    let mut checks = if rule { with_a_rule() } else { open_call() };
    say(&mut checks, &line("them-1", 1_000, LESS), website("offer"));
    checks.shown("card-them-1-1");
    checks
}

/// A difference, the price of a page and a number nobody is sure of are no newer price: 4,000 is still what they want. The card stays
/// when that is understood in time, and when it is understood late it is there again, the same one.
#[test]
fn only_a_price_of_the_same_kind_takes_the_card_away() {
    for (then, is) in [("That is 1,000 riyals less than before.", "change"), ("That is 400 riyals for each page.", "unit"), ("And 1,500 riyals.", "other"), ("The tax is 600 riyals.", "tax"), ("Half of it is 2,000 riyals.", "part")] {
        for rule in [false, true] {
            let read = || {
                let mut read = website("statement");
                read["facts"][0]["is"] = json!(is);
                read
            };
            let mut checks = on_the_screen(rule);
            assert_eq!(cards(&say(&mut checks, &line("them-2", 3_000, then), read())), [""; 0], "in time: {then} rule: {rule}");
            let mut checks = on_the_screen(rule);
            let (two, went) = slow(&mut checks, "them-2", 3_000, then);
            let came = cards(&comes(&mut checks, &two, read()));
            assert!(if went.is_empty() { came.is_empty() } else { cards(&went) == ["gone card-them-1-1"] && came == ["card card-them-1-1"] }, "{then} rule: {rule}: {went:?} {came:?}");
        }
    }
}

/// The first look at this line: its price is one for the website.
fn about_its_price(text: &str, act: &str) -> Value {
    let price = line("them-2", 0, text).facts.iter().position(|fact| fact.kind == "amount").expect("a price");
    answer(act, &[(&format!("f{}", price + 1), "t-website")])
}

/// They name our number, or any other, only to refuse it. Whatever the answer calls it, and also when there is none, what they want is
/// still the 4,000.
#[test]
fn a_number_they_refuse_is_no_newer_price() {
    let refusals = ["4,500 riyals is too much for me.", "No, 4,500 riyals is too much.", "4,500 riyals for the website is too expensive.", "4,500 ریال بہت زیادہ ہے۔", "4,500 ريال غالي علي."];
    for ours in ["We can do 4,500 riyals for the website.", "What about 4,500 riyals for the website?"] {
        for then in refusals {
            for (act, usage) in [("refuse", "now"), ("refuse", "not_this"), ("statement", "now")] {
                let what = format!("{ours} {then} {act} {usage}");
                let read = || {
                    let mut read = about_its_price(then, act);
                    read["facts"][0]["use"] = json!(usage);
                    read
                };
                let begin = || {
                    let mut checks = on_the_screen(false);
                    say(&mut checks, &line("me-1", 2_500, ours), website(if ours.ends_with('?') { "question" } else { "offer" }));
                    checks
                };
                assert_eq!(cards(&say(&mut begin(), &line("them-2", 4_000, then), read())), [""; 0], "in time: {what}");
                let mut checks = begin();
                let (two, out) = slow(&mut checks, "them-2", 4_000, then);
                assert_eq!(cards(&out), [""; 0], "nobody has read it: {what}");
                assert_eq!(cards(&comes(&mut checks, &two, read())), [""; 0], "late: {what}");
            }
        }
    }
    // The same number for another thing is not ours: it is their price for that.
    let mut checks = open_call();
    say(&mut checks, &line("me-1", 1_000, "The mobile app is 4,500 riyals."), answer("offer", &[("f1", "t-app")]));
    let then = "No, the website is 4,500 riyals.";
    assert_eq!(cards(&say(&mut checks, &line("them-2", 4_000, then), about_its_price(then, "refuse"))), ["card card-them-2-1"]);
    // Our own number, with a plain no. Another number behind a no is what they want now.
    for (then, is_new) in [("No, 4,500 riyals.", false), ("No, 3,500 riyals.", true)] {
        let mut checks = on_the_screen(false);
        say(&mut checks, &line("me-1", 2_500, "We can do 4,500 riyals for the website."), website("offer"));
        let out = say(&mut checks, &line("them-2", 4_000, then), about_its_price(then, "refuse"));
        assert_eq!(!cards(&out).is_empty(), is_new, "{then} {out:?}");
    }
}

/// A number that nobody of us said, refused without a "too much". And one they refuse beside the one they want.
#[test]
fn a_clear_no_to_any_number_leaves_the_card() {
    for then in ["4,500 riyals for the website is impossible.", "We can't pay you 4,500 riyals.", "Forget the 4,500 riyals.", "No forget the 4,500 riyals.", "4,500 ريال مستحيل.", "4,500 ریال ناممکن ہے۔", "4,500 riyals is a mistake."]
        .into_iter()
        // "You forget it" is what they tell us to do.
        .chain(["You just forget the 4,500 riyals.", "آپ بھول جائیں 4,500 ریال۔", "aap bhool jaein 4,500 riyal.", "تم بھول جاؤ 4,500 ریال۔", "انت انسى 4,500 ريال."])
    {
        for act in ["refuse", "statement"] {
            let mut checks = on_the_screen(false);
            assert_eq!(cards(&say(&mut checks, &line("them-2", 3_000, then), about_its_price(then, act))), [""; 0], "{then} {act}");
        }
    }
    for then in ["4,500 riyals is too much but 4,200 riyals is fine.", "4,500 riyals is a lot, I'll pay 4,200 riyals."] {
        let mut checks = on_the_screen(false);
        let mut both = answer("statement", &[("f1", "t-website"), ("f2", "t-website")]);
        let prices: Vec<usize> = line("them-2", 0, then).facts.iter().enumerate().filter(|(_, fact)| fact.kind == "amount").map(|(at, _)| at + 1).collect();
        for (n, at) in prices.iter().enumerate() {
            both["facts"][n]["f"] = json!(format!("f{at}"));
        }
        let out = say(&mut checks, &line("them-2", 3_000, then), both);
        let card = out.iter().rev().find_map(|one| one.get("card")).unwrap_or_else(|| panic!("no card: {then} {out:?}"));
        assert_eq!(card["item"]["vars"]["now"]["value"], json!(4_200), "{then}");
    }
}

/// Nobody has read these yet, and perhaps nobody will: without a coin or a word for a price they are no price.
#[test]
fn a_number_without_a_coin_leaves_the_card() {
    for then in ["We have 3,000 customers now.", "We started in 2024.", "My extension is 4512.", "It has 3,500 visitors a day.", "We meet on 14 January.", "The price list of 2024 is old.", "For the price list 4500 call 055 123 4567."] {
        for rule in [false, true] {
            let mut checks = on_the_screen(rule);
            let (step, out) = checks.line(&line("them-2", 3_000, then));
            assert_eq!(cards(&sent(out)), [""; 0], "{then}");
            if let Step::Look(id) = step {
                assert_eq!(cards(&sent(checks.not_yet(&id))), [""; 0], "{then}");
                assert_eq!(cards(&sent(checks.no_look(&id))), [""; 0], "{then}");
            }
        }
    }
    let mut checks = on_the_screen(false);
    assert_eq!(cards(&slow(&mut checks, "them-2", 3_000, "The price is now 4,500.").1), ["gone card-them-1-1"]);
}

/// It goes for a number with a coin and is there again as the same card, with the same words on it: whoever has it on the screen or a
/// sentence for it needs nothing new. The same with our user's limit on it.
#[test]
fn a_card_that_stands_again_is_the_same_one() {
    for rule in [false, true] {
        let mut checks = if rule { with_a_rule() } else { open_call() };
        let card = |out: Vec<Value>| out.into_iter().find(|one| one.get("card").is_some()).expect("a card");
        let first = card(say(&mut checks, &line("them-1", 1_000, LESS), website("offer")));
        checks.shown("card-them-1-1");
        for n in 2..5 {
            let id = format!("them-{n}");
            let (look, out) = slow(&mut checks, &id, n * 3_000, "The logo is 2,000 riyals as agreed.");
            assert_eq!(cards(&out), ["gone card-them-1-1"], "{n} rule: {rule}");
            let mut other = website("statement");
            other["facts"][0]["topic"] = json!("none");
            assert_eq!(card(comes(&mut checks, &look, other)), first, "{n} rule: {rule}");
            checks.shown("card-them-1-1");
        }
        // The next price comes on this card too, also after it had to go.
        let (look, _) = slow(&mut checks, "them-6", 20_000, "Okay, 4,400 riyals for the website.");
        let out = comes(&mut checks, &look, website("offer"));
        assert!(cards(&out).iter().all(|one| one.ends_with("card-them-1-1")), "rule: {rule}: {out:?}");
    }
}

/// While it is away our user taps it, or they say the agreed price again: then it does not come back.
#[test]
fn a_card_that_is_away_stays_away_when_it_is_over() {
    let mut checks = on_the_screen(false);
    let (two, out) = slow(&mut checks, "them-2", 3_000, "The logo is 2,000 riyals.");
    assert_eq!(cards(&out), ["gone card-them-1-1"]);
    let _: Vec<Out> = checks.tap("card-them-1-1", Tap::Close);
    let mut other = website("statement");
    other["facts"][0]["topic"] = json!("none");
    assert_eq!(cards(&comes(&mut checks, &two, other)), [""; 0]);
    let mut checks = on_the_screen(false);
    let (two, out) = slow(&mut checks, "them-2", 3_000, "Sorry, 5,000 riyals.");
    assert_eq!(cards(&out), ["gone card-them-1-1"]);
    assert_eq!(cards(&comes(&mut checks, &two, website("offer"))), [""; 0]);
}

/// Nobody is sure what the later number was: a card that nobody has seen yet does not come with the older one.
#[test]
fn a_number_nobody_is_sure_of_keeps_a_new_card_back() {
    let mut checks = open_call();
    let (one, _) = slow(&mut checks, "them-1", 1_000, NO_NAME);
    let (two, _) = slow(&mut checks, "them-2", 3_000, "Sorry, 4,500 riyals.");
    assert_eq!(cards(&comes(&mut checks, &one, website("offer"))), [""; 0]);
    let mut other = website("offer");
    other["facts"][0]["is"] = json!("other");
    assert_eq!(cards(&comes(&mut checks, &two, other)), [""; 0]);
}

/// "1,000 less than before" is no price for anybody who can read, so nobody has to read it first.
#[test]
fn a_difference_leaves_the_card_also_when_nobody_reads_it() {
    let mut checks = on_the_screen(false);
    let (two, out) = slow(&mut checks, "them-2", 3_000, "That is 1,000 riyals less than before.");
    assert_eq!(cards(&out), [""; 0]);
    assert_eq!(cards(&sent(checks.no_look(&two))), [""; 0]);
}

/// "Too much" belongs to the number beside it.
#[test]
fn only_the_number_beside_too_much_is_refused() {
    let mut checks = on_the_screen(false);
    let mut both = answer("statement", &[("f1", "t-website"), ("f2", "t-website")]);
    both["facts"][1]["use"] = json!("not_this");
    let out = say(&mut checks, &line("them-2", 3_000, "I pay 4,200 riyals because 5,500 riyals is too much."), both);
    let card = &out.iter().find_map(|one| one.get("card")).expect("the newer price")["item"];
    assert_eq!((&card["id"], &card["vars"]["now"]["value"]), (&json!("card-them-1-1"), &json!(4_200)));
}

/// While the card is away the second ear hears its line anew: 3,000 was never said. What is farther from the deal than 4,000 is news.
#[test]
fn a_price_that_was_never_said_counts_for_nothing() {
    let mut checks = open_call();
    say(&mut checks, &line("them-1", 1_000, "The website is 3,000 riyals."), website("offer"));
    checks.shown("card-them-1-1");
    let (two, out) = slow(&mut checks, "them-2", 3_000, "The logo is 2,000 riyals.");
    assert_eq!(cards(&out), ["gone card-them-1-1"]);
    let mut anew = line("them-1", 1_000, LESS);
    anew.rev = 2;
    let one = asked(checks.line(&anew).0);
    comes(&mut checks, &one, website("offer"));
    let mut other = website("statement");
    other["facts"][0]["topic"] = json!("none");
    let out = comes(&mut checks, &two, other);
    let id = out.iter().find_map(|one| one["card"]["item"]["id"].as_str()).expect("a card").to_owned();
    checks.shown(&id);
    let _: Vec<Out> = checks.tap(&id, Tap::Close);
    assert_eq!(cards(&say(&mut checks, &line("them-3", 9_000, "The website is 3,500 riyals."), website("offer"))).len(), 1);
}

/// A whole short call: the wrong price has its card, our user's line leaves it, their yes to the agreed price answers it, and what they
/// speak about next brings nothing back. Whether the answers come in time, late or never.
#[test]
fn a_wrong_price_and_a_yes_to_the_right_one() {
    let mut accept = website("accept");
    accept["facts"][0]["use"] = json!("now");
    let talk = [
        ("them-1", "So the website is four thousand riyals, right?", website("question")),
        ("me-1", "We agreed on five thousand riyals for the website.", website("statement")),
        ("them-2", "You are right, the website is five thousand riyals.", accept),
        ("me-2", "And the mobile app is two thousand riyals.", answer("offer", &[("f1", "t-app")])),
        ("them-3", "That is fine for us.", website("accept")),
    ];
    for rule in [false, true] {
        for (is_slow, is_read) in [(false, true), (true, true), (true, false)] {
            let mut checks = if rule { with_a_rule() } else { open_call() };
            let mut came = Vec::new();
            for (n, (id, text, look)) in talk.iter().enumerate() {
                let (step, out) = checks.line(&line(id, 1_000 + 3_000 * n as u64, text));
                let mut out = sent(out);
                if let Step::Look(id) = step {
                    if is_slow {
                        out.extend(sent(checks.not_yet(&id)));
                    }
                    out.extend(if is_read { comes(&mut checks, &id, look.clone()) } else { sent(checks.no_look(&id)) });
                }
                came.extend(cards(&out).into_iter().map(|card| format!("{id}: {card}")));
                checks.shown("card-them-1-1");
            }
            // The limit comes on the card that is open, with the answer that is late.
            came.dedup();
            assert_eq!(came, ["them-1: card card-them-1-1", "them-2: gone card-them-1-1"], "rule: {rule}, slow: {is_slow}, read: {is_read}");
        }
    }
}

/// The "too much" is about something else, or it is no complaint at all: 4,500 is what they want. And where it may be a yes or a no, the
/// older price goes and nothing says "now 4,500". Never read, in time or late: the 4,000 does not stay.
#[test]
fn a_price_beside_a_complaint_never_leaves_the_older_one() {
    let theirs = [
        ("The website is 4,500 riyals but the hosting is too expensive.", "statement"),
        ("4,500 riyals is not too much for me.", "statement"),
        ("The website is 4,500 riyals because my budget is too low.", "statement"),
        ("4,500 ريال مو كثير علي.", "statement"),
        ("ویب سائٹ 4,500 ریال ہے لیکن ہوسٹنگ بہت مہنگی ہے۔", "statement"),
        ("الموقع بـ 4,500 ريال بس الاستضافة غالية.", "statement"),
        ("The website is 4,500 riyals the mobile app is too expensive.", "statement"),
        ("No, the website is 4,500 riyals because the work is too much.", "refuse"),
        // "Not more", "you are wrong": the no is not about the number.
        ("لا، الموقع 4,500 ريال ما أقدر أدفع أكثر.", "refuse"),
        ("No that is wrong the website is 4,500 riyals.", "refuse"),
        ("No way it is 4,500 riyals for the website.", "refuse"),
        ("Forget it 4,500 riyals is my price.", "refuse"),
        // "You can't" is what they hear from us, and "don't forget" is no "forget".
        ("You can't accept 4,500 riyals for the website.", "statement"),
        ("Don't forget the 4,500 riyals for the website.", "statement"),
        ("لا تنسى 4,500 ريال للموقع.", "statement"),
        ("I won't forget the 4,500 riyals.", "statement"),
        // Anas is a name.
        ("أنس 4,500 ريال للموقع.", "statement"),
        ("يا أنس، 4,500 ريال للموقع.", "refuse"),
        ("ویب سائٹ کے 4,500 ریال مت بھولیں۔", "statement"),
        ("No you can't do 4,500 riyals.", "refuse"),
        ("No, 4,500 riyals insane work costs that.", "refuse"),
    ];
    let in_doubt = [
        // "I can't" and "nobody" keep the card of this line quiet, as before.
        ("No, the website is 4,500 riyals I can't pay more.", "refuse"),
        ("No, 4,500 riyals nobody pays more.", "refuse"),
        // A lot, and perhaps they pay it.
        ("4,500 riyals is a lot but I will pay it.", "statement"),
        ("4,500 riyals is a lot, but I will pay it.", "statement"),
        ("4,500 riyals is expensive but we can do it.", "statement"),
        ("4,500 riyals is a lot but let's go with it.", "statement"),
        ("4,500 ريال غالي بس بدفع.", "statement"),
        ("4,500 ریال بہت زیادہ ہے لیکن دے دوں گا۔", "statement"),
        ("4,500 riyals is a lot but I will pay it in 2 parts.", "statement"),
        ("4,500 riyals is a lot, but fine, 30 days.", "statement"),
        ("4,500 riyals is a lot, I can do it.", "statement"),
        ("4,500 riyals is a lot. I can do it.", "statement"),
        ("I will pay 4,500 riyals it is a lot of money.", "statement"),
        // And perhaps not.
        ("4,500 riyals is too much but I like your work.", "statement"),
        ("That much we can't pay, 4,500 riyals.", "refuse"),
        ("We can't pay, 4,500 riyals.", "refuse"),
        // Who names the thing or says "now" in front of it states a price.
        ("So now it's 4,500 riyals that's a lot of money.", "statement"),
        ("The website is 4,500 riyals that is a lot of money for me.", "statement"),
        ("الحين الموقع بـ 4,500 ريال غالي والله.", "statement"),
        ("ویب سائٹ 4,500 ریال کی ہے مہنگی ہے۔", "statement"),
        // Is it too much? No.
        ("4,500 riyals is a lot? No.", "statement"),
        ("4,500 ریال بہت زیادہ نہیں ہے۔", "statement"),
        ("4,500 ریال زیادہ نہیں ہے۔", "statement"),
        ("4,500 riyals is a lot? Not for me.", "statement"),
        ("My boss can't pay 4,500 riyals.", "statement"),
        ("If you can't do 4,500 riyals we go to somebody else.", "refuse"),
    ];
    for (rows, is_theirs) in [(&theirs[..], true), (&in_doubt[..], false)] {
        for (then, act) in rows {
            for way in ["in time", "late", "never"] {
                let mut checks = on_the_screen(false);
                let out = if way == "in time" {
                    say(&mut checks, &line("them-2", 3_000, then), about_its_price(then, act))
                } else {
                    let (two, mut out) = slow(&mut checks, "them-2", 3_000, then);
                    out.extend(if way == "late" { comes(&mut checks, &two, about_its_price(then, act)) } else { sent(checks.no_look(&two)) });
                    out
                };
                let last = out.iter().rev().find_map(|one| one.get("card")).map(|card| &card["item"]["vars"]["now"]["value"]);
                if is_theirs && way != "never" {
                    assert_eq!(last, Some(&json!(4_500)), "{then} {way}: {out:?}");
                } else {
                    assert!(cards(&out).contains(&"gone card-them-1-1".to_owned()), "{then} {way}: {out:?}");
                    assert!(last.is_none_or(|now| is_theirs && *now == json!(4_500)), "{then} {way}: {out:?}");
                }
            }
        }
    }
    // Our user's limit says nothing about it either.
    let mut checks = with_a_rule();
    assert_eq!(cards(&say(&mut checks, &line("them-1", 1_000, "4,000 riyals is a lot but I like your work."), website("statement"))), [""; 0]);
    // A lot, and yes all the same: the agreed price is said again.
    for then in ["5,000 riyals is a lot but okay.", "5,000 riyals is a lot but I will pay it."] {
        let mut checks = on_the_screen(false);
        assert_eq!(cards(&say(&mut checks, &line("them-2", 3_000, then), website("statement"))), ["gone card-them-1-1"], "{then}");
    }
    // The first price is refused, the second one is theirs.
    let mut checks = on_the_screen(false);
    let out = say(&mut checks, &line("them-2", 3_000, "5,000 riyals is too much so the website is 4,500 riyals."), answer("refuse", &[("f1", "t-website"), ("f2", "t-website")]));
    assert!(out.iter().filter_map(|one| one.get("card")).any(|card| card["item"]["vars"]["now"]["value"] == json!(4_500)), "{out:?}");
}

/// Only what our side really offers for the same thing is ours: no number we deny, ask about or count with, and none we have left.
#[test]
fn a_no_with_a_number_we_do_not_offer_is_their_price() {
    let rows: [(&str, Value); 3] = [
        ("The website is 5,000 riyals, not 4,000 riyals.", {
            let mut ours = answer("statement", &[("f1", "t-website"), ("f3", "t-website")]);
            ours["facts"][1]["use"] = json!("not_this");
            ours
        }),
        ("We have 4,000 customers.", answer("statement", &[("f1", "none")])),
        ("The mobile app is 4,000 riyals.", answer("offer", &[("f1", "t-app")])),
    ];
    let then = "No, the website is 4,000 riyals.";
    for (ours, look) in rows {
        let mut checks = open_call();
        if let Step::Look(id) = checks.line(&line("me-1", 1_000, ours)).0 {
            comes(&mut checks, &id, look);
        }
        let out = say(&mut checks, &line("them-2", 4_000, then), about_its_price(then, "refuse"));
        assert_eq!(cards(&out), ["card card-them-2-1"], "{ours}");
    }
    // Nobody has read our line, and what it denies or asks is still no offer: the card with 4,500 is old now.
    for ours in ["The website is 5,000 riyals, not 4,000 riyals.", "Is the website 4,000 riyals?"] {
        let mut checks = open_call();
        say(&mut checks, &line("them-1", 1_000, "The website is 4,500 riyals."), website("offer"));
        checks.shown("card-them-1-1");
        slow(&mut checks, "me-1", 3_000, ours);
        let out = say(&mut checks, &line("them-2", 6_000, then), about_its_price(then, "refuse"));
        assert_eq!(cards(&out).first().map(String::as_str), Some("gone card-them-1-1"), "{ours}");
    }
    // We only asked about 3,500: with their no it is what they want.
    let mut checks = on_the_screen(false);
    say(&mut checks, &line("me-1", 3_000, "Is it 3,500 riyals for the website now?"), website("question"));
    let less = "No no, the website is 3,500 riyals.";
    let out = say(&mut checks, &line("them-2", 6_000, less), about_its_price(less, "refuse"));
    let last = out.iter().rev().find_map(|one| one.get("card")).map(|card| &card["item"]["vars"]["now"]["value"]);
    assert_eq!(last, Some(&json!(3_500)), "{out:?}");
    // We said 4,000 first and then the right price: with their no they want the old one.
    let mut checks = open_call();
    say(&mut checks, &line("them-1", 500, "The website is 4,500 riyals."), website("offer"));
    checks.shown("card-them-1-1");
    say(&mut checks, &line("me-1", 1_000, "The website is 4,000 riyals."), website("offer"));
    say(&mut checks, &line("me-2", 3_000, "Sorry, the website is 5,000 riyals."), website("offer"));
    let out = say(&mut checks, &line("them-2", 6_000, then), about_its_price(then, "refuse"));
    assert_eq!(cards(&out).first().map(String::as_str), Some("gone card-them-1-1"));
}

/// "5,000 riyals is too much for our budget" may be a no to the agreed price. It answers no card, so the same wrong price has one again,
/// and nothing of it is said: not for the agreement, and not as what they said before.
#[test]
fn a_number_in_doubt_answers_nothing_and_says_nothing() {
    for then in ["5,000 riyals is too much for our budget.", "I think 5,000 riyals is too much.", "5,000 riyals is too much, please be fair.", "خمسة آلاف ريال كثير على ميزانيتنا."] {
        for in_time in [true, false] {
            let mut checks = on_the_screen(false);
            let out = if in_time {
                say(&mut checks, &line("them-2", 3_000, then), about_its_price(then, "statement"))
            } else {
                let (two, mut out) = slow(&mut checks, "them-2", 3_000, then);
                out.extend(comes(&mut checks, &two, about_its_price(then, "statement")));
                out
            };
            let why: Vec<&Value> = out.iter().filter_map(|one| one.get("gone")).map(|gone| &gone["reason"]).collect();
            assert!(why.iter().all(|why| **why == json!("fact_changed")), "{then} {in_time}: {why:?}");
            assert!(out.iter().all(|one| one.get("said").is_none()), "{then} {in_time}: {out:?}");
            let again = say(&mut checks, &line("them-3", 9_000, "The website is 4,000 riyals."), website("statement"));
            assert!(!why.is_empty() || cards(&again).is_empty(), "it stands there already: {again:?}");
            assert!(why.is_empty() || cards(&again) == ["card card-them-1-1"], "{then} {in_time}: {again:?}");
        }
    }
    // What they do not take is not what they said before.
    let too_much = "1,200 riyals for the app is too much but I like your work.";
    for (act, then, comes_a_card) in [("statement", too_much, false), ("refuse", too_much, false), ("offer", "1,200 riyals for the app.", true)] {
        let mut checks = open_call();
        let app = |act: &str| answer(act, &[("f1", "t-app")]);
        let mut out = say(&mut checks, &line("them-1", 1_000, then), app(act));
        for n in 1..4 {
            out.extend(sent(checks.line(&line(&format!("me-{n}"), 1_000 + 2_000 * n, "Let me think about that.")).1));
        }
        out.extend(say(&mut checks, &line("them-2", 12_000, "The app is 800 riyals."), app("offer")));
        assert_eq!(!cards(&out).is_empty(), comes_a_card, "{act}: {out:?}");
        assert_eq!(out.iter().filter_map(|one| one.get("said")).any(|said| said["value"]["value"] == json!(1_200)), comes_a_card, "{act}: {out:?}");
    }
}

/// They take back the very price that stands on the card. It goes, whatever the first look calls the line, and also when nobody reads it.
#[test]
fn a_price_they_take_back_leaves_the_screen() {
    for then in ["Forget the 4,000 riyals.", "4,000 riyals is wrong, my mistake.", "انسى 4,000 ريال.", "4,000 ریال غلط ہے۔", "4,000 riyals is too much for me.", "4,000 riyals was wrong.", "4,000 riyals is a mistake.", "I said 4,000 riyals by mistake.", "Please forget the 4,000 riyals.", "Okay forget the 4,000 riyals.", "Sorry 4,000 riyals is wrong.", "You just forget the 4,000 riyals."] {
        let mut unread = on_the_screen(false);
        let (two, mut out) = slow(&mut unread, "them-2", 3_000, then);
        out.extend(sent(unread.no_look(&two)));
        assert_eq!(cards(&out), ["gone card-them-1-1"], "{then} never read");
        for (act, usage) in [("statement", "not_this"), ("refuse", "not_this"), ("statement", "now"), ("refuse", "now")] {
            for in_time in [true, false] {
                let mut read = about_its_price(then, act);
                read["facts"][0]["use"] = json!(usage);
                let mut checks = on_the_screen(false);
                let out = if in_time {
                    say(&mut checks, &line("them-2", 3_000, then), read)
                } else {
                    let (two, mut out) = slow(&mut checks, "them-2", 3_000, then);
                    out.extend(comes(&mut checks, &two, read));
                    out
                };
                assert_eq!(cards(&out), ["gone card-them-1-1"], "{then} {act} {usage} in time: {in_time}");
            }
        }
    }
    // A complaint about it takes nothing back, a "not" in front of it does.
    for (then, goes) in [("4,000 riyals is a lot but I will pay it.", false), ("The website is not 4,000 riyals that is a lot but okay.", true)] {
        for way in ["in time", "never"] {
            let mut checks = on_the_screen(false);
            let out = if way == "in time" {
                say(&mut checks, &line("them-2", 3_000, then), about_its_price(then, "statement"))
            } else {
                let (two, mut out) = slow(&mut checks, "them-2", 3_000, then);
                out.extend(sent(checks.no_look(&two)));
                out
            };
            assert_eq!(cards(&out), if goes { vec!["gone card-them-1-1"] } else { vec![] }, "{then} {way}");
        }
    }
    // Nobody takes it back here.
    for then in ["I won't forget the 4,000 riyals.", "Let's not forget the 4,000 riyals.", "Don't you forget the 4,000 riyals.", "ما راح أنسى 4,000 ريال.", "You just can't do 4,000 riyals.", "أنس 4,000 ريال للموقع."] {
        for act in ["statement", "refuse"] {
            let mut checks = on_the_screen(false);
            let (two, out) = slow(&mut checks, "them-2", 3_000, then);
            assert_eq!(cards(&out), [""; 0], "{then}");
            assert_eq!(cards(&comes(&mut checks, &two, about_its_price(then, act))), [""; 0], "{then} {act}");
        }
    }
    let name = "يا أنس 4,000 ريال للموقع.";
    assert_eq!(cards(&say(&mut open_call(), &line("them-1", 1_000, name), about_its_price(name, "statement"))), ["card card-them-1-1"]);
    // They say no to our no: they insist on it.
    for (ours, then) in [("I can't do 4,000 riyals.", "No, 4,000 riyals."), ("You want 4,000 riyals now.", "No, 4,000 riyals."), ("ما أقدر على 4,000 ريال.", "لا، 4,000 ريال."), ("میں 4,000 ریال نہیں کر سکتا۔", "نہیں، 4,000 ریال۔")] {
        let mut checks = on_the_screen(false);
        say(&mut checks, &line("me-1", 2_000, ours), about_its_price(ours, "refuse"));
        assert_eq!(cards(&say(&mut checks, &line("them-2", 3_000, then), about_its_price(then, "refuse"))), [""; 0], "{ours} {then}");
    }
    // The first look is sure that they do not take 4,500: the 4,000 stays, with whatever words.
    let mut read = website("statement");
    read["facts"][0]["use"] = json!("not_this");
    assert_eq!(cards(&say(&mut on_the_screen(false), &line("them-2", 3_000, "4,500 riyals is too much but I like your work."), read)), [""; 0]);
}

/// The price is said, and the question behind the comma is about something else. The older price goes, whatever the first look calls the
/// line, and a card that comes for it says the newer one.
#[test]
fn a_price_with_another_question_behind_it_takes_the_older_one_away() {
    let lines = [
        "4,500 riyals is a lot but I will pay it, when can you start?",
        "4,500 ريال غالي بس بدفع، متى تبدأ؟",
        "4,500 ریال بہت زیادہ ہے لیکن دے دوں گا، آپ کب شروع کریں گے؟",
        "Okay, 4,500 riyals, when can you start?",
        "4,500 riyals, can you do that?",
        "Okay 4,500 riyals when can you start?",
        "Okay 4,500 riyals can you start on Monday?",
        "Okay 4,500 riyals how soon is it ready?",
        "ٹھیک ہے 4,500 ریال کام کب شروع ہوگا؟",
        "طيب 4,500 ريال متى تبدأ؟",
        // It says something about the price and asks nothing.
        "4,500 riyals is a lot, your price is fine.",
        // Nothing of this asks for a better price.
        "The website is 4,500 riyals, that is my final price, when can you start?",
        "4,500 riyals, I can't pay more, when can you start?",
        "The website is 4,500 riyals, can you finish it in less than a month?",
        "4,500 riyals is a lot, but I will pay it, can you do the next one for less?",
        "4,500 riyals is a lot, okay, can you do the next one for less?",
        "ویب سائٹ 4,500 ریال، یہ آخری قیمت ہے، کام کب شروع ہوگا؟",
        "theek hai, 4,500 riyal, kam kab shuru hoga?",
        "The website is 4,500 riyals, and the app is 3,000 riyals, when can you start?",
        "The website is 4,500 riyals, can you start on Monday?",
        "The website is 4,500 riyals, so when can you start, this week?",
        "طيب، 4,500 ريال، متى تبدأ؟",
        "ٹھیک ہے، 4,500 ریال، کام کب شروع ہوگا؟",
    ];
    for then in lines {
        for act in ["statement", "refuse", "offer", "question"] {
            for way in ["in time", "late", "never"] {
                let mut checks = on_the_screen(false);
                let out = if way == "in time" {
                    say(&mut checks, &line("them-2", 3_000, then), about_its_price(then, act))
                } else {
                    let (two, mut out) = slow(&mut checks, "them-2", 3_000, then);
                    assert_eq!(cards(&out), ["gone card-them-1-1"], "{then} {act}");
                    out.extend(if way == "late" { comes(&mut checks, &two, about_its_price(then, act)) } else { sent(checks.no_look(&two)) });
                    out
                };
                match out.iter().rev().find_map(|one| one.get("card")) {
                    Some(card) => assert_eq!(card["item"]["vars"]["now"]["value"], json!(4_500), "{then} {act} {way}"),
                    None => assert_eq!(cards(&out), ["gone card-them-1-1"], "{then} {act} {way}"),
                }
            }
        }
    }
}

/// "4,500 is a lot" and a question about another thing: perhaps they take it.
#[test]
fn a_better_price_for_another_thing_says_nothing_about_this_one() {
    for (then, goes) in [("4,500 riyals is a lot, can you do the app for 2,000 riyals?", true), ("4,500 riyals is a lot, can you do the app for less?", true), ("4,500 riyals is a lot, can you do the website for 4,000 riyals?", false)] {
        for act in ["statement", "refuse"] {
            let out = say(&mut on_the_screen(false), &line("them-2", 3_000, then), about_its_price(then, act));
            assert_eq!(cards(&out), if goes { vec!["gone card-them-1-1"] } else { vec![] }, "{then} {act}");
        }
    }
}

/// They are back at the agreed price, and only the question behind it is one. "Can you do 4,000?" behind it still wants the 4,000.
#[test]
fn the_agreed_price_with_another_question_behind_it_ends_the_card() {
    let lines = [
        ("Okay, 5,000 riyals, when can you start?", true),
        ("The website is 5,000 riyals, when can you start?", true),
        ("طيب، 5,000 ريال، متى تبدأ؟", true),
        ("ٹھیک ہے، 5,000 ریال، کام کب شروع ہوگا؟", true),
        ("5,000 riyals, can you do 4,000 riyals?", false),
        ("5,000 riyals is too much, can you do 4,000 riyals?", false),
        ("Is it 5,000 riyals, because we start on Monday?", false),
    ];
    for (then, goes) in lines {
        for act in ["statement", "offer", "question"] {
            for way in ["in time", "late", "never"] {
                let mut checks = on_the_screen(false);
                let out = if way == "in time" {
                    say(&mut checks, &line("them-2", 3_000, then), about_its_price(then, act))
                } else {
                    let (two, mut out) = slow(&mut checks, "them-2", 3_000, then);
                    out.extend(if way == "late" { comes(&mut checks, &two, about_its_price(then, act)) } else { sent(checks.no_look(&two)) });
                    out
                };
                assert_eq!(cards(&out), if goes { vec!["gone card-them-1-1"] } else { vec![] }, "{then} {act} {way}");
            }
        }
    }
}

/// Our user only asks whether a price would do, and they say no to it. What they want is still the 4,000, and no card says 4,500.
#[test]
fn a_no_to_a_price_we_only_asked_about_is_no_price_of_theirs() {
    let asks = [
        ("Would 4,500 riyals work for you?", "t-website"),
        ("Can we meet at 4,500 riyals for the website?", "t-website"),
        ("What about 4,500 riyals for the website?", "t-website"),
        ("Does 4,500 riyals work for you?", "t-website"),
        ("Will you pay 4,500 riyals for the website?", "t-website"),
        ("ممكن 4,500 ريال للموقع؟", "t-website"),
        ("کیا 4,500 ریال ٹھیک رہے گا؟", "t-website"),
    ];
    let nos = [
        "No, 4,500 riyals is still too much for me.",
        "No, 4,500 riyals won't work for me.",
        "No, 4,500 riyals does not work for us.",
        "4,500 riyals is still too much for me.",
        "No, 4,500 riyals is still a lot.",
        "لا، 4,500 ريال لسه كثير علي.",
        "نہیں، 4,500 ریال ابھی بھی بہت زیادہ ہے۔",
    ];
    for (ours, topic) in asks {
        for then in nos {
            for our_way in ["in time", "never"] {
                for way in ["in time", "late", "never"] {
                    for rule in [false, true] {
                        let what = format!("{ours} {then} ours {our_way}, theirs {way}, rule {rule}");
                        let mut checks = on_the_screen(rule);
                        if our_way == "in time" {
                            say(&mut checks, &line("me-1", 2_500, ours), answer("question", &[("f1", topic)]));
                        } else {
                            let (one, _) = slow(&mut checks, "me-1", 2_500, ours);
                            checks.no_look(&one);
                        }
                        let out = if way == "in time" {
                            say(&mut checks, &line("them-2", 4_000, then), about_its_price(then, "refuse"))
                        } else {
                            let (two, mut out) = slow(&mut checks, "them-2", 4_000, then);
                            out.extend(if way == "late" { comes(&mut checks, &two, about_its_price(then, "refuse")) } else { sent(checks.no_look(&two)) });
                            out
                        };
                        assert_eq!(cards(&out), [""; 0], "{what}");
                    }
                }
            }
        }
    }
}

/// A plain "No, 4,500" to a number that we only asked for: they refuse our offer, or 4,500 is all that they pay. Nobody knows which, so no
/// card says 4,500, and the older 4,000 goes in every case. Where we ask for more than it, or ask it back, it is their price.
#[test]
fn a_plain_no_to_a_price_we_only_asked_about_takes_the_older_card_away() {
    let asks = [
        ("Would 4,500 riyals work for you?", false),
        ("Can we meet at 4,500 riyals for the website?", false),
        ("Can you go higher than 4,500 riyals?", false),
        ("Is 4,500 riyals the most you can pay?", false),
        ("Is 4,500 riyals your limit?", false),
        ("Only 4,500 riyals?", false),
        ("کیا 4,500 ریال آخری قیمت ہے؟", false),
        ("Can you go above 4,500 riyals?", true),
        ("Can you pay more than 4,500 riyals?", true),
        ("ممكن أكثر من 4,500 ريال؟", true),
        ("Is it 4,500 riyals for the website now?", true),
    ];
    for (ours, is_theirs) in asks {
        for our_way in ["in time", "never"] {
            for way in ["in time", "late"] {
                for rule in [false, true] {
                    let what = format!("{ours} ours {our_way}, theirs {way}, rule {rule}");
                    let mut checks = on_the_screen(rule);
                    if our_way == "in time" {
                        say(&mut checks, &line("me-1", 2_500, ours), website("question"));
                    } else {
                        let (one, _) = slow(&mut checks, "me-1", 2_500, ours);
                        checks.no_look(&one);
                    }
                    let then = "No, 4,500 riyals.";
                    let read = || about_its_price(then, "refuse");
                    let out = if way == "in time" {
                        say(&mut checks, &line("them-2", 6_000, then), read())
                    } else {
                        let (two, mut out) = slow(&mut checks, "them-2", 6_000, then);
                        out.extend(comes(&mut checks, &two, read()));
                        out
                    };
                    let last = out.iter().rev().find_map(|one| one.get("card")).map(|card| &card["item"]["vars"]["now"]["value"]);
                    // While nobody has read our line, 4,500 may be our offer that they take (`takes_our_offer`): said, and no card.
                    assert_eq!(last, (is_theirs && our_way == "in time").then_some(&json!(4_500)), "{what}: {out:?}");
                    assert!(last.is_some() || cards(&out) == ["gone card-them-1-1"], "{what}: {out:?}");
                    assert_eq!(out.iter().any(|one| one.get("said").is_some()), is_theirs, "{what}: {out:?}");
                }
            }
        }
    }
}

/// "Is too much" stands behind the parts: they agree to nothing, so nothing is said. What they want nobody knows.
#[test]
fn a_refusal_behind_the_parts_agrees_to_nothing() {
    for then in ["5,000 riyals, half now and half later is too much.", "5,000 riyals, half now and half later, no way.", "5,000 riyals, 50 percent now and the rest on Thursday is impossible.", "5,000 riyals, half now and half later won't work for me."] {
        for act in ["statement", "refuse"] {
            let out = say(&mut on_the_screen(false), &line("them-2", 3_000, then), about_its_price(then, act));
            assert!(!out.iter().any(|one| one.get("said").is_some() || one["gone"]["reason"] == "answered"), "{then} {act}: {out:?}");
        }
    }
}

/// They take the agreed price and say how they pay it: the older card has its answer, also when nobody reads the line.
#[test]
fn the_agreed_price_paid_in_parts_ends_the_card() {
    let lines = [
        ("Okay, 5,000 riyals, 50 percent now and the rest on Thursday.", true),
        ("Okay, 5,000 riyals, 50% now and the rest on Thursday.", true),
        ("5,000 riyals, half now and half later.", true),
        ("Okay, 5,000 riyals, 2,500 riyals now and the rest on Thursday.", true),
        ("طيب، 5,000 ريال، 50 بالمية الحين والباقي يوم الخميس.", true),
        ("ٹھیک ہے، 5,000 ریال، 50 فیصد ابھی اور باقی جمعرات کو۔", true),
        ("50 percent now and the rest on Thursday, 5,000 riyals.", true),
        ("Okay 5,000 riyals 50 percent now and the rest on Thursday.", true),
        ("Okay, 5,000 riyals, half of it when we start.", true),
        ("طيب، 5,000 ريال، نص الحين والباقي بعدين.", true),
        ("ٹھیک ہے، 5,000 ریال، آدھے ابھی اور باقی بعد میں۔", true),
        ("Okay, 5,000 riyals, I will transfer 50 percent now.", true),
        // The 5,000 is a part here, and no price for all of it.
        ("5,000 riyals now and the rest on Thursday.", false),
        ("I will transfer 5,000 riyals now, the rest on Thursday.", false),
        ("Half of it now is 5,000 riyals and the rest on Thursday.", false),
        ("5,000 riyals, yes, 5,000 riyals now and the rest on Thursday.", false),
    ];
    for (then, goes) in lines {
        for act in ["accept", "offer", "statement"] {
            for way in ["in time", "late", "never"] {
                for rule in [false, true] {
                    let read = || {
                        let mut read = about_its_price(then, act);
                        if !goes {
                            read["facts"][0]["is"] = json!("part");
                        }
                        read
                    };
                    let mut checks = on_the_screen(rule);
                    let out = if way == "in time" {
                        say(&mut checks, &line("them-2", 3_000, then), read())
                    } else {
                        let (two, mut out) = slow(&mut checks, "them-2", 3_000, then);
                        out.extend(if way == "late" { comes(&mut checks, &two, read()) } else { sent(checks.no_look(&two)) });
                        out
                    };
                    assert_eq!(cards(&out), if goes { vec!["gone card-them-1-1"] } else { vec![] }, "{then} {act} {way} rule {rule}");
                    // Read in time it is an answer, and the price they agree to is said.
                    if goes && way == "in time" {
                        let is_said = |one: &Value| one["said"]["value"]["value"] == json!(5_000) && one["said"]["topic"]["id"] == "t-website";
                        assert!(out.iter().any(is_said) && out.iter().any(|one| one["gone"]["reason"] == "answered"), "{then} {act} rule {rule}: {out:?}");
                    }
                }
            }
        }
    }
}

/// Of any other price nobody knows whether it is the advance itself, so it has no card. The older one goes.
#[test]
fn another_price_paid_in_parts_has_no_card() {
    let then = "Okay, 4,500 riyals, 50 percent now and the rest on Thursday.";
    for act in ["accept", "offer", "statement"] {
        let out = say(&mut on_the_screen(false), &line("them-2", 3_000, then), about_its_price(then, act));
        assert_eq!(cards(&out), ["gone card-them-1-1"], "{act}");
    }
}

/// The agreed price stands in front of the one they want, and how they pay is about that one. Or they only ask.
#[test]
fn the_agreed_price_in_parts_is_no_answer_when_they_want_another_or_only_ask() {
    let both = json!({"act": "offer", "use": "now", "includes": [], "new_topics": [], "asks_me": false, "answer_from": "none",
        "facts": [{"f": "f1", "topic": "t-website", "is": "total", "use": "now", "covers": []}, {"f": "f2", "topic": "t-website", "is": "total", "use": "now", "covers": []}]});
    let rows = [
        ("5,000 riyals, no, 4,000 riyals, 50 percent now and the rest on Thursday.", both),
        ("Can it be 5,000 riyals, 50 percent now and the rest on Thursday?", website("question")),
    ];
    for (then, read) in rows {
        for way in ["in time", "late", "never"] {
            let mut checks = on_the_screen(false);
            let out = if way == "in time" {
                say(&mut checks, &line("them-2", 3_000, then), read.clone())
            } else {
                let (two, mut out) = slow(&mut checks, "them-2", 3_000, then);
                out.extend(if way == "late" { comes(&mut checks, &two, read.clone()) } else { sent(checks.no_look(&two)) });
                out
            };
            assert!(!cards(&out).iter().any(|one| one.starts_with("gone")) || cards(&out).last().is_some_and(|one| one.starts_with("card")), "{then} {way}: {out:?}");
        }
    }
}

/// Who asks whether it is too much names no price, and who asks for a better one does not take it.
#[test]
fn a_question_with_too_much_leaves_the_card() {
    for then in ["Is 4,500 riyals too much for you?", "5,000 riyals is too much, can you do better?", "4,500 riyals is a lot, can you do better?", "5,000 riyals is too much, what is your best price?", "Can you do 4,500 riyals, because we start on Monday?", "Sorry can you do 4,500 riyals, because we start on Monday?", "Brother can you do 4,500 riyals, because we start on Monday?", "But can you do 4,500 riyals, because we start on Monday?", "Would 4,500 riyals be okay, for the website?", "تسويه بـ 4,500 ريال، لأن المشروع صغير؟", "5,000 riyals is too much. What is your best price?", "الموقع ممكن 4,500 ريال، لأن المشروع صغير؟", "Can it be 4,500 riyals, for the website?"] {
        for act in ["question", "statement"] {
            let mut checks = on_the_screen(false);
            let (two, out) = slow(&mut checks, "them-2", 3_000, then);
            assert_eq!(cards(&out), [""; 0], "{then}");
            assert_eq!(cards(&comes(&mut checks, &two, about_its_price(then, act))), [""; 0], "{then} {act}");
        }
    }
}

/// Nobody can tell which of so many numbers is about the card, so it goes, and the line costs no time.
#[test]
fn a_line_with_very_many_numbers_takes_the_card_away() {
    for (many, goes) in [(5, false), (30, true)] {
        let then = "That is 1,000 riyals less. ".repeat(many);
        let out = slow(&mut on_the_screen(false), "them-2", 3_000, &then).1;
        assert_eq!(cards(&out), if goes { vec!["gone card-them-1-1"] } else { vec![] }, "{many}");
    }
}

/// A discount, a transfer or a "not more" somewhere in the line does not make its price a difference.
#[test]
fn a_price_with_a_coin_takes_the_card_away_before_anybody_reads_it() {
    for then in ["Give me a discount, 3,500 riyals.", "Sorry, it is 4,500 riyals, not more.", "I can transfer 3,500 riyals for the website.", "With the discount it is 3,500 riyals.", "Not more than 3,500 riyals.", "4,500 riyals more or less.", "We can pay 3,500 riyals at the end.", "I pay 4,500 riyals upfront for everything."] {
        let mut checks = on_the_screen(false);
        assert_eq!(cards(&slow(&mut checks, "them-2", 3_000, then).1), ["gone card-them-1-1"], "{then}");
    }
    for then in ["That is 1,000 riyals less than before.", "I want a discount of 1,000 riyals.", "I will send a deposit of 2,000 riyals.", "2,000 riyals upfront and the rest later."] {
        let mut checks = on_the_screen(false);
        assert_eq!(cards(&slow(&mut checks, "them-2", 3_000, then).1), [""; 0], "{then}");
    }
}

/// The first answer was late itself. That is over as soon as its card is on the screen.
#[test]
fn a_card_whose_answer_was_late_stands_again_too() {
    for rule in [false, true] {
        let mut checks = if rule { with_a_rule() } else { open_call() };
        let (one, _) = slow(&mut checks, "them-1", 1_000, LESS);
        checks.shown("card-them-1-1");
        comes(&mut checks, &one, website("offer"));
        checks.shown("card-them-1-1");
        let (two, out) = slow(&mut checks, "them-2", 4_000, "And 1,500 riyals.");
        assert_eq!(cards(&out), ["gone card-them-1-1"], "rule: {rule}");
        let mut other = website("statement");
        other["facts"][0]["is"] = json!("other");
        assert_eq!(cards(&comes(&mut checks, &two, other)), ["card card-them-1-1"], "rule: {rule}");
    }
}

/// A tap while it is away closes all of it, our user's limit too.
#[test]
fn a_tap_while_it_is_away_closes_the_limit_too() {
    for tap in [Tap::Close, Tap::NotImportant, Tap::Wrong] {
        let mut checks = on_the_screen(true);
        let (two, out) = slow(&mut checks, "them-2", 3_000, "The logo is 2,000 riyals.");
        assert_eq!(cards(&out), ["gone card-them-1-1"]);
        let _: Vec<Out> = checks.tap("card-them-1-1", tap);
        let mut other = website("statement");
        other["facts"][0]["topic"] = json!("none");
        assert_eq!(cards(&comes(&mut checks, &two, other)), [""; 0]);
    }
}
