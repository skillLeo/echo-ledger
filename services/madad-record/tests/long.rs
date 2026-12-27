//! Three hours with two sides that hardly ever stop, in virtual time: how much the record holds, how long one input
//! takes, and what a reader gets who comes late.
//!
//! The limits of time hold for an optimised build: `cargo test --release --test long`. Without `--release` the call is
//! shorter, and only what does not depend on the build is looked at. `MADAD_MINUTES=30` makes a call of 30 minutes, and
//! `MADAD_SEED=7` another call.

mod support;

use std::alloc::{GlobalAlloc, Layout, System};
use std::cell::Cell;
use std::collections::{BTreeMap, VecDeque};
use std::sync::Arc;
use std::sync::atomic::{AtomicI64, Ordering};

use madad_record::input::{Input, Translates};
use madad_record::output::{Message, Out};
use madad_record::record::Side;
use madad_record::{Keeper, Now, Settings};

use support::judge::{Judge, Setting};
use support::made_up::{Ear2Says, Ends, Others, Talk, Uses, holes, is_over, kinds, sentences};
use support::random::{Random, number};
use support::reader::Reader;
use support::run::{Relay, What, facts_are_read, snapshot};
use support::saved::{Clock, Envelope, START, Sent, a_state};

/// Counts the memory that is taken inside `held`, and only that: what the harness keeps does not count.
struct Counting;

thread_local! {
    static HELD: Cell<bool> = const { Cell::new(false) };
}
static BYTES: AtomicI64 = AtomicI64::new(0);

/// The memory of a computer comes in pieces of 16 bytes.
fn count(layout: Layout, sign: i64) {
    if HELD.try_with(Cell::get).unwrap_or(false) {
        BYTES.fetch_add(sign * layout.size().next_multiple_of(16) as i64, Ordering::Relaxed);
    }
}

unsafe impl GlobalAlloc for Counting {
    unsafe fn alloc(&self, layout: Layout) -> *mut u8 {
        count(layout, 1);
        unsafe { System.alloc(layout) }
    }
    unsafe fn dealloc(&self, at: *mut u8, layout: Layout) {
        count(layout, -1);
        unsafe { System.dealloc(at, layout) }
    }
}

#[global_allocator]
static MEMORY: Counting = Counting;

fn held<T>(work: impl FnOnce() -> T) -> T {
    HELD.set(true);
    let done = work();
    HELD.set(false);
    done
}

/// The time this thread has worked, in ns: on a busy computer the clock on the wall says nothing about the code.
#[cfg(any(target_os = "macos", target_os = "linux"))]
fn worked() -> u64 {
    #[repr(C)]
    struct Time {
        s: i64,
        ns: i64,
    }
    unsafe extern "C" {
        fn clock_gettime(clock: i32, time: *mut Time) -> i32;
    }
    let mut time = Time { s: 0, ns: 0 };
    let this_thread = if cfg!(target_os = "macos") { 16 } else { 3 };
    // SAFETY: `time` has the shape of a `timespec` on these two systems, and the call writes nothing else.
    let done = unsafe { clock_gettime(this_thread, &raw mut time) };
    assert_eq!(done, 0, "this thread has a clock");
    time.s as u64 * 1_000_000_000 + time.ns as u64
}

#[cfg(not(any(target_os = "macos", target_os = "linux")))]
fn worked() -> u64 {
    static BEGUN: std::sync::LazyLock<std::time::Instant> = std::sync::LazyLock::new(std::time::Instant::now);
    BEGUN.elapsed().as_nanos() as u64
}

const MINUTE: u64 = 60_000;

struct Late {
    from: String,
    reader: Reader,
    all: bool,
}

struct Call {
    keeper: Keeper,
    t: u64,
    /// The recording is over and stands here.
    stands: Option<u64>,
    talk: Talk,
    others: Others,
    queue: BTreeMap<(u64, u64), Input>,
    count: u64,
    /// When each side has finished what it says, and how many lines it said.
    free: [u64; 2],
    lines: u64,
    random: Random,
    /// The one who is there from the start.
    seen: Reader,
    judge: Judge,
    late: Vec<Late>,
    /// The messages of the last two minutes.
    recent: VecDeque<(u64, u64, Arc<str>)>,
    /// How long each input and each tick took, in ns.
    took: Vec<u32>,
    wrong: Vec<String>,
}

