//! `data/cases.json`: short calls, step by step, with what must stand in the deal after each of them.

mod common;

use std::collections::BTreeMap;

use common::{Call, Hearing, WELL, facts, line};
use madad_agreed::{News, Said};
use madad_record::record::{Proof, Side, State};
use serde_json::{Value, json};

fn values(expect: &Value) -> BTreeMap<String, f64> {
    let all = expect.as_object().into_iter().flatten();
    all.map(|(topic, value)| (topic.clone(), value.as_f64().expect("a number")))
        .collect()
}

fn stands(call: &Call, what: &str) -> BTreeMap<String, f64> {
    let items = call
        .seen
        .now()
        .map(|deal| deal.items.clone())
        .unwrap_or_default();
    let read = |topic: &str| {
        if what == "deal" {
            call.deal(topic)
        } else {
            call.offer(topic)
        }
    };
    items
        .iter()
        .filter_map(|item| Some((item.topic.id.clone(), read(&item.topic.id)?)))
        .collect()
}

fn says(call: &mut Call, side: Side, step: &Value) {
    let key = ["me", "them", "both"][side as usize];
    let text = step[key].as_str().expect("words");
    let id = step["id"]
        .as_str()
        .map_or_else(|| call.next_id(side), str::to_string);
    let from = match call.lines.get(&id).filter(|_| step["same_time"] == true) {
        Some(before) => before.start_ms,
        None => call
            .ms
            .saturating_add_signed(step["wait"].as_i64().unwrap_or(600)),
    };
    let hearing = Hearing {
        state: step
            .get("state")
            .map_or(WELL.state, |state| common::from(state.clone())),
        ears: step["ears"].as_u64().map_or(WELL.ears, |ears| ears as u32),
    };
    let lang = step["lang"].as_str().unwrap_or(&call.lang).to_string();
    let mut line = line(&id, side, [from, from + 2_000], text, &lang, hearing);
    line.rev = step["rev"].as_u64().unwrap_or(1) as u32;
    line.echo = step["echo"] == true;
    if hearing.state == State::Moving {
        line.end_ms = None;
        line.facts = facts(&id, "", &lang, [from, from], hearing);
    }
    if let Some(ear2) = step.get("ear2") {
        let mut heard = json!({"ms": 300});
        heard
            .as_object_mut()
            .expect("an object")
            .extend(ear2.as_object().expect("an object").clone());
        line.ear2 = Some(common::from(heard));
    }
    call.give(line);
}

fn play(case: &Value) -> Result<(), String> {
    let mut call = Call::new(case["lang"].as_str().expect("a language"));
    for (n, step) in case["steps"].as_array().expect("steps").iter().enumerate() {
        if step.get("me").is_some() {
            says(&mut call, Side::Me, step);
        } else if step.get("them").is_some() {
            says(&mut call, Side::Them, step);
        } else if step.get("both").is_some() {
            says(&mut call, Side::Both, step);
        } else if let Some(command) = step["do"].as_str() {
            call.ms += 300;
            let item = step["item"].as_str().unwrap_or_default().to_string();
            call.act(|deals, now| match command {
                "read_back" => deals.read_back(now),
                "i_said_it" => deals.i_said_it(now),
                "they_said_yes" => deals.they_said_yes(now),
                "stop" => deals.stop(now),
                "remove" => deals.remove(now, &item),
                _ => panic!("no such command: {command}"),
            });
        } else if let Some(id) = step["gone"].as_str() {
            call.gone(id);
        } else if let Some(checks) = step.get("checks") {
            call.state.checks = common::from(checks.clone());
            call.tell_state();
        } else if let Some(topic) = step["topic"].as_str() {
            let value = common::text_value(step["is"].as_str().expect("words"));
            let line = call
                .lines
                .values()
                .max_by_key(|line| line.start_ms)
                .expect("a line");
            let said = Said {
                line_id: line.id.clone(),
                fact_id: None,
                side: line.side,
                speaker: None,
                topic: common::topic(topic),
                value,
                asked: false,
            };
            let pick = call.deals.pick();
            call.act(|deals, now| deals.said(now, pick, vec![News::Said(said)]));
        } else if let Some(wait) = step["wait"].as_u64() {
            call.ms += wait;
        } else if let Some(proof) = step.get("proof") {
            for (topic, kind) in proof.as_object().into_iter().flatten() {
                let deal = call
                    .item(topic)
                    .and_then(|item| item.deal.as_ref())
                    .ok_or("no deal")?;
                let last = deal.proof.last().ok_or("no proof")?;
                let is_by_hand = matches!(last, Proof::User { .. });
                if madad_agreed::said_by(last) != Some(Side::Them) || is_by_hand != (kind == "user")
                {
                    return Err(format!("step {n}: their yes has another proof"));
                }
            }
        }
        let Some(expect) = step.get("expect") else {
            continue;
        };
        let state = json!(call.state_now());
        if expect.get("state").is_some_and(|wanted| *wanted != state) {
            return Err(format!("step {n}: {state} instead of {}", expect["state"]));
        }
        for what in ["deal", "offer"] {
            let found = stands(&call, what);
            if expect
                .get(what)
                .is_some_and(|wanted| values(wanted) != found)
            {
                return Err(format!(
                    "step {n}: {what} {found:?} instead of {}",
                    expect[what]
                ));
            }
        }
        let cards = call.seen.cards.len() as u64;
        if expect["cards"]
            .as_u64()
            .is_some_and(|wanted| wanted != cards)
        {
            return Err(format!(
                "step {n}: {cards} green cards instead of {}",
                expect["cards"]
            ));
        }
        if expect["green"] == false && call.seen.green.is_some() {
            return Err(format!("step {n}: the green card is still out"));
        }
    }
    Ok(())
}

#[test]
fn every_case() {
    let cases: Vec<Value> =
        serde_json::from_str(include_str!("../data/cases.json")).expect("cases.json");
    assert!(cases.len() >= 60);
    let failed: Vec<String> = cases
        .iter()
        .filter_map(|case| {
            Some(format!(
                "{} {}: {}",
                case["lang"],
                case["name"],
                play(case).err()?
            ))
        })
        .collect();
    assert!(
        failed.is_empty(),
        "{} of {} failed:\n{}",
        failed.len(),
        cases.len(),
        failed.join("\n")
    );
}
