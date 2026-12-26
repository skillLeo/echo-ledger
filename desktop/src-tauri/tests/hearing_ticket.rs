//! What the app asks the server for before a call goes to the relay (`hearing::app::ticket`, docs/MADAD_API.md, "ticket"):
//! whose file it is, and what becomes of a person the server does not have.

mod common;

use std::sync::{Arc, Mutex};

use common::{MockServer, Recorded, Reply, Router};
use desktop_lib::hearing::app::{Choice, ticket};
use desktop_lib::hearing::sender::NoTicket;
use desktop_lib::madad::call::Person;
use desktop_lib::net::api::ApiClient;
use serde_json::{Value, json};

const PATH: &str = "/api/madad/calls/s-1/ticket";

fn given() -> Reply {
    Reply::json(200, json!({"url": "wss://relay.example.com/v1/call", "token": "t1", "expires_at": "2026-12-25T12:15:00+00:00", "rights": ["ear2"]}))
}

fn no(status: u16, code: &str) -> Reply {
    Reply::json(status, json!({"code": code, "message": "No."}))
}

/// Asks with this person, and gives what the server was asked and what came of it.
async fn ask(person: Person, answers: fn(&Value) -> Reply) -> (Vec<Value>, Result<String, NoTicket>) {
    common::init_tls();
    let server = MockServer::start(Router::new().route("POST", PATH, move |request: &Recorded, _| answers(&request.json()).into()));
    let api = ApiClient::new(&server.base_url(), &[], Some("7|eld_TOKEN_PLACEHOLDER".into())).unwrap();
    let given = ticket(&api, "s-1", &person, &Mutex::default(), vec![]).await.map(|grant| grant.token);
    (server.requests_to("POST", PATH).iter().map(Recorded::json).collect(), given)
}

#[tokio::test]
async fn the_ticket_names_the_picked_person_and_nobody_picked_is_the_body_it_always_was() {
    for (person, body) in [
        (Person::AsBefore, json!({})),
        (Person::Nobody, json!({"file_id": null})),
        (Person::Is("01JF3QPERSON".into()), json!({"file_id": "01JF3QPERSON"})),
    ] {
        assert_eq!(ask(person, |_| given()).await, (vec![body], Ok("t1".into())));
    }
}

/// Deleted a moment ago, or not shared any more: the call keeps its second hearing, without a file.
#[tokio::test]
async fn a_person_the_server_does_not_have_costs_the_call_only_the_file() {
    let person = || Person::Is("p_gone".into());
    let both = vec![json!({"file_id": "p_gone"}), json!({"file_id": null})];
    let answer = ask(person(), |body| if body["file_id"].is_null() { given() } else { no(404, "file_not_found") }).await;
    assert_eq!(answer, (both.clone(), Ok("t1".into())));
    let answer = ask(person(), |body| if body["file_id"].is_null() { given() } else { no(422, "validation_failed") }).await;
    assert_eq!(answer, (both, Ok("t1".into())));
    // Any other no is one for the call, and is not asked again.
    for (status, code, means) in [
        (404, "session_not_found", NoTicket::Never),
        (402, "budget_exhausted", NoTicket::Never),
        (403, "turned_off", NoTicket::Never),
        (429, "rate_limited", NoTicket::Later),
        (503, "relay_unavailable", NoTicket::Later),
    ] {
        let answers: fn(&Value) -> Reply = match status {
            404 => |_| no(404, "session_not_found"),
            402 => |_| no(402, "budget_exhausted"),
            403 => |_| no(403, "turned_off"),
            429 => |_| no(429, "rate_limited"),
            _ => |_| no(503, "relay_unavailable"),
        };
        assert_eq!(ask(person(), answers).await, (vec![json!({"file_id": "p_gone"})], Err(means)), "{status} {code}");
    }
}

/// The server with one call: a pick counts when it names no number, or the one of the choice that counts (CallTicket.php).
#[derive(Default)]
struct Files {
    file: Option<String>,
    number: u64,
    /// What becomes of the next questions. After them every one is answered.
    next: Vec<Fate>,
    /// An older server says nothing of the file beside the ticket.
    is_old: bool,
}

#[derive(Clone, Copy, PartialEq)]
enum Fate {
    /// It never got there.
    NotAsked,
    /// It counts, and the app never hears of it.
    NotAnswered,
}
use Fate::{NotAnswered, NotAsked};

impl Files {
    fn moves(&mut self, file: Option<&str>) {
        (self.file, self.number) = (file.map(str::to_string), self.number + 1);
    }

    fn answers(&mut self, body: &Value) -> Reply {
        let fate = if self.next.is_empty() { None } else { Some(self.next.remove(0)) };
        if fate == Some(NotAsked) {
            return no(503, "relay_unavailable");
        }
        if body["file_id"] == "p_gone" {
            return no(404, "file_not_found");
        }
        let file = body["file_id"].as_str();
        if body.get("file_id").is_some() && self.file.as_deref() != file && body.get("file_v").is_none_or(|number| *number == self.number) {
            self.moves(file);
        }
        if fate == Some(NotAnswered) {
            return no(502, "");
        }
        let mut answer = json!({"url": "wss://relay.example.com/v1/call", "token": "t1", "expires_at": "2026-12-25T12:15:00+00:00", "rights": []});
        if !self.is_old {
            (answer["file_id"], answer["file_v"]) = (json!(self.file), json!(self.number));
        }
        Reply::json(200, answer)
    }
}

