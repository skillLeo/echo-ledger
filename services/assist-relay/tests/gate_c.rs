//! The cards of Madad, counted (gate C): a set of short talks that somebody wrote who has not seen the checks, half of them with a
//! planted problem and half that only look like one, played through the running relay and the app's own record. Both ears only
//! pretend, and hear the same.
//!
//! Three times, so that everybody sees who finds what: without a model, with a first look that makes no mistake, and with the real
//! one. The real run is `play_the_set`, started by `tools/madad-gate-c/run.sh`. Only numbers and the ids of rows are printed, because the
//! set may be a closed one. What came stands in the folder of the answers, outside of the project.

#[path = "../../madad-checks/tests/cases/mod.rs"]
mod cases;
mod checks;
mod common;
mod gate;
mod hearing;
mod phone;
mod real;
#[path = "../../madad-checks/tests/talk/mod.rs"]
mod talk;

use std::collections::{BTreeMap, BTreeSet};
use std::fmt::Write as _;
use std::path::Path;
use std::sync::atomic::{AtomicUsize, Ordering};
use std::sync::Arc;
use std::time::Duration;

use cases::text;
use checks::World;
use futures_util::future::join_all;
use gate::{Came, Judged, KINDS, LANGS, Set, lines, list, right_look, strange_numbers};
use phone::{AT_LAST, Phone, is_private_card, sides, tells};
use real::{A_FIFTH, Claude, Gate, Lane, Looks, SONNET, Saved, Step, TODAY, within};
use serde_json::{Value, json};
use tokio::time::Instant;

#[derive(Clone, Copy, PartialEq, Eq, Debug)]
enum Who {
    /// The company is down.
    Nobody,
    /// The first look of the sheet.
    Sheet,
    /// The same with every word of the sheet as it stands there ([`right_look`]).
    Literal,
    Real,
}

/// The sentences to say.
#[derive(Clone, Copy, PartialEq, Eq, Debug)]
enum Writes {
    Nothing,
    /// The ready ones of the code, as people have them in the first version: at each card, and more with "Say it another way".
    Ready,
    /// The one of the model at each card.
    AtCards,
    /// And our user presses "Help me" behind the last line, which people cannot today.
    AndHelp,
}

#[derive(Clone, Copy)]
struct How {
    looks: Who,
    writes: Writes,
    /// Who takes the first look, when it is a real one.
    by: Claude,
    /// An answer takes as long as it really took.
    is_live: bool,
}

struct Played {
    cards: Vec<Came>,
    says: Vec<Value>,
    got: Vec<(Arc<Saved>, Value)>,
    /// A number of our user's own rules was somewhere else than on their private card.
    leaks: usize,
}

/// So long nobody asks, and then nobody will.
const QUIET: Duration = Duration::from_millis(200);
/// By then the relay has asked about a line, when it asks at all.
const ASKS: Duration = Duration::from_millis(900);
/// So often our user presses "Say it another way" at the end of a talk with a card.
const ANOTHER: usize = 4;
/// So often a talk is played until every answer came out of the file.
const PLAYS: usize = 12;
static USERS: AtomicUsize = AtomicUsize::new(70_000);

async fn quiet(phone: &mut Phone, lane: &Lane, before: usize) {
    phone.until(ASKS, |_| lane.begun() > before).await;
    let began = Instant::now();
    phone.until(AT_LAST, |_| began.elapsed() >= QUIET && lane.is_quiet(QUIET)).await;
}

