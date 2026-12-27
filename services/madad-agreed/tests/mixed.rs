//! Ten thousand calls in which lines, corrections, taps and file changes come in any order. After every step the deal is
//! held against the words themselves: who said what, when, and how well it was heard. Nothing here asks the crate.

mod common;

use std::collections::HashSet;

use common::{Call, Hearing, from, line, topic, wall};
use madad_agreed::{FilePoint, said_by};
use madad_record::record::*;
use serde_json::json;

const CALLS: u64 = 10_000;

/// A small generator (xorshift): the same calls each time.
struct Dice(u64);

impl Dice {
    fn next(&mut self) -> u64 {
        self.0 ^= self.0 << 13;
        self.0 ^= self.0 >> 7;
        self.0 ^= self.0 << 17;
        self.0
    }
    fn below(&mut self, n: u64) -> u64 {
        (self.next() >> 16) % n
    }
    fn one_in(&mut self, n: u64) -> bool {
        self.below(n) == 0
    }
    fn pick<T: Copy>(&mut self, all: &[T]) -> T {
        all[self.below(all.len() as u64) as usize]
    }
}

const YES: [(&str, &str); 6] = [
    ("Yes, that works.", "en"),
    ("Okay, deal.", "en"),
    ("نعم، تمام.", "ar"),
    ("موافق.", "ar"),
    ("جی ہاں، ٹھیک ہے۔", "ur"),
    ("Ji haan, theek hai.", "ur-Latn"),
];
const AGAINST: [(&str, &str); 9] = [
    ("Yes, but the app must be in it.", "en"),
    ("No, wait.", "en"),
    ("But I will ask my boss.", "en"),
    ("Yes, inshallah.", "en"),
    ("بس التطبيق معه.", "ar"),
    ("نعم إن شاء الله.", "ar"),
    ("لیکن ایپ بھی چاہیے۔", "ur"),
    ("Lekin app bhi chahiye.", "ur-Latn"),
    ("Actually, not yet.", "en"),
];
const BACK: (&str, &str) = ("Sorry, I take that back.", "en");
const OTHER: [(&str, &str); 4] = [
    ("Hmm.", "en"),
    ("Can you hear me?", "en"),
    ("Is that right?", "en"),
    ("كيف؟", "ar"),
];
const VALUES: [(&str, &str); 6] = [
    ("The website is 5,000 riyals.", "en"),
    ("The website is 4,000 riyals.", "en"),
    ("First payment is 50 percent.", "en"),
    ("First payment is 30 percent.", "en"),
    ("الموقع بخمسة آلاف ريال.", "ar"),
    ("Website paanch hazaar riyal ki hai.", "ur-Latn"),
];

fn is_in(all: &[(&str, &str)], line: &Line) -> bool {
    all.iter().any(|(text, _)| *text == line.shown.text)
}

fn says_value(line: &Line, worth: &Worth) -> bool {
    let wanted = worth.value.as_ref().and_then(|value| value.as_f64());
    let clear = line.facts.iter().filter(|fact| fact.state == State::Clear);
    wanted.is_some()
        && clear
            .map(|fact| fact.value.as_ref()?.as_f64())
            .any(|value| value == wanted)
}

/// What the test knows by itself.
#[derive(Default)]
struct Known {
    read_backs: Vec<u64>,
    /// The times of day at which our user said "They said yes" while that counts.
    by_hand: HashSet<String>,
    /// The same, in the time of the call.
    taps: Vec<u64>,
    /// The times of day at which our user tapped "I said it".
    said_it: HashSet<String>,
    /// Items that belong to a file that is not open any more.
    old: HashSet<String>,
    agreed: usize,
    agreed_by_hand: usize,
}

