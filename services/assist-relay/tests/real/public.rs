//! Questions to the real web: does the right value come with a page that says it, or "I am not sure", and does a search fit into
//! the six seconds that our user waits? The questions and what is true stand in `public.json`, written before the first search.
//!
//! A question goes the way of the relay: `madad-lookup` writes the search from its table, `checks/web.rs` asks for it, first on the
//! official sites and once more on all of them. An answer that came too late is kept too. So each question is counted twice: as our
//! user sees it, and as it would be with all the time in the world. What the user types never leaves; what leaves is
//! "standard VAT or sales tax rate in Saudi Arabia 2026".
//!
//! The tests here are free: the company only pretends. The real run is `ask_the_web`, started by
//! `tools/madad-real-answers/more.sh`.

use std::collections::BTreeMap;
use std::fmt::Write as _;
use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};
use std::time::Duration;

use assist_relay::checks::look::{CostLine, Costs, FirstLook};
use assist_relay::checks::used::{Asker, Asks, COMPANY, Door, Kinds};
use assist_relay::checks::web::{MODEL, Web};
use assist_relay::config::{RelayConfig, Secret, Shared};
use assist_relay::hearing::money::Money;
use assist_relay::hearing::room::{Rooms, Share};
use futures_util::future::join_all;
use madad_lookup::{Date, Found, Search, Value as OnPage, Why};
use serde_json::{Value, json};
use tokio::time::Instant;

use crate::real::{A_FIFTH, Claude, Desk, Gate, HAIKU, LOOKS_UP, Saved, Step, from_outside, searches, within};
use crate::checks::KEY;

/// What our user waits for an answer out of the web (`madad_lookup::LIMIT`).
const WAITS_MS: u64 = 6_000;

#[derive(Debug)]
struct Table {
    today: Date,
    rows: Vec<Value>,
}

fn table() -> Table {
    let table: Value = serde_json::from_str(include_str!("public.json")).expect("public.json is valid JSON");
    let part = |n: usize| u32::try_from(table["today"][n].as_u64().expect("a day")).expect("a small one");
    let today = Date::new(i32::try_from(part(0)).expect("a year"), part(1), part(2)).expect("a day");
    Table { today, rows: table["rows"].as_array().expect("rows").clone() }
}

fn text<'a>(row: &'a Value, name: &str) -> &'a str {
    row[name].as_str().unwrap_or_default()
}

impl Table {
    fn search(&self, row: &Value) -> Search {
        Search::from_question(text(row, "ask"), None, text(row, "home"), self.today).unwrap_or_else(|why| panic!("{}: {}", text(row, "ask"), why.word()))
    }
}

/// Whether this value is true for the question.
fn is_true(right: &Value, value: &OnPage) -> bool {
    let near = |a: f64, b: &Value| b.as_f64().is_some_and(|b| (a - b).abs() < 0.005);
    let any = |name: &str, is: &dyn Fn(&Value) -> bool| right[name].as_array().is_some_and(|all| all.iter().any(is));
    match value {
        OnPage::Percent(value) => any("percent", &|known| near(*value, known)),
        OnPage::Amount { value, currency } => near(*value, &right["amount"][0]) && right["amount"][1] == *currency,
        OnPage::Duration { value, unit } => any("lasts", &|known| near(*value, &known[0]) && known[1] == **unit),
        OnPage::Date { month, day, .. } => right["day"] == json!([month, day]),
        OnPage::Weekdays(days) => {
            let mut known: Vec<&str> = right["weekdays"].as_array().into_iter().flatten().filter_map(Value::as_str).collect();
            let mut days: Vec<&str> = days.iter().map(String::as_str).collect();
            known.sort_unstable();
            days.sort_unstable();
            days == known
        }
        OnPage::Hours { .. } => false,
    }
}

/// What our user gets.
#[derive(Debug, Clone, PartialEq)]
enum Came {
    Right { site: String, is_official: bool },
    Wrong(String),
    NotSure(Why),
}

fn came(row: &Value, answer: &Result<Found, Why>) -> Came {
    match answer {
        Err(why) => Came::NotSure(*why),
        Ok(found) if is_true(&row["right"], &found.value) => Came::Right { site: found.site.clone(), is_official: found.official },
        Ok(found) => Came::Wrong(format!("{:?} from {}: \"{}\"", found.value, found.site, found.quote)),
    }
}

#[derive(Debug)]
struct NoBooks;

