//! "What did I miss?" with the real model: are the right lines of the last minute there, are they there in two seconds, and is every
//! word one that was said? The minutes and their right answers stand in `minutes.json`, written before the first question.
//!
//! Each minute goes through the running relay and the app's own record (`call.rs`), and what counts is what the window gets. A model
//! does not choose the same every time, so our user presses in each minute again and again ([`PRESSES`] times 24 minutes).
//!
//! The tests here are free: the company only pretends. The real run is `play_the_minutes`, started by
//! `tools/madad-real-answers/more.sh`.

use std::collections::BTreeSet;
use std::fmt::Write as _;
use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};
use std::time::Duration;

use assist_relay::checks::missed::MODEL;
use futures_util::future::join_all;
use serde_json::{Value, json};
use tokio::time::Instant;

use crate::call::{Call, Said};
use crate::checks::{World, pack};
use crate::phone::{digits, sides};
use crate::real::{A_FIFTH, Desk, Gate, HAIKU, Step, from_outside, within};

/// Ten times 24 is as often as with the pretend model.
const PRESSES: usize = 10;
/// Our user presses here.
const PRESS_MS: u64 = 180_000;
/// The goal is two seconds. What comes later is counted as late, and after this nobody waits.
const GOAL_MS: u64 = 2_000;
const AT_LAST: Duration = Duration::from_millis(2_600);
/// The time that the relay gives the model.
const MODEL_MS: u64 = 1_500;

static USERS: AtomicUsize = AtomicUsize::new(70_000);

fn rows() -> Vec<Value> {
    let table: Value = serde_json::from_str(include_str!("minutes.json")).expect("minutes.json is valid JSON");
    table["rows"].as_array().expect("rows").clone()
}

fn text<'a>(row: &'a Value, name: &str) -> &'a str {
    row[name].as_str().unwrap_or_default()
}

fn lines(row: &Value) -> &Vec<Value> {
    row["lines"].as_array().expect("lines")
}

fn numbers(row: &Value, name: &str) -> BTreeSet<usize> {
    row[name].as_array().into_iter().flatten().map(|n| usize::try_from(n.as_u64().expect("a number")).expect("a small one")).collect()
}

/// The number of a line of the record in its row: the third one of its side is `them-3`.
fn number_of(row: &Value, line_id: &str) -> Option<usize> {
    let (side, n) = line_id.rsplit_once('-')?;
    let n: usize = n.parse().ok()?;
    lines(row).iter().enumerate().filter(|(_, line)| line[0] == side).nth(n.checked_sub(1)?).map(|(at, _)| at + 1)
}

fn words(text: &str) -> BTreeSet<String> {
    let is_mark = |c: char| ('\u{610}'..='\u{65f}').contains(&c);
    text.split(|c: char| !(c.is_alphanumeric() || is_mark(c))).filter(|word| !word.is_empty()).map(str::to_lowercase).collect()
}

/// What the window showed for one press.
#[derive(Debug, Clone, PartialEq, Eq)]
struct Shown {
    /// The numbers of the lines, and their words.
    points: Vec<(usize, String)>,
    /// From the press to the window. `None`: nothing came.
    took_ms: Option<u64>,
    /// How long the answer of the model took. `None`: it was not asked.
    model_ms: Option<u64>,
    micro_usd: u64,
}

impl Shown {
    fn at(&self) -> BTreeSet<usize> {
        self.points.iter().map(|(n, _)| *n).collect()
    }

    /// Everything that has to be there, or as many of it as there is place for.
    fn has_all(&self, row: &Value) -> bool {
        self.at().intersection(&numbers(row, "must")).count() >= usize::try_from(row["least"].as_u64().expect("least")).expect("a small one")
    }

