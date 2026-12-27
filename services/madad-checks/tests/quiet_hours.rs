//! When a card stays away although its check is right (docs/MADAD_CHECKS.md, section 8), in 240 invented calls: the other side names
//! prices, asks for them, says them again, takes them back, our user offers, taps "Not important" and "Wrong". How often cards come in
//! ordinary talk is measured by `examples/hours.rs`.

mod talk;

use std::collections::BTreeMap;

use madad_checks::{Step, Tap};
use serde_json::Value;
use talk::{answer, json, line, open_call, say};

const DEAL: u64 = 5_000;
const LINES: u64 = 40;

/// The same calls in every run (xorshift).
struct Dice(u64);

impl Dice {
    fn throw(&mut self, sides: u64) -> u64 {
        self.0 ^= self.0 << 13;
        self.0 ^= self.0 >> 7;
        self.0 ^= self.0 << 17;
        self.0 % sides
    }
}

#[derive(Clone, Copy, PartialEq)]
enum How {
    /// "The website is 4,000 riyals."
    Says,
    /// "So the website is 4,000 riyals, right?"
    TakesAsAgreed,
    /// "Can the website be 4,000 riyals?"
    OnlyAsks,
}

fn text(how: How, lang: u64, price: u64) -> String {
    match (how, lang) {
        (How::Says, 0) => format!("The website is {price} riyals."),
        (How::Says, 1) => format!("الموقع {price} ريال."),
        (How::Says, _) => format!("ویب سائٹ {price} ریال کی ہے۔"),
        (How::TakesAsAgreed, 0) => format!("So the website is {price} riyals, right?"),
        (How::TakesAsAgreed, 1) => format!("يعني الموقع {price} ريال، صح؟"),
        (How::TakesAsAgreed, _) => format!("تو ویب سائٹ {price} ریال کی ہے نا؟"),
        (How::OnlyAsks, 0) => format!("Can the website be {price} riyals?"),
        (How::OnlyAsks, 1) => format!("ممكن الموقع {price} ريال؟"),
        (How::OnlyAsks, _) => format!("کیا ویب سائٹ {price} ریال میں ہو سکتی ہے؟"),
    }
}

fn act(how: How) -> &'static str {
    if how == How::Says { "offer" } else { "question" }
}

fn cards(out: &[Value]) -> Vec<&Value> {
    out.iter().filter_map(|out| out.get("card")).map(|card| &card["item"]).collect()
}

#[test]
fn a_price_that_is_only_asked_for_is_no_news() {
    for lang in 0..3 {
        for (how, wanted) in [(How::OnlyAsks, 0), (How::TakesAsAgreed, 1), (How::Says, 1)] {
            let mut checks = open_call();
            let said = text(how, lang, 4_000);
            let out = say(&mut checks, &line("them-1", 60_000, &said), answer(act(how), &[("f1", "t-website")]));
            assert_eq!(cards(&out).len(), wanted, "{said}");
            cards(&out).iter().for_each(|card| checks.shown(card["id"].as_str().expect("an id")));
            // Whoever only asked before says it now.
            let out = say(&mut checks, &line("them-2", 70_000, &text(How::Says, lang, 4_000)), answer("offer", &[("f1", "t-website")]));
            assert_eq!(cards(&out).len(), 1 - wanted, "after: {said}");
        }
    }
}

/// A question changes nothing on a card that is there, neither its value nor that it stands.
#[test]
fn a_question_leaves_the_open_card_alone() {
    let mut checks = open_call();
    let out = say(&mut checks, &line("them-1", 60_000, &text(How::Says, 0, 4_000)), answer("offer", &[("f1", "t-website")]));
    checks.shown(cards(&out)[0]["id"].as_str().expect("an id"));
    let out = say(&mut checks, &line("them-2", 90_000, &text(How::OnlyAsks, 0, 3_500)), answer("question", &[("f1", "t-website")]));
    assert!(out.iter().all(|out| out.get("card").is_none() && out.get("gone").is_none()));
    let out = say(&mut checks, &line("them-3", 95_000, &text(How::Says, 0, 3_500)), answer("offer", &[("f1", "t-website")]));
    assert_eq!(cards(&out)[0]["vars"]["now"]["value"], 3_500, "and what they say then changes it");
}

/// Without a sentence that opens and the place it comes from there is no card.
fn says_why(card: &Value, line_id: &str) {
    let why = &card["why"];
    assert_eq!(why["line_id"], line_id, "a card comes from the line that was just said");
    assert!(why["fact_id"].as_str().is_some_and(|fact| fact.starts_with(&format!("{line_id}/"))), "and from a number in it");
    let proof = card["proof"].as_array().expect("a proof");
    assert!(!proof.is_empty() && proof.iter().all(|proof| proof["quote"].as_str().is_some_and(|quote| !quote.is_empty())));
}