/// A call whose person our user picks here and moves on the website.
struct Call {
    server: MockServer,
    api: ApiClient,
    files: Arc<Mutex<Files>>,
    choice: Mutex<Choice>,
}

impl Call {
    fn new(is_old: bool) -> Self {
        common::init_tls();
        let files = Arc::new(Mutex::new(Files { is_old, ..Files::default() }));
        let has = files.clone();
        let server = MockServer::start(Router::new().route("POST", PATH, move |request: &Recorded, _| has.lock().unwrap().answers(&request.json()).into()));
        let api = ApiClient::new(&server.base_url(), &[], Some("7|eld_TOKEN_PLACEHOLDER".into())).unwrap();
        Self { server, api, files, choice: Mutex::default() }
    }

    fn next(&self, next: &[Fate]) {
        self.files.lock().unwrap().next = next.to_vec();
    }

    fn moves(&self, file: Option<&str>) {
        self.files.lock().unwrap().moves(file);
    }

    /// Asks for a ticket; gives the bodies that went out for it, and whose file the call has then.
    async fn asks(&self, person: Person) -> (Vec<Value>, Option<String>) {
        let before = self.server.requests_to("POST", PATH).len();
        let _ = ticket(&self.api, "s-1", &person, &self.choice, vec![]).await;
        (self.server.requests_to("POST", PATH)[before..].iter().map(Recorded::json).collect(), self.files.lock().unwrap().file.clone())
    }
}

fn is(id: &str) -> Person {
    Person::Is(id.into())
}

#[tokio::test]
async fn a_pick_told_again_never_undoes_a_move_on_the_website() {
    let james = json!({"file_id": "p_james"});
    for moved in [Some("p_sara"), None] {
        // In the first ticket of the call, and later in it.
        for number in [0, 2] {
            let call = Call::new(false);
            for file in ["p_1", "p_2"].iter().take(number) {
                call.moves(Some(file));
            }
            if number > 0 {
                call.asks(Person::AsBefore).await;
            }
            call.next(&[NotAnswered]);
            assert_eq!(call.asks(is("p_james")).await, (vec![james.clone()], Some("p_james".into())), "the server has it, and the app does not know");
            call.moves(moved);
            let again = json!({"file_id": "p_james", "file_v": number});
            assert_eq!(call.asks(is("p_james")).await, (vec![again], moved.map(str::to_string)));
            // Picked after that, it is the newest again.
            assert_eq!(call.asks(is("p_james")).await, (vec![james.clone()], Some("p_james".into())));
        }
    }
}

#[tokio::test]
async fn a_pick_that_got_lost_counts_when_it_is_told_again() {
    let call = Call::new(false);
    call.next(&[NotAsked, NotAsked]);
    for _ in 0..3 {
        call.asks(is("p_james")).await;
    }
    assert_eq!(call.asks(Person::AsBefore).await, (vec![json!({})], Some("p_james".into())));
    call.next(&[NotAsked]);
    call.asks(Person::Nobody).await;
    assert_eq!(call.asks(Person::Nobody).await, (vec![json!({"file_id": null, "file_v": 1})], None));
}

/// The number in the app is too old then, but nobody moved the call: the newest pick counts.
#[tokio::test]
async fn a_newer_pick_counts_after_one_whose_answer_was_lost() {
    let call = Call::new(false);
    call.next(&[NotAnswered]);
    call.asks(is("p_james")).await;
    assert_eq!(call.asks(is("p_sara")).await, (vec![json!({"file_id": "p_sara"})], Some("p_sara".into())));

    // The newer one is lost too, and told again on top of a number that our own older pick has made too old.
    for (older, newer) in [(vec!["p_james"], Person::Nobody), (vec!["p_james", "p_sara"], is("p_omar"))] {
        let call = Call::new(false);
        for file in &older {
            call.next(&[NotAnswered]);
            call.asks(is(file)).await;
        }
        call.next(&[NotAsked]);
        call.asks(newer.clone()).await;
        let (bodies, file) = call.asks(newer.clone()).await;
        assert_eq!((bodies.len(), file), (2, match newer { Person::Is(id) => Some(id), _ => None }), "{older:?}");
        assert!(bodies[1].get("file_v").is_none());
    }
}

#[tokio::test]
async fn a_new_pick_counts_after_a_move_the_app_never_heard_of() {
    let call = Call::new(false);
    call.asks(is("p_james")).await;
    call.moves(Some("p_sara"));
    assert_eq!(call.asks(is("p_omar")).await, (vec![json!({"file_id": "p_omar"})], Some("p_omar".into())));
}

#[tokio::test]
async fn a_person_the_server_lost_and_an_older_server_change_nothing() {
    // Nobody in place of the person who is gone: told again, it leaves a move alone too.
    let call = Call::new(false);
    call.asks(is("p_james")).await;
    call.files.lock().unwrap().next = vec![];
    let gone = json!({"file_id": "p_gone"});
    assert_eq!(call.asks(is("p_gone")).await, (vec![gone.clone(), json!({"file_id": null})], None));

    // A server that names no number gets none.
    let call = Call::new(true);
    call.asks(Person::AsBefore).await;
    call.next(&[NotAsked]);
    call.asks(is("p_james")).await;
    assert_eq!(call.asks(is("p_james")).await, (vec![json!({"file_id": "p_james"})], Some("p_james".into())));
}