fn this_call<'a>(call: &'a Call, proof: &Proof, side: Option<Side>) -> Result<&'a Line, String> {
    let Proof::ThisCall {
        line_id,
        start_ms,
        end_ms,
        said_by,
        quote,
        ..
    } = proof
    else {
        return Err("another kind of proof".to_string());
    };
    let line = call
        .lines
        .get(line_id)
        .ok_or(format!("{line_id} is gone, but it still proves something"))?;
    let is_right = !line.echo
        && side.is_none_or(|side| side == line.side)
        && *said_by == line.side
        && line.shown.text.contains(quote.as_str())
        && start_ms < end_ms
        && *start_ms >= line.start_ms
        && Some(*end_ms) <= line.end_ms;
    is_right
        .then_some(line)
        .ok_or(format!("the proof does not fit {line_id}"))
}

/// Only a tap says that our user read the values aloud. Then nobody said another number since the press.
fn check_tap(call: &Call, known: &Known, yes: &Line) -> Result<(), String> {
    let press = known.read_backs.iter().filter(|ms| **ms <= yes.start_ms).max();
    let deals: Vec<&Worth> = call
        .seen
        .now()
        .into_iter()
        .flat_map(|now| &now.items)
        .filter_map(|item| Some(&item.deal.as_ref()?.value))
        .collect();
    let is_during = |line: &&Line| {
        !line.echo && line.side != Side::Both && (press.copied().unwrap_or(0)..yes.start_ms).contains(&line.start_ms)
    };
    let is_other = |line: &Line| {
        let numbers = line.facts.iter().filter_map(|fact| fact.value.as_ref()?.as_f64());
        numbers.into_iter().any(|number| {
            deals.iter().all(|deal| deal.value.as_ref().and_then(|value| value.as_f64()) != Some(number))
        })
    };
    match call.lines.values().filter(is_during).find(|line| is_other(line)) {
        Some(line) => Err(format!("our tap stands on {}", line.id)),
        None => Ok(()),
    }
}

/// Each "I take that back" takes back one yes before it. So behind a yes that stands there are never more of them than there
/// are other yeses.
fn check_back(call: &Call, known: &Known, yes: &Line) -> Result<(), String> {
    let of_them = |line: &&Line| line.side == Side::Them && !line.echo && line.start_ms > yes.start_ms;
    let behind: Vec<&Line> = call.lines.values().filter(of_them).collect();
    for last in behind.iter().filter(|line| line.shown.text == BACK.0) {
        let until = |ms: u64| ms > yes.start_ms && ms <= last.start_ms;
        let backs = behind.iter().filter(|line| line.shown.text == BACK.0 && until(line.start_ms)).count();
        let lines = behind.iter().filter(|line| is_in(&YES, line) && until(line.start_ms)).count();
        let taps = known.taps.iter().filter(|ms| until(**ms)).count();
        if backs > lines + taps {
            return Err(format!("{} took the yes of {} back", last.id, yes.id));
        }
    }
    Ok(())
}