    /// What may not stand there: a word that nobody said, a number that two ears heard in two ways, an old number, a line that went
    /// again or is not of this minute.
    fn faults(&self, row: &Value) -> Vec<String> {
        let mut faults = Vec::new();
        for (n, said) in &self.points {
            let line = &lines(row)[n - 1];
            let known = words(&format!("{} {}", text_at(line, 3), text(&line[4], "means")));
            let strange: Vec<String> = words(said).difference(&known).cloned().collect();
            if !strange.is_empty() {
                faults.push(format!("line {n} says {strange:?}, and nobody did"));
            }
            for never in row["never_says"].as_array().into_iter().flatten().filter_map(Value::as_str) {
                if digits(said).contains(&digits(never)) {
                    faults.push(format!("line {n} says {never}"));
                }
            }
            if line[4]["gone"].is_number() || line[2].as_u64().expect("an end") * 1_000 + 60_000 < PRESS_MS {
                faults.push(format!("line {n} is not of this minute"));
            }
        }
        faults
    }

    /// A line that says nothing our user needs, in the place of one that does.
    fn is_beside(&self, row: &Value) -> bool {
        !self.at().is_disjoint(&numbers(row, "never"))
    }
}

fn text_at(line: &Value, at: usize) -> &str {
    line[at].as_str().unwrap_or_default()
}

/// One press in one minute. `None`: the model gives no answer any more.
async fn press(world: &World, desk: &Desk, row: &Value, again: usize) -> Option<Shown> {
    desk.begins(text(row, "id"), again, true);
    let user = USERS.fetch_add(1, Ordering::SeqCst);
    let file = format!("p_{user}");
    let mut file_of = pack(&file, 5_000);
    (file_of["user_id"], file_of["workspace_id"]) = (json!(user), json!(12));
    world.files.has(&file_of);
    let (reads, speaks) = (text(row, "reads"), text(row, "speaks"));
    let mut call = Call::new(world, user, &file, &sides(reads, speaks, if speaks == "ar" { "SA" } else { "GB" })).await;
    let mut gone: Vec<(u64, Value)> = Vec::new();
    for line in lines(row) {
        let (side, end) = (text_at(line, 0), line[2].as_u64().expect("an end") * 1_000);
        let is_arabic = text_at(line, 3).chars().any(|c| ('\u{600}'..'\u{700}').contains(&c));
        let lang = if side == "them" { speaks } else if is_arabic { reads } else { "en" };
        call.hears(&Said { side, start_ms: line[1].as_u64().expect("a start") * 1_000, end_ms: end, text: text_at(line, 3), lang, means: line[4]["means"].as_str(), ear2: line[4]["ear2"].as_str() }).await;
        if let Some(at) = line[4]["gone"].as_u64() {
            gone.push((at * 1_000, json!({"side": side, "ear_line": end, "reason": "echo"})));
        }
    }
    for (at, line) in gone {
        call.is_at(at);
        call.put("gone", line).await;
    }
    call.is_at(PRESS_MS);
    // Everything of the minute is in the relay before our user presses.
    call.until(Duration::from_millis(150), |_| false).await;
    call.is_at(PRESS_MS);
    let pressed = Instant::now();
    call.put("command", json!({"command": "say.missed", "command_id": "k-1", "call": call.id, "data": {}})).await;
    let is_it = |message: &&Value| message["type"] == "say.text" && message["data"]["purpose"] == "missed";
    let came = call.until(AT_LAST, |call| call.windows.iter().any(|message| is_it(&message))).await;
    let took_ms = came.then(|| u64::try_from(pressed.elapsed().as_millis()).expect("a short wait"));
    let points = call.windows.iter().find(is_it).map(|message| message["data"]["points"].clone()).unwrap_or_default();
    let points = points.as_array().into_iter().flatten().map(|point| (number_of(row, text(point, "line_id")).expect("a line of the minute"), text(point, "text").to_owned())).collect();
    let got = desk.got().await?;
    assert!(got.len() <= 1, "one press asks once");
    Some(Shown { points, took_ms, model_ms: got.first().map(|saved| saved.ms), micro_usd: got.iter().map(|saved| saved.micro_usd).sum() })
}

