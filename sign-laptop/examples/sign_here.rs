//! The same signing on any system and without a window, for trials: `sign_here <the program with its list> <the key file>`
use std::path::Path;
use std::process::ExitCode;
use std::time::SystemTime;

use sign_laptop::search::{Found, chosen};
use sign_laptop::{list, sign};

fn main() -> ExitCode {
    let files: Vec<_> = std::env::args().skip(1).collect();
    let [program, key] = &files[..] else { return end("two files, please") };
    let Some(behind) = std::fs::File::open(program).ok().and_then(|mut file| list::behind(&mut file)) else { return end("no list behind the program") };
    let secret = match chosen(Path::new(key), &behind.list.public) {
        Found::Right(_, secret) => secret,
        Found::Locked(..) => return end("this key has a password"),
        Found::Nothing(words) => return end(&words.main),
    };
    let time = SystemTime::now().duration_since(SystemTime::UNIX_EPOCH).map_or(0, |since| since.as_secs());
    match sign::sign(&behind.list, &secret, time) {
        Some(text) => {
            print!("{text}");
            ExitCode::SUCCESS
        }
        None => end("the signatures did not pass their check"),
    }
}

fn end(why: &str) -> ExitCode {
    eprintln!("{why}");
    ExitCode::FAILURE
}
