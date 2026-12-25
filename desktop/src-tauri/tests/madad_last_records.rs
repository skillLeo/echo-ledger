//! The last records of a call's lines from its end to the server (`madad::last_records`): with the three story calls, no
//! network, an app that was ended by force, a recording that is thrown away, another account and another workspace. All
//! words are invented.

mod common;

use std::collections::HashSet;
use std::path::{Path, PathBuf};
use std::sync::Arc;
use std::time::{Duration, Instant, SystemTime};

use madad_record::output::Message;
use serde_json::{Value, json};

use common::{Action, MockServer, Reply, Router};
use desktop_lib::madad::last_records::{FILE, FOLDER, KEPT_FOR, Last, LastRecords};
use desktop_lib::net::api::ApiClient;
use desktop_lib::net::sync::paths;
use desktop_lib::net::uploader::{DiscardQueue, PendingUpload};
use desktop_lib::owner::Owner;
use desktop_lib::recovery::{delete_recording_folder, mark_leaving};

const SESSION: &str = "01JB8QA0M1X2C3V4B5N6M7K8J9";
const LINES: &str = "/api/madad/calls/01JB8QA0M1X2C3V4B5N6M7K8J9/lines";
const HOME: Option<&str> = Some("Home");

// ---- the computer

struct Computer {
    data: tempfile::TempDir,
    kept: LastRecords,
}

impl Computer {
    fn new() -> Self {
        let data = tempfile::tempdir().unwrap();
        let kept = LastRecords::in_dir(data.path());
        Self { data, kept }
    }

    /// The app was ended by force and starts again: what was only in memory is gone.
    fn starts_again(&mut self) {
        self.kept = LastRecords::in_dir(self.data.path());
    }

    fn folder(&self, recording: &str) -> PathBuf {
        paths::recordings(self.data.path()).join(recording)
    }

    /// A recording that waits here, as the upload queue knows it.
    fn recording(&self, recording: &str) -> PendingUpload {
        let dir = self.folder(recording);
        std::fs::create_dir_all(&dir).unwrap();
        PendingUpload {
            client_ref: recording.into(),
            dir,
            ..PendingUpload::default()
        }
    }

    /// The recording is on the server: its lines move on, then its folder goes, as in a round of uploads.
    fn uploads(&self, item: &PendingUpload, session: &str, account: &str) {
        self.kept
            .uploaded(item, session, Some(&owner(account)), HOME);
        delete_recording_folder(&item.dir);
    }

    fn waits(&self) -> Vec<String> {
        let mut names: Vec<String> = std::fs::read_dir(self.data.path().join(FOLDER))
            .into_iter()
            .flatten()
            .map(|entry| entry.unwrap().file_name().into_string().unwrap())
            .collect();
        names.sort();
        names
    }

    fn is_due(&self, account: &str) -> bool {
        self.kept.is_due(Some(&owner(account)), Instant::now())
    }

    async fn sends(&self, to: &MockServer, account: &str, workspace: Option<&str>) {
        let api = ApiClient::new(&to.base_url(), &[], Some("tok".into())).unwrap();
        self.kept.send(&api, Some(&owner(account)), workspace).await;
    }

    /// Every file under the data folder.
    fn files(&self) -> Vec<PathBuf> {
        fn walk(folder: &Path, all: &mut Vec<PathBuf>) {
            for entry in std::fs::read_dir(folder).unwrap() {
                let path = entry.unwrap().path();
                if path.is_dir() {
                    walk(&path, all)
                } else {
                    all.push(path)
                }
            }
        }
        let mut all = Vec::new();
        walk(self.data.path(), &mut all);
        all
    }
}

fn owner(email: &str) -> Owner {
    Owner::new("https://echoledger.test", Some(email))
}

// ---- the call

fn line(n: u32, text: &str) -> Value {
    json!({"id": format!("them-{n}"), "side": "them", "n": n, "rev": 2, "state": "settled", "start_ms": n * 1_000,
        "ears": 1, "shown": {"text": text, "from": "ear1"}, "facts": []})
}