impl Call {
    /// `every_line`: a model translates every finished line of it.
    fn begin(seed: u64, every_line: bool) -> Self {
        let talk = Talk::new("ar", "en");
        let state = held(|| a_state("ar", "en"));
        let (keeper, first) = held(|| Keeper::new("c_long", Now { steady_ms: START, rec_ms: 0 }, state, Settings { hear_all_of_me: true }));
        let mut setting = Setting::of(Clock::default());
        setting.facts_read = facts_are_read();
        let mut call = Call {
            keeper,
            t: 0,
            stands: None,
            others: Others::new(talk.ids.clone(), BTreeMap::new(), 7, "c_long"),
            talk,
            queue: BTreeMap::new(),
            count: 0,
            free: [1_000, 2_500],
            lines: 0,
            random: Random::new(seed),
            seen: Reader::default(),
            judge: Judge::new(setting),
            late: Vec::new(),
            recent: VecDeque::new(),
            took: Vec::with_capacity(1 << 18),
            wrong: Vec::new(),
        };
        call.give(first);
        if every_line {
            call.call(|keeper, now| keeper.take(now, Input::Translates(Translates { every_line, within_ms: None })));
        }
        call.moves();
        call
    }

    fn now(&self) -> Now {
        Now { steady_ms: START + self.t, rec_ms: self.stands.unwrap_or(self.t) }
    }

    /// What was made up last goes into the queue.
    fn moves(&mut self) {
        for one in std::mem::take(&mut self.talk.moves) {
            let What::In(input) = one.what else { continue };
            self.count += 1;
            self.queue.insert((one.at, self.count), input);
        }
        self.others.ids.lines.append(&mut self.talk.ids.lines);
        self.others.ids.facts.append(&mut self.talk.ids.facts);
        self.others.translations.append(&mut self.talk.translations);
    }

    /// The next line of a side, with what the ears and the checks say about it.
    fn say(&mut self, mine: usize) {
        let random = &mut self.random;
        let start = self.free[mine] + random.from(350, 1_100);
        let sentence = random.from(0, sentences() as u64 - 1) as usize;
        let uses: Uses = (0..holes(sentence)).map(|_| (random.from(0, kinds() as u64 - 1) as usize, random.from(0, 1) as usize)).collect();
        let facts = uses.len();
        let said = self.talk.say([Side::Them, Side::Me][mine], start, sentence, uses, random.from(230, 420), random.chance(70));
        self.free[mine] = said.end_ms;
        self.lines += 1;
        let ear2: Vec<Ear2Says> = (0..facts)
            .map(|_| match random.from(0, 9) {
                0 => Ear2Says::Other,
                1 => Ear2Says::Quiet,
                _ => Ear2Says::Same,
            })
            .collect();
        let after = random.from(650, 1_250);
        self.talk.settle(&said, after, &ear2);
        for (k, says) in ear2.iter().enumerate() {
            let at = said.end_ms + after + random.from(100, 1_200);
            match says {
                Ear2Says::Same if random.chance(7) => {
                    let id = self.lines * 10 + k as u64;
                    self.talk.help(&said, k, at, id, *random.one_of(&[1, 2, 3, 4, 5]));
                    self.talk.card_gone(at + random.from(3_000, 15_000), id, madad_record::input::Reason::Expired);
                }
                Ear2Says::Same => {}
                Ear2Says::Quiet => self.talk.listen(&said, k, at, 0, Ends::With(said.uses[k].1)),
                Ear2Says::Other => {
                    let ends = *random.one_of(&[Ends::With(0), Ends::With(1), Ends::Open, Ends::Never]);
                    self.talk.listen(&said, k, at, random.from(1, 3) as u32, ends);
                }
            }
        }
        self.moves();
    }

    fn call(&mut self, work: impl FnOnce(&mut Keeper, Now) -> Vec<Out>) {
        let now = self.now();
        let before = worked();
        let outs = held(|| work(&mut self.keeper, now));
        self.took.push((worked() - before) as u32);
        self.give(outs);
    }

    fn give(&mut self, outs: Vec<Out>) {
        for out in &outs {
            match out {
                Out::Send(message) => {
                    let sent = Sent::new(START + self.t, message.json.as_ref().into());
                    self.judge.next(&sent);
                    if let Some(envelope) = &sent.message {
                        self.see(envelope);
                    }
                    self.recent.push_back((self.t, message.seq, sent.text));
                    while self.recent.front().is_some_and(|first| first.0 + 2 * MINUTE < self.t) {
                        self.recent.pop_front();
                    }
                }
                Out::Do(job) => {
                    for (after, input) in self.others.answer(job, &self.seen) {
                        self.count += 1;
                        self.queue.insert((self.t + after, self.count), input);
                    }
                }
            }
        }
        // It was made inside, so it is counted when it goes.
        held(|| drop(outs));
    }

    fn see(&mut self, envelope: &Envelope) {
        self.seen.take(envelope);
        for late in &mut self.late {
            late.reader.take(envelope);
        }
        self.others.see(envelope);
    }

