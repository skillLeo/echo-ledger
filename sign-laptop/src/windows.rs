//! What happens after the double-click, in this order.

mod ui;

use std::fs::{self, File};
use std::path::{Path, PathBuf};
use std::time::{Duration, Instant, SystemTime};

use sign_laptop::key::Secret;
use sign_laptop::list::{self, Behind};
use sign_laptop::search::{self, Found};
use sign_laptop::sign;
use sign_laptop::words::{self, Words};
use ui::{CLOSE, Dialog, FIRST};

/// So long the program looks for a key that is not in its usual place.
const LONGEST_SEARCH: Duration = Duration::from_secs(60);

pub fn run() {
    ui::protect();
    std::panic::set_hook(Box::new(|panic| {
        // Only where it happened. The message of the panic itself is never shown: nobody can promise what is in it.
        let place = panic.location().map(|place| (Path::new(place.file()).file_name().unwrap_or_default().to_string_lossy(), place.line()));
        say("EchoLedger", &words::unexpected(&place.map_or("unknown".into(), |(file, line)| format!("{file}, line {line}"))));
        std::process::exit(1);
    }));
    let behind = std::env::current_exe().and_then(File::open).ok().and_then(|mut program| list::behind(&mut program));
    let Some(behind) = behind else { return say("EchoLedger", &words::broken_list()) };
    let title = format!("Sign EchoLedger {}", behind.list.version);
    if !ui::alone(&title) {
        if !ui::to_front(&title) {
            say(&title, &words::already_open());
        }
        return;
    }
    let start = Dialog {
        title: &title,
        words: &words::start(&behind.list),
        footer: words::KEY_STAYS,
        buttons: &[(FIRST, "Yes, sign now"), (CLOSE, "No, stop")],
        warning: false,
        on_top: false,
    };
    if ui::show(&start) != FIRST {
        return say(&title, &words::stopped());
    }
    if let Some((file, secret)) = key(&title, &behind) {
        finish(&title, &behind, &file, secret);
    }
}

/// A window with one sentence and nothing to decide.
fn say(title: &str, words: &Words) {
    ui::show(&Dialog { title, words, footer: words::PHOTO, buttons: &[(CLOSE, "Close")], warning: true, on_top: false });
}

/// Finds the right key and opens it. `None`: the person has read why not, and has closed the window.
fn key(title: &str, behind: &Behind) -> Option<(PathBuf, Box<Secret>)> {
    let public = &behind.list.public;
    let mut found = search::find(behind, |search| {
        let looking = Dialog { title, words: &words::looking(), footer: "", buttons: &[(CLOSE, "Stop")], warning: false, on_top: false };
        let (places, end) = (ui::places(), Instant::now() + LONGEST_SEARCH);
        ui::while_open(&looking, |stop| search.trees(&places, &|| stop() || Instant::now() > end));
    });
    loop {
        let words = match found {
            Found::Right(file, secret) => return Some((file, secret)),
            Found::Locked(file, locked) => {
                match search::unlock(&locked, |sentence| ui::password(title, &format!("{sentence}\n{}", file.display()))) {
                    Ok(secret) if secret.belongs_to(public) => return Some((file, secret)),
                    Ok(_) => words::another_key(&file),
                    Err(words) => words,
                }
            }
            Found::Nothing(words) => words,
        };
        let buttons = &[(FIRST, "Choose the file"), (CLOSE, "Close")];
        let problem = Dialog { title, words: &words, footer: words::PHOTO, buttons, warning: true, on_top: false };
        found = loop {
            if ui::show(&problem) != FIRST {
                return None;
            }
            if let Some(file) = ui::choose_file("Choose the key file", behind.place.parent().filter(|folder| folder.is_dir())) {
                break search::chosen(&file, public);
            }
        };
    }
}

/// Signs, checks, and hands the text over: on the desktop, in a window and copied.
fn finish(title: &str, behind: &Behind, key: &Path, secret: Box<Secret>) {
    let time = SystemTime::now().duration_since(SystemTime::UNIX_EPOCH).map_or(0, |since| since.as_secs());
    let text = sign::sign(&behind.list, &secret, time);
    drop(secret);
    let Some(text) = text else { return say(title, &words::own_check_failed()) };
    let name = format!("EchoLedger {} signatures.txt", behind.list.version);
    let write = |folder: PathBuf| Some(folder.join(&name)).filter(|file| fs::write(file, &text).is_ok());
    let on_desktop = ui::desktop().and_then(write);
    // A desktop that Windows protects: then in the folder for things that may go.
    let file = on_desktop.clone().or_else(|| write(std::env::temp_dir()));
    let mut copied = ui::copy(&text);
    if let Some(file) = &file {
        ui::open_text(file);
    }
    loop {
        let elsewhere = Some(key).filter(|key| *key != behind.place);
        let done = Dialog {
            title,
            words: &words::done(copied, on_desktop.is_some().then_some(name.as_str()), elsewhere),
            footer: "",
            buttons: &[(CLOSE, "Close"), (FIRST, "Copy the text again")],
            warning: false,
            on_top: true,
        };
        if ui::show(&done) != FIRST {
            return;
        }
        copied = ui::copy(&text);
    }
}