/// A snapshot in parts of `most` lines, with what else stands in the first one.
fn last(recording: &str, lines: &[Value], most: usize) -> Last {
    let count = lines.chunks(most).len();
    let parts = lines.chunks(most).enumerate().map(|(i, lines)| {
        let mut data = json!({"part": i + 1, "last": i + 1 == count, "lines": lines});
        if i == 0 {
            data["check"] = json!({"text": "PRIVATE-RULE"});
            data["say"] = json!({"text": "PRIVATE-SENTENCE"});
        }
        let whole = json!({"v": 1, "seq": 9, "type": "call.snapshot", "call": "c_1", "at_ms": 9_000, "data": data});
        Message { seq: 9, kind: "call.snapshot", json: whole.to_string().into() }
    });
    Last {
        recording: Arc::from(recording),
        contract: "1.3.0".into(),
        parts: parts.collect(),
    }
}

/// The last record of every line of a story call, a line that was taken back left out: what the keeper holds at the end.
fn story(lang: &str) -> Vec<Value> {
    let file = Path::new(env!("CARGO_MANIFEST_DIR")).join(format!(
        "../../tools/madad-pretend-call/calls/story-{lang}.jsonl"
    ));
    let mut lines: Vec<Value> = Vec::new();
    for row in std::fs::read_to_string(file).unwrap().lines() {
        let message: Value = serde_json::from_str(row).unwrap();
        let data = &message["data"];
        let id = if message["type"] == "line.gone" {
            &data["line_id"]
        } else {
            &data["line"]["id"]
        };
        if id.is_null() {
            continue;
        }
        lines.retain(|line| line["id"] != *id);
        lines.extend(
            data.get("line")
                .filter(|_| message["type"] != "line.gone")
                .cloned(),
        );
    }
    lines
}

// ---- the server

fn server(answers: impl Fn(usize) -> Reply + Send + Sync + 'static) -> MockServer {
    MockServer::start(Router::new().route("PUT", LINES, move |_, nth| Action::Reply(answers(nth))))
}

fn takes_them() -> MockServer {
    server(|_| Reply::json(201, json!({"lines": 1, "contract": "1.3.0"})))
}

fn refuses(status: u16, code: &'static str) -> MockServer {
    server(move |_| Reply::json(status, json!({"code": code, "message": "no"})))
}

fn sent(to: &MockServer) -> Vec<Value> {
    to.requests_to("PUT", LINES)
        .iter()
        .map(|request| serde_json::from_slice(&request.body).unwrap())
        .collect()
}

// ---- from the end of a call to the server

#[tokio::test]
async fn each_story_call_arrives_record_by_record_and_nothing_of_it_stays_here() {
    for lang in ["en", "ar", "ur"] {
        let (here, server) = (Computer::new(), takes_them());
        let lines = story(lang);
        assert!(lines.len() > 10, "{lang}: {} lines", lines.len());
        let item = here.recording("r1");
        here.kept.keep(&last("r1", &lines, 7));
        assert!(item.dir.join(FILE).is_file());
        assert!(!here.is_due("a@x.test"), "it waits for its recording first");

        here.uploads(&item, SESSION, "a@x.test");
        assert!(here.is_due("a@x.test"));
        here.sends(&server, "a@x.test", HOME).await;

        assert_eq!(
            sent(&server),
            [json!({"contract": "1.3.0", "lines": lines})],
            "{lang}"
        );
        let request = &server.requests()[0];
        assert_eq!(request.header("authorization"), Some("Bearer tok"));
        assert!(!here.is_due("a@x.test"));
        assert_eq!(here.files(), Vec::<PathBuf>::new(), "{lang}");
        // Once is enough.
        here.sends(&server, "a@x.test", HOME).await;
        assert_eq!(server.requests().len(), 1);
    }
}

