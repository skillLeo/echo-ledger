//! Our user picks another person in the middle of a call. Every sentence here is invented.

use madad_file::{Choice, Counts, For, OpenFile};

const ALI: &str = "p_ali";
const SARA: &str = "p_sara";

/// A call with this file open.
fn call_with(file_id: &str) -> OpenFile {
    let mut file = OpenFile::new();
    assert!(!file.ticket(1, Some((file_id, 1))), "nobody is picked yet");
    assert!(file.picked(Some(file_id)));
    file
}

/// Calls `each` with every order of the numbers below `n`.
fn every_order(n: usize, each: &mut impl FnMut(&[usize])) {
    fn go(rest: &mut Vec<usize>, taken: &mut Vec<usize>, each: &mut impl FnMut(&[usize])) {
        if rest.is_empty() {
            return each(taken);
        }
        for i in 0..rest.len() {
            taken.push(rest.remove(i));
            go(rest, taken, each);
            rest.insert(i, taken.pop().unwrap());
        }
    }
    go(&mut (0..n).collect(), &mut Vec::new(), each);
}

// ---- which file is open

enum Says {
    Picked(Option<&'static str>),
    Ticket(u64, Option<(&'static str, u64)>),
    TakenAway,
}
use Says::{Picked, TakenAway, Ticket};

/// What happens, one after the other, and which file is open after each. `true`: it is another choice than before.
fn goes(steps: &[(Says, Option<&str>, bool)]) {
    let mut file = OpenFile::new();
    for (i, (says, open, is_new)) in steps.iter().enumerate() {
        let before = file.choice();
        let changed = match says {
            Picked(id) => file.picked(*id),
            Ticket(n, claims) => file.ticket(*n, *claims),
            TakenAway => file.taken_away(before),
        };
        assert_eq!(file.file_id(), *open, "step {i}");
        assert_eq!((changed, file.choice() != before), (*is_new, *is_new), "step {i}");
    }
}

#[test]
fn a_file_is_open_when_the_app_and_the_ticket_name_it() {
    goes(&[(Ticket(1, Some((ALI, 1))), None, false), (Picked(Some(ALI)), Some(ALI), true)]);
    goes(&[(Picked(Some(ALI)), None, false), (Ticket(1, Some((ALI, 1))), Some(ALI), true)]);
}

#[test]
fn the_first_of_the_two_that_names_another_person_closes_the_old_file() {
    goes(&[(Ticket(1, Some((ALI, 1))), None, false), (Picked(Some(ALI)), Some(ALI), true), (Picked(Some(SARA)), None, true), (Ticket(2, Some((SARA, 2))), Some(SARA), true)]);
    goes(&[(Ticket(1, Some((ALI, 1))), None, false), (Picked(Some(ALI)), Some(ALI), true), (Ticket(2, Some((SARA, 2))), None, true), (Picked(Some(SARA)), Some(SARA), true)]);
}

#[test]
fn what_the_app_said_before_the_change_does_not_bring_the_old_file_back() {
    goes(&[
        (Ticket(1, Some((ALI, 1))), None, false),
        (Picked(Some(ALI)), Some(ALI), true),
        (Ticket(2, Some((SARA, 2))), None, true),
        (Picked(Some(ALI)), None, false),
        (Picked(Some(SARA)), Some(SARA), true),
    ]);
}

#[test]
fn a_ticket_that_was_overtaken_changes_nothing() {
    goes(&[
        (Picked(Some(SARA)), None, false),
        (Ticket(3, Some((SARA, 2))), Some(SARA), true),
        (Ticket(2, Some((ALI, 1))), Some(SARA), false),
        (Ticket(3, Some((ALI, 1))), Some(SARA), false),
    ]);
}

#[test]
fn a_new_ticket_or_a_pause_with_the_same_file_is_no_change() {
    goes(&[
        (Ticket(1, Some((ALI, 1))), None, false),
        (Picked(Some(ALI)), Some(ALI), true),
        (Ticket(2, Some((ALI, 1))), Some(ALI), false),
        (Picked(Some(ALI)), Some(ALI), false),
    ]);
}

#[test]
fn the_same_person_picked_again_is_another_choice() {
    // The connection was lost while our user picked Sara and then Ali again. Only the number in the ticket tells it.
    goes(&[(Ticket(1, Some((ALI, 1))), None, false), (Picked(Some(ALI)), Some(ALI), true), (Ticket(3, Some((ALI, 3))), Some(ALI), true)]);
}

#[test]
fn no_file_is_a_choice_too() {
    goes(&[
        (Picked(None), None, false),
        (Ticket(1, Some((ALI, 1))), None, false),
        (Picked(Some(ALI)), Some(ALI), true),
        (Picked(None), None, true),
        (Ticket(2, None), None, false),
    ]);
}

#[test]
fn a_file_the_server_took_away_comes_back_only_with_a_newer_ticket() {
    goes(&[
        (Ticket(4, Some((ALI, 1))), None, false),
        (Picked(Some(ALI)), Some(ALI), true),
        (TakenAway, None, true),
        (Picked(Some(ALI)), None, false),
        (Ticket(4, Some((ALI, 1))), None, false),
        (Ticket(5, Some((ALI, 1))), Some(ALI), true),
    ]);
}

#[test]
fn a_late_no_to_the_old_file_does_not_close_the_new_one() {
    let mut file = call_with(ALI);
    let asked_for_ali = file.choice();
    assert!(file.picked(Some(SARA)));
    assert!(file.ticket(2, Some((SARA, 2))));
    assert!(!file.taken_away(asked_for_ali));
    assert_eq!((file.file_id(), file.counts()), (Some(SARA), Counts { changes: 3, late: 1 }));
    assert!(file.taken_away(file.choice()));
    assert_eq!(file.file_id(), None);
}

// ---- what was made for a file

#[test]
fn five_answers_in_every_order_around_the_change() {
    for changes_before in 0..=5 {
        every_order(5, &mut |order| {
            let mut file = call_with(ALI);
            let mut on_the_way: Vec<Option<For<usize>>> = (0..5).map(|i| Some(file.choice().with(i))).collect();
            for (came, &i) in order.iter().enumerate() {
                if came == changes_before {
                    assert!(file.picked(Some(SARA)));
                }
                let shown = file.open(on_the_way[i].take().unwrap());
                assert_eq!(shown, (came < changes_before).then_some(i), "{order:?}, the change before {changes_before}");
            }
            assert_eq!(file.counts().late, 5 - changes_before as u64);
        });
    }
}

#[test]
fn of_ali_sara_ali_only_the_last_choice_counts() {
    every_order(6, &mut |order| {
        let mut file = OpenFile::new();
        let mut on_the_way = Vec::new();
        for (choice, id) in [ALI, SARA, ALI].into_iter().enumerate() {
            let _ = file.picked(Some(id));
            let _ = file.ticket(choice as u64 + 1, Some((id, choice as u64 + 1)));
            assert_eq!(file.file_id(), Some(id));
            on_the_way.extend([Some(file.choice().with(choice)), Some(file.choice().with(choice))]);
        }
        let shown: Vec<usize> = order.iter().filter_map(|&i| file.open(on_the_way[i].take().unwrap())).collect();
        assert_eq!(shown, [2, 2], "{order:?}");
    });
}

#[test]
fn a_pack_is_read_again_and_again_until_the_change() {
    let mut file = call_with(ALI);
    let pack = file.choice().with("five thousand");
    assert_eq!((file.read(&pack), file.read(&pack)), (Some(&"five thousand"), Some(&"five thousand")));
    assert!(file.picked(Some(SARA)));
    assert_eq!(file.read(&pack), None);
}

#[test]
fn what_was_made_without_a_file_does_not_count_with_one() {
    let mut file = OpenFile::new();
    let made = file.choice().with("no topic is known");
    let _ = file.ticket(1, Some((ALI, 1)));
    assert_eq!(file.read(&made), Some(&"no topic is known"), "nothing has changed yet");
    assert!(file.picked(Some(ALI)));
    assert_eq!(file.open(made), None);
}

#[test]
fn nothing_opens_in_another_call() {
    let ali = call_with(ALI);
    let mut sara = call_with(SARA);
    assert_eq!(sara.open(ali.choice().with("Ali's price")), None);
    assert_eq!(call_with(ALI).open(ali.choice().with("Ali's price")), None, "also not when it is the same person");
}

#[test]
fn what_waits_is_thrown_away_and_counted() {
    let mut file = call_with(ALI);
    let mut waiting = vec![file.choice().with(1), file.choice().with(2)];
    file.keep(&mut waiting);
    assert_eq!((waiting.len(), file.counts()), (2, Counts { changes: 1, late: 0 }));
    assert!(file.picked(Some(SARA)));
    waiting.push(file.choice().with(3));
    file.keep(&mut waiting);
    assert_eq!((waiting.len(), file.counts()), (1, Counts { changes: 2, late: 2 }));
    assert_eq!(waiting.pop().and_then(|made| file.open(made)), Some(3));
}

#[test]
fn a_log_line_names_nobody() {
    let file = call_with(ALI);
    let made = file.choice().with(String::from("Ali pays five thousand"));
    let line = format!("{file:?} {made:?} {:?} {:?}", file.choice(), file.counts());
    for word in ["ali", "Ali", "five"] {
        assert!(!line.contains(word), "{line}");
    }
}

// ---- two hundred changes in one call

/// Numbers that are the same in every run.
struct Dice(u64);

impl Dice {
    fn below(&mut self, n: usize) -> usize {
        self.0 = self.0.wrapping_mul(6_364_136_223_846_793_005).wrapping_add(1_442_695_040_888_963_407);
        ((self.0 >> 33) as usize) % n
    }
}

/// Text for the screen. `round` says in which round it was made; the call itself does not look at it.
#[derive(Clone, Debug, PartialEq)]
struct Message {
    round: usize,
}

/// The part of a relay that this is about: requests on their way, a card and a pack that stay, results that wait for the next
/// connection, and lines that have nothing to do with a file.
struct Relay {
    file: OpenFile,
    on_the_way: Vec<For<Message>>,
    card: Option<For<Message>>,
    pack: Option<For<Message>>,
    waiting: Vec<For<Message>>,
    is_connected: bool,
    lines: Vec<usize>,
    screen: Vec<Message>,
}

impl Relay {
    fn changed(&mut self) {
        self.card = None;
        self.pack = None;
        self.file.keep(&mut self.waiting);
    }

    fn answer(&mut self, made: For<Message>, choice: Choice) {
        let Some(message) = self.file.open(made) else { return };
        assert_eq!(choice, self.file.choice());
        if self.is_connected {
            self.screen.push(message.clone());
        } else {
            self.waiting.push(self.file.choice().with(message.clone()));
        }
        self.card = Some(self.file.choice().with(message));
    }

    /// Everything a window gets when it connects again.
    fn connects(&mut self) {
        self.is_connected = true;
        let waiting: Vec<_> = self.waiting.drain(..).collect();
        for made in waiting {
            self.screen.extend(self.file.open(made));
        }
        self.screen.extend([&self.card, &self.pack].into_iter().flatten().filter_map(|made| self.file.read(made)).cloned());
    }
}

#[test]
fn two_hundred_changes_with_five_requests_on_the_way() {
    let mut dice = Dice(20_261_225);
    let mut relay = Relay {
        file: OpenFile::new(),
        on_the_way: Vec::new(),
        card: None,
        pack: None,
        waiting: Vec::new(),
        is_connected: true,
        lines: Vec::new(),
        screen: Vec::new(),
    };
    let (mut lines_said, mut shown) = (0, 0);
    // The round in which the choice that is open now was made.
    let (mut oldest, mut last) = (1, None);
    for round in 1..=200 {
        assert!(round == 1 || relay.on_the_way.len() == 5, "five are on the way at every change");
        // Another person each time, sometimes nobody, sometimes the one of two rounds ago.
        let id = [Some(ALI), Some(SARA), None][(round + dice.below(2)) % 3];
        let claims = id.map(|id| (id, round as u64));
        let first = dice.below(2) == 0;
        let mut changed = if first { relay.file.picked(id) } else { relay.file.ticket(round as u64, claims) };
        if changed {
            relay.changed();
        }
        // Something of the old file comes between the app and the ticket.
        if changed && !relay.on_the_way.is_empty() {
            let made = relay.on_the_way.swap_remove(dice.below(relay.on_the_way.len()));
            let seen = relay.screen.len();
            relay.answer(made, relay.file.choice());
            assert_eq!(relay.screen.len(), seen, "round {round}: between the two");
        }
        changed = if first { relay.file.ticket(round as u64, claims) } else { relay.file.picked(id) };
        if changed {
            relay.changed();
        }
        assert_eq!(relay.file.file_id(), id, "round {round}");
        relay.screen.clear();

        let choice = relay.file.choice();
        relay.on_the_way.extend((0..5).map(|_| choice.with(Message { round })));
        relay.pack = Some(choice.with(Message { round }));
        // All but five of them come, of this round and of older ones, in any order. The connection comes and goes.
        while relay.on_the_way.len() > 5 {
            let made = relay.on_the_way.swap_remove(dice.below(relay.on_the_way.len()));
            relay.answer(made, choice);
            lines_said += 1;
            relay.lines.push(lines_said);
            match dice.below(4) {
                0 => relay.is_connected = false,
                1 => relay.connects(),
                _ => {}
            }
        }
        relay.connects();
        // No file twice in a row is one choice, so what the round before made still counts.
        if id.is_some() || last.is_some() {
            oldest = round;
        }
        last = id;
        assert!(relay.screen.iter().all(|message| message.round >= oldest), "round {round}: {:?}", relay.screen);
        shown += relay.screen.len();
    }
    assert_eq!(relay.lines, (1..=lines_said).collect::<Vec<_>>(), "no line of the call is lost");
    let counts = relay.file.counts();
    assert!(shown > 400 && counts.late > 200 && counts.changes >= 200, "the test did nothing: {shown} {counts:?}");
}