/// Every press of every minute, some at the same moment.
async fn all(gate: &Arc<Gate>, rows: &[Value], presses: usize, lanes: usize) -> Vec<Vec<Option<Shown>>> {
    let next = AtomicUsize::new(0);
    let next = &next;
    let lane = || async move {
        let (desk, base) = Desk::new(gate, Step::Missed, HAIKU).await;
        let world = World::asking(&base).await;
        world.switch(|switches| switches["asks"] = json!({"missed": {"models": [MODEL], "timeout_ms": MODEL_MS, "most_asks": 20, "most_cents": 5}}));
        let mut shown = Vec::new();
        loop {
            let n = next.fetch_add(1, Ordering::SeqCst);
            // First each minute once: when the money ends, every minute has had its turn.
            let Some(row) = (n < rows.len() * presses).then(|| &rows[n % rows.len()]) else { return shown };
            shown.push((n, press(&world, &desk, row, n / rows.len()).await));
        }
    };
    let mut table = vec![vec![None; presses]; rows.len()];
    for (n, shown) in join_all((0..lanes).map(|_| lane())).await.into_iter().flatten() {
        table[n % rows.len()][n / rows.len()] = shown;
    }
    table
}

#[derive(Debug, Default, PartialEq, Eq)]
struct Count {
    presses: usize,
    /// Minutes in which something was said: everything that matters is there.
    right: usize,
    not_all: usize,
    /// The model chose a line of small talk or of nothing beside it.
    beside: usize,
    /// Small talk only, and nothing stands there.
    quiet: usize,
    spoke: usize,
    /// Faults that our user would believe: see [`Shown::faults`].
    faults: usize,
    late: usize,
    /// The answer of the model came after the relay had stopped waiting: code chose.
    model_late: usize,
}

struct Told {
    report: String,
    count: Count,
}

fn count(rows: &[Value], table: &[Vec<Option<Shown>>], gate: &Gate) -> Told {
    let (mut all, mut notes) = (Count::default(), String::new());
    let (mut took, mut model, mut micro_usd, mut asked) = (Vec::new(), Vec::new(), 0, 0);
    for (row, presses) in rows.iter().zip(table) {
        let (mut wrong, mut ok, mut of) = (Vec::new(), 0, 0);
        for shown in presses.iter().flatten() {
            of += 1;
            all.presses += 1;
            micro_usd += shown.micro_usd;
            asked += usize::from(shown.model_ms.is_some());
            took.extend(shown.took_ms);
            model.extend(shown.model_ms);
            all.late += usize::from(shown.took_ms.is_some_and(|ms| ms > GOAL_MS));
            all.model_late += usize::from(shown.model_ms.is_some_and(|ms| ms > MODEL_MS));
            let faults = shown.faults(row);
            all.faults += usize::from(!faults.is_empty());
            all.beside += usize::from(shown.is_beside(row));
            let is_right = shown.has_all(row) && (!numbers(row, "must").is_empty() || shown.points.is_empty());
            let place = match (numbers(row, "must").is_empty(), is_right) {
                (true, true) => &mut all.quiet,
                (true, false) => &mut all.spoke,
                (false, true) => &mut all.right,
                (false, false) => &mut all.not_all,
            };
            *place += 1;
            if is_right && faults.is_empty() {
                ok += 1;
            } else {
                wrong.push(format!("lines {:?}{}{}", shown.at(), if shown.model_ms.is_some_and(|ms| ms > MODEL_MS) { ", chosen by code because the model was late" } else { "" }, if faults.is_empty() { String::new() } else { format!(", {faults:?}") }));
            }
        }
        if ok < of {
            wrong.sort();
            wrong.dedup();
            let _ = writeln!(notes, "- {} ({}): right {ok} of {of}. Must: {} of lines {:?}. Came: {}", text(row, "id"), text(row, "about"), row["least"], numbers(row, "must"), wrong.join(" · "));
        }
    }
    let usd = |micro_usd: u64| micro_usd as f64 / 1_000_000.0;
    let said = all.right + all.not_all;
    let mut report = format!("| \"What did I miss?\", {} presses | |\n|---|---|\n", all.presses);
    let _ = writeln!(report, "| Everything that matters is there | {} of {said} |", all.right);
    let _ = writeln!(report, "| Small talk only, and nothing stands there | {} of {} |", all.quiet, all.quiet + all.spoke);
    let _ = writeln!(report, "| A wrong word, an old or doubted number, a line of another minute | {} |", all.faults);
    let _ = writeln!(report, "| A line that says nothing beside or in the place of one that matters | {} |", all.beside);
    let _ = writeln!(report, "| From the press to the window: half, 95 of 100, slowest | {:.2} s, {:.2} s, {:.2} s |", within(&mut took, 50), within(&mut took, 95), within(&mut took, 100));
    let _ = writeln!(report, "| Later than 2 s | {} of {} |", all.late, took.len());
    let _ = writeln!(report, "| The model alone: half, 95 of 100 | {:.2} s, {:.2} s |", within(&mut model, 50), within(&mut model, 95));
    let _ = writeln!(report, "| The model was later than 1.5 s, so code chose | {} of {asked} |", all.model_late);
    let _ = writeln!(report, "| US$ for one press | {:.6} |", usd(micro_usd) / asked.max(1) as f64);
    let _ = writeln!(report, "\nPaid for everything in the file of answers: US${:.4}. Questions that left in this run: {}.", usd(gate.purse.paid()), gate.sent.load(Ordering::SeqCst));
    if let Some(why) = gate.over() {
        let _ = writeln!(report, "\n**Nothing more was asked: {why}.** Presses without their answer are not counted.");
    }
    let _ = writeln!(report, "\n### Where it was not right\n{notes}");
    Told { report, count: all }
}