#[tokio::test]
async fn only_lines_are_kept_never_the_card_or_the_sentence() {
    let here = Computer::new();
    let item = here.recording("r1");
    here.kept
        .keep(&last("r1", &[line(1, "One"), line(2, "Two")], 1));
    let file = std::fs::read_to_string(item.dir.join(FILE)).unwrap();
    assert!(
        file.contains("One") && file.contains("Two") && !file.contains("PRIVATE"),
        "{file}"
    );
}

#[tokio::test]
async fn a_call_in_which_nobody_spoke_leaves_no_file() {
    let here = Computer::new();
    let item = here.recording("r1");
    here.kept.keep(&last("r1", &[], 1));
    assert!(!item.dir.join(FILE).exists());
}

#[tokio::test]
async fn without_a_network_they_arrive_later_also_after_the_app_was_ended_by_force() {
    let mut here = Computer::new();
    let item = here.recording("r1");
    here.kept.keep(&last("r1", &[line(1, "One")], 5));
    // Ended by force before the recording was sent.
    here.starts_again();
    here.uploads(&item, SESSION, "a@x.test");

    let gone = takes_them();
    let nobody = gone.base_url();
    drop(gone);
    let api = ApiClient::new(&nobody, &[], Some("tok".into())).unwrap();
    here.kept.send(&api, Some(&owner("a@x.test")), HOME).await;
    assert_eq!(here.waits(), [format!("{SESSION}.json")]);
    assert!(!here.is_due("a@x.test"), "not again at once");
    let later = Instant::now() + Duration::from_secs(61);
    assert!(here.kept.is_due(Some(&owner("a@x.test")), later));

    // And ended by force once more. The next start tries at once.
    here.starts_again();
    assert!(here.is_due("a@x.test"));
    let server = takes_them();
    here.sends(&server, "a@x.test", HOME).await;
    assert_eq!(sent(&server).len(), 1);
    assert_eq!(here.waits(), Vec::<String>::new());
}

#[tokio::test]
async fn a_short_call_can_be_on_the_server_before_its_last_words_are_done() {
    let (here, server) = (Computer::new(), takes_them());
    let item = here.recording("r1");
    here.uploads(&item, SESSION, "a@x.test");
    here.kept.keep(&last("r1", &[line(1, "One")], 5));
    assert!(
        !item.dir.exists(),
        "the folder of the recording never comes back"
    );
    // They belong to the account the recording went with.
    assert!(!here.is_due("b@x.test"));
    here.sends(&server, "a@x.test", HOME).await;
    assert_eq!(sent(&server)[0]["lines"], json!([line(1, "One")]));
}

#[tokio::test]
async fn the_name_of_the_folder_links_them_when_the_recording_got_a_new_number_on_its_way() {
    let here = Computer::new();
    let mut item = here.recording("r1");
    item.client_ref = "another-number".into();
    here.uploads(&item, SESSION, "a@x.test");
    here.kept.keep(&last("r1", &[line(1, "One")], 5));
    assert_eq!(here.waits(), [format!("{SESSION}.json")]);
}

// ---- what is thrown away

#[tokio::test]
async fn a_recording_that_is_thrown_away_takes_its_lines_with_it_whenever_that_is() {
    let (here, server) = (Computer::new(), takes_them());
    // After the lines were kept.
    let first = here.recording("r1");
    here.kept.keep(&last("r1", &[line(1, "One")], 5));
    delete_recording_folder(&first.dir);
    // Before.
    let second = here.recording("r2");
    delete_recording_folder(&second.dir);
    here.kept.keep(&last("r2", &[line(1, "One")], 5));
    // It is on its way out, and a virus scanner still holds a file of it.
    let third = here.recording("r3");
    mark_leaving(&third.dir).unwrap();
    here.kept.keep(&last("r3", &[line(1, "One")], 5));
    assert!(!third.dir.join(FILE).exists());
    assert!(!here.is_due("a@x.test"));
    here.sends(&server, "a@x.test", HOME).await;
    assert_eq!(server.requests().len(), 0);
    let left: Vec<PathBuf> = here
        .files()
        .into_iter()
        .filter(|f| f.extension().is_some_and(|e| e == "json"))
        .collect();
    assert_eq!(left, Vec::<PathBuf>::new());
}