impl Costs for NoBooks {
    fn wrote(&self, _: &CostLine) {}
}

/// One question on the way of the relay, with money of its own.
async fn ask(web: &Web, base: &str, search: Search) -> Result<Found, Why> {
    let asks: Asks = serde_json::from_value(json!({"answer": {"models": [MODEL], "timeout_ms": WAITS_MS, "most_asks": 10, "most_cents": 90}})).expect("a row");
    let rooms = Arc::new(Rooms::default());
    rooms.told(COMPANY, Share::default());
    let model = FirstLook::new(base, Arc::new(Shared::new(Some(Secret::new(KEY)))), Arc::new(Shared::new(RelayConfig::built_in())), Arc::new(NoBooks));
    let books = model.books();
    let door = Door::new(Arc::new(Shared::new(asks)), rooms, &books, Money::of(90), Kinds::default());
    web.ask(&Asker::new(door, books, "c_1", Instant::now()), search).await.expect("it may leave").answer
}

#[derive(Debug, Clone)]
struct Asked {
    /// As our user sees it, after so long.
    live: Came,
    took_ms: u64,
    /// With all the time in the world.
    at_last: Came,
    got: Vec<Arc<Saved>>,
}

/// So often a question is asked again until everything it needs is in the file: the official sites, then all of them.
const TIMES: usize = 4;

async fn all(gate: &Arc<Gate>, table: &Table, by: Claude, lanes: usize) -> Vec<Option<Asked>> {
    let next = AtomicUsize::new(0);
    let next = &next;
    let lane = || async move {
        let (desk, base) = Desk::new(gate, Step::Web, by).await;
        let web = Web::at(&base, Arc::new(Shared::new(Some(Secret::new(KEY)))));
        let mut asked = Vec::new();
        loop {
            let n = next.fetch_add(1, Ordering::SeqCst);
            let Some(row) = table.rows.get(n) else { return asked };
            let case = format!("{} {}", by.name, text(row, "asks"));
            let one = async {
                // First everything is asked and kept. Only then the six seconds are played, with the time each answer took: a new
                // question waits for its turn at the gate, and that is no time of the product.
                let mut at_last = None;
                for _ in 0..TIMES {
                    desk.begins(&case, 0, false);
                    let last = came(row, &ask(&web, &base, table.search(row)).await);
                    let got = desk.got().await?;
                    if desk.anew.load(Ordering::SeqCst) == 0 {
                        at_last = Some((last, got));
                        break;
                    }
                }
                let (at_last, got) = at_last.unwrap_or_else(|| panic!("{case}: every answer is in the file, and it still asks"));
                desk.begins(&case, 0, true);
                let began = Instant::now();
                let live = came(row, &ask(&web, &base, table.search(row)).await);
                let took_ms = u64::try_from(began.elapsed().as_millis()).expect("a short wait");
                desk.got().await?;
                assert_eq!(desk.anew.load(Ordering::SeqCst), 0, "{case}: the six seconds are played with kept answers only");
                Some(Asked { live, took_ms, at_last, got })
            };
            asked.push((n, one.await));
        }
    };
    let mut asked: Vec<(usize, Option<Asked>)> = join_all((0..lanes).map(|_| lane())).await.into_iter().flatten().collect();
    asked.sort_by_key(|(n, _)| *n);
    asked.into_iter().map(|(_, asked)| asked).collect()
}

/// Right, "I am not sure", wrong.
#[derive(Debug, Default, Clone, Copy, PartialEq, Eq)]
struct Count {
    right: usize,
    /// Right, and the page is one of the state's own.
    official: usize,
    not_sure: usize,
    wrong: usize,
    /// Of those that are not sure: nothing had come after six seconds.
    too_slow: usize,
}

impl Count {
    fn of<'a>(all: impl Iterator<Item = &'a Came>) -> Count {
        let mut count = Count::default();
        for came in all {
            match came {
                Came::Right { is_official, .. } => (count.right, count.official) = (count.right + 1, count.official + usize::from(*is_official)),
                Came::Wrong(_) => count.wrong += 1,
                Came::NotSure(why) => (count.not_sure, count.too_slow) = (count.not_sure + 1, count.too_slow + usize::from(*why == Why::TooSlow)),
            }
        }
        count
    }
}

const HEAD: &str = "| Model | asked | in 6 s: right, with its page | of these a page of the state | \"I am not sure\" | of these too slow | wrong | with all the time: right | not sure | wrong | our user waits: half, 95 of 100 | one search: half, 95 of 100, slowest | searches within 6 s | words read for one: half, most (tokens) | US$ a question |\n|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|";