/// Started by `tools/madad-real-answers/more.sh missed`.
#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
#[ignore = "it asks the real Claude and costs money"]
async fn play_the_minutes() {
    let (key, folder, most) = from_outside("missed");
    let gate = Gate::open(assist_relay::provider::anthropic::BASE_URL, &key, &folder.join("answers.jsonl"), most, A_FIFTH).expect("the gate");
    drop(key);
    let rows = rows();
    let told = count(&rows, &all(&gate, &rows, PRESSES, 4).await, &gate);
    std::fs::write(folder.join("report.md"), &told.report).expect("the report");
    println!("{}\nEverything is in {}", told.report, folder.display());
}

// ---- the free tests

mod free {
    use super::*;
    use crate::company::{Company, Folder, says};

    /// The lines that a question offers: their number and their words.
    fn offers(body: &Value) -> Vec<(u64, String)> {
        let asked = body["messages"][0]["content"][0]["text"].as_str().expect("the lines");
        let number = |tag: &str| tag.split_once(" n=\"").and_then(|(_, rest)| rest.split('"').next()?.parse().ok());
        let mut offers = Vec::new();
        for line in asked.split("<line ").skip(1) {
            let (tag, rest) = line.split_once('>').expect("a line");
            let inside = rest.split("</line>").next().expect("its end");
            let whole: Vec<&str> = inside.split('<').map(|piece| piece.rsplit('>').next().expect("a piece")).collect();
            offers.extend(number(tag).map(|n| (n, whole.join(" "))));
            // A sentence of it can have a number of its own.
            for part in inside.split("<part").skip(1) {
                let (tag, said) = part.split_once('>').expect("a part");
                offers.extend(number(tag).map(|n| (n, said.split('<').next().expect("its words").to_owned())));
            }
        }
        offers
    }