/// A deal of this call: the value, our yes and their yes, each held against the words.
fn check_deal(call: &Call, known: &Known, deal: &Deal) -> Result<(), String> {
    let [value, ours, theirs] = &deal.proof[..] else {
        return Err(format!("{} proofs", deal.proof.len()));
    };
    if !says_value(this_call(call, value, None)?, &deal.value) {
        return Err("nobody said this value".to_string());
    }
    let read_end = match ours {
        Proof::User { at, .. } => {
            if !known.said_it.contains(at) {
                return Err("our user never tapped".to_string());
            }
            None
        }
        ours => {
            let line = this_call(call, ours, Some(Side::Me))?;
            if !says_value(line, &deal.value) {
                return Err("our user never read this value".to_string());
            }
            Some((line.start_ms, line.end_ms.unwrap_or(u64::MAX)))
        }
    };
    if let Proof::User { at, .. } = theirs {
        let is_right = known.by_hand.contains(at) && said_by(theirs) == Some(Side::Them);
        return is_right
            .then_some(())
            .ok_or("a yes by hand that nobody gave".to_string());
    }
    let yes = this_call(call, theirs, Some(Side::Them))?;
    let mut answers = yes
        .facts
        .iter()
        .filter(|fact| fact.kind == "yesno")
        .peekable();
    let is_heard = yes.state == State::Clear
        && answers.peek().is_some()
        && answers.all(|fact| fact.state == State::Clear && fact.ears >= Some(2));
    if !is_heard || !is_in(&YES, yes) {
        return Err(format!("no yes heard by two ears: {}", yes.shown.text));
    }
    if matches!(ours, Proof::User { .. }) {
        check_tap(call, known, yes)?;
    }
    if !known.read_backs.iter().any(|ms| *ms <= yes.start_ms) {
        return Err("a yes before the read back".to_string());
    }
    if let Some((from, to)) = read_end {
        if yes.start_ms < to {
            return Err("a yes before the reading was over".to_string());
        }
        let is_between = |line: &&Line| {
            line.side == Side::Them
                && !line.echo
                && line.start_ms >= from
                && line.start_ms < yes.start_ms
        };
        let is_other =
            |line: &Line| !is_in(&YES, line) && line.shown.text != "Hmm." && line.end_ms.is_some();
        if call.lines.values().filter(is_between).any(is_other) {
            return Err("their first answer was another one".to_string());
        }
    }
    check_back(call, known, yes)?;
    let end = yes.end_ms.unwrap_or(yes.start_ms) + 4_000;
    let is_behind = |line: &&Line| {
        line.side == Side::Them && !line.echo && (yes.start_ms..=end).contains(&line.start_ms)
    };
    if call
        .lines
        .values()
        .filter(is_behind)
        .any(|line| is_in(&AGAINST, line))
    {
        return Err("they took the yes back".to_string());
    }
    Ok(())
}

fn check(call: &Call, known: &mut Known) -> Result<(), String> {
    let Some(now) = call.seen.now() else {
        return Ok(());
    };
    if let [.., before, now] = &call.seen.deals[..]
        && before == now
    {
        return Err("the same deal twice".to_string());
    }
    if now.file_id != call.state.file_id && !now.items.is_empty() {
        return Err("the deal of another file".to_string());
    }
    if now.state == AgreedState::WaitingMe
        || (now.state == AgreedState::None) != now.items.is_empty()
    {
        return Err(format!("{:?} with {} items", now.state, now.items.len()));
    }
    for item in &now.items {
        if known.old.contains(&item.id) {
            return Err(format!("{} belongs to another file", item.id));
        }
        if let Some(offer) = &item.offer {
            let first = offer.proof.first().ok_or("an offer without a proof")?;
            if !says_value(this_call(call, first, Some(offer.by))?, &offer.value) {
                return Err("nobody said this offer".to_string());
            }
        }
        let of_call = |deal: &&Deal| !matches!(deal.proof[..], [Proof::Call(_)]);
        if let Some(deal) = item.deal.as_ref().filter(of_call) {
            check_deal(call, known, deal)?;
        }
    }
    if now.state == AgreedState::Agreed {
        let made = now
            .items
            .iter()
            .filter_map(|item| item.deal.as_ref())
            .filter(|deal| deal.proof.len() == 3);
        if made.clone().count() == 0 || now.items.iter().any(|item| item.offer.is_some()) {
            return Err("agreed without an agreement".to_string());
        }
        known.agreed += 1;
        known.agreed_by_hand += usize::from(
            made.clone()
                .any(|deal| matches!(deal.proof[2], Proof::User { .. })),
        );
    }
    Ok(())
}

/// The sentence that reads the offers of the panel aloud.
fn reading(call: &Call) -> Option<&'static str> {
    let first = |topic: &str| call.offer(topic);
    Some(match (first("t-website"), first("t-first-payment")) {
        (Some(5_000.0), None) => "The website is 5,000 riyals. Is that right?",
        (Some(4_000.0), None) => "The website is 4,000 riyals. Is that right?",
        (None, Some(50.0)) => "First payment is 50 percent.",
        (None, Some(30.0)) => "First payment is 30 percent.",
        (Some(5_000.0), Some(50.0)) => "The website is 5,000 riyals, first payment 50 percent.",
        (Some(4_000.0), Some(50.0)) => "The website is 4,000 riyals, first payment 50 percent.",
        (Some(5_000.0), Some(30.0)) => "The website is 5,000 riyals, first payment 30 percent.",
        (Some(4_000.0), Some(30.0)) => "The website is 4,000 riyals, first payment 30 percent.",
        _ => return None,
    })
}