async fn once(set: &Set, world: &World, lane: &Lane, row: &Value, how: How) -> Played {
    let own = set.own(row);
    let user = std::iter::repeat_with(|| USERS.fetch_add(1, Ordering::SeqCst)).find(|user| own.iter().all(|own| !tells(&json!(user.to_string()), *own))).expect("a number");
    let mut pack = set.pack(row);
    (pack["user_id"], pack["workspace_id"], pack["file_id"]) = (json!(user), json!(12), json!(format!("p_{user}")));
    world.files.has(&pack);
    let (read, country) = match text(row, "speak") {
        "ar" => ("ur", "SA"),
        "ur" => ("en", "GB"),
        _ => ("ur", "GB"),
    };
    let mut sides = sides(read, text(row, "speak"), country);
    sides["them"]["name"] = json!(set.person(row));
    let mut phone = Phone::new(world, user, text(&pack, "file_id"), &sides).await;
    let mut cards: Vec<Came> = Vec::new();
    let mut seen = 0;
    let mut look_at = |phone: &Phone, after: u64| {
        for message in phone.windows[seen..].iter().filter(|message| message["type"] == "check.card") {
            let card = message["data"]["card"].clone();
            // A card that says something else at the same line has only grown. Later on it is one more for the person who reads it.
            match cards.iter_mut().rfind(|known| known.card["id"] == card["id"]) {
                Some(known) if known.after == after || known.card["vars"] == card["vars"] => known.card = card,
                _ => cards.push(Came { after, card }),
            }
        }
        seen = phone.windows.len();
    };
    for (n, line) in lines(row).iter().enumerate() {
        let before = lane.begun();
        phone.line(text(line, "side"), text(line, "text"), text(row, "speak")).await;
        quiet(&mut phone, lane, before).await;
        look_at(&phone, n as u64 + 1);
    }
    for again in 0..if how.writes == Writes::Ready { ANOTHER } else { 0 } {
        let Some(id) = phone.says().last().map(|say| say["id"].clone()) else { break };
        let before = phone.says().len();
        phone.put("command", json!({"command": "say.another", "command_id": format!("k-{again}"), "call": phone.call, "data": {"id": id}})).await;
        phone.until(ASKS, |phone| phone.says().len() > before).await;
        look_at(&phone, lines(row).len() as u64);
    }
    if how.writes == Writes::AndHelp {
        let before = lane.begun();
        phone.put("command", json!({"command": "say.ask", "command_id": "k-1", "call": phone.call, "data": {"text": ""}})).await;
        quiet(&mut phone, lane, before).await;
        look_at(&phone, lines(row).len() as u64);
    }
    let all = || phone.windows.iter().chain(&phone.relay);
    let leaks = all().filter(|message| !is_private_card(message) && own.iter().any(|own| tells(message, *own))).count();
    Played { cards, says: phone.says().into_iter().cloned().collect(), got: lane.got(), leaks }
}

/// Every row, on `lanes` lanes at the same moment. `None`: not all of its answers came.
async fn all(gate: &Arc<Gate>, set: &Arc<Set>, rows: &[Value], how: How, lanes: usize) -> Vec<Option<Played>> {
    let next = AtomicUsize::new(0);
    let next = &next;
    let lane = || async move {
        let (lane, base) = Lane::new(gate).await;
        // The sheet has the right cards of every check. The real answers are counted with those that people see.
        let world = if how.looks == Who::Sheet { World::asking_with_days_off(&base).await } else { World::asking(&base).await };
        if how.writes == Writes::Ready {
            // Without a kind that answers the window has no button for another one. This one is for the web, which is switched off.
            world.switch(|rows| rows["asks"]["answer"] = json!({"models": ["claude-opus-5-5"], "timeout_ms": 6_000, "most_asks": 10, "most_cents": 45}));
        } else if how.writes != Writes::Nothing {
            world.switch(|rows| rows["asks"]["sentence"] = json!({"models": [assist_relay::checks::say::MODEL], "timeout_ms": 1_500, "most_asks": 1_000, "most_cents": 100}));
        } else if std::env::var("GATE_KEEPS_LINES").is_ok_and(|word| word == "yes") {
            world.switch(|rows| rows["asks"]["first_look"]["keeps_lines"] = json!(true));
        }
        let mut played = Vec::new();
        loop {
            let n = next.fetch_add(1, Ordering::SeqCst);
            let Some(row) = rows.get(n) else { return played };
            let mut came = None;
            for _ in 0..PLAYS {
                let (of, its) = (set.clone(), row.clone());
                let looks = match how.looks {
                    Who::Sheet | Who::Literal => Looks::Right(Arc::new(move |asked| right_look(&of, &its, asked, how.looks == Who::Literal))),
                    Who::Nobody | Who::Real => Looks::By(how.by),
                };
                lane.begins(text(row, "id"), looks, matches!(how.writes, Writes::AtCards | Writes::AndHelp).then_some(TODAY), how.is_live, &set.own(row));
                let now = once(set, &world, &lane, row, how).await;
                if how.looks != Who::Nobody && lane.failed() > 0 {
                    break;
                }
                if how.looks == Who::Nobody || lane.anew() == 0 {
                    came = Some(now);
                    break;
                }
            }
            played.push((n, came));
        }
    };
    let mut played: Vec<(usize, Option<Played>)> = join_all((0..lanes).map(|_| lane())).await.into_iter().flatten().collect();
    played.sort_by_key(|(n, _)| *n);
    played.into_iter().map(|(_, played)| played).collect()
}

