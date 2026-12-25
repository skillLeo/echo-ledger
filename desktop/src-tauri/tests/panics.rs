//! A panic of our own code ends the app, also on a worker and where a library would catch it (`panics::end_the_app`), and
//! what the system throws can still be caught. Each case is a program of its own: these tests start themselves again.

use std::path::Path;
use std::process::{Command, Output};

use desktop_lib::madad::apart::Apart;
use desktop_lib::panics::end_the_app;

const CASE: &str = "ECHOLEDGER_TEST_PANIC_CASE";
const NOTE: &str = "ECHOLEDGER_TEST_PANIC_NOTE";
const GOES_ON: &str = "the app goes on";

/// Runs `case` of [`one_case`] in a program of its own. What came of it, and the note that the report's hook left.
fn run(case: &str) -> (Output, Option<String>) {
    let dir = tempfile::tempdir().unwrap();
    let note = dir.path().join("note");
    let mut program = Command::new(std::env::current_exe().unwrap());
    let done = program.args(["--exact", "one_case", "--ignored", "--nocapture"]).env(CASE, case).env(NOTE, &note).output().unwrap();
    (done, std::fs::read_to_string(&note).ok())
}

fn said(done: &Output) -> String {
    [&done.stdout, &done.stderr].map(|bytes| String::from_utf8_lossy(bytes).into_owned()).concat()
}

/// Not a test by itself: the program that [`run`] starts.
#[test]
#[ignore = "started by the other tests, with the case to play"]
fn one_case() {
    let Ok(case) = std::env::var(CASE) else { return };
    end_the_app();
    // As the error report's hook does: it is set later, writes down what happened, and hands on.
    let before = std::panic::take_hook();
    std::panic::set_hook(Box::new(move |info| {
        std::fs::write(Path::new(&std::env::var(NOTE).unwrap()), info.to_string()).unwrap();
        before(info);
    }));
    let runtime = tokio::runtime::Runtime::new().unwrap();
    match case.as_str() {
        "a thread" => drop(std::thread::spawn(|| panic!("broke")).join()),
        "a worker" => drop(runtime.block_on(runtime.spawn(async { panic!("broke") }))),
        "a blocking worker" => drop(runtime.block_on(runtime.spawn_blocking(|| panic!("broke")))),
        "caught by a library" => drop(std::panic::catch_unwind(|| panic!("broke"))),
        "work that may break" => {
            let (mut apart, ()) = Apart::start("el-test-apart", || ((), ())).unwrap();
            assert!(apart.with(|()| panic!("broke")).is_err());
        }
        #[cfg(target_os = "macos")]
        "the system" => {
            let caught = runtime.block_on(runtime.spawn(async {
                let none = objc2_foundation::NSArray::<objc2_foundation::NSObject>::new();
                let asked = std::panic::AssertUnwindSafe(|| {
                    // SAFETY: NSArray's own method. There is no sixth object, so it throws and gives nothing back.
                    let _: *mut objc2::runtime::AnyObject = unsafe { objc2::msg_send![&*none, objectAtIndex: 5usize] };
                });
                objc2::exception::catch(asked).is_err()
            }));
            assert!(caught.unwrap());
        }
        other => unreachable!("{other}"),
    }
    println!("{GOES_ON}");
}

#[test]
fn a_panic_of_our_own_ends_the_app_once_it_is_written_down() {
    for case in ["a thread", "a worker", "a blocking worker", "caught by a library"] {
        let (done, note) = run(case);
        assert!(note.is_some_and(|note| note.contains("broke")), "{case}: no note\n{}", said(&done));
        assert!(!done.status.success() && !said(&done).contains(GOES_ON), "{case}: it went on\n{}", said(&done));
        // An abort, 134 in a shell: the system writes its crash report too.
        #[cfg(unix)]
        assert_eq!(std::os::unix::process::ExitStatusExt::signal(&done.status), Some(6), "{case}\n{}", said(&done));
    }
}

#[test]
fn work_that_may_break_does_not_end_the_app() {
    let (done, note) = run("work that may break");
    assert!(done.status.success() && said(&done).contains(GOES_ON), "{}", said(&done));
    assert_eq!(note, None, "its words are in no report");
}

#[cfg(target_os = "macos")]
#[test]
fn what_the_system_throws_is_caught_and_the_app_goes_on() {
    let (done, note) = run("the system");
    assert!(done.status.success() && said(&done).contains(GOES_ON), "{}", said(&done));
    assert_eq!(note, None);
}

/// The tests above run in a build where panics unwind anyway. The app's own build has to say so, and to set the hook.
#[test]
fn the_app_is_built_and_started_that_way() {
    let cargo = include_str!("../Cargo.toml");
    let release = &cargo[cargo.find("[profile.release]").unwrap()..];
    assert!(release.lines().any(|line| line == "panic = \"unwind\""), "nothing can catch what the system throws in an abort build");
    let lib = include_str!("../src/lib.rs");
    let run = &lib[lib.find("pub fn run() {").unwrap()..];
    let last = run.find("if !cfg!(debug_assertions) {\n        panics::end_the_app();").expect("the last hook, in every build that is given out");
    assert!(last < run.find("error_reports::init(").unwrap(), "set before the report's hook, so it runs behind it");
}