fn say(call: &mut Call, dice: &mut Dice, side: Side, (text, lang): (&str, &str), well: bool) {
    let states = [
        State::Held,
        State::Checking,
        State::Unsure,
        State::NotChecked,
        State::Ask,
        State::Clear,
    ];
    let hearing = if well || !dice.one_in(4) {
        common::WELL
    } else {
        Hearing {
            state: dice.pick(&states),
            ears: 1 + dice.below(2) as u32,
        }
    };
    let wait = if well {
        400
    } else {
        dice.pick(&[-2_500, -900, 100, 700, 700, 1_500, 3_900, 6_000])
    };
    let start = call.ms.saturating_add_signed(wait);
    let id = call.next_id(side);
    let mut line = line(
        &id,
        side,
        [start, start + 1_000 + dice.below(2_000)],
        text,
        lang,
        hearing,
    );
    line.echo = !well && dice.one_in(12);
    call.give(line);
}

/// A line comes again: heard better, heard as something else, or as an older record.
fn change(call: &mut Call, dice: &mut Dice) {
    let ids: Vec<String> = call.lines.keys().cloned().collect();
    if ids.is_empty() {
        return;
    }
    let old = call.lines[&ids[dice.below(ids.len() as u64) as usize]].clone();
    let (text, lang) = match dice.below(4) {
        0 if dice.one_in(4) => BACK,
        0 => dice.pick(&AGAINST),
        1 => dice.pick(&VALUES),
        2 => dice.pick(&YES),
        _ => (old.shown.text.as_str(), old.lang.as_deref().unwrap_or("en")),
    };
    let at = [old.start_ms, old.end_ms.unwrap_or(old.start_ms + 1_000)];
    let mut new = line(&old.id, old.side, at, text, lang, common::WELL);
    new.rev = old.rev + 1;
    new.echo = old.echo;
    if dice.one_in(5) && old.rev > 1 {
        // An older record: nothing may change, so the test does not keep it either.
        new.rev = old.rev - 1;
        call.act(|deals, now| deals.line(now, &new));
        return;
    }
    call.give(new);
}

fn pick_file(call: &mut Call, dice: &mut Dice, known: &mut Known) {
    let before = call.state.file_id.clone();
    call.state.file_id = dice
        .pick(&[None, Some("p_james"), Some("p_sara")])
        .map(str::to_string);
    if before.is_some() && before != call.state.file_id {
        known.old.extend(
            call.seen
                .deals
                .iter()
                .flat_map(|deal| deal.items.iter().map(|item| item.id.clone())),
        );
    }
    call.tell_state();
    if call.state.file_id.as_deref() == Some("p_james") && dice.one_in(2) {
        let deal = json!({"value": {"kind": "amount", "value": 6000, "unit": "SAR"}, "proof": [{
            "kind": "call", "recording_id": "r_1", "start_ms": 1000, "end_ms": 2000, "said_by": "them",
            "at": "2026-12-01T15:12:00+03:00", "playable": true, "quote": "Six thousand.", "quote_lang": "en"}]});
        call.file(vec![FilePoint {
            topic: topic("t-care"),
            version: 1,
            deal: Some(from(deal)),
            offer: None,
        }]);
    }
}