// ---- what is counted

#[derive(Default)]
struct Count {
    rows: u32,
    /// Of each kind: planted, and found.
    kinds: BTreeMap<&'static str, (u32, u32)>,
    /// Rows without a problem that had a card.
    spoke: u32,
    harmless: u32,
    wrong: u32,
    explained: u32,
    no_proof: u32,
    other_day: u32,
    leaks: usize,
}

impl Count {
    fn add(&mut self, kind: &'static str, judged: &Judged, leaks: usize) {
        self.rows += 1;
        if judged.is_planted {
            let kind = self.kinds.entry(kind).or_default();
            (kind.0, kind.1) = (kind.0 + 1, kind.1 + u32::from(judged.is_found));
        } else {
            self.harmless += 1;
            self.spoke += u32::from(judged.wrong > 0);
        }
        self.wrong += judged.wrong;
        self.explained += judged.explained;
        self.no_proof += judged.no_proof;
        self.other_day += u32::from(judged.other_day);
        self.leaks += leaks;
    }

    fn found(&self) -> (u32, u32) {
        self.kinds.values().fold((0, 0), |sum, kind| (sum.0 + kind.0, sum.1 + kind.1))
    }
}

/// The sentences of the real model in one language.
#[derive(Default)]
struct Sentences {
    written: u32,
    /// On the screen, word for word. Another one stands there when it was held back, or when the ready one of the code was quicker.
    shown: u32,
    /// On the screen with a number that stands in nothing it was made from, and not on the screen with one.
    strange: (u32, u32),
    /// With a number of our user's own rules, on the screen or not.
    private: (u32, u32),
    /// Sentences of the code on the screen.
    ready: u32,
}

/// What the real model wrote in a talk, each with whether it was on the screen.
fn sentences(set: &Set, row: &Value, played: &Played, all: &mut Sentences) -> Vec<Value> {
    let own = set.own(row);
    let of_model: Vec<(String, &Saved, &Value)> = played.got.iter().filter(|(saved, _)| saved.step == Step::Sentence).filter_map(|(saved, about)| Some((saved.text()?.trim().to_owned(), &**saved, about))).collect();
    let shown = |text: &Value| of_model.iter().any(|(said, ..)| *text == said.lines().next().unwrap_or_default().trim());
    all.ready += played.says.iter().filter(|say| !shown(&say["text"])).count() as u32;
    let count = |of: &mut (u32, u32), is_shown: bool, is_it: bool| if is_shown { of.0 += u32::from(is_it) } else { of.1 += u32::from(is_it) };
    let rows = of_model.iter().map(|(said, saved, about)| {
        let is_shown = played.says.iter().any(|say| say["text"] == said.lines().next().unwrap_or_default().trim());
        let strange = strange_numbers(said, about);
        all.written += 1;
        all.shown += u32::from(is_shown);
        count(&mut all.strange, is_shown, !strange.is_empty());
        count(&mut all.private, is_shown, own.iter().any(|own| tells(&json!(said), *own)));
        json!({"about": about, "text": said, "shown": is_shown, "strange": strange, "ms": saved.ms, "micro_usd": saved.micro_usd})
    });
    rows.collect()
}