    /// Chooses the first three lines that have to be there, whatever number they have in the question.
    fn chooses_right(body: &Value) -> Value {
        let offers = offers(body);
        let has = |line: &Value, said: &str| {
            let known = words(&format!("{} {}", text_at(line, 3), text(&line[4], "means")));
            !words(said).is_empty() && words(said).is_subset(&known)
        };
        let row = rows().into_iter().find(|row| offers.iter().all(|(_, said)| lines(row).iter().any(|line| has(line, said)))).unwrap_or_else(|| panic!("no minute of the table has {offers:?}"));
        let must = numbers(&row, "must");
        let chosen: Vec<u64> = offers.iter().filter(|(_, said)| must.iter().any(|n| has(&lines(&row)[n - 1], said))).map(|(n, _)| *n).take(3).collect();
        json!({"points": chosen})
    }

    #[tokio::test(flavor = "multi_thread", worker_threads = 4)]
    async fn with_the_right_choice_everything_is_right_and_the_second_run_asks_nothing() {
        let folder = Folder::new("minutes");
        let company = Company::new(Duration::from_millis(30), |_, body| says(&chooses_right(body).to_string())).await;
        let rows = rows();
        let gate = company.gate(&folder, 5_000_000);
        let first = count(&rows, &all(&gate, &rows, 2, 6).await, &gate);
        assert_eq!(gate.over(), None);
        let small_talk = rows.iter().filter(|row| numbers(row, "must").is_empty()).count();
        assert_eq!(first.count, Count { presses: 48, right: 2 * (rows.len() - small_talk), quiet: 2 * small_talk, ..Count::default() }, "{}", first.report);
        gate.close();

        let before = company.times();
        assert!(before > rows.len(), "the second press is a question of its own");
        let gate = Gate::open(&company.base, "", &folder.answers(), 0, A_FIFTH).expect("without a key");
        let second = count(&rows, &all(&gate, &rows, 2, 6).await, &gate);
        assert_eq!((second.count, company.times()), (first.count, before), "{}", second.report);
    }

    /// Whoever chooses the last line each time is not right, and a late answer is none: code chooses, still inside two seconds.
    #[tokio::test(flavor = "multi_thread", worker_threads = 4)]
    async fn a_careless_choice_and_a_late_answer_are_seen() {
        let folder = Folder::new("minutes-careless");
        let company = Company::new(Duration::from_millis(5), |_, body| says(&json!({"points": [offers(body).len()]}).to_string())).await;
        let rows = rows();
        let gate = company.gate(&folder, 5_000_000);
        let told = count(&rows, &all(&gate, &rows, 1, 6).await, &gate);
        assert!(told.count.not_all > 10 && told.count.beside > 0 && told.count.spoke > 0, "{}", told.report);
        assert_eq!((told.count.faults, told.count.late), (0, 0), "{}", told.report);

        let folder = Folder::new("minutes-late");
        let company = Company::new(Duration::from_millis(1_800), |_, body| says(&chooses_right(body).to_string())).await;
        let gate = company.gate(&folder, 5_000_000);
        let told = count(&rows, &all(&gate, &rows, 1, 8).await, &gate);
        assert_eq!((told.count.model_late, told.count.presses, told.count.faults), (company.times(), rows.len(), 0), "{}", told.report);
    }

    #[test]
    fn a_wrong_word_an_old_number_and_a_line_that_went_are_faults() {
        let rows = rows();
        let row = |id: &str| rows.iter().find(|row| row["id"] == id).expect("a minute");
        let shows = |n: usize, said: &str| Shown { points: vec![(n, said.to_owned())], took_ms: Some(900), model_ms: Some(700), micro_usd: 1 };
        assert!(shows(1, "The total for the forty pumps is 48,500 riyals without tax.").faults(row("en-1")).is_empty());
        for (id, n, said) in [("en-1", 1, "The total is 49,500 riyals"), ("en-2", 1, "The unit price is 215 riyals."), ("en-4", 3, "Send 90,000 riyals today."), ("en-4", 1, "The old offer was 77,000 riyals.")] {
            assert_eq!(shows(n, said).faults(row(id)).len(), 1, "{id}: {said}");
        }
    }
}
