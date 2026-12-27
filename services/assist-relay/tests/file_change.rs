//! Our user opens the file of another person in the middle of a call. From that moment nothing that was made from the old file
//! reaches the app, however late it comes: a pack, the answer of a model, a card that waits for the next connection. The same
//! person picked again is another choice too. The server and the model only pretend, on 127.0.0.1; all names, words and numbers
//! here are invented.

mod checks;
mod common;
mod hearing;

use std::sync::atomic::Ordering;
use std::time::Duration;

use checks::{A_MOMENT, World, block, cards, pack, price, said, say_price, state, total_of, with_file};
use hearing::{App, number, signed, ticket};
use serde_json::{Value, json};
use tokio::io::DuplexStream;
use tokio::time::sleep;

/// The file of this person as it is at one choice: a word stands in it that is in no other file, and in no other choice of the
/// same person. James sells, so 8,000 is worse than his 5,000; Sara buys, so 5,000 is worse than her 8,000.
fn choice(n: u64) -> (&'static str, String, Value, u32) {
    let (file_id, right, wrong) = if n.is_multiple_of(2) { ("p_james", 5_000, 8_000) } else { ("p_sara", 8_000, 5_000) };
    let mark = format!("CHOICE{n}X");
    let mut pack = pack(file_id, right);
    pack["version"] = json!(n + 1);
    pack["topics"][0]["names"]["en"] = json!(format!("Website {mark}"));
    pack["topics"][0]["deal"]["proof"][0]["quote"] = json!(format!("The website of {mark}"));
    (file_id, mark, pack, wrong)
}

/// Whether something of another choice than `n` stands in it.
fn is_foreign(text: &str, n: u64) -> bool {
    text.match_indices("CHOICE").any(|(at, _)| !text[at..].starts_with(&format!("CHOICE{n}X")))
}

async fn pick(app: &mut App<DuplexStream>, n: u64, file_id: &str) {
    app.say("call.state", state(Some(file_id))).await;
    app.say("ticket", json!({"token": signed(&with_file(n + 1, file_id, ticket("31", "12", "c-1")))})).await;
}

/// Four questions to the model and one pack are on their way, at another place each time, and then the other file is opened.
/// Gives how often a card came for the new one.
async fn eight_changes(run: u64) -> usize {
    let world = World::with(|_| total_of("t-website")).await;
    world.model.takes_ms.store(30 + run, Ordering::SeqCst);
    world.files.takes_ms.store(10 + run, Ordering::SeqCst);
    let (first, _, pack, _) = choice(0);
    world.files.has(&pack);
    let mut app = world.call(&with_file(1, first, ticket("31", "12", "c-1"))).await;
    let (mut line, mut right) = (0, 0);
    for n in 1..=8 {
        // The price that is wrong for the file that is still open. Its questions go out at once, the pack is asked for again.
        let (_, _, _, wrong) = choice(n - 1);
        for more in 1..=4 {
            line += 1;
            app.at_ms = u64::from(line) * 2_000 + 1_000;
            app.say("line.settled", json!({"line": price(line, wrong + more, "clear", 1)})).await;
        }
        let (old, ..) = choice(n - 1);
        let mut read = state(Some(old));
        read["pack"]["read"] = json!(n % 2 + 3);
        app.say("call.state", read).await;
        sleep(Duration::from_millis((run * 7 + n * 13) % 70)).await;

        let (file_id, _, pack, wrong) = choice(n);
        world.files.has(&pack);
        if n == 8 {
            // The connection breaks with all that on its way, and our user picks the other person meanwhile.
            drop(app);
            sleep(Duration::from_millis(1_050)).await;
            app = world.relay.open(&with_file(n + 1, file_id, ticket("31", "12", "c-1"))).await.expect("its place");
            app.at_ms = u64::from(line) * 2_000 + 1_000;
            app.say("call.state", state(Some(file_id))).await;
        } else {
            pick(&mut app, n, file_id).await;
            app.has_read().await;
        }
        // From here on the relay knows. What comes now was made for the new choice, or it is only the end of a card.
        let mut came = app.stay(Duration::from_millis(110)).await;
        // They say the price that is wrong for the new file. On a busy machine its pack may still be on its way: they say it again.
        for more in 0..20 {
            line += 1;
            app.at_ms = u64::from(line) * 2_000 + 1_000;
            say_price(&mut app, line, wrong + 10 * more).await;
            came.extend(app.stay(A_MOMENT).await);
            if cards(&came).iter().any(Value::is_object) {
                right += 1;
                break;
            }
        }
        for message in &came {
            assert!(!is_foreign(&message.to_string(), n), "run {run}, choice {n}: {message}");
        }
        let is_new = |card: &Value| card["file_id"] == file_id && said(card).is_some_and(|said| (wrong..wrong + 200).contains(&u32::try_from(said).unwrap()));
        assert!(cards(&came).iter().filter(|card| card.is_object()).all(is_new), "run {run}, choice {n}: {came:?}");
    }
    // A question has one file in it: that of the moment it was made.
    for body in world.model.asked.lock().unwrap().iter() {
        let body: Value = serde_json::from_str(body).expect("JSON");
        let file = block(&body, 0, "file").to_string();
        let marks: Vec<&str> = file.match_indices("CHOICE").map(|(at, _)| &file[at..]).collect();
        assert!(marks.len() <= 1, "two files in one question: {file}");
    }
    right
}