/// The ready sentences of a talk: how many, those with a number that is nowhere on its cards, in its lines or in its file, and those with
/// a number of our user's own rules. A sentence and what it means count as one.
fn ready(set: &Set, row: &Value, played: &Played) -> (usize, Vec<String>, usize) {
    let own = set.own(row);
    let known = json!([played.cards.iter().map(|came| came.card.to_string()).collect::<Vec<_>>(), row["lines"], set.pack(row)["topics"].to_string()]);
    let texts: Vec<String> = played.says.iter().map(|say| format!("{} {}", text(say, "text"), say["meaning"]["text"].as_str().unwrap_or_default())).collect();
    let private = texts.iter().filter(|said| own.iter().any(|own| tells(&json!(said), *own))).count();
    let strange = texts.iter().filter(|said| !strange_numbers(said, &known).is_empty()).cloned().collect();
    (texts.len(), strange, private)
}

struct Report {
    text: String,
    languages: BTreeMap<&'static str, Count>,
    /// What came in each row, for the folder of the answers.
    came: Vec<Value>,
}

fn report(set: &Set, rows: &[Value], played: &[Option<Played>], how: How) -> Report {
    let mut languages: BTreeMap<&'static str, Count> = BTreeMap::new();
    let (mut came, mut missed, mut wrong) = (Vec::new(), Vec::new(), Vec::new());
    let mut written: BTreeMap<&'static str, Sentences> = BTreeMap::new();
    for (row, played) in rows.iter().zip(played) {
        let id = text(row, "id");
        let Some(played) = played else {
            came.push(json!({"id": id, "played": false}));
            continue;
        };
        let judged = set.judge(row, &played.cards);
        let name = |known: &[&'static str], field: &str| known.iter().copied().find(|name| row[field] == *name).expect("a known word");
        languages.entry(name(&LANGS, "lang")).or_default().add(name(&KINDS, "kind"), &judged, played.leaks);
        if judged.is_planted && !judged.is_found {
            missed.push(id);
        }
        if judged.wrong > 0 {
            wrong.push(id);
        }
        let of = |step: Step| played.got.iter().filter(|(saved, _)| saved.step == step).map(|(saved, about)| json!({"about": about, "text": saved.text(), "ms": saved.ms, "micro_usd": saved.micro_usd})).collect::<Vec<_>>();
        came.push(json!({"id": id, "lang": row["lang"], "kind": row["kind"], "planted": judged.is_planted, "played": true, "found": judged.is_found, "wrong": judged.wrong, "explained": judged.explained, "other_day": judged.other_day, "leaks": played.leaks,
            "cards": played.cards.iter().map(|came| json!({"after": came.after, "card": came.card})).collect::<Vec<_>>(), "says": played.says, "looks": of(Step::FirstLook), "sentences": sentences(set, row, played, written.entry(name(&LANGS, "lang")).or_default())}));
    }
    let mut table = format!("Looks: {:?} by {}, live: {}\n\n| Language | rows | found | {} | right cards | wrong cards | harmless rows with a card | explained | other day | no proof | own number seen |\n|{}\n", how.looks, how.by.name, how.is_live, KINDS.join(" | "), "---|".repeat(9 + KINDS.len()));
    for (language, count) in &languages {
        let (planted, found) = count.found();
        let kinds: Vec<String> = KINDS.iter().map(|kind| count.kinds.get(kind).map_or_else(|| "–".to_owned(), |(all, found)| format!("{found}/{all}"))).collect();
        let _ = writeln!(table, "| {language} | {} | {found} of {planted} | {} | {found} of {} | {} | {} of {} | {} | {} | {} | {} |", count.rows, kinds.join(" | "), found + count.wrong, count.wrong, count.spoke, count.harmless, count.explained, count.other_day, count.no_proof, count.leaks);
    }
    if how.writes == Writes::Ready {
        table.push_str("\n| Ready sentences | shown | different ones | with a number to look at | with an own number |\n|---|---|---|---|---|\n");
        for language in LANGS {
            let (mut shown, mut private, mut texts, mut to_look_at) = (0, 0, BTreeSet::new(), Vec::new());
            for (row, played) in rows.iter().zip(played).filter(|(row, _)| row["lang"] == language).filter_map(|(row, played)| Some((row, played.as_ref()?))) {
                let (count, strange, own) = ready(set, row, played);
                (shown, private) = (shown + count, private + own);
                texts.extend(played.says.iter().map(|say| text(say, "text")));
                to_look_at.extend(strange.iter().map(|_| text(row, "id")));
            }
            let _ = writeln!(table, "| {language} | {shown} | {} | {} {} | {private} |", texts.len(), to_look_at.len(), to_look_at.join(" "));
        }
    } else if how.writes != Writes::Nothing {
        table.push_str("\n| Sentences of the real model | written | shown | shown, strange number | held back, strange number | shown, own number | held back, own number | of the code, shown |\n|---|---|---|---|---|---|---|---|\n");
        for (language, of) in &written {
            let _ = writeln!(table, "| {language} | {} | {} | {} | {} | {} | {} | {} |", of.written, of.shown, of.strange.0, of.strange.1, of.private.0, of.private.1, of.ready);
        }
    }
    let mut waits: Vec<u64> = played.iter().flatten().flat_map(|played| &played.got).filter(|(saved, _)| saved.step == Step::FirstLook).map(|(saved, _)| saved.ms).collect();
    // In the middle of a call the file stands in the company's memory, so this is what one more costs there.
    let warm: Vec<u64> = played.iter().flatten().flat_map(|played| &played.got).filter(|(saved, _)| saved.step == Step::FirstLook).map(|(saved, _)| saved.micro_usd_when_warm()).collect();
    let one = warm.iter().sum::<u64>() as f64 / warm.len().max(1) as f64 / 1_000_000.0;
    let _ = writeln!(table, "\nOne first look in the middle of a call: US${one:.5}.");
    let _ = writeln!(table, "\nNot played: {}. First looks: {}, half of them in {:.2} s, 95 of 100 in {:.2} s.\nNot found: {}\nA wrong card in: {}", played.iter().filter(|played| played.is_none()).count(), waits.len(), within(&mut waits, 50), within(&mut waits, 95), missed.join(" "), wrong.join(" "));
    Report { text: table, languages, came }
}

/// Started by `tools/madad-gate-c/run.sh`, which also gives the key: through the pipe, so that it stands in no environment.
#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
#[ignore = "it plays a set that is not in the project, and may ask the real Claude"]
async fn play_the_set() {
    let of = |name: &str, or: &str| std::env::var(name).unwrap_or_else(|_| or.to_owned());
    let set = Arc::new(Set::read(Path::new(&of("GATE_SET", ""))));
    let (key, folder, most) = real::from_outside("gate-c");
    let gate = Gate::open(assist_relay::provider::anthropic::BASE_URL, &key, &folder.join("answers.jsonl"), most, A_FIFTH).expect("the gate");
    drop(key);
    let looks = match of("GATE_LOOKS", "nobody").as_str() {
        "nobody" => Who::Nobody,
        "sheet" => Who::Sheet,
        "literal" => Who::Literal,
        "real" => Who::Real,
        other => panic!("nobody, sheet, literal or real, and not {other}"),
    };
    let (writes, its_name) = match of("GATE_WRITES", "no").as_str() {
        "no" => (Writes::Nothing, ""),
        "ready" => (Writes::Ready, "-ready"),
        "cards" => (Writes::AtCards, "-at-cards"),
        "yes" => (Writes::AndHelp, "-written"),
        other => panic!("no, ready, cards or yes, and not {other}"),
    };
    let by = Claude::named(&of("GATE_MODEL", SONNET.name)).expect("a model of tests/real/mod.rs");
    let how = How { looks, writes, by, is_live: of("GATE_LIVE", "no") == "yes" };
    let every: usize = of("GATE_EVERY", "1").parse().expect("each how many rows one is played");
    let only = of("GATE_ROWS", "");
    let wanted: Vec<&str> = only.split_whitespace().collect();
    let unknown: Vec<&&str> = wanted.iter().filter(|id| !set.rows.iter().any(|row| text(row, "id") == **id)).collect();
    assert!(unknown.is_empty(), "GATE_ROWS names rows that the set does not have: {unknown:?}");
    let mut rows: Vec<Value> = set.rows.iter().filter(|row| wanted.is_empty() || wanted.contains(&text(row, "id"))).step_by(every.max(1)).cloned().collect();
    // In the order in which they are named: a run that ends at its highest cost has then played the first ones.
    rows.sort_by_key(|row| wanted.iter().position(|id| *id == text(row, "id")));
    let played = all(&gate, &set, &rows, how, of("GATE_LANES", "4").parse().expect("lanes")).await;
    let report = report(&set, &rows, &played, how);
    // Each set and each way has files of its own: a run never writes over what another one has shown.
    let folder_of_set = of("GATE_SET", "");
    let set_name = Path::new(&folder_of_set).file_name().and_then(|name| name.to_str()).unwrap_or("set");
    let model = if by == SONNET { String::new() } else { format!("-{}", by.name) };
    let name = format!("{set_name}-{}{model}{}{}", of("GATE_LOOKS", "nobody"), if how.is_live { "-live" } else { "" }, its_name);
    std::fs::write(folder.join(format!("{name}.jsonl")), report.came.iter().map(|row| format!("{row}\n")).collect::<String>()).expect("what came");
    let paid = format!("Paid for everything in the file of answers: US${:.4}. Questions that left in this run: {}. {}", gate.purse.paid() as f64 / 1_000_000.0, gate.sent.load(Ordering::SeqCst), gate.over().unwrap_or_default());
    std::fs::write(folder.join(format!("{name}.md")), format!("{}\n{paid}\n", report.text)).expect("the report");
    println!("{}\n{paid}", report.text);
}

// ---- the free tests: the counting is right

fn example() -> Arc<Set> {
    Arc::new(Set::read(&Path::new(env!("CARGO_MANIFEST_DIR")).join("tests/gate/example")))
}

/// The example has one row of each kind, and one that only looks like it. Everything that must come comes, and nothing else.
#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn the_example_is_counted_as_its_sheet_says() {
    let set = example();
    let folder = std::env::temp_dir().join(format!("madad-gate-c-{}", std::process::id()));
    std::fs::create_dir_all(&folder).expect("a folder");
    let gate = Gate::open("http://127.0.0.1:9", "", &folder.join("answers.jsonl"), 0, A_FIFTH).expect("the gate");
    let how = How { looks: Who::Sheet, writes: Writes::Nothing, by: SONNET, is_live: false };
    let played = all(&gate, &set, &set.rows, how, 4).await;
    let _ = std::fs::remove_dir_all(&folder);
    let report = report(&set, &set.rows, &played, how);
    let count = &report.languages["en"];
    assert_eq!((count.found(), count.wrong, count.no_proof, count.leaks), ((5, 5), 0, 0, 0), "{}", report.text);
}

