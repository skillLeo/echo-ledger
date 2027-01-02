//! The call is saved in the file our user picked last: at once when nobody else can see that file, after one question when
//! somebody can, never when nothing of the call is kept, and never over what our user filed by hand.

mod common;

use std::path::Path;
use std::sync::Mutex;

use serde_json::{Value, json};

use common::{MockServer, Reply, Router};
use desktop_lib::error::AppError;
use desktop_lib::madad::after::Picked;
use desktop_lib::madad::filing::{self, Ask, FILE, Kept, Pressed, Seen};
use desktop_lib::net::api::ApiClient;
use desktop_lib::net::uploader::PendingUpload;

const MEMBERS: &str = "/api/clients/james/members";
const SESSION: &str = "/api/sessions/S1";
/// The open questions are the app's, so the tests that read them take turns.
static QUESTIONS: tokio::sync::Mutex<()> = tokio::sync::Mutex::const_new(());

fn api(server: &MockServer) -> ApiClient {
    ApiClient::new(&server.base_url(), &[], Some("7|eld_TOKEN_PLACEHOLDER".into())).expect("local client")
}

/// A recording with a folder, as it stands in the queue.
fn recording(data: &Path, name: &str) -> PendingUpload {
    let dir = data.join(name);
    std::fs::create_dir_all(&dir).unwrap();
    PendingUpload { dir, client_ref: name.into(), ..PendingUpload::default() }
}

fn seen_by(people: &[&str], links: usize) -> Reply {
    let people: Vec<Value> = people.iter().map(|name| json!({ "name": name, "email": format!("{name}@example.com"), "ways": [] })).collect();
    Reply::json(200, json!({ "people": people, "links": (0..links).map(|n| json!({ "id": format!("L{n}") })).collect::<Vec<_>>() }))
}

/// What the app makes of that answer.
fn seen(people: &[&str], links: usize) -> Seen {
    let who = people.iter().map(|name| format!("person {name}@example.com")).chain((0..links).map(|n| format!("link L{n}")));
    Seen { people: Some(people.len()), link: links > 0, who: who.collect() }
}

/// The question about a recording, without its number.
fn asked(name: &str) -> Option<(String, Option<String>, Seen)> {
    filing::ask_of(name).map(|Ask { file, was, seen, .. }| (file, was, seen))
}

/// The server cannot say it, or not now.
fn nobody_can_say() -> Seen {
    Seen::default()
}

/// Files it, and says how often the item was stored.
async fn file(api: &ApiClient, item: &mut PendingUpload) -> (Result<(), AppError>, usize) {
    let stored = Mutex::new(0);
    let done = filing::file(api, item, &|_: &PendingUpload| *stored.lock().unwrap() += 1).await;
    (done, stored.into_inner().unwrap())
}

#[tokio::test]
async fn a_file_nobody_else_can_see_gets_the_call_without_a_question_and_again_after_a_time_offline() {
    let data = tempfile::tempdir().unwrap();
    let mut item = recording(data.path(), "alone");
    item.client_id = Some("usual".into());
    item.picked_client = Some("usual".into());
    // Another one first, then the one that counts.
    filing::keep(data.path(), "alone", Some("sara"));
    filing::keep(data.path(), "alone", Some("james"));

    // Nobody answers: the recording waits as it is, and nothing is forgotten.
    let gone = MockServer::start(Router::new());
    let away = ApiClient::new("http://127.0.0.1:1", &[], Some("7|eld_TOKEN_PLACEHOLDER".into())).unwrap();
    let (done, stored) = file(&away, &mut item).await;
    assert!(matches!(done, Err(AppError::Network(_))) && stored == 0 && gone.requests().is_empty());
    assert_eq!(item.client_id.as_deref(), Some("usual"));

    let server = MockServer::start(Router::new().fixed("GET", MEMBERS, seen_by(&[], 0)));
    let (done, stored) = file(&api(&server), &mut item).await;
    assert!(done.is_ok() && stored == 1);
    assert_eq!(item.client_id.as_deref(), Some("james"));
    let picked = desktop_lib::audio::is_picked(item.client_id.as_deref(), item.picked_client.as_deref());
    assert!(!picked, "filed by itself, not picked on its card: its share links wait for the yes");
    assert_eq!(filing::ask_of("alone"), None);
    // It is on the server: nothing is looked up any more.
    item.created_session_id = Some("S1".into());
    let (done, stored) = file(&api(&server), &mut item).await;
    assert!(done.is_ok() && stored == 0 && server.requests().len() == 1);
}

