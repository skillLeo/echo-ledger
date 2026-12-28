//! "Try a sentence": the server sends what our user typed and the pack of their file, and gets the card a call would show. The
//! server and the model only pretend, on 127.0.0.1, and all words, names and numbers are invented.

mod checks;
mod common;
mod hearing;

use std::sync::atomic::Ordering;
use std::time::Duration;

use assist_relay::checks::try_it::{MOST_BYTES, MOST_LETTERS, PATH, READ_AT_ONCE};
use assist_relay::config::{RelayConfig, Secret};
use assist_relay::internal::{InternalApi, InternalError, sign};
use assist_relay::time::unix_now;
use checks::{A_MOMENT, World, cards, james, pack, say_price, total_of};
use common::{Listening, SECRET, harness, listen_with};
use serde_json::{Value, json};
use tokio::io::{AsyncReadExt, AsyncWriteExt};
use tokio::net::TcpStream;

/// The relay of this world, open for the server.
struct Door {
    world: World,
    relay: Listening,
    server: InternalApi,
}

fn asks(text: &str, pack: &Value) -> Value {
    json!({"text": text, "pack": pack, "wall": "2026-12-22T11:00:00+03:00", "me": {"lang": "ar", "tz": "Asia/Riyadh", "country": "SA"},
           "them": {"lang": "en", "tz": "Europe/London", "country": "GB"}})
}

impl Door {
    async fn of(world: World) -> Door {
        let mut config = RelayConfig::built_in();
        config.calls.enabled = true;
        let mut harness = harness(config);
        harness.state.calls = world.relay.calls.clone();
        let relay = listen_with(harness).await;
        let server = InternalApi::new(&format!("http://{}", relay.addr), vec![Secret::new(SECRET)]).expect("an address");
        Door { world, relay, server }
    }

    async fn ask(&self, asked: &Value) -> Result<Value, InternalError> {
        let answer = self.server.ask(PATH, asked.to_string().into_bytes()).await?;
        Ok(serde_json::from_slice(&answer).expect("JSON"))
    }

    async fn tries(&self, text: &str, pack: &Value) -> Value {
        self.ask(&asks(text, pack)).await.expect("an answer")
    }

    /// A request word for word: its status and its body.
    async fn raw(&self, method: &str, path: &str, headers: &[(&str, String)], body: &str) -> (u16, String) {
        let mut stream = TcpStream::connect(self.relay.addr).await.expect("a connection");
        let headers: String = headers.iter().map(|(name, value)| format!("{name}: {value}\r\n")).collect();
        let head = format!("{method} {path} HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\nContent-Length: {}\r\n{headers}\r\n", body.len());
        // In one piece: it may be refused before all of it is there, and a rest that nobody reads would take the answer with it.
        let _ = stream.write_all([head.as_bytes(), body.as_bytes()].concat().as_slice()).await;
        let mut answer = String::new();
        let _ = stream.read_to_string(&mut answer).await;
        let status = answer.split(' ').nth(1).and_then(|status| status.parse().ok()).unwrap_or_else(|| panic!("no answer: {answer}"));
        (status, answer.split_once("\r\n\r\n").map(|(_, body)| body.to_owned()).unwrap_or_default())
    }
}

impl Door {
    /// Sends the head of a request and nothing of the body it promises.
    async fn promises_a_body(&self, at: i64) -> TcpStream {
        let mut stream = TcpStream::connect(self.relay.addr).await.expect("a connection");
        let head = format!(
            "POST {PATH} HTTP/1.1\r\nHost: localhost\r\nContent-Length: {MOST_BYTES}\r\nX-Assist-Timestamp: {at}\r\nX-Assist-Signature: {}\r\n\r\n",
            "0".repeat(64)
        );
        stream.write_all(head.as_bytes()).await.expect("sent");
        stream
    }

    /// Asks again until the answer is `wanted`, for two seconds at most.
    async fn hears(&self, asked: &Value, wanted: Result<(), InternalError>) -> bool {
        for _ in 0..40 {
            if self.ask(asked).await.map(|_| ()) == wanted {
                return true;
            }
            tokio::time::sleep(Duration::from_millis(50)).await;
        }
        false
    }
}

/// What the person sees of a card. Its number and its time belong to the call.
fn seen(card: &Value) -> Value {
    let mut card = card.clone();
    card.as_object_mut().expect("a card").retain(|field, _| !matches!(field.as_str(), "id" | "since_ms" | "why"));
    for proof in card["proof"].as_array_mut().into_iter().flatten() {
        let proof = proof.as_object_mut().expect("a proof");
        proof.retain(|field, _| !matches!(field.as_str(), "line_id" | "fact_id" | "start_ms" | "end_ms"));
    }
    card
}

