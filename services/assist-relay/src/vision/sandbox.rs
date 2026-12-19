//! The eval's cheap check that answer code is real code: PHP through `php -l`, JavaScript through `node --check`,
//! Python parsed by its own `ast` (no bytecode written), SQL run by `sqlite3` on the case's tables in memory, JSON
//! parsed. Nothing is executed that could reach the network; scratch files are removed after each check. A tool that
//! isn't installed skips its check.

use std::io::Write as _;
use std::path::PathBuf;
use std::process::{Command, Stdio};
use std::sync::atomic::{AtomicU64, Ordering};
use std::time::{Duration, Instant};

/// How a block's check went.
#[derive(Debug, Clone, PartialEq, Eq)]
pub enum Checked {
    Passed,
    /// Why it failed (the tool's first lines).
    Failed(String),
    /// No check for this language, or its tool isn't installed.
    Skipped(&'static str),
}

const TIMEOUT: Duration = Duration::from_secs(10);
static NEXT: AtomicU64 = AtomicU64::new(0);

fn scratch(extension: &str, text: &str) -> std::io::Result<PathBuf> {
    let dir = std::env::temp_dir().join(format!("assist-relay-sandbox-{}", std::process::id()));
    std::fs::create_dir_all(&dir)?;
    let path = dir.join(format!("block-{}.{extension}", NEXT.fetch_add(1, Ordering::SeqCst)));
    std::fs::write(&path, text)?;
    Ok(path)
}

/// Runs `program` with `args` (and `input` on stdin), at most 10 s. `None` when the program isn't there.
fn run(program: &str, args: &[&str], input: Option<&str>) -> Option<(bool, String)> {
    let mut child = Command::new(program)
        .args(args)
        .stdin(if input.is_some() { Stdio::piped() } else { Stdio::null() })
        .stdout(Stdio::piped())
        .stderr(Stdio::piped())
        .spawn()
        .ok()?;
    if let (Some(input), Some(mut stdin)) = (input, child.stdin.take()) {
        let _ = stdin.write_all(input.as_bytes());
    }
    let started = Instant::now();
    loop {
        match child.try_wait() {
            Ok(Some(_)) => break,
            Ok(None) if started.elapsed() < TIMEOUT => std::thread::sleep(Duration::from_millis(20)),
            _ => {
                let _ = child.kill();
                return Some((false, "took longer than 10 s".into()));
            }
        }
    }
    let output = child.wait_with_output().ok()?;
    let mut text = String::from_utf8_lossy(&output.stderr).into_owned();
    text.push_str(&String::from_utf8_lossy(&output.stdout));
    let first: String = text.lines().take(3).collect::<Vec<_>>().join(" / ");
    // sqlite3 reports a parse error on stderr and may still exit 0 when reading stdin.
    let failed = !output.status.success() || (program == "sqlite3" && text.contains("Error"));
    Some((!failed, first))
}

fn verdict(result: Option<(bool, String)>, tool: &'static str) -> Checked {
    match result {
        None => Checked::Skipped(tool),
        Some((true, _)) => Checked::Passed,
        Some((false, why)) => Checked::Failed(why),
    }
}

/// Writes `text` to a scratch file, runs `program` on it, and removes the file.
fn on_file(extension: &str, text: &str, program: &'static str, args: &[&str]) -> Checked {
    let Ok(path) = scratch(extension, text) else {
        return Checked::Skipped(program);
    };
    let file = path.to_string_lossy().into_owned();
    let mut all: Vec<&str> = args.to_vec();
    all.push(&file);
    let result = verdict(run(program, &all, None), program);
    let _ = std::fs::remove_file(&path);
    result
}

/// Checks one block of `language`. `sql_setup` is the case's tables, run before a SQL block.
pub fn check(language: &str, code: &str, sql_setup: Option<&str>) -> Checked {
    match language {
        "php" => {
            let text = if code.trim_start().starts_with("<?php") { code.to_owned() } else { format!("<?php\n{code}\n") };
            on_file("php", &text, "php", &["-l"])
        }
        "javascript" | "js" | "node" => on_file("mjs", code, "node", &["--check"]),
        "python" | "py" => on_file("py", code, "python3", &["-I", "-c", "import ast, sys; ast.parse(open(sys.argv[1]).read())"]),
        "sql" | "sqlite" => {
            let script = format!(".bail on\n{}\n{code}\n", sql_setup.unwrap_or(""));
            // -safe: no shell, no files, no extensions, whatever the answer's SQL asks for.
            verdict(run("sqlite3", &["-safe", ":memory:"], Some(&script)), "sqlite3")
        }
        "json" => match serde_json::from_str::<serde_json::Value>(code) {
            Ok(_) => Checked::Passed,
            Err(error) => Checked::Failed(error.to_string()),
        },
        _ => Checked::Skipped("no check for this language"),
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn json_is_checked_without_tools_and_unknown_languages_are_skipped() {
        assert_eq!(check("json", r#"{"intents": []}"#, None), Checked::Passed);
        assert!(matches!(check("json", "{oops", None), Checked::Failed(_)));
        assert!(matches!(check("cobol", "DISPLAY 'x'.", None), Checked::Skipped(_)));
    }

    #[test]
    fn sql_runs_on_the_case_s_tables_when_sqlite_is_there() {
        let setup = "CREATE TABLE orders (id INTEGER PRIMARY KEY, total REAL);";
        match check("sql", "SELECT SUM(total) FROM orders;", Some(setup)) {
            Checked::Skipped(_) => {}
            other => assert_eq!(other, Checked::Passed),
        }
        assert!(matches!(check("sql", "SELECT nope FROM missing;", Some(setup)), Checked::Failed(_) | Checked::Skipped(_)));
    }
}