#[tokio::test]
async fn a_call_is_filed_with_the_person_who_was_picked_before_its_folder_was_there() {
    let data = tempfile::tempdir().unwrap();
    let mut picked = Picked::default();
    picked.pick(Some("james".into()), None, |_, _| ());
    // The call is recorded and its record takes the person; the recorder makes the folder a moment later.
    picked.take(Some("early")).unwrap();
    assert_eq!(picked.write(data.path(), "early"), Kept::NoFolder);
    let mut item = recording(data.path(), "early");
    assert_eq!(picked.write(data.path(), "early"), Kept::Written);

    let server = MockServer::start(Router::new().fixed("GET", MEMBERS, seen_by(&[], 0)));
    let (done, stored) = file(&api(&server), &mut item).await;
    assert!(done.is_ok() && stored == 1);
    assert_eq!(item.client_id.as_deref(), Some("james"));
}

#[tokio::test]
async fn a_file_that_was_shared_before_the_next_try_gets_nothing_and_the_call_goes_back_to_where_it_was() {
    let _turn = QUESTIONS.lock().await;
    let data = tempfile::tempdir().unwrap();
    for was in [None, Some("usual".to_owned())] {
        let name = format!("again-{}", was.as_deref().unwrap_or("nowhere"));
        let mut item = recording(data.path(), &name);
        item.client_id = was.clone();
        // Its captions opened a session, and that one is where the recording was.
        item.server_session_id = Some("S1".into());
        filing::keep(data.path(), &name, Some("james"));
        let there = |id: &Option<String>| Reply::json(200, json!({ "id": "S1", "client": id.as_ref().map(|id| json!({ "id": id, "name": id })) }));
        let looks = |members: Reply, session: &Option<String>| MockServer::start(Router::new().fixed("GET", SESSION, there(session)).fixed("GET", MEMBERS, members));

        // Nobody sees it, and the upload that follows does not come through.
        assert_eq!(file(&api(&looks(seen_by(&[], 0), &was)), &mut item).await.1, 1);
        assert_eq!(item.client_id.as_deref(), Some("james"));
        // Still nobody: it stays.
        assert_eq!(file(&api(&looks(seen_by(&[], 0), &was)), &mut item).await.1, 0);
        assert_eq!(item.client_id.as_deref(), Some("james"));
        // Shared meanwhile, or nobody can say any more: back, and the question.
        for (answer, seen) in [(seen_by(&["Sara"], 0), seen(&["Sara"], 0)), (Reply::json(500, json!({ "message": "No." })), nobody_can_say())] {
            assert!(file(&api(&looks(answer, &was)), &mut item).await.0.is_ok());
            assert_eq!(item.client_id, was, "{name}");
            assert_eq!(asked(&name), Some(("james".into(), was.clone(), seen)));
        }
        // Not shared any more: it goes there, and nobody is asked.
        assert_eq!(file(&api(&looks(seen_by(&[], 0), &was)), &mut item).await.1, 1);
        assert_eq!((item.client_id.as_deref(), filing::ask_of(&name)), (Some("james"), None));
        // The file is gone: back again, and the pick is forgotten.
        let gone = Reply::json(404, json!({ "message": "Not found.", "code": "client_not_found" }));
        assert_eq!(file(&api(&looks(gone, &was)), &mut item).await.1, 1);
        assert_eq!(item.client_id, was);
        assert!(!item.dir.join(FILE).exists());
        // On the server it lies there already, by hand or since a try whose answer was lost: nobody takes it out again.
        filing::keep(data.path(), &name, Some("james"));
        assert_eq!(file(&api(&looks(seen_by(&["Sara"], 0), &Some("james".to_owned()))), &mut item).await.1, 1);
        assert_eq!((item.client_id.as_deref(), asked(&name)), (Some("james"), None));
    }
}