#[tokio::test]
async fn it_is_the_card_that_a_call_shows_for_the_same_words() {
    let world = World::simple().await;
    let mut call = world.call(&james()).await;
    say_price(&mut call, 1, 6_000).await;
    let in_call = cards(&call.stay(A_MOMENT).await);
    assert_eq!(in_call.len(), 1, "{in_call:?}");

    let door = Door::of(world).await;
    let tried = door.tries("The website is 6000 riyals.", &pack("p_james", 5_000)).await;
    assert_eq!(tried["answer"], "card");
    assert_eq!(seen(&tried["card"]), seen(&in_call[0]));
    // The call has asked once, and this once: it has asked for no pack, and it is no call of its own.
    assert_eq!((door.world.model.times(), door.world.files.times(), door.world.relay.calls.len()), (2, 1, 1));
}

/// The server names both kinds of checks for this person as in the ticket of a call. What is no list of cards is ignored there too.
/// Where only a check that is off had something to say, the answer is not that all is well.
#[tokio::test]
async fn a_check_that_is_off_for_this_person_shows_no_card_and_one_on_trial_says_so() {
    let door = Door::of(World::simple().await).await;
    let mut asked = asks("The website is 6000 riyals.", &pack("p_james", 5_000));
    for (quiet, trial, says) in [
        (json!(null), json!(null), ("card", None)),
        (json!([2]), json!([2, 9]), ("card", None)),
        (json!("1"), json!({"1": true}), ("card", None)),
        (json!([1]), json!(null), ("off", None)),
        (json!([1]), json!([1]), ("off", None)),
        (json!([2]), json!([1]), ("card", Some(true))),
    ] {
        (asked["quiet"], asked["trial"]) = (quiet.clone(), trial.clone());
        let tried = door.ask(&asked).await.expect("an answer");
        assert_eq!((tried["answer"].as_str(), tried["card"]["trial"].as_bool()), (Some(says.0), says.1), "{quiet} {trial}: {tried}");
        assert_eq!(tried.get("card").is_some(), says.0 == "card", "{tried}");
    }
    // The agreed price: no check has anything to say, off or not.
    let mut agreed = asks("The website is 5000 riyals.", &pack("p_james", 5_000));
    agreed["quiet"] = json!([1, 2, 3, 4, 6]);
    assert_eq!(door.ask(&agreed).await.expect("an answer")["answer"], "quiet");
}

/// The two kinds that the relay itself holds back, as people have it: extra work, and a day on which one side does not work.
#[tokio::test]
async fn a_kind_that_the_relay_holds_back_is_off_too_and_comes_for_a_person_of_our_trial() {
    let knows = |asked: &Value| {
        let mut look = total_of("t-website");
        let includes = if asked.to_string().contains("mobile app.") { json!(["t-app"]) } else { json!([]) };
        look["facts"] = asked["line"]["facts"].as_array().into_iter().flatten().map(|fact| json!({"f": fact["f"], "topic": "t-website", "is": "total", "use": "now", "better": "unknown", "covers": []})).collect();
        look["includes"] = includes;
        look
    };
    let door = Door::of(World::as_people_have_it(knows).await).await;
    for (text, check) in [("The website is 5000 riyals with the mobile app.", 3), ("Let's go live with the website on Friday the 8th of January.", 4)] {
        let mut asked = asks(text, &pack("p_james", 5_000));
        for (quiet, trial, says) in [
            (json!([1, 2, 3, 4, 6]), json!(null), ("off", None)),
            // A relay that is built for the trial holds nothing back by itself.
            (json!(null), json!(null), (if assist_relay::IS_TRIAL { "card" } else { "off" }, None)),
            (json!(null), json!([1, 2, 3, 4, 6]), ("card", Some(true))),
            (json!([check]), json!([1, 2, 3, 4, 6]), ("off", None)),
        ] {
            (asked["quiet"], asked["trial"]) = (quiet.clone(), trial.clone());
            let tried = door.ask(&asked).await.expect("an answer");
            assert_eq!((tried["answer"].as_str(), tried["card"]["trial"].as_bool()), (Some(says.0), says.1), "{text} {quiet} {trial}: {tried}");
            assert_eq!(tried["card"]["check"].as_u64(), (says.0 == "card").then_some(check), "{tried}");
        }
    }
}

