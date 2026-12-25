//! The relay's memory in the long run, each part measured alone: a captioned call of three hours, and live answers one
//! after the other. The load test (tests/hearing_load.rs) has both at once, but only for ten minutes.
//!
//! The memory is what the system says of the process. The call runs in this process on a clock that jumps, with an engine
//! that forgets; the answers come from the relay's own program, on its mocked models.

mod common;
mod hearing;

use std::io::{BufRead, BufReader, Read};
use std::net::SocketAddr;
use std::process::{Child, Command, Stdio};
use std::sync::Arc;
use std::time::Duration;

use assist_relay::hearing::Calls;
use assist_relay::hearing::ears::{Ask, Ears, Listening};
use assist_relay::hearing::lines::Answer;
use assist_relay::hearing::ticket::CallClaims;
use common::{SECRET, claims, receive, sign};
use futures_util::stream;
use hearing::{ALL, LINE, SECOND, heard_again, number, relay, result, second_ear, signed, ticket};
use madad_sound::Side;
use serde_json::{Value, json};
use tokio::sync::Mutex;
use tokio::time::sleep;

/// What the memory may grow by, however long it goes on.
const MORE: f64 = 1.03;
/// The memory of this process is measured too: one test at a time.
static ALONE: Mutex<()> = Mutex::const_new(());

/// The memory of a process, in MB.
fn memory_mb(process: u32) -> f64 {
    let out = Command::new("ps")
        .args(["-o", "rss=", "-p", &process.to_string()])
        .output()
        .expect("ps");
    let kb = String::from_utf8(out.stdout).expect("text");
    kb.trim().parse::<f64>().expect("a number") / 1024.0
}

/// Hears each line again, and keeps nothing.
#[derive(Debug)]
struct Forgets;

impl Ears for Forgets {
    fn hear(&self, ask: Ask) -> Listening {
        let words = json!({"words": format!("{} again", ask.text)});
        Box::pin(stream::iter([Answer {
            of: "ear2",
            data: words,
            wrote: None,
        }]))
    }
}

/// Without the parts that keep the text of a line, nothing of it stays: not its sound, and no word.
#[tokio::test(start_paused = true)]
async fn a_call_of_three_hours_needs_the_memory_of_ten_minutes() {
    let _alone = ALONE.lock().await;
    let (lines, early, late, counted) = three_hours(&["ear2"]).await;
    assert!(late <= early * MORE, "it grows: {early:.1} to {late:.1} MB");
    // The relay's own count does not jump with the machine. Between two moments it differs by the sound of a line or two.
    assert!(
        counted < lines * LINE / 20,
        "the relay counts {counted} more bytes after {lines} lines"
    );
}

#[tokio::test(start_paused = true)]
async fn with_every_part_on_only_the_text_of_the_lines_is_added() {
    let _alone = ALONE.lock().await;
    let (lines, early, late, counted) = three_hours(&ALL).await;
    // The checks look back at every line of the call (`madad-checks`): a short one takes about 2,400 bytes for as long as
    // the call goes on, and counts for more. Its sound, two seconds of it 64,000, has to go.
    let bytes = lines * LINE;
    let kept = bytes as f64 / 1_048_576.0;
    assert!(
        late <= early * MORE + kept,
        "it grows: {early:.1} to {late:.1} MB, and its {lines} lines may take {kept:.1}"
    );
    // So the ceiling of the relay sees all that grows.
    assert!(
        counted >= bytes / 10 * 9,
        "the relay counts {counted} more bytes, and its lines take {bytes}"
    );
}

