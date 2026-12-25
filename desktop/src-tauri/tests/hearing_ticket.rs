//! What the app asks the server for before a call goes to the relay (`hearing::app::ticket`, docs/MADAD_API.md, "ticket"):
//! whose file it is, and what becomes of a person the server does not have.

mod common;

use common::{MockServer, Recorded, Reply, Router};
use desktop_lib::hearing::app::ticket;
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
    let given = ticket(&api, "s-1", &person, vec![]).await.map(|grant| grant.token);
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
