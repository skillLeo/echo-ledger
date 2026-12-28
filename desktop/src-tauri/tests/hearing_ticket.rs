//! What the app asks the server for before a call goes to the relay (`hearing::app::ticket`, docs/MADAD_API.md, "ticket"):
//! whose file it is, and what becomes of a person the server does not have.

mod common;

use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};

use common::{MockServer, Recorded, Reply, Router};
use desktop_lib::audio::types::Channel;
use desktop_lib::hearing::app::{Choice, spoken, ticket};
use desktop_lib::hearing::sender::NoTicket;
use desktop_lib::madad::call::Person;
use desktop_lib::madad::languages::Pair;
use desktop_lib::net::api::ApiClient;
use serde_json::{Value, json};

const PATH: &str = "/api/madad/calls/s-1/ticket";

/// A no for the language also goes to the ears, and there is one pair of them: one test at a time says it.
static EARS: tokio::sync::Mutex<()> = tokio::sync::Mutex::const_new(());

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

/// What each side speaks stands in every question, `null` for the one nobody has said, and a no for them is not one for good.
#[tokio::test]
async fn the_ticket_names_the_languages_of_the_call_and_hears_that_one_is_not_open() {
    let _alone = EARS.lock().await;
    common::init_tls();
    let server = MockServer::start(Router::new().route("POST", PATH, |request: &Recorded, _| {
        let is_open = request.json()["langs"] == json!({"me": "en", "them": "en"});
        let is_known = !request.json()["langs"].as_object().unwrap().values().any(Value::is_null);
        let reason = if is_known { "language" } else { "language_unknown" };
        let refusal = json!({"code": "turned_off", "feature": "madad", "reason": reason, "message": "Not ready."});
        if is_open { given() } else { Reply::json(403, refusal) }.into()
    }));
    let api = ApiClient::new(&server.base_url(), &[], Some("7|eld_TOKEN_PLACEHOLDER".into())).unwrap();
    let choice = Mutex::<Choice>::default();
    let pair = |reads: &str, speaks: Option<&str>| Pair { reads: reads.into(), speaks: speaks.map(str::to_string) };
    let rows = [
        (pair("en", Some("en")), json!({"me": "en", "them": "en"}), true),
        // Our user reads Urdu in an English call: nobody knows what they speak themselves.
        (pair("ur", Some("en")), json!({"me": null, "them": "en"}), false),
        (pair("ur", Some("ur")), json!({"me": "ur", "them": "ur"}), false),
        (pair("ur", None), json!({"me": null, "them": null}), false),
        (pair("en", Some("en")), json!({"me": "en", "them": "en"}), true),
    ];
    for (pair, langs, is_open) in rows {
        choice.lock().unwrap().speak(Some(spoken(&pair, None)));
        let answer = ticket(&api, "s-1", &Person::AsBefore, &choice, vec![]).await.map(|grant| grant.token);
        let no = if langs["me"].is_null() { NoTicket::NotKnown } else { NoTicket::NotOpen };
        assert_eq!(answer, if is_open { Ok("t1".into()) } else { Err(no) }, "{pair:?}");
        assert_eq!(server.requests_to("POST", PATH).last().unwrap().json(), json!({"langs": langs}), "{pair:?}");
    }
}