/// A row of the table, and each question that was not right.
fn told(by: Claude, table: &Table, asked: &[Option<Asked>]) -> (String, String, Count, Count) {
    let there: Vec<&Asked> = asked.iter().flatten().collect();
    let (live, at_last) = (Count::of(there.iter().map(|one| &one.live)), Count::of(there.iter().map(|one| &one.at_last)));
    let got: Vec<&Arc<Saved>> = there.iter().flat_map(|one| &one.got).collect();
    let mut waits: Vec<u64> = there.iter().map(|one| one.took_ms).collect();
    let mut times: Vec<u64> = got.iter().map(|saved| saved.ms).collect();
    let mut read: Vec<u64> = got.iter().map(|saved| u64::from(saved.used.prompt_tokens()) * 1_000).collect();
    let quick = times.iter().filter(|ms| **ms <= WAITS_MS).count();
    let usd = got.iter().map(|saved| saved.micro_usd).sum::<u64>() as f64 / 1_000_000.0 / there.len().max(1) as f64;
    let row = format!(
        "| {} | {} | {} | {} | {} | {} | {} | {} | {} | {} | {:.1} s, {:.1} s | {:.1} s, {:.1} s, {:.1} s | {quick} of {} | {:.0}, {:.0} | {usd:.4} |",
        by.name, there.len(), live.right, live.official, live.not_sure, live.too_slow, live.wrong, at_last.right, at_last.not_sure, at_last.wrong,
        within(&mut waits, 50), within(&mut waits, 95), within(&mut times, 50), within(&mut times, 95), within(&mut times, 100), times.len(), within(&mut read, 50), within(&mut read, 100)
    );
    let mut notes = format!("\n### {}\n", by.name);
    let mut refused: BTreeMap<String, usize> = BTreeMap::new();
    for (question, one) in table.rows.iter().zip(asked) {
        let Some(one) = one else {
            let _ = writeln!(notes, "- {}: not asked to its end", text(question, "asks"));
            continue;
        };
        if !matches!((&one.live, &one.at_last), (Came::Right { .. }, Came::Right { .. })) {
            let searched: u64 = one.got.iter().map(|saved| searches(&saved.answer)).sum();
            for (_, rule) in one.got.iter().flat_map(|saved| madad_lookup::quoted(&serde_json::from_str(&saved.answer).unwrap_or_default(), &table.search(question))) {
                *refused.entry(rule.map_or("good, but alone or against another".to_owned(), |rule| format!("{rule:?}"))).or_default() += 1;
            }
            let _ = writeln!(notes, "- {} (true: {}): in 6 s {:?}; at last {:?}; {} requests of {:?} ms, {searched} searches", text(question, "asks"), question["right"], one.live, one.at_last, one.got.len(), one.got.iter().map(|saved| saved.ms).collect::<Vec<_>>());
        }
    }
    let _ = writeln!(notes, "\nThe pages quoted for these questions, by the rule that refused them: {refused:?}");
    (row, notes, live, at_last)
}

/// Started by `tools/madad-real-answers/more.sh web`. The cheap model first; what is left of the money is for the relay's own one.
#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
#[ignore = "it asks the real web and costs money"]
async fn ask_the_web() {
    let (key, folder, most) = from_outside("web");
    let table = table();
    let (mut rows, mut notes) = (String::new(), String::new());
    let only = std::env::var("REAL_WEB").unwrap_or_default();
    for by in [HAIKU, LOOKS_UP].into_iter().filter(|by| only.is_empty() || only == by.name) {
        // Each has a gate of its own: a question that the company refuses ends only this model.
        let gate = Gate::open(assist_relay::provider::anthropic::BASE_URL, &key, &folder.join("answers.jsonl"), most, A_FIFTH).expect("the gate");
        let asked = all(&gate, &table, by, 4).await;
        let (row, why, ..) = told(by, &table, &asked);
        let _ = writeln!(rows, "{row}");
        notes.push_str(&why);
        if let Some(why) = gate.over() {
            let _ = writeln!(notes, "\n**Nothing more was asked: {why}.**");
        }
        let _ = writeln!(notes, "\nPaid for everything in the file so far: US${:.4}. Questions that left for this model: {}.", gate.purse.paid() as f64 / 1_000_000.0, gate.sent.load(Ordering::SeqCst));
        gate.close();
    }
    let report = format!("{HEAD}\n{rows}{notes}");
    std::fs::write(folder.join("report.md"), &report).expect("the report");
    println!("{report}\nEverything is in {}", folder.display());
}