#[tokio::test]
async fn it_stays_quiet_where_a_call_would_and_asks_nobody_when_there_is_nothing_to_ask() {
    let door = Door::of(World::simple().await).await;
    let agreed = door.tries("The website is 5000 riyals.", &pack("p_james", 5_000)).await;
    assert_eq!((&agreed["answer"], agreed.get("card")), (&json!("quiet"), None));
    assert_eq!(door.world.model.times(), 1);

    // Without a number, a topic or a question there is nothing to ask. (A question of theirs may have its answer in the file.)
    let small_talk = door.tries("Good morning, it is nice to hear you.", &pack("p_james", 5_000)).await;
    assert_eq!(small_talk, json!({"answer": "quiet", "micro_usd": 0}));
    assert_eq!(door.world.model.times(), 1);
}

#[tokio::test]
async fn a_rule_of_our_user_says_so_and_nothing_of_the_try_stays() {
    let door = Door::of(World::simple().await).await;
    let tried = door.tries("The website is 4000 riyals.", &pack("p_sara", 4_000)).await;
    assert_eq!((&tried["answer"], &tried["card"]["private"]), (&json!("card"), &json!(true)), "{tried}");
    // The next one with a pack that has no rule knows of none.
    let mut other = pack("p_sara", 4_000);
    other["private"]["rules"] = json!([]);
    assert_eq!(door.tries("The website is 4000 riyals.", &other).await["answer"], "quiet");
}

#[tokio::test]
async fn without_an_answer_of_the_model_it_never_says_that_there_is_nothing() {
    let door = Door::of(World::simple().await).await;
    // Only the model can say what this price is for: no rule of the checks knows what a fridge has to do with it.
    let ask = asks("It is 6000 riyals now with the fridge.", &pack("p_james", 5_000));
    door.world.model.takes_ms.store(4_000, Ordering::SeqCst);
    let slow = door.ask(&ask).await.expect("an answer");
    assert_eq!((&slow["answer"], door.world.model.times()), (&json!("not_checked"), 2), "it asks a second time, and then says so");
    assert!(slow["micro_usd"].as_u64() > Some(0), "both have to be paid: {slow}");
    // Where the words themselves say it, the rules of a call decide without the model, and one question is enough.
    let plain = door.tries("The website is 6000 riyals.", &pack("p_james", 5_000)).await;
    assert_eq!((&plain["answer"], door.world.model.times()), (&json!("card"), 3), "{plain}");

    // What it says does not fit the question.
    let door = Door::of(World::with(|_| total_of("t-of-nobody")).await).await;
    assert_eq!(door.ask(&ask).await.expect("an answer")["answer"], "not_checked");

    door.world.switch(|rows| rows["asks"] = json!({}));
    let before = door.world.model.times();
    assert_eq!(door.ask(&ask).await.expect("an answer"), json!({"answer": "not_checked", "micro_usd": 0}));
    assert_eq!(door.world.model.times(), before, "switched off, nothing leaves");
}

#[tokio::test]
async fn the_server_hears_what_it_cost_and_no_call_pays_for_it() {
    let door = Door::of(World::simple().await).await;
    let tried = door.tries("The website is 6000 riyals.", &pack("p_james", 5_000)).await;
    let bills = door.world.bills.0.lock().unwrap().clone();
    assert_eq!(bills.iter().map(|bill| (bill.call.as_str(), bill.kind)).collect::<Vec<_>>(), [("try", "first_look")]);
    assert_eq!(tried["micro_usd"].as_u64(), Some(bills[0].micro_usd));
    assert!(bills[0].micro_usd > 0);
}