#[tokio::test]
async fn a_recording_that_is_deleted_after_its_upload_sends_nothing() {
    // Undo in the middle of the upload; in the list of the round; and while the round ran. Each also before the last
    // words were done.
    for early in [true, false] {
        for how in ["undo", "round", "meanwhile"] {
            let (here, server) = (Computer::new(), takes_them());
            let item = here.recording("r1");
            if early {
                here.kept.keep(&last("r1", &[line(1, "One")], 5));
            }
            here.uploads(&item, SESSION, "a@x.test");
            match how {
                "undo" => here.kept.forget(SESSION),
                "round" => here.kept.tidy(&[], &[SESSION.into()], SystemTime::now()),
                _ => {
                    let mut queue = DiscardQueue::default();
                    queue.push(SESSION.into());
                    queue.save(&paths::discards(here.data.path())).unwrap();
                }
            }
            if !early && how != "meanwhile" {
                here.kept.keep(&last("r1", &[line(1, "One")], 5));
            }
            here.sends(&server, "a@x.test", HOME).await;
            assert_eq!(server.requests().len(), 0, "{how}, early: {early}");
            assert_eq!(here.waits(), Vec::<String>::new(), "{how}, early: {early}");
        }
    }
}

#[tokio::test]
async fn a_call_deleted_in_the_library_while_its_lines_pause_leaves_no_word_and_no_request() {
    let server = refuses(409, "no_captions_yet");
    let mut here = Computer::new();
    let item = here.recording("r1");
    here.kept.keep(&last("r1", &[line(1, "One")], 5));
    here.uploads(&item, SESSION, "a@x.test");
    here.sends(&server, "a@x.test", HOME).await;
    assert_eq!(server.requests().len(), 1);
    assert_eq!(here.waits(), [format!("{SESSION}.json")], "it pauses");

    here.kept.forget(SESSION);
    assert_eq!(here.files(), Vec::<PathBuf>::new());

    // Not after its pause either, and not after a start.
    here.starts_again();
    assert!(!here.is_due("a@x.test"));
    here.sends(&server, "a@x.test", HOME).await;
    assert_eq!(server.requests().len(), 1);
}

#[tokio::test]
async fn saved_as_audio_only_nothing_is_kept() {
    let here = Computer::new();
    let item = PendingUpload {
        transcribe: false,
        ..here.recording("r1")
    };
    here.kept.keep(&last("r1", &[line(1, "One")], 5));
    // At once, long before the recording is sent.
    here.kept
        .tidy(std::slice::from_ref(&item), &[], SystemTime::now());
    assert!(item.dir.is_dir() && !item.dir.join(FILE).exists());
    // And when the lines come after its upload.
    here.uploads(&item, SESSION, "a@x.test");
    here.kept.keep(&last("r1", &[line(1, "One")], 5));
    assert_eq!(here.files(), Vec::<PathBuf>::new());
}

#[tokio::test]
async fn after_fourteen_days_they_go_wherever_they_wait() {
    let mut here = Computer::new();
    let waits = here.recording("r1");
    here.kept.keep(&last("r1", &[line(1, "One")], 5));
    let item = here.recording("r2");
    here.kept.keep(&last("r2", &[line(1, "One")], 5));
    // This call was thirteen days ago when its recording was sent: the days count from its end.
    let day = Duration::from_secs(24 * 60 * 60);
    let ended = SystemTime::now() - 13 * day;
    std::fs::File::options()
        .write(true)
        .open(item.dir.join(FILE))
        .unwrap()
        .set_modified(ended)
        .unwrap();
    here.uploads(&item, SESSION, "a@x.test");
    here.starts_again();

    here.kept.tidy(&[], &[], SystemTime::now());
    assert!(waits.dir.join(FILE).is_file() && here.waits().len() == 1);
    here.kept.tidy(&[], &[], SystemTime::now() + 2 * day);
    assert!(waits.dir.join(FILE).is_file() && here.waits().is_empty());
    here.kept.tidy(&[], &[], SystemTime::now() + KEPT_FOR + day);
    assert!(waits.dir.is_dir() && !waits.dir.join(FILE).exists());
}