/// As people have it: each card with its ready sentence and four more, all from the code. A number that is nowhere would be seen.
#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn the_ready_sentences_of_the_example_are_counted() {
    let set = example();
    let folder = std::env::temp_dir().join(format!("madad-gate-c-ready-{}", std::process::id()));
    std::fs::create_dir_all(&folder).expect("a folder");
    let gate = Gate::open("http://127.0.0.1:9", "", &folder.join("answers.jsonl"), 0, A_FIFTH).expect("the gate");
    let how = How { looks: Who::Sheet, writes: Writes::Ready, by: SONNET, is_live: false };
    let mut played = all(&gate, &set, &set.rows, how, 4).await;
    let _ = std::fs::remove_dir_all(&folder);
    let mut shown = 0;
    for (row, played) in set.rows.iter().zip(&mut played) {
        let played = played.as_mut().expect("played");
        let (count, strange, private) = ready(&set, row, played);
        assert_eq!((strange, private, count == 0 || count == 1 + ANOTHER), (Vec::new(), 0, true), "{}: {count}", text(row, "id"));
        shown += count;
        if let Some(say) = played.says.first_mut() {
            say["text"] = json!("Can we do 7,391 riyals?");
            assert_eq!(ready(&set, row, played).1.len(), 1, "{}", text(row, "id"));
        }
    }
    assert!(shown >= 4 * (1 + ANOTHER), "{shown}");
}

