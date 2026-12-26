//! The answer of the first look comes when its line has gone on without it: what it may still add, and what it may not.

mod talk;

use madad_checks::{Checks, Look, LookId, Out, Tap};
use madad_record::record::State;
use serde_json::{Value, json};
use talk::{answer, asked, call, json as sent, later, line, open_call, pack, say, state};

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
    let mut checks = Checks::new();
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
    let mut checks = Checks::new();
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
