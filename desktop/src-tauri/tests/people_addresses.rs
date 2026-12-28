//! People & projects against an in-process HTTP server (docs/MADAD_API.md): the paths and bodies the desktop sends, an
//! answer without a body, and what the page hears of a refusal: the code, and no word of what was typed.

mod common;

use desktop_lib::error::{AppError, Connection, NetworkFailure};
use desktop_lib::net::api::ApiClient;
use desktop_lib::people::{fact_body, page_path, path, place_body, project_path, refusal, rule_body};
use reqwest::Method;
use serde_json::json;

use common::{MockServer, Reply, Router};

const TOKEN: &str = "7|eld_TOKEN_PLACEHOLDER";
const JAMES: &str = "01JBACME000000000000000000";
const RULE: &str = "01JBRULE000000000000000000";

fn client(server: &MockServer) -> ApiClient {
    common::init_tls();
    ApiClient::new(&server.base_url(), &[], Some(TOKEN.to_string())).expect("local client")
}

#[tokio::test]
async fn each_address_is_asked_as_the_server_has_it() {
    let project = format!("/api/madad/projects/{JAMES}");
    let server = MockServer::start(
        Router::new()
            .fixed("GET", "/api/madad/projects", Reply::json(200, json!({"projects": [], "loose": {"count": 0, "calls": []}, "suggestion": null})))
            .fixed("PATCH", &project, Reply::json(200, json!({"project": {"id": JAMES, "name": "James", "kind": "client"}})))
            .fixed("PUT", &format!("{project}/rules/{RULE}"), Reply::json(200, json!({"data": {"id": RULE}})))
            .fixed("DELETE", &format!("{project}/rules/{RULE}"), Reply::empty(204)),
    );
    let api = client(&server);

    assert_eq!(api.people(Method::GET, "projects", None).await.unwrap()["projects"], json!([]));
    api.people(Method::PATCH, &project_path(JAMES, "").unwrap(), Some(&json!({"kind": "client"}))).await.unwrap();
    let rule = project_path(JAMES, &path("/rules", RULE, "").unwrap()).unwrap();
    api.people(Method::PUT, &rule, Some(&json!({"text": "Not below 4,500 SAR"}))).await.unwrap();
    assert_eq!(api.people(Method::DELETE, &rule, None).await.unwrap(), json!(null), "an answer without a body is no failure");

    let asked = server.requests();
    assert_eq!(asked.iter().map(|r| r.method.as_str()).collect::<Vec<_>>(), ["GET", "PATCH", "PUT", "DELETE"]);
    assert_eq!(asked[1].json(), json!({"kind": "client"}));
}

#[tokio::test]
async fn a_page_of_a_paper_comes_as_its_picture_and_nothing_else_does() {
    const PAPER: &str = "01JBPAPER00000000000000000";
    let png = b"\x89PNG\r\n\x1a\nthe page".to_vec();
    let address = |page: u32| format!("/api/madad/projects/{JAMES}/files/{PAPER}/pages/{page}");
    let picture = Reply { status: 200, headers: vec![("Content-Type".into(), "image/png".into())], body: png.clone() };
    let server = MockServer::start(
        Router::new()
            .fixed("GET", &address(2), picture)
            .fixed("GET", &address(3), Reply::html(200, "<p>Sign in to this network</p>"))
            .fixed("GET", &address(9), Reply::json(404, json!({"message": "Page not found.", "code": "page_not_found"}))),
    );
    let api = client(&server);
    let of = |page| page_path(JAMES, PAPER, page).unwrap();

    assert_eq!(api.people_picture(&of(2)).await.unwrap(), png);
    assert!(api.people_picture(&of(3)).await.is_err(), "a page of the network's own is no page of the paper");
    assert_eq!(refusal(api.people_picture(&of(9)).await.unwrap_err()).code(), Some("page_not_found"));
    for (id, file, page) in [("..", PAPER, 1), (JAMES, "a/b", 1), (JAMES, PAPER, 0)] {
        assert_eq!(page_path(id, file, page).unwrap_err().code(), Some("not_found"));
    }
}