#[tokio::test]
async fn a_file_others_can_see_is_asked_about_once_and_gets_nothing_before_the_press() {
    let _turn = QUESTIONS.lock().await;
    let data = tempfile::tempdir().unwrap();
    let cases = [
        ("three", seen_by(&["Sara", "Omar", "Lena"], 0), seen(&["Sara", "Omar", "Lena"], 0)),
        ("link", seen_by(&[], 1), seen(&[], 1)),
        // A server that cannot say it, or not now: the recording goes on, and nothing is taken for private.
        ("old", Reply::json(404, json!({ "message": "Not found.", "code": "not_found" })), nobody_can_say()),
        ("busy", Reply::json(500, json!({ "message": "No." })), nobody_can_say()),
    ];
    for (name, answer, seen) in cases {
        let mut item = recording(data.path(), name);
        filing::keep(data.path(), name, Some("james"));
        let server = MockServer::start(Router::new().fixed("GET", MEMBERS, answer.clone()));
        let (done, stored) = file(&api(&server), &mut item).await;
        assert!(done.is_ok() && stored == 0, "{name}");
        assert_eq!(item.client_id, None, "{name}");
        assert_eq!(asked(name), Some(("james".into(), None, seen.clone())), "{name}");
        // Tried again: the same question is the same one, and one about others is a new one.
        let number = filing::ask_of(name).unwrap().id;
        for (answer, is_same) in [(answer, true), (seen_by(&["Somebody"], 0), false)] {
            let mut again = recording(data.path(), name);
            assert!(file(&api(&MockServer::start(Router::new().fixed("GET", MEMBERS, answer))), &mut again).await.0.is_ok());
            assert_eq!(filing::ask_of(name).unwrap().id == number, is_same, "{name}");
        }
        assert_eq!(server.requests().len(), 1, "{name}: it only looked");
    }
    // Pressed: now it goes there.
    let now = |answer: Reply| MockServer::start(Router::new().fixed("GET", SESSION, Reply::json(200, json!({ "id": "S1", "client": null }))).fixed("GET", MEMBERS, answer).fixed("PATCH", SESSION, Reply::json(200, json!({ "id": "S1" }))));
    let ask = Ask { id: 7, file: "james".into(), was: None, seen: seen(&["Sara", "Omar", "Lena"], 0) };
    assert_eq!(serde_json::to_value(&ask).unwrap(), json!({ "id": 7, "file": "james", "was": null, "people": 3, "link": false }));
    // The press counts for the three that were counted, or fewer.
    for people in [&["Sara", "Omar", "Lena"][..], &["Sara"]] {
        let server = now(seen_by(people, 0));
        assert_eq!(filing::file_now(&api(&server), "S1", &ask).await.unwrap(), Pressed::Filed);
        assert_eq!(server.requests_to("PATCH", SESSION)[0].json(), json!({ "client_id": "james" }));
    }
    // One more, somebody else in the place of one, a new link, or nobody can say it any more: nothing is done, and the
    // question has the new number.
    let more = [
        (seen_by(&["Sara", "Omar", "Lena", "Ali"], 0), seen(&["Sara", "Omar", "Lena", "Ali"], 0)),
        (seen_by(&["Sara", "Omar", "Ali"], 0), seen(&["Sara", "Omar", "Ali"], 0)),
        (seen_by(&["Sara"], 1), seen(&["Sara"], 1)),
        (Reply::json(500, json!({ "message": "No." })), nobody_can_say()),
    ];
    for (answer, seen) in more {
        let server = now(answer);
        assert_eq!(filing::file_now(&api(&server), "S1", &ask).await.unwrap(), Pressed::AskAgain(seen));
        assert!(server.requests_to("PATCH", SESSION).is_empty());
    }
    // "Other people may see it" was about anybody.
    let anybody = Ask { seen: nobody_can_say(), ..ask.clone() };
    assert_eq!(filing::file_now(&api(&now(seen_by(&["Sara"], 1))), "S1", &anybody).await.unwrap(), Pressed::Filed);
    // The file is gone.
    let server = now(Reply::json(404, json!({ "message": "Not found.", "code": "client_not_found" })));
    assert_eq!(filing::file_now(&api(&server), "S1", &ask).await.unwrap(), Pressed::Nothing);
    assert!(server.requests_to("PATCH", SESSION).is_empty());
    filing::forget();
    assert_eq!(filing::ask_of("three"), None, "a sign-in that ends takes the question with it");
}

