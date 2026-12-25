//! The three story calls: the same deal at the same moments as in the story. `data/story-*.jsonl` holds the messages of a
//! story that count here (its lines, facts and `call.state`, and what must come out); `data/story-said.json` is what the
//! checks say about them.

mod common;

use common::from;
use madad_agreed::{Deals, FilePoint, News, Now, Out};
use madad_record::record::{Agreed, AgreedState, Card, Proof};
use serde_json::{Value, json};

/// Compares two proofs. A line carries times for its facts, not for each word, so our times may begin a little earlier and
/// end a little later than those of the story, never the other way round. `fact_id` is only in ours.
fn is_same_proof(ours: &Proof, story: &Proof) -> bool {
    match (ours, story) {
        (
            Proof::ThisCall {
                line_id,
                start_ms,
                end_ms,
                said_by,
                quote,
                quote_lang,
                ..
            },
            Proof::ThisCall {
                line_id: id,
                start_ms: from,
                end_ms: to,
                said_by: by,
                quote: words,
                quote_lang: lang,
                ..
            },
        ) => {
            (line_id, said_by, quote, quote_lang) == (id, by, words, lang)
                && start_ms <= from
                && end_ms >= to
        }
        _ => ours == story,
    }
}

fn are_same_proofs(ours: &[Proof], story: &[Proof]) -> bool {
    ours.len() == story.len() && ours.iter().zip(story).all(|(a, b)| is_same_proof(a, b))
}

fn differs(ours: &Agreed, story: &Agreed) -> Option<String> {
    if (ours.state, &ours.agreed_at, &ours.file_id)
        != (story.state, &story.agreed_at, &story.file_id)
    {
        return Some(format!("state {:?} {:?}", ours.state, ours.agreed_at));
    }
    if ours.items.len() != story.items.len() {
        return Some(format!("{} items", ours.items.len()));
    }
    ours.items.iter().zip(&story.items).find_map(|(a, b)| {
        let deal = match (&a.deal, &b.deal) {
            (Some(x), Some(y)) => x.value == y.value && are_same_proofs(&x.proof, &y.proof),
            (x, y) => x.is_none() && y.is_none(),
        };
        let offer = match (&a.offer, &b.offer) {
            (Some(x), Some(y)) => {
                x.value == y.value
                    && x.by == y.by
                    && x.state == y.state
                    && are_same_proofs(&x.proof, &y.proof)
            }
            (x, y) => x.is_none() && y.is_none(),
        };
        let same = a.id == b.id && a.version == b.version && a.topic == b.topic && deal && offer;
        (!same).then(|| format!("{}:\n{}\ninstead of\n{}", a.id, json!(a), json!(b)))
    })
}

fn wall(ms: u64) -> String {
    let s = ms / 1000;
    format!(
        "2026-12-22T{:02}:{:02}:{:02}+03:00",
        11 + s / 3600,
        s / 60 % 60,
        s % 60
    )
}

/// The 30% that they say later in the call. The story shows the card for it, but not the offer in the panel.
fn is_thirty(deal: &Agreed) -> bool {
    deal.items
        .iter()
        .filter_map(|item| item.offer.as_ref())
        .any(|offer| offer.value.value == Some(json!(30)))
}

fn play(rows: &str, said: &Value) {
    let rows: Vec<Value> = rows
        .lines()
        .map(|row| serde_json::from_str(row).expect("a message"))
        .collect();
    let mut deals = Deals::new();
    let (mut ours, mut cards): (Vec<Agreed>, Vec<Card>) = (Vec::new(), Vec::new());
    let mut take = |out: Vec<Out>| {
        for one in out {
            match one {
                Out::Changed(changed) => ours.push(changed.deal.item),
                Out::Card(card) => cards.push(card.item),
                Out::Gone(_) => panic!("a green card left"),
                Out::ReadBack { points, left_out } => {
                    assert!(points.len() == 4 && left_out.is_empty())
                }
                Out::NothingToRead { .. } | Out::WhoseCall => panic!("no read back"),
            }
        }
    };
    let (mut story, mut story_cards): (Vec<Agreed>, Vec<Card>) = (Vec::new(), Vec::new());
    for row in &rows {
        let ms = row["at_ms"].as_u64().expect("at_ms");
        let wall = wall(ms);
        let now = Now { ms, wall: &wall };
        match row["type"].as_str() {
            Some("call.state") => take(deals.state(now, &from(row["data"].clone()))),
            Some("check.card") => story_cards.push(from(row["data"]["card"].clone())),
            Some("agreed.changed") => {
                let deal: Agreed = from(row["data"].clone());
                if story.is_empty() {
                    // Before the first word the panel shows what the file knows.
                    let points = deal.items.iter().map(|item| FilePoint {
                        topic: item.topic.clone(),
                        version: item.version,
                        deal: item.deal.clone(),
                        offer: item.offer.clone(),
                    });
                    take(deals.file(now, deals.pick(), points.collect()));
                } else if deal.state == AgreedState::ReadingBack {
                    take(deals.read_back(now));
                }
                story.push(deal);
            }
            _ => take(deals.line(now, &from(row["data"]["line"].clone()))),
        }
        let after = said
            .as_array()
            .expect("a list")
            .iter()
            .filter(|one| one["after"] == row["seq"]);
        let news: Vec<News> = after
            .map(|one| News::Said(from(one["said"].clone())))
            .collect();
        if !news.is_empty() {
            take(deals.said(now, deals.pick(), news));
        }
    }

    let extra = ours.iter().filter(|deal| is_thirty(deal)).count();
    assert_eq!(extra, 1, "the offer of 30%");
    ours.retain(|deal| !is_thirty(deal));
    for (k, (a, b)) in ours.iter().zip(&story).enumerate() {
        if let Some(difference) = differs(a, b) {
            panic!("message {} differs: {difference}", k + 1);
        }
    }
    let states = |all: &[Agreed]| all.iter().map(|deal| deal.state).collect::<Vec<_>>();
    assert_eq!(states(&ours), states(&story));

    assert!(cards.len() == 1 && story_cards.len() == 1);
    let (a, b) = (&cards[0], &story_cards[0]);
    assert!((a.check, a.level, &a.title_key, &a.vars) == (b.check, b.level, &b.title_key, &b.vars));
    assert!(a.file_id == b.file_id && a.why == b.why && a.private == b.private);
    // The story puts their yes first, the example of the contract puts ours first. Ours stays with the contract.
    let story_order: Vec<Proof> = b.proof.iter().flatten().rev().cloned().collect();
    assert!(are_same_proofs(
        a.proof.as_deref().unwrap_or_default(),
        &story_order
    ));
}

fn said(lang: &str) -> Value {
    let all: Value =
        serde_json::from_str(include_str!("../data/story-said.json")).expect("story-said.json");
    all[lang].clone()
}

#[test]
fn story_en() {
    play(include_str!("../data/story-en.jsonl"), &said("en"));
}

#[test]
fn story_ar() {
    play(include_str!("../data/story-ar.jsonl"), &said("ar"));
}

#[test]
fn story_ur() {
    play(include_str!("../data/story-ur.jsonl"), &said("ur"));
}