#[tokio::test]
async fn a_file_nobody_can_read_goes_and_a_name_that_is_no_session_is_never_an_address() {
    let mut here = Computer::new();
    let folder = here.data.path().join(FOLDER);
    std::fs::create_dir_all(&folder).unwrap();
    for name in ["01BROKEN.json", "half.json.tmp", "a b.json"] {
        std::fs::write(folder.join(name), "{\"contract\": \"1.3").unwrap();
    }
    here.starts_again();
    assert!(!here.is_due("a@x.test"));
    assert_eq!(here.waits(), Vec::<String>::new());

    let item = here.recording("r1");
    here.kept.keep(&last("r1", &[line(1, "One")], 5));
    here.uploads(&item, "../../account", "a@x.test");
    assert!(!here.is_due("a@x.test"));
    assert_eq!(here.files(), Vec::<PathBuf>::new());
}

/// As a virus scanner does on Windows. What it says about the file is nothing.
#[cfg(unix)]
#[tokio::test]
async fn a_file_another_program_holds_for_a_moment_is_sent_later() {
    use std::os::unix::fs::PermissionsExt;
    let hold = |file: &Path, held: bool| {
        let mode = if held { 0o000 } else { 0o600 };
        std::fs::set_permissions(file, std::fs::Permissions::from_mode(mode)).unwrap();
    };
    let (mut here, server) = (Computer::new(), takes_them());
    let item = here.recording("r1");
    here.kept.keep(&last("r1", &[line(1, "One")], 5));
    here.uploads(&item, SESSION, "a@x.test");
    let file = here
        .data
        .path()
        .join(FOLDER)
        .join(format!("{SESSION}.json"));

    // Held when it is to be sent.
    assert!(here.is_due("a@x.test"));
    hold(&file, true);
    here.sends(&server, "a@x.test", HOME).await;
    assert_eq!(server.requests().len(), 0);
    assert_eq!(here.waits(), [format!("{SESSION}.json")]);
    assert!(!here.is_due("a@x.test"), "it pauses");

    // Held at the start of the app: nobody knows whose it is, so nobody sends it.
    here.starts_again();
    for account in ["a@x.test", "b@x.test"] {
        assert!(!here.is_due(account), "{account}");
    }
    hold(&file, false);
    let later = Instant::now() + Duration::from_secs(61);
    assert!(!here.kept.is_due(Some(&owner("b@x.test")), later));
    assert!(here.kept.is_due(Some(&owner("a@x.test")), later));
    here.sends(&server, "a@x.test", HOME).await;
    assert_eq!(sent(&server).len(), 1);
    assert_eq!(here.files(), Vec::<PathBuf>::new());
}

/// A file that is held for good is still gone after its fourteen days.
#[cfg(unix)]
#[tokio::test]
async fn a_file_nobody_may_read_goes_with_its_age() {
    use std::os::unix::fs::PermissionsExt;
    let mut here = Computer::new();
    let item = here.recording("r1");
    here.kept.keep(&last("r1", &[line(1, "One")], 5));
    here.uploads(&item, SESSION, "a@x.test");
    let file = here
        .data
        .path()
        .join(FOLDER)
        .join(format!("{SESSION}.json"));
    std::fs::set_permissions(&file, std::fs::Permissions::from_mode(0o000)).unwrap();
    here.starts_again();
    here.kept.tidy(&[], &[], SystemTime::now());
    assert_eq!(here.waits(), [format!("{SESSION}.json")]);
    let after = SystemTime::now() + KEPT_FOR + Duration::from_secs(60);
    here.kept.tidy(&[], &[], after);
    assert_eq!(here.files(), Vec::<PathBuf>::new());
}

// ---- the answers