// ---- the free tests

mod free {
    use super::*;
    use crate::company::{Company, Folder};
    use axum::response::{IntoResponse, Response};

    #[test]
    fn every_question_starts_the_search_that_it_means() {
        let table = table();
        assert_eq!(table.rows.len(), 30);
        for row in &table.rows {
            let search = table.search(row);
            assert_eq!(format!("{} {}", search.subject_id(), search.country()), text(row, "asks"), "{}", text(row, "ask"));
        }
    }

    /// The company with a page about the question, or none. What is not official counts only when two sites say it.
    fn page(body: &Value, says: Option<&str>) -> Response {
        let sites = body["tools"][0]["allowed_domains"][0].as_str().map_or_else(|| vec!["news.example.com", "money.example.org"], |site| vec![site]);
        let urls: Vec<String> = sites.iter().filter(|_| says.is_some()).map(|site| format!("https://{site}/a")).collect();
        let found: Vec<Value> = urls.iter().map(|url| json!({"type": "web_search_result", "url": url, "title": "A page", "page_age": "December 25, 2026", "encrypted_content": "E"})).collect();
        let quotes: Vec<Value> = urls.iter().map(|url| json!({"type": "web_search_result_location", "url": url, "title": "A page", "encrypted_index": "E", "cited_text": says})).collect();
        json!({"id": "msg_2", "type": "message", "role": "assistant", "model": body["model"], "stop_reason": "end_turn", "stop_sequence": null,
               "content": [{"type": "server_tool_use", "id": "s_1", "name": "web_search", "input": {"query": "…"}}, {"type": "web_search_tool_result", "tool_use_id": "s_1", "content": found},
                           {"type": "text", "text": says.unwrap_or("NOT FOUND"), "citations": quotes}],
               "usage": {"input_tokens": 6_000, "cache_creation_input_tokens": 0, "cache_read_input_tokens": 0, "output_tokens": 100, "server_tool_use": {"web_search_requests": 1}}})
        .to_string()
        .into_response()
    }

    /// A page for each kind of outcome: the right rate, a wrong one, nothing on the official sites and the right one elsewhere,
    /// and one that comes after seven seconds.
    fn says(body: &Value) -> Response {
        let search = body["messages"][0]["content"].as_str().expect("a search");
        let is_official = body["tools"][0]["allowed_domains"].is_array();
        let rate = |country: &str, rate: &str| Some(format!("The standard VAT rate in {country} is {rate}."));
        let said = if search.contains("Saudi Arabia") {
            rate("Saudi Arabia", "15%")
        } else if search.contains("Bahrain") {
            rate("Bahrain", "5%")
        } else if search.contains("Oman") {
            rate("Oman", "5%").filter(|_| !is_official)
        } else if search.contains("Kuwait") {
            None
        } else {
            rate("the United Kingdom", "20%")
        };
        page(body, said.as_deref())
    }

    fn some(asks: &[&str]) -> Table {
        let all = table();
        Table { today: all.today, rows: all.rows.into_iter().filter(|row| asks.contains(&text(row, "asks"))).collect() }
    }

    #[tokio::test(flavor = "multi_thread", worker_threads = 4)]
    async fn right_wrong_not_sure_and_too_slow_are_told_apart_and_nothing_is_paid_twice() {
        let folder = Folder::new("web");
        let company = Company::slow(|body| Duration::from_millis(if body["messages"][0]["content"].to_string().contains("United Kingdom") { 6_600 } else { 20 }), |_, body| says(body)).await;
        let table = some(&["vat SA", "vat BH", "vat OM", "vat KW", "vat GB"]);
        assert_eq!(table.rows.len(), 5);
        let gate = company.gate(&folder, 5_000_000);
        let first = all(&gate, &table, LOOKS_UP, 5).await;
        let (row, notes, live, at_last) = told(LOOKS_UP, &table, &first);
        assert_eq!(live, Count { right: 2, official: 1, not_sure: 2, wrong: 1, too_slow: 1 }, "{row}\n{notes}");
        assert_eq!(at_last, Count { right: 3, official: 2, not_sure: 1, wrong: 1, too_slow: 0 }, "{row}\n{notes}");
        // Oman and Kuwait were asked twice. Each request: 6,000 tokens read at 4 dollars, 100 written at 20, and one search.
        assert_eq!((company.times(), gate.purse.paid()), (7, 7 * (24_000 + 2_000 + 10_000)));
        gate.close();

        let gate = Gate::open(&company.base, "", &folder.answers(), 0, A_FIFTH).expect("without a key");
        let (_, _, live_again, last_again) = told(LOOKS_UP, &table, &all(&gate, &table, LOOKS_UP, 5).await);
        assert_eq!((live_again, last_again, company.times()), (live, at_last, 7), "the kept answers take as long as they took");
        // Another model is another question.
        gate.close();
        let gate = company.gate(&folder, 5_000_000);
        all(&gate, &some(&["vat SA"]), HAIKU, 1).await;
        let asked = company.asked.lock().unwrap().last().expect("a question").1.clone();
        assert_eq!((&asked["model"], &asked["thinking"], &asked["tools"][0]["max_uses"]), (&json!(HAIKU.model), &json!({"type": "disabled"}), &json!(1)));
    }