/// How many lines were finished in a call of three hours with these rights, its memory after ten minutes and at its end, and
/// how many bytes the relay itself counted more in that time.
async fn three_hours(rights: &[&str]) -> (usize, f64, f64, usize) {
    const MINUTE: u64 = 60;
    let mut relay = relay();
    relay.calls = Calls::new(relay.config.clone(), "echoledger", Arc::new(Forgets));

    let mut claims = ticket("user-1", "ws-1", "c-1");
    claims.rights = Some(rights.iter().map(|right| (*right).to_owned()).collect());
    let mut app = relay.live(&claims).await;
    let (mut asked, mut heard, mut too_old) = (0, 0, 0);
    let mut lines = 0;
    let mut gone = String::new();
    let (mut early, mut late) = (0.0, 0.0);
    let (mut held_early, mut held_late) = (usize::MAX, 0);
    for second in 0..180 * MINUTE {
        let now_ms = second * 1_000;
        for side in [Side::Me, Side::Them] {
            app.sounds(side, now_ms, now_ms + 1_000).await;
        }
        app.at_ms = now_ms + 1_000;
        // Every 10 seconds a line of 2 seconds is finished, on one side and then on the other.
        if second % 10 == 9 {
            let side = if second % 20 == 9 { "me" } else { "them" };
            let id = format!("{side}-{}", second / 10);
            app.finish(&id, now_ms - 3_000, now_ms - 1_000).await;
            asked += 1;
            lines += 1;
        }
        // A job for an older line, as after a break: in time once, and once when its sound is gone.
        for (at, age) in [(3 * MINUTE, 86), (3 * MINUTE + 20, 95)] {
            if second % (10 * MINUTE) == at {
                let (id, from_ms) = (format!("me-{age}{second:05}"), now_ms - age * 1_000);
                let line = second_ear(&id, from_ms, from_ms + 2_000);
                app.job("second_ear", line).await;
                asked += 1;
                if age == 95 {
                    gone = id;
                }
            }
        }
        // The connection breaks and is there again, and in time there is a newer ticket.
        if second % (30 * MINUTE) == 4 * MINUTE {
            let (seq, at_ms) = (app.seq, app.at_ms);
            drop(app);
            app = relay.open(&claims).await.expect("its place");
            (app.seq, app.at_ms) = (seq, at_ms);
            assert_eq!(app.next().await["resumed"], true);
            app.state("live", "on").await;
        }
        if second % (9 * MINUTE) == 5 * MINUTE {
            // It has the rights of the first one: without the word it would have all of them.
            let newer = CallClaims {
                rights: claims.rights.clone(),
                ..ticket("user-1", "ws-1", "c-1")
            };
            claims = number(claims.n + 1, newer);
            app.say("ticket", json!({"token": signed(&claims)})).await;
        }
        for message in app.stay(SECOND).await {
            let Some(id) = message["line_id"].as_str() else {
                assert_eq!(message["type"], "ticket", "{message}");
                continue;
            };
            if id == gone {
                let why = json!({"no_clip": "too_old"});
                assert_eq!(message, result("c_1", id, why));
                too_old += 1;
            } else {
                assert_eq!(message, heard_again("c_1", id));
                heard += 1;
            }
        }
        // The highest of five minutes, because one alone jumps.
        if second % 15 == 0 {
            match second / MINUTE {
                5..10 => {
                    early = memory_mb(std::process::id()).max(early);
                    held_early = relay.held().min(held_early);
                }
                175.. => {
                    late = memory_mb(std::process::id()).max(late);
                    held_late = relay.held().max(held_late);
                }
                _ => {}
            }
        }
    }
    println!(
        "one call, {rights:?}: {early:.1} MB after 10 minutes, {late:.1} MB after 3 hours; {lines} lines finished, {asked} asked, {heard} heard again, {too_old} too old"
    );
    assert_eq!(
        (heard + too_old, too_old),
        (asked, 18),
        "every line has its answer"
    );
    (lines, early, late, held_late.saturating_sub(held_early))
}

/// The relay's program.
struct Program(Child);

impl Drop for Program {
    fn drop(&mut self) {
        let _ = self.0.kill();
        let _ = self.0.wait();
    }
}

fn program() -> (Program, SocketAddr) {
    let addr = std::net::TcpListener::bind("127.0.0.1:0")
        .and_then(|listener| listener.local_addr())
        .expect("a free port");
    let mut command = Command::new(env!("CARGO_BIN_EXE_assist-relay"));
    for name in ["RELAY_SERVER_URL", "RELAY_CONFIG", "RELAY_PACK_DIR"] {
        command.env_remove(name);
    }
    let child = command
        .envs([
            ("RELAY_SECRET", SECRET),
            ("RELAY_PROVIDERS", "mock"),
            ("RELAY_LOG", "info"),
        ])
        .env("RELAY_BIND", addr.to_string())
        .stdout(Stdio::piped())
        .spawn()
        .expect("the relay starts");
    let mut program = Program(child);
    let mut out = BufReader::new(program.0.stdout.take().expect("its log"));
    let mut said = String::new();
    while !said.contains("\"listening\"") {
        assert!(out.read_line(&mut said).unwrap() > 0, "it stopped: {said}");
    }
    // Its log is read on, so that it never waits for that.
    std::thread::spawn(move || {
        let mut some = [0; 8_192];
        while out.read(&mut some).is_ok_and(|read| read > 0) {}
    });
    (program, addr)
}

/// Every session asks for so many answers, one after the other.
async fn ask(sockets: &mut [common::Socket], times: usize) {
    let asking = sockets.iter_mut().map(|socket| async move {
        for _ in 0..times {
            common::send(socket, json!({"type": "help_now"})).await;
            let mut message = Value::Null;
            while message["type"] != "suggestion_end" {
                message = receive(socket).await;
                let kind = message["type"].as_str();
                assert!(!matches!(kind, Some("close" | "error")), "{message}");
            }
            sleep(Duration::from_millis(100)).await;
        }
    });
    futures_util::future::join_all(asking).await;
}

#[tokio::test]
async fn the_program_keeps_nothing_of_an_answer_that_is_over() {
    const SESSIONS: usize = 40;
    let _alone = ALONE.lock().await;
    let (relay, addr) = program();
    let mut sockets = Vec::new();
    for n in 0..SESSIONS {
        let token = sign(&claims(&format!("s-{n}")));
        let mut socket = common::open(addr, Some(&token)).await.expect("a session");
        assert_eq!(receive(&mut socket).await["type"], "ready");
        sockets.push(socket);
    }
    // A session knows its last 20 answers: from then on each new one takes the place of an old one.
    ask(&mut sockets, 22).await;
    let before = memory_mb(relay.0.id());
    ask(&mut sockets, 15).await;
    let after = memory_mb(relay.0.id());
    let answers = 15 * SESSIONS;
    println!(
        "live answers: {before:.1} MB, and {after:.1} MB after {answers} more: {:.1} KB for each",
        (after - before) * 1024.0 / answers as f64
    );
    assert!(
        after <= before * MORE,
        "it grows: {before:.1} to {after:.1} MB"
    );
}