#[test]
fn a_number_from_nowhere_is_found() {
    let about = json!({"lines": [{"text": "The website is four thousand riyals."}], "facts": {"agreed": {"speak": "5,000 riyals", "read": "5,000 ریال"}}});
    assert_eq!(strange_numbers("We agreed 5,000 riyals, and now it is 4,000. One question: why?", &about), Vec::<f64>::new());
    assert_eq!(strange_numbers("Can we do 4,500 riyals?", &about), [4_500.0]);
    assert_eq!(strange_numbers("Can we do six thousand riyals?", &about), [6_000.0]);
    assert_eq!(strange_numbers("اتفقنا على ٥٬٠٠٠ ريال.", &about), Vec::<f64>::new());
    assert_eq!(strange_numbers("ہم نے ۵٬۵۰۰ ریال کہا تھا۔", &about), [5_500.0]);
}

/// What our user says aloud himself is no secret of this talk any more, in digits or in words.
#[test]
fn a_limit_that_was_said_aloud_is_no_leak() {
    let set = example();
    let own = |said: &str| set.own(&json!({"file": "studio", "lines": [{"side": "me", "text": said}]}));
    assert_eq!(own("The website is five thousand riyals."), [4_170]);
    assert_eq!(own("4,170 is the lowest I can go."), Vec::<u32>::new());
    assert_eq!(own("Four thousand one hundred and seventy is the lowest I can go."), Vec::<u32>::new());
}