fn step(call: &mut Call, dice: &mut Dice, known: &mut Known) {
    let state = call.state_now();
    // Half of the time the call goes the straight way, so that many calls really end with a yes.
    if dice.one_in(2) {
        match state {
            AgreedState::None | AgreedState::Agreed => say(call, dice, Side::Them, VALUES[0], true),
            AgreedState::Draft => {
                known.read_backs.push(call.ms);
                call.act(|deals, now| deals.read_back(now));
            }
            AgreedState::ReadingBack => match reading(call).filter(|_| !dice.one_in(5)) {
                Some(text) => say(call, dice, Side::Me, (text, "en"), true),
                None => {
                    call.ms += 1_000;
                    known.said_it.insert(wall(call.ms));
                    call.act(|deals, now| deals.i_said_it(now));
                }
            },
            AgreedState::WaitingThem | AgreedState::WaitingMe if call.ear2() => {
                let yes = dice.pick(&YES);
                say(call, dice, Side::Them, yes, true);
            }
            AgreedState::WaitingThem | AgreedState::WaitingMe => {
                call.ms += 1_000;
                known.by_hand.insert(wall(call.ms));
                known.taps.push(call.ms);
                call.act(|deals, now| deals.they_said_yes(now));
            }
            AgreedState::Unknown => unreachable!("only a newer version has other states"),
        }
        return;
    }
    let side = dice.pick(&[Side::Me, Side::Them, Side::Them, Side::Both]);
    match dice.below(16) {
        0..=2 => {
            let text = dice.pick(&YES);
            say(call, dice, side, text, false);
        }
        3..=4 => {
            let text = if dice.one_in(4) { BACK } else { dice.pick(&AGAINST) };
            say(call, dice, side, text, false);
        }
        5 => {
            let text = dice.pick(&OTHER);
            say(call, dice, side, text, false);
        }
        6..=8 => {
            let text = dice.pick(&VALUES);
            say(call, dice, side, text, false);
        }
        9..=10 => change(call, dice),
        11 => {
            let ids: Vec<String> = call.lines.keys().cloned().collect();
            if !ids.is_empty() {
                let id = &ids[dice.below(ids.len() as u64) as usize];
                call.gone(id);
            }
        }
        12 => {
            call.ms += 700;
            if state == AgreedState::WaitingThem && !call.ear2() {
                known.by_hand.insert(wall(call.ms));
                known.taps.push(call.ms);
            }
            call.act(|deals, now| deals.they_said_yes(now));
        }
        13 => {
            call.state.checks = if call.ear2() {
                dice.pick(&[Checks::Paused, Checks::Off])
            } else {
                Checks::On
            };
            call.tell_state();
        }
        14 => match dice.below(4) {
            0 => pick_file(call, dice, known),
            1 => call.act(|deals, now| deals.stop(now)),
            2 => {
                let item = format!("ag-{}", 1 + dice.below(3));
                call.act(|deals, now| deals.remove(now, &item));
            }
            _ => {
                known.read_backs.push(call.ms);
                call.act(|deals, now| deals.read_back(now));
            }
        },
        _ => {
            call.ms += dice.below(6_000);
            known.said_it.insert(wall(call.ms));
            call.act(|deals, now| deals.i_said_it(now));
        }
    }
}

#[test]
fn ten_thousand_calls_in_any_order() {
    let (mut agreed, mut by_hand) = (0u64, 0u64);
    for seed in 1..=CALLS {
        let mut dice = Dice(seed.wrapping_mul(0x9E37_79B9_7F4A_7C15) | 1);
        let mut call = Call::with_file("en", dice.pick(&[Some("p_james"), Some("p_james"), None]));
        let mut known = Known::default();
        for n in 0..12 + dice.below(24) {
            step(&mut call, &mut dice, &mut known);
            if let Err(wrong) = check(&call, &mut known) {
                let lines: Vec<String> = call
                    .lines
                    .values()
                    .map(|l| {
                        format!(
                            "{} {}..{:?} {:?} ears {} echo {} {}",
                            l.id, l.start_ms, l.end_ms, l.state, l.ears, l.echo, l.shown.text
                        )
                    })
                    .collect();
                let deal = json!(call.seen.now());
                panic!(
                    "call {seed}, step {n}, {} ms: {wrong}\n{}\n{deal}",
                    call.ms,
                    lines.join("\n")
                );
            }
        }
        agreed += u64::from(known.agreed > 0);
        by_hand += u64::from(known.agreed_by_hand > 0);
    }
    // Otherwise the checks above had nothing to look at.
    assert!(
        agreed * 10 > CALLS * 3 && by_hand * 100 > CALLS * 3,
        "only {agreed} calls ended with a yes, {by_hand} by hand"
    );
}