#[tokio::test]
async fn a_call_nothing_is_kept_of_is_filed_nowhere() {
    let data = tempfile::tempdir().unwrap();
    let server = MockServer::start(Router::new());
    // Only read: there is no folder, and none is made.
    filing::keep(data.path(), "read-only", Some("james"));
    assert_eq!(std::fs::read_dir(data.path()).unwrap().count(), 0);
    // Deleted after the call: the pick goes with the recording.
    let mut item = recording(data.path(), "deleted");
    filing::keep(data.path(), "deleted", Some("james"));
    desktop_lib::recovery::delete_recording_folder(&item.dir);
    // Picked and taken back.
    let mut nobody = recording(data.path(), "nobody");
    filing::keep(data.path(), "nobody", Some("james"));
    filing::keep(data.path(), "nobody", None);
    for item in [&mut item, &mut nobody] {
        let (done, stored) = file(&api(&server), item).await;
        assert!(done.is_ok() && stored == 0 && item.client_id.is_none());
        assert_eq!(filing::ask_of(&item.id()), None);
    }
    assert!(server.requests().is_empty(), "nobody is even asked");
    // What is no id, and a name that leads out of the recordings, are nothing.
    for wrong in ["..", "../deleted", ""] {
        filing::keep(&data.path().join("nobody"), wrong, Some("james"));
    }
    std::fs::write(nobody.dir.join(FILE), "../sessions").unwrap();
    assert!(file(&api(&server), &mut nobody).await.0.is_ok() && server.requests().is_empty());
}

#[tokio::test]
async fn what_our_user_filed_by_hand_stays_there() {
    let data = tempfile::tempdir().unwrap();
    // On this computer, while the recording still waits.
    let mut item = recording(data.path(), "here");
    filing::keep(data.path(), "here", Some("james"));
    item.client_id = Some("sara".into());
    filing::by_hand(&item.dir);
    let server = MockServer::start(Router::new());
    assert!(file(&api(&server), &mut item).await.0.is_ok() && server.requests().is_empty());
    assert_eq!(item.client_id.as_deref(), Some("sara"));

    // On another device, while the call still ran: its captions had opened a session.
    let mut item = recording(data.path(), "there");
    filing::keep(data.path(), "there", Some("james"));
    item.server_session_id = Some("S1".into());
    let filed = |id: Value| Reply::json(200, json!({ "id": "S1", "client": id }));
    let server = MockServer::start(Router::new().fixed("GET", SESSION, filed(json!({ "id": "sara", "name": "Sara" }))).fixed("GET", MEMBERS, seen_by(&[], 0)));
    let (done, stored) = file(&api(&server), &mut item).await;
    assert!(done.is_ok() && stored == 1);
    assert_eq!(item.client_id.as_deref(), Some("sara"), "the end of the upload says the same");
    assert!(server.requests_to("GET", MEMBERS).is_empty());

    // Nobody filed that session: the pick counts.
    let mut item = recording(data.path(), "nowhere");
    filing::keep(data.path(), "nowhere", Some("james"));
    item.server_session_id = Some("S1".into());
    let server = MockServer::start(Router::new().fixed("GET", SESSION, filed(Value::Null)).fixed("GET", MEMBERS, seen_by(&[], 0)));
    assert!(file(&api(&server), &mut item).await.0.is_ok());
    assert_eq!(item.client_id.as_deref(), Some("james"));

    // Filed while the page after the call asked.
    let ask = Ask { id: 1, file: "james".into(), was: None, seen: seen(&["Sara", "Omar", "Lena"], 0) };
    let server = MockServer::start(Router::new().fixed("GET", SESSION, filed(json!({ "id": "sara", "name": "Sara" }))));
    assert_eq!(filing::file_now(&api(&server), "S1", &ask).await.unwrap(), Pressed::Nothing);
    assert_eq!(server.requests().len(), 1, "nothing is changed");
}

#[tokio::test]
async fn a_file_that_is_gone_is_picked_no_more() {
    let data = tempfile::tempdir().unwrap();
    let mut item = recording(data.path(), "gone");
    filing::keep(data.path(), "gone", Some("james"));
    let server = MockServer::start(Router::new().fixed("GET", MEMBERS, Reply::json(404, json!({ "message": "Project not found.", "code": "client_not_found" }))));
    assert!(file(&api(&server), &mut item).await.0.is_ok());
    assert!(item.client_id.is_none() && filing::ask_of("gone").is_none() && !item.dir.join(FILE).exists());
}