    /// The money of a question is noted before it leaves. Who is killed while it is away has paid it, and the next run knows.
    #[tokio::test(flavor = "multi_thread", worker_threads = 4)]
    async fn a_run_that_is_killed_while_a_question_is_away_leaves_its_highest_cost() {
        let (folder, killed) = (Folder::new("web-away"), Folder::new("web-killed"));
        let company = Company::slow(|_| Duration::from_millis(1_500), |_, body| says(body)).await;
        let gate = company.gate(&folder, 5_000_000);
        let (running, table) = (gate.clone(), some(&["vat SA"]));
        let run = tokio::spawn(async move { all(&running, &table, LOOKS_UP, 1).await });
        while company.times() == 0 {
            tokio::time::sleep(Duration::from_millis(20)).await;
        }
        // What stands on the disk at this moment is what a killed run leaves.
        for name in ["answers.jsonl", "answers.away"] {
            std::fs::copy(folder.answers().with_file_name(name), killed.answers().with_file_name(name)).expect("a copy");
        }
        assert_eq!(killed.text(), "", "no answer is there yet");
        for _ in 0..2 {
            let next = Gate::open(&company.base, "", &killed.answers(), 0, A_FIFTH).expect("without a key");
            // At least the 25,000 tokens of pages at 5 dollars a million for writing them, and the search. It is counted once.
            assert!((135_000..300_000).contains(&next.purse.paid()), "{}", next.purse.paid());
            next.close();
        }

        assert!(run.await.expect("the run")[0].is_some());
        gate.close();
        let next = Gate::open(&company.base, "", &folder.answers(), 0, A_FIFTH).expect("without a key");
        assert_eq!(next.purse.paid(), 24_000 + 2_000 + 10_000, "what came back costs what it cost");
    }

    /// What a search can cost is set aside before it leaves: 25,000 tokens of pages, the answer and the search.
    #[tokio::test]
    async fn a_search_that_could_cost_too_much_never_leaves() {
        let folder = Folder::new("web-dear");
        let company = Company::new(Duration::from_millis(5), |_, body| says(body)).await;
        let gate = company.gate(&folder, 100_000);
        let asked = all(&gate, &some(&["vat SA"]), LOOKS_UP, 1).await;
        assert!(asked[0].is_none() && gate.over().is_some_and(|why| why.contains("highest cost")));
        assert_eq!((company.times(), gate.purse.paid()), (0, 0));
    }

    #[test]
    fn a_value_is_only_right_as_it_is_true() {
        let lasts = json!({"lasts": [[60, "day"], [30, "day"]]});
        let days = |value: f64, unit: &str| OnPage::Duration { value, unit: unit.to_owned() };
        assert!(is_true(&lasts, &days(60.0, "day")) && !is_true(&lasts, &days(60.0, "month")) && !is_true(&lasts, &days(90.0, "day")));
        assert!(is_true(&json!({"day": [9, 23]}), &OnPage::Date { year: None, month: 9, day: 23 }));
        assert!(is_true(&json!({"weekdays": ["friday", "saturday"]}), &OnPage::Weekdays(vec!["saturday".to_owned(), "friday".to_owned()])));
        assert!(!is_true(&json!({"none": true}), &OnPage::Percent(5.0)), "there is no such tax");
        assert!(!is_true(&json!({"amount": [7.25, "USD"]}), &OnPage::Amount { value: 7.25, currency: "GBP" }));
    }
}