#[tokio::test]
async fn only_the_server_may_ask_and_only_while_there_are_calls() {
    let door = Door::of(World::simple().await).await;
    let text = asks("The website is 6000 riyals.", &pack("p_james", 5_000)).to_string();
    let body = text.as_str();
    let now = unix_now();
    let secret = Secret::new(SECRET);
    let signed = |secret: &Secret, at: i64, path: &str, body: &str| {
        vec![("X-Assist-Timestamp", at.to_string()), ("X-Assist-Signature", sign(secret, at, "POST", path, body.as_bytes()))]
    };
    let good = signed(&secret, now, PATH, body);
    let other_time = vec![("X-Assist-Timestamp", (now + 1).to_string()), good[1].clone()];
    let no_time = |time: &str| vec![("X-Assist-Timestamp", time.to_owned()), good[1].clone()];
    let refused = [
        ("nothing", Vec::new(), PATH, body),
        ("no signature", good[..1].to_vec(), PATH, body),
        ("no time", good[1..].to_vec(), PATH, body),
        ("another secret", signed(&Secret::new("another-secret-for-tests-only-0123456789"), now, PATH, body), PATH, body),
        ("other words", signed(&secret, now, PATH, "{}"), PATH, body),
        ("for another address", signed(&secret, now, "/api/internal/madad/calls/pack", body), PATH, body),
        ("too old", signed(&secret, now - 120, PATH, body), PATH, body),
        ("another time than signed", other_time, PATH, body),
        ("no number", no_time("soon"), PATH, body),
        ("a time below everything", no_time(&i64::MIN.to_string()), PATH, body),
        ("a time above everything", no_time("99999999999999999999"), PATH, body),
        ("a question behind the address", good.clone(), "/v1/madad/try?a=1", body),
    ];
    for (what, headers, path, body) in refused {
        let (status, answer) = door.raw("POST", path, &headers, body).await;
        assert_eq!(status, 401, "{what}");
        assert!(answer.contains("unauthenticated") && !answer.contains("MARK"), "{what}: {answer}");
    }
    assert_eq!(door.raw("GET", PATH, &good, "").await.0, 405);
    assert_eq!(door.world.model.times(), 0, "nobody was asked");
    assert_eq!(door.raw("POST", PATH, &good, body).await.0, 200);

    let mut config = (*door.world.relay.config.get()).clone();
    config.calls.enabled = false;
    door.world.relay.config.set(config);
    assert_eq!(door.raw("POST", PATH, &good, body).await.0, 404);
}

#[tokio::test]
async fn what_cannot_be_read_is_said_without_a_word_of_it() {
    let door = Door::of(World::simple().await).await;
    let good = pack("p_james", 5_000);
    let mut later = good.clone();
    later["pack"] = json!("2.0");
    let mut nowhere = asks("The website is 6000 riyals.", &good);
    nowhere.as_object_mut().expect("a question").remove("them");
    let long = "a".repeat(MOST_LETTERS + 1);
    for asked in [asks("  ", &good), asks(&long, &good), asks("MARKWORD 6000", &later), asks("MARKWORD 6000", &json!(7)), nowhere, json!([])] {
        assert_eq!(door.ask(&asked).await, Err(InternalError::Status(422)));
    }
    let huge = asks(&"a".repeat(MOST_BYTES), &good);
    // The answer may come while it is still sent.
    assert!(matches!(door.ask(&huge).await, Err(InternalError::Status(413) | InternalError::Network)));
    assert_eq!(door.world.model.times(), 0);
}

/// Three hundred letters in a language whose letters take several bytes are three hundred letters.
#[tokio::test]
async fn a_long_sentence_in_arabic_letters_is_read() {
    let door = Door::of(World::simple().await).await;
    let text = "ن".repeat(MOST_LETTERS);
    assert_eq!(door.tries(&text, &pack("p_james", 5_000)).await["answer"], "quiet");
}

#[tokio::test]
async fn so_many_at_once_and_the_next_one_hears_that_it_is_full() {
    let door = Door::of(World::simple().await).await;
    door.world.model.takes_ms.store(500, Ordering::SeqCst);
    let ask = asks("The website is 6000 riyals.", &pack("p_james", 5_000));
    let all = futures_util::future::join_all((0..12).map(|_| door.ask(&ask))).await;
    let full = all.iter().filter(|answer| **answer == Err(InternalError::Status(503))).count();
    assert_eq!((full, all.iter().filter(|answer| answer.is_ok()).count()), (4, 8));
    tokio::time::sleep(Duration::from_millis(50)).await;
    assert!(door.ask(&ask).await.is_ok(), "the places are free again");
}

#[tokio::test]
async fn only_so_many_bodies_are_read_before_it_is_known_whose_they_are() {
    let door = Door::of(World::simple().await).await;
    let ask = asks("The website is 5000 riyals.", &pack("p_james", 5_000));
    let mut waiting = Vec::new();
    for _ in 0..READ_AT_ONCE {
        waiting.push(door.promises_a_body(unix_now()).await);
    }
    assert!(door.hears(&ask, Err(InternalError::Status(503))).await, "all places are taken");
    waiting.clear();
    assert!(door.hears(&ask, Ok(())).await, "whoever hangs up gives the place back");
}

#[tokio::test]
async fn a_time_that_does_not_count_is_refused_before_the_body_comes() {
    let door = Door::of(World::simple().await).await;
    for at in [unix_now() - 120, unix_now() + 120, 0] {
        let mut stream = door.promises_a_body(at).await;
        let mut start = [0_u8; 12];
        let answered = tokio::time::timeout(Duration::from_secs(2), stream.read_exact(&mut start)).await;
        assert!(answered.is_ok_and(|read| read.is_ok()), "it waits for the body");
        assert_eq!(&start, b"HTTP/1.1 401");
    }
}