/// What our user knows after each card, for the rules that hold in every call.
#[derive(Default)]
struct Heard {
    seen: Vec<u64>,
    open: Option<String>,
    is_wrong: bool,
}

impl Heard {
    /// `from`: the lines a card may come from now, each with its price.
    fn takes(&mut self, card: &Value, from: &[(String, u64)], place: &str) -> String {
        let (line_id, price) = from.iter().find(|(id, _)| card["why"]["line_id"] == **id).expect("a card comes from a line that may give one");
        says_why(card, line_id);
        assert_eq!(card["vars"]["now"]["value"], *price, "{place}");
        assert!(*price < DEAL, "{place}: more money is good for our user");
        assert!(!self.is_wrong, "{place}: he said that it is wrong");
        let id = card["id"].as_str().expect("an id").to_string();
        // An open card moves with the price. A new one has to be farther away than everything he has seen.
        let farthest = self.seen.iter().map(|seen| DEAL - seen).max();
        assert!(self.open.as_ref() == Some(&id) || farthest.is_none_or(|farthest| DEAL - price > farthest), "{place}: he has heard that already");
        self.seen.push(*price);
        self.open = Some(id.clone());
        id
    }
}

#[test]
fn in_240_calls_every_card_is_news_and_says_why() {
    let (mut given, mut by_our_yes, mut quiet) = (0, 0, BTreeMap::new());
    for call in 1..=240_u64 {
        let mut dice = Dice(call.wrapping_mul(0x9E37_79B9_7F4A_7C15));
        let mut checks = open_call();
        let (mut heard, mut we_offered) = (Heard::default(), false);
        // Their question among the last two lines, when they have named no other price since: our yes makes it count.
        let mut asked: Option<(u64, String, u64)> = None;
        for n in 1..=LINES {
            let place = format!("call {call}, line {n}");
            let (price, lang, at) = (3_000 + 100 * dice.throw(31), dice.throw(3), n * 9_000);
            asked = asked.filter(|(line, _, _)| line + 2 >= n);
            let who = dice.throw(6);
            if who == 0 {
                we_offered = true;
                let out = say(&mut checks, &line(&format!("me-{n}"), at, &text(How::Says, lang, price)), answer("offer", &[("f1", "t-website")]));
                assert!(cards(&out).is_empty(), "{place}: our own offer");
                continue;
            }
            let (out, from): (_, Vec<_>) = if who == 1 {
                let yes = ["Okay, fine.", "إيه، تمام.", "جی، ٹھیک ہے۔"][lang as usize];
                let (step, out) = checks.line(&line(&format!("me-{n}"), at, yes));
                assert!(step == Step::Quiet, "{place}: nobody has to read a yes");
                (json(out), asked.iter().map(|(_, id, price)| (id.clone(), *price)).collect())
            } else {
                let how = [How::Says, How::TakesAsAgreed, How::OnlyAsks][dice.throw(3) as usize];
                let id = format!("them-{n}");
                let out = say(&mut checks, &line(&id, at, &text(how, lang, price)), answer(act(how), &[("f1", "t-website")]));
                let is_first = heard.seen.is_empty() && !we_offered && !heard.is_wrong;
                assert!(!is_first || how == How::OnlyAsks || price >= DEAL || cards(&out).len() == 1, "{place}: the first lower price is news");
                asked = (how == How::OnlyAsks).then(|| (n, id.clone(), price));
                (out, if how == How::OnlyAsks { Vec::new() } else { vec![(id, price)] })
            };
            if out.iter().any(|out| out.get("gone").is_some_and(|gone| gone["id"].as_str() == heard.open.as_deref())) {
                heard.open = None;
            }
            assert!(cards(&out).len() <= 1, "{place}: one topic, one card");
            for card in cards(&out) {
                let id = heard.takes(card, &from, &place);
                checks.shown(&id);
                given += 1;
                by_our_yes += u32::from(who == 1);
            }
            let Some(id) = heard.open.clone().filter(|_| !cards(&out).is_empty()) else { continue };
            let tap = match dice.throw(8) {
                0 => Tap::Wrong,
                1 | 2 => Tap::NotImportant,
                3 => Tap::Close,
                _ => continue,
            };
            checks.tap(&id, tap);
            (heard.open, heard.is_wrong) = (None, tap == Tap::Wrong);
        }
        for (rule, times) in checks.counts().quiet {
            *quiet.entry(rule).or_insert(0) += times;
        }
    }
    assert!(given > 240 && by_our_yes > 24, "the calls are worth something: {given} cards, {by_our_yes} by our own yes");
    for rule in ["only_asked", "shown_already", "not_farther_away", "called_wrong", "good_for_us", "our_own_offer", "takes_our_offer"] {
        assert!(quiet.get(rule).is_some_and(|times| *times >= 20), "{rule} had too little to do: {quiet:?}");
    }
}