    /// Everything that happens until then.
    fn until(&mut self, t: u64) {
        loop {
            // The next line is there before anything of it happens.
            let first = usize::from(self.free[1] < self.free[0]);
            let next = self.queue.first_key_value().map(|((at, _), _)| *at);
            if self.free[first] < t && next.is_none_or(|next| next > self.free[first]) {
                self.say(first);
                continue;
            }
            let due = self.keeper.next_ms().map(|due| (due - START).max(self.t));
            match (due, next) {
                (Some(due), next) if due <= t && next.is_none_or(|next| due <= next) => {
                    self.t = due;
                    self.call(|keeper, now| keeper.tick(now));
                    let again = self.keeper.next_ms();
                    assert!(again.is_none_or(|again| again > START + due), "a tick is due again at once");
                }
                (_, Some(next)) if next <= t => {
                    self.t = self.t.max(next);
                    let (_, input) = self.queue.pop_first().expect("an input");
                    let input = self.others.fit(input, &self.seen);
                    // The keeper gets memory of its own, so what it keeps of it counts, and what it drops does not.
                    let input = held(|| input.clone());
                    let is_over = matches!(&input, Input::Call(fields) if fields.contains_key("state"));
                    self.call(|keeper, now| keeper.take(now, input));
                    // This call changes its state only once: when it is over.
                    if is_over && self.stands.is_none() {
                        self.stands = Some(self.t);
                    }
                }
                _ => break,
            }
        }
        self.t = t;
    }

    /// A reader comes now and wants at most so many lines. Gives how long the snapshot took, in ms.
    fn reader(&mut self, lines: Option<usize>) -> f64 {
        let once = || {
            let before = worked();
            let parts = held(|| self.keeper.catch_up(None, lines));
            ((worked() - before) as f64 / 1e6, parts)
        };
        // On a busy computer one time says little, so the best of three counts.
        let (mut ms, parts) = once();
        for _ in 0..2 {
            let (again, same) = once();
            held(|| drop(same));
            ms = ms.min(again);
        }
        self.wrong.extend(snapshot(&parts, &self.seen, lines).iter().map(|broken| format!("minute {}: {broken}", self.t / MINUTE)));
        let mut reader = Reader::default();
        for part in &parts {
            reader.take(&serde_json::from_str(&part.json).expect("a message"));
        }
        held(|| drop(parts));
        self.late.push(Late { from: format!("minute {}, lines {lines:?}", self.t / MINUTE), reader, all: lines.is_none() });
        ms
    }

    /// The last minute again, as a reader wants it who was away for so long.
    fn replay(&mut self) {
        let Some(k) = self.recent.iter().position(|one| one.0 + MINUTE >= self.t) else { return };
        let from = self.recent[k].1;
        let again: Vec<Message> = held(|| self.keeper.catch_up(Some(from), None));
        let same = again.iter().map(|message| &*message.json).eq(self.recent.iter().skip(k).map(|one| &*one.2));
        if !same {
            let what = again.first().map_or("nothing", |first| first.kind);
            self.wrong.push(format!(
                "minute {}: a replay from {from} gives {} messages, first {what}; {} were sent",
                self.t / MINUTE,
                again.len(),
                self.recent.len() - k
            ));
        }
        held(|| drop(again));
    }
}

fn at_percent(took: &[u32], percent: f64) -> f64 {
    let mut sorted = took.to_vec();
    sorted.sort_unstable();
    let k = (sorted.len() as f64 * percent / 100.0).ceil() as usize;
    f64::from(sorted[k.clamp(1, sorted.len()) - 1]) / 1e6
}

/// The lists of names and words belong to the program, not to a call: they are read once, and here a short call reads them. What
/// they hold.
fn lists(seed: u64, every_line: bool) -> i64 {
    let mut call = Call::begin(seed, every_line);
    call.until(2 * MINUTE);
    let keeper = call.keeper;
    held(move || {
        let _gone = keeper;
    });
    BYTES.load(Ordering::Relaxed)
}

/// One after the other: the memory is counted for the whole program.
#[test]
fn three_hours_stay_small_and_fast_and_a_late_reader_misses_nothing() {
    let wrong = [false, true].map(three_hours);
    assert!(wrong.iter().all(Vec::is_empty), "as always, and with a model for every line: {wrong:#?}");
}

