//! What a late reader gets (contract, section 8): the messages again when they are still here, otherwise the whole call as
//! it is now.

use serde::Serialize;
use serde_json::value::RawValue;

use super::{Keeper, Phase};
use crate::json;
use crate::output::Message;
use crate::record::{Agreed, CallState, Card, Proof, Say};

const KEPT_MS: u64 = 120_000;
/// So much text at most, however busy the last two minutes were.
const KEPT_BYTES: usize = 8 * 1024 * 1024;
const LARGEST: usize = 64 * 1024;

pub struct Kept {
    at: u64,
    message: Message,
}

#[derive(Serialize)]
struct Part<'a> {
    part: usize,
    last: bool,
    #[serde(skip_serializing_if = "Option::is_none")]
    older: Option<usize>,
    #[serde(flatten, skip_serializing_if = "Option::is_none")]
    first: Option<First<'a>>,
    lines: Vec<&'a RawValue>,
}

#[derive(Serialize)]
struct First<'a> {
    call: &'a CallState,
    agreed: &'a Agreed,
    #[serde(skip_serializing_if = "Option::is_none")]
    card: Option<&'a Card>,
    #[serde(skip_serializing_if = "Option::is_none")]
    say: Option<&'a Say>,
}

impl Keeper {
    pub(super) fn keep(&mut self, message: Message) {
        self.kept_bytes += message.json.len();
        self.kept.push_back(Kept { at: self.now.steady_ms, message });
        while let Some(oldest) = self.kept.front() {
            if oldest.at + KEPT_MS >= self.now.steady_ms && self.kept_bytes <= KEPT_BYTES {
                break;
            }
            self.kept_bytes -= oldest.message.json.len();
            self.kept.pop_front();
        }
    }

    /// A late reader (section 8): every message from number `from` on when they are still here (about 2 minutes), otherwise
    /// a snapshot in parts of at most 64 KiB with at most the newest `lines` lines.
    pub fn catch_up(&self, from: Option<u64>, lines: Option<usize>) -> Vec<Message> {
        match (from, self.kept.front()) {
            (Some(from), _) if from > self.seq => Vec::new(),
            (Some(from), Some(oldest)) if from >= oldest.message.seq => self.kept.iter().filter(|kept| kept.message.seq >= from).map(|kept| kept.message.clone()).collect(),
            _ => self.snapshot(lines.unwrap_or(usize::MAX)),
        }
    }

    fn snapshot(&self, most: usize) -> Vec<Message> {
        let mut newest: Vec<usize> = (0..self.lines.len()).filter(|i| self.lines[*i].phase != Phase::Gone && self.lines[*i].line.rev > 0).collect();
        newest.sort_by_key(|i| {
            let line = &self.lines[*i].line;
            std::cmp::Reverse((line.start_ms, super::place_of(line.side), line.n))
        });
        let all = newest.len();
        let (card, say, deal) = (self.help.card(), self.help.sentence(), self.help.deal());
        let named = lines_of(card, say, deal);
        // Each line by its place among the newest.
        let line_at = |place: usize| &self.lines[newest[place]].line;
        let is_named = |place: &usize| named.contains(&line_at(*place).id.as_str());
        let sent: Vec<usize> = (0..all).filter(|place| *place < most || is_named(place)).collect();
        let older = all - sent.len();
        // What the card, the sentence and the deal stand on comes first, so a reader can paint them after part 1.
        let (first, others): (Vec<usize>, Vec<usize>) = sent.iter().partition(|place| is_named(place));

        let call = CallState { wall: self.wall(), ..self.state.clone() };
        let head = |part: usize| Part { part, last: false, older: Some(older), first: (part == 1).then_some(First { call: &call, agreed: deal, card, say }), lines: Vec::new() };
        let mut parts: Vec<(Part, Vec<(usize, String)>)> = Vec::new();
        let mut room = 0;
        for place in first.into_iter().chain(others) {
            let line = json::write(&self.lines[newest[place]].sent());
            if parts.is_empty() || line.len() + 1 > room {
                let part = head(parts.len() + 1);
                room = LARGEST.saturating_sub(self.in_message(&part).len());
                parts.push((part, Vec::new()));
            }
            room = room.saturating_sub(line.len() + 1);
            if let Some((_, lines)) = parts.last_mut() {
                lines.push((place, line));
            }
        }
        if parts.is_empty() {
            parts.push((head(1), Vec::new()));
        }
        let count = parts.len();
        parts
            .iter_mut()
            .map(|(part, lines)| {
                part.last = part.part == count;
                if !part.last {
                    part.older = None;
                }
                lines.sort_by_key(|(place, _)| *place);
                let part = Part { lines: lines.iter().filter_map(|(_, line)| serde_json::from_str(line).ok()).collect(), first: part.first.take(), ..*part };
                Message { seq: self.seq, kind: "call.snapshot", json: self.in_message(&part).into() }
            })
            .collect()
    }

    /// A snapshot has no number of its own: it says the number of the newest message in it.
    fn in_message(&self, part: &Part) -> String {
        format!(r#"{{"v":1,"seq":{},"type":"call.snapshot","call":{},"at_ms":{},"data":{}}}"#, self.seq, self.call_json, self.at_ms, json::write(part))
    }
}

/// The lines the card, the sentence and the deal stand on.
fn lines_of<'a>(card: Option<&'a Card>, say: Option<&'a Say>, deal: &'a Agreed) -> Vec<&'a str> {
    let of_deal = deal.items.iter().flat_map(|item| item.deal.iter().flat_map(|deal| &deal.proof).chain(item.offer.iter().flat_map(|offer| &offer.proof)));
    let of_card = card.into_iter().flat_map(|card| card.proof.iter().flatten());
    let of_say = say.into_iter().flat_map(|say| &say.sources);
    let proofs = of_card.chain(of_say).chain(of_deal).filter_map(|proof| match proof {
        Proof::ThisCall { line_id, .. } => Some(line_id.as_str()),
        _ => None,
    });
    let reasons = card.and_then(|card| card.why.as_ref()).into_iter().chain(say.map(|say| &say.why));
    let points = say.into_iter().flat_map(|say| &say.points).map(|point| point.line_id.as_str());
    reasons.map(|why| why.line_id.as_str()).chain(points).chain(proofs).collect()
}
