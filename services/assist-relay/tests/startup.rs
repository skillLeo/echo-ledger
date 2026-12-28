//! The relay binary at start, as systemd runs it: the `listening` line names the instruction pack in use (the built-in
//! 2.2.0), and a pack setting that can't be used stops it with exit code 2 (a settings error, which systemd doesn't
//! restart) and a JSON `startup_failed` line that says what is wrong and how to go back to the built-in pack, whether
//! the environment setting itself is wrong or the folder it names.

mod common;

use std::io::{BufRead, BufReader};
use std::process::{Command, Stdio};
use std::sync::mpsc;
use std::time::Duration;

use serde_json::Value;

/// The relay binary on mocked models, on a free loopback port, with nothing from this machine's environment that
/// would change it.
fn relay() -> Command {
    let mut command = Command::new(env!("CARGO_BIN_EXE_assist-relay"));
    for name in ["RELAY_SERVER_URL", "RELAY_CONFIG", "RELAY_PACK_DIR", "RELAY_SECRET_PREVIOUS", "RELAY_TOKEN_ISSUER", "CREDENTIALS_DIRECTORY"] {
        command.env_remove(name);
    }
    command
        .env("RELAY_SECRET", "startup-test-secret-of-forty-characters--")
        .env("RELAY_PROVIDERS", "mock")
        .env("RELAY_BIND", common::address_for_a_program().to_string())
        .env("RELAY_LOG", "info")
        .stdin(Stdio::null());
    command
}

/// Runs the relay to its exit (it must stop by itself within 10 s): its exit code, standard output and error.
fn run_to_exit(mut command: Command) -> (Option<i32>, String, String) {
    let child = command.stdout(Stdio::piped()).stderr(Stdio::piped()).spawn().expect("the relay starts");
    let (done, finished) = mpsc::channel();
    std::thread::spawn(move || {
        let _ = done.send(child.wait_with_output());
    });
    let output = finished.recv_timeout(Duration::from_secs(10)).expect("the relay stops by itself").expect("output");
    (output.status.code(), String::from_utf8_lossy(&output.stdout).into_owned(), String::from_utf8_lossy(&output.stderr).into_owned())
}

/// What a relay that starts well logs, up to the line `listening`.
fn until_it_listens() -> Vec<Value> {
    let mut child = relay().stdout(Stdio::piped()).stderr(Stdio::null()).spawn().expect("the relay starts");
    let stdout = child.stdout.take().expect("stdout");
    let (lines, read) = mpsc::channel();
    std::thread::spawn(move || {
        for line in BufReader::new(stdout).lines().map_while(Result::ok) {
            if lines.send(line).is_err() {
                return;
            }
        }
    });
    let mut events = Vec::new();
    loop {
        let line = read.recv_timeout(Duration::from_secs(10)).expect("a listening line within 10 s");
        let Ok(event) = serde_json::from_str::<Value>(&line) else { continue };
        let listens = event["event"] == "listening";
        events.push(event);
        if listens {
            break;
        }
    }
    let _ = child.kill();
    let _ = child.wait();
    events
}

#[test]
fn the_listening_line_names_the_built_in_pack_2_2_0() {
    let events = until_it_listens();
    let listening = events.last().expect("a line");
    assert_eq!(listening["pack"], "2.2.0", "{listening}");
    assert_eq!(listening["providers"], "mock", "{listening}");
}

/// Built with MADAD_ALL_ON it shows cards that no customer may see. Run this test in both builds: `MADAD_ALL_ON=1 cargo test --test startup`.
#[test]
fn a_relay_that_is_built_for_the_trial_says_so_in_its_first_line_and_no_other_one_does() {
    let events = until_it_listens();
    let said = events.iter().map(|event| event["event"] == "trial_relay").collect::<Vec<_>>();
    if option_env!("MADAD_ALL_ON").is_some_and(|on| !on.is_empty()) {
        assert_eq!((said[0], said.iter().filter(|is_it| **is_it).count()), (true, 1), "{events:?}");
        assert_eq!(events[0]["level"], "WARN");
    } else {
        assert!(!said.contains(&true), "{events:?}");
    }
}

/// The one JSON `startup_failed` line on standard output (the journal), at level ERROR, and its reason.
fn startup_failed(stdout: &str, stderr: &str) -> String {
    let lines: Vec<Value> = stdout.lines().map(|line| serde_json::from_str(line).unwrap_or_else(|_| panic!("a JSON line: {line}"))).collect();
    let failed: Vec<&Value> = lines.iter().filter(|line| line["event"] == "startup_failed").collect();
    assert_eq!(failed.len(), 1, "{stdout}{stderr}");
    assert_eq!(failed[0]["level"], "ERROR");
    assert!(lines.iter().all(|line| line["event"] != "listening"), "{stdout}");
    assert!(stderr.is_empty(), "nothing but the JSON lines: {stderr}");
    failed[0]["reason"].as_str().expect("a reason").to_owned()
}

#[test]
fn an_empty_pack_setting_stops_the_relay_with_exit_code_2_and_says_how_to_go_back() {
    let mut command = relay();
    command.env("RELAY_PACK_DIR", "");
    let (code, stdout, stderr) = run_to_exit(command);
    assert_eq!(code, Some(2), "{stdout}{stderr}");
    assert_eq!(
        startup_failed(&stdout, &stderr),
        "RELAY_PACK_DIR is not valid: it is set but empty; delete the line to use the pack built into the relay, or name a pack folder"
    );

    // Any wrong environment setting is the same JSON line, even with RELAY_LOG asking for errors only.
    let mut command = relay();
    command.env("RELAY_SECRET", "too-short").env("RELAY_LOG", "error");
    let (code, stdout, stderr) = run_to_exit(command);
    assert_eq!(code, Some(2), "{stdout}{stderr}");
    let reason = startup_failed(&stdout, &stderr);
    assert!(reason.contains("RELAY_SECRET"), "{reason}");
    assert!(!stdout.contains("too-short"), "never the secret itself: {stdout}");
}

#[test]
fn an_empty_pack_folder_stops_the_relay_with_exit_code_2_and_says_how_to_go_back() {
    let empty = std::env::temp_dir().join(format!("assist-relay-startup-empty-pack-{}", std::process::id()));
    std::fs::create_dir_all(&empty).expect("an empty folder");
    let mut command = relay();
    command.env("RELAY_PACK_DIR", &empty);
    let (code, stdout, stderr) = run_to_exit(command);
    std::fs::remove_dir_all(&empty).expect("removed");
    assert_eq!(code, Some(2), "{stdout}{stderr}");
    assert_eq!(
        startup_failed(&stdout, &stderr),
        format!(
            "RELAY_PACK_DIR {}: the folder holds no instruction pack (no manifest.json). Leave RELAY_PACK_DIR out to use the pack built into the relay (2.2.0).",
            empty.display()
        )
    );
}