fn three_hours(every_line: bool) -> Vec<String> {
    let optimised = !cfg!(debug_assertions);
    let minutes = number("MADAD_MINUTES").unwrap_or(if optimised { 180 } else { 14 });
    let seed = number("MADAD_SEED").unwrap_or(2026);
    println!("long: MADAD_SEED={seed} MADAD_MINUTES={minutes}, a model for every line: {every_line}");
    let lists = lists(seed, every_line);
    println!("the lists of names and words hold {} KB", lists >> 10);
    let mut call = Call::begin(seed, every_line);
    let (mut marks, mut early) = (Vec::new(), 1);
    println!("minute   lines   memory in KB");
    for minute in 1..=minutes {
        call.until(minute * MINUTE);
        let bytes = BYTES.load(Ordering::Relaxed) - lists;
        marks.push((minute, call.lines, bytes));
        if minute % 30 == 0 || [1, 5, 10, minutes].contains(&minute) {
            println!("{minute:>6} {:>7} {:>8}", call.lines, bytes / 1024);
        }
        if minute == 10 {
            early = call.took.len();
        }
        if minute == 10 || minute == minutes / 2 {
            call.reader(None);
        }
        if minute == minutes * 3 / 4 {
            call.reader(Some(200));
        }
        if minute % 10 == 0 {
            call.replay();
        }
    }
    let snapshot_ms = call.reader(None);
    let end = minutes * MINUTE;
    call.free = [u64::MAX - 10_000; 2];
    call.talk.end(end + 100, 4_000);
    call.moves();
    call.until(end + MINUTE);

    let json: usize = call.seen.lines.values().map(|line| serde_json::to_string(line).expect("JSON").len()).sum();
    let lines = call.seen.lines.len().max(1);
    let (all, last) = (&call.took, &call.took[call.took.len() - early.min(call.took.len())..]);
    println!("{} lines, {} messages, {} inputs and ticks; a finished line is {} bytes of JSON", lines, call.seen.last, all.len(), json / lines);
    println!(
        "one input: half under {:.3} ms, 99.9 of 100 under {:.3} ms, the slowest {:.3} ms",
        at_percent(all, 50.0),
        at_percent(all, 99.9),
        at_percent(all, 100.0)
    );
    println!("in the last ten minutes: half under {:.3} ms, in the first {:.3} ms", at_percent(last, 50.0), at_percent(&all[..early], 50.0));
    println!("a snapshot of all lines at the end: {snapshot_ms:.1} ms");

    let mut wrong = std::mem::take(&mut call.wrong);
    for late in &call.late {
        let differs = late.reader.differs(&call.seen, late.all);
        if !differs.is_empty() {
            wrong.push(format!("the reader of {} ends with another {:?}", late.from, &differs[..differs.len().min(5)]));
        }
    }
    let lost = call.others.ids.lines.len() - call.seen.lines.len().min(call.others.ids.lines.len());
    if !is_over(&call.seen) || lost > 0 {
        wrong.push(format!("{lost} lines never came, or the call never ended"));
    }
    call.judge.end();
    let mut rules: BTreeMap<&str, (usize, String)> = BTreeMap::new();
    for broken in &call.judge.broken {
        rules.entry(broken.rule).or_insert_with(|| (0, broken.to_string())).0 += 1;
    }
    wrong.extend(rules.iter().map(|(rule, (times, first))| format!("{rule}: {times} times, first {first}")));

    // The memory: small, and after ten minutes only finished lines add to it. The lists, once for all calls, are small as well.
    if lists > 10 << 20 {
        wrong.push(format!("the lists of names and words hold {} KB, more than 10 MB", lists >> 10));
    }
    let (_, _, most) = *marks.iter().max_by_key(|mark| mark.2).expect("a minute");
    if most > 20 << 20 {
        wrong.push(format!("the record holds {} KB, more than 20 MB", most >> 10));
    }
    if let Some((_, lines, bytes)) = marks.get(9) {
        // A line in memory is about three times its JSON, and the lists that hold the lines have room for more of them.
        let line = (json / call.seen.lines.len().max(1)) as i64 * 4;
        let worst = marks[9..].iter().find(|mark| mark.2 > bytes + (mark.1 - lines) as i64 * line + (1 << 20));
        if let Some((minute, _, now)) = worst {
            wrong.push(format!(
                "in minute {minute} the record holds {} KB more than after ten minutes, and that is more than its lines",
                (now - bytes) >> 10
            ));
        }
    }
    if optimised {
        let slow = at_percent(all, 99.0);
        if slow > 1.0 {
            wrong.push(format!("one input of a hundred takes {slow:.3} ms"));
        }
        // A machine that does other work too stops for a moment now and then: such a moment is short as well.
        let moment = at_percent(all, 99.9);
        if moment > 5.0 {
            wrong.push(format!("one input of a thousand takes {moment:.3} ms"));
        }
        if snapshot_ms > 50.0 {
            wrong.push(format!("a snapshot takes {snapshot_ms:.1} ms"));
        }
        if at_percent(last, 50.0) > 0.05 + 3.0 * at_percent(&all[..early], 50.0) {
            wrong.push("an input takes longer the longer the call is".into());
        }
    }
    let keeper = call.keeper;
    held(move || {
        let _gone = keeper;
    });
    let left = BYTES.load(Ordering::Relaxed) - lists;
    println!("left when the record is gone: {left} bytes");
    if left > 1 << 20 {
        wrong.push(format!("{left} bytes stay when the record is gone"));
    }
    wrong
}
