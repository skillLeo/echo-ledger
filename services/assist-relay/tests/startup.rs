//! The relay binary at start, as systemd runs it: the `listening` line names the instruction pack in use (the built-in
//! 2.2.0), and a pack setting that can't be used stops it with exit code 2 (a settings error, which systemd doesn't
//! restart) and a line that says what is wrong and how to go back to the built-in pack.

use std::io::{BufRead, BufReader};
use std::process::{Command, Stdio};
use std::sync::mpsc;
use std::time::Duration;

use serde_json::Value;

/// The relay binary on mocked models, on a free loopback port, with nothing from this machine's environment that
/// would change it.
fn relay() -> Command {
    let port = std::net::TcpListener::bind("127.0.0.1:0").and_then(|l| l.local_addr()).expect("a free port").port();
    let mut command = Command::new(env!("CARGO_BIN_EXE_assist-relay"));
    for name in ["RELAY_SERVER_URL", "RELAY_CONFIG", "RELAY_PACK_DIR", "RELAY_SECRET_PREVIOUS", "RELAY_TOKEN_ISSUER", "CREDENTIALS_DIRECTORY"] {
        command.env_remove(name);
    }
    command
        .env("RELAY_SECRET", "startup-test-secret-of-forty-characters--")
        .env("RELAY_PROVIDERS", "mock")
        .env("RELAY_BIND", format!("127.0.0.1:{port}"))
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

#[test]
fn the_listening_line_names_the_built_in_pack_2_2_0() {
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
    let listening = loop {
        let line = read.recv_timeout(Duration::from_secs(10)).expect("a listening line within 10 s");
        let Ok(event) = serde_json::from_str::<Value>(&line) else { continue };
        if event["event"] == "listening" {
            break event;
        }
    };
    let _ = child.kill();
    let _ = child.wait();
    assert_eq!(listening["pack"], "2.2.0", "{listening}");
    assert_eq!(listening["providers"], "mock", "{listening}");
}

#[test]
fn an_empty_pack_setting_stops_the_relay_with_exit_code_2_and_says_how_to_go_back() {
    let mut command = relay();
    command.env("RELAY_PACK_DIR", "");
    let (code, stdout, stderr) = run_to_exit(command);
    assert_eq!(code, Some(2), "{stdout}{stderr}");
    assert!(
        stderr.contains(
            "RELAY_PACK_DIR is not valid: it is set but empty; delete the line to use the pack built into the relay, or name a pack folder"
        ),
        "{stderr}"
    );
    assert!(!stdout.contains("listening"), "{stdout}");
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
    let failed = stdout.lines().find(|line| line.contains("startup_failed")).unwrap_or_else(|| panic!("a startup_failed line: {stdout}{stderr}"));
    assert!(
        failed.contains(&format!(
            "RELAY_PACK_DIR {}: the folder holds no instruction pack (no manifest.json). Leave RELAY_PACK_DIR out to use the pack built into the relay (2.2.0).",
            empty.display()
        )),
        "{failed}"
    );
    assert!(!stdout.contains("listening"), "{stdout}");
}