/// Today's captions don't name the language of a line. What our user speaks is unknown then, whatever the call is set to, and the
/// language that the others are set to still stands there: a closed one is never taken for an unknown one.
#[tokio::test]
async fn while_nobody_listens_for_the_language_the_ticket_says_that_nobody_knows_it() {
    let _alone = EARS.lock().await;
    common::init_tls();
    let server = MockServer::start(Router::new().route("POST", PATH, |_, _| Reply::json(403, json!({"code": "turned_off", "feature": "madad", "reason": "language_unknown", "message": "Not yet."})).into()));
    let api = ApiClient::new(&server.base_url(), &[], Some("7|eld_TOKEN_PLACEHOLDER".into())).unwrap();
    let choice = Mutex::<Choice>::default();
    let ears = desktop_lib::stt::heard::ears();
    let recording = ears.start("r-unheard", false);
    let side = |language: &str| desktop_lib::net::api::EarSide { language: Some(language.into()), chosen: false, into: "en".into(), speaks: None };
    for them in ["en", "ur", "fr"] {
        ears.translate(Some(desktop_lib::stt::heard::Languages { me: side(them), them: side(them) }));
        choice.lock().unwrap().speak(Some(spoken(&Pair { reads: them.into(), speaks: Some(them.into()) }, None)));
        choice.lock().unwrap().names(false);
        assert_eq!(ticket(&api, "s-1", &Person::Nobody, &choice, vec![]).await.map(|grant| grant.token), Err(NoTicket::NotKnown));
        assert_eq!(server.requests_to("POST", PATH).last().unwrap().json()["langs"], json!({"me": null, "them": them}));
        assert!(recording.translated(&[Channel::System], Instant::now()).is_some(), "the streams that name it are still asked for");
        choice.lock().unwrap().names(true);
        assert_eq!(ticket(&api, "s-1", &Person::Nobody, &choice, vec![]).await.map(|grant| grant.token), Err(NoTicket::NotKnown));
        assert_eq!(server.requests_to("POST", PATH).last().unwrap().json()["langs"], json!({"me": them, "them": them}));
        assert!(recording.translated(&[Channel::System], Instant::now()).is_none(), "translated streams that run end with it");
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

/// The server with one call: a pick counts when it names no number, or when it was made after the choice that counts. When
/// nobody knows that, it counts with the number of that choice (CallTicket.php).
#[derive(Default)]
struct Files {
    file: Option<String>,
    number: u64,
    /// `None`: nobody chose yet, or the server does not know when.
    chosen: Option<Instant>,
    knows_time: bool,
    /// Whom it does not have any more.
    gone: Vec<&'static str>,
    /// What becomes of the next questions. After them every one is answered.
    next: Vec<Fate>,
    /// An older server says nothing of the file beside the ticket.
    is_old: bool,
}

#[derive(Clone, Copy, PartialEq)]
enum Fate {
    Answered,
    /// It never got there.
    NotAsked,
    /// It counts, and the app never hears of it.
    NotAnswered,
}
use Fate::{Answered, NotAnswered, NotAsked};

impl Files {
    fn moves(&mut self, file: Option<&str>) {
        (self.file, self.number, self.chosen) = (file.map(str::to_string), self.number + 1, self.knows_time.then(Instant::now));
    }

    fn answers(&mut self, body: &Value) -> Reply {
        let fate = if self.next.is_empty() { None } else { Some(self.next.remove(0)) };
        if fate == Some(NotAsked) {
            return no(503, "relay_unavailable");
        }
        let file = body["file_id"].as_str();
        if file.is_some_and(|file| file == "p_gone" || self.gone.contains(&file)) {
            return no(404, "file_not_found");
        }
        let picked = body["file_ms"].as_u64().and_then(|ago_ms| Instant::now().checked_sub(Duration::from_millis(ago_ms)));
        let is_newest = body.get("file_v").is_none_or(|number| self.chosen.zip(picked).map_or(*number == self.number, |(chosen, picked)| picked > chosen));
        if body.get("file_id").is_some() && self.file.as_deref() != file && is_newest {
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
    began: Instant,
}

/// Longer than a question to the server on this computer takes, so that it is clear what came first.
async fn later() {
    tokio::time::sleep(Duration::from_millis(250)).await;
}

impl Call {
    fn new(is_old: bool) -> Self {
        Self::with(Files { is_old, ..Files::default() })
    }

    /// A server that keeps when the file of the call was chosen last.
    fn timed() -> Self {
        Self::with(Files { knows_time: true, ..Files::default() })
    }

    fn with(files: Files) -> Self {
        common::init_tls();
        let files = Arc::new(Mutex::new(files));
        let has = files.clone();
        let server = MockServer::start(Router::new().route("POST", PATH, move |request: &Recorded, _| has.lock().unwrap().answers(&request.json()).into()));
        let api = ApiClient::new(&server.base_url(), &[], Some("7|eld_TOKEN_PLACEHOLDER".into())).unwrap();
        Self { server, api, files, choice: Mutex::default(), began: Instant::now() }
    }

    fn next(&self, next: &[Fate]) {
        self.files.lock().unwrap().next = next.to_vec();
    }

    fn moves(&self, file: Option<&str>) {
        self.files.lock().unwrap().moves(file);
    }

    /// Asks for a ticket; gives the bodies that went out for it, and whose file the call has then. How long ago the pick was
    /// made stands in a body exactly when the number does, and it is no longer than this call; it is taken out here.
    async fn asks(&self, person: Person) -> (Vec<Value>, Option<String>) {
        let before = self.server.requests_to("POST", PATH).len();
        let _ = ticket(&self.api, "s-1", &person, &self.choice, vec![]).await;
        let mut bodies: Vec<Value> = self.server.requests_to("POST", PATH)[before..].iter().map(Recorded::json).collect();
        for body in &mut bodies {
            let ago_ms = body.as_object_mut().unwrap().remove("file_ms");
            assert_eq!(ago_ms.is_some(), body.get("file_v").is_some(), "{body}");
            assert!(ago_ms.is_none_or(|ms| ms.as_u64().is_some_and(|ms| u128::from(ms) <= self.began.elapsed().as_millis())), "{body}");
        }
        (bodies, self.files.lock().unwrap().file.clone())
    }

    /// Our user picks this person here, and the question about it has this fate.
    async fn picks(&self, person: &Person, fate: Option<Fate>) {
        self.next(fate.as_slice());
        self.asks(person.clone()).await;
        later().await;
    }

    /// Somebody deletes this person: the server takes them out of the call by itself (`client_id` is null then).
    fn deletes(&self, person: &'static str) {
        let mut files = self.files.lock().unwrap();
        files.gone.push(person);
        if files.file.as_deref() == Some(person) {
            files.file = None;
        }
    }

    async fn moves_later(&self, file: Option<&str>) {
        self.moves(file);
        later().await;
    }

    /// The pick is told again: how many questions that took, and whose file the call has then.
    async fn tells_again(&self, person: &Person) -> (usize, Option<String>) {
        let (bodies, file) = self.asks(person.clone()).await;
        later().await;
        (bodies.len(), file)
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
        // With the number the server has just named: a move between the two questions is not undone either.
        assert_eq!(bodies[1]["file_v"], json!(older.len()));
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

/// The call is moved on the website, then our user picks here, and the first question never arrives. Or the other way round.
#[tokio::test]
async fn the_newest_choice_counts_also_when_the_pick_never_came_the_first_time() {
    for (moved, picked, now) in [(Some("p_sara"), is("p_omar"), Some("p_omar")), (None, is("p_omar"), Some("p_omar")), (Some("p_sara"), Person::Nobody, None)] {
        let call = Call::timed();
        call.picks(&is("p_james"), None).await;
        call.moves_later(moved).await;
        call.picks(&picked, Some(NotAsked)).await;
        assert_eq!(call.tells_again(&picked).await, (1, now.map(str::to_string)), "moved to {moved:?}, then picked");

        let call = Call::timed();
        call.picks(&is("p_james"), None).await;
        call.picks(&picked, Some(NotAsked)).await;
        call.moves_later(moved).await;
        assert_eq!(call.tells_again(&picked).await, (1, moved.map(str::to_string)), "picked, then moved to {moved:?}");
        // It was told, so it is a new pick when our user makes it again.
        assert_eq!(call.asks(picked).await.1.as_deref(), now);
    }
}

/// The server has the pick, the app does not know. The call is moved on the website, and the person who was picked is deleted.
#[tokio::test]
async fn a_call_that_was_moved_stays_there_when_the_person_who_was_picked_is_deleted() {
    let nobody = |number: u64| json!({"file_id": null, "file_v": number});
    for call in [Call::timed(), Call::new(false)] {
        call.picks(&is("p_james"), Some(NotAnswered)).await;
        call.moves_later(Some("p_sara")).await;
        call.deletes("p_james");
        let (bodies, file) = call.asks(is("p_james")).await;
        assert_eq!((bodies, file.as_deref()), (vec![json!({"file_id": "p_james", "file_v": 0}), nobody(0)], Some("p_sara")));
        assert_eq!(call.asks(Person::AsBefore).await.1.as_deref(), Some("p_sara"));
    }

    // They were gone at once, and the answer to nobody in their place was lost: a move after it stays as well.
    let call = Call::timed();
    call.next(&[Answered, NotAnswered]);
    assert_eq!(call.asks(is("p_gone")).await, (vec![json!({"file_id": "p_gone"}), json!({"file_id": null})], None));
    later().await;
    call.moves_later(Some("p_sara")).await;
    assert_eq!(call.tells_again(&is("p_gone")).await, (2, Some("p_sara".into())));

    // Nobody moved it. A person who is gone leaves no file in the call, also when they counted before.
    for call in [Call::timed(), Call::new(false)] {
        call.picks(&is("p_james"), Some(NotAnswered)).await;
        call.deletes("p_james");
        assert_eq!(call.tells_again(&is("p_james")).await.1, None);
    }
}

/// Two picks after one another are lost: the older one arrived, the newer one did not. With a move after them, and without.
#[tokio::test]
async fn of_two_lost_picks_the_newer_one_counts_and_a_move_after_them_stays() {
    for (moved, now) in [(None, Some("p_omar")), (Some("p_sara"), Some("p_sara"))] {
        let call = Call::timed();
        call.picks(&is("p_james"), Some(NotAnswered)).await;
        call.picks(&is("p_omar"), Some(NotAsked)).await;
        if moved.is_some() {
            call.moves_later(moved).await;
        }
        assert_eq!(call.tells_again(&is("p_omar")).await, (1, now.map(str::to_string)));
    }
}

/// Two picks never arrive, and then the call is moved on the website to the very person of the older one: that is no pick of
/// ours that came after all.
#[tokio::test]
async fn a_move_to_the_person_of_an_older_lost_pick_stays() {
    for (older, moved) in [(is("p_james"), Some("p_james")), (Person::Nobody, None)] {
        let call = Call::timed();
        call.picks(&is("p_sara"), None).await;
        call.picks(&older, Some(NotAsked)).await;
        call.picks(&is("p_omar"), Some(NotAsked)).await;
        call.moves_later(moved).await;
        assert_eq!(call.tells_again(&is("p_omar")).await.1.as_deref(), moved);
        assert_eq!(call.asks(Person::AsBefore).await, (vec![json!({})], moved.map(str::to_string)), "and it is told no more");
        // Picked after that, it is the newest again.
        assert_eq!(call.asks(is("p_omar")).await, (vec![json!({"file_id": "p_omar"})], Some("p_omar".into())));
    }
}
