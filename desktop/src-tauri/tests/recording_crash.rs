//! The app is ended by force while it records: a crash, a power cut, the task manager. A process of its own records the smoke
//! test's tone, writes beside its sound what a start writes, and is killed. The next start puts the recording back for its own
//! account and as what it was.

use std::io::{BufRead, BufReader};
use std::path::Path;
use std::process::{Command, Stdio};
use std::sync::Mutex;
use std::time::Duration;

use chrono::Utc;
use desktop_lib::audio::CaptureController;
use desktop_lib::net::sync::paths;
use desktop_lib::owner::{Owner, RecordingOwner};
use desktop_lib::pending::DecisionFiles;
use desktop_lib::recovery::{mark_by_hand, mark_in_person, recorded_in_person, recover, started_by_hand};

const DATA: &str = "ECHOLEDGER_CRASH_DATA";
const ROOM: &str = "ECHOLEDGER_CRASH_ROOM";
const RECORDS: &str = "[crash] records ";

fn account() -> Owner {
    Owner::new("https://ledger.example.test", Some("ayesha@example.test"))
}

/// The app that crashes: started and killed by the tests below. `actions::bind_recording` and the two marks, in their order.
#[test]
#[ignore = "the process that the tests beside it start and kill"]
fn the_app_that_crashes() {
    let Ok(data) = std::env::var(DATA) else { return };
    let recordings = paths::recordings(Path::new(&data));
    let capture = CaptureController::default();
    let info = capture.start_tone(&recordings).unwrap();
    let dir = recordings.join(&info.client_ref);
    let owner = RecordingOwner { owner: Some(account()), sign_in: Some("sign-in-1".into()) };
    let kept = owner.save(&dir).map_err(|e| e.to_string());
    mark_by_hand(&dir);
    if std::env::var(ROOM).is_ok() {
        mark_in_person(&dir);
    }
    println!("{RECORDS}{} {kept:?}", info.client_ref);
    std::thread::sleep(Duration::from_secs(60));
}

/// Kills it `after` its start came back. The recording's id, and what became of its owner.json.
fn crash(data: &Path, room: bool, after: Duration) -> (String, String) {
    let mut app = Command::new(std::env::current_exe().unwrap());
    app.args(["the_app_that_crashes", "--exact", "--ignored", "--nocapture"]).env(DATA, data).stdout(Stdio::piped());
    if room {
        app.env(ROOM, "1");
    }
    let mut app = app.spawn().unwrap();
    let mut words = BufReader::new(app.stdout.take().unwrap()).lines().map_while(Result::ok);
    let said = words.find_map(|line| line.split_once(RECORDS).map(|(_, said)| said.to_string())).expect("it records");
    std::thread::sleep(after);
    app.kill().unwrap();
    app.wait().unwrap();
    let (recording, kept) = said.split_once(' ').unwrap();
    (recording.into(), kept.into())
}

#[test]
fn whose_it_is_and_what_it_is_stand_beside_it_a_millisecond_after_the_start() {
    let mut missing = Vec::new();
    for _ in 0..20 {
        let data = tempfile::tempdir().unwrap();
        let (recording, kept) = crash(data.path(), true, Duration::from_millis(1));
        let dir = paths::recordings(data.path()).join(recording);
        let there = (RecordingOwner::load(&dir).and_then(|kept| kept.owner) == Some(account()), started_by_hand(&dir), recorded_in_person(&dir));
        if there != (true, true, true) {
            missing.push((there, kept));
        }
    }
    assert!(missing.is_empty(), "{} of 20 without its account, its mark by hand or in the room: {:?}", missing.len(), missing[0]);
}

#[test]
fn it_comes_back_for_its_own_account_and_as_what_it_was() {
    for room in [true, false] {
        let data = tempfile::tempdir().unwrap();
        let (recording, _) = crash(data.path(), room, Duration::from_millis(4_500));
        // Somebody else is signed in by the next start.
        std::fs::write(data.path().join("settings.json"), r#"{"serverUrl":"https://ledger.example.test","signInId":"sign-in-2"}"#).unwrap();
        let back = recover(data.path(), Utc::now() + chrono::Duration::minutes(2), &Mutex::new(()));
        assert_eq!(back.cut_short, [recording], "in the room: {room}");
        let waiting = DecisionFiles::in_dir(data.path()).load().items;
        assert_eq!(waiting.len(), 1);
        assert_eq!(waiting[0].owner.as_ref(), Some(&account()), "in the room: {room}");
        assert_eq!(recorded_in_person(waiting[0].dir()), room);
        assert!(waiting[0].duration_ms >= 1_500, "{} ms", waiting[0].duration_ms);
    }
}

/// As before MX-61: the start says nothing of a disk that takes no folder, the recorder does.
#[test]
fn a_folder_that_cannot_be_made_is_said_by_the_recorder_and_never_by_the_start() {
    let data = tempfile::tempdir().unwrap();
    let no_folder = data.path().join("recordings");
    std::fs::write(&no_folder, b"a file stands there").unwrap();
    let capture = CaptureController::default();
    capture.start_tone(&no_folder).unwrap();
    std::thread::sleep(Duration::from_millis(500));
    assert!(capture.recorder_stopped(), "the watchdog sees it");
    assert!(capture.stop().is_err());
}
