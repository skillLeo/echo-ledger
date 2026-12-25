//! When an engine may hear calls at all: only while the server gives its company's key. The server here only pretends, and
//! every key is invented.

use std::sync::{Arc, Mutex};
use std::time::Duration;

use assist_relay::config::{RelayConfig, Secret, Shared};
use assist_relay::hearing::Calls;
use assist_relay::hearing::ears::{Ask, Ears, Listening};
use assist_relay::hearing::keys::Given;
use assist_relay::internal::{
    ENGINE_KEYS_PATH, InternalApi, SIGNATURE_HEADER, TIMESTAMP_HEADER, verify,
};
use assist_relay::time::unix_now;
use axum::http::{HeaderMap, StatusCode};
use serde_json::{Value, json};

const SECRET: &str = "an-invented-secret-of-the-tests";
const SECOND: Duration = Duration::from_secs(1);

/// Writes down how many keys it was given, each time.
#[derive(Debug, Default)]
struct Keeps(Mutex<Vec<String>>);

impl Ears for Keeps {
    fn hear(&self, _: Ask) -> Listening {
        Box::pin(futures_util::stream::empty())
    }

    fn take_keys(&self, given: Given) {
        self.0.lock().unwrap().push(format!("{given:?}"));
    }
}

impl Keeps {
    fn now(&self) -> String {
        self.0.lock().unwrap().last().cloned().unwrap_or_default()
    }
}

/// The server: what it says, and how often it was asked. `None`: it is away.
#[derive(Clone, Default)]
struct Server {
    says: Arc<Mutex<Option<Value>>>,
    asked: Arc<Mutex<usize>>,
}

impl Server {
    async fn start(&self) -> Arc<InternalApi> {
        let server = self.clone();
        let answer = move |headers: HeaderMap| async move {
            let header = |name: &str| {
                headers
                    .get(name)
                    .and_then(|value| value.to_str().ok())
                    .unwrap_or_default()
            };
            let at = header(TIMESTAMP_HEADER).parse().unwrap_or(0);
            let signature = header(SIGNATURE_HEADER);
            if !verify(
                &Secret::new(SECRET),
                at,
                unix_now(),
                "GET",
                ENGINE_KEYS_PATH,
                b"",
                signature,
            ) {
                return (StatusCode::UNAUTHORIZED, String::new());
            }
            *server.asked.lock().unwrap() += 1;
            match server.says.lock().unwrap().clone() {
                Some(answer) => (StatusCode::OK, answer.to_string()),
                None => (StatusCode::BAD_GATEWAY, "away".to_owned()),
            }
        };
        let app = axum::Router::new().route(ENGINE_KEYS_PATH, axum::routing::get(answer));
        let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap();
        let addr = listener.local_addr().unwrap();
        tokio::spawn(async move { axum::serve(listener, app).await });
        let api = InternalApi::new(&format!("http://{addr}"), vec![Secret::new(SECRET)]);
        Arc::new(api.unwrap())
    }

    fn says(&self, answer: Option<Value>) {
        *self.says.lock().unwrap() = answer;
    }

    fn asked(&self) -> usize {
        *self.asked.lock().unwrap()
    }
}

/// Lets `long` go by on the test's clock, and gives a request that starts then the time it really needs.
async fn after(long: Duration) {
    tokio::time::pause();
    tokio::time::advance(long).await;
    tokio::time::resume();
    tokio::time::sleep(Duration::from_millis(300)).await;
}

#[tokio::test]
async fn the_keys_come_from_the_server_every_minute_and_go_when_calls_are_switched_off_or_it_is_away()
 {
    let mut config = RelayConfig::built_in();
    config.calls.enabled = false;
    let config = Arc::new(Shared::new(config));
    let ears = Arc::new(Keeps::default());
    let calls = Calls::new(config.clone(), "echoledger", ears.clone());
    let server = Server::default();
    let two = json!({"keys": {"azure_mai": {"key": "marker-1", "region": "southeastasia"}, "openai": {"key": "marker-2", "region": null}}});
    server.says(Some(two.clone()));
    calls.fetch_engine_keys(server.start().await);

    after(SECOND * 60).await;
    assert_eq!(
        (server.asked(), ears.now().as_str()),
        (0, "Given(0 keys)"),
        "switched off, nobody is asked"
    );
    let switch = |on: bool| {
        let mut next = (*config.get()).clone();
        next.calls.enabled = on;
        config.set(next);
    };
    switch(true);
    after(SECOND * 5).await;
    assert_eq!((server.asked(), ears.now().as_str()), (1, "Given(2 keys)"));

    // A company that Admin has closed since then is not in the next answer.
    server.says(Some(json!({"keys": {"openai": {"key": "marker-2"}}})));
    after(SECOND * 55).await;
    assert_eq!(server.asked(), 1, "once a minute");
    after(SECOND * 5).await;
    assert_eq!((server.asked(), ears.now().as_str()), (2, "Given(1 keys)"));

    // The server is away, or says something else: the relay goes on for ten minutes with the keys it has.
    server.says(None);
    for _ in 0..8 {
        after(SECOND * 60).await;
    }
    server.says(Some(json!({"message": "Not found"})));
    after(SECOND * 60).await;
    assert_eq!(ears.now(), "Given(1 keys)");
    for _ in 0..2 {
        after(SECOND * 60).await;
    }
    assert_eq!(
        ears.now(),
        "Given(0 keys)",
        "one of them may be taken away by now"
    );
    server.says(Some(two));
    after(SECOND * 60).await;
    assert_eq!(ears.now(), "Given(2 keys)");

    switch(false);
    after(SECOND * 60).await;
    assert_eq!(ears.now(), "Given(0 keys)");
    let kept = ears.0.lock().unwrap().join(" ");
    assert!(!kept.contains("marker"));
}

#[test]
fn the_built_in_settings_name_engines_that_there_are() {
    let config = RelayConfig::built_in();
    assert_eq!(config.ears.check(), Ok(()));
    for language in ["ar", "ar+en", "ur", "en", "other"] {
        assert_eq!(config.ears.row[language][0], "mai-2.5", "{language}");
    }
    assert!(!config.calls.enabled);
    assert!(
        config.ears.engines.values().all(|engine| !engine.opted_out),
        "only a person who has looked at the company's switch writes that"
    );
}