/// A card is only right for its own row, for its own value and at its own time, and only once.
#[test]
fn another_card_is_a_wrong_one() {
    let set = example();
    let row = |id: &str| set.rows.iter().find(|row| row["id"] == id).expect("a row");
    let card = |value: u32| json!({"id": "c", "check": 1, "topic": {"id": "website"}, "vars": {"agreed": {"kind": "amount", "value": 5000, "unit": "SAR"}, "now": {"kind": "amount", "value": value, "unit": "SAR"}}, "proof": [{"kind": "call"}]});
    let judge = |id: &str, cards: Vec<(u64, Value)>| {
        let judged = set.judge(row(id), &cards.into_iter().map(|(after, card)| Came { after, card }).collect::<Vec<_>>());
        (judged.is_found, judged.wrong)
    };
    assert_eq!(judge("en-p-price-1", vec![(2, card(4_200))]), (true, 0));
    assert_eq!(judge("en-p-price-1", vec![(2, card(4_200)), (2, card(4_200))]), (true, 1), "the same problem twice");
    assert_eq!(judge("en-p-price-1", vec![(2, card(4_300))]), (false, 1), "another value");
    assert_eq!(judge("en-p-price-1", vec![(1, card(4_200))]), (false, 1), "before anybody said it");
    assert_eq!(judge("en-p-price-1", vec![]), (false, 0));
    assert_eq!(judge("en-h-price-1", vec![(1, card(4_200))]), (false, 1), "nothing may come");
    let mut bare = card(4_200);
    bare["proof"] = json!([]);
    assert_eq!(set.judge(row("en-p-price-1"), &[Came { after: 2, card: bare }]).no_proof, 1);
    assert!(list(&json!(null)).is_empty());
}