#[tokio::test]
async fn a_refusal_is_its_code_and_repeats_no_word() {
    let rules = format!("/api/madad/projects/{JAMES}/rules");
    let server = MockServer::start(Router::new().fixed("POST", &rules, Reply::json(422, json!({"message": "No number in: marker words", "code": "rule_needs_number"}))));

    let body = json!({"text": "marker words"});
    let e = refusal(client(&server).people(Method::POST, &project_path(JAMES, "/rules").unwrap(), Some(&body)).await.unwrap_err());

    assert_eq!(e.code(), Some("rule_needs_number"));
    let told = serde_json::to_string(&e).unwrap();
    assert!(!told.contains("marker"), "{told}");
}

#[test]
fn no_connection_is_offline_and_what_has_no_code_is_failed() {
    assert_eq!(refusal(AppError::Network(NetworkFailure { kind: Connection::TimedOut, detail: "timed out".into() })).code(), Some("offline"));
    assert_eq!(refusal(AppError::msg("marker words")).code(), Some("failed"));
    assert!(matches!(refusal(AppError::NotPaired), AppError::NotPaired), "the app's own sign-in answers this one");
}

#[test]
fn only_an_id_becomes_a_part_of_an_address() {
    assert_eq!(project_path(JAMES, "/where").unwrap(), format!("projects/{JAMES}/where"));
    assert_eq!(project_path(JAMES, "/speak").unwrap(), format!("projects/{JAMES}/speak"));
    for id in ["", "..", "a/b", "a?b", "a b", "%2e%2e"] {
        assert_eq!(project_path(id, "").unwrap_err().code(), Some("not_found"), "{id:?}");
    }
}

#[test]
fn a_body_holds_only_what_the_address_knows() {
    assert_eq!(fact_body("right", Some("5,000")), json!({"answer": "right"}));
    assert_eq!(fact_body("fix", Some("4,500")), json!({"answer": "fix", "text": "4,500"}));
    assert_eq!(place_body(Some("PK"), Some("karachi")), json!({"country": "PK", "city": "karachi"}));
    assert_eq!(place_body(Some("US"), None), json!({"country": "US"}));
    assert_eq!(place_body(None, Some("karachi")), json!({"country": null}));
    let fields = json!({"text": "Not below 4,500 SAR", "op": "at_least", "kind": "price", "value": 1, "private": false});
    assert_eq!(rule_body(fields.as_object().unwrap()), json!({"text": "Not below 4,500 SAR", "op": "at_least", "kind": "price"}));
}

/// The lock is asked before the server on both ways that a command can go: for an answer, and for a picture.
#[test]
fn nothing_is_read_or_changed_while_the_app_is_locked() {
    let source = include_str!("../src/people.rs");
    let end = |from: &str| from[..from.find("\n}\n").expect("the end of a function")].to_owned();
    for way in ["async fn ask(", "async fn ask_picture("] {
        let ask = end(&source[source.find(way).expect(way)..]);
        let lock = ask.find("ensure_unlocked(state)?").expect("it looks at the lock");
        assert!(lock < ask.find("state.api()").expect("it asks the server"), "first the lock, then the server: {way}");
    }
    let (opens, commands): (Vec<String>, Vec<String>) = source.split("#[tauri::command]\n").skip(1).map(end).partition(|one| one.starts_with("pub fn person_call_page("));
    // It asks the server nothing: it opens a page in the browser, so it looks at the lock itself, and first.
    let [page] = opens.as_slice() else { panic!("one command opens a page of a call: {opens:?}") };
    let lock = page.find("ensure_unlocked(&state)?").expect("it looks at the lock");
    assert!(lock < page.find("open_page(").expect("it opens the page") && !page.contains(".api()"), "first the lock, then the page: {page}");
    assert_eq!(commands.len(), 21);
    for command in commands {
        assert!((command.contains("ask(&state, ") || command.contains("ask_picture(&state, ")) && !command.contains(".api()"), "goes past the lock: {command}");
    }
}