#[tokio::test(flavor = "multi_thread", worker_threads = 4)]
async fn two_hundred_changes_with_five_requests_on_their_way_bring_nothing_of_the_old_file() {
    let runs: Vec<_> = (0..25).map(|run| tokio::spawn(eight_changes(run))).collect();
    let mut right = 0;
    for run in runs {
        right += run.await.expect("a call");
    }
    println!("200 changes: nothing of an old file, and {right} times a card of the new one");
    assert_eq!(right, 200, "the checks go on for the new file");
}

/// Our user picked the wrong person and puts it right at once: the right file is there without a wait.
#[tokio::test]
async fn a_file_that_was_just_opened_does_not_wait_for_its_pack() {
    let world = World::simple().await;
    world.files.has(&pack("p_sara", 8_000));
    let mut app = world.call(&with_file(1, "p_james", ticket("31", "12", "c-1"))).await;
    pick(&mut app, 1, "p_sara").await;
    app.stay(A_MOMENT).await;
    assert_eq!(world.files.times(), 2);
    app.at_ms = 1_000;
    say_price(&mut app, 1, 5_000).await;
    assert_eq!(cards(&app.stay(A_MOMENT).await).iter().map(said).collect::<Vec<_>>(), [Some(5_000)]);
}

/// The other person's name is on the screen of the meeting: the app may show it, but only a ticket of the server opens a file,
/// and it gives one when our user has picked it.
#[tokio::test]
async fn a_name_that_only_the_app_says_opens_no_file() {
    let world = World::simple().await;
    world.files.has(&pack("p_sara", 8_000));
    let mut app = world.call(&ticket("31", "12", "c-1")).await;
    for (n, name) in (1..).zip(["p_james", "p_sara", "James", "MARKPERSON", "p_james ", "P_JAMES", "p_jame", "p_james", "p_sara", ""]) {
        let mut state = state(Some(name));
        state["sides"]["them"]["name"] = json!("James");
        app.say("call.state", state).await;
        app.at_ms = u64::from(n) * 2_000 + 1_000;
        say_price(&mut app, n, 7_000).await;
        let came = app.stay(Duration::from_millis(60)).await;
        assert_eq!(cards(&came), Vec::<Value>::new(), "{name}");
        assert!(!came.iter().any(|message| message.to_string().contains("MARKQUOTE")), "{name}");
    }
    assert_eq!(world.files.times(), 0, "no pack");
    // Without a file only what was said in this call is looked at, and no question knows a topic of anybody.
    for body in world.model.asked.lock().unwrap().iter() {
        let body: Value = serde_json::from_str(body).expect("JSON");
        assert_eq!(block(&body, 0, "file")["topics"], json!([]));
    }
}

/// The app is away when the card of James is made. Before it is back, our user has picked Sara, or James was deleted: the relay
/// kept the card for the next connection, and it says none of it.
#[tokio::test]
async fn a_card_that_waited_for_the_next_connection_goes_with_its_person() {
    for deleted in [false, true] {
        let world = World::simple().await;
        let mut sara = pack("p_sara", 8_000);
        sara["topics"][0]["deal"]["proof"][0]["quote"] = json!("Eight thousand for the website");
        world.files.has(&sara);
        world.model.takes_ms.store(200, Ordering::SeqCst);
        let claims = |n: u64, file_id: &str| with_file(n, file_id, ticket("31", "12", "c-1"));
        let mut app = world.call(&claims(1, "p_james")).await;
        say_price(&mut app, 1, 7_000).await;
        app.has_read().await;
        drop(app);
        sleep(Duration::from_millis(1_050)).await;
        assert_eq!(world.model.times(), 1, "the card was made while nobody was there");
        // The same person comes back: it is still there. That is what the next connection must not get.
        let app = world.relay.open(&claims(1, "p_james")).await.expect("its place");
        drop(app);
        sleep(Duration::from_millis(1_050)).await;
        let mut app = if deleted {
            world.files.packs.lock().unwrap().remove("p_james");
            world.relay.calls.take_file("c-1", 1);
            world.relay.open(&number(2, ticket("31", "12", "c-1"))).await.expect("its place")
        } else {
            world.relay.open(&claims(2, "p_sara")).await.expect("its place")
        };
        app.at_ms = 4_000;
        app.say("call.state", state((!deleted).then_some("p_sara"))).await;
        let came = app.stay(A_MOMENT * 2).await;
        assert!(cards(&came).iter().all(|card| card == "file_changed"), "deleted: {deleted}: {came:?}");
        assert!(!came.iter().any(|message| message.to_string().contains("MARKQUOTE") || message.to_string().contains("7000")), "deleted: {deleted}: {came:?}");
        app.at_ms = 7_000;
        say_price(&mut app, 3, 5_000).await;
        let came = cards(&app.stay(A_MOMENT * 3).await);
        if deleted {
            assert_eq!(came, Vec::<Value>::new(), "no file, no deal to compare with");
        } else {
            assert_eq!(came.iter().map(said).collect::<Vec<_>>(), [Some(5_000)]);
        }
    }
}