#[tokio::test]
async fn before_the_captions_are_there_they_come_again() {
    let here = Computer::new();
    let server = server(|nth| match nth {
        0 => Reply::json(409, json!({"code": "no_captions_yet", "message": "no"})),
        _ => Reply::json(201, json!({"lines": 1, "contract": "1.3.0"})),
    });
    let item = here.recording("r1");
    here.kept.keep(&last("r1", &[line(1, "One")], 5));
    here.uploads(&item, SESSION, "a@x.test");
    here.sends(&server, "a@x.test", HOME).await;
    assert_eq!(here.waits().len(), 1);
    // Not in the next round of half a minute, and then in one.
    here.sends(&server, "a@x.test", HOME).await;
    assert_eq!(server.requests().len(), 1);
    let me = owner("a@x.test");
    assert!(
        !here
            .kept
            .is_due(Some(&me), Instant::now() + Duration::from_secs(30))
    );
    assert!(
        here.kept
            .is_due(Some(&me), Instant::now() + Duration::from_secs(61))
    );
}

#[tokio::test]
async fn refused_for_good_they_go_and_a_computer_that_is_signed_out_keeps_them() {
    for (status, code, stays) in [
        (422, "validation_failed", false),
        (409, "audio_only", false),
        (404, "session_not_found", false),
        (404, "not_found", true),
        (401, "unauthenticated", true),
        (500, "server_error", true),
    ] {
        let (here, server) = (Computer::new(), refuses(status, code));
        let item = here.recording("r1");
        here.kept.keep(&last("r1", &[line(1, "One")], 5));
        here.uploads(&item, SESSION, "a@x.test");
        here.sends(&server, "a@x.test", HOME).await;
        assert_eq!(server.requests().len(), 1);
        assert_eq!(here.waits().len(), usize::from(stays), "{status} {code}");
    }
}

#[tokio::test]
async fn another_account_never_sends_them_and_another_workspace_never_loses_them() {
    let here = Computer::new();
    let item = here.recording("r1");
    here.kept.keep(&last("r1", &[line(1, "One")], 5));
    here.uploads(&item, SESSION, "a@x.test");

    let server = refuses(404, "session_not_found");
    assert!(!here.is_due("b@x.test") && !here.kept.is_due(None, Instant::now()));
    here.sends(&server, "b@x.test", HOME).await;
    assert_eq!(server.requests().len(), 0);
    for elsewhere in [Some("Office"), None] {
        let mut here = Computer::new();
        let item = here.recording("r1");
        here.kept.keep(&last("r1", &[line(1, "One")], 5));
        here.uploads(&item, SESSION, "a@x.test");
        here.sends(&server, "a@x.test", elsewhere).await;
        assert_eq!(here.waits().len(), 1, "{elsewhere:?}");
        // Back in its own workspace, where it is really gone.
        here.starts_again();
        here.sends(&server, "a@x.test", HOME).await;
        assert_eq!(here.waits().len(), 0);
    }
}

#[tokio::test]
async fn many_calls_that_waited_go_in_one_round_each_to_its_own_address() {
    let here = Computer::new();
    let mut router = Router::new();
    for n in 0..5 {
        let path = format!("/api/madad/calls/S{n}/lines");
        router = router.fixed("PUT", &path, Reply::json(201, json!({})));
    }
    let server = MockServer::start(router);
    for n in 0..5 {
        let recording = format!("r{n}");
        let item = here.recording(&recording);
        here.kept
            .keep(&last(&recording, &[line(1, &format!("Call {n}"))], 5));
        here.uploads(&item, &format!("S{n}"), "a@x.test");
    }
    here.sends(&server, "a@x.test", HOME).await;
    let got: HashSet<(String, String)> = server
        .requests()
        .iter()
        .map(|request| {
            let body: Value = serde_json::from_slice(&request.body).unwrap();
            let text = body["lines"][0]["shown"]["text"].as_str().unwrap();
            (request.path().to_string(), text.to_string())
        })
        .collect();
    let want = (0..5)
        .map(|n| (format!("/api/madad/calls/S{n}/lines"), format!("Call {n}")))
        .collect();
    assert_eq!(got, want);
    assert_eq!(here.waits(), Vec::<String>::new());
}
